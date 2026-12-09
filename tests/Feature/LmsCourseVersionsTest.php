<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\LmsCourseVersionController;
use App\Http\Controllers\Api\LmsLearningController;
use App\Http\Controllers\Api\LmsQuizController;
use App\Services\Events\EventCatalogue;
use App\Services\Lms\CourseLifecycle;
use App\Services\Lms\CourseVersions;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsCourseAlertWorld;
use Tests\TestCase;

/**
 * S2 (9 Dec 2026), owner decision D1 ("the same course gets a version, the learner levels up"); register LMS-001, 005, 024, 198.
 *
 * The publish gate, the version log, and what a new version does to people who already completed the course (none / refresher / require), driven through the REAL controllers
 * (LmsCourseVersionController, the lesson and quiz calls of the learner) with real Sanctum tokens on in-memory SQLite, and read back from the tables.
 *
 * Organisations ET (7701) and EO (7702). People: 63 and 64 learners of ET, 900 learner of EO, 28 administrator of ET, 29 HR of ET, 901 administrator of EO, 30 employee of ET with no right,
 * 31 employee of ET with the EDIT right on the Course Builder page. Nothing here touches a real database.
 */
class LmsCourseVersionsTest extends TestCase
{
    use BuildsCourseAlertWorld;

    private const LEARNER = 63;

    private const OTHER = 64;

    private const ADMIN = 28;

    private const HR = 29;

    private const EMPLOYEE = 30;

    private const BUILDER = 31;

    /** @var array<int, string> */
    private array $tokens = [];

    /** the migrations of S1 (completion) and S2 (versions), in order */
    private const MIGRATIONS = [
        '2027_01_10_095000_add_sessions_count_to_lms_course_settings',
        '2027_01_10_095100_add_completed_at_to_lms_course_enroll',
        '2027_01_10_095200_create_lms_course_completion_history_table',
        '2027_01_10_100000_add_content_version_to_sub_std_map',
        '2027_01_10_100100_create_lms_course_versions_table',
        '2027_01_10_100200_add_completed_version_to_lms_course_enroll',
        '2027_01_10_100300_add_course_version_to_lms_certificates',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        RoleKey::flushCache();
        $this->buildAlertWorld();
        $this->buildVersionWorld();

        foreach (self::MIGRATIONS as $file) {
            (require base_path('database/migrations/' . $file . '.php'))->up();
        }

        foreach ([self::LEARNER, self::OTHER, 900, self::ADMIN, self::HR, 901, self::EMPLOYEE, self::BUILDER] as $id) {
            $this->tokens[$id] = $this->lmsToken($id);
        }
    }

    /** What the real tables have beyond the shared test world: the columns publish and the hash read, the chapter table, the assignment provenance columns, the rights tables. */
    private function buildVersionWorld(): void
    {
        Schema::table('sub_std_map', function ($t) {
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->string('display_image')->nullable();
            $t->text('description')->nullable();
        });
        Schema::table('content_master', function ($t) {
            $t->unsignedBigInteger('chapter_id')->nullable();
            $t->string('file_type')->nullable();
            $t->integer('sort_order')->nullable();
        });
        Schema::create('chapter_master', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('chapter_name')->nullable();
            $t->integer('sort_order')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::table('lms_assignments', function ($t) {
            $t->date('due_date')->nullable();
            $t->string('assignment_type')->nullable();
            $t->string('source')->nullable();
            $t->string('approval_status')->nullable();
            $t->string('assigned_by')->nullable();
            $t->unsignedBigInteger('assigned_by_id')->nullable();
            $t->timestamp('assigned_on')->nullable();
        });
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('menu_name')->nullable();
            $t->string('access_link')->nullable();
            $t->unsignedBigInteger('parent_id')->default(0);
            $t->integer('status')->default(1);
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('menu_id');
            $t->unsignedBigInteger('profile_id');
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->string('sub_institute_id')->nullable();
            $t->string('right_view')->nullable();
            $t->string('right_add')->nullable();
            $t->string('right_edit')->nullable();
            $t->string('right_delete')->nullable();
        });
        DB::table('tblmenumaster_g2g')->insert(['id' => 84, 'menu_name' => 'Course Builder', 'access_link' => '/module/lms/administration/course-builder']);
        DB::table('tbluserprofilemaster')->insert(['id' => 705, 'sub_institute_id' => self::ET, 'name' => 'Employee', 'role_key' => 'employee']);
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => 84, 'profile_id' => 705, 'can_view' => 1, 'can_edit' => 1, 'sub_institute_id' => (string) self::ET]);
        DB::table('tbluser')->insert(['id' => self::BUILDER, 'user_name' => 'u31', 'first_name' => 'Builder', 'last_name' => 'Editor', 'sub_institute_id' => self::ET, 'user_profile_id' => 705]);
        DB::table('tbluser')->where('id', self::ADMIN)->update(['first_name' => 'Ada', 'last_name' => 'Admin']);
    }

    // ------------------------------------------------------------------ helpers

    private function req(int $userId, string $method = 'POST', array $params = [], string $uri = '/x'): Request
    {
        $request = Request::create($uri, $method, $params);
        $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$userId]);

        return $request;
    }

    private function body($response): array
    {
        return json_decode((string) $response->getContent(), true);
    }

    private function ctl(): LmsCourseVersionController
    {
        return app(LmsCourseVersionController::class);   // a fresh controller per call: it remembers the identity of the token it saw first
    }

    private function publish(int $userId, int $course, array $body = [], bool $preview = false): \Illuminate\Http\JsonResponse
    {
        return $this->ctl()->publish($this->req($userId, 'POST', $body, $preview ? '/x?preview=1' : '/x'), $course);
    }

    private function versionsOf(int $userId, int $course): \Illuminate\Http\JsonResponse
    {
        return $this->ctl()->versions($this->req($userId, 'GET'), $course);
    }

    /** the caller's own version picture, keyed by course */
    private function mine(int $userId): array
    {
        $rows = $this->body($this->ctl()->learnerVersions($this->req($userId, 'GET')))['data'];

        return collect($rows)->keyBy('course_id')->all();
    }

    private function refresher(int $userId, int $course, array $body = []): \Illuminate\Http\JsonResponse
    {
        return $this->ctl()->refresher($this->req($userId, 'POST', $body), $course);
    }

    private function learning(): LmsLearningController
    {
        return app(LmsLearningController::class);
    }

    private function quiz(): LmsQuizController
    {
        return app(LmsQuizController::class);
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

    private function course(int $course = 100): object
    {
        return DB::table('sub_std_map')->where('id', $course)->first();
    }

    private function history(int $userId = self::LEARNER, int $course = 100)
    {
        return DB::table('lms_course_completion_history')->where('user_id', $userId)->where('course_id', $course)->orderBy('id')->get();
    }

    private function logOf(int $course = 100)
    {
        return DB::table('lms_course_versions')->where('course_id', $course)->orderBy('version')->get();
    }

    private function eventsOf(string $type): int
    {
        return DB::table('g2g_event')->where('type', $type)->count();
    }

    /** A live course with $lessons lessons, version 1 baselined by an administrator's first publish. */
    private function liveCourse(int $course = 100, int $lessons = 2, ?array $settings = null): int
    {
        $this->lmsCourse($course, self::ET, $lessons, $settings);
        $first = $this->publish(self::ADMIN, $course);
        $this->assertSame(200, $first->getStatusCode(), (string) $first->getContent());

        return $course;
    }

    /** the learner finishes every lesson of a lessons-only course through the real progress call; returns nothing, the enrolment is completed */
    private function completeLessonsOnly(int $userId, int $course): void
    {
        $lessons = DB::table('content_master')->where('subject_id', $course)->whereNull('deleted_at')->orderBy('id')->pluck('id')->all();
        $this->lmsLearner($userId, $course, self::ET, count($lessons) - 1, 'in-progress');
        $this->lesson($userId, $course, (int) end($lessons));
        $this->assertSame('completed', $this->enrolment($userId, $course)->status);
    }

    private function addLesson(int $course, string $title = 'A new lesson', ?int $sort = null, string $type = 'mp4'): int
    {
        $id = (int) DB::table('content_master')->max('id') + 1;
        DB::table('content_master')->insert(['id' => $id, 'subject_id' => $course, 'title' => $title, 'file_type' => $type, 'sort_order' => $sort, 'sub_institute_id' => self::ET]);

        return $id;
    }

    private function passTheQuiz(int $userId, int $course): int
    {
        $started = $this->body($this->quiz()->start($this->req($userId), $course));
        $this->assertTrue($started['status'], json_encode($started));
        $attemptId = $started['data']['attempt_id'];
        $paper = DB::table('question_paper')->where('subject_id', $course)->orderByDesc('id')->first();
        $answers = [];
        foreach (explode(',', $paper->question_ids) as $q) {
            $answers[(int) $q] = (int) DB::table('answer_master')->where('question_id', $q)->where('correct_answer', 1)->value('id');
        }
        $submitted = $this->body($this->quiz()->submit($this->req($userId, 'POST', ['answers' => $answers]), $attemptId));
        $this->assertTrue($submitted['data']['passed'], json_encode($submitted));

        return (int) $attemptId;
    }

    /** A course WITH a valid assessment (paper, questions, pass mark), a learner who finished every lesson, passed the quiz and holds the certificate: completed on version 1. */
    private function assessedCourseCompletedByLearner(int $course = 100): void
    {
        $this->lmsCourse($course, self::ET, 2, ['passing_score' => 60]);
        $this->lmsPaper($course);
        $this->assertSame(200, $this->publish(self::ADMIN, $course)->getStatusCode());
        $this->lmsLearner(self::LEARNER, $course, self::ET, 2, 'in-progress');
        $this->passTheQuiz(self::LEARNER, $course);
        $this->assertSame('completed', $this->enrolment()->status);
        $this->assertSame(1, DB::table('lms_certificates')->where('user_id', self::LEARNER)->count());
    }

    private function materialChange(int $course = 100): int
    {
        return $this->addLesson($course, 'Added after the learner finished');
    }

    private function change(string $note = 'A new lesson on the new policy', string $effect = 'none', array $more = []): array
    {
        return ['change_note' => $note, 'after_completion' => $effect] + $more;
    }

    // ================================================================== the publish gate (LMS-001)

    public function test_a_course_with_no_live_lesson_is_refused_with_422_and_stays_a_draft(): void
    {
        $this->lmsCourse(100, self::ET, 0, null, ['status' => 0]);

        $response = $this->publish(self::ADMIN, 100);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('A course needs at least one lesson before it is published', $this->body($response)['message']);
        $this->assertSame(0, (int) $this->course()->status, 'LMS-001: nothing went live');
        $this->assertCount(0, $this->logOf(), 'and no version was made');
        $this->assertSame(0, $this->eventsOf('course.version_published'));
    }

    public function test_a_course_whose_only_lessons_were_deleted_is_refused_too(): void
    {
        $this->lmsCourse(100, self::ET, 2, null, ['status' => 0]);
        DB::table('content_master')->where('subject_id', 100)->update(['deleted_at' => now()]);

        $this->assertSame(422, $this->publish(self::ADMIN, 100)->getStatusCode());
        $this->assertSame(0, (int) $this->course()->status);
    }

    public function test_the_dry_run_of_a_course_with_no_lesson_is_also_refused(): void
    {
        $this->lmsCourse(100, self::ET, 0, null, ['status' => 0]);

        $this->assertSame(422, $this->publish(self::ADMIN, 100, [], true)->getStatusCode());
    }

    public function test_a_product_card_publishes_with_no_lesson_and_versions_like_any_course(): void
    {
        // the two website cards of lms:seed-product-learning have no lessons BY DESIGN
        $this->lmsCourse(200, self::ET, 0, null, ['status' => 0, 'display_name' => 'G2G Sales', 'subject_category' => 'Product Learning', 'subject_type' => 'Product website']);

        $preview = $this->body($this->publish(self::ADMIN, 200, [], true));
        $this->assertTrue($preview['status']);
        $this->assertFalse($preview['data']['lesson_required'], 'the dialog must not ask a card for a lesson');
        $this->assertTrue($preview['data']['product_card']);
        $this->assertTrue($preview['data']['first_publish']);

        $response = $this->publish(self::ADMIN, 200);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(1, (int) $this->course(200)->status);
        $this->assertSame(1, (int) $this->course(200)->content_version);
        $this->assertCount(1, $this->logOf(200));
        $this->assertSame(0, (int) $this->logOf(200)[0]->lesson_count);
        $this->assertSame(0, (int) $this->body($response)['data']['completed_learners']);
    }

    public function test_a_product_card_gets_a_new_version_when_the_card_itself_changes_and_an_ordinary_course_with_no_lesson_is_still_refused(): void
    {
        $this->lmsCourse(200, self::ET, 0, null, ['status' => 1, 'display_name' => 'G2G Sales', 'subject_category' => 'Product Learning']);
        $this->lmsCourse(100, self::ET, 0, null, ['status' => 0]);
        $this->assertSame(200, $this->publish(self::ADMIN, 200)->getStatusCode());

        // an unrelated field is not material; the card's own title is
        DB::table('sub_std_map')->where('id', 200)->update(['display_image' => 'cover.png']);
        $same = $this->body($this->publish(self::ADMIN, 200, [], true));
        $this->assertFalse($same['data']['changed']);

        DB::table('sub_std_map')->where('id', 200)->update(['display_name' => 'G2G Sales Guide']);
        $this->assertTrue($this->body($this->publish(self::ADMIN, 200, [], true))['data']['changed']);
        $this->assertSame(422, $this->publish(self::ADMIN, 200)->getStatusCode(), 'a changed card needs its note like any course');
        $ok = $this->publish(self::ADMIN, 200, $this->change('Renamed the card to match the new page', 'require'));
        $this->assertSame(200, $ok->getStatusCode(), (string) $ok->getContent());
        $this->assertSame(2, (int) $this->course(200)->content_version);
        $this->assertSame(0, (int) $this->body($ok)['data']['reopened'], 'nobody completes a card, so nobody is re-opened');

        $this->assertSame(422, $this->publish(self::ADMIN, 100)->getStatusCode(), 'LMS-001 still holds for an ordinary course');
    }

    public function test_the_first_publish_makes_version_one_sets_the_status_and_records_the_event_once(): void
    {
        $this->lmsCourse(100, self::ET, 2, null, ['status' => 0]);

        $response = $this->publish(self::ADMIN, 100);
        $body = $this->body($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($body['data']['version_created']);
        $this->assertTrue($body['data']['first_publish']);
        $this->assertSame(1, $body['data']['content_version']);
        $this->assertSame(1, (int) $this->course()->status);
        $this->assertSame(1, (int) $this->course()->content_version);

        $log = $this->logOf();
        $this->assertCount(1, $log);
        $this->assertSame(1, (int) $log[0]->version);
        $this->assertSame('none', $log[0]->after_completion);
        $this->assertSame(2, (int) $log[0]->lesson_count);
        $this->assertSame(40, strlen($log[0]->content_hash));
        $this->assertSame(self::ADMIN, (int) $log[0]->published_by);
        $this->assertNotNull($log[0]->published_at);
        $this->assertSame(self::ET, (int) $log[0]->sub_institute_id);

        $this->assertSame(1, $this->eventsOf('course.version_published'));
        $this->assertSame('course.version_published:' . self::ET . ':100:1', DB::table('g2g_event')->where('type', 'course.version_published')->value('idempotency_key'));
    }

    public function test_publishing_again_with_nothing_changed_only_sets_the_status_and_makes_no_version(): void
    {
        $this->liveCourse();
        DB::table('sub_std_map')->where('id', 100)->update(['status' => 0]);   // un-published by the explicit action

        $response = $this->publish(self::ADMIN, 100);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($this->body($response)['data']['version_created']);
        $this->assertSame(1, (int) $this->course()->status);
        $this->assertCount(1, $this->logOf());
        $this->assertSame(1, (int) $this->course()->content_version);
        $this->assertSame(1, $this->eventsOf('course.version_published'), 'one event per version, not per click');
    }

    public function test_publishing_a_course_with_lessons_and_no_assessment_raises_the_needs_an_assessment_alert_at_once(): void
    {
        $this->lmsCourse(100, self::ET, 2, null, ['status' => 0]);
        $this->assertNull($this->alertOf(100));

        $this->assertSame(200, $this->publish(self::ADMIN, 100)->getStatusCode());

        $alert = $this->alertOf(100);
        $this->assertNotNull($alert, 'the status save used to raise it; the publish gate keeps doing so');
        $this->assertSame('open', $alert->status);
    }

    public function test_an_unpublish_never_changes_the_version(): void
    {
        $this->liveCourse();
        $before = $this->course();

        // the explicit un-publish is the course save with status 0; it does not go through publish and does not touch the counter
        DB::table('sub_std_map')->where('id', 100)->update(['status' => 0]);

        $this->assertSame((int) $before->content_version, (int) $this->course()->content_version);
        $this->assertCount(1, $this->logOf());
    }

    public function test_the_dry_run_writes_nothing_and_answers_the_four_headline_keys(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        $this->materialChange();
        $statusBefore = (int) $this->course()->status;

        $response = $this->publish(self::ADMIN, 100, [], true);
        $body = $this->body($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($body['changed']);
        $this->assertSame(1, $body['completed_learners']);
        $this->assertSame(3, $body['lesson_count']);
        $this->assertSame(2, $body['version_next']);
        $this->assertSame($body['data']['version_next'], $body['version_next']);
        $this->assertTrue($body['data']['lesson_required']);
        $this->assertFalse($body['data']['product_card']);
        $this->assertCount(1, $this->logOf(), 'LMS dry run: no version row');
        $this->assertSame(1, (int) $this->course()->content_version);
        $this->assertSame($statusBefore, (int) $this->course()->status);
        $this->assertSame('completed', $this->enrolment()->status, 'and nobody was touched');
        $this->assertSame(1, $this->eventsOf('course.version_published'));
    }

    public function test_the_dry_run_counts_each_active_completed_person_once_and_leaves_out_the_inactive_and_the_other_organisation(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        $this->completeLessonsOnly(self::OTHER, 100);
        DB::table('tbluser')->where('id', self::OTHER)->update(['status' => 0]);   // a disabled account
        // a second enrolment row for the same person must not count them twice
        DB::table('lms_course_enroll')->insert(['sub_institute_id' => self::ET, 'user_id' => self::LEARNER, 'course_id' => 100, 'status' => 'completed', 'start_date' => '2026-11-01']);
        // a person of the other organisation with an enrolment on this course id
        DB::table('lms_course_enroll')->insert(['sub_institute_id' => self::EO, 'user_id' => 900, 'course_id' => 100, 'status' => 'completed', 'start_date' => '2026-11-01']);
        $this->materialChange();

        $body = $this->body($this->publish(self::ADMIN, 100, [], true));

        $this->assertSame(1, $body['completed_learners']);
    }

    // ================================================================== what counts as a material change

    public function test_what_is_material_lessons_added_removed_reordered_retitled_and_the_assessment_but_not_a_description_or_an_image(): void
    {
        $this->liveCourse(100, 2);
        $changed = fn () => $this->body($this->publish(self::ADMIN, 100, [], true))['data']['changed'];

        $this->assertFalse($changed());

        // not material
        DB::table('sub_std_map')->where('id', 100)->update(['description' => 'A new description', 'display_image' => 'x.png', 'display_name' => 'Course 100 renamed']);
        DB::table('lms_course_settings')->insert(['course_id' => 100, 'sub_institute_id' => self::ET, 'passing_score' => 70]);
        $this->assertFalse($changed(), 'a description, an image, the course title or a setting is not a new version');

        // a lesson's description-like fields are not material either; its title is
        DB::table('content_master')->where('id', 10001)->update(['title' => 'Lesson one, retitled']);
        $this->assertTrue($changed(), 'retitled');
        DB::table('content_master')->where('id', 10001)->update(['title' => 'Lesson 1']);
        $this->assertFalse($changed(), 'the same content is the same hash');

        DB::table('content_master')->where('id', 10001)->update(['file_type' => 'pdf']);
        $this->assertTrue($changed(), 'a different type of lesson');
        DB::table('content_master')->where('id', 10001)->update(['file_type' => null]);
        $this->assertFalse($changed());

        DB::table('content_master')->where('id', 10001)->update(['sort_order' => 2]);
        DB::table('content_master')->where('id', 10002)->update(['sort_order' => 1]);
        $this->assertTrue($changed(), 'reordered');
        DB::table('content_master')->where('id', 10001)->update(['sort_order' => null]);
        DB::table('content_master')->where('id', 10002)->update(['sort_order' => null]);
        $this->assertFalse($changed());

        $added = $this->addLesson(100);
        $this->assertTrue($changed(), 'added');
        DB::table('content_master')->where('id', $added)->update(['deleted_at' => now()]);
        $this->assertFalse($changed(), 'a deleted lesson does not count, so adding then removing it is no change');

        DB::table('content_master')->where('id', 10002)->update(['deleted_at' => now()]);
        $this->assertTrue($changed(), 'removed');
        DB::table('content_master')->where('id', 10002)->update(['deleted_at' => null]);
        $this->assertFalse($changed());
    }

    public function test_reordering_chapters_is_material_and_so_is_a_changed_assessment(): void
    {
        $this->lmsCourse(100, self::ET, 0, null, ['status' => 0]);   // two lessons in two chapters
        DB::table('chapter_master')->insert([['id' => 1, 'subject_id' => 100, 'chapter_name' => 'One', 'sort_order' => 1], ['id' => 2, 'subject_id' => 100, 'chapter_name' => 'Two', 'sort_order' => 2]]);
        DB::table('content_master')->insert([
            ['id' => 5001, 'subject_id' => 100, 'chapter_id' => 1, 'title' => 'In one', 'file_type' => 'mp4', 'sub_institute_id' => self::ET],
            ['id' => 5002, 'subject_id' => 100, 'chapter_id' => 2, 'title' => 'In two', 'file_type' => 'mp4', 'sub_institute_id' => self::ET],
        ]);
        $this->assertSame(200, $this->publish(self::ADMIN, 100)->getStatusCode());
        $changed = fn () => $this->body($this->publish(self::ADMIN, 100, [], true))['data'];
        $this->assertFalse($changed()['changed']);

        DB::table('chapter_master')->where('id', 1)->update(['sort_order' => 3]);
        $this->assertTrue($changed()['changed'], 'chapter two now comes first');
        DB::table('chapter_master')->where('id', 1)->update(['sort_order' => 1]);
        $this->assertFalse($changed()['changed']);

        // the assessment: a paper appears, a question is added, the paper is replaced
        [$paper, $questions] = $this->lmsPaper(100);
        $this->assertTrue($changed()['changed'], 'a paper was added');
        $this->assertSame(200, $this->publish(self::ADMIN, 100, $this->change('Added a quiz at the end of the course'))->getStatusCode());
        $this->assertFalse($changed()['changed']);

        $extra = (int) DB::table('lms_question_master')->insertGetId(['question_title' => 'One more', 'points' => 1, 'sub_institute_id' => self::ET]);
        DB::table('question_paper')->where('id', $paper)->update(['question_ids' => implode(',', array_merge($questions, [$extra]))]);
        $this->assertTrue($changed()['changed'], 'a question was added to the paper');
        $this->assertFalse($changed()['assessment_changed'], 'the same paper: learners keep the pass they have');
        DB::table('question_paper')->where('id', $paper)->update(['question_ids' => implode(',', $questions)]);
        $this->assertFalse($changed()['changed']);

        DB::table('lms_question_master')->where('id', $questions[0])->update(['deleted_at' => now()]);
        $this->assertTrue($changed()['changed'], 'a question was deleted');
        DB::table('lms_question_master')->where('id', $questions[0])->update(['deleted_at' => null]);

        $this->lmsPaper(100);   // a newer paper replaces it (the paper learners are served is the newest)
        $facts = $changed();
        $this->assertTrue($facts['changed']);
        $this->assertTrue($facts['assessment_changed'], 'a replaced paper has to be passed again');
    }

    // ================================================================== a change needs a note and an effect

    public function test_a_material_change_is_refused_without_a_note_or_without_an_effect_and_nothing_is_written(): void
    {
        $this->liveCourse();
        $this->materialChange();

        foreach ([
            [[], 'change_note'],
            [['after_completion' => 'none'], 'change_note'],
            [['change_note' => 'ok', 'after_completion' => 'none'], 'change_note'],                              // 2 characters
            [['change_note' => 'abcd', 'after_completion' => 'none'], 'change_note'],                            // 4 characters
            [['change_note' => str_repeat('x', 501), 'after_completion' => 'none'], 'change_note'],
            [['change_note' => 'A real note here'], 'after_completion'],
            [['change_note' => 'A real note here', 'after_completion' => 'delete-them'], 'after_completion'],
            [['change_note' => 'A real note here', 'after_completion' => 'REQUIRE'], 'after_completion'],
            [['change_note' => 'A real note here', 'after_completion' => 'require', 'due_in_days' => 0], 'due_in_days'],
            [['change_note' => 'A real note here', 'after_completion' => 'require', 'due_in_days' => 366], 'due_in_days'],
            [['change_note' => 'A real note here', 'after_completion' => 'require', 'due_in_days' => 'soon'], 'due_in_days'],
        ] as [$body, $field]) {
            $response = $this->publish(self::ADMIN, 100, $body);
            $this->assertSame(422, $response->getStatusCode(), json_encode($body));
            $this->assertArrayHasKey($field, $this->body($response)['errors'], json_encode($body));
        }

        $this->assertCount(1, $this->logOf(), 'no version was made');
        $this->assertSame(1, (int) $this->course()->content_version);
        $this->assertSame(1, $this->eventsOf('course.version_published'));
    }

    public function test_a_note_of_exactly_five_and_exactly_five_hundred_characters_is_accepted(): void
    {
        $this->liveCourse();
        $this->materialChange();
        $this->assertSame(200, $this->publish(self::ADMIN, 100, $this->change('12345'))->getStatusCode());

        $this->materialChange();
        $this->assertSame(200, $this->publish(self::ADMIN, 100, $this->change(str_repeat('é', 500)))->getStatusCode(), 'characters, not bytes');
        $this->assertSame(3, (int) $this->course()->content_version);
    }

    public function test_effect_none_makes_the_next_version_and_leaves_every_completed_person_exactly_as_they_were(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        $before = $this->enrolment();
        $assignmentBefore = DB::table('lms_assignments')->where('user_id', self::LEARNER)->first();
        $this->materialChange();

        $response = $this->publish(self::ADMIN, 100, $this->change('A third lesson was added', 'none'));
        $body = $this->body($response)['data'];

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($body['version_created']);
        $this->assertSame(2, $body['content_version']);
        $this->assertSame('A third lesson was added', $body['change_note']);
        $this->assertSame(0, $body['reopened']);
        $this->assertSame(2, (int) $this->course()->content_version);

        $after = $this->enrolment();
        $this->assertSame('completed', $after->status);
        $this->assertSame($before->completed_at, $after->completed_at);
        $this->assertSame(1, (int) $after->completed_version, 'they hold version 1 and nobody tells them');
        $this->assertEquals($assignmentBefore, DB::table('lms_assignments')->where('user_id', self::LEARNER)->first(), 'the assignment was not touched');
        $this->assertCount(1, $this->history());

        $row = $this->mine(self::LEARNER)[100];
        $this->assertFalse($row['new_version_available'], 'none: nothing to show them');
        $this->assertFalse($row['reopened']);
        $this->assertSame(1, $row['completed_version']);
        $this->assertSame(2, $row['content_version']);

        $this->assertSame(2, $this->eventsOf('course.version_published'));
        $payload = json_decode(DB::table('g2g_event')->where('type', 'course.version_published')->orderByDesc('id')->value('payload'), true);
        $this->assertSame(2, $payload['version']);
        $this->assertSame('none', $payload['after_completion']);
        $this->assertSame('A third lesson was added', $payload['change_note']);
        $this->assertSame(1, $payload['completed_learners']);
    }

    public function test_effect_refresher_changes_nothing_for_them_but_shows_the_new_version_and_the_note_to_a_completed_learner(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        $before = $this->enrolment();
        $this->materialChange();

        $this->assertSame(200, $this->publish(self::ADMIN, 100, $this->change('Added a lesson on the new policy', 'refresher'))->getStatusCode());

        $after = $this->enrolment();
        $this->assertSame('completed', $after->status);
        $this->assertSame($before->completed_at, $after->completed_at);
        $this->assertCount(1, $this->history(), 'refresher writes nothing');

        $row = $this->mine(self::LEARNER)[100];
        $this->assertTrue($row['new_version_available']);
        $this->assertFalse($row['reopened']);
        $this->assertSame('Added a lesson on the new policy', $row['change_note']);
        $this->assertSame('refresher', $row['after_completion']);
        $this->assertSame(2, $row['content_version']);
        $this->assertSame(1, $row['completed_version']);
        $this->assertNotNull($row['published_at']);
    }

    // ================================================================== effect "require": the learner levels up

    public function test_require_completes_again_at_once_a_person_who_has_nothing_outstanding_and_keeps_the_old_completion_in_the_ledger(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        $firstCompletedAt = $this->enrolment()->completed_at;
        $this->assertSame(1, (int) $this->enrolment()->completed_version, 'stamped when it completed');
        $this->assertSame(1, (int) $this->history()[0]->course_version);

        // a lesson was RETITLED: material, but nobody has anything new to do
        DB::table('content_master')->where('id', 10001)->update(['title' => 'Lesson 1 (corrected title)']);
        $response = $this->publish(self::ADMIN, 100, $this->change('Corrected the title of the first lesson', 'require'));
        $body = $this->body($response)['data'];

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(1, $body['reopened']);
        $this->assertSame(1, $body['recompleted'], 'the door completed them again at once');
        $this->assertSame(0, $body['assigned'], 'nothing to do, so nothing is assigned');
        $this->assertSame(0, $body['failed']);

        $enrolment = $this->enrolment();
        $this->assertSame('completed', $enrolment->status);
        $this->assertSame(2, (int) $enrolment->completed_version, 'levelled up');
        $this->assertNotNull($enrolment->completed_at);

        $rows = $this->history();
        $this->assertCount(2, $rows, 'the first completion is still there, the second is added');
        $this->assertSame([1, 2], $rows->pluck('course_version')->map(fn ($v) => (int) $v)->all());
        $this->assertSame($firstCompletedAt, $rows[0]->completed_at, 'the old day is kept in the ledger');
        $this->assertSame('lessons_only', $rows[1]->source);

        $row = $this->mine(self::LEARNER)[100];
        $this->assertFalse($row['reopened']);
        $this->assertFalse($row['new_version_available']);
        $this->assertSame(2, $row['completed_version']);
    }

    public function test_require_reopens_a_person_with_a_new_lesson_gives_them_an_assignment_and_they_complete_again_by_doing_it(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        $this->completeLessonsOnly(self::OTHER, 100);
        $newLesson = $this->materialChange();

        $response = $this->publish(self::ADMIN, 100, $this->change('A new lesson on the revised policy', 'require', ['due_in_days' => 10]));
        $body = $this->body($response)['data'];

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(2, $body['reopened']);
        $this->assertSame(0, $body['recompleted']);
        $this->assertSame(2, $body['assigned']);

        $enrolment = $this->enrolment();
        $this->assertSame('in-progress', $enrolment->status, 're-opened');
        $this->assertNull($enrolment->completed_at, 'the old day is in the ledger; the new completion stamps its own');
        $this->assertSame(1, (int) $enrolment->completed_version, 'KEPT: the person last completed version 1');

        $history = $this->history();
        $this->assertCount(1, $history, 'the ledger row of the first completion is still the only one');
        $this->assertSame(1, (int) $history[0]->course_version);

        $assignment = DB::table('lms_assignments')->where('user_id', self::LEARNER)->where('course_id', 100)->get();
        $this->assertCount(1, $assignment, 'their existing assignment is pointed at the new work, not duplicated');
        $this->assertSame('version', $assignment[0]->source);
        $this->assertSame(now()->addDays(10)->toDateString(), substr((string) $assignment[0]->due_date, 0, 10));
        $this->assertSame('In Progress', $assignment[0]->status);
        $this->assertSame(67, (int) $assignment[0]->progress, '2 of 3 lessons');

        $row = $this->mine(self::LEARNER)[100];
        $this->assertTrue($row['reopened']);
        $this->assertFalse($row['new_version_available'], 're-opened is its own state');
        $this->assertSame(1, $row['completed_version']);
        $this->assertSame(2, $row['content_version']);
        $this->assertSame('A new lesson on the revised policy', $row['change_note']);
        $this->assertSame('require', $row['after_completion']);
        $this->assertSame(['lessons' => 1, 'sessions' => 0], $row['left_to_do']);

        // the learner does the new lesson through the real progress call: levelled up
        $done = $this->lesson(self::LEARNER, 100, $newLesson);
        $this->assertTrue($done['status']);
        $after = $this->enrolment();
        $this->assertSame('completed', $after->status);
        $this->assertSame(2, (int) $after->completed_version);
        $this->assertNotNull($after->completed_at);
        $this->assertSame([1, 2], $this->history()->pluck('course_version')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('Completed', DB::table('lms_assignments')->where('user_id', self::LEARNER)->value('status'));

        // the other person has not done it yet and is untouched by that
        $this->assertSame('in-progress', $this->enrolment(self::OTHER)->status);
    }

    public function test_require_creates_an_assignment_for_a_person_who_had_none(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        DB::table('lms_assignments')->where('user_id', self::LEARNER)->delete();   // they found the course themselves
        $this->materialChange();

        $this->publish(self::ADMIN, 100, $this->change('A new lesson was added', 'require'));

        $assignment = DB::table('lms_assignments')->where('user_id', self::LEARNER)->where('course_id', 100)->first();
        $this->assertNotNull($assignment);
        $this->assertSame('version', $assignment->source);
        $this->assertSame('Mandatory', $assignment->assignment_type);
        $this->assertSame('approved', $assignment->approval_status);
        $this->assertSame(self::ET, (int) $assignment->sub_institute_id);
        $this->assertSame(now()->addDays(30)->toDateString(), substr((string) $assignment->due_date, 0, 10), 'due in 30 days by default');
    }

    public function test_require_leaves_alone_a_person_who_is_mid_course_and_a_person_who_never_enrolled(): void
    {
        $this->liveCourse();
        $this->lmsLearner(self::LEARNER, 100, self::ET, 1, 'in-progress');
        $this->materialChange();

        $this->publish(self::ADMIN, 100, $this->change('A new lesson was added', 'require'));

        $this->assertSame('in-progress', $this->enrolment()->status);
        $this->assertNull($this->enrolment()->completed_version);
        $this->assertCount(0, $this->history());
        $row = $this->mine(self::LEARNER)[100];
        $this->assertFalse($row['reopened'], 'they were never completed, so there is nothing to re-open');
        $this->assertNull($row['completed_version']);
        $this->assertSame([], $this->mine(self::OTHER), 'and a person with no enrolment sees nothing');
    }

    public function test_a_legacy_enrolment_with_no_organisation_of_a_person_of_another_organisation_is_neither_counted_nor_re_opened(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        // 3 rows on live carry a NULL sub_institute_id; the PERSON still belongs to another organisation
        DB::table('lms_course_enroll')->insert(['sub_institute_id' => null, 'user_id' => 900, 'course_id' => 100, 'status' => 'completed', 'start_date' => '2026-11-01']);
        $this->materialChange();

        $this->assertSame(1, $this->body($this->publish(self::ADMIN, 100, [], true))['completed_learners']);
        $this->publish(self::ADMIN, 100, $this->change('A new lesson was added', 'require'));

        $this->assertSame('completed', DB::table('lms_course_enroll')->where('user_id', 900)->value('status'));
        $this->assertSame('in-progress', $this->enrolment()->status);
    }

    public function test_an_enrolment_that_stopped_being_completed_after_the_list_was_read_is_not_re_opened_and_writes_no_ledger_row(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        $this->lmsLearner(self::OTHER, 100, self::ET, 2, 'completed');   // completed before the ledger existed: re-opening would have to WRITE its ledger row
        $this->materialChange();
        $ledgerBefore = DB::table('lms_course_completion_history')->count();

        // the moment the service has read who completed the course, an administrator moves one of them back
        $fired = false;
        DB::listen(function ($query) use (&$fired) {
            if (! $fired && str_contains($query->sql, 'from "lms_course_enroll" as "e" inner join "tbluser"')) {
                $fired = true;
                DB::table('lms_course_enroll')->where('user_id', self::OTHER)->update(['status' => 'in-progress']);
            }
        });

        $body = $this->body($this->publish(self::ADMIN, 100, $this->change('A new lesson was added', 'require')))['data'];

        $this->assertTrue($fired);
        $this->assertSame(1, $body['reopened'], 'only the person who was still completed');
        $this->assertSame('in-progress', $this->enrolment(self::OTHER)->status);
        $this->assertCount(0, $this->history(self::OTHER), 'the completion was not superseded, so nothing was written down as superseded');
        $this->assertSame($ledgerBefore, DB::table('lms_course_completion_history')->count(), 'no new ledger row for the learner who moved on');
    }

    public function test_require_never_touches_a_person_of_another_organisation_or_a_disabled_account(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        DB::table('lms_course_enroll')->insert(['sub_institute_id' => self::EO, 'user_id' => 900, 'course_id' => 100, 'status' => 'completed', 'start_date' => '2026-11-01']);
        $this->completeLessonsOnly(self::OTHER, 100);
        DB::table('tbluser')->where('id', self::OTHER)->update(['status' => 0]);
        $this->materialChange();

        $this->publish(self::ADMIN, 100, $this->change('A new lesson was added', 'require'));

        $this->assertSame('in-progress', $this->enrolment()->status);
        $this->assertSame('completed', DB::table('lms_course_enroll')->where('user_id', 900)->value('status'), 'another organisation');
        $this->assertSame('completed', $this->enrolment(self::OTHER)->status, 'a disabled account');
    }

    public function test_require_on_an_assessed_course_a_learner_with_a_certificate_and_a_new_lesson_completes_again_when_they_do_it(): void
    {
        $this->assessedCourseCompletedByLearner(100);
        $certificate = DB::table('lms_certificates')->where('user_id', self::LEARNER)->first();
        $this->assertSame(1, (int) $certificate->course_version, 'the certificate says which version it was earned on');
        $this->assertSame(1, (int) $this->enrolment()->completed_version);
        $this->assertSame(1, (int) $this->history()->last()->course_version);

        $newLesson = $this->materialChange(100);
        $response = $this->publish(self::ADMIN, 100, $this->change('A new lesson was added to the course', 'require'));
        $this->assertSame(1, $this->body($response)['data']['reopened'], (string) $response->getContent());
        $this->assertSame('in-progress', $this->enrolment()->status);
        $this->assertSame($certificate->id, DB::table('lms_certificates')->where('user_id', self::LEARNER)->value('id'), 'the old certificate stays');

        $done = $this->lesson(self::LEARNER, 100, $newLesson);

        $this->assertTrue($done['status']);
        $after = $this->enrolment();
        $this->assertSame('completed', $after->status, 'every lesson is done again and the quiz was passed on the paper that is still the course\'s: nothing else is owed');
        $this->assertSame(2, (int) $after->completed_version);
        $this->assertSame(1, DB::table('lms_certificates')->where('user_id', self::LEARNER)->count(), 'no second certificate');
        $this->assertSame(1, (int) DB::table('lms_certificates')->where('user_id', self::LEARNER)->value('course_version'), 'the certificate keeps the version it was earned on');
        $this->assertSame([1, 2], $this->history()->pluck('course_version')->map(fn ($v) => (int) $v)->all());
    }

    public function test_require_on_an_assessed_course_with_nothing_new_to_do_completes_again_at_once(): void
    {
        $this->assessedCourseCompletedByLearner(100);
        DB::table('content_master')->where('id', 10001)->update(['title' => 'Lesson 1 reworded']);

        $body = $this->body($this->publish(self::ADMIN, 100, $this->change('Reworded the first lesson title', 'require')))['data'];

        $this->assertSame(1, $body['reopened']);
        $this->assertSame(1, $body['recompleted'], 'holds the certificate, passed the paper, did every lesson: up to date at once');
        $this->assertSame('completed', $this->enrolment()->status);
        $this->assertSame(2, (int) $this->enrolment()->completed_version);
    }

    public function test_require_with_a_replaced_assessment_paper_makes_the_learner_pass_the_new_one_and_keeps_the_old_certificate(): void
    {
        $this->assessedCourseCompletedByLearner(100);
        $oldCertificate = DB::table('lms_certificates')->where('user_id', self::LEARNER)->first();
        $this->lmsPaper(100, self::ET, 3, ['paper_name' => 'The new quiz']);   // the newest paper is the one learners are served

        $preview = $this->body($this->publish(self::ADMIN, 100, [], true))['data'];
        $this->assertTrue($preview['assessment_changed']);

        $body = $this->body($this->publish(self::ADMIN, 100, $this->change('The quiz was replaced with a new one', 'require')))['data'];
        $this->assertSame(1, $body['reopened']);
        $this->assertSame(0, $body['recompleted'], 'they have not passed the new paper');
        $this->assertSame('in-progress', $this->enrolment()->status);

        // finishing the lessons is not enough: they have not passed the paper the course has now
        $this->lesson(self::LEARNER, 100, 10001);
        $this->assertSame('in-progress', $this->enrolment()->status);

        $this->passTheQuiz(self::LEARNER, 100);

        $after = $this->enrolment();
        $this->assertSame('completed', $after->status);
        $this->assertSame(2, (int) $after->completed_version, 'the quiz-pass path stamped the new version');
        $this->assertSame(1, DB::table('lms_certificates')->where('user_id', self::LEARNER)->count());
        $this->assertSame($oldCertificate->id, (int) DB::table('lms_certificates')->where('user_id', self::LEARNER)->value('id'));
        $this->assertSame(1, (int) DB::table('lms_certificates')->where('user_id', self::LEARNER)->value('course_version'));
        $this->assertSame([1, 2], $this->history()->pluck('course_version')->map(fn ($v) => (int) $v)->all());
    }

    public function test_require_reaches_a_completion_that_predates_the_ledger_and_writes_it_first(): void
    {
        $this->liveCourse();
        // completed long ago, before the ledger and before versions: no history row, no completed_version
        $this->lmsLearner(self::LEARNER, 100, self::ET, 2, 'completed');
        DB::table('lms_course_enroll')->where('user_id', self::LEARNER)->update(['completed_at' => '2026-11-20 10:00:00']);
        $this->assertCount(0, $this->history());
        $this->materialChange();

        $this->publish(self::ADMIN, 100, $this->change('A new lesson was added', 'require'));

        $rows = $this->history();
        $this->assertCount(1, $rows, 'the completion that was superseded is in the ledger now');
        $this->assertSame('2026-11-20 10:00:00', (string) $rows[0]->completed_at);
        $this->assertSame(1, (int) $rows[0]->course_version);
        $this->assertSame('lessons_only', $rows[0]->source);
        $this->assertSame('in-progress', $this->enrolment()->status);
        $this->assertSame(1, (int) $this->enrolment()->completed_version);
    }

    public function test_a_completion_with_no_stamp_and_no_date_that_was_touched_a_moment_ago_still_counts_as_the_version_before_this_one(): void
    {
        $this->liveCourse();
        // completed before versions existed: no completed_version, no completed_at, and the row was touched just now (updated_at = this very second)
        $this->lmsLearner(self::LEARNER, 100, self::ET, 2, 'completed');
        DB::table('lms_course_enroll')->where('user_id', self::LEARNER)->update(['updated_at' => now(), 'completed_version' => null, 'completed_at' => null]);
        $this->materialChange();

        $this->publish(self::ADMIN, 100, $this->change('A new lesson was added', 'require'));

        $enrolment = $this->enrolment();
        $this->assertSame('in-progress', $enrolment->status);
        $this->assertSame(1, (int) $enrolment->completed_version, 'they completed version 1, not the version that was published a second ago');
        $this->assertTrue($this->mine(self::LEARNER)[100]['reopened']);
    }

    public function test_a_completion_without_a_stamped_version_reads_as_the_version_that_was_current_on_that_day(): void
    {
        $this->liveCourse();
        DB::table('lms_course_versions')->insert([
            'sub_institute_id' => self::ET, 'course_id' => 100, 'version' => 2, 'change_note' => 'Second', 'after_completion' => 'refresher', 'lesson_count' => 2,
            'content_hash' => str_repeat('a', 40), 'published_at' => '2026-12-05 09:00:00',
        ]);
        DB::table('lms_course_versions')->where('course_id', 100)->where('version', 1)->update(['published_at' => '2026-12-01 09:00:00']);
        DB::table('sub_std_map')->where('id', 100)->update(['content_version' => 2]);
        $this->lmsLearner(self::LEARNER, 100, self::ET, 2, 'completed');
        DB::table('lms_course_enroll')->where('user_id', self::LEARNER)->update(['completed_at' => '2026-12-02 10:00:00']);
        $this->lmsLearner(self::OTHER, 100, self::ET, 2, 'completed');
        DB::table('lms_course_enroll')->where('user_id', self::OTHER)->update(['completed_at' => '2026-12-06 10:00:00']);

        $this->assertSame(1, $this->mine(self::LEARNER)[100]['completed_version']);
        $this->assertTrue($this->mine(self::LEARNER)[100]['new_version_available'], 'completed before the refresher version was published');
        $this->assertSame(2, $this->mine(self::OTHER)[100]['completed_version']);
        $this->assertFalse($this->mine(self::OTHER)[100]['new_version_available'], 'completed after it');
    }

    // ================================================================== the learner takes the refresher

    public function test_a_learner_re_opens_their_own_completed_course_when_a_newer_version_exists_and_it_is_audited(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        $newLesson = $this->materialChange();
        $this->publish(self::ADMIN, 100, $this->change('A new lesson on the new policy', 'refresher'));

        $response = $this->refresher(self::LEARNER, 100);
        $body = $this->body($response);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertFalse($body['data']['completed'], 'there is a lesson to do');
        $this->assertSame(1, $body['data']['from_version']);
        $this->assertSame(2, $body['data']['content_version']);
        $this->assertTrue($body['data']['picture']['reopened']);
        $this->assertSame(['lessons' => 1, 'sessions' => 0], $body['data']['picture']['left_to_do']);

        $enrolment = $this->enrolment();
        $this->assertSame('in-progress', $enrolment->status);
        $this->assertSame(1, (int) $enrolment->completed_version);
        $this->assertCount(1, $this->history(), 'the completion that was superseded is still in the ledger');
        $this->assertSame(1, $this->eventsOf('lms.enrolment.refresher_taken'), 'audited');
        $audit = json_decode(DB::table('g2g_event')->where('type', 'lms.enrolment.refresher_taken')->value('payload'), true);
        $this->assertSame(self::LEARNER, (int) DB::table('g2g_event')->where('type', 'lms.enrolment.refresher_taken')->value('actor_id'));
        $this->assertSame(1, $audit['changes']['from']['version']);

        $this->lesson(self::LEARNER, 100, $newLesson);
        $this->assertSame('completed', $this->enrolment()->status);
        $this->assertSame(2, (int) $this->enrolment()->completed_version);
    }

    public function test_a_refresher_with_nothing_new_to_do_completes_at_once(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        DB::table('content_master')->where('id', 10002)->update(['title' => 'Lesson 2 reworded']);
        $this->publish(self::ADMIN, 100, $this->change('Reworded the second lesson title', 'refresher'));

        $body = $this->body($this->refresher(self::LEARNER, 100));

        $this->assertTrue($body['data']['completed']);
        $this->assertSame('completed', $this->enrolment()->status);
        $this->assertSame(2, (int) $this->enrolment()->completed_version);
        $this->assertCount(2, $this->history());
    }

    public function test_a_learner_can_only_take_the_refresher_for_their_own_completed_enrolment(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        $this->completeLessonsOnly(self::OTHER, 100);
        $this->materialChange();
        $this->publish(self::ADMIN, 100, $this->change('A new lesson on the new policy', 'refresher'));

        // a body that names somebody else is data: the token decides whose enrolment this is
        $r = $this->refresher(self::OTHER, 100, ['user_id' => self::LEARNER]);
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame('completed', $this->enrolment(self::LEARNER)->status, 'the person named in the body was not touched');
        $this->assertSame('in-progress', $this->enrolment(self::OTHER)->status, 'the caller re-opened their own');

        // somebody with no enrolment on the course
        $this->assertSame(404, $this->refresher(self::EMPLOYEE, 100)->getStatusCode());
        // somebody of another organisation: the course is not theirs
        $this->assertSame(404, $this->refresher(900, 100)->getStatusCode());
        // a course that does not exist
        $this->assertSame(404, $this->refresher(self::LEARNER, 99999)->getStatusCode());
    }

    public function test_a_learner_without_a_newer_version_or_without_a_completion_gets_409_and_nothing_changes(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        $this->lmsLearner(self::OTHER, 100, self::ET, 1, 'in-progress');

        $this->assertSame(409, $this->refresher(self::LEARNER, 100)->getStatusCode(), 'they hold the latest version');
        $this->assertSame(409, $this->refresher(self::OTHER, 100)->getStatusCode(), 'not completed');
        $this->assertSame('completed', $this->enrolment()->status);
        $this->assertSame(0, $this->eventsOf('lms.enrolment.refresher_taken'));
        $this->assertCount(1, $this->history());
    }

    public function test_a_refresher_is_refused_for_somebody_who_is_mid_course_even_when_a_newer_version_exists(): void
    {
        $this->liveCourse();
        $this->lmsLearner(self::LEARNER, 100, self::ET, 1, 'in-progress');
        $this->materialChange();
        $this->publish(self::ADMIN, 100, $this->change('A new lesson was added', 'refresher'));
        $before = $this->enrolment();

        $response = $this->refresher(self::LEARNER, 100);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertStringContainsString('not completed', $this->body($response)['message']);
        $this->assertEquals($before, $this->enrolment());
        $this->assertCount(0, $this->history());
        $this->assertSame(0, $this->eventsOf('lms.enrolment.refresher_taken'));
    }

    public function test_the_refresher_works_for_a_version_whose_effect_was_none_too_when_the_learner_asks(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        $this->materialChange();
        $this->publish(self::ADMIN, 100, $this->change('A new lesson was added', 'none'));

        $this->assertFalse($this->mine(self::LEARNER)[100]['new_version_available'], 'not advertised');
        $this->assertSame(200, $this->refresher(self::LEARNER, 100)->getStatusCode(), 'but the spec lets a learner take any newer version');
    }

    // ================================================================== the learner's own picture

    public function test_the_learner_endpoint_answers_for_the_caller_only_and_in_their_organisation_only(): void
    {
        $this->liveCourse();
        $this->completeLessonsOnly(self::LEARNER, 100);
        $this->lmsCourse(300, self::EO, 1);
        $this->lmsLearner(900, 300, self::EO, 1, 'completed');
        $this->materialChange();
        $this->publish(self::ADMIN, 100, $this->change('A new lesson was added', 'refresher'));

        $mine = $this->mine(self::LEARNER);
        $this->assertSame([100], array_keys($mine));
        $this->assertSame([300], array_keys($this->mine(900)));
        $this->assertSame([], $this->mine(self::OTHER));

        $fields = array_keys($mine[100]);
        foreach (['course_id', 'content_version', 'completed_version', 'new_version_available', 'change_note', 'published_at', 'after_completion'] as $field) {
            $this->assertContains($field, $fields);
        }
        // a query string that names another person is ignored
        $request = $this->req(self::OTHER, 'GET', ['user_id' => self::LEARNER], '/x?user_id=' . self::LEARNER);
        $this->assertSame([], $this->body($this->ctl()->learnerVersions($request))['data']);
    }

    public function test_a_course_of_another_organisation_never_appears_in_a_learners_picture_even_if_their_enrolment_names_their_own(): void
    {
        $this->liveCourse();   // a course of ET
        DB::table('lms_course_enroll')->insert(['sub_institute_id' => self::EO, 'user_id' => 900, 'course_id' => 100, 'status' => 'completed', 'start_date' => '2026-11-01']);

        $this->assertSame([], $this->mine(900), 'the course is not theirs to read, whatever a stray enrolment row says');
    }

    // ================================================================== the version log

    public function test_the_log_lists_every_version_newest_first_with_note_effect_who_when_and_lesson_count(): void
    {
        $this->liveCourse();
        $this->materialChange();
        $this->publish(self::ADMIN, 100, $this->change('Added the third lesson', 'refresher'));
        $this->materialChange();
        $this->publish(self::HR, 100, $this->change('Added the fourth lesson', 'none'));

        $body = $this->body($this->versionsOf(self::ADMIN, 100))['data'];

        $this->assertSame(100, $body['course_id']);
        $this->assertSame(3, $body['content_version']);
        $this->assertSame(1, $body['status']);
        $this->assertSame([3, 2, 1], array_column($body['versions'], 'version'));
        $this->assertSame([4, 3, 2], array_column($body['versions'], 'lesson_count'));
        $this->assertSame(['none', 'refresher', 'none'], array_column($body['versions'], 'after_completion'));
        $this->assertSame('Added the fourth lesson', $body['versions'][0]['change_note']);
        $this->assertSame(self::HR, $body['versions'][0]['published_by']);
        $this->assertSame('Ada Admin', $body['versions'][1]['published_by_name']);
        $this->assertNotEmpty($body['versions'][0]['published_at']);
    }

    public function test_looking_at_a_live_course_with_no_log_writes_its_baseline_once_and_a_draft_gets_none(): void
    {
        $this->lmsCourse(100, self::ET, 2);                                  // live, never published through the new gate
        $this->lmsCourse(101, self::ET, 2, null, ['status' => 0]);           // a draft

        $first = $this->body($this->versionsOf(self::ADMIN, 100))['data'];
        $again = $this->body($this->versionsOf(self::ADMIN, 100))['data'];
        $draft = $this->body($this->versionsOf(self::ADMIN, 101))['data'];

        $this->assertCount(1, $first['versions']);
        $this->assertSame(1, $first['versions'][0]['version']);
        $this->assertSame('Version history starts here.', $first['versions'][0]['change_note']);
        $this->assertNull($first['versions'][0]['published_by']);
        $this->assertCount(1, $again['versions'], 'the second look does not add one');
        $this->assertSame([], $draft['versions']);
        $this->assertCount(0, $this->logOf(101));

        // the baseline is what the next material change is compared with
        $this->materialChange();
        $facts = $this->body($this->publish(self::ADMIN, 100, [], true))['data'];
        $this->assertTrue($facts['changed']);
        $this->assertFalse($facts['first_publish']);
        $this->assertSame(2, $facts['version_next']);
    }

    // ================================================================== who may, and whose course

    public function test_a_person_with_no_right_is_refused_on_all_three_authoring_calls_and_nothing_is_written(): void
    {
        $this->lmsCourse(100, self::ET, 2, null, ['status' => 0]);

        foreach ([
            fn () => $this->publish(self::EMPLOYEE, 100),
            fn () => $this->publish(self::EMPLOYEE, 100, [], true),
            fn () => $this->versionsOf(self::EMPLOYEE, 100),
            fn () => $this->publish(self::LEARNER, 100, ['user_profile_name' => 'admin', 'profile' => 'admin', 'role' => 'administrator', 'sub_institute_id' => self::ET]),
        ] as $call) {
            $this->assertSame(403, $call()->getStatusCode());
        }

        $this->assertSame(0, (int) $this->course()->status);
        $this->assertCount(0, $this->logOf());
    }

    public function test_hr_and_a_profile_with_the_course_builder_edit_right_may_publish(): void
    {
        $this->lmsCourse(100, self::ET, 2, null, ['status' => 0]);
        $this->lmsCourse(101, self::ET, 2, null, ['status' => 0]);

        $this->assertSame(200, $this->publish(self::HR, 100)->getStatusCode());
        $this->assertSame(200, $this->publish(self::BUILDER, 101)->getStatusCode());
        $this->assertSame(200, $this->versionsOf(self::BUILDER, 101)->getStatusCode());
        $this->assertSame(self::BUILDER, (int) $this->logOf(101)[0]->published_by);
    }

    public function test_the_view_right_alone_is_not_enough(): void
    {
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 705)->update(['can_edit' => 0]);
        $this->lmsCourse(100, self::ET, 2, null, ['status' => 0]);

        $this->assertSame(403, $this->publish(self::BUILDER, 100)->getStatusCode());
    }

    public function test_a_course_of_another_organisation_answers_404_on_every_authoring_call(): void
    {
        $this->lmsCourse(100, self::ET, 2, null, ['status' => 0]);

        $this->assertSame(404, $this->publish(901, 100)->getStatusCode());
        $this->assertSame(404, $this->publish(901, 100, [], true)->getStatusCode());
        $this->assertSame(404, $this->versionsOf(901, 100)->getStatusCode());
        $this->assertSame(0, (int) $this->course()->status);
        $this->assertCount(0, $this->logOf());
        $this->assertSame(404, $this->publish(self::ADMIN, 99999)->getStatusCode());
    }

    public function test_no_token_is_refused(): void
    {
        $this->assertContains($this->ctl()->publish(Request::create('/x', 'POST'), 100)->getStatusCode(), [401, 403]);
        $this->assertContains($this->ctl()->learnerVersions(Request::create('/x', 'GET'))->getStatusCode(), [401, 403]);
        $this->assertContains($this->ctl()->refresher(Request::create('/x', 'POST'), 100)->getStatusCode(), [401, 403]);
    }

    // ================================================================== the route lines (the exact lines the lead adds)

    public function test_the_route_lines_given_to_the_lead_enforce_the_same_gate_through_the_real_middleware(): void
    {
        Route::middleware('api')->prefix('api')->group(function () {
            Route::post('/lms/courses/{id}/publish', [LmsCourseVersionController::class, 'publish'])->whereNumber('id')
                ->middleware('anyaccess:admin+hr,/module/lms/administration/course-builder@edit');
            Route::get('/lms/courses/{id}/versions', [LmsCourseVersionController::class, 'versions'])->whereNumber('id')
                ->middleware('anyaccess:admin+hr,/module/lms/administration/course-builder@edit');
            Route::get('/lms/learning/course-versions', [LmsCourseVersionController::class, 'learnerVersions']);
            Route::post('/lms/learning/courses/{courseId}/refresher', [LmsCourseVersionController::class, 'refresher'])->whereNumber('courseId');
        });
        $this->lmsCourse(100, self::ET, 2, null, ['status' => 0]);
        $as = fn (int $id) => ['Authorization' => 'Bearer ' . $this->tokens[$id], 'Accept' => 'application/json'];

        $this->assertSame(403, $this->postJson('/api/lms/courses/100/publish', [], $as(self::EMPLOYEE))->getStatusCode());
        $this->assertSame(403, $this->postJson('/api/lms/courses/100/publish?preview=1', [], $as(self::LEARNER))->getStatusCode());
        $this->assertSame(403, $this->getJson('/api/lms/courses/100/versions', $as(self::EMPLOYEE))->getStatusCode());
        $this->assertSame(401, $this->postJson('/api/lms/courses/100/publish')->getStatusCode());

        $preview = $this->postJson('/api/lms/courses/100/publish?preview=1', [], $as(self::ADMIN));
        $this->assertSame(200, $preview->getStatusCode(), (string) $preview->getContent());
        $this->assertSame(0, (int) $this->course()->status);
        $this->assertSame(200, $this->postJson('/api/lms/courses/100/publish', [], $as(self::BUILDER))->getStatusCode());
        $this->assertSame(200, $this->getJson('/api/lms/courses/100/versions', $as(self::HR))->getStatusCode());

        // the learner calls need only a token
        $this->assertSame(200, $this->getJson('/api/lms/learning/course-versions', $as(self::EMPLOYEE))->getStatusCode());
        $this->assertSame(404, $this->postJson('/api/lms/learning/courses/100/refresher', [], $as(self::EMPLOYEE))->getStatusCode());
    }

    // ================================================================== the stamps

    public function test_a_lessons_only_completion_stamps_the_enrolment_and_the_ledger_row_with_the_version_of_that_moment(): void
    {
        $this->liveCourse();
        DB::table('sub_std_map')->where('id', 100)->update(['content_version' => 4]);   // the course is on version 4 when the learner finishes

        $this->lmsLearner(self::LEARNER, 100, self::ET, 1, 'in-progress');
        $this->lesson(self::LEARNER, 100, 10002);

        $this->assertSame(4, (int) $this->enrolment()->completed_version);
        $this->assertSame(4, (int) $this->history()[0]->course_version);
    }

    public function test_a_quiz_pass_stamps_the_certificate_the_enrolment_and_the_ledger(): void
    {
        $this->assessedCourseCompletedByLearner(100);

        $this->assertSame(1, (int) DB::table('lms_certificates')->where('user_id', self::LEARNER)->value('course_version'));
        $this->assertSame(1, (int) $this->enrolment()->completed_version);
        $row = $this->history()->last();
        $this->assertSame('assessment', $row->source);
        $this->assertSame(1, (int) $row->course_version);
    }

    public function test_the_same_assessment_completion_written_twice_is_one_ledger_row_even_after_it_carries_a_version(): void
    {
        $this->assessedCourseCompletedByLearner(100);
        $certificate = (int) DB::table('lms_certificates')->where('user_id', self::LEARNER)->value('id');
        $before = $this->history()->count();

        $again = app(CourseLifecycle::class)->appendHistory(self::ET, self::LEARNER, 100, CourseLifecycle::SOURCE_ASSESSMENT, $certificate, now());

        $this->assertFalse($again);
        $this->assertSame($before, $this->history()->count());
    }

    public function test_a_certificate_is_never_re_stamped_by_a_later_completion(): void
    {
        $this->assessedCourseCompletedByLearner(100);
        $certificate = (int) DB::table('lms_certificates')->where('user_id', self::LEARNER)->value('id');
        DB::table('sub_std_map')->where('id', 100)->update(['content_version' => 3]);

        app(CourseVersions::class)->stampCompletion(self::ET, self::LEARNER, 100, $certificate);

        $this->assertSame(1, (int) DB::table('lms_certificates')->where('id', $certificate)->value('course_version'), 'earned on version 1');
        $this->assertSame(3, (int) $this->enrolment()->completed_version, 'the enrolment says the latest completion');
    }

    // ================================================================== deployed before the migrations

    public function test_a_back_end_deployed_before_the_migrations_still_gates_the_publish_and_does_not_fail(): void
    {
        foreach (array_reverse(['2027_01_10_100300_add_course_version_to_lms_certificates', '2027_01_10_100200_add_completed_version_to_lms_course_enroll', '2027_01_10_100100_create_lms_course_versions_table', '2027_01_10_100000_add_content_version_to_sub_std_map']) as $file) {
            (require base_path('database/migrations/' . $file . '.php'))->down();
        }
        $this->lmsCourse(100, self::ET, 2, null, ['status' => 0]);
        $this->lmsCourse(101, self::ET, 0, null, ['status' => 0]);

        $this->assertSame(422, $this->publish(self::ADMIN, 101)->getStatusCode(), 'the gate does not need the tables');
        $response = $this->publish(self::ADMIN, 100);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertFalse($this->body($response)['data']['versioning']);
        $this->assertSame(1, (int) $this->course()->status);

        $this->assertSame(200, $this->versionsOf(self::ADMIN, 100)->getStatusCode());
        $this->assertSame([], $this->body($this->versionsOf(self::ADMIN, 100))['data']['versions']);
        $this->completeLessonsOnly(self::LEARNER, 100);   // the completion door is untouched
        $this->assertSame('completed', $this->enrolment()->status);
        $this->assertSame([], array_values(array_filter($this->mine(self::LEARNER), fn ($r) => $r['new_version_available'])));
    }

    // ================================================================== the catalogue and the migrations

    public function test_the_event_is_in_the_catalogue_with_the_audit_consumer_only(): void
    {
        $this->assertSame([], EventCatalogue::assertInvariants());
        $this->assertSame(['AuditLogProjector'], array_keys(EventCatalogue::SHIPPED['course.version_published']));
    }

    public function test_the_four_migrations_go_up_repeat_and_down_leaving_the_rest_alone(): void
    {
        $names = array_slice(self::MIGRATIONS, 3);
        foreach (array_reverse($names) as $file) {
            (require base_path('database/migrations/' . $file . '.php'))->down();
        }
        $this->assertFalse(Schema::hasColumn('sub_std_map', 'content_version'));
        $this->assertFalse(Schema::hasTable('lms_course_versions'));
        $this->assertFalse(Schema::hasColumn('lms_course_enroll', 'completed_version'));
        $this->assertFalse(Schema::hasColumn('lms_certificates', 'course_version'));
        $this->assertTrue(Schema::hasColumn('lms_course_enroll', 'completed_at'), 'S1 columns were not touched');

        DB::table('sub_std_map')->insert(['id' => 5, 'display_name' => 'Old course', 'sub_institute_id' => self::ET]);
        foreach ([1, 2] as $_) {   // the second pass is the guarded repeat
            foreach ($names as $file) {
                (require base_path('database/migrations/' . $file . '.php'))->up();
            }
        }

        $this->assertSame(1, (int) DB::table('sub_std_map')->where('id', 5)->value('content_version'), 'an existing course reads version 1');
        $this->assertTrue(Schema::hasColumn('lms_course_enroll', 'completed_version'));
        $this->assertTrue(Schema::hasColumn('lms_certificates', 'course_version'));
        $this->assertEqualsCanonicalizing(
            ['id', 'sub_institute_id', 'course_id', 'version', 'change_note', 'after_completion', 'lesson_count', 'content_hash', 'quiz_paper_id', 'published_by', 'published_at', 'created_at'],
            Schema::getColumnListing('lms_course_versions')
        );
        $unique = collect(Schema::getIndexes('lms_course_versions'))->firstWhere('name', 'uq_lcv_course_version');
        $this->assertNotNull($unique);
        $this->assertTrue($unique['unique']);
        $this->assertSame(['sub_institute_id', 'course_id', 'version'], $unique['columns']);

        foreach (array_reverse($names) as $file) {
            (require base_path('database/migrations/' . $file . '.php'))->down();
            (require base_path('database/migrations/' . $file . '.php'))->down();   // down twice is safe
        }
        $this->assertFalse(Schema::hasTable('lms_course_versions'));
        $this->assertFalse(Schema::hasColumn('sub_std_map', 'content_version'));
    }

    public function test_the_database_refuses_two_rows_for_one_version(): void
    {
        $this->liveCourse();
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);

        DB::table('lms_course_versions')->insert([
            'sub_institute_id' => self::ET, 'course_id' => 100, 'version' => 1, 'change_note' => 'again', 'after_completion' => 'none', 'lesson_count' => 2,
            'content_hash' => str_repeat('b', 40), 'published_at' => now(),
        ]);
    }

    public function test_a_second_publisher_who_loses_the_race_is_told_to_reload_and_nothing_is_changed_or_duplicated(): void
    {
        $this->liveCourse();
        $this->materialChange();
        // the other administrator's version 2 lands between our read of the log and our insert: the moment the service has read the log, a concurrent request commits its row
        $fired = false;
        DB::listen(function ($query) use (&$fired) {
            if (! $fired && str_contains($query->sql, 'from "lms_course_versions"') && str_contains($query->sql, 'order by "version"')) {
                $fired = true;
                DB::table('lms_course_versions')->insert([
                    'sub_institute_id' => self::ET, 'course_id' => 100, 'version' => 2, 'change_note' => 'Won the race', 'after_completion' => 'none', 'lesson_count' => 3,
                    'content_hash' => str_repeat('c', 40), 'published_at' => now(),
                ]);
            }
        });

        $response = $this->publish(self::ADMIN, 100, $this->change('The second administrator saves too', 'require'));

        $this->assertSame(409, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringContainsString('Reload', $this->body($response)['message']);
        $this->assertSame([1, 2], $this->logOf()->pluck('version')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('Won the race', $this->logOf()[1]->change_note);
        $this->assertSame(1, (int) $this->course()->content_version, 'the loser changed nothing on the course');
    }
}
