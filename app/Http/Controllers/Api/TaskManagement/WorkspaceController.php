<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Controller;
use App\Services\Account\UserPreferences;
use App\Services\TaskManagement\DeadlineExtensionService;
use App\Services\TaskManagement\TaskAuditService;
use App\Services\TaskManagement\TaskStatusTransitionService;
use App\Services\TaskManagement\TaskOptionSetService;
use App\Support\SubjectAuthority;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use App\Support\PersonalAccessTokenResolver;

/**
 * Stateless API behind the Next.js Task Management > Dashboard screen.
 *
 * Serves the org-wide task workspace over the legacy `task` table: KPI
 * summary, scoped/filtered list, single-task detail, edit, archive and the
 * approve/reject review flow. Additive to the legacy /task routes, which are
 * untouched.
 *
 * The response field names are the contract of types/task-management.ts
 * (WorkspaceTask / WorkspaceResponse) in the new frontend - change them there
 * and here together or not at all.
 */
class WorkspaceController extends Controller
{
    private const STATUSES = ['PENDING', 'IN-PROGRESS', 'ON HOLD', 'COMPLETED'];
    private const PRIORITIES = ['High', 'Medium', 'Low'];

    /** approve_status spellings that count as an approved task. */
    private const APPROVED_VALUES = ['approved', '1', 'yes'];

    /**
     * The one-click filters above the Dashboard's task list, and the cards over it.
     * Each is also COUNTED in summary(), from the same definition, so a chip's
     * number is exactly what clicking it lists. quickFilter() turns a key into SQL.
     */
    private const QUICK_FILTERS = [
        'mine' => 'Assigned to me',
        'overdue' => 'Past its due date, not finished',
        'due_today' => 'Due today, not finished',
        'due_week' => 'Due in the next 7 days, not finished',
        'unassigned' => 'Nobody assigned, not finished',
        'blocked' => 'On hold',
        'needs_review' => 'Finished, waiting for approval',
        'active' => 'Not finished',
        'attention' => 'On hold, or overdue',
        'completed_month' => 'Finished this month',
        'approved_review' => 'Reviewed and approved',
        'sent_back' => 'Sent back for rework',
    ];

    public function __construct(
        private readonly TaskAuditService $taskAudit,
        private readonly TaskStatusTransitionService $statusTransitions,
        private readonly TaskOptionSetService $optionSets,
        private readonly UserPreferences $preferences
    ) {
    }

    public function index(Request $request)
    {
        $context = $this->context($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            // 'my'/'assigned' are kept for compatibility with early callers;
            // the current frontend sends all|mine|created|team|department|archived.
            'scope' => 'nullable|in:all,my,mine,assigned,created,team,department,archived',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
            'search' => 'nullable|string|max:191',
            'status' => 'nullable|string|max:50',
            'priority' => 'nullable|string|max:50',
            'assignee_id' => 'nullable|integer',
            'project_id' => 'nullable|integer',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'quick' => 'nullable|in:' . implode(',', array_keys(self::QUICK_FILTERS)),
            'sort' => 'nullable|in:due_desc,due_asc,priority,updated,created',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 0,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $scope = (string) $request->input('scope', 'all');

        $query = $this->baseQuery($context, $scope);
        $this->applyScope($query, $scope, $context);

        if ($request->filled('search')) {
            $search = $this->escapeLike(trim((string) $request->input('search')));
            $query->where(function ($builder) use ($search) {
                $builder->where('t.task_title', 'like', "%{$search}%")
                    ->orWhere('t.task_description', 'like', "%{$search}%")
                    ->orWhereRaw(
                        "TRIM(CONCAT_WS(' ', assignee.first_name, assignee.middle_name, assignee.last_name)) like ?",
                        ["%{$search}%"]
                    )
                    ->orWhere('proj.name', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $status = (string) $request->input('status');
            // A custom status is a tenant label sitting on one of the four
            // system categories, so a filter value that is not a category is
            // matched against the label - otherwise picking "Awaiting Client"
            // from the dropdown returns nothing.
            if (in_array(strtoupper($status), self::STATUSES, true)) {
                $query->whereRaw('UPPER(t.status) = ?', [strtoupper($status)]);
            } else {
                $query->where('t.status_label', $status);
            }
        }

        if ($request->filled('priority')) {
            $query->where('t.task_type', $request->input('priority'));
        }

        if ($request->filled('assignee_id')) {
            $query->where('t.task_allocated_to', $request->integer('assignee_id'));
        }

        if ($request->filled('project_id')) {
            $query->where('pt.project_id', $request->integer('project_id'));
        }

        /*
         * THE WINDOW IS AN OVERLAP TEST, NOT A DUE-DATE TEST.
         *
         * This filtered on `task_date` alone, so a task that STARTS inside the
         * window but is due after it was absent from the calendar entirely -
         * the three-week task you are in the middle of simply did not appear in
         * the month you were looking at.
         *
         * A task occupies [start, due]; the window is [from, to]; they overlap
         * when start <= to AND due >= from. Where a task has only one of the
         * two dates, COALESCE makes that date stand for both, which is the same
         * single-day treatment the calendar renders.
         *
         * COST: the COALESCE means this no longer uses the plain index on
         * task_date. Acceptable here because the workspace query is already
         * tenant- and year-scoped before this runs; revisit if `task` grows.
         */
        if ($request->filled('from')) {
            $query->whereRaw('COALESCE(t.task_date, t.planned_start_date) >= ?', [$request->input('from')]);
        }

        if ($request->filled('to')) {
            $query->whereRaw('COALESCE(t.planned_start_date, t.task_date) <= ?', [$request->input('to')]);
        }

        if ($request->filled('quick')) {
            [$sql, $bindings] = $this->quickFilter((string) $request->input('quick'), $context);
            $query->whereRaw($sql, $bindings);
        }

        $this->applySort($query, (string) $request->input('sort', 'due_desc'));

        $tasks = $query->paginate((int) $request->input('per_page', 50));

        $tasks->getCollection()->transform(fn ($task) => $this->resource($task));

        return response()->json([
            'status' => 1,
            'message' => 'Workspace tasks retrieved successfully.',
            'data' => [
                'tasks' => $tasks->items(),
                'summary' => $this->summary($context, $scope),
                'pagination' => [
                    'current_page' => $tasks->currentPage(),
                    'last_page' => $tasks->lastPage(),
                    'per_page' => $tasks->perPage(),
                    'total' => $tasks->total(),
                ],
                'filters' => [
                    'statuses' => self::STATUSES,
                    'priorities' => self::PRIORITIES,
                    'users' => $this->assignableUsers($context),
                    // The tenant's full vocabularies (system + custom), for
                    // pickers that want labels rather than raw categories.
                    'status_options' => $this->optionSets->statuses($context['sub_institute_id']),
                    'priority_options' => $this->optionSets->priorities($context['sub_institute_id']),
                ],
            ],
        ]);
    }

    /**
     * A task's own PRIVATE/PUBLIC flag — its own small write, not folded into
     * the big field-replace `update()` above, so flipping privacy can never
     * accidentally carry a stale title/assignee/status along with it.
     */
    public function updateVisibility(Request $request, int $id)
    {
        $context = $this->context($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), ['visibility' => 'required|in:PUBLIC,PRIVATE']);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $task = $this->findTenantTask($context, $id);
        if (!$task) {
            return response()->json(['status' => 0, 'message' => 'Task not found.'], 404);
        }
        if (!$this->canEditTask($context, $task)) {
            return response()->json(['status' => 0, 'message' => 'You can only change visibility on your own tasks.'], 403);
        }

        // PUBLIC is stored as NULL, not the string - "default" should mean
        // default, not "a second way to spell not-private".
        $value = $request->input('visibility') === 'PRIVATE' ? 'PRIVATE' : null;
        DB::table('task')->where('id', $id)->update(['visibility' => $value, 'updated_at' => now()]);

        return response()->json(['status' => 1, 'message' => 'Visibility updated.', 'data' => ['visibility' => $value ?? 'PUBLIC']]);
    }

    /**
     * Per-assignee workload: active and overdue counts, by name.
     *
     * Previously returned bare {user_id, total} - no name (the frontend had
     * to show a raw numeric id), no active/overdue split (one COUNT(*)
     * covering every task ever, completed included), and unassigned tasks
     * bucketed under a fake "user 0" via COALESCE. None of that answers
     * "who is overloaded right now", which is the only question a workload
     * view exists to answer. `active`/`blocked_overdue`'s own SUM(CASE...)
     * idiom two methods up is reused here rather than invented fresh -
     * `overdue` is narrower (date-based only, not also "on hold") because a
     * paused task isn't necessarily late.
     */
    public function workload(Request $request)
    {
        $context = $this->context($request);
        if (!is_array($context)) {
            return $context;
        }

        $today = Carbon::today()->toDateString();

        $rows = DB::table('task as t')
            ->leftJoin('tbluser as assignee', 'assignee.id', '=', 't.task_allocated_to')
            ->where('t.sub_institute_id', $context['sub_institute_id'])
            ->where('t.SYEAR', $context['syear'])
            ->whereNull('t.deleted_at')
            ->whereNotNull('t.task_allocated_to')
            ->selectRaw(
                "t.task_allocated_to as user_id,
                 TRIM(CONCAT_WS(' ', assignee.first_name, assignee.middle_name, assignee.last_name)) as name,
                 SUM(CASE WHEN UPPER(COALESCE(t.status,'PENDING')) <> 'COMPLETED' THEN 1 ELSE 0 END) as active_tasks,
                 SUM(CASE WHEN t.task_date < ? AND UPPER(COALESCE(t.status,'PENDING')) <> 'COMPLETED' THEN 1 ELSE 0 END) as overdue_tasks",
                [$today]
            )
            ->groupBy('t.task_allocated_to', 'assignee.first_name', 'assignee.middle_name', 'assignee.last_name')
            ->havingRaw('active_tasks > 0')
            ->orderByDesc('active_tasks')
            ->get();

        return response()->json([
            'status' => 1,
            'message' => 'Workspace workload retrieved successfully.',
            'data' => $rows->map(fn ($row) => [
                'id' => (string) $row->user_id,
                'name' => $row->name ?: ('User #' . $row->user_id),
                'active_tasks' => (int) $row->active_tasks,
                'overdue_tasks' => (int) $row->overdue_tasks,
            ]),
        ]);
    }

    public function show(Request $request, int $id)
    {
        $context = $this->context($request);
        if (!is_array($context)) {
            return $context;
        }

        $task = $this->baseQuery($context, 'all')
            ->where('t.id', $id)
            ->first();

        if (!$task) {
            return response()->json(['status' => 0, 'message' => 'Task not found.'], 404);
        }

        // The drawer shows the thread, so the single-task read carries it.
        $data = $this->resource($task, true);
        $data['comments'] = $this->comments($context, $id);

        /*
         * WHICH WORKSTREAM, NOT JUST WHICH PROJECT.
         *
         * The list query reduces a task's project links to MIN(project_id) so
         * one row comes back per task; that aggregate cannot carry the
         * workstream alongside it. The edit form needs it - a task moved
         * between projects must not silently lose its workstream - so the
         * single-task read looks it up for the project it actually reported.
         */
        $data['workstream_id'] = null;
        if (!empty($data['project_id'])) {
            $link = DB::table('task_management_project_tasks')
                ->where('task_id', $id)
                ->where('project_id', (int) $data['project_id'])
                ->value('workstream_id');
            $data['workstream_id'] = $link ? (string) $link : null;
        }

        return response()->json([
            'status' => 1,
            'message' => 'Workspace task retrieved successfully.',
            'data' => $data,
        ]);
    }

    public function update(Request $request, int $id)
    {
        $context = $this->context($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:10000',
            'assignee_id' => 'required|integer',
            'owner_id' => 'required|integer',
            // Free strings on purpose: system values plus the tenant's own
            // custom statuses/priorities are resolved below, so a new custom
            // entry is usable without touching this controller.
            'status' => 'required|string|max:100',
            'priority' => 'required|string|max:100',
            'due_date' => 'nullable|date',
            'remarks' => 'nullable|string|max:5000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 0,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $task = $this->findTenantTask($context, $id);
        if (!$task) {
            return response()->json(['status' => 0, 'message' => 'Task not found.'], 404);
        }

        if (!$this->canEditTask($context, $task)) {
            return response()->json([
                'status' => 0,
                'message' => 'You can only edit tasks you own, created, or are assigned to.',
            ], 403);
        }

        $resolvedStatus = $this->optionSets->resolveStatus($context['sub_institute_id'], (string) $request->input('status'));
        if ($resolvedStatus === null) {
            return response()->json(['status' => 0, 'message' => 'Unknown status for this organisation.'], 422);
        }

        $resolvedPriority = $this->optionSets->resolvePriority($context['sub_institute_id'], (string) $request->input('priority'));
        if ($resolvedPriority === null) {
            return response()->json(['status' => 0, 'message' => 'Unknown priority for this organisation.'], 422);
        }

        if (!$this->statusTransitions->allows($task->status, $resolvedStatus['status'])) {
            return response()->json([
                'status' => 0,
                'message' => $this->statusTransitions->message($task->status, $resolvedStatus['status']),
            ], 422);
        }

        DB::table('task')->where('id', $id)->update([
            'task_title' => $request->input('title'),
            'task_description' => $request->input('description'),
            'task_allocated_to' => $request->integer('assignee_id'),
            'task_allocated' => $request->integer('owner_id'),
            'task_type' => $resolvedPriority,
            'task_date' => $request->input('due_date') ?: $task->task_date,
            'reply' => $request->filled('remarks') ? $request->input('remarks') : $task->reply,
            'updated_by' => $context['user_id'],
            'updated_at' => now(),
        ]);

        // T-01. Status moves through its owner, not inline with the other fields.
        // The bulk update above carries everything that is NOT a status concern.
        $move = app(\App\Services\TaskManagement\TaskStatusWriter::class)->moveTo(
            (int) $id,
            $resolvedStatus['status'],
            (int) $context['sub_institute_id'],
            (int) $context['user_id']
        );
        if (!$move['ok']) {
            return response()->json(['status' => 0, 'message' => $move['reason']], 422);
        }

        $this->taskAudit->taskChanged($id, 'workspace_updated', (array) $task, $context['user_id']);

        // OUT-OF-ORDER WORK IS REPORTED, NOT REFUSED - the same rule as
        // MyTasksController::updateStatus. Moving a task forward while its
        // predecessor is untouched has always been silent; it stays permitted,
        // and now says what it stepped over.
        $warnings = [];
        if (in_array($resolvedStatus['status'], ['IN-PROGRESS', 'COMPLETED'], true)) {
            $open = app(\App\Services\TaskManagement\TaskDependencyResolutionService::class)
                ->openPredecessors((int) $id, (int) $context['sub_institute_id'], (string) $context['syear']);
            foreach ($open as $predecessor) {
                $warnings[] = [
                    'code' => 'predecessor_open',
                    'message' => 'This task depends on "' . $predecessor['title'] . '", which is still ' . $predecessor['status'] . '.',
                    'task_id' => $predecessor['id'],
                ];
            }
        }

        $fresh = $this->baseQuery($context, 'all')->where('t.id', $id)->first();

        return response()->json([
            'status' => 1,
            'message' => 'Task updated successfully.',
            'data' => $this->resource($fresh, true),
            'warnings' => $warnings,
        ]);
    }

    public function destroy(Request $request, int $id)
    {
        $context = $this->context($request);
        if (!is_array($context)) {
            return $context;
        }

        $task = $this->findTenantTask($context, $id);
        if (!$task) {
            return response()->json(['status' => 0, 'message' => 'Task not found.'], 404);
        }

        // Archive, not erase: deleted_at hides it from every list while the
        // row (and its audit trail) survives.
        DB::table('task')->where('id', $id)->update([
            'deleted_by' => $context['user_id'],
            'deleted_at' => now(),
            'updated_at' => now(),
        ]);

        $this->taskAudit->taskChanged($id, 'archived', (array) $task, $context['user_id']);

        return response()->json(['status' => 1, 'message' => 'Task archived successfully.']);
    }

    /**
     * Clone a task into a fresh, PENDING follow-up due `today + follow_up_days`.
     *
     * No schema link is kept between the two - only the title prefix signals
     * the relationship, deliberately (see the completion plan's stated
     * non-goal: real traceability is a new migration, out of scope here).
     * Ungated at the route, like every sibling /workspace/{id}/* route's
     * "your own work" convention - canEditTask is the actual gate.
     */
    public function followUp(Request $request, int $id)
    {
        $context = $this->context($request);
        if (!is_array($context)) {
            return $context;
        }

        $task = $this->findTenantTask($context, $id);
        if (!$task) {
            return response()->json(['status' => 0, 'message' => 'Task not found.'], 404);
        }
        if (!$this->canEditTask($context, $task)) {
            return response()->json([
                'status' => 0,
                'message' => 'You can only create a follow-up for tasks you own, created, or are assigned to.',
            ], 403);
        }

        $days = (int) $this->preferences->all($context['user_id'])['follow_up_days'];
        $dueDate = now()->addDays($days)->toDateString();
        $title = '[Followup] ' . $task->task_title;

        // Owner is the REQUESTER, not the source task's owner - mirroring
        // LegacyTaskController's own default-to-caller behaviour when an
        // owner isn't explicitly specified. Assignee carries over unchanged.
        $newId = DB::table('task')->insertGetId([
            'task_title' => $title,
            'task_description' => $task->task_description,
            'task_date' => $dueDate,
            'task_type' => $task->task_type,
            'status' => 'PENDING',
            'task_allocated' => $context['user_id'],
            'task_allocated_to' => $task->task_allocated_to,
            'sub_institute_id' => $context['sub_institute_id'],
            'SYEAR' => $context['syear'],
            'created_by' => $context['user_id'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->taskAudit->taskCreated($newId, $context['user_id']);

        return response()->json([
            'status' => 1,
            'message' => 'Follow-up task created.',
            'data' => ['id' => (string) $newId, 'task_title' => $title, 'due_date' => $dueDate],
        ], 201);
    }

    public function approve(Request $request, int $id)
    {
        $context = $this->context($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'decision' => 'required|in:approve,reject',
            'remarks' => 'nullable|string|max:5000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 0,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $task = $this->findTenantTask($context, $id);
        if (!$task) {
            return response()->json(['status' => 0, 'message' => 'Task not found.'], 404);
        }

        if (strtoupper((string) $task->status) !== 'COMPLETED') {
            return response()->json([
                'status' => 0,
                'message' => 'Only completed tasks can be reviewed.',
            ], 422);
        }

        $approving = $request->input('decision') === 'approve';

        /*
         * ROUND 4. CHAIN-ENFORCED WHEN A PLATFORM CHAIN WAS OPEN AT SUBMISSION.
         *
         * `currentStep()` — not `stepsFor()` — is the gate: a task can be
         * (redundantly) re-approved today with no guard against it, so "steps
         * exist but nothing is pending" is a real, reachable state here (the
         * chain already reached a final decision) and must fall through to the
         * unenforced behaviour below, not be treated as an error. Only a REAL
         * open step changes anything — this endpoint had no role/manager check
         * at all before this, so for an enforced tenant this is the first real
         * gate it has ever had; for every other tenant nothing changes.
         */
        $workflow = app(\App\Services\TaskManagement\TaskExecutionApprovalWorkflow::class);
        $current = $workflow->currentStep($id);

        if ($current !== null) {
            $actorRoleKey = \App\Support\RoleKey::forUserId((int) $context['user_id']);

            if (! $workflow->roleMayDecide($current, $actorRoleKey, (int) $context['user_id'])) {
                return response()->json([
                    'status'  => 0,
                    'message' => 'You are not the approver for this step.',
                ], 403);
            }

            $engineDecision = $approving ? 'approved' : 'rejected';

            $progress = $workflow->recordDecision(
                $id,
                $current,
                $engineDecision,
                ['user_id' => (int) $context['user_id']],
                $request->input('remarks')
            );

            if (! empty($progress['conflict'])) {
                return response()->json([
                    'status'  => 0,
                    'message' => 'Somebody else just decided this step. Refresh and try again.',
                ], 409);
            }

            if (! $progress['final']) {
                return response()->json([
                    'status'  => 1,
                    'message' => "Step {$progress['step']} of {$progress['of']} decided. Now awaiting {$progress['next']}.",
                ]);
            }

            // The chain finished on this decision — fall through to the same
            // task-row update every decision applies, enforced or not.
        }

        /*
         * LOWERCASE, DELIBERATELY. This wrote 'Approved'/'Rejected' in title case
         * while the stored data holds 'approved', 'rejected' and 'PENDING' — three
         * spellings of two ideas, so every reader needed its own case dance and the
         * ones that forgot silently missed rows. One vocabulary, fixed here at the
         * writer and normalised in the data by migration.
         */
        $newApproveStatus = $approving ? 'approved' : 'rejected';
        $newStatus = $approving ? $task->status : 'ON HOLD';
        $approvedAt = now();

        DB::table('task')->where('id', $id)->update([
            'approve_status' => $newApproveStatus,
            'approved_by' => $context['user_id'],
            'approved_on' => $approvedAt,
            'approve_remarks' => $request->input('remarks'),
            // A rejected task goes back into the working pile: ON HOLD is how
            // the board and the old screens represent "rework required".
            'status' => $newStatus,
            'updated_by' => $context['user_id'],
            'updated_at' => now(),
        ]);

        /*
         * THE `after` HALF IS WHAT MAKES THE DOWNSTREAM WORK.
         *
         * Without it TaskStatusProjector cannot fill to_status — task_status_history
         * held zero rows on both databases — and the rejection notification composes
         * to "— was not approved … Reason given: —", because its template reads
         * {payload.task_title} and {payload.approve_remarks} and a missing key
         * renders as an em dash.
         */
        $this->taskAudit->taskChanged(
            $id,
            $approving ? 'approved' : 'rejected',
            (array) $task,
            $context['user_id'],
            [
                'status'          => $newStatus,
                'approve_status'  => $newApproveStatus,
                'task_title'      => $task->task_title ?? null,
                'approve_remarks' => $request->input('remarks'),
                'approved_on'     => $approvedAt->toDateTimeString(),
            ],
        );

        /*
         * THIS IS THE VERIFICATION OF A TASK AS COMPETENCY EVIDENCE (Track EV-C, 7 Dec 2026).
         *
         * Only this route verifies: the `approved_by` stamp the old Blade screen leaves with no event is not a verification. The approver is the caller from the token, never a request
         * field; an approver who is also the assignee verifies nothing (the recorder keeps the row `recorded` and says so). A task sent back withdraws its evidence. The recorder runs
         * after commit, catches everything and logs it - and this guard is the second lock: a failure in the evidence path never turns an approval into an error.
         */
        try {
            $evidence = app(\App\Services\Competency\TaskEvidenceRecorder::class);
            if ($approving) {
                $evidence->afterApproved((int) $context['sub_institute_id'], $id, (int) $context['user_id'], $approvedAt->toDateTimeString());
            } else {
                $evidence->afterWithdrawn((int) $context['sub_institute_id'], $id, 'The task was sent back for rework.');
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('task evidence hook failed', ['task_id' => $id, 'error' => $e->getMessage()]);
        }

        return response()->json([
            'status' => 1,
            'message' => $approving ? 'Task approved.' : 'Task sent back for rework.',
        ]);
    }

    public function comment(Request $request, int $id)
    {
        $context = $this->context($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'content' => 'required|string|max:5000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 0,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        if (!$this->findTenantTask($context, $id)) {
            return response()->json(['status' => 0, 'message' => 'Task not found.'], 404);
        }

        $commentId = DB::table('task_management_comments')->insertGetId([
            'sub_institute_id' => $context['sub_institute_id'],
            'task_id' => $id,
            'author_id' => $context['user_id'],
            'content' => $request->input('content'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'status' => 1,
            'message' => 'Comment added.',
            'data' => ['id' => (string) $commentId],
        ], 201);
    }

    /** The comment thread, newest first, shaped for WorkspaceTask.comments. */
    private function comments(array $context, int $taskId): array
    {
        return DB::table('task_management_comments as c')
            ->leftJoin('tbluser as author', 'author.id', '=', 'c.author_id')
            ->where('c.task_id', $taskId)
            ->where('c.sub_institute_id', $context['sub_institute_id'])
            ->orderByDesc('c.id')
            ->limit(100)
            ->selectRaw("c.id, c.content, c.created_at,
                TRIM(CONCAT_WS(' ', author.first_name, author.middle_name, author.last_name)) as author_name")
            ->get()
            ->map(fn ($row) => [
                'id' => (string) $row->id,
                'author' => (string) ($row->author_name ?: 'Unknown'),
                'content' => (string) $row->content,
                'created_at' => (string) $row->created_at,
            ])
            ->all();
    }

    /* ------------------------------------------------------------------ */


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
            return response()->json(['status' => 0, 'message' => 'Token is required.'], 422);
        }

        $accessToken = PersonalAccessTokenResolver::findToken($token);
        $user = $accessToken?->tokenable;
        if (!$user) {
            return response()->json(['status' => 0, 'message' => 'Unauthenticated.'], 401);
        }

        $syear = trim((string) $request->input('syear'));
        if ($syear === '') {
            return response()->json(['status' => 0, 'message' => 'syear is required.'], 422);
        }

        return [
            'user_id' => (int) $user->id,
            'department_id' => (int) ($user->department_id ?? 0),
            // User-first, NOT request-first. Taking sub_institute_id from the
            // request when present let any authenticated user read another
            // organisation's data by changing one query parameter. The token's
            // own user decides the tenant; the request is only a fallback for
            // accounts that carry no tenant of their own.
            'sub_institute_id' => (int) ($user->sub_institute_id ?: $request->input('sub_institute_id', 0)),
            'syear' => $syear,
        ];
    }

    /**
     * Who may edit a task from the workspace.
     *
     * Employees edit their own work - assigned to them, allocated by them, or
     * created by them - mirroring the scoping MyTasksController already does.
     * Anyone in SubjectAuthority::TASK_PRIVILEGED manages the whole tenant,
     * which is what the Dashboard is for. task.update is deliberately not a
     * privileged ABILITY at the middleware (so an employee's own-work edits
     * need no elevated role at all), so this check is what stops an employee
     * editing a colleague's task through the API.
     *
     * G-SEC-41. This used to ask `!isEmployeeProfile($userId)` - a NAME match
     * against the literal string 'Employee', inverted so everything else
     * passed by default. TaskPermissionMiddleware::isPrivileged() already
     * documents why that exact shape is wrong (an unresolvable or renamed
     * profile fails open) and was fixed there; this second, redundant
     * implementation of the same question was never brought in line with it.
     * Measured on the live app host: 1000 Student, 15 Teacher, 3 Auditor, 2
     * Recruiter and 2 Finance accounts all satisfied the old "not Employee"
     * rule and could therefore edit ANY task in their tenant through this
     * endpoint, not just their own - an over-grant with real reach, not a
     * theoretical one. TASK_PRIVILEGED already resolves through RoleKey (the
     * same legacy-name fallback TaskPermissionMiddleware uses), so this is a
     * drop-in replacement, not a new resolution path to get wrong twice.
     */
    private function canEditTask(array $context, object $task): bool
    {
        $userId = $context['user_id'];

        if ((int) $task->task_allocated_to === $userId
            || (int) $task->task_allocated === $userId
            || (int) $task->created_by === $userId) {
            return true;
        }

        return SubjectAuthority::userSatisfies($userId, SubjectAuthority::TASK_PRIVILEGED);
    }

    private function findTenantTask(array $context, int $id): ?object
    {
        return DB::table('task')
            ->where('id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->where('SYEAR', $context['syear'])
            ->whereNull('deleted_at')
            ->first();
    }

    /**
     * The list query. `$scope` decides soft-delete handling: 'archived' shows
     * only trashed rows, everything else hides them.
     */
    private function baseQuery(array $context, string $scope)
    {
        $query = DB::table('task as t')
            ->leftJoin('tbluser as allocator', 'allocator.id', '=', 't.task_allocated')
            ->leftJoin('tbluser as assignee', 'assignee.id', '=', 't.task_allocated_to')
            ->leftJoin('hrms_departments as department', 'department.id', '=', 'assignee.department_id')
            // One project per task for display. The link table allows several,
            // so joining it raw would duplicate task rows in the list.
            ->leftJoin(DB::raw('(SELECT task_id, MIN(project_id) AS project_id FROM task_management_project_tasks GROUP BY task_id) pt'), 'pt.task_id', '=', 't.id')
            ->leftJoin('task_management_projects as proj', 'proj.id', '=', 'pt.project_id')
            ->where('t.sub_institute_id', $context['sub_institute_id'])
            ->where('t.SYEAR', $context['syear'])
            // `planned_start_date` IS SELECTED NOW, and that is the calendar fix.
            //
            // The column has always existed and is written by TaskScheduleController;
            // DependencyController and MyTasksController both read it. This query
            // never did, so `WorkspaceTask` had no start field at all and the
            // calendar could only place a task on its DUE date - a task running
            // three weeks appeared as a single chip on the last day of it.
            ->selectRaw("t.id, t.task_title, t.task_description, t.task_type, t.task_date, t.planned_start_date, t.time_start, t.time_end, t.status,
                t.task_allocated, t.task_allocated_to, t.created_by, t.created_at, t.updated_at,
                t.reply, t.approve_status, t.approved_on, t.approve_remarks, t.task_attachment, t.file_size, t.file_type, t.status_label,
                t.kra, t.kpa, t.required_skills, t.skill_id, t.observation_point, t.recurrence_id,
                pt.project_id, proj.name as project_name, department.id as department_id, department.department as department_name,
                TRIM(CONCAT_WS(' ', allocator.first_name, allocator.middle_name, allocator.last_name)) as allocator_name,
                TRIM(CONCAT_WS(' ', assignee.first_name, assignee.middle_name, assignee.last_name)) as assignee_name");

        if ($scope === 'archived') {
            $query->whereNotNull('t.deleted_at');
        } else {
            $query->whereNull('t.deleted_at');
        }

        return $query;
    }

    private function applyScope($query, string $scope, array $context): void
    {
        // 'mine' is the current frontend's spelling of 'my'.
        if ($scope === 'my' || $scope === 'mine') {
            $query->where('t.task_allocated_to', $context['user_id']);
        } elseif ($scope === 'assigned') {
            $query->where('t.task_allocated', $context['user_id']);
        } elseif ($scope === 'created') {
            $query->where('t.created_by', $context['user_id']);
        } elseif ($scope === 'team') {
            // The user plus everyone who reports to them (tbluser.employee_id
            // holds the supervisor id - same convention as MyTasksController).
            $query->where(function ($builder) use ($context) {
                $builder->where('t.task_allocated_to', $context['user_id'])
                    ->orWhereIn('t.task_allocated_to', DB::table('tbluser')
                        ->select('id')
                        ->where('employee_id', $context['user_id'])
                        ->where('sub_institute_id', $context['sub_institute_id'])
                        ->where('status', 1)
                        ->whereNull('deleted_at'));
            });
        } elseif ($scope === 'department') {
            if ($context['department_id'] > 0) {
                $query->where('assignee.department_id', $context['department_id']);
            }
        }
        // 'all' and 'archived' add no assignment filter.
    }

    /**
     * The four KPI cards, in one round trip.
     *
     * Conditional aggregates instead of four COUNT queries: the database is
     * remote and each round trip costs ~300ms, so per-count queries would put
     * more than a second on every dashboard load. Respects the scope (the
     * cards say "across this scope") but not the list filters - filtering the
     * list to COMPLETED should not zero the Active card.
     */
    private function summary(array $context, string $scope): array
    {
        // Archived is a trash view; its KPIs would be meaningless.
        $effectiveScope = $scope === 'archived' ? 'all' : $scope;

        $query = DB::table('task as t')
            ->leftJoin('tbluser as assignee', 'assignee.id', '=', 't.task_allocated_to')
            ->where('t.sub_institute_id', $context['sub_institute_id'])
            ->where('t.SYEAR', $context['syear'])
            ->whereNull('t.deleted_at');

        $this->applyScope($query, $effectiveScope, $context);

        $approvedList = "'" . implode("','", self::APPROVED_VALUES) . "'";
        $today = Carbon::today()->toDateString();
        $monthStart = now()->startOfMonth()->toDateTimeString();
        $monthEnd = now()->endOfMonth()->toDateTimeString();

        // The cards and the one-click chips are all counted in this same pass, each
        // from the definition quickFilter() filters by - so a number is exactly what
        // clicking it lists - plus the four status categories for the Analytics view.
        $columns = [
            "SUM(CASE WHEN UPPER(COALESCE(t.status,'PENDING')) <> 'COMPLETED' THEN 1 ELSE 0 END) as active",
            "SUM(CASE WHEN UPPER(COALESCE(t.status,'')) = 'COMPLETED'
                       AND LOWER(COALESCE(t.approve_status,'')) NOT IN ({$approvedList}) THEN 1 ELSE 0 END) as pending_review",
            "SUM(CASE WHEN UPPER(COALESCE(t.status,'')) = 'ON HOLD'
                       OR (t.task_date < ? AND UPPER(COALESCE(t.status,'PENDING')) <> 'COMPLETED') THEN 1 ELSE 0 END) as blocked_overdue",
            "SUM(CASE WHEN UPPER(COALESCE(t.status,'')) = 'COMPLETED'
                       AND t.updated_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as completed_this_month",
        ];
        $bindings = [$today, $monthStart, $monthEnd];

        foreach (['mine', 'overdue', 'due_today', 'due_week', 'unassigned', 'approved_review', 'sent_back'] as $key) {
            [$sql, $quickBindings] = $this->quickFilter($key, $context);
            $columns[] = "SUM(CASE WHEN {$sql} THEN 1 ELSE 0 END) as q_{$key}";
            array_push($bindings, ...$quickBindings);
        }

        // The column holds more than one spelling of in-progress ('IN PROGRESS' and
        // 'IN-PROGRES' as well as 'IN-PROGRESS'): resource() folds them into one, so
        // the counts must too. Counting only the canonical spelling left 8 of
        // tenant 6's 1,635 tasks out of the Analytics status chart.
        foreach (self::STATUSES as $index => $category) {
            $spellings = $category === 'IN-PROGRESS' ? ['IN-PROGRESS', 'IN PROGRESS', 'IN-PROGRES'] : [$category];
            $marks = implode(',', array_fill(0, count($spellings), '?'));
            $columns[] = "SUM(CASE WHEN UPPER(COALESCE(t.status,'PENDING')) IN ({$marks}) THEN 1 ELSE 0 END) as s_{$index}";
            array_push($bindings, ...$spellings);
        }

        $row = $query->selectRaw(implode(",\n", $columns), $bindings)->first();

        // The org-wide spread by priority. One more query, because the values are
        // the tenant's own (custom priorities included), not a fixed list.
        $priorities = DB::table('task as t')
            ->where('t.sub_institute_id', $context['sub_institute_id'])
            ->where('t.SYEAR', $context['syear'])
            ->whereNull('t.deleted_at');
        $this->applyScope($priorities, $effectiveScope, $context);
        $byPriority = $priorities->selectRaw('COALESCE(NULLIF(t.task_type, \'\'), \'None\') as priority, COUNT(*) as n')
            ->groupBy('t.task_type')->orderByDesc('n')->get()
            ->map(fn ($r) => ['priority' => (string) $r->priority, 'count' => (int) $r->n])->all();

        return [
            'active' => (int) ($row->active ?? 0),
            'pending_review' => (int) ($row->pending_review ?? 0),
            'blocked_overdue' => (int) ($row->blocked_overdue ?? 0),
            'completed_this_month' => (int) ($row->completed_this_month ?? 0),
            // Counts for the chips above the list. blocked and needs_review are the
            // same numbers the cards show, under the chip's name.
            'quick' => [
                'mine' => (int) ($row->q_mine ?? 0),
                'overdue' => (int) ($row->q_overdue ?? 0),
                'due_today' => (int) ($row->q_due_today ?? 0),
                'due_week' => (int) ($row->q_due_week ?? 0),
                'unassigned' => (int) ($row->q_unassigned ?? 0),
                'approved_review' => (int) ($row->q_approved_review ?? 0),
                'sent_back' => (int) ($row->q_sent_back ?? 0),
            ],
            // Across the whole scope, not the 25 rows on the screen.
            'by_status' => collect(self::STATUSES)->mapWithKeys(fn ($category, $index) => [$category => (int) ($row->{'s_' . $index} ?? 0)])->all(),
            'by_priority' => $byPriority,
            // Pending extension requests this viewer can decide - the badge on the
            // Extensions tab.
            'extension_pending' => app(DeadlineExtensionService::class)->awaitingCount($context),
        ];
    }

    /**
     * One quick filter as [SQL over `t`, bindings]. The definitions are the
     * labels in QUICK_FILTERS; "not finished" is everything but COMPLETED, with a
     * missing status counted as PENDING, as everywhere else on this screen.
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function quickFilter(string $key, array $context): array
    {
        $open = "UPPER(COALESCE(t.status,'PENDING')) <> 'COMPLETED'";
        $today = Carbon::today()->toDateString();

        switch ($key) {
            case 'mine':
                return ['t.task_allocated_to = ?', [$context['user_id']]];
            case 'overdue':
                return ["t.task_date < ? AND {$open}", [$today]];
            case 'due_today':
                return ["t.task_date = ? AND {$open}", [$today]];
            case 'due_week':
                return ["t.task_date BETWEEN ? AND ? AND {$open}", [$today, Carbon::today()->addDays(6)->toDateString()]];
            case 'unassigned':
                return ["(t.task_allocated_to IS NULL OR t.task_allocated_to = 0) AND {$open}", []];
            case 'blocked':
                return ["UPPER(COALESCE(t.status,'')) = 'ON HOLD'", []];
            case 'needs_review':
                $approved = "'" . implode("','", self::APPROVED_VALUES) . "'";

                return ["UPPER(COALESCE(t.status,'')) = 'COMPLETED' AND LOWER(COALESCE(t.approve_status,'')) NOT IN ({$approved})", []];
            case 'active':
                return [$open, []];
            case 'attention':
                return ["(UPPER(COALESCE(t.status,'')) = 'ON HOLD' OR (t.task_date < ? AND {$open}))", [$today]];
            case 'approved_review':
                $approvedValues = "'" . implode("','", self::APPROVED_VALUES) . "'";

                return ["LOWER(COALESCE(t.approve_status,'')) IN ({$approvedValues})", []];
            case 'sent_back':
                return ["LOWER(COALESCE(t.approve_status,'')) = 'rejected'", []];
            case 'completed_month':
                return ["UPPER(COALESCE(t.status,'')) = 'COMPLETED' AND t.updated_at BETWEEN ? AND ?", [now()->startOfMonth()->toDateTimeString(), now()->endOfMonth()->toDateTimeString()]];
        }

        return ['1 = 1', []];
    }

    /** The list's order. Undated tasks always last; `id` last of all so a page never shuffles. */
    private function applySort($query, string $sort): void
    {
        $undatedLast = 'CASE WHEN t.task_date IS NULL THEN 1 ELSE 0 END';

        switch ($sort) {
            case 'due_asc':
                $query->orderByRaw($undatedLast)->orderBy('t.task_date');
                break;
            case 'priority':
                // Critical and urgent, then High, Medium, Low; a tenant's own
                // priorities sort after the standard ones.
                $query->orderByRaw("CASE UPPER(t.task_type) WHEN 'CRITICAL' THEN 0 WHEN 'URGENT' THEN 0 WHEN 'HIGH' THEN 1 WHEN 'MEDIUM' THEN 2 WHEN 'LOW' THEN 3 ELSE 4 END")
                    ->orderByRaw($undatedLast)->orderBy('t.task_date');
                break;
            case 'updated':
                $query->orderByDesc('t.updated_at');
                break;
            case 'created':
                $query->orderByDesc('t.created_at');
                break;
            default: // due_desc, as before
                $query->orderByRaw($undatedLast)->orderByDesc('t.task_date');
        }

        $query->orderByDesc('t.id');
    }

    /** Active users of the tenant, for the assignee filter dropdown. */
    private function assignableUsers(array $context): array
    {
        return DB::table('tbluser')
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->orderBy('first_name')
            ->limit(200)
            ->selectRaw("id, TRIM(CONCAT_WS(' ', first_name, middle_name, last_name)) as name")
            ->get()
            ->map(fn ($user) => ['id' => (string) $user->id, 'name' => (string) $user->name])
            ->all();
    }

    /** Shapes a row to the frontend's WorkspaceTask type - names must match it. */
    private function resource(object $task, bool $includeMeta = false): array
    {
        $status = strtoupper(trim((string) ($task->status ?: 'PENDING')));
        $status = match ($status) {
            'IN PROGRESS', 'IN-PROGRES' => 'IN-PROGRESS',
            default => in_array($status, self::STATUSES, true) ? $status : 'PENDING',
        };

        $data = [
            'id' => (string) $task->id,
            'title' => (string) ($task->task_title ?? ''),
            'description' => (string) ($task->task_description ?? ''),
            'project_id' => $task->project_id ? (string) $task->project_id : null,
            'project' => (string) ($task->project_name ?? ''),
            'department_id' => $task->department_id ? (string) $task->department_id : null,
            'department' => (string) ($task->department_name ?? ''),
            'assignee_id' => $task->task_allocated_to ? (string) $task->task_allocated_to : null,
            'assignee' => (string) ($task->assignee_name ?: 'Unassigned'),
            'owner_id' => $task->task_allocated ? (string) $task->task_allocated : null,
            'owner' => (string) ($task->allocator_name ?: 'Unknown'),
            'status' => $status,
            // The tenant's display label for the status; the category above
            // stays what boards and summaries key off.
            'status_label' => $task->status_label ?? null,
            // Custom priorities pass through; the FE renders unknowns as text.
            'priority' => $task->task_type ?: null,
            // Both ends of the schedule, in the same format. NULL where the
            // task has no start recorded - most legacy rows - and the calendar
            // renders those as a single day rather than inventing a span.
            'planned_start_date' => isset($task->planned_start_date) && $task->planned_start_date
                ? Carbon::parse($task->planned_start_date)->toDateString()
                : null,
            'due_date' => $task->task_date ? Carbon::parse($task->task_date)->toDateString() : null,
            'time_start' => isset($task->time_start) && $task->time_start
                ? Carbon::parse($task->time_start)->format('H:i')
                : null,
            'time_end' => isset($task->time_end) && $task->time_end
                ? Carbon::parse($task->time_end)->format('H:i')
                : null,
            'remarks' => $task->reply ?? null,
            'recurrence_id' => isset($task->recurrence_id) && $task->recurrence_id ? (string) $task->recurrence_id : null,
            'approved' => in_array(strtolower(trim((string) ($task->approve_status ?? ''))), self::APPROVED_VALUES, true),
            /*
             * THE DECISION ITSELF, NOT JUST "IS IT APPROVED".
             *
             * The payload exposed only a boolean, so the Rejected tab had nothing
             * to filter on and fell back to `status === 'ON HOLD'` — a proxy that
             * is wrong twice: both databases hold ZERO ON HOLD tasks so the tab was
             * always empty, and ON HOLD is separately counted as "Blocked /
             * Overdue", so a rejected task would double-count against itself.
             *
             * approve_remarks travels with it because a rejection without its
             * reason is not something anybody can act on.
             */
            'approve_status' => $task->approve_status
                ? strtolower(trim((string) $task->approve_status))
                : null,
            'approved_on' => $task->approved_on ?? null,
            'approve_remarks' => $task->approve_remarks ?: null,
            'approval' => $this->approvalInfoFor((int) $task->id, $status),
            'created_at' => $task->created_at ? Carbon::parse($task->created_at)->toIso8601String() : null,
            'updated_at' => $task->updated_at ? Carbon::parse($task->updated_at)->toIso8601String() : null,
            'attachment' => null,
        ];

        if ($includeMeta) {
            /*
             * THE FIELDS AN EDIT FORM CANNOT SAFELY OMIT.
             *
             * The task update is a full replace: a field it is not sent is
             * written as NULL. The edit form therefore has to be able to READ
             * kra, kpa, skills and monitoring points, or opening a task and
             * pressing Save would silently blank all four.
             *
             * Meta-only, not in the list payload - these five columns on 2,818
             * rows are cost the board has no use for.
             */
            $data['kra'] = $task->kra ?? null;
            $data['kpa'] = $task->kpa ?? null;
            $data['required_skills'] = $task->required_skills ?? null;
            $data['skill_id'] = $task->skill_id ?? null;
            $data['observation_point'] = $task->observation_point ?? null;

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
            $data['attachment'] = $task->task_attachment ? [
                'name' => $task->task_attachment,
                'type' => $task->file_type ?? null,
                'size' => $task->file_size ?? null,
                // The version number, not a boolean: the download route is
                // keyed by version, and making the client fetch the list first
                // just to learn it would be a second round trip for one integer.
                // Null means the bytes are not reachable from here.
                'download_version' => DB::table('task_management_attachment_versions')
                    ->where('task_id', $task->id)->max('version'),
            ] : null;
        }

        return $data;
    }

    /**
     * ROUND 5 FOLLOW-UP. Same read-side addition made for the other
     * enforced domains — surface the chain a completed-and-awaiting-review
     * task is actually waiting on. approve() (above) already enforces this
     * chain (built last round); this only adds visibility for a screen that
     * today shows just one Approve/Reject action per step. `null` outside
     * the one status approve() itself gates ("Only completed tasks can be
     * reviewed"), and `null` for any task with no active chain.
     */
    private function approvalInfoFor(int $taskId, string $status): ?array
    {
        if ($status !== 'COMPLETED') {
            return null;
        }

        $workflow = app(\App\Services\TaskManagement\TaskExecutionApprovalWorkflow::class);
        $steps = $workflow->stepsFor($taskId);
        if ($steps === []) {
            return null;
        }

        $current = $workflow->currentStep($taskId);

        return [
            'pending' => $current !== null,
            'step_name' => $current['step_name'] ?? null,
            'approver_role' => $current['approver_role'] ?? null,
            'step' => $current['step_order'] ?? null,
            'of' => count($steps),
        ];
    }
}
