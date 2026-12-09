<?php

/**
 * AUDIT PROBE (LMS-006): can an Employee who only holds the VIEW right on the Course Builder menu
 * create or edit a course through the API?
 *
 * Why this question: POST /api/lms/courses and PUT /api/lms/courses/{id} are guarded only by
 *   RequireAnyAccess:admin+hr,/module/lms/administration/course-builder@view
 * and LmsCourseController::store/update call guardLmsToken only. On both hosts 8 of the 10 Employee
 * profiles that hold LMS rights have can_view on menu 84 (Course Builder).
 *
 * Runs on PHPUnit's in-memory SQLite (phpunit.xml): no real database is touched.
 * Run:  vendor/bin/phpunit Docs/lms-audit/_evidence/probes/EmployeeCourseWriteProbeTest.php
 * A FAILING assertion below = the secure behaviour (403) was NOT observed = the finding is confirmed.
 */

namespace LmsAuditProbes;

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmployeeCourseWriteProbeTest extends TestCase
{
    private int $employeeWithView;
    private int $employeeNoRight;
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
        ]);
        DB::table('tblmenumaster_g2g')->insert(['id' => 84, 'menu_name' => 'Course Builder', 'access_link' => '/module/lms/administration/course-builder']);
        DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => 84, 'profile_id' => 1, 'can_view' => 1, 'sub_institute_id' => '1']);
        DB::table('hrms_departments')->insert(['id' => 1, 'department' => 'Engineering', 'sub_institute_id' => 1]);
        DB::table('sub_std_map')->insert(['id' => 50, 'display_name' => 'Existing course', 'standard_id' => 1, 'sub_institute_id' => 1]);

        $this->employeeWithView = DB::table('tbluser')->insertGetId(['user_name' => 'emp_view', 'sub_institute_id' => 1, 'user_profile_id' => 1]);
        $this->employeeNoRight = DB::table('tbluser')->insertGetId(['user_name' => 'emp_none', 'sub_institute_id' => 1, 'user_profile_id' => 2]);
        $this->admin = DB::table('tbluser')->insertGetId(['user_name' => 'admin', 'sub_institute_id' => 1, 'user_profile_id' => 3]);
    }

    private function as(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('probe')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function payload(): array
    {
        return ['display_name' => 'ZZ probe course', 'standard_id' => 1, 'status' => 1];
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

    public function test_employee_with_only_view_on_course_builder_cannot_create_a_course(): void
    {
        $r = $this->postJson('/api/lms/courses', $this->payload(), $this->as($this->employeeWithView));
        $this->report('employee, VIEW on Course Builder: POST /lms/courses', $r);
        $this->assertSame(403, $r->getStatusCode(), 'Secure behaviour is 403; any other status means the gate let an Employee reach course creation.');
    }

    public function test_employee_with_only_view_on_course_builder_cannot_edit_a_course(): void
    {
        $r = $this->putJson('/api/lms/courses/50', $this->payload(), $this->as($this->employeeWithView));
        $this->report('employee, VIEW on Course Builder: PUT /lms/courses/50', $r);
        $this->assertSame(403, $r->getStatusCode(), 'Secure behaviour is 403; any other status means the gate let an Employee reach course editing.');
    }
}
