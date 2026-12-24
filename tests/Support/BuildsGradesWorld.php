<?php

namespace Tests\Support;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Models\auth\tbluserModel;
use App\Services\People\DesignationGrades;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the Designations and grades tests run in (in-memory sqlite): the REAL migrations of the internal mobility tables and of the policy table, the few other tables the grade
 * drop-down's endpoint reads (people, profiles, departments, job roles, tokens), two organisations (GT = 6 and GT2 = 7), and the helpers that put an organisation's ladder in the policy
 * table exactly as the screen would, cleaned by the area itself, and that call a Mobility controller as a person with a real token.
 *
 * Call buildGradesWorld() in setUp() and tearDownGradesWorld() in tearDown(). Nothing here sends anything: it writes rows of the policy table and of the Mobility tables.
 */
trait BuildsGradesWorld
{
    /** The organisation under test, and another one whose ladder must never be read for it. */
    protected const GT = 6;

    protected const GT2 = 7;

    /** A day long before any test run, so a saved version is in force whatever today is. */
    protected const GR_LONG_AGO = '2020-01-01';

    protected int $gradesHr;

    protected int $gradesEmployee;

    protected int $gradesOtherHr;

    protected function buildGradesWorld(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        (require base_path('database/migrations/2026_08_01_100000_create_internal_mobility_tables.php'))->up();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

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
        // the Mobility filter builds a display name with CONCAT(), which sqlite does not have; MariaDB's behaviour is what the endpoint is written for
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map('strval', $parts)));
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
        Schema::create('s_user_jobrole', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->timestamp('deleted_at')->nullable();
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
        ]);
        DB::table('hrms_departments')->insert([['id' => 11, 'department' => 'Development', 'sub_institute_id' => self::GT], ['id' => 12, 'department' => 'Design', 'sub_institute_id' => self::GT2]]);

        $this->gradesHr = $this->gradesPerson('Hema', 20, self::GT);
        $this->gradesEmployee = $this->gradesPerson('Asha', 17, self::GT);
        $this->gradesOtherHr = $this->gradesPerson('Omar', 20, self::GT2);
    }

    protected function tearDownGradesWorld(): void
    {
        RoleKey::flushCache();
    }

    protected function gradesPerson(string $name, int $profile, int $org): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($name) . $org, 'first_name' => $name, 'last_name' => 'Test', 'employee_no' => 'E-' . $org . '-' . $name, 'department_id' => $org === self::GT ? 11 : 12,
            'sub_institute_id' => $org, 'user_profile_id' => $profile, 'status' => 1,
        ]);
    }

    /** A job of the organisation, typed with a grade the way HR types it today. @param array<string, mixed> $over */
    protected function gradesJob(string $grade, int $org = self::GT, array $over = []): int
    {
        static $n = 0;
        $n++;

        return (int) DB::table('s_mobility_jobs')->insertGetId($over + [
            'sub_institute_id' => $org, 'job_id' => 'INT-2026-' . str_pad((string) $n, 3, '0', STR_PAD_LEFT), 'title' => 'Job ' . $n, 'department' => 'Development', 'location' => 'Ahmedabad', 'grade' => $grade,
            'job_type' => 'Permanent', 'posted_on' => '2026-12-18', 'vacancies' => 1, 'relocation_required' => 'No', 'status' => 'Open',
            'created_at' => '2026-12-18 10:00:00', 'updated_at' => '2026-12-18 10:00:00',
        ]);
    }

    /**
     * Save the organisation's ladder as its own version, cleaned by the area itself so only values a person could really save are ever used. Replaces every earlier version (the test's
     * own reset: the application never deletes a version).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> the cleaned payload
     */
    protected function saveGrades(array $payload, int $tenant = self::GT): array
    {
        $clean = (new DesignationGradesArea())->normalise($tenant, $payload);
        $this->forgetGrades($tenant);
        (new PolicyStore())->append($tenant, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::GR_LONG_AGO, self::GR_LONG_AGO, null, 1);

        return $clean;
    }

    protected function forgetGrades(int $tenant = self::GT): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->where('area_key', DesignationGrades::AREA)->delete();
    }

    /**
     * One controller call as a person with a real token; returns [http status, decoded body].
     *
     * @param  array<string, mixed>  $input  the query string of a GET, the body of anything else
     */
    protected function gradesCall(string $controller, string $method, int $userId, array $input = [], string $verb = 'GET', mixed ...$arguments): array
    {
        $request = Request::create('/api/x', $verb, $input);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer ' . tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken);

        $response = app($controller)->{$method}($request, ...$arguments);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    /** The answer of the grade drop-down's endpoint (`GET /api/mobility/filters`) as a person: its `data`. @return array<string, mixed> */
    protected function gradesFilters(int $userId): array
    {
        [$status, $body] = $this->gradesCall(\App\Http\Controllers\Api\Mobility\MobilityOverviewController::class, 'filters', $userId);
        $this->assertSame(200, $status);

        return $body['data'];
    }
}
