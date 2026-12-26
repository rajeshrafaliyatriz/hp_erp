<?php

namespace App\Http\Controllers\Api\Talent;

use App\Domain\Audit\Audit;
use App\Http\Controllers\Api\Talent\Concerns\ResolvesTalentContext;
use App\Http\Controllers\Controller;
use App\Services\Talent\CandidateAssessmentService;
use App\Services\Talent\RecruitmentAssessmentGenerator;
use App\Services\Talent\RoundPapers;
use App\Services\Talent\RoundSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * THE PLAN OF TESTS OF A JOB ROLE, AND THEIR PAPERS (Talent interviewer programme, wave 2, 26 Dec 2026, slice S3): the writes that are about a whole plan or a paper rather than one template.
 *
 *   GET  api/talent/assessment/blueprints/{id}/paper            the paper of a test (the editor, the review list of a generated one)
 *   POST api/talent/assessment/blueprints/{id}/paper            save the paper HR wrote as a draft; or `generate: true`, write one from the role's competencies
 *   POST api/talent/assessment/blueprints/{id}/paper/publish    make the paper the one every candidate of the test sits
 *   POST api/talent/assessment/blueprints/{id}/copy-plan        copy the role's whole plan, papers included, to another role
 *   POST api/talent/assessment/blueprints/{id}/pause            pause a test (nobody new is sent it) or resume it
 *   POST api/talent/assessment/blueprints/reorder               put a role's tests in a new order (only while nobody has been sent any of them)
 *   POST api/talent/assessment/sittings/{id}/re-evaluate        decide a sitting again, with the rule frozen on it
 *
 * All behind `profile:admin,hr,recruiter` like the blueprint routes next to them (routes/talent_assessment.php), tenant from the token, another organisation's row answers 404. Every one needs the
 * rounds migration (RoundSchema) and answers 409 "This needs a database update that has not been applied yet." until it has run: a plan with several tests and a paper per test cannot exist before.
 * Each write is declared for the audit log (app/Domain/Audit/Routes/TalentGeneral.php); the ones whose honest sentence depends on what happened write their own line.
 */
class TalentAssessmentPlanController extends Controller
{
    use ResolvesTalentContext;

    private const NOT_READY = 'This needs a database update that has not been applied yet.';

    public function __construct(
        private CandidateAssessmentService $assessments,
        private RoundPapers $papers,
    ) {
    }

    /** GET /api/talent/assessment/blueprints/{id}/paper */
    public function paper(Request $request, int $id)
    {
        $context = $this->talentContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $blueprint = $this->blueprint($id, $sid);

        if ($blueprint === null) {
            return response()->json(['status' => 0, 'message' => 'Blueprint not found.'], 404);
        }

        return response()->json(['status' => 1, 'data' => [
            'blueprint_id' => (int) $blueprint->id,
            'round_no' => max(1, (int) ($blueprint->round_no ?? 1)),
            'kind' => $blueprint->kind ?? null,
            'total_marks' => (int) $blueprint->total_marks,
            'rounds_ready' => RoundSchema::blueprints(),
            'paper' => RoundSchema::blueprints() ? $this->papers->read($blueprint, $sid) : null,
        ]], 200);
    }

    /**
     * POST /api/talent/assessment/blueprints/{id}/paper
     *
     * A simple test: `questions` (each `question_text`, `options`, `correct_option`, `max_score`), `title`, `instructions`; saved as a DRAFT (see RoundPapers for what an edit of a paper that was
     * already sat does). A competency test: `generate: true` writes ONE paper from the role's competencies with the unchanged generator and keeps it as the test's paper.
     */
    public function savePaper(Request $request, int $id)
    {
        $context = $this->talentContext($request);
        if (! is_array($context)) {
            return $context;
        }

        if (! RoundSchema::blueprints()) {
            return response()->json(['status' => 0, 'message' => self::NOT_READY], 409);
        }

        $sid = (int) $context['sub_institute_id'];
        $blueprint = $this->blueprint($id, $sid);

        if ($blueprint === null) {
            return response()->json(['status' => 0, 'message' => 'Blueprint not found.'], 404);
        }

        if ($request->boolean('generate')) {
            return $this->generatePaper($blueprint, $sid, $context['user_id']);
        }

        $validator = Validator::make($request->all(), [
            'title' => 'nullable|string|max:191',
            'instructions' => 'nullable|string|max:2000',
            'questions' => 'required|array|min:1|max:' . RoundPapers::MAX_QUESTIONS,
            'questions.*' => 'array',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $saved = $this->papers->save($blueprint, $sid, $context['user_id'], $request->all());

        return $this->answer($saved);
    }

    /** POST /api/talent/assessment/blueprints/{id}/paper/publish */
    public function publishPaper(Request $request, int $id)
    {
        $context = $this->talentContext($request);
        if (! is_array($context)) {
            return $context;
        }

        if (! RoundSchema::blueprints()) {
            return response()->json(['status' => 0, 'message' => self::NOT_READY], 409);
        }

        $sid = (int) $context['sub_institute_id'];
        $blueprint = $this->blueprint($id, $sid);

        if ($blueprint === null) {
            return response()->json(['status' => 0, 'message' => 'Blueprint not found.'], 404);
        }

        return $this->answer($this->papers->publish($blueprint, $sid, $context['user_id']));
    }

    /**
     * Write the ONE paper of a competency test now (HR reviews it before any candidate is sent it), with the generator exactly as it is. A test that already has a paper that candidates have sat is
     * given a new one and pointed at it; the earlier paper stays with its sittings. Costs one model call: only when asked.
     */
    private function generatePaper(object $blueprint, int $sid, ?int $actor)
    {
        if (($blueprint->kind ?? null) === 'simple') {
            return response()->json(['status' => 0, 'message' => 'A simple test has the paper you write. Generate is for a competency test.', 'reason' => 'not_competency'], 422);
        }

        try {
            $made = app(RecruitmentAssessmentGenerator::class)->generateForBlueprint($blueprint, $sid, $actor);
        } catch (\Throwable $e) {
            return response()->json(['status' => 0, 'message' => 'The paper could not be generated: ' . $e->getMessage(), 'reason' => 'generation_failed'], 502);
        }

        DB::table(RoundSchema::BLUEPRINTS)->where('id', $blueprint->id)->where('sub_institute_id', $sid)
            ->update(['paper_test_id' => $made['test_id'], 'paper_strategy' => $made['strategy'], 'updated_by' => $actor, 'updated_at' => now()]);

        $fresh = $this->blueprint((int) $blueprint->id, $sid);

        return response()->json(['status' => 1, 'message' => 'The paper was written. Review it: every candidate of this test will sit it.', 'data' => ['paper' => $this->papers->read($fresh, $sid), 'generated' => true]], 200);
    }

    /** POST /api/talent/assessment/blueprints/{id}/copy-plan   body: to_jobrole_id */
    public function copyPlan(Request $request, int $id)
    {
        $context = $this->talentContext($request);
        if (! is_array($context)) {
            return $context;
        }

        if (! RoundSchema::blueprints()) {
            return response()->json(['status' => 0, 'message' => self::NOT_READY], 409);
        }

        $validator = Validator::make($request->all(), ['to_jobrole_id' => 'required|integer']);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => 'Choose the job role to copy the plan to.'], 422);
        }

        $sid = (int) $context['sub_institute_id'];
        $source = $this->blueprint($id, $sid);

        if ($source === null) {
            return response()->json(['status' => 0, 'message' => 'Blueprint not found.'], 404);
        }

        return $this->answer($this->papers->copyPlan($source, $request->integer('to_jobrole_id'), $sid, $context['user_id']));
    }

    /** POST /api/talent/assessment/blueprints/{id}/pause   body: paused (true = pause, false = resume) */
    public function pause(Request $request, int $id)
    {
        $context = $this->talentContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $sid = (int) $context['sub_institute_id'];
        $blueprint = $this->blueprint($id, $sid);

        if ($blueprint === null) {
            return response()->json(['status' => 0, 'message' => 'Blueprint not found.'], 404);
        }

        $paused = $request->boolean('paused', true);

        DB::table('talent_assessment_blueprints')->where('id', $blueprint->id)->where('sub_institute_id', $sid)
            ->update(['is_active' => $paused ? 0 : 1, 'updated_by' => $context['user_id'], 'updated_at' => now()]);

        return response()->json([
            'status' => 1,
            'message' => $paused ? 'Paused. Nobody new will be sent this test.' : 'Resumed. This test can be sent again.',
            'data' => ['id' => (int) $blueprint->id, 'is_active' => ! $paused],
        ], 200);
    }

    /**
     * POST /api/talent/assessment/blueprints/reorder   body: jobrole_id, order (every test of the role, once, in the new order)
     *
     * LOCKED ONCE ANY TEST OF THE ROLE HAS BEEN SENT: a candidate's "Test 2" must keep meaning the same test. The numbers are rewritten in one transaction; removed tests of the role are moved out of
     * the way first (the key `(organisation, role, test number)` still holds them).
     */
    public function reorder(Request $request)
    {
        $context = $this->talentContext($request);
        if (! is_array($context)) {
            return $context;
        }

        if (! RoundSchema::blueprints()) {
            return response()->json(['status' => 0, 'message' => self::NOT_READY], 409);
        }

        $validator = Validator::make($request->all(), ['jobrole_id' => 'required|integer', 'order' => 'required|array|min:1|max:' . RoundSchema::MAX_ROUNDS, 'order.*' => 'integer']);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $sid = (int) $context['sub_institute_id'];
        $roleId = $request->integer('jobrole_id');
        $order = array_values(array_map('intval', (array) $request->input('order')));

        $live = DB::table('talent_assessment_blueprints')->where('sub_institute_id', $sid)->where('jobrole_id', $roleId)->whereNull('deleted_at')->orderBy('round_no')->orderBy('id')->get(['id', 'round_no']);
        $liveIds = $live->pluck('id')->map(fn ($v) => (int) $v)->all();

        if ($live->isEmpty()) {
            return response()->json(['status' => 0, 'message' => 'This job role has no tests.'], 404);
        }

        $sortedGiven = $order;
        $sortedLive = $liveIds;
        sort($sortedGiven);
        sort($sortedLive);

        if ($sortedGiven !== $sortedLive) {
            return response()->json(['status' => 0, 'message' => 'The new order must name every test of this job role once.', 'reason' => 'order_mismatch'], 422);
        }

        if (DB::table('talent_candidate_assessments')->where('sub_institute_id', $sid)->whereNull('deleted_at')->whereIn('blueprint_id', $liveIds)->exists()) {
            return response()->json(['status' => 0, 'message' => 'Candidates have already been sent a test of this plan, so the tests can no longer be moved.', 'reason' => 'locked'], 422);
        }

        DB::transaction(function () use ($sid, $roleId, $order, $context) {
            // removed tests still hold their numbers in the key: out of the way, then the live ones through a free range to their final numbers
            $removed = DB::table('talent_assessment_blueprints')->where('sub_institute_id', $sid)->where('jobrole_id', $roleId)->whereNotNull('deleted_at')->orderBy('id')->pluck('id');
            foreach ($removed as $i => $removedId) {
                DB::table('talent_assessment_blueprints')->where('id', $removedId)->update(['round_no' => 9000 + $i]);
            }
            foreach ($order as $i => $blueprintId) {
                DB::table('talent_assessment_blueprints')->where('id', $blueprintId)->where('sub_institute_id', $sid)->update(['round_no' => 1000 + $i]);
            }
            foreach ($order as $i => $blueprintId) {
                DB::table('talent_assessment_blueprints')->where('id', $blueprintId)->where('sub_institute_id', $sid)->update(['round_no' => $i + 1, 'updated_by' => $context['user_id'], 'updated_at' => now()]);
            }
        });

        return response()->json(['status' => 1, 'message' => 'The tests were put in the new order.', 'data' => ['jobrole_id' => $roleId, 'order' => $order]], 200);
    }

    /**
     * POST /api/talent/assessment/sittings/{id}/re-evaluate
     *
     * THE EXPLICIT, AUDITED RE-DECISION. A person asks for a finished sitting to be decided again against its answers as they are now (after a mark was corrected or a correction request was granted),
     * with THE RULE FROZEN ON IT (its own pass mark, never today's template). The same code that decided at submit decides; a fail changes nothing, a clear pass may move the candidate on (only the
     * first time: the next test and the shortlist decision are never made twice). A sitting that a retake replaced is the record of that attempt and is not decided again.
     */
    public function reevaluate(Request $request, int $id)
    {
        $context = $this->talentContext($request);
        if (! is_array($context)) {
            return $context;
        }

        if (! RoundSchema::sittings()) {
            return response()->json(['status' => 0, 'message' => self::NOT_READY], 409);
        }

        $sid = (int) $context['sub_institute_id'];
        $sitting = DB::table('talent_candidate_assessments')->where('id', $id)->where('sub_institute_id', $sid)->whereNull('deleted_at')->first();

        if ($sitting === null) {
            return response()->json(['status' => 0, 'message' => 'That test result was not found.'], 404);
        }

        if (! empty($sitting->superseded_at)) {
            return response()->json(['status' => 0, 'message' => 'This attempt was replaced by a retake, so it cannot be decided again.', 'reason' => 'replaced'], 409);
        }

        if (! in_array($sitting->status, [CandidateAssessmentService::STATUS_SUBMITTED, CandidateAssessmentService::STATUS_GRADED], true) || empty($sitting->attempt_id)) {
            return response()->json(['status' => 0, 'message' => 'The candidate has not handed this test in yet, so there is nothing to decide.', 'reason' => 'not_submitted'], 409);
        }

        $result = $this->assessments->finaliseAndShortlist($sitting, $sid, $context['user_id']);

        try {
            $application = DB::table('talent_job_applications')->where('id', $sitting->application_id)->where('sub_institute_id', $sid)->first(['id', 'first_name', 'last_name']);
            Audit::event('talent.assessment_re_evaluated')->tenant($sid)->actor($context['user_id'])
                ->subject('job_application', (int) $sitting->application_id, $application !== null ? (trim(trim((string) $application->first_name) . ' ' . trim((string) $application->last_name)) ?: null) : null)
                ->with(array_filter([
                    'test' => ! empty($sitting->round_no) ? 'Test ' . (int) $sitting->round_no : null,
                    'result' => $result['awaiting'] > 0 ? 'waiting for marks' : ($result['qualified'] ? 'passed' : 'not passed'),
                ]))->write();
        } catch (\Throwable) {
            // a log line never fails the decision
        }

        $fresh = DB::table('talent_candidate_assessments')->where('id', $sitting->id)->first();

        return response()->json([
            'status' => 1,
            'message' => $result['message'],
            'data' => [
                'sitting_id' => (int) $sitting->id,
                'status' => $fresh->status,
                'qualified' => $fresh->qualified === null ? null : (bool) $fresh->qualified,
                'percent' => $fresh->percent === null ? null : (float) $fresh->percent,
                'pass_percent' => $fresh->pass_percent === null ? null : (float) $fresh->pass_percent,
                'awaiting' => (int) $result['awaiting'],
                'follow_up' => $result['auto']['action'] ?? null,
            ],
        ], 200);
    }

    // ── small helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** One live test of this organisation (another organisation's answers "not found"). */
    private function blueprint(int $id, int $sid): ?object
    {
        return DB::table('talent_assessment_blueprints')->where('id', $id)->where('sub_institute_id', $sid)->whereNull('deleted_at')->first() ?: null;
    }

    /**
     * The service's answer as a response: the envelope the neighbouring routes use, the reason word on a refusal.
     *
     * @param  array{ok: bool, status: int, code: ?string, message: string, data: array<string, mixed>}  $result
     */
    private function answer(array $result)
    {
        if (! $result['ok']) {
            return response()->json(['status' => 0, 'message' => $result['message'], 'reason' => $result['code']] + ($result['data'] === [] ? [] : ['data' => $result['data']]), $result['status']);
        }

        return response()->json(['status' => 1, 'message' => $result['message'], 'data' => $result['data']], $result['status']);
    }
}
