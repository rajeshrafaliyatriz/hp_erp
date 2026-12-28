<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Api\TaskManagement\Concerns\ResolvesTaskContext;
use App\Http\Controllers\Controller;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskAuditService;
use App\Support\SubjectAuthority;
use App\Support\TaskManagement\ApiTime;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Start/stop time tracking against a task. One open timer per user per task;
 * stopping writes the duration and rolls it up into task.actual_hours.
 *
 * WHO MAY DO WHAT (Chain C2 / W8, 25 Dec 2026). The routes only ask for a token, so the rules live here:
 *
 *   index   anyone who may open the task in My Tasks: its assignee, the person who gave it, the assignee's direct manager, anyone when it is on a project, and a
 *           TASK_PRIVILEGED viewer (the rule of MyTasksController::show, plus LinkedTaskService::visibleToSql for a task that stands for a CRM record or a ticket).
 *           The list names the people who worked on the task, so it is not for the whole organisation. Anyone else gets 404, the answer a task they cannot open gets.
 *   start   the assignee, or a TASK_PRIVILEGED person (the ability the task middleware calls privileged). Not on a completed task: reopen it first.
 *   stop    the same people, and anyone who has a timer of their own running on the task: it was started while they were allowed to, and refusing the stop now
 *           (the task was handed to somebody else in the meantime) would leave it running for good. Nobody stops somebody else's timer.
 */
class TaskTimeTrackingController extends Controller
{
    use ResolvesTaskContext;

    public function __construct(private readonly TaskAuditService $taskAudit)
    {
    }

    public function index(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        if ($this->taskInCircle($context, $id) === null) {
            return $this->fail('Task not found.', 404);
        }

        $tenant = (int) $context['sub_institute_id'];

        $rows = DB::table('task_management_time_entries as e')
            ->leftJoin('tbluser as u', function ($join) use ($tenant) {
                $join->on('u.id', '=', 'e.user_id')->where('u.sub_institute_id', $tenant);
            })
            ->where('e.task_id', $id)
            ->where('e.sub_institute_id', $tenant)
            ->orderByDesc('e.id')
            ->limit(100)
            ->selectRaw("e.id, e.user_id, e.started_at, e.ended_at, e.minutes,
                TRIM(CONCAT_WS(' ', u.first_name, u.middle_name, u.last_name)) as user_name")
            ->get()
            ->map(fn ($row) => [
                'id' => (string) $row->id,
                'user_id' => (string) $row->user_id,
                'user' => $row->user_name ?: null,
                // With its offset ("2026-12-25T10:00:00+00:00"): a bare "2026-12-25 10:00:00" is read in the browser's own zone, and a running clock would be hours out.
                'started_at' => ApiTime::iso($row->started_at),
                'ended_at' => ApiTime::iso($row->ended_at),
                'minutes' => $row->minutes !== null ? (int) $row->minutes : null,
                'running' => $row->ended_at === null,
            ]);

        // The total is of EVERY entry of the task, not of the 100 newest that are listed.
        $total = (int) DB::table('task_management_time_entries')
            ->where('task_id', $id)
            ->where('sub_institute_id', $tenant)
            ->sum('minutes');

        // The caller's own running timer, asked for on its own so it is found however many newer entries the list holds.
        $mine = $this->openEntry($id, $tenant, (int) $context['user_id']);

        return $this->ok('Time entries retrieved successfully.', [
            'entries' => $rows->all(),
            'total_minutes' => $total,
            'running' => $mine ? ['id' => (string) $mine->id, 'started_at' => ApiTime::iso($mine->started_at)] : null,
        ]);
    }

    public function start(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $userId = (int) $context['user_id'];
        $tenant = (int) $context['sub_institute_id'];

        $task = $this->taskInCircle($context, $id);
        if ($task === null) {
            return $this->fail('Task not found.', 404);
        }

        if (!$this->mayTrack($task, $userId)) {
            return $this->fail('Only the person this task is assigned to can track time on it.', 403);
        }

        if (strtoupper(trim((string) $task->status)) === 'COMPLETED') {
            return $this->fail('This task is completed. Reopen it to track more time.', 422);
        }

        $startedAt = now();

        $entryId = DB::transaction(function () use ($id, $tenant, $userId, $startedAt) {
            // The task row is locked first, so two presses of Start line up one behind the other: the second finds the timer the first opened and is refused,
            // instead of both opening one (and Stop closing only the newest of them).
            DB::table('task')->where('id', $id)->where('sub_institute_id', $tenant)->lockForUpdate()->value('id');

            if ($this->openEntry($id, $tenant, $userId) !== null) {
                return null;
            }

            return DB::table('task_management_time_entries')->insertGetId([
                'sub_institute_id' => $tenant,
                'task_id' => $id,
                'user_id' => $userId,
                'started_at' => $startedAt,
                'created_at' => $startedAt,
            ]);
        });

        if ($entryId === null) {
            return $this->fail('A timer is already running on this task.', 409);
        }

        $this->taskAudit->taskChanged($id, 'timer_started', [
            'sub_institute_id' => $tenant,
        ], $userId);

        return $this->ok('Timer started.', ['id' => (string) $entryId, 'started_at' => ApiTime::iso($startedAt)], 201);
    }

    public function stop(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $userId = (int) $context['user_id'];
        $tenant = (int) $context['sub_institute_id'];

        $entry = $this->openEntry($id, $tenant, $userId);

        if ($entry === null) {
            // Nothing of theirs to stop: the answer says why, once the task is known to be in this organisation.
            $task = DB::table('task')
                ->where('id', $id)
                ->where('sub_institute_id', $tenant)
                ->whereNull('deleted_at')
                ->first(['id', 'task_allocated_to']);

            if (!$task) {
                return $this->fail('Task not found.', 404);
            }

            return $this->mayTrack($task, $userId)
                ? $this->fail('No running timer on this task.', 404)
                : $this->fail('Only the person this task is assigned to can track time on it.', 403);
        }

        $endedAt = now();
        // Whole minutes, the nearest one, and at least one: Carbon 3 answers a float.
        $minutes = max(1, (int) round(Carbon::parse($entry->started_at)->diffInSeconds($endedAt) / 60));

        DB::beginTransaction();
        try {
            // Only a timer that is still open: a second Stop pressed at the same moment closes nothing and adds nothing.
            $closed = DB::table('task_management_time_entries')
                ->where('id', $entry->id)
                ->where('sub_institute_id', $tenant)
                ->whereNull('ended_at')
                ->update(['ended_at' => $endedAt, 'minutes' => $minutes]);

            if ($closed === 0) {
                DB::rollBack();

                return $this->fail('No running timer on this task.', 404);
            }

            // Roll the actuals up onto the task so reports read one column instead of summing entries on every request. The task is written WITH the tenant: a leftover
            // timer (a person who changed organisation) must not reach a task of another organisation, and then closes nothing either.
            $rolled = DB::table('task')->where('id', $id)->where('sub_institute_id', $tenant)->update([
                'actual_hours' => DB::raw('COALESCE(actual_hours, 0) + ' . number_format($minutes / 60, 2, '.', '')),
                'updated_at' => $endedAt,
            ]);

            if ($rolled === 0) {
                DB::rollBack();

                return $this->fail('Task not found.', 404);
            }

            DB::commit();
        } catch (\Throwable $failure) {
            DB::rollBack();

            throw $failure;
        }

        $this->taskAudit->taskChanged($id, 'timer_stopped', [
            'sub_institute_id' => $tenant,
            'detail' => $minutes . ' minutes logged',
        ], $userId);

        return $this->ok('Timer stopped.', ['id' => (string) $entry->id, 'minutes' => $minutes]);
    }

    /** The timer this person has running on this task, if any. */
    private function openEntry(int $taskId, int $tenant, int $userId): ?object
    {
        return DB::table('task_management_time_entries')
            ->where('task_id', $taskId)
            ->where('sub_institute_id', $tenant)
            ->where('user_id', $userId)
            ->whereNull('ended_at')
            ->orderByDesc('id')
            ->first();
    }

    /** The task's assignee, or a TASK_PRIVILEGED person: the same ability the task middleware calls privileged. */
    private function mayTrack(object $task, int $userId): bool
    {
        return (int) $task->task_allocated_to === $userId
            || SubjectAuthority::userSatisfies($userId, SubjectAuthority::TASK_PRIVILEGED);
    }

    /**
     * The task, when this person may open it: the rule `MyTasksController::show` applies (the assignee, the person who gave the task, the assignee's direct manager,
     * anyone when the task is on a project of the organisation, and a TASK_PRIVILEGED viewer), and on top of it the rule a task that stands for a CRM record or a ticket
     * has (LinkedTaskService::visibleToSql). Null when the task does not exist in this organisation or is not theirs to see.
     */
    private function taskInCircle(array $context, int $id): ?object
    {
        $userId = (int) $context['user_id'];
        $tenant = (int) $context['sub_institute_id'];
        $syear = (string) $context['syear'];
        $privileged = SubjectAuthority::userSatisfies($userId, SubjectAuthority::TASK_PRIVILEGED);

        $query = DB::table('task as t')
            ->where('t.id', $id)
            ->where('t.sub_institute_id', $tenant)
            ->whereNull('t.deleted_at');

        if (!$privileged) {
            $query->where(function ($circle) use ($userId, $tenant, $syear) {
                $circle
                    ->where('t.task_allocated_to', $userId)
                    ->orWhere('t.task_allocated', $userId)
                    ->orWhereIn('t.task_allocated_to', DB::table('tbluser')
                        ->select('id')
                        ->where('employee_id', $userId)
                        ->where('sub_institute_id', $tenant)
                        ->where('status', 1)
                        ->whereNull('deleted_at'))
                    ->orWhereExists(function ($sub) use ($tenant, $syear) {
                        $sub->selectRaw('1')
                            ->from('task_management_project_tasks as pt')
                            ->join('task_management_projects as p', 'p.id', '=', 'pt.project_id')
                            ->whereColumn('pt.task_id', 't.id')
                            ->where('p.sub_institute_id', $tenant)
                            ->where('p.syear', $syear);
                    });
            });
        }

        LinkedTaskService::whereVisibleTo($query, 't', $userId, $privileged);

        return $query->first(['t.id', 't.status', 't.task_allocated_to', 't.task_allocated']);
    }
}
