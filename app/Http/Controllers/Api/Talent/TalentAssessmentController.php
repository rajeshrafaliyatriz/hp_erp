<?php

namespace App\Http\Controllers\Api\Talent;

use App\Domain\Audit\Audit;
use App\Domain\EmployeeRecord\RecordSchema;
use App\Http\Controllers\Api\Talent\Concerns\ResolvesTalentContext;
use App\Http\Controllers\Controller;
use App\Services\Competency\TenantJobRoles;
use App\Services\Talent\AssessmentClock;
use App\Services\Talent\AssessmentIntegrity;
use App\Services\Talent\CandidateAssessmentService;
use App\Services\Talent\CandidateInvitations;
use App\Services\Talent\CandidatePack;
use App\Services\Talent\NeedsDecision;
use App\Services\Talent\RecruitmentAssessmentGenerator;
use App\Services\Talent\RoundPapers;
use App\Services\Talent\RoundSchema;
use App\Services\Talent\ShortlistVerdict;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The HR side of candidate assessment: blueprints, invitations, results.
 *
 * ── WHERE THE TENANT COMES FROM ─────────────────────────────────────────────
 *
 * From the token's owner, via talentContext(). Never from a request parameter.
 * Every read and every write in this class is scoped to it, and a row belonging
 * to another organisation returns 404 rather than 403 - a 403 confirms the row
 * exists, which is itself a leak.
 *
 * ── WHAT A BLUEPRINT IS ─────────────────────────────────────────────────────
 *
 * The standing decision for a job role: which kinds of test, how many questions,
 * the total marks, and the mark a candidate must reach.
 *
 * ROUND-WISE TESTS (26 Dec 2026, once 2027_02_04_100000 has run on the host): a role has a PLAN of
 * tests (Test 1 of N, Test 2 of N), a blueprint row is one test of it with its own pass mark in
 * percent, weight, "move on automatically" switch and ONE fixed paper that every candidate of that
 * test sits (in an order of their own: the owner decided it on 26 Dec; before it, a fresh paper was
 * written for every invitation). On a host that has not run the file everything here behaves as it
 * always did: one template per role, a paper for every invitation, the pass mark in marks
 * (RoundSchema says which host this is). The invitation itself is CandidateInvitations.
 */
class TalentAssessmentController extends Controller
{
    use ResolvesTalentContext;

    public function __construct(
        private CandidateAssessmentService $assessments,
        private RecruitmentAssessmentGenerator $generator,
    ) {
    }

    /** GET /api/talent/assessment/blueprints */
    public function blueprints(Request $request)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $rounds = RoundSchema::blueprints();

        $query = DB::table('talent_assessment_blueprints as b')
            /*
             * s_user_jobrole, not s_jobrole. A blueprint's jobrole_id names a
             * role in THIS organisation's library, because that is what it has
             * to match: the invitation query below joins it to
             * talent_job_postings.jobrole_id, and postings carry tenant-library
             * ids. See the comment on the validation in store().
             */
            ->leftJoin('s_user_jobrole as r', function ($join) use ($sid) {
                $join->on('r.id', '=', 'b.jobrole_id')
                    ->where('r.sub_institute_id', '=', $sid)
                    ->whereNull('r.deleted_at');
            })
            ->leftJoin('hrms_departments as d', function ($join) use ($sid) {
                $join->on('d.id', '=', 'b.department_id')
                    ->where('d.sub_institute_id', '=', $sid)
                    ->whereNull('d.deleted_at');
            })
            ->where('b.sub_institute_id', $sid)
            ->whereNull('b.deleted_at');

        // the plan of a role reads in test order; before the rounds migration the newest template is first, as it always was
        $rounds
            ? $query->orderBy('b.jobrole_id')->orderBy('b.round_no')->orderBy('b.id')
            : $query->orderBy('b.id', 'desc');

        // `s_user_jobrole` has no `sector` column on the live or the dev database (only `s_jobrole` does; found in a real browser run, 26 Dec 2026): selecting it made this whole list a 500 and the
        // screen read "No exam templates yet". The table is asked, never assumed; a host without the column answers null.
        $sectorColumn = RecordSchema::hasColumn('s_user_jobrole', 'sector') ? 'r.sector' : DB::raw('NULL as sector');

        $rows = $query->get(array_merge([
            'b.id', 'b.department_id', 'b.jobrole_id', 'b.title', 'b.test_types',
            'b.question_count', 'b.total_marks', 'b.qualification_marks',
            'b.time_limit_minutes', 'b.is_active', 'b.updated_at',
            'r.jobrole', $sectorColumn, 'd.department as department_name',
        ], $rounds ?['b.round_no', 'b.kind', 'b.pass_percent', 'b.weight', 'b.auto_advance', 'b.valid_days', 'b.paper_test_id', 'b.paper_strategy'] : []));

        /*
         * WHAT EACH TEMPLATE CAN DO TODAY, read once for all of them (grouped queries, not one per card).
         *
         * `strategy_today` is how a paper for this role would be written if somebody were invited now - 'competency' when the role has usable competencies with KASBA items, 'catalogue'
         * when it has only a skills-catalogue link, 'none' when it has neither (no exam can be written for it). It is today's answer, not a property of the template: the invitation
         * decides again, and records the answer on the sitting. `open_postings` is the number of postings an invitation could match to this template (the matching never reads a posting's
         * status, only that it is not deleted and carries the role): 0 means the template can never be used.
         */
        $roleIds = $rows->pluck('jobrole_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $coverage = TenantJobRoles::kasbaCoverage($sid, $roleIds);
        $linked = $this->catalogueLinked($sid, $roleIds);
        $postings = $this->postingCounts($sid, $roleIds);

        // WHO HAS BEEN SENT EACH TEST, and what its paper looks like: two grouped reads, only on a host that has tests with papers
        $sent = $rounds ? $this->sittingCounts($rows->pluck('id')->all(), $sid) : [];
        $papers = $rounds ? $this->paperFigures($rows->pluck('paper_test_id')->all(), $sid) : [];
        $planSize = $rows->groupBy(fn ($b) => (int) $b->jobrole_id)->map->count();

        return response()->json([
            'status' => 1,
            'data' => $rows->map(fn ($b) => [
                'id'                  => (int) $b->id,
                'department_id'       => $b->department_id ? (int) $b->department_id : null,
                'department_name'     => $b->department_name,
                'jobrole_id'          => (int) $b->jobrole_id,
                'jobrole'             => $b->jobrole,
                'sector'              => $b->sector,
                'title'               => $b->title,
                // Sent as an array so the client never parses the comma list itself.
                'test_types'          => array_values(array_filter(explode(',', (string) $b->test_types))),
                'question_count'      => (int) $b->question_count,
                'total_marks'         => (int) $b->total_marks,
                'qualification_marks' => (int) $b->qualification_marks,
                'time_limit_minutes'  => $b->time_limit_minutes ? (int) $b->time_limit_minutes : null,
                'is_active'           => (bool) $b->is_active,
                'updated_at'          => $b->updated_at,
                // competencies a paper would be built on (with KASBA items), not the bare map count
                'competency_count'    => $coverage[(int) $b->jobrole_id]['competencies'] ?? 0,
                'strategy_today'      => $this->strategyToday((int) $b->jobrole_id, $coverage, $linked),
                'open_postings'       => $postings[(int) $b->jobrole_id] ?? 0,
            ] + ($rounds ? [
                // the plan: which test of the role this is, its rule, and its paper
                'round_no'            => max(1, (int) $b->round_no),
                'tests_in_plan'       => (int) ($planSize[(int) $b->jobrole_id] ?? 1),
                'kind'                => $b->kind,
                'pass_percent'        => CandidateAssessmentService::frozenPassPercent($b),
                'weight'              => $b->weight === null ? 1.0 : (float) $b->weight,
                'auto_advance'        => (bool) $b->auto_advance,
                'valid_days'          => (int) $b->valid_days,
                'paper_test_id'       => $b->paper_test_id ? (int) $b->paper_test_id : null,
                'paper'               => $papers[(int) $b->paper_test_id] ?? null,
                // sittings of this test: once there are any the test can be paused but not removed or moved, and its paper only copied
                'sittings'            => $sent[(int) $b->id]['all'] ?? 0,
                'open_sittings'       => $sent[(int) $b->id]['open'] ?? 0,
            ] : [])),
            'test_types' => RecruitmentAssessmentGenerator::TEST_TYPES,
            'rounds_ready' => $rounds && RoundSchema::sittings(),
            'max_tests' => RoundSchema::MAX_ROUNDS,
        ], 200);
    }

    /**
     * How many DIFFERENT candidates each test has been sent to (`all`: a retake or a replaced attempt does not count the same person twice, though the attempts stay in the table as the
     * record; found in a real browser run, where one retake made "Sent to 5 candidates" for four people), and how many sittings are still open (invited or started).
     *
     * @param  list<int>  $blueprintIds
     * @return array<int, array{all: int, open: int}>
     */
    private function sittingCounts(array $blueprintIds, int $sid): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $blueprintIds))));

        if ($ids === []) {
            return [];
        }

        $out = [];
        foreach (DB::table('talent_candidate_assessments')->where('sub_institute_id', $sid)->whereNull('deleted_at')->whereIn('blueprint_id', $ids)
            ->groupBy('blueprint_id')
            ->selectRaw("blueprint_id, COUNT(DISTINCT application_id) as n, SUM(CASE WHEN status IN ('invited', 'started') THEN 1 ELSE 0 END) as open_n")->get() as $row) {
            $out[(int) $row->blueprint_id] = ['all' => (int) $row->n, 'open' => (int) $row->open_n];
        }

        return $out;
    }

    /**
     * What each test's paper looks like for the plan cards: its state, how many questions, the marks they add up to, and whether it has been sat (then it can only be copied).
     *
     * @param  list<mixed>  $paperIds
     * @return array<int, array{status: string, published: bool, question_count: int, total_marks: float, locked: bool}>
     */
    private function paperFigures(array $paperIds, int $sid): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $paperIds))));

        if ($ids === []) {
            return [];
        }

        $questions = DB::table('competency_assessment_question')->where('sub_institute_id', $sid)->whereIn('test_id', $ids)
            ->groupBy('test_id')->selectRaw('test_id, COUNT(*) as n, SUM(max_score) as marks')->get()->keyBy(fn ($row) => (int) $row->test_id);
        $sat = DB::table('talent_candidate_assessments')->where('sub_institute_id', $sid)->whereIn('test_id', $ids)->distinct()->pluck('test_id')->map(fn ($id) => (int) $id)->all();

        $out = [];
        foreach (DB::table('competency_assessment_test')->where('sub_institute_id', $sid)->whereNull('deleted_at')->whereIn('id', $ids)->get(['id', 'status']) as $test) {
            $figures = $questions->get((int) $test->id);
            $out[(int) $test->id] = [
                'status' => (string) $test->status,
                'published' => $test->status === 'published',
                'question_count' => (int) ($figures->n ?? 0),
                'total_marks' => (float) ($figures->marks ?? 0),
                'locked' => in_array((int) $test->id, $sat, true),
            ];
        }

        return $out;
    }

    /**
     * POST /api/talent/assessment/blueprints — create or update one test of a job role's plan.
     *
     * On a host with rounds a role has SEVERAL tests: (role, test number) is the key, the pass mark is a percent (the marks the old screen shows are worked out from it), and `kind` says
     * whether HR writes the paper ('simple') or it is written from the role's competencies ('competency'). Before the migration it is the old one-template-per-role rule, word for word.
     */
    public function storeBlueprint(Request $request)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $actor = $context['user_id'];
        $rounds = RoundSchema::blueprints();

        // a test HR writes by hand needs none of the generator's settings: the paper is its own question count and its test type is an aptitude test
        if ($rounds && $request->input('kind') === 'simple') {
            $request->merge([
                'test_types'     => $request->filled('test_types') ? $request->input('test_types') : ['aptitude'],
                'question_count' => $request->filled('question_count') ? $request->input('question_count') : 10,
            ]);
        }

        $rules = [
            'id'                  => 'nullable|integer',
            'department_id'       => 'nullable|integer',
            'jobrole_id'          => 'required|integer',
            'title'               => 'nullable|string|max:191',
            'test_types'          => 'required|array|min:1',
            'test_types.*'        => 'string|in:' . implode(',', array_keys(RecruitmentAssessmentGenerator::TEST_TYPES)),
            'question_count'      => 'required|integer|min:1|max:50',
            'total_marks'         => 'required|integer|min:1|max:1000',
            /*
             * The pass mark cannot exceed the total. Without this, HR can set a
             * threshold nobody can reach and every candidate is held for manual
             * review with no explanation on screen.
             */
            'qualification_marks' => 'required|integer|min:0|lte:total_marks',
            'time_limit_minutes'  => 'nullable|integer|min:5|max:480',
            'is_active'           => 'nullable|boolean',
        ];

        if ($rounds) {
            // the pass mark is a percent now; the marks are optional (an old client that sends only the marks is still understood)
            $rules['qualification_marks'] = 'nullable|integer|min:0|lte:total_marks';
            $rules += [
                'round_no'     => 'nullable|integer|min:1|max:' . RoundSchema::MAX_ROUNDS,
                'kind'         => 'nullable|string|in:simple,competency',
                'pass_percent' => 'nullable|numeric|min:1|max:100',
                'weight'       => 'nullable|numeric|min:0|max:100',
                'auto_advance' => 'nullable|boolean',
                'valid_days'   => 'nullable|integer|min:1|max:90',
            ];
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        if ($rounds && ! $request->filled('pass_percent') && ! $request->filled('qualification_marks')) {
            return response()->json(['status' => 0, 'message' => 'Set the pass mark for this test.'], 422);
        }

        /*
         * THE BLUEPRINT'S ROLE IS A TENANT ROLE, NOT A CATALOGUE ROLE.
         *
         * This checked s_jobrole - the global catalogue - while the invitation
         * query joins b.jobrole_id to talent_job_postings.jobrole_id, and
         * postings carry s_user_jobrole ids. Two id spaces on one join: a
         * blueprint created against the catalogue could never match a posting,
         * so no candidate would ever be offered an assessment however many
         * blueprints HR built.
         *
         * It was latent rather than broken - there are 0 blueprints on either
         * host, so nothing has hit it yet, and aligning it now costs nothing.
         * Doing it after the first blueprint exists would mean migrating rows
         * whose id space is ambiguous.
         *
         * Scoped to the tenant so a blueprint cannot be built against another
         * organisation's role.
         */
        $roleExists = DB::table('s_user_jobrole')
            ->where('id', $request->integer('jobrole_id'))
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->exists();

        if (!$roleExists) {
            return response()->json([
                'status'  => 0,
                'message' => 'That job role is not in your organisation\'s library.',
            ], 422);
        }

        if ($request->filled('department_id')) {
            $departmentExists = DB::table('hrms_departments')
                ->where('id', $request->integer('department_id'))
                ->where('sub_institute_id', $sid)
                ->whereNull('deleted_at')
                ->exists();

            if (!$departmentExists) {
                return response()->json([
                    'status'  => 0,
                    'message' => 'That department is not in your organisation.',
                ], 422);
            }
        }

        $values = [
            'department_id'       => $request->filled('department_id') ? $request->integer('department_id') : null,
            'jobrole_id'          => $request->integer('jobrole_id'),
            'title'               => $request->input('title'),
            'test_types'          => implode(',', $request->input('test_types')),
            'question_count'      => $request->integer('question_count'),
            'total_marks'         => $request->integer('total_marks'),
            'qualification_marks' => $request->integer('qualification_marks'),
            'time_limit_minutes'  => $request->filled('time_limit_minutes') ? $request->integer('time_limit_minutes') : null,
            'is_active'           => $request->boolean('is_active', true) ? 1 : 0,
            'updated_by'          => $actor,
            'updated_at'          => now(),
        ];

        if ($rounds) {
            $total = $request->integer('total_marks');
            // THE PASS MARK IS A PERCENT. The marks beside it are worked out for the old screen only (nothing branches on them): the smallest whole number of marks that is at least the percent.
            $percent = $request->filled('pass_percent')
                ? round((float) $request->input('pass_percent'), 2)
                : round($request->integer('qualification_marks') / max(1, $total) * 100, 2);

            $values['pass_percent'] = $percent;
            $values['qualification_marks'] = min($total, (int) ceil(round($percent * $total / 100, 6)));
            $values['weight'] = $request->filled('weight') ? round((float) $request->input('weight'), 2) : 1;
            $values['auto_advance'] = $request->boolean('auto_advance', true) ? 1 : 0;
            $values['valid_days'] = $request->filled('valid_days') ? $request->integer('valid_days') : CandidateAssessmentService::TTL_DAYS;

            if ($request->filled('kind')) {
                $values['kind'] = (string) $request->input('kind');
            }
        }

        if ($request->filled('id')) {
            // Tenant-scoped, so an id from another organisation updates nothing
            // and reports not-found rather than silently succeeding (F-67).
            $existing = DB::table('talent_assessment_blueprints')
                ->where('id', $request->integer('id'))->where('sub_institute_id', $sid)
                ->whereNull('deleted_at')->first();

            if (!$existing) {
                return response()->json(['status' => 0, 'message' => 'Blueprint not found.'], 404);
            }

            if ($rounds) {
                // which test of the plan it is does not change here (a test is moved with the plan's own arrows), and its job role stays
                $values['jobrole_id'] = (int) $existing->jobrole_id;
                $refused = $this->refuseChangeOfSatTest($existing, $values, $sid);

                if ($refused !== null) {
                    return $refused;
                }
            }

            DB::table('talent_assessment_blueprints')->where('id', $existing->id)->update($values);
            $id = (int) $existing->id;

            $this->auditTestChange($existing, $values, $sid, $actor);

            return response()->json(['status' => 1, 'message' => 'Blueprint saved.', 'data' => ['id' => $id] + ($rounds ? ['round_no' => max(1, (int) $existing->round_no)] : [])], 200);
        }

        if ($rounds) {
            return $this->createTest($request, $values, $sid, $actor);
        }

        /*
         * ONE BLUEPRINT PER ROLE PER ORGANISATION - `tab_tenant_jobrole_unique`.
         *
         * Checked here rather than left to the constraint, because the
         * constraint's answer is a 500 and an SQLSTATE. HR needs to be told
         * that a blueprint already exists and which one, so they can edit it
         * instead of guessing why saving failed.
         */
        $clash = DB::table('talent_assessment_blueprints')
            ->where('sub_institute_id', $sid)
            ->where('jobrole_id', $request->integer('jobrole_id'))
            ->whereNull('deleted_at')
            ->first(['id', 'title']);

        if ($clash) {
            return response()->json([
                'status' => 0,
                'message' => 'This job role already has a blueprint'
                    . ($clash->title ? ' ("' . $clash->title . '")' : '')
                    . '. Edit that one rather than adding a second.',
                'reason' => 'duplicate_jobrole',
                'data' => ['id' => (int) $clash->id],
            ], 422);
        }

        /*
         * A REMOVED TEMPLATE FOR THE SAME ROLE IS BROUGHT BACK, NOT INSERTED OVER.
         *
         * `tab_tenant_jobrole_unique` is on (sub_institute_id, jobrole_id) and ignores `deleted_at`, so a template that was removed still owns its role's slot: a new insert for the
         * same role failed with a duplicate-key error (a 500) even though the screen showed no template for that role. The removed row is revived with the fields just sent -
         * `deleted_at` cleared, everything else replaced - which is what the person pressing "Create template" asked for. Its original author and date stay.
         */
        $removed = DB::table('talent_assessment_blueprints')
            ->where('sub_institute_id', $sid)
            ->where('jobrole_id', $request->integer('jobrole_id'))
            ->whereNotNull('deleted_at')
            ->orderByDesc('id')
            ->first(['id']);

        if ($removed) {
            DB::table('talent_assessment_blueprints')->where('id', $removed->id)->update($values + ['deleted_at' => null]);

            return response()->json([
                'status' => 1, 'message' => 'Blueprint saved.', 'data' => ['id' => (int) $removed->id, 'revived' => true],
            ], 200);
        }

        $id = (int) DB::table('talent_assessment_blueprints')->insertGetId($values + [
            'sub_institute_id' => $sid,
            'created_by'       => $actor,
            'created_at'       => now(),
        ]);

        return response()->json(['status' => 1, 'message' => 'Blueprint saved.', 'data' => ['id' => $id]], 200);
    }

    /**
     * A NEW TEST OF A ROLE'S PLAN (a host with rounds): the test number is the one asked for, else the next free one. A live test with that number is refused in words that name it; a removed one
     * (its key is still held, the key ignores `deleted_at`) is brought back with the values just sent and no paper, as a template always was.
     *
     * @param  array<string, mixed>  $values
     */
    private function createTest(Request $request, array $values, int $sid, ?int $actor)
    {
        $roleId = $request->integer('jobrole_id');
        $live = DB::table('talent_assessment_blueprints')->where('sub_institute_id', $sid)->where('jobrole_id', $roleId)->whereNull('deleted_at');

        $roundNo = $request->filled('round_no') ? $request->integer('round_no') : ((int) (clone $live)->max('round_no') + 1);

        if ($roundNo > RoundSchema::MAX_ROUNDS) {
            return response()->json(['status' => 0, 'message' => 'A plan can have at most ' . RoundSchema::MAX_ROUNDS . ' tests.', 'reason' => 'too_many_tests'], 422);
        }

        $clash = (clone $live)->where('round_no', $roundNo)->first(['id', 'title']);

        if ($clash) {
            return response()->json([
                'status' => 0,
                'message' => 'This job role already has Test ' . $roundNo . ($clash->title ? ' ("' . $clash->title . '")' : '') . '. Edit that one, or choose another number.',
                'reason' => 'duplicate_round',
                'data' => ['id' => (int) $clash->id],
            ], 422);
        }

        $values['round_no'] = $roundNo;
        $values['kind'] = $values['kind'] ?? 'competency';

        $removed = DB::table('talent_assessment_blueprints')->where('sub_institute_id', $sid)->where('jobrole_id', $roleId)->where('round_no', $roundNo)->whereNotNull('deleted_at')->orderByDesc('id')->first(['id']);

        if ($removed) {
            DB::table('talent_assessment_blueprints')->where('id', $removed->id)->update($values + ['paper_test_id' => null, 'paper_strategy' => null, 'deleted_at' => null]);

            return response()->json(['status' => 1, 'message' => 'Blueprint saved.', 'data' => ['id' => (int) $removed->id, 'round_no' => $roundNo, 'revived' => true]], 200);
        }

        $id = (int) DB::table('talent_assessment_blueprints')->insertGetId($values + [
            'sub_institute_id' => $sid,
            'created_by'       => $actor,
            'created_at'       => now(),
        ]);

        return response()->json(['status' => 1, 'message' => 'Blueprint saved.', 'data' => ['id' => $id, 'round_no' => $roundNo]], 200);
    }

    /**
     * What may not change on a test candidates have been sent: its kind (the paper they sat was written under it) and, for a hand-written test with a published paper, its total marks (the paper
     * adds up to them). The pass mark, the weight, the switch and the days CAN change: they only shape the NEXT sitting, because each sitting froze its own.
     *
     * @param  array<string, mixed>  $values
     */
    private function refuseChangeOfSatTest(object $existing, array $values, int $sid)
    {
        if (isset($values['kind']) && $values['kind'] !== $existing->kind && $existing->kind !== null
            && DB::table('talent_candidate_assessments')->where('sub_institute_id', $sid)->where('blueprint_id', $existing->id)->exists()) {
            return response()->json(['status' => 0, 'message' => 'Candidates have already been sent this test, so its type cannot change. Add a new test instead.', 'reason' => 'kind_locked'], 422);
        }

        if ($existing->kind === 'simple' && (int) $values['total_marks'] !== (int) $existing->total_marks && (int) $existing->paper_test_id > 0
            && DB::table('competency_assessment_test')->where('id', $existing->paper_test_id)->where('sub_institute_id', $sid)->where('status', 'published')->exists()) {
            return response()->json(['status' => 0, 'message' => 'This test\'s paper is published and adds up to ' . (int) $existing->total_marks . ' marks. Edit the paper first, or keep the total at ' . (int) $existing->total_marks . '.', 'reason' => 'paper_total'], 422);
        }

        return null;
    }

    /**
     * THE LINE OF AN EDIT TO A TEST, in the honest verb. The floor would log any POST to this route as "created" (the route also creates); an edit writes its own typed line here, which keeps the floor
     * silent for this request. Written only when something HR can see actually changed. Never fails the save.
     *
     * @param  array<string, mixed>  $values
     */
    private function auditTestChange(object $before, array $values, int $sid, ?int $actor): void
    {
        try {
            $tracked = ['title', 'question_count', 'total_marks', 'time_limit_minutes', 'is_active', 'kind', 'pass_percent', 'weight', 'auto_advance', 'valid_days'];
            $was = [];
            $now = [];

            foreach ($tracked as $column) {
                if (array_key_exists($column, $values) && (string) ($before->{$column} ?? '') !== (string) ($values[$column] ?? '')) {
                    $was[$column] = $before->{$column} ?? null;
                    $now[$column] = $values[$column];
                }
            }

            if ($now === []) {
                return;
            }

            Audit::event('talent.test_changed')->tenant($sid)->actor($actor)
                ->subject('assessment_blueprint', (int) $before->id, trim((string) ($before->title ?? '')) !== '' ? (string) $before->title : null)
                ->change($was, $now)->write();
        } catch (\Throwable) {
            // a log line never fails a save
        }
    }

    /** DELETE /api/talent/assessment/blueprints/{id} — soft delete; a test candidates were sent is PAUSED instead (a host with rounds). */
    public function destroyBlueprint(Request $request, int $id)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];

        $row = DB::table('talent_assessment_blueprints')->where('id', $id)->where('sub_institute_id', $sid)->whereNull('deleted_at')->first();

        if (! $row) {
            return response()->json(['status' => 0, 'message' => 'Blueprint not found.'], 404);
        }

        /*
         * A TEST THAT CANDIDATES HAVE BEEN SENT IS NEVER REMOVED: its sittings, their answers and their results are the record of who was asked what. It is PAUSED instead (nobody new is sent it)
         * and the answer says so in plain words. A test nobody was sent is removed as it always was. (A host without the round columns removes it either way, as before.)
         */
        if (RoundSchema::blueprints() && DB::table('talent_candidate_assessments')->where('sub_institute_id', $sid)->where('blueprint_id', $row->id)->whereNull('deleted_at')->exists()) {
            DB::table('talent_assessment_blueprints')->where('id', $row->id)->update(['is_active' => 0, 'updated_by' => $context['user_id'], 'updated_at' => now()]);

            try {
                Audit::event('talent.test_paused')->tenant($sid)->actor($context['user_id'])
                    ->subject('assessment_blueprint', (int) $row->id, trim((string) ($row->title ?? '')) !== '' ? (string) $row->title : null)
                    ->change(['is_active' => (int) $row->is_active], ['is_active' => 0])->write();
            } catch (\Throwable) {
                // a log line never fails the pause
            }

            return response()->json([
                'status' => 1,
                'message' => 'Candidates have already been sent this test, so it cannot be removed. It is paused instead: nobody new will be sent it.',
                'data' => ['id' => (int) $row->id, 'paused' => true, 'removed' => false],
            ], 200);
        }

        DB::table('talent_assessment_blueprints')->where('id', $row->id)
            ->update(['deleted_at' => now(), 'updated_by' => $context['user_id'], 'updated_at' => now()]);

        return response()->json(['status' => 1, 'message' => 'Blueprint removed.'], 200);
    }

    /**
     * GET /api/talent/assessment/jobroles?q=
     *
     * THE ORGANISATION'S OWN JOB ROLES - the ones a template can really be saved for.
     *
     * This used to read `s_jobrole`, the GLOBAL catalogue (3,347 roles, no organisation column, the first 200 only), while storeBlueprint() checks the id against the organisation's
     * library `s_user_jobrole` and the posting match joins on it. So a role the picker offered was refused ("That job role is not in your organisation's library") or, when an id
     * happened to exist in both tables, landed on somebody else's role; and the screen swallowed a failed load as an empty list. Every row returned here is one storeBlueprint()
     * accepts, scoped to the caller's own organisation by the token. No cap: the library is searched with `q` (role name and department), not truncated.
     *
     * Per role, so HR can see what an exam for it would stand on BEFORE saving the template:
     *   competency_count   usable competencies mapped to it in Role Requirements - the same query, and the same number, as Competency's own "New assessment" picker (TenantJobRoles)
     *   catalogue_linked   it names a role in the skills catalogue (the source of the catalogue strategy)
     *   strategy           how an exam for it would be written today: 'competency' (competencies with KASBA items), 'catalogue', or 'none' (neither: no exam can be written)
     *   open_postings      postings an invitation could match to a template for this role (not deleted, carrying the role; the match never reads a posting's status)
     *   has_template       an active template already exists for it (one per role)
     */
    public function jobroles(Request $request)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];

        $roles = TenantJobRoles::withCompetencyCounts($sid, (string) $request->input('q', ''));

        // three tenant-wide grouped reads, not one query per role
        $coverage = TenantJobRoles::kasbaCoverage($sid);
        $linked = $this->catalogueLinked($sid);
        $postings = $this->postingCounts($sid);
        $templated = DB::table('talent_assessment_blueprints')
            ->where('sub_institute_id', $sid)->where('is_active', 1)->whereNull('deleted_at')
            ->pluck('jobrole_id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();

        // a host with rounds says how many tests each role has set up (active or paused), so the picker can say "2 tests set up" and still let the role be chosen
        $testCounts = RoundSchema::blueprints()
            ? DB::table('talent_assessment_blueprints')->where('sub_institute_id', $sid)->whereNull('deleted_at')->groupBy('jobrole_id')->selectRaw('jobrole_id, COUNT(*) as n')->pluck('n', 'jobrole_id')->map(fn ($n) => (int) $n)->all()
            : null;

        return response()->json([
            'status' => 1,
            'data' => $roles->map(fn ($r) => [
                'id'               => (int) $r->id,
                'jobrole'          => $r->name,
                'department'       => $r->department,
                'competency_count' => (int) $r->competency_count,
                'catalogue_linked' => isset($linked[(int) $r->id]),
                'strategy'         => $this->strategyToday((int) $r->id, $coverage, $linked),
                'open_postings'    => $postings[(int) $r->id] ?? 0,
                'has_template'     => isset($templated[(int) $r->id]),
            ] + ($testCounts === null ? [] : ['tests' => $testCounts[(int) $r->id] ?? 0]))->values(),
            'total' => $roles->count(),
        ], 200);
    }

    /**
     * How a paper for this role would be written if somebody were invited now: the competency strategy once at least one usable competency has KASBA items, otherwise the catalogue
     * strategy when the role names a skills-catalogue role, otherwise 'none'. The invitation (RecruitmentAssessmentGenerator) applies the same rule on the day.
     *
     * @param  array<int, array{competencies:int, items:int}>  $coverage
     * @param  array<int, true>  $linked
     */
    private function strategyToday(int $roleId, array $coverage, array $linked): string
    {
        if (($coverage[$roleId]['items'] ?? 0) > 0) {
            return RecruitmentAssessmentGenerator::STRATEGY_COMPETENCY;
        }

        return isset($linked[$roleId]) ? RecruitmentAssessmentGenerator::STRATEGY_CATALOGUE : 'none';
    }

    /**
     * Ids of this organisation's roles that name a role in the skills catalogue (`catalogue_jobrole_id`), the source the catalogue strategy needs.
     *
     * @param  list<int>|null  $roleIds  null = the whole library
     * @return array<int, true>
     */
    private function catalogueLinked(int $sid, ?array $roleIds = null): array
    {
        if ($roleIds !== null && $roleIds === []) {
            return [];
        }

        return DB::table('s_user_jobrole')
            ->where('sub_institute_id', $sid)->whereNull('deleted_at')->whereNotNull('catalogue_jobrole_id')
            ->when($roleIds !== null, fn ($q) => $q->whereIn('id', $roleIds))
            ->pluck('id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    /**
     * Postings an invitation could match to a template, per role: not deleted, carrying the role. The match (blueprintFor, applications) joins on `jobrole_id` and never reads status, so
     * neither does this; a posting with no role never matches and is not counted.
     *
     * @param  list<int>|null  $roleIds  null = every role
     * @return array<int, int>
     */
    private function postingCounts(int $sid, ?array $roleIds = null): array
    {
        if ($roleIds !== null && $roleIds === []) {
            return [];
        }

        return DB::table('talent_job_postings')
            ->where('sub_institute_id', $sid)->whereNull('deleted_at')->whereNotNull('jobrole_id')
            ->when($roleIds !== null, fn ($q) => $q->whereIn('jobrole_id', $roleIds))
            ->groupBy('jobrole_id')
            ->selectRaw('jobrole_id, COUNT(*) as n')
            ->pluck('n', 'jobrole_id')
            ->map(fn ($n) => (int) $n)->all();
    }

    /**
     * POST /api/talent/applications/{id}/assessment/invite   body: [blueprint_id] [retake]
     *
     * Sends a candidate a test: the one HR names (`blueprint_id`), else the NEXT test of the role's plan. A candidate who was sent the test and has not finished it is sent a NEW LINK on the same
     * sitting (progress is kept); one who finished it is sent it again only with `retake` (the first attempt is kept). Everything happens in CandidateInvitations, the same code the rule that
     * sends the next test after a clear pass uses.
     *
     * THE PAPER IS MADE BEFORE THE INVITE IS RECORDED. If the model fails, the candidate has no half-made invitation and HR sees why - the alternative is a link that opens onto an empty test.
     */
    public function invite(Request $request, int $applicationId)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $result = app(CandidateInvitations::class)->invite(
            $applicationId,
            (int) $context['sub_institute_id'],
            $context['user_id'],
            $request->filled('blueprint_id') ? $request->integer('blueprint_id') : null,
            $request->boolean('retake'),
        );

        if (! $result['ok']) {
            return response()->json(['status' => 0, 'message' => $result['message'], 'reason' => $result['code']], $result['status']);
        }

        return response()->json(['status' => 1, 'message' => $result['message'], 'data' => $result['data']], 200);
    }

    /**
     * GET /api/talent/assessment/candidates   query: status, job_id, outcome, search, page, per_page (at most 50), [round_no, queue=needs_decision, decision=none|advance|hold|decline, history=1]
     *
     * Every assessment this organisation has sent, with who sent it and how it ended: ONE ROW PER SITTING (the current attempt of each test; `history=1` adds the attempts a retake replaced). The
     * counts are computed over the FILTERED set, so narrowing by status narrows the tiles too - a tile that disagrees with the table underneath it is worse than no tile at all.
     *
     * On a host with rounds each row also says which test and attempt it is ("Test 2 of 3, attempt 2"), the pass mark it was held to (the one frozen on it), whether the candidate "needs a decision"
     * (derived: NeedsDecision), the shortlist decision, and what HR can do with the row (resend, retake, send the next test).
     */
    public function candidates(Request $request)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $perPage = min(max((int) $request->input('per_page', 25), 5), 50);
        $page = max((int) $request->input('page', 1), 1);
        $rounds = RoundSchema::sittings();
        $queue = RoundSchema::available() && ShortlistVerdict::available();
        $decided = ShortlistVerdict::available();

        $base = DB::table('talent_candidate_assessments as a')
            ->join('talent_job_applications as ap', function ($join) use ($sid) {
                $join->on('ap.id', '=', 'a.application_id')->where('ap.sub_institute_id', '=', $sid);
            })
            ->leftJoin('talent_job_postings as jp', function ($join) use ($sid) {
                $join->on('jp.id', '=', 'ap.job_id')->where('jp.sub_institute_id', '=', $sid);
            })
            ->leftJoin('talent_assessment_blueprints as b', function ($join) use ($sid) {
                $join->on('b.id', '=', 'a.blueprint_id')
                    ->where('b.sub_institute_id', '=', $sid)
                    ->whereNull('b.deleted_at');
            })
            ->leftJoin('competency_assessment_test as t', function ($join) use ($sid) {
                $join->on('t.id', '=', 'a.test_id')
                    ->where('t.sub_institute_id', '=', $sid)
                    ->whereNull('t.deleted_at');
            })
            ->leftJoin('tbluser as u', function ($join) use ($sid) {
                $join->on('u.id', '=', 'a.created_by')
                    ->where('u.sub_institute_id', '=', $sid)
                    ->whereNull('u.deleted_at');
            })
            ->where('a.sub_institute_id', $sid)
            ->whereNull('a.deleted_at')
            ->whereNull('ap.deleted_at');

        // the attempts a retake replaced are the record, not the list (history=1 shows them)
        if ($rounds && ! $request->boolean('history')) {
            $base->whereNull('a.superseded_at');
        }

        if ($request->filled('status')) {
            $base->where('a.status', $request->input('status'));
        }

        if ($request->filled('job_id')) {
            $base->where('ap.job_id', $request->integer('job_id'));
        }

        // THE TEST (Test 1, Test 2 ...): a sitting made before tests were numbered is Test 1
        if ($rounds && $request->filled('round_no')) {
            $number = max(1, $request->integer('round_no'));
            $base->where(fn ($q) => $q->where('a.round_no', $number)->when($number === 1, fn ($legacy) => $legacy->orWhereNull('a.round_no')));
        }

        if ($queue && $request->input('queue') === 'needs_decision') {
            $base->whereRaw(NeedsDecision::sql('ap', 'jp', $sid));
        }

        if ($decided && $request->filled('decision')) {
            $decision = (string) $request->input('decision');

            if ($decision === 'none') {
                $base->whereNull('ap.shortlist_verdict');
            } elseif (in_array($decision, ShortlistVerdict::DECISIONS, true)) {
                $base->where('ap.shortlist_verdict', $decision);
            }
        }

        /*
         * Tri-state, matching the column: pass, fail, and pending for a paper
         * still being marked. Folding pending into fail would report a candidate
         * as rejected while the model is still reading their answers.
         */
        if ($request->filled('outcome')) {
            $outcome = (string) $request->input('outcome');
            if ($outcome === 'pass') {
                $base->where('a.qualified', 1);
            } elseif ($outcome === 'fail') {
                $base->where('a.qualified', 0);
            } elseif ($outcome === 'pending') {
                $base->whereNull('a.qualified');
            }
        }

        if ($request->filled('search')) {
            $term = '%' . addcslashes(trim((string) $request->input('search')), '%_\\') . '%';
            $base->where(function ($q) use ($term) {
                $q->where('ap.first_name', 'like', $term)
                  ->orWhere('ap.last_name', 'like', $term)
                  ->orWhere('ap.email', 'like', $term)
                  ->orWhere('jp.title', 'like', $term);
            });
        }

        $total = (clone $base)->count();

        $tally = (clone $base)->selectRaw(
            "SUM(a.status = 'invited') invited,"
            . " SUM(a.status = 'started') started,"
            . " SUM(a.status = 'submitted') submitted,"
            . " SUM(a.status = 'graded') graded,"
            . ' SUM(a.qualified = 1) passed,'
            . ' SUM(a.qualified = 0) failed,'
            . ' AVG(a.percent) avg_percent'
            // how many CANDIDATES (not sittings) are waiting for a person
            . ($queue ? ', COUNT(DISTINCT CASE WHEN ' . NeedsDecision::sql('ap', 'jp', $sid) . ' THEN a.application_id END) needs_decision' : '')
        )->first();

        // The columns 2027_02_03_110000 adds: asked for only on a host that has them, so the list never fails before the migration has run.
        $hasFit = RecordSchema::hasColumn('talent_candidate_assessments', 'fit_percent');
        $hasStrategy = RecordSchema::hasColumn('talent_candidate_assessments', 'strategy');

        $columns = array_merge([
            'a.id', 'a.application_id', 'a.status', 'a.score', 'a.max_score', 'a.percent',
            'a.qualified', 'a.invited_at', 'a.submitted_at', 'a.graded_at',
            'a.token_expires_at', 'a.token_used_at',
            'ap.first_name', 'ap.last_name', 'ap.email', 'ap.status as application_status',
            'jp.id as job_id', 'jp.title as job_title',
            'b.title as blueprint_title', 'b.test_types', 'b.qualification_marks', 'b.total_marks',
            't.title as paper_title',
            'u.first_name as invited_by_first', 'u.last_name as invited_by_last',
        ], $hasFit ? ['a.fit_percent'] : [], $hasStrategy ? ['a.strategy'] : [], $rounds
            ? ['a.round_no', 'a.attempt_no', 'a.superseded_at', 'a.pass_percent as frozen_pass_percent', 'a.weight as frozen_weight', 'a.blueprint_id', 'b.kind', 'jp.jobrole_id']
            : [], $decided ? ['ap.shortlist_verdict'] : [], $queue ? [DB::raw('(CASE WHEN ' . NeedsDecision::sql('ap', 'jp', $sid) . ' THEN 1 ELSE 0 END) as needs_decision')] : [],
            // the server's clock (the deadline, the limit frozen on the sitting) and the two integrity hints: each only on a host that has the columns (wave 4, slice S7b)
            $rounds ? ['a.deadline_at', 'a.time_limit_minutes'] : [], RoundSchema::integrity() ? ['a.focus_losses', 'a.pastes'] : []);

        $rows = (clone $base)
            ->orderByDesc('a.invited_at')->orderByDesc('a.id')
            ->forPage($page, $perPage)
            ->get($columns);

        $actions = $rounds ? $this->rowActions($rows, $sid) : [];
        $planSizes = $rounds ? $this->planSizes($rows->pluck('jobrole_id')->all(), $sid) : [];

        return response()->json([
            'status' => 1,
            'data' => $rows->map(fn ($r) => [
                'id'             => (int) $r->id,
                'application_id' => (int) $r->application_id,
                'candidate'      => trim(($r->first_name ?: '') . ' ' . ($r->last_name ?: '')) ?: 'Unnamed',
                'email'          => $r->email,
                'job_id'         => $r->job_id ? (int) $r->job_id : null,
                'job_title'      => $r->job_title,
                'blueprint'      => $r->blueprint_title,
                'paper'          => $r->paper_title,
                'test_types'     => array_values(array_filter(explode(',', (string) $r->test_types))),
                'status'         => $r->status,
                'score'          => $r->score === null ? null : (float) $r->score,
                'max_score'      => $r->max_score === null ? null : (float) $r->max_score,
                'percent'        => $r->percent === null ? null : (float) $r->percent,
                'pass_mark'      => $r->qualification_marks === null ? null : (int) $r->qualification_marks,
                'qualified'      => $r->qualified === null ? null : (bool) $r->qualified,
                // How closely the candidate's competency levels match what the role requires (0-100), or null: not decided yet, or a paper written from the skills catalogue.
                'fit_percent'    => $hasFit && ($r->fit_percent ?? null) !== null ? (float) $r->fit_percent : null,
                // How the paper was written: 'competency' | 'catalogue', null when not recorded (a sitting from before the column existed).
                'strategy'       => $hasStrategy ? ($r->strategy ?? null) : null,
                // Who pressed the button. An audit answer, not decoration.
                'invited_by'     => trim(($r->invited_by_first ?: '') . ' ' . ($r->invited_by_last ?: '')) ?: null,
                'invited_at'     => $r->invited_at,
                'submitted_at'   => $r->submitted_at,
                'graded_at'      => $r->graded_at,
                'expires_at'     => $r->token_expires_at,
                'link_used'      => $r->token_used_at !== null,
                'application_status' => $r->application_status,
            ] + ($rounds ? [
                // WHICH TEST AND WHICH ATTEMPT, and the pass mark this sitting was held to (frozen on it; the old marks rule for a sitting made before tests were numbered)
                'round_no'       => max(1, (int) ($r->round_no ?? 1)),
                'attempt_no'     => max(1, (int) ($r->attempt_no ?? 1)),
                'rounds_total'   => max(1, (int) ($planSizes[(int) ($r->jobrole_id ?? 0)] ?? 1), (int) ($r->round_no ?? 1)),
                'kind'           => $r->kind,
                'blueprint_id'   => $r->blueprint_id ? (int) $r->blueprint_id : null,
                'pass_percent'   => $this->barOf($r),
                'weight'         => $r->frozen_weight === null ? null : (float) $r->frozen_weight,
                'replaced'       => $r->superseded_at !== null,
                'actions'        => $actions[(int) $r->id] ?? ['resend' => false, 'retake' => false, 'next' => null],
            ] : []) + ($decided ? [
                'decision' => ['value' => in_array($r->shortlist_verdict, ShortlistVerdict::DECISIONS, true) ? $r->shortlist_verdict : null, 'label' => ShortlistVerdict::label($r->shortlist_verdict)],
            ] : []) + ($queue ? ['needs_decision' => (bool) $r->needs_decision] : []) + [
                // THE SERVER'S CLOCK AND THE INTEGRITY HINTS (wave 4, slice S7b): always present, with their empty values on a host that has not the columns. `can_extend` = HR may give this test more time
                // (it is running and timed). The two hints are for a person to read; nothing is decided from them.
                'integrity'   => AssessmentIntegrity::figures($r),
                'deadline_at' => AssessmentClock::iso(AssessmentClock::at($r->deadline_at ?? null)),
                'can_extend'  => $this->canExtend($r),
            ]),
            'summary' => [
                'total'       => $total,
                'invited'     => (int) ($tally->invited ?? 0),
                'started'     => (int) ($tally->started ?? 0),
                'submitted'   => (int) ($tally->submitted ?? 0),
                'graded'      => (int) ($tally->graded ?? 0),
                'passed'      => (int) ($tally->passed ?? 0),
                'failed'      => (int) ($tally->failed ?? 0),
                'avg_percent' => $tally->avg_percent === null ? null : round((float) $tally->avg_percent, 1),
            ] + ($queue ? ['needs_decision' => (int) ($tally->needs_decision ?? 0)] : []),
            'pagination' => [
                'page'      => $page,
                'per_page'  => $perPage,
                'total'     => $total,
                'last_page' => (int) max(ceil($total / $perPage), 1),
            ],
            'statuses' => [
                CandidateAssessmentService::STATUS_INVITED,
                CandidateAssessmentService::STATUS_STARTED,
                CandidateAssessmentService::STATUS_SUBMITTED,
                CandidateAssessmentService::STATUS_GRADED,
            ],
            'jobs' => DB::table('talent_job_postings')
                ->where('sub_institute_id', $sid)->whereNull('deleted_at')
                ->orderBy('title')
                ->get(['id', 'title'])
                ->map(fn ($j) => ['id' => (int) $j->id, 'title' => $j->title]),
        ] + ($rounds ? [
            'rounds_ready' => RoundSchema::available(),
            'queue_ready' => $queue,
            'decisions' => array_map(fn (string $value) => ['value' => $value, 'label' => ShortlistVerdict::label($value)], ShortlistVerdict::DECISIONS),
        ] : []), 200);
    }

    /**
     * Can HR give this sitting more time? It is running (started, not handed in, not replaced by a retake) and TIMED: it carries a deadline, or the limit frozen on it. The same question
     * TalentAssessmentPlanController::extend answers, so the menu item is offered exactly where the route would accept it (a refusal there still wins).
     */
    private function canExtend(object $row): bool
    {
        if (! RoundSchema::sittings() || ($row->status ?? null) !== CandidateAssessmentService::STATUS_STARTED || ! empty($row->superseded_at ?? null)) {
            return false;
        }

        return AssessmentClock::at($row->deadline_at ?? null) !== null || AssessmentClock::limitMinutes($row) !== null;
    }

    /** The pass mark a sitting was held to, in percent: the one frozen on it, else (a sitting made before tests were numbered) its template's marks over its own maximum. */
    private function barOf(object $row): ?float
    {
        if (is_numeric($row->frozen_pass_percent ?? null)) {
            return round((float) $row->frozen_pass_percent, 2);
        }

        $max = is_numeric($row->max_score ?? null) && (float) $row->max_score > 0 ? (float) $row->max_score : (float) ($row->total_marks ?? 0);

        return ($max > 0 && is_numeric($row->qualification_marks ?? null)) ? round((float) $row->qualification_marks / $max * 100, 2) : null;
    }

    /**
     * How many active tests each role's plan has.
     *
     * @param  list<mixed>  $roleIds
     * @return array<int, int>
     */
    private function planSizes(array $roleIds, int $sid): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $roleIds))));

        return $ids === [] ? [] : DB::table('talent_assessment_blueprints')->where('sub_institute_id', $sid)->whereIn('jobrole_id', $ids)->where('is_active', 1)->whereNull('deleted_at')
            ->groupBy('jobrole_id')->selectRaw('jobrole_id, COUNT(*) as n')->pluck('n', 'jobrole_id')->map(fn ($n) => (int) $n)->all();
    }

    /**
     * WHAT HR CAN DO WITH EACH ROW, decided here so the screen does not guess: `resend` (invited or started: a new link on the same sitting), `retake` (finished: sit it again, the first attempt is
     * kept) and `next` (a PASSED test whose next test of the plan has not been sent: its id, number and name, or null). A row that a retake replaced offers nothing.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     * @return array<int, array{resend: bool, retake: bool, next: array{blueprint_id: int, round_no: int, title: ?string}|null}>
     */
    private function rowActions($rows, int $sid): array
    {
        $applicationIds = $rows->pluck('application_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $roleIds = $rows->pluck('jobrole_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

        if ($applicationIds === []) {
            return [];
        }

        // which tests each application has a current sitting for
        $sat = [];
        foreach (DB::table('talent_candidate_assessments')->where('sub_institute_id', $sid)->whereIn('application_id', $applicationIds)->whereNull('deleted_at')->whereNull('superseded_at')->get(['application_id', 'round_no']) as $sitting) {
            $sat[(int) $sitting->application_id][max(1, (int) $sitting->round_no)] = true;
        }

        $plans = [];
        if ($roleIds !== []) {
            foreach (DB::table('talent_assessment_blueprints')->where('sub_institute_id', $sid)->whereIn('jobrole_id', $roleIds)->where('is_active', 1)->whereNull('deleted_at')->orderBy('round_no')->orderBy('id')->get(['id', 'jobrole_id', 'round_no', 'title']) as $test) {
                $plans[(int) $test->jobrole_id][] = $test;
            }
        }

        $out = [];
        foreach ($rows as $row) {
            $open = in_array($row->status, ['invited', 'started'], true);
            $replaced = $row->superseded_at !== null;
            $next = null;

            if (! $replaced && $row->status === 'graded' && $row->qualified !== null && (int) $row->qualified === 1) {
                foreach ($plans[(int) ($row->jobrole_id ?? 0)] ?? [] as $test) {
                    if ((int) $test->round_no > max(1, (int) $row->round_no) && ! isset($sat[(int) $row->application_id][(int) $test->round_no])) {
                        $next = ['blueprint_id' => (int) $test->id, 'round_no' => (int) $test->round_no, 'title' => $test->title];
                        break;
                    }
                }
            }

            $out[(int) $row->id] = ['resend' => $open && ! $replaced, 'retake' => ! $open && ! $replaced, 'next' => $next];
        }

        return $out;
    }

    /**
     * GET /api/talent/assessment/applications
     *
     * Who an assessment can be sent to, for the picker.
     *
     * Reports whether each candidate already HAS an assessment and whether a
     * blueprint covers their role, so the screen can say why one cannot be
     * invited BEFORE the button is pressed - rather than surfacing a 422
     * afterwards, which is all the candidate panel does today.
     */
    public function applications(Request $request)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];

        // SEVERAL TESTS PER ROLE: a join on the role's tests (and on the sittings) would repeat an application once for every pair, so a host with rounds reads them in separate queries and groups in PHP
        if (RoundSchema::available()) {
            return $this->applicationsWithTests($request, $sid);
        }

        $query = DB::table('talent_job_applications as ap')
            ->leftJoin('talent_job_postings as jp', function ($join) use ($sid) {
                $join->on('jp.id', '=', 'ap.job_id')
                    ->where('jp.sub_institute_id', '=', $sid)
                    ->whereNull('jp.deleted_at');
            })
            ->leftJoin('talent_candidate_assessments as a', function ($join) use ($sid) {
                $join->on('a.application_id', '=', 'ap.id')
                     ->where('a.sub_institute_id', '=', $sid)
                     ->whereNull('a.deleted_at');
            })
            ->leftJoin('talent_assessment_blueprints as b', function ($join) use ($sid) {
                $join->on('b.jobrole_id', '=', 'jp.jobrole_id')
                     ->where('b.sub_institute_id', '=', $sid)
                     ->where('b.is_active', '=', 1)
                     ->whereNull('b.deleted_at');
            })
            ->where('ap.sub_institute_id', $sid)
            ->whereNull('ap.deleted_at');

        if ($request->filled('search')) {
            $term = '%' . addcslashes(trim((string) $request->input('search')), '%_\\') . '%';
            $query->where(function ($q) use ($term) {
                $q->where('ap.first_name', 'like', $term)
                  ->orWhere('ap.last_name', 'like', $term)
                  ->orWhere('ap.email', 'like', $term);
            });
        }

        if ($request->boolean('without_assessment')) {
            $query->whereNull('a.id');
        }

        $rows = $query->orderByDesc('ap.id')->limit(200)->get([
            'ap.id', 'ap.first_name', 'ap.last_name', 'ap.email', 'ap.status', 'ap.applied_date',
            'jp.id as job_id', 'jp.title as job_title', 'jp.jobrole_id',
            'a.id as assessment_id', 'a.status as assessment_status',
            'b.id as blueprint_id', 'b.title as blueprint_title',
        ]);

        return response()->json([
            'status' => 1,
            'data' => $rows->map(fn ($r) => [
                'id'                => (int) $r->id,
                'name'              => trim(($r->first_name ?: '') . ' ' . ($r->last_name ?: '')) ?: 'Unnamed',
                'email'             => $r->email,
                'status'            => $r->status,
                'applied_date'      => $r->applied_date,
                'job_id'            => $r->job_id ? (int) $r->job_id : null,
                'job_title'         => $r->job_title,
                'has_assessment'    => $r->assessment_id !== null,
                'assessment_status' => $r->assessment_status,
                'blueprint_id'      => $r->blueprint_id ? (int) $r->blueprint_id : null,
                'blueprint_title'   => $r->blueprint_title,
                'jobrole_id'        => $r->jobrole_id ? (int) $r->jobrole_id : null,
                /*
                 * WHAT STOPS AN INVITE, NAMED BEFORE IT IS TRIED - and in the
                 * order it actually fails.
                 *
                 * no_jobrole is separated from no_blueprint because they need
                 * different fixes and were indistinguishable while every posting
                 * in the installation had a NULL jobrole_id: HR would have been
                 * told to create a template they had already created. Neither is
                 * fatal - the screen can still send using an explicitly chosen
                 * template, which is what makes existing postings usable without
                 * a backfill.
                 */
                'blocked_reason'    => !$r->email ? 'no_email'
                    : (!$r->job_id ? 'no_posting'
                    : (!$r->jobrole_id ? 'no_jobrole'
                    : (!$r->blueprint_id ? 'no_blueprint' : null))),
            ]),
        ], 200);
    }

    /**
     * The people an assessment can be sent to, on a host with rounds: one row per application, with the plan's tests and where each stands. Same keys as the old list, plus the plan.
     */
    private function applicationsWithTests(Request $request, int $sid)
    {
        $query = DB::table('talent_job_applications as ap')
            ->leftJoin('talent_job_postings as jp', function ($join) use ($sid) {
                $join->on('jp.id', '=', 'ap.job_id')
                    ->where('jp.sub_institute_id', '=', $sid)
                    ->whereNull('jp.deleted_at');
            })
            ->where('ap.sub_institute_id', $sid)
            ->whereNull('ap.deleted_at');

        if ($request->filled('search')) {
            $term = '%' . addcslashes(trim((string) $request->input('search')), '%_\\') . '%';
            $query->where(function ($q) use ($term) {
                $q->where('ap.first_name', 'like', $term)
                  ->orWhere('ap.last_name', 'like', $term)
                  ->orWhere('ap.email', 'like', $term);
            });
        }

        if ($request->boolean('without_assessment')) {
            $query->whereNotExists(function ($sub) use ($sid) {
                $sub->select(DB::raw(1))->from('talent_candidate_assessments as x')
                    ->whereColumn('x.application_id', 'ap.id')->where('x.sub_institute_id', $sid)->whereNull('x.deleted_at')->whereNull('x.superseded_at');
            });
        }

        $applications = $query->orderByDesc('ap.id')->limit(200)->get([
            'ap.id', 'ap.first_name', 'ap.last_name', 'ap.email', 'ap.status', 'ap.applied_date',
            'jp.id as job_id', 'jp.title as job_title', 'jp.jobrole_id',
        ]);

        $assessments = app(CandidateAssessmentService::class);
        $sittings = [];
        if ($applications->isNotEmpty()) {
            foreach (DB::table('talent_candidate_assessments')->where('sub_institute_id', $sid)->whereIn('application_id', $applications->pluck('id')->all())->whereNull('deleted_at')->whereNull('superseded_at')->orderBy('id')->get() as $sitting) {
                $held = $sittings[(int) $sitting->application_id][max(1, (int) $sitting->round_no)] ?? null;

                if ($held === null || [(int) $sitting->attempt_no, (int) $sitting->id] > [(int) $held->attempt_no, (int) $held->id]) {
                    $sittings[(int) $sitting->application_id][max(1, (int) $sitting->round_no)] = $sitting;
                }
            }
        }

        $plans = [];
        $roleIds = $applications->pluck('jobrole_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($roleIds !== []) {
            foreach (DB::table('talent_assessment_blueprints')->where('sub_institute_id', $sid)->whereIn('jobrole_id', $roleIds)->where('is_active', 1)->whereNull('deleted_at')->orderBy('round_no')->orderBy('id')->get(['id', 'jobrole_id', 'round_no', 'title', 'kind']) as $test) {
                $plans[(int) $test->jobrole_id][] = $test;
            }
        }

        return response()->json([
            'status' => 1,
            'data' => $applications->map(function ($r) use ($sittings, $plans) {
                $mine = $sittings[(int) $r->id] ?? [];
                $plan = $plans[(int) ($r->jobrole_id ?? 0)] ?? [];
                $tests = [];
                $next = null;

                foreach ($plan as $test) {
                    $sitting = $mine[(int) $test->round_no] ?? null;
                    $tests[] = [
                        'blueprint_id' => (int) $test->id, 'round_no' => (int) $test->round_no, 'title' => $test->title, 'kind' => $test->kind,
                        'status' => $sitting?->status, 'qualified' => $sitting === null || $sitting->qualified === null ? null : (bool) $sitting->qualified,
                    ];

                    // the NEXT test is the first one that has no sitting or whose sitting is not a pass (CandidateInvitations::blueprintFor says the same)
                    if ($next === null && ($sitting === null || $sitting->qualified === null || (int) $sitting->qualified !== 1)) {
                        $next = $test;
                    }
                }
                $next ??= $plan === [] ? null : $plan[array_key_last($plan)];
                $latest = $mine === [] ? null : $mine[max(array_keys($mine))];

                return [
                    'id'                => (int) $r->id,
                    'name'              => trim(($r->first_name ?: '') . ' ' . ($r->last_name ?: '')) ?: 'Unnamed',
                    'email'             => $r->email,
                    'status'            => $r->status,
                    'applied_date'      => $r->applied_date,
                    'job_id'            => $r->job_id ? (int) $r->job_id : null,
                    'job_title'         => $r->job_title,
                    'has_assessment'    => $mine !== [],
                    'assessment_status' => $latest?->status,
                    'blueprint_id'      => $next ? (int) $next->id : null,
                    'blueprint_title'   => $next?->title,
                    'jobrole_id'        => $r->jobrole_id ? (int) $r->jobrole_id : null,
                    'blocked_reason'    => ! $r->email ? 'no_email'
                        : (! $r->job_id ? 'no_posting'
                        : (! $r->jobrole_id ? 'no_jobrole'
                        : ($next === null ? 'no_blueprint' : null))),
                    'rounds_total'      => count($plan),
                    'tests'             => $tests,
                ];
            })->values(),
        ], 200);
    }

    /**
     * GET /api/talent/applications/{id}/assessment   [?round_no=N]
     *
     * The result, for the Screening tab: the last test the candidate sat, or the test `round_no` names. Includes the AI's per-answer reasoning,
     * because a recruiter overriding a mark needs to see what produced it.
     */
    public function result(Request $request, int $applicationId)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];

        /*
         * THE SUMMARY COMES FROM THE CANDIDATE PACK, the same round builder the candidate report and the interviewer's brief read, so the three can never disagree about a result (score, percent,
         * pass or fail, fit, competencies). This method keeps what only HR's Screening tab needs and the pack never carries: the answers themselves.
         */
        $round = app(CandidatePack::class)->currentRound($applicationId, $sid, $request->filled('round_no') ? max(1, $request->integer('round_no')) : null);

        if ($round === null) {
            return response()->json(['status' => 1, 'data' => null], 200);
        }

        /*
         * THE ANSWERS OF THIS SITTING ONLY. They were read by paper and subject type alone, so the day two candidates sit one paper (the same fixed paper for every candidate) this
         * screen would have shown one candidate the other's answers. The read is now keyed on the person the answers were saved under (the attempt's own, which is also what the marking and
         * the competency roll-up read): `_engine_user` of the round.
         */
        $answers = ($round['_attempt_id'] !== null && $round['_engine_user'] !== null)
            ? DB::table('competency_assessment_response as r')
                ->join('competency_assessment_question as q', 'q.id', '=', 'r.question_id')
                ->where('r.sub_institute_id', $sid)
                ->where('r.test_id', $round['_test_id'])
                ->where('r.user_id', $round['_engine_user'])
                ->where('r.subject_type', 'candidate')
                ->orderBy('q.sort_order')
                ->get([
                    'q.id', 'q.format', 'q.question_text', 'q.max_score',
                    'r.answer_text', 'r.selected_option', 'r.score', 'r.scored_by', 'r.ai_feedback',
                ])
            : collect();

        return response()->json([
            'status' => 1,
            'data' => ([
                'id'         => $round['sitting_id'],
                'status'     => $round['state'],
                'title'      => $round['title'],
                'score'      => $round['score'],
                'max_score'  => $round['max_score'],
                'percent'    => $round['percent'],
                'qualification_marks' => $round['qualification_marks'],
                // Tri-state on purpose: true, false, and NULL for "not judged
                // yet". Collapsing null to false would show a candidate as
                // failed while their paper is still being marked.
                'qualified'  => $round['qualified'],
                'fit_percent' => $round['fit_percent'],
                'strategy'   => $round['strategy'],
                /*
                 * PER COMPETENCY, as the roll-up kept it (CandidateCompetencyRollup): the level the candidate reached against the level the role requires. Empty for a paper written from the
                 * skills catalogue (nothing cites a competency) and on a host that has not run the migration. `level` and `score_percent` are NULL for a competency that could not be measured
                 * yet - an answer still waits for a mark - which is "not measured", never zero.
                 */
                'competencies' => array_map(fn (array $c) => [
                    'competency_id'  => $c['competency_id'],
                    'name'           => $c['name'],
                    'required_level' => $c['required_level'],
                    'level'          => $c['level'],
                    'score_percent'  => $c['score_percent'],
                    'measured_items' => $c['measured_items'],
                    'is_mandatory'   => $c['mandatory'],
                ], $round['competencies']),
                'invited_at' => $round['invited_at'],
                'submitted_at' => $round['submitted_at'],
                'graded_at'  => $round['graded_at'],
                'expires_at' => $round['expires_at'],
                'link_used'  => $round['link_used'],
            ] + (RoundSchema::sittings() ? [
                // which test and attempt this is and the pass mark it was held to (a host with rounds only: the shape of the answer is unchanged elsewhere)
                'round_no'     => $round['round_no'],
                'attempt_no'   => $round['attempt_no'],
                'pass_percent' => $round['pass_percent'],
                'kind'         => $round['kind'],
                'name'         => $round['name'],
            ] : []) + [
                'answers'    => $answers->map(fn ($a) => [
                    'question_id' => (int) $a->id,
                    'format'      => $a->format,
                    'question'    => $a->question_text,
                    'answer'      => $a->format === 'mcq' ? $a->selected_option : $a->answer_text,
                    'score'       => $a->score === null ? null : (float) $a->score,
                    'max_score'   => (float) $a->max_score,
                    'scored_by'   => $a->scored_by,
                    'ai_feedback' => $a->ai_feedback,
                ]),
            ]),
        ], 200);
    }
}
