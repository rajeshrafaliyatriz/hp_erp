<?php

/**
 * AUDIT PROBE (LMS-038): who may change an enrolment?
 *
 * LmsCourseEnrollController::update() and destroy() read user_id from the REQUEST BODY and look the row up by
 * (id, user_id, tenant). The token supplies only the tenant. Nothing compares the caller with user_id, and the route
 * carries no role gate (middleware: api only). Questions:
 *   1. may an Employee set their OWN enrolment to 'completed' with no lesson done?          (completion bypass)
 *   2. may an Employee set a COLLEAGUE's enrolment to 'completed'?                           (tamper)
 *   3. may an Employee delete a COLLEAGUE's enrolment?                                       (tamper)
 *   4. control: another TENANT's enrolment is not reachable (F-71 fix).
 *
 * Runs on PHPUnit's in-memory SQLite: no real database is touched.
 * Run:  vendor/bin/phpunit Docs/lms-audit/_evidence/probes/EnrolmentOwnershipProbeTest.php
 * A FAILING assertion = the secure behaviour was NOT observed = the finding is confirmed.
 */

namespace LmsAuditProbes;

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EnrolmentOwnershipProbeTest extends TestCase
{
    private int $alice;   // employee, tenant 1
    private int $bob;     // employee, tenant 1 (colleague)
    private int $carol;   // employee, tenant 2
    private int $enrolAlice;
    private int $enrolBob;
    private int $enrolCarol;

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
        Schema::create('sub_std_map', function ($t) {
            $t->id();
            $t->string('display_name')->nullable();
            $t->unsignedBigInteger('standard_id')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_course_enroll', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->string('status')->default('enrolled');
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->dateTime('awaiting_assessment_since')->nullable();
            $t->dateTime('assessment_ready_notified_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('lms_content_progress', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('content_id');
            $t->string('status')->nullable();
            $t->softDeletes();
        });

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 1],
            ['id' => 2, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 2],
        ]);
        $this->alice = DB::table('tbluser')->insertGetId(['user_name' => 'alice', 'sub_institute_id' => 1, 'user_profile_id' => 1]);
        $this->bob = DB::table('tbluser')->insertGetId(['user_name' => 'bob', 'sub_institute_id' => 1, 'user_profile_id' => 1]);
        $this->carol = DB::table('tbluser')->insertGetId(['user_name' => 'carol', 'sub_institute_id' => 2, 'user_profile_id' => 2]);
        DB::table('sub_std_map')->insert(['id' => 50, 'display_name' => 'Mandatory safety course', 'standard_id' => 1, 'sub_institute_id' => 1]);
        DB::table('sub_std_map')->insert(['id' => 60, 'display_name' => 'Other tenant course', 'standard_id' => 1, 'sub_institute_id' => 2]);
        $this->enrolAlice = DB::table('lms_course_enroll')->insertGetId(['sub_institute_id' => 1, 'user_id' => $this->alice, 'course_id' => 50, 'status' => 'enrolled', 'start_date' => '2026-12-01']);
        $this->enrolBob = DB::table('lms_course_enroll')->insertGetId(['sub_institute_id' => 1, 'user_id' => $this->bob, 'course_id' => 50, 'status' => 'enrolled', 'start_date' => '2026-12-01']);
        $this->enrolCarol = DB::table('lms_course_enroll')->insertGetId(['sub_institute_id' => 2, 'user_id' => $this->carol, 'course_id' => 60, 'status' => 'enrolled', 'start_date' => '2026-12-01']);
    }

    private function as(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('probe')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function report(string $label, $response): void
    {
        fwrite(STDERR, sprintf("\n[probe] %-58s -> HTTP %d  %s\n", $label, $response->getStatusCode(), substr(preg_replace('/\s+/', ' ', $response->getContent()), 0, 160)));
    }

    private function enrolStatus(int $enrolId): ?string
    {
        return DB::table('lms_course_enroll')->where('id', $enrolId)->whereNull('deleted_at')->value('status');
    }

    public function test_an_employee_cannot_complete_their_own_enrolment_without_doing_the_lessons(): void
    {
        $r = $this->putJson("/api/enroll/{$this->enrolAlice}", ['user_id' => $this->alice, 'course_id' => 50, 'status' => 'completed', 'sub_institute_id' => 1], $this->as($this->alice));
        $this->report('alice completes her OWN enrolment, 0 lessons done', $r);
        $this->assertSame(0, DB::table('lms_content_progress')->where('user_id', $this->alice)->count(), 'precondition: no lesson progress');
        $this->assertSame('enrolled', $this->enrolStatus($this->enrolAlice), 'Secure behaviour: completion must come from the lessons / quiz, not from a bare PUT.');
    }

    public function test_an_employee_cannot_complete_a_colleagues_enrolment(): void
    {
        $r = $this->putJson("/api/enroll/{$this->enrolBob}", ['user_id' => $this->bob, 'course_id' => 50, 'status' => 'completed', 'sub_institute_id' => 1], $this->as($this->alice));
        $this->report("alice sets BOB's enrolment to completed", $r);
        $this->assertContains($r->getStatusCode(), [401, 403, 404], "Secure behaviour: refused. Observed status is printed above.");
        $this->assertSame('enrolled', $this->enrolStatus($this->enrolBob));
    }

    public function test_an_employee_cannot_delete_a_colleagues_enrolment(): void
    {
        // NOTE: destroy() takes the COURSE id in the URL (not the enrolment id) and the learner from the body.
        $r = $this->deleteJson("/api/enroll/50", ['user_id' => $this->bob, 'sub_institute_id' => 1], $this->as($this->alice));
        $this->report("alice DELETEs BOB's enrolment", $r);
        $this->assertNotNull($this->enrolStatus($this->enrolBob), 'Secure behaviour: the colleague keeps the enrolment.');
    }

    public function test_control_another_tenants_enrolment_is_out_of_reach(): void
    {
        $r = $this->putJson("/api/enroll/{$this->enrolCarol}", ['user_id' => $this->carol, 'course_id' => 60, 'status' => 'completed', 'sub_institute_id' => 2], $this->as($this->alice));
        $this->report("alice (tenant 1) sets CAROL's (tenant 2) enrolment to completed", $r);
        $this->assertSame('enrolled', $this->enrolStatus($this->enrolCarol));
    }

    public function test_an_employee_cannot_create_a_completed_enrolment_for_a_colleague(): void
    {
        // per-screen audit A, finding #3: POST /enroll applies the course rules only when status = 'enrolled'
        DB::table('sub_std_map')->insert(['id' => 51, 'display_name' => 'Restricted course', 'standard_id' => 1, 'sub_institute_id' => 1]);
        $r = $this->postJson('/api/enroll', ['user_id' => $this->bob, 'course_id' => 51, 'status' => 'completed', 'sub_institute_id' => 1], $this->as($this->alice));
        $this->report("alice CREATES a 'completed' enrolment for BOB on course 51", $r);
        $this->assertSame(0, DB::table('lms_course_enroll')->where('user_id', $this->bob)->where('course_id', 51)->count(), 'Secure behaviour: no enrolment is created by someone else, and never as completed.');
    }
}
