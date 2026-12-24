<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Controller;
use App\Support\SubjectAuthority;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\ProjectLinkRefused;
use App\Services\TaskManagement\ProjectTaskLinker;
use App\Services\TaskManagement\TaskAuditService;
use App\Services\TaskManagement\TaskDependencyResolutionService;
use App\Services\TaskManagement\TaskStatusTransitionService;
use App\Services\TaskManagement\TaskOptionSetService;
use App\Services\TaskManagement\TaskSla;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Support\PersonalAccessTokenResolver;

/**
 * Stateless API for the Next.js Task Management > My Tasks screen.
 *
 * This is additive: legacy /task, /lms/lmsActivityStream and
 * /task/update-status routes remain unchanged.
 */
class MyTasksController extends Controller
{
    private const STATUSES = ['PENDING', 'IN-PROGRESS', 'ON HOLD', 'COMPLETED'];

    public function __construct(
        private readonly TaskAuditService $taskAudit,
        private readonly TaskStatusTransitionService $statusTransitions,
        private readonly TaskDependencyResolutionService $dependencyResolution,
        private readonly TaskOptionSetService $optionSets
    ) {
    }

    public function index(Request $request)
    {
        $context = $this->context($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'group' => 'nullable|in:all,today,due_today,upcoming,recent,subordinates,ongoing',
            // The list behind the "Finished this month" card: COMPLETED, last touched on or after this day (C10.8).
            'completed_since' => 'nullable|date_format:Y-m-d',
            'search' => 'nullable|string|max:191',
            // A system category or a tenant's custom status/priority label;
            // an unknown value simply matches nothing rather than 422-ing.
            'status' => 'nullable|string|max:100',
            'priority' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 0,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $query = $this->baseQuery($context);
        $this->applyGroup($query, $request->input('group', 'all'), $context);

        if ($request->filled('search')) {
            $search = $this->escapeLike(trim((string) $request->input('search')));
            $query->where(function (Builder $builder) use ($search) {
                $builder
                    ->where('t.task_title', 'like', "%{$search}%")
                    ->orWhere('t.task_description', 'like', "%{$search}%")
                    ->orWhereRaw(
                        "CONCAT_WS(' ', allocator.first_name, allocator.middle_name, allocator.last_name) like ?",
                        ["%{$search}%"]
                    );
            });
        }

        if ($request->filled('status')) {
            $status = (string) $request->input('status');
            // Custom statuses are labels on a system category - match the
            // label when the value is not one of the four categories.
            if (strtoupper($status) === 'IN-PROGRESS') {
                // The column holds three spellings and the "In Progress" card counts all of them, so the list it opens must too.
                $query->whereRaw("UPPER(t.status) IN ('IN-PROGRESS', 'IN PROGRESS', 'IN-PROGRES')");
            } elseif (in_array(strtoupper($status), self::STATUSES, true)) {
                $query->whereRaw('UPPER(t.status) = ?', [strtoupper($status)]);
            } else {
                $query->where('t.status_label', $status);
            }
        }
        if ($request->filled('priority')) {
            $query->where('t.task_type', $request->input('priority'));
        }
        if ($request->filled('completed_since')) {
            // Finished work only: a responsibility is never completed by a person, so the card that counts this leaves it out and so does this list.
            $query->whereRaw("UPPER(t.status) = 'COMPLETED'")
                ->where('t.updated_at', '>=', Carbon::parse((string) $request->input('completed_since'))->startOfDay());
            LinkedTaskService::whereNotOngoing($query, 't');
        }

        $tasks = $query
            ->orderByRaw('CASE WHEN t.task_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('t.task_date')
            ->orderByDesc('t.id')
            ->paginate((int) $request->input('per_page', 20));

        $tasks->getCollection()->transform(fn ($task) => $this->taskResource($task));

        // Where a task came from (a support ticket, a CRM record) and where that opens; null for an ordinary task.
        $sources = app(LinkedTaskService::class)->describeMany($context['sub_institute_id'], $tasks->getCollection()->pluck('id')->map(fn ($v) => (int) $v)->all());
        $tasks->getCollection()->transform(fn ($task) => $task + ['source' => $sources[(int) $task['id']] ?? null]);

        return response()->json([
            'status' => 1,
            'message' => 'Tasks retrieved successfully.',
            'data' => [
                'tasks' => $tasks->items(),
                'summary' => $this->summary($context),
                'pagination' => [
                    'current_page' => $tasks->currentPage(),
                    'last_page' => $tasks->lastPage(),
                    'per_page' => $tasks->perPage(),
                    'total' => $tasks->total(),
                ],
                'filters' => [
                    'statuses' => self::STATUSES,
                    // The tenant's legal set (Urgent, High, Medium, Low and its own active priorities), not a literal list.
                    'priorities' => $this->optionSets->priorityNames($context['sub_institute_id']),
                    // Same vocabularies the Dashboard ships, so the My Tasks
                    // pickers can offer the tenant's custom labels instead of
                    // only the four system categories.
                    'status_options' => $this->optionSets->statuses($context['sub_institute_id']),
                    'priority_options' => $this->optionSets->priorities($context['sub_institute_id']),
                ],
            ],
        ]);
    }

    public function show(Request $request, int $id)
    {
        $context = $this->context($request);
        if (!is_array($context)) {
            return $context;
        }

        $query = $this->baseQuery($context)->where('t.id', $id);

        /*
         * ── A TASK_PRIVILEGED VIEWER SEES WHAT THEIR OWN CALENDAR FEED SHOWS ──
         *
         * CalendarVisibilityService::visibleOwnerIds() already returns null —
         * "no restriction" — for a TASK_PRIVILEGED viewer, which is why an
         * administrator's calendar/List View happily lists every tenant task,
         * including ones owned by someone who is neither a subordinate nor on
         * a shared project. This endpoint had no idea that tier existed: it
         * only ever allowed own/subordinate/project-linked, so clicking one of
         * those listed rows 404'd. Same shape as the project-membership fix
         * below — the detail view must not be stricter than the list that
         * displays the row, just extended to the tier that list is already
         * built on.
         */
        if (!SubjectAuthority::userSatisfies($context['user_id'], SubjectAuthority::TASK_PRIVILEGED)) {
            $query->where(function (Builder $query) use ($context) {
                $query
                    ->where('t.task_allocated_to', $context['user_id'])
                    ->orWhere('t.task_allocated', $context['user_id'])
                    ->orWhereIn('t.task_allocated_to', $this->subordinateIds($context))
                    /*
                     * ── A TASK ON A PROJECT YOU CAN SEE IS READABLE ────────
                     *
                     * The project's Tasks tab already lists every linked task
                     * with its title, status, assignee and due date. Opening
                     * one 404'd unless it happened to be yours or a
                     * subordinate's — a row you can see and cannot open, which
                     * reads as a broken screen rather than as a permission.
                     *
                     * This first required PROJECT MEMBERSHIP, which was still
                     * too strict and still produced the 404: the tenant's own
                     * administrator created G2G but is not in its member list,
                     * so every row on the tab he was looking at refused to
                     * open.
                     *
                     * The rule is now the same one the LIST already applies.
                     * `ProjectController::projectQuery()` scopes projects by
                     * `sub_institute_id` + `syear` and nothing else — any user
                     * in the tenant can open any project and read its task
                     * rows. Making the detail stricter than the list that
                     * displays it cannot protect anything; it only breaks the
                     * screen. The tenant boundary is the real boundary, and it
                     * is enforced here on the PROJECT, which is what carries
                     * the tenant columns.
                     */
                    ->orWhereExists(function ($sub) use ($context) {
                        $sub->selectRaw('1')
                            ->from('task_management_project_tasks as pt')
                            ->join('task_management_projects as p', 'p.id', '=', 'pt.project_id')
                            ->whereColumn('pt.task_id', 't.id')
                            ->where('p.sub_institute_id', $context['sub_institute_id'])
                            ->where('p.syear', $context['syear']);
                    });
            });
        }

        $task = $query->first();

        if (!$task) {
            return response()->json(['status' => 0, 'message' => 'Task not found.'], 404);
        }

        return response()->json([
            'status' => 1,
            'message' => 'Task retrieved successfully.',
            'data' => $this->taskResource($task, true, $context) + ['source' => app(LinkedTaskService::class)->describe($context['sub_institute_id'], $id)],
        ]);
    }

    /**
     * What THIS caller may do to THIS task, decided where the rules are.
     *
     * The detail panel used to guess from `owner_id`, or from the mere fact that
     * it had been opened from the Dashboard, and guessed wrong in both
     * directions: an owner with the Employee profile saw Approve and Delete
     * buttons that came back 403, and an administrator who was not the owner
     * saw none; and the status form was offered to everyone although only the
     * assignee may change a status. Each flag below mirrors the check the
     * matching endpoint makes, so a button is shown exactly when its call can
     * succeed.
     *
     *   update_status      PATCH my-tasks/{id}/status       assignee only
     *   manage             edit, reassign, visibility, follow-up
     *                      (WorkspaceController::canEditTask: assignee, owner,
     *                      creator or TASK_PRIVILEGED)
     *   delete, archive,
     *   approve            TASK_PRIVILEGED (route middleware)
     *   request_extension  the assignee, on an unfinished task with no open request
     *   decide_extension   TASK_PRIVILEGED, or the task's owner
     *   complete           PATCH my-tasks/{id}/status to COMPLETED: follows update_status (C10.3)
     *   set_due_date       the date fields of an edit: follows manage (C10.3)
     *
     * An ONGOING responsibility (the organization owner's task) is never completed, dated or extended by a person: complete, set_due_date and request_extension are
     * false for it whoever asks. Putting it on hold or back in progress stays allowed, so update_status is unchanged.
     *
     * @return array<string, bool>
     */
    private function permissions(object $task, array $context, string $status): array
    {
        $userId = (int) $context['user_id'];
        $isAssignee = (int) $task->task_allocated_to === $userId;
        $isOwner = (int) $task->task_allocated === $userId;
        $privileged = SubjectAuthority::userSatisfies($userId, SubjectAuthority::TASK_PRIVILEGED);
        $ongoing = app(LinkedTaskService::class)->isOngoing((int) $context['sub_institute_id'], (int) $task->id);

        $hasOpenExtension = $isAssignee && DB::table('task_deadline_extensions')
            ->where('task_id', $task->id)
            ->where('status', 'pending')
            ->exists();

        $manage = $isAssignee || $isOwner || (int) ($task->created_by ?? 0) === $userId || $privileged;

        return [
            'update_status' => $isAssignee,
            'manage' => $manage,
            'delete' => $privileged,
            'archive' => $privileged,
            'approve' => $privileged,
            'request_extension' => ! $ongoing && $isAssignee && $status !== 'COMPLETED' && !$hasOpenExtension,
            'decide_extension' => $privileged || $isOwner,
            'complete' => ! $ongoing && $isAssignee,
            'set_due_date' => ! $ongoing && $manage,
        ];
    }

    /**
     * The employee's own low-friction "jot this down" create path — also the
     * calendar's "Add Task" self-entry (Phase 9.4), which is why every field
     * beyond title/due_date is optional rather than a second endpoint: the
     * existing title-only caller and the richer calendar form share one path.
     *
     * Deliberately not CreateTaskModal's shape (department/job-role/skills/
     * KRA/KPA/observer) — that form is an assigner assigning work to someone
     * else. This is the opposite: always self-assigned, so there is no id to
     * tamper with and no privileged ability to gate — the same reasoning the
     * account/preferences routes document for why a self-only write needs no
     * role guard.
     */
    public function quickAdd(Request $request)
    {
        $context = $this->context($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:191',
            'due_date' => 'nullable|date',
            'description' => 'nullable|string|max:5000',
            'time_start' => 'nullable|date_format:H:i',
            'time_end' => 'nullable|date_format:H:i|after:time_start',
            'status' => 'nullable|string|max:100',
            'priority' => 'nullable|string|max:100',
            'remarks' => 'nullable|string|max:5000',
            'project_id' => 'nullable|integer|min:1',
            'workstream_id' => 'nullable|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 0,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        // Same resolution MyTasksController::updateStatus() already applies -
        // a system category or the tenant's own custom label, never a raw
        // unchecked string landing in the column.
        $status = 'PENDING';
        $statusLabel = null;
        if ($request->filled('status')) {
            $resolvedStatus = $this->optionSets->resolveStatus($context['sub_institute_id'], (string) $request->input('status'));
            if ($resolvedStatus === null) {
                return response()->json(['status' => 0, 'message' => 'Unknown status for this organisation.'], 422);
            }
            $status = $resolvedStatus['status'];
            $statusLabel = $resolvedStatus['label'];
        }

        $priority = 'Medium';
        if ($request->filled('priority')) {
            $resolvedPriority = $this->optionSets->resolvePriority($context['sub_institute_id'], (string) $request->input('priority'));
            if ($resolvedPriority === null) {
                return response()->json(['status' => 0, 'message' => 'Unknown priority for this organisation.'], 422);
            }
            $priority = $resolvedPriority;
        }

        $projectId = $request->filled('project_id') ? $request->integer('project_id') : null;
        $workstreamId = $projectId !== null && $request->filled('workstream_id') ? $request->integer('workstream_id') : null;

        // Master Setup > Task priorities and deadlines: when no due date was typed and the priority has working hours, the due date (and its time, when none was typed) comes from them.
        // A typed value is never changed, and with no hours (every organisation until it writes some) the values below are exactly what they were before.
        $when = app(TaskSla::class)->applyDefault((int) $context['sub_institute_id'], (int) $context['user_id'], $priority, [
            'task_date' => $request->input('due_date') ?: null,
            'time_start' => $request->input('time_start') ?: null,
            'time_end' => $request->input('time_end') ?: null,
        ]);

        // The task and its project link are ONE write: a refused link creates nothing, and says so. (The Calendar used to
        // create the task, then ask for the link in a second request that an Employee could never win, and report success.)
        try {
            $id = DB::transaction(function () use ($request, $context, $priority, $status, $statusLabel, $projectId, $workstreamId, $when) {
                $id = DB::table('task')->insertGetId([
                    'task_title' => $request->input('title'),
                    'task_description' => $request->input('description') ?: null,
                    'task_date' => $when['task_date'] ?: Carbon::today()->toDateString(),
                    'time_start' => $when['time_start'] ?: null,
                    'time_end' => $when['time_end'] ?: null,
                    'task_type' => $priority,
                    'status' => $status,
                    'status_label' => $statusLabel,
                    'reply' => $request->input('remarks') ?: null,
                    'task_allocated' => $context['user_id'],
                    'task_allocated_to' => $context['user_id'],
                    'sub_institute_id' => $context['sub_institute_id'],
                    'SYEAR' => $context['syear'],
                    'created_by' => $context['user_id'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                if ($projectId !== null) {
                    $linked = app(ProjectTaskLinker::class)->link($context['sub_institute_id'], $context['syear'], $context['user_id'], $id, $projectId, $workstreamId);
                    if (! $linked['ok']) {
                        throw new ProjectLinkRefused($linked['message'], $linked['code']);
                    }
                }

                return $id;
            });
        } catch (ProjectLinkRefused $refused) {
            // 404 on a project the caller picked is a bad request body, not a missing page.
            return response()->json(['status' => 0, 'message' => $refused->getMessage() . ' The task was not created.'], $refused->httpCode === 404 ? 422 : $refused->httpCode);
        }

        return response()->json([
            'status' => 1,
            'message' => 'Task created successfully.',
            'data' => ['id' => (string) $id, 'project_id' => $projectId !== null ? (string) $projectId : null, 'workstream_id' => $workstreamId !== null ? (string) $workstreamId : null],
        ], 201);
    }

    /**
     * PUT /my-tasks/{id}/project - put the caller's own task in a project (or, with a null project_id, take it out).
     * The privileged `POST /projects/{id}/tasks` stays for linking other people's tasks.
     */
    public function linkProject(Request $request, int $id)
    {
        $context = $this->context($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'project_id' => 'present|nullable|integer|min:1',
            'workstream_id' => 'nullable|integer|min:1',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $projectId = $request->filled('project_id') ? $request->integer('project_id') : null;
        $workstreamId = $projectId !== null && $request->filled('workstream_id') ? $request->integer('workstream_id') : null;

        $result = app(ProjectTaskLinker::class)->link($context['sub_institute_id'], $context['syear'], $context['user_id'], $id, $projectId, $workstreamId);

        return response()->json(
            ['status' => $result['ok'] ? 1 : 0, 'message' => $result['message']] + (isset($result['data']) ? ['data' => $result['data']] : []),
            $result['code']
        );
    }

    public function updateStatus(Request $request, int $id)
    {
        $context = $this->context($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            // System categories plus the tenant's custom statuses, resolved below.
            'status' => 'required|string|max:100',
            'remarks' => 'required|string|max:5000',
            'delay_category' => 'nullable|in:Dependency,Resource,Scope,Technical,Approval,External,Other',
            'delay_reason' => 'nullable|string|max:5000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 0,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $task = DB::table('task')
            ->where('id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->where('syear', $context['syear'])
            ->where('task_allocated_to', $context['user_id'])
            ->whereNull('deleted_at')
            ->first();

        if (!$task) {
            return response()->json(['status' => 0, 'message' => 'Task not found or cannot be updated.'], 404);
        }

        $resolved = $this->optionSets->resolveStatus($context['sub_institute_id'], (string) $request->input('status'));
        if ($resolved === null) {
            return response()->json(['status' => 0, 'message' => 'Unknown status for this organisation.'], 422);
        }

        if (!$this->statusTransitions->allows($task->status, $resolved['status'])) {
            return response()->json([
                'status' => 0,
                'message' => $this->statusTransitions->message($task->status, $resolved['status']),
            ], 422);
        }

        $before = (array) $task;
        // T-01. The status, its label and the delay fields belong to
        // TaskStatusWriter - it owns the invariant that they move together, and
        // it is the only place that knows both sides of the transition well
        // enough to emit task.status_changed honestly.
        $move = app(\App\Services\TaskManagement\TaskStatusWriter::class)->moveTo(
            (int) $id,
            $resolved['status'],
            (int) $context['sub_institute_id'],
            (int) $context['user_id'],
            [
                'delay_category' => $request->input('delay_category'),
                'delay_reason'   => $request->input('delay_reason'),
                'remarks'        => $request->input('remarks'),
            ]
        );
        if (!$move['ok']) {
            return response()->json(['status' => 0, 'message' => $move['reason']], 422);
        }

        // `reply` is not a status field and stays here.
        DB::table('task')->where('id', $id)->update([
            'reply' => $request->input('remarks'),
        ]);
        $this->taskAudit->taskChanged($id, 'status_changed', $before, $context['user_id']);
        if ($resolved['status'] === 'COMPLETED') $this->dependencyResolution->resolveAfterCompletion($id, $context['user_id']);

        // OUT-OF-ORDER WORK IS REPORTED, NOT REFUSED. The dependency graph has
        // never been consulted on a status change, so starting or finishing a
        // task ahead of its predecessor happened in complete silence. The move
        // still succeeds - the caller is simply told what it stepped over.
        $warnings = [];
        if (in_array($resolved['status'], ['IN-PROGRESS', 'COMPLETED'], true)) {
            $open = $this->dependencyResolution->openPredecessors($id, (int) $context['sub_institute_id'], (string) $context['syear']);
            foreach ($open as $predecessor) {
                $warnings[] = [
                    'code' => 'predecessor_open',
                    'message' => 'This task depends on "' . $predecessor['title'] . '", which is still ' . $predecessor['status'] . '.',
                    'task_id' => $predecessor['id'],
                ];
            }
        }

        return response()->json([
            'status' => 1,
            'message' => 'Task status updated successfully.',
            'data' => [
                'id' => (string) $id,
                'status' => $resolved['status'],
                'status_label' => $resolved['label'],
                'remarks' => $request->input('remarks'),
            ],
            'warnings' => $warnings,
        ]);
    }


    /**
     * Escape LIKE wildcards in a user-supplied search term.
     *
     * Without this, searching for "%" matches every row (the audit measured
     * 417 of 417) and "_" matches any single character - the term stops being
     * a search and becomes a table dump.
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }

    private function context(Request $request)
    {
        $token = trim((string) ($request->bearerToken() ?: $request->input('token')));
        if ($token === '') {
            return response()->json(['status' => 0, 'message' => 'Token not provided.'], 401);
        }

        $accessToken = PersonalAccessTokenResolver::findToken($token);
        if (!$accessToken || !$accessToken->tokenable) {
            return response()->json(['status' => 0, 'message' => 'Invalid token.'], 401);
        }

        $user = $accessToken->tokenable;
        // G-SEC-28. The request fallback is GONE. It existed for accounts whose
        // own sub_institute_id is NULL or 0 - measured: 0 of 401. It compensated
        // for a condition that does not occur.
        //
        // If identity supplies no tenant this now yields 0 and the guard below
        // REFUSES the request. Failing closed is correct and is the intended
        // failure mode: a refusal, not a read of whatever the caller asked for.
        //
        // The smoke suite asserts no account has a NULL or zero tenant. If that
        // ever fails, this removal was premature - a decision to re-take, not a
        // bug to patch.
        $subInstituteId = (int) $user->sub_institute_id;
        $syear = trim((string) $request->input('syear'));

        if (!$subInstituteId || $syear === '') {
            return response()->json([
                'status' => 0,
                'message' => 'sub_institute_id and syear are required.',
            ], 400);
        }

        return [
            'user_id' => (int) $user->id,
            'sub_institute_id' => $subInstituteId,
            'syear' => $syear,
        ];
    }

    private function baseQuery(array $context): Builder
    {
        return DB::table('task as t')
            ->leftJoin('tbluser as assignee', function ($join) use ($context) {
                $join->on('t.task_allocated_to', '=', 'assignee.id')
                    ->where('assignee.sub_institute_id', $context['sub_institute_id']);
            })
            ->leftJoin('tbluser as allocator', function ($join) use ($context) {
                $join->on('t.task_allocated', '=', 'allocator.id')
                    ->where('allocator.sub_institute_id', $context['sub_institute_id']);
            })
            ->leftJoin('hrms_departments as department', 'department.id', '=', 'assignee.department_id')
            ->where('t.sub_institute_id', $context['sub_institute_id'])
            ->where('t.syear', $context['syear'])
            ->whereNull('t.deleted_at')
            ->select([
                't.id', 't.task_title', 't.task_description', 't.task_attachment',
                't.file_size', 't.file_type', 't.task_date', 't.planned_start_date', 't.estimated_hours', 't.actual_hours', 't.remaining_hours', 't.acceptance_criteria', 't.task_type',
                't.status', 't.status_label', 't.reply', 't.delay_category', 't.delay_reason', 't.observation_point', 't.created_at', 't.recurrence_id', 't.visibility',
                // THE APPROVAL DECISION, WHICH THE ASSIGNEE COULD NOT SEE.
                // A rejected task silently flipped to ON HOLD with no reason and
                // no badge — the person whose work was sent back was the one
                // person not told. approve_remarks is the reason they are owed.
                't.approve_status', 't.approved_on', 't.approve_remarks',
                't.updated_at', 't.task_allocated', 't.task_allocated_to', 't.created_by',
                DB::raw("TRIM(CONCAT_WS(' ', assignee.first_name, assignee.middle_name, assignee.last_name)) as assignee_name"),
                DB::raw("TRIM(CONCAT_WS(' ', allocator.first_name, allocator.middle_name, allocator.last_name)) as allocator_name"),
                'department.department as department_name',
            ]);
    }

    private function applyGroup(Builder $query, string $group, array $context): void
    {
        if ($group === 'subordinates') {
            $query->whereIn('t.task_allocated_to', $this->subordinateIds($context));
            return;
        }

        $query->where('t.task_allocated_to', $context['user_id']);
        $today = Carbon::today()->toDateString();

        // "Ongoing responsibilities": mine, of the ongoing kind, and still held (one the mirror has ended is no longer a responsibility). Nothing while linked tasks are off.
        if ($group === 'ongoing') {
            $this->whereOngoing($query);
            $query->whereRaw("UPPER(COALESCE(t.status, 'PENDING')) <> 'COMPLETED'");

            return;
        }

        // A responsibility has no day: it is never "today", never "due today", never "upcoming" and never "recent", even if a screen wrote a start date on it by mistake.
        // `all` keeps it, so All adds up.
        if (in_array($group, ['today', 'due_today', 'upcoming', 'recent'], true)) {
            LinkedTaskService::whereNotOngoing($query, 't');
        }

        /*
         * A task occupies [start, end]. `start` is planned_start_date, falling
         * back to the due date; `end` is the due date, falling back to the
         * start. A row with neither date set matches nothing. Rows that never
         * had a start date are therefore one-day tasks on their due date, which
         * is how they behaved before the start date was required. This is the
         * same overlap test WorkspaceController::index and the calendar use.
         *
         * today     running now: started on or before today, not yet past its
         *           due date, and not finished.
         * due_today the due date is today, whether or not it has started, and not finished.
         * upcoming  not started yet.
         */
        $start = 'COALESCE(t.planned_start_date, t.task_date)';
        $end = 'COALESCE(t.task_date, t.planned_start_date)';
        $open = "UPPER(COALESCE(t.status, 'PENDING')) <> 'COMPLETED'";

        if ($group === 'today') {
            $query->whereRaw("{$start} <= ?", [$today])
                ->whereRaw("{$end} >= ?", [$today])
                ->whereRaw($open);
        } elseif ($group === 'due_today') {
            // The same "not finished" test as the Due Today card, so the card and the list it opens agree.
            $query->whereDate('t.task_date', $today)
                ->whereRaw($open);
        } elseif ($group === 'upcoming') {
            $query->whereRaw("{$start} > ?", [$today])
                ->whereRaw($open);
        } elseif ($group === 'recent') {
            $query->where('t.updated_at', '>=', now()->subDays(7));
        }
    }

    private function summary(array $context): array
    {
        $query = DB::table('task as t')
            ->where('t.sub_institute_id', $context['sub_institute_id'])
            ->where('t.syear', $context['syear'])
            ->where('t.task_allocated_to', $context['user_id'])
            ->whereNull('t.deleted_at');

        // The four tiles count WORK: a responsibility has no day and is never finished by a person, so it is in none of them. It has a number of its own.
        $work = (clone $query);
        LinkedTaskService::whereNotOngoing($work, 't');

        $ongoing = (clone $query)->whereRaw("UPPER(COALESCE(t.status, 'PENDING')) <> 'COMPLETED'");
        $this->whereOngoing($ongoing);

        return [
            'due_today' => (clone $work)
                ->whereDate('t.task_date', Carbon::today())
                ->whereRaw("UPPER(COALESCE(t.status, 'PENDING')) <> 'COMPLETED'")
                ->count(),
            'on_hold' => (clone $work)->whereRaw("UPPER(t.status) = 'ON HOLD'")->count(),
            'in_progress' => (clone $work)
                ->whereRaw("UPPER(t.status) IN ('IN-PROGRESS', 'IN PROGRESS', 'IN-PROGRES')")
                ->count(),
            'completed_this_month' => (clone $work)
                ->whereRaw("UPPER(t.status) = 'COMPLETED'")
                ->whereBetween('t.updated_at', [now()->startOfMonth(), now()->endOfMonth()])
                ->count(),
            'ongoing' => $ongoing->count(),
        ];
    }

    /** Restrict a query over `t` to the ongoing responsibilities (the registry's `nature`); nothing at all while linked tasks are off. */
    private function whereOngoing(Builder $query): void
    {
        $notOngoing = LinkedTaskService::notOngoingSql('t');
        $query->whereRaw($notOngoing === '1 = 1' ? '1 = 0' : "NOT ({$notOngoing})");
    }

    private function subordinateIds(array $context)
    {
        return DB::table('tbluser')
            ->select('id')
            ->where('employee_id', $context['user_id'])
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->where('status', 1)
            ->whereNull('deleted_at');
    }

    private function taskResource(object $task, bool $includeDetails = false, ?array $context = null): array
    {
        $status = strtoupper(trim((string) ($task->status ?: 'PENDING')));
        $status = match ($status) {
            'IN PROGRESS', 'IN-PROGRES' => 'IN-PROGRESS',
            default => in_array($status, self::STATUSES, true) ? $status : 'PENDING',
        };

        $resource = [
            'id' => (string) $task->id,
            'title' => (string) $task->task_title,
            'description' => (string) ($task->task_description ?? ''),
            'assignee' => (string) ($task->assignee_name ?: 'Unassigned'),
            'assignee_id' => $task->task_allocated_to ? (string) $task->task_allocated_to : null,
            'owner' => (string) ($task->allocator_name ?: 'Unknown'),
            'owner_id' => $task->task_allocated ? (string) $task->task_allocated : null,
            'department' => (string) ($task->department_name ?? ''),
            'status' => $status,
            'status_label' => $task->status_label ?? null,
            // Lowercased on the way out: the column held three spellings before
            // it was normalised, and a client that switches on the value should
            // not have to know which era a row was written in.
            'approve_status' => $task->approve_status
                ? strtolower(trim((string) $task->approve_status))
                : null,
            'approved_on' => $task->approved_on ?? null,
            'approve_remarks' => $task->approve_remarks ?: null,
            'priority' => $task->task_type ?: null,
            'task_type' => $task->task_type,
            'estimated_hours' => $task->estimated_hours !== null ? (float) $task->estimated_hours : null,
            'actual_hours' => $task->actual_hours !== null ? (float) $task->actual_hours : null,
            'remaining_hours' => $task->remaining_hours !== null ? (float) $task->remaining_hours : null,
            'acceptance_criteria' => json_decode((string) ($task->acceptance_criteria ?? '[]'), true) ?: [],
            'planned_start_date' => $task->planned_start_date ? Carbon::parse($task->planned_start_date)->toDateString() : null,
            'due_date' => $task->task_date ? Carbon::parse($task->task_date)->toDateString() : null,
            'delay_category' => $task->delay_category, 'delay_reason' => $task->delay_reason,
            'remarks' => $task->reply,
            // Which series this occurrence belongs to, if any — lets the
            // drawer offer the this/this-and-following/all scope choice only
            // when a task is genuinely part of a recurring series.
            'recurrence_id' => $task->recurrence_id ? (string) $task->recurrence_id : null,
            'visibility' => $task->visibility === 'PRIVATE' ? 'PRIVATE' : 'PUBLIC',
            'created_at' => $task->created_at ? Carbon::parse($task->created_at)->toIso8601String() : null,
            'updated_at' => $task->updated_at ? Carbon::parse($task->updated_at)->toIso8601String() : null,
        ];

        if ($includeDetails) {
            $resource['observation_point'] = $task->observation_point;

            if ($context !== null) {
                $resource['can'] = $this->permissions($task, $context, $status);
            }

            /*
             * `has_download` IS NOT `name !== null`.
             *
             * The bytes for this column live in one of two places depending on
             * which path uploaded them: task creation writes to DigitalOcean
             * Spaces, while replaceTaskAttachment writes to the local disk via
             * the versions table. The column stores a bare filename either way,
             * so it cannot tell you which store holds the file.
             *
             * Only a row with a matching version record can be served, because
             * only that record carries a real path. Everything else is shown as
             * a name with the download disabled - which is honest, where a dead
             * link that 404s is not.
             */
            $resource['attachment'] = $task->task_attachment ? [
                'name' => $task->task_attachment,
                'type' => $task->file_type,
                'size' => $task->file_size,
                // The version number, not a boolean: the download route is
                // keyed by version, and making the client fetch the list first
                // just to learn it would be a second round trip for one integer.
                // Null means the bytes are not reachable from here.
                'download_version' => DB::table('task_management_attachment_versions')
                    ->where('task_id', $task->id)->max('version'),
            ] : null;
        }

        return $resource;
    }
}
