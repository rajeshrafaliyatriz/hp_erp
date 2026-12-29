<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\CandidateAssessmentService;
use App\Services\Talent\CandidatePack;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsTalentRoundsWorld;
use Tests\TestCase;

/**
 * WHAT FOLLOWS A TEST: THE AUTOMATIC CHAIN, AND THE PEOPLE IT NEVER DECIDES FOR (Talent interviewer programme, wave 2, 26 Dec 2026, slice S3).
 *
 * A candidate sits a test through the public routes; the decision is made by the unchanged `finaliseAndShortlist` on the pass mark FROZEN on the sitting, and `afterDecision` follows it:
 *
 *   a CLEAR pass (5 points over the bar, no AI-marked answer, "move on automatically" on)  the next test is sent by the rule; after the last test, "Move to interview" is recorded BY RULE
 *   anything else                                                                           nothing: the candidate waits under "Needs a decision" for a person
 *   a fail                                                                                  nothing changes. NOBODY IS EVER REJECTED, HELD OR DECLINED BY THE RULE.
 *
 * Every number is worked out by hand from BuildsTalentRoundsWorld: four questions of 5 marks (20 in all), "Right" is the answer, the pass mark 60 percent unless a test says otherwise.
 * 4 right = 100 percent, 3 right = 75, 2 right = 50, 1 right = 25.
 */
class TalentRoundChainTest extends TestCase
{
    use BuildsTalentRoundsWorld;

    private int $recruiter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRoundsWorld();
        $this->recruiter = $this->hsPerson('Rita', 22);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /** @var array<int, array{tests: list<int>, papers: list<array{test: int, questions: list<int>}>}> the plan of each role, made once */
    private array $plans = [];

    /**
     * A plan of `$tests` tests with their papers (made once per role: a role's tests are numbered), and a NEW candidate sent test 1 by HR.
     *
     * @param  list<array<string, mixed>>  $overrides  per test
     * @return array{tests: list<int>, papers: list<array{test: int, questions: list<int>}>, application: int, token: string}
     */
    private function plan(int $tests = 2, array $overrides = [], int $role = self::R_ACCOUNTANT, bool $paperForEvery = true): array
    {
        if (! isset($this->plans[$role])) {
            $ids = [];
            $papers = [];
            for ($n = 1; $n <= $tests; $n++) {
                $ids[] = $this->roundTest($n, $overrides[$n - 1] ?? [], $role);
                $papers[] = ($paperForEvery || $n === 1) ? $this->roundPaper($ids[$n - 1]) : ['test' => 0, 'questions' => []];
            }
            $this->plans[$role] = ['tests' => $ids, 'papers' => $papers];
        }

        $application = $this->roundApplication('Assessment', self::HS_T, $role);
        $token = $this->tokenOf($this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $application . '/assessment/invite', ['blueprint_id' => $this->plans[$role]['tests'][0]])[1]);

        return $this->plans[$role] + ['application' => $application, 'token' => $token];
    }

    private function applicationRow(int $id): object
    {
        return DB::table('talent_job_applications')->where('id', $id)->first();
    }

    private function sittings(int $application): array
    {
        return DB::table('talent_candidate_assessments')->where('application_id', $application)->orderBy('round_no')->orderBy('attempt_no')->get()->map(fn ($row) => (array) $row)->all();
    }

    private function pack(int $application): array
    {
        return app(CandidatePack::class)->for($application, self::HS_T, CandidatePack::HR);
    }

    // ── a clear pass ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_clear_pass_sends_the_next_test_by_the_rule_and_changes_nothing_else(): void
    {
        $p = $this->plan();

        [$status] = $this->sit($p['token'], $p['papers'][0]['questions'], [true, true, true, false]);   // 75 percent: 15 over the bar

        $this->assertSame(200, $status);
        $first = $this->sittings($p['application'])[0];
        $this->assertSame('graded', $first['status']);
        $this->assertSame(1, (int) $first['qualified']);

        $rows = $this->sittings($p['application']);
        $this->assertCount(2, $rows, 'test 2 was sent');
        $this->assertSame([2, 1, 'invited'], [(int) $rows[1]['round_no'], (int) $rows[1]['attempt_no'], $rows[1]['status']]);
        $this->assertSame($p['tests'][1], (int) $rows[1]['blueprint_id']);
        $this->assertSame($p['papers'][1]['test'], (int) $rows[1]['test_id'], 'the test\'s one paper');
        $this->assertEquals(60, $rows[1]['pass_percent']);

        $this->assertCount(2, $this->invitations->delivered, 'HR\'s mail for test 1 and the rule\'s mail for test 2, both through the seam');
        $this->assertSame(2, $this->invitations->delivered[1]['round_no']);

        // the stage holds through every test, nobody has decided, and nobody is waiting for a person
        $this->assertSame('Assessment', $this->applicationRow($p['application'])->status);
        $this->assertNull($this->applicationRow($p['application'])->shortlist_verdict);
        $pack = $this->pack($p['application']);
        $this->assertFalse($pack['verdict']['needs_decision'], 'the rule sent the next test: nobody has anything to decide');
        $this->assertSame(2, $pack['assessment']['rounds_total']);
        $this->assertFalse($pack['assessment']['complete']);
        $this->assertSame('strong', $pack['assessment']['rounds'][0]['band'], '75 percent against 60 is "strong" (15 over)');
    }

    public function test_the_decision_event_carries_the_test_the_attempt_the_frozen_bar_the_margin_and_whether_the_rule_may_move_on(): void
    {
        $p = $this->plan();
        $this->sit($p['token'], $p['papers'][0]['questions'], [true, true, true, false]);

        $event = DB::table('g2g_event')->where('type', 'candidate.assessment.graded')->first();
        $payload = json_decode($event->payload, true);

        $this->assertSame($p['application'], (int) $event->entity_id);
        $this->assertSame(1, $payload['round_no']);
        $this->assertSame(1, $payload['attempt_no']);
        $this->assertEquals(60, $payload['pass_percent']);
        $this->assertEquals(15, $payload['margin']);
        $this->assertTrue($payload['auto']);
        $this->assertTrue($payload['qualified']);
        $this->assertSame(15.0, (float) $payload['score']);
        $this->assertFalse($payload['moved_to_interview'], 'a sitting with a test number never moves the application inside the decision');
    }

    // ── a pass that waits for a person ──────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_pass_inside_five_points_of_the_bar_waits_for_a_person_and_the_two_ways_of_asking_agree(): void
    {
        $p = $this->plan(2, [['pass_percent' => 72]]);   // 3 of 4 is 75: 3 points over

        $this->sit($p['token'], $p['papers'][0]['questions'], [true, true, true, false]);

        $rows = $this->sittings($p['application']);
        $this->assertCount(1, $rows, 'test 2 was NOT sent');
        $this->assertSame(1, (int) $rows[0]['qualified'], 'it is a pass');
        $this->assertSame('Assessment', $this->applicationRow($p['application'])->status);
        $this->assertFalse(json_decode(DB::table('g2g_event')->where('type', 'candidate.assessment.graded')->value('payload'), true)['auto']);

        // the report says so, in words
        $verdict = $this->pack($p['application'])['verdict'];
        $this->assertTrue($verdict['needs_decision']);
        $this->assertSame(['Test 1 paper is passed and the next test has not been sent.'], $verdict['why']);

        // and so does the results list, which asks the same question of many candidates in one query
        [, $list] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/candidates', ['queue' => 'needs_decision']);
        $this->assertSame([$p['application']], array_column($list['data'], 'application_id'));
        $this->assertTrue($list['data'][0]['needs_decision']);
        $this->assertSame(1, $list['summary']['needs_decision']);
        $this->assertSame(['resend' => false, 'retake' => true, 'next' => ['blueprint_id' => $p['tests'][1], 'round_no' => 2, 'title' => 'Test 2 paper']], $list['data'][0]['actions'], 'HR is offered the next test');

        // HR sends it with the button: the candidate leaves the queue
        $this->assertSame(200, $this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $p['application'] . '/assessment/invite', ['blueprint_id' => $p['tests'][1]])[0]);
        $this->assertFalse($this->pack($p['application'])['verdict']['needs_decision']);
        [, $after] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/candidates', ['queue' => 'needs_decision']);
        $this->assertSame([], $after['data']);
        $this->assertSame(0, $after['summary']['needs_decision']);
    }

    public function test_the_switch_off_and_an_answer_marked_by_the_model_both_wait_for_a_person(): void
    {
        // the "move on automatically" switch is off on test 1
        $off = $this->plan(2, [['auto_advance' => 0]]);
        $this->sit($off['token'], $off['papers'][0]['questions'], [true, true, true, true]);
        $this->assertCount(1, $this->sittings($off['application']), 'a perfect result, and nothing was sent by itself');
        $this->assertSame(1, (int) $this->sittings($off['application'])[0]['qualified']);
        $this->assertTrue($this->pack($off['application'])['verdict']['needs_decision']);

        // an answer the model marked: even a perfect result is not left to a machine
        $ai = $this->roundApplication();
        $token = $this->tokenOf($this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $ai . '/assessment/invite', ['blueprint_id' => $off['tests'][1]])[1]);
        $questions = $off['papers'][1]['questions'];
        $this->sit($token, $questions, [true, true, true, true], false);
        $sitting = $this->sittingRow($ai, 2);
        DB::table('competency_assessment_response')->where('question_id', $questions[0])->where('user_id', $sitting->id)->update(['score' => 5, 'scored_by' => 'ai']);
        $this->assertSame(200, $this->asCandidate('POST', '/api/candidate-assessment/' . $token . '/submit')[0]);

        $this->assertSame(1, (int) $this->sittingRow($ai, 2)->qualified, 'it is a pass');
        $this->assertSame('Assessment', $this->applicationRow($ai)->status, 'the last test, passed with a model\'s mark: the rule does not move the candidate to interview');
        $this->assertNull($this->applicationRow($ai)->shortlist_verdict);
    }

    // ── a fail ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_fail_changes_nothing_and_nobody_is_rejected_by_the_rule(): void
    {
        $p = $this->plan();

        $this->sit($p['token'], $p['papers'][0]['questions'], [true, false, false, false]);   // 25 percent

        $rows = $this->sittings($p['application']);
        $this->assertCount(1, $rows, 'no next test');
        $this->assertSame([0, 'graded'], [(int) $rows[0]['qualified'], $rows[0]['status']]);
        $application = $this->applicationRow($p['application']);
        $this->assertSame('Assessment', $application->status, 'not moved, and above all not rejected');
        $this->assertNull($application->shortlist_verdict, 'no decision of any kind was written');
        $this->assertNull($application->shortlist_source);

        $verdict = $this->pack($p['application'])['verdict'];
        $this->assertTrue($verdict['needs_decision'], 'a person decides');
        $this->assertSame(['Test 1 paper is below the pass mark.'], $verdict['why']);
        $this->assertCount(1, $this->invitations->delivered, 'only HR\'s own mail went out');

        // a person can say what happens next, and the candidate leaves the queue
        [$code] = $this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $p['application'] . '/shortlist', ['decision' => 'hold', 'reason' => 'Let them sit it again']);
        $this->assertSame(200, $code);
        $this->assertFalse($this->pack($p['application'])['verdict']['needs_decision']);
        $this->assertSame('hold', $this->applicationRow($p['application'])->shortlist_verdict);
        $this->assertSame('person', $this->applicationRow($p['application'])->shortlist_source);
    }

    public function test_nothing_in_the_service_can_reject_hold_or_decline_anybody(): void
    {
        $source = (string) file_get_contents(base_path('app/Services/Talent/CandidateAssessmentService.php')) . (string) file_get_contents(base_path('app/Services/Talent/CandidateInvitations.php'));

        $this->assertStringNotContainsString("'Rejected'", $source);
        $this->assertStringNotContainsString('DECLINE', $source);
        $this->assertStringNotContainsString('HOLD', $source);
        $this->assertStringNotContainsString("'decline'", $source);

        // and the decision object itself refuses a rule that asks for anything but "Move to interview"
        foreach (['hold', 'decline'] as $word) {
            $refused = app(\App\Services\Talent\ShortlistVerdict::class)->decide($this->roundApplication(), self::HS_T, $word, null, 0, 'rule');
            $this->assertFalse($refused['ok'], $word);
        }
    }

    // ── the last test ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_after_the_last_test_a_clear_pass_records_move_to_interview_by_the_rule_and_the_stage_moves_with_its_event(): void
    {
        $p = $this->plan();
        $this->sit($p['token'], $p['papers'][0]['questions'], [true, true, true, true]);
        $second = $this->tokenOf(['data' => ['url' => $this->invitations->delivered[1]['url']]]);

        $this->sit($second, $p['papers'][1]['questions'], [true, true, true, true]);

        $application = $this->applicationRow($p['application']);
        $this->assertSame('advance', $application->shortlist_verdict);
        $this->assertSame('rule', $application->shortlist_source);
        $this->assertNull($application->shortlist_by, 'no person decided');
        $this->assertSame('All tests passed', $application->shortlist_reason);
        $this->assertNotNull($application->shortlist_at);
        $this->assertSame('Interview Scheduled', $application->status);

        // the stage move has its own event (the raw update it replaces had none), and the decision its own audit line, by the workflow
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'recruitment.application_stage_changed')->where('entity_id', $p['application'])->count());
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'recruitment.shortlist_decided')->where('entity_id', $p['application'])->count());

        $pack = $this->pack($p['application']);
        $this->assertTrue($pack['assessment']['complete']);
        $this->assertFalse($pack['verdict']['needs_decision']);
        $this->assertSame('Move to interview', $pack['verdict']['label']);
        $this->assertSame('rule', $pack['verdict']['source']);
    }

    public function test_the_last_test_does_not_move_a_candidate_who_did_not_pass_every_test_or_is_no_longer_waiting_in_assessment(): void
    {
        // test 1 FAILED, HR sent test 2 anyway, and it was passed: an earlier test is not passed, so the rule leaves the decision to a person
        $p = $this->plan();
        $this->sit($p['token'], $p['papers'][0]['questions'], [true, false, false, false]);
        $second = $this->tokenOf($this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $p['application'] . '/assessment/invite', ['blueprint_id' => $p['tests'][1]])[1]);
        $this->sit($second, $p['papers'][1]['questions'], [true, true, true, true]);
        $this->assertSame('Assessment', $this->applicationRow($p['application'])->status);
        $this->assertNull($this->applicationRow($p['application'])->shortlist_verdict);

        // a single test, passed, but the application has meanwhile been moved by a person
        $single = $this->plan(1, [], self::R_CLERK);
        DB::table('talent_job_applications')->where('id', $single['application'])->update(['status' => 'Rejected']);
        $this->sit($single['token'], $single['papers'][0]['questions'], [true, true, true, true]);
        $this->assertSame('Rejected', $this->applicationRow($single['application'])->status, 'a person\'s decision is never undone by a result');
        $this->assertNull($this->applicationRow($single['application'])->shortlist_verdict);
    }

    public function test_a_plan_of_one_test_moves_a_clear_pass_straight_to_the_decision(): void
    {
        $this->roundPaper($one = $this->roundTest(1));
        $application = $this->roundApplication();
        $token = $this->tokenOf($this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $application . '/assessment/invite', ['blueprint_id' => $one])[1]);
        $questions = DB::table('competency_assessment_question')->where('test_id', DB::table('talent_assessment_blueprints')->where('id', $one)->value('paper_test_id'))->orderBy('sort_order')->pluck('id')->all();

        $this->sit($token, $questions, [true, true, true, true]);

        $this->assertSame('advance', $this->applicationRow($application)->shortlist_verdict);
        $this->assertSame('Interview Scheduled', $this->applicationRow($application)->status);
    }

    // ── it can never fail a submit ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_next_test_that_cannot_be_sent_never_fails_the_candidates_submit_and_the_candidate_waits_for_a_person(): void
    {
        // 1. no way to tell the candidate (the mail gate is closed, or the production front-end address is not set): the rule sends nothing it cannot deliver
        $closed = $this->plan();
        $this->invitations->problem = 'E-mail is not switched on for this organisation.';
        [$status, $answer] = $this->sit($closed['token'], $closed['papers'][0]['questions'], [true, true, true, true]);
        $this->assertSame(200, $status, 'the candidate\'s submit goes through');
        $this->assertSame('Your answers have been submitted. The hiring team will be in touch.', $answer['message']);
        $this->assertCount(1, $this->sittings($closed['application']), 'no sitting nobody was told about');
        $this->assertSame('graded', $this->sittings($closed['application'])[0]['status']);
        $this->assertTrue($this->pack($closed['application'])['verdict']['needs_decision'], 'a person sends it');
        $this->invitations->problem = null;

        // 2. the mail server throws: the link exists, HR can copy it, the submit is untouched
        $throws = $this->plan();
        $this->invitations->throws = true;
        [$status] = $this->sit($throws['token'], $throws['papers'][0]['questions'], [true, true, true, true]);
        $this->assertSame(200, $status);
        $this->assertCount(2, $this->sittings($throws['application']), 'the link was made');
        $this->invitations->throws = false;

        // 3. something unexpected breaks the whole invitation: still graded, still a 200
        $boom = $this->plan();
        $this->invitations->explodes = true;
        [$status] = $this->sit($boom['token'], $boom['papers'][0]['questions'], [true, true, true, true]);
        $this->assertSame(200, $status);
        $this->assertSame('graded', $this->sittings($boom['application'])[0]['status']);
        $this->assertCount(1, $this->sittings($boom['application']));
        $this->assertTrue($this->pack($boom['application'])['verdict']['needs_decision']);
        $this->invitations->explodes = false;

        // 4. the next test has no paper yet (a plan of its own: test 2 is a simple test nobody has written the paper of)
        $noPaper = $this->plan(2, [], self::R_CLERK, false);
        [$status] = $this->sit($noPaper['token'], $noPaper['papers'][0]['questions'], [true, true, true, true]);
        $this->assertSame(200, $status);
        $this->assertCount(1, $this->sittings($noPaper['application']));
        $this->assertTrue($this->pack($noPaper['application'])['verdict']['needs_decision']);
    }

    public function test_the_real_invitations_with_nothing_set_up_hold_the_next_test_back_exactly_as_a_server_with_no_mail_would(): void
    {
        $this->realInvitations();
        $p = $this->plan(2);
        // HR's own invitation went through the real class too: its mail was held back (the link would not open) and its link was handed to HR
        $this->assertCount(1, $this->sittings($p['application']));

        [$status] = $this->sit($p['token'], $p['papers'][0]['questions'], [true, true, true, true]);

        $this->assertSame(200, $status);
        $this->assertCount(1, $this->sittings($p['application']), 'the rule sent nothing it could not deliver');
        $this->assertTrue($this->pack($p['application'])['verdict']['needs_decision']);
    }

    // ── once, and only once ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_deciding_again_sends_nothing_twice_and_records_nothing_twice(): void
    {
        $p = $this->plan();
        $this->sit($p['token'], $p['papers'][0]['questions'], [true, true, true, true]);
        $second = $this->tokenOf(['data' => ['url' => $this->invitations->delivered[1]['url']]]);
        $this->sit($second, $p['papers'][1]['questions'], [true, true, true, true]);
        $this->assertSame('advance', $this->applicationRow($p['application'])->shortlist_verdict);

        $deliveries = count($this->invitations->delivered);
        $service = app(CandidateAssessmentService::class);
        foreach ($this->sittings($p['application']) as $sitting) {
            $service->redecideForAttempt((int) $sitting['attempt_id'], self::HS_T, null);
            $service->redecideForAttempt((int) $sitting['attempt_id'], self::HS_T, null);
        }

        $this->assertSame($deliveries, count($this->invitations->delivered), 'no second mail');
        $this->assertCount(2, $this->sittings($p['application']), 'no third sitting');
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'recruitment.shortlist_decided')->where('entity_id', $p['application'])->count());
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'recruitment.application_stage_changed')->where('entity_id', $p['application'])->count());
    }

    public function test_a_retake_of_test_one_after_test_two_was_sent_does_not_send_test_two_again(): void
    {
        $p = $this->plan();
        $this->sit($p['token'], $p['papers'][0]['questions'], [true, true, true, true]);
        $this->assertCount(2, $this->sittings($p['application']));

        $retake = $this->tokenOf($this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $p['application'] . '/assessment/invite', ['blueprint_id' => $p['tests'][0], 'retake' => true])[1]);
        $this->sit($retake, $p['papers'][0]['questions'], [true, true, true, true]);

        $this->assertCount(3, $this->sittings($p['application']), 'test 1 twice (the first is the record) and test 2 once');
        $this->assertSame(1, DB::table('talent_candidate_assessments')->where('application_id', $p['application'])->where('round_no', 2)->count());
    }

    // ── the frozen bar and the exact percent ────────────────────────────────────────────────────────────────────────────────────

    public function test_the_decision_is_on_the_unrounded_percent_of_the_bar_frozen_on_the_sitting(): void
    {
        // 7 marks, a bar of 71.43: 5 of 7 is 71.4285... which is under it, though its stored two-decimal percent (71.43) is not
        $test = $this->roundTest(1, ['pass_percent' => 71.43, 'total_marks' => 7, 'question_count' => 7, 'qualification_marks' => 6]);
        $paper = $this->roundPaper($test, 7, 1);
        [$short, $enough] = [$this->roundApplication(), $this->roundApplication()];

        $tokenShort = $this->tokenOf($this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $short . '/assessment/invite', ['blueprint_id' => $test])[1]);
        $this->sit($tokenShort, $paper['questions'], [true, true, true, true, true, false, false]);
        $row = $this->sittingRow($short);
        $this->assertEquals(71.43, $row->percent, 'what the screen shows');
        $this->assertSame(0, (int) $row->qualified, '71.4285... is under 71.43: not a pass');
        $this->assertSame('Assessment', $this->applicationRow($short)->status);

        $tokenEnough = $this->tokenOf($this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $enough . '/assessment/invite', ['blueprint_id' => $test])[1]);
        $this->sit($tokenEnough, $paper['questions'], [true, true, true, true, true, true, false]);
        $this->assertSame(1, (int) $this->sittingRow($enough)->qualified, '6 of 7 is 85.7');

        // the pack agrees: the band reads the same exact figure
        $this->assertSame('borderline', $this->pack($short)['assessment']['rounds'][0]['band']);
    }

    // ── the explicit re-decision ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_re_evaluate_decides_a_sitting_again_on_the_rule_frozen_on_it_and_writes_one_line(): void
    {
        $p = $this->plan(2, [['pass_percent' => 60]]);
        $this->sit($p['token'], $p['papers'][0]['questions'], [true, true, false, false]);   // 50 percent: not a pass
        $sitting = $this->sittings($p['application'])[0];
        $this->assertSame(0, (int) $sitting['qualified']);

        // HR raises the template's bar to 99 AND corrects one answer so that the result is 75 percent: the sitting is judged by ITS bar (60)
        DB::table('talent_assessment_blueprints')->where('id', $p['tests'][0])->update(['pass_percent' => 99]);
        DB::table('competency_assessment_response')->where('user_id', $sitting['id'])->where('question_id', $p['papers'][0]['questions'][2])->update(['selected_option' => 'Right', 'score' => 5]);

        [$status, $answer] = $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/sittings/' . $sitting['id'] . '/re-evaluate');

        $this->assertSame(200, $status, json_encode($answer));
        $this->assertTrue($answer['data']['qualified']);
        $this->assertEquals(75, $answer['data']['percent']);
        $this->assertEquals(60, $answer['data']['pass_percent'], 'the bar it was frozen with');
        $this->assertSame('invited_next', $answer['data']['follow_up'], 'a clear pass: the next test was sent');
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'talent.assessment_re_evaluated')->count(), 'ONE typed line');
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'http.change')->count(), 'and the floor stayed silent for it');

        // a retaken (replaced) attempt and one that was never handed in are not decided again, and another organisation's sitting does not exist
        DB::table('talent_candidate_assessments')->where('id', $sitting['id'])->update(['superseded_at' => self::HS_NOW]);
        $this->assertSame(409, $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/sittings/' . $sitting['id'] . '/re-evaluate')[0]);
        $open = $this->sittings($p['application'])[1];
        $this->assertSame(409, $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/sittings/' . $open['id'] . '/re-evaluate')[0], 'test 2 has not been handed in');
        $other = $this->hsPerson('Olga', 22, self::HS_T2);
        $this->assertSame(404, $this->asStaff($other, 'POST', '/api/talent/assessment/sittings/' . $open['id'] . '/re-evaluate')[0]);
        $employee = $this->hsPerson('Eli', 17);
        $this->assertSame(403, $this->asStaff($employee, 'POST', '/api/talent/assessment/sittings/' . $open['id'] . '/re-evaluate')[0]);
    }

    // ── what the candidate's tracking page says ─────────────────────────────────────────────────────────────────────────────────

    public function test_the_tracking_page_reads_the_current_sittings_only(): void
    {
        $p = $this->plan();
        $tracking = app(\App\Services\Talent\ApplicationTrackingService::class)->mint($p['application'], self::HS_T, null);
        $read = fn () => $this->asCandidate('GET', '/api/careers/track/' . $tracking['token'])[1]['data']['assessment'];

        $this->assertTrue($read()['waiting'], 'test 1 was sent and not handed in');
        $this->assertFalse($read()['submitted']);

        $this->sit($p['token'], $p['papers'][0]['questions'], [true, true, true, true]);   // test 1 handed in; the rule sent test 2
        $now = $read();
        $this->assertTrue($now['waiting'], 'test 2 is waiting for them');
        $this->assertTrue($now['submitted']);

        // the attempt a retake replaced is the hiring team's record, not something the candidate waits on
        DB::table('talent_candidate_assessments')->where('application_id', $p['application'])->where('round_no', 2)->update(['superseded_at' => self::HS_NOW]);
        $this->assertFalse($read()['waiting'], 'nothing current is waiting');
        $this->assertTrue($read()['submitted']);
    }
}
