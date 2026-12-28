<?php

namespace Tests\Feature\Talent;

use App\Services\Competency\AssessmentScoringService;
use App\Services\Events\EventRecorder;
use App\Services\Talent\CandidateAssessmentService;
use App\Services\Talent\CandidatePack;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAssessmentTimerWorld;
use Tests\TestCase;

/**
 * THE SWEEPER OF TIMED TESTS NOBODY HANDED IN: `php artisan talent:assessment-sweep` (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b).
 *
 * A test a candidate STARTED, whose deadline passed more than 5 minutes ago and that was never handed in is handed in and decided exactly as the candidate's own Submit would be (AssessmentHandIn): the
 * answers saved before the deadline count, an answer that needs a person still waits for one, what follows a clear pass runs as for any hand-in, nobody is rejected, and NOTHING ELSE is written. It
 * never touches a test that was only invited, an untimed one, one that was running before the server timer existed, a replaced attempt, a removed one or one whose application is gone. It is
 * idempotent, one organisation's tests never reach another's, one failure does not stop the others, and `--dry-run` writes nothing and prints counts only.
 *
 * Every number is read off by hand: the clock is frozen at 2026-12-23 10:00:00 UTC and moved with clockAt(); a test has 4 questions of 5 marks, a pass mark of 60 percent and a limit of 30 minutes, so a
 * test started at 10:00 ends at 10:30 and the sweeper closes it from 10:35.
 */
class AssessmentSweepTest extends TestCase
{
    use BuildsAssessmentTimerWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTimerWorld();

        // nothing in this class can reach a language model: an answer that needs one waits for a person, exactly as on a host with no key
        $this->app->instance(AssessmentScoringService::class, $this->scoringService());
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /**
     * A candidate who started a test at `$startAt` and saved `$right` right answers (the first ones of the paper) a minute later; the clock is left a minute after that.
     *
     * @param  array{blueprint: int, paper: array{test: int, questions: list<int>}}  $test
     * @return array{application: int, sitting: int, token: string, url: string}
     */
    private function started(array $test, string $startAt = '2026-12-23 10:00:00', int $right = 3, ?int $hr = null, int $tenant = self::HS_T): array
    {
        $this->clockAt($startAt);
        $c = $this->invited($test['blueprint'], $hr, $tenant);
        $this->pressStart($c['token']);
        $this->secondsAfterNow(60);
        foreach (array_slice($test['paper']['questions'], 0, $right) as $question) {
            $this->saveAnswer($c['token'], $question);
        }

        return $c;
    }

    private function secondsAfterNow(int $seconds): void
    {
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::now()->addSeconds($seconds));
    }

    /** @return array{0: int, 1: string} the exit code and what the command printed */
    private function sweep(array $options = []): array
    {
        $code = Artisan::call('talent:assessment-sweep', $options);

        return [$code, Artisan::output()];
    }

    /** Everything the sweeper could write, as one snapshot: the sittings, the attempts, the answers, the applications and the events. */
    private function everything(): array
    {
        return [
            'sittings' => DB::table('talent_candidate_assessments')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'attempts' => DB::table('competency_assessment_attempt')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'responses' => DB::table('competency_assessment_response')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'applications' => DB::table('talent_job_applications')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'events' => DB::table('g2g_event')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    private function gradedEvents(): int
    {
        return DB::table('g2g_event')->where('type', 'candidate.assessment.graded')->count();
    }

    // ── what it closes ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_hands_in_and_decides_a_timed_out_sitting_on_the_answers_saved_before_the_deadline(): void
    {
        $test = $this->timedTest();
        $c = $this->started($test);   // 10:00 start, 3 of 4 right at 10:01
        $name = DB::table('talent_job_applications')->where('id', $c['application'])->first(['first_name', 'last_name', 'email']);

        $this->clockAt('2026-12-23 10:36:00');   // six minutes after the deadline
        [$code, $output] = $this->sweep();

        $this->assertSame(0, $code, $output);
        $row = $this->sittingById($c['sitting']);
        $this->assertSame('graded', $row->status);
        $this->assertEquals(75, $row->percent, '3 of 4: what was saved counts');
        $this->assertSame(1, (int) $row->qualified);
        $this->assertSame('2026-12-23 10:36:00', $row->submitted_at, 'handed in by the sweeper, now');
        $this->assertSame('2026-12-23 10:36:00', $row->token_used_at, 'the link is used up, as a Submit uses it up');
        $attempt = $this->attemptOf($c['sitting']);
        $this->assertSame('scored', $attempt->status, 'handed in and then scored by the decision, as after any Submit');
        $this->assertSame('2026-12-23 10:36:00', $attempt->submitted_at);
        $this->assertSame(3, DB::table('competency_assessment_response')->where('user_id', $c['sitting'])->where('scored_by', 'auto')->count(), 'the multiple-choice answers were marked by the key');
        $this->assertSame(1, $this->gradedEvents(), 'the decision event of any hand-in');

        $this->assertStringContainsString('organisation 6: 1 started test(s) are more than 5 minutes over their time; 1 closed (0 still waiting for a person to mark an answer)', $output);
        $this->assertStringContainsString('Done: 1 timed test(s) are past the line in 1 organisation(s); closed 1; failed 0.', $output);
        foreach ([$name->first_name, $name->last_name, $name->email] as $private) {
            $this->assertStringNotContainsString((string) $private, $output, 'counts and ids only: never a name or an address');
        }

        // the candidate who comes back finds the link used, like after any hand-in
        $this->assertSame('used', $this->openPage($c['token'])[1]['reason']);

        // and HR reads it for what it is
        $round = app(CandidatePack::class)->for($c['application'], self::HS_T, CandidatePack::HR)['assessment']['rounds'][0];
        $this->assertContains('timed_out', $round['flags']);
        $this->assertSame(360, $round['overtime_s']);
        $this->assertSame(2160, $round['time_taken_s']);
        $this->assertSame('graded', $round['state']);
    }

    public function test_a_test_five_minutes_late_to_the_second_is_closed_and_one_a_second_earlier_is_not(): void
    {
        $test = $this->timedTest();
        $c = $this->started($test);

        $this->clockAt('2026-12-23 10:34:59');
        [, $output] = $this->sweep();
        $this->assertSame('started', $this->sittingById($c['sitting'])->status, 'four minutes fifty-nine seconds after the deadline: not yet');
        $this->assertStringContainsString('closed 0; failed 0.', $output);

        $this->clockAt('2026-12-23 10:35:00');
        $this->sweep();
        $this->assertSame('graded', $this->sittingById($c['sitting'])->status, 'five minutes after the deadline: the line');
    }

    public function test_an_extension_moves_the_line_with_the_deadline(): void
    {
        $test = $this->timedTest();
        $c = $this->started($test);

        $this->clockAt('2026-12-23 10:20:00');
        $this->assertSame(200, $this->asStaff($this->hr, 'POST', '/api/talent/assessment/sittings/' . $c['sitting'] . '/extend', ['minutes' => 30, 'reason' => 'Their power went'])[0]);

        $this->clockAt('2026-12-23 10:40:00');   // ten minutes after the OLD deadline, twenty before the new one
        $this->sweep();
        $this->assertSame('started', $this->sittingById($c['sitting'])->status, 'the deadline is now 11:00');

        $this->clockAt('2026-12-23 11:05:00');
        $this->sweep();
        $this->assertSame('graded', $this->sittingById($c['sitting'])->status);
    }

    // ── what it never touches ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_never_touches_a_test_that_was_only_sent_an_untimed_one_one_from_before_the_timer_a_replaced_or_removed_one_or_one_whose_application_is_gone(): void
    {
        $timed = $this->timedTest();
        $untimed = $this->timedTest(['time_limit_minutes' => null], 2);
        $paper = $timed['paper']['test'];
        $past = '2026-12-23 09:00:00';

        // sent and never started, its link long dead
        $invited = $this->invited($timed['blueprint']);
        DB::table('talent_candidate_assessments')->where('id', $invited['sitting'])->update(['token_expires_at' => '2026-12-01 10:00:00']);

        // started, with no limit
        $noLimit = $this->invited($untimed['blueprint']);
        $this->pressStart($noLimit['token']);

        // from before the timer: started yesterday, no deadline
        $old = $this->handMadeSitting($timed['blueprint'], $paper);
        $this->handMadeAttempt($old, '2026-12-22 10:00:00');

        // each of these has a deadline that is long past; each is excluded for its own reason
        $states = [
            'replaced by a retake' => ['superseded_at' => '2026-12-23 09:30:00'],
            'removed' => ['deleted_at' => '2026-12-23 09:30:00'],
            'link already used' => ['token_used_at' => '2026-12-23 09:30:00'],
            'handed in' => ['status' => 'submitted', 'submitted_at' => '2026-12-23 09:30:00', 'token_used_at' => '2026-12-23 09:30:00'],
            'graded' => ['status' => 'graded', 'submitted_at' => '2026-12-23 09:30:00', 'token_used_at' => '2026-12-23 09:30:00', 'qualified' => 1, 'percent' => 80],
            'never started' => ['status' => 'invited'],
        ];
        foreach ($states as $why => $state) {
            $sitting = $this->handMadeSitting($timed['blueprint'], $paper, $state + ['deadline_at' => $past]);
            $this->handMadeAttempt($sitting, '2026-12-23 08:30:00');
        }

        // the application of one is deleted, the requisition of another
        $noApplication = $this->handMadeSitting($timed['blueprint'], $paper, ['deadline_at' => $past]);
        $this->handMadeAttempt($noApplication, '2026-12-23 08:30:00');
        DB::table('talent_job_applications')->where('id', DB::table('talent_candidate_assessments')->where('id', $noApplication)->value('application_id'))->update(['deleted_at' => '2026-12-23 09:00:00']);

        $noRequisition = $this->handMadeSitting($timed['blueprint'], $paper, ['deadline_at' => $past]);
        $this->handMadeAttempt($noRequisition, '2026-12-23 08:30:00');
        $job = $this->hsPosting('A requisition that was deleted');
        DB::table('talent_job_applications')->where('id', DB::table('talent_candidate_assessments')->where('id', $noRequisition)->value('application_id'))->update(['job_id' => $job]);
        DB::table('talent_job_postings')->where('id', $job)->update(['deleted_at' => '2026-12-23 09:00:00']);

        // one with no attempt at all (nothing to hand in)
        $this->handMadeSitting($timed['blueprint'], $paper, ['deadline_at' => $past]);

        // ... and ONE that is really late, so the run does work
        $late = $this->started($timed, '2026-12-23 07:00:00');

        $this->clockAt('2026-12-23 12:00:00');
        $before = $this->everything();
        [$code, $output] = $this->sweep();

        $this->assertSame(0, $code);
        $this->assertSame('graded', $this->sittingById($late['sitting'])->status, 'the control: the late one was closed');
        $this->assertStringContainsString('closed 1; failed 0.', $output, 'and only that one');

        $after = $this->everything();
        // (the late one passed clearly, so the rule sent it test 2: a sitting that was not there before the run)
        $known = array_column($before['sittings'], 'id');
        $untouched = fn (array $rows) => array_values(array_filter($rows, fn (array $row) => in_array($row['id'], $known, true) && (int) $row['id'] !== $late['sitting']));
        $this->assertSame($untouched($before['sittings']), $untouched($after['sittings']), 'every other sitting is exactly as it was');
        $this->assertSame('invited', $this->sittingById($invited['sitting'])->status);
        $this->assertSame('started', $this->sittingById($noLimit['sitting'])->status);
        $this->assertSame('started', $this->sittingById($old)->status);
    }

    // ── a run that writes nothing, a run that is limited, a run that is repeated ──────────────────────────────────────────────

    public function test_dry_run_writes_nothing_and_says_how_many_it_would_close_in_counts_only(): void
    {
        $test = $this->timedTest();
        $a = $this->started($test);
        $b = $this->started($test, '2026-12-23 10:10:00');
        $this->clockAt('2026-12-23 11:00:00');
        $before = $this->everything();

        [$code, $output] = $this->sweep(['--dry-run' => true]);

        $this->assertSame(0, $code);
        $this->assertSame($before, $this->everything(), 'not one column of one table moved');
        $this->assertStringStartsWith('DRY RUN on sqlite', $output);
        $this->assertStringContainsString('nothing is written', $output);
        $this->assertStringContainsString('organisation 6: 2 started test(s) are more than 5 minutes over their time; 2 would be closed', $output);
        $this->assertStringContainsString('Dry run: 2 timed test(s) are past the line in 1 organisation(s); that would be closed 2; failed 0.', $output);
        $this->assertStringNotContainsString('closed: test', $output, 'a dry run names no sitting');
        $this->assertSame(0, $this->gradedEvents());
        $this->assertSame('started', $this->sittingById($a['sitting'])->status);
        $this->assertSame('started', $this->sittingById($b['sitting'])->status);

        // and the real run afterwards still has everything to do
        [, $real] = $this->sweep();
        $this->assertStringContainsString('closed 2; failed 0.', $real);
    }

    public function test_it_is_idempotent_a_second_run_finds_nothing_and_decides_nothing_twice(): void
    {
        $test = $this->timedTest();
        $c = $this->started($test);
        $this->clockAt('2026-12-23 11:00:00');

        $this->sweep();
        $afterFirst = $this->everything();
        [$code, $output] = $this->sweep();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('Done: 0 timed test(s) are past the line in 0 organisation(s); closed 0; failed 0.', $output);
        $this->assertSame($afterFirst, $this->everything(), 'the second run changed nothing');
        $this->assertSame(1, $this->gradedEvents());
        $this->assertSame('graded', $this->sittingById($c['sitting'])->status);
    }

    public function test_limit_caps_one_run_the_oldest_deadline_first_and_the_next_run_finishes(): void
    {
        $test = $this->timedTest();
        $first = $this->started($test, '2026-12-23 08:00:00');
        $second = $this->started($test, '2026-12-23 08:10:00');
        $third = $this->started($test, '2026-12-23 08:20:00');
        $this->clockAt('2026-12-23 12:00:00');

        [, $none] = $this->sweep(['--limit' => '0']);
        $this->assertStringContainsString('closed 0; failed 0.', $none);
        $this->assertStringContainsString('(3 over this run\'s limit)', $none, 'it still counts what waits');
        $this->assertSame(['started', 'started', 'started'], array_map(fn (array $c) => $this->sittingById($c['sitting'])->status, [$first, $second, $third]));

        [, $two] = $this->sweep(['--limit' => '2']);
        $this->assertStringContainsString('closed 2; failed 0.', $two);
        $this->assertStringContainsString('(1 over this run\'s limit)', $two);
        $this->assertSame(['graded', 'graded', 'started'], array_map(fn (array $c) => $this->sittingById($c['sitting'])->status, [$first, $second, $third]), 'the oldest deadlines first');

        [, $rest] = $this->sweep(['--limit' => '2']);
        $this->assertStringContainsString('closed 1; failed 0.', $rest);
        $this->assertSame('graded', $this->sittingById($third['sitting'])->status);
    }

    // ── one organisation at a time ────────────────────────────────────────────────────────────────────────────────────────────

    public function test_tenant_limits_the_run_to_one_organisation_and_each_test_is_decided_inside_its_own(): void
    {
        $mine = $this->timedTest();
        $theirs = $this->timedTest([], 1, self::R_OTHER, self::HS_T2);
        $theirHr = $this->hsPerson('Olga', 22, self::HS_T2);

        $a = $this->started($mine);
        $b = $this->started($theirs, '2026-12-23 10:00:00', 3, $theirHr, self::HS_T2);
        $this->clockAt('2026-12-23 11:00:00');

        [, $output] = $this->sweep(['--tenant' => '6']);
        $this->assertSame('graded', $this->sittingById($a['sitting'])->status);
        $this->assertSame('started', $this->sittingById($b['sitting'])->status, 'another organisation\'s test is not touched by a run for this one');
        $this->assertStringContainsString('organisation 6:', $output);
        $this->assertStringNotContainsString('organisation 7:', $output);

        [, $other] = $this->sweep(['--tenant' => '7']);
        $this->assertSame('graded', $this->sittingById($b['sitting'])->status);
        $this->assertStringContainsString('organisation 7:', $other);

        // each decision was taken inside its own organisation
        $events = DB::table('g2g_event')->where('type', 'candidate.assessment.graded')->orderBy('id')->get(['sub_institute_id', 'entity_id']);
        $this->assertSame([[6, $a['application']], [7, $b['application']]], $events->map(fn ($e) => [(int) $e->sub_institute_id, (int) $e->entity_id])->all());
    }

    public function test_without_tenant_one_run_closes_every_organisations_late_tests(): void
    {
        $mine = $this->timedTest();
        $theirs = $this->timedTest([], 1, self::R_OTHER, self::HS_T2);
        $theirHr = $this->hsPerson('Olga', 22, self::HS_T2);
        $a = $this->started($mine);
        $b = $this->started($theirs, '2026-12-23 10:00:00', 3, $theirHr, self::HS_T2);
        $this->clockAt('2026-12-23 11:00:00');

        [, $output] = $this->sweep();

        $this->assertSame(['graded', 'graded'], [$this->sittingById($a['sitting'])->status, $this->sittingById($b['sitting'])->status]);
        $this->assertStringContainsString('organisation 6:', $output);
        $this->assertStringContainsString('organisation 7:', $output);
        $this->assertStringContainsString('closed 2; failed 0.', $output);
    }

    // ── a failure ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_failure_is_reported_and_does_not_stop_the_others(): void
    {
        config(['logging.default' => 'null']);   // the failure is reported to the log: not into a file of this tree

        $test = $this->timedTest();
        $broken = $this->started($test, '2026-12-23 08:00:00');
        $fine = $this->started($test, '2026-12-23 08:10:00');

        $this->app->instance(CandidateAssessmentService::class, new class(app(AssessmentScoringService::class), app(EventRecorder::class), $broken['sitting']) extends CandidateAssessmentService {
            public function __construct(AssessmentScoringService $scoring, EventRecorder $events, private int $failOn)
            {
                parent::__construct($scoring, $events);
            }

            public function finaliseAndShortlist(object $assessment, int $tenantId, ?int $actorId): array
            {
                if ((int) $assessment->id === $this->failOn) {
                    throw new \RuntimeException('The decision broke for this one');
                }

                return parent::finaliseAndShortlist($assessment, $tenantId, $actorId);
            }
        });
        $this->clockAt('2026-12-23 12:00:00');

        [$code, $output] = $this->sweep();

        $this->assertSame(1, $code, 'a failure is a failed run');
        $this->assertSame('graded', $this->sittingById($fine['sitting'])->status, 'the others are still done');
        $this->assertStringContainsString('test ' . $broken['sitting'] . ': could not be closed (RuntimeException)', $output);
        $this->assertStringContainsString('closed 1; failed 1.', $output);
        $this->assertStringNotContainsString('The decision broke', $output, 'the message of an exception is not printed');

        // the one that broke was handed in (its link is used up, like a Submit that failed after the token burned) and HR can decide it again with "re-evaluate"
        $row = $this->sittingById($broken['sitting']);
        $this->assertSame('submitted', $row->status);
        $this->assertNotNull($row->token_used_at);
        $this->app->forgetInstance(CandidateAssessmentService::class);   // the cause is gone
        [$reCode] = $this->asStaff($this->hr, 'POST', '/api/talent/assessment/sittings/' . $broken['sitting'] . '/re-evaluate');
        $this->assertSame(200, $reCode);
        $this->assertSame('graded', $this->sittingById($broken['sitting'])->status);
    }

    // ── what follows a result ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_clear_pass_closed_by_the_sweeper_sends_the_next_test_through_the_mail_seam_like_any_hand_in(): void
    {
        $one = $this->timedTest([], 1);
        $two = $this->timedTest([], 2);
        $c = $this->started($one, '2026-12-23 10:00:00', 4);   // all 4 right: 100 percent, 40 points over the bar
        $this->assertCount(1, $this->invitations->delivered, 'HR\'s mail for test 1');

        $this->clockAt('2026-12-23 10:40:00');
        $this->sweep();

        $this->assertSame('graded', $this->sittingById($c['sitting'])->status);
        $this->assertSame(1, (int) $this->sittingById($c['sitting'])->qualified);
        $second = DB::table('talent_candidate_assessments')->where('application_id', $c['application'])->where('round_no', 2)->first();
        $this->assertNotNull($second, 'test 2 was sent by the rule');
        $this->assertSame(['invited', 1, $two['blueprint']], [$second->status, (int) $second->attempt_no, (int) $second->blueprint_id]);
        $this->assertCount(2, $this->invitations->delivered, 'the rule\'s mail went through the seam, and nothing else was sent');
        $this->assertSame(2, $this->invitations->delivered[1]['round_no']);
        $this->assertSame($c['application'], $this->invitations->delivered[1]['application']);
        $this->assertSame('Assessment', DB::table('talent_job_applications')->where('id', $c['application'])->value('status'), 'the stage holds through every test');
    }

    public function test_a_fail_and_a_pass_that_is_not_clear_change_nothing_beyond_the_result_and_nobody_is_rejected(): void
    {
        $one = $this->timedTest([], 1);
        $this->timedTest([], 2);

        $fail = $this->started($one, '2026-12-23 10:00:00', 1);   // 25 percent
        $close = $this->started($one, '2026-12-23 10:00:00', 3);  // 75 percent
        DB::table('talent_candidate_assessments')->where('id', $close['sitting'])->update(['pass_percent' => 72]);   // against a frozen bar of 72 that is a pass by 3 points: not a CLEAR one (5 are needed)

        $this->clockAt('2026-12-23 11:00:00');
        $this->sweep();

        $this->assertSame([0, 1], [(int) $this->sittingById($fail['sitting'])->qualified, (int) $this->sittingById($close['sitting'])->qualified]);
        foreach ([$fail, $close] as $c) {
            $this->assertSame(1, DB::table('talent_candidate_assessments')->where('application_id', $c['application'])->count(), 'no next test was sent');
            $this->assertSame('Assessment', DB::table('talent_job_applications')->where('id', $c['application'])->value('status'), 'nobody was rejected or moved');
            $this->assertNull(DB::table('talent_job_applications')->where('id', $c['application'])->value('shortlist_verdict'), 'nobody was declined or held by the rule');
        }
        $this->assertCount(2, $this->invitations->delivered, 'only HR\'s two first mails: nothing was sent by the sweep');
    }

    public function test_an_answer_that_needs_a_person_still_waits_for_one(): void
    {
        $test = $this->timedTest();
        // a fifth question that a person must mark
        $written = (int) DB::table('competency_assessment_question')->insertGetId([
            'sub_institute_id' => self::HS_T, 'test_id' => $test['paper']['test'], 'kasba_item_id' => null, 'format' => 'short_answer', 'question_text' => 'Explain accruals.', 'model_answer' => 'Income earned but not yet received',
            'max_score' => 5, 'sort_order' => 5, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);

        $c = $this->started($test, '2026-12-23 10:00:00', 4);
        $this->assertSame(200, $this->asCandidate('POST', '/api/candidate-assessment/' . $c['token'] . '/answer', ['question_id' => $written, 'answer' => 'Revenue booked before the cash arrives.'])[0]);
        $this->clockAt('2026-12-23 11:00:00');

        [, $output] = $this->sweep();

        $row = $this->sittingById($c['sitting']);
        $this->assertSame('submitted', $row->status, 'handed in, and held: a person marks the written answer');
        $this->assertNull($row->qualified, 'not passed and not failed');
        $this->assertStringContainsString('1 closed (1 still waiting for a person to mark an answer)', $output);
        $this->assertContains('awaiting_marks', app(CandidatePack::class)->for($c['application'], self::HS_T, CandidatePack::HR)['assessment']['rounds'][0]['flags']);
        $this->assertSame(1, DB::table('competency_assessment_response')->where('user_id', $c['sitting'])->whereNull('score')->count(), 'only the written answer is unmarked');
    }

    // ── how it is asked ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_bad_option_is_refused_before_anything_is_done(): void
    {
        $test = $this->timedTest();
        $c = $this->started($test);
        $this->clockAt('2026-12-23 11:00:00');

        foreach ([['--tenant' => 'abc'], ['--tenant' => '0'], ['--tenant' => '-4'], ['--limit' => 'many'], ['--limit' => '-1'], ['--limit' => '5001'], ['--limit' => '']] as $options) {
            [$code, $output] = $this->sweep($options);

            $this->assertSame(2, $code, json_encode($options));
            $this->assertStringContainsString('must be', $output);
        }

        $this->assertSame('started', $this->sittingById($c['sitting'])->status, 'nothing was done');
    }

    public function test_the_sweep_compares_nothing_with_the_databases_clock(): void
    {
        $test = $this->timedTest();
        $this->started($test);
        $this->clockAt('2026-12-23 10:36:00');

        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
        });
        $this->sweep();

        $this->assertNotEmpty($statements);
        $this->assertSame([], array_values(array_filter($statements, fn (array $s): bool => (bool) preg_match('/\b(now|current_timestamp|curdate|sysdate|utc_timestamp|date_add|timestampdiff)\b/i', $s['sql']))), 'no statement reads the database\'s clock');

        // the line the query narrows by is the application's now minus five minutes, bound as a value
        $narrowing = array_values(array_filter($statements, fn (array $s): bool => str_contains($s['sql'], '"a"."deadline_at" <=')));
        $this->assertNotEmpty($narrowing);
        $this->assertContains('2026-12-23 10:31:00', $narrowing[0]['bindings']);
    }
}
