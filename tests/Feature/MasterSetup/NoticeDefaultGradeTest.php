<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\Areas\ProbationNoticeArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Domain\MasterSetup\Version;
use App\Services\People\DesignationGrades;
use App\Services\People\ProbationNoticePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\TestCase;

/**
 * GET /api/offboarding/notice-default?user_id=<id>&notice_date=<Y-m-d> for the GRADE level (the twin of `NoticeDefaultEndpointTest`, which proves the other levels), through the real
 * route, a real token and the real roles (in-memory sqlite).
 *
 * The owner's order (24 Dec 2026): a personal exception, then the department, then the grade, then the category, then the whole organisation. A person's grade is the `level` of their
 * `org_designation` row, read as a step of the organisation's saved grade list; an organisation with no list, or no rule for a grade, is answered exactly as before. Notice date 1 Mar 2027
 * throughout: + 7 days is 8 Mar, + 15 is 16 Mar, + 20 is 21 Mar, + 30 is 31 Mar, + 45 is 15 Apr, + 90 is 30 May.
 */
class NoticeDefaultGradeTest extends TestCase
{
    use BuildsMasterSetupWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
        config(['master_setup.areas' => [ProbationNoticeArea::class, DesignationGradesArea::class, TestPolicyArea::class]]);

        Schema::create('org_designation', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('level')->default('');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamp('deleted_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownMasterSetupWorld();
        parent::tearDown();
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** One call as a person. @param array{h: array<string, string>} $as  @param array<string, mixed> $query */
    private function notice(array $as, array $query): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json('GET', '/api/offboarding/notice-default?' . http_build_query($query));
    }

    /** A version saved the way the Master Setup API saves one, from today (or a day it may start). */
    private function save(string $scope, string $id, int $days, ?string $from = null, int $tenant = self::T, ?int $months = null): void
    {
        $today = TenantClock::today($tenant);
        (new PolicyStore())->append($tenant, ProbationNoticePolicy::AREA, $scope, $id, Version::SET, ['probation_months' => $months, 'notice_days' => $days], $from ?? $today, $today, null, 1);
    }

    private function inherit(string $scope, string $id, int $tenant = self::T): void
    {
        $today = TenantClock::today($tenant);
        (new PolicyStore())->append($tenant, ProbationNoticePolicy::AREA, $scope, $id, Version::INHERIT, null, $today, $today, null, 1);
    }

    /** The organisation's list G1, G2, G3, saved as the screen saves it, in force long before any test day. */
    private function gradeList(int $tenant = self::T): void
    {
        $clean = (new DesignationGradesArea())->normalise($tenant, ['grades' => [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => 'Manager']]]);
        (new PolicyStore())->append($tenant, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $clean, '2020-01-01', '2020-01-01', null, 1);
    }

    /** A person of an organisation, with the grade HR typed on their designation row (none: no row). */
    private function staff(?string $level, ?int $department = null, int $org = self::T): int
    {
        $id = $this->employee($org, ['department_id' => $department]);
        if ($level !== null) {
            DB::table('org_designation')->insert(['user_id' => $id, 'level' => $level, 'sub_institute_id' => $org]);
        }

        return $id;
    }

    private function plus(int $days): string
    {
        return CarbonImmutable::parse(TenantClock::today(self::T))->addDays($days)->toDateString();
    }

    private function categoryField(): void
    {
        Schema::create('tblcustom_fields', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('table_name');
            $t->string('field_name');
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('g2g_custom_field_values', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('field_id');
            $t->string('record_table');
            $t->unsignedBigInteger('record_id');
            $t->text('value')->nullable();
        });
        DB::table('tblcustom_fields')->insert(['id' => 7, 'table_name' => 'tbluser', 'field_name' => 'employee_category', 'status' => 1, 'sub_institute_id' => self::T]);
    }

    private function category(int $userId, string $value): void
    {
        DB::table('g2g_custom_field_values')->insert(['sub_institute_id' => self::T, 'field_id' => 7, 'record_table' => 'tbluser', 'record_id' => $userId, 'value' => $value]);
    }

    // ── a rule for a grade ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_of_a_grade_gets_the_grades_notice_period_and_the_answer_names_the_grade(): void
    {
        $hr = $this->person('hr_manager', []);
        $this->gradeList();
        $meera = $this->staff('G2');
        $this->save(Scope::ORGANISATION, '', 45);
        $this->save(Scope::GRADE, 'g2', 15);

        $this->notice($hr, ['user_id' => $meera, 'notice_date' => '2027-03-01'])->assertOk()
            ->assertExactJson(['status' => 1, 'message' => 'Notice period.', 'data' => ['notice_days' => 15, 'last_working_day' => '2027-03-16', 'source' => 'grade']]);
    }

    public function test_a_person_of_another_grade_or_with_no_grade_gets_the_organisations_notice_period(): void
    {
        $hr = $this->person('hr_manager', []);
        $this->gradeList();
        $asha = $this->staff('G3');
        $kiran = $this->staff(null);
        $odd = $this->staff('Wizard');
        $this->save(Scope::ORGANISATION, '', 45);
        $this->save(Scope::GRADE, 'g2', 15);

        foreach ([$asha, $kiran, $odd] as $person) {
            $this->notice($hr, ['user_id' => $person, 'notice_date' => '2027-03-01'])->assertOk()
                ->assertJsonPath('data.source', 'organisation')->assertJsonPath('data.notice_days', 45)->assertJsonPath('data.last_working_day', '2027-04-15');
        }
    }

    public function test_the_grade_typed_in_other_ways_is_still_the_grade(): void
    {
        $hr = $this->person('hr_manager', []);
        $this->gradeList();
        $this->save(Scope::GRADE, 'g2', 15);

        foreach (['G2', 'g2', '  G2  ', 'G2' . "\n"] as $typed) {
            $person = $this->staff($typed);
            $this->notice($hr, ['user_id' => $person, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'grade')->assertJsonPath('data.notice_days', 15);
        }
    }

    public function test_with_nothing_else_saved_a_person_outside_every_rule_is_30_days_and_the_default(): void
    {
        $hr = $this->person('hr_manager', []);
        $this->gradeList();
        $asha = $this->staff('G3');
        $this->save(Scope::GRADE, 'g2', 15);

        $this->notice($hr, ['user_id' => $asha, 'notice_date' => '2027-03-01'])->assertOk()
            ->assertExactJson(['status' => 1, 'message' => 'Notice period.', 'data' => ['notice_days' => 30, 'last_working_day' => '2027-03-31', 'source' => 'default']]);
    }

    // ── the order of the levels ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_grade_beats_the_category(): void
    {
        $hr = $this->person('hr_manager', []);
        $this->gradeList();
        $this->categoryField();
        $executive = $this->staff('G2');
        $manager = $this->staff('G3');
        $this->category($executive, 'contract');
        $this->category($manager, 'contract');
        $this->save(Scope::ORGANISATION, '', 45);
        $this->save(Scope::CATEGORY, 'contract', 7);
        $this->save(Scope::GRADE, 'g2', 15);

        $this->notice($hr, ['user_id' => $executive, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'grade')->assertJsonPath('data.last_working_day', '2027-03-16');
        $this->notice($hr, ['user_id' => $manager, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'category')->assertJsonPath('data.last_working_day', '2027-03-08');
    }

    public function test_the_department_and_a_personal_exception_beat_the_grade(): void
    {
        $hr = $this->person('hr_manager', []);
        $sales = $this->department(self::T, 'Sales');
        $this->gradeList();
        $inSales = $this->staff('G2', $sales);
        $named = $this->staff('G2', $sales);
        $elsewhere = $this->staff('G2');
        $this->save(Scope::ORGANISATION, '', 45);
        $this->save(Scope::GRADE, 'g2', 15);
        $this->save(Scope::DEPARTMENT, (string) $sales, 20);
        $this->save(Scope::EMPLOYEE, (string) $named, 90);

        $this->notice($hr, ['user_id' => $named, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'employee')->assertJsonPath('data.last_working_day', '2027-05-30');
        $this->notice($hr, ['user_id' => $inSales, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'department')->assertJsonPath('data.last_working_day', '2027-03-21');
        $this->notice($hr, ['user_id' => $elsewhere, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'grade')->assertJsonPath('data.last_working_day', '2027-03-16');

        // the department steps aside: the grade is next
        $this->inherit(Scope::DEPARTMENT, (string) $sales);
        $this->notice($hr, ['user_id' => $inSales, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'grade');
    }

    // ── the grades rule must exist to be obeyed ──────────────────────────────────────────────────────────────────────────────────

    public function test_with_no_list_a_rule_for_a_grade_reaches_nobody(): void
    {
        $hr = $this->person('hr_manager', []);
        $meera = $this->staff('G2');
        $this->save(Scope::ORGANISATION, '', 45);
        $this->save(Scope::GRADE, 'g2', 15);   // a rule left in the table with no list

        $this->notice($hr, ['user_id' => $meera, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'organisation')->assertJsonPath('data.notice_days', 45);
    }

    public function test_the_rule_in_force_on_the_notice_date_is_the_one_used(): void
    {
        $hr = $this->person('hr_manager', []);
        $this->gradeList();
        $meera = $this->staff('G2');
        $this->save(Scope::ORGANISATION, '', 45);
        $this->save(Scope::GRADE, 'g2', 15, $this->plus(10));

        $this->notice($hr, ['user_id' => $meera, 'notice_date' => $this->plus(9)])->assertOk()->assertJsonPath('data.source', 'organisation')->assertJsonPath('data.notice_days', 45);
        $this->notice($hr, ['user_id' => $meera, 'notice_date' => $this->plus(10)])->assertOk()->assertJsonPath('data.source', 'grade')->assertJsonPath('data.notice_days', 15)
            ->assertJsonPath('data.last_working_day', CarbonImmutable::parse($this->plus(10))->addDays(15)->toDateString());
    }

    public function test_a_host_without_the_designation_table_still_answers(): void
    {
        $hr = $this->person('hr_manager', []);
        $this->gradeList();
        $meera = $this->staff('G2');
        $this->save(Scope::ORGANISATION, '', 45);
        $this->save(Scope::GRADE, 'g2', 15);
        Schema::drop('org_designation');

        $this->notice($hr, ['user_id' => $meera, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'organisation')->assertJsonPath('data.notice_days', 45);
    }

    // ── the gate and the other organisation ──────────────────────────────────────────────────────────────────────────────────────

    public function test_the_gate_is_unchanged_by_the_grade(): void
    {
        $this->gradeList();
        $meera = $this->staff('G2');
        $this->save(Scope::GRADE, 'g2', 15);

        $this->notice($this->person('employee', []), ['user_id' => $meera, 'notice_date' => '2027-03-01'])->assertStatus(403);
        $this->notice($this->person('reporting_manager', []), ['user_id' => $meera, 'notice_date' => '2027-03-01'])->assertStatus(403);
        $this->notice($this->person('hr_executive', []), ['user_id' => $meera, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'grade');
    }

    public function test_another_organisations_list_rule_and_person_are_never_used(): void
    {
        $hr = $this->person('hr_manager', [], self::T);
        $ravi = $this->staff('G2', null, self::T);            // organisation 1 has no list: Ravi has no grade here
        $foreign = $this->staff('G2', null, self::T2);
        $this->gradeList(self::T2);
        $this->save(Scope::GRADE, 'g2', 365, null, self::T2);

        $this->notice($hr, ['user_id' => $ravi, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'default')->assertJsonPath('data.notice_days', 30);
        $this->notice($hr, ['user_id' => $foreign, 'notice_date' => '2027-03-01'])->assertStatus(404);

        $hrTwo = $this->person('hr_manager', [], self::T2);
        $this->notice($hrTwo, ['user_id' => $foreign, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'grade')->assertJsonPath('data.notice_days', 365);
        $this->notice($hrTwo, ['user_id' => $ravi, 'notice_date' => '2027-03-01'])->assertStatus(404);
    }
}
