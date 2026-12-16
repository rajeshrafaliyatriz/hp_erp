<?php

namespace App\Services\TaskManagement;

use App\Support\TaskManagement\ApiTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * THE ONE WRITER OF A TASK'S SCHEDULE WINDOW (Docs/support-projects/CONTRACT.md D5, D10, D11): the logic of `PUT /task-management/workspace/{id}/schedule`, moved out of
 * TaskScheduleController so the batch route ("Move dependents") runs exactly the same code. Nothing is copied: the controller and the batch controller are thin.
 *
 * TWO KINDS OF REQUEST, one rule for which is which. A request with NEITHER `expected` NOR `via` is the old route, byte for byte: the Task Calendar's drag sends exactly that, and a
 * characterisation test (tests/Feature/SupportProjects/ScheduleRouteCharacterisationTest.php) pins its answer, its stored row and its event. A request that carries either is a
 * versioned one (the Gantt) and gets the additions, all optional:
 *
 *   expected {planned_start_date, due_date}  compare-and-set on the DATE VALUES. `task.updated_at` is a one-second timestamp (SP-11): two writes in the same second cannot be told
 *                                            apart by it, two writes of the same date values can. The row is read under a lock (SELECT ... FOR UPDATE in a transaction) and compared,
 *                                            then written; a mismatch writes nothing and answers 409 `schedule_changed` with the current dates and who changed them. (An UPDATE whose
 *                                            affected-row count decided would call a harmless repeat a conflict: MariaDB reports 0 affected rows for an UPDATE that changes nothing.)
 *   via      "gantt" | "calendar" | ...      recorded in the audit event; when present the dates must be strict `YYYY-MM-DD` (an ISO string ending in Z lands a day early east of
 *                                            Greenwich, SP-10: 422), and a COMPLETED task is refused ("Reopen it first").
 *   the pair the task will have afterwards must have start <= due, read against the STORED date when the request names only one of them (a start moved past a stored due date: 422).
 *   the audit event gains the AFTER values (task_date, planned_start_date) and `via`; a batch adds a shared batch id.
 *   include=dependencies                     the derived state of the moved task's edges comes back in the same answer, so the screen can show a violation at once.
 *
 * The refusals are the ones the old route always had, in the same order and with the same sentences: validation, task not found (404), the person's authority over the task (403), an
 * ongoing responsibility, a date the source record owns. A date move never rewrites another task, and never sends a message: the reminder of the task is carried to the new day, as it
 * always was.
 */
final class TaskScheduleService
{
    public const CODE_CHANGED = 'schedule_changed';

    public function __construct(
        private readonly TaskAuditService $audit,
        private readonly CalendarReminderService $reminders,
    ) {
    }

    /**
     * Validate, check, write and answer for ONE task.
     *
     * @param  array{user_id:int, sub_institute_id:int, syear:string}  $context
     * @param  array<string,mixed>  $input  the request's fields; a key that is present means "change this", even when its value is null
     * @return array{ok:bool, status:int, message:string, data?:array<string,mixed>, errors?:array<string,mixed>, extra?:array<string,mixed>}
     */
    public function update(array $context, int $taskId, array $input, ?string $batchId = null): array
    {
        $plan = $this->plan($context, $taskId, $input);
        if (! $plan['ok']) {
            return $plan;
        }

        return $this->commit($context, $plan, $batchId);
    }

    /**
     * ALL OR NOTHING: the moves of a batch ("Move dependents"). Every move is checked first and every refusal is reported (per item, with its reason); nothing is written unless EVERY
     * move passes. Then they are written in ONE transaction, each one re-checked under its row lock, and a failure at that stage (somebody moved a task between the check and the write)
     * rolls every row and every event back.
     *
     * @param  array{user_id:int, sub_institute_id:int, syear:string}  $context
     * @param  list<array<string,mixed>>  $moves  each: task_id, planned_start_date?, due_date?, expected?
     * @return array{ok:bool, status:int, message:string, data?:array<string,mixed>, extra?:array<string,mixed>}
     */
    public function batch(array $context, ?string $via, array $moves): array
    {
        $batchId = (string) \Illuminate\Support\Str::uuid();
        $results = [];
        $plans = [];
        $seen = [];

        foreach ($moves as $index => $move) {
            $taskId = (int) ($move['task_id'] ?? 0);
            $row = ['index' => $index, 'task_id' => (string) $taskId];

            if ($taskId <= 0) {
                $results[] = $row + ['ok' => false, 'moved' => false, 'status' => 422, 'code' => 'validation', 'message' => 'A move must name a task.'];
                continue;
            }
            if (isset($seen[$taskId])) {
                $results[] = $row + ['ok' => false, 'moved' => false, 'status' => 422, 'code' => 'validation', 'message' => 'This task is in the batch twice.'];
                continue;
            }
            $seen[$taskId] = true;

            // A batch moves DATES (the "Move dependents" preview): never hours, never a time of day.
            $input = array_intersect_key($move, array_flip(['planned_start_date', 'due_date', 'expected']));
            if ($via !== null) {
                $input['via'] = $via;
            }

            $plan = $this->plan($context, $taskId, $input);
            if (! $plan['ok']) {
                $results[] = $row + ['ok' => false, 'moved' => false, 'status' => $plan['status'], 'code' => $plan['extra']['code'] ?? $this->codeOf($plan['status']), 'message' => $plan['message']]
                    + (isset($plan['extra']['current']) ? ['current' => $plan['extra']['current']] : []);
                continue;
            }

            $plans[$index] = $plan;
            $results[] = $row + ['ok' => true, 'moved' => false];
        }

        if (count($plans) !== count($moves)) {
            return $this->batchRefusal($results, count($moves));
        }

        try {
            DB::transaction(function () use ($context, $plans, $batchId, &$results) {
                foreach ($plans as $index => $plan) {
                    $outcome = $this->commit($context, $plan, $batchId);
                    if (! $outcome['ok']) {
                        $results[$index] = ['index' => $index, 'task_id' => (string) $plan['task_id'], 'ok' => false, 'moved' => false, 'status' => $outcome['status'],
                            'code' => $outcome['extra']['code'] ?? $this->codeOf($outcome['status']), 'message' => $outcome['message']]
                            + (isset($outcome['extra']['current']) ? ['current' => $outcome['extra']['current']] : []);
                        throw new BatchRefused();
                    }
                    $results[$index] = ['index' => $index, 'task_id' => (string) $plan['task_id'], 'ok' => true, 'moved' => true, 'schedule' => $outcome['data']['schedule']];
                }
            });
        } catch (BatchRefused) {
            // Everything this transaction wrote is gone, the events included; say who stopped it and that the rest were not moved.
            foreach ($results as $index => $result) {
                if (($result['ok'] ?? false) === true) {
                    $results[$index] = ['index' => $index, 'task_id' => $result['task_id'], 'ok' => false, 'moved' => false, 'status' => 409, 'code' => 'rolled_back', 'message' => 'Not moved: another task of the batch could not be moved.'];
                }
            }

            return $this->batchRefusal($results, count($moves));
        }

        return [
            'ok' => true, 'status' => 200,
            'message' => count($moves) === 1 ? '1 task moved.' : count($moves) . ' tasks moved.',
            'data' => ['batch_id' => $batchId, 'results' => array_values($results)],
        ];
    }

    // ── the checks, in the order the old route made them ─────────────────────────────────────────────────────────────────────────────────

    /**
     * Everything that can refuse a move, WITHOUT writing: validation (422), the task (404), the person's authority (403), an ongoing responsibility (422), a date the source owns (422),
     * and, for a versioned request, a completed task (422) and a pair of dates that contradict each other (422).
     *
     * @return array<string,mixed> a refusal (ok = false) or the plan commit() carries out
     */
    private function plan(array $context, int $taskId, array $input): array
    {
        $via = $this->via($input);
        $versioned = $via !== null || ($input['expected'] ?? null) !== null;

        $validator = Validator::make($input, $this->rules($via !== null))->after(function ($validator) use ($input) {
            $expected = $input['expected'] ?? null;
            if (is_array($expected) && (! array_key_exists('planned_start_date', $expected) || ! array_key_exists('due_date', $expected))) {
                $validator->errors()->add('expected', 'The version must carry both planned_start_date and due_date.');
            }
        });
        if ($validator->fails()) {
            return $this->refusal(422, $validator->errors()->first(), $validator->errors()->toArray());
        }

        $task = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $context['sub_institute_id'])->whereNull('deleted_at')->first();
        if (! $task) {
            return $this->refusal(404, 'Task not found.');
        }

        // `task.update` is held by every employee: only the task's own people (or a privileged user, or the person who runs a project that holds it) may re-date it.
        if (! TaskEditAccess::can((int) $context['user_id'], $task)) {
            return $this->refusal(403, 'You can change a task only if it is yours, you gave it, or you created it.');
        }

        $changesDates = array_key_exists('planned_start_date', $input) || array_key_exists('due_date', $input);

        // A completed task is not re-planned from the Gantt: reopen it first (a versioned request only; the Calendar never asked).
        if ($via !== null && $changesDates && strtoupper(trim((string) $task->status)) === 'COMPLETED') {
            return $this->refusal(422, 'This task is completed. Reopen it first.');
        }

        $linked = app(LinkedTaskService::class);
        $dating = array_filter([$input['planned_start_date'] ?? null, $input['due_date'] ?? null], fn ($v) => $v !== null && $v !== '');
        if ($dating !== []) {
            // An ongoing responsibility has no date; a start date alone would draw it on the calendar as a one-day task.
            $dateRefusal = $linked->ongoingRefusal($context['sub_institute_id'], $taskId, 'date');
            if ($dateRefusal !== null) {
                return $this->refusal(422, $dateRefusal);
            }
        }

        // The record owns the date (and a calendar event owns its time of day) where it has a real one: an edit here would be written back.
        $owned = [];
        if (array_key_exists('due_date', $input)) {
            $owned['task_date'] = $input['due_date'];
        }
        foreach (['time_start', 'time_end'] as $column) {
            if (array_key_exists($column, $input)) {
                $owned[$column] = $input[$column] ?: null;
            }
        }
        $ownedRefusal = $linked->sourceOwnedRefusal($context['sub_institute_id'], $taskId, $owned);
        if ($ownedRefusal !== null) {
            return $this->refusal(422, $ownedRefusal);
        }

        // A stale version is refused before anything else is judged about the dates (they are not the dates the person was looking at). commit() asks again under a row lock,
        // because somebody can still get in between this read and the write.
        if (is_array($input['expected'] ?? null) && ! $this->matches($task, $input['expected'])) {
            return $this->conflict($task);
        }

        // The pair the task will have AFTERWARDS, read against the stored date when the request names one of the two (a start moved past a stored due date). The old route compared
        // only what one request carried; a versioned request compares the result.
        if ($versioned && $changesDates) {
            $start = array_key_exists('planned_start_date', $input) ? $input['planned_start_date'] : $task->planned_start_date;
            $due = array_key_exists('due_date', $input) ? $input['due_date'] : $task->task_date;
            if ($start !== null && $start !== '' && $due !== null && $due !== '' && substr((string) $start, 0, 10) > substr((string) $due, 0, 10)) {
                $field = array_key_exists('due_date', $input) ? 'due_date' : 'planned_start_date';

                return $this->refusal(422, 'The start date cannot be after the due date.', [$field => ['The start date cannot be after the due date.']]);
            }
        }

        return [
            'ok' => true, 'status' => 200, 'message' => '', 'task_id' => $taskId, 'task' => $task, 'input' => $input,
            'via' => $via, 'versioned' => $versioned, 'expected' => is_array($input['expected'] ?? null) ? $input['expected'] : null,
        ];
    }

    /**
     * Write what plan() passed. A versioned request with `expected` reads the row under a lock and compares first (409 on a mismatch); the old route writes as it always did.
     *
     * @param  array<string,mixed>  $plan
     * @return array{ok:bool, status:int, message:string, data?:array<string,mixed>, errors?:array<string,mixed>, extra?:array<string,mixed>}
     */
    private function commit(array $context, array $plan, ?string $batchId): array
    {
        $taskId = (int) $plan['task_id'];
        $input = $plan['input'];
        $before = $plan['task'];

        // Only the fields actually sent change; absent keys keep their values.
        $update = ['updated_by' => $context['user_id'], 'updated_at' => now()];
        if (array_key_exists('planned_start_date', $input)) {
            $update['planned_start_date'] = $input['planned_start_date'];
        }
        if (array_key_exists('due_date', $input)) {
            $update['task_date'] = $input['due_date'];
        }
        foreach (['estimated_hours', 'remaining_hours'] as $column) {
            if (array_key_exists($column, $input)) {
                $update[$column] = $input[$column];
            }
        }
        foreach (['time_start', 'time_end'] as $column) {
            if (array_key_exists($column, $input)) {
                $update[$column] = $input[$column] ?: null;
            }
        }

        if ($plan['expected'] === null) {
            DB::table('task')->where('id', $taskId)->update($update);
        } else {
            $locked = DB::transaction(function () use ($taskId, $plan, $update) {
                $row = DB::table('task')->where('id', $taskId)->lockForUpdate()->first();
                if (! $this->matches($row, $plan['expected'])) {
                    return ['conflict' => $row];
                }
                DB::table('task')->where('id', $taskId)->update($update);

                return ['row' => $row];
            });

            if (isset($locked['conflict'])) {
                return $this->conflict($locked['conflict']);
            }
            $before = $locked['row'];
        }

        // A due-date move must carry any reminder set on this task forward with it - otherwise a reminder fires against the date the task USED to be due on.
        if (array_key_exists('due_date', $input)) {
            $this->reminders->recomputeForEntry('TASK', $taskId, $input['due_date'] . ' 23:59:59');
        }

        $fresh = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $context['sub_institute_id'])->whereNull('deleted_at')->first();

        // Moving a due date is the change people most often need to trace. The old route snapshotted only the previous schedule; a versioned request also records what it became.
        $detail = 'planned_start ' . ($before->planned_start_date ?? '-') . ', due ' . ($before->task_date ?? '-') . ', estimated ' . ($before->estimated_hours ?? '-') . 'h';
        $beforeSnapshot = ['sub_institute_id' => $context['sub_institute_id'], 'task_date' => $before->task_date, 'detail' => $detail];
        $after = [];
        if ($plan['versioned']) {
            $beforeSnapshot['planned_start_date'] = $before->planned_start_date;
            $beforeSnapshot['detail'] = $detail . ($plan['via'] !== null ? ', via ' . $plan['via'] : '') . ($batchId !== null ? ', batch ' . $batchId : '');
            $after = ['task_date' => $fresh->task_date, 'planned_start_date' => $fresh->planned_start_date, 'via' => $plan['via'], 'batch_id' => $batchId];
        }
        $this->audit->taskChanged($taskId, 'schedule_updated', $beforeSnapshot, (int) $context['user_id'], $after);

        $data = ['schedule' => $this->resource($fresh)];
        if (str_contains(',' . str_replace(' ', '', (string) ($input['include'] ?? '')) . ',', ',dependencies,')) {
            $data['dependencies'] = $this->dependenciesOf($context, $taskId);
        }

        return ['ok' => true, 'status' => 200, 'message' => 'Schedule updated.', 'data' => $data];
    }

    // ── pieces ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    private function rules(bool $strictDates): array
    {
        $rules = [
            'planned_start_date' => 'nullable|date',
            'due_date' => 'nullable|date|after_or_equal:planned_start_date',
            'estimated_hours' => 'nullable|numeric|min:0|max:10000',
            'remaining_hours' => 'nullable|numeric|min:0|max:10000',
            'time_start' => 'nullable|date_format:H:i',
            'time_end' => 'nullable|date_format:H:i|after:time_start',
            'via' => ['nullable', 'string', 'max:20', 'regex:/^[a-z][a-z_]*$/'],
            'expected' => 'nullable|array',
            'expected.planned_start_date' => 'nullable|date_format:Y-m-d',
            'expected.due_date' => 'nullable|date_format:Y-m-d',
            'include' => 'nullable|string|max:100',
        ];

        if ($strictDates) {
            // A date is a calendar day: no time, no zone. The pair is compared by plan() with its own sentence.
            $rules['planned_start_date'] = 'nullable|date_format:Y-m-d';
            $rules['due_date'] = 'nullable|date_format:Y-m-d';
        }

        return $rules;
    }

    private function via(array $input): ?string
    {
        $via = $input['via'] ?? null;

        return is_string($via) && trim($via) !== '' ? trim($via) : null;
    }

    /** Do the stored dates equal what the caller read? A null on either side matches only a null. */
    private function matches(?object $row, array $expected): bool
    {
        if (! $row) {
            return false;
        }

        $same = fn ($stored, $given) => ($stored === null || $stored === '') ? ($given === null || $given === '') : (substr((string) $stored, 0, 10) === substr((string) $given, 0, 10));

        return $same($row->planned_start_date, $expected['planned_start_date'] ?? null) && $same($row->task_date, $expected['due_date'] ?? null);
    }

    /** @return array{ok:bool, status:int, message:string, extra:array<string,mixed>} */
    private function conflict(object $row): array
    {
        $who = $row->updated_by ? trim((string) DB::table('tbluser')->where('id', $row->updated_by)->selectRaw("TRIM(CONCAT_WS(' ', first_name, middle_name, last_name)) as n")->value('n')) : '';

        return [
            'ok' => false, 'status' => 409,
            'message' => ($who !== '' ? $who : 'Someone') . ' changed the dates of this task while you were working on it.',
            'extra' => [
                'code' => self::CODE_CHANGED,
                'current' => [
                    'planned_start_date' => $row->planned_start_date,
                    'due_date' => $row->task_date,
                    'updated_by_name' => $who !== '' ? $who : null,
                    'updated_at' => ApiTime::iso($row->updated_at),
                ],
            ],
        ];
    }

    /** @return array{ok:bool, status:int, message:string, errors?:array<string,mixed>} */
    private function refusal(int $status, string $message, ?array $errors = null): array
    {
        return ['ok' => false, 'status' => $status, 'message' => $message] + ($errors !== null ? ['errors' => $errors] : []);
    }

    private function codeOf(int $status): string
    {
        return match ($status) {
            403 => 'forbidden',
            404 => 'not_found',
            409 => self::CODE_CHANGED,
            default => 'refused',
        };
    }

    /**
     * @param  list<array<string,mixed>>  $results
     * @return array{ok:bool, status:int, message:string, data:array<string,mixed>, extra:array<string,mixed>}
     */
    private function batchRefusal(array $results, int $count): array
    {
        $failed = count(array_filter($results, fn ($r) => ($r['ok'] ?? false) !== true));
        $stale = (bool) array_filter($results, fn ($r) => ($r['code'] ?? '') === self::CODE_CHANGED);

        return [
            'ok' => false,
            'status' => $stale ? 409 : 422,
            'message' => 'Nothing was moved: ' . $failed . ' of ' . $count . ' could not be.',
            'data' => ['results' => array_values($results)],
            'extra' => ['code' => 'batch_refused', 'results' => array_values($results)],
        ];
    }

    /** @return array<string,mixed> */
    public function resource(object $task): array
    {
        return [
            'task_id' => (string) $task->id,
            'planned_start_date' => $task->planned_start_date,
            'due_date' => $task->task_date,
            'time_start' => $task->time_start,
            'time_end' => $task->time_end,
            'estimated_hours' => $task->estimated_hours !== null ? (float) $task->estimated_hours : null,
            'actual_hours' => $task->actual_hours !== null ? (float) $task->actual_hours : null,
            'remaining_hours' => $task->remaining_hours !== null ? (float) $task->remaining_hours : null,
        ];
    }

    /**
     * The edges of ONE task, with the state each is in NOW (after the move), for `include=dependencies`. An edge of a Support Project the person may not see is left out.
     *
     * @return list<array<string,mixed>>
     */
    private function dependenciesOf(array $context, int $taskId): array
    {
        $query = DB::table('task_management_dependencies as d')
            ->join('task as p', 'p.id', '=', 'd.predecessor_task_id')
            ->join('task as s', 's.id', '=', 'd.successor_task_id')
            ->where('d.sub_institute_id', $context['sub_institute_id'])->where('d.syear', $context['syear'])
            ->whereNull('p.deleted_at')->whereNull('s.deleted_at')
            ->where(fn ($q) => $q->where('d.predecessor_task_id', $taskId)->orWhere('d.successor_task_id', $taskId))
            ->orderBy('d.id');
        ProjectVisibility::for((int) $context['user_id'], (int) $context['sub_institute_id'])->whereNoneHidden($query, ['d.project_id']);

        return $query->get([
            'd.id', 'd.dependency_type', 'd.lag_days', 'd.predecessor_task_id', 'd.successor_task_id',
            'p.planned_start_date as ps', 'p.task_date as pd', 's.planned_start_date as ss', 's.task_date as sd',
        ])->map(function ($row) {
            $schedule = DependencyScheduleRules::schedule($row->dependency_type, (int) $row->lag_days, $row->ps, $row->pd, $row->ss, $row->sd);

            return [
                'id' => (string) $row->id, 'type' => $schedule['type'], 'lag_days' => (int) $row->lag_days,
                'predecessor' => (string) $row->predecessor_task_id, 'successor' => (string) $row->successor_task_id,
                'state' => DependencyScheduleRules::state($row->dependency_type, (int) $row->lag_days, $row->ps, $row->pd, $row->ss, $row->sd),
                'implied_date' => $schedule['implied_date'],
            ];
        })->all();
    }
}

/** Thrown inside the batch transaction to roll everything back; never leaves this file. */
final class BatchRefused extends \RuntimeException
{
}
