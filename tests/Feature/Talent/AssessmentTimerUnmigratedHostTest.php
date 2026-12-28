<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\CandidatePack;
use App\Services\Talent\RoundSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsAssessmentTimerWorld;
use Tests\TestCase;

/**
 * THE TIMER ON A HOST THAT HAS NOT RUN THE MIGRATIONS (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b).
 *
 * The application is deployed before or after the files, on every host separately, so every reader and writer of the clock asks RoundSchema first. Two hosts are proved here:
 *
 *   HAS NEITHER FILE (the host live is today)       no deadline column, no counters. The candidate's page, Start, the autosave, the hints and Submit all answer as they ever did: Start opens the attempt and
 *                                                    keeps no deadline, an answer is never refused for time, a hint is answered 200 and counted nowhere, HR's pack and list show zeros.
 *   HAS THE ROUNDS BUT NOT THE COUNTERS             the clock works (deadline, refusal, grace); only the two counters are missing: a hint is answered 200 and counted nowhere, nothing else changes.
 *
 * The sweeper and the extension on such a host are in AssessmentSweepTest and AssessmentExtendTest.
 */
class AssessmentTimerUnmigratedHostTest extends TestCase
{
    use BuildsAssessmentTimerWorld;

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    // ── neither file ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_rounds_migration_opens_the_attempt_keeps_no_deadline_and_never_refuses(): void
    {
        $this->buildTimerWorld(false, false);

        $template = $this->assessmentTemplate(self::R_ACCOUNTANT);
        $application = $this->roundApplication();
        [$status, $invite] = $this->asStaff($this->hr, 'POST', '/api/talent/applications/' . $application . '/assessment/invite');
        $this->assertSame(200, $status, json_encode($invite));
        $token = $this->tokenOf($invite);
        $testId = (int) DB::table('talent_candidate_assessments')->where('application_id', $application)->value('test_id');
        $question = (int) DB::table('competency_assessment_question')->where('test_id', $testId)->value('id');
        DB::table('competency_assessment_test')->where('id', $testId)->update(['time_limit_minutes' => 30]);

        $this->assertFalse(RoundSchema::sittings(), 'the premise: no rounds columns');
        $this->assertFalse(RoundSchema::integrity(), 'the premise: no counters');
        $this->assertFalse(Schema::hasColumn('talent_candidate_assessments', 'deadline_at'));
        $this->assertSame($template, (int) DB::table('talent_candidate_assessments')->where('application_id', $application)->value('blueprint_id'));

        [$code, $page] = $this->openPage($token);
        $this->assertSame(200, $code);
        $this->assertFalse($page['data']['started']);
        $this->assertNull($page['data']['started_at']);
        $this->assertSame(30, $page['data']['time_limit_minutes'], 'the paper\'s own limit, as ever');
        $this->assertNull($page['data']['deadline_at']);
        $this->assertNull($page['data']['seconds_remaining']);
        $this->assertNotSame([], $page['data']['questions'], 'a host that keeps no time has no clock to protect: the paper comes with the page, as ever');
        $this->assertSame(count($page['data']['questions']), $page['data']['question_count']);

        [$startCode, $started] = $this->pressStart($token);
        $this->assertSame(200, $startCode);
        $this->assertTrue($started['data']['started']);
        $this->assertSame('2026-12-23T10:00:00Z', $started['data']['started_at']);
        $this->assertNull($started['data']['deadline_at'], 'there is no column for a deadline on this host: no server timer');
        $this->assertNull($started['data']['seconds_remaining']);

        [, $page] = $this->openPage($token);
        $this->assertTrue($page['data']['started']);
        $this->assertSame('2026-12-23T10:00:00Z', $page['data']['started_at']);

        // a week later nothing is refused for time; a hint is answered and counted nowhere; Submit is taken
        $this->clockAt('2026-12-30 09:00:00');
        $this->assertSame(200, $this->saveAnswer($token, $question)[0]);
        [$signalCode, $signal] = $this->sendSignal($token, ['type' => 'left_page', 'count' => 3]);
        $this->assertSame([200, ['status' => 1]], [$signalCode, $signal]);
        $this->assertSame(200, $this->pressSubmit($token)[0]);
    }

    public function test_hr_sees_zeros_and_no_flags_on_a_host_without_either_file(): void
    {
        $this->buildTimerWorld(false, false);
        $this->assessmentTemplate(self::R_ACCOUNTANT);
        $application = $this->roundApplication();
        $this->asStaff($this->hr, 'POST', '/api/talent/applications/' . $application . '/assessment/invite');

        $round = app(CandidatePack::class)->for($application, self::HS_T, CandidatePack::HR)['assessment']['rounds'][0];
        $this->assertSame(['left_page' => 0, 'pasted' => 0], $round['integrity']);
        $this->assertSame([], array_values(array_intersect($round['flags'], ['left_page', 'pasted', 'timed_out', 'time_extended'])));

        [$status, $list] = $this->asStaff($this->hr, 'GET', '/api/talent/assessment/candidates');
        $this->assertSame(200, $status);
        $this->assertSame(['left_page' => 0, 'pasted' => 0], $list['data'][0]['integrity']);
        $this->assertNull($list['data'][0]['deadline_at']);
        $this->assertFalse($list['data'][0]['can_extend']);
    }

    // ── the rounds, but not the counters ──────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_that_has_the_rounds_but_not_the_counters_times_the_test_and_counts_nothing(): void
    {
        $this->buildTimerWorld(false, true);

        $this->assertTrue(RoundSchema::sittings());
        $this->assertFalse(RoundSchema::integrity());

        $test = $this->timedTest();
        $c = $this->invited($test['blueprint']);

        [, $started] = $this->pressStart($c['token']);
        $this->assertSame('2026-12-23T10:30:00Z', $started['data']['deadline_at'], 'the clock does not need the counters');

        // the hints are answered 200 and counted nowhere
        $this->assertSame([200, ['status' => 1]], $this->sendSignal($c['token'], ['type' => 'pasted']));
        $this->assertSame([200, ['status' => 1]], $this->sendSignal($c['token'], ['type' => 'left_page', 'count' => 20]));
        $this->assertFalse(Schema::hasColumn('talent_candidate_assessments', 'focus_losses'));

        // the time is enforced as ever
        $this->clockAt('2026-12-23 10:31:00');
        $this->assertSame(409, $this->saveAnswer($c['token'], $test['paper']['questions'][0])[0]);
        $this->assertSame(200, $this->pressSubmit($c['token'])[0]);

        $round = app(CandidatePack::class)->for($c['application'], self::HS_T, CandidatePack::HR)['assessment']['rounds'][0];
        $this->assertSame(['left_page' => 0, 'pasted' => 0], $round['integrity']);
        $this->assertContains('timed_out', $round['flags'], 'the late hand-in is flagged all the same');

        [, $list] = $this->asStaff($this->hr, 'GET', '/api/talent/assessment/candidates');
        $this->assertSame(['left_page' => 0, 'pasted' => 0], $list['data'][0]['integrity']);
        $this->assertSame('2026-12-23T10:30:00Z', $list['data'][0]['deadline_at']);
        $this->assertFalse($list['data'][0]['can_extend'], 'handed in: nothing to extend');
    }
}
