<?php

namespace App\Domain\Process\Engine;

use App\Services\Tasks\TaskPublisher;
use App\Services\TaskManagement\LinkedTaskService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Raises and closes the task each step of a run stands for (Docs/platform-services/process-builder/CONTRACT.md section 4). The one place the engine touches a `task` row.
 *
 * Task Management is where "done" is recorded, so a step a person does always has a task and the engine never keeps a second record of it:
 *  - raise: while linked tasks are on, through `LinkedTaskService::ensure` (the task is joined to its step by a `task_links` row, so every task screen shows where it came from);
 *    while they are off, through `TaskPublisher` with a key of its own. Either way the caller writes the id on the run step, because the engine finds a step by its task, not by
 *    the link (it has to work with the switch off);
 *  - complete as the person: `moveTaskStatus(..., byPerson: true)`, so the approval chain and the competency evidence still apply;
 *  - close from the source: for a step the process itself ended (cancelled, skipped); no approval, no evidence.
 *
 * Nothing here sends anything. The bell is an in-app notice row, queued on the `RunWork` and written after the commit.
 */
class ProcessTasks
{
    /** A step with no time of its own is due this many days after it becomes the person's turn. */
    public const DEFAULT_DAYS = 3;

    /** When the task of a step should be done: its own time (hours or days), else three days from now. Null when `$defaultDue` is false and the step has no time of its own. */
    public function dueAt(array $step, bool $defaultDue): ?Carbon
    {
        $value = (int) ($step['sla_value'] ?? 0);
        if ($value > 0) {
            return ($step['sla_unit'] ?? 'days') === 'hours' ? now()->addHours($value) : now()->addDays($value);
        }

        return $defaultDue ? now()->addDays(self::DEFAULT_DAYS) : null;
    }

    /**
     * Raise the task of one step for one person and return its id. Asking twice for the same step returns the same task (the key is the run step's id).
     *
     * `$replaces` is the id of a task that was deleted and is being raised again on request: it gets a key of its own, so the idempotency record of the dead task cannot
     * hand its id back.
     */
    public function raise(object $run, array $step, int $runStepId, int $assignee, string $syear, int $position, int $total, RunWork $work, bool $bell = true, ?int $replaces = null): int
    {
        $tenant = (int) $run->sub_institute_id;
        $giver = (int) ($run->started_by ?? 0) ?: $assignee;   // whoever started the run gives every step; a migrated run with no starter is given by the person it is for
        $title = mb_substr(trim((string) $step['title']), 0, 191);   // task.task_title is varchar(191)
        $due = $this->dueAt($step, true) ?? now()->addDays(self::DEFAULT_DAYS);
        $description = $this->description((string) $run->name, $position, $total, (string) ($step['description'] ?? ''));

        if (LinkedTaskService::enabled()) {
            $taskId = (int) app(LinkedTaskService::class)->ensure($tenant, $syear, LinkedTaskService::PROCESS_STEP, $runStepId, $assignee, $giver, [
                'title' => $title, 'description' => $description, 'due_date' => $due->toDateString(), 'priority' => 'Medium', 'revive' => $replaces !== null,
            ])['task_id'];
        } else {
            $taskId = app(TaskPublisher::class)->publish(
                title: $title,
                description: $description,
                dueDate: $due,
                assigneeId: $assignee,
                allocatedBy: $giver,
                subInstituteId: $tenant,
                syear: $syear,
                idempotencyKey: 'process-step-' . $runStepId . ($replaces !== null ? '-after-' . $replaces : ''),
                priority: 'Medium',
            );
        }

        if ($bell) {
            $work->bell($tenant, $assignee, 'New task: ' . $title, 'Process: ' . mb_substr((string) $run->name, 0, 150), $taskId);
        }

        return $taskId;
    }

    /** "Process: Onboarding · step 2 of 5", then the step's own instructions as plain text (never HTML). */
    private function description(string $runName, int $position, int $total, string $instructions): string
    {
        $head = 'Process: ' . mb_substr($runName, 0, 150) . ' · step ' . $position . ' of ' . $total;
        $body = trim(strip_tags($instructions));

        return $body === '' ? $head : $head . "\n\n" . $body;
    }

    /** Finish a step's task as the person who did the work. */
    public function completeAsPerson(int $taskId, int $tenant, int $actor): void
    {
        app(LinkedTaskService::class)->moveTaskStatus($taskId, 'COMPLETED', $tenant, $actor, true);
    }

    /**
     * Finish the task of a step the process itself ended, from the source (there is no CANCELLED task status). A task that is already finished is left alone. The sentence
     * is kept where the writer keeps the reason a source closed a task, and the link is marked so the task side knows it was not a person who finished it.
     */
    public function closeFromSource(int $taskId, int $tenant, int $actor, string $sentence): void
    {
        $task = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first(['status']);
        if (! $task || strtoupper(trim((string) $task->status)) === 'COMPLETED') {
            return;
        }

        app(LinkedTaskService::class)->moveTaskStatus($taskId, 'COMPLETED', $tenant, $actor);

        // The writer stamps "Closed from the linked record" on a task its source finished; ours has a better reason. Only that stamp is replaced: a person's own remark stays.
        if ($this->hasColumn('task', 'approve_remarks')) {
            DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->where('approve_remarks', 'Closed from the linked record')->update(['approve_remarks' => $sentence]);
        }
        if (LinkedTaskService::enabled() && $this->hasColumn('task_links', 'source_completed_at')) {
            DB::table('task_links')->where('sub_institute_id', $tenant)->where('task_id', $taskId)->update(['source_completed_at' => now()]);
        }
    }

    /** Give a step's task to somebody else. While linked tasks are on the task follows its source the way every linked task does; otherwise the column is written directly. A finished task stays with whoever finished it. */
    public function reassign(int $tenant, int $taskId, int $assignee, int $actor): void
    {
        if (LinkedTaskService::enabled()) {
            app(LinkedTaskService::class)->syncFromSource($tenant, $taskId, $assignee, $actor, []);

            return;
        }

        DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->where('status', '!=', 'COMPLETED')
            ->update(['task_allocated_to' => $assignee, 'updated_by' => $actor, 'updated_at' => now()]);
    }

    private function hasColumn(string $table, string $column): bool
    {
        try {
            return Schema::hasColumn($table, $column);
        } catch (\Throwable) {
            return false;
        }
    }
}
