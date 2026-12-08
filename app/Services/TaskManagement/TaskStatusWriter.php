<?php

namespace App\Services\TaskManagement;

use App\Services\Events\EventRecorder;
use App\Services\Competency\TaskEvidenceRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * T-01 — THE ONE WRITE PATH AND THE ONE OWNER FOR `task.status`.
 *
 * MEASURED FIRST: five sites across five files wrote the column directly -
 * MyTasksController, WorkspaceController, ProjectController,
 * DeadlineExtensionController and TaskDependencyResolutionService. Each carried
 * its own idea of what else changes when a status changes.
 *
 * WHAT ALREADY EXISTED, AND IS NOT REBUILT HERE:
 *   `TaskOptionSetService::resolveStatus()` resolves the tenant's status
 *   VOCABULARY - which words are legal and what label each carries. Two of the
 *   five sites already used it. **That is the input to this class, not a
 *   competitor.** A vocabulary resolver answers "is this a real status"; this
 *   answers "what happens when a task moves to it".
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * WHY delay_category IS SET HERE AND SURFACED NOWHERE (T-02).
 *
 *   MEASURED: `delay_category` is populated on 0 of 2,271 tasks. Not because the
 *   writes are broken - because the STATE IS UNREACHED. Across the whole system:
 *
 *       PENDING 2,087 | NULL 157 | COMPLETED 22 | IN-PROGRESS 4 | ON HOLD 1
 *
 *   ONE task has ever been ON HOLD. `delay_category` is only written when a task
 *   goes on hold, so an empty column is the correct consequence of a workflow
 *   nobody uses - not a defect in the field.
 *
 *   **T-02 was "surface delay_category". Surfacing it would add a column
 *   rendering NULL on 2,271 rows and make the screen worse.** The finding is the
 *   deliverable: the field is empty because the state is unreached.
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * THE INVARIANT THIS CLASS OWNS: a status change writes `status`, `status_label`,
 * the delay fields and the audit stamp TOGETHER, or not at all. Five callers each
 * remembering four columns is four chances each to forget one.
 */
class TaskStatusWriter
{
    /** Statuses that mean the task is not being worked on. Only these carry a delay reason. */
    private const HOLD_STATES = ['ON HOLD'];

    public function __construct(
        private TaskOptionSetService $optionSets,
        private EventRecorder $events,
    ) {
    }

    /**
     * Move a task to a status. THE ONLY PLACE `task.status` IS WRITTEN.
     *
     * @param  array{delay_category?:?string, delay_reason?:?string, remarks?:?string}  $extra
     * @return array{ok:bool, reason:?string, from:?string, to:?string}
     */
    public function moveTo(int $taskId, string $status, int $tenantId, int $actorId, array $extra = []): array
    {
        // The tenant's own vocabulary decides what is legal - not a constant here.
        $resolved = $this->optionSets->resolveStatus($tenantId, $status);
        if ($resolved === null) {
            return ['ok' => false, 'reason' => "'$status' is not a status in your organisation.", 'from' => null, 'to' => null];
        }

        // Read BEFORE writing: the previous status is the event's payload and the
        // delay fields must be preserved when the task is not on hold.
        $before = DB::table('task')
            ->where('id', $taskId)
            ->where('sub_institute_id', $tenantId)
            ->first(['status', 'delay_category', 'delay_reason']);

        if (!$before) {
            return ['ok' => false, 'reason' => 'Task not found in your organisation.', 'from' => null, 'to' => null];
        }

        /*
         * A change that comes FROM the linked record (a ticket closed, a lead lost, an organization given a different owner) is the record speaking, not a
         * person finishing work. LinkedTaskService passes `from_source` for exactly that, and only that.
         */
        $fromSource = (bool) ($extra['from_source'] ?? false);

        /*
         * AN ONGOING RESPONSIBILITY IS NEVER COMPLETED BY A PERSON (Docs/task-integration/CONTRACT.md C9). "Look after this customer" ends when the owner changes or is
         * cleared, which the mirror does with `from_source`. Asked BEFORE the first write, with the same sentence every other screen shows.
         */
        if (! $fromSource && $resolved['status'] === 'COMPLETED' && $before->status !== 'COMPLETED') {
            $refusal = app(LinkedTaskService::class)->ongoingRefusal($tenantId, $taskId, 'complete');
            if ($refusal !== null) {
                return ['ok' => false, 'reason' => $refusal, 'from' => $before->status, 'to' => null];
            }
        }

        $onHold = in_array($resolved['status'], self::HOLD_STATES, true);

        DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenantId)->update([
            'status'       => $resolved['status'],
            'status_label' => $resolved['label'],
            // DELAY FIELDS BELONG TO THE HOLD STATE. Leaving a stale reason on a
            // task that has resumed would explain a delay that is over.
            //
            // BOTH BRANCHES WERE INVERTED relative to that sentence:
            //
            //   going ON HOLD without a category  ->  wrote null, ERASING an
            //     existing reason. WorkspaceController::update calls moveTo()
            //     with no $extra at all, so parking a task from the workspace
            //     silently wiped its delay category - and that category is the
            //     one thing TaskDependencyResolutionService needs to later
            //     un-park the task when its predecessor completes. The only
            //     dependency behaviour in the product was being disarmed by an
            //     unrelated status change.
            //
            //   RESUMING  ->  carried the old value forward, which is exactly
            //     the stale reason the comment says must not survive.
            //
            // Now: on hold, take what the caller supplied or keep what is there;
            // off hold, clear both.
            'delay_category' => $onHold ? ($extra['delay_category'] ?? $before->delay_category ?? null) : null,
            'delay_reason'   => $onHold ? ($extra['delay_reason'] ?? $extra['remarks'] ?? $before->delay_reason ?? null) : null,
            'updated_by'   => $actorId,
            'updated_at'   => now(),
        ]);

        // The event is emitted HERE because this is the only place that knows both
        // sides of the transition. A caller emitting it would be guessing at `from`.
        if ($before->status !== $resolved['status']) {
            /*
             * ── A REOPEN IS ITS OWN EVENT, NOT A STATUS CHANGE ──────────────
             *
             * COMPLETED -> IN-PROGRESS is the only legal way out of COMPLETED,
             * and it means finished work was found wanting and sent back. That
             * is exactly what CapabilityEvidenceProjector calls `task.reopened`
             * and treats as negative evidence.
             *
             * It was emitted as a plain `task.status_changed`, which the
             * projector does not handle — so half its trigger vocabulary could
             * never fire. Nothing anywhere emitted `task.reopened`, on either
             * database, ever.
             *
             * The generic event is ALSO emitted, unchanged: TaskStatusProjector
             * and the history trail are built on it, and dropping it to make
             * room for the specific one would trade one broken consumer for
             * another.
             */
            $isReopen = $before->status === 'COMPLETED' && $resolved['status'] === 'IN-PROGRESS';

            $this->events->record(
                'task.status_changed',
                $tenantId,
                'task',
                $taskId,
                $actorId,
                [
                    'from'   => $before->status,
                    'to'     => $resolved['status'],
                    'on_hold' => $onHold,
                    // The linked record decided this, not a person: TaskStatusProjector does not count it as a task sent back for rework.
                    'from_source' => $fromSource,
                    // The shape TaskStatusProjector reads. It was absent, which
                    // is why task_status_history stayed empty.
                    'before' => ['status' => $before->status],
                    'after'  => ['status' => $resolved['status']],
                ]
            );

            // A record that was reopened is not "finished work found wanting": no negative evidence for the person.
            if ($isReopen && ! $fromSource) {
                $this->events->record(
                    'task.reopened',
                    $tenantId,
                    'task',
                    $taskId,
                    $actorId,
                    [
                        'from'   => $before->status,
                        'to'     => $resolved['status'],
                        'reason' => $extra['remarks'] ?? $extra['delay_reason'] ?? null,
                    ]
                );
            }

            /*
             * ROUND 4. Freeze a task.execution.approval chain the moment work
             * is submitted for review — the same "open on submission" point
             * LeaveApprovalWorkflow and AttendanceRegularisationApprovalWorkflow
             * both use. A no-op for every tenant without an active chain here,
             * and for a task that already has one (see the workflow's own note
             * on why re-entering COMPLETED must not re-freeze).
             */
            if ($resolved['status'] === 'COMPLETED' && ! $fromSource) {
                app(\App\Services\TaskManagement\TaskExecutionApprovalWorkflow::class)->openFor($taskId, $tenantId);
            }

            if ($fromSource) {
                $this->settleReviewForSourceChange((string) $before->status, $resolved['status'], $taskId, $tenantId);
            }

            /*
             * ── THE BACKLOG ITEM A COMPLETED TASK CAME FROM MUST CLOSE WITH IT ──
             *
             * BacklogController::assign() links a backlog item to this task and
             * marks it ASSIGNED, one-way. Nothing ever closed the loop: finishing
             * the task left the item showing ASSIGNED forever, because this is
             * the only place that knows the transition happened, and it never
             * looked back at the backlog table. A reopen undoes it, for the same
             * reason `$isReopen` exists above - work sent back is not finished
             * work, so the backlog item cannot be DONE either.
             */
            if ($resolved['status'] === 'COMPLETED') {
                DB::table('task_management_backlog_items')
                    ->where('task_id', $taskId)
                    ->where('sub_institute_id', $tenantId)
                    ->where('status', 'ASSIGNED')
                    ->update(['status' => 'DONE', 'updated_by' => $actorId, 'updated_at' => now()]);
            } elseif ($isReopen) {
                DB::table('task_management_backlog_items')
                    ->where('task_id', $taskId)
                    ->where('sub_institute_id', $tenantId)
                    ->where('status', 'DONE')
                    ->update(['status' => 'ASSIGNED', 'updated_by' => $actorId, 'updated_at' => now()]);
            }

            // Competency evidence is for work a person did. A ticket the customer closed or a lead the CRM marked lost is not that person's evidence.
            if (! $fromSource) {
                $this->recordEvidence((string) $before->status, $resolved['status'], $taskId, $tenantId, $actorId);
            }

            /*
             * A task that stands for a support ticket or a CRM follow-up carries its new status back
             * to that record, through the record's own writer (Docs/task-integration/CONTRACT.md C2).
             * The task change above is already written: a failure here is logged, not allowed to turn
             * a successful status change into an error, and the reconcile command shows the drift.
             */
            try {
                app(LinkedTaskService::class)->onTaskStatusChanged($tenantId, $taskId, $resolved['status'], $actorId);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return ['ok' => true, 'reason' => null, 'from' => $before->status, 'to' => $resolved['status']];
    }

    /**
     * A task the SOURCE record completed has nothing for a manager to review, so it must not wait in the "pending review" pile (COMPLETED and not approved) for ever; a task the
     * source record reopened must not keep an approval it no longer has. Written only on a real change of side, and only where the review columns exist on this host.
     */
    private function settleReviewForSourceChange(string $from, string $to, int $taskId, int $tenantId): void
    {
        $nowDone = $to === 'COMPLETED';
        $wasDone = strtoupper(trim($from)) === 'COMPLETED';
        if ($nowDone === $wasDone) {
            return;
        }

        try {
            if (! Schema::hasColumn('task', 'approve_status')) {
                return;
            }

            $row = $nowDone
                ? ['approve_status' => 'approved', 'approved_on' => now(), 'approve_remarks' => 'Closed from the linked record']
                : ['approve_status' => null, 'approved_on' => null, 'approve_remarks' => null];

            DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenantId)->update($row);
        } catch (\Throwable $e) {
            // The status change is already written; a review stamp that cannot be written must not undo it.
            Log::warning('task review stamp for a source change failed', ['task_id' => $taskId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * A task finishing is competency evidence (recorded, waiting for somebody to check it); a task leaving COMPLETED withdraws that evidence. Track EV-C, 7 Dec 2026.
     *
     * The recorder runs AFTER the surrounding transaction commits, catches everything and logs it; this guard is the second lock. A failure in the evidence path must never block a person
     * from completing, parking or reopening a task, so nothing here can change the answer moveTo() returns.
     */
    private function recordEvidence(string $from, string $to, int $taskId, int $tenantId, int $actorId): void
    {
        try {
            $recorder = app(TaskEvidenceRecorder::class);

            if ($to === 'COMPLETED') {
                $recorder->afterCompleted($tenantId, $taskId, $actorId);
            } elseif (strtoupper(trim($from)) === 'COMPLETED') {
                $recorder->afterWithdrawn($tenantId, $taskId, 'The task was reopened.');
            }
        } catch (\Throwable $e) {
            Log::warning('task evidence hook failed', ['task_id' => $taskId, 'error' => $e->getMessage()]);
        }
    }
}
