<?php

namespace App\Http\Controllers\Api\Performance;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Performance\Concerns\ResolvesPerformanceContext;
use App\Models\Performance\PerformanceGoal;
use App\Services\Events\EventRecorder;
use App\Services\Performance\CycleLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The Goals tab (and the sidebar's Goals tab): weighted, measurable goals -
 * KRA / KPI / OKR - per employee per cycle.
 *
 * `user_id` on the request is the CONTEXT ACTOR; the goal's owner travels as
 * `user_id_target` on create and is filtered with `user_id_filter`.
 */
class PerformanceGoalController extends Controller
{
    use ResolvesPerformanceContext;

    private const SORTABLE = ['title', 'category', 'weightage', 'progress', 'due_date', 'status', 'created_at'];

    private const AUDIT_LABELS = [
        'title'            => 'Goal',
        'description'      => 'Description',
        'category'         => 'Category',
        'weightage'        => 'Weightage',
        'metric'           => 'Metric',
        'target_value'     => 'Target',
        'achieved_value'   => 'Achieved',
        'unit'             => 'Unit',
        'start_date'       => 'Start Date',
        'due_date'         => 'Due Date',
        'progress'         => 'Progress',
        'status'           => 'Status',
        'self_rating'      => 'Self Rating',
        'manager_rating'   => 'Manager Rating',
        'manager_comments' => 'Manager Comments',
    ];

    /** The manager's side of a goal: what the person it belongs to does not write when they are not HR (their own goal is rated by somebody else). */
    private const MANAGER_SIDE = ['manager_rating', 'manager_comments'];

    /** GET /api/performance/goals */
    public function index(Request $request)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $filters = $this->performanceFilters($request);
        ['page' => $page, 'per_page' => $perPage] = $this->performancePaging($request);
        [$sortBy, $sortDir] = $this->performanceSort($request, self::SORTABLE, 'due_date', 'asc');

        $query = $this->baseQuery($tenant, $filters, $request);
        // An employee reads their OWN rows here, never a colleague's (the route comment promised this "in the controller" but only the reviews list did it: found 21 Dec 2026,
        // while building the Employee's own screens). HR_ELEVATED callers keep the whole organisation; a reporting manager or a department head reads their TEAM's goals (23 Dec 2026,
        // the owner's "team nu": until that day the list gave them only their own); the summary below counts from this same scoped query.
        $this->scopePerformanceToReach($query, $context, 'g.user_id');
        $total = (clone $query)->count('g.id');

        $rows = $query
            ->orderBy('g.' . $sortBy, $sortDir)
            ->orderByDesc('g.id')
            ->forPage($page, $perPage)
            ->get();

        return $this->performanceResponse(
            $rows->map(fn ($row) => $this->present($row, $context))->all(),
            'Success',
            200,
            [
                'pagination' => [
                    'page'      => $page,
                    'per_page'  => $perPage,
                    'total'     => $total,
                    'last_page' => (int) max(1, ceil($total / $perPage)),
                ],
                'summary' => $this->summary($tenant, $filters, $request, $context),
            ]
        );
    }

    /** POST /api/performance/goals */
    public function store(Request $request)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];

        $validated = $request->validate([
            'title'          => 'required|string|max:191',
            'description'    => 'nullable|string',
            'category'       => 'nullable|in:kra,kpi,okr,competency,project',
            'weightage'      => 'nullable|numeric|min:0|max:100',
            'metric'         => 'nullable|string|max:191',
            'target_value'   => 'nullable|string|max:100',
            'achieved_value' => 'nullable|string|max:100',
            'unit'           => 'nullable|string|max:30',
            'start_date'     => 'nullable|date',
            'due_date'       => 'nullable|date',
            'progress'       => 'nullable|integer|min:0|max:100',
            'status'         => 'nullable|in:draft,active,achieved,partially_achieved,missed,cancelled',
            'cycle_id'       => 'nullable|integer',
            // TL-02(a). Until now `category` could be the STRING 'competency'
            // while nothing pointed at a competency record - G-FLOW-26's second
            // broken promise, "performance reviews informed by competency",
            // existing as a validator value and a dropdown label.
            //
            // NULLABLE ON PURPOSE: "deliver the Q3 migration" develops no
            // particular competency, and forcing every author to pick one
            // produces worse data than an absence.
            'competency_id'  => 'nullable|integer|min:1',
            'review_id'      => 'nullable|integer',
            // The goal owner. NOT `user_id` - that is the context actor.
            'user_id_target' => 'required|integer',
        ]);

        // THE GOAL'S PERSON MUST BE ONE THE CALLER REACHES (23 Dec 2026, the owner's "team nu"): somebody of another organisation or who does not exist is a 404, and for a reporting
        // manager or a department head a person outside their team is a 403 in its own words. This took `user_id_target` free-form until now, with no check of the organisation at all.
        $owner = $this->performanceSubject($context, $validated['user_id_target']);
        if (!is_int($owner)) {
            return $owner;
        }

        $ownerId = $owner;

        // THE COMPETENCY MUST BE THE CALLER'S OWN. An id is unique to the table,
        // not to a tenant, so an unchecked value here would let one organisation
        // point a goal at another's competency - and the goal would look valid.
        if (!empty($validated['competency_id'])) {
            $ownsIt = DB::table('competency')
                ->where('id', $validated['competency_id'])
                ->where('sub_institute_id', $context['sub_institute_id'])
                ->exists();
            if (!$ownsIt) {
                return response()->json([
                    'status'  => 0,
                    'message' => 'That competency is not in your organisation.',
                ], 422);
            }
        }
        unset($validated['user_id_target']);

        // Derive cycle/department from the linked review so the Goals tab can be
        // filtered by the same dimensions as the reviews table.
        $review = !empty($validated['review_id'])
            ? DB::table('s_performance_reviews')
                ->where('sub_institute_id', $tenant)
                ->whereNull('deleted_at')
                ->find($validated['review_id'])
            : null;

        // A review that is not in the caller's organisation (or not there at all) is a 404: it used to be accepted and stored as the goal's review (cold review of 24 Dec 2026, CR-9).
        if (!empty($validated['review_id']) && !$review) {
            return $this->performanceError('Review not found', 404);
        }

        // A goal is not written into the review of somebody the caller does not reach (the review's goals are read by that person and by HR).
        if ($review && !$this->performanceReachesReview($context, $review)) {
            return $this->performanceOutsideTeam();
        }

        // A goal is not added to a CLOSED cycle (25 Dec 2026): neither the cycle the request names nor the cycle of the review it is about may be closed (a goal is stored with both).
        if ($closed = CycleLock::refusalAny($tenant, [$validated['cycle_id'] ?? null, $review->cycle_id ?? null])) {
            return $this->performanceError($closed, 422);
        }

        $goal = PerformanceGoal::create(array_merge($validated, [
            'sub_institute_id' => $tenant,
            'user_id'          => $ownerId,
            'cycle_id'         => $validated['cycle_id'] ?? ($review->cycle_id ?? null),
            'department_id'    => $review->department_id ?? $this->departmentOf($tenant, $ownerId),
            'category'         => $validated['category'] ?? 'kra',
            'status'           => $validated['status'] ?? 'draft',
            'progress'         => $validated['progress'] ?? 0,
            'created_by'       => $context['user_id'],
            'updated_by'       => $context['user_id'],
        ]));

        $this->logPerformanceActivity(
            $tenant,
            $context['user_id'],
            'created_goal',
            'added goal "' . $goal->title . '" for ' . ($this->resolveActorName($ownerId) ?? 'an employee'),
            'goal',
            $goal->id,
            $goal->title,
            null,
            $goal->review_id ? (int) $goal->review_id : null,
            $goal->cycle_id ? (int) $goal->cycle_id : null
        );

        $this->recordGoalFact($tenant, $goal);

        return $this->performanceResponse($this->presentModel($tenant, $goal, $context), 'Goal created', 201);
    }

    /** PUT /api/performance/goals/{id} */
    public function update(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $goal = PerformanceGoal::where('sub_institute_id', $tenant)->find($id);

        if (!$goal) {
            return $this->performanceError('Goal not found', 404);
        }

        // The goal of a person outside the caller's team is not theirs to change: a reporting manager or a department head reaches their team only (23 Dec 2026).
        if (!$this->performanceReaches($context, (int) $goal->user_id)) {
            return $this->performanceOutsideTeam();
        }

        $validated = $request->validate([
            'title'          => 'sometimes|required|string|max:191',
            'description'    => 'nullable|string',
            'category'       => 'nullable|in:kra,kpi,okr,competency,project',
            'weightage'      => 'nullable|numeric|min:0|max:100',
            'metric'         => 'nullable|string|max:191',
            'target_value'   => 'nullable|string|max:100',
            'achieved_value' => 'nullable|string|max:100',
            'unit'           => 'nullable|string|max:30',
            'start_date'     => 'nullable|date',
            'due_date'       => 'nullable|date',
            'progress'       => 'nullable|integer|min:0|max:100',
            'status'         => 'nullable|in:draft,active,achieved,partially_achieved,missed,cancelled',
            'self_rating'    => 'nullable|numeric|min:0|max:10',
            'manager_rating' => 'nullable|numeric|min:0|max:10',
            'manager_comments' => 'nullable|string',
        ]);

        // A person who is not HR does not write the manager's side of their OWN goal (SELF-REVIEW-AND-AUDIT-CONTRACT C4, 23 Dec 2026; the same rule their own review got in the cold review
        // of that day): the routes admit every reporting manager and department head and this asked nothing about whose goal it was, so a manager could rate themselves. What else was sent
        // is saved and `ignored` names what was dropped; when nothing else was sent there is nothing to save and the answer is a refusal. HR, executives and auditors keep every key.
        $ignored = [];
        if ($this->performanceIsOwnRecordOfNonHr($context, $goal->user_id)) {
            $ignored = array_values(array_intersect(array_keys($validated), self::MANAGER_SIDE));
            $validated = array_diff_key($validated, array_flip($ignored));

            if ($ignored !== [] && $validated === []) {
                return $this->performanceError('You may not rate your own goal.', 403, ['ignored' => $ignored]);
            }
        }

        // A goal of a CLOSED cycle is not changed (25 Dec 2026), whichever of its cycle and its review's cycle is the closed one. Asked after the answers about whose goal it is, so a caller who
        // may not change it is told that first.
        if ($closed = CycleLock::refusalAny($tenant, [$goal->cycle_id], [$goal->review_id])) {
            return $this->performanceError($closed, 422);
        }

        // The owner is never reassigned by an edit: accepting a user column here
        // is exactly how a record gets silently transferred to the actor.
        $changes = $this->diffPerformanceChanges($goal->getOriginal(), $validated, self::AUDIT_LABELS);

        $goal->fill($validated);
        $goal->updated_by = $context['user_id'];
        $goal->save();

        if (!empty($changes)) {
            $this->logPerformanceActivity(
                $tenant,
                $context['user_id'],
                'updated_goal',
                'updated goal "' . $goal->title . '"',
                'goal',
                $goal->id,
                $goal->title,
                $changes,
                $goal->review_id ? (int) $goal->review_id : null,
                $goal->cycle_id ? (int) $goal->cycle_id : null
            );
        }

        $this->recordGoalFact($tenant, $goal);

        // `ignored` names what the caller sent and may not write, so a silent drop cannot read as a successful save of it (the same answer as the review's).
        return $this->performanceResponse($this->presentModel($tenant, $goal, $context), 'Goal updated', 200, $ignored ? ['ignored' => $ignored] : []);
    }

    /** DELETE /api/performance/goals/{id} */
    public function destroy(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $goal = PerformanceGoal::where('sub_institute_id', $tenant)->find($id);

        if (!$goal) {
            return $this->performanceError('Goal not found', 404);
        }

        // The goal of a person outside the caller's team is not theirs to remove (23 Dec 2026).
        if (!$this->performanceReaches($context, (int) $goal->user_id)) {
            return $this->performanceOutsideTeam();
        }

        // A person who is not HR does not delete their OWN goal (C4): the routes admit every reporting manager and department head, and a manager would be removing the goal that
        // somebody else is to rate. HR, executives and auditors keep every key.
        if ($this->performanceIsOwnRecordOfNonHr($context, $goal->user_id)) {
            return $this->performanceError('You may not delete your own goal.', 403);
        }

        // A goal of a CLOSED cycle is not removed (25 Dec 2026).
        if ($closed = CycleLock::refusalAny($tenant, [$goal->cycle_id], [$goal->review_id])) {
            return $this->performanceError($closed, 422);
        }

        $title = $goal->title;
        $reviewId = $goal->review_id;
        $cycleId = $goal->cycle_id;

        $goal->deleted_by = $context['user_id'];
        $goal->save();
        $goal->delete();

        app(EventRecorder::class)->record(
            'performance_goal.changed',
            $tenant,
            'goal',
            (int) $id,
            $context['user_id'] !== null ? (int) $context['user_id'] : null,
            ['action' => 'remove']
        );

        $this->logPerformanceActivity(
            $tenant,
            $context['user_id'],
            'deleted_goal',
            'deleted goal "' . $title . '"',
            'goal',
            (int) $id,
            $title,
            null,
            $reviewId ? (int) $reviewId : null,
            $cycleId ? (int) $cycleId : null
        );

        return $this->performanceResponse(['id' => (int) $id], 'Goal deleted');
    }

    /* ------------------------------------------------------------------ */

    /**
     * Goal-[:TARGETS]->Competency and Person-[:HAS_GOAL]->Goal (Phase 9,
     * item 5), from store()/update(). `competency_id` travels unconditionally -
     * Neo4jProjector re-verifies it against the tenant before writing the
     * TARGETS edge, same discipline as this controller's own store() check.
     */
    private function recordGoalFact(int $tenant, PerformanceGoal $goal): void
    {
        app(EventRecorder::class)->record(
            'performance_goal.changed',
            $tenant,
            'goal',
            (int) $goal->id,
            $goal->updated_by ? (int) $goal->updated_by : null,
            [
                'action'           => 'upsert',
                'user_id'          => (int) $goal->user_id,
                'competency_id'    => $goal->competency_id ? (int) $goal->competency_id : null,
                'title'            => (string) $goal->title,
                'status'           => (string) $goal->status,
                'sub_institute_id' => $tenant,
            ]
        );
    }

    private function baseQuery(int $tenant, array $filters, Request $request)
    {
        $query = DB::table('s_performance_goals as g')
            ->leftJoin('tbluser as emp', 'emp.id', '=', 'g.user_id')
            ->leftJoin('hrms_departments as dept', 'dept.id', '=', 'g.department_id')
            ->leftJoin('s_performance_cycles as c', 'c.id', '=', 'g.cycle_id')
            // the stage of the review the goal belongs to: the manager's rating and comment on a goal are held back from its owner until that review is completed
            ->leftJoin('s_performance_reviews as rv', 'rv.id', '=', 'g.review_id')
            ->where('g.sub_institute_id', $tenant)
            ->whereNull('g.deleted_at')
            ->select([
                'g.*',
                'emp.first_name as emp_first_name',
                'emp.last_name as emp_last_name',
                'emp.user_name as emp_user_name',
                'emp.employee_no as emp_employee_no',
                'dept.department as department_name',
                'c.name as cycle_name',
                'rv.stage as review_stage',
            ]);

        if (!empty($filters['cycle_id'])) {
            $query->where('g.cycle_id', $filters['cycle_id']);
        }

        if (!empty($filters['department_id'])) {
            $query->where('g.department_id', $filters['department_id']);
        }

        if (!empty($filters['category'])) {
            $query->where('g.category', $filters['category']);
        }

        if (!empty($filters['user_id_filter'])) {
            $query->where('g.user_id', $filters['user_id_filter']);
        }

        // Goal status uses its own vocabulary, so it is read separately from the
        // review status filter the shared filter bar sends.
        $goalStatus = $this->activePerfFilter($request->input('goal_status') ?? $request->input('status'));
        if ($goalStatus && in_array($goalStatus, ['draft', 'active', 'achieved', 'partially_achieved', 'missed', 'cancelled'], true)) {
            $query->where('g.status', $goalStatus);
        }

        if (!empty($request->input('review_id'))) {
            $query->where('g.review_id', $request->input('review_id'));
        }

        if (!empty($filters['search'])) {
            $search = '%' . $filters['search'] . '%';
            $query->where(function ($q) use ($search) {
                $q->where('g.title', 'like', $search)
                    ->orWhere('g.metric', 'like', $search)
                    ->orWhere('emp.first_name', 'like', $search)
                    ->orWhere('emp.last_name', 'like', $search)
                    ->orWhere('emp.employee_no', 'like', $search);
            });
        }

        return $query;
    }

    /** The Goals tab header strip: totals by status plus average progress. */
    private function summary(int $tenant, array $filters, Request $request, array $context): array
    {
        $scope = $this->baseQuery($tenant, $filters, $request);
        $this->scopePerformanceToReach($scope, $context, 'g.user_id');

        return [
            'total'        => (clone $scope)->count('g.id'),
            'active'       => (clone $scope)->where('g.status', 'active')->count('g.id'),
            'achieved'     => (clone $scope)->where('g.status', 'achieved')->count('g.id'),
            'missed'       => (clone $scope)->where('g.status', 'missed')->count('g.id'),
            'avg_progress' => (int) round((float) (clone $scope)->avg('g.progress')),
            'total_weight' => round((float) (clone $scope)->sum('g.weightage'), 2),
        ];
    }

    /**
     * One goal. The manager's rating and comment on it are held back from the person it belongs to while the review it is part of is not completed: they are the manager's view of that
     * review (cold review, 23 Dec 2026), and the same rule as the review's own ratings (ResolvesPerformanceContext::reviewIsHeldBack()). A goal that belongs to no review has nothing to wait
     * for.
     */
    private function present($row, ?array $context = null): array
    {
        $employeeName = trim(($row->emp_first_name ?? '') . ' ' . ($row->emp_last_name ?? ''));
        $employeeName = $employeeName !== '' ? $employeeName : ($row->emp_user_name ?? 'Unknown');

        $heldBack = $context !== null && ($row->review_stage ?? null) !== null
            && $this->reviewIsHeldBack($context, (int) $row->user_id, $row->review_stage);

        return [
            'id'            => (int) $row->id,
            'title'         => $row->title,
            'description'   => $row->description,
            'category'      => $row->category,
            'category_label'=> strtoupper((string) $row->category) === 'KRA' || strtoupper((string) $row->category) === 'KPI' || strtoupper((string) $row->category) === 'OKR'
                ? strtoupper((string) $row->category)
                : ucfirst((string) $row->category),
            'weightage'     => $row->weightage !== null ? (float) $row->weightage : null,
            'metric'        => $row->metric,
            'target_value'  => $row->target_value,
            'achieved_value'=> $row->achieved_value,
            'unit'          => $row->unit,
            'progress'      => (int) $row->progress,
            'status'        => $row->status,
            'status_label'  => $this->goalStatusLabel($row->status),
            'start_date'    => $row->start_date,
            'start_label'   => $this->dateLabel($row->start_date),
            'due_date'      => $row->due_date,
            'due_label'     => $this->dateLabel($row->due_date),
            'is_overdue'    => (bool) ($row->due_date
                && !in_array($row->status, ['achieved', 'cancelled'], true)
                && \Carbon\Carbon::parse($row->due_date)->lt(now()->startOfDay())),
            'self_rating'   => $row->self_rating !== null ? (float) $row->self_rating : null,
            'manager_rating'=> $row->manager_rating !== null && !$heldBack ? (float) $row->manager_rating : null,
            'manager_comments' => $heldBack ? null : $row->manager_comments,
            'user_id'       => (int) $row->user_id,
            'employee_name' => $employeeName,
            'employee_initials' => $this->initialsOf($employeeName),
            'employee_no'   => $row->emp_employee_no,
            'department_id'  => $row->department_id ? (int) $row->department_id : null,
            'department'    => $row->department_name,
            'cycle_id'      => $row->cycle_id ? (int) $row->cycle_id : null,
            'cycle'         => $row->cycle_name,
            'review_id'     => $row->review_id ? (int) $row->review_id : null,
        ];
    }

    /** Re-read through the same joins so create/update return the list row shape. */
    private function presentModel(int $tenant, PerformanceGoal $goal, ?array $context = null): array
    {
        $row = DB::table('s_performance_goals as g')
            ->leftJoin('tbluser as emp', 'emp.id', '=', 'g.user_id')
            ->leftJoin('hrms_departments as dept', 'dept.id', '=', 'g.department_id')
            ->leftJoin('s_performance_cycles as c', 'c.id', '=', 'g.cycle_id')
            ->leftJoin('s_performance_reviews as rv', 'rv.id', '=', 'g.review_id')
            ->where('g.id', $goal->id)
            ->select([
                'g.*',
                'emp.first_name as emp_first_name',
                'emp.last_name as emp_last_name',
                'emp.user_name as emp_user_name',
                'emp.employee_no as emp_employee_no',
                'dept.department as department_name',
                'c.name as cycle_name',
                'rv.stage as review_stage',
            ])
            ->first();

        return $this->present($row, $context);
    }

    private function goalStatusLabel(?string $status): ?string
    {
        return match ($status) {
            'draft'              => 'Draft',
            'active'             => 'In Progress',
            'achieved'           => 'Achieved',
            'partially_achieved' => 'Partially Achieved',
            'missed'             => 'Missed',
            'cancelled'          => 'Cancelled',
            default              => $this->statusLabel($status),
        };
    }

    /** The employee's department, preferring one that resolves in the master. */
    private function departmentOf(int $tenant, int $userId): ?int
    {
        $departmentId = DB::table('tbluser')->where('id', $userId)->value('department_id');

        if ($departmentId && DB::table('hrms_departments')
            ->where('id', $departmentId)
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->exists()) {
            return (int) $departmentId;
        }

        // Fall back to the department on the employee's latest review.
        $reviewDepartment = DB::table('s_performance_reviews')
            ->where('sub_institute_id', $tenant)
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->value('department_id');

        return $reviewDepartment ? (int) $reviewDepartment : null;
    }
}
