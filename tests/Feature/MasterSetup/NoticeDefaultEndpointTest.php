<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\ProbationNoticeArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Domain\MasterSetup\Version;
use App\Services\People\ProbationNoticePolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\TestCase;

/**
 * GET /api/offboarding/notice-default?user_id=<id>&notice_date=<Y-m-d>, through the real route, a real token and the real roles (in-memory sqlite).
 *
 * What it pins: the same gate as the other offboarding reads (administrator, HR, executive, auditor in; employee and line managers out); one organisation never reaches another's
 * people or policy; the days, the last working day and the level the numbers came from, worked by hand; the policy in force on the NOTICE date; and plain refusals for a bad question.
 * Organisation 1 is "Org One", organisation 2 "Org Two" (`BuildsMasterSetupWorld`).
 */
class NoticeDefaultEndpointTest extends TestCase
{
    use BuildsMasterSetupWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
        config(['master_setup.areas' => [ProbationNoticeArea::class, TestPolicyArea::class]]);
    }

    protected function tearDown(): void
    {
        $this->tearDownMasterSetupWorld();
        parent::tearDown();
    }

    /** One call as a person. @param array{h: array<string, string>} $as  @param array<string, mixed> $query */
    private function notice(array $as, array $query): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json('GET', '/api/offboarding/notice-default?' . http_build_query($query));
    }

    /** A version saved the way the Master Setup API saves one, on a day it may start. */
    private function save(string $scope, string $id, ?int $months, int $days, ?string $from = null, int $tenant = self::T): void
    {
        $today = TenantClock::today($tenant);
        (new PolicyStore())->append($tenant, ProbationNoticePolicy::AREA, $scope, $id, Version::SET, ['probation_months' => $months, 'notice_days' => $days], $from ?? $today, $today, null, 1);
    }

    private function plus(int $days): string
    {
        return CarbonImmutable::parse(TenantClock::today(self::T))->addDays($days)->toDateString();
    }

    // ── who may ask ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_no_token_is_refused(): void
    {
        $this->json('GET', '/api/offboarding/notice-default?user_id=1&notice_date=2027-03-01')->assertStatus(401);
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function roles(): array
    {
        return [
            'administrator' => ['administrator', 200], 'HR manager' => ['hr_manager', 200], 'HR executive' => ['hr_executive', 200], 'executive' => ['executive', 200], 'auditor' => ['auditor', 200],
            'employee' => ['employee', 403], 'reporting manager' => ['reporting_manager', 403], 'department head' => ['department_head', 403], 'recruiter' => ['recruiter', 403],
        ];
    }

    #[DataProvider('roles')]
    public function test_the_gate_is_the_one_of_the_other_offboarding_reads(string $role, int $status): void
    {
        $caller = $this->person($role, []);
        $someone = $this->employee(self::T);

        $this->notice($caller, ['user_id' => $someone, 'notice_date' => '2027-03-01'])->assertStatus($status);
    }

    // ── the answer ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_with_nothing_saved_it_is_30_days_from_the_notice_date_and_says_so(): void
    {
        $hr = $this->person('hr_manager', []);
        $ravi = $this->employee(self::T);

        $response = $this->notice($hr, ['user_id' => $ravi, 'notice_date' => '2027-03-01'])->assertOk();

        $this->assertSame(['status' => 1, 'message' => 'Notice period.', 'data' => ['notice_days' => 30, 'last_working_day' => '2027-03-31', 'source' => 'default']], $response->json());
    }

    public function test_the_organisations_notice_period_is_used_and_named(): void
    {
        $hr = $this->person('hr_manager', []);
        $ravi = $this->employee(self::T);
        $this->save(Scope::ORGANISATION, '', 6, 60);

        $this->notice($hr, ['user_id' => $ravi, 'notice_date' => '2027-03-01'])->assertOk()
            ->assertJsonPath('data.notice_days', 60)->assertJsonPath('data.last_working_day', '2027-04-30')->assertJsonPath('data.source', 'organisation');
    }

    public function test_a_department_then_a_person_then_the_organisation_in_that_order(): void
    {
        $hr = $this->person('hr_manager', []);
        $sales = $this->department(self::T, 'Sales');
        $priya = $this->employee(self::T, ['department_id' => $sales]);
        $meera = $this->employee(self::T, ['department_id' => $sales]);
        $ravi = $this->employee(self::T);
        $this->save(Scope::ORGANISATION, '', null, 45);
        $this->save(Scope::DEPARTMENT, (string) $sales, null, 15);
        $this->save(Scope::EMPLOYEE, (string) $meera, null, 90);

        // 1 Mar 2027 + 15 days is 16 Mar; + 90 days is 30 May (31 Mar, 30 Apr, 30 May); + 45 days is 15 Apr
        $this->notice($hr, ['user_id' => $priya, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'department')->assertJsonPath('data.last_working_day', '2027-03-16');
        $this->notice($hr, ['user_id' => $meera, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'employee')->assertJsonPath('data.last_working_day', '2027-05-30');
        $this->notice($hr, ['user_id' => $ravi, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'organisation')->assertJsonPath('data.last_working_day', '2027-04-15');
    }

    public function test_an_employee_category_from_the_field_settings_answer_is_used(): void
    {
        Schema::create('tblcustom_fields', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('table_name');
            $t->string('field_name');
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tblfields_data', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('field_id');
            $t->string('display_value');
            $t->string('display_text');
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
        DB::table('tblfields_data')->insert(['field_id' => 7, 'display_value' => 'contract', 'display_text' => 'Contract']);

        $hr = $this->person('hr_manager', []);
        $contract = $this->employee(self::T);
        $permanent = $this->employee(self::T);
        DB::table('g2g_custom_field_values')->insert(['sub_institute_id' => self::T, 'field_id' => 7, 'record_table' => 'tbluser', 'record_id' => $contract, 'value' => 'contract']);
        $this->save(Scope::ORGANISATION, '', null, 30);
        $this->save(Scope::CATEGORY, 'contract', null, 7);

        $this->notice($hr, ['user_id' => $contract, 'notice_date' => '2027-03-01'])->assertOk()
            ->assertJsonPath('data.source', 'category')->assertJsonPath('data.notice_days', 7)->assertJsonPath('data.last_working_day', '2027-03-08');
        $this->notice($hr, ['user_id' => $permanent, 'notice_date' => '2027-03-01'])->assertOk()
            ->assertJsonPath('data.source', 'organisation')->assertJsonPath('data.notice_days', 30);
    }

    public function test_the_policy_in_force_on_the_notice_date_is_the_one_used(): void
    {
        $hr = $this->person('hr_manager', []);
        $ravi = $this->employee(self::T);
        $this->save(Scope::ORGANISATION, '', null, 60, $this->plus(10));

        // before it starts nothing is saved for the organisation: the default; from its day the saved one
        $this->notice($hr, ['user_id' => $ravi, 'notice_date' => $this->plus(9)])->assertOk()->assertJsonPath('data.source', 'default')->assertJsonPath('data.notice_days', 30);
        $this->notice($hr, ['user_id' => $ravi, 'notice_date' => $this->plus(10)])->assertOk()->assertJsonPath('data.source', 'organisation')->assertJsonPath('data.notice_days', 60)
            ->assertJsonPath('data.last_working_day', CarbonImmutable::parse($this->plus(10))->addDays(60)->toDateString());
    }

    public function test_a_host_without_the_policy_table_still_answers_with_the_default(): void
    {
        $hr = $this->person('hr_manager', []);
        $ravi = $this->employee(self::T);
        Schema::drop(PolicyStore::TABLE);

        $this->notice($hr, ['user_id' => $ravi, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.source', 'default')->assertJsonPath('data.last_working_day', '2027-03-31');
    }

    public function test_the_caller_may_ask_about_themselves(): void
    {
        $hr = $this->person('hr_manager', []);

        $this->notice($hr, ['user_id' => $hr['id'], 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.notice_days', 30);
    }

    // ── one organisation never reaches another ───────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_of_another_organisation_is_not_found_and_the_other_organisations_policy_is_never_used(): void
    {
        $hr = $this->person('hr_manager', [], self::T);
        $ravi = $this->employee(self::T);
        $foreign = $this->employee(self::T2);
        $this->save(Scope::ORGANISATION, '', 24, 365, null, self::T2);

        $this->notice($hr, ['user_id' => $foreign, 'notice_date' => '2027-03-01'])->assertStatus(404)->assertJsonPath('status', 0);
        $this->notice($hr, ['user_id' => $ravi, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.notice_days', 30)->assertJsonPath('data.source', 'default');
        $this->notice($hr, ['user_id' => 99999, 'notice_date' => '2027-03-01'])->assertStatus(404);

        // and the other organisation's HR gets the other organisation's policy for its own person
        $hrTwo = $this->person('hr_manager', [], self::T2);
        $this->notice($hrTwo, ['user_id' => $foreign, 'notice_date' => '2027-03-01'])->assertOk()->assertJsonPath('data.notice_days', 365)->assertJsonPath('data.source', 'organisation');
        $this->notice($hrTwo, ['user_id' => $ravi, 'notice_date' => '2027-03-01'])->assertStatus(404);
    }

    // ── a bad question ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function badQuestions(): array
    {
        return [
            'no employee' => [['notice_date' => '2027-03-01'], 'user_id'],
            'employee 0' => [['user_id' => '0', 'notice_date' => '2027-03-01'], 'user_id'],
            'employee is text' => [['user_id' => 'abc', 'notice_date' => '2027-03-01'], 'user_id'],
            'employee is negative' => [['user_id' => '-4', 'notice_date' => '2027-03-01'], 'user_id'],
            'employee is a fraction' => [['user_id' => '1.5', 'notice_date' => '2027-03-01'], 'user_id'],
            'no date' => [['user_id' => '1'], 'notice_date'],
            'a day that does not exist' => [['user_id' => '1', 'notice_date' => '2027-02-30'], 'notice_date'],
            'the day written the other way' => [['user_id' => '1', 'notice_date' => '01-03-2027'], 'notice_date'],
            'a word' => [['user_id' => '1', 'notice_date' => 'tomorrow'], 'notice_date'],
            'a year no calendar means' => [['user_id' => '1', 'notice_date' => '9999-01-01'], 'notice_date'],
        ];
    }

    /** @param array<string, mixed> $query */
    #[DataProvider('badQuestions')]
    public function test_a_bad_question_is_refused_next_to_the_field_and_nothing_is_looked_up(array $query, string $field): void
    {
        $hr = $this->person('hr_manager', []);
        $this->employee(self::T);

        $response = $this->notice($hr, $query)->assertStatus(422);

        $this->assertSame(0, $response->json('status'));
        $this->assertSame([$field], array_keys($response->json('errors')));
    }
}
