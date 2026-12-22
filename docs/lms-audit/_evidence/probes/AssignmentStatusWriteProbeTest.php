<?php

/**
 * AUDIT PROBE (per-screen audit B, finding LMS-137): may an Employee rewrite the compliance status of assignments?
 *
 * assignmentController::updateStatus() and bulkUpdateStatus() call validateToken() only; the routes carry no middleware.
 * Runs on PHPUnit's in-memory SQLite (no real database). A FAILING assertion = the finding is confirmed.
 * Run:  vendor/bin/phpunit Docs/lms-audit/_evidence/probes/AssignmentStatusWriteProbeTest.php
 */

namespace LmsAuditProbes;

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AssignmentStatusWriteProbeTest extends TestCase
{
    private int $alice;
    private int $bob;
    private int $bobAssignment;
    private int $carolAssignment;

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
        Schema::create('lms_assignments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->string('assignment_type')->nullable();
            $t->date('due_date')->nullable();
            $t->string('due_date_basis')->nullable();
            $t->string('status')->nullable();
            $t->string('approval_status')->default('approved');
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('review_note')->nullable();
            $t->integer('progress')->default(0);
            $t->string('assigned_by')->nullable();
            $t->timestamp('assigned_on')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('development_plan_id')->nullable();
            $t->unsignedBigInteger('origin_event_id')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('assigned_by_id')->nullable();
            $t->string('source')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 1, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 1],
            ['id' => 2, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => 2],
        ]);
        $this->alice = DB::table('tbluser')->insertGetId(['user_name' => 'alice', 'sub_institute_id' => 1, 'user_profile_id' => 1]);
        $this->bob = DB::table('tbluser')->insertGetId(['user_name' => 'bob', 'sub_institute_id' => 1, 'user_profile_id' => 1]);
        $carol = DB::table('tbluser')->insertGetId(['user_name' => 'carol', 'sub_institute_id' => 2, 'user_profile_id' => 2]);
        $this->bobAssignment = DB::table('lms_assignments')->insertGetId(['user_id' => $this->bob, 'course_id' => 50, 'assignment_type' => 'Mandatory', 'status' => 'Not Started', 'progress' => 0, 'sub_institute_id' => 1]);
        $this->carolAssignment = DB::table('lms_assignments')->insertGetId(['user_id' => $carol, 'course_id' => 60, 'assignment_type' => 'Mandatory', 'status' => 'Not Started', 'progress' => 0, 'sub_institute_id' => 2]);
    }

    private function as(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('probe')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function report(string $label, $response): void
    {
        fwrite(STDERR, sprintf("\n[probe] %-62s -> HTTP %d  %s\n", $label, $response->getStatusCode(), substr(preg_replace('/\s+/', ' ', $response->getContent()), 0, 150)));
    }

    private function statusOf(int $id): ?string
    {
        return DB::table('lms_assignments')->where('id', $id)->value('status');
    }

    public function test_an_employee_cannot_mark_a_colleagues_mandatory_assignment_completed(): void
    {
        $r = $this->postJson("/api/lmsAssignment/updateStatus/{$this->bobAssignment}", ['status' => 'Completed'], $this->as($this->alice));
        $this->report("alice sets BOB's mandatory assignment to Completed", $r);
        $this->assertSame('Not Started', $this->statusOf($this->bobAssignment), 'Secure behaviour: only admin / HR (audited) can set a compliance status.');
    }

    public function test_an_employee_cannot_bulk_complete_assignments(): void
    {
        $r = $this->postJson('/api/lmsAssignment/bulkUpdateStatus', ['ids' => [$this->bobAssignment], 'status' => 'Completed'], $this->as($this->alice));
        $this->report("alice bulk-sets BOB's assignment to Completed", $r);
        $this->assertSame('Not Started', $this->statusOf($this->bobAssignment));
    }

    public function test_control_another_tenants_assignment_is_out_of_reach(): void
    {
        $r = $this->postJson("/api/lmsAssignment/updateStatus/{$this->carolAssignment}", ['status' => 'Completed'], $this->as($this->alice));
        $this->report("alice (tenant 1) sets CAROL's (tenant 2) assignment to Completed", $r);
        $this->assertSame('Not Started', $this->statusOf($this->carolAssignment));
    }
}
