<?php

/**
 * S0 security slice, track T2 - course discussions (LMS-166) and the course content read (LMS-204).
 *
 * LMS-166: the four discussion endpoints filtered by course_id or thread id only. A user of one organisation could read another organisation's discussion by
 * guessing a course id, post and reply into it, and an admin / HR of one organisation could delete another organisation's threads together with their replies.
 *
 * LMS-204: GET /api/lms/learning/courses/{id} returned every chapter and lesson (title, filename, url) of any course of the organisation to any signed-in user,
 * drafts included. It now answers admin / HR, or a learner with a live enrolment (enrolled / in-progress / completed) on the course, whatever its status (decision D1).
 *
 * Runs on PHPUnit's in-memory SQLite; nothing here touches a real database.
 *
 * G-HARNESS-01: the controller caches the caller's identity on its own instance and the router keeps one instance per route for the life of the test
 * application, so send() flushes the cached controllers before every request. A production request is a fresh process and never needs it.
 */

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LmsDiscussionSecurityTest extends TestCase
{
    private int $admin;
    private int $hr;
    private int $alice;      // employee, organisation 1, enrolled on 50
    private int $bob;        // employee, organisation 1
    private int $carol;      // employee, organisation 2
    private int $adminT2;

    private int $thread;         // organisation 1, course 50, written by alice
    private int $foreignThread;  // organisation 2, course 60, written by carol

    protected function setUp(): void
    {
        parent::setUp();

        // RoleKey remembers profile id -> role for the whole PHP process; this test's profile ids mean something else in other tests.
        RoleKey::flushCache();

        // MariaDB's CONCAT_WS, which the controller's queries use and SQLite 3.39 does not have.
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT_WS', fn (...$parts) => implode((string) array_shift($parts), array_filter($parts, fn ($p) => $p !== null)), -1);

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('sub_std_map', function ($t) {
            $t->id();
            $t->unsignedBigInteger('standard_id')->nullable();
            $t->string('display_name')->nullable();
            $t->string('subject_code')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('chapter_master', function ($t) {
            $t->id();
            $t->unsignedBigInteger('standard_id')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('chapter_name');
            $t->text('chapter_desc')->nullable();
            $t->integer('show_hide')->nullable();
            $t->integer('sort_order')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('content_master', function ($t) {
            $t->id();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->unsignedBigInteger('chapter_id')->nullable();
            $t->string('title')->nullable();
            $t->text('description')->nullable();
            $t->text('filename')->nullable();
            $t->string('file_type')->nullable();
            $t->string('file_size')->nullable();
            $t->text('url')->nullable();
            $t->string('content_category')->nullable();
            $t->integer('sort_order')->nullable();
            $t->integer('show_hide')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_content_progress', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('chapter_id')->nullable();
            $t->unsignedBigInteger('content_id');
            $t->string('status')->default('not-started');
            $t->unsignedInteger('last_position_seconds')->nullable();
            $t->unsignedInteger('time_spent_seconds')->default(0);
            $t->timestamp('completed_at')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_course_settings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('course_id');
            $t->tinyInteger('sequential_unlock')->default(0);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_content_category', function ($t) {
            $t->id();
            $t->string('category_name');
            $t->integer('sort_order')->nullable();
            $t->tinyInteger('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->default(0);
            $t->softDeletes();
        });
        Schema::create('lms_course_enroll', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->default(0);
            $t->unsignedBigInteger('course_id')->default(0);
            $t->string('status')->default('enrolled');
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        // sessionCounts() reads these for the progress figure.
        Schema::create('lms_virtual_classroom', function ($t) {
            $t->id();
            $t->unsignedBigInteger('course_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('lms_session_registrations', function ($t) {
            $t->id();
            $t->unsignedBigInteger('session_id');
            $t->unsignedBigInteger('user_id');
            $t->string('status')->default('registered');
            $t->softDeletes();
        });
        Schema::create('lms_course_discussions', function ($t) {
            $t->id();
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('chapter_id')->nullable();
            $t->unsignedBigInteger('content_id')->nullable();
            $t->unsignedBigInteger('user_id');
            $t->string('title')->nullable();
            $t->text('message');
            $t->tinyInteger('is_instructor')->default(0);
            $t->tinyInteger('is_resolved')->default(0);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_course_discussion_replies', function ($t) {
            $t->id();
            $t->unsignedBigInteger('discussion_id');
            $t->unsignedBigInteger('user_id');
            $t->text('message');
            $t->tinyInteger('is_instructor')->default(0);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 1],
            ['id' => 2, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 1],
            ['id' => 3, 'name' => 'HR Manager', 'role_key' => 'hr_manager', 'sub_institute_id' => 1],
            ['id' => 4, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 2],
            ['id' => 5, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 2],
        ]);

        $person = fn (string $first, string $last, int $tenant, int $profile) => DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($first), 'first_name' => $first, 'last_name' => $last, 'sub_institute_id' => $tenant, 'user_profile_id' => $profile,
        ]);
        $this->admin = $person('Ada', 'Admin', 1, 2);
        $this->hr = $person('Hana', 'Hr', 1, 3);
        $this->alice = $person('Alice', 'Ng', 1, 1);
        $this->bob = $person('Bob', 'Rao', 1, 1);
        $this->carol = $person('Carol', 'Foreign', 2, 4);
        $this->adminT2 = $person('Zed', 'Boss', 2, 5);

        // 50 published, 51 draft (status 0), 52 published with nobody enrolled, 60 belongs to organisation 2
        DB::table('sub_std_map')->insert([
            ['id' => 50, 'display_name' => 'Fire Safety', 'subject_code' => 'C50', 'sub_institute_id' => 1, 'status' => 1],
            ['id' => 51, 'display_name' => 'Draft Course', 'subject_code' => 'C51', 'sub_institute_id' => 1, 'status' => 0],
            ['id' => 52, 'display_name' => 'Not Enrolled Here', 'subject_code' => 'C52', 'sub_institute_id' => 1, 'status' => 1],
            ['id' => 60, 'display_name' => 'Foreign Course', 'subject_code' => 'C60', 'sub_institute_id' => 2, 'status' => 1],
        ]);
        foreach ([50, 51, 52, 60] as $course) {
            $chapter = DB::table('chapter_master')->insertGetId(['subject_id' => $course, 'chapter_name' => "Chapter of $course", 'sort_order' => 1, 'sub_institute_id' => $course === 60 ? 2 : 1]);
            DB::table('content_master')->insert([
                'subject_id' => $course, 'chapter_id' => $chapter, 'title' => "Lesson of $course", 'filename' => "secret-$course.mp4", 'file_type' => 'video',
                'url' => "https://media.example.test/secret-$course.mp4", 'sort_order' => 1, 'sub_institute_id' => $course === 60 ? 2 : 1,
            ]);
        }

        $enrol = fn (int $user, int $course, int $tenant, string $status = 'enrolled', ?string $deleted = null) => DB::table('lms_course_enroll')->insert([
            'user_id' => $user, 'course_id' => $course, 'sub_institute_id' => $tenant, 'status' => $status, 'start_date' => '2026-12-01', 'created_at' => now(), 'deleted_at' => $deleted,
        ]);
        $enrol($this->alice, 50, 1);
        $enrol($this->alice, 51, 1);       // enrolled on a DRAFT course
        $enrol($this->carol, 60, 2);

        $post = fn (int $course, int $user, int $tenant, string $message) => DB::table('lms_course_discussions')->insertGetId([
            'course_id' => $course, 'user_id' => $user, 'title' => 'Question', 'message' => $message, 'sub_institute_id' => $tenant, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->thread = $post(50, $this->alice, 1, 'How long is the drill?');
        $this->foreignThread = $post(60, $this->carol, 2, 'Foreign secret question');
        DB::table('lms_course_discussion_replies')->insert(['discussion_id' => $this->thread, 'user_id' => $this->bob, 'message' => 'Twenty minutes.', 'sub_institute_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lms_course_discussion_replies')->insert(['discussion_id' => $this->foreignThread, 'user_id' => $this->carol, 'message' => 'Foreign reply', 'sub_institute_id' => 2, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        RoleKey::flushCache();

        parent::tearDown();
    }

    private function send(string $method, string $uri, array $data, int $userId)
    {
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }

        $headers = ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('t')->plainTextToken, 'Accept' => 'application/json'];

        return $this->json($method, $uri, $data, $headers);
    }

    private function enrolAlice(int $course, string $status, ?string $deletedAt = null): void
    {
        DB::table('lms_course_enroll')->where('user_id', $this->alice)->where('course_id', $course)->delete();
        DB::table('lms_course_enroll')->insert(['user_id' => $this->alice, 'course_id' => $course, 'sub_institute_id' => 1, 'status' => $status, 'start_date' => '2026-12-01', 'created_at' => now(), 'deleted_at' => $deletedAt]);
    }

    // ── LMS-166: reading ────────────────────────────────────────────────────

    public function test_a_learner_still_reads_the_discussion_of_a_course_of_their_organisation(): void
    {
        $rows = $this->send('GET', '/api/lms/learning/discussions?course_id=50', [], $this->bob)->assertOk()->json('data');

        $this->assertSame([$this->thread], collect($rows)->pluck('id')->all());
        $this->assertSame('Alice Ng', $rows[0]['author_name']);
        $this->assertSame(1, $rows[0]['reply_count']);
        $this->assertSame('Bob Rao', $rows[0]['replies'][0]['author_name']);
        $this->assertSame(['id', 'course_id', 'chapter_id', 'content_id', 'user_id', 'title', 'message', 'is_instructor', 'is_resolved', 'created_at', 'author_name', 'content_title', 'replies', 'reply_count'], array_keys($rows[0]), 'same shape');
    }

    public function test_the_discussion_of_another_organisations_course_is_404(): void
    {
        $r = $this->send('GET', '/api/lms/learning/discussions?course_id=60', [], $this->bob);

        $this->assertSame(404, $r->getStatusCode());
        $this->assertStringNotContainsString('Foreign', $r->getContent());

        $this->assertSame(404, $this->send('GET', '/api/lms/learning/discussions?course_id=50', [], $this->carol)->getStatusCode());
        $this->assertSame(404, $this->send('GET', '/api/lms/learning/discussions?course_id=99999', [], $this->bob)->getStatusCode());
        $this->assertSame(422, $this->send('GET', '/api/lms/learning/discussions', [], $this->bob)->getStatusCode(), 'course_id is still required');
    }

    public function test_a_thread_or_reply_stamped_by_another_organisation_is_not_shown(): void
    {
        // rows planted before the fix: an organisation-2 user posted into organisation 1's course
        $planted = DB::table('lms_course_discussions')->insertGetId(['course_id' => 50, 'user_id' => $this->carol, 'title' => 'Planted', 'message' => 'planted thread', 'sub_institute_id' => 2, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lms_course_discussion_replies')->insert(['discussion_id' => $this->thread, 'user_id' => $this->carol, 'message' => 'planted reply', 'sub_institute_id' => 2, 'created_at' => now(), 'updated_at' => now()]);

        $rows = $this->send('GET', '/api/lms/learning/discussions?course_id=50', [], $this->bob)->assertOk()->json('data');

        $this->assertSame([$this->thread], collect($rows)->pluck('id')->all());
        $this->assertNotContains($planted, collect($rows)->pluck('id')->all());
        $this->assertStringNotContainsString('planted', json_encode($rows));
    }

    // ── LMS-166: posting and replying ───────────────────────────────────────

    public function test_a_learner_still_starts_a_thread_on_a_course_of_their_organisation(): void
    {
        $r = $this->send('POST', '/api/lms/learning/discussions', ['course_id' => 50, 'title' => 'Hello', 'message' => 'A new question'], $this->bob);

        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $row = DB::table('lms_course_discussions')->find($r->json('data.id'));
        $this->assertSame(1, (int) $row->sub_institute_id);
        $this->assertSame($this->bob, (int) $row->user_id);
        $this->assertSame(0, (int) $row->is_instructor);
    }

    public function test_an_admin_post_is_marked_as_an_instructor_post(): void
    {
        $r = $this->send('POST', '/api/lms/learning/discussions', ['course_id' => 50, 'message' => 'From the instructor'], $this->admin);

        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $this->assertSame(1, (int) DB::table('lms_course_discussions')->where('id', $r->json('data.id'))->value('is_instructor'));
    }

    public function test_nobody_starts_a_thread_on_another_organisations_course(): void
    {
        $before = DB::table('lms_course_discussions')->count();

        $r = $this->send('POST', '/api/lms/learning/discussions', ['course_id' => 60, 'message' => 'Planting a thread'], $this->bob);

        $this->assertSame(404, $r->getStatusCode(), $r->getContent());
        $this->assertSame($before, DB::table('lms_course_discussions')->count(), 'nothing was written');
        $this->assertSame(404, $this->send('POST', '/api/lms/learning/discussions', ['course_id' => 60, 'message' => 'Planting a thread'], $this->admin)->getStatusCode());
    }

    public function test_a_learner_still_replies_in_their_own_organisation(): void
    {
        $r = $this->send('POST', "/api/lms/learning/discussions/{$this->thread}/replies", ['message' => 'Thanks'], $this->bob);

        $this->assertSame(201, $r->getStatusCode(), $r->getContent());
        $reply = DB::table('lms_course_discussion_replies')->find($r->json('data.id'));
        $this->assertSame(1, (int) $reply->sub_institute_id, 'the reply carries the tenant');
        $this->assertSame($this->bob, (int) $reply->user_id);
    }

    public function test_nobody_replies_to_another_organisations_thread(): void
    {
        $before = DB::table('lms_course_discussion_replies')->count();

        $r = $this->send('POST', "/api/lms/learning/discussions/{$this->foreignThread}/replies", ['message' => 'Planting a reply'], $this->bob);

        $this->assertSame(404, $r->getStatusCode(), $r->getContent());
        $this->assertSame($before, DB::table('lms_course_discussion_replies')->count());
        $this->assertSame(404, $this->send('POST', "/api/lms/learning/discussions/{$this->thread}/replies", ['message' => 'x'], $this->carol)->getStatusCode());
    }

    // ── LMS-166: deleting ───────────────────────────────────────────────────

    public function test_an_author_still_deletes_their_own_thread_with_its_replies(): void
    {
        $r = $this->send('DELETE', "/api/lms/learning/discussions/{$this->thread}", [], $this->alice);

        $this->assertSame(200, $r->getStatusCode(), $r->getContent());
        $this->assertSame(['id' => $this->thread], $r->json('data'));
        $this->assertNotNull(DB::table('lms_course_discussions')->where('id', $this->thread)->value('deleted_at'));
        $this->assertSame(0, DB::table('lms_course_discussion_replies')->where('discussion_id', $this->thread)->whereNull('deleted_at')->count());
    }

    public function test_admin_and_hr_still_moderate_a_thread_of_their_own_organisation(): void
    {
        $this->assertSame(200, $this->send('DELETE', "/api/lms/learning/discussions/{$this->thread}", [], $this->admin)->getStatusCode());

        $second = DB::table('lms_course_discussions')->insertGetId(['course_id' => 50, 'user_id' => $this->alice, 'message' => 'second', 'sub_institute_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(200, $this->send('DELETE', "/api/lms/learning/discussions/{$second}", [], $this->hr)->getStatusCode());
    }

    public function test_a_colleague_cannot_delete_somebody_elses_thread(): void
    {
        $r = $this->send('DELETE', "/api/lms/learning/discussions/{$this->thread}", [], $this->bob);

        $this->assertSame(403, $r->getStatusCode());
        $this->assertNull(DB::table('lms_course_discussions')->where('id', $this->thread)->value('deleted_at'));
    }

    public function test_another_organisations_admin_cannot_delete_a_thread_here(): void
    {
        $r = $this->send('DELETE', "/api/lms/learning/discussions/{$this->thread}", [], $this->adminT2);

        $this->assertSame(404, $r->getStatusCode(), $r->getContent());
        $this->assertNull(DB::table('lms_course_discussions')->where('id', $this->thread)->value('deleted_at'));
        $this->assertSame(1, DB::table('lms_course_discussion_replies')->where('discussion_id', $this->thread)->whereNull('deleted_at')->count(), 'its replies are untouched');

        $this->assertSame(404, $this->send('DELETE', "/api/lms/learning/discussions/{$this->foreignThread}", [], $this->admin)->getStatusCode());
        $this->assertNull(DB::table('lms_course_discussions')->where('id', $this->foreignThread)->value('deleted_at'));
    }

    // ── LMS-204: the course module tree ─────────────────────────────────────

    public function test_admin_and_hr_read_a_published_course_tree(): void
    {
        foreach ([$this->admin, $this->hr] as $caller) {
            $data = $this->send('GET', '/api/lms/learning/courses/50', [], $caller)->assertOk()->json('data');

            $this->assertSame(50, $data['course']['id']);
            $this->assertSame('Lesson of 50', $data['chapters'][0]['content'][0]['title']);
            $this->assertSame('https://media.example.test/secret-50.mp4', $data['chapters'][0]['content'][0]['url']);
        }
    }

    public function test_admin_and_hr_read_a_draft_course_tree(): void
    {
        foreach ([$this->admin, $this->hr] as $caller) {
            $data = $this->send('GET', '/api/lms/learning/courses/51', [], $caller)->assertOk()->json('data');

            $this->assertSame('Lesson of 51', $data['chapters'][0]['content'][0]['title']);
        }
    }

    public function test_an_enrolled_learner_still_reads_the_tree_with_the_same_shape(): void
    {
        foreach (['enrolled', 'in-progress', 'completed'] as $status) {
            $this->enrolAlice(50, $status);

            $data = $this->send('GET', '/api/lms/learning/courses/50', [], $this->alice)->assertOk()->json('data');

            $this->assertSame($status, $data['enrollment']['status'], $status);
            $this->assertSame('Lesson of 50', $data['chapters'][0]['content'][0]['title'], $status);
            $this->assertSame(
                ['course', 'enrollment', 'chapters', 'total_content', 'completed_content', 'total_sessions', 'attended_sessions', 'progress_percent', 'awaiting_assessment', 'awaiting_since', 'certificate_blocked_reason', 'time_spent_seconds', 'content_categories'],
                array_keys($data),
                'the player reads this shape'
            );
            $this->assertSame(['id', 'chapter_name', 'chapter_desc', 'standard_id', 'subject_id', 'sort_order', 'show_hide', 'content', 'total_content', 'completed_content'], array_keys($data['chapters'][0]));
        }
    }

    public function test_a_pending_enrolment_does_not_open_the_course(): void
    {
        $this->enrolAlice(50, 'pending');

        $r = $this->send('GET', '/api/lms/learning/courses/50', [], $this->alice);

        $this->assertSame(403, $r->getStatusCode());
        $this->assertStringNotContainsString('secret-50', $r->getContent());
    }

    public function test_no_enrolment_means_no_content(): void
    {
        $r = $this->send('GET', '/api/lms/learning/courses/52', [], $this->alice);

        $this->assertSame(403, $r->getStatusCode());
        $this->assertStringNotContainsString('secret-52', $r->getContent());
        $this->assertSame(403, $this->send('GET', '/api/lms/learning/courses/50', [], $this->bob)->getStatusCode(), 'bob has no enrolment on 50');
    }

    public function test_a_withdrawn_enrolment_does_not_open_the_course(): void
    {
        $this->enrolAlice(50, 'enrolled', now()->toDateTimeString());

        $this->assertSame(403, $this->send('GET', '/api/lms/learning/courses/50', [], $this->alice)->getStatusCode());
    }

    public function test_a_learner_with_a_live_enrolment_keeps_reading_a_course_that_was_unpublished(): void
    {
        // owner decision D1 (9 Dec 2026): taking a course off the catalogue (status 0) must not lock out the people already taking it.
        // Alice is enrolled on course 51, which is status 0.
        foreach (['enrolled', 'in-progress', 'completed'] as $status) {
            $this->enrolAlice(51, $status);

            $data = $this->send('GET', '/api/lms/learning/courses/51', [], $this->alice)->assertOk()->json('data');

            $this->assertSame(0, (int) $data['course']['status'], $status);
            $this->assertSame('Lesson of 51', $data['chapters'][0]['content'][0]['title'], $status);
        }
    }

    public function test_a_course_that_was_published_and_then_unpublished_stays_open_to_its_enrolled_learners_only(): void
    {
        DB::table('sub_std_map')->where('id', 50)->update(['status' => 0]);   // alice is enrolled on 50, bob is not

        $this->assertSame('Lesson of 50', $this->send('GET', '/api/lms/learning/courses/50', [], $this->alice)->assertOk()->json('data.chapters.0.content.0.title'));

        $r = $this->send('GET', '/api/lms/learning/courses/50', [], $this->bob);
        $this->assertSame(403, $r->getStatusCode(), 'no enrolment, no content');
        $this->assertStringNotContainsString('secret-50', $r->getContent());
    }

    public function test_an_unpublished_course_with_only_a_pending_or_withdrawn_enrolment_is_closed(): void
    {
        $this->enrolAlice(51, 'pending');
        $this->assertSame(403, $this->send('GET', '/api/lms/learning/courses/51', [], $this->alice)->getStatusCode());

        $this->enrolAlice(51, 'enrolled', now()->toDateTimeString());
        $this->assertSame(403, $this->send('GET', '/api/lms/learning/courses/51', [], $this->alice)->getStatusCode());
    }

    public function test_a_draft_nobody_is_enrolled_on_stays_closed_to_learners_and_open_to_admin_and_hr(): void
    {
        DB::table('lms_course_enroll')->where('course_id', 51)->delete();   // a never-published draft has no enrolments

        $r = $this->send('GET', '/api/lms/learning/courses/51', [], $this->alice);
        $this->assertSame(403, $r->getStatusCode());
        $this->assertStringNotContainsString('secret-51', $r->getContent());

        $this->assertSame(200, $this->send('GET', '/api/lms/learning/courses/51', [], $this->admin)->getStatusCode());
        $this->assertSame(200, $this->send('GET', '/api/lms/learning/courses/51', [], $this->hr)->getStatusCode());
    }

    public function test_a_deleted_course_is_404_even_to_a_learner_who_was_enrolled_on_it(): void
    {
        DB::table('sub_std_map')->where('id', 51)->update(['deleted_at' => now()]);

        $this->assertSame(404, $this->send('GET', '/api/lms/learning/courses/51', [], $this->alice)->getStatusCode());
        $this->assertSame(404, $this->send('GET', '/api/lms/learning/courses/51', [], $this->admin)->getStatusCode());
    }

    public function test_a_course_of_another_organisation_is_404_for_everybody(): void
    {
        foreach ([$this->alice, $this->admin, $this->hr] as $caller) {
            $r = $this->send('GET', '/api/lms/learning/courses/60', [], $caller);

            $this->assertSame(404, $r->getStatusCode());
            $this->assertStringNotContainsString('secret-60', $r->getContent());
        }

        $this->assertSame(404, $this->send('GET', '/api/lms/learning/courses/50', [], $this->adminT2)->getStatusCode());
        $this->assertSame(404, $this->send('GET', '/api/lms/learning/courses/50', [], $this->carol)->getStatusCode());
    }
}
