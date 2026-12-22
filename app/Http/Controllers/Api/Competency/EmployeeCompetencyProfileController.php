<?php

namespace App\Http\Controllers\Api\Competency;

use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext;
use App\Http\Controllers\Concerns\ResolvesEmployeeJobRole;
use App\Http\Controllers\Controller;
use App\Support\Competency\CompetencyNames;
use App\Support\Competency\EmployeeCardFacts;
use App\Support\OrgLocations;
use App\Support\SubjectAuthority;
use App\Services\Competency\GraphRagRetriever;
use App\Services\Competency\EvidenceSchema;
use App\Services\Competency\CapabilityScoreService;
use App\Services\DeepSeekService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Throwable;

class EmployeeCompetencyProfileController extends Controller
{
    use ResolvesCompetencyContext;
    use ResolvesEmployeeJobRole;

    public function __construct(
        private readonly DeepSeekService $ai,
        private readonly GraphRagRetriever $graph,
        ?CapabilityScoreService $scores = null
    ) {
        $this->scores = $scores ?? app(CapabilityScoreService::class);
    }

    private readonly CapabilityScoreService $scores;

    /**
     * GET /competency/employee-profiles — THE LIST THIS SCREEN NEVER HAD.
     *
     * Employee Profiles takes a `userId` prop and NOTHING EVER PASSED ONE, so it
     * fell back to `user?.id` and showed HR their own record. The screen was not
     * broken — it was built to receive a person and no list existed to choose
     * from. There was no index endpoint at all: only show/{id}.
     *
     * Tenant from the token. An HR user cannot list another organization's
     * people because $sid is never taken from the request.
     */
    public function index(Request $request)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $q   = trim((string) $request->input('q', ''));

        // Joins on jobtitle_id when it is set, otherwise on the role id held in
        // allocated_standards - the same order ResolvesEmployeeJobRole applies
        // in PHP. Joining on jobtitle_id alone left `jobrole` null for 74 of 98
        // live employees, so the picker showed names with no role beside them.
        $rows = DB::table('tbluser as u')
            ->leftJoin('s_user_jobrole as j', function ($join) use ($sid) {
                $join->on('j.id', '=', DB::raw(
                    'COALESCE(NULLIF(u.jobtitle_id, 0), NULLIF(SUBSTRING_INDEX(u.allocated_standards, ",", 1), ""))'
                ))
                ->where('j.sub_institute_id', '=', $sid)
                ->whereNull('j.deleted_at');
            })
            ->where('u.sub_institute_id', $sid)
            // QF7: ACTIVE PEOPLE ONLY - the same rule as WorkforceMetricsService::activeEmployeeQuery (status 1, not terminated, not deleted). The picker used to list
            // every user row of the organisation: on tenant 6, 21 people of whom 10 are disabled (dev = live, 5 Dec).
            ->where('u.status', 1)
            ->whereNull('u.terminated_date')
            ->whereNull('u.deleted_at')
            ->when($q !== '', function ($w) use ($q) {
                $w->where(function ($x) use ($q) {
                    $x->where('u.first_name', 'like', "%{$q}%")
                      ->orWhere('u.last_name', 'like', "%{$q}%")
                      ->orWhere('u.email', 'like', "%{$q}%");
                });
            })
            ->orderBy('u.first_name')->orderBy('u.last_name')
            ->limit(500)
            ->get([
                'u.id',
                'u.first_name',
                'u.last_name',
                'u.email',
                'u.jobtitle_id',
                'j.jobrole',
            ]);

        $total = DB::table('tbluser')->where('sub_institute_id', $sid)->where('status', 1)->whereNull('terminated_date')->whereNull('deleted_at')->count();

        return response()->json([
            'status' => 1,
            'data'   => [
                'employees' => $rows,
                'shown'     => $rows->count(),
                'total'     => $total,
            ],
            // Stated so nobody reads 500 as "all of them".
            'truncated' => $total > 500 && $q === '',
            'empty_is_expected' => $rows->isEmpty(),
            'empty_reason' => $rows->isEmpty()
                ? ($q !== '' ? 'No employee matches that search.' : 'No employees have been added to this organization yet.')
                : null,
        ]);
    }

    public function show(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }


        // G-COMP-SEC-01: $id is a route parameter. Resolve it to a subject
        // the caller is actually allowed to act on, or refuse.
        $id = $this->competencySubject($context, $id);
        if (!is_int($id)) {
            return $id;
        }
        $sid = $context['sub_institute_id'];

        // 1. Fetch User Data using the actual tbluser column names
        $user = DB::table('tbluser as u')
            ->where('u.id', $id)
            ->where('u.sub_institute_id', $sid)
            ->select(
                'u.id',
                'u.first_name',
                'u.last_name',
                'u.employee_no',
                'u.jobtitle_id',
                // The other half of the job role link - see
                // ResolvesEmployeeJobRole. Without it the fallback has nothing
                // to fall back to.
                'u.allocated_standards',
                'u.department_id',
                'u.joined_date',
                'u.supervisor_opt',
                'u.total_experience',
                'u.city',
                // QF9: the Directory's own manager and Center. `supervisor_opt` above is the OLD manager field; it is no longer shown (it disagrees with the Directory for
                // 4 of the 9 people with a manager on tenant 6) and is only kept selected so nothing else in this method changes.
                'u.reporting_manager_id',
                'u.location_id'
            )
            ->first();

        if (!$user) {
            return response()->json([
                'status' => 0,
                'message' => 'User not found'
            ], 404);
        }

        // Resolve the employee's job role.
        //
        // This read jobtitle_id alone, which is 0 for most employees because
        // the employee form writes the role to allocated_standards instead -
        // so this profile showed "N/A" for 74 of 98 live employees who do have
        // a role. jobRoleFromUserRow() applies the fallback the Competency
        // module already documented elsewhere.
        $jobRole = $this->jobRoleFromUserRow((int) $sid, $user);
        $jobRoleName = $jobRole ? $jobRole->jobrole : 'N/A';

        /*
         * hrms_departments, not hrms_departments_mapping.
         *
         * tbluser.department_id points at hrms_departments - the table every
         * other consumer in the codebase reads, and the one with 1,266 rows.
         * hrms_departments_mapping is EMPTY on both databases and is named in
         * exactly one file, this one, so this lookup matched nothing and every
         * employee's department came back as 'N/A'.
         *
         * Tenant-scoped and deleted_at-aware, like the rest of the department
         * reads, so a retired department does not resurface here.
         */
        $deptName = 'N/A';
        if ($user->department_id) {
            $dept = DB::table('hrms_departments')
                ->where('id', $user->department_id)
                ->where('sub_institute_id', $sid)
                ->whereNull('deleted_at')
                ->first(['department']);
            $deptName = $dept ? $dept->department : 'N/A';
        }

        // QF9 (owner point 21, decision DEC10): the card's facts come from the Employee Directory, and a fact nobody recorded is NULL - the screen says "Not recorded" -
        // instead of "N/A", a hard-coded "Full Time" or a guess. The manager is the Directory's `reporting_manager_id`, looked up INSIDE this organisation (the old lookup by
        // `supervisor_opt` had no organisation condition at all).
        $managerId = $user->reporting_manager_id ? (int) $user->reporting_manager_id : null;
        $managerName = null;
        if ($managerId) {
            $manager = DB::table('tbluser')
                ->where('id', $managerId)
                ->where('sub_institute_id', $sid)
                ->first(['first_name', 'last_name']);
            $managerName = $manager ? trim(($manager->first_name ?? '') . ' ' . ($manager->last_name ?? '')) : null;
        }

        $centerName = null;
        if ($user->location_id && OrgLocations::ready()) {
            $centerName = DB::table('org_locations')
                ->where('id', (int) $user->location_id)
                ->where('sub_institute_id', $sid)
                ->whereNull('deleted_at')
                ->value('name');
        }

        // A new hire the Directory has no joining date for yet: the onboarding journey's (the hire path has not run on any real tenant yet, so this is for later).
        $journeyJoined = Schema::hasTable('talent_onboarding_journeys')
            ? DB::table('talent_onboarding_journeys')
                ->where('sub_institute_id', $sid)
                ->where('employee_id', $id)
                ->whereNull('deleted_at')
                ->orderByDesc('id')
                ->value('joining_date')
            : null;

        $facts = EmployeeCardFacts::build($user, $managerName, $managerId, $centerName, $journeyJoined !== null ? (string) $journeyJoined : null, date('Y-m-d'));

        // 2. Fetch required skills for this job role
        $requiredSkills = collect();
        if ($jobRoleName !== 'N/A') {
            $requiredSkills = DB::table('s_user_skill_jobrole')
                ->where('jobrole', $jobRoleName)
                ->where('sub_institute_id', $sid)
                ->whereNull('deleted_at')
                ->get()
                ->keyBy('skill');
        }

        // 3. Fetch employee's current skills from s_skill_matrix
        $currentSkills = DB::table('s_skill_matrix as m')
            ->join('s_users_skills as s', 'm.skill_id', '=', 's.id')
            ->leftJoin('tbluser as asr', 'm.updated_by', '=', 'asr.id')
            ->where('m.user_id', $id)
            ->whereNull('m.deleted_at')
            ->whereNull('s.deleted_at')
            ->select(
                's.id as skill_id',
                's.title',
                's.category',
                's.description as skill_description',
                'm.id as matrix_id',
                'm.skill_level',
                'm.interest_level',
                'm.knowledge',
                'm.ability',
                'm.attitude',
                'm.behaviour',
                'm.updated_at',
                'asr.first_name as assessor_fname',
                'asr.last_name as assessor_lname'
            )
            ->get();

        // 4. Build competencies list and calculate gap
        $competencies = [];
        $totalScore = 0;
        $totalSkills = 0;

        foreach ($currentSkills as $skill) {
            $requiredLevel = isset($requiredSkills[$skill->title]) ? (int) $requiredSkills[$skill->title]->proficiency_level : 0;
            $currentLevel = (int) $skill->skill_level;
            $gap = $currentLevel - $requiredLevel;

            $cat = $skill->category ?: 'General Competencies';

            if (!isset($competencies[$cat])) {
                $competencies[$cat] = [
                    'category' => $cat,
                    'items' => []
                ];
            }

            $assessorName = trim(($skill->assessor_fname ?: '') . ' ' . ($skill->assessor_lname ?: ''));

            $competencies[$cat]['items'][] = [
                'skill_id' => (int) $skill->skill_id,
                'matrix_id' => (int) $skill->matrix_id,
                'name' => $skill->title,
                'description' => $skill->skill_description ?: '',
                'required' => $requiredLevel,
                'current' => $currentLevel,
                'interest_level' => (int) ($skill->interest_level ?: 0),
                // All four KASBA dimensions. attitude and behaviour were
                // missing although the columns exist, so a caller could write
                // them and never read them back.
                'knowledge' => (int) ($skill->knowledge ?: 0),
                'ability' => (int) ($skill->ability ?: 0),
                'attitude' => (int) ($skill->attitude ?: 0),
                'behaviour' => (int) ($skill->behaviour ?: 0),
                'gap' => $gap,
                'date' => $skill->updated_at ? date('d M Y', strtotime($skill->updated_at)) : 'N/A',
                'assessor' => $assessorName ?: 'System'
            ];

            $totalScore += $currentLevel;
            $totalSkills++;
        }

        $overallScore = $totalSkills > 0 ? round($totalScore / $totalSkills, 1) : 0;

        // 5. Fetch the latest assessment from the same current attempt ledger
        // the Assessment screens use. Keep the legacy cycle row as a fallback
        // for deployments that predate the attempt ledger.
        $assessmentCandidates = [];
        $legacyAssessment = DB::table('s_competency_assessments as a')
            ->leftJoin('s_competency_assessment_cycles as c', 'a.cycle_id', '=', 'c.id')
            ->where('a.user_id', $id)
            ->where('a.sub_institute_id', $sid)
            ->whereNotNull('a.completed_at')
            ->orderByDesc('a.completed_at')
            ->select('a.completed_at', 'c.name as cycle_name')
            ->first();
        if ($legacyAssessment) {
            $assessmentCandidates[] = $legacyAssessment;
        }
        if (EvidenceSchema::hasTable('competency_assessment_attempt')
            && EvidenceSchema::hasColumn('competency_assessment_attempt', 'submitted_at')) {
            $attemptAssessment = DB::table('competency_assessment_attempt as a')
                ->leftJoin('competency_assessment_test as t', 'a.test_id', '=', 't.id')
                ->where('a.user_id', $id)
                ->where('a.sub_institute_id', $sid)
                ->whereNotNull('a.submitted_at')
                ->orderByDesc('a.submitted_at')
                ->select('a.submitted_at as completed_at', 't.title as cycle_name')
                ->first();
            if ($attemptAssessment) {
                $assessmentCandidates[] = $attemptAssessment;
            }
        }
        usort($assessmentCandidates, fn ($a, $b) => strcmp((string) $b->completed_at, (string) $a->completed_at));
        $latestAssessment = $assessmentCandidates[0] ?? null;

        // Format data for frontend
        $fname = $user->first_name ?: 'Unknown';
        $lname = $user->last_name ?: '';
        $initials = strtoupper(substr($fname, 0, 1) . substr($lname, 0, 1));

        $capabilityScore = $this->scores->scoreFor((int) $sid, $id);
        $capabilityScoreHistory = $this->scores->snapshots((int) $sid, $id);

        $data = [
            'employee' => [
                'id' => (string)$user->id,
                'name' => trim($fname . ' ' . $lname),
                'initials' => $initials,
                'role' => $jobRoleName,
                'department' => $deptName,
                // The strings older screens read (emp_id, joined, reports_to, experience, location, type): the same facts, "N/A" only where nothing is recorded.
                ...EmployeeCardFacts::legacy($facts),
                // The structured facts the profile reads now: a value or null (the screen says "Not recorded").
                'facts' => $facts,
            ],
            'metrics' => [
                'latest_assessment' => $latestAssessment && $latestAssessment->completed_at ? date('d M Y', strtotime($latestAssessment->completed_at)) : 'N/A',
                'latest_cycle' => $latestAssessment ? $latestAssessment->cycle_name : 'N/A',
                // This is the R3 role-requirement score. The old legacy skill
                // average is not returned as a competing capability fact.
                'overall_score' => $capabilityScore['score'],
                'capability_score_history' => $capabilityScoreHistory,
            ],
            'competencies' => array_values($competencies)
        ];

        return response()->json([
            'status' => 1,
            'message' => 'Employee competency profile fetched successfully',
            'data' => $data
        ]);
    }

    /**
     * GET /competency/employee-profiles/{id}/explain
     *
     * Phase 9, item 8 - "Summarize this employee's capability profile."
     * Grounded in show()'s own numbers PLUS graph context from
     * `GraphRagRetriever` (reused, unmodified - the same class
     * `CompetencyGapController::narrative()`/`SkillMatchingController::
     * explainMatch()` already use). THE PROFILE ITSELF IS UNCHANGED - this
     * calls show() for the numbers (so the two endpoints can never disagree)
     * and the graph only grounds the WORDING, never a new figure.
     */
    public function explain(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];

        $profileResponse = $this->show($request, $id);
        $profilePayload = json_decode((string) $profileResponse->getContent(), true) ?: [];

        if (($profilePayload['status'] ?? 0) !== 1) {
            return $profileResponse; // same refusal/error show() already produced
        }

        $data = $profilePayload['data'];

        if (!$this->ai->isConfigured()) {
            return response()->json(['status' => 0, 'message' => 'No AI model is configured.'], 503);
        }

        // Re-resolve the subject/job role for the graph call - see
        // CompetencyGapController::narrative()'s own docblock on why this is
        // re-resolved rather than trusted from the JSON show() returned.
        $subjectId = $this->competencySubject($context, $id);
        $graphContext = null;
        if (is_int($subjectId)) {
            $user = DB::table('tbluser')->where('id', $subjectId)
                ->where('sub_institute_id', $sid)
                ->first(['id', 'jobtitle_id', 'allocated_standards']);
            $jobRole = $user ? $this->jobRoleFromUserRow($sid, $user) : null;

            if ($jobRole) {
                try {
                    $graphContext = $this->graph->contextFor($sid, $subjectId, (int) $jobRole->id);
                } catch (Throwable $e) {
                    $graphContext = null; // graph outage degrades to SQL-only, never fails the endpoint
                }
            }
        }

        try {
            $summary = $this->ai->chat([
                ['role' => 'system', 'content' => $this->profileSummarySystemPrompt()],
                ['role' => 'user', 'content' => $this->profileSummaryUserPrompt($data, $graphContext)],
            ]);
        } catch (Throwable $e) {
            return response()->json(['status' => 0, 'message' => 'The summary could not be generated.'], 502);
        }

        return response()->json([
            'status' => 1,
            'data'   => $data + ['summary' => trim($summary)],
        ]);
    }

    private function profileSummarySystemPrompt(): string
    {
        return 'You are summarising one employee\'s capability profile for their manager or HR. Use only the '
            . 'facts given in the message - never invent a competency name, level, or count that is not '
            . 'present in the input. Call out the largest gaps (current level below required) first, since '
            . 'those are the most consequential finding. If every competency is met or unmeasured, say so '
            . 'plainly rather than inventing a problem. A "Graph context" section, if present, is for '
            . 'explaining WHY - e.g. which KASBA items sit under a competency - never for a new number; the '
            . 'figures above it remain the only source of truth. Keep the answer to 3-5 sentences of plain '
            . 'language.';
    }

    /**
     * @param array{employee:array,metrics:array,competencies:array} $data
     * @param array{required_competencies:array,person_ratings:array}|null $graphContext
     */
    private function profileSummaryUserPrompt(array $data, ?array $graphContext): string
    {
        $lines = [];
        $emp = $data['employee'] ?? [];
        $metrics = $data['metrics'] ?? [];

        $lines[] = sprintf(
            '%s - role: %s, department: %s.',
            $emp['name'] ?? 'This employee',
            $emp['role'] ?? 'N/A',
            $emp['department'] ?? 'N/A'
        );
        $lines[] = sprintf(
            'Overall score: %s. Latest assessment: %s (%s).',
            $metrics['overall_score'] ?? 'N/A',
            $metrics['latest_assessment'] ?? 'N/A',
            $metrics['latest_cycle'] ?? 'no cycle'
        );

        foreach ((array) ($data['competencies'] ?? []) as $category) {
            foreach ((array) ($category['items'] ?? []) as $item) {
                $lines[] = sprintf(
                    '- %s: current %d, required %d, gap %d',
                    $item['name'],
                    $item['current'],
                    $item['required'],
                    $item['gap']
                );
            }
        }

        if ($graphContext !== null && $graphContext['required_competencies'] !== []) {
            $lines[] = '';
            $lines[] = 'Graph context (for grounding and explanation only, not for new numbers):';
            foreach ($graphContext['required_competencies'] as $rc) {
                $lines[] = sprintf(
                    '- %s has %d KASBA item(s)',
                    $rc['name'] ?: ('competency #' . $rc['competency_id']),
                    count($rc['kasba_items'])
                );
            }
            if ($graphContext['person_ratings'] !== []) {
                $lines[] = sprintf('This person has %d rated KASBA item(s) on record in the graph.', count($graphContext['person_ratings']));
            }
        }

        return implode("\n", $lines);
    }

    /**
     * GET /competency/employee-profiles/{id}/available-skills
     * Returns skills from the catalog NOT already assigned to this employee.
     */
    public function availableSkills(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }


        // G-COMP-SEC-01: $id is a route parameter. Resolve it to a subject
        // the caller is actually allowed to act on, or refuse.
        $id = $this->competencySubject($context, $id);
        if (!is_int($id)) {
            return $id;
        }
        $sid = $context['sub_institute_id'];

        $existingSkillIds = DB::table('s_skill_matrix')
            ->where('user_id', $id)
            ->whereNull('deleted_at')
            ->pluck('skill_id')
            ->toArray();

        $skills = DB::table('s_users_skills')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->where('approve_status', 'Approved')
            ->whereNotIn('id', $existingSkillIds)
            ->orderBy('category')
            ->orderBy('title')
            ->get(['id', 'title', 'category', 'description']);

        return response()->json([
            'status' => 1,
            'message' => 'Available skills fetched',
            'data' => $skills
        ]);
    }

    /**
     * POST /competency/employee-profiles/{id}/skills
     * Add a competency rating for an employee (insert into s_skill_matrix).
     */
    /**
     * PUT /competency/employee-profiles/{id}/skills/by-skill/{skillId}
     *
     * Upsert the employee's row for one skill, keyed on (user_id, skill_id).
     *
     * WHY NOT THE {matrixId} ROUTE. That one requires an existing
     * s_skill_matrix row scoped to the user, and there are 169 such rows across
     * 8 of 298 employees - so for roughly 97% of people there is nothing to
     * update and it can only 404. The Jobrole Skill tab needs to record a
     * first assessment, which means an upsert on the pair the UI actually
     * holds. The old route stays for callers that legitimately have a matrix id.
     *
     * THE FOUR KASBA COLUMNS HOLD CONFIRMED IDS, AS JSON.
     *
     * knowledge/ability/attitude/behaviour on s_skill_matrix are TEXT and
     * currently hold prose in the ~20 rows that use them. The tab's ✓/× marks
     * are confirmations of specific s_skill_knowledge_ability rows, so they are
     * stored as an array of those ids: prose would re-render wrong the moment a
     * library item is edited, and there would be no way to tell a confirmed
     * item from a renamed one. Legacy prose does not parse as JSON, so a reader
     * can still fall back to displaying it.
     *
     * Absence of a key means "not reviewed"; an empty array means "reviewed,
     * nothing confirmed". Those are different answers and both are storable.
     */
    public function upsertSkillBySkillId(Request $request, $id, $skillId)
    {
        $context = $this->competencyContext($request);
        if (!\is_array($context)) {
            return $context;
        }

        $id = $this->competencySubject($context, $id);
        if (!\is_int($id)) {
            return $id;
        }

        $validator = Validator::make($request->all(), [
            'skill_level' => 'nullable|integer|min:1|max:5',
            'knowledge'   => 'nullable|array',
            'knowledge.*' => 'integer',
            'ability'     => 'nullable|array',
            'ability.*'   => 'integer',
            'attitude'    => 'nullable|array',
            'attitude.*'  => 'integer',
            'behaviour'   => 'nullable|array',
            'behaviour.*' => 'integer',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $sid     = (int) $context['sub_institute_id'];
        $actor   = (int) $context['user_id'];
        $skillId = (int) $skillId;

        $skill = DB::table('s_users_skills')
            ->where('id', $skillId)
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->first(['id', 'title']);

        if (!$skill) {
            return response()->json(['status' => 0, 'message' => 'Skill not found.'], 404);
        }

        $update = ['updated_by' => $actor, 'updated_at' => now()];

        if ($request->filled('skill_level')) {
            $update['skill_level'] = $request->integer('skill_level');
        }

        // Every confirmed id must genuinely classify THIS skill for this
        // tenant. Without the check a caller could store any integer and the
        // tab would render confirmations that correspond to nothing.
        foreach (['knowledge', 'ability', 'attitude', 'behaviour'] as $dimension) {
            if (!$request->has($dimension)) {
                continue;
            }

            $ids = array_values(array_unique(array_map('intval', (array) $request->input($dimension))));

            if ($ids !== []) {
                $valid = DB::table('s_skill_knowledge_ability')
                    ->whereIn('id', $ids)
                    ->where('skill_id', $skillId)
                    ->where('sub_institute_id', $sid)
                    ->whereNull('deleted_at')
                    ->pluck('id')
                    ->map(fn ($value) => (int) $value)
                    ->all();

                if (count($valid) !== count($ids)) {
                    return response()->json([
                        'status'  => 0,
                        'message' => 'One or more ' . $dimension . ' items do not belong to this skill.',
                    ], 422);
                }

                $ids = $valid;
            }

            $update[$dimension] = json_encode($ids);
        }

        $existing = DB::table('s_skill_matrix')
            ->where('user_id', $id)
            ->where('skill_id', $skillId)
            ->whereNull('deleted_at')
            ->first(['id']);

        if ($existing) {
            DB::table('s_skill_matrix')->where('id', $existing->id)->update($update);
            $matrixId = (int) $existing->id;
        } else {
            $matrixId = (int) DB::table('s_skill_matrix')->insertGetId(array_merge($update, [
                'user_id'    => $id,
                'skill_id'   => $skillId,
                // Always 'skill'. The dimension of a KASBA rating lives in
                // competency_kasba_rating, not here - skill_id on this table
                // means s_users_skills.id and nothing else.
                'type'       => 'skill',
                'created_by' => $actor,
                'created_at' => now(),
            ]));
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Saved.',
            'data'    => ['matrix_id' => $matrixId, 'skill_id' => $skillId, 'title' => $skill->title],
        ]);
    }

    public function addSkill(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }


        // G-COMP-SEC-01: $id is a route parameter. Resolve it to a subject
        // the caller is actually allowed to act on, or refuse.
        $id = $this->competencySubject($context, $id);
        if (!is_int($id)) {
            return $id;
        }
        $validator = Validator::make($request->all(), [
            'skill_id' => 'required|integer',
            'skill_level' => 'required|integer|min:1|max:5',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 0,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors()
            ], 422);
        }

        // Prevent duplicates
        $exists = DB::table('s_skill_matrix')
            ->where('user_id', $id)
            ->where('skill_id', $request->input('skill_id'))
            ->whereNull('deleted_at')
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 0,
                'message' => 'This competency is already assigned to this employee.'
            ], 422);
        }

        $matrixId = DB::table('s_skill_matrix')->insertGetId([
            'user_id' => $id,
            'skill_id' => $request->input('skill_id'),
            'skill_level' => $request->input('skill_level'),
            'interest_level' => $request->input('interest_level', 0),
            // s_skill_matrix.type is an ENUM('skill','knowledge','ability',
            // 'attitude','behaviour') - it names which KASBA dimension the row
            // records, not what the screen calls the action. 'competency' is
            // not a member, so with STRICT_TRANS_TABLES active (it is on this
            // server) MySQL rejected the whole INSERT and adding a competency
            // rating always failed. Nothing in the table carries 'competency':
            // 146 rows are 'skill', 23 are NULL, none are 'competency'.
            //
            // A competency rating IS a skill row - SkillMatrixController, the
            // writer that works, uses the same vocabulary.
            'type' => 'skill',
            'created_by' => $context['user_id'],
            'updated_by' => $context['user_id'],
            'created_at' => now(),
            'updated_at' => now()
        ]);

        $skillName = DB::table('s_users_skills')->where('id', $request->input('skill_id'))->value('title');

        $this->logCompetencyActivity(
            $context['sub_institute_id'],
            $context['user_id'],
            'added_employee_competency',
            'Rated "' . ($skillName ?: 'competency') . '" at level ' . $request->input('skill_level')
                . ' for ' . $this->employeeName($id),
            'employee_skill',
            (int) $id,
            $skillName ?: ('Competency #' . $request->input('skill_id'))
        );

        return response()->json([
            'status' => 1,
            'message' => 'Competency added successfully',
            'data' => ['id' => $matrixId]
        ], 201);
    }

    /**
     * PUT /competency/employee-profiles/{id}/skills/{matrixId}
     * Update an existing competency rating.
     */
    public function updateSkill(Request $request, $id, $matrixId)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }


        // G-COMP-SEC-01: $id is a route parameter. Resolve it to a subject
        // the caller is actually allowed to act on, or refuse.
        $id = $this->competencySubject($context, $id);
        if (!is_int($id)) {
            return $id;
        }
        $validator = Validator::make($request->all(), [
            'skill_level' => 'required|integer|min:1|max:5',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 0,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $row = DB::table('s_skill_matrix')
            ->where('id', $matrixId)
            ->where('user_id', $id)
            ->whereNull('deleted_at')
            ->first();

        if (!$row) {
            return response()->json(['status' => 0, 'message' => 'Skill rating not found'], 404);
        }

        $update = [
            'skill_level' => $request->input('skill_level'),
            'interest_level' => $request->input('interest_level', $row->interest_level),
        ];

        DB::table('s_skill_matrix')->where('id', $matrixId)->update($update + [
            'updated_by' => $context['user_id'],
            'updated_at' => now()
        ]);

        $skillName = DB::table('s_users_skills')->where('id', $row->skill_id)->value('title');

        $this->logCompetencyActivity(
            $context['sub_institute_id'],
            $context['user_id'],
            'updated_employee_competency',
            'Re-rated "' . ($skillName ?: 'competency') . '" for ' . $this->employeeName($id),
            'employee_skill',
            (int) $id,
            $skillName ?: ('Competency #' . $row->skill_id),
            $this->diffChanges($row, $update, [
                'skill_level'    => 'Proficiency Level',
                'interest_level' => 'Interest Level',
            ])
        );

        return response()->json([
            'status' => 1,
            'message' => 'Competency rating updated successfully'
        ]);
    }

    /**
     * GET /competency/employee-profiles/{id}/skills/{skillId}/history
     * Returns the update history for a specific skill from s_skill_matrix.
     */
    public function skillHistory(Request $request, $id, $skillId)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }


        // G-COMP-SEC-01: $id is a route parameter. Resolve it to a subject
        // the caller is actually allowed to act on, or refuse.
        $id = $this->competencySubject($context, $id);
        if (!is_int($id)) {
            return $id;
        }
        // Since we don't have a dedicated history table, return the current entry
        // along with activity log entries for this skill.
        $current = DB::table('s_skill_matrix as m')
            ->join('s_users_skills as s', 'm.skill_id', '=', 's.id')
            ->leftJoin('tbluser as asr', 'm.updated_by', '=', 'asr.id')
            ->where('m.user_id', $id)
            ->where('m.skill_id', $skillId)
            ->select(
                's.title',
                's.category',
                's.description',
                'm.skill_level',
                'm.interest_level',
                'm.knowledge',
                'm.ability',
                'm.created_at',
                'm.updated_at',
                'asr.first_name as assessor_fname',
                'asr.last_name as assessor_lname'
            )
            ->first();

        if (!$current) {
            return response()->json(['status' => 0, 'message' => 'Skill not found for this user'], 404);
        }

        return response()->json([
            'status' => 1,
            'message' => 'Skill history fetched',
            'data' => [
                'skill' => [
                    'name' => $current->title,
                    'category' => $current->category,
                    'description' => $current->description,
                    'current_level' => (int) $current->skill_level,
                    'interest_level' => (int) ($current->interest_level ?: 0),
                    'knowledge' => (int) ($current->knowledge ?: 0),
                    'ability' => (int) ($current->ability ?: 0),
                    'assessor' => trim(($current->assessor_fname ?: '') . ' ' . ($current->assessor_lname ?: '')),
                    'created_at' => $current->created_at,
                    'updated_at' => $current->updated_at
                ],
                'timeline' => [
                    [
                        'action' => 'Current Rating',
                        'level' => (int) $current->skill_level,
                        'date' => $current->updated_at ? date('d M Y', strtotime($current->updated_at)) : 'N/A',
                        'by' => trim(($current->assessor_fname ?: '') . ' ' . ($current->assessor_lname ?: '')) ?: 'System'
                    ],
                    [
                        'action' => 'Initial Assessment',
                        'level' => (int) $current->skill_level,
                        'date' => $current->created_at ? date('d M Y', strtotime($current->created_at)) : 'N/A',
                        'by' => 'System'
                    ]
                ]
            ]
        ]);
    }

    /** Private competency-profile note for this employee. */
    public function notes(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }


        // G-COMP-SEC-01: $id is a route parameter. Resolve it to a subject
        // the caller is actually allowed to act on, or refuse.
        $id = $this->competencySubject($context, $id);
        if (!is_int($id)) {
            return $id;
        }

        // P1 (GAP25, owner decision 2 of 7 Dec 2026): HR's private note about a person is not readable by that person. competencySubject lets anybody read their OWN record, so the
        // subject is refused here unless they are in the writer tier (administrator, HR Manager, HR Executive: the people who may file a note about anybody). Everybody who passed the
        // check above for SOMEBODY ELSE's record (the HR-elevated tier) reads as before.
        if ($id === (int) ($context['user_id'] ?? 0)
            && !SubjectAuthority::userSatisfies($id, SubjectAuthority::RECORD_OWNERS)) {
            return response()->json([
                'status'  => 0,
                'message' => 'Private notes about a person are for HR and administrators only. You cannot read the note on your own profile.',
            ], 403);
        }

        $row = DB::table('s_competency_employee_notes')
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->where('user_id', $id)
            ->first();

        return response()->json([
            'status'  => 1,
            'message' => 'Notes fetched successfully',
            'data'    => [
                'note'       => $row->note ?? '',
                'updated_at' => $row->updated_at ?? null,
            ],
        ]);
    }

    /** Create/update this employee's private note (one row per tenant+employee). */
    public function saveNotes(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        // G-COMP-SEC-01: $id is a route parameter. Resolve it to a subject
        // the caller is actually allowed to act on, or refuse.
        $id = $this->competencySubject($context, $id);
        if (!is_int($id)) {
            return $id;
        }

        // P1 (lead's follow-up to the read rule of notes()): the subject is not in the writer tier unless administrator / HR Manager / HR Executive, so a note ABOUT THEMSELVES is refused
        // too. Without this a reporting manager (the route admits the manager profile for their reports) could replace the note HR filed about them, which they may not even read.
        if ($id === (int) ($context['user_id'] ?? 0)
            && !SubjectAuthority::userSatisfies($id, SubjectAuthority::RECORD_OWNERS)) {
            return response()->json([
                'status'  => 0,
                'message' => 'Private notes about a person are for HR and administrators only. You cannot change the note on your own profile.',
            ], 403);
        }
        $sid = $context['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'note' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $existing = DB::table('s_competency_employee_notes')
            ->where('sub_institute_id', $sid)
            ->where('user_id', $id)
            ->first();

        if ($existing) {
            DB::table('s_competency_employee_notes')->where('id', $existing->id)->update([
                'note'       => $request->input('note'),
                'updated_by' => $context['user_id'],
                'updated_at' => now(),
            ]);
        } else {
            DB::table('s_competency_employee_notes')->insert([
                'sub_institute_id' => $sid,
                'user_id'          => (int) $id,
                'note'             => $request->input('note'),
                'created_by'       => $context['user_id'],
                'updated_by'       => $context['user_id'],
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
        }

        // Logged as a comment so the note reaches the Audit Center's Comments
        // tab. Only the fact and the author are recorded in `description` - the
        // note body itself stays on the profile it belongs to.
        $this->logCompetencyActivity(
            $sid,
            $context['user_id'],
            'commented_employee_profile',
            ($existing ? 'Updated notes on ' : 'Added notes on ') . $this->employeeName($id) . "'s profile",
            'employee_note',
            (int) $id,
            $this->employeeName($id)
        );

        return response()->json(['status' => 1, 'message' => 'Notes saved successfully']);
    }

    /** This employee's certifications (s_competency_certifications). */
    public function certifications(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }


        // G-COMP-SEC-01: $id is a route parameter. Resolve it to a subject
        // the caller is actually allowed to act on, or refuse.
        $id = $this->competencySubject($context, $id);
        if (!is_int($id)) {
            return $id;
        }
        $rows = DB::table('s_competency_certifications')
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->where('user_id', $id)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->get();

        $data = $rows->map(fn ($r) => [
            'id'            => (int) $r->id,
            'name'          => $r->name,
            'issuing_body'  => $r->issuing_body,
            'credential_id' => $r->credential_id,
            'status'        => $r->status,
            'issued_date'   => $r->issued_date ? date('d M Y', strtotime($r->issued_date)) : null,
            'expiry_date'   => $r->expiry_date ? date('d M Y', strtotime($r->expiry_date)) : null,
        ])->all();

        return response()->json(['status' => 1, 'message' => 'Certifications fetched successfully', 'data' => $data]);
    }

    /** This employee's development plans (s_competency_development_plans). */
    public function developmentPlans(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }


        // G-COMP-SEC-01: $id is a route parameter. Resolve it to a subject
        // the caller is actually allowed to act on, or refuse.
        $id = $this->competencySubject($context, $id);
        if (!is_int($id)) {
            return $id;
        }
        $rows = DB::table('s_competency_development_plans')
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->where('user_id', $id)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->get();

        $data = $rows->map(fn ($r) => [
            'id'         => (int) $r->id,
            'title'      => $r->title,
            'status'     => $r->status,
            'progress'   => (int) $r->progress,
            'start_date' => $r->start_date ? date('d M Y', strtotime($r->start_date)) : null,
            'due_date'   => $r->due_date ? date('d M Y', strtotime($r->due_date)) : null,
        ])->all();

        return response()->json(['status' => 1, 'message' => 'Development plans fetched successfully', 'data' => $data]);
    }

    /** This employee's evidence items (s_competency_evidence). */
    public function evidence(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }


        // G-COMP-SEC-01: $id is a route parameter. Resolve it to a subject
        // the caller is actually allowed to act on, or refuse.
        $id = $this->competencySubject($context, $id);
        if (!is_int($id)) {
            return $id;
        }
        // QF3: the competency name used to be `s_users_skills.title` joined on the bare id (another organisation's skill for tenant-6 rows).
        $rows = DB::table('s_competency_evidence as e')
            ->where('e.sub_institute_id', $context['sub_institute_id'])
            ->where('e.user_id', $id)
            ->whereNull('e.deleted_at')
            ->orderByDesc('e.id')
            ->get(['e.id', 'e.title', 'e.evidence_type', 'e.description', 'e.link', 'e.status', 'e.competency_id', 'e.created_at']);

        $competencyNames = CompetencyNames::resolveMany(
            (int) $context['sub_institute_id'],
            $rows->map(fn ($r) => ['id' => $r->competency_id, 'saved_at' => $r->created_at])->all()
        );

        $data = $rows->map(fn ($r, $i) => [
            'id'              => (int) $r->id,
            'title'           => $r->title,
            'evidence_type'   => $r->evidence_type,
            'description'     => $r->description,
            'link'            => $r->link,
            'status'          => $r->status,
            'competency_id'   => $r->competency_id ? (int) $r->competency_id : null,
            'competency_name' => $competencyNames[$i] ?? null,
            'date'            => $r->created_at ? date('d M Y', strtotime($r->created_at)) : null,
        ])->all();

        // Task evidence is system-created and lives in the shared evidence
        // ledger, not in the manual profile-evidence table. Surface it here so
        // a verified task cannot silently disappear from Employee Profiles.
        if (EvidenceSchema::hasTable('competency_evidence')
            && EvidenceSchema::hasColumn('competency_evidence', 'verification')
            && EvidenceSchema::hasColumn('competency_evidence', 'source_type')
            && EvidenceSchema::hasColumn('competency_evidence', 'source_id')) {
            $taskColumns = ['id', 'source_id', 'competency_id', 'verification', 'created_at'];
            if (EvidenceSchema::hasColumn('competency_evidence', 'applied_note')) {
                $taskColumns[] = 'applied_note';
            }
            $taskRows = DB::table('competency_evidence')
                ->where('sub_institute_id', $context['sub_institute_id'])
                ->where('user_id', $id)
                ->where('source_type', 'task')
                ->where('verification', '!=', 'withdrawn')
                ->orderByDesc('id')
                ->get($taskColumns);

            if ($taskRows->isNotEmpty()) {
                $taskNames = CompetencyNames::resolveMany(
                    (int) $context['sub_institute_id'],
                    $taskRows->map(fn ($r) => ['id' => $r->competency_id, 'saved_at' => $r->created_at])->all()
                );
                foreach ($taskRows as $i => $task) {
                    $data[] = [
                        'id' => (int) $task->id,
                        'title' => 'Task #' . (int) $task->source_id,
                        'evidence_type' => 'task',
                        'description' => $task->applied_note ?? null,
                        'link' => null,
                        'status' => $task->verification,
                        'competency_id' => $task->competency_id ? (int) $task->competency_id : null,
                        'competency_name' => $taskNames[$i] ?? null,
                        'date' => $task->created_at ? date('d M Y', strtotime($task->created_at)) : null,
                    ];
                }
            }
        }

        return response()->json(['status' => 1, 'message' => 'Evidence fetched successfully', 'data' => $data]);
    }

    public function storeEvidence(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        // G-COMP-SEC-01: $id is a route parameter. Resolve it to a subject
        // the caller is actually allowed to act on, or refuse.
        $id = $this->competencySubject($context, $id);
        if (!is_int($id)) {
            return $id;
        }
        $sid = $context['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'title'         => 'required|string|max:191',
            'evidence_type' => 'nullable|string|max:50',
            'description'   => 'nullable|string',
            'link'          => 'nullable|string|max:500',
            'competency_id' => 'nullable|integer',
            'status'        => 'nullable|in:verified,pending',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $newId = DB::table('s_competency_evidence')->insertGetId([
            'sub_institute_id' => $sid,
            'user_id'          => (int) $id,
            'competency_id'    => $request->input('competency_id'),
            'title'            => $request->input('title'),
            'evidence_type'    => $request->input('evidence_type', 'document'),
            'description'      => $request->input('description'),
            'link'             => $request->input('link'),
            'status'           => $request->input('status', 'pending'),
            'created_by'       => $context['user_id'],
            'updated_by'       => $context['user_id'],
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $this->logCompetencyActivity($sid, $context['user_id'], 'added_evidence', 'Added evidence "' . $request->input('title') . '"', 'evidence', $newId, $request->input('title'));

        return response()->json(['status' => 1, 'message' => 'Evidence added successfully', 'data' => ['id' => $newId]], 201);
    }

    public function deleteEvidence(Request $request, $id, $evidenceId)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }


        // G-COMP-SEC-01: $id is a route parameter. Resolve it to a subject
        // the caller is actually allowed to act on, or refuse.
        $id = $this->competencySubject($context, $id);
        if (!is_int($id)) {
            return $id;
        }
        $evidence = DB::table('s_competency_evidence')
            ->where('id', $evidenceId)->where('user_id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])->whereNull('deleted_at')->first();
        if (!$evidence) {
            return response()->json(['status' => 0, 'message' => 'Evidence not found'], 404);
        }

        DB::table('s_competency_evidence')->where('id', $evidenceId)->update([
            'deleted_at' => now(),
            'deleted_by' => $context['user_id'],
        ]);

        $this->logCompetencyActivity(
            $context['sub_institute_id'],
            $context['user_id'],
            'deleted_evidence',
            'Removed evidence "' . $evidence->title . '"',
            'evidence',
            (int) $evidenceId,
            $evidence->title
        );

        return response()->json(['status' => 1, 'message' => 'Evidence removed successfully']);
    }

    /**
     * Career path: the employee's current role and the roles it can progress to
     * (from s_user_jobrole.related_jobrole — a comma-separated role list).
     */
    public function careerPath(Request $request, $id)
    {
        $context = $this->competencyContext($request);
        if (!is_array($context)) {
            return $context;
        }

        // G-COMP-SEC-01: $id is a route parameter. Resolve it to a subject
        // the caller is actually allowed to act on, or refuse.
        $id = $this->competencySubject($context, $id);
        if (!is_int($id)) {
            return $id;
        }
        $sid = $context['sub_institute_id'];

        $user = DB::table('tbluser')->where('id', $id)->where('sub_institute_id', $sid)->first();
        if (!$user) {
            return response()->json(['status' => 0, 'message' => 'User not found'], 404);
        }

        // jobtitle_id, then allocated_standards, then the job role named on the
        // most recent assessment. The middle step was missing here: this knew
        // jobtitle_id is unreliable and jumped straight to assessments, so an
        // employee with a role in allocated_standards but no assessment
        // resolved to nothing.
        $currentRole = $this->jobRoleForUser((int) $sid, (int) $id, true);
        $currentRoleName = $currentRole->jobrole ?? null;

        $current = $currentRoleName ? [
            'jobrole'     => $currentRoleName,
            'department'  => $currentRole->department ?? null,
            'description' => $currentRole->description ?? null,
            'job_level'   => ($currentRole->job_level ?? null) ?: null,
        ] : null;

        // Preferred: explicit related roles. Fallback: other roles in the same
        // department (lateral moves) so the path is meaningful even when the
        // role has no related_jobrole configured.
        $names = [];
        $pathSource = 'related';
        if ($currentRole && !empty($currentRole->related_jobrole)) {
            $names = array_values(array_unique(array_filter(array_map('trim', explode(',', $currentRole->related_jobrole)))));
        }
        if (empty($names) && $currentRole && !empty($currentRole->department)) {
            $names = DB::table('s_user_jobrole')
                ->where('sub_institute_id', $sid)->whereNull('deleted_at')
                ->where('department', $currentRole->department)
                ->where('jobrole', '!=', $currentRoleName)
                ->whereNotNull('jobrole')->where('jobrole', '!=', '')
                ->distinct()->orderBy('jobrole')->limit(8)->pluck('jobrole')->all();
            $pathSource = 'department';
        }

        $nextRoles = [];
        foreach (array_slice($names, 0, 12) as $name) {
            $role = DB::table('s_user_jobrole')
                ->where('sub_institute_id', $sid)->where('jobrole', $name)->whereNull('deleted_at')->first();
            $requiredSkills = DB::table('s_user_skill_jobrole')
                ->where('sub_institute_id', $sid)->where('jobrole', $name)->whereNull('deleted_at')
                ->distinct()->count('skill');

            $nextRoles[] = [
                'jobrole'         => $name,
                'department'      => $role->department ?? null,
                'description'     => $role ? \Illuminate\Support\Str::limit((string) $role->description, 160) : null,
                'required_skills' => $requiredSkills,
            ];
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Career path fetched successfully',
            'data'    => ['current' => $current, 'next_roles' => $nextRoles, 'path_source' => $pathSource],
        ]);
    }

    /**
     * The employee's display name, for activity descriptions. The subject of a
     * profile write is always the route param, never the calling actor.
     */
    private function employeeName($userId): string
    {
        $user = DB::table('tbluser')->where('id', $userId)->first();

        if (!$user) {
            return 'employee #' . $userId;
        }

        $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));

        return $name !== '' ? $name : ($user->user_name ?? ('employee #' . $userId));
    }
}
