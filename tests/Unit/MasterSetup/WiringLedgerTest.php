<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Services\Leave\Policy\AccrualPolicy;
use App\Services\Leave\Policy\LeaveAccrual;
use App\Services\Leave\Policy\LeaveCycle;
use App\Services\Leave\Policy\LeaveEncashment;
use App\Services\Leave\Policy\LeaveRules;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping.
 *
 * Every setting of the Leave policy names the `Class::method` that obeys it. This test takes each setting, sets it to two different values (through the area's own cleaning, so both are
 * values a person could really save) and asks the named reader the same question twice: the answers must differ. A setting that is stored and shown but read by nothing (the K12
 * `carry_forward` flag, our own `org.working_days`) cannot be added to the registry without this going red:
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a flip case whose setting no longer exists fails the same test,
 *   - a setting whose reader ignores it fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * `php artisan master-setup:wiring` prints the same ledger (setting, reader, whether the reader exists) and the name of the test that flips each one.
 */
class WiringLedgerTest extends TestCase
{
    private const JOINED_LATE = '2026-07-01';
    private const LONG_AGO = '2024-04-01';
    private const AS_OF = '2026-09-15';
    private const FY = 4;

    private LeavePolicyArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        config(['master_setup.encashment_wired' => true]);   // the three encashment settings are part of the area once everything behind them exists
        $this->area = new LeavePolicyArea();
    }

    // ── the cases ─────────────────────────────────────────────────────────────

    /**
     * setting key => [reader the setting names, value A, value B, what the reader is asked given the cleaned rules]
     *
     * @return array<string, array{0: string, 1: mixed, 2: mixed, 3: callable(array<string, mixed>): mixed}>
     */
    private function cases(): array
    {
        $accrue = LeaveAccrual::class . '::compute';
        $split = LeaveRules::class . '::splitForRequest';
        $rules = LeaveRules::class . '::checkApplication';
        $cash = LeaveEncashment::class . '::check';

        // the balance on 15 Sep 2026 of someone who joined on `$join`
        $balance = fn (string $join) => fn (array $clean) => LeaveAccrual::compute(AccrualPolicy::fromRules($clean), $join, null, [], self::AS_OF, self::FY)['balance'];
        // what happens to a request of 8 days against 5 left
        $overdraw = fn (array $clean) => LeaveRules::splitForRequest(AccrualPolicy::fromRules($clean), 500, 800);
        // the problems with an application: from, to, hundredths, half day?, today
        $apply = fn (string $from, string $to, int $hundredths, bool $half = false) => fn (array $clean) => LeaveRules::checkApplication($clean, $from, $to, $hundredths, $half, '2026-09-15');

        return [
            'cycle_start_month' => [LeaveCycle::class . '::bounds', 4, 1, fn (array $clean) => LeaveCycle::bounds((int) $clean['cycle_start_month'], self::AS_OF)],
            'paid' => [$split, true, false, fn (array $clean) => LeaveRules::splitForRequest(AccrualPolicy::fromRules($clean), 500, 800)],
            'arrives' => [$accrue, 'yearly', 'monthly', $balance(self::LONG_AGO)],
            'amount' => [$accrue, 21, 24, $balance(self::LONG_AGO)],
            'joiner_proration' => [$accrue, 'none', 'by_month', $balance(self::JOINED_LATE)],
            'eligibility_after_months' => [$accrue, 0, 6, $balance(self::JOINED_LATE)],
            'unused' => [$accrue, 'expire', 'carry_cap', $balance(self::LONG_AGO)],
            'carry_cap' => [$accrue, 5, 10, $balance(self::LONG_AGO)],
            'max_balance' => [$accrue, 30, 40, $balance(self::LONG_AGO)],
            'carry_expiry_months' => [$accrue, 3, 12, $balance(self::LONG_AGO)],
            'runs_out' => [$split, 'block', 'unpaid_extra', $overdraw],
            'negative_limit' => [$split, 2, 3, $overdraw],
            'min_days' => [$rules, 0.5, 2, $apply('2026-10-01', '2026-10-01', 100)],
            'max_days' => [$rules, 3, 10, $apply('2026-10-01', '2026-10-05', 500)],
            'notice_days' => [$rules, 0, 5, $apply('2026-09-16', '2026-09-16', 100)],
            'half_day' => [$rules, true, false, $apply('2026-10-01', '2026-10-01', 50, true)],
            'backdate_days' => [$rules, 0, 5, $apply('2026-09-12', '2026-09-12', 100)],
            // a person with 10 days asks to cash in 2
            'encash' => [$cash, true, false, fn (array $clean) => LeaveEncashment::check($clean, 1000, 200)],
            'encash_keep_days' => [$cash, 0, 9, fn (array $clean) => LeaveEncashment::check($clean, 1000, 200)],
            'encash_max_days' => [$cash, 5, 1, fn (array $clean) => LeaveEncashment::check($clean, 1000, 200)],
        ];
    }

    /**
     * The rules a flip starts from, with the one setting under test set to `$value`, plus whatever another setting needs to be valid next to it ("carry over" needs a number of days, "keep
     * adding" needs a ceiling, and so on). Returns the area's CLEANED rules, so only values a person could really save are ever used.
     *
     * @return array<string, mixed>
     */
    private function cleanWith(string $key, mixed $value): array
    {
        $rules = ['paid' => true, 'arrives' => 'yearly', 'amount' => 21, 'joiner_proration' => 'none', 'unused' => 'expire', 'runs_out' => 'block'];

        // the supporting settings a given flip needs
        $needs = [
            'unused' => ['carry_cap' => 5],
            'carry_cap' => ['unused' => 'carry_cap'],
            'max_balance' => ['unused' => 'keep_adding'],
            'carry_expiry_months' => ['unused' => 'carry_cap', 'carry_cap' => 5],
            'negative_limit' => ['runs_out' => 'allow_negative'],
            'encash_keep_days' => ['encash' => true],
            'encash_max_days' => ['encash' => true],
            'runs_out' => ['negative_limit' => 0],
        ];
        $rules = array_merge($rules, $needs[$key] ?? []);
        if ($key === 'paid') {
            $rules['runs_out'] = 'unpaid_extra';
        }
        if ($key === 'runs_out' && $value === 'unpaid_extra') {
            unset($rules['negative_limit']);
        }
        if ($key === 'unused' && $value !== 'carry_cap') {
            unset($rules['carry_cap']);
        }
        if ($key === 'unused' && $value === 'keep_adding') {
            $rules['max_balance'] = 30;
        }
        if ($key !== 'cycle_start_month') {
            $rules[$key] = $value;
        }

        $result = $this->area->normaliseRules($rules);
        $this->assertSame([], $result['errors'], "the value for {$key} must be one a person can really save: " . json_encode($result['errors']));

        // the leave year is a top-level setting of the document, not a rule of one leave type
        return $key === 'cycle_start_month' ? ['cycle_start_month' => $value] : $result['rules'];
    }

    // ── the tests ─────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_case(): void
    {
        $declared = array_map(static fn (SettingDef $s) => $s->key, $this->area->settings());
        $cased = array_keys($this->cases());

        sort($declared);
        sort($cased);

        $this->assertSame($declared, $cased, 'a setting added to the registry needs a flip case here (and a reader); a flip case for a setting that is gone must go');
    }

    public function test_each_flip_goes_through_a_reader_the_setting_names_and_that_reader_exists(): void
    {
        $byKey = [];
        foreach ($this->area->settings() as $setting) {
            $byKey[$setting->key] = $setting;
        }

        foreach ($this->cases() as $key => [$reader]) {
            $this->assertContains($reader, $byKey[$key]->readers, "{$key} is flipped through {$reader}, which it must name as its reader");
            [$class, $method] = explode('::', $reader);
            $this->assertTrue(method_exists($class, $method), "the reader {$reader} of {$key} exists");
        }
    }

    /** @return array<string, array{0: string}> */
    public static function settingKeys(): array
    {
        $out = [];
        // the provider runs before the application is booted, so the area lists only what exists without encashment; its three settings are added by name
        foreach (array_merge(array_map(static fn (SettingDef $s): string => $s->key, (new LeavePolicyArea())->settings()), LeaveEncashment::KEYS) as $key) {
            $out[$key] = [$key];
        }

        return $out;
    }

    #[DataProvider('settingKeys')]
    public function test_flipping_a_setting_changes_what_its_reader_does(string $key): void
    {
        [, $a, $b, $observe] = $this->cases()[$key];

        $withA = $observe($this->cleanWith($key, $a));
        $withB = $observe($this->cleanWith($key, $b));

        $this->assertNotEquals($withA, $withB, "setting {$key} to " . json_encode($a) . ' or ' . json_encode($b) . ' gives the same answer: nothing reads it');
    }

    public function test_the_same_value_gives_the_same_answer_so_a_difference_is_the_settings(): void
    {
        foreach ($this->cases() as $key => [, $a, , $observe]) {
            $this->assertEquals($observe($this->cleanWith($key, $a)), $observe($this->cleanWith($key, $a)), "{$key}: the reader is steady for one value");
        }
    }
}
