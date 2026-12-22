<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AiCourseController;
use App\Http\Controllers\Api\LmsCourseController;
use App\Http\Controllers\Api\LmsLearningController;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsCourseAlertWorld;
use Tests\TestCase;

/**
 * S1 (9 Dec 2026): the author-side half of the slice.
 *
 *  - LMS-040 family: after an AI publish and after a lesson or chapter is created or deleted, the course's "Needs an assessment" alert is raised or closed AT ONCE, not at the next daily
 *    sweep (a published AI course has lessons and no assessment, and the administrator heard nothing).
 *  - D2: the per-course setting `sessions_count` is read and written through the Course Builder's settings block, defaults to on, and a builder that does not send it never switches it back.
 *
 * REAL controllers, real tokens, in-memory SQLite. 28 is the administrator of ET, 901 the administrator of EO, 63 an employee of ET.
 */
class LmsCompletionAuthoringHooksTest extends TestCase
{
    use BuildsCourseAlertWorld;

    /** @var array<int, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();
        $this->buildAlertWorld();
        (require base_path('database/migrations/2027_01_10_095000_add_sessions_count_to_lms_course_settings.php'))->up();

        // the columns the controllers write beyond what the shared test world builds (the same extras CourseAlertHooksTest and CourseOutcomeControllersTest add)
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
        Schema::create('chapter_master', function ($t) {
            $t->bigIncrements('id');
            $t->string('chapter_name')->nullable();
            $t->text('chapter_desc')->nullable();
            $t->unsignedBigInteger('standard_id')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->integer('sort_order')->nullable();
            $t->integer('show_hide')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        foreach (['chapter_id' => 'unsignedBigInteger', 'standard_id' => 'unsignedBigInteger', 'description' => 'text', 'filename' => 'text', 'file_type' => 'string', 'file_size' => 'string', 'url' => 'text', 'content_category' => 'string', 'created_by' => 'unsignedBigInteger', 'updated_by' => 'unsignedBigInteger', 'deleted_by' => 'unsignedBigInteger'] as $column => $type) {
            Schema::table('content_master', fn ($t) => $t->{$type}($column)->nullable());
        }
        Schema::table('content_master', function ($t) {
            $t->integer('sort_order')->nullable();
            $t->integer('show_hide')->nullable();
            $t->timestamps();
        });
        Schema::create('ai_course_outlines', function ($t) {
            $t->bigIncrements('id');
            $t->string('course_type')->nullable();
            $t->text('input_fields')->nullable();
            $t->text('configure_fields')->nullable();
            $t->longText('outline')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->string('presentation_platform')->nullable();
            $t->string('ai_model')->nullable();
            $t->integer('slide_count')->nullable();
            $t->string('generation_id')->nullable();
            $t->text('gamma_url')->nullable();
            $t->text('export_url')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('course_id')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('hrms_departments')->insert(['id' => 5, 'sub_institute_id' => self::ET, 'department' => 'Operations']);

        foreach ([28, 63, 901] as $id) {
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

    private function courses(): LmsCourseController
    {
        return app(LmsCourseController::class);
    }

    // ------------------------------------------------------------------ the alert follows the author's edits

    public function test_adding_the_first_lesson_to_an_active_course_raises_the_needs_an_assessment_alert_at_once(): void
    {
        $course = $this->lmsCourse(100, self::ET, 0);

        $chapter = $this->body($this->learning()->storeChapter($this->req(28, 'POST', ['subject_id' => $course, 'chapter_name' => 'Basics'])));
        $this->assertNull($this->alertOf($course), 'a chapter with no lesson in it is nothing to assess');

        $created = $this->learning()->storeContent($this->req(28, 'POST', ['chapter_id' => $chapter['data']['id'], 'title' => 'Lesson one', 'url' => 'https://example.test/a.pdf']));

        $this->assertSame(201, $created->getStatusCode());
        $alert = $this->alertOf($course);
        $this->assertNotNull($alert, 'before: raised only by the daily sweep');
        $this->assertSame('open', $alert->status);
        $this->assertSame('no_paper', $alert->reason);
        $this->assertCount(1, $this->keysOf(\App\Services\Lms\CourseAlerts::EVENT_MISSING));
    }

    public function test_deleting_the_last_lesson_closes_the_alert_and_deleting_a_chapter_does_the_same_for_its_lessons(): void
    {
        $course = $this->lmsCourse(100, self::ET, 1);
        app(\App\Services\Lms\CourseAssessmentGate::class)->sync(self::ET, $course);
        $this->assertSame('open', $this->alertOf($course)->status);

        $this->assertSame(200, $this->learning()->destroyContent($this->req(28, 'DELETE'), 10001)->getStatusCode());

        $this->assertSame('resolved', $this->alertOf($course)->status);
        $this->assertSame('no_lessons', $this->alertOf($course)->reason);

        // a second course: the lessons go with their chapter
        $other = $this->lmsCourse(101, self::ET, 0);
        $chapterId = (int) DB::table('chapter_master')->insertGetId(['subject_id' => $other, 'chapter_name' => 'All', 'sub_institute_id' => self::ET]);
        DB::table('content_master')->insert(['id' => 10101, 'subject_id' => $other, 'chapter_id' => $chapterId, 'title' => 'L1', 'sub_institute_id' => self::ET]);
        app(\App\Services\Lms\CourseAssessmentGate::class)->sync(self::ET, $other);
        $this->assertSame('open', $this->alertOf($other)->status);

        $this->assertSame(200, $this->learning()->destroyChapter($this->req(28, 'DELETE'), $chapterId)->getStatusCode());

        $this->assertSame('resolved', $this->alertOf($other)->status);
    }

    public function test_an_employee_cannot_author_and_so_moves_no_alert(): void
    {
        $course = $this->lmsCourse(100, self::ET, 0);
        $chapterId = (int) DB::table('chapter_master')->insertGetId(['subject_id' => $course, 'chapter_name' => 'All', 'sub_institute_id' => self::ET]);

        $refused = $this->learning()->storeContent($this->req(63, 'POST', ['chapter_id' => $chapterId, 'title' => 'Sneaky']));

        $this->assertSame(403, $refused->getStatusCode());
        $this->assertSame(0, DB::table('content_master')->count());
        $this->assertNull($this->alertOf($course));
    }

    public function test_another_organisations_administrator_cannot_raise_or_close_this_organisations_alert_by_editing(): void
    {
        $course = $this->lmsCourse(100, self::ET, 1);
        app(\App\Services\Lms\CourseAssessmentGate::class)->sync(self::ET, $course);
        $before = (array) $this->alertOf($course);

        $this->assertSame(404, $this->learning()->destroyContent($this->req(901, 'DELETE'), 10001)->getStatusCode());

        $this->assertSame($before, (array) $this->alertOf($course));
        $this->assertNull(DB::table('content_master')->where('id', 10001)->value('deleted_at'));
    }

    public function test_publishing_an_ai_course_raises_the_alert_in_the_same_request(): void
    {
        $outline = DB::table('ai_course_outlines')->insertGetId([
            'sub_institute_id' => self::ET,
            'outline' => json_encode(['slides' => [['title' => 'Intro', 'bullets' => ['a']], ['title' => 'Rules', 'bullets' => ['b']]]]),
        ]);

        $response = app(AiCourseController::class)->publish($this->req(28, 'POST', ['display_name' => 'AI safety', 'standard_id' => 5, 'status' => 1]), $outline);
        $body = $this->body($response);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $courseId = (int) $body['data']['course_id'];
        $this->assertSame(2, $body['data']['lessons']);
        $alert = $this->alertOf($courseId);
        $this->assertNotNull($alert, 'before: not until the daily sweep');
        $this->assertSame('open', $alert->status);
        $this->assertSame('no_paper', $alert->reason);
        $this->assertCount(1, $this->keysOf(\App\Services\Lms\CourseAlerts::EVENT_MISSING));
    }

    public function test_a_failure_of_the_alert_never_costs_the_ai_publish(): void
    {
        $outline = DB::table('ai_course_outlines')->insertGetId(['sub_institute_id' => self::ET, 'outline' => json_encode(['slides' => [['title' => 'Intro', 'bullets' => ['a']]]])]);
        Schema::drop('lms_course_alerts');   // the alert's own table is gone: CourseAlerts answers `unavailable`, and the publish must still succeed

        $response = app(AiCourseController::class)->publish($this->req(28, 'POST', ['display_name' => 'AI safety', 'standard_id' => 5]), $outline);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(1, DB::table('sub_std_map')->where('display_name', 'AI safety')->count());
    }

    // ------------------------------------------------------------------ D2: the setting in the Course Builder

    private function save(int $course, array $settings): array
    {
        return $this->body($this->courses()->update($this->req(28, 'PUT', ['display_name' => 'Course ' . $course, 'standard_id' => 5, 'status' => 1, 'settings' => $settings]), $course));
    }

    public function test_the_setting_is_saved_and_read_back_as_a_boolean(): void
    {
        $course = $this->lmsCourse(100, self::ET, 2);

        $saved = $this->save($course, ['passing_score' => 60, 'sessions_count' => false]);
        $this->assertTrue($saved['status'], json_encode($saved));
        $this->assertSame(0, (int) DB::table('lms_course_settings')->where('course_id', $course)->value('sessions_count'));
        $this->assertFalse($saved['settings']['sessions_count'], 'the update response carries it as a boolean');

        $shown = $this->body($this->courses()->show($this->req(28, 'GET'), $course));
        $this->assertFalse($shown['settings']['sessions_count']);

        $this->save($course, ['passing_score' => 60, 'sessions_count' => true]);
        $this->assertTrue($this->body($this->courses()->show($this->req(28, 'GET'), $course))['settings']['sessions_count']);
    }

    public function test_a_new_settings_row_counts_sessions_and_a_builder_that_does_not_send_the_toggle_never_switches_it_back(): void
    {
        $course = $this->lmsCourse(100, self::ET, 2);

        $this->save($course, ['passing_score' => 60]);   // first save, no toggle: the default
        $this->assertSame(1, (int) DB::table('lms_course_settings')->where('course_id', $course)->value('sessions_count'));

        DB::table('lms_course_settings')->where('course_id', $course)->update(['sessions_count' => 0]);   // an administrator turned it off
        $this->save($course, ['passing_score' => 70]);                                                     // an older builder saves the rest of the block without it
        $this->assertSame(0, (int) DB::table('lms_course_settings')->where('course_id', $course)->value('sessions_count'), 'before this rule a full-block upsert would silently switch it back on');
        $this->assertSame(70, (int) DB::table('lms_course_settings')->where('course_id', $course)->value('passing_score'), 'the rest of the block is still saved');

        $this->save($course, ['sessions_count' => null]);   // null is "not said", not "off"
        $this->assertSame(0, (int) DB::table('lms_course_settings')->where('course_id', $course)->value('sessions_count'));
    }

    public function test_a_value_that_is_not_a_boolean_is_refused(): void
    {
        $course = $this->lmsCourse(100, self::ET, 2);

        $response = $this->courses()->update($this->req(28, 'PUT', ['display_name' => 'Course 100', 'standard_id' => 5, 'status' => 1, 'settings' => ['sessions_count' => 'sometimes']]), $course);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, DB::table('lms_course_settings')->count());
    }

    public function test_an_old_settings_row_with_no_such_column_reads_as_on_and_a_save_before_the_migration_does_not_fail(): void
    {
        $course = $this->lmsCourse(100, self::ET, 2, ['passing_score' => 60]);
        (require base_path('database/migrations/2027_01_10_095000_add_sessions_count_to_lms_course_settings.php'))->down();   // the back end was deployed first
        $this->assertFalse(Schema::hasColumn('lms_course_settings', 'sessions_count'));

        $saved = $this->save($course, ['passing_score' => 65, 'sessions_count' => false]);

        $this->assertTrue($saved['status'], json_encode($saved));
        $this->assertSame(65, (int) DB::table('lms_course_settings')->where('course_id', $course)->value('passing_score'));
        $this->assertTrue($saved['settings']['sessions_count'], 'sessions count, as they always did, until the migration runs');
    }
}
