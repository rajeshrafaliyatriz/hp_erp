<?php

namespace Tests\Feature\Talent;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsTalentRoundsWorld;
use Tests\TestCase;

/**
 * SENDING A TEST: invite, resend, retake and the next test of the plan (Talent interviewer programme, wave 2, 26 Dec 2026, slice S3).
 *
 * Through the real route (`POST api/talent/applications/{id}/assessment/invite`), its middleware and CandidateInvitations, with the mail seam recording instead of sending and a generator that writes
 * a paper without a model (see BuildsTalentRoundsWorld). The candidate's side goes through the real public routes.
 *
 * What this proves: a first invitation freezes the rule on the sitting and gives it its own order of the paper's questions; a simple test with no paper is refused plainly; a competency test's
 * paper is written ONCE and kept; a resend keeps progress; a finished test is never started over by a plain invitation and a retake keeps the record; test 2 never touches test 1; the next test is the
 * one after the last PASSED one; a template edited later never moves a sitting's bar; a mail that cannot go never loses the link; another organisation's rows are never reached; a host that has not
 * run the migration invites exactly as before.
 */
class TalentRoundInviteTest extends TestCase
{
    use BuildsTalentRoundsWorld;

    private int $recruiter;

    private int $employee;

    private int $otherRecruiter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRoundsWorld();

        $this->recruiter = $this->hsPerson('Rita', 22);
        $this->employee = $this->hsPerson('Eli', 17);
        $this->otherRecruiter = $this->hsPerson('Olga', 22, self::HS_T2);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function invite(int $application, ?int $blueprint = null, bool $retake = false, ?int $as = null): array
    {
        return $this->asStaff($as ?? $this->recruiter, 'POST', '/api/talent/applications/' . $application . '/assessment/invite', array_filter(['blueprint_id' => $blueprint, 'retake' => $retake ?: null]));
    }

    // ── a first invitation ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_first_invitation_freezes_the_rule_on_the_sitting_and_gives_it_its_own_order_of_the_questions(): void
    {
        $test = $this->roundTest(1, ['pass_percent' => 65, 'weight' => 2, 'time_limit_minutes' => 25, 'valid_days' => 3]);
        $paper = $this->roundPaper($test);
        $application = $this->roundApplication();

        [$status, $answer] = $this->invite($application, $test);

        $this->assertSame(200, $status, json_encode($answer));
        $this->assertSame(1, $answer['status']);
        $data = $answer['data'];
        $this->assertSame('new', $data['mode']);
        $this->assertSame(1, $data['round_no']);
        $this->assertSame(1, $data['attempt_no']);
        $this->assertSame(1, $data['rounds_total']);
        $this->assertTrue($data['email_sent']);
        $this->assertSame('Assessment created and emailed to the candidate.', $answer['message']);
        $this->assertCount(1, $this->invitations->delivered, 'one mail asked for, and it went through the seam: nothing here can reach a mail server');
        $this->assertSame($data['url'], $this->invitations->delivered[0]['url']);

        $sitting = $this->sittingRow($application);
        $this->assertSame(1, (int) $sitting->round_no);
        $this->assertSame(1, (int) $sitting->attempt_no);
        $this->assertEquals(65, $sitting->pass_percent, 'the bar is frozen on the sitting');
        $this->assertEquals(2, $sitting->weight);
        $this->assertSame(25, (int) $sitting->time_limit_minutes);
        $this->assertSame($paper['test'], (int) $sitting->test_id, 'the test\'s one paper');
        $this->assertSame($test, (int) $sitting->blueprint_id);
        $this->assertSame('invited', $sitting->status);
        $this->assertSame(hash('sha256', $this->tokenOf($answer)), $sitting->token_hash);
        $this->assertSame(array_reverse($paper['questions']), json_decode($sitting->question_order, true), 'its own order (the fake shuffle reverses the paper\'s)');
        $this->assertEqualsWithDelta(now()->addDays(3)->getTimestamp(), strtotime((string) $sitting->token_expires_at), 5, 'the link works for the test\'s own number of days');

        // the candidate's page before Start: the place in the plan and how many questions there are, but no question (the paper is handed out when the clock starts: this test has a limit)
        [$code, $page] = $this->asCandidate('GET', '/api/candidate-assessment/' . $this->tokenOf($answer));
        $this->assertSame(200, $code);
        $this->assertSame([], $page['data']['questions']);
        $this->assertSame(count($paper['questions']), $page['data']['question_count']);
        $this->assertSame(['no' => 1, 'total' => 1, 'name' => 'Test 1 paper'], $page['data']['round']);
        $secrets = ['pass_percent', 'correct_option', 'weight', 'qualified', 'score', 'percent', 'fit_percent'];
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString('"' . $secret . '"', (string) json_encode($page), $secret . ' is never sent to the candidate');
        }

        // after Start: the paper in THIS sitting's order, and still nothing of the rule or the key
        $this->assertSame(200, $this->asCandidate('POST', '/api/candidate-assessment/' . $this->tokenOf($answer) . '/start')[0]);
        [$code, $page] = $this->asCandidate('GET', '/api/candidate-assessment/' . $this->tokenOf($answer));
        $this->assertSame(200, $code);
        $this->assertSame(array_reverse($paper['questions']), array_column($page['data']['questions'], 'id'));
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString('"' . $secret . '"', (string) json_encode($page), $secret . ' is never sent to the candidate');
        }
    }

    public function test_a_simple_test_with_no_paper_or_a_paper_that_is_not_published_is_refused_in_plain_words(): void
    {
        $test = $this->roundTest(1);
        $application = $this->roundApplication();

        [$status, $answer] = $this->invite($application, $test);
        $this->assertSame(422, $status);
        $this->assertSame('This test has no paper yet.', $answer['message']);
        $this->assertSame('no_paper', $answer['reason']);
        $this->assertSame(0, DB::table('talent_candidate_assessments')->count(), 'nothing was made');

        $this->roundPaper($test, 4, 5, 'draft');
        [$status, $answer] = $this->invite($application, $test);
        $this->assertSame(422, $status);
        $this->assertSame('This test\'s paper is not published yet.', $answer['message']);
        $this->assertSame(0, DB::table('talent_candidate_assessments')->count());
        $this->assertSame([], $this->invitations->delivered);
    }

    public function test_a_competency_test_writes_its_paper_once_and_every_candidate_of_the_test_sits_that_one(): void
    {
        $test = $this->roundTest(1, ['kind' => 'competency']);
        [$first, $second] = [$this->roundApplication(), $this->roundApplication()];

        $this->assertSame(200, $this->invite($first, $test)[0]);
        $this->assertSame(200, $this->invite($second, $test)[0]);

        $this->assertSame(1, $this->generator->written, 'the paper was written ONCE');
        $stored = (int) DB::table('talent_assessment_blueprints')->where('id', $test)->value('paper_test_id');
        $this->assertGreaterThan(0, $stored, 'and kept as the test\'s paper');
        $this->assertSame('catalogue', DB::table('talent_assessment_blueprints')->where('id', $test)->value('paper_strategy'));
        $this->assertSame([$stored, $stored], [(int) $this->sittingRow($first)->test_id, (int) $this->sittingRow($second)->test_id], 'both sit the same paper');
        $this->assertSame('catalogue', $this->sittingRow($first)->strategy);
    }

    public function test_a_paper_that_cannot_be_written_is_a_502_and_records_no_sitting(): void
    {
        $test = $this->roundTest(1, ['kind' => 'competency']);
        $application = $this->roundApplication();
        $this->generator->failWith = 'The model could not be reached.';

        [$status, $answer] = $this->invite($application, $test);

        $this->assertSame(502, $status);
        $this->assertSame('generation_failed', $answer['reason']);
        $this->assertStringContainsString('The model could not be reached.', $answer['message']);
        $this->assertSame(0, DB::table('talent_candidate_assessments')->count());
        $this->assertNull(DB::table('talent_assessment_blueprints')->where('id', $test)->value('paper_test_id'));
    }

    // ── resend and retake ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_resend_gives_a_new_link_on_the_same_sitting_and_keeps_the_progress_the_order_and_the_deadline(): void
    {
        $test = $this->roundTest(1);
        $paper = $this->roundPaper($test);
        $application = $this->roundApplication();

        [, $first] = $this->invite($application, $test);
        $oldToken = $this->tokenOf($first);
        $this->asCandidate('POST', '/api/candidate-assessment/' . $oldToken . '/answer', ['question_id' => $paper['questions'][0], 'selected_option' => 'Right']);
        DB::table('talent_candidate_assessments')->where('application_id', $application)->update(['deadline_at' => '2026-12-30 09:00:00']);
        $before = (array) $this->sittingRow($application);
        $this->assertSame('started', $before['status']);

        [$status, $again] = $this->invite($application, $test);

        $this->assertSame(200, $status);
        $this->assertSame('resend', $again['data']['mode']);
        $this->assertSame((int) $before['id'], $again['data']['sitting_id'], 'the same sitting');
        $this->assertNotSame($oldToken, $this->tokenOf($again));
        $this->assertSame(1, DB::table('talent_candidate_assessments')->count());

        $after = (array) $this->sittingRow($application);
        foreach (['attempt_id', 'test_id', 'question_order', 'deadline_at', 'status', 'round_no', 'attempt_no', 'pass_percent', 'blueprint_id'] as $kept) {
            $this->assertEquals($before[$kept], $after[$kept], $kept . ' is kept');
        }
        $this->assertSame(hash('sha256', $this->tokenOf($again)), $after['token_hash']);

        // the old link stops working, the new one opens the same paper with the same saved pick
        [$gone, $refusal] = $this->asCandidate('GET', '/api/candidate-assessment/' . $oldToken);
        $this->assertSame(410, $gone, 'the old link no longer opens');
        $this->assertSame('This assessment link is not valid.', $refusal['message']);
        [$code, $page] = $this->asCandidate('GET', '/api/candidate-assessment/' . $this->tokenOf($again));
        $this->assertSame(200, $code);
        $picked = collect($page['data']['questions'])->firstWhere('id', $paper['questions'][0]);
        $this->assertSame('Right', $picked['answer'], 'the saved pick is restored on reopen');
    }

    public function test_a_finished_test_is_not_started_over_by_a_plain_invitation_and_a_retake_keeps_the_record(): void
    {
        $test = $this->roundTest(1);
        $paper = $this->roundPaper($test);
        $application = $this->roundApplication();

        [, $first] = $this->invite($application, $test);
        $oldToken = $this->tokenOf($first);
        $this->sit($oldToken, $paper['questions'], [true, true, false, false]);   // 10 of 20: below 60 percent
        $graded = (array) $this->sittingRow($application);
        $this->assertSame('graded', $graded['status']);
        $this->assertSame(0, (int) $graded['qualified']);

        // a plain invitation: refused, and the result is exactly as it was
        [$status, $refused] = $this->invite($application, $test);
        $this->assertSame(409, $status);
        $this->assertSame('already_sat', $refused['reason']);
        $this->assertSame('This candidate has already sat Test 1 paper. Choose Retake to let them sit it again.', $refused['message']);
        $this->assertSame($graded, (array) $this->sittingRow($application), 'a re-invitation never erases a result');
        $this->assertCount(1, $this->invitations->delivered);

        // a retake: the old attempt is the record, the new one is a new sitting
        [$status, $retake] = $this->invite($application, $test, true);
        $this->assertSame(200, $status, json_encode($retake));
        $this->assertSame('retake', $retake['data']['mode']);
        $this->assertSame(2, $retake['data']['attempt_no']);
        $this->assertSame('A new attempt was created and emailed to the candidate. The first attempt is kept.', $retake['message']);

        $old = (array) DB::table('talent_candidate_assessments')->where('id', $graded['id'])->first();
        $this->assertNotNull($old['superseded_at'], 'replaced');
        foreach (['status', 'score', 'max_score', 'percent', 'qualified', 'attempt_id', 'test_id', 'token_hash', 'question_order', 'submitted_at', 'graded_at'] as $kept) {
            $this->assertEquals($graded[$kept], $old[$kept], $kept . ' of the first attempt stays as the record');
        }
        $this->assertSame(4, DB::table('competency_assessment_response')->where('test_id', $paper['test'])->where('user_id', $graded['id'])->where('subject_type', 'candidate')->count(), 'its four answers stay, under the first attempt\'s own key');

        $new = $this->sittingRow($application, 1, 2);
        $this->assertSame('invited', $new->status);
        $this->assertNull($new->attempt_id, 'a fresh attempt');
        $this->assertNull($new->superseded_at);
        $this->assertNotSame((int) $graded['id'], (int) $new->id);
        $this->assertEquals(60, $new->pass_percent);

        // the first link is dead for good, and the list shows the current attempt only (history shows both)
        [$code, $page] = $this->asCandidate('GET', '/api/candidate-assessment/' . $oldToken);
        $this->assertSame(410, $code);
        $this->assertSame('This assessment link has already been used.', $page['message']);

        [, $list] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/candidates');
        $this->assertSame([2], array_column($list['data'], 'attempt_no'));
        [, $history] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/candidates', ['history' => 1]);
        $this->assertEqualsCanonicalizing([1, 2], array_column($history['data'], 'attempt_no'));
    }

    public function test_a_retake_does_not_count_the_same_candidate_twice_in_the_plan(): void
    {
        // the plan card says "Sent to N candidates": found in a real browser run, where one retake made it read 5 for four people
        $test = $this->roundTest(1);
        $paper = $this->roundPaper($test);
        $application = $this->roundApplication();

        [, $first] = $this->invite($application, $test);
        $this->sit($this->tokenOf($first), $paper['questions'], [true, true, false, false]);
        [$status] = $this->invite($application, $test, true);
        $this->assertSame(200, $status);
        $this->assertSame(2, DB::table('talent_candidate_assessments')->where('application_id', $application)->count(), 'two attempts are in the table: the record');

        [$status, $plan] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/blueprints');
        $this->assertSame(200, $status);
        $this->assertSame(1, collect($plan['data'])->firstWhere('id', $test)['sittings'], 'one candidate, however many attempts');
    }

    public function test_test_two_never_touches_test_one(): void
    {
        $one = $this->roundTest(1);
        $two = $this->roundTest(2);
        $paperOne = $this->roundPaper($one);
        $this->roundPaper($two);
        $application = $this->roundApplication();

        [, $first] = $this->invite($application, $one);
        $this->assertSame(200, $this->sit($this->tokenOf($first), $paperOne['questions'], [true, true, true, true])[0]);
        $roundOne = (array) $this->sittingRow($application, 1);

        [$status, $second] = $this->invite($application, $two);

        $this->assertSame(200, $status, json_encode($second));
        $this->assertSame(2, $second['data']['round_no']);
        $this->assertSame(2, $second['data']['rounds_total']);
        $this->assertSame($roundOne, (array) $this->sittingRow($application, 1), 'test 1 is byte for byte as it was');
        $this->assertSame(2, DB::table('talent_candidate_assessments')->where('application_id', $application)->count());
    }

    // ── which test is next ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_next_test_is_the_one_after_the_last_passed_and_a_candidate_who_has_not_passed_is_not_silently_sent_the_next(): void
    {
        $one = $this->roundTest(1);
        $two = $this->roundTest(2);
        $paperOne = $this->roundPaper($one);
        $paperTwo = $this->roundPaper($two);

        // a candidate with nothing: Test 1
        $fresh = $this->roundApplication();
        [, $answer] = $this->invite($fresh);
        $this->assertSame([1, $one], [$answer['data']['round_no'], $answer['data']['blueprint_id']]);

        // test 1 passed: Test 2
        $this->assertSame(200, $this->sit($this->tokenOf($answer), $paperOne['questions'], [true, true, true, true])[0]);
        DB::table('talent_job_applications')->where('id', $fresh)->update(['status' => 'Assessment']);   // a clear pass would have invited Test 2 by itself: take that back to look at HR's own button
        DB::table('talent_candidate_assessments')->where('application_id', $fresh)->where('round_no', 2)->delete();
        [, $next] = $this->invite($fresh);
        $this->assertSame([2, $two], [$next['data']['round_no'], $next['data']['blueprint_id']], 'round N + 1 after N passed');

        // test 1 FAILED: HR's plain invitation does not jump to Test 2
        $failed = $this->roundApplication();
        [, $sent] = $this->invite($failed);
        $submitted = $this->sit($this->tokenOf($sent), $paperOne['questions'], [true, false, false, false]);
        $this->assertSame(200, $submitted[0], json_encode($submitted));
        [$status, $refused] = $this->invite($failed);
        $this->assertSame(409, $status, json_encode([$refused, (array) $this->sittingRow($failed)]));
        $this->assertStringContainsString('Test 1 paper', $refused['message']);
        $this->assertNull($this->sittingRow($failed, 2), 'Test 2 was not sent');

        // every test passed: the last one is named, and refused as already sat
        $done = $this->roundApplication();
        [, $a] = $this->invite($done);
        $this->assertSame(200, $this->sit($this->tokenOf($a), $paperOne['questions'], [true, true, true, true])[0]);
        DB::table('talent_candidate_assessments')->where('application_id', $done)->where('round_no', 2)->delete();
        [, $b] = $this->invite($done);
        $submitted = $this->sit($this->tokenOf($b), $paperTwo['questions'], [true, true, true, true]);
        $this->assertSame(200, $submitted[0], json_encode($submitted));
        [$status, $refused] = $this->invite($done);
        $this->assertSame(409, $status);
        $this->assertStringContainsString('Test 2 paper', $refused['message']);
    }

    // ── the frozen rule ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_template_edited_afterwards_never_moves_the_bar_of_a_sitting_that_already_exists(): void
    {
        $test = $this->roundTest(1, ['pass_percent' => 60]);
        $paper = $this->roundPaper($test);
        $early = $this->roundApplication();
        [, $sent] = $this->invite($early, $test);

        // HR raises the pass mark to 90 percent (the whole form is sent, as the screen does)
        [$status, $saved] = $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints', [
            'id' => $test, 'jobrole_id' => self::R_ACCOUNTANT, 'title' => 'Test 1 paper', 'kind' => 'simple', 'test_types' => ['aptitude'], 'question_count' => 4, 'total_marks' => 20,
            'pass_percent' => 90, 'time_limit_minutes' => 30, 'weight' => 1, 'auto_advance' => true, 'valid_days' => 7,
        ]);
        $this->assertSame(200, $status, json_encode($saved));
        $this->assertEquals(90, DB::table('talent_assessment_blueprints')->where('id', $test)->value('pass_percent'));
        $this->assertSame(18, (int) DB::table('talent_assessment_blueprints')->where('id', $test)->value('qualification_marks'), 'the marks of the old screen follow: 90 percent of 20');
        $this->assertEquals(60, $this->sittingRow($early)->pass_percent, 'the sitting keeps the bar it was invited under');

        $late = $this->roundApplication();
        [, $lateSent] = $this->invite($late, $test);
        $this->assertEquals(90, $this->sittingRow($late)->pass_percent, 'the next candidate is held to the new bar');

        // both answer 3 of 4 (75 percent): the early one passes the bar it was told, the late one does not meet the new one
        $this->assertSame(200, $this->sit($this->tokenOf($sent), $paper['questions'], [true, true, true, false])[0]);
        $this->assertSame(200, $this->sit($this->tokenOf($lateSent), $paper['questions'], [true, true, true, false])[0]);
        $this->assertSame(1, (int) $this->sittingRow($early)->qualified);
        $this->assertSame(0, (int) $this->sittingRow($late)->qualified);
    }

    // ── mail and ownership ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_mail_that_cannot_go_never_loses_the_link(): void
    {
        $test = $this->roundTest(1);
        $this->roundPaper($test);
        $application = $this->roundApplication();
        $this->invitations->throws = true;

        [$status, $answer] = $this->invite($application, $test);

        $this->assertSame(200, $status, 'HR can still copy the link');
        $this->assertFalse($answer['data']['email_sent']);
        $this->assertSame('The mail server is down.', $answer['data']['email_error']);
        $this->assertNotSame('', $this->tokenOf($answer));
        $this->assertSame('Assessment created. Copy the link to the candidate - email was not sent.', $answer['message']);
        $this->assertNotNull($this->sittingRow($application));
    }

    public function test_another_organisations_application_and_test_are_never_reached_and_an_employee_is_refused(): void
    {
        $test = $this->roundTest(1);
        $this->roundPaper($test);
        $application = $this->roundApplication();

        [$status] = $this->invite($application, $test, false, $this->otherRecruiter);
        $this->assertSame(404, $status, 'the application of another organisation does not exist for this recruiter');

        $foreignTest = $this->roundTest(1, [], self::R_OTHER, self::HS_T2);
        [$status, $refused] = $this->invite($application, $foreignTest);
        $this->assertSame(422, $status, 'a test of another organisation is not this one\'s');
        $this->assertSame('no_blueprint', $refused['reason']);

        $this->assertSame(403, $this->invite($application, $test, false, $this->employee)[0], 'the route gate is unchanged');
        $this->assertSame(0, DB::table('talent_candidate_assessments')->count());
    }
}
