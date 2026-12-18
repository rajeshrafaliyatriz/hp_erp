<?php

namespace App\Domain\Process\Engine;

use App\Domain\Process\Graph\ProcessGraph;
use App\Services\Events\EventRecorder;
use App\Services\TaskManagement\CrmMirror\TenantSyear;
use App\Support\RoleKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Walks a published process forward, one step action at a time, and keeps each step's task in step with Task Management
 * (Docs/platform-services/process-builder/CONTRACT.md sections 3 and 4).
 *
 * It began as the private methods of `DepartmentProcessRunController`, moved here so that a second caller (the task side, when a person finishes a task in My Tasks) can
 * advance a run too. Both Department controllers and the Process Builder API are thin over it.
 *
 * WHAT A RUN IS. A run executes the version of the process it started from (the pinned snapshot), never the live draft. Every step the run has reached is one row; a step it
 * has not reached has no row (it is read from the snapshot). Which steps start next is `ProcessGraph::ready()`, a pure function of those rows, so the parallel rules (a step
 * with several ways out starts them all; a step several ways lead into waits for every branch that was taken) are in one place and one test, not in this class.
 *
 * ONE TRUTH FOR "DONE". A step a person does has a task, and the task is where it is finished: completing the step in the run view completes its task as that person, and
 * finishing the task in My Tasks completes the step. Neither side keeps a second record. The engine finds a step by `run_steps.task_id`, so this works with the linked-task
 * switch off.
 *
 * TRANSACTIONS. Each public action locks the run row, reads, writes and decides inside one transaction; the bell, the event-store lines and the task moves happen AFTER it
 * commits (`RunWork`), so a store that is down or a task that will not move cannot undo a step that was done. `reconcile` puts right a task that did not move.
 */
class ProcessRunEngine
{
    /** What the event store files a run's history under. Unchanged from the old controller, so history written before and after is one trail. */
    public const ENTITY = 'department_process_run';

    /** A run that has not settled after this many passes is not going to (a snapshot with a loop that slipped past publishing): stop rather than spin. */
    private const MAX_PASSES = 1000;

    private ?ProcessTasks $tasks = null;

    private ?AssigneeResolver $assignees = null;

    /** @var array<string, bool> */
    private array $columns = [];

    // ── start ───────────────────────────────────────────────────────────────────────────────────

    /**
     * Start a run of a published process and return its id. Idempotent per `$input['start_key']`: a second start with the same key returns the first run.
     *
     * `$input`: subject_type, subject_id, subject_label, name, context (array), start_key. `$syearHint` is the school year the request carried, if it named one.
     *
     * @param  array<string, mixed>  $input
     */
    public function start(object $process, ProcessCaller $by, array $input, ?string $syearHint = null): int
    {
        $tenant = $by->tenantId;
        if ((int) $process->sub_institute_id !== $tenant || ! empty($process->deleted_at)) {
            throw ProcessRefusal::notFound('Process not found');   // another organisation's, or one that has been deleted: the same answer, so a caller learns nothing
        }
        if ($process->status !== 'active' || (int) $process->current_version <= 0) {
            throw ProcessRefusal::invalid('Publish the process before starting a run.');
        }

        $version = DB::table('department_process_versions')->where('process_id', $process->id)->where('version_number', $process->current_version)->first();
        if (! $version) {
            throw new ProcessRefusal('Published version could not be found.', 500);
        }
        $snapshot = json_decode((string) $version->snapshot, true) ?: [];
        $graph = ProcessGraph::from((array) ($snapshot['steps'] ?? []), (array) ($snapshot['edges'] ?? []));
        $startKey = $graph->startKey();
        if ($startKey === null) {
            throw new ProcessRefusal('This version has no Start step.', 500);
        }

        $key = trim((string) ($input['start_key'] ?? ''));
        $key = $key !== '' && $this->hasColumn('department_process_runs', 'start_key') ? mb_substr($key, 0, 100) : null;
        if ($key !== null && ($first = $this->runStartedWith($tenant, $key)) !== null) {
            return $this->sameProcessOrRefuse($first, $process);
        }

        $work = new RunWork();
        try {
            $runId = DB::transaction(fn () => $this->begin($process, $by, $input, $syearHint, $key, $graph, $startKey, $work));
        } catch (QueryException $e) {
            // Two starts with one key raced: the unique key let one in. The other gets that run, as if it had come second.
            if ($key !== null && $this->isDuplicateKey($e) && ($first = $this->runStartedWith($tenant, $key)) !== null) {
                return $this->sameProcessOrRefuse($first, $process);
            }

            throw $e;
        }
        $work->flush($this->tasks(), $this->recorder());

        return $runId;
    }

    /** @param array<string, mixed> $input */
    private function begin(object $process, ProcessCaller $by, array $input, ?string $syearHint, ?string $key, ProcessGraph $graph, string $startKey, RunWork $work): int
    {
        $tenant = $by->tenantId;
        $work->syear = $this->usableYear($tenant, $syearHint);
        $syear = $work->syear ?? TenantSyear::for($tenant);
        $now = now();

        $row = [
            'process_id' => $process->id,
            'process_version' => $process->current_version,
            'department_id' => (int) ($process->department_id ?? 0),   // written, never left to a default: 0 means "no department"
            'sub_institute_id' => $tenant,
            'subject_type' => ($input['subject_type'] ?? null) ?: null,
            'subject_id' => ($input['subject_id'] ?? null) ?: null,
            'name' => trim((string) ($input['name'] ?? '')) ?: $process->name,
            'status' => 'running',
            'current_step_node_keys' => json_encode([]),
            'context' => json_encode((array) ($input['context'] ?? [])),
            'started_by' => $by->userId,
            'started_at' => $now,
            'created_by' => $by->userId,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        // The columns the Process Builder added. A host the migration has not reached yet runs exactly as before.
        $scope = [
            'scope_type' => $process->scope_type ?? 'department', 'module_key' => $process->module_key ?? null, 'submodule_key' => $process->submodule_key ?? null,
            'subject_label' => ($input['subject_label'] ?? null) ?: null, 'syear' => $syear, 'start_key' => $key,
        ];
        foreach ($scope as $column => $value) {
            if ($this->hasColumn('department_process_runs', $column)) {
                $row[$column] = $value;
            }
        }

        $runId = (int) DB::table('department_process_runs')->insertGetId($row);
        $run = DB::table('department_process_runs')->where('id', $runId)->first();

        $work->knowsProcess((int) $process->id, (string) $process->name);
        $this->emit($run, null, 'process.run.started', $by->userId, [], $work);   // the facts every line carries (process_id, process_name, run_id, run_name) are all there is to say

        $activated = $completed = [];
        $this->activate($run, $graph, $startKey, $by->userId, $work, $activated, $completed);
        $this->advance($run, $graph, $by->userId, $work, $activated, $completed);

        return $runId;
    }

    // ── the person's actions ────────────────────────────────────────────────────────────────────

    /**
     * Finish a step as a person and start what comes next. The step's task is finished as that person too, after the commit.
     *
     * A step that is somebody else's can be finished by an administrator, the department's head or a holder of the Edit right (`ProcessCaller::canOverride`), and only with a
     * reason: it is recorded as `process.step.overridden`. A step that has not been taken yet (a role's) is taken by whoever finishes it, if they hold the role.
     * `$outcome` is the name of the way a decision or an approval goes; every other step ignores it (it is kept as a note).
     */
    public function completeStep(int $tenant, int $run, string $node, ProcessCaller $by, ?string $outcome = null, ?string $notes = null, ?string $overrideReason = null): RunResult
    {
        $work = new RunWork();
        $result = DB::transaction(function () use ($tenant, $run, $node, $by, $outcome, $notes, $overrideReason, $work) {
            $row = $this->openRun($tenant, $run);
            $runStep = $this->openStep($row, $node);
            $graph = $this->graphOf($row);
            $step = $graph->step($node) ?? throw new ProcessRefusal("Step definition not found in this run's version", 500);

            $overridden = $this->mayComplete($runStep, $step, $by, $overrideReason);

            $outcome = $outcome !== null ? trim($outcome) : null;
            if ($graph->needsOutcome($node) && $graph->taken($node, $outcome) === null) {
                throw ProcessRefusal::invalid('Choose which branch this step takes.', $graph->labels($node));
            }
            if ($this->asksForNote($step) && trim((string) $notes) === '') {
                throw ProcessRefusal::invalid('This step asks for a short note when it is done. Write the note, then complete the step.');
            }

            $this->finish($row, $runStep, $by->userId, $outcome, $notes, $work);
            if ($overridden) {
                $this->emit($row, (int) $runStep->id, 'process.step.overridden', $by->userId, [
                    'step_node_key' => $node, 'reason' => trim((string) $overrideReason), 'was_assigned_to' => $runStep->assignee_user_id ? (int) $runStep->assignee_user_id : null,
                ], $work);
            }

            $taskId = $this->taskOfCompletedStep($row, $graph, $runStep, $node, $by->userId, $work);
            $activated = [];
            $completed = [$node];
            $status = $this->advance($row, $graph, $by->userId, $work, $activated, $completed);
            if ($taskId !== null) {
                $work->completeAsPerson($taskId, $tenant, $by->userId);
            }

            return new RunResult((int) $row->id, $status, $activated, $completed, $taskId);
        });
        $work->flush($this->tasks(), $this->recorder());

        return $result;
    }

    /**
     * Skip a step the process marks as optional. A decision or an approval cannot be skipped (skipping which way it goes means nothing), and neither can a run that is over.
     * Every way out of a skipped step is taken. Its task, if it has one, is finished from the source: nobody did that work.
     */
    public function skipStep(int $tenant, int $run, string $node, ProcessCaller $by): RunResult
    {
        $work = new RunWork();
        $result = DB::transaction(function () use ($tenant, $run, $node, $by, $work) {
            $row = $this->openRun($tenant, $run);
            $runStep = $this->openStep($row, $node);
            $graph = $this->graphOf($row);
            $step = $graph->step($node);

            if ($step === null || ! empty($step['is_required'])) {
                throw ProcessRefusal::invalid('This step is required and cannot be skipped.');
            }
            if (in_array($graph->type($node), ProcessGraph::OUTCOME_TYPES, true)) {
                throw ProcessRefusal::invalid('A decision or approval step cannot be skipped.');
            }

            $now = now();
            DB::table('department_process_run_steps')->where('id', $runStep->id)->update(['status' => 'skipped', 'completed_at' => $now, 'completed_by' => $by->userId, 'updated_at' => $now]);
            $this->emit($row, (int) $runStep->id, 'process.step.skipped', $by->userId, ['step_node_key' => $node], $work);

            $taskId = $runStep->task_id ? (int) $runStep->task_id : null;
            if ($taskId !== null) {
                $work->closeFromSource($taskId, $tenant, $by->userId, 'Skipped in the process');
            }

            $activated = [];
            $completed = [$node];
            $status = $this->advance($row, $graph, $by->userId, $work, $activated, $completed);

            return new RunResult((int) $row->id, $status, $activated, $completed, $taskId);
        });
        $work->flush($this->tasks(), $this->recorder());

        return $result;
    }

    /**
     * Take a step nobody holds yet. A step for a role may only be taken by somebody who holds that role (`RoleKey`, never a raw column). The person who takes a step that a
     * person does gets its task now, because a task needs a person.
     */
    public function claimStep(int $tenant, int $run, string $node, ProcessCaller $by): RunResult
    {
        $work = new RunWork();
        $result = DB::transaction(function () use ($tenant, $run, $node, $by, $work) {
            $row = $this->lockedRun($tenant, $run);
            $this->mustBeRunning($row);

            $runStep = $this->stepRow((int) $row->id, $node, $tenant);
            if (! $runStep) {
                throw ProcessRefusal::notFound('Step not found on this run');
            }
            if ($runStep->assignee_user_id) {
                throw ProcessRefusal::invalid('This step is already assigned.');
            }
            if (! in_array($runStep->status, ['pending', 'in_progress'], true)) {
                throw ProcessRefusal::invalid('Step is not awaiting action');
            }

            $graph = $this->graphOf($row);
            $step = $graph->step($node);
            if ($step && ($step['assignee_type'] ?? null) === 'role') {
                $required = (string) ($step['assignee_value'] ?? '');
                if ($required !== '' && RoleKey::forUserId($by->userId) !== $required) {
                    throw ProcessRefusal::forbidden('Your role does not match who this step is for.');
                }
            }

            DB::table('department_process_run_steps')->where('id', $runStep->id)->update([
                'assignee_user_id' => $by->userId, 'status' => 'in_progress', 'started_at' => $runStep->started_at ?? now(), 'updated_at' => now(),
            ]);
            $this->emit($row, (int) $runStep->id, 'process.step.claimed', $by->userId, ['step_node_key' => $node], $work);

            $taskId = $runStep->task_id ? (int) $runStep->task_id : null;
            if ($taskId === null && in_array($graph->type($node), ProcessGraph::HUMAN_TYPES, true)) {
                $taskId = $this->raiseTaskFor($row, $graph, $node, (int) $runStep->id, $by->userId, $work);
            }

            return new RunResult((int) $row->id, (string) $row->status, [], [], $taskId);
        });
        $work->flush($this->tasks(), $this->recorder());

        return $result;
    }

    /**
     * Give an open step to somebody else (who must be an active member of the organisation), and its task with it. Who may do this is decided by the caller of the engine.
     * A step whose task was deleted gets a fresh one: this is how the owner re-raises it.
     */
    public function reassignStep(int $tenant, int $run, string $node, ProcessCaller $by, int $userId, ?string $reason = null): RunResult
    {
        $work = new RunWork();
        $result = DB::transaction(function () use ($tenant, $run, $node, $by, $userId, $reason, $work) {
            $row = $this->openRun($tenant, $run);
            $runStep = $this->openStep($row, $node);
            $graph = $this->graphOf($row);

            if (! in_array($graph->type($node), [...ProcessGraph::HUMAN_TYPES, 'sub_process'], true)) {
                throw ProcessRefusal::invalid('This step is done by the process itself, so it has nobody to hand over.');
            }
            if (! $this->assignees()->isActiveMember($userId, $tenant)) {
                throw ProcessRefusal::invalid('Choose somebody who is an active member of this organisation.');
            }

            $was = $runStep->assignee_user_id ? (int) $runStep->assignee_user_id : null;
            DB::table('department_process_run_steps')->where('id', $runStep->id)->update([
                'assignee_user_id' => $userId, 'status' => 'in_progress', 'started_at' => $runStep->started_at ?? now(), 'updated_at' => now(),
            ]);
            $this->emit($row, (int) $runStep->id, 'process.step.reassigned', $by->userId, [
                'step_node_key' => $node, 'from' => $was, 'to' => $userId, 'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            ], $work);

            $taskId = $runStep->task_id ? (int) $runStep->task_id : null;
            if ($taskId !== null && $this->taskExists($tenant, $taskId)) {
                $this->tasks()->reassign($tenant, $taskId, $userId, $by->userId);
                // The task moved to somebody who may not know it: they get the same in-app notice a person gets when a step becomes theirs (Task Management tells a new assignee too).
                if ($userId !== $was) {
                    $work->bell($tenant, $userId, 'New task: ' . mb_substr((string) $runStep->step_title_snapshot, 0, 191), 'Process: ' . mb_substr((string) $row->name, 0, 150), $taskId);
                }
            } elseif (in_array($graph->type($node), ProcessGraph::HUMAN_TYPES, true)) {
                $taskId = $this->raiseTaskFor($row, $graph, $node, (int) $runStep->id, $userId, $work, true, $taskId);
            }

            return new RunResult((int) $row->id, (string) $row->status, [], [], $taskId);
        });
        $work->flush($this->tasks(), $this->recorder());

        return $result;
    }

    /**
     * Cancel a run that is still going. Its open steps become `cancelled` and their tasks are finished from the source with "Cancelled with the process": the task screens
     * have no cancelled status, and a task nobody can do any more must not stay on somebody's list.
     */
    public function cancelRun(int $tenant, int $run, ProcessCaller $by, ?string $reason = null): RunResult
    {
        $work = new RunWork();
        $result = DB::transaction(function () use ($tenant, $run, $by, $reason, $work) {
            $row = $this->lockedRun($tenant, $run);
            if ($row->status !== 'running') {
                throw ProcessRefusal::invalid('Only a running process can be cancelled.');
            }

            $now = now();
            $open = DB::table('department_process_run_steps')->where('run_id', $row->id)->whereIn('status', ['pending', 'in_progress'])->orderBy('id')->get(['id', 'step_node_key', 'task_id']);
            foreach ($open as $step) {
                DB::table('department_process_run_steps')->where('id', $step->id)->update(['status' => 'cancelled', 'updated_at' => $now]);
                if ($step->task_id) {
                    $work->closeFromSource((int) $step->task_id, $tenant, $by->userId, 'Cancelled with the process');
                }
            }

            DB::table('department_process_runs')->where('id', $row->id)->update([
                'status' => 'cancelled', 'completed_at' => $now, 'current_step_node_keys' => json_encode([]), 'updated_by' => $by->userId, 'updated_at' => $now,
            ]);
            $this->emit($row, null, 'process.run.cancelled', $by->userId, [
                'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null, 'cancelled_steps' => $open->pluck('step_node_key')->all(),
            ], $work);

            return new RunResult((int) $row->id, 'cancelled', [], [], null);
        });
        $work->flush($this->tasks(), $this->recorder());

        return $result;
    }

    // ── the clock ───────────────────────────────────────────────────────────────────────────────

    /**
     * A wait step whose time has come (called only by `process-runs:scan-due`, never by a request). Time is nobody's action, so the step is completed by nobody; whatever
     * it starts is given by whoever started the run. Returns false when there is nothing to do (the run is over, or the step is not a wait that is still waiting).
     */
    public function completeWaitStep(int $runId, string $node): bool
    {
        $run = DB::table('department_process_runs')->where('id', $runId)->first();
        if (! $run || $run->status !== 'running') {
            return false;
        }
        $tenant = (int) $run->sub_institute_id;

        $work = new RunWork();
        $done = DB::transaction(function () use ($runId, $node, $tenant, $work) {
            // The run was read a moment ago without a lock: it may have been cancelled or finished since. A clock that finds nothing to do says so; it never throws.
            $row = $this->lockedRunOrNull($tenant, $runId);
            $runStep = $row && $row->status === 'running' ? $this->stepRow($runId, $node, $tenant) : null;
            if (! $runStep || $runStep->status !== 'in_progress' || $runStep->step_type_snapshot !== 'wait_delay') {
                return false;
            }

            $graph = $this->graphOf($row);
            DB::table('department_process_run_steps')->where('id', $runStep->id)->update(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()]);
            $this->emit($row, (int) $runStep->id, 'process.step.completed', null, ['step_node_key' => $node, 'reason' => 'sla_elapsed'], $work);

            $activated = $completed = [];
            $this->advance($row, $graph, null, $work, $activated, $completed);

            return true;
        });
        $work->flush($this->tasks(), $this->recorder());

        return $done;
    }

    /**
     * Record that a step is closing in on its due time (`process.step.due_soon`), once per step: a step that was flagged before is not flagged again. Called by
     * `process-runs:scan-due`, which finds the steps; written here so that this line, like every other, goes through `emit` and carries the same facts.
     * Returns whether a flag was raised now.
     */
    public function flagDueSoon(int $runStepId, string $dueAt): bool
    {
        $step = DB::table('department_process_run_steps')->where('id', $runStepId)->first();
        $run = $step ? DB::table('department_process_runs')->where('id', $step->run_id)->first() : null;
        if (! $step || ! $run || $run->status !== 'running') {
            return false;
        }
        if (DB::table('department_process_run_events')->where('run_step_id', $runStepId)->where('event_type', 'process.step.due_soon')->exists()) {
            return false;
        }

        $work = new RunWork();
        DB::transaction(fn () => $this->emit($run, $runStepId, 'process.step.due_soon', null, ['step_node_key' => $step->step_node_key, 'due_at' => $dueAt], $work));
        $work->flush($this->tasks(), $this->recorder());

        return true;
    }

    // ── the task side ───────────────────────────────────────────────────────────────────────────

    /**
     * Task Management tells the engine a task changed status (called by `LinkedTaskService::onTaskStatusChanged`, before its own switch check). A task that belongs to no step
     * is none of the engine's business.
     *
     *  - COMPLETED: the step is completed by whoever finished the task, and the run goes on. Ignored when the step is already finished, belongs to another organisation's task,
     *    or its run is over. A step that needs an outcome is NOT completed (the writer refuses that before it happens; this only guards a writer that did not ask).
     *  - IN-PROGRESS (the only way out of COMPLETED): a completed step goes back to in progress while its run is still running. Steps it already started stay; nothing is
     *    started a second time.
     *
     * Fail open: a fault here is reported, never thrown. The task's own change is already written and stays; the run is consistent because the whole action is one transaction.
     */
    public function onTaskStatusChanged(int $tenant, int $taskId, string $status, int $actor): void
    {
        try {
            $this->followTask($tenant, $taskId, $status, $actor);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function followTask(int $tenant, int $taskId, string $status, int $actor): void
    {
        $status = strtoupper(str_replace([' ', '_'], '-', trim($status)));
        if ($status !== 'COMPLETED' && $status !== 'IN-PROGRESS') {
            return;
        }

        $found = $this->stepOfTask($tenant, $taskId);
        if (! $found) {
            return;
        }

        $work = new RunWork();
        DB::transaction(function () use ($found, $status, $actor, $tenant, $work) {
            $row = $this->lockedRunOrNull($tenant, (int) $found->run_id);
            if (! $row || $row->status !== 'running') {
                return;
            }
            $runStep = $this->stepRow((int) $row->id, (string) $found->step_node_key, $tenant);
            if (! $runStep) {
                return;
            }

            if ($status === 'COMPLETED') {
                if (! in_array($runStep->status, ['pending', 'in_progress'], true)) {
                    return;
                }
                $graph = $this->graphOf($row);
                if ($graph->needsOutcome((string) $runStep->step_node_key)) {
                    $this->flagOnce($row, $runStep, 'needs_outcome', ['step_node_key' => $runStep->step_node_key], $work);

                    return;
                }
                $this->finish($row, $runStep, $actor > 0 ? $actor : null, null, null, $work, 'task');
                $activated = $completed = [];
                $this->advance($row, $graph, $actor > 0 ? $actor : null, $work, $activated, $completed);

                return;
            }

            if ($runStep->status !== 'completed') {
                return;
            }
            DB::table('department_process_run_steps')->where('id', $runStep->id)->update([
                'status' => 'in_progress', 'completed_at' => null, 'completed_by' => null, 'outcome' => null, 'updated_at' => now(),
            ]);
            $this->emit($row, (int) $runStep->id, 'process.step.activated', $actor > 0 ? $actor : null, ['step_node_key' => $runStep->step_node_key, 'reopened' => true], $work);
            $this->settle($row, $work);
        });
        $work->flush($this->tasks(), $this->recorder());
    }

    /**
     * The engine's own reason to refuse something on a step's task, or null for no objection. `$what` uses the words of `LinkedTaskService::ongoingRefusal`.
     *
     *  - `complete`: a decision or an approval with named ways out must be finished in the process, where its outcome is chosen.
     *  - `delete`: a step's task is not deleted while its run is going (the step would wait for a task that is gone).
     *  - `recurrence`: a step's task does not repeat by itself; the process is run again instead.
     *
     * Everything else is no objection. Called by `LinkedTaskService::processRefusal`, which is fail-open.
     */
    public function refusalFor(int $tenant, int $taskId, string $what): ?string
    {
        if (! in_array($what, ['complete', 'delete', 'recurrence'], true)) {
            return null;
        }

        $found = $this->stepOfTask($tenant, $taskId);
        if (! $found) {
            return null;
        }

        $url = '/platform-services/add-process/runs/' . (int) $found->run_id;

        if ($what === 'recurrence') {
            return 'This task is a step of a process. To do it again, start the process again.';
        }
        if ($what === 'delete') {
            return $found->run_status === 'running' ? 'This task is a step of a process that is still running. Cancel the process, or change the step in it: ' . $url : null;
        }

        if ($found->run_status !== 'running' || ! in_array($found->step_status, ['pending', 'in_progress'], true) || ! in_array($found->step_type_snapshot, ProcessGraph::OUTCOME_TYPES, true)) {
            return null;
        }
        $run = DB::table('department_process_runs')->where('id', $found->run_id)->first();

        return $run && $this->graphOf($run)->needsOutcome((string) $found->step_node_key) ? 'Choose the outcome in the process: ' . $url : null;
    }

    // ── reconcile ───────────────────────────────────────────────────────────────────────────────

    /**
     * Compare run steps with their tasks and put right what drifted: a completion made by a writer that never told the engine, a completion that did not reach the task, an
     * assignee changed on one side only, a disabled assignee, a deleted task, a step that never got its task. `$apply = false` only reports.
     *
     * The task is where "done" is recorded, so nothing here completes a step on its own authority and nothing undoes a person: a step is completed because its task is, a
     * task is completed because its step was and nobody touched it since, and a task a person reopened reopens its step. A disabled assignee and a deleted task are only
     * flagged (`process.step.attention`, once each) for the process owner to act on.
     *
     * @return array{applied: bool, examined: int, drift: int, fixed: int, counts: array<string, int>, findings: list<array<string, mixed>>}
     */
    public function reconcile(?int $tenant = null, int $limit = 500, bool $apply = false): array
    {
        $summary = ['applied' => $apply, 'examined' => 0, 'drift' => 0, 'fixed' => 0, 'counts' => [], 'findings' => []];

        // Only steps that COULD have drifted are looked at, so that `$limit` is spent on them: every step of a person that is still open, and a finished step whose task is
        // not finished. (Every finished step of every running run would fill the limit with steps that are fine, and the newest drift would never be reached.) Newest first.
        $steps = DB::table('department_process_run_steps as rs')
            ->join('department_process_runs as r', 'r.id', '=', 'rs.run_id')
            ->where('r.status', 'running')
            ->when($tenant !== null, fn ($q) => $q->where('r.sub_institute_id', $tenant))
            ->whereIn('rs.step_type_snapshot', ProcessGraph::HUMAN_TYPES)
            ->where(function ($q) {
                $q->whereIn('rs.status', ['pending', 'in_progress'])
                    ->orWhere(function ($done) {
                        $done->where('rs.status', 'completed')->whereNotNull('rs.task_id')->whereExists(function ($task) {
                            $task->selectRaw('1')->from('task as t')->whereColumn('t.id', 'rs.task_id')->whereNull('t.deleted_at')
                                ->where(fn ($open) => $open->whereNull('t.status')->orWhere('t.status', '!=', 'COMPLETED'));
                        });
                    });
            })
            ->orderByDesc('rs.id')->limit(max(1, $limit))
            ->get(['rs.id', 'rs.run_id', 'rs.sub_institute_id', 'rs.step_node_key', 'rs.status', 'rs.assignee_user_id', 'rs.task_id', 'rs.completed_at', 'rs.completed_by']);

        $tasks = $steps->pluck('task_id')->filter()->unique()->values();
        $taskRows = $tasks->isEmpty() ? collect() : DB::table('task')->whereIn('id', $tasks)->get(['id', 'sub_institute_id', 'status', 'task_allocated_to', 'updated_by', 'updated_at', 'deleted_at'])->keyBy('id');
        $people = $steps->pluck('assignee_user_id')->filter()->unique()->values();
        $active = $people->isEmpty() ? [] : DB::table('tbluser')->whereIn('id', $people)->where('status', 1)->whereNull('deleted_at')->get(['id', 'sub_institute_id'])
            ->mapWithKeys(fn ($u) => [$u->id . ':' . $u->sub_institute_id => true])->all();

        foreach ($steps as $step) {
            $summary['examined']++;
            $task = $step->task_id ? ($taskRows[$step->task_id] ?? null) : null;
            $taskGone = $step->task_id && (! $task || $task->deleted_at !== null || (int) $task->sub_institute_id !== (int) $step->sub_institute_id);
            $open = in_array($step->status, ['pending', 'in_progress'], true);
            $found = null;

            if ($open) {
                if (! $step->task_id && $step->assignee_user_id) {
                    $found = 'task_missing';
                } elseif ($taskGone) {
                    $found = 'task_deleted';
                } elseif ($task && strtoupper((string) $task->status) === 'COMPLETED') {
                    $found = 'task_done_step_open';
                } elseif ($task && $step->assignee_user_id && (int) $task->task_allocated_to !== (int) $step->assignee_user_id) {
                    $found = 'assignee_mismatch';
                } elseif ($step->assignee_user_id && ! isset($active[$step->assignee_user_id . ':' . $step->sub_institute_id])) {
                    $found = 'assignee_not_active';
                }
            } elseif ($task && ! $taskGone && strtoupper((string) $task->status) !== 'COMPLETED') {
                $found = $task->updated_at !== null && $step->completed_at !== null && (string) $task->updated_at > (string) $step->completed_at ? 'task_reopened_step_done' : 'step_done_task_open';
            }

            if ($found === null) {
                continue;
            }

            $summary['drift']++;
            $summary['counts'][$found] = ($summary['counts'][$found] ?? 0) + 1;
            $fixed = false;
            if ($apply) {
                try {
                    $fixed = $this->putRight($found, $step, $task);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            $summary['fixed'] += $fixed ? 1 : 0;
            if (count($summary['findings']) < 100) {
                $summary['findings'][] = ['run_id' => (int) $step->run_id, 'run_step_id' => (int) $step->id, 'node' => $step->step_node_key, 'kind' => $found, 'fixed' => $fixed];
            }
        }

        return $summary;
    }

    /** Put one finding right. Returns whether anything was changed (a flag that was already raised is not a change). */
    private function putRight(string $kind, object $step, ?object $task): bool
    {
        $tenant = (int) $step->sub_institute_id;

        switch ($kind) {
            case 'task_done_step_open':
                $this->followTask($tenant, (int) $step->task_id, 'COMPLETED', (int) ($task->updated_by ?? 0));

                return DB::table('department_process_run_steps')->where('id', $step->id)->value('status') === 'completed';

            case 'task_reopened_step_done':
                $this->followTask($tenant, (int) $step->task_id, 'IN-PROGRESS', (int) ($task->updated_by ?? 0));

                return DB::table('department_process_run_steps')->where('id', $step->id)->value('status') === 'in_progress';

            case 'step_done_task_open':
                $by = (int) ($step->completed_by ?: $step->assignee_user_id);
                if ($by <= 0) {
                    return false;   // nobody to finish it as: task.updated_by is a foreign key to tbluser, so "0" cannot be written
                }
                $work = new RunWork();
                $work->completeAsPerson((int) $step->task_id, $tenant, $by);
                $work->flush($this->tasks(), $this->recorder());

                return true;

            case 'assignee_mismatch':
                $this->tasks()->reassign($tenant, (int) $step->task_id, (int) $step->assignee_user_id, (int) $step->assignee_user_id);

                return true;

            case 'task_missing':
                return DB::transaction(function () use ($step, $tenant) {
                    $run = $this->lockedRunOrNull($tenant, (int) $step->run_id);
                    $runStep = $run ? $this->stepRow((int) $run->id, (string) $step->step_node_key, $tenant) : null;
                    if (! $run || $run->status !== 'running' || ! $runStep || $runStep->task_id || ! $runStep->assignee_user_id || ! in_array($runStep->status, ['pending', 'in_progress'], true)) {
                        return false;
                    }
                    $work = new RunWork();
                    $made = $this->raiseTaskFor($run, $this->graphOf($run), (string) $runStep->step_node_key, (int) $runStep->id, (int) $runStep->assignee_user_id, $work);
                    $work->flush($this->tasks(), $this->recorder());

                    return $made !== null;
                });

            case 'task_deleted':
            case 'assignee_not_active':
                return DB::transaction(function () use ($step, $tenant, $kind) {
                    $run = $this->lockedRunOrNull($tenant, (int) $step->run_id);
                    $runStep = $run ? $this->stepRow((int) $run->id, (string) $step->step_node_key, $tenant) : null;
                    if (! $run || ! $runStep) {
                        return false;
                    }
                    $work = new RunWork();
                    $raised = $this->flagOnce($run, $runStep, $kind, ['step_node_key' => $runStep->step_node_key, 'assignee' => $runStep->assignee_user_id ? (int) $runStep->assignee_user_id : null], $work);
                    $work->flush($this->tasks(), $this->recorder());

                    return $raised;
                });
        }

        return false;
    }

    // ── moving a run along ──────────────────────────────────────────────────────────────────────

    /**
     * Complete a run step and say so. `$via` is where the completion came from (`task` when the person finished the task rather than the step).
     * An unassigned step is taken by whoever completes it.
     */
    private function finish(object $run, object $runStep, ?int $actor, ?string $outcome, ?string $notes, RunWork $work, ?string $via = null): void
    {
        $now = now();
        DB::table('department_process_run_steps')->where('id', $runStep->id)->update([
            'assignee_user_id' => $runStep->assignee_user_id ?: $actor,
            'status' => 'completed',
            'completed_at' => $now,
            'completed_by' => $actor,
            'outcome' => $outcome,
            'notes' => ($notes !== null && $notes !== '') ? $notes : $runStep->notes,
            'updated_at' => $now,
        ]);

        $payload = ['step_node_key' => $runStep->step_node_key, 'outcome' => $outcome] + ($via !== null ? ['via' => $via] : []);
        if ($via === 'task' && $runStep->assignee_user_id && (int) $runStep->assignee_user_id !== (int) $actor) {
            // Task Management decides who may change a task (the person it was given to, the person who gave it, an administrator); it asks for no reason. So that the history
            // never reads as if the step's person did it, the person it was for is written beside the person who did.
            $payload['for'] = (int) $runStep->assignee_user_id;
        }
        $this->emit($run, (int) $runStep->id, 'process.step.completed', $actor, $payload, $work);
    }

    /**
     * The task a step that has just been completed by a person must have: the one it already has, or (for a step finished without ever being taken, a role's) a fresh one for
     * the person who did it, so that their work is recorded where all work is. No bell: they have just done it. Null when it cannot be raised.
     */
    private function taskOfCompletedStep(object $run, ProcessGraph $graph, object $runStep, string $node, int $actor, RunWork $work): ?int
    {
        if ($runStep->task_id) {
            return (int) $runStep->task_id;
        }
        if (! in_array($graph->type($node), ProcessGraph::HUMAN_TYPES, true) || $runStep->assignee_user_id) {
            return null;   // a step that had somebody had its task raised when it started; one that could not be raised is `reconcile`'s to find
        }

        return $this->raiseTaskFor($run, $graph, $node, (int) $runStep->id, $actor, $work, false);
    }

    /**
     * Start every step the run has reached and that is now due to start, until nothing more is. Then record where the run stands: which steps are open, and whether it is
     * over (no step open and an End reached).
     *
     * @param  list<string>  $activated  filled with the steps that became the person's (or the clock's) turn
     * @param  list<string>  $completed  filled with the steps that finished by themselves on the way
     * @return string the run's status afterwards
     */
    private function advance(object $run, ProcessGraph $graph, ?int $actor, RunWork $work, array &$activated, array &$completed): string
    {
        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $ready = $graph->ready($this->reachedBy((int) $run->id));
            if ($ready === []) {
                break;
            }
            foreach ($ready as $key) {
                $this->activate($run, $graph, $key, $actor, $work, $activated, $completed);
            }
        }

        return $this->settle($run, $work);
    }

    /**
     * Reach one step: write its row, and either finish it at once (a step nobody does), leave it waiting for its time, give it to its person with a task, or leave it
     * waiting to be taken.
     *
     * @param  list<string>  $activated
     * @param  list<string>  $completed
     */
    private function activate(object $run, ProcessGraph $graph, string $key, ?int $actor, RunWork $work, array &$activated, array &$completed): void
    {
        $step = $graph->step($key);
        if ($step === null || $this->stepRow((int) $run->id, $key, (int) $run->sub_institute_id)) {
            return;   // never started twice, whatever arrives later
        }

        $type = $graph->type($key);
        $human = in_array($type, ProcessGraph::HUMAN_TYPES, true);
        $due = $this->tasks()->dueAt($step, $human);
        // A wait with no length is no wait: it would sit for ever, because the clock only looks at steps that have a due time.
        $auto = in_array($type, ProcessGraph::AUTO_TYPES, true) || ($type === 'wait_delay' && $due === null);
        $waiting = $type === 'wait_delay' && ! $auto;

        // A Notify step is done the moment it is reached, but it names the person to tell, so that person is found like any step's person.
        $notice = $type === 'notification';
        [$assignee, $refused, $refusedId] = ($auto && ! $notice) || $waiting ? [null, null, null] : $this->assignees()->resolve($run, $step, $actor);
        $status = $auto ? 'completed' : (($waiting || $assignee) ? 'in_progress' : 'pending');
        $now = now();

        $runStepId = (int) DB::table('department_process_run_steps')->insertGetId([
            'run_id' => $run->id,
            'sub_institute_id' => $run->sub_institute_id,
            'step_node_key' => $key,
            'step_title_snapshot' => mb_substr((string) $step['title'], 0, 191),
            'step_type_snapshot' => $type,
            'assignee_user_id' => $assignee,
            'status' => $status,
            'due_at' => $auto ? null : $due,
            'started_at' => ($auto || $waiting || $assignee) ? $now : null,
            'completed_at' => $auto ? $now : null,
            'completed_by' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->emit($run, $runStepId, 'process.step.activated', null, ['step_node_key' => $key], $work);

        if ($auto) {
            $this->emit($run, $runStepId, 'process.step.completed', null, ['step_node_key' => $key] + ($notice && $assignee ? ['told' => $assignee] : []), $work);
            $completed[] = $key;
            if ($notice) {
                $this->tell($run, $step, $assignee, $refused, $refusedId, $runStepId, $key, $work);
            }

            return;
        }

        $activated[] = $key;
        if ($refused !== null) {
            $this->emit($run, $runStepId, 'process.step.attention', null, ['step_node_key' => $key, 'reason' => $refused, 'assignee' => $refusedId], $work);   // the person who was refused, by id
        }
        if ($human && $assignee) {
            $this->raiseTaskFor($run, $graph, $key, $runStepId, $assignee, $work);
        }
    }

    /**
     * What a Notify step does: a notice in the bell of the person it names (the title is the step's, the body is its instructions, then the process it belongs to). Nothing is sent
     * outside the app. A person who left is told nothing and the history says why; a step that names nobody (an older process) tells nobody, as it always did.
     *
     * @param  array<string, mixed>  $step
     */
    private function tell(object $run, array $step, ?int $person, ?string $refused, ?int $refusedId, int $runStepId, string $key, RunWork $work): void
    {
        if ($person) {
            $words = trim(strip_tags((string) ($step['description'] ?? '')));
            $about = 'Process: ' . mb_substr((string) $run->name, 0, 150);
            $work->notice((int) $run->sub_institute_id, $person, mb_substr((string) $step['title'], 0, 200), mb_substr($words === '' ? $about : $words . "\n\n" . $about, 0, 1000));

            return;
        }
        if ($refused !== null) {
            $this->emit($run, $runStepId, 'process.step.attention', null, ['step_node_key' => $key, 'reason' => $refused, 'assignee' => $refusedId], $work);   // the person who was refused, by id
        }
    }

    /** Record where the run stands; a run with no step open and an End reached is over. */
    private function settle(object $run, RunWork $work): string
    {
        $rows = DB::table('department_process_run_steps')->where('run_id', $run->id)->orderBy('id')->get(['step_node_key', 'status', 'step_type_snapshot']);
        $open = $rows->filter(fn ($r) => ProcessGraph::isOpen($r->status))->pluck('step_node_key')->values()->all();
        $ended = $rows->contains(fn ($r) => $r->step_type_snapshot === 'end' && $r->status === 'completed');

        $update = ['current_step_node_keys' => json_encode($open), 'updated_at' => now()];
        $finished = $open === [] && $ended && $run->status === 'running';
        if ($finished) {
            $update += ['status' => 'completed', 'completed_at' => now()];
        }
        DB::table('department_process_runs')->where('id', $run->id)->update($update);

        if ($finished) {
            $this->emit($run, null, 'process.run.completed', null, [], $work);
            $run->status = 'completed';
        }

        return (string) $run->status;
    }

    /** Raise a step's task and write its id on the step. With no school year to put on it, nothing is raised and the step is flagged: never the calendar year. */
    private function raiseTaskFor(object $run, ProcessGraph $graph, string $key, int $runStepId, int $assignee, RunWork $work, bool $bell = true, ?int $replaces = null): ?int
    {
        $tenant = (int) $run->sub_institute_id;
        $syear = $work->syear ?? TenantSyear::for($tenant) ?? (trim((string) ($run->syear ?? '')) ?: null);
        if ($syear === null) {
            $runStep = $this->stepRow((int) $run->id, $key, $tenant);
            $this->flagOnce($run, $runStep, 'no_school_year', ['step_node_key' => $key], $work);

            return null;
        }

        $numbered = $graph->numberedSteps();
        $position = array_search($key, $numbered, true);
        $taskId = $this->tasks()->raise($run, (array) $graph->step($key), $runStepId, $assignee, (string) $syear, $position === false ? 1 : $position + 1, max(1, count($numbered)), $work, $bell, $replaces);
        DB::table('department_process_run_steps')->where('id', $runStepId)->update(['task_id' => $taskId, 'updated_at' => now()]);

        return $taskId;
    }

    // ── who may ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Does this step ask for a short note when it is done (the step drawer's "Ask for a short note")? The run page asks for it; this is what keeps the answer from being skipped
     * by a caller that does not ask. The task path (finishing the step's task in My Tasks) has no note to give and is not held to it.
     *
     * @param  array<string, mixed>  $step
     */
    private function asksForNote(array $step): bool
    {
        $config = $step['config'] ?? null;
        if (is_string($config)) {
            $config = json_decode($config, true);
        }

        return is_array($config) && ($config['evidence']['kind'] ?? null) === 'note';
    }

    /**
     * May this caller complete this step? Returns true when they are overriding (acting for somebody else, with a reason).
     *
     * @param  array<string, mixed>  $step
     */
    private function mayComplete(object $runStep, array $step, ProcessCaller $by, ?string $reason): bool
    {
        $assignee = (int) ($runStep->assignee_user_id ?? 0);

        if ($assignee > 0 && $assignee !== $by->userId) {
            $refusal = 'This step is assigned to somebody else.';
        } elseif ($assignee === 0 && ($step['assignee_type'] ?? null) === 'role'
            && ($required = (string) ($step['assignee_value'] ?? '')) !== '' && RoleKey::forUserId($by->userId) !== $required) {
            $refusal = 'Your role does not match who this step is for.';
        } else {
            return false;
        }

        if (! $by->canOverride()) {
            throw ProcessRefusal::forbidden($refusal);
        }
        if (trim((string) $reason) === '') {
            throw ProcessRefusal::invalid('Say why you are completing this step for somebody else.');
        }

        return true;
    }

    // ── reading ─────────────────────────────────────────────────────────────────────────────────

    /** The run row, locked for the rest of the transaction; a run of another organisation is not found. */
    protected function lockedRun(int $tenant, int $run): object
    {
        return $this->lockedRunOrNull($tenant, $run) ?? throw ProcessRefusal::notFound('Run not found');
    }

    protected function lockedRunOrNull(int $tenant, int $run): ?object
    {
        return DB::table('department_process_runs')->where('id', $run)->where('sub_institute_id', $tenant)->lockForUpdate()->first();
    }

    private function mustBeRunning(object $run): void
    {
        if ($run->status !== 'running') {
            throw ProcessRefusal::invalid('This run is no longer active.');
        }
    }

    /** The locked run, which must still be running. */
    private function openRun(int $tenant, int $run): object
    {
        $row = $this->lockedRun($tenant, $run);
        $this->mustBeRunning($row);

        return $row;
    }

    /** The run's row for a step that is waiting for somebody (or for its time). */
    private function openStep(object $run, string $node): object
    {
        $step = $this->stepRow((int) $run->id, $node, (int) $run->sub_institute_id);
        if (! $step || ! in_array($step->status, ['pending', 'in_progress'], true)) {
            throw ProcessRefusal::invalid('Step is not awaiting action');
        }

        return $step;
    }

    private function stepRow(int $runId, string $node, int $tenant): ?object
    {
        return DB::table('department_process_run_steps')->where('run_id', $runId)->where('step_node_key', $node)->where('sub_institute_id', $tenant)->first();
    }

    /** The pinned snapshot a run executes, never the live draft. A run whose version has gone is an empty graph, and nothing starts. */
    private function graphOf(object $run): ProcessGraph
    {
        $version = DB::table('department_process_versions')->where('process_id', $run->process_id)->where('version_number', $run->process_version)->first();
        $snapshot = $version ? (json_decode((string) $version->snapshot, true) ?: []) : [];

        return ProcessGraph::from((array) ($snapshot['steps'] ?? []), (array) ($snapshot['edges'] ?? []));
    }

    /** @return array<string, array{status: string, outcome: ?string}> the run's rows, by step */
    private function reachedBy(int $runId): array
    {
        $reached = [];
        foreach (DB::table('department_process_run_steps')->where('run_id', $runId)->get(['step_node_key', 'status', 'outcome']) as $row) {
            $reached[(string) $row->step_node_key] = ['status' => (string) $row->status, 'outcome' => $row->outcome];
        }

        return $reached;
    }

    /** The step a task belongs to, with its run's state; null for a task of no step (or a host without the process tables). */
    private function stepOfTask(int $tenant, int $taskId): ?object
    {
        try {
            return DB::table('department_process_run_steps as rs')
                ->join('department_process_runs as r', 'r.id', '=', 'rs.run_id')
                ->where('rs.task_id', $taskId)->where('rs.sub_institute_id', $tenant)->where('r.sub_institute_id', $tenant)
                ->orderByDesc('rs.id')
                ->first(['rs.id as step_id', 'rs.run_id', 'rs.step_node_key', 'rs.step_type_snapshot', 'rs.status as step_status', 'r.status as run_status']);
        } catch (QueryException $e) {
            if ($this->isMissingTable($e)) {
                return null;   // the task screens run on hosts that have no process tables: nothing to follow
            }

            throw $e;
        }
    }

    private function taskExists(int $tenant, int $taskId): bool
    {
        return DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->exists();
    }

    /** The run a start key already belongs to, if any. Protected so a test can make two starts race. */
    protected function runStartedWith(int $tenant, string $key): ?object
    {
        return DB::table('department_process_runs')->where('sub_institute_id', $tenant)->where('start_key', $key)->first(['id', 'process_id']);
    }

    private function sameProcessOrRefuse(object $first, object $process): int
    {
        if ((int) $first->process_id !== (int) $process->id) {
            throw ProcessRefusal::invalid('That start key was already used to start a different process.');
        }

        return (int) $first->id;
    }

    // ── the school year ─────────────────────────────────────────────────────────────────────────

    /** The year a request named, if it is one of this organisation's own school years; anything else is ignored. */
    private function usableYear(int $tenant, ?string $hint): ?string
    {
        $hint = trim((string) $hint);
        if ($hint === '' || mb_strlen($hint) > 10) {
            return null;
        }

        try {
            return DB::table('academic_year')->where('sub_institute_id', $tenant)->where('syear', $hint)->whereNull('deleted_at')->exists() ? $hint : null;
        } catch (\Throwable) {
            return null;
        }
    }

    // ── history ─────────────────────────────────────────────────────────────────────────────────

    /**
     * One transition, written twice on purpose: a row in the run's own timeline (inside the transaction: it is part of the state, and what the run screen reads) and a line in
     * the event store (after the commit: the organisation-wide history other features read, which must never undo a step). The two carry the same payload, and this is the
     * only place either is written (`flagDueSoon` comes through here too), so the facts below cannot be forgotten by one caller.
     *
     * EVERY payload says what the thing was called WHEN IT HAPPENED: the process (`process_id`, `process_name`), the run (`run_id`, `run_name`) and, when a step is involved,
     * the step (`step_node_key`, `step_title` cut at 120 characters). The event store is append-only and the Audit Log writes its sentences from the payload, so a later rename
     * must not change what history says. Whatever keys the caller put in stay as they were. People appear only as ids (the actor in its own column, `from`, `to`,
     * `was_assigned_to`, `assignee`): never a name, an address or a number a person could be reached on.
     *
     * @param  array<string, mixed>  $payload
     */
    private function emit(object $run, ?int $runStepId, string $type, ?int $actor, array $payload, RunWork $work): void
    {
        $payload = $this->withFacts($run, $runStepId, $payload, $work);

        DB::table('department_process_run_events')->insert([
            'run_id' => $run->id, 'run_step_id' => $runStepId, 'sub_institute_id' => $run->sub_institute_id,
            'event_type' => $type, 'actor_user_id' => $actor, 'payload' => json_encode($payload), 'created_at' => now(),
        ]);
        $work->event($type, (int) $run->sub_institute_id, (int) $run->id, $actor, $payload);
    }

    /**
     * The caller's payload plus the facts every payload carries (see `emit`). The caller's keys win: a payload that already said `step_node_key` keeps what it said.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withFacts(object $run, ?int $runStepId, array $payload, RunWork $work): array
    {
        $processId = (int) $run->process_id;
        $processName = $work->processName($processId, fn () => $this->nameOfProcess($run));
        $facts = [
            'process_id' => $processId,
            'process_name' => $processName,
            'run_id' => (int) $run->id,
            'run_name' => trim((string) ($run->name ?? '')) !== '' ? (string) $run->name : $processName,
        ];

        $step = $runStepId === null ? null : $work->step($runStepId, function () use ($runStepId) {
            $row = DB::table('department_process_run_steps')->where('id', $runStepId)->first(['step_node_key', 'step_title_snapshot', 'assignee_user_id']);

            return $row ? [
                'node' => (string) $row->step_node_key,
                'title' => mb_substr((string) $row->step_title_snapshot, 0, 120),
                'assignee' => $row->assignee_user_id ? (int) $row->assignee_user_id : null,
            ] : null;
        });
        if ($step !== null) {
            $facts['step_title'] = $step['title'];
            $facts['step_node_key'] = $step['node'];
            if ($step['assignee'] !== null) {
                $facts['assignee_id'] = $step['assignee'];   // the person's id and nothing else: the Audit Log looks the name up when it writes its sentence
            }
        }

        return $this->withoutAddresses($payload + $facts);
    }

    /** The process's name now; if the process has gone, the name its pinned version was published under. */
    private function nameOfProcess(object $run): string
    {
        $name = DB::table('department_processes')->where('id', $run->process_id)->value('name');
        if ($name !== null) {
            return (string) $name;
        }

        $snapshot = DB::table('department_process_versions')->where('process_id', $run->process_id)->where('version_number', $run->process_version)->value('snapshot');

        return (string) (json_decode((string) $snapshot, true)['name'] ?? '');
    }

    /**
     * An append-only store must never hold an e-mail address or a phone number somebody typed into a "why". Any word with an @ in it is replaced, in every text of the
     * payload; and in a `reason` (the one text a person writes freely) a run of digits that looks like a phone number is too, and the text is cut at 200 characters.
     * Machine reasons (`no_school_year`, `sla_elapsed`, ...) and ids pass through untouched.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withoutAddresses(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = $this->withoutAddresses($value);

                continue;
            }
            if (! is_string($value)) {
                continue;
            }

            $value = preg_replace('/\S*@\S*/u', '[address removed]', $value) ?? $value;
            if ($key === 'reason') {
                $value = mb_substr(preg_replace('/\+?\d[\d\s().-]{5,}\d/', '[number removed]', $value) ?? $value, 0, 200);
            }
            $payload[$key] = $value;
        }

        return $payload;
    }

    /**
     * Flag a step for the process owner (`process.step.attention`), once per reason. Returns whether a flag was raised now.
     *
     * @param  array<string, mixed>  $payload
     */
    private function flagOnce(object $run, ?object $runStep, string $reason, array $payload, RunWork $work): bool
    {
        $stepId = $runStep ? (int) $runStep->id : null;
        $already = DB::table('department_process_run_events')->where('run_id', $run->id)->where('run_step_id', $stepId)
            ->where('event_type', 'process.step.attention')->where('payload', 'like', '%"reason":"' . $reason . '"%')->exists();
        if ($already) {
            return false;
        }

        $this->emit($run, $stepId, 'process.step.attention', null, ['reason' => $reason] + $payload, $work);

        return true;
    }

    // ── plumbing ────────────────────────────────────────────────────────────────────────────────

    private function tasks(): ProcessTasks
    {
        return $this->tasks ??= app(ProcessTasks::class);
    }

    private function assignees(): AssigneeResolver
    {
        return $this->assignees ??= app(AssigneeResolver::class);
    }

    /** Resolved when used, not kept: a test (or a deploy) may bind another recorder after the engine was made. */
    private function recorder(): EventRecorder
    {
        return app(EventRecorder::class);
    }

    private function hasColumn(string $table, string $column): bool
    {
        return $this->columns["{$table}.{$column}"] ??= Schema::hasColumn($table, $column);
    }

    private function isDuplicateKey(QueryException $e): bool
    {
        return in_array((string) ($e->errorInfo[0] ?? ''), ['23000', '23505'], true) || str_contains(strtolower($e->getMessage()), 'unique constraint');
    }

    private function isMissingTable(QueryException $e): bool
    {
        return (string) ($e->errorInfo[0] ?? '') === '42S02' || str_contains(strtolower($e->getMessage()), 'no such table');
    }
}
