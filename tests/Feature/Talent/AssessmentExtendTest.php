<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\CandidatePack;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAssessmentTimerWorld;
use Tests\TestCase;

/**
 * "GIVE MORE TIME": `POST /api/talent/assessment/sittings/{id}/extend` (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b).
 *
 * HR moves the deadline of a test that is running (or ran out and was not handed in) LATER, from the later of now and the old deadline, by 5 to 240 minutes, with a reason. When that would end after the
 * candidate's link does, the link is lengthened to the new deadline plus the 30 seconds of grace. One audited line says who gave how many minutes to which sitting and why, with no name of the candidate.
 * It is refused (409) for a test that was handed in, replaced by a retake, has no limit or has not started; another organisation's sitting is a 404; an employee is a 403; a bad body is a 422.
 *
 * Every number is read off by hand: the clock is frozen at 2026-12-23 10:00:00 UTC and moved with clockAt(); a test has a limit of 30 minutes and a link that works for 7 days.
 */
class AssessmentExtendTest extends TestCase
{
    use BuildsAssessmentTimerWorld;

    private const TYPE = 'recruitment.assessment_time_extended';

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

    /** A candidate whose 30-minute test started at 10:00. @return array{application: int, sitting: int, token: string, url: string} */
    private function running(?array $test = null): array
    {
        $test ??= $this->timedTest();
        $c = $this->invited($test['blueprint']);
        $this->pressStart($c['token']);

        return $c;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function extend(int $sitting, array $body = ['minutes' => 15, 'reason' => 'The connection dropped'], ?int $as = null): array
    {
        return $this->asStaff($as ?? $this->hr, 'POST', '/api/talent/assessment/sittings/' . $sitting . '/extend', $body);
    }

    private function eventCount(): int
    {
        return DB::table('g2g_event')->count();
    }

    // ── the deadline ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_moves_the_deadline_later_from_the_old_deadline_while_the_test_is_still_running(): void
    {
        $c = $this->running();
        $this->clockAt('2026-12-23 10:10:00');

        [$code, $answer] = $this->extend($c['sitting'], ['minutes' => 15, 'reason' => 'The connection dropped']);

        $this->assertSame(200, $code, json_encode($answer));
        $this->assertSame(1, $answer['status']);
        $this->assertSame('The candidate now has 15 more minutes.', $answer['message']);
        $this->assertSame(['deadline_at' => '2026-12-23T10:45:00Z', 'token_expires_at' => '2026-12-30T10:00:00Z'], $answer['data'], 'the old deadline (10:30) plus fifteen minutes; the link already outlasts it');

        $row = $this->sittingById($c['sitting']);
        $this->assertSame('2026-12-23 10:45:00', $row->deadline_at);
        $this->assertSame('2026-12-30 10:00:00', $row->token_expires_at, 'a link that already outlasts the test is left as it is');
        $this->assertSame($this->hr, (int) $row->updated_by);
        $this->assertSame('started', $row->status);

        // the candidate's page says so
        [, $page] = $this->openPage($c['token']);
        $this->assertSame('2026-12-23T10:45:00Z', $page['data']['deadline_at']);
        $this->assertSame(2100, $page['data']['seconds_remaining'], '35 minutes from 10:10');

        // a second extension adds to the first
        [, $second] = $this->extend($c['sitting'], ['minutes' => 10, 'reason' => 'Still not loaded']);
        $this->assertSame('2026-12-23T10:55:00Z', $second['data']['deadline_at']);
    }

    public function test_when_the_time_has_run_out_it_counts_from_now(): void
    {
        $test = $this->timedTest();
        $q = $test['paper']['questions'][0];
        $c = $this->running($test);

        $this->clockAt('2026-12-23 11:00:00');   // half an hour after the deadline
        $this->assertSame(409, $this->saveAnswer($c['token'], $q)[0], 'the premise: out of time');

        [$code, $answer] = $this->extend($c['sitting'], ['minutes' => 20, 'reason' => 'Power cut at their end']);

        $this->assertSame(200, $code);
        $this->assertSame('2026-12-23T11:20:00Z', $answer['data']['deadline_at'], 'from now, not from 10:30: the later of the two');
        $this->assertSame(1200, $this->openPage($c['token'])[1]['data']['seconds_remaining']);

        $this->clockAt('2026-12-23 11:10:00');
        $this->assertSame(200, $this->saveAnswer($c['token'], $q)[0], 'the candidate can answer again');
        $this->clockAt('2026-12-23 11:20:31');
        $this->assertSame(409, $this->saveAnswer($c['token'], $q)[0], 'and the new deadline holds like the old one did');
    }

    public function test_the_shortest_and_the_longest_extension_are_taken(): void
    {
        $c = $this->running();

        [$five, $a] = $this->extend($c['sitting'], ['minutes' => 5, 'reason' => 'A moment']);
        [$most, $b] = $this->extend($c['sitting'], ['minutes' => 240, 'reason' => 'A long outage']);

        $this->assertSame([200, 200], [$five, $most]);
        $this->assertSame('2026-12-23T10:35:00Z', $a['data']['deadline_at']);
        $this->assertSame('2026-12-23T14:35:00Z', $b['data']['deadline_at']);
    }

    // ── the link ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_link_that_would_end_before_the_new_deadline_is_lengthened_by_the_grace_and_one_that_never_ends_stays_so(): void
    {
        $test = $this->timedTest();
        $c = $this->running($test);
        DB::table('talent_candidate_assessments')->where('id', $c['sitting'])->update(['token_expires_at' => '2026-12-23 10:20:00']);
        $this->clockAt('2026-12-23 10:10:00');

        [, $answer] = $this->extend($c['sitting']);

        $this->assertSame('2026-12-23T10:45:00Z', $answer['data']['deadline_at']);
        $this->assertSame('2026-12-23T10:45:30Z', $answer['data']['token_expires_at'], 'the link outlives the test by the grace, so a candidate who is given until 10:45 can still press Submit at 10:45 and a moment');
        $this->assertSame('2026-12-23 10:45:30', $this->sittingById($c['sitting'])->token_expires_at);

        // and the page opens for that candidate until then
        $this->clockAt('2026-12-23 10:45:20');
        $this->assertSame(200, $this->pressSubmit($c['token'])[0]);

        // a link with no end at all stays without one
        $forever = $this->running($test);
        DB::table('talent_candidate_assessments')->where('id', $forever['sitting'])->update(['token_expires_at' => null]);
        $this->clockAt('2026-12-23 10:10:00');
        [, $none] = $this->extend($forever['sitting']);
        $this->assertNull($none['data']['token_expires_at']);
        $this->assertNull($this->sittingById($forever['sitting'])->token_expires_at);
    }

    // ── what is refused ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_test_that_was_handed_in_is_refused_with_409_and_nothing_changes(): void
    {
        $test = $this->timedTest();
        $c = $this->running($test);
        $this->pressSubmit($c['token']);
        $row = (array) $this->sittingById($c['sitting']);
        $events = $this->eventCount();

        [$code, $answer] = $this->extend($c['sitting']);

        $this->assertSame(409, $code);
        $this->assertSame('already_submitted', $answer['reason']);
        $this->assertSame('The candidate has already handed this test in, so there is no time to give.', $answer['message']);
        $this->assertSame($row, (array) $this->sittingById($c['sitting']));
        $this->assertSame($events, $this->eventCount(), 'a refusal writes no audit line');

        // one that is waiting for a person to mark (submitted, not graded) is handed in too
        $waiting = $this->running($test);
        DB::table('talent_candidate_assessments')->where('id', $waiting['sitting'])->update(['status' => 'submitted', 'submitted_at' => '2026-12-23 10:05:00']);
        $this->assertSame('already_submitted', $this->extend($waiting['sitting'])[1]['reason']);
    }

    public function test_a_test_replaced_by_a_retake_a_test_with_no_limit_and_a_test_not_started_are_refused_each_in_its_own_words(): void
    {
        $timed = $this->timedTest();
        $untimed = $this->timedTest(['time_limit_minutes' => null], 2);

        $replaced = $this->running($timed);
        DB::table('talent_candidate_assessments')->where('id', $replaced['sitting'])->update(['superseded_at' => '2026-12-23 10:00:00']);
        [$code, $answer] = $this->extend($replaced['sitting']);
        $this->assertSame([409, 'replaced', 'This attempt was replaced by a retake, so it cannot be given more time.'], [$code, $answer['reason'], $answer['message']]);

        $noLimit = $this->invited($untimed['blueprint']);
        $this->pressStart($noLimit['token']);
        [$code, $answer] = $this->extend($noLimit['sitting']);
        $this->assertSame([409, 'no_time_limit', 'This test has no time limit, so there is nothing to extend.'], [$code, $answer['reason'], $answer['message']]);

        $notStarted = $this->invited($timed['blueprint']);
        [$code, $answer] = $this->extend($notStarted['sitting']);
        $this->assertSame([409, 'not_started'], [$code, $answer['reason']]);
        $this->assertSame('The candidate has not started this test yet, so the time has not begun to run. If their link has run out, send a new one.', $answer['message']);
        $this->assertNull($this->sittingById($notStarted['sitting'])->deadline_at, 'a clock that has not started is not given a deadline');

        // a test that began before the server timer existed was never timed: nothing to extend
        $old = $this->handMadeSitting($timed['blueprint'], $timed['paper']['test'], ['round_no' => null, 'attempt_no' => 1, 'time_limit_minutes' => null, 'pass_percent' => null, 'weight' => null]);
        $this->assertSame([409, 'no_time_limit'], [$this->extend($old)[0], $this->extend($old)[1]['reason']]);

        // and none of the four wrote an audit line
        $this->assertSame(0, DB::table('g2g_event')->where('type', self::TYPE)->count());
    }

    public function test_a_test_that_is_timed_and_running_but_has_no_deadline_yet_is_given_one_from_now(): void
    {
        $test = $this->timedTest();
        $sitting = $this->handMadeSitting($test['blueprint'], $test['paper']['test']);   // started, a limit frozen on it, no deadline written
        $this->handMadeAttempt($sitting, '2026-12-22 10:00:00');

        [$code, $answer] = $this->extend($sitting, ['minutes' => 30, 'reason' => 'Started before the timer']);

        $this->assertSame(200, $code);
        $this->assertSame('2026-12-23T10:30:00Z', $answer['data']['deadline_at'], 'there is no old deadline: from now');
    }

    // ── who may ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_employee_is_403_nobody_signed_in_is_401_and_another_organisations_sitting_is_a_404(): void
    {
        $c = $this->running();
        $before = (array) $this->sittingById($c['sitting']);
        $employee = $this->hsPerson('Eva', 17);
        $stranger = $this->hsPerson('Otto', 22, self::HS_T2);

        $this->assertSame(403, $this->extend($c['sitting'], ['minutes' => 15, 'reason' => 'x'], $employee)[0]);

        $this->flushHeaders();
        $this->assertSame(401, $this->json('POST', '/api/talent/assessment/sittings/' . $c['sitting'] . '/extend', ['minutes' => 15, 'reason' => 'x'])->getStatusCode());

        [$code, $answer] = $this->extend($c['sitting'], ['minutes' => 15, 'reason' => 'x'], $stranger);
        $this->assertSame(404, $code, 'the same answer as a sitting that is not there: a 403 would say it exists');
        $this->assertSame('That test result was not found.', $answer['message']);
        $this->assertSame(404, $this->extend(987654)[0]);

        $this->assertSame($before, (array) $this->sittingById($c['sitting']), 'none of them changed anything');
        $this->assertSame(0, DB::table('g2g_event')->where('type', self::TYPE)->count());

        // the three people who may: recruiter, HR manager, administrator
        foreach ([22, 19, 20] as $profile) {
            $this->assertSame(200, $this->extend($c['sitting'], ['minutes' => 5, 'reason' => 'Role ' . $profile], $this->hsPerson('Person' . $profile, $profile))[0], 'profile ' . $profile);
        }
    }

    public function test_a_bad_body_is_422_in_plain_words_and_changes_nothing(): void
    {
        $c = $this->running();
        $before = (array) $this->sittingById($c['sitting']);

        foreach ([
            'four minutes' => [['minutes' => 4, 'reason' => 'x'], 'Give at least 5 minutes.'],
            'too many minutes' => [['minutes' => 241, 'reason' => 'x'], 'Give at most 240 minutes at a time.'],
            'minutes in words' => [['minutes' => 'ten', 'reason' => 'x'], 'Give a whole number of minutes, from 5 to 240.'],
            'a fraction of a minute' => [['minutes' => 12.5, 'reason' => 'x'], 'Give a whole number of minutes, from 5 to 240.'],
            'no minutes' => [['reason' => 'x'], 'Say how many minutes to give.'],
            'no reason' => [['minutes' => 15], 'Say why more time is being given.'],
            'a blank reason' => [['minutes' => 15, 'reason' => '   '], 'Say why more time is being given.'],
            'a reason over 200 characters' => [['minutes' => 15, 'reason' => str_repeat('a', 201)], 'Keep the reason to 200 characters.'],
        ] as $why => [$body, $message]) {
            [$code, $answer] = $this->extend($c['sitting'], $body);

            $this->assertSame(422, $code, $why);
            $this->assertSame(['status' => 0, 'message' => $message], $answer, $why);
        }

        $this->assertSame(200, $this->extend($c['sitting'], ['minutes' => 15, 'reason' => str_repeat('a', 200)])[0], 'exactly 200 characters is fine');
        $this->assertNotSame($before, (array) $this->sittingById($c['sitting']));
    }

    // ── the audit line ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_typed_line_says_who_which_sitting_how_many_minutes_and_why_and_never_the_candidates_name(): void
    {
        $c = $this->running();
        $name = DB::table('talent_job_applications')->where('id', $c['application'])->first(['first_name', 'last_name', 'email']);
        $this->clockAt('2026-12-23 10:10:00');
        $events = $this->eventCount();

        $this->assertSame(200, $this->extend($c['sitting'], ['minutes' => 15, 'reason' => 'The connection dropped'])[0]);

        $this->assertSame($events + 1, $this->eventCount(), 'ONE new line: the controller\'s own, and the floor stayed silent for a request that wrote its own');
        $line = DB::table('g2g_event')->where('type', self::TYPE)->get();
        $this->assertCount(1, $line);
        $event = $line->first();

        $this->assertSame('recruitment', $event->module);
        $this->assertSame($c['sitting'], (int) $event->entity_id, 'the sitting is the record');
        $this->assertSame($this->hr, (int) $event->actor_id, 'who gave it');
        $this->assertStringContainsString('gave a candidate 15 more minutes on Test 1: The connection dropped', (string) $event->summary);
        $this->assertStringContainsString('Rita Tester', (string) $event->summary, 'the person who gave the time is named');

        $payload = json_decode((string) $event->payload, true);
        $with = $payload['with'] ?? $payload;
        $this->assertSame(15, $with['minutes']);
        $this->assertSame('The connection dropped', $with['reason']);
        $this->assertSame($c['sitting'], $with['sitting_id']);
        $this->assertSame('Test 1', $with['test']);

        // never the candidate: not the name, not the address, anywhere in the whole line
        $whole = json_encode($event);
        foreach ([$name->first_name, $name->last_name, $name->email] as $private) {
            $this->assertStringNotContainsString((string) $private, (string) $whole);
        }
    }

    // ── what HR then reads ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_after_an_extension_the_report_says_time_extended_and_a_submit_before_the_new_deadline_is_not_timed_out(): void
    {
        $test = $this->timedTest();
        $c = $this->running($test);

        $pack = fn () => app(CandidatePack::class)->for($c['application'], self::HS_T, CandidatePack::HR)['assessment']['rounds'][0];
        $this->assertNotContains('time_extended', $pack()['flags']);

        $this->clockAt('2026-12-23 10:25:00');
        $this->extend($c['sitting'], ['minutes' => 30, 'reason' => 'Their laptop restarted']);
        $this->assertContains('time_extended', $pack()['flags']);

        // handed in at 10:50: twenty minutes after the old deadline, ten before the new one
        foreach ($test['paper']['questions'] as $question) {
            $this->saveAnswer($c['token'], $question);
        }
        $this->clockAt('2026-12-23 10:50:00');
        $this->assertSame(200, $this->pressSubmit($c['token'])[0]);

        $round = $pack();
        $this->assertContains('time_extended', $round['flags']);
        $this->assertNotContains('timed_out', $round['flags'], 'in time, by the extended deadline');
        $this->assertSame(0, $round['overtime_s'], 'an extension does not read as overtime');
        $this->assertSame(3000, $round['time_taken_s'], '50 minutes from the real start');
    }

    // ── a host without the rounds ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_sitting_that_a_retake_made_in_the_meantime_is_the_one_that_counts_not_the_old_one(): void
    {
        $test = $this->timedTest();
        $first = $this->running($test);
        $this->pressSubmit($first['token']);

        // HR sends a retake: the first sitting is replaced and the new one is invited
        [$status] = $this->asStaff($this->hr, 'POST', '/api/talent/applications/' . $first['application'] . '/assessment/invite', ['blueprint_id' => $test['blueprint'], 'retake' => true]);
        $this->assertSame(200, $status);
        $second = (int) DB::table('talent_candidate_assessments')->where('application_id', $first['application'])->where('attempt_no', 2)->value('id');

        $this->assertSame('replaced', $this->extend($first['sitting'])[1]['reason'] ?? null, 'the old attempt is the record of that attempt');
        $this->assertSame('not_started', $this->extend($second)[1]['reason'] ?? null, 'the new one has not started');
    }
}
