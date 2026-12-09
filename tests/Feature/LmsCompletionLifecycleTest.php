<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\LmsLearningController;
use App\Http\Controllers\Api\LmsQuizController;
use App\Http\Controllers\Api\LmsSessionController;
use App\Services\Competency\EvidenceSettings;
use App\Services\Events\AchievementAwarder;
use App\Services\Events\CapabilityEvidenceProjector;
use App\Services\Events\CertificateIssuer;
use App\Services\Events\EventCatalogue;
use App\Services\Lms\CourseLifecycle;
use App\Services\Lms\CourseOutcomeService;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsCourseAlertWorld;
use Tests\TestCase;

/**
 * S1 (9 Dec 2026), owner decisions D2, D3 and D7; register LMS-003, 004, 035, 036, 045, 054: ONE completion door.
 *
 * A learner's state on a course is computed by App\Services\Lms\CourseLifecycle from the lessons, the sessions that count and the assessment, and is written to the enrolment and the
 * assignment only by it (or by the quiz-pass path, or an audited override). These tests drive the REAL controllers (lesson progress, "Mark as complete", the certificate claim, the quiz,
 * the session register / cancel / attendance calls) with real Sanctum tokens on in-memory SQLite, and read every result back from the tables.
 *
 * Learner 63 (organisation ET), 64 (ET), 900 (EO); 28 administrator of ET. Nothing here touches a real database.
 */
class LmsCompletionLifecycleTest extends TestCase
{
    use BuildsCourseAlertWorld;

    private const LEARNER = 63;

    private const ADMIN = 28;

    /** @var array<int, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();   // RoleKey remembers profile id -> role for the whole PHP process
        $this->buildAlertWorld();

        // the three additive migrations of this slice, run for real (their own tests are in LmsCompletionMigrationsTest)
        foreach (['2027_01_10_095000_add_sessions_count_to_lms_course_settings', '2027_01_10_095100_add_completed_at_to_lms_course_enroll', '2027_01_10_095200_create_lms_course_completion_history_table'] as $file) {
            (require base_path('database/migrations/' . $file . '.php'))->up();
        }

        // what the session calls write beyond the shared test world
        Schema::table('lms_virtual_classroom', function ($t) {
            $t->date('event_date')->nullable();
            $t->unsignedInteger('seats_total')->nullable();
        });
        Schema::table('lms_session_registrations', function ($t) {
            $t->timestamp('registered_at')->nullable();
            $t->unsignedBigInteger('registered_by')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
        });
        // the badge reactor's two tables
        Schema::create('lms_achievements', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title');
            $t->string('description')->nullable();
            $t->string('criteria_type');
            $t->integer('criteria_value')->default(1);
            $t->timestamps();
        });
        Schema::create('lms_user_achievement', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('achievement_id');
            $t->timestamp('earned_at')->nullable();
            $t->unsignedBigInteger('source_event_id')->nullable();
            $t->string('note')->nullable();
            $t->timestamps();
            $t->unique(['sub_institute_id', 'user_id', 'achievement_id'], 'uq_lua');
        });
        // the course list reads these columns
        Schema::table('sub_std_map', function ($t) {
            $t->string('display_image')->nullable();
        });
        // the quiz screens and the course list read this (the same extra CourseOutcomeControllersTest adds)
        Schema::create('hrms_departments', function ($t) {
            $t->bigIncrements('id');
            $t->string('department')->nullable();
        });

        foreach ([self::LEARNER, 64, 900, self::ADMIN] as $id) {
            $this->tokens[$id] = $this->lmsToken($id);
        }
    }

    private function req(int $userId, string $method = 'POST', array $params = []): Request
    {
        $request = Request::create('/x', $method, $params);
        $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$userId]);

        return $request;
    }

    private function body($response): array
    {
        return json_decode((string) $response->getContent(), true);
    }

    private function learning(): LmsLearningController
    {
        return app(LmsLearningController::class);
    }

    private function quiz(): LmsQuizController
    {
        return app(LmsQuizController::class);
    }

    private function sessions(): LmsSessionController
    {
        return app(LmsSessionController::class);
    }

    private function lifecycle(): CourseLifecycle
    {
        return app(CourseLifecycle::class);
    }

    /** a learner's lesson ping, as the player sends it */
    private function lesson(int $userId, int $course, int $content, string $status = 'completed'): array
    {
        return $this->body($this->learning()->saveProgress($this->req($userId, 'POST', ['course_id' => $course, 'content_id' => $content, 'status' => $status])));
    }

    private function enrolment(int $userId = self::LEARNER, int $course = 100): object
    {
        return DB::table('lms_course_enroll')->where('user_id', $userId)->where('course_id', $course)->orderByDesc('id')->first();
    }

    private function assignment(int $userId = self::LEARNER, int $course = 100): object
    {
        return DB::table('lms_assignments')->where('user_id', $userId)->where('course_id', $course)->first();
    }

    /** A course with $lessons lessons, a learner enrolled on it who has finished $done of them, with a deadline on the enrolment. */
    private function lessonsOnlyCourse(int $course = 100, int $lessons = 2, int $done = 0, ?array $settings = null): int
    {
        $this->lmsCourse($course, self::ET, $lessons, $settings);
        $enrol = $this->lmsLearner(self::LEARNER, $course, self::ET, $done, $done > 0 ? 'in-progress' : 'enrolled');
        DB::table('lms_course_enroll')->where('id', $enrol)->update(['end_date' => '2026-12-31']);
        DB::table('lms_assignments')->where('user_id', self::LEARNER)->where('course_id', $course)->update(['status' => $done > 0 ? 'In Progress' : 'Not Started']);

        return $course;
    }

    /** the same, with a valid assessment (a paper, questions, a pass mark) */
    private function assessedCourse(int $course = 100, int $lessons = 2, int $done = 0): int
    {
        $this->lessonsOnlyCourse($course, $lessons, $done, ['passing_score' => 60]);
        $this->lmsPaper($course);

        return $course;
    }

    private function passTheQuiz(int $course): int
    {
        $started = $this->body($this->quiz()->start($this->req(self::LEARNER), $course));
        $this->assertTrue($started['status'], json_encode($started));
        $attemptId = $started['data']['attempt_id'];
        $paper = DB::table('question_paper')->where('subject_id', $course)->orderByDesc('id')->first();
        $answers = [];
        foreach (explode(',', $paper->question_ids) as $q) {
            $answers[(int) $q] = (int) DB::table('answer_master')->where('question_id', $q)->where('correct_answer', 1)->value('id');
        }
        $submitted = $this->body($this->quiz()->submit($this->req(self::LEARNER, 'POST', ['answers' => $answers]), $attemptId));
        $this->assertTrue($submitted['data']['passed'], json_encode($submitted));

        return (int) $attemptId;
    }

    private function eventsOf(string $type): int
    {
        return DB::table('g2g_event')->where('type', $type)->count();
    }

    private function history(int $userId = self::LEARNER, int $course = 100)
    {
        return DB::table('lms_course_completion_history')->where('user_id', $userId)->where('course_id', $course)->orderBy('id')->get();
    }

    // ------------------------------------------------------------------ D3: a lessons-only course

    public function test_the_last_lesson_of_a_lessons_only_course_completes_it_with_a_history_row_an_event_and_the_deadline_untouched(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 1);

        $body = $this->lesson(self::LEARNER, $course, 10002);

        $this->assertTrue($body['status']);
        $this->assertSame(100, $body['data']['progress_percent']);
        $this->assertTrue($body['data']['awaiting_assessment'], 'completed, but nothing to be assessed on: no certificate until there is an assessment');

        $enrolment = $this->enrolment();
        $this->assertSame('completed', $enrolment->status);
        $this->assertNotNull($enrolment->completed_at, 'LMS-054: the day the learner finished');
        $this->assertSame('2026-12-31', substr((string) $enrolment->end_date, 0, 10), 'LMS-054: end_date is the DEADLINE and is not overwritten');
        $this->assertSame('Completed', $this->assignment()->status);
        $this->assertSame(100, (int) $this->assignment()->progress);

        $rows = $this->history();
        $this->assertCount(1, $rows);
        $this->assertSame('lessons_only', $rows[0]->source);
        $this->assertNull($rows[0]->certificate_id);
        $this->assertSame(self::ET, (int) $rows[0]->sub_institute_id);
        $this->assertNull($rows[0]->course_version);

        $this->assertSame(1, $this->eventsOf('course.lessons_completed'));
        $this->assertSame('course.lessons_completed:' . $enrolment->id, DB::table('g2g_event')->where('type', 'course.lessons_completed')->value('idempotency_key'));
        $this->assertSame(0, $this->eventsOf('course.completed'), 'course.completed is what mints a certificate; a course nobody assessed does not send it');
    }

    public function test_a_lessons_only_completion_creates_no_certificate_no_competency_evidence_and_no_rating_proposal(): void
    {
        $this->app->instance(EvidenceSettings::class, EvidenceSettings::fixed(['evidence_mode' => 'automatic']));
        $items = $this->evCompetency(5, 'Secure coding', [1]);
        $course = $this->lessonsOnlyCourse(100, 2, 1);
        $this->lmsMap($course, 5, 3);

        $this->lesson(self::LEARNER, $course, 10002);

        $this->assertSame('completed', $this->enrolment()->status);
        $this->assertSame(0, DB::table('lms_certificates')->count());
        $this->assertSame(0, DB::table('competency_evidence')->count());
        $this->assertSame(0, DB::table('competency_assessment_rating_proposal')->count());
        $this->assertNull($this->evRatingOf(self::LEARNER, $items[0]), 'and no rating moved');
    }

    public function test_the_event_has_no_certificate_or_evidence_reactor_in_the_catalogue_and_the_reactors_leave_it_alone(): void
    {
        $this->assertSame([], EventCatalogue::assertInvariants());
        $this->assertEqualsCanonicalizing(['AchievementAwarder', 'AuditLogProjector'], array_keys(EventCatalogue::SHIPPED['course.lessons_completed']));

        $course = $this->lessonsOnlyCourse(100, 2, 1);
        $this->lmsMap($course, 5, 3);
        $this->lesson(self::LEARNER, $course, 10002);
        $event = DB::table('g2g_event')->where('type', 'course.lessons_completed')->first();
        $this->assertNotNull($event);

        $this->assertFalse(app(CertificateIssuer::class)->handles($event->type));
        $this->assertFalse(app(CapabilityEvidenceProjector::class)->handles($event->type));
        $this->assertTrue(app(AchievementAwarder::class)->handles($event->type), 'a badge for finishing a course is not competency evidence');

        // delivered to every reactor and projector that exists for it: still no certificate, evidence or proposal
        app(CertificateIssuer::class)->dispatch($event);
        app(CapabilityEvidenceProjector::class)->project($event);
        $this->assertSame(0, DB::table('lms_certificates')->count());
        $this->assertSame(0, DB::table('competency_evidence')->count());
        $this->assertSame(0, DB::table('competency_assessment_rating_proposal')->count());
    }

    public function test_the_badge_reactor_awards_a_course_badge_for_a_lessons_only_completion_and_nothing_else(): void
    {
        DB::table('lms_achievements')->insert(['title' => 'First course', 'criteria_type' => 'courses_completed_total', 'criteria_value' => 1]);
        $course = $this->lessonsOnlyCourse(100, 2, 1);
        $this->lesson(self::LEARNER, $course, 10002);
        $event = DB::table('g2g_event')->where('type', 'course.lessons_completed')->first();
        // sqlite refuses a column name inside VALUES, which the reactor's ledger write needs for a new row: put the row it would otherwise create
        DB::table('g2g_event_delivery')->insert(['event_id' => $event->id, 'consumer' => AchievementAwarder::CONSUMER, 'status' => 'pending', 'attempts' => 0]);

        app(AchievementAwarder::class)->dispatch($event);

        $this->assertSame(1, DB::table('lms_user_achievement')->where('user_id', self::LEARNER)->count());
        $this->assertSame(0, DB::table('lms_certificates')->count());
        $this->assertSame(0, DB::table('competency_evidence')->count());
    }

    public function test_the_administrators_needs_an_assessment_alert_and_the_awaiting_marker_still_work_for_a_completed_lessons_only_course(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 1);

        $this->lesson(self::LEARNER, $course, 10002);

        $this->assertNotNull($this->enrolment()->awaiting_assessment_since, 'the marker the alert counts');
        $alert = $this->alertOf($course);
        $this->assertNotNull($alert, 'the Capability Gap Inbox row');
        $this->assertSame('open', $alert->status);
        $this->assertSame('no_paper', $alert->reason);
        $this->assertSame(1, (int) $alert->affected_count, 'one learner finished and is waiting');
    }

    public function test_repeating_the_last_lesson_or_the_sync_records_one_completion(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 1);

        $this->lesson(self::LEARNER, $course, 10002);
        $completedAt = $this->enrolment()->completed_at;
        $this->lesson(self::LEARNER, $course, 10002);                       // a replayed ping
        $again = $this->lifecycle()->syncLearner(self::ET, self::LEARNER, $course);
        $third = $this->lifecycle()->syncLearner(self::ET, self::LEARNER, $course);

        $this->assertSame('completed', $again['state']);
        $this->assertFalse($again['completed_now']);
        $this->assertFalse($third['completed_now']);
        $this->assertCount(1, $this->history());
        $this->assertSame(1, $this->eventsOf('course.lessons_completed'));
        $this->assertSame($completedAt, $this->enrolment()->completed_at, 'the first completion is the fact');
    }

    public function test_the_certificate_claim_on_a_lessons_only_course_completes_it_but_still_issues_no_certificate(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 2);   // finished both lessons earlier; no door has seen it yet

        $response = $this->learning()->issueCertificate($this->req(self::LEARNER, 'POST', ['course_id' => $course]));

        $this->assertSame(422, $response->getStatusCode(), 'as before: nothing to certify');
        $this->assertTrue($this->body($response)['data']['awaiting_assessment']);
        $this->assertSame('completed', $this->enrolment()->status);
        $this->assertCount(1, $this->history());
        $this->assertSame(1, $this->eventsOf('course.lessons_completed'));
        $this->assertSame(0, DB::table('lms_certificates')->count());

        $this->learning()->issueCertificate($this->req(self::LEARNER, 'POST', ['course_id' => $course]));
        $this->assertCount(1, $this->history(), 'pressing it twice records one completion');
        $this->assertSame(1, $this->eventsOf('course.lessons_completed'));
    }

    // ------------------------------------------------------------------ a course WITH a valid assessment

    public function test_a_course_with_a_valid_assessment_does_not_complete_at_100_percent_it_is_awaiting_the_quiz(): void
    {
        $course = $this->assessedCourse(100, 2, 1);

        $body = $this->lesson(self::LEARNER, $course, 10002);

        $this->assertSame(100, $body['data']['progress_percent']);
        $this->assertFalse($body['data']['awaiting_assessment'], 'the assessment exists; the learner has to pass it');
        $this->assertSame('in-progress', $this->enrolment()->status);
        $this->assertNull($this->enrolment()->completed_at);
        $this->assertSame('In Progress', $this->assignment()->status, 'before: Completed at 100% although the quiz had not been taken (LMS-035)');
        $this->assertSame(100, (int) $this->assignment()->progress);
        $this->assertCount(0, $this->history());
        $this->assertSame(0, $this->eventsOf('course.lessons_completed'));
        $this->assertSame(0, $this->eventsOf('course.completed'));
        $this->assertSame('awaiting_assessment', $this->lifecycle()->syncLearner(self::ET, self::LEARNER, $course)['state']);
    }

    public function test_passing_the_quiz_completes_it_through_the_outcome_path_with_completed_at_and_one_assessment_history_row(): void
    {
        $this->app->instance(EvidenceSettings::class, EvidenceSettings::fixed(['evidence_mode' => 'automatic']));
        $this->evCompetency(5, 'Secure coding', [1]);
        $course = $this->assessedCourse(100, 2, 2);
        $this->lmsMap($course, 5, 3);

        $attemptId = $this->passTheQuiz($course);

        $enrolment = $this->enrolment();
        $this->assertSame('completed', $enrolment->status);
        $this->assertNotNull($enrolment->completed_at);
        $this->assertSame('2026-12-31', substr((string) $enrolment->end_date, 0, 10), 'the deadline survives the completion');
        $this->assertSame('Completed', $this->assignment()->status);
        $certificate = DB::table('lms_certificates')->first();
        $this->assertNotNull($certificate);
        $rows = $this->history();
        $this->assertCount(1, $rows);
        $this->assertSame('assessment', $rows[0]->source);
        $this->assertSame((int) $certificate->id, (int) $rows[0]->certificate_id);
        $this->assertSame(1, $this->eventsOf('course.completed'));
        $this->assertSame(0, $this->eventsOf('course.lessons_completed'));
        $this->assertGreaterThan(0, DB::table('competency_evidence')->where('source_type', 'lms_assessment')->where('source_id', $attemptId)->count(), 'a passed assessment DOES write evidence');

        // the outcome path run again for the same attempt adds nothing
        $attempt = DB::table('lms_quiz_attempt')->find($attemptId);
        app(CourseOutcomeService::class)->onAttemptSubmitted($attempt, self::ET, self::LEARNER);
        $this->assertCount(1, $this->history());
        $this->assertSame(1, DB::table('lms_certificates')->count());
    }

    public function test_a_learner_who_finished_a_lessons_only_course_and_later_passes_the_new_assessment_keeps_the_first_day_and_gets_a_second_history_row(): void
    {
        $this->app->instance(EvidenceSettings::class, EvidenceSettings::fixed(['evidence_mode' => 'automatic']));
        $course = $this->lessonsOnlyCourse(100, 2, 1);
        $this->lesson(self::LEARNER, $course, 10002);
        $firstDay = $this->enrolment()->completed_at;
        $this->assertSame('completed', $this->enrolment()->status);

        // the administrator adds the assessment the alert asked for
        DB::table('lms_course_settings')->insert(['course_id' => $course, 'sub_institute_id' => self::ET, 'passing_score' => 60]);
        $this->lmsPaper($course);
        $this->passTheQuiz($course);

        $this->assertSame($firstDay, $this->enrolment()->completed_at, 'completed_at is set once');
        $sources = $this->history()->pluck('source')->all();
        $this->assertSame(['lessons_only', 'assessment'], $sources);
        $this->assertSame(1, DB::table('lms_certificates')->count());
    }

    public function test_a_learner_holding_a_certificate_from_the_old_rule_is_left_alone(): void
    {
        $course = $this->lessonsOnlyCourse(89, 2, 1);
        DB::table('lms_certificates')->insert(['user_id' => self::LEARNER, 'course_id' => 89, 'certificate_number' => 'CERT-2026-00089-00063', 'status' => 'active', 'sub_institute_id' => self::ET]);
        DB::table('lms_content_progress')->insert(['user_id' => self::LEARNER, 'course_id' => $course, 'content_id' => 8902, 'status' => 'completed']);

        $result = $this->lifecycle()->syncLearner(self::ET, self::LEARNER, $course);

        $this->assertSame('certified', $result['state']);
        $this->assertSame('in-progress', $this->enrolment(self::LEARNER, 89)->status);
        $this->assertCount(0, $this->history(self::LEARNER, 89));
        $this->assertSame(0, $this->eventsOf('course.lessons_completed'));
    }

    // ------------------------------------------------------------------ the second door: POST /courses/{id}/complete

    public function test_marking_complete_at_zero_of_n_lessons_changes_nothing(): void
    {
        $course = $this->lessonsOnlyCourse(100, 3, 0);
        $before = [(array) $this->enrolment(), (array) $this->assignment()];

        $response = $this->learning()->completeCourse($this->req(self::LEARNER), $course);
        $body = $this->body($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($body['data']['marked_complete']);
        $this->assertSame('not_started', $body['data']['state']);
        $this->assertSame(0, $body['data']['progress_percent']);
        $this->assertSame(0, $body['data']['completed_content']);
        $this->assertSame(3, $body['data']['total_content']);
        $this->assertSame($before[0], (array) $this->enrolment(), 'the enrolment is exactly as it was, deadline included');
        $this->assertSame($before[1], (array) $this->assignment(), 'and so is the assignment');
        $this->assertSame('enrolled', $this->enrolment()->status);
        $this->assertSame(0, $this->eventsOf('course.completed') + $this->eventsOf('course.lessons_completed'));
        $this->assertCount(0, $this->history());
    }

    public function test_marking_complete_part_way_records_the_real_progress_and_does_not_complete(): void
    {
        $course = $this->lessonsOnlyCourse(100, 4, 1);

        $body = $this->body($this->learning()->completeCourse($this->req(self::LEARNER), $course));

        $this->assertFalse($body['data']['marked_complete']);
        $this->assertSame('in_progress', $body['data']['state']);
        $this->assertSame(25, $body['data']['progress_percent']);
        $this->assertSame('in-progress', $this->enrolment()->status);
        $this->assertSame('In Progress', $this->assignment()->status);
        $this->assertSame(25, (int) $this->assignment()->progress);
        $this->assertSame('2026-12-31', substr((string) $this->enrolment()->end_date, 0, 10));
    }

    public function test_marking_complete_with_every_lesson_done_completes_a_lessons_only_course_once_and_keeps_the_response_keys(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 2);

        $first = $this->body($this->learning()->completeCourse($this->req(self::LEARNER), $course));
        $second = $this->body($this->learning()->completeCourse($this->req(self::LEARNER), $course));

        $this->assertTrue($first['data']['marked_complete']);
        $this->assertSame('completed', $first['data']['state']);
        $this->assertTrue($first['data']['awaiting_assessment']);
        $this->assertFalse($first['data']['certificate_available']);
        $this->assertStringContainsString('not ready yet', $first['data']['certificate_blocked_reason']);
        foreach (['total_content', 'completed_content', 'total_sessions', 'attended_sessions', 'progress_percent', 'quiz_required', 'quiz_passed', 'awaiting_since'] as $key) {
            $this->assertArrayHasKey($key, $first['data'], 'the response key the front end may read: ' . $key);
        }
        $this->assertSame('completed', $this->enrolment()->status);
        $this->assertSame('2026-12-31', substr((string) $this->enrolment()->end_date, 0, 10), 'before: overwritten with today on every call (LMS-054)');
        $this->assertTrue($second['data']['marked_complete']);
        $this->assertCount(1, $this->history());
        $this->assertSame(1, $this->eventsOf('course.lessons_completed'));
        $this->assertSame(0, $this->eventsOf('course.completed'));
    }

    public function test_marking_complete_after_the_pass_settles_the_course_through_the_outcome_path_once(): void
    {
        $course = $this->assessedCourse(100, 2, 2);
        $paper = DB::table('question_paper')->where('subject_id', $course)->value('id');
        $this->lmsAttempt(self::LEARNER, $course, $paper, 90.0);   // passed, but nothing has settled the course yet

        $first = $this->body($this->learning()->completeCourse($this->req(self::LEARNER), $course));
        $this->learning()->completeCourse($this->req(self::LEARNER), $course);

        $this->assertTrue($first['data']['marked_complete']);
        $this->assertTrue($first['data']['certificate_available']);
        $this->assertSame('completed', $this->enrolment()->status);
        $this->assertSame(1, $this->eventsOf('course.completed'));
        $this->assertSame(1, DB::table('lms_certificates')->count());
        $this->assertSame(['assessment'], $this->history()->pluck('source')->all());
    }

    public function test_a_learner_cannot_complete_a_course_of_another_organisation_or_one_they_are_not_enrolled_on(): void
    {
        $this->lessonsOnlyCourse(100, 2, 2);

        $stranger = $this->learning()->completeCourse($this->req(900), 100);
        $colleague = $this->learning()->completeCourse($this->req(64), 100);

        $this->assertSame(404, $stranger->getStatusCode());
        $this->assertSame(404, $colleague->getStatusCode());
        $this->assertSame('in-progress', $this->enrolment()->status);
        $this->assertCount(0, $this->history());
    }

    // ------------------------------------------------------------------ the assignment mirrors the enrolment

    public function test_the_assignment_follows_the_enrolment_through_every_state(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 0);

        $this->assertSame('not_started', $this->lifecycle()->syncLearner(self::ET, self::LEARNER, $course)['state']);
        $this->assertSame(['enrolled', 'Not Started', 0], [$this->enrolment()->status, $this->assignment()->status, (int) $this->assignment()->progress]);

        $this->lesson(self::LEARNER, $course, 10001);
        $this->assertSame(['in-progress', 'In Progress', 50], [$this->enrolment()->status, $this->assignment()->status, (int) $this->assignment()->progress]);

        $this->lesson(self::LEARNER, $course, 10002);
        $this->assertSame(['completed', 'Completed', 100], [$this->enrolment()->status, $this->assignment()->status, (int) $this->assignment()->progress]);
    }

    public function test_opening_a_lesson_without_finishing_it_still_means_in_progress_as_it_always_has(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 0);

        $this->lesson(self::LEARNER, $course, 10001, 'in-progress');

        $this->assertSame('in-progress', $this->enrolment()->status);
        $this->assertSame('In Progress', $this->assignment()->status);
        $this->assertSame(0, (int) $this->assignment()->progress);
    }

    public function test_a_stale_completed_assignment_is_brought_back_in_line_when_the_enrolment_is_not_complete(): void
    {
        $course = $this->lessonsOnlyCourse(100, 3, 1);
        DB::table('lms_assignments')->where('user_id', self::LEARNER)->update(['status' => 'Completed', 'progress' => 100]);   // LMS-035: 16 such rows on live

        $this->lifecycle()->syncLearner(self::ET, self::LEARNER, $course);

        $this->assertSame('In Progress', $this->assignment()->status);
        $this->assertSame(33, (int) $this->assignment()->progress);
    }

    public function test_a_completed_enrolment_is_never_reopened_by_the_sync_and_its_assignment_is_made_to_agree(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 1);
        DB::table('lms_course_enroll')->where('user_id', self::LEARNER)->update(['status' => 'completed']);   // however it got there (an audited override, the old rule)

        $result = $this->lifecycle()->syncLearner(self::ET, self::LEARNER, $course);

        $this->assertSame('completed', $result['state']);
        $this->assertFalse($result['completed_now'], 'nothing completed it just now');
        $this->assertSame('completed', $this->enrolment()->status);
        $this->assertSame('Completed', $this->assignment()->status);
        $this->assertCount(0, $this->history(), 'the sync writes the ledger only for a completion it made');
    }

    public function test_the_sync_of_another_organisation_changes_nothing(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 2);
        $before = [(array) $this->enrolment(), (array) $this->assignment()];

        $result = $this->lifecycle()->syncLearner(self::EO, self::LEARNER, $course);

        $this->assertSame('none', $result['state']);
        $this->assertSame($before, [(array) $this->enrolment(), (array) $this->assignment()]);
        $this->assertCount(0, $this->history());
        $this->assertSame(0, DB::table('g2g_event')->count());

        // and an enrolment row stamped with the other organisation is not this organisation's to complete either
        DB::table('lms_course_enroll')->where('user_id', self::LEARNER)->update(['sub_institute_id' => self::EO]);
        $this->assertSame('none', $this->lifecycle()->syncLearner(self::ET, self::LEARNER, $course)['state']);
        $this->assertSame('in-progress', $this->enrolment()->status);

        // an old enrolment row with no organisation of its own (nullable on the real table) is still judged by the COURSE's organisation
        DB::table('lms_course_enroll')->where('user_id', self::LEARNER)->update(['sub_institute_id' => null]);
        $this->assertSame('none', $this->lifecycle()->syncLearner(self::EO, self::LEARNER, $course)['state']);
        $this->assertSame('in-progress', $this->enrolment()->status);
        $this->assertSame('completed', $this->lifecycle()->syncLearner(self::ET, self::LEARNER, $course)['state'], 'the owning organisation can');
    }

    public function test_two_callers_who_both_saw_the_enrolment_open_record_one_completion(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 2);
        $stale = $this->enrolment();   // what two racing requests would both have read: still in-progress
        $complete = new \ReflectionMethod(CourseLifecycle::class, 'completeLessonsOnly');

        $first = $complete->invoke($this->lifecycle(), self::ET, self::LEARNER, $course, $stale);
        $second = $complete->invoke($this->lifecycle(), self::ET, self::LEARNER, $course, $stale);

        $this->assertTrue($first);
        $this->assertFalse($second, 'the conditional UPDATE is the lock: only the call that changed the row goes on to write the ledger');
        $this->assertCount(1, $this->history());
    }

    public function test_a_request_waiting_for_approval_and_a_person_not_enrolled_are_not_synced(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 2);
        DB::table('lms_course_enroll')->where('user_id', self::LEARNER)->update(['status' => 'pending']);

        $this->assertSame('none', $this->lifecycle()->syncLearner(self::ET, self::LEARNER, $course)['state']);
        $this->assertSame('none', $this->lifecycle()->syncLearner(self::ET, 64, $course)['state']);
        $this->assertSame('pending', $this->enrolment()->status);
    }

    // ------------------------------------------------------------------ sessions (D2) through the real session calls

    private function sessionOn(int $course): int
    {
        return (int) DB::table('lms_virtual_classroom')->insertGetId(['course_id' => $course, 'room_name' => 'Workshop', 'sub_institute_id' => self::ET, 'event_date' => '2099-01-01']);
    }

    public function test_a_session_a_learner_registers_for_holds_the_course_open_until_it_is_attended_and_attendance_completes_it(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 1);
        $session = $this->sessionOn($course);

        $registered = $this->sessions()->register($this->req(self::LEARNER), $session);
        $this->assertSame(201, $registered->getStatusCode());
        $this->assertSame(['in-progress', 'In Progress', 33], [$this->enrolment()->status, $this->assignment()->status, (int) $this->assignment()->progress], 'registering put a session in the denominator (LMS-045)');

        $this->lesson(self::LEARNER, $course, 10002);
        $this->assertSame('in-progress', $this->enrolment()->status, '2 of 3: the session is still outstanding');
        $this->assertSame(67, (int) $this->assignment()->progress);
        $this->assertSame(0, $this->eventsOf('course.lessons_completed'));

        $marked = $this->sessions()->markAttendance($this->req(self::ADMIN, 'POST', ['user_ids' => [self::LEARNER], 'status' => 'attended']), $session);

        $this->assertSame(200, $marked->getStatusCode());
        $this->assertSame(['completed', 'Completed', 100], [$this->enrolment()->status, $this->assignment()->status, (int) $this->assignment()->progress]);
        $this->assertCount(1, $this->history());
        $this->assertSame(1, $this->eventsOf('course.lessons_completed'));
        $this->assertSame(self::ADMIN, (int) DB::table('g2g_event')->where('type', 'course.lessons_completed')->value('actor_id'), 'the person who marked the attendance');
    }

    public function test_cancelling_the_registration_that_was_holding_the_course_open_lets_it_complete(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 1);
        $session = $this->sessionOn($course);
        $this->sessions()->register($this->req(self::LEARNER), $session);
        $this->lesson(self::LEARNER, $course, 10002);
        $this->assertSame('in-progress', $this->enrolment()->status);

        $cancelled = $this->sessions()->cancelRegistration($this->req(self::LEARNER, 'DELETE'), $session);

        $this->assertSame(200, $cancelled->getStatusCode());
        $this->assertSame('completed', $this->enrolment()->status);
        $this->assertSame(1, $this->eventsOf('course.lessons_completed'));
    }

    public function test_a_course_that_switched_sessions_off_is_not_held_open_by_one(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 1);
        DB::table('lms_course_settings')->insert(['course_id' => $course, 'sub_institute_id' => self::ET, 'sessions_count' => 0]);
        $session = $this->sessionOn($course);
        $this->sessions()->register($this->req(self::LEARNER), $session);
        $this->assertSame(['in-progress', 50], [$this->enrolment()->status, (int) $this->assignment()->progress], 'registering changes no figure when sessions do not count');

        $this->lesson(self::LEARNER, $course, 10002);

        $this->assertSame('completed', $this->enrolment()->status, 'the unattended session does not hold the course open');
        $this->assertSame(0, $this->body($this->learning()->completeCourse($this->req(self::LEARNER), $course))['data']['total_sessions']);
    }

    public function test_a_failure_of_the_event_store_does_not_turn_a_saved_attendance_into_a_500(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 2);
        DB::table('lms_course_enroll')->where('user_id', self::LEARNER)->update(['status' => 'in-progress']);
        $session = $this->sessionOn($course);
        DB::table('lms_session_registrations')->insert(['session_id' => $session, 'user_id' => self::LEARNER, 'status' => 'registered', 'sub_institute_id' => self::ET]);
        Schema::drop('g2g_event');

        $response = $this->sessions()->markAttendance($this->req(self::ADMIN, 'POST', ['user_ids' => [self::LEARNER], 'status' => 'attended']), $session);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('attended', DB::table('lms_session_registrations')->where('session_id', $session)->value('status'), 'the attendance is saved');
    }

    // ------------------------------------------------------------------ the quiz gate counts lessons the same way

    public function test_the_quiz_stays_closed_while_a_lesson_added_after_a_deleted_one_is_not_done(): void
    {
        $course = $this->assessedCourse(100, 2, 2);
        // lesson 2 is replaced by a new lesson 3: the learner's row for 2 is still there
        DB::table('content_master')->where('id', 10002)->update(['deleted_at' => now()]);
        DB::table('content_master')->insert(['id' => 10003, 'subject_id' => $course, 'title' => 'Lesson 3', 'sub_institute_id' => self::ET]);

        $response = $this->quiz()->start($this->req(self::LEARNER), $course);

        $this->assertSame(422, $response->getStatusCode(), 'before: 2 progress rows for 2 lessons, so the gate was open although the new lesson was never done');
        $this->assertStringContainsString('Finish all 2 lessons', $this->body($response)['message']);
    }

    public function test_the_my_learning_list_counts_only_live_lessons_and_honours_the_sessions_setting(): void
    {
        $course = $this->lessonsOnlyCourse(100, 3, 3);
        DB::table('lms_course_enroll')->where('user_id', self::LEARNER)->update(['created_at' => '2026-12-01 09:00:00']);
        DB::table('content_master')->where('id', 10001)->update(['deleted_at' => now()]);   // a lesson the learner did is deleted
        $session = (int) DB::table('lms_virtual_classroom')->insertGetId(['course_id' => $course, 'room_name' => 'Workshop', 'sub_institute_id' => self::ET, 'event_date' => '2099-01-01']);
        DB::table('lms_session_registrations')->insert(['session_id' => $session, 'user_id' => self::LEARNER, 'status' => 'registered', 'sub_institute_id' => self::ET]);

        $resp = $this->body($this->learning()->courses($this->req(self::LEARNER, "GET"))); $this->assertArrayHasKey("data", $resp, json_encode($resp)); $row = $resp["data"][0];

        $this->assertSame(2, $row['total_content']);
        $this->assertSame(2, $row['completed_content'], 'before: 3 progress rows counted for a course that now has 2 lessons');
        $this->assertSame(1, $row['total_sessions']);
        $this->assertSame(67, $row['progress_percent'], '2 of 3 items: the registered session is outstanding');

        DB::table('lms_course_settings')->insert(['course_id' => $course, 'sub_institute_id' => self::ET, 'sessions_count' => 0]);
        $off = $this->body($this->learning()->courses($this->req(self::LEARNER, 'GET')))['data'][0];
        $this->assertSame(0, $off['total_sessions']);
        $this->assertSame(100, $off['progress_percent']);
    }

    // ------------------------------------------------------------------ the helpers an override and the outcome path use

    public function test_an_audited_override_leaves_completed_at_and_one_history_row_and_a_repeat_adds_nothing(): void
    {
        $course = $this->lessonsOnlyCourse(100, 3, 0);
        $enrolment = $this->enrolment();
        DB::table('lms_course_enroll')->where('id', $enrolment->id)->update(['status' => 'completed']);   // the controller's own write

        $this->lifecycle()->recordOverride(self::ET, self::LEARNER, $course, 'enrolled', (int) $enrolment->id);
        $stamped = $this->enrolment()->completed_at;
        $this->lifecycle()->recordOverride(self::ET, self::LEARNER, $course, 'completed', (int) $enrolment->id);   // completed -> completed: nothing happened

        $this->assertNotNull($stamped);
        $this->assertSame(['override'], $this->history()->pluck('source')->all());
        $this->assertSame($stamped, $this->enrolment()->completed_at);
    }

    public function test_the_quiet_sync_never_raises_and_says_it_failed(): void
    {
        $course = $this->lessonsOnlyCourse(100, 2, 2);
        Schema::drop('content_master');

        $result = $this->lifecycle()->syncLearnerQuietly(self::ET, self::LEARNER, $course);

        $this->assertSame('none', $result['state']);
        $this->assertTrue($result['error']);
    }
}
