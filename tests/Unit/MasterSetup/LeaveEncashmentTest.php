<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Services\Leave\Policy\LeaveBalance;
use App\Services\Leave\Policy\LeaveEncashment;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use App\Services\Leave\Policy\LeaveLedger;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Cashing in leave days: the pure rules (`LeaveEncashment`), the three settings of the Leave policy that carry them, and how cashed-in days leave the balance. The owner's answers of
 * 22 Dec 2026: the days to keep and the most at a time are settings of each leave type; one day is BASIC for the payroll month over that month's days; tax is payroll's own.
 */
class LeaveEncashmentTest extends TestCase
{
    use BuildsLeaveEngineWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLeaveEngineWorld();
        config(['master_setup.encashment_wired' => true]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('hrms_leave_encashment');
        $this->tearDownLeaveEngineWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> cleaned rules of a paid yearly leave type that allows cashing in */
    private function cash(array $over = []): array
    {
        return $over + ['paid' => true, 'arrives' => 'yearly', 'amount' => 21, 'encash' => true, 'encash_keep_days' => 5.0, 'encash_max_days' => 10.0];
    }

    // ── the pure rules ────────────────────────────────────────────────────────

    public function test_a_leave_type_that_does_not_allow_it_refuses_every_request(): void
    {
        $this->assertSame(['Days of this leave cannot be cashed in.'], LeaveEncashment::check(['paid' => true], 2100, 100));
        $this->assertSame(['Days of this leave cannot be cashed in.'], LeaveEncashment::check(['encash' => false], 2100, 100));
        $this->assertFalse(LeaveEncashment::allowed([]));
        $this->assertTrue(LeaveEncashment::allowed(['encash' => true]));
    }

    public function test_the_request_is_whole_or_half_days(): void
    {
        $rules = $this->cash(['encash_keep_days' => 0.0, 'encash_max_days' => null]);

        $this->assertSame([], LeaveEncashment::check($rules, 2100, 50));
        $this->assertSame([], LeaveEncashment::check($rules, 2100, 150));
        $this->assertSame(['Choose a whole number of days or half days to cash in.'], LeaveEncashment::check($rules, 2100, 0));
        $this->assertSame(['Choose a whole number of days or half days to cash in.'], LeaveEncashment::check($rules, 2100, 120));
        $this->assertSame(['Choose a whole number of days or half days to cash in.'], LeaveEncashment::check($rules, 2100, -100));
    }

    public function test_the_most_at_one_time(): void
    {
        $rules = $this->cash(['encash_keep_days' => 0.0, 'encash_max_days' => 10.0]);

        $this->assertSame([], LeaveEncashment::check($rules, 2100, 1000));
        $this->assertSame(['At most 10 days can be cashed in at one time.'], LeaveEncashment::check($rules, 2100, 1050));
        $this->assertSame([], LeaveEncashment::check($this->cash(['encash_keep_days' => 0.0, 'encash_max_days' => null]), 5000, 4000), 'no limit when it is empty');
    }

    public function test_the_days_a_person_must_keep(): void
    {
        $rules = $this->cash(['encash_max_days' => null]);   // keep 5

        $this->assertSame([], LeaveEncashment::check($rules, 1500, 1000), '15 days, 10 cashed in, 5 kept: exactly enough');
        $this->assertSame(['You must keep at least 5 days. You have 15 days, so at most 10 days can be cashed in.'], LeaveEncashment::check($rules, 1500, 1050));
        $this->assertSame(['You must keep at least 5 days. You have 7.5 days, so at most 2.5 days can be cashed in.'], LeaveEncashment::check($rules, 750, 300));
        $this->assertSame(['You have 4 days and must keep at least 5 days, so nothing can be cashed in now.'], LeaveEncashment::check($rules, 400, 100));
        $this->assertSame(['You have 0 days and must keep at least 5 days, so nothing can be cashed in now.'], LeaveEncashment::check($rules, -300, 100), 'a debt shows as 0');
    }

    public function test_both_limits_are_reported_together(): void
    {
        $this->assertSame(
            ['At most 10 days can be cashed in at one time.', 'You must keep at least 5 days. You have 12 days, so at most 7 days can be cashed in.'],
            LeaveEncashment::check($this->cash(), 1200, 1100)
        );
    }

    public function test_a_day_is_worth_basic_over_the_days_of_the_month(): void
    {
        $this->assertSame(1000, LeaveEncashment::amount(30000, 30, 100), '30,000 over a 30-day month: 1,000 a day');
        $this->assertSame(5000, LeaveEncashment::amount(30000, 30, 500));
        $this->assertSame(968, LeaveEncashment::amount(30000, 31, 100), '30,000 / 31 = 967.74, rounded half up');
        $this->assertSame(1071, LeaveEncashment::amount(30000, 28, 100), '30,000 / 28 = 1071.43');
        $this->assertSame(500, LeaveEncashment::amount(30000, 30, 50), 'half a day');
        $this->assertSame(1500, LeaveEncashment::amount(30000, 30, 150));
        $this->assertSame(0, LeaveEncashment::amount(0, 30, 100));
        $this->assertSame(0, LeaveEncashment::amount(30000, 0, 100));
        $this->assertSame(0, LeaveEncashment::amount(30000, 30, 0));
        $this->assertSame(1, LeaveEncashment::amount(31, 31, 100), 'one currency unit a day');
        $this->assertSame(1, LeaveEncashment::amount(15, 30, 100), 'exactly half a unit rounds up');
        $this->assertSame(0, LeaveEncashment::amount(14, 30, 100));
    }

    public function test_days_are_said_in_words(): void
    {
        $this->assertSame('1 day', LeaveEncashment::days(100));
        $this->assertSame('2 days', LeaveEncashment::days(200));
        $this->assertSame('2.5 days', LeaveEncashment::days(250));
        $this->assertSame('0 days', LeaveEncashment::days(0));
    }

    public function test_the_gate_is_open_only_when_everything_behind_the_settings_exists(): void
    {
        config(['master_setup.encashment_wired' => null]);
        $this->assertSame(class_exists(LeaveEncashment::CONTROLLER), LeaveEncashment::wired(), 'without a forced answer the controller decides');

        config(['master_setup.encashment_wired' => false]);
        $this->assertFalse(LeaveEncashment::wired());
        config(['master_setup.encashment_wired' => true]);
        $this->assertTrue(LeaveEncashment::wired());
    }

    // ── the settings of the Leave policy ────────────────────────────────────────

    private function area(): LeavePolicyArea
    {
        return new LeavePolicyArea();
    }

    public function test_the_three_settings_are_cleaned_and_kept_when_the_leave_type_allows_it(): void
    {
        $result = $this->area()->normaliseRules(['paid' => true, 'arrives' => 'yearly', 'amount' => 21, 'encash' => true, 'encash_keep_days' => '5', 'encash_max_days' => '10']);

        $this->assertSame([], $result['errors']);
        $this->assertTrue($result['rules']['encash']);
        $this->assertSame(5.0, $result['rules']['encash_keep_days']);
        $this->assertSame(10.0, $result['rules']['encash_max_days']);
    }

    public function test_an_empty_most_means_no_limit_and_a_missing_keep_means_none(): void
    {
        $rules = $this->area()->normaliseRules(['paid' => true, 'arrives' => 'yearly', 'amount' => 21, 'encash' => true, 'encash_max_days' => ''])['rules'];

        $this->assertSame(0.0, $rules['encash_keep_days']);
        $this->assertNull($rules['encash_max_days']);
    }

    public function test_when_it_is_off_the_other_two_mean_nothing_and_are_not_stored(): void
    {
        $rules = $this->area()->normaliseRules(['paid' => true, 'arrives' => 'yearly', 'amount' => 21, 'encash' => false, 'encash_keep_days' => 5, 'encash_max_days' => 3])['rules'];

        $this->assertArrayNotHasKey('encash', $rules);
        $this->assertArrayNotHasKey('encash_keep_days', $rules);
        $this->assertArrayNotHasKey('encash_max_days', $rules);
    }

    public function test_an_unpaid_leave_type_has_nothing_to_cash_in(): void
    {
        $rules = $this->area()->normaliseRules(['paid' => false, 'arrives' => 'yearly', 'amount' => 0, 'encash' => true, 'encash_keep_days' => 1])['rules'];

        $this->assertArrayNotHasKey('encash', $rules);
    }

    public function test_each_setting_says_what_is_wrong_next_to_itself(): void
    {
        $base = ['paid' => true, 'arrives' => 'yearly', 'amount' => 21, 'encash' => true];

        $this->assertSame(['encash_keep_days' => 'Enter how many days a person must keep, from 0 to 366.'], $this->area()->normaliseRules($base + ['encash_keep_days' => 'many'])['errors']);
        $this->assertSame(['encash_keep_days' => 'Enter how many days a person must keep, from 0 to 366.'], $this->area()->normaliseRules($base + ['encash_keep_days' => -1])['errors']);
        $this->assertSame(['encash_max_days' => 'Enter at least half a day, or leave it empty for no limit.'], $this->area()->normaliseRules($base + ['encash_max_days' => 0.2])['errors']);
        $this->assertSame(['leave_types.4.encash_max_days' => 'Enter at least half a day, or leave it empty for no limit.'], $this->area()->normaliseRules($base + ['encash_max_days' => 0], 'leave_types.4.')['errors']);
    }

    public function test_while_the_settings_are_not_wired_the_area_neither_lists_nor_accepts_them(): void
    {
        config(['master_setup.encashment_wired' => false]);

        $keys = array_map(static fn ($s) => $s->key, $this->area()->settings());
        $this->assertSame([], array_intersect($keys, LeaveEncashment::KEYS));
        $result = $this->area()->normaliseRules(['paid' => true, 'arrives' => 'yearly', 'amount' => 21, 'encash' => true]);
        $this->assertSame(['encash' => 'This is not a setting of a leave type.'], $result['errors']);

        config(['master_setup.encashment_wired' => true]);
        $keys = array_map(static fn ($s) => $s->key, $this->area()->settings());
        $this->assertSame(LeaveEncashment::KEYS, array_values(array_intersect($keys, LeaveEncashment::KEYS)));
        $this->assertSame([], $this->area()->missingReaders(), 'every reader exists, so the area stays visible');
    }

    public function test_the_sentence_says_what_a_person_may_cash_in(): void
    {
        $month = 4;
        $this->assertStringContainsString('Days can be cashed in: keep at least 5 days, at most 10 days at a time.', implode(' ', LeavePolicyArea::parts($this->cash(), $month)));
        $this->assertStringContainsString('Days can be cashed in: keep at least 1 day.', implode(' ', LeavePolicyArea::parts($this->cash(['encash_keep_days' => 1.0, 'encash_max_days' => null]), $month)));
        $this->assertStringContainsString('Days can be cashed in: at most 3 days at a time.', implode(' ', LeavePolicyArea::parts($this->cash(['encash_keep_days' => 0.0, 'encash_max_days' => 3.0]), $month)));
        $this->assertStringContainsString('Days can be cashed in.', implode(' ', LeavePolicyArea::parts($this->cash(['encash_keep_days' => 0.0, 'encash_max_days' => null]), $month)));
        $this->assertStringNotContainsString('cashed in', implode(' ', LeavePolicyArea::parts(['paid' => true, 'arrives' => 'yearly', 'amount' => 21], $month)));
    }

    // ── how cashed-in days leave the balance ────────────────────────────────────

    #[DataProvider('statuses')]
    public function test_cashed_in_days_are_used_days_and_a_waiting_request_reserves_its_days(string $kind): void
    {
        $this->standardWorld();
        $this->standardPolicy();
        LeaveEngineSwitch::turnOn(self::T, self::TODAY, 77, self::TODAY);
        $balance = new LeaveBalance();

        $before = $this->rowOf($balance, self::BALA, self::EARNED, '2027-07-20');   // opening 15, grant of 2 on 1 July = 17

        if ($kind === 'approved') {
            (new LeaveLedger())->append(self::T, self::BALA, self::EARNED, LeaveLedger::ENCASH, '2027-07-10', -300, 'enc-1');
        } else {
            $this->makeEncashmentTable();
            DB::table('hrms_leave_encashment')->insert(['sub_institute_id' => self::T, 'user_id' => self::BALA, 'leave_type_id' => self::EARNED, 'hundredths' => 300, 'status' => 'pending', 'created_at' => '2027-07-10 09:00:00']);
        }

        $after = $this->rowOf($balance, self::BALA, self::EARNED, '2027-07-20');

        $this->assertSame(round($before['balance'] - 3.0, 2), $after['balance'], '3 days fewer');
        $key = $kind === 'approved' ? 'used' : 'pending';
        $this->assertSame(round($before[$key] + 3.0, 2), $after[$key]);
    }

    /** @return array<string, array{0: string}> */
    public static function statuses(): array
    {
        return ['an approved encashment (a ledger row)' => ['approved'], 'a pending request' => ['pending']];
    }

    public function test_a_rejected_or_cancelled_request_and_a_later_dated_one_change_nothing(): void
    {
        $this->standardWorld();
        $this->standardPolicy();
        LeaveEngineSwitch::turnOn(self::T, self::TODAY, 77, self::TODAY);
        $balance = new LeaveBalance();
        $before = $this->rowOf($balance, self::BALA, self::EARNED, '2027-07-20');

        $this->makeEncashmentTable();
        foreach (['rejected', 'cancelled'] as $status) {
            DB::table('hrms_leave_encashment')->insert(['sub_institute_id' => self::T, 'user_id' => self::BALA, 'leave_type_id' => self::EARNED, 'hundredths' => 500, 'status' => $status, 'created_at' => '2027-07-10 09:00:00']);
        }
        (new LeaveLedger())->append(self::T, self::BALA, self::EARNED, LeaveLedger::ENCASH, '2027-09-01', -400, 'enc-later');   // after the day asked about

        $this->assertSame($before, $this->rowOf($balance, self::BALA, self::EARNED, '2027-07-20'));
        $this->assertSame(round($before['balance'] - 4.0 + 2.0 + 2.0, 2), $this->rowOf($balance, self::BALA, self::EARNED, '2027-09-01')['balance'], 'on 1 Sep: two more grants (Aug, Sep), less the 4 days cashed in that day');
    }

    public function test_another_organisations_cashed_in_days_never_count(): void
    {
        $this->standardWorld();
        $this->standardPolicy();
        LeaveEngineSwitch::turnOn(self::T, self::TODAY, 77, self::TODAY);
        $balance = new LeaveBalance();
        $before = $this->rowOf($balance, self::BALA, self::EARNED, '2027-07-20');

        (new LeaveLedger())->append(self::T + 1, self::BALA, self::EARNED, LeaveLedger::ENCASH, '2027-07-10', -300, 'enc-other');
        $this->makeEncashmentTable();
        DB::table('hrms_leave_encashment')->insert(['sub_institute_id' => self::T + 1, 'user_id' => self::BALA, 'leave_type_id' => self::EARNED, 'hundredths' => 300, 'status' => 'pending', 'created_at' => '2027-07-10 09:00:00']);

        $this->assertSame($before, $this->rowOf($balance, self::BALA, self::EARNED, '2027-07-20'));
    }

    /** @return array<string, mixed> */
    private function rowOf(LeaveBalance $balance, int $user, int $type, string $asOf): array
    {
        foreach ($balance->forUser(self::T, $user, $asOf)['leave_types'] as $row) {
            if ($row['leave_type_id'] === $type) {
                return $row;
            }
        }
        $this->fail("no row for leave type $type");
    }

    private function makeEncashmentTable(): void
    {
        Schema::create('hrms_leave_encashment', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('leave_type_id');
            $t->integer('hundredths');
            $t->string('status', 12)->default('pending');
            $t->dateTime('created_at')->nullable();
        });
    }
}
