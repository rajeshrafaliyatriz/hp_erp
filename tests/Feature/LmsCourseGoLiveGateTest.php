<?php

/**
 * LMS-001 on the older writers (S2 follow-up, 9 Dec 2026).
 *
 * POST /lms/courses/{id}/publish refuses a course with no live lesson. Three older routes can still write status 1 straight onto sub_std_map: PUT /lms/courses/{id}, POST /lms/courses and the
 * catalogue's bulk Activate. They now ask the same question, but only of a move from draft to live, so saving a course that is already live never starts to fail. Product Learning cards (no
 * lessons by design) are exempt on every path.
 */

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use App\Services\Lms\CourseVersions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LmsCourseGoLiveGateTest extends TestCase
{
    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();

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
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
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
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('sub_std_map', function ($t) {
            $t->id();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->unsignedBigInteger('standard_id')->nullable();
            foreach (['allow_grades', 'elective_subject', 'proficiency', 'display_name', 'subject_code', 'subject_type', 'short_name', 'load', 'optional_type', 'add_content', 'allow_content', 'subject_category', 'display_image', 'content_quantity'] as $c) {
                $t->string($c)->nullable();
            }
            $t->text('jobrole')->nullable();
            $t->integer('sort_order')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->integer('certificate_validity_months')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('content_master', function ($t) {
            $t->id();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->unsignedBigInteger('chapter_id')->nullable();
            $t->string('title')->nullable();
            $t->softDeletes();
        });
        foreach (['lms_course_settings' => ['course_id', 'sub_institute_id'], 'lms_course_prerequisites' => ['course_id', 'prerequisite_course_id', 'sub_institute_id']] as $tbl => $cols) {
            Schema::create($tbl, function ($t) use ($cols) {
                $t->id();
                foreach ($cols as $c) {
                    $t->unsignedBigInteger($c)->nullable();
                }
                $t->timestamps();
                $t->softDeletes();
            });
        }

        DB::table('tbluserprofilemaster')->insert(['id' => 3, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 1]);
        DB::table('hrms_departments')->insert(['id' => 1, 'department' => 'Engineering', 'sub_institute_id' => 1]);
        $this->admin = DB::table('tbluser')->insertGetId(['user_name' => 'admin', 'sub_institute_id' => 1, 'user_profile_id' => 3]);

        // 10 draft, no lesson | 11 draft, one live lesson | 12 draft, only a deleted lesson | 13 LIVE, no lesson | 14 draft card, no lesson
        foreach ([[10, 0, null], [11, 0, null], [12, 0, null], [13, 1, null], [14, 0, 'Product Learning']] as [$id, $status, $category]) {
            DB::table('sub_std_map')->insert(['id' => $id, 'display_name' => "Course {$id}", 'standard_id' => 1, 'sub_institute_id' => 1, 'status' => $status, 'subject_category' => $category]);
        }
        DB::table('content_master')->insert([
            ['id' => 1, 'subject_id' => 11, 'title' => 'Lesson', 'deleted_at' => null],
            ['id' => 2, 'subject_id' => 12, 'title' => 'Gone', 'deleted_at' => now()],
        ]);
    }

    private function as(): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($this->admin)->createToken('probe')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function save(int $id, int $status, array $extra = [])
    {
        $name = DB::table('sub_std_map')->where('id', $id)->value('display_name');

        return $this->putJson("/api/lms/courses/{$id}", ['display_name' => $name, 'standard_id' => 1, 'status' => $status] + $extra, $this->as());
    }

    private function courseStatus(int $id): int
    {
        return (int) DB::table('sub_std_map')->where('id', $id)->value('status');
    }

    public function test_the_update_route_refuses_to_take_a_course_with_no_lesson_live(): void
    {
        $r = $this->save(10, 1);

        $this->assertSame(422, $r->getStatusCode());
        $this->assertSame(CourseVersions::NO_LESSON_MESSAGE, $r->json('message'));
        $this->assertSame(0, $this->courseStatus(10));
    }

    public function test_a_lesson_that_was_deleted_does_not_count(): void
    {
        $this->assertSame(422, $this->save(12, 1)->getStatusCode());
        $this->assertSame(0, $this->courseStatus(12));
    }

    public function test_the_update_route_publishes_a_course_that_has_a_live_lesson(): void
    {
        $this->assertSame(200, $this->save(11, 1)->getStatusCode());
        $this->assertSame(1, $this->courseStatus(11));
    }

    public function test_saving_a_course_that_is_already_live_never_starts_to_fail(): void
    {
        // 13 went live before the gate existed and has no lesson: a save that keeps it live is not a move from draft to live
        $this->assertSame(200, $this->save(13, 1, ['sort_order' => 4])->getStatusCode());
        $this->assertSame(1, $this->courseStatus(13));
        // and taking it offline is always allowed
        $this->assertSame(200, $this->save(13, 0)->getStatusCode());
        $this->assertSame(0, $this->courseStatus(13));
    }

    public function test_a_product_card_goes_live_with_no_lesson(): void
    {
        $this->assertSame(200, $this->save(14, 1)->getStatusCode());
        $this->assertSame(1, $this->courseStatus(14));
    }

    public function test_a_new_course_cannot_be_created_live_but_can_be_created_as_a_draft_or_as_a_card(): void
    {
        $base = ['standard_id' => 1];

        $refused = $this->postJson('/api/lms/courses', $base + ['display_name' => 'Born live', 'status' => 1], $this->as());
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame(CourseVersions::NO_LESSON_MESSAGE, $refused->json('message'));
        $this->assertSame(0, DB::table('sub_std_map')->where('display_name', 'Born live')->count());

        $this->assertSame(201, $this->postJson('/api/lms/courses', $base + ['display_name' => 'A draft', 'status' => 0], $this->as())->getStatusCode());
        $this->assertSame(201, $this->postJson('/api/lms/courses', $base + ['display_name' => 'A card', 'status' => 1, 'subject_category' => 'Product Learning'], $this->as())->getStatusCode());
    }

    public function test_bulk_activate_leaves_the_empty_course_as_a_draft_and_activates_the_rest(): void
    {
        $r = $this->postJson('/api/lms/courses/bulk', ['action' => 'activate', 'ids' => [10, 11, 14]], $this->as());

        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame([10], $r->json('data.blocked'));
        $this->assertSame([11, 14], $r->json('data.ids'));
        $this->assertSame(2, $r->json('data.affected'));
        $this->assertSame(0, $r->json('data.skipped'));
        $this->assertStringContainsString('1 left as a draft because it has no lesson', $r->json('message'));
        $this->assertSame([0, 1, 1], [$this->courseStatus(10), $this->courseStatus(11), $this->courseStatus(14)]);
    }

    public function test_bulk_activate_of_only_empty_courses_changes_nothing_and_says_why(): void
    {
        $r = $this->postJson('/api/lms/courses/bulk', ['action' => 'activate', 'ids' => [10, 12]], $this->as());

        $this->assertSame(422, $r->getStatusCode());
        $this->assertSame(CourseVersions::NO_LESSON_MESSAGE, $r->json('message'));
        $this->assertSame([10, 12], $r->json('data.blocked'));
        $this->assertSame([0, 0], [$this->courseStatus(10), $this->courseStatus(12)]);
    }

    public function test_bulk_deactivate_and_a_live_empty_course_are_untouched_by_the_gate(): void
    {
        $r = $this->postJson('/api/lms/courses/bulk', ['action' => 'deactivate', 'ids' => [13]], $this->as());

        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame([], $r->json('data.blocked'));
        $this->assertSame(0, $this->courseStatus(13));

        // activating a course that is already live is not a move, so it is not asked again
        DB::table('sub_std_map')->where('id', 13)->update(['status' => 1]);
        $again = $this->postJson('/api/lms/courses/bulk', ['action' => 'activate', 'ids' => [13]], $this->as());
        $this->assertSame(200, $again->getStatusCode());
        $this->assertSame([], $again->json('data.blocked'));
        $this->assertSame(1, $this->courseStatus(13));
    }
}
