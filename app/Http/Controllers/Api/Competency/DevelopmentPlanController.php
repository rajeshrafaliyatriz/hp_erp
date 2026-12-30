<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyGap;
use App\Http\Controllers\Controller;
use App\Services\Competency\GraphRagRetriever;
use App\Services\DeepSeekService;
use App\Support\Competency\CompetencyNames;
use App\Services\Competency\EngineSwitches;
use App\Support\Competency\PlanApproval;
use App\Support\Competency\PlanClosing;
use App\Support\Competency\PlanClosingEngine;
use App\Support\Competency\PlanClosingSettings;
use App\Support\Competency\PlanOrigin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Development plans (s_competency_development_plans) for the Development &
 * Career Path Workspace.
 *
 * index/store/destroy already backed the Command Center's "Create Development
 * Plan" quick action; the workspace additionally needs plan metrics, a single
 * plan's detail, edit, the competency gaps behind the plan, its action items
 * and its history. All of that is additive - index() keeps the same route and
 * the same {status,message,data,pagination} envelope and only widens the row
 * shape, so existing consumers keep reading the fields they already read.
 */
class DevelopmentPlanController extends Controller
{
    use \App\Http\Controllers\Concerns\ResolvesJobRoleId;

    use ResolvesCompetencyContext;
    // The ONE gap rule, shared with CompetencyGapController. This controller
    // used to implement its own, from the skill library, scoring unmeasured as
    // zero - see gaps().
    use ResolvesCompetencyGap;

    private const TABLE = 's_competency_development_plans';

    /** The most people one page of the employee picker holds (it was also the whole list's limit before P1). */
    private const PICKER_MAX = 500;

    /** Raw DB status -> the label the workspace renders. */
    private const STATUS_LABELS = [
        'active'    => 'In Progress',
        'completed' => 'Completed',
        'overdue'   => 'Overdue',
        'on_hold'   => 'On Hold',
    ];

    private const SORTABLE = [
        'title'      => 'title',
        'status'     => 'status',
        'progress'   => 'progress',
        'due_date'   => 'due_date',
        'created_at' => 'created_at',
    ];

    /**
     * Columns worth reporting in the Audit Center's Change Summary, with the
     * label that card shows. Bookkeeping columns (updated_by/_at, completed_at)
     * are left out: they move on every edit and would bury the real change.
     */
    private const CHANGE_LABELS = [
        'title'           => 'Plan Title',
        'objective'       => 'Objective',
        'focus_areas'     => 'Focus Areas',
        'user_id'         => 'Employee',
        'competency_id'   => 'Linked Competency',
        'framework_id'    => 'Framework',
        'career_path_id'  => 'Career Path',
        'department_id'   => 'Department',
        'jobrole'         => 'Job Role',
        'status'          => 'Status',
        'progress'        => 'Progress',
        'start_date'      => 'Start Date',
        'due_date'        => 'Due Date',
        'approver_id'     => 'Approver',
        'approval_status' => 'Approval Status',
        // PL2a: who decided, when and why (only ever present in an update while the three decision columns exist)
        'decided_by'      => 'Decided By',
        'decided_at'      => 'Decided At',
        'decision_reason' => 'Decision Reason',
        // PL1: where the plan started, where it must get to, where it came from (only ever present in an update while the columns exist)
        'starting_level'  => 'Starting Level',
        'target_level'    => 'Target Level',
        'source'          => 'Plan Source',
    ];

    /* ================================================================== *
     * List
     * ================================================================== */

    /**
     * GET /competency/development-plans
     *
     * Filters: status, search, department_id, approver_id (plan owner), user_id,
     *          jobrole, career_path_id
     * Sort:    sort=title|status|progress|due_date|created_at, direction=asc|desc
     */
    public function index(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $perPage = min(max((int) $request->input('per_page', 15), 1), 200);
        $page = max((int) $request->input('page', 1), 1);

        $query = DB::table(self::TABLE)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at');

        // QF22: a person sees their own plans and the plans they approve; the readers see every plan. Every filter below is ANDed after this, so none can widen it.
        $this->scopeToWhatTheCallerMayRead($query, $context);

        if ($status = $this->activeFilter($request->input('status'))) {
            $query->where('status', $status);
        }
        if ($search = $this->activeFilter($request->input('search'))) {
            $query->where('title', 'like', "%{$search}%");
        }
        if ($departmentId = $this->activeFilter($request->input('department_id'))) {
            $query->where('department_id', $departmentId);
        }
        if ($approverId = $this->activeFilter($request->input('approver_id'))) {
            $query->where('approver_id', $approverId);
        }
        if ($userId = $this->activeFilter($request->input('user_id_filter'))) {
            $query->where('user_id', $userId);
        }
        if ($jobrole = $this->activeFilter($request->input('jobrole'))) {
            $query->where('jobrole', $jobrole);
        }
        if ($pathId = $this->activeFilter($request->input('career_path_id'))) {
            $query->where('career_path_id', $pathId);
        }
        // Drill-through from a competency's detail panel ("Development Plans").
        if ($competencyId = $this->activeFilter($request->input('competency_id'))) {
            $query->where('competency_id', $competencyId);
        }
        // "Pending my approval" (the workspace checkbox, the Command Center drilldown): the plans the CALLER approves that are still waiting - not every waiting plan (PL2a; it was
        // not filtered by the approver at all). An unidentified caller approves nothing.
        if ($this->activeFilter($request->input('pending_approval'))) {
            $me = (int) ($context['user_id'] ?? 0);
            $query->where('approval_status', PlanApproval::WAITING);
            $me > 0 ? $query->where('approver_id', $me) : $query->whereRaw('1 = 0');
        }

        $total = (clone $query)->count();

        $sortKey = (string) $request->input('sort', 'created_at');
        $column = self::SORTABLE[$sortKey] ?? 'id';
        $direction = strtolower((string) $request->input('direction', 'desc')) === 'asc' ? 'asc' : 'desc';

        $rows = $query->orderBy($column, $direction)->orderByDesc('id')
            ->forPage($page, $perPage)->get();

        return response()->json([
            'status'     => 1,
            'message'    => 'Development plans fetched successfully',
            'data'       => $this->decorateRows($rows, $sid),
            'pagination' => [
                'page'      => $page,
                'per_page'  => $perPage,
                'total'     => $total,
                'last_page' => (int) max(ceil($total / $perPage), 1),
            ],
        ]);
    }

    /**
     * GET /competency/development-plans/metrics
     *
     * The workspace's five KPI cards. "vs last month" deltas compare the count
     * created (or, for completed, finished) in the current calendar month with
     * the previous one.
     */
    public function metrics(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        // QF22: the cards count a person's own plans and own learning; the readers see the organisation's.
        $mine = !$this->competencyReadsEveryone($context);
        $me = (int) ($context['user_id'] ?? 0);

        $base = fn () => $this->scopeToWhatTheCallerMayRead(DB::table(self::TABLE)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at'), $context);

        $monthStart = now()->startOfMonth();
        $prevStart = now()->subMonthNoOverflow()->startOfMonth();

        $createdDelta = function ($table, $column, $extra = null) use ($sid, $monthStart, $prevStart) {
            $scope = function () use ($table, $sid, $extra) {
                $q = DB::table($table)->where('sub_institute_id', $sid)->whereNull('deleted_at');
                if ($extra) {
                    $extra($q);
                }
                return $q;
            };
            $current = $scope()->where($column, '>=', $monthStart)->count();
            $previous = $scope()->where($column, '>=', $prevStart)->where($column, '<', $monthStart)->count();
            return $current - $previous;
        };

        // 1. Active development plans
        $active = (clone $base())->where('status', 'active')->count();

        // 2. In progress = started but not finished; the ring is their mean progress.
        $inProgressQuery = (clone $base())->where('status', 'active')
            ->where('progress', '>', 0)->where('progress', '<', 100);
        $inProgress = (clone $inProgressQuery)->count();
        $avgProgress = (float) ((clone $inProgressQuery)->avg('progress') ?? 0);

        // 3. Completed
        $completed = (clone $base())->where('status', 'completed')->count();
        $completedCurrent = (clone $base())->where('status', 'completed')
            ->whereRaw('COALESCE(completed_at, updated_at) >= ?', [$monthStart])->count();
        $completedPrevious = (clone $base())->where('status', 'completed')
            ->whereRaw('COALESCE(completed_at, updated_at) >= ?', [$prevStart])
            ->whereRaw('COALESCE(completed_at, updated_at) < ?', [$monthStart])->count();

        // 4. Career paths
        $careerPaths = DB::table('s_competency_career_paths')
            ->where('sub_institute_id', $sid)->whereNull('deleted_at')
            ->where('status', '!=', 'archived')->count();

        // 5. Learning assigned by this module. Manual rows use source
        //    'competency'; automatic gap remediation uses 'capability_gap'.
        //    Both belong in this KPI, while LMS-owned rows stay out.
        $learningQuery = fn () => DB::table('lms_assignments')
            ->where('sub_institute_id', $sid)->whereNull('deleted_at')
            ->whereIn('source', ['competency', 'capability_gap'])
            ->when($mine, fn ($q) => $q->where('user_id', $me));
        $learning = $learningQuery()->count();
        $learningCurrent = $learningQuery()->where('created_at', '>=', $monthStart)->count();
        $learningPrevious = $learningQuery()
            ->where('created_at', '>=', $prevStart)->where('created_at', '<', $monthStart)->count();

        return response()->json([
            'status'  => 1,
            'message' => 'Development plan metrics fetched successfully',
            'data'    => [
                'active_plans'          => $active,
                'active_plans_delta'    => $createdDelta(self::TABLE, 'created_at', fn ($q) => $this->scopeToWhatTheCallerMayRead($q->where('status', 'active'), $context)),
                'in_progress'           => $inProgress,
                'in_progress_percent'   => (int) round($avgProgress),
                'completed'             => $completed,
                'completed_delta'       => $completedCurrent - $completedPrevious,
                'career_paths'          => $careerPaths,
                'career_paths_delta'    => $createdDelta('s_competency_career_paths', 'created_at'),
                'learning_assigned'     => $learning,
                'learning_delta'        => $learningCurrent - $learningPrevious,
                'total_plans'           => (clone $base())->count(),
                'overdue'               => (clone $base())->where('status', 'overdue')->count(),
                'on_hold'               => (clone $base())->where('status', 'on_hold')->count(),
                'pending_approval'      => (clone $base())->where('approval_status', 'pending_approval')->count(),
            ],
        ]);
    }

    /**
     * GET /competency/development-plans/owners
     *
     * The "Approver: All" dropdown (called "Plan Owner" before PL2a) - only users who actually approve a plan in
     * this tenant, so the filter can never produce an empty result set.
     */
    public function owners(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        // QF22: the "Approver" filter is for the readers; for everybody else it is empty (an empty list, not an error, so their screen does not break).
        if (!$this->competencyReadsEveryone($context)) {
            return response()->json(['status' => 1, 'message' => 'Plan owners fetched successfully', 'data' => []]);
        }

        $ids = DB::table(self::TABLE)
            ->where('sub_institute_id', $sid)->whereNull('deleted_at')
            ->whereNotNull('approver_id')->where('approver_id', '!=', 0)
            ->distinct()->pluck('approver_id')->all();

        $users = $this->userMap($ids);

        $data = [];
        foreach ($ids as $id) {
            $user = $users[$id] ?? null;
            $data[] = [
                'value' => (string) $id,
                'label' => $user['name'] ?? ('User ' . $id),
            ];
        }
        usort($data, fn ($a, $b) => strcasecmp($a['label'], $b['label']));

        return response()->json([
            'status'  => 1,
            'message' => 'Plan owners fetched successfully',
            'data'    => $data,
        ]);
    }

    /**
     * GET /competency/employee-options[?search=&page=&per_page=]
     *
     * Employee picker for "Create Development Plan", "Assign Learning", the certification register and Recruitment.
     * Their current job role is resolved the same way the rest of the module
     * does it - jobtitle_id first, then allocated_standards, which is what this
     * tenant actually populates.
     *
     * P1 (GAP27, owner decision 3 of 7 Dec 2026): EVERYBODY in the caller's authorised organisation, and nobody outside it. There is deliberately no role tier (a recruiter is not a
     * record reader and still needs the list). The organisation is the TOKEN's: a group administrator who entered a branch holds the branch's delegate token and so sees the branch; a
     * user of the parent organisation sees the parent. A person who is switched off (`status` 0 - which is also what a group delegate is) or deleted never appears, and a job role is
     * named only if it belongs to the same organisation.
     *
     * It used to stop silently at 500 people. Now it is paged: `page` (1-based) and `per_page` (1-500, default 500, so an older client that sends neither still gets what it always got)
     * and the answer says how many people there are (`pagination.total`, `has_more`), so a picker can say "500 of 620" and a search - by first name, last name, both together, or
     * employee number - reaches anybody. Order is stable (first name, last name, id), so the pages together are everybody exactly once.
     */
    public function employees(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        // people who work here TODAY: signed in, not deleted, and whose last working day has not passed (S2 / E: one rule, App\Support\CurrentEmployee)
        $query = \App\Support\CurrentEmployee::constrain(
            DB::table('tbluser')->where('sub_institute_id', $sid),
            \App\Domain\MasterSetup\TenantClock::today((int) $sid)
        );

        if ($search = $this->activeFilter($request->input('search'))) {
            // every word must match the first name, the last name or the employee number, so "Asha Rao" finds Asha Rao
            foreach (preg_split('/\s+/', trim($search)) ?: [] as $word) {
                if ($word === '') {
                    continue;
                }
                $query->where(function ($q) use ($word) {
                    $q->where('first_name', 'like', "%{$word}%")
                        ->orWhere('last_name', 'like', "%{$word}%")
                        ->orWhere('employee_no', 'like', "%{$word}%");
                });
            }
        }

        $total = (clone $query)->count();
        $perPage = (int) $request->input('per_page', self::PICKER_MAX);
        $perPage = $perPage < 1 ? self::PICKER_MAX : min($perPage, self::PICKER_MAX);
        $page = max((int) $request->input('page', 1), 1);

        $users = $query->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->offset(($page - 1) * $perPage)->limit($perPage)
            ->get(['id', 'first_name', 'last_name', 'employee_no', 'jobtitle_id', 'department_id', 'allocated_standards']);

        $roleIds = [];
        foreach ($users as $u) {
            $roleId = $u->jobtitle_id ?: $this->firstNumeric($u->allocated_standards);
            if ($roleId) {
                $roleIds[$u->id] = $roleId;
            }
        }

        // only this organisation's own roles are named: a person whose title points at another organisation's role shows no role
        $roles = $roleIds
            ? DB::table('s_user_jobrole')->where('sub_institute_id', $sid)->whereIn('id', array_values($roleIds))->whereNull('deleted_at')
                ->pluck('jobrole', 'id')->all()
            : [];

        $data = $users->map(function ($u) use ($roleIds, $roles) {
            $first = trim((string) $u->first_name);
            $last = trim((string) $u->last_name);
            $name = trim($first . ' ' . $last) ?: ('User ' . $u->id);
            $roleId = $roleIds[$u->id] ?? null;

            return [
                'id'            => (int) $u->id,
                'name'          => $name,
                'initials'      => strtoupper(substr($first ?: $name, 0, 1) . substr($last, 0, 1)) ?: strtoupper(substr($name, 0, 2)),
                'employee_no'   => $u->employee_no,
                'jobrole'       => $roleId ? ($roles[$roleId] ?? null) : null,
                'jobrole_id'    => $roleId && isset($roles[$roleId]) ? (int) $roleId : null,
                'department_id' => $u->department_id ? (int) $u->department_id : null,
            ];
        })->all();

        return response()->json([
            'status'     => 1,
            'message'    => 'Employees fetched successfully',
            'data'       => $data,
            'pagination' => [
                'page'      => $page,
                'per_page'  => $perPage,
                'total'     => $total,
                'last_page' => (int) max(ceil($total / $perPage), 1),
                'has_more'  => ($page * $perPage) < $total,
            ],
        ]);
    }

    /* ================================================================== *
     * Single plan
     * ================================================================== */

    /** GET /competency/development-plans/{id} */
    public function show(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $plan = $this->readablePlan($context, $id);
        if ($plan instanceof JsonResponse) {
            return $plan;
        }

        $data = $this->decorateRows(collect([$plan]), $sid)[0];

        // Next milestone = earliest still-open action.
        $next = DB::table('s_competency_plan_actions')
            ->where('plan_id', $plan->id)->whereNull('deleted_at')
            ->whereIn('status', ['pending', 'in_progress'])
            ->orderByRaw('due_date IS NULL, due_date asc')
            ->orderBy('sequence')->first();

        $data['objective'] = $plan->objective;
        $data['focus_areas'] = $this->splitList($plan->focus_areas);
        $data['career_path'] = $plan->career_path_id
            ? DB::table('s_competency_career_paths')
                ->where('id', $plan->career_path_id)->whereNull('deleted_at')
                ->select('id', 'name', 'status')->first()
            : null;
        $data['next_milestone'] = $next ? [
            'id'       => (int) $next->id,
            'title'    => $next->title,
            'status'   => $next->status,
            'due_date' => $this->humanDate($next->due_date),
        ] : null;
        $data['action_counts'] = [
            'total'     => DB::table('s_competency_plan_actions')->where('plan_id', $plan->id)->whereNull('deleted_at')->count(),
            'completed' => DB::table('s_competency_plan_actions')->where('plan_id', $plan->id)->whereNull('deleted_at')->where('status', 'completed')->count(),
        ];
        // PL2a: who decided the plan, when and why. The key exists only for an approved or rejected plan whose decision is known: a plan that is waiting, or has no approver, answers
        // exactly as it did before this step (older readers see no new key).
        if (($decision = $this->decisionOf($plan, (int) $sid)) !== null) {
            $data['decision'] = $decision;
        }
        // PL2b: what closing this plan means for THIS caller - only while the organisation has switched on "a plan closes only when the gap is met". The key is absent otherwise, so every
        // organisation that has not chosen it (all of them today) and every older reader sees exactly the answer they always did.
        // The automatic target-based close contract is deployed together with
        // the plan-origin/link columns. Before that migration exists, preserve
        // the old response shape even though the new default is ON.
        if (PlanOrigin::available() && PlanClosingSettings::isOn((int) $sid)) {
            $data['closing'] = $this->closingView($context, $plan, $data['action_counts']['total']);
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Development plan fetched successfully',
            'data'    => $data,
        ]);
    }

    public function store(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        // PL1: the three origin columns, only while they exist. While they are absent those keys are ignored exactly as before.
        $origin = PlanOrigin::available();

        $validator = Validator::make($request->all(), $this->planRules(true, $origin), [], PlanOrigin::attributes());

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        // PL1: a competency the plan points at must be one of THIS organisation (the form now sends it; a number from another organisation is refused).
        $competencyId = (int) $request->input('competency_id');
        if ($competencyId > 0 && !PlanOrigin::competencyIsThisOrganisations((int) $context['sub_institute_id'], $competencyId)) {
            return $this->competencyRefusal();
        }

        // PL2a: the approver must be a person of THIS organisation (a plan waiting for somebody who cannot open it would wait for ever).
        $approverId = PlanApproval::approverId($request->input('approver_id'));
        if ($approverId !== null && !PlanApproval::approverIsThisOrganisations((int) $context['sub_institute_id'], $approverId)) {
            return $this->approverRefusal();
        }

        /*
         * THE SUBJECT MUST BE SOMEBODY IN THIS ORGANISATION.
         *
         * `user_id_target` was validated only as `integer`, so a foreign-tenant id
         * could be written into the owner column while the row carried THIS
         * tenant's sub_institute_id - the same defect as
         * LearningAssignmentController's unchecked user_ids[].
         *
         * competencySubject() answers both halves: 404 for an id outside the
         * caller's tenant, 403 for a subject a non-elevated caller may not
         * touch. The route gate limits this to managers and HR, so in practice this is
         * the tenant half - which is exactly the half a role gate cannot do.
         */
        $subjectId = (int) ($request->input('user_id_target') ?: $request->input('user_id'));

        if ($subjectId > 0) {
            $subject = $this->competencyPeopleSubject($context, $subjectId);

            if (!is_int($subject)) {
                return $subject;
            }
        }
        // resolved once: the plan stores it, and the target level is read through it (PL1)
        $jobroleId = $this->resolveJobRoleIdFromRequest($request, (int) $context['sub_institute_id']);

        $id = DB::table(self::TABLE)->insertGetId([
            'sub_institute_id' => $context['sub_institute_id'],
            'title'            => $request->input('title'),
            'objective'        => $request->input('objective'),
            'focus_areas'      => $this->joinList($request->input('focus_areas')),
            'user_id'          => $request->input('user_id_target') ?: $request->input('user_id'),
            'competency_id'    => $request->input('competency_id'),
            'framework_id'     => $request->input('framework_id'),
            'career_path_id'   => $request->input('career_path_id'),
            'department_id'    => $request->input('department_id'),
            // The id is what the merge, renames and every id-based reader use;
            // the name stays because ~20 screens still read it. NULL when the
            // name is ambiguous - ResolvesJobRoleId refuses to guess.
            'jobrole'          => $request->input('jobrole'),
            'jobrole_id' => $jobroleId,
            'status'           => $request->input('status', 'active'),
            'progress'         => (int) $request->input('progress', 0),
            'start_date'       => $request->input('start_date'),
            'due_date'         => $request->input('due_date'),
            'approver_id'      => $request->input('approver_id'),
            // PL2a: naming an approver puts the plan in their queue; nobody decides it until they do (the word is only ever changed by the decision step)
            'approval_status'  => $request->input('approver_id') ? PlanApproval::WAITING : null,
            'created_by'       => $context['user_id'],
            'updated_by'       => $context['user_id'],
            'created_at'       => now(),
            'updated_at'       => now(),
        ] + ($origin ? $this->newPlanOrigin($request, (int) $context['sub_institute_id'], $subjectId, $competencyId, $jobroleId) : []));

        $this->logCompetencyActivity(
            $context['sub_institute_id'],
            $context['user_id'],
            'created_development_plan',
            'Created development plan "' . $request->input('title') . '"',
            'development_plan',
            $id,
            $request->input('title')
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Development plan created successfully',
            'data'    => ['id' => $id],
        ], 201);
    }

    /** PUT /competency/development-plans/{id} */
    public function update(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $plan = $this->findPlan($id, $sid);
        if (!$plan) {
            return response()->json(['status' => 0, 'message' => 'Development plan not found'], 404);
        }

        // PL1: the three origin columns, only while they exist. While they are absent those keys are ignored exactly as before.
        $origin = PlanOrigin::available();

        $validator = Validator::make($request->all(), $this->planRules(false, $origin), [], PlanOrigin::attributes());
        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        // PL2a: the approval word is decided by the approval step and never typed into a form. The word the plan already holds is accepted (an older client may re-send it); any other is
        // refused, and nothing - not even the title in the same request - is written.
        if ($request->has('approval_status') && PlanApproval::state($request->input('approval_status')) !== PlanApproval::state($plan->approval_status)) {
            $message = 'Use the approval step to approve or reject a plan.';

            return response()->json(['status' => 0, 'message' => $message, 'errors' => ['approval_status' => [$message]]], 422);
        }

        // PL2b: while the organisation closes plans only when the gap is met, a form cannot set a plan that has a competency to Completed - that is the close step's job (the status a
        // plan already holds, re-sent on every save, is not a change). A plan with no competency is edited as always. Checked last-to-first so a switch that is off costs nothing.
        if ($request->input('status') === PlanClosing::STATUS_CLOSED && $plan->status !== PlanClosing::STATUS_CLOSED && PlanClosingSettings::isOn((int) $sid)
            && ($request->has('competency_id') ? (int) $request->input('competency_id') : (int) $plan->competency_id) > 0) {
            $message = PlanClosing::refusalToCompleteByEdit();

            return response()->json(['status' => 0, 'message' => $message, 'errors' => ['status' => [$message]]], 422);
        }

        // PL1: a competency the plan is MOVED to must be one of this organisation. The id the plan already holds is not checked: older plans hold skill-era ids that a client may re-send.
        if ($request->has('competency_id')) {
            $movedTo = (int) $request->input('competency_id');
            if ($movedTo > 0 && $movedTo !== (int) $plan->competency_id && !PlanOrigin::competencyIsThisOrganisations((int) $sid, $movedTo)) {
                return $this->competencyRefusal();
            }
        }

        // PL2a: a NEW approver must be a person of this organisation. Re-sending the one the plan already has (the form does on every save) is not a change and is not checked.
        $newApprover = $request->has('approver_id') ? PlanApproval::approverId($request->input('approver_id')) : null;
        $oldApprover = PlanApproval::approverId($plan->approver_id);
        if ($newApprover !== null && $newApprover !== $oldApprover && !PlanApproval::approverIsThisOrganisations((int) $sid, $newApprover)) {
            return $this->approverRefusal();
        }

        $update = ['updated_by' => $context['user_id'], 'updated_at' => now()];

        foreach (['title', 'objective', 'competency_id', 'framework_id', 'career_path_id',
                  'department_id', 'jobrole', 'start_date', 'due_date', 'approver_id'] as $field) {
            if ($request->has($field)) {
                $value = $request->input($field);
                // The editor submits "" to clear a field; store that as NULL so
                // the detail panel falls back to its empty state.
                $update[$field] = ($value === '' && $field !== 'title') ? null : $value;
            }
        }
        if ($request->has('focus_areas')) {
            $update['focus_areas'] = $this->joinList($request->input('focus_areas'));
        }
        if ($request->has('user_id_target')) {
            // Same tenant + ownership check as store(): a retarget is a
            // create in every respect that matters here.
            $newOwner = (int) $request->input('user_id_target');

            if ($newOwner > 0) {
                $subject = $this->competencyPeopleSubject($context, $newOwner);

                if (!is_int($subject)) {
                    return $subject;
                }
            }

            $update['user_id'] = $request->input('user_id_target');
        }
        if ($request->has('progress')) {
            $update['progress'] = (int) $request->input('progress');
        }
        if ($request->has('status')) {
            $update['status'] = $request->input('status');
            // Stamp/clear the completion time so the "Plans Completed vs last
            // month" metric stays truthful.
            if ($request->input('status') === 'completed' && !$plan->completed_at) {
                $update['completed_at'] = now();
                $update['progress'] = 100;
            } elseif ($request->input('status') !== 'completed') {
                $update['completed_at'] = null;
            }
        }
        // PL2a: who the plan waits for. No approver = no approval word (as before). A DIFFERENT approver = the plan waits for them, whatever it was (a different person must decide;
        // an old decision never stands for a new approver). The SAME approver re-sent = nothing changes (the form sends it on every save).
        $backToWaiting = false;
        if ($request->has('approver_id')) {
            if ($newApprover === null) {
                // cleared: no approver, no approval word. (Nothing to clear when there was none: a plan approved without an approver keeps its word.)
                if ($oldApprover !== null) {
                    $update['approval_status'] = null;
                }
            } elseif ($newApprover !== $oldApprover) {
                $update['approval_status'] = PlanApproval::WAITING;
                $backToWaiting = in_array(PlanApproval::state($plan->approval_status), [PlanApproval::APPROVED, PlanApproval::REJECTED], true);
            } else {
                $update['approval_status'] = $plan->approval_status ?: PlanApproval::WAITING;
            }
        }
        // the old decision's who / when / why go with the decision (the audit row keeps them)
        if (PlanApproval::available()
            && in_array(PlanApproval::state($plan->approval_status), [PlanApproval::APPROVED, PlanApproval::REJECTED], true)
            && array_key_exists('approval_status', $update)
            && PlanApproval::state($update['approval_status']) !== PlanApproval::state($plan->approval_status)) {
            $update['decided_by'] = null;
            $update['decided_at'] = null;
            $update['decision_reason'] = null;
        }
        if ($origin) {
            $update += $this->editedPlanOrigin($request, $plan, $update, (int) $sid);
        }

        DB::table(self::TABLE)->where('id', $plan->id)->update($update);

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'updated_development_plan',
            'Updated development plan "' . ($update['title'] ?? $plan->title) . '"' . ($backToWaiting ? ' - approver changed, waiting for a new decision' : ''),
            'development_plan',
            (int) $plan->id,
            $update['title'] ?? $plan->title,
            $this->diffChanges($plan, $update, self::CHANGE_LABELS)
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Development plan updated successfully',
            'data'    => ['id' => (int) $plan->id],
        ]);
    }

    /**
     * POST /competency/development-plans/{id}/decision   body: decision = approve | reject, reason (required to reject, at most 500 characters)
     *
     * THE ONE WAY A PLAN IS APPROVED OR REJECTED (PL2a). `update` no longer writes the approval word. Who may decide is PlanApproval's rule: the plan's NAMED approver (a plain employee
     * qualifies - so the route is open to any signed-in person and THIS method decides), or administrator / HR; never the plan's own person unless administrator / HR, and never a
     * manager who is merely a manager. Order of the refusals: another organisation's plan is 404 FIRST (a 403 never confirms it exists), then 403 who, then 422 the words, then 409 the state.
     * The decision stamps who / when / why when the three draft-migration columns exist, and ALWAYS leaves one audit row with the decider as actor and the reason in its description
     * (which is where `show` reads the decision back from while the columns are absent).
     */
    public function decide(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];
        $me = (int) ($context['user_id'] ?? 0);

        $plan = $this->findPlan($id, $sid);
        if (!$plan) {
            return response()->json(['status' => 0, 'message' => 'Development plan not found'], 404);
        }

        $refusal = PlanApproval::refusalToDecide(PlanApproval::approverId($plan->approver_id), (int) $plan->user_id, $me, PlanApproval::callerIsHr($me));
        if ($refusal !== null) {
            return response()->json(['status' => 0, 'message' => $refusal], 403);
        }

        $problem = PlanApproval::problemWithDecision($request->input('decision'), $request->input('reason'));
        if ($problem !== null) {
            return response()->json(['status' => 0, 'message' => $problem, 'errors' => ['decision' => [$problem]]], 422);
        }
        $decision = (string) $request->input('decision');
        $reason = PlanApproval::cleanReason($request->input('reason'));

        $conflict = PlanApproval::conflict(PlanApproval::state($plan->approval_status), $decision);
        if ($conflict !== null) {
            return response()->json(['status' => 0, 'message' => $conflict], 409);
        }

        $update = ['approval_status' => PlanApproval::stateAfter($decision), 'updated_by' => $me, 'updated_at' => now()];
        if (PlanApproval::available()) {
            $update += ['decided_by' => $me, 'decided_at' => now(), 'decision_reason' => $reason];
        }

        // only if the plan is still in the state this decision was made against: two deciders at once cannot both win
        $written = DB::table(self::TABLE)
            ->where('id', $plan->id)
            ->where('sub_institute_id', $sid)
            ->where('approval_status', $plan->approval_status)
            ->update($update);
        if ($written === 0) {
            return response()->json(['status' => 0, 'message' => 'This plan was just decided by somebody else. Reload it to see the decision.'], 409);
        }

        $this->logCompetencyActivity(
            $sid,
            $me,
            $decision === 'approve' ? PlanApproval::VERB_APPROVED : PlanApproval::VERB_REJECTED,
            PlanApproval::describe($decision, (string) $plan->title, $reason),
            'development_plan',
            (int) $plan->id,
            $plan->title,
            $this->diffChanges($plan, $update, self::CHANGE_LABELS)
        );

        $fresh = $this->findPlan($plan->id, $sid);

        return response()->json([
            'status'  => 1,
            'message' => $decision === 'approve' ? 'Plan approved' : 'Plan rejected',
            'data'    => [
                'id'              => (int) $plan->id,
                'approval_status' => $fresh->approval_status,
                'decision'        => $this->decisionOf($fresh, $sid),
            ],
        ]);
    }

    /**
     * PL2a: who decided a plan, when and why, as the detail panel shows it: NULL unless the plan is approved or rejected. From the three columns when they hold it, otherwise from the
     * audit row the decision wrote (a plan decided before the migration, or on a host that has not run it). A logged decision only counts if it is the one the plan is in now.
     *
     * @return array{by_id: int|null, by_name: string|null, at: string|null, at_label: string|null, reason: string|null}|null
     */
    private function decisionOf(object $plan, int $sid): ?array
    {
        $state = PlanApproval::state($plan->approval_status);
        if (!in_array($state, [PlanApproval::APPROVED, PlanApproval::REJECTED], true)) {
            return null;
        }

        if (isset($plan->decided_by) && (int) $plan->decided_by > 0) {
            $by = (int) $plan->decided_by;
            $name = $this->userMap([$by])[$by]['name'] ?? null;
            $at = $plan->decided_at ? (string) $plan->decided_at : null;

            return ['by_id' => $by, 'by_name' => $name, 'at' => $at, 'at_label' => $this->humanDate($at), 'reason' => $plan->decision_reason ?: null];
        }

        $logged = PlanApproval::decisionFromLog($sid, (int) $plan->id);
        if ($logged === null || $logged['decision'] !== $state) {
            return null;
        }

        return [
            'by_id'    => $logged['by_id'],
            'by_name'  => $logged['by_name'],
            'at'       => $logged['at'],
            'at_label' => $this->humanDate($logged['at']),
            'reason'   => $logged['reason'],
        ];
    }

    /** PL2a: the refusal for an approver who is not a person of this organisation. 422, like every other bad value on this form. */
    private function approverRefusal(): JsonResponse
    {
        $message = 'That approver is not in this organisation.';

        return response()->json(['status' => 0, 'message' => $message, 'errors' => ['approver_id' => [$message]]], 422);
    }

    /**
     * POST /competency/development-plans/{id}/close   body: reason (optional; at most 500 characters)
     *
     * THE WAY A PLAN IS CLOSED WHEN THE ORGANISATION HAS SWITCHED ON "A PLAN CLOSES ONLY WHEN THE GAP IS MET" (PL2b; PlanClosing explains the whole rule). With the switch off the endpoint
     * refuses (409): plans complete by themselves, as they always have, and nothing here is reachable.
     *
     *   - The ONE engine (PlanClosingEngine) is asked about the plan's competency for the plan's person. `met` closes the plan. Any other word is a 409 that says the engine's word
     *     ("Still a gap: ...", "Unverified: ...", "Stale: re-check first. ...") and carries it in `errors.capability`, so the screen can offer "Close with a reason".
     *   - A people manager or HR who sends a `reason` closes it anyway: the reason and the engine's word go into the audit row's description (verb completed_development_plan_with_reason).
     *     The named approver may close a plan the engine shows as met, but may not override it. A plan with no competency closes without being measured (nothing to re-measure).
     *   - The plan's own person never closes their own plan. Another organisation's plan is 404 FIRST (a 403 never confirms it exists), then 403 who, then 422 the words, then 409 the state.
     *   - Progress is left as it is: a plan closed early says so honestly (2 of 3 actions) rather than being painted 100 percent.
     *
     * The route is open to any signed-in person (the named approver may be a plain employee, like the decision step); THIS method is the gate. The route line is the lead's.
     */
    public function close(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = (int) $context['sub_institute_id'];
        $me = (int) ($context['user_id'] ?? 0);

        $plan = $this->findPlan($id, $sid);
        if (!$plan) {
            return response()->json(['status' => 0, 'message' => 'Development plan not found'], 404);
        }

        $isManager = PlanApproval::callerIsPeopleManager($me);
        $refusal = PlanClosing::refusalToClose((int) $plan->user_id, $me, PlanApproval::approverId($plan->approver_id), $isManager);
        if ($refusal !== null) {
            return response()->json(['status' => 0, 'message' => $refusal], 403);
        }

        $problem = PlanClosing::problemWithReason($request->input('reason'));
        if ($problem !== null) {
            return response()->json(['status' => 0, 'message' => $problem, 'errors' => ['reason' => [$problem]]], 422);
        }
        $reason = PlanApproval::cleanReason($request->input('reason'));

        if (!PlanClosingSettings::isOn($sid)) {
            return response()->json(['status' => 0, 'message' => PlanClosing::switchedOff()], 409);
        }

        $block = PlanClosing::stateBlock($plan->status, PlanApproval::state($plan->approval_status));
        if ($block !== null) {
            return response()->json(['status' => 0, 'message' => $block], 409);
        }

        // a plan with no competency has nothing to re-measure: it closes, as it always did
        $verdict = null;
        $overridden = false;
        if ((int) $plan->competency_id > 0) {
            $verdict = (new PlanClosingEngine())->verdict($plan, $sid);

            if (!PlanClosing::isMet($verdict['state'])) {
                if ($reason === null) {
                    $message = PlanClosing::sentence($verdict, app(EngineSwitches::class)->for($sid));

                    return response()->json([
                        'status'  => 0,
                        'message' => $message,
                        'errors'  => ['capability' => [$verdict['state']]],
                        'data'    => ['state' => $verdict['state'], 'word' => PlanClosing::word($verdict['state']), 'level' => $verdict['level'], 'required' => $verdict['required'], 'can_override' => $isManager],
                    ], 409);
                }
                if (!$isManager) {
                    return response()->json(['status' => 0, 'message' => PlanClosing::refusalToOverride()], 403);
                }
                $overridden = true;
            }
        }

        $update = ['status' => PlanClosing::STATUS_CLOSED, 'completed_at' => now(), 'updated_by' => $me, 'updated_at' => now()];

        // only if the plan is still in the state this close was judged against: two closers at once cannot both win
        $written = DB::table(self::TABLE)
            ->where('id', $plan->id)
            ->where('sub_institute_id', $sid)
            ->where('status', $plan->status)
            ->update($update);
        if ($written === 0) {
            return response()->json(['status' => 0, 'message' => 'This plan was just changed by somebody else. Reload it to see where it stands.'], 409);
        }

        $this->logCompetencyActivity(
            $sid,
            $me,
            $overridden ? PlanClosing::VERB_CLOSED_WITH_REASON : PlanClosing::VERB_CLOSED,
            PlanClosing::describe((string) $plan->title, $verdict, $reason),
            'development_plan',
            (int) $plan->id,
            $plan->title,
            $this->diffChanges($plan, $update, self::CHANGE_LABELS)
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Plan closed',
            'data'    => [
                'id'                 => (int) $plan->id,
                'status'             => PlanClosing::STATUS_CLOSED,
                'status_label'       => self::STATUS_LABELS[PlanClosing::STATUS_CLOSED],
                'progress'           => (int) $plan->progress,
                'closed_with_reason' => $overridden,
                'capability'         => $verdict === null ? null : ['state' => $verdict['state'], 'word' => PlanClosing::word($verdict['state'])],
            ],
        ]);
    }

    /**
     * PL2b: what closing this plan means for the caller - the `closing` object of `show`, drawn only while the organisation has switched the rule on. The booleans are the server's own
     * answer for THIS caller (the same rules `close` enforces), so the screen mirrors nothing.
     *
     * @return array{on: bool, applies: bool, awaiting: bool, may_close: bool, may_override: bool}
     */
    private function closingView(array $context, object $plan, int $actionCount): array
    {
        $me = (int) ($context['user_id'] ?? 0);
        $competency = $plan->competency_id ? (int) $plan->competency_id : null;
        $isManager = PlanApproval::callerIsPeopleManager($me);

        $mayClose = $competency !== null
            && PlanClosing::refusalToClose((int) $plan->user_id, $me, PlanApproval::approverId($plan->approver_id), $isManager) === null
            && PlanClosing::stateBlock($plan->status, PlanApproval::state($plan->approval_status)) === null;

        return [
            'on'           => true,
            // a plan with no competency completes by itself, as before: nothing to re-measure and no Close action
            'applies'      => $competency !== null,
            'awaiting'     => PlanClosing::awaitingClose(true, $plan->status, (int) $plan->progress, $competency, $actionCount),
            'may_close'    => $mayClose,
            'may_override' => $mayClose && $isManager,
        ];
    }

    public function destroy(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $plan = $this->findPlan($id, $context['sub_institute_id']);
        if (!$plan) {
            return response()->json(['status' => 0, 'message' => 'Development plan not found'], 404);
        }

        DB::table(self::TABLE)->where('id', $plan->id)->update([
            'deleted_at' => now(),
            'deleted_by' => $context['user_id'],
        ]);

        $this->logCompetencyActivity(
            $context['sub_institute_id'],
            $context['user_id'],
            'deleted_development_plan',
            'Deleted development plan "' . $plan->title . '"',
            'development_plan',
            (int) $plan->id,
            $plan->title
        );

        return response()->json(['status' => 1, 'message' => 'Development plan deleted successfully']);
    }

    /* ================================================================== *
     * Plan detail tabs
     * ================================================================== */

    /**
     * GET /competency/development-plans/{id}/gaps
     *
     * "Competency Gaps" tab. Computed, not stored: the employee's current levels
     * (s_skill_matrix) against the levels their job role requires
     * (s_user_skill_jobrole) - exactly the comparison
     * EmployeeCompetencyProfileController@show already makes for the profile
     * screen, narrowed to the gaps this plan exists to close.
     */
    public function gaps(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $plan = $this->readablePlan($context, $id);
        if ($plan instanceof JsonResponse) {
            return $plan;
        }

        if (!$plan->user_id) {
            return response()->json([
                'status'  => 1,
                'message' => 'Competency gaps fetched successfully',
                'data'    => [
                    'jobrole'          => $plan->jobrole,
                    'jobrole_id'       => null,
                    'competency_gaps'  => ['items' => [], 'summary' => $this->emptyGapSummary()],
                    'skill_gaps'       => ['items' => [], 'summary' => $this->emptyGapSummary()],
                    'items'            => [],
                    'summary'          => $this->emptyGapSummary(),
                ],
            ]);
        }

        /*
         * ── TWO ARMS, NAMED, AND THEY ARE NOT THE SAME QUESTION ─────────────
         *
         * This method used to return ONE unlabelled list built from the SKILL
         * library, under a heading that said "Competency". It was a second gap
         * engine standing beside `CompetencyGapController`, and it disagreed
         * with it in the way that matters most:
         *
         *     $currentLevel = $held ? (int) $held->skill_level : 0;
         *
         * Measured on live before this change: **3,873 gap rows, of which 3,328
         * (85.9%) were items nobody had ever assessed, shown as shortfalls**,
         * and 55 of 164 plans displayed a person failing every requirement when
         * the truth was that nobody had rated them.
         *
         *   competency_gaps - the ASSESSMENT arm. ProficiencyService over
         *                     jobrole_competency_map, through the one shared
         *                     rule in ResolvesCompetencyGap. No arithmetic here.
         *   skill_gaps      - the GUIDANCE arm. s_user_skill_jobrole against
         *                     s_skill_matrix, kept because it is what 161 of 164
         *                     plans actually have - but NEVER called a
         *                     competency gap, and no longer scoring unrated
         *                     items as zero.
         */

        // ── the assessment arm ──────────────────────────────────────────────
        $jobroleId = $plan->jobrole_id
            ?? $this->resolveJobroleIdByName($sid, $plan->jobrole);

        $competencyGaps = $jobroleId
            ? $this->competencyGapFor((int) $sid, (int) $plan->user_id, (int) $jobroleId)
            : ['competencies' => [], 'mandatory_below_required' => [], 'coverage' => []];

        $compItems = array_map(fn ($c) => [
            'competency_id' => $c['competency_id'],
            'name'          => $c['competency_name'],
            'code'          => $c['competency_code'],
            'required'      => $c['required_proficiency'],
            // NULL means UNMEASURED. Never 0 - a zero asserts a score of
            // nothing, which is a different and much worse claim.
            'current'       => $c['measured_level'],
            'gap'           => $c['gap'],
            'state'         => $c['state'],
            'is_mandatory'  => $c['is_mandatory'],
            'coverage'      => $c['coverage'],
            'is_focus'      => $this->isFocusArea((string) $c['competency_name'], $plan->focus_areas),
        ], $competencyGaps['competencies']);

        // ── the guidance arm ────────────────────────────────────────────────
        $required = $plan->jobrole
            ? DB::table('s_user_skill_jobrole')
                ->where('sub_institute_id', $sid)
                ->where('jobrole', $plan->jobrole)
                ->whereNull('deleted_at')
                ->get()
                ->keyBy('skill')
            : collect();

        $current = DB::table('s_skill_matrix as m')
            ->join('s_users_skills as s', 'm.skill_id', '=', 's.id')
            ->where('m.user_id', $plan->user_id)
            ->whereNull('m.deleted_at')
            ->whereNull('s.deleted_at')
            ->get(['s.id as skill_id', 's.title', 's.category', 'm.skill_level', 'm.updated_at'])
            ->keyBy('title');

        $skillItems = [];
        foreach ($required as $skillName => $row) {
            /*
             * `s_user_skill_jobrole.proficiency_level` IS A VARCHAR holding a
             * mixture. Measured on live: 84,222 numeric (1-6), plus 35
             * "Advanced", 96 "Intermediate", 26 "Basic" and one empty.
             *
             * `(int) 'Advanced'` is 0 - and the old code then compared an
             * unrated skill's 0 against that 0 and called it **MET**. That is
             * how 54 requirements on live were reported as satisfied by people
             * nobody had assessed against targets nobody could read.
             *
             * A word is not a level on this scale. It is NOT guessed at a
             * number - mapping Basic/Intermediate/Advanced onto 1-6 would
             * invent a target somebody could then be measured against, the same
             * refusal `FrameworkController::normaliseProficiency()` makes when
             * it turns an out-of-scale value into NULL rather than clamping it.
             */
            $requiredLevel = is_numeric($row->proficiency_level) && (int) $row->proficiency_level > 0
                ? (int) $row->proficiency_level
                : null;

            $held = $current->get($skillName);

            // THE FIX. `$held ? ... : 0` is gone: an unrated skill is
            // NOT ASSESSED and has no gap, because there is nothing to
            // subtract from. It is counted in its own bucket below.
            $currentLevel = $held ? (int) $held->skill_level : null;

            $state = match (true) {
                $requiredLevel === null           => 'no_target',
                $currentLevel === null            => 'not_assessed',
                $currentLevel >= $requiredLevel   => 'met',
                default                           => 'gap',
            };

            $skillItems[] = [
                // `skill_id`, NOT `competency_id`. This field was named for one
                // id-space and filled from another, and those ids were then
                // saved onto plan actions - 47 action rows and 14 plan rows on
                // live hold a skill id in a competency column because of it.
                'skill_id'      => $held ? (int) $held->skill_id : null,
                'name'          => (string) $skillName,
                'category'      => $held->category ?? null,
                'required'      => $requiredLevel,
                // The stored text, shown as-is where it is not a number, so a
                // reader sees "Advanced" and knows to fix it rather than
                // wondering why the row has no target.
                'required_raw'  => (string) $row->proficiency_level,
                'current'       => $currentLevel,
                'gap'           => $state === 'gap' ? $requiredLevel - $currentLevel : null,
                'state'         => $state,
                'is_focus'      => $this->isFocusArea((string) $skillName, $plan->focus_areas),
                'last_assessed' => $held && $held->updated_at ? $this->humanDate($held->updated_at) : null,
            ];
        }

        // Biggest shortfall first, then the states with nothing to act on -
        // a known shortfall is more actionable than an unknown one.
        $rank = fn (array $i) => match ($i['state']) {
            'gap' => 0, 'met' => 1, 'not_assessed' => 2, default => 3,
        };
        $order = fn (array $a, array $b) => [$rank($a), -($a['gap'] ?? 0)]
            <=> [$rank($b), -($b['gap'] ?? 0)]
                ?: strcasecmp($a['name'], $b['name']);
        usort($skillItems, $order);
        usort($compItems, $order);

        return response()->json([
            'status'  => 1,
            'message' => 'Competency gaps fetched successfully',
            'data'    => [
                'jobrole'    => $plan->jobrole,
                'jobrole_id' => $jobroleId ? (int) $jobroleId : null,

                'competency_gaps' => [
                    'items'                    => $compItems,
                    'summary'                  => $this->gapSummary($compItems),
                    'mandatory_below_required' => $competencyGaps['mandatory_below_required'],
                    // Distinguishes "this role has no competency requirements
                    // yet" from "this role is fully met" - identical on screen
                    // otherwise, and only the first has a next action.
                    'has_requirements'         => $compItems !== [],
                    'jobrole_resolved'         => $jobroleId !== null,
                ],

                'skill_gaps' => [
                    'items'   => $skillItems,
                    'summary' => $this->gapSummary($skillItems),
                ],

                /*
                 * LEGACY KEYS, kept so an un-deployed client does not break on
                 * the way past. They carry the SKILL arm, which is what they
                 * always carried - but with `not_assessed` no longer counted as
                 * a gap, so even an old client stops reporting false shortfalls.
                 */
                'items'   => $skillItems,
                'summary' => $this->gapSummary($skillItems),
            ],
        ]);
    }

    /**
     * One summary shape for both arms.
     *
     * `not_assessed` IS ITS OWN NUMBER and is not folded into either `met` or
     * `gaps`. `met_percent` is the share of what was MEASURED, so a role with
     * two of thirty items assessed cannot report 93% met by counting the
     * twenty-eight nobody looked at.
     */
    private function gapSummary(array $items): array
    {
        $count = fn (string $state) => count(array_filter($items, fn ($i) => $i['state'] === $state));

        $met         = $count('met');
        $gaps        = $count('gap');
        // `unmeasured` is the competency arm's word for it, `not_assessed` the
        // skill arm's. One summary counts both rather than each arm carrying a
        // shape of its own.
        $notAssessed = $count('not_assessed') + $count('unmeasured');
        $noTarget    = $count('no_target');
        $measured    = $met + $gaps;
        // FO1d request (Track N): while an organisation has a capability-engine switch on, a row can also read `unverified` (only the person has rated it) or `stale` (the newest rating is
        // old). They are in `total` and in neither `met` nor `gaps` nor `measured`, so they get their own numbers - but ONLY when there is one, so with every switch off the summary has
        // exactly the keys it always had.
        $unverified  = $count('unverified');
        $stale       = $count('stale');

        return [
            'total'        => count($items),
            'met'          => $met,
            'gaps'         => $gaps,
            'not_assessed' => $notAssessed,
            // A requirement whose level is not a number on this scale - live
            // holds 157 reading "Advanced" / "Intermediate" / "Basic". Counted
            // apart because the fix is to correct the data, not to assess
            // somebody.
            'no_target'    => $noTarget,
            'measured'     => $measured,
            // The share of what was MEASURED. A role with two of thirty items
            // assessed cannot report 93% met by counting the twenty-eight
            // nobody looked at.
            'met_percent'  => $measured > 0 ? (int) round($met / $measured * 100) : 0,
        ] + ($unverified > 0 ? ['unverified' => $unverified] : []) + ($stale > 0 ? ['stale' => $stale] : []);
    }

    /** GET /competency/development-plans/{id}/actions */
    public function actions(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $plan = $this->readablePlan($context, $id);
        if ($plan instanceof JsonResponse) {
            return $plan;
        }

        // QF3: the competency name used to be `s_users_skills.title` joined on the bare id - another organisation's skill for every tenant-6 row. CompetencyNames
        // resolves each saved id in THIS organisation, competency or skill, by the rule documented there.
        $rows = DB::table('s_competency_plan_actions as a')
            ->where('a.plan_id', $id)
            ->where('a.sub_institute_id', $sid)
            ->whereNull('a.deleted_at')
            ->orderBy('a.sequence')
            ->orderBy('a.id')
            ->get(['a.*']);

        $competencyNames = CompetencyNames::resolveMany(
            (int) $sid,
            $rows->map(fn ($r) => ['id' => $r->competency_id, 'saved_at' => $r->created_at ?? null])->all()
        );

        $owners = $this->userMap($rows->pluck('owner_id')->filter()->all());

        $data = $rows->map(fn ($r, $i) => [
            'id'              => (int) $r->id,
            'title'           => $r->title,
            'description'     => $r->description,
            'action_type'     => $r->action_type,
            'status'          => $r->status,
            'competency_id'   => $r->competency_id ? (int) $r->competency_id : null,
            'competency_name' => $competencyNames[$i] ?? null,
            'owner_id'        => $r->owner_id ? (int) $r->owner_id : null,
            'owner_name'      => $r->owner_id ? ($owners[$r->owner_id]['name'] ?? null) : null,
            'due_date'        => $r->due_date,
            'due_date_label'  => $this->humanDate($r->due_date),
            'completed_at'    => $this->humanDate($r->completed_at),
            'sequence'        => (int) $r->sequence,
        ])->all();

        return response()->json([
            'status'  => 1,
            'message' => 'Plan actions fetched successfully',
            'data'    => $data,
        ]);
    }

    /**
     * GET /competency/development-plans/{id}/narrative
     *
     * "What training closes this employee's gaps?" — grounded ONLY in the
     * plan's own structure and its actions' progress, never in gaps()'
     * figures. gaps() compares against the legacy skill system, which can be
     * out of date against the KASBA rating system CompetencyGapController/
     * RoleFitController/CompetencyProfileController read instead. Narrating
     * gaps() here would risk presenting a different picture of this same
     * employee's gaps than those already give.
     */
    public function narrative(Request $request, $id, DeepSeekService $ai)
    {
        $planResponse = $this->show($request, $id);
        $planPayload = json_decode((string) $planResponse->getContent(), true) ?: [];

        if (($planPayload['status'] ?? 0) !== 1) {
            return $planResponse;
        }

        $actionsResponse = $this->actions($request, $id);
        $actionsPayload = json_decode((string) $actionsResponse->getContent(), true) ?: [];
        $actions = ($actionsPayload['status'] ?? 0) === 1 ? ($actionsPayload['data'] ?? []) : [];

        $plan = $planPayload['data'];

        if (!$ai->isConfigured()) {
            return response()->json(['status' => 1, 'data' => ['plan' => $plan, 'actions' => $actions, 'narrative' => null]]);
        }

        try {
            $narrative = trim($ai->chat([
                ['role' => 'system', 'content' => $this->narrativeSystemPrompt()],
                ['role' => 'user', 'content' => $this->narrativeUserPrompt($plan, $actions)],
            ]));
        } catch (Throwable $e) {
            return response()->json(['status' => 1, 'data' => ['plan' => $plan, 'actions' => $actions, 'narrative' => null]]);
        }

        return response()->json(['status' => 1, 'data' => ['plan' => $plan, 'actions' => $actions, 'narrative' => $narrative]]);
    }

    private function narrativeSystemPrompt(): string
    {
        return 'You are summarising one employee\'s development plan for their manager. Use only the facts '
            . 'given - never invent a competency, date, or figure not present in the input. Focus on progress: '
            . 'what has been completed, what is next (the next milestone), and whether the plan is on track '
            . 'against its due date. Do not describe skill gaps or required levels - none are given to you, '
            . 'and inventing them would be a fabrication. Keep the answer to 3-5 sentences of plain language.';
    }

    /** @param array<string,mixed> $plan @param array<int,array<string,mixed>> $actions */
    private function narrativeUserPrompt(array $plan, array $actions): string
    {
        $lines = [sprintf(
            'Plan: "%s" for %s, status %s, %d%% progress, due %s.',
            $plan['title'] ?? 'Untitled',
            $plan['employee_name'] ?? 'this employee',
            $plan['status_label'] ?? $plan['status'] ?? 'unknown',
            $plan['progress'] ?? 0,
            $plan['due_date_label'] ?? 'no due date set'
        )];

        if (!empty($plan['objective'])) {
            $lines[] = 'Objective: ' . $plan['objective'];
        }

        if (!empty($plan['focus_areas'])) {
            $lines[] = 'Focus areas: ' . implode(', ', (array) $plan['focus_areas']);
        }

        if (!empty($plan['next_milestone'])) {
            $lines[] = sprintf(
                'Next milestone: "%s" (%s), due %s.',
                $plan['next_milestone']['title'],
                $plan['next_milestone']['status'],
                $plan['next_milestone']['due_date'] ?? 'no due date'
            );
        }

        $counts = $plan['action_counts'] ?? ['total' => 0, 'completed' => 0];
        $lines[] = sprintf('Actions: %d completed of %d total.', $counts['completed'], $counts['total']);

        if ($actions !== []) {
            $lines[] = '';
            $lines[] = 'All actions:';
            foreach ($actions as $a) {
                $lines[] = sprintf(
                    '- %s (%s, %s)%s',
                    $a['title'],
                    $a['action_type'] ?: 'training',
                    $a['status'],
                    $a['due_date_label'] ? ', due ' . $a['due_date_label'] : ''
                );
            }
        }

        return implode("\n", $lines);
    }

    /**
     * GET /competency/development-plans/{id}/explain
     *
     * Graph-grounded explanation of WHY this plan was recommended - which of
     * the employee's job-role competency requirements are not yet met, and
     * the KASBA items `GraphRagRetriever` (Phase 7.4) finds behind each one.
     *
     * A SEPARATE, ADDITIVE ENDPOINT - NOT A CHANGE TO narrative() ABOVE.
     * narrative() is deliberately grounded ONLY in the plan's own structure
     * and explicitly does NOT cite gaps(), because gaps()'s "skill_gaps" arm
     * compares against the legacy skill system, which can disagree with the
     * KASBA rating system - see that method's own docblock. This endpoint
     * needs a deterministic gap to explain, so it uses `competencyGapFor()`
     * (the SAME trait `CompetencyGapController` and `SkillMatchingController`
     * already call, via `ResolvesCompetencyGap`) - i.e. gaps()'s
     * "competency_gaps" arm, never the skill arm - because that is exactly
     * the KASBA-based requirement structure `GraphRagRetriever` itself reads
     * (`JobRole`-REQUIRES_COMPETENCY->`Competency`, `Person`-RATED->
     * `KasbaItem` - see that class's own docblock). Pairing the graph with
     * the skill arm instead would reproduce the exact disagreement
     * narrative() was written to avoid.
     *
     * THE GAP CALCULATION ITSELF IS UNCHANGED. The graph context adds
     * grounding for the narrative's WORDING ONLY, same as
     * `CompetencyGapController::narrative()` and
     * `SkillMatchingController::explainMatch()` - it never recomputes or
     * overrides the SQL gap numbers from `competencyGapFor()`.
     *
     * SAME FAILURE-CODE DISCIPLINE AS THE SIBLING ENDPOINTS: no employee on
     * the plan, no job role resolved, or no requirements defined all return
     * 200 with `explanation: null` and a message saying why (there is no gap
     * to explain, not an error); no AI configured -> 503; a graph outage
     * degrades to gap-only grounding rather than failing the endpoint; the
     * AI call itself failing -> 502. Never a fabricated answer.
     */
    public function explain(Request $request, $id, DeepSeekService $ai, GraphRagRetriever $graph)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $plan = $this->findPlan($id, $sid);
        if (!$plan) {
            return response()->json(['status' => 0, 'message' => 'Development plan not found'], 404);
        }

        if (!$plan->user_id) {
            return response()->json([
                'status'  => 1,
                'data'    => ['plan_id' => (int) $plan->id, 'jobrole_id' => null, 'gap' => null, 'explanation' => null],
                'message' => 'This plan has no employee assigned, so there is nothing to explain.',
            ]);
        }

        // Same resolution gaps() uses: prefer the stored id, fall back to the
        // stored name resolving to EXACTLY ONE job role.
        $jobroleId = $plan->jobrole_id ?? $this->resolveJobroleIdByName($sid, $plan->jobrole);

        if (!$jobroleId) {
            return response()->json([
                'status'  => 1,
                'data'    => ['plan_id' => (int) $plan->id, 'jobrole_id' => null, 'gap' => null, 'explanation' => null],
                'message' => 'No job role resolved for this plan, so there is nothing to compare against.',
            ]);
        }

        // THE DETERMINISTIC NUMBER - unchanged, reused from the one place
        // this comparison lives (ResolvesCompetencyGap). See this method's
        // own docblock on why this is competencyGapFor(), not gaps()'s
        // skill_gaps arm.
        $gap = $this->competencyGapFor((int) $sid, (int) $plan->user_id, (int) $jobroleId);

        if ($gap['competencies'] === []) {
            return response()->json([
                'status'  => 1,
                'data'    => ['plan_id' => (int) $plan->id, 'jobrole_id' => (int) $jobroleId, 'gap' => $gap, 'explanation' => null],
                'message' => 'This job role has no competency requirements defined yet.',
            ]);
        }

        if (!$ai->isConfigured()) {
            return response()->json(['status' => 0, 'message' => 'No AI model is configured.'], 503);
        }

        /*
         * Tenant ownership, re-checked in SQL before any Cypher runs - the
         * graph has no sub_institute_id property to filter on (see
         * GraphRagRetriever's own docblock), so this is the only place that
         * boundary is enforced. Same two checks
         * SkillMatchingController::explainMatch() already makes; $plan was
         * already tenant-scoped by findPlan(), but the employee and job role
         * ids it carries are re-verified here rather than trusted, same
         * discipline CompetencyGapController::narrative() applies.
         */
        $userOwned = DB::table('tbluser')->where('id', $plan->user_id)->where('sub_institute_id', $sid)->exists();
        $jobroleOwned = DB::table('s_user_jobrole')->where('id', $jobroleId)->where('sub_institute_id', $sid)->whereNull('deleted_at')->exists();

        $graphContext = null;
        if ($userOwned && $jobroleOwned) {
            try {
                $graphContext = $graph->contextFor((int) $sid, (int) $plan->user_id, (int) $jobroleId);
            } catch (Throwable $e) {
                // A graph outage degrades the explanation to gap-only
                // grounding, same as GraphRagRetriever's own "never
                // fabricate" rule - it does not fail the whole endpoint.
                $graphContext = null;
            }
        }

        try {
            $explanation = $ai->chat([
                ['role' => 'system', 'content' => $this->planExplanationSystemPrompt()],
                ['role' => 'user', 'content' => $this->planExplanationUserPrompt($plan, $gap, $graphContext)],
            ]);
        } catch (Throwable $e) {
            return response()->json(['status' => 0, 'message' => 'The explanation could not be generated.'], 502);
        }

        return response()->json([
            'status' => 1,
            'data'   => [
                'plan_id'     => (int) $plan->id,
                'jobrole_id'  => (int) $jobroleId,
                'gap'         => $gap,
                'explanation' => trim($explanation),
            ],
        ]);
    }

    private function planExplanationSystemPrompt(): string
    {
        return 'You are explaining, to a manager, WHY this development plan was recommended for this employee - '
            . 'i.e. which of their job role\'s competency requirements are not yet met. Use only the facts given '
            . 'in the message - never invent a competency name, rating, or requirement that is not present in '
            . 'the input. Lead with mandatory requirements that are not met, since those are the most '
            . 'consequential finding; only mention a non-mandatory gap if nothing mandatory is short. A "Graph '
            . 'context" section, if present, is for explaining WHY - e.g. which KASBA items sit under a short '
            . 'competency, and what this person\'s own rated items show - never for a new number or a '
            . 'different verdict than the gap data above it. If every requirement is met or unmeasured, say so '
            . 'plainly rather than inventing a shortfall. Keep the answer to 2-4 sentences of plain language.';
    }

    /**
     * @param object $plan raw row from findPlan()
     * @param array{competencies:array,mandatory_below_required:array,coverage:array} $gap
     * @param array{required_competencies:array,person_ratings:array}|null $graphContext
     */
    private function planExplanationUserPrompt(object $plan, array $gap, ?array $graphContext): string
    {
        $lines = [sprintf('Development plan: "%s".', $plan->title)];

        if (!empty($plan->objective)) {
            $lines[] = 'Objective: ' . $plan->objective;
        }

        foreach ($gap['competencies'] as $c) {
            $lines[] = sprintf(
                '- %s (%s): required %d, %s%s',
                $c['competency_name'],
                $c['competency_code'] ?: 'no code',
                $c['required_proficiency'],
                $c['state'],
                $c['measured_level'] !== null ? sprintf(', measured %.1f', $c['measured_level']) : ''
            );
        }

        if ($gap['mandatory_below_required'] !== []) {
            $lines[] = '';
            $lines[] = 'Mandatory requirements not met:';
            foreach ($gap['mandatory_below_required'] as $m) {
                $lines[] = sprintf(
                    '- %s / %s: rated %d, required %d',
                    $m['competency_name'],
                    $m['kasba_type'],
                    $m['rating'],
                    $m['required']
                );
            }
        }

        $lines[] = '';
        $lines[] = sprintf(
            'Coverage: %d competencies required, %d unmeasured.',
            $gap['coverage']['competencies_required'] ?? 0,
            $gap['coverage']['competencies_unmeasured'] ?? 0
        );

        // Graph context, clearly labelled as grounding, never as new figures -
        // see the system prompt's own instruction on this section.
        if ($graphContext !== null && $graphContext['required_competencies'] !== []) {
            $lines[] = '';
            $lines[] = 'Graph context (for grounding and explanation only, not for new numbers):';
            foreach ($graphContext['required_competencies'] as $rc) {
                $itemNames = array_map(
                    fn ($item) => sprintf('%s #%d', $item['kasba_type'], $item['item_id']),
                    $rc['kasba_items']
                );
                $lines[] = sprintf(
                    '- %s has %d KASBA item(s)%s',
                    $rc['name'] ?: ('competency #' . $rc['competency_id']),
                    count($rc['kasba_items']),
                    $itemNames !== [] ? ': ' . implode(', ', $itemNames) : ''
                );
            }
            if ($graphContext['person_ratings'] !== []) {
                $lines[] = sprintf('This person has %d rated KASBA item(s) on record in the graph.', count($graphContext['person_ratings']));
            }
        }

        return implode("\n", $lines);
    }

    /** POST /competency/development-plans/{id}/actions */
    public function storeAction(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $plan = $this->findPlan($id, $sid);
        if (!$plan) {
            return response()->json(['status' => 0, 'message' => 'Development plan not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'title'         => 'required|string|max:191',
            'description'   => 'nullable|string',
            'action_type'   => 'nullable|in:milestone,training,mentoring,project,reading,other',
            'status'        => 'nullable|in:pending,in_progress,completed,blocked',
            'competency_id' => 'nullable|integer',
            'owner_id'      => 'nullable|integer',
            'due_date'      => 'nullable|date',
            'sequence'      => 'nullable|integer|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $status = $request->input('status', 'pending');

        $actionId = DB::table('s_competency_plan_actions')->insertGetId([
            'sub_institute_id' => $sid,
            'plan_id'          => (int) $plan->id,
            'title'            => $request->input('title'),
            'description'      => $request->input('description'),
            'action_type'      => $request->input('action_type', 'milestone'),
            'status'           => $status,
            'competency_id'    => $request->input('competency_id'),
            'owner_id'         => $request->input('owner_id') ?: $plan->user_id,
            'due_date'         => $request->input('due_date'),
            'completed_at'     => $status === 'completed' ? now() : null,
            'sequence'         => (int) $request->input('sequence', 0),
            'created_by'       => $context['user_id'],
            'updated_by'       => $context['user_id'],
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $progress = $this->syncPlanProgress((int) $plan->id, $sid, $context['user_id']);

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'added_plan_action',
            'Added action "' . $request->input('title') . '" to plan "' . $plan->title . '"',
            // Stays on the plan, not the action: history() filters this feed by
            // subject_type='development_plan' + the plan id to build the plan's
            // own "Notes & History" tab.
            'development_plan',
            (int) $plan->id,
            $plan->title
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Plan action created successfully',
            'data'    => ['id' => $actionId, 'plan_progress' => $progress],
        ], 201);
    }

    /** PUT /competency/development-plans/{id}/actions/{actionId} */
    public function updateAction(Request $request, $id, $actionId)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $plan = $this->findPlan($id, $sid);
        if (!$plan) {
            return response()->json(['status' => 0, 'message' => 'Development plan not found'], 404);
        }

        /*
         * PL2a (DEC20): THE PERSON A PLAN IS FOR TICKS THEIR OWN ACTIONS.
         *
         * The route used to be gated to managers, so an employee could not tick their own action. The route is now open to any signed-in person, which makes THIS the gate:
         *   - a people-manager keeps every field exactly as before, in every state of the plan;
         *   - the plan's own person may change ONLY `status`, and only while the plan is not waiting for approval and was not rejected; any other key is a named 403, a waiting or
         *     rejected plan is a 409 - and a refused request writes nothing;
         *   - anybody else (a colleague, even the named approver when they are a plain employee) is refused.
         * "Own" is the plan's person, never the action's `owner_id` (NULL on all 377 organisation-1 actions). Another organisation's plan was 404 above, before any of this.
         */
        $me = (int) ($context['user_id'] ?? 0);
        $ownTick = false;
        if (!PlanApproval::callerIsPeopleManager($me)) {
            if ($me <= 0 || (int) $plan->user_id !== $me) {
                return response()->json(['status' => 0, 'message' => 'You can only update the actions of your own development plan.'], 403);
            }

            $offending = PlanApproval::keysThePersonMayNotSend(array_keys($request->all()));
            if ($offending !== []) {
                return response()->json(['status' => 0, 'message' => PlanApproval::refusalToChange($offending)], 403);
            }

            $block = PlanApproval::actionStatusBlock(PlanApproval::state($plan->approval_status));
            if ($block !== null) {
                return response()->json(['status' => 0, 'message' => $block], 409);
            }

            $ownTick = true;
        }

        $action = DB::table('s_competency_plan_actions')
            ->where('id', $actionId)->where('plan_id', $plan->id)
            ->where('sub_institute_id', $sid)->whereNull('deleted_at')->first();

        if (!$action) {
            return response()->json(['status' => 0, 'message' => 'Plan action not found'], 404);
        }

        // a tick says which status; a request that says nothing to change is not a tick
        if ($ownTick && !in_array($request->input('status'), ['pending', 'in_progress', 'completed', 'blocked'], true)) {
            $message = 'Choose a status for the action: pending, in progress, completed or blocked.';

            return response()->json(['status' => 0, 'message' => $message, 'errors' => ['status' => [$message]]], 422);
        }

        $validator = Validator::make($request->all(), [
            'title'         => 'sometimes|required|string|max:191',
            'description'   => 'nullable|string',
            'action_type'   => 'nullable|in:milestone,training,mentoring,project,reading,other',
            'status'        => 'nullable|in:pending,in_progress,completed,blocked',
            'competency_id' => 'nullable|integer',
            'owner_id'      => 'nullable|integer',
            'due_date'      => 'nullable|date',
            'sequence'      => 'nullable|integer|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $update = ['updated_by' => $context['user_id'], 'updated_at' => now()];
        foreach (['title', 'description', 'action_type', 'competency_id', 'owner_id', 'due_date', 'sequence'] as $field) {
            if ($request->has($field)) {
                $update[$field] = $request->input($field);
            }
        }
        if ($request->has('status')) {
            $update['status'] = $request->input('status');
            $update['completed_at'] = $request->input('status') === 'completed'
                ? ($action->completed_at ?: now())
                : null;
        }

        DB::table('s_competency_plan_actions')->where('id', $action->id)->update($update);

        $progress = $this->syncPlanProgress((int) $plan->id, $sid, $context['user_id']);

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            // Completing an action is the milestone worth reading in the feed,
            // so it gets its own verb rather than a generic update.
            ($request->input('status') === 'completed' && $action->status !== 'completed')
                ? 'completed_plan_action'
                : 'updated_plan_action',
            ($request->input('status') === 'completed' && $action->status !== 'completed' ? 'Completed' : 'Updated')
                . ' action "' . ($update['title'] ?? $action->title) . '" on plan "' . $plan->title . '"',
            'development_plan',
            (int) $plan->id,
            $plan->title,
            $this->diffChanges($action, $update, [
                'title'         => 'Action Title',
                'description'   => 'Description',
                'action_type'   => 'Action Type',
                'status'        => 'Status',
                'competency_id' => 'Linked Competency',
                'owner_id'      => 'Owner',
                'due_date'      => 'Due Date',
                'sequence'      => 'Order',
            ])
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Plan action updated successfully',
            'data'    => ['id' => (int) $action->id, 'plan_progress' => $progress],
        ]);
    }

    /** DELETE /competency/development-plans/{id}/actions/{actionId} */
    public function destroyAction(Request $request, $id, $actionId)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $plan = $this->findPlan($id, $sid);
        if (!$plan) {
            return response()->json(['status' => 0, 'message' => 'Development plan not found'], 404);
        }

        $action = DB::table('s_competency_plan_actions')
            ->where('id', $actionId)->where('plan_id', $plan->id)
            ->where('sub_institute_id', $sid)->whereNull('deleted_at')->first();

        if (!$action) {
            return response()->json(['status' => 0, 'message' => 'Plan action not found'], 404);
        }

        DB::table('s_competency_plan_actions')->where('id', $actionId)->update([
            'deleted_at' => now(),
            'deleted_by' => $context['user_id'],
        ]);

        $progress = $this->syncPlanProgress((int) $plan->id, $sid, $context['user_id']);

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'deleted_plan_action',
            'Removed action "' . $action->title . '" from plan "' . $plan->title . '"',
            'development_plan',
            (int) $plan->id,
            $plan->title
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Plan action deleted successfully',
            'data'    => ['plan_progress' => $progress],
        ]);
    }

    /**
     * GET /competency/development-plans/{id}/history
     *
     * "Notes & History" tab: this plan's slice of the shared competency activity
     * feed (s_competency_activity_log), newest first.
     */
    public function history(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $plan = $this->readablePlan($context, $id);
        if ($plan instanceof JsonResponse) {
            return $plan;
        }

        $rows = DB::table('s_competency_activity_log')
            ->where('sub_institute_id', $sid)
            ->where('subject_type', 'development_plan')
            ->where('subject_id', $plan->id)
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        $data = $rows->map(fn ($r) => [
            'id'          => (int) $r->id,
            'action'      => $r->action,
            'description' => $r->description,
            'by'          => $r->actor_name ?: 'System',
            'date'        => $r->created_at ? date('d M Y, H:i', strtotime($r->created_at)) : null,
        ])->all();

        return response()->json([
            'status'  => 1,
            'message' => 'Plan history fetched successfully',
            'data'    => $data,
        ]);
    }

    /* ================================================================== *
     * Helpers
     * ================================================================== */

    /** @param bool $withOrigin PL1: also validate the three origin keys - pass true only while the columns exist, so while they are absent those keys are ignored exactly as before */
    private function planRules(bool $creating, bool $withOrigin = false): array
    {
        return [
            'title'          => ($creating ? 'required' : 'sometimes|required') . '|string|max:191',
            'objective'      => 'nullable|string',
            'user_id_target' => 'nullable|integer',
            'competency_id'  => 'nullable|integer',
            'framework_id'   => 'nullable|integer',
            'career_path_id' => 'nullable|integer',
            'department_id'  => 'nullable|integer',
            'jobrole'        => 'nullable|string|max:191',
            'status'         => 'nullable|in:active,completed,overdue,on_hold',
            'progress'       => 'nullable|integer|min:0|max:100',
            'start_date'     => 'nullable|date',
            'due_date'       => 'nullable|date',
            'approver_id'    => 'nullable|integer',
        ] + ($withOrigin ? PlanOrigin::rules() : []);
    }

    /** PL1: the refusal for a competency that is not this organisation's (or is deleted). 422, like every other bad value on this form. */
    private function competencyRefusal(): JsonResponse
    {
        $message = 'That competency is not in this organisation.';

        return response()->json(['status' => 0, 'message' => $message, 'errors' => ['competency_id' => [$message]]], 422);
    }

    /**
     * PL1: what an EDIT does to the three origin columns. A key the request carries is stored (null clears it); a key it does not carry is left alone. The one exception: when the edit
     * moves the plan to another competency or another person and says nothing about a level, that level is recorded again for the new pair (or emptied when the engine has none) -
     * it must never sit beside a competency or a person it does not describe. An unrelated edit never touches them, so the level when the plan was made does not drift.
     *
     * @param  object  $plan    the plan as it stood
     * @param  array   $update  what the edit is already going to write
     * @return array<string, int|float|string|null>
     */
    private function editedPlanOrigin(Request $request, object $plan, array $update, int $sid): array
    {
        $given = PlanOrigin::given($request);

        $competencyBefore = (int) $plan->competency_id;
        $competencyAfter = array_key_exists('competency_id', $update) ? (int) $update['competency_id'] : $competencyBefore;
        $personBefore = (int) $plan->user_id;
        $personAfter = array_key_exists('user_id', $update) ? (int) $update['user_id'] : $personBefore;

        if ($competencyAfter === $competencyBefore && $personAfter === $personBefore) {
            return $given;
        }

        // the role the plan names after this edit (jobrole_id is not kept in step by update(), so a changed name is resolved afresh)
        $roleName = array_key_exists('jobrole', $update) ? $update['jobrole'] : $plan->jobrole;
        $jobroleId = array_key_exists('jobrole', $update) || !$plan->jobrole_id
            ? $this->jobRoleIdByName((string) $roleName, $sid)
            : (int) $plan->jobrole_id;

        $derived = $competencyAfter > 0
            ? PlanOrigin::derive($sid, $personAfter > 0 ? $personAfter : null, $competencyAfter, $jobroleId, $competencyAfter !== $competencyBefore ? now() : $plan->created_at)
            : ['starting_level' => null, 'target_level' => null];

        foreach (['starting_level', 'target_level'] as $key) {
            if (!array_key_exists($key, $given)) {
                $given[$key] = $derived[$key];
            }
        }

        return $given;
    }

    /**
     * PL1: the three origin columns of a NEW plan. A value the request carries wins; otherwise the SERVER records the person's level on the competency today (the one roll-up) and
     * what their role requires of it - a level is never typed on a form, and "nobody rated" is NULL, never 0. A plan with no competency has nothing to measure.
     *
     * @return array{starting_level: int|float|null, target_level: int|null, source: string|null}
     */
    private function newPlanOrigin(Request $request, int $sid, int $subjectId, int $competencyId, ?int $jobroleId): array
    {
        $given = PlanOrigin::given($request);
        $derived = $competencyId > 0
            ? PlanOrigin::derive($sid, $subjectId > 0 ? $subjectId : null, $competencyId, $jobroleId, now())
            : ['starting_level' => null, 'target_level' => null];

        return [
            'starting_level' => $given['starting_level'] ?? $derived['starting_level'],
            'target_level'   => $given['target_level'] ?? $derived['target_level'],
            'source'         => $given['source'] ?? null,
        ];
    }

    /**
     * Restrict a plans query to what the caller may read: their own plans and the plans they approve, unless they are one of the readers (QF22). Returns the query.
     */
    private function scopeToWhatTheCallerMayRead($query, array $context)
    {
        if ($this->competencyReadsEveryone($context)) {
            return $query;
        }

        $me = (int) ($context['user_id'] ?? 0);

        return $query->where(function ($q) use ($me) {
            $q->where('user_id', $me)->orWhere('approver_id', $me);
        });
    }

    /**
     * Open a plan for READING (QF22, 5 Dec 2026; gap GAP9). Allowed for: the person the plan is for, the person who approves it, and the roles of SubjectAuthority::RECORD_READERS.
     *
     * Before this, show / gaps / actions / history / narrative looked the plan up by id and tenant only: employee 42 read employee 63's whole plan (measured on the dev backend, tenant 6).
     * One method, so the five views cannot disagree. 404 for a plan of another organisation comes first (findPlan is tenant-scoped), so a 403 never confirms that another organisation's id exists.
     *
     * @return object|JsonResponse the plan row, or the refusal
     */
    private function readablePlan(array $context, $id)
    {
        $plan = $this->findPlan($id, $context['sub_institute_id']);

        if (!$plan) {
            return response()->json(['status' => 0, 'message' => 'Development plan not found'], 404);
        }

        $me = (int) ($context['user_id'] ?? 0);

        if ($me > 0 && ((int) $plan->user_id === $me || (int) $plan->approver_id === $me)) {
            return $plan;
        }

        if ($this->competencyReadsEveryone($context)) {
            return $plan;
        }

        return response()->json(['status' => 0, 'message' => 'You can only open your own development plans.'], 403);
    }

    private function findPlan($id, int $sid)
    {
        return DB::table(self::TABLE)
            ->where('id', $id)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->first();
    }

    /**
     * Widen the raw plan rows with the names the workspace table renders.
     * Employee and owner are resolved in two batched queries, not per row.
     */
    private function decorateRows($rows, int $sid): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $userIds = $rows->pluck('user_id')->merge($rows->pluck('approver_id'))->filter()->unique()->all();
        $users = $this->userMap($userIds);

        $departmentIds = $rows->pluck('department_id')->filter()->unique()->all();
        $departments = [];
        if ($departmentIds) {
            $departments = DB::table('s_user_jobrole')
                ->where('sub_institute_id', $sid)
                ->whereIn('department_id', $departmentIds)
                ->whereNull('deleted_at')
                ->pluck('department', 'department_id')
                ->all();
        }

        // PL1: the competency's name, the starting level, the target and the source - only while the three columns exist, so a back end deployed before the migration answers exactly as before.
        $origin = PlanOrigin::available() ? PlanOrigin::describe($rows, $sid) : null;

        return $rows->map(function ($r) use ($users, $departments, $origin) {
            $employee = $r->user_id ? ($users[$r->user_id] ?? null) : null;
            $owner = $r->approver_id ? ($users[$r->approver_id] ?? null) : null;

            $row = [
                'id'               => (int) $r->id,
                'title'            => $r->title,
                'user_id'          => $r->user_id ? (int) $r->user_id : null,
                'employee_name'    => $employee['name'] ?? null,
                'employee_initials'=> $employee['initials'] ?? null,
                'employee_no'      => $employee['employee_no'] ?? null,
                'jobrole'          => $r->jobrole,
                'department_id'    => $r->department_id ? (int) $r->department_id : null,
                'department'       => $r->department_id ? ($departments[$r->department_id] ?? null) : null,
                'status'           => $r->status,
                'status_label'     => self::STATUS_LABELS[$r->status] ?? ucfirst((string) $r->status),
                'progress'         => (int) $r->progress,
                'start_date'       => $r->start_date,
                'due_date'         => $r->due_date,
                'start_date_label' => $this->humanDate($r->start_date),
                'due_date_label'   => $this->humanDate($r->due_date),
                'approver_id'      => $r->approver_id ? (int) $r->approver_id : null,
                'owner_name'       => $owner['name'] ?? null,
                'owner_initials'   => $owner['initials'] ?? null,
                'approval_status'  => $r->approval_status,
                'competency_id'    => $r->competency_id ? (int) $r->competency_id : null,
                'framework_id'     => $r->framework_id ? (int) $r->framework_id : null,
                'career_path_id'   => isset($r->career_path_id) && $r->career_path_id ? (int) $r->career_path_id : null,
                'completed_at'     => $this->humanDate($r->completed_at),
            ];

            return $origin === null ? $row : $row + $origin[(int) $r->id];
        })->values()->all();
    }

    /** @return array<int, array{name:string, initials:string, employee_no:?string}> */
    private function userMap(array $ids): array
    {
        $ids = array_values(array_filter(array_unique($ids)));
        if (!$ids) {
            return [];
        }

        return DB::table('tbluser')
            ->whereIn('id', $ids)
            ->get(['id', 'first_name', 'last_name', 'employee_no'])
            ->mapWithKeys(function ($u) {
                $first = trim((string) $u->first_name);
                $last = trim((string) $u->last_name);
                $name = trim($first . ' ' . $last) ?: ('User ' . $u->id);
                $initials = strtoupper(substr($first ?: $name, 0, 1) . substr($last, 0, 1));

                return [(int) $u->id => [
                    'name'        => $name,
                    'initials'    => $initials ?: strtoupper(substr($name, 0, 2)),
                    'employee_no' => $u->employee_no,
                ]];
            })
            ->all();
    }

    /**
     * Recompute plan progress from its action items, so the workspace's progress
     * bars reflect real completion instead of a typed-in number. Plans with no
     * actions keep whatever progress was set manually.
     */
    private function syncPlanProgress(int $planId, int $sid, ?int $actorId): ?int
    {
        $total = DB::table('s_competency_plan_actions')
            ->where('plan_id', $planId)->where('sub_institute_id', $sid)->whereNull('deleted_at')->count();

        if ($total === 0) {
            return null;
        }

        $done = DB::table('s_competency_plan_actions')
            ->where('plan_id', $planId)->where('sub_institute_id', $sid)->whereNull('deleted_at')
            ->where('status', 'completed')->count();

        $progress = (int) round($done / $total * 100);

        $update = ['progress' => $progress, 'updated_by' => $actorId, 'updated_at' => now()];
        if ($progress === 100 && $this->lastTickCompletesThePlan($planId, $sid)) {
            $update['status'] = 'completed';
            $update['completed_at'] = now();
        }

        DB::table(self::TABLE)->where('id', $planId)->update($update);

        return $progress;
    }

    /**
     * PL2b: does the last tick complete this plan on its own? Yes - exactly as before - unless the organisation has switched on "a plan closes only when the gap is met" AND the plan names a
     * competency to re-measure: then the plan stays as it is at 100 percent and waits for the close step. Only asked at 100 percent, and with the switch off it costs one read of the
     * settings store (which cannot throw: a switch that cannot be read is off).
     */
    private function lastTickCompletesThePlan(int $planId, int $sid): bool
    {
        if (!PlanClosingSettings::isOn($sid)) {
            return true;
        }

        $competency = DB::table(self::TABLE)->where('id', $planId)->value('competency_id');

        return PlanClosing::completesByItself(true, $competency ? (int) $competency : null);
    }

    /** Comma-separated storage <-> array, mirroring s_user_jobrole.related_jobrole. */
    private function splitList(?string $value): array
    {
        if (!$value) {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $value)), fn ($v) => $v !== ''));
    }

    private function joinList($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            $value = implode(',', array_filter(array_map('trim', $value), fn ($v) => $v !== ''));
        }
        return trim((string) $value) ?: null;
    }

    private function isFocusArea(string $name, ?string $focusAreas): bool
    {
        foreach ($this->splitList($focusAreas) as $area) {
            if (strcasecmp($area, $name) === 0) {
                return true;
            }
        }
        return false;
    }

    /** First numeric entry of a CSV column (tbluser.allocated_standards). */
    private function firstNumeric($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        foreach (array_map('trim', explode(',', (string) $value)) as $part) {
            if (is_numeric($part)) {
                return (int) $part;
            }
        }
        return null;
    }

    private function humanDate($value): ?string
    {
        return $value ? date('d M Y', strtotime((string) $value)) : null;
    }

    private function emptyGapSummary(): array
    {
        return ['total' => 0, 'met' => 0, 'gaps' => 0, 'met_percent' => 0];
    }
}
