<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\LmsAssessmentController;
use App\Http\Controllers\Api\LmsCourseController;
use App\Services\Lms\CourseAlerts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsCourseAlertWorld;
use Tests\TestCase;

/**
 * Track EV-B (7 Dec 2026): the places where an author's work changes whether a course has a valid assessment look at the course's alert - the REAL LmsCourseController (activate in bulk,
 * save, remove) and the REAL LmsAssessmentController (create the paper, add and remove a question) with real tokens. Each save is read back from the alert row.
 *
 * Regression test 2 of the audit (publish: the alert resolves and each waiting learner is told once) and test 1 (activating a course with lessons and no assessment raises one alert), met
 * at the controllers. Which KIND of check this is: a feature test on in-memory tables; the author's own save is never undone by a failure of the alert (pinned below).
 */
class CourseAlertHooksTest extends TestCase
{
    use BuildsCourseAlertWorld;

    /** @var array<int, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAlertWorld();

        // the columns the two controllers write beyond what the shared test world builds
        Schema::table('question_paper', function ($t) {
            $t->unsignedBigInteger('standard_id')->nullable();
            $t->string('attempt_allowed')->nullable();
            $t->dateTime('open_date')->nullable();
            $t->dateTime('close_date')->nullable();
            $t->integer('shuffle_question')->default(0);
            $t->integer('show_feedback')->default(0);
            $t->string('exam_type')->nullable();
            $t->integer('total_ques')->nullable();
            $t->integer('total_marks')->nullable();
            $t->string('syear')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
        });
        Schema::table('lms_question_master', function ($t) {
            $t->unsignedBigInteger('question_type_id')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->unsignedBigInteger('standard_id')->nullable();
            $t->integer('status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->dateTime('created_on')->nullable();
        });
        Schema::table('answer_master', function ($t) {
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
        });
        Schema::table('sub_std_map', function ($t) {
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('short_name')->nullable();
            $t->string('subject_code')->nullable();
            $t->string('jobrole')->nullable();
            $t->string('proficiency')->nullable();
            $t->integer('sort_order')->nullable();
            $t->string('allow_grades')->nullable();
            $t->string('allow_content')->nullable();
            $t->string('elective_subject')->nullable();
            $t->string('add_content')->nullable();
            $t->string('display_image')->nullable();
            $t->timestamps();
        });
        Schema::table('lms_course_settings', function ($t) {
            $t->text('description')->nullable();
            $t->integer('duration_minutes')->nullable();
            $t->string('language')->nullable();
            $t->boolean('is_mandatory')->default(false);
            $t->boolean('discussion_enabled')->default(false);
            $t->string('visibility')->nullable();
            $t->string('certificate_template')->nullable();
            $t->boolean('recert_alerts')->default(false);
            $t->string('enrollment_rule')->nullable();
            $t->text('restrict_departments')->nullable();
            $t->text('restrict_roles')->nullable();
            $t->dateTime('available_from')->nullable();
            $t->dateTime('available_until')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('department')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_course_prerequisites', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('prerequisite_course_id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('hrms_departments')->insert(['id' => 5, 'sub_institute_id' => self::ET, 'department' => 'Operations']);

        foreach ([28, 63] as $id) {
            $this->tokens[$id] = $this->lmsToken($id);
        }
    }

    private function req(int $userId, string $method, string $uri, array $params = []): Request
    {
        $request = Request::create($uri, $method, $params);
        $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$userId]);

        return $request;
    }

    private function body($response): array
    {
        return json_decode((string) $response->getContent(), true);
    }

    private function courses(): LmsCourseController
    {
        return app(LmsCourseController::class);
    }

    private function papers(): LmsAssessmentController
    {
        return app(LmsAssessmentController::class);
    }

    public function test_activating_a_course_with_lessons_and_no_assessment_raises_its_alert_and_switching_it_off_closes_it(): void
    {
        $course = $this->lmsCourse(10, self::ET, 2, ['passing_score' => 60]);
        DB::table('sub_std_map')->where('id', $course)->update(['status' => 0]);   // a draft: nothing to alert yet
        $this->assertNull($this->alertOf($course));

        $this->assertSame(200, $this->courses()->bulk($this->req(28, 'POST', '/x', ['action' => 'activate', 'ids' => [$course]]))->getStatusCode());
        $alert = $this->alertOf($course);
        $this->assertNotNull($alert, 'read back: the activation raised the alert');
        $this->assertSame('open', $alert->status);
        $this->assertSame('no_paper', $alert->reason);
        $this->assertCount(1, $this->keysOf(CourseAlerts::EVENT_MISSING));

        $this->courses()->bulk($this->req(28, 'POST', '/x', ['action' => 'deactivate', 'ids' => [$course]]));
        $this->assertSame('resolved', $this->alertOf($course)->status, 'a course that is not active needs no assessment');
        $this->assertSame('course_inactive', $this->alertOf($course)->reason);
    }

    public function test_removing_a_course_closes_its_alert(): void
    {
        $course = $this->lmsCourse(11, self::ET, 2, ['passing_score' => 60]);
        app(\App\Services\Lms\CourseAssessmentGate::class)->sync(self::ET, $course);
        $this->assertSame('open', $this->alertOf($course)->status);

        $this->assertSame(200, $this->courses()->destroy($this->req(28, 'DELETE', '/x'), $course)->getStatusCode());

        $this->assertSame('resolved', $this->alertOf($course)->status);
        $this->assertSame('course_removed', $this->alertOf($course)->reason);
    }

    public function test_creating_the_assessment_then_adding_a_question_then_removing_it_moves_the_alert_through_every_state(): void
    {
        $course = $this->lmsCourse(12, self::ET, 2, ['passing_score' => 60]);
        $this->lmsLearner(63, $course);
        $gate = app(\App\Services\Lms\CourseAssessmentGate::class);
        $gate->syncLearner(self::ET, 63, $course);   // the learner finished and waits
        $this->assertSame('no_paper', $this->alertOf($course)->reason);

        // 1. create the paper: still no question, so still no valid assessment
        $created = $this->papers()->store($this->req(28, 'POST', '/x', ['course_id' => $course, 'paper_name' => 'Final quiz']));
        $this->assertSame(201, $created->getStatusCode());
        $paperId = (int) $this->body($created)['data']['id'];
        $storedAttempts = DB::table('question_paper')->where('id', $paperId)->value('attempt_allowed');
        $this->assertNotNull($storedAttempts, 'blank attempts must be persisted, not passed as NULL');
        $this->assertSame(0, (int) $storedAttempts, 'blank attempts use the existing Unlimited sentinel');
        $this->assertSame('no_questions', $this->alertOf($course)->reason, 'read back: the reason follows the work');
        $this->assertSame('open', $this->alertOf($course)->status);

        // 2. add a question: valid. The alert resolves and the waiting learner is told once
        $added = $this->papers()->storeQuestion($this->req(28, 'POST', '/x', [
            'question_title' => 'What is the first step?', 'points' => 1,
            'options' => [['answer' => 'Isolate the area', 'correct' => true], ['answer' => 'Ignore it', 'correct' => false]],
        ]), $paperId);
        $this->assertSame(201, $added->getStatusCode());
        $questionId = (int) $this->body($added)['data']['id'];
        $alert = $this->alertOf($course);
        $this->assertSame('resolved', $alert->status);
        $this->assertSame($paperId, (int) $alert->paper_id);
        $this->assertSame(28, (int) $alert->resolved_by, 'the person who published it');
        $this->assertCount(1, $this->keysOf(CourseAlerts::EVENT_READY));
        $this->assertNotNull(DB::table('lms_course_enroll')->where('user_id', 63)->value('assessment_ready_notified_at'));

        // 3. a second question and an edit tell nobody again
        $this->papers()->storeQuestion($this->req(28, 'POST', '/x', ['question_title' => 'Another?', 'options' => [['answer' => 'Yes', 'correct' => true], ['answer' => 'No']]]), $paperId);
        $this->assertCount(1, $this->keysOf(CourseAlerts::EVENT_READY), 'once');

        // 4. removing the questions reopens it with one new notice
        $ids = array_filter(explode(',', (string) DB::table('question_paper')->where('id', $paperId)->value('question_ids')));
        foreach ($ids as $qid) {
            $this->assertSame(200, $this->papers()->destroyQuestion($this->req(28, 'DELETE', '/x'), $paperId, (int) $qid)->getStatusCode());
        }
        $reopened = $this->alertOf($course);
        $this->assertSame('open', $reopened->status);
        $this->assertSame(2, (int) $reopened->raise_count);
        $this->assertSame('no_questions', $reopened->reason);
        $this->assertCount(2, $this->keysOf(CourseAlerts::EVENT_MISSING));

        // 5. deleting the paper changes the reason to "no assessment"
        $this->assertSame(200, $this->papers()->destroy($this->req(28, 'DELETE', '/x'), $paperId)->getStatusCode());
        $this->assertSame('no_paper', $this->alertOf($course)->reason);
        $this->assertGreaterThan(0, $questionId);
    }

    public function test_saving_the_course_with_a_pass_mark_resolves_a_no_pass_mark_alert(): void
    {
        $course = $this->lmsCourse(13, self::ET, 2);   // no settings row: no pass mark
        $this->lmsPaper($course);
        app(\App\Services\Lms\CourseAssessmentGate::class)->sync(self::ET, $course);
        $this->assertSame('no_pass_mark', $this->alertOf($course)->reason);

        $saved = $this->courses()->update($this->req(28, 'PUT', '/x', [
            'display_name' => 'Course 13', 'standard_id' => 5, 'status' => 1,
            'settings' => ['passing_score' => 60, 'visibility' => 'all', 'enrollment_rule' => 'open'],
        ]), $course);

        $this->assertSame(200, $saved->getStatusCode(), (string) $saved->getContent());
        $this->assertSame(60, (int) DB::table('lms_course_settings')->where('course_id', $course)->value('passing_score'));
        $this->assertSame('resolved', $this->alertOf($course)->status, 'read back: the pass mark made the assessment valid');
    }

    public function test_a_failure_of_the_alert_never_costs_the_author_their_save(): void
    {
        $course = $this->lmsCourse(14, self::ET, 2, ['passing_score' => 60]);
        Schema::drop('content_master');   // the alert's own look at the course now throws (the lesson count): the author's save must not

        $created = $this->papers()->store($this->req(28, 'POST', '/x', ['course_id' => $course, 'paper_name' => 'Quiz']));

        $this->assertSame(201, $created->getStatusCode());
        $this->assertSame(1, DB::table('question_paper')->where('subject_id', $course)->count(), 'the paper is saved');
    }

    public function test_another_organisations_administrator_cannot_move_this_organisations_alert(): void
    {
        $course = $this->lmsCourse(15, self::ET, 2, ['passing_score' => 60]);
        app(\App\Services\Lms\CourseAssessmentGate::class)->sync(self::ET, $course);
        $before = (array) $this->alertOf($course);
        $this->tokens[901] = $this->lmsToken(901);

        $this->assertSame(404, $this->papers()->store($this->req(901, 'POST', '/x', ['course_id' => $course, 'paper_name' => 'Intruder']))->getStatusCode());
        $this->assertSame(404, $this->courses()->destroy($this->req(901, 'DELETE', '/x'), $course)->getStatusCode());

        $this->assertSame($before, (array) $this->alertOf($course), 'the alert is as it was');
    }
}
