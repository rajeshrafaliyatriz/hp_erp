<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\LmsLearningController;
use App\Http\Controllers\Api\LmsQuizController;
use App\Services\Competency\EvidenceSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsEvidenceWorld;
use Tests\TestCase;

/**
 * Track EV-A steps S4 and S5 (7 Dec 2026): the learner's three doors - the quiz result, "Mark as complete" and "Claim certificate" - through the REAL controllers with real Sanctum tokens
 * on the in-memory tables.
 *
 * What the audit found and this proves fixed: a course with no quiz certified on lessons alone (the quiz gate answered "passed" when no paper existed); two certificate doors that did not
 * know each other; a pass that set the level from the SCORE. Regression tests 1, 3, 6 and 12 of EVIDENCE-ARCHITECTURE.md section 5 meet the controllers here.
 */
class CourseOutcomeControllersTest extends TestCase
{
    use BuildsEvidenceWorld;

    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEvidenceBase();
        $this->buildEvidenceTable(true);
        $this->buildLmsWorld(true);
        $this->buildLmsIdentity();
        foreach ([63, 64, 900] as $id) {
            $this->tokens[$id] = $this->lmsToken($id);
        }
        // the extra tables the course payload reads
        Schema::create('hrms_departments', function ($t) {
            $t->bigIncrements('id');
            $t->string('department')->nullable();
        });
        Schema::create('chapter_master', function ($t) {
            $t->bigIncrements('id');
            $t->string('chapter_name')->nullable();
            $t->text('chapter_desc')->nullable();
            $t->unsignedBigInteger('standard_id')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->integer('sort_order')->nullable();
            $t->integer('show_hide')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_content_category', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('category_name')->nullable();
            $t->integer('status')->default(1);
            $t->integer('sort_order')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        foreach (['chapter_id' => 'unsignedBigInteger', 'description' => 'text', 'filename' => 'text', 'file_type' => 'string', 'file_size' => 'string', 'url' => 'text', 'content_category' => 'string'] as $column => $type) {
            Schema::table('content_master', fn ($t) => $t->{$type}($column)->nullable());
        }
        Schema::table('content_master', function ($t) {
            $t->integer('sort_order')->nullable();
            $t->integer('show_hide')->nullable();
        });
    }

    private function req(int $userId, string $method, string $uri, array $params = []): Request
    {
        $request = Request::create($uri, $method, $params);
        $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$userId]);

        return $request;
    }

    private function learning(): LmsLearningController
    {
        return app(LmsLearningController::class);
    }

    private function quiz(): LmsQuizController
    {
        return app(LmsQuizController::class);
    }

    private function body($response): array
    {
        return json_decode((string) $response->getContent(), true);
    }

    private function automatic(): void
    {
        $this->app->instance(EvidenceSettings::class, EvidenceSettings::fixed(['evidence_mode' => 'automatic']));
    }

    /** A course with a valid assessment mapped to competency 5 at level 3; learner 63 has finished the lessons. Returns the course id. */
    private function assessedCourse(int $course = 100, array $settings = ['passing_score' => 60]): int
    {
        $this->lmsCourse($course, self::ET, 2, $settings);
        $this->lmsPaper($course);
        $this->lmsMap($course, 5, 3);
        $this->lmsLearner(63, $course);

        return $course;
    }

    /** @return array<int, int> question id => the id of its correct option */
    private function correctAnswers(int $course): array
    {
        $paper = DB::table('question_paper')->where('subject_id', $course)->orderByDesc('id')->first();
        $answers = [];
        foreach (explode(',', $paper->question_ids) as $q) {
            $answers[(int) $q] = (int) DB::table('answer_master')->where('question_id', $q)->where('correct_answer', 1)->value('id');
        }

        return $answers;
    }

    public function test_sitting_and_passing_the_quiz_issues_one_certificate_evidence_and_the_course_level_not_the_score_level(): void
    {
        $this->automatic();
        $items = $this->evCompetency(5, 'Secure coding', [1]);
        $course = $this->assessedCourse();

        $started = $this->body($this->quiz()->start($this->req(63, 'POST', '/api/lms/learning/courses/100/quiz/start'), $course));
        $this->assertTrue($started['status']);
        $attemptId = $started['data']['attempt_id'];

        $response = $this->quiz()->submit($this->req(63, 'POST', '/x', ['answers' => $this->correctAnswers($course)]), $attemptId);
        $body = $this->body($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($body['data']['passed']);
        $this->assertEquals(100.0, $body["data"]["percent"]);
        $this->assertSame(0, $body['data']['ratings_pending']);
        $this->assertTrue($body['data']['certificate_available']);
        $this->assertSame(1, DB::table('lms_certificates')->count());
        $this->assertSame(1, DB::table('competency_evidence')->where('source_type', 'lms_assessment')->where('source_id', $attemptId)->count());
        $this->assertSame(3, (int) $this->evRatingOf(63, $items[0])->rating, '100 percent on a level-3 course writes 3, never 5');

        // the attempt cannot be submitted twice, and the certificate is claimable once and returned afterwards
        $this->assertSame(422, $this->quiz()->submit($this->req(63, 'POST', '/x', ['answers' => $this->correctAnswers($course)]), $attemptId)->getStatusCode());
        $claim = $this->learning()->issueCertificate($this->req(63, 'POST', '/api/lms/learning/certificates', ['course_id' => $course]));
        $this->assertSame(200, $claim->getStatusCode());
        $this->assertSame('Certificate already issued', $this->body($claim)['message']);
        $this->assertSame(1, DB::table('lms_certificates')->count());
    }

    public function test_a_failed_attempt_records_nothing_and_a_pass_inside_the_limit_still_certifies(): void
    {
        $this->automatic();
        $items = $this->evCompetency(5, 'Secure coding', [1]);
        $course = $this->assessedCourse();
        $wrong = array_map(fn ($id) => $id + 9999, $this->correctAnswers($course));

        $first = $this->body($this->quiz()->start($this->req(63, 'POST', '/x'), $course))['data']['attempt_id'];
        $failed = $this->body($this->quiz()->submit($this->req(63, 'POST', '/x', ['answers' => $wrong]), $first));
        $this->assertFalse($failed['data']['passed']);
        $this->assertFalse($failed['data']['certificate_available']);
        $this->assertSame(0, DB::table('competency_evidence')->count());
        $this->assertSame(0, DB::table('lms_certificates')->count());
        $this->assertNull($this->evRatingOf(63, $items[0]));

        $second = $this->body($this->quiz()->start($this->req(63, 'POST', '/x'), $course))['data']['attempt_id'];
        $this->quiz()->submit($this->req(63, 'POST', '/x', ['answers' => $this->correctAnswers($course)]), $second);
        $this->assertSame(1, DB::table('lms_certificates')->count());
        $this->assertSame($second, (int) DB::table('competency_evidence')->where('source_type', 'lms_assessment')->value('source_id'));
    }

    public function test_a_quiz_that_is_not_a_valid_assessment_cannot_be_started_and_a_course_with_no_settings_row_does_not_break_the_screen(): void
    {
        // a paper exists but the course has no settings row at all (83 of 90 live courses): no pass mark, so not a valid assessment
        $course = $this->lmsCourse(101);
        $this->lmsPaper($course);
        $this->lmsLearner(63, $course);

        $shown = $this->body($this->quiz()->show($this->req(63, 'GET', '/x'), $course));
        $this->assertTrue($shown['status']);
        $this->assertFalse($shown['data']['can_start']);
        $this->assertStringContainsString('not ready yet', $shown['data']['locked_reason']);

        $start = $this->quiz()->start($this->req(63, 'POST', '/x'), $course);
        $this->assertSame(422, $start->getStatusCode());
        $this->assertStringContainsString('not ready yet', $this->body($start)['message']);
        $this->assertSame(0, DB::table('lms_quiz_attempt')->count(), 'no attempt is opened that could never certify');

        // a course with no paper at all says why there is no quiz, so the player can show "awaiting assessment" instead of offering the certificate
        $bare = $this->lmsCourse(109);
        $this->lmsLearner(63, $bare);
        $none = $this->body($this->quiz()->show($this->req(63, 'GET', '/x'), $bare))['data'];
        $this->assertFalse($none['has_quiz']);
        $this->assertFalse($none['assessment_valid']);
        $this->assertSame('no_paper', $none['assessment_reason']);
    }

    public function test_the_claim_with_no_assessment_issues_nothing_and_says_the_assessment_is_not_ready(): void
    {
        $this->lmsCourse(102);
        $this->lmsLearner(63, 102);

        $response = $this->learning()->issueCertificate($this->req(63, 'POST', '/x', ['course_id' => 102]));
        $body = $this->body($response);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertFalse($body['status']);
        $this->assertStringContainsString('not ready yet', $body['message']);
        $this->assertStringContainsString('Your progress is saved', $body['message']);
        $this->assertTrue($body['data']['awaiting_assessment']);
        $this->assertSame(0, DB::table('lms_certificates')->count());
        $this->assertSame(0, DB::table('competency_evidence')->count());
        $this->assertNotNull(DB::table('lms_course_enroll')->value('awaiting_assessment_since'));
        $this->assertSame(2, DB::table('lms_content_progress')->where('status', 'completed')->count(), 'progress is kept');
    }

    public function test_the_claim_keeps_its_old_sentences_for_lessons_the_quiz_and_a_course_that_issues_no_certificate(): void
    {
        // lessons outstanding
        $this->lmsCourse(103, self::ET, 3, ['passing_score' => 60]);
        $this->lmsPaper(103);
        $this->lmsLearner(63, 103, self::ET, 1);
        $lessons = $this->learning()->issueCertificate($this->req(63, 'POST', '/x', ['course_id' => 103]));
        $this->assertSame(422, $lessons->getStatusCode());
        $this->assertSame('Finish every lesson in this course before claiming the certificate.', $this->body($lessons)['message']);
        $this->assertSame(1, $this->body($lessons)['data']['completed_content']);

        // quiz not taken
        $this->claimCourse(104);
        $notTaken = $this->learning()->issueCertificate($this->req(64, 'POST', '/x', ['course_id' => 104]));
        $this->assertSame(422, $notTaken->getStatusCode());
        $this->assertSame('Take the course quiz before claiming the certificate.', $this->body($notTaken)['message']);

        // a course that issues no certificate
        $this->lmsCourse(105, self::ET, 2, ['passing_score' => 60, 'issue_certificate' => 0]);
        [$paper] = $this->lmsPaper(105);
        $this->lmsLearner(63, 105);
        $this->lmsAttempt(63, 105, $paper, 90.0);
        $off = $this->learning()->issueCertificate($this->req(63, 'POST', '/x', ['course_id' => 105]));
        $this->assertSame(422, $off->getStatusCode());
        $this->assertSame('This course does not issue a certificate.', $this->body($off)['message']);
        $this->assertSame(0, DB::table('lms_certificates')->count());
    }

    private function claimCourse(int $course): void
    {
        $this->lmsCourse($course, self::ET, 2, ['passing_score' => 60]);
        $this->lmsPaper($course);
        $this->lmsLearner(64, $course);
    }

    public function test_the_claim_after_a_pass_is_the_one_certificate_and_another_organisation_cannot_claim_this_course(): void
    {
        $course = $this->assessedCourse();
        [$paper] = [DB::table('question_paper')->where('subject_id', $course)->value('id')];
        $this->lmsAttempt(63, $course, $paper, 85.0);

        $stranger = $this->learning()->issueCertificate($this->req(900, 'POST', '/x', ['course_id' => $course]));
        $this->assertSame(404, $stranger->getStatusCode());
        $this->assertSame(0, DB::table('lms_certificates')->count());

        $issued = $this->learning()->issueCertificate($this->req(63, 'POST', '/x', ['course_id' => $course]));
        $this->assertSame(201, $issued->getStatusCode());
        $this->assertSame('Certificate issued', $this->body($issued)['message']);
        $data = $this->body($issued)['data'];
        $this->assertStringStartsWith('CERT-', $data['certificate_number']);
        $this->assertSame('active', $data['status']);
        $this->assertSame(1, DB::table('lms_certificates')->count());
        $this->assertSame('completed', DB::table('lms_course_enroll')->value('status'));
        $this->assertSame(1, DB::table('competency_evidence')->where('source_type', 'lms_certificate')->count());
    }

    public function test_a_certificate_issued_before_these_rules_stays_valid_and_is_returned_on_a_course_with_no_assessment(): void
    {
        $this->lmsCourse(89);
        $this->lmsLearner(63, 89);
        DB::table('lms_certificates')->insert(['user_id' => 63, 'course_id' => 89, 'certificate_number' => 'CERT-2026-00089-00063', 'status' => 'active', 'sub_institute_id' => self::ET]);

        $response = $this->learning()->issueCertificate($this->req(63, 'POST', '/x', ['course_id' => 89]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Certificate already issued', $this->body($response)['message']);
        $this->assertSame(1, DB::table('lms_certificates')->count());
        $this->assertNull(DB::table('lms_course_enroll')->value('awaiting_assessment_since'));
    }

    public function test_marking_a_course_complete_with_no_assessment_records_the_declaration_but_not_the_announcement_and_says_awaiting(): void
    {
        $this->lmsCourse(106);
        $this->lmsLearner(63, 106);

        $body = $this->body($this->learning()->completeCourse($this->req(63, 'POST', '/x'), 106));

        $this->assertTrue($body['status']);
        $this->assertFalse($body['data']['certificate_available']);
        $this->assertTrue($body['data']['awaiting_assessment']);
        $this->assertStringContainsString('not ready yet', $body['data']['certificate_blocked_reason']);
        $this->assertSame('completed', DB::table('lms_course_enroll')->value('status'), 'the declaration itself is still recorded');
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'course.completed')->count(), 'but a course that cannot certify is not announced as completed');
        $this->assertSame(0, DB::table('lms_certificates')->count());
    }

    public function test_marking_complete_after_a_pass_announces_it_once(): void
    {
        $course = $this->assessedCourse();
        $paper = DB::table('question_paper')->where('subject_id', $course)->value('id');
        $this->lmsAttempt(63, $course, $paper, 90.0);

        $first = $this->body($this->learning()->completeCourse($this->req(63, 'POST', '/x'), $course));
        $this->body($this->learning()->completeCourse($this->req(63, 'POST', '/x'), $course));

        $this->assertTrue($first['data']['certificate_available']);
        $this->assertFalse($first['data']['awaiting_assessment']);
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'course.completed')->count());
    }

    public function test_the_course_payload_says_whether_the_learner_is_awaiting_an_assessment(): void
    {
        $this->lmsCourse(107);
        $this->lmsLearner(63, 107);
        $this->learning()->issueCertificate($this->req(63, 'POST', '/x', ['course_id' => 107]));   // the finished learner is marked

        $full = $this->body($this->learning()->course($this->req(63, 'GET', '/x'), 107));
        $this->assertArrayHasKey('data', $full, json_encode($full));
        $data = $full['data'];

        $this->assertTrue($data['awaiting_assessment']);
        $this->assertSame('2026-12-03 10:00:00', $data['awaiting_since']);
        $this->assertStringContainsString('3 Dec', $data['certificate_blocked_reason']);
        $this->assertStringContainsString('not ready yet', $data['certificate_blocked_reason']);

        // a learner who has not finished is not awaiting anything
        $this->lmsLearner(64, 107, self::ET, 1);
        $other = $this->body($this->learning()->course($this->req(64, 'GET', '/x'), 107))['data'];
        $this->assertFalse($other['awaiting_assessment']);
        $this->assertNull($other['awaiting_since']);
    }

    public function test_the_last_lesson_marks_the_learner_awaiting_when_the_course_has_no_valid_assessment(): void
    {
        $this->lmsCourse(108);
        $enrol = $this->lmsLearner(63, 108, self::ET, 1);
        $last = DB::table('content_master')->where('subject_id', 108)->orderByDesc('id')->value('id');

        $response = $this->learning()->saveProgress($this->req(63, 'POST', '/x', ['course_id' => 108, 'content_id' => $last, 'status' => 'completed']));
        $body = $this->body($response);

        $this->assertTrue($body['status']);
        $this->assertSame(100, $body['data']['progress_percent']);
        $this->assertTrue($body['data']['awaiting_assessment']);
        $this->assertNotNull(DB::table('lms_course_enroll')->where('id', $enrol)->value('awaiting_assessment_since'));
        $this->assertSame(0, DB::table('lms_certificates')->count());
    }
}
