<?php

namespace Tests\Feature;

use App\Services\Lms\CourseAlerts;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsCourseAlertWorld;
use Tests\TestCase;

/**
 * Track EV-B (7 Dec 2026): `php artisan lms:sync-course-assessments`, the daily sweep and the one-off first run. Regression test 9 of the audit (a dry run writes nothing; applying twice
 * writes once) and the owner's first-run rule: an organisation with many courses that have lessons and no assessment gets its alerts SILENTLY and ONE digest, never a notice per course
 * (49 on DB3, 35 of them in organisation 3).
 *
 * The REAL command, gate and alert service on in-memory tables. The command writes a before-image and a summary to a temporary folder. Which KIND of check this is: a feature test; it
 * proves nothing about any real database, which the lead's dry run does.
 */
class CourseAlertSweepCommandTest extends TestCase
{
    use BuildsCourseAlertWorld;

    private string $imageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAlertWorld();
        $this->imageDir = sys_get_temp_dir() . '/lms-assessment-alerts-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->imageDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->imageDir);
        parent::tearDown();
    }

    /** @return array{0:int, 1:string} */
    private function run_(array $options): array
    {
        $code = Artisan::call('lms:sync-course-assessments', $options + ['--image-dir' => $this->imageDir]);

        return [$code, Artisan::output()];
    }

    /** $n active courses with lessons and no assessment in $tenant; ids from $from. */
    private function bareCourses(int $n, int $from = 100, int $tenant = self::ET): array
    {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = $this->lmsCourse($from + $i, $tenant, 2, ['passing_score' => 60]);
        }

        return $ids;
    }

    private function counts(): array
    {
        return [
            'alerts' => DB::table('lms_course_alerts')->count(),
            'events' => DB::table('g2g_event')->count(),
            'markers' => DB::table('lms_course_enroll')->whereNotNull('awaiting_assessment_since')->count(),
        ];
    }

    public function test_a_dry_run_is_the_default_and_writes_nothing_but_says_what_it_would_do(): void
    {
        $ids = $this->bareCourses(5);
        $this->lmsLearner(63, $ids[0]);   // finished before any marker existed
        $before = $this->counts();

        [$code, $out] = $this->run_(['--tenant' => self::ET]);

        $this->assertSame(0, $code);
        $this->assertSame($before, $this->counts(), 'nothing written');
        $this->assertStringContainsString('DRY RUN', $out);
        $this->assertStringContainsString('would raise 5', $out);
        $this->assertStringContainsString('1 learner would be marked', $out);
        $this->assertStringContainsString('ONE digest', $out);
        $this->assertStringContainsString('no_paper', $out);
        $this->assertSame([], glob($this->imageDir . '/*') ?: [], 'a dry run saves no image');
    }

    public function test_apply_raises_every_alert_silently_with_one_digest_and_a_second_apply_adds_nothing(): void
    {
        $ids = $this->bareCourses(5);
        $this->lmsLearner(63, $ids[0]);
        $this->lmsLearner(64, $ids[0]);

        [$code, $out] = $this->run_(['--tenant' => self::ET, '--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertSame(5, DB::table('lms_course_alerts')->count());
        $this->assertSame(5, DB::table('lms_course_alerts')->where('status', 'open')->count());
        $this->assertSame(2, (int) $this->alertOf($ids[0])->affected_count, 'the two learners who had finished are counted');
        $this->assertSame(2, DB::table('lms_course_enroll')->whereNotNull('awaiting_assessment_since')->count(), 'and marked');
        $events = DB::table('g2g_event')->where('type', CourseAlerts::EVENT_MISSING)->get();
        $this->assertCount(1, $events, 'ONE digest, not five notices');
        $payload = json_decode($events[0]->payload, true);
        $this->assertSame(1, $payload['digest']);
        $this->assertSame(5, $payload['course_count']);
        $this->assertSame(0, DB::table('lms_certificates')->count());
        $this->assertSame(0, DB::table('competency_evidence')->count());
        $this->assertSame(0, DB::table('competency_kasba_rating')->count());
        $this->assertCount(2, glob($this->imageDir . '/*'), 'a before-image and a summary');

        $first = $this->counts();
        [$code2] = $this->run_(['--tenant' => self::ET, '--apply' => true]);
        $this->assertSame(0, $code2);
        $this->assertSame($first, $this->counts(), 'a second apply writes nothing new');
        $this->assertSame(10, (int) DB::table('lms_course_alerts')->sum('times_seen'), 'looked at again: each alert was seen twice, no row was added');
    }

    public function test_few_new_alerts_are_announced_one_each_and_there_is_no_digest(): void
    {
        $this->bareCourses(2);

        [$code] = $this->run_(['--tenant' => self::ET, '--apply' => true]);

        $this->assertSame(0, $code);
        $events = DB::table('g2g_event')->where('type', CourseAlerts::EVENT_MISSING)->get();
        $this->assertCount(2, $events);
        foreach ($events as $e) {
            $this->assertArrayNotHasKey('digest', json_decode($e->payload, true));
        }
    }

    public function test_the_digest_and_the_alerts_reach_only_staff_of_that_organisation_and_in_app_only(): void
    {
        $this->bareCourses(5);
        $this->bareCourses(5, 200, self::EO);
        $this->run_(['--tenant' => self::ET, '--apply' => true]);

        $this->deliverTypes([CourseAlerts::EVENT_MISSING]);

        $inbox = DB::table('g2g_notification')->get();
        $this->assertSame([28, 29], $inbox->pluck('user_id')->map(fn ($v) => (int) $v)->sort()->values()->all());
        $this->assertSame(['inapp'], $inbox->pluck('channel')->unique()->values()->all());
        $this->assertSame(0, DB::table('lms_course_alerts')->where('sub_institute_id', self::EO)->count(), 'the other organisation was not touched');
        $this->assertStringContainsString('5 courses', $inbox->first()->subject);
    }

    public function test_apply_needs_an_organisation_and_one_organisation_never_touches_another(): void
    {
        $this->bareCourses(2);
        $this->bareCourses(2, 200, self::EO);

        [$code, $out] = $this->run_(['--apply' => true]);
        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('--tenant', $out);
        $this->assertSame(0, DB::table('lms_course_alerts')->count());

        $this->run_(['--tenant' => self::EO, '--apply' => true]);
        $this->assertSame(2, DB::table('lms_course_alerts')->where('sub_institute_id', self::EO)->count());
        $this->assertSame(0, DB::table('lms_course_alerts')->where('sub_institute_id', self::ET)->count());

        // one course only
        $this->run_(['--tenant' => self::ET, '--course' => 100, '--apply' => true]);
        $this->assertSame([100], DB::table('lms_course_alerts')->where('sub_institute_id', self::ET)->pluck('course_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_a_published_assessment_resolves_on_the_sweep_and_tells_the_waiting_learners_in_batches_once(): void
    {
        [$course] = $this->bareCourses(1);
        foreach ([63, 64, 30] as $learner) {
            $this->lmsLearner($learner, $course);
        }
        $this->run_(['--tenant' => self::ET, '--apply' => true]);
        $this->assertSame(3, (int) $this->alertOf($course)->affected_count);

        $this->lmsPaper($course);   // published between two sweeps, by some path that did not look at the alert
        [$code, $out] = $this->run_(['--tenant' => self::ET, '--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertSame('resolved', $this->alertOf($course)->status);
        $this->assertCount(3, $this->keysOf(CourseAlerts::EVENT_READY));
        $this->run_(['--tenant' => self::ET, '--apply' => true]);
        $this->assertCount(3, $this->keysOf(CourseAlerts::EVENT_READY), 'told once');
    }

    public function test_it_says_so_and_still_raises_the_alerts_when_the_templates_have_not_been_loaded(): void
    {
        DB::table('g2g_notification_template')->delete();
        $this->bareCourses(2);

        [$code, $out] = $this->run_(['--tenant' => self::ET, '--apply' => true]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('template', strtolower($out));
        $this->assertSame(2, DB::table('lms_course_alerts')->count(), 'the state is the truth');
        $this->assertSame(0, DB::table('g2g_event')->count(), 'no notice nobody can word');
    }
}
