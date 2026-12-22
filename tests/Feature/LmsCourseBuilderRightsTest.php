<?php

/**
 * LMS-034 regression: the Course Builder routes ask for the ADD / EDIT right, not for VIEW.
 *
 * POST /api/lms/courses and PUT /api/lms/courses/{id} used to pass for anyone whose profile merely held VIEW on the Course Builder menu
 * (8 Employee profiles, 194 active people on live). Authorisation lives only in the route middleware, so this test pins it.
 */

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LmsCourseBuilderRightsTest extends TestCase
{
    private int $employeeWithView;
    private int $employeeNoRight;
    private int $admin;
    private int $employeeWithAdd;
    private int $employeeWithEdit;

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
            $t->string('right_view')->nullable();
            $t->string('right_add')->nullable();
            $t->string('right_edit')->nullable();
            $t->string('right_delete')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('sub_std_map', function ($t) {
            // the real column list (db-live-schema.sql), loosely typed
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
        foreach (['lms_course_settings' => ['course_id', 'sub_institute_id'], 'lms_course_prerequisites' => ['course_id', 'prerequisite_course_id', 'sub_institute_id']] as $tbl => $cols) {
            Schema::create($tbl, function ($t) use ($cols) {
                $t->id();
                foreach ($cols as $c) { $t->unsignedBigInteger($c)->nullable(); }
                $t->timestamps();
                $t->softDeletes();
            });
        }

        // profile 1 = Employee WITH view on Course Builder (the 8 real profiles), 2 = Employee WITHOUT, 3 = Administrator
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 1],
            ['id' => 2, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 1],
            ['id' => 3, 'name' => 'Admin', 'role_key' => 'administrator', 'sub_institute_id' => 1],
            ['id' => 4, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 1],
            ['id' => 5, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 1],
        ]);
        DB::table('tblmenumaster_g2g')->insert(['id' => 84, 'menu_name' => 'Course Builder', 'access_link' => '/module/lms/administration/course-builder']);
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => 84, 'profile_id' => 1, 'can_view' => 1, 'sub_institute_id' => '1']);
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => 84, 'profile_id' => 4, 'can_view' => 1, 'can_add' => 1, 'sub_institute_id' => '1']);
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => 84, 'profile_id' => 5, 'can_view' => 1, 'can_edit' => 1, 'sub_institute_id' => '1']);
        DB::table('hrms_departments')->insert(['id' => 1, 'department' => 'Engineering', 'sub_institute_id' => 1]);
        DB::table('sub_std_map')->insert(['id' => 50, 'display_name' => 'Existing course', 'standard_id' => 1, 'sub_institute_id' => 1]);

        $this->employeeWithView = DB::table('tbluser')->insertGetId(['user_name' => 'emp_view', 'sub_institute_id' => 1, 'user_profile_id' => 1]);
        $this->employeeNoRight = DB::table('tbluser')->insertGetId(['user_name' => 'emp_none', 'sub_institute_id' => 1, 'user_profile_id' => 2]);
        $this->admin = DB::table('tbluser')->insertGetId(['user_name' => 'admin', 'sub_institute_id' => 1, 'user_profile_id' => 3]);
        $this->employeeWithAdd = DB::table('tbluser')->insertGetId(['user_name' => 'emp_add', 'sub_institute_id' => 1, 'user_profile_id' => 4]);
        $this->employeeWithEdit = DB::table('tbluser')->insertGetId(['user_name' => 'emp_edit', 'sub_institute_id' => 1, 'user_profile_id' => 5]);
    }

    private function as(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('probe')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function payload(): array
    {
        // created as a draft: a new course has no lesson, and the go-live gate (LmsCourseGoLiveGateTest) refuses status 1 without one
        return ['display_name' => 'ZZ probe course', 'standard_id' => 1, 'status' => 0];
    }

    private function report(string $label, $response): void
    {
        fwrite(STDERR, sprintf("\n[probe] %-48s -> HTTP %d  %s\n", $label, $response->getStatusCode(), substr(preg_replace('/\s+/', ' ', $response->getContent()), 0, 260)));
    }

    public function test_control_employee_without_any_right_is_refused_on_create(): void
    {
        $r = $this->postJson('/api/lms/courses', $this->payload(), $this->as($this->employeeNoRight));
        $this->report('employee, NO menu right: POST /lms/courses', $r);
        $this->assertSame(403, $r->getStatusCode());
    }

    public function test_control_admin_passes_the_gate_on_create(): void
    {
        $r = $this->postJson('/api/lms/courses', $this->payload(), $this->as($this->admin));
        $this->report('administrator: POST /lms/courses', $r);
        $this->assertNotSame(403, $r->getStatusCode());
        $this->assertNotSame(401, $r->getStatusCode());
    }

    public function test_view_on_course_builder_does_not_allow_creating_a_course(): void
    {
        $r = $this->postJson('/api/lms/courses', $this->payload(), $this->as($this->employeeWithView));
        $this->report('employee, VIEW on Course Builder: POST /lms/courses', $r);
        $this->assertSame(403, $r->getStatusCode(), 'Secure behaviour is 403; any other status means the gate let an Employee reach course creation.');
    }

    public function test_view_on_course_builder_does_not_allow_editing_a_course(): void
    {
        $r = $this->putJson('/api/lms/courses/50', $this->payload(), $this->as($this->employeeWithView));
        $this->report('employee, VIEW on Course Builder: PUT /lms/courses/50', $r);
        $this->assertSame(403, $r->getStatusCode(), 'Secure behaviour is 403; any other status means the gate let an Employee reach course editing.');
    }

    public function test_the_add_right_allows_creating_but_not_editing(): void
    {
        $this->assertSame(201, $this->postJson('/api/lms/courses', $this->payload(), $this->as($this->employeeWithAdd))->getStatusCode());
        $this->assertSame(403, $this->putJson('/api/lms/courses/50', $this->payload(), $this->as($this->employeeWithAdd))->getStatusCode());
    }

    public function test_the_edit_right_allows_editing_but_not_creating(): void
    {
        $this->assertSame(200, $this->putJson('/api/lms/courses/50', $this->payload(), $this->as($this->employeeWithEdit))->getStatusCode());
        $this->assertSame(403, $this->postJson('/api/lms/courses', $this->payload(), $this->as($this->employeeWithEdit))->getStatusCode());
    }

    public function test_the_administrator_can_still_edit(): void
    {
        $this->assertSame(200, $this->putJson('/api/lms/courses/50', $this->payload(), $this->as($this->admin))->getStatusCode());
    }
}
