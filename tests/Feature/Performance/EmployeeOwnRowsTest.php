<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Performance\PerformanceAppraisalController;
use App\Http\Controllers\Api\Performance\PerformanceBonusController;
use App\Http\Controllers\Api\Performance\PerformanceCompensationController;
use App\Http\Controllers\Api\Performance\PerformanceGoalController;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An Employee reads their OWN goals, appraisals, pay revisions and bonuses, never a colleague's (21 Dec 2026).
 *
 * The routes of those four lists say "the read stays open and is scoped to the caller in the controller", but only the reviews list did it: an Employee token that did not send
 * `user_id_filter` was answered with the whole organisation's rows (everyone's CTC, bonuses, appraisal recommendations and HR remarks) and with summary totals computed over all of
 * them. Found while building the Employee's own Talent screens, whose agents read the controllers instead of trusting the route comment.
 *
 * Real migration files for the performance tables, real Sanctum tokens, in-memory sqlite. Whoever resolves to an HR_ELEVATED role keeps the whole organisation (and only that organisation).
 */
class EmployeeOwnRowsTest extends TestCase
{
    private const ORG = 6;

    private const OTHER_ORG = 7;

    private int $asha;

    private int $ravi;

    private int $hr;

    private int $otherOrgPerson;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        (require base_path('database/migrations/2026_07_30_100000_create_performance_module_tables.php'))->up();
        (require base_path('database/migrations/2026_08_11_000600_add_competency_to_performance_goals.php'))->up();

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

        $this->asha = $this->person('Asha', 17, self::ORG);
        $this->ravi = $this->person('Ravi', 17, self::ORG);
        $this->hr = $this->person('Hema', 20, self::ORG);
        $this->otherOrgPerson = $this->person('Omar', 17, self::OTHER_ORG);

        foreach ([$this->asha, $this->ravi, $this->otherOrgPerson] as $owner) {
            $tenant = $owner === $this->otherOrgPerson ? self::OTHER_ORG : self::ORG;
            $common = ['sub_institute_id' => $tenant, 'user_id' => $owner, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00'];
            DB::table('s_performance_goals')->insert($common + ['title' => 'Goal of ' . $owner]);
            DB::table('s_performance_appraisals')->insert($common + ['status' => 'approved']);
            DB::table('s_performance_compensation_revisions')->insert($common + ['status' => 'approved', 'current_ctc' => 100000, 'proposed_ctc' => 110000, 'increment_amount' => 10000, 'increment_pct' => 10]);
            DB::table('s_performance_bonus_awards')->insert($common + ['status' => 'approved', 'amount' => 5000]);
        }
    }

    protected function tearDown(): void
    {
        RoleKey::flushCache();
        parent::tearDown();
    }

    private function person(string $name, int $profile, int $tenant): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($name), 'first_name' => $name, 'last_name' => 'Test', 'sub_institute_id' => $tenant, 'user_profile_id' => $profile, 'status' => 1,
        ]);
    }

    /**
     * The four lists, each with the column that names the owner of a row.
     *
     * @return array<string, array{0: class-string, 1: string}>
     */
    public static function lists(): array
    {
        return [
            'goals'        => [PerformanceGoalController::class, 'goals'],
            'appraisals'   => [PerformanceAppraisalController::class, 'appraisals'],
            'compensation' => [PerformanceCompensationController::class, 'compensation'],
            'bonus'        => [PerformanceBonusController::class, 'bonus'],
        ];
    }

    /** Calls a list's index() as a person and returns [status, body]. @param array<string, mixed> $query */
    private function read(string $controller, int $userId, array $query = []): array
    {
        $request = Request::create('/api/performance/list', 'GET', $query + ['per_page' => 100]);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer ' . tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken);

        $response = app($controller)->index($request);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    #[DataProvider('lists')]
    public function test_an_employee_reads_only_their_own_rows(string $controller): void
    {
        [$status, $body] = $this->read($controller, $this->asha);

        $this->assertSame(200, $status);
        $this->assertSame([$this->asha], array_values(array_unique(array_column($body['data'], 'user_id'))), 'only the caller\'s own rows');
        $this->assertCount(1, $body['data']);
        $this->assertSame(1, $body['pagination']['total']);
        $this->assertSame(1, $body['summary']['total'], 'the totals above the list are counted from the same own-rows query');
    }

    #[DataProvider('lists')]
    public function test_an_employee_cannot_widen_the_list_to_a_colleague_by_naming_them(string $controller): void
    {
        [, $body] = $this->read($controller, $this->asha, ['user_id_filter' => $this->ravi]);

        $this->assertSame([], $body['data'], 'asking for Ravi\'s rows as Asha returns nothing');
        $this->assertSame(0, $body['pagination']['total']);
    }

    #[DataProvider('lists')]
    public function test_hr_still_reads_the_whole_organisation_and_only_that_organisation(string $controller): void
    {
        [, $body] = $this->read($controller, $this->hr);

        $owners = array_column($body['data'], 'user_id');
        sort($owners);

        $this->assertSame([$this->asha, $this->ravi], $owners, 'HR sees both employees of the organisation and nobody of the other one');
        $this->assertSame(2, $body['summary']['total']);
    }
}
