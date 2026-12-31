<?php

namespace Tests\Feature\Performance;

use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The world the cold review's Performance and Mobility fixes (23 Dec 2026) are tested in: one organisation with an Employee (Asha), a second Employee (Ravi), an HR manager (Hema), a reporting
 * manager (Meera, the manager named on every review), a department head (Dhruv) and an auditor (Arun), plus a person of another organisation. Real Sanctum tokens, the real migration of the
 * Performance tables and of the internal mobility tables, in-memory sqlite. A controller is called as a person, the way EmployeeOwnRowsTest does.
 *
 * The values the review of Asha holds back from her are distinctive on purpose (3.77, 4.13, 4.37, 4.61 and three words), so a test can look for them anywhere in a response.
 */
abstract class OwnReviewWorldTestCase extends TestCase
{
    protected const ORG = 6;

    protected const OTHER_ORG = 7;

    /** What an unfinished review holds back from the person it is about. */
    protected const HELD_BACK = ['3.77', '4.13', '4.37', '4.61', 'Exceeds Hidden', 'High Hidden', 'MANAGER-COMMENT-HIDDEN'];

    protected int $asha;

    protected int $ravi;

    protected int $hema;

    protected int $meera;

    protected int $dhruv;

    protected int $arun;

    protected int $olga;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        (require base_path('database/migrations/2026_07_30_100000_create_performance_module_tables.php'))->up();
        (require base_path('database/migrations/2026_08_11_000600_add_competency_to_performance_goals.php'))->up();
        (require base_path('database/migrations/2026_08_01_100000_create_internal_mobility_tables.php'))->up();
        // the grade system's columns are gone (S1, 30 Dec 2026): a job has no NOT NULL grade, a promotion and an appraisal no grade, a person's row no `level`
        (require base_path('database/migrations/2027_02_10_090000_remove_the_grade_system_columns.php'))->up();
        // `jobrole_id` on a review (a later migration) is MySQL-only DDL (`ALTER TABLE ... AFTER`); explain() reads it, so it is added by hand
        Schema::table('s_performance_reviews', function ($t) {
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
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->string('allocated_standards')->nullable();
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
            ['id' => 21, 'name' => 'Reporting Manager', 'role_key' => 'reporting_manager'],
            ['id' => 22, 'name' => 'Department Head', 'role_key' => 'department_head'],
            ['id' => 23, 'name' => 'Auditor', 'role_key' => 'auditor'],
        ]);
        DB::table('hrms_departments')->insert([
            ['id' => 11, 'department' => 'Development', 'sub_institute_id' => self::ORG],
            ['id' => 12, 'department' => 'Legal', 'sub_institute_id' => self::ORG],
        ]);

        $this->asha = $this->person('Asha', 17);
        $this->ravi = $this->person('Ravi', 17);
        $this->hema = $this->person('Hema', 20);
        $this->meera = $this->person('Meera', 21);
        $this->dhruv = $this->person('Dhruv', 22);
        $this->arun = $this->person('Arun', 23);
        $this->olga = $this->person('Olga', 17, self::OTHER_ORG);
    }

    protected function tearDown(): void
    {
        RoleKey::flushCache();
        parent::tearDown();
    }

    protected function person(string $name, int $profile, int $tenant = self::ORG, int $department = 11): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($name), 'first_name' => $name, 'last_name' => 'Test', 'employee_no' => 'E-' . $name, 'department_id' => $department,
            'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'status' => 1,
        ]);
    }

    /**
     * One controller call as a person; returns [http status, decoded body]. `$arguments` are the route parameters by name (`id`, `reviewId`), the rest of the method's arguments are resolved by the
     * container, as they are on a route.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $files
     * @return array{0: int, 1: array<string, mixed>}
     */
    protected function asPerson(int $userId, string $controller, string $method, string $verb = 'GET', array $params = [], array $arguments = [], array $files = []): array
    {
        $request = Request::create('/api/x', $verb, $params, [], $files);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer ' . tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken);

        $response = app()->call([app($controller), $method], ['request' => $request] + $arguments);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    protected function cycle(string $name = 'FY26', int $tenant = self::ORG): int
    {
        return (int) DB::table('s_performance_cycles')->insertGetId([
            'sub_institute_id' => $tenant, 'name' => $name, 'code' => $name . '-' . uniqid(), 'status' => 'active', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    /**
     * A review of a person at a stage, every rating filled in with the values in HELD_BACK. The manager named on it is Meera unless `manager_id` says otherwise.
     *
     * @param  array<string, mixed>  $over
     */
    protected function review(int $userId, string $stage = 'calibration', array $over = []): int
    {
        return (int) DB::table('s_performance_reviews')->insertGetId($over + [
            'sub_institute_id' => self::ORG, 'cycle_id' => $this->cycle('FY26 ' . $userId . ' ' . $stage), 'user_id' => $userId, 'manager_id' => $this->meera, 'department_id' => 11,
            'stage' => $stage, 'status' => $stage === 'completed' ? 'completed' : 'in_progress',
            'self_rating' => 3.0, 'manager_rating' => 3.77, 'calibrated_rating' => 4.13, 'overall_rating' => 4.37, 'overall_rating_label' => 'Exceeds Hidden',
            'potential_rating' => 4.61, 'potential_rating_label' => 'High Hidden', 'manager_comments' => 'MANAGER-COMMENT-HIDDEN',
            'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    /** Fails when any value an unfinished review holds back appears anywhere in a response. */
    protected function assertNothingHeldBackIn(mixed $payload, string $where): void
    {
        $encoded = (string) json_encode($payload);

        foreach (self::HELD_BACK as $needle) {
            $this->assertStringNotContainsString($needle, $encoded, $where . ' carries ' . $needle . ', which the review holds back from its subject');
        }
    }
}
