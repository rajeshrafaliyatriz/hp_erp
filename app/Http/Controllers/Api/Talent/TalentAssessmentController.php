<?php

namespace App\Http\Controllers\Api\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use App\Http\Controllers\Api\Talent\Concerns\ResolvesTalentContext;
use App\Http\Controllers\Controller;
use App\Services\Competency\TenantJobRoles;
use App\Services\Talent\CandidateAssessmentService;
use App\Services\Talent\CandidateCompetencyRollup;
use App\Services\Talent\RecruitmentAssessmentGenerator;
use App\Support\CandidateLink;
use App\Support\MailGate;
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
 * the total marks, and the mark a candidate must reach. It is NOT a test - the
 * test is generated per invitation, so two candidates for the same role do not
 * sit an identical paper they could pass between them.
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

        $rows = DB::table('talent_assessment_blueprints as b')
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
            ->whereNull('b.deleted_at')
            ->orderBy('b.id', 'desc')
            ->get([
                'b.id', 'b.department_id', 'b.jobrole_id', 'b.title', 'b.test_types',
                'b.question_count', 'b.total_marks', 'b.qualification_marks',
                'b.time_limit_minutes', 'b.is_active', 'b.updated_at',
                'r.jobrole', 'r.sector', 'd.department as department_name',
            ]);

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
            ]),
            'test_types' => RecruitmentAssessmentGenerator::TEST_TYPES,
        ], 200);
    }

    /** POST /api/talent/assessment/blueprints — create or update one. */
    public function storeBlueprint(Request $request)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $actor = $context['user_id'];

        $validator = Validator::make($request->all(), [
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
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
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

        if ($request->filled('id')) {
            // Tenant-scoped, so an id from another organisation updates nothing
            // and reports not-found rather than silently succeeding (F-67).
            $existing = DB::table('talent_assessment_blueprints')
                ->where('id', $request->integer('id'))->where('sub_institute_id', $sid)
                ->whereNull('deleted_at')->first(['id']);

            if (!$existing) {
                return response()->json(['status' => 0, 'message' => 'Blueprint not found.'], 404);
            }

            DB::table('talent_assessment_blueprints')->where('id', $existing->id)->update($values);
            $id = (int) $existing->id;
        } else {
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
        }

        return response()->json(['status' => 1, 'message' => 'Blueprint saved.', 'data' => ['id' => $id]], 200);
    }

    /** DELETE /api/talent/assessment/blueprints/{id} — soft delete. */
    public function destroyBlueprint(Request $request, int $id)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $deleted = DB::table('talent_assessment_blueprints')
            ->where('id', $id)->where('sub_institute_id', (int) $context['sub_institute_id'])
            ->whereNull('deleted_at')
            ->update(['deleted_at' => now(), 'updated_by' => $context['user_id'], 'updated_at' => now()]);

        return $deleted
            ? response()->json(['status' => 1, 'message' => 'Blueprint removed.'], 200)
            : response()->json(['status' => 0, 'message' => 'Blueprint not found.'], 404);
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
            ])->values(),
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
     * POST /api/talent/applications/{id}/assessment/invite
     *
     * Generates a paper for this candidate, mints their link and emails it.
     *
     * GENERATION HAPPENS BEFORE THE INVITE IS RECORDED. If the model fails, the
     * candidate has no half-made invitation and HR sees why - the alternative is
     * a link that opens onto an empty test.
     */
    public function invite(Request $request, int $applicationId)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $actor = $context['user_id'];

        $application = DB::table('talent_job_applications')
            ->where('id', $applicationId)->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->first(['id', 'first_name', 'email', 'candidate_id', 'job_id', 'status']);

        if (!$application) {
            return response()->json(['status' => 0, 'message' => 'Application not found.'], 404);
        }

        if (!$application->email) {
            return response()->json([
                'status' => 0,
                'message' => 'This application has no email address, so an assessment link cannot be sent.',
            ], 422);
        }

        $blueprint = $this->blueprintFor($application, $sid, $request->input('blueprint_id'));

        if (!$blueprint) {
            return response()->json([
                'status' => 0,
                'message' => 'No assessment blueprint matches this role. Create one first, then invite.',
                'reason' => 'no_blueprint',
            ], 422);
        }

        try {
            // The strategy (the role's own competencies, or the skills catalogue) is decided HERE, from what the role's map holds today, and is kept on the sitting.
            $generated = $this->generator->generateForBlueprint($blueprint, $sid, $actor);
            $testId = $generated['test_id'];
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 0,
                'message' => 'The assessment could not be generated: ' . $e->getMessage(),
                'reason' => 'generation_failed',
            ], 502);
        }

        $minted = $this->assessments->mint(
            $applicationId,
            $testId,
            (int) $blueprint->id,
            $sid,
            $actor,
            $application->candidate_id ? (int) $application->candidate_id : $applicationId,
            $generated['strategy']
        );

        // Built from the FRONT END origin, not this API's - /assessment/{token}
        // is a Next.js page and Laravel has no route for it (F-89).
        $url = CandidateLink::to('assessment', $minted['token']);

        $mail = ['sent' => false, 'error' => MailGate::reasonForTenant($sid)];

        /*
         * A link that points at this API cannot open, so sending it would tell
         * HR the candidate has been contacted when they have been handed a 404.
         * The assessment itself is still created and the link still returned -
         * HR can copy it - but the email is held back and the reason is said.
         */
        if ($linkProblem = CandidateLink::unreachableForCandidates()) {
            $mail = [
                'sent' => false,
                // The specific reason, not a guess at it: FRONTEND_URL being
                // unset is only one of the ways this goes wrong, and it is not
                // the one currently in force on the API host.
                'error' => $linkProblem . ' The assessment link would not open, so the email is '
                    . 'held back. Fix the setting, or copy the link to the candidate yourself.',
            ];
        } elseif (MailGate::allowedForTenant($sid)) {
            try {
                \App\Support\MailSender::mailer((int) $sid, 'talent_recruitment')->raw(
                    'Hello ' . ($application->first_name ?: 'there') . ",\n\n"
                    . "The next step in your application is a short assessment. You can start it here:\n\n"
                    . $url . "\n\n"
                    . 'This link is personal to you and expires on ' . $minted['expires_at']->format('j M Y') . ".\n"
                    . "You can save your progress and come back, but it can only be submitted once.\n",
                    function ($m) use ($application) {
                        $m->to($application->email)->subject('Your assessment');
                    }
                );
                $mail = ['sent' => true, 'error' => null];
            } catch (\Throwable $e) {
                // A failed send must never lose the link - HR can still copy it.
                $mail = ['sent' => false, 'error' => $e->getMessage()];
            }
        }

        return response()->json([
            'status' => 1,
            'message' => $mail['sent']
                ? 'Assessment created and emailed to the candidate.'
                : 'Assessment created. Copy the link to the candidate - email was not sent.',
            'data' => [
                'application_id' => $applicationId,
                'test_id'        => $testId,
                'strategy'       => $generated['strategy'],
                'url'            => $url,
                'expires_at'     => $minted['expires_at']->toDateTimeString(),
                'email_sent'     => $mail['sent'],
                'email_error'    => $mail['error'],
            ],
        ], 200);
    }

    /**
     * GET /api/talent/assessment/candidates
     *
     * Every assessment this organisation has sent, with who sent it and how it
     * ended. The counts are computed over the FILTERED set, so narrowing by
     * status narrows the tiles too - a tile that disagrees with the table
     * underneath it is worse than no tile at all.
     */
    public function candidates(Request $request)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $perPage = min(max((int) $request->input('per_page', 25), 5), 100);
        $page = max((int) $request->input('page', 1), 1);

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

        if ($request->filled('status')) {
            $base->where('a.status', $request->input('status'));
        }

        if ($request->filled('job_id')) {
            $base->where('ap.job_id', $request->integer('job_id'));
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
        )->first();

        // The two columns 2027_02_03_110000 adds: asked for only on a host that has them, so the list never fails before the migration has run.
        $hasFit = RecordSchema::hasColumn('talent_candidate_assessments', 'fit_percent');
        $hasStrategy = RecordSchema::hasColumn('talent_candidate_assessments', 'strategy');

        $rows = (clone $base)
            ->orderByDesc('a.invited_at')->orderByDesc('a.id')
            ->forPage($page, $perPage)
            ->get(array_merge([
                'a.id', 'a.application_id', 'a.status', 'a.score', 'a.max_score', 'a.percent',
                'a.qualified', 'a.invited_at', 'a.submitted_at', 'a.graded_at',
                'a.token_expires_at', 'a.token_used_at',
                'ap.first_name', 'ap.last_name', 'ap.email', 'ap.status as application_status',
                'jp.id as job_id', 'jp.title as job_title',
                'b.title as blueprint_title', 'b.test_types', 'b.qualification_marks',
                't.title as paper_title',
                'u.first_name as invited_by_first', 'u.last_name as invited_by_last',
            ], $hasFit ? ['a.fit_percent'] : [], $hasStrategy ? ['a.strategy'] : []));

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
            ],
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
        ], 200);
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
     * GET /api/talent/applications/{id}/assessment
     *
     * The result, for the Screening tab. Includes the AI's per-answer reasoning,
     * because a recruiter overriding a mark needs to see what produced it.
     */
    public function result(Request $request, int $applicationId)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];

        $row = DB::table('talent_candidate_assessments as a')
            ->leftJoin('talent_assessment_blueprints as b', function ($join) use ($sid) {
                $join->on('b.id', '=', 'a.blueprint_id')->where('b.sub_institute_id', '=', $sid);
            })
            ->leftJoin('competency_assessment_test as t', function ($join) use ($sid) {
                $join->on('t.id', '=', 'a.test_id')
                    ->where('t.sub_institute_id', '=', $sid)
                    ->whereNull('t.deleted_at');
            })
            ->where('a.application_id', $applicationId)
            ->where('a.sub_institute_id', $sid)
            ->whereNull('a.deleted_at')
            ->first(array_merge([
                'a.id', 'a.status', 'a.score', 'a.max_score', 'a.percent', 'a.qualified',
                'a.invited_at', 'a.submitted_at', 'a.graded_at', 'a.token_expires_at',
                'a.token_used_at', 'a.attempt_id', 'a.test_id',
                'b.qualification_marks', 'b.total_marks', 't.title',
            ],
                RecordSchema::hasColumn('talent_candidate_assessments', 'fit_percent') ? ['a.fit_percent'] : [],
                RecordSchema::hasColumn('talent_candidate_assessments', 'strategy') ? ['a.strategy'] : []));

        if (!$row) {
            return response()->json(['status' => 1, 'data' => null], 200);
        }

        /*
         * PER COMPETENCY, as the roll-up kept it (CandidateCompetencyRollup): the level the candidate reached against the level the role requires. Empty for a paper written from the
         * skills catalogue (nothing cites a competency) and on a host that has not run the migration. `level` and `score_percent` are NULL for a competency that could not be measured
         * yet - an answer still waits for a mark - which is "not measured", never zero.
         */
        $competencies = CandidateCompetencyRollup::available()
            ? DB::table(CandidateCompetencyRollup::TABLE)
                ->where('candidate_assessment_id', $row->id)->where('sub_institute_id', $sid)
                ->orderByDesc('is_mandatory')->orderByDesc('required_level')->orderBy('competency_name')
                ->get(['competency_id', 'competency_name', 'required_level', 'is_mandatory', 'score_percent', 'level', 'measured_items'])
            : collect();

        $answers = $row->attempt_id
            ? DB::table('competency_assessment_response as r')
                ->join('competency_assessment_question as q', 'q.id', '=', 'r.question_id')
                ->where('r.sub_institute_id', $sid)
                ->where('r.test_id', $row->test_id)
                ->where('r.subject_type', 'candidate')
                ->orderBy('q.sort_order')
                ->get([
                    'q.id', 'q.format', 'q.question_text', 'q.max_score',
                    'r.answer_text', 'r.selected_option', 'r.score', 'r.scored_by', 'r.ai_feedback',
                ])
            : collect();

        return response()->json([
            'status' => 1,
            'data' => [
                'id'         => (int) $row->id,
                'status'     => $row->status,
                'title'      => $row->title,
                'score'      => $row->score === null ? null : (float) $row->score,
                'max_score'  => $row->max_score === null ? null : (float) $row->max_score,
                'percent'    => $row->percent === null ? null : (float) $row->percent,
                'qualification_marks' => $row->qualification_marks === null ? null : (int) $row->qualification_marks,
                // Tri-state on purpose: true, false, and NULL for "not judged
                // yet". Collapsing null to false would show a candidate as
                // failed while their paper is still being marked.
                'qualified'  => $row->qualified === null ? null : (bool) $row->qualified,
                'fit_percent' => ($row->fit_percent ?? null) === null ? null : (float) $row->fit_percent,
                'strategy'   => $row->strategy ?? null,
                'competencies' => $competencies->map(fn ($c) => [
                    'competency_id'  => (int) $c->competency_id,
                    'name'           => $c->competency_name,
                    'required_level' => $c->required_level === null ? null : (int) $c->required_level,
                    'level'          => $c->level === null ? null : (int) $c->level,
                    'score_percent'  => $c->score_percent === null ? null : (float) $c->score_percent,
                    'measured_items' => (int) $c->measured_items,
                    'is_mandatory'   => (bool) $c->is_mandatory,
                ])->values(),
                'invited_at' => $row->invited_at,
                'submitted_at' => $row->submitted_at,
                'graded_at'  => $row->graded_at,
                'expires_at' => $row->token_expires_at,
                'link_used'  => $row->token_used_at !== null,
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
            ],
        ], 200);
    }

    /**
     * The blueprint that governs this application.
     *
     * Explicit choice wins; otherwise the posting's job role decides. Falls back
     * to null rather than to "any active blueprint" - assessing a candidate
     * against a paper for a different role is worse than not assessing them.
     */
    private function blueprintFor(object $application, int $sid, $explicitId): ?object
    {
        $query = DB::table('talent_assessment_blueprints')
            ->where('sub_institute_id', $sid)->whereNull('deleted_at');

        if ($explicitId) {
            return $query->where('id', (int) $explicitId)
                ->where('is_active', 1)
                ->first();
        }

        $jobroleId = DB::table('talent_job_postings')
            ->where('id', $application->job_id)->where('sub_institute_id', $sid)
            ->value('jobrole_id');

        if (!$jobroleId) {
            return null;
        }

        return $query->where('jobrole_id', $jobroleId)->where('is_active', 1)->first();
    }
}
