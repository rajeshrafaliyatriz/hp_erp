<?php

namespace Tests\Feature;

use App\Services\Events\EventCatalogue;
use App\Services\Events\NotificationDispatcher;
use App\Services\Lms\CourseAlerts;
use App\Services\Lms\CourseAssessmentGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsCourseAlertWorld;
use Tests\TestCase;

/**
 * Track EV-B (7 Dec 2026), Scenario B of EVIDENCE-ARCHITECTURE.md: a course with lessons and NO valid assessment raises ONE alert for the organisation's HR and administrators, tracked until
 * it is resolved; the learners who finished the lessons are told once when the assessment is ready. Regression tests 1, 2 and 8 of section 5, on the REAL gate, the REAL alert service and
 * the REAL notification chain over in-memory tables. Which KIND of check this is: a feature test. It does not prove the scheduler runs, that `events:react` is switched on anywhere, or
 * that the screen shows the row (those are the lead's check and the rendered tests).
 */
class CourseAlertServiceTest extends TestCase
{
    use BuildsCourseAlertWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAlertWorld();
    }

    private function gate(): CourseAssessmentGate
    {
        return app(CourseAssessmentGate::class);
    }

    private function course(int $id, int $tenant = self::ET, int $lessons = 2, ?array $settings = null): int
    {
        return $this->lmsCourse($id, $tenant, $lessons, $settings);
    }

    public function test_a_course_with_lessons_and_no_assessment_raises_one_alert_and_a_second_look_keeps_one_and_sends_no_second_notice(): void
    {
        $course = $this->course(10);
        $this->lmsLearner(63, $course);   // finished both lessons

        $first = $this->gate()->sync(self::ET, $course);
        $second = $this->gate()->sync(self::ET, $course);

        $this->assertSame('raised', $first['outcome']);
        $this->assertSame('bumped', $second['outcome']);
        $this->assertSame(1, DB::table('lms_course_alerts')->count(), 'one alert per (organisation, course, kind)');
        $alert = $this->alertOf($course);
        $this->assertSame('open', $alert->status);
        $this->assertSame('no_paper', $alert->reason);
        $this->assertSame(1, (int) $alert->raise_count);
        $this->assertSame(2, (int) $alert->times_seen);
        $this->assertSame([CourseAlerts::EVENT_MISSING . ':' . self::ET . ':' . $alert->id . ':1'], $this->keysOf(CourseAlerts::EVENT_MISSING), 'ONE notice, whatever the number of looks');
        $this->assertSame(0, DB::table('lms_certificates')->count(), 'no certificate');
        $this->assertSame(0, DB::table('competency_evidence')->count(), 'no evidence');
        $this->assertSame(0, DB::table('competency_kasba_rating')->count(), 'no level');
    }

    public function test_the_learner_who_finished_is_marked_waiting_and_counted_on_the_alert_with_progress_kept(): void
    {
        $course = $this->course(11);
        $this->gate()->sync(self::ET, $course);
        $this->assertSame(0, (int) $this->alertOf($course)->affected_count);

        $enrol = $this->lmsLearner(63, $course);
        $state = $this->gate()->syncLearner(self::ET, 63, $course);   // what the player's last-lesson save calls

        $this->assertSame('awaiting', $state['state']);
        $this->assertNotNull(DB::table('lms_course_enroll')->where('id', $enrol)->value('awaiting_assessment_since'));
        $this->assertSame(1, (int) $this->alertOf($course)->affected_count, 'the alert counts the learner the moment they finish');
        $this->assertSame(2, DB::table('lms_content_progress')->where('user_id', 63)->where('status', 'completed')->count(), 'progress kept');
        $this->assertSame(1, DB::table('lms_course_alerts')->count());
        $this->assertSame(1, count($this->keysOf(CourseAlerts::EVENT_MISSING)), 'no second notice for a learner finishing');
    }

    public function test_a_learner_finishing_a_course_nobody_has_looked_at_yet_raises_its_alert(): void
    {
        $course = $this->course(12);
        $this->lmsLearner(63, $course);

        $this->gate()->syncLearner(self::ET, 63, $course);

        $alert = $this->alertOf($course);
        $this->assertNotNull($alert, 'a real transition raises the alert without waiting for the sweep');
        $this->assertSame(1, (int) $alert->affected_count);
    }

    public function test_a_course_with_no_lessons_or_one_that_is_not_active_raises_nothing_and_closes_an_old_alert(): void
    {
        $shell = $this->course(13, self::ET, 0);
        $draft = $this->course(14);
        DB::table('sub_std_map')->where('id', $draft)->update(['status' => 0]);

        $this->assertSame('skipped', $this->gate()->sync(self::ET, $shell)['outcome']);
        $this->assertSame('skipped', $this->gate()->sync(self::ET, $draft)['outcome']);
        $this->assertSame(0, DB::table('lms_course_alerts')->count());

        // an alert that exists is closed when the course leaves service, and comes back when it returns
        $live = $this->course(15);
        $this->gate()->sync(self::ET, $live);
        DB::table('sub_std_map')->where('id', $live)->update(['status' => 0]);
        $this->assertSame('closed', $this->gate()->sync(self::ET, $live)['outcome']);
        $this->assertSame('resolved', $this->alertOf($live)->status);
        DB::table('sub_std_map')->where('id', $live)->update(['status' => 1]);
        $this->assertSame('reopened', $this->gate()->sync(self::ET, $live)['outcome']);
        $this->assertSame(2, (int) $this->alertOf($live)->raise_count);
    }

    public function test_the_reason_follows_the_course_without_a_new_notice(): void
    {
        $course = $this->course(16, self::ET, 2, ['passing_score' => 60]);
        $this->gate()->sync(self::ET, $course);
        $this->assertSame('no_paper', $this->alertOf($course)->reason);

        $this->lmsPaper($course, self::ET, 0);   // a paper with no questions
        $this->gate()->sync(self::ET, $course);
        $this->assertSame('no_questions', $this->alertOf($course)->reason);

        DB::table('lms_course_settings')->where('course_id', $course)->update(['passing_score' => null]);
        DB::table('question_paper')->where('subject_id', $course)->delete();
        $this->lmsPaper($course);
        $this->gate()->sync(self::ET, $course);
        $this->assertSame('no_pass_mark', $this->alertOf($course)->reason);

        $this->assertSame(1, count($this->keysOf(CourseAlerts::EVENT_MISSING)), 'the first raise is the only notice');
        $this->assertSame(1, DB::table('lms_course_alerts')->count());
    }

    public function test_publishing_resolves_the_alert_and_tells_each_waiting_learner_exactly_once(): void
    {
        $course = $this->course(20, self::ET, 2, ['passing_score' => 60]);
        $this->lmsLearner(63, $course);
        $this->lmsLearner(64, $course);
        $this->gate()->syncLearner(self::ET, 63, $course);
        $this->gate()->syncLearner(self::ET, 64, $course);
        $this->assertSame(2, (int) $this->alertOf($course)->affected_count);

        [$paper] = $this->lmsPaper($course);   // the admin creates, links and publishes it
        $result = $this->gate()->sync(self::ET, $course, 28);

        $this->assertSame('resolved', $result['outcome']);
        $this->assertSame(2, $result['ready_notified']);
        $alert = $this->alertOf($course);
        $this->assertSame('resolved', $alert->status);
        $this->assertSame($paper, (int) $alert->paper_id);
        $this->assertSame(28, (int) $alert->resolved_by);
        $this->assertNotNull($alert->resolved_at);
        $enrolments = DB::table('lms_course_enroll')->where('course_id', $course)->orderBy('user_id')->get();
        $this->assertCount(2, $enrolments);
        foreach ($enrolments as $e) {
            $this->assertNotNull($e->assessment_ready_notified_at, 'the ledger');
            $this->assertNotNull($e->awaiting_assessment_since, 'the marker is kept until they pass');
        }
        $keys = $this->keysOf(CourseAlerts::EVENT_READY);
        $this->assertCount(2, $keys);

        // a rerun, and a later edit that keeps the assessment valid, notify nobody
        $this->gate()->sync(self::ET, $course, 28);
        DB::table('question_paper')->where('id', $paper)->update(['paper_name' => 'Renamed']);
        $this->gate()->sync(self::ET, $course, 28);
        $this->assertSame($keys, $this->keysOf(CourseAlerts::EVENT_READY));

        // a learner who finishes AFTER it is ready is simply ready: no marker, no notice
        $this->lmsLearner(30, $course, self::ET);
        $late = $this->gate()->syncLearner(self::ET, 30, $course);
        $this->assertSame('ready', $late['state']);
        $this->gate()->sync(self::ET, $course, 28);
        $this->assertSame($keys, $this->keysOf(CourseAlerts::EVENT_READY));
    }

    public function test_the_ready_notice_reaches_the_learner_in_app_only_with_a_direct_link_and_the_alert_notice_reaches_staff_of_that_organisation_only(): void
    {
        $course = $this->course(21, self::ET, 2, ['passing_score' => 60]);
        $this->lmsLearner(63, $course);
        $this->gate()->syncLearner(self::ET, 63, $course);   // raises the alert while the course has no assessment
        $this->assertSame(1, $this->deliverTypes([CourseAlerts::EVENT_MISSING]));

        $this->lmsPaper($course);
        $this->gate()->sync(self::ET, $course, 28);   // then the assessment is published
        $this->assertSame(1, $this->deliverTypes([CourseAlerts::EVENT_READY]));

        $inbox = DB::table('g2g_notification')->orderBy('user_id')->get();
        $this->assertSame(['inapp'], $inbox->pluck('channel')->unique()->values()->all(), 'in-app only: no e-mail row');
        $staff = $inbox->where('event_type', CourseAlerts::EVENT_MISSING);
        $this->assertEqualsCanonicalizing([28, 29], $staff->pluck('user_id')->map(fn ($v) => (int) $v)->all(), 'the organisation administrator and HR manager, nobody from another organisation, no employee');
        $this->assertStringContainsString('Course 21', $staff->first()->subject);
        $learner = $inbox->where('event_type', CourseAlerts::EVENT_READY)->values();
        $this->assertCount(1, $learner);
        $this->assertSame(63, (int) $learner[0]->user_id);
        $this->assertSame('/module/lms/my-learning?course_id=' . $course, $learner[0]->action_url, 'the direct link');
        $this->assertStringContainsString('Course 21', $learner[0]->subject);
    }

    public function test_an_alert_that_was_resolved_before_delivery_reaches_nobody_and_a_learner_who_already_passed_is_not_told_to_take_it(): void
    {
        $course = $this->course(22, self::ET, 2, ['passing_score' => 60]);
        $enrol = $this->lmsLearner(63, $course);
        $this->gate()->syncLearner(self::ET, 63, $course);            // raises the alert and the (pending) notice
        $this->lmsPaper($course);
        $this->gate()->sync(self::ET, $course, 28);                    // resolved + ready notice recorded
        DB::table('lms_course_enroll')->where('id', $enrol)->update(['awaiting_assessment_since' => null]);   // they passed before the clock ran (the pass clears the marker)

        $this->deliverTypes([CourseAlerts::EVENT_MISSING, CourseAlerts::EVENT_READY]);

        $this->assertSame(0, DB::table('g2g_notification')->count(), 'both notices stopped being true before delivery');
    }

    public function test_removing_the_last_question_reopens_the_alert_with_one_new_notice_and_nothing_is_ever_deleted(): void
    {
        $course = $this->course(23, self::ET, 2, ['passing_score' => 60]);
        [$paper, $questions] = $this->lmsPaper($course);
        $this->assertSame('ok', $this->gate()->sync(self::ET, $course)['outcome'], 'a valid assessment needs no alert');
        $this->assertNull($this->alertOf($course));

        DB::table('lms_question_master')->whereIn('id', $questions)->update(['deleted_at' => now()]);
        $this->assertSame('raised', $this->gate()->sync(self::ET, $course)['outcome']);
        $this->lmsPaper($course);   // the author publishes a new one
        $this->assertSame('resolved', $this->gate()->sync(self::ET, $course)['outcome']);
        DB::table('question_paper')->where('subject_id', $course)->update(['show_hide' => 0]);
        $this->assertSame('reopened', $this->gate()->sync(self::ET, $course)['outcome']);

        $alert = $this->alertOf($course);
        $this->assertSame('open', $alert->status);
        $this->assertSame(2, (int) $alert->raise_count);
        $this->assertSame('hidden', $alert->reason);
        $this->assertSame(1, DB::table('lms_course_alerts')->count(), 'the same row, never deleted');
        $this->assertSame([
            CourseAlerts::EVENT_MISSING . ':' . self::ET . ':' . $alert->id . ':1',
            CourseAlerts::EVENT_MISSING . ':' . self::ET . ':' . $alert->id . ':2',
        ], $this->keysOf(CourseAlerts::EVENT_MISSING));
    }

    public function test_a_dismissed_alert_stays_dismissed_when_the_course_is_seen_again_and_reopens_on_request(): void
    {
        $course = $this->course(24);
        $this->gate()->sync(self::ET, $course);
        $alerts = app(CourseAlerts::class);
        $id = (int) $this->alertOf($course)->id;

        $this->assertTrue($alerts->dismiss(self::ET, $id, 28, 'This course is a reading list; no assessment is wanted.'));
        $this->assertSame('kept_dismissed', $this->gate()->sync(self::ET, $course)['outcome']);
        $row = $this->alertOf($course);
        $this->assertSame('dismissed', $row->status);
        $this->assertSame('This course is a reading list; no assessment is wanted.', $row->dismissed_reason);
        $this->assertSame(28, (int) $row->reviewer_id);
        $this->assertSame(1, count($this->keysOf(CourseAlerts::EVENT_MISSING)), 'dismissing and looking again send nothing');

        $this->assertTrue($alerts->reopen(self::ET, $id, 28));
        $this->assertSame('open', $this->alertOf($course)->status);
        $this->assertNull($this->alertOf($course)->dismissed_reason);
    }

    public function test_another_organisations_paper_is_not_an_assessment_and_nothing_crosses_the_organisation_line(): void
    {
        $course = $this->course(30, self::ET, 2, ['passing_score' => 60]);
        $this->lmsPaper($course, self::EO);   // the paper says organisation EO (67 of these exist on dev and live)
        $this->lmsLearner(63, $course);

        $result = $this->gate()->sync(self::ET, $course);
        $this->assertSame('raised', $result['outcome']);
        $this->assertSame('other_organisation', $this->alertOf($course)->reason);

        // asked as the other organisation, the course is not theirs: nothing is read or written
        $this->assertSame('skipped', $this->gate()->sync(self::EO, $course)['outcome']);
        $this->assertNull($this->alertOf($course, self::EO));
        $this->assertSame(1, DB::table('lms_course_alerts')->count());
        $this->assertSame([], app(CourseAlerts::class)->listFor(self::EO, 'all')['rows']);
        $this->assertCount(1, app(CourseAlerts::class)->listFor(self::ET, 'all')['rows']);
    }

    public function test_it_does_nothing_and_throws_nothing_on_a_database_without_the_alert_table_or_the_templates(): void
    {
        Schema::drop('lms_course_alerts');
        $course = $this->course(31);
        $this->lmsLearner(63, $course);

        $this->assertSame('unavailable', $this->gate()->sync(self::ET, $course)['outcome']);
        $this->assertSame('awaiting', $this->gate()->syncLearner(self::ET, 63, $course)['state'], 'the learner side keeps working');
        $this->assertSame('unavailable', $this->gate()->syncQuietly(self::ET, 99999, null)['outcome'], 'the quiet wrapper never throws');
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_without_the_templates_the_alert_is_still_raised_but_no_event_is_recorded_and_the_ledger_is_left_open(): void
    {
        DB::table('g2g_notification_template')->delete();
        $course = $this->course(32, self::ET, 2, ['passing_score' => 60]);
        $this->lmsLearner(63, $course);
        $this->gate()->syncLearner(self::ET, 63, $course);
        $this->assertNotNull($this->alertOf($course), 'the state is the truth');
        $this->assertSame(0, DB::table('g2g_event')->count(), 'an event nobody can word would be marked delivered with nothing sent');

        $this->lmsPaper($course);
        $this->gate()->sync(self::ET, $course);
        $this->assertNull(DB::table('lms_course_enroll')->where('course_id', $course)->value('assessment_ready_notified_at'), 'not told, so still owed');

        foreach (CourseAlerts::templates() as $row) {
            DB::table('g2g_notification_template')->insert($row + ['created_at' => now(), 'updated_at' => now()]);
        }
        $this->gate()->sync(self::ET, $course);
        $this->assertCount(1, $this->keysOf(CourseAlerts::EVENT_READY), 'owed notice goes out once the wording exists');
    }

    public function test_both_events_are_in_the_catalogue_with_a_named_consumer_and_the_dispatcher_notifies_them(): void
    {
        foreach ([CourseAlerts::EVENT_MISSING, CourseAlerts::EVENT_READY] as $event) {
            $this->assertArrayHasKey('NotificationDispatcher', EventCatalogue::SHIPPED[$event] ?? [], $event . ' needs a named consumer or G-EVT-01 fails');
            $this->assertContains($event, NotificationDispatcher::NOTIFIES);
        }
        $this->assertSame([], EventCatalogue::assertInvariants());
    }

    public function test_the_template_reads_only_what_the_emitters_write(): void
    {
        $payloads = [
            CourseAlerts::EVENT_MISSING => CourseAlerts::missingPayload(5, 11, 'Safety basics', 'no_paper', 3, 2, 4),
            CourseAlerts::EVENT_READY => CourseAlerts::readyPayload(63, 9, 5, 'Safety basics', 7, 60),
        ];
        foreach (CourseAlerts::templates() as $tpl) {
            preg_match_all('/\{payload\.([a-z0-9_]+)\}/i', $tpl['subject'] . ' ' . $tpl['body'] . ' ' . ($tpl['action_path'] ?? ''), $m);
            foreach (array_unique($m[1]) as $key) {
                $this->assertArrayHasKey($key, $payloads[$tpl['event_type']], $tpl['event_type'] . ' reads {payload.' . $key . '} and the emitter does not write it');
                $this->assertNotSame('', trim((string) $payloads[$tpl['event_type']][$key]));
            }
            $this->assertSame('inapp', $tpl['channel'], 'in-app only');
        }
        // the e-mail rows of the existing events (assessment.completed, certification.issued) are not reused: only the two new events have a template here
        $this->assertEqualsCanonicalizing([CourseAlerts::EVENT_MISSING, CourseAlerts::EVENT_READY], array_column(CourseAlerts::templates(), 'event_type'));
    }
}
