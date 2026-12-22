<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyGap;
use App\Http\Controllers\Controller;
use App\Services\Competency\CapabilityScoreService;
use App\Support\Competency\CareerReadiness;
use App\Support\Competency\UsableCompetencies;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Named career paths (s_competency_career_paths / _steps) for the Development &
 * Career Path Workspace's "Career Paths" tab and "Career Path Explorer" card.
 *
 * Two existing sources are read, never duplicated:
 *   - s_user_jobrole      : the role catalog a path's steps point at
 *   - career_journey      : the tenant's role-progression edge graph, used to
 *                           suggest the next roles when authoring a path and as
 *                           the fallback chain when a plan has no named path
 *                           (the same table CareerJourneyController reads and
 *                           the old frontend's Succession screen consumed).
 *
 * "% Match" on an explorer node is readiness: how much of the target role's
 * required proficiency (s_user_skill_jobrole) the employee already holds
 * (s_skill_matrix) - the same comparison the old frontend computed from
 * next-role KASA vs user ratings.
 */
class CareerPathController extends Controller
{
    use ResolvesCompetencyContext;
    // The ONE gap rule. `competencyMatch()` compares nothing itself - it asks
    // the same engine the drawer and the development plan ask, so this screen
    // cannot disagree with them about whether somebody meets a requirement.
    use ResolvesCompetencyGap;

    private const PATHS = 's_competency_career_paths';
    private const STEPS = 's_competency_career_path_steps';

    /* ================================================================== *
     * Paths CRUD
     * ================================================================== */

    /** GET /competency/career-paths */
    public function index(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $perPage = min(max((int) $request->input('per_page', 25), 1), 200);
        $page = max((int) $request->input('page', 1), 1);

        $query = DB::table(self::PATHS)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at');

        if ($search = $this->activeFilter($request->input('search'))) {
            $query->where('name', 'like', "%{$search}%");
        }
        if ($status = $this->activeFilter($request->input('status'))) {
            $query->where('status', $status);
        }
        if ($departmentId = $this->activeFilter($request->input('department_id'))) {
            $query->where('department_id', $departmentId);
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('id')->forPage($page, $perPage)->get();

        $pathIds = $rows->pluck('id')->all();

        $stepCounts = [];
        $firstSteps = [];
        if ($pathIds) {
            $stepCounts = DB::table(self::STEPS)
                ->whereIn('career_path_id', $pathIds)->whereNull('deleted_at')
                ->selectRaw('career_path_id, COUNT(*) as c')
                ->groupBy('career_path_id')->pluck('c', 'career_path_id')->all();

            $firstSteps = DB::table(self::STEPS)
                ->whereIn('career_path_id', $pathIds)->whereNull('deleted_at')
                ->orderBy('step_order')->get(['career_path_id', 'jobrole', 'step_order'])
                ->groupBy('career_path_id')
                ->map(fn ($group) => $group->pluck('jobrole')->all())
                ->all();
        }

        $planCounts = [];
        if ($pathIds) {
            $planCounts = DB::table('s_competency_development_plans')
                ->where('sub_institute_id', $sid)->whereNull('deleted_at')
                ->whereIn('career_path_id', $pathIds)
                ->selectRaw('career_path_id, COUNT(*) as c')
                ->groupBy('career_path_id')->pluck('c', 'career_path_id')->all();
        }

        // PL3: which steps of each path have requirements (one query for the page, not one per path)
        $summaries = [];
        if ($pathIds) {
            $stepRoles = DB::table(self::STEPS)
                ->whereIn('career_path_id', $pathIds)->whereNull('deleted_at')
                ->orderBy('step_order')->get(['career_path_id', 'jobrole_id'])
                ->groupBy('career_path_id');
            $requirementCounts = $this->requirementCountsFor($sid, $stepRoles->flatten()->pluck('jobrole_id')->all());
            foreach ($stepRoles as $pathId => $group) {
                $summaries[$pathId] = CareerReadiness::summary(
                    $group->map(fn ($s) => $s->jobrole_id ? ($requirementCounts[(int) $s->jobrole_id] ?? 0) : 0)->all()
                );
            }
        }

        $data = $rows->map(fn ($r) => [
            'id'           => (int) $r->id,
            'name'         => $r->name,
            'description'  => $r->description,
            'department_id'=> $r->department_id ? (int) $r->department_id : null,
            'department'   => $r->department,
            'job_family'   => $r->job_family,
            'status'       => $r->status,
            'step_count'   => (int) ($stepCounts[$r->id] ?? 0),
            'roles'        => $firstSteps[$r->id] ?? [],
            'linked_plans' => (int) ($planCounts[$r->id] ?? 0),
            'created_at'   => $r->created_at ? date('d M Y', strtotime($r->created_at)) : null,
            // PL3 (additive): how many of this path's steps have requirements, and the sentence that says it
            'requirements_summary' => $summaries[$r->id] ?? CareerReadiness::summary([]),
        ])->all();

        return response()->json([
            'status'     => 1,
            'message'    => 'Career paths fetched successfully',
            'data'       => $data,
            'pagination' => [
                'page'      => $page,
                'per_page'  => $perPage,
                'total'     => $total,
                'last_page' => (int) max(ceil($total / $perPage), 1),
            ],
        ]);
    }

    /** GET /competency/career-paths/{id} */
    public function show(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $path = $this->findPath($id, $sid);
        if (!$path) {
            return response()->json(['status' => 0, 'message' => 'Career path not found'], 404);
        }

        // PL3 (additive): each step says how many requirements its role has, and the path says in one sentence how many steps have none
        $steps = $this->withRequirementCounts($sid, $this->stepsFor((int) $path->id));

        return response()->json([
            'status'  => 1,
            'message' => 'Career path fetched successfully',
            'data'    => [
                'id'            => (int) $path->id,
                'name'          => $path->name,
                'description'   => $path->description,
                'department_id' => $path->department_id ? (int) $path->department_id : null,
                'department'    => $path->department,
                'job_family'    => $path->job_family,
                'status'        => $path->status,
                'steps'         => $steps,
                'requirements_summary' => CareerReadiness::summary(array_column($steps, 'requirement_count')),
            ],
        ]);
    }

    /** POST /competency/career-paths */
    public function store(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $validator = Validator::make($request->all(), $this->pathRules(true));
        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $pathId = DB::table(self::PATHS)->insertGetId([
            'sub_institute_id' => $sid,
            'name'             => $request->input('name'),
            'description'      => $request->input('description'),
            'department_id'    => $request->input('department_id'),
            'department'       => $request->input('department'),
            'job_family'       => $request->input('job_family'),
            'status'           => $request->input('status', 'active'),
            'created_by'       => $context['user_id'],
            'updated_by'       => $context['user_id'],
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $this->replaceSteps($pathId, $sid, $request->input('steps', []), $context['user_id']);

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'created_career_path',
            'Created career path "' . $request->input('name') . '"',
            'career_path',
            $pathId,
            $request->input('name')
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Career path created successfully',
            'data'    => ['id' => $pathId],
        ], 201);
    }

    /** PUT /competency/career-paths/{id} */
    public function update(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $path = $this->findPath($id, $sid);
        if (!$path) {
            return response()->json(['status' => 0, 'message' => 'Career path not found'], 404);
        }

        $validator = Validator::make($request->all(), $this->pathRules(false));
        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $update = ['updated_by' => $context['user_id'], 'updated_at' => now()];
        foreach (['name', 'description', 'department_id', 'department', 'job_family', 'status'] as $field) {
            if ($request->has($field)) {
                $update[$field] = $request->input($field);
            }
        }

        DB::table(self::PATHS)->where('id', $path->id)->update($update);

        if ($request->has('steps')) {
            $this->replaceSteps((int) $path->id, $sid, $request->input('steps', []), $context['user_id']);
        }

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'updated_career_path',
            'Updated career path "' . ($update['name'] ?? $path->name) . '"',
            'career_path',
            (int) $path->id,
            $update['name'] ?? $path->name
        );

        return response()->json([
            'status'  => 1,
            'message' => 'Career path updated successfully',
            'data'    => ['id' => (int) $path->id],
        ]);
    }

    /** DELETE /competency/career-paths/{id} */
    public function destroy(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $path = $this->findPath($id, $sid);
        if (!$path) {
            return response()->json(['status' => 0, 'message' => 'Career path not found'], 404);
        }

        DB::table(self::PATHS)->where('id', $path->id)->update([
            'deleted_at' => now(),
            'deleted_by' => $context['user_id'],
        ]);
        DB::table(self::STEPS)->where('career_path_id', $path->id)->update(['deleted_at' => now()]);

        // Unlink plans so the detail panel does not point at a deleted path.
        DB::table('s_competency_development_plans')
            ->where('sub_institute_id', $sid)->where('career_path_id', $path->id)
            ->update(['career_path_id' => null, 'updated_at' => now()]);

        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'deleted_career_path',
            'Deleted career path "' . $path->name . '"',
            'career_path',
            (int) $path->id,
            $path->name
        );

        return response()->json(['status' => 1, 'message' => 'Career path deleted successfully']);
    }

    /* ================================================================== *
     * Explorer
     * ================================================================== */

    /**
     * GET /competency/career-paths/explorer
     *
     * Powers the Career Path Explorer card. Resolution order:
     *   1. explicit ?career_path_id=      - the named path's own steps
     *   2. ?plan_id=                      - that plan's linked path, else the
     *                                       employee's role walked through
     *                                       career_journey
     *   3. the tenant's most recent path
     * Each node past the current role carries match_percent for the employee in
     * scope (when one can be resolved).
     */
    /**
     * May the caller open the explorer of this person? Null when yes, the 403 when not (QF22, 5 Dec 2026; gap GAP9).
     *
     * Yes for: no particular person (the generic explorer), the person themself, the approver of the plan the explorer was asked for through, and the roles of
     * SubjectAuthority::RECORD_READERS. A plan's approver counts only for THAT plan's person (`employee_id` may override the plan's person).
     */
    private function explorerRefusal(array $context, $employeeId, $viaPlan): ?JsonResponse
    {
        if (!$employeeId) {
            return null;
        }

        $me = (int) ($context['user_id'] ?? 0);
        $approvesIt = $viaPlan && (int) $employeeId === (int) $viaPlan->user_id && (int) $viaPlan->approver_id === $me;

        if ((int) $employeeId === $me || $approvesIt || $this->competencyReadsEveryone($context)) {
            return null;
        }

        return response()->json(['status' => 0, 'message' => 'You can only open your own career path.'], 403);
    }

    public function explorer(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $employeeId = null;
        $currentRole = null;
        $path = null;
        $viaPlan = null;

        if ($planId = $this->activeFilter($request->input('plan_id'))) {
            $plan = DB::table('s_competency_development_plans')
                ->where('id', $planId)->where('sub_institute_id', $sid)->whereNull('deleted_at')->first();
            if ($plan) {
                $viaPlan = $plan;
                $employeeId = $plan->user_id;
                $currentRole = $plan->jobrole;
                if ($plan->career_path_id) {
                    $path = $this->findPath($plan->career_path_id, $sid);
                }
            }
        }

        $askedFor = null;
        if ($userId = $this->activeFilter($request->input('employee_id'))) {
            $employeeId = (int) $userId;
            $askedFor = (int) $userId;
            $currentRole = null; // re-resolve below for the employee actually asked for
        }

        // PL3: a person who is not in the caller's organisation is not found - before any refusal and before anything about them is read (an HR reader of one organisation used to get
        // the readiness of any user id of another one; a 403 would also confirm that the id exists, so it is 404, as SubjectAuthority::verdict does everywhere else).
        if ($askedFor !== null && !DB::table('tbluser')->where('id', $askedFor)->where('sub_institute_id', $sid)->exists()) {
            return response()->json(['status' => 0, 'message' => 'Employee not found.'], 404);
        }

        // QF22 (gap GAP9): the explorer of ANOTHER person - asked for by employee_id, or through their plan - is for that person, the plan's approver and the readers. Before this an
        // employee could open a colleague's career explorer (measured on the dev backend, tenant 6).
        if ($refusal = $this->explorerRefusal($context, $employeeId, $viaPlan)) {
            return $refusal;
        }

        // Knowing the employee's own role is what lets the explorer mark the
        // "(Current Role)" node and score the ones ahead of it.
        if ($employeeId && !$currentRole) {
            $currentRole = $this->roleForUser($sid, (int) $employeeId)->jobrole ?? null;
        }

        if (!$path && ($pathId = $this->activeFilter($request->input('career_path_id')))) {
            $path = $this->findPath($pathId, $sid);
        }

        $source = 'career_path';
        $nodes = [];

        if ($path) {
            $nodes = $this->stepsFor((int) $path->id);
        } else {
            // No named path: walk the tenant's progression graph from the
            // employee's current role, exactly as CareerJourneyController does.
            [$nodes, $source, $currentRole] = $this->derivePath($sid, $employeeId, $currentRole);

            if (!$nodes) {
                $path = DB::table(self::PATHS)
                    ->where('sub_institute_id', $sid)->whereNull('deleted_at')
                    ->where('status', '!=', 'archived')->orderByDesc('id')->first();
                if ($path) {
                    $nodes = $this->stepsFor((int) $path->id);
                    $source = 'career_path';
                }
            }
        }

        $held = $employeeId ? $this->heldLevels((int) $employeeId) : [];

        // Without an employee to anchor on, honour the step the author marked
        // as "current" rather than pretending the whole path lies ahead.
        $matchedCurrent = false;
        if ($currentRole) {
            foreach ($nodes as $node) {
                if (strcasecmp((string) $node['jobrole'], (string) $currentRole) === 0) {
                    $matchedCurrent = true;
                    break;
                }
            }
        }

        // The employee's own role AS AN ID, so the current node is identified by
        // key rather than by comparing two strings that a rename can separate.
        $currentRoleId = $employeeId ? ($this->roleForUser($sid, (int) $employeeId)->id ?? null) : null;

        // PL3: how many requirement rows each step's role has (the rows the one engine reads), in one query
        $requirementCounts = $this->requirementCountsFor($sid, array_column($nodes, 'jobrole_id'));

        foreach ($nodes as $index => $node) {
            // Prefer the id. `s_competency_career_path_steps.jobrole_id` is
            // populated on all 72 live rows, every one valid, and 0 of them
            // disagree with the name stored beside it - so the id path is
            // always available and the name comparison is only a fallback for
            // a derived node that has none.
            $isCurrent = $currentRoleId && $node['jobrole_id']
                ? (int) $node['jobrole_id'] === (int) $currentRoleId
                : ($matchedCurrent
                    ? strcasecmp((string) $node['jobrole'], (string) $currentRole) === 0
                    : ($node['step_type'] ?? '') === 'current');

            $nodes[$index]['is_current'] = $isCurrent;
            $nodes[$index]['step_type'] = $isCurrent ? 'current' : 'future';

            // TWO READINGS, NAMED - the same two arms the development plan's
            // gaps tab shows, so one idea is learned rather than two.
            $nodes[$index]['competency_match'] = $isCurrent
                ? null
                : $this->competencyMatch($sid, $node['jobrole_id'] ?? null, $employeeId ? (int) $employeeId : null);
            $nodes[$index]['skill_match'] = $isCurrent
                ? null
                : $this->matchPercent($sid, (string) $node['jobrole'], $held);

            // Kept for callers that still read a single number. It is the SKILL
            // percent, which is what this field always carried - now NULL where
            // nothing was measured rather than a confident 0.
            $nodes[$index]['match_percent'] = $isCurrent
                ? 100
                : ($nodes[$index]['skill_match']['percent'] ?? null);

            $nodes[$index]['required_skills'] = $this->requiredCount($sid, (string) $node['jobrole']);

            // PL3 (additive): 0 for a step whose role is unknown as well as for a role with no requirements - either way nothing can be measured
            $nodes[$index]['requirement_count'] = ($node['jobrole_id'] ?? null) ? ($requirementCounts[(int) $node['jobrole_id']] ?? 0) : 0;
        }

        // The immediate next role is the first node AFTER the current one -
        // never one behind it. With no current node at all, it is the first.
        $currentIndex = null;
        foreach ($nodes as $index => $node) {
            if ($node['is_current']) {
                $currentIndex = $index;
                break;
            }
        }
        for ($index = ($currentIndex === null ? 0 : $currentIndex + 1); $index < count($nodes); $index++) {
            if (!$nodes[$index]['is_current']) {
                $nodes[$index]['step_type'] = 'next';
                break;
            }
        }

        // Anything before the current role has already been held - label it so
        // the card does not present it as a step still to come.
        for ($index = 0; $index < ($currentIndex ?? 0); $index++) {
            $nodes[$index]['step_type'] = 'past';
        }

        /*
         * PL3 - THE NEXT STEP, READ FOR THE PERSON ASKED FOR (`$employeeId`: the plan's person, or the employee_id the caller was allowed to open - never the caller by default).
         *
         * Only for somebody who really IS on this path: the person's own role is known and one step is it. A person with no job role would otherwise inherit the step the author
         * marked "current" (that marking is honoured only when nobody is in scope), and a person whose role is not a step of the path has no "next" on it - the explorer's own
         * `step_type: next` for them is only "the first step", which is not a step they are on.
         * The reading is the ONE engine's (competencyGapFor); CareerReadiness turns it into a label and sentences and never adds a time or a decision.
         */
        $onPath = null;
        $nextRole = null;
        if ($employeeId) {
            $onPath = ($currentRoleId !== null || $matchedCurrent) && $currentIndex !== null;
            if ($onPath) {
                foreach ($nodes as $node) {
                    if (($node['step_type'] ?? '') === 'next') {
                        $roleId = ($node['jobrole_id'] ?? null) ? (int) $node['jobrole_id'] : null;
                        $rows = $roleId ? $this->competencyGapFor($sid, (int) $employeeId, $roleId)['competencies'] : [];
                        $requirementsSource = 'defined';
                        $requirementsNote = null;

                        // R4: when HR has not defined the next role, derive a
                        // read-only target from the person's current role. The
                        // derived rows never enter jobrole_competency_map.
                        if ($rows === [] && $currentRoleId !== null) {
                            $currentRows = $this->competencyGapFor($sid, (int) $employeeId, (int) $currentRoleId)['competencies'];
                            if ($currentRows !== []) {
                                $requirementsSource = 'derived';
                                $requirementsNote = 'Derived, not defined by HR';
                                $rows = array_values(array_filter(array_map(function (array $row): array {
                                    $currentRequired = (int) ($row['required_proficiency'] ?? 0);
                                    if ($currentRequired <= 0) {
                                        return [];
                                    }
                                    $required = min(5, $currentRequired + 1);
                                    $measured = $row['measured_level'] ?? null;
                                    $state = $row['state'] ?? 'unmeasured';
                                    $reliableState = in_array($state, ['met', 'gap'], true);
                                    $met = $reliableState && $measured !== null && (float) $measured >= $required;

                                    return array_merge($row, [
                                        'required_proficiency' => $required,
                                        'state' => $met ? 'met' : ($reliableState ? 'gap' : $state),
                                        'gap' => $met || $measured === null ? null : round($required - (float) $measured, 2),
                                    ]);
                                }, $currentRows), fn (array $row): bool => $row !== []));
                            }
                        }
                        $weights = app(CapabilityScoreService::class)->weightsForRequirements($sid, $rows);
                        foreach ($rows as $index => $row) {
                            if (isset($weights[(int) ($row['competency_id'] ?? 0)])) {
                                $rows[$index]['weight'] = $weights[(int) $row['competency_id']];
                            }
                        }
                        $nextRole = CareerReadiness::nextRole($node, $rows, $source, $path ? (int) $path->id : null);
                        $nextRole['automatic_readiness'] = CareerReadiness::automatic($rows);
                        $nextRole['requirements_source'] = $requirementsSource;
                        $nextRole['requirements_note'] = $requirementsNote;
                        break;
                    }
                }
            }
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Career path explorer fetched successfully',
            'data'    => [
                'career_path_id' => $path ? (int) $path->id : null,
                'name'           => $path->name ?? ($currentRole ? $currentRole . ' Progression' : 'Career Path'),
                'current_role'   => $currentRole,
                'employee_id'    => $employeeId ? (int) $employeeId : null,
                'source'         => $source,
                'nodes'          => array_values($nodes),
                'lateral_roles'  => $this->lateralRoles($sid, $currentRole, $held),
                // PL3 (additive): null when nobody is in scope; true / false once somebody is
                'on_path'        => $onPath,
                'next_role'      => $nextRole,
                // an authored path's steps against their requirements; a chain derived from role progression has no author to tell
                'requirements_summary' => ($source === 'career_path' && $path) ? CareerReadiness::summary(array_column($nodes, 'requirement_count')) : null,
            ],
        ]);
    }

    /**
     * GET /competency/career-paths/role-options
     * Job roles available as path steps, plus the roles career_journey says can
     * follow a given ?from_jobrole= (authoring aid for Create Career Path).
     */
    public function roleOptions(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }
        $sid = $context['sub_institute_id'];

        $query = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $sid)->whereNull('deleted_at')
            ->whereNotNull('jobrole')->where('jobrole', '!=', '');

        if ($search = $this->activeFilter($request->input('search'))) {
            $query->where('jobrole', 'like', "%{$search}%");
        }
        if ($departmentId = $this->activeFilter($request->input('department_id'))) {
            $query->where('department_id', $departmentId);
        }

        $found = $query->orderBy('jobrole')->limit(500)
            ->get(['id', 'jobrole', 'job_level', 'department', 'department_id'])
            ->unique('jobrole')->values();

        // PL3 (additive): the editor shows what each role needs while the admin picks the steps
        $requirementCounts = $this->requirementCountsFor($sid, $found->pluck('id')->all());

        $roles = $found
            ->map(fn ($r) => [
                'id'            => (int) $r->id,
                'jobrole'       => $r->jobrole,
                'job_level'     => $r->job_level,
                'department'    => $r->department,
                'department_id' => $r->department_id ? (int) $r->department_id : null,
                'requirement_count' => $requirementCounts[(int) $r->id] ?? 0,
            ])->all();

        return response()->json([
            'status'  => 1,
            'message' => 'Role options fetched successfully',
            'data'    => $roles,
        ]);
    }

    /* ================================================================== *
     * Helpers
     * ================================================================== */

    private function pathRules(bool $creating): array
    {
        return [
            'name'          => ($creating ? 'required' : 'sometimes|required') . '|string|max:191',
            'description'   => 'nullable|string',
            'department_id' => 'nullable|integer',
            'department'    => 'nullable|string|max:191',
            'job_family'    => 'nullable|string|max:191',
            'status'        => 'nullable|in:draft,active,archived',
            'steps'                => 'nullable|array',
            'steps.*.jobrole'      => 'required_with:steps|string|max:191',
            'steps.*.jobrole_id'   => 'nullable|integer',
            'steps.*.job_level'    => 'nullable|string|max:191',
            'steps.*.step_type'    => 'nullable|in:current,next,future',
            'steps.*.description'  => 'nullable|string',
        ];
    }

    private function findPath($id, int $sid)
    {
        return DB::table(self::PATHS)
            ->where('id', $id)->where('sub_institute_id', $sid)->whereNull('deleted_at')->first();
    }

    /** Steps are replaced wholesale - the editor always submits the full list. */
    private function replaceSteps(int $pathId, int $sid, $steps, ?int $actorId): void
    {
        DB::table(self::STEPS)->where('career_path_id', $pathId)->whereNull('deleted_at')
            ->update(['deleted_at' => now()]);

        if (!is_array($steps) || !$steps) {
            return;
        }

        $rows = [];
        foreach (array_values($steps) as $order => $step) {
            $jobrole = trim((string) ($step['jobrole'] ?? ''));
            if ($jobrole === '') {
                continue;
            }
            // Editors submit role names; resolve the id so the step still joins
            // s_user_jobrole for job_level and required-skill counts.
            $role = ($step['jobrole_id'] ?? null) ? null : $this->roleByName($sid, $jobrole);

            $rows[] = [
                'sub_institute_id' => $sid,
                'career_path_id'   => $pathId,
                'jobrole_id'       => $step['jobrole_id'] ?? ($role->id ?? null),
                'jobrole'          => $jobrole,
                'job_level'        => $step['job_level'] ?? ($role->job_level ?? null),
                'step_order'       => $order,
                'step_type'        => $step['step_type'] ?? ($order === 0 ? 'current' : ($order === 1 ? 'next' : 'future')),
                'description'      => $step['description'] ?? null,
                'created_by'       => $actorId,
                'created_at'       => now(),
                'updated_at'       => now(),
            ];
        }

        if ($rows) {
            DB::table(self::STEPS)->insert($rows);
        }
    }

    /**
     * How many requirement rows each of these job roles has: job role id => count, a role with none is absent.
     *
     * THE SAME ROWS THE ONE ENGINE READS: `jobrole_competency_map` of this organisation joined to `competency` (ResolvesCompetencyGap::competencyGapAsMeasured does exactly this
     * join and filters nothing else), so a requirement whose competency no longer exists is not counted here either - the explorer could not measure it. Dev tenant 6's Full Stack
     * Developer holds five rows of which two point at competencies that do not exist on dev: three count. The engine now skips archived competencies (FO11, UsableCompetencies), and so
     * does this join.
     *
     * @param  array<int, int|string|null>  $roleIds
     * @return array<int, int>
     */
    private function requirementCountsFor(int $sid, array $roleIds): array
    {
        $roleIds = array_values(array_unique(array_filter(array_map('intval', $roleIds))));
        if ($roleIds === []) {
            return [];
        }

        // FO11: this is the explorer's "N requirements" and the engine now skips an archived competency (and, with the approval gate ON, one that is not approved), so it must too.
        // Nothing hidden = the query exactly as it was.
        return UsableCompetencies::scope(
            DB::table('jobrole_competency_map as m')
                ->join('competency as c', 'c.id', '=', 'm.competency_id')
                ->where('m.sub_institute_id', $sid)
                ->whereIn('m.jobrole_id', $roleIds),
            $sid,
            'm.competency_id'
        )
            ->selectRaw('m.jobrole_id as role_id, COUNT(*) as n')
            ->groupBy('m.jobrole_id')
            ->pluck('n', 'role_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * The steps of a path, each with `requirement_count` (0 for a step with no role id: it cannot have requirements).
     *
     * @param  list<array<string, mixed>>  $steps
     * @return list<array<string, mixed>>
     */
    private function withRequirementCounts(int $sid, array $steps): array
    {
        $counts = $this->requirementCountsFor($sid, array_column($steps, 'jobrole_id'));

        return array_map(function (array $step) use ($counts) {
            $step['requirement_count'] = ($step['jobrole_id'] ?? null) ? ($counts[(int) $step['jobrole_id']] ?? 0) : 0;

            return $step;
        }, $steps);
    }

    private function stepsFor(int $pathId): array
    {
        return DB::table(self::STEPS)
            ->where('career_path_id', $pathId)->whereNull('deleted_at')
            ->orderBy('step_order')->orderBy('id')->get()
            ->map(fn ($s) => [
                'id'          => (int) $s->id,
                'jobrole'     => $s->jobrole,
                'jobrole_id'  => $s->jobrole_id ? (int) $s->jobrole_id : null,
                'job_level'   => $s->job_level,
                'step_order'  => (int) $s->step_order,
                'step_type'   => $s->step_type,
                'description' => $s->description,
            ])->all();
    }

    /**
     * Walk career_journey (vertical edges) from the employee's current role.
     * Falls back to s_user_jobrole.related_jobrole, then to other roles in the
     * same department - the same ladder of fallbacks
     * EmployeeCompetencyProfileController@careerPath already uses, because this
     * tenant does not populate every progression edge.
     *
     * @return array{0:array,1:string,2:?string}
     */
    private function derivePath(int $sid, $employeeId, ?string $currentRole): array
    {
        $role = $currentRole ? $this->roleByName($sid, $currentRole) : null;

        if (!$role && $employeeId) {
            $role = $this->roleForUser($sid, (int) $employeeId);
            $currentRole = $role->jobrole ?? $currentRole;
        }

        if (!$role) {
            return [[], 'none', $currentRole];
        }

        $nodes = [[
            'jobrole'     => $role->jobrole,
            'jobrole_id'  => (int) $role->id,
            'job_level'   => $role->job_level,
            'step_order'  => 0,
            'step_type'   => 'current',
            'description' => null,
        ]];

        // 1. career_journey vertical chain
        $visited = [(int) $role->id];
        $cursor = (int) $role->id;
        while (count($nodes) < 6) {
            $edge = DB::table('career_journey as cj')
                ->join('s_user_jobrole as jr', 'jr.id', '=', 'cj.to_jobrole_id')
                ->where('cj.sub_institute_id', $sid)
                ->where('cj.jobrole_id', $cursor)
                ->where('cj.vertical_lateral_movement', 1)
                ->whereNull('jr.deleted_at')
                ->orderBy('jr.sequence_order')->orderBy('cj.id')
                ->first(['jr.id', 'jr.jobrole', 'jr.job_level']);

            if (!$edge || in_array((int) $edge->id, $visited, true)) {
                break;
            }

            $visited[] = (int) $edge->id;
            $nodes[] = [
                'jobrole'     => $edge->jobrole,
                'jobrole_id'  => (int) $edge->id,
                'job_level'   => $edge->job_level,
                'step_order'  => count($nodes),
                'step_type'   => 'future',
                'description' => null,
            ];
            $cursor = (int) $edge->id;
        }

        if (count($nodes) > 1) {
            return [$nodes, 'career_journey', $currentRole];
        }

        // 1b. Nothing ahead - this role is the top of its track. Walk the graph
        // BACKWARDS instead so the card shows the ladder that leads up to the
        // current role (which stays last) rather than listing junior roles as
        // if they were still to come.
        $prefix = [];
        $cursor = (int) $role->id;
        while (count($prefix) < 4) {
            $edge = DB::table('career_journey as cj')
                ->join('s_user_jobrole as jr', 'jr.id', '=', 'cj.jobrole_id')
                ->where('cj.sub_institute_id', $sid)
                ->where('cj.to_jobrole_id', $cursor)
                ->where('cj.vertical_lateral_movement', 1)
                ->whereNull('jr.deleted_at')
                ->orderByDesc('jr.sequence_order')->orderBy('cj.id')
                ->first(['jr.id', 'jr.jobrole', 'jr.job_level']);

            if (!$edge || in_array((int) $edge->id, $visited, true)) {
                break;
            }

            $visited[] = (int) $edge->id;
            array_unshift($prefix, [
                'jobrole'     => $edge->jobrole,
                'jobrole_id'  => (int) $edge->id,
                'job_level'   => $edge->job_level,
                'step_type'   => 'future',
                'description' => null,
            ]);
            $cursor = (int) $edge->id;
        }

        if ($prefix) {
            $nodes = array_merge($prefix, $nodes);
            foreach ($nodes as $index => $node) {
                $nodes[$index]['step_order'] = $index;
            }
            return [$nodes, 'career_journey', $currentRole];
        }

        // 2. related_jobrole, 3. same department
        $names = [];
        $source = 'related';
        if (!empty($role->related_jobrole)) {
            $names = array_values(array_unique(array_filter(array_map('trim', explode(',', $role->related_jobrole)))));
        }
        if (!$names && !empty($role->department)) {
            $names = DB::table('s_user_jobrole')
                ->where('sub_institute_id', $sid)->whereNull('deleted_at')
                ->where('department', $role->department)
                ->where('jobrole', '!=', $role->jobrole)
                ->whereNotNull('jobrole')->where('jobrole', '!=', '')
                ->distinct()->orderBy('sequence_order')->orderBy('jobrole')
                ->limit(3)->pluck('jobrole')->all();
            $source = 'department';
        }

        foreach (array_slice($names, 0, 3) as $name) {
            $next = $this->roleByName($sid, $name);
            $nodes[] = [
                'jobrole'     => $name,
                'jobrole_id'  => $next ? (int) $next->id : null,
                'job_level'   => $next->job_level ?? null,
                'step_order'  => count($nodes),
                'step_type'   => 'future',
                'description' => null,
            ];
        }

        return [$nodes, count($nodes) > 1 ? $source : 'none', $currentRole];
    }

    /** Lateral moves - preserved from the old frontend's Succession screen. */
    private function lateralRoles(int $sid, ?string $currentRole, array $held): array
    {
        if (!$currentRole) {
            return [];
        }
        $role = $this->roleByName($sid, $currentRole);
        if (!$role) {
            return [];
        }

        return DB::table('career_journey as cj')
            ->join('s_user_jobrole as jr', 'jr.id', '=', 'cj.to_jobrole_id')
            ->where('cj.sub_institute_id', $sid)
            ->where('cj.jobrole_id', $role->id)
            ->where('cj.vertical_lateral_movement', 0)
            ->whereNull('jr.deleted_at')
            ->orderBy('jr.sequence_order')->limit(6)
            ->get(['jr.id', 'jr.jobrole', 'jr.job_level'])
            ->unique('jobrole')->values()
            ->map(function ($r) use ($sid, $held) {
                $skill = $this->matchPercent($sid, (string) $r->jobrole, $held);

                return [
                    'jobrole'       => $r->jobrole,
                    'jobrole_id'    => (int) $r->id,
                    'job_level'     => $r->job_level,
                    'skill_match'   => $skill,
                    // NULL where nothing was measured, not 0 - a lateral role
                    // nobody has been assessed against is unknown, not unsuitable.
                    'match_percent' => $skill['percent'] ?? null,
                ];
            })->all();
    }

    private function roleByName(int $sid, string $name)
    {
        return DB::table('s_user_jobrole')
            ->where('sub_institute_id', $sid)->where('jobrole', $name)->whereNull('deleted_at')->first();
    }

    /**
     * Resolve an employee's current role. tbluser.jobtitle_id is 0 on some
     * tenants, so fall back to allocated_standards (a role id) and then to the
     * jobrole on their most recent assessment.
     */
    private function roleForUser(int $sid, int $userId)
    {
        $user = DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $sid)->first();
        if (!$user) {
            return null;
        }

        foreach ([$user->jobtitle_id ?? null, $this->firstNumeric($user->allocated_standards ?? null)] as $roleId) {
            if ($roleId) {
                $role = DB::table('s_user_jobrole')->where('id', $roleId)
                    ->where('sub_institute_id', $sid)->whereNull('deleted_at')->first();
                if ($role) {
                    return $role;
                }
            }
        }

        $recent = DB::table('s_competency_assessments')
            ->where('sub_institute_id', $sid)->where('user_id', $userId)->whereNull('deleted_at')
            ->whereNotNull('jobrole')->where('jobrole', '!=', '')->orderByDesc('id')->first();

        return $recent ? $this->roleByName($sid, $recent->jobrole) : null;
    }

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

    /** @return array<string,int> skill title => level the employee holds */
    private function heldLevels(int $userId): array
    {
        return DB::table('s_skill_matrix as m')
            ->join('s_users_skills as s', 'm.skill_id', '=', 's.id')
            ->where('m.user_id', $userId)
            ->whereNull('m.deleted_at')->whereNull('s.deleted_at')
            ->pluck('m.skill_level', 's.title')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * Readiness for a target role on the SKILL arm: the share of its required
     * proficiency the employee already holds, capped per skill so one
     * over-qualified skill cannot mask several missing ones.
     *
     * ── WHAT CHANGED, AND WHY IT MATTERED ──────────────────────────────────
     *
     * This used to read `$held[$row->skill] ?? 0` - an UNRATED skill counted as
     * a zero against the target, and therefore as a shortfall. Live holds
     * 84,380 skill requirements against **169 ratings**, so almost every
     * requirement scored zero and every future role looked unreachable. A
     * readiness number computed mostly from things nobody measured is not a low
     * score; it is not a score at all.
     *
     * Unmeasured skills are now EXCLUDED from both sides of the fraction, and
     * `coverage` says how much of the requirement the number actually speaks
     * for - the same shape `ProficiencyService` returns one level down.
     *
     * @return array{percent:?int, coverage:float, measured:int, required:int}|null
     */
    private function matchPercent(int $sid, string $jobrole, array $held): ?array
    {
        $required = DB::table('s_user_skill_jobrole')
            ->where('sub_institute_id', $sid)->where('jobrole', $jobrole)->whereNull('deleted_at')
            ->get(['skill', 'proficiency_level']);

        if ($required->isEmpty()) {
            return null;
        }

        $needed = 0;
        $have = 0;
        $countRequired = 0;
        $countMeasured = 0;

        foreach ($required as $row) {
            // A word is not a level. Live holds "Advanced" / "Intermediate" /
            // "Basic" in this column; `(int)` turns each into 0, which used to
            // make an unrated skill compare as satisfied.
            if (!is_numeric($row->proficiency_level) || (int) $row->proficiency_level <= 0) {
                continue;
            }
            $level = (int) $row->proficiency_level;
            $countRequired++;

            if (!array_key_exists($row->skill, $held)) {
                continue;            // UNMEASURED - excluded, never a zero
            }

            $countMeasured++;
            $needed += $level;
            $have   += min((int) $held[$row->skill], $level);
        }

        return [
            // NULL, not 0, when nothing was measured: "we do not know" and
            // "they have none of it" are different answers.
            'percent'  => $needed > 0 ? (int) round($have / $needed * 100) : null,
            'coverage' => $countRequired > 0 ? round($countMeasured / $countRequired, 2) : 0.0,
            'measured' => $countMeasured,
            'required' => $countRequired,
        ];
    }

    /**
     * Readiness for a target role on the COMPETENCY arm.
     *
     * The assessment half of the model, and the one the gap engine speaks for.
     * Reuses `competencyGapFor()` rather than comparing anything here, so this
     * screen cannot disagree with the employee drawer or the development plan
     * about whether somebody meets a requirement.
     *
     * @return array{percent:?int, coverage:float, measured:int, required:int}|null
     */
    private function competencyMatch(int $sid, ?int $jobroleId, ?int $userId): ?array
    {
        if (!$jobroleId || !$userId) {
            return null;
        }

        $gap = $this->competencyGapFor($sid, $userId, $jobroleId);
        $items = $gap['competencies'];

        if ($items === []) {
            return null;              // no requirements: nothing to be ready for
        }

        /*
         * FO1d. Today a row is `met`, `gap` or `unmeasured`, and "measured" meant "not unmeasured". Once an organisation turns an engine switch on a row can also be
         * `no_target`, `unverified` or `stale`: the engine will not call those met or short, so they are not measured evidence of readiness and must not be counted as
         * measured (which made the percent fall, as if they were gaps). With every switch off no row has those states, so both lists below are what they always were.
         */
        $measured = array_values(array_filter($items, fn ($c) => in_array($c['state'], ['met', 'gap'], true)));
        $met      = count(array_filter($measured, fn ($c) => $c['state'] === 'met'));
        $notProof = array_values(array_filter($items, fn ($c) => in_array($c['state'], ['no_target', 'unverified', 'stale'], true)));

        return [
            // The share of what was MEASURED, so a role with one competency
            // assessed out of eight cannot report 100% ready.
            'percent'  => $measured === [] ? null : (int) round($met / count($measured) * 100),
            'coverage' => round(count($measured) / count($items), 2),
            'measured' => count($measured),
            'required' => count($items),
        ] + ($notProof === [] ? [] : [
            // only while a switch is on and a row is in one of the new states: how many rows are left out of `measured`, and why
            'not_counted' => [
                'no_target'  => count(array_filter($notProof, fn ($c) => $c['state'] === 'no_target')),
                'unverified' => count(array_filter($notProof, fn ($c) => $c['state'] === 'unverified')),
                'stale'      => count(array_filter($notProof, fn ($c) => $c['state'] === 'stale')),
            ],
        ]);
    }

    private function requiredCount(int $sid, string $jobrole): int
    {
        return DB::table('s_user_skill_jobrole')
            ->where('sub_institute_id', $sid)->where('jobrole', $jobrole)->whereNull('deleted_at')
            ->distinct()->count('skill');
    }
}
