<?php

namespace Tests\Feature\Talent;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\BuildsAssessmentTimerWorld;
use Tests\TestCase;

/**
 * THE SERVER'S CLOCK ON A CANDIDATE'S TEST, through the real public routes (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b).
 *
 * A timed test is timed from the moment the candidate presses Start (or, for a page that does not know about Start, from the first saved answer): `deadline_at` is written ONCE as the real start plus the
 * limit, an answer after the deadline plus 30 seconds is refused (HTTP 409, not stored), Submit is ALWAYS taken. A test that was running before the server timer existed, an untimed test and a host
 * that has not run the rounds migration are never timed and never shut. A dead link is answered the same by every route. The five public routes of a candidate each have a bucket of their own.
 *
 * Every number is read off by hand: the clock is frozen at 2026-12-23 10:00:00 UTC (BuildsAssessmentTimerWorld) and moved with clockAt(); a test has 4 questions of 5 marks and a limit of 30 minutes.
 */
class AssessmentTimerRoutesTest extends TestCase
{
    use BuildsAssessmentTimerWorld;

    private const NOW = '2026-12-23 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTimerWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    // ── before Start, and Start ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_before_start_the_page_says_it_has_not_started_names_the_limit_and_keeps_every_key_it_had(): void
    {
        $test = $this->timedTest();
        $c = $this->invited($test['blueprint']);

        [$code, $page] = $this->openPage($c['token']);

        $this->assertSame(200, $code);
        $this->assertSame(1, $page['status']);
        $data = $page['data'];

        // the five new keys
        $this->assertFalse($data['started']);
        $this->assertNull($data['started_at'], 'the real start is null BEFORE Start (it used to be the day of the invitation)');
        $this->assertNull($data['deadline_at']);
        $this->assertNull($data['seconds_remaining']);
        $this->assertSame('2026-12-23T10:00:00Z', $data['server_time']);
        $this->assertSame(30, $data['time_limit_minutes']);

        // nothing that was there is gone (an older page keeps working): `questions` is still a key, an empty list until Start
        foreach (['organisation', 'candidate_name', 'title', 'instructions', 'time_limit_minutes', 'expires_at', 'round', 'total_marks', 'questions'] as $key) {
            $this->assertArrayHasKey($key, $data, $key);
        }
        $this->assertSame([], $data['questions'], 'the paper is handed out when Start is pressed, not before');
        $this->assertSame(4, $data['question_count'], 'but the Start screen can say how many there are');
        $this->assertEquals(20, $data['total_marks']);
        $this->assertStringNotContainsString('correct_option', json_encode($page), 'the answer key never leaves the server');

        // opening a page writes nothing
        $row = $this->sittingById($c['sitting']);
        $this->assertSame('invited', $row->status);
        $this->assertNull($row->attempt_id);
        $this->assertNull($row->deadline_at);
    }

    public function test_no_word_of_the_paper_is_sent_before_start_and_the_whole_paper_comes_after_it_in_the_sittings_own_order(): void
    {
        $test = $this->timedTest();
        $questions = $test['paper']['questions'];
        $c = $this->invited($test['blueprint']);
        $texts = DB::table('competency_assessment_question')->where('test_id', $test['paper']['test'])->pluck('question_text')->all();
        $this->assertCount(4, $texts, 'the premise: the paper has four questions');

        // before Start, however often the page is opened: not a question, not an option, not the marks of one question
        foreach ([1, 2] as $time) {
            [, $before] = $this->openPage($c['token']);
            $body = (string) json_encode($before);

            foreach ($texts as $text) {
                $this->assertStringNotContainsString($text, $body, 'the text of a question never travels before Start (opened ' . $time . ')');
            }
            $this->assertStringNotContainsString('"options"', $body);
            $this->assertStringNotContainsString('"max_score"', $body);
            $this->assertSame([], $before['data']['questions']);
        }
        $this->assertNull($this->sittingById($c['sitting'])->attempt_id, 'opening the page starts nothing');

        // Start, then the page: all four, in this sitting's own order (the world's shuffle reverses the paper's), none answered
        $this->pressStart($c['token']);
        [$code, $after] = $this->openPage($c['token']);
        $this->assertSame(200, $code);
        $this->assertSame(array_reverse($questions), array_column($after['data']['questions'], 'id'));
        $this->assertSame(4, $after['data']['question_count']);
        $this->assertEquals(20, $after['data']['total_marks']);
        $this->assertSame([null, null, null, null], array_column($after['data']['questions'], 'answer'));
        $this->assertStringNotContainsString('correct_option', (string) json_encode($after), 'the answer key never leaves the server');

        // what was saved comes back in its own question, on a reload
        $this->saveAnswer($c['token'], $questions[1], 'Wrong');
        [, $reloaded] = $this->openPage($c['token']);
        $answers = array_column($reloaded['data']['questions'], 'answer', 'id');
        $this->assertSame('Wrong', $answers[$questions[1]]);
        $this->assertCount(1, array_filter($answers, fn ($answer) => $answer !== null));

        // and after the time the page still brings the paper (the candidate must be able to look at it and press Submit)
        $this->clockAt('2026-12-23 10:31:00');
        $this->assertCount(4, $this->openPage($c['token'])[1]['data']['questions']);
    }

    public function test_one_candidates_start_does_not_hand_the_paper_to_the_other(): void
    {
        $test = $this->timedTest();
        $a = $this->invited($test['blueprint']);
        $b = $this->invited($test['blueprint']);

        $this->pressStart($a['token']);

        $this->assertCount(4, $this->openPage($a['token'])[1]['data']['questions']);
        $this->assertSame([], $this->openPage($b['token'])[1]['data']['questions'], 'the second candidate has not pressed Start');
        $this->assertNull($this->sittingById($b['sitting'])->attempt_id);
    }

    public function test_a_test_started_by_a_saved_answer_instead_of_the_start_button_sends_the_paper_from_then_on(): void
    {
        $test = $this->timedTest();
        $c = $this->invited($test['blueprint']);
        $this->assertSame([], $this->openPage($c['token'])[1]['data']['questions']);

        $this->assertSame(200, $this->saveAnswer($c['token'], $test['paper']['questions'][0])[0], 'a page that never asked for Start still starts the test with its first answer');
        [, $page] = $this->openPage($c['token']);

        $this->assertTrue($page['data']['started']);
        $this->assertCount(4, $page['data']['questions']);
    }

    public function test_start_opens_the_attempt_and_writes_the_deadline_once_and_a_second_call_changes_nothing(): void
    {
        $test = $this->timedTest();
        $c = $this->invited($test['blueprint']);

        [$code, $started] = $this->pressStart($c['token']);

        $this->assertSame(200, $code);
        $this->assertSame(['status' => 1, 'data' => [
            'started' => true,
            'started_at' => '2026-12-23T10:00:00Z',
            'deadline_at' => '2026-12-23T10:30:00Z',
            'seconds_remaining' => 1800,
            'server_time' => '2026-12-23T10:00:00Z',
        ]], $started);

        $row = $this->sittingById($c['sitting']);
        $this->assertSame('started', $row->status);
        $this->assertSame('2026-12-23 10:30:00', $row->deadline_at, 'the real start plus the 30 minutes frozen on the sitting');
        $this->assertSame('2026-12-23 10:00:00', $this->attemptOf($c['sitting'])->started_at);
        $before = (array) $row;

        // five minutes later, again and again
        $this->clockAt('2026-12-23 10:05:00');
        [, $again] = $this->pressStart($c['token']);
        $this->clockAt('2026-12-23 10:29:59');
        [, $late] = $this->pressStart($c['token']);

        $this->assertSame(['started_at' => '2026-12-23T10:00:00Z', 'deadline_at' => '2026-12-23T10:30:00Z', 'seconds_remaining' => 1500], array_intersect_key($again['data'], array_flip(['started_at', 'deadline_at', 'seconds_remaining'])));
        $this->assertSame('2026-12-23T10:30:00Z', $late['data']['deadline_at'], 'the deadline is written ONCE');
        $this->assertSame(1, $late['data']['seconds_remaining']);
        $this->assertSame('2026-12-23T10:29:59Z', $late['data']['server_time']);
        $this->assertSame($before, (array) $this->sittingById($c['sitting']), 'a second call changes nothing in the sitting');
        $this->assertSame(1, DB::table('competency_assessment_attempt')->count(), 'one attempt');

        // after the deadline Start still answers (the page then offers Submit only)
        $this->clockAt('2026-12-23 10:45:00');
        [$overCode, $over] = $this->pressStart($c['token']);
        $this->assertSame(200, $overCode);
        $this->assertSame(0, $over['data']['seconds_remaining']);
        $this->assertSame('2026-12-23T10:30:00Z', $over['data']['deadline_at']);
    }

    public function test_start_writes_only_the_attempt_the_status_and_the_deadline(): void
    {
        $test = $this->timedTest();
        $c = $this->invited($test['blueprint']);
        $before = (array) $this->sittingById($c['sitting']);

        $this->clockAt('2026-12-23 10:01:00');
        $this->pressStart($c['token']);
        $after = (array) $this->sittingById($c['sitting']);

        $changed = array_keys(array_filter($after, fn ($value, $column) => $value != $before[$column], ARRAY_FILTER_USE_BOTH));
        sort($changed);

        $this->assertSame(['attempt_id', 'deadline_at', 'status', 'updated_at'], $changed, 'the link, the rule frozen on the sitting, the answers and the result are not touched');
        $this->assertSame($before['token_expires_at'], $after['token_expires_at'], 'the link is not lengthened by a start');
    }

    public function test_show_after_start_tells_the_real_start_not_the_day_of_the_invitation_and_counts_down(): void
    {
        $this->clockAt('2026-12-23 09:00:00');
        $test = $this->timedTest();
        $c = $this->invited($test['blueprint']);

        $this->clockAt('2026-12-23 10:00:00');
        $this->pressStart($c['token']);
        $this->clockAt('2026-12-23 10:12:30');

        [, $page] = $this->openPage($c['token']);

        $this->assertTrue($page['data']['started']);
        $this->assertSame('2026-12-23T10:00:00Z', $page['data']['started_at'], 'the real start, not the invitation at 09:00');
        $this->assertSame('2026-12-23 09:00:00', $this->sittingById($c['sitting'])->invited_at);
        $this->assertSame('2026-12-23T10:30:00Z', $page['data']['deadline_at']);
        $this->assertSame(1050, $page['data']['seconds_remaining']);
        $this->assertSame('2026-12-23T10:12:30Z', $page['data']['server_time'], 'the server\'s own now, for a browser with a wrong clock');

        $this->clockAt('2026-12-23 10:31:00');
        [$code, $over] = $this->openPage($c['token']);
        $this->assertSame(200, $code, 'the page still opens after the time: the candidate must be able to press Submit');
        $this->assertSame(0, $over['data']['seconds_remaining']);
    }

    // ── answers ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_answer_inside_the_time_and_the_grace_is_saved_and_one_after_it_is_refused_and_not_stored(): void
    {
        $test = $this->timedTest();
        [$q1, $q2, $q3, $q4] = $test['paper']['questions'];
        $c = $this->invited($test['blueprint']);
        $this->pressStart($c['token']);

        $this->clockAt('2026-12-23 10:10:00');
        $this->assertSame(200, $this->saveAnswer($c['token'], $q1, 'Wrong')[0]);
        $this->clockAt('2026-12-23 10:30:30');   // exactly the deadline plus the 30 seconds of grace
        $this->assertSame(200, $this->saveAnswer($c['token'], $q2)[0], 'the grace is real: the browser\'s own auto-save at zero needs a round trip');
        $this->assertSame(2, $this->storedAnswers($c['sitting']));

        $this->clockAt('2026-12-23 10:30:31');
        [$code, $refused] = $this->saveAnswer($c['token'], $q3);

        $this->assertSame(409, $code);
        $this->assertSame(['status' => 0, 'reason' => 'time_over', 'message' => 'The time for this test is over. Press Submit to finish.'], $refused);
        $this->assertSame(2, $this->storedAnswers($c['sitting']), 'the late answer was NOT stored');

        // nor can an answer given earlier be changed after the time
        [$changeCode] = $this->saveAnswer($c['token'], $q1, 'Right');
        $this->assertSame(409, $changeCode);
        $this->assertSame('Wrong', DB::table('competency_assessment_response')->where('question_id', $q1)->where('user_id', $c['sitting'])->value('selected_option'));

        // the refusal is in plain words and the same for the 4th question
        $this->assertSame(409, $this->saveAnswer($c['token'], $q4)[0]);
    }

    public function test_a_timed_test_that_was_never_started_is_started_by_its_first_saved_answer(): void
    {
        $test = $this->timedTest();
        [$q1, $q2] = $test['paper']['questions'];
        $c = $this->invited($test['blueprint']);

        $this->clockAt('2026-12-23 10:07:00');
        [$code, $saved] = $this->saveAnswer($c['token'], $q1);

        $this->assertSame(200, $code);
        $this->assertSame(1, $saved['status']);
        $this->assertSame((int) $this->sittingById($c['sitting'])->attempt_id, $saved['attempt_id']);

        $row = $this->sittingById($c['sitting']);
        $this->assertSame('started', $row->status);
        $this->assertSame('2026-12-23 10:07:00', $this->attemptOf($c['sitting'])->started_at, 'the real start is the first answer');
        $this->assertSame('2026-12-23 10:37:00', $row->deadline_at, 'written exactly as Start writes it');

        // a second answer, and a Start of a page that is now loaded, change nothing
        $this->clockAt('2026-12-23 10:09:00');
        $this->saveAnswer($c['token'], $q2);
        [, $started] = $this->pressStart($c['token']);
        $this->assertSame('2026-12-23 10:37:00', $this->sittingById($c['sitting'])->deadline_at);
        $this->assertSame('2026-12-23T10:07:00Z', $started['data']['started_at']);
        $this->assertSame(1, DB::table('competency_assessment_attempt')->count());

        // and its answers after the deadline are refused like any other's
        $this->clockAt('2026-12-23 10:38:00');
        $this->assertSame(409, $this->saveAnswer($c['token'], $q2)[0]);
    }

    public function test_an_untimed_test_behaves_exactly_as_it_always_did(): void
    {
        $test = $this->timedTest(['time_limit_minutes' => null]);
        [$q1, $q2] = $test['paper']['questions'];
        $started = $this->invited($test['blueprint']);
        $unstarted = $this->invited($test['blueprint']);

        $this->assertNull($this->sittingById($started['sitting'])->time_limit_minutes);

        // an untimed test has no clock to protect: its paper comes with the page, started or not
        [, $unstartedPage] = $this->openPage($unstarted['token']);
        $this->assertFalse($unstartedPage['data']['started']);
        $this->assertCount(4, $unstartedPage['data']['questions']);
        $this->assertSame(4, $unstartedPage['data']['question_count']);

        // Start opens the attempt and nothing more: no deadline, no seconds
        [$code, $answer] = $this->pressStart($started['token']);
        $this->assertSame(200, $code);
        $this->assertTrue($answer['data']['started']);
        $this->assertSame('2026-12-23T10:00:00Z', $answer['data']['started_at']);
        $this->assertNull($answer['data']['deadline_at']);
        $this->assertNull($answer['data']['seconds_remaining']);
        $this->assertNull($this->sittingById($started['sitting'])->deadline_at);
        $this->assertSame('started', $this->sittingById($started['sitting'])->status);

        // the page says there is no limit
        $this->assertNull($this->openPage($started['token'])[1]['data']['time_limit_minutes']);

        // days later, answers are still taken; Submit too
        $this->clockAt('2026-12-26 10:00:00');
        $this->assertSame(200, $this->saveAnswer($started['token'], $q1)[0]);
        $this->assertSame(200, $this->pressSubmit($started['token'])[0]);

        // a test nobody pressed Start on: its first answer starts the attempt and there is still no deadline
        $this->assertSame(200, $this->saveAnswer($unstarted['token'], $q2)[0]);
        $this->assertSame('started', $this->sittingById($unstarted['sitting'])->status);
        $this->assertNotNull($this->attemptOf($unstarted['sitting']));
        $this->assertNull($this->sittingById($unstarted['sitting'])->deadline_at);
        $this->clockAt('2026-12-29 10:00:00');
        $this->assertSame(200, $this->saveAnswer($unstarted['token'], $q2, 'Wrong')[0], 'no limit, never "over"');
    }

    public function test_two_candidates_of_one_test_have_a_clock_each(): void
    {
        $test = $this->timedTest();
        $q = $test['paper']['questions'][0];
        $a = $this->invited($test['blueprint']);
        $b = $this->invited($test['blueprint']);

        $this->pressStart($a['token']);
        $this->clockAt('2026-12-23 10:10:00');
        $this->pressStart($b['token']);

        $this->assertSame('2026-12-23 10:30:00', $this->sittingById($a['sitting'])->deadline_at);
        $this->assertSame('2026-12-23 10:40:00', $this->sittingById($b['sitting'])->deadline_at);

        $this->clockAt('2026-12-23 10:35:00');
        $this->assertSame(409, $this->saveAnswer($a['token'], $q)[0], 'the first candidate is out of time');
        $this->assertSame(200, $this->saveAnswer($b['token'], $q)[0], 'the second still has five minutes');
    }

    // ── submit ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_submit_after_the_deadline_is_accepted_and_graded_on_what_was_saved_and_hr_sees_it_flagged(): void
    {
        $test = $this->timedTest();
        [$q1, $q2, $q3, $q4] = $test['paper']['questions'];
        $c = $this->invited($test['blueprint']);
        $this->pressStart($c['token']);

        $this->clockAt('2026-12-23 10:20:00');
        foreach ([$q1, $q2, $q3] as $question) {
            $this->saveAnswer($c['token'], $question);
        }

        // an hour after the start, thirty minutes after the deadline
        $this->clockAt('2026-12-23 11:00:00');
        $this->assertSame(409, $this->saveAnswer($c['token'], $q4)[0], 'the premise: the time is over');
        [$code, $submitted] = $this->pressSubmit($c['token']);

        $this->assertSame(200, $code, 'Submit is ALWAYS taken');
        $this->assertSame(1, $submitted['status']);
        $row = $this->sittingById($c['sitting']);
        $this->assertSame('graded', $row->status);
        $this->assertEquals(75, $row->percent, 'what was saved before the time ran out counts: 3 of 4');
        $this->assertSame(1, (int) $row->qualified);
        $this->assertSame('2026-12-23 11:00:00', $row->submitted_at);

        $round = $this->pack($c['application'])['assessment']['rounds'][0];
        $this->assertContains('timed_out', $round['flags']);
        $this->assertSame(3600, $round['time_taken_s']);
        $this->assertSame(1800, $round['overtime_s'], 'thirty minutes over the deadline');
    }

    public function test_a_submit_inside_the_grace_is_not_flagged_and_a_submit_with_no_start_at_all_is_taken(): void
    {
        $test = $this->timedTest();
        $q = $test['paper']['questions'][0];
        $onTime = $this->invited($test['blueprint']);
        $never = $this->invited($test['blueprint']);

        $this->pressStart($onTime['token']);
        $this->saveAnswer($onTime['token'], $q);
        $this->clockAt('2026-12-23 10:30:20');
        $this->assertSame(200, $this->pressSubmit($onTime['token'])[0]);
        $this->assertNotContains('timed_out', $this->pack($onTime['application'])['assessment']['rounds'][0]['flags'], 'twenty seconds after the deadline is inside the grace');

        $this->assertSame(200, $this->pressSubmit($never['token'])[0], 'a candidate who presses Submit without ever pressing Start is not refused');
        $this->assertSame('graded', $this->sittingById($never['sitting'])->status);
    }

    // ── a dead link is answered the same everywhere ─────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: int, 1: array<string, mixed>}> */
    private function everyRoute(string $token, int $question = 1): array
    {
        return [
            'show' => $this->openPage($token),
            'start' => $this->pressStart($token),
            'answer' => $this->saveAnswer($token, $question),
            'signal' => $this->sendSignal($token, ['type' => 'left_page']),
            'submit' => $this->pressSubmit($token),
        ];
    }

    private function assertDead(array $answers, string $reason, string $message): void
    {
        foreach ($answers as $route => [$code, $body]) {
            $this->assertSame(410, $code, $route);
            $this->assertSame(['status' => 0, 'message' => $message, 'reason' => $reason], $body, $route . ': the same words and the same shape as the page');
        }
    }

    public function test_an_unknown_link_is_the_same_410_from_every_route_and_a_malformed_one_is_a_404_from_every_route(): void
    {
        $this->assertDead($this->everyRoute(str_repeat('z', 64)), 'not_found', 'This assessment link is not valid.');

        foreach ($this->everyRoute('short') as $route => [$code]) {
            $this->assertSame(404, $code, $route . ': not a link at all');
        }
    }

    public function test_a_used_link_and_an_expired_one_and_a_replaced_one_and_a_closed_one_are_the_same_from_every_route(): void
    {
        $test = $this->timedTest();
        $q = $test['paper']['questions'][0];

        // used: handed in
        $used = $this->invited($test['blueprint']);
        $this->pressStart($used['token']);
        $this->assertSame(200, $this->pressSubmit($used['token'])[0]);
        $this->assertDead($this->everyRoute($used['token'], $q), 'used', 'This assessment link has already been used.');

        // expired: the link ran out before it was started
        $expired = $this->invited($test['blueprint']);
        DB::table('talent_candidate_assessments')->where('id', $expired['sitting'])->update(['token_expires_at' => '2026-12-22 10:00:00']);
        $this->assertDead($this->everyRoute($expired['token'], $q), 'expired', 'This assessment link has expired. Ask the hiring team for a new one.');
        $this->assertNull($this->sittingById($expired['sitting'])->attempt_id, 'a dead link starts nothing');
        $this->assertNull($this->sittingById($expired['sitting'])->deadline_at);

        // replaced by a retake: a running test whose link a retake killed
        $replaced = $this->invited($test['blueprint']);
        $this->pressStart($replaced['token']);
        DB::table('talent_candidate_assessments')->where('id', $replaced['sitting'])->update(['superseded_at' => '2026-12-23 10:00:00']);
        $this->assertDead($this->everyRoute($replaced['token'], $q), 'used', 'This assessment link has already been used.');

        // closed: the application was deleted, and (another candidate) the requisition was
        $gone = $this->invited($test['blueprint']);
        DB::table('talent_job_applications')->where('id', $gone['application'])->update(['deleted_at' => '2026-12-23 10:00:00']);
        $this->assertDead($this->everyRoute($gone['token'], $q), 'closed', 'This assessment is no longer open.');
        $this->assertNull($this->sittingById($gone['sitting'])->attempt_id);

        $noJob = $this->invited($test['blueprint']);
        $job = (int) DB::table('talent_job_applications')->where('id', $noJob['application'])->value('job_id');
        DB::table('talent_job_postings')->where('id', $job)->update(['deleted_at' => '2026-12-23 10:00:00']);
        $this->assertDead($this->everyRoute($noJob['token'], $q), 'closed', 'This assessment is no longer open.');
    }

    // ── the routes themselves ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_two_new_routes_are_public_and_need_no_token_or_login(): void
    {
        foreach (['candidate-assessment/{token}/start', 'candidate-assessment/{token}/signal'] as $uri) {
            $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/' . $uri);

            $this->assertNotNull($route, $uri);
            $this->assertSame(['POST'], array_values(array_diff($route->methods(), ['HEAD'])));
            $middleware = array_filter($route->gatherMiddleware(), 'is_string');
            $this->assertEmpty(array_filter($middleware, fn (string $m) => str_starts_with($m, 'api.token') || str_starts_with($m, 'profile') || str_starts_with($m, 'auth')), $uri . ': the link is the authority, as for the three routes beside it');
            $this->assertSame('[A-Za-z0-9]{64}', $route->wheres['token'] ?? null, $uri . ': only a 64-character link reaches it');
        }

        // and a call with no credentials at all works (every call of these tests carries none)
        $test = $this->timedTest();
        $c = $this->invited($test['blueprint']);
        $this->assertSame(200, $this->pressStart($c['token'])[0]);
        $this->assertSame(200, $this->sendSignal($c['token'], ['type' => 'pasted'])[0]);
    }

    public function test_each_of_the_five_routes_of_a_candidate_has_a_bucket_of_its_own(): void
    {
        $test = $this->timedTest();
        $c = $this->invited($test['blueprint']);
        $this->flushHeaders();
        $this->forgetThrottles();

        // the 21st Start in a minute is refused (20 a minute); nothing else of the candidate's is
        for ($i = 1; $i <= 20; $i++) {
            $this->assertSame(200, $this->json('POST', '/api/candidate-assessment/' . $c['token'] . '/start')->getStatusCode(), 'start ' . $i);
        }
        $this->assertSame(429, $this->json('POST', '/api/candidate-assessment/' . $c['token'] . '/start')->getStatusCode(), 'the 21st start');
        $this->assertSame(200, $this->json('GET', '/api/candidate-assessment/' . $c['token'])->getStatusCode(), 'the page has its own bucket');
        $this->assertSame(200, $this->json('POST', '/api/candidate-assessment/' . $c['token'] . '/signal', ['type' => 'left_page'])->getStatusCode(), 'the hints have theirs');
        $this->assertSame(200, $this->json('POST', '/api/candidate-assessment/' . $c['token'] . '/answer', ['question_id' => $test['paper']['questions'][0], 'selected_option' => 'Right'])->getStatusCode(), 'and the autosave');

        // the hints: 60 a minute, and a refused signal does not touch the page or the submit
        $this->forgetThrottles();
        for ($i = 1; $i <= 60; $i++) {
            $this->assertSame(200, $this->json('POST', '/api/candidate-assessment/' . $c['token'] . '/signal', ['type' => 'left_page'])->getStatusCode(), 'signal ' . $i);
        }
        $this->assertSame(429, $this->json('POST', '/api/candidate-assessment/' . $c['token'] . '/signal', ['type' => 'left_page'])->getStatusCode(), 'the 61st signal');
        $this->assertSame(200, $this->json('POST', '/api/candidate-assessment/' . $c['token'] . '/start')->getStatusCode(), 'Start is a bucket of its own');
        $this->assertSame(200, $this->json('GET', '/api/candidate-assessment/' . $c['token'])->getStatusCode());
        $this->assertSame(200, $this->json('POST', '/api/candidate-assessment/' . $c['token'] . '/submit')->getStatusCode(), 'and a candidate can always hand in');
    }

    // ── a test that was running before the server timer existed ───────────────────────────────────────────────────────────────

    public function test_a_test_that_was_already_running_before_the_server_timer_is_never_timed_or_shut(): void
    {
        $test = $this->timedTest();
        $q = $test['paper']['questions'][0];
        $token = str_repeat('a', 64);

        // started yesterday under the old rules: an attempt that began long ago, a limit frozen on the sitting, no deadline
        $sitting = $this->handMadeSitting($test['blueprint'], $test['paper']['test'], ['token_hash' => hash('sha256', $token), 'token_expires_at' => '2026-12-30 10:00:00', 'attempt_id' => null]);
        $this->handMadeAttempt($sitting, '2026-12-22 10:00:00');

        [, $page] = $this->openPage($token);
        $this->assertTrue($page['data']['started']);
        $this->assertCount(4, $page['data']['questions'], 'a test that is running keeps its paper');
        $this->assertSame('2026-12-22T10:00:00Z', $page['data']['started_at']);
        $this->assertNull($page['data']['deadline_at'], 'nobody gives a deadline to a test that began under the old rules');
        $this->assertNull($page['data']['seconds_remaining']);

        [, $started] = $this->pressStart($token);
        $this->assertTrue($started['data']['started']);
        $this->assertSame('2026-12-22T10:00:00Z', $started['data']['started_at']);
        $this->assertNull($started['data']['deadline_at']);
        $this->assertNull($this->sittingById($sitting)->deadline_at, 'and Start does not write one');

        $this->assertSame(200, $this->saveAnswer($token, $q)[0], 'a day after it began, an answer is still taken');
        $this->assertNull($this->sittingById($sitting)->deadline_at);
        $this->assertSame(200, $this->pressSubmit($token)[0]);
    }

    // ── the HR pack, by the application it is about ───────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function pack(int $application): array
    {
        return app(\App\Services\Talent\CandidatePack::class)->for($application, self::HS_T, \App\Services\Talent\CandidatePack::HR);
    }

    public function test_the_clock_is_the_applications_and_not_the_databases(): void
    {
        // the application writes every time in UTC and the live database server runs in India time: nothing here may ask the database what time it is
        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $test = $this->timedTest();
        $c = $this->invited($test['blueprint']);
        $this->pressStart($c['token']);
        $this->saveAnswer($c['token'], $test['paper']['questions'][0]);
        $this->sendSignal($c['token'], ['type' => 'left_page']);
        $this->pressSubmit($c['token']);

        $this->assertNotEmpty($statements);
        $this->assertSame([], array_values(array_filter($statements, fn (string $sql): bool => (bool) preg_match('/\b(now|current_timestamp|curdate|sysdate|utc_timestamp|datetime\(\s*\'now\'|date_add|timestampdiff)\b/i', $sql))), 'no statement reads the database\'s clock');
        $this->assertSame(self::NOW, Carbon::getTestNow()->toDateTimeString(), 'the premise: the test froze the application\'s clock');
    }
}
