<?php

namespace ColdReview;

use App\Http\Controllers\Api\Performance\PerformanceAppraisalController;
use App\Http\Controllers\Api\Performance\PerformanceBonusController;
use App\Http\Controllers\Api\Performance\PerformanceCompensationController;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Does an Employee's own appraisal / pay / bonus list carry rows that are still being decided (draft / pending / rejected)? */
class ColdPerfDraftRowsTest extends TestCase
{
    private int $asha;

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2026_07_30_100000_create_performance_module_tables.php'))->up();
        (require base_path('database/migrations/2026_08_11_000600_add_competency_to_performance_goals.php'))->up();
        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable();
            $t->string('email')->nullable(); $t->string('employee_no')->nullable();
            $t->unsignedBigInteger('department_id')->nullable(); $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable(); $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1); $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('role_key')->nullable(); });
        Schema::create('hrms_departments', function ($t) { $t->id(); $t->string('department'); $t->unsignedBigInteger('sub_institute_id')->nullable(); $t->timestamp('deleted_at')->nullable(); });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id(); $t->string('tokenable_type'); $t->unsignedBigInteger('tokenable_id'); $t->string('name'); $t->string('token', 64)->unique();
            $t->text('abilities')->nullable(); $t->timestamp('last_used_at')->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamps();
        });
        RoleKey::flushCache();
        DB::table('tbluserprofilemaster')->insert([['id' => 17, 'name' => 'Employee', 'role_key' => 'employee']]);
        $this->asha = (int) DB::table('tbluser')->insertGetId(['user_name' => 'asha', 'first_name' => 'Asha', 'last_name' => 'T', 'sub_institute_id' => 6, 'user_profile_id' => 17, 'status' => 1]);
        $common = ['sub_institute_id' => 6, 'user_id' => $this->asha, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00'];
        DB::table('s_performance_appraisals')->insert($common + ['status' => 'draft', 'recommendation' => 'exit', 'remarks' => 'HR: performance concerns, consider exit']);
        DB::table('s_performance_compensation_revisions')->insert($common + ['status' => 'pending_approval', 'current_ctc' => 100000, 'proposed_ctc' => 90000, 'increment_amount' => -10000, 'increment_pct' => -10]);
        DB::table('s_performance_bonus_awards')->insert($common + ['status' => 'draft', 'amount' => 0]);
    }

    protected function tearDown(): void { RoleKey::flushCache(); parent::tearDown(); }

    private function read(string $controller): array
    {
        $request = Request::create('/api/x', 'GET', ['per_page' => 50]);
        $request->headers->set('Authorization', 'Bearer ' . tbluserModel::findOrFail($this->asha)->createToken('t')->plainTextToken);
        $response = app($controller)->index($request);
        return json_decode($response->getContent(), true);
    }

    public function test_employee_reads_draft_appraisal_with_exit_recommendation(): void
    {
        $body = $this->read(PerformanceAppraisalController::class);
        fwrite(STDERR, "\nAPPRAISALS as Asha: " . json_encode(array_map(fn ($r) => ['status' => $r['status'], 'recommendation' => $r['recommendation'], 'remarks' => $r['remarks']], $body['data'])) . "\n");
        $this->assertSame([], array_values(array_filter($body['data'], fn ($r) => $r['status'] !== 'approved')), 'LEAK: unapproved appraisal rows are sent to the subject');
    }

    public function test_employee_reads_pending_pay_cut_proposal(): void
    {
        $body = $this->read(PerformanceCompensationController::class);
        fwrite(STDERR, "\nCOMP as Asha: " . json_encode(array_map(fn ($r) => ['status' => $r['status'], 'proposed_ctc' => $r['proposed_ctc'] ?? null], $body['data'])) . "\n");
        $this->assertSame([], array_values(array_filter($body['data'], fn ($r) => !in_array($r['status'], ['approved'], true))), 'LEAK: a pay revision still being decided is sent to the subject');
    }

    public function test_employee_reads_draft_bonus(): void
    {
        $body = $this->read(PerformanceBonusController::class);
        $this->assertSame([], array_values(array_filter($body['data'], fn ($r) => !in_array($r['status'], ['approved', 'paid'], true))), 'LEAK: a bonus still being decided is sent to the subject');
    }
}
