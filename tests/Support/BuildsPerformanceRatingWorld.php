<?php

namespace Tests\Support;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Models\auth\tbluserModel;
use App\Services\Performance\RatingScale;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the Performance rating scale (Master Setup, Track 9B, 22 Dec 2026) is tested in: one organisation with an HR manager, a reporting manager and an employee, real Sanctum
 * tokens, the real Performance tables (the migration file) and the real Master Setup policy table, on in-memory sqlite. A request goes through the real route (`/api/performance/...`),
 * the real middleware and the real controller.
 *
 * Hand-built (the columns the Performance endpoints read): `tbluser`, `tbluserprofilemaster`, `hrms_departments`, `org_designation`, `personal_access_tokens` (the real Sanctum table).
 * The class using it sets nothing up itself: `buildPerformanceRatingWorld()` in setUp, `tearDownPerformanceRatingWorld()` in tearDown.
 */
trait BuildsPerformanceRatingWorld
{
    /** The organisation under test, and a second one whose cycles must never be reachable. */
    protected const PERF_ORG = 6;

    protected const PERF_OTHER_ORG = 7;

    /** A day long before any test run, so a saved version is in force whatever today is. */
    protected const PERF_LONG_AGO = '2020-01-01';

    protected int $perfHr;

    protected int $perfManager;

    protected int $perfEmployee;

    protected function buildPerformanceRatingWorld(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        (require base_path('database/migrations/2026_07_30_100000_create_performance_module_tables.php'))->up();
        (require base_path('database/migrations/2026_08_11_000600_add_competency_to_performance_goals.php'))->up();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        // `jobrole_id` on the appraisals (a later migration) is MySQL-only DDL (`ALTER TABLE ... AFTER`), so it is added by hand
        Schema::table('s_performance_appraisals', function ($t) {
            $t->unsignedBigInteger('jobrole_id')->nullable();
        });

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('employee_no')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->date('joined_date')->nullable();
            $t->string('image')->nullable();
            $t->string('mobile')->nullable();
            $t->string('city')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('org_designation', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('designation')->nullable();
        });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });

        RoleKey::flushCache();
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 17, 'name' => 'Employee', 'role_key' => 'employee'],
            ['id' => 20, 'name' => 'HR Manager', 'role_key' => 'hr_manager'],
            ['id' => 21, 'name' => 'Reporting Manager', 'role_key' => 'reporting_manager'],
        ]);
        DB::table('hrms_departments')->insert(['id' => 11, 'department' => 'Development', 'sub_institute_id' => self::PERF_ORG]);

        $this->perfHr = $this->perfPerson('Hema', 20, self::PERF_ORG);
        $this->perfManager = $this->perfPerson('Meera', 21, self::PERF_ORG);
        $this->perfEmployee = $this->perfPerson('Asha', 17, self::PERF_ORG);
    }

    protected function tearDownPerformanceRatingWorld(): void
    {
        RoleKey::flushCache();
    }

    protected function perfPerson(string $name, int $profile, int $org): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($name) . $org, 'first_name' => $name, 'last_name' => 'Test', 'department_id' => 11, 'sub_institute_id' => $org, 'user_profile_id' => $profile, 'status' => 1,
        ]);
    }

    /** A call to the Performance API as a person, through the real route. @param array<string, mixed> $body */
    protected function perf(string $method, string $path, int $userId, array $body = []): \Illuminate\Testing\TestResponse
    {
        $token = tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken;

        return $this->withHeaders(['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'])->json($method, '/api/performance' . $path, $body);
    }

    /** A cycle straight into the table, on a scale of `$points`. */
    protected function perfCycle(int $points, string $name = 'FY26', int $org = self::PERF_ORG): int
    {
        return (int) DB::table('s_performance_cycles')->insertGetId([
            'sub_institute_id' => $org, 'name' => $name . ' ' . $points, 'code' => $name . '-' . $points . '-' . uniqid(), 'status' => 'active', 'rating_scale_max' => $points,
            'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    /** A review of the employee in a cycle, at a stage. @param array<string, mixed> $over */
    protected function perfReview(int $cycleId, string $stage = 'manager_review', array $over = []): int
    {
        return (int) DB::table('s_performance_reviews')->insertGetId($over + [
            'sub_institute_id' => self::PERF_ORG, 'cycle_id' => $cycleId, 'user_id' => $this->perfEmployee, 'manager_id' => $this->perfManager, 'department_id' => 11, 'stage' => $stage,
            'status' => 'in_progress', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    /** Save the organisation's default points as a Master Setup version in force from long ago (replacing any earlier one, as the application never deletes: a test's own reset). */
    protected function perfSaveDefaultPoints(int $points, int $org = self::PERF_ORG): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $org)->delete();
        (new PolicyStore())->append($org, RatingScale::AREA, Scope::ORGANISATION, '', Version::SET, ['default_points' => $points], self::PERF_LONG_AGO, self::PERF_LONG_AGO, null, 1);
    }
}
