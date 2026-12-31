<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Mobility\MobilityJobController;
use App\Http\Controllers\Api\Mobility\MobilityOverviewController;
use App\Http\Controllers\Api\Performance\PerformanceOverviewController;
use App\Http\Controllers\Api\Performance\PerformanceReviewController;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * An ordinary Employee gets their OWN records and open jobs, never a directory of colleagues and never a rating that is still being decided about them (22 Dec 2026).
 *
 * Found one day after the Employee's own Talent screens shipped: `/performance/filters` and `/mobility/filters` answered every Employee with the id, name and (performance) employee
 * number of everybody in the organisation, `/mobility/jobs` told them who holds a job now and how many others applied, and an Employee's own unfinished review row carried the
 * manager's, the calibrated, the potential and the overall rating. The screens never drew any of it; the API still sent it. HR, managers, executives and auditors keep all of it.
 */
class EmployeeNoDirectoryTest extends TestCase
{
    private const ORG = 6;

    private int $asha;

    private int $ravi;

    private int $hr;

    private int $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        (require base_path('database/migrations/2026_07_30_100000_create_performance_module_tables.php'))->up();
        (require base_path('database/migrations/2026_08_11_000600_add_competency_to_performance_goals.php'))->up();
        (require base_path('database/migrations/2026_08_01_100000_create_internal_mobility_tables.php'))->up();
        // the grade system's columns are gone (S1, 30 Dec 2026): a job has no NOT NULL grade, a promotion and an appraisal no grade, a person's row no `level`
        (require base_path('database/migrations/2027_02_10_090000_remove_the_grade_system_columns.php'))->up();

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
            ['id' => 21, 'name' => 'Reporting Manager', 'role_key' => 'reporting_manager'],
        ]);
        DB::table('hrms_departments')->insert(['id' => 11, 'department' => 'Development', 'sub_institute_id' => self::ORG]);

        $this->asha = $this->person('Asha', 17, 'E-001');
        $this->ravi = $this->person('Ravi', 17, 'E-002');
        $this->hr = $this->person('Hema', 20, 'E-003');
        $this->manager = $this->person('Meera', 21, 'E-004');
    }

    protected function tearDown(): void
    {
        RoleKey::flushCache();
        parent::tearDown();
    }

    private function person(string $name, int $profile, string $employeeNo): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($name), 'first_name' => $name, 'last_name' => 'Test', 'employee_no' => $employeeNo, 'department_id' => 11,
            'sub_institute_id' => self::ORG, 'user_profile_id' => $profile, 'status' => 1,
        ]);
    }

    /** One controller call as a person; returns [http status, decoded body]. @param array<string, mixed> $query */
    private function asPerson(string $controller, string $method, int $userId, array $query = [], mixed ...$arguments): array
    {
        $request = Request::create('/api/x', 'GET', $query);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer ' . tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken);

        $response = app($controller)->{$method}($request, ...$arguments);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    /** A review of a person, in a stage, with every rating filled in. */
    private function review(int $userId, string $stage, ?int $managerId = null): int
    {
        $cycle = DB::table('s_performance_cycles')->insertGetId(['sub_institute_id' => self::ORG, 'name' => 'FY26', 'code' => 'FY26-' . $userId . $stage, 'status' => 'active', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);

        return (int) DB::table('s_performance_reviews')->insertGetId([
            'sub_institute_id' => self::ORG, 'cycle_id' => $cycle, 'user_id' => $userId, 'manager_id' => $managerId ?? $this->manager, 'stage' => $stage, 'status' => 'in_progress',
            'self_rating' => 3.0, 'manager_rating' => 4.0, 'calibrated_rating' => 4.2, 'overall_rating' => 4.1, 'overall_rating_label' => 'Exceeds', 'potential_rating' => 4.5,
            'potential_rating_label' => 'High', 'manager_comments' => 'Strong year, being considered for promotion', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    /* ------------------------------------------------------------------ Performance filters */

    public function test_an_employee_gets_the_performance_options_but_not_the_people(): void
    {
        [$status, $body] = $this->asPerson(PerformanceOverviewController::class, 'filters', $this->asha);

        $this->assertSame(200, $status);
        $this->assertSame([], $body['data']['employees'], 'no directory of colleagues');
        $this->assertSame([], $body['data']['managers']);
        $this->assertNotEmpty($body['data']['stages'], 'the option lists the screen does need are still there');
    }

    public function test_hr_still_gets_the_people_to_pick_from_and_a_manager_the_people_of_their_team(): void
    {
        // since 23 Dec 2026 a reporting manager is offered the people of their own team (here Asha and Ravi report to her), not every person of the organisation; HR is offered everybody
        DB::table('tbluser')->whereIn('id', [$this->asha, $this->ravi])->update(['reporting_manager_id' => $this->manager]);

        [, $body] = $this->asPerson(PerformanceOverviewController::class, 'filters', $this->hr);
        $this->assertGreaterThanOrEqual(4, count($body['data']['employees']), 'HR keeps the employee picker');

        [, $body] = $this->asPerson(PerformanceOverviewController::class, 'filters', $this->manager);
        $picked = array_map('intval', array_column($body['data']['employees'], 'value'));
        sort($picked);
        $this->assertSame([$this->asha, $this->ravi, $this->manager], $picked, 'the manager is offered herself and her two reports, and not HR');
    }

    /* ------------------------------------------------------------------ own unfinished review */

    public function test_an_employee_does_not_receive_the_ratings_still_being_decided_about_them(): void
    {
        $this->review($this->asha, 'calibration');

        [, $list] = $this->asPerson(PerformanceReviewController::class, 'index', $this->asha);
        $row = $list['data'][0];

        foreach (['manager_rating', 'calibrated_rating', 'overall_rating', 'overall_rating_label', 'potential_rating', 'potential_rating_label', 'manager_comments'] as $key) {
            $this->assertNull($row[$key], $key . ' is held back until the review is completed');
        }
        $this->assertEquals(3.0, $row['self_rating'], 'their own self rating is theirs');
    }

    public function test_the_employee_sees_everything_once_the_review_is_completed(): void
    {
        $this->review($this->asha, 'completed');

        [, $list] = $this->asPerson(PerformanceReviewController::class, 'index', $this->asha);

        $this->assertEquals(4.0, $list['data'][0]['manager_rating']);
        $this->assertSame('Strong year, being considered for promotion', $list['data'][0]['manager_comments']);
    }

    public function test_the_manager_and_hr_keep_every_rating_of_an_unfinished_review(): void
    {
        $id = $this->review($this->asha, 'calibration');

        // HR reads the list; the manager opens the row (the list of a non-elevated caller is narrowed to their own rows, the row itself is theirs to open)
        [, $list] = $this->asPerson(PerformanceReviewController::class, 'index', $this->hr);
        $hrRow = collect($list['data'])->firstWhere('id', $id);
        [, $one] = $this->asPerson(PerformanceReviewController::class, 'show', $this->manager, [], $id);
        $managerRow = $one['data']['review'] ?? $one['data'];

        foreach ([$hrRow, $managerRow] as $row) {
            $this->assertNotNull($row);
            $this->assertEquals(4.2, $row['calibrated_rating']);
            $this->assertEquals(4.0, $row['manager_rating']);
        }
    }

    public function test_a_person_who_is_the_manager_of_the_row_keeps_what_they_wrote_even_on_an_employee_profile(): void
    {
        // an Employee-profile user named as the manager of somebody's review is not narrowed to their own rows by this rule, and is not masked on the row they manage
        $id = $this->review($this->asha, 'manager_review', $this->ravi);

        [$status, $body] = $this->asPerson(PerformanceReviewController::class, 'show', $this->ravi, [], $id);

        $this->assertSame(200, $status);
        $this->assertEquals(4.0, $body['data']['manager_rating'] ?? $body['data']['review']['manager_rating'] ?? null);
    }

    /* ------------------------------------------------------------------ Mobility */

    public function test_an_employee_does_not_get_the_employee_picker_of_the_mobility_filters(): void
    {
        [, $body] = $this->asPerson(MobilityOverviewController::class, 'filters', $this->asha);
        $this->assertSame([], json_decode(json_encode($body['data']['employees']), true));

        [, $hr] = $this->asPerson(MobilityOverviewController::class, 'filters', $this->hr);
        $this->assertGreaterThanOrEqual(4, count($hr['data']['employees']));
    }

    public function test_an_employee_is_not_told_who_holds_a_job_or_how_many_others_applied(): void
    {
        $job = DB::table('s_mobility_jobs')->insertGetId([
            'sub_institute_id' => self::ORG, 'job_id' => 'INT-1', 'title' => 'Senior Developer', 'department' => 'Development', 'location' => 'Ahmedabad',
            'job_type' => 'Permanent', 'posted_on' => '2026-12-18', 'vacancies' => 1, 'relocation_required' => 'No', 'status' => 'Open', 'current_incumbent' => 'Somebody Else',
            'created_at' => '2026-12-18 10:00:00', 'updated_at' => '2026-12-18 10:00:00',
        ]);
        DB::table('s_mobility_applications')->insert(['sub_institute_id' => self::ORG, 'job_posting_id' => $job, 'user_id' => $this->ravi, 'applied_on' => '2026-12-19', 'status' => 'Applied', 'created_at' => '2026-12-19 10:00:00', 'updated_at' => '2026-12-19 10:00:00']);

        [, $list] = $this->asPerson(MobilityJobController::class, 'index', $this->asha, ['status' => 'Open']);
        [, $one] = $this->asPerson(MobilityJobController::class, 'show', $this->asha, [], $job);

        foreach ([$list['data'][0], $one['data']] as $row) {
            $this->assertArrayNotHasKey('current_incumbent', $row);
            $this->assertArrayNotHasKey('applications_count', $row);
            $this->assertSame('Senior Developer', $row['title']);
        }

        [, $hrList] = $this->asPerson(MobilityJobController::class, 'index', $this->hr, ['status' => 'Open']);
        $this->assertSame('Somebody Else', $hrList['data'][0]['current_incumbent']);
        $this->assertSame(1, $hrList['data'][0]['applications_count']);
    }
}
