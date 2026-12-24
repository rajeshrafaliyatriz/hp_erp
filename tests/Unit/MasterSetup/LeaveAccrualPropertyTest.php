<?php

namespace Tests\Unit\MasterSetup;

use App\Services\Leave\Policy\AccrualPolicy;
use App\Services\Leave\Policy\LeaveAccrual;
use App\Services\Leave\Policy\LeaveCycle;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Properties of the leave accrual function over 300 random (but seeded, so repeatable) policies, join dates and usage histories, checked against rules that must hold for EVERY input,
 * and against a plain day-by-day walk of the calendar written here straight from the specification (the same method as the Python reference calculator). The 71 hand-worked cases of
 * `LeaveAccrualOracleTest` prove the meaning; these prove the fast, period-by-period implementation never drifts from the slow, obviously-right one.
 */
class LeaveAccrualPropertyTest extends TestCase
{
    private const SEED = 20261221;

    private const RUNS = 300;

    /**
     * One random case.
     *
     * @return array{policy: AccrualPolicy, join: string, exit: ?string, usage: list<array{date: string, hundredths: int}>, asOf: string, fy: int}
     */
    private static function randomCase(): array
    {
        return ['policy' => self::randomPolicy()] + self::randomHistory();
    }

    private static function randomPolicy(): AccrualPolicy
    {
        $arrives = mt_rand(0, 1) === 1 ? 'yearly' : 'monthly';
        $amount = $arrives === 'monthly' ? mt_rand(0, 400) : mt_rand(0, 3600);
        if (mt_rand(0, 2) === 0) {
            $amount = intdiv($amount, 50) * 50;   // a "tidy" half-day amount as often as an awkward one
        }
        $joiner = $arrives === 'monthly' ? ['none', 'by_day'][mt_rand(0, 1)] : ['none', 'by_month', 'by_day'][mt_rand(0, 2)];
        $unused = ['expire', 'carry_cap', 'keep_adding'][mt_rand(0, 2)];
        return new AccrualPolicy(
            arrives: $arrives,
            amountHundredths: $amount,
            joinerProration: $joiner,
            unused: $unused,
            carryCapHundredths: mt_rand(0, 1500),
            maxBalanceHundredths: mt_rand(0, 2) === 0 ? null : mt_rand(100, 6000),
            carryExpiryMonths: mt_rand(0, 2) === 0 ? mt_rand(1, 12) : null,
            runsOut: ['block', 'unpaid_extra', 'allow_negative'][mt_rand(0, 2)],
            negativeLimitHundredths: mt_rand(0, 500),
            eligibilityAfterMonths: mt_rand(0, 3) === 0 ? mt_rand(1, 12) : 0,
            paid: mt_rand(0, 9) > 0,
        );
    }

    /**
     * A random employment: join, exit, as-of, usage and leave-year start month (everything except the policy).
     *
     * @return array{join: string, exit: ?string, usage: list<array{date: string, hundredths: int}>, asOf: string, fy: int}
     */
    private static function randomHistory(): array
    {
        $join = LeaveCycle::addDays('2021-01-01', mt_rand(0, 2007));          // 1 Jan 2021 .. mid 2026
        $exit = mt_rand(0, 3) === 0 ? LeaveCycle::addDays($join, mt_rand(1, 1500)) : null;
        $asOf = LeaveCycle::addDays($join, mt_rand(-45, 2000));
        if ($asOf > '2026-12-31') {
            $asOf = '2026-12-31';
        }

        $usage = [];
        $amounts = [50, 100, 100, 100, 150, 200, 300, 500];
        for ($i = mt_rand(0, 40); $i > 0; $i--) {
            $usage[] = ['date' => LeaveCycle::addDays($join, mt_rand(0, max(1, LeaveCycle::daysBetween($join, $asOf) + 30))), 'hundredths' => $amounts[mt_rand(0, 7)]];
        }

        return ['join' => $join, 'exit' => $exit, 'usage' => $usage, 'asOf' => $asOf, 'fy' => mt_rand(1, 12)];
    }

    /** @return list<array{policy: AccrualPolicy, join: string, exit: ?string, usage: list<array{date: string, hundredths: int}>, asOf: string, fy: int}> */
    private static function cases(): array
    {
        mt_srand(self::SEED);
        $cases = [];
        for ($i = 0; $i < self::RUNS; $i++) {
            $cases[] = self::randomCase();
        }

        return $cases;
    }

    /** @param array{policy: AccrualPolicy, join: string, exit: ?string, usage: list<array{date: string, hundredths: int}>, asOf: string, fy: int} $c */
    private static function summary(array $c): array
    {
        return LeaveAccrual::compute($c['policy'], $c['join'], $c['exit'], $c['usage'], $c['asOf'], $c['fy']);
    }

    public function test_the_cases_are_varied_enough_to_mean_something(): void
    {
        $seen = ['yearly' => 0, 'monthly' => 0, 'expire' => 0, 'carry_cap' => 0, 'keep_adding' => 0, 'ceiling' => 0, 'expiry' => 0, 'exit' => 0, 'debt' => 0, 'carried' => 0, 'before_join' => 0, 'eligibility' => 0, 'expired' => 0];
        foreach (self::cases() as $c) {
            $r = self::summary($c);
            $seen[$c['policy']->arrives]++;
            $seen[$c['policy']->unused]++;
            $seen['ceiling'] += $c['policy']->maxBalanceHundredths !== null ? 1 : 0;
            $seen['expiry'] += $c['policy']->carryExpiryMonths !== null ? 1 : 0;
            $seen['exit'] += $c['exit'] !== null ? 1 : 0;
            $seen['eligibility'] += $c['policy']->eligibilityAfterMonths > 0 ? 1 : 0;
            $seen['debt'] += $r['balance'] < 0 ? 1 : 0;
            $seen['carried'] += $r['carried_in'] > 0 ? 1 : 0;
            $seen['before_join'] += $c['asOf'] < $c['join'] ? 1 : 0;
            $seen['expired'] += $r['expired_so_far'] > 0 ? 1 : 0;
        }
        foreach ($seen as $what => $count) {
            $this->assertGreaterThanOrEqual($what === 'before_join' ? 3 : 8, $count, "the random cases hold too few examples of '$what' ($count): the properties below would be checked on almost nothing");
        }
    }

    public function test_computing_twice_gives_the_same_answer(): void
    {
        foreach (self::cases() as $i => $c) {
            $this->assertSame(self::summary($c), self::summary($c), "case $i");
        }
    }

    public function test_the_balance_is_carried_in_plus_entitlement_minus_expired_minus_used(): void
    {
        foreach (self::cases() as $i => $c) {
            $r = self::summary($c);
            $this->assertSame($r['carried_in'] + $r['entitlement_to_date'] - $r['expired_so_far'] - $r['used'], $r['balance'], "case $i");
            $this->assertSame(array_sum(array_column($r['grant_events'], 'hundredths')), $r['entitlement_to_date'], "case $i grants add up");
            $this->assertSame(array_sum(array_column($r['expire_events'], 'hundredths')), $r['expired_so_far'], "case $i expiries add up");
        }
    }

    public function test_used_is_the_usage_of_the_leave_year_up_to_as_of(): void
    {
        foreach (self::cases() as $i => $c) {
            $r = self::summary($c);
            $expected = 0;
            foreach ($c['usage'] as $u) {
                if ($u['date'] >= $r['cycle_start'] && $u['date'] <= $c['asOf'] && $u['date'] >= $c['join']) {
                    $expected += $u['hundredths'];
                }
            }
            $this->assertSame($expected, $r['used'], "case $i");
            $bounds = LeaveCycle::bounds($c['fy'], $c['asOf']);
            $this->assertSame($bounds['start'], $r['cycle_start'], "case $i");
            $this->assertSame($bounds['end'], $r['cycle_end'], "case $i");
        }
    }

    public function test_events_are_chronological_positive_and_inside_the_leave_year(): void
    {
        foreach (self::cases() as $i => $c) {
            $r = self::summary($c);
            foreach (['grant_events', 'expire_events'] as $list) {
                $previous = '';
                foreach ($r[$list] as $event) {
                    $this->assertGreaterThan(0, $event['hundredths'], "case $i $list");
                    $this->assertGreaterThanOrEqual($r['cycle_start'], $event['date'], "case $i $list");
                    $this->assertLessThanOrEqual(min($c['asOf'], $r['cycle_end']), $event['date'], "case $i $list");
                    $this->assertGreaterThanOrEqual($previous, $event['date'], "case $i $list is in date order");
                    $previous = $event['date'];
                }
            }
            foreach ($r['expire_events'] as $event) {
                $this->assertContains($event['reason'], ['carry_expiry', 'cycle_end'], "case $i");
            }
            if ($c['exit'] !== null) {
                foreach ($r['grant_events'] as $event) {
                    $this->assertLessThan($c['exit'], $event['date'], "case $i: nothing is granted on or after the exit date");
                }
            }
        }
    }

    public function test_when_unused_days_expire_nothing_is_carried_forward(): void
    {
        $checked = 0;
        foreach (self::cases() as $i => $c) {
            if ($c['policy']->unused !== 'expire') {
                continue;
            }
            $checked++;
            // with usage there can be a debt (carried_in below zero), never a positive carry
            $this->assertLessThanOrEqual(0, self::summary($c)['carried_in'], "case $i");

            // with no leave taken there is nothing to owe either: nothing at all is carried, and no carried day can expire
            $untouched = self::summary(['usage' => []] + $c);
            $this->assertSame(0, $untouched['carried_in'], "case $i without usage");
            foreach ($untouched['expire_events'] as $event) {
                $this->assertSame('cycle_end', $event['reason'], "case $i: carried days cannot expire when none are carried");
            }
        }
        $this->assertGreaterThan(50, $checked);
    }

    public function test_the_balance_ceiling_is_never_exceeded_right_after_a_grant(): void
    {
        $checked = 0;
        foreach (self::cases() as $i => $c) {
            $ceiling = $c['policy']->maxBalanceHundredths;
            if ($ceiling === null) {
                continue;
            }
            foreach (self::summary($c)['grant_events'] as $event) {
                // the engine's own answer on the grant day, with no leave taken that day or later: what is left after the grant, before the day's usage and end-of-day rules
                $onTheDay = LeaveAccrual::compute(
                    $c['policy'],
                    $c['join'],
                    $c['exit'],
                    array_values(array_filter($c['usage'], static fn (array $u): bool => $u['date'] < $event['date'])),
                    $event['date'],
                    $c['fy'],
                );
                $lostLaterThatDay = 0;
                foreach ($onTheDay['expire_events'] as $expired) {
                    if ($expired['date'] === $event['date']) {
                        $lostLaterThatDay += $expired['hundredths'];
                    }
                }
                $this->assertLessThanOrEqual($ceiling, $onTheDay['balance'] + $lostLaterThatDay, "case $i, grant of {$event['hundredths']} on {$event['date']}");
                $checked++;
            }
        }
        $this->assertGreaterThan(300, $checked);
    }

    public function test_a_ceiling_of_zero_grants_nothing(): void
    {
        $policy = new AccrualPolicy('monthly', 200, 'none', 'keep_adding', 0, 0, null, 'block', 0, 0, true);
        $r = LeaveAccrual::compute($policy, '2025-04-01', null, [], '2026-09-15', 4);

        $this->assertSame([], $r['grant_events']);
        $this->assertSame(0, $r['balance']);
    }

    public function test_the_fast_computation_equals_a_day_by_day_walk_of_the_calendar(): void
    {
        foreach (self::cases() as $i => $c) {
            $this->assertSame(self::walkEveryDay($c), self::summary($c), "case $i: " . json_encode([
                'policy' => $c['policy'], 'join' => $c['join'], 'exit' => $c['exit'], 'as_of' => $c['asOf'], 'fy' => $c['fy'], 'usage' => $c['usage'],
            ]));
        }
    }

    public function test_usage_dated_before_the_join_date_is_refused(): void
    {
        $policy = new AccrualPolicy('yearly', 2100, 'none', 'expire', 0, null, null, 'block', 0, 0, true);

        $this->expectException(InvalidArgumentException::class);
        LeaveAccrual::compute($policy, '2026-06-10', null, [['date' => '2026-06-09', 'hundredths' => 100]], '2026-09-15', 4);
    }

    public function test_an_exit_on_or_before_the_join_date_is_refused(): void
    {
        $policy = new AccrualPolicy('yearly', 2100, 'none', 'expire', 0, null, null, 'block', 0, 0, true);

        $this->expectException(InvalidArgumentException::class);
        LeaveAccrual::compute($policy, '2026-06-10', '2026-06-10', [], '2026-09-15', 4);
    }

    public function test_bad_usage_is_refused(): void
    {
        $policy = new AccrualPolicy('yearly', 2100, 'none', 'expire', 0, null, null, 'block', 0, 0, true);

        foreach ([
            [['date' => '2026-07-01', 'hundredths' => -100]],
            [['date' => '2026-07-01', 'hundredths' => 1.5]],
            [['date' => '2026-07-01', 'hundredths' => '100']],
            [['date' => 'yesterday', 'hundredths' => 100]],
            [['hundredths' => 100]],
        ] as $usage) {
            try {
                LeaveAccrual::compute($policy, '2026-06-10', null, $usage, '2026-09-15', 4);
                $this->fail('bad usage was accepted: ' . json_encode($usage));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_usage_on_one_day_is_added_up_and_usage_after_as_of_is_ignored(): void
    {
        $policy = new AccrualPolicy('yearly', 2100, 'none', 'expire', 0, null, null, 'block', 0, 0, true);
        $usage = [
            ['date' => '2026-07-01', 'hundredths' => 100],
            ['date' => '2026-07-01', 'hundredths' => 50],
            ['date' => '2026-12-25', 'hundredths' => 900],   // after as_of
        ];

        $r = LeaveAccrual::compute($policy, '2025-04-01', null, $usage, '2026-09-15', 4);

        $this->assertSame(150, $r['used']);
        $this->assertSame(1950, $r['balance']);
    }

    public function test_a_fifteen_year_employee_is_computed_in_milliseconds(): void
    {
        $policy = new AccrualPolicy('monthly', 200, 'by_day', 'carry_cap', 1000, 3000, 3, 'unpaid_extra', 0, 6, true);
        $usage = [];
        for ($i = 0; $i < 300; $i++) {
            $usage[] = ['date' => LeaveCycle::addDays('2011-07-01', $i * 18), 'hundredths' => 100];
        }
        LeaveAccrual::compute($policy, '2011-06-10', null, $usage, '2026-12-21', 4);   // warm up the opcode cache

        $runs = 20;
        $start = hrtime(true);
        for ($i = 0; $i < $runs; $i++) {
            $r = LeaveAccrual::compute($policy, '2011-06-10', null, $usage, '2026-12-21', 4);
        }
        $milliseconds = (hrtime(true) - $start) / 1e6 / $runs;

        $this->assertSame('2026-04-01', $r['cycle_start']);
        $this->assertLessThan(25.0, $milliseconds, sprintf('one 15-year computation took %.2f ms', $milliseconds));
    }

    // ── a policy TIMELINE: a change never rewrites history ───────────────────────────────────────────────────────────────────────────

    private static function policy(string $arrives, int $amount, string $unused = 'expire', int $cap = 0, ?int $max = null, ?int $expiryMonths = null, int $eligibility = 0, string $joiner = 'none'): AccrualPolicy
    {
        return new AccrualPolicy($arrives, $amount, $joiner, $unused, $cap, $max, $expiryMonths, 'block', 0, $eligibility, true);
    }

    /**
     * @param  list<array{from: string, policy: AccrualPolicy}>  $timeline
     * @return array<string, mixed>
     */
    private static function at(array|AccrualPolicy $timeline, string $asOf, string $join = '2020-01-01', array $usage = [], ?array $start = null): array
    {
        return LeaveAccrual::compute($timeline, $join, null, $usage, $asOf, 4, $start);
    }

    public function test_a_change_in_the_middle_of_a_year_leaves_what_was_already_granted_as_it_was(): void
    {
        // 2 days every month, then 3 days from 1 Oct 2026. Joined 1 Apr 2025, nothing is ever lost (keep adding, no ceiling).
        $two = self::policy('monthly', 200, 'keep_adding');
        $three = self::policy('monthly', 300, 'keep_adding');
        $timeline = [['from' => '2025-04-01', 'policy' => $two], ['from' => '2026-10-01', 'policy' => $three]];

        $before = self::at($timeline, '2026-09-30', '2025-04-01');
        $this->assertSame(self::at($two, '2026-09-30', '2025-04-01'), $before, 'the day before the change nothing differs from the old policy alone');
        $this->assertSame(2400, $before['carried_in'], 'the first year: 12 x 2 days carried in full');
        $this->assertSame(1200, $before['entitlement_to_date'], 'Apr..Sep 2026: 6 x 2 days');
        $this->assertSame(3600, $before['balance']);

        $after = self::at($timeline, '2026-12-15', '2025-04-01');
        $this->assertSame(1200 + 900, $after['entitlement_to_date'], 'six grants of 2 (before) and three of 3 (1 Oct, 1 Nov, 1 Dec)');
        $this->assertSame(2400 + 2100, $after['balance']);
        $this->assertSame([['2026-04-01', 200], ['2026-05-01', 200], ['2026-06-01', 200], ['2026-07-01', 200], ['2026-08-01', 200], ['2026-09-01', 200], ['2026-10-01', 300], ['2026-11-01', 300], ['2026-12-01', 300]], array_map(static fn (array $g): array => [$g['date'], $g['hundredths']], $after['grant_events']));
    }

    public function test_changing_from_yearly_to_monthly_grants_monthly_from_the_first_1st_on_or_after_the_change(): void
    {
        $yearly = self::policy('yearly', 2100);
        $monthly = self::policy('monthly', 200);
        $grants = static fn (array $r): array => array_map(static fn (array $g): array => [$g['date'], $g['hundredths']], $r['grant_events']);

        // effective on a 1st: that 1st is already a monthly grant
        $onTheFirst = self::at([['from' => '2020-01-01', 'policy' => $yearly], ['from' => '2026-10-01', 'policy' => $monthly]], '2026-12-15');
        $this->assertSame([['2026-04-01', 2100], ['2026-10-01', 200], ['2026-11-01', 200], ['2026-12-01', 200]], $grants($onTheFirst));
        $this->assertSame(2700, $onTheFirst['balance']);

        // effective in the middle of a month: the first monthly grant is the next 1st, nothing is made up
        $midMonth = self::at([['from' => '2020-01-01', 'policy' => $yearly], ['from' => '2026-10-15', 'policy' => $monthly]], '2026-12-15');
        $this->assertSame([['2026-04-01', 2100], ['2026-11-01', 200], ['2026-12-01', 200]], $grants($midMonth));
        $this->assertSame(2500, $midMonth['balance']);

        // the day before the change is the old policy exactly
        $this->assertSame(self::at($yearly, '2026-10-14'), self::at([['from' => '2020-01-01', 'policy' => $yearly], ['from' => '2026-10-15', 'policy' => $monthly]], '2026-10-14'));
    }

    public function test_changing_from_monthly_to_yearly_grants_nothing_until_the_next_year_starts(): void
    {
        $monthly = self::policy('monthly', 200);
        $yearly = self::policy('yearly', 2400);
        $timeline = [['from' => '2020-01-01', 'policy' => $monthly], ['from' => '2026-10-01', 'policy' => $yearly]];

        $mid = self::at($timeline, '2027-02-20');
        $this->assertSame(1200, $mid['entitlement_to_date'], 'Apr..Sep 2026 were monthly; 1 Oct, 1 Nov ... 1 Feb are no longer grant days');
        $this->assertSame(1200, $mid['balance']);

        $next = self::at($timeline, '2027-04-10');
        $this->assertSame(2400, $next['entitlement_to_date'], 'the yearly grant on 1 Apr 2027');
        $this->assertSame(0, $next['carried_in'], 'the year-end rule on 31 Mar 2027 is the yearly policy\'s: expire');
        $this->assertSame(2400, $next['balance']);
    }

    public function test_the_year_end_rule_uses_the_policy_in_force_on_the_last_day(): void
    {
        $expire = self::policy('yearly', 2100);
        $carry = self::policy('yearly', 2100, 'carry_cap', 500);
        $usage = [['date' => '2026-07-01', 'hundredths' => 300]];

        // the carry policy starts 1 Jan 2027, before the year ends on 31 Mar 2027: its rule decides
        $timeline = [['from' => '2020-01-01', 'policy' => $expire], ['from' => '2027-01-01', 'policy' => $carry]];
        $r = self::at($timeline, '2027-03-31', usage: $usage);
        $this->assertSame([['date' => '2027-03-31', 'hundredths' => 1300, 'reason' => 'cycle_end']], $r['expire_events'], '2100 - 300 = 1800; 500 carry, 1300 expire');
        $this->assertSame(500, $r['balance']);
        $this->assertSame(500, self::at($timeline, '2027-04-01', usage: $usage)['carried_in']);

        // the same carry policy starting the day after the year end (1 Apr 2027) does NOT save the days: the rule on 31 Mar was "expire"
        $later = [['from' => '2020-01-01', 'policy' => $expire], ['from' => '2027-04-01', 'policy' => $carry]];
        $this->assertSame(0, self::at($later, '2027-04-01', usage: $usage)['carried_in']);
        $this->assertSame([['date' => '2027-03-31', 'hundredths' => 1800, 'reason' => 'cycle_end']], self::at($later, '2027-03-31', usage: $usage)['expire_events']);
    }

    public function test_carried_days_expire_after_the_months_of_the_policy_in_force_on_the_day_they_are_carried_in(): void
    {
        $threeMonths = self::policy('yearly', 2100, 'carry_cap', 500, null, 3);
        $oneMonth = self::policy('yearly', 2100, 'carry_cap', 500, null, 1);

        // the one-month policy is in force on 1 Apr 2027, the day the 500 days are carried in: they expire on 30 Apr, not 30 Jun
        $onTheDay = [['from' => '2020-01-01', 'policy' => $threeMonths], ['from' => '2027-04-01', 'policy' => $oneMonth]];
        $r = self::at($onTheDay, '2027-04-30');
        $this->assertSame([['date' => '2027-04-30', 'hundredths' => 500, 'reason' => 'carry_expiry']], $r['expire_events']);
        $this->assertSame([], self::at($onTheDay, '2027-04-29')['expire_events']);

        // one day later: the three-month policy was in force when they were carried in, so they last to 30 Jun
        $oneDayLater = [['from' => '2020-01-01', 'policy' => $threeMonths], ['from' => '2027-04-02', 'policy' => $oneMonth]];
        $this->assertSame([], self::at($oneDayLater, '2027-04-30')['expire_events']);
        $this->assertSame([['date' => '2027-06-30', 'hundredths' => 500, 'reason' => 'carry_expiry']], self::at($oneDayLater, '2027-06-30')['expire_events']);
    }

    public function test_a_timeline_that_starts_after_the_join_date_uses_its_first_policy_for_the_earlier_days(): void
    {
        $policy = self::policy('monthly', 200, 'keep_adding');

        $this->assertSame(self::at($policy, '2026-09-15', '2025-04-01'), self::at([['from' => '2030-01-01', 'policy' => $policy]], '2026-09-15', '2025-04-01'));
    }

    public function test_a_timeline_must_be_a_non_empty_list_in_strictly_increasing_date_order(): void
    {
        $p = self::policy('yearly', 2100);
        $bad = [
            'empty' => [],
            'out of order' => [['from' => '2026-10-01', 'policy' => $p], ['from' => '2026-04-01', 'policy' => $p]],
            'the same date twice' => [['from' => '2026-04-01', 'policy' => $p], ['from' => '2026-04-01', 'policy' => $p]],
            'no policy' => [['from' => '2026-04-01']],
            'not a policy' => [['from' => '2026-04-01', 'policy' => 'yearly']],
            'bad date' => [['from' => 'April', 'policy' => $p]],
            'not a list' => ['a' => ['from' => '2026-04-01', 'policy' => $p]],
        ];
        foreach ($bad as $label => $timeline) {
            try {
                self::at($timeline, '2026-09-15');
                $this->fail("a timeline that is $label was accepted");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return array{policy: AccrualPolicy, join: string, exit: ?string, usage: list<array{date: string, hundredths: int}>, asOf: string, fy: int} */
    private static function randomTwoPolicyCase(): array
    {
        $c = self::randomCase();
        $c['policy2'] = self::randomPolicy();
        $c['change'] = LeaveCycle::addDays($c['join'], mt_rand(1, 1500));

        return $c;
    }

    public function test_history_is_unchanged_by_a_later_policy_change(): void
    {
        mt_srand(self::SEED + 1);
        $compared = 0;
        for ($i = 0; $i < 200; $i++) {
            $c = self::randomTwoPolicyCase();
            $x = $c['change'];
            $timeline = [['from' => $c['join'], 'policy' => $c['policy']], ['from' => $x, 'policy' => $c['policy2']]];
            // the first policy and the join date are the same; the second begins on X
            $dates = [LeaveCycle::addDays($x, -1), $c['join'], LeaveCycle::addDays($c['join'], mt_rand(0, LeaveCycle::daysBetween($c['join'], $x) - 1)), LeaveCycle::addDays($x, -mt_rand(1, 400))];
            foreach ($dates as $d) {
                if ($d < '1900-01-01' || $d >= $x) {
                    continue;
                }
                $alone = LeaveAccrual::compute($c['policy'], $c['join'], $c['exit'], $c['usage'], $d, $c['fy']);
                $changed = LeaveAccrual::compute($timeline, $c['join'], $c['exit'], $c['usage'], $d, $c['fy']);
                $this->assertSame($alone, $changed, "case $i, as of $d (before the change on $x)");
                $compared++;
            }

            // and with an engine start before the change
            $start = ['date' => LeaveCycle::addDays($c['join'], mt_rand(0, max(0, LeaveCycle::daysBetween($c['join'], $x) - 1))), 'opening_hundredths' => mt_rand(-200, 3000)];
            $d = LeaveCycle::addDays($x, -1);
            $this->assertSame(
                LeaveAccrual::compute($c['policy'], $c['join'], $c['exit'], $c['usage'], $d, $c['fy'], $start),
                LeaveAccrual::compute($timeline, $c['join'], $c['exit'], $c['usage'], $d, $c['fy'], $start),
                "case $i with an engine start, as of $d",
            );
        }
        $this->assertGreaterThan(500, $compared);
    }

    public function test_a_timeline_whose_second_entry_equals_the_first_gives_the_single_policy_answer(): void
    {
        mt_srand(self::SEED + 2);
        for ($i = 0; $i < 200; $i++) {
            $c = self::randomCase();
            $change = LeaveCycle::addDays($c['join'], mt_rand(1, 1500));
            $timeline = [['from' => $c['join'], 'policy' => $c['policy']], ['from' => $change, 'policy' => $c['policy']]];

            $this->assertSame(self::summary($c), LeaveAccrual::compute($timeline, $c['join'], $c['exit'], $c['usage'], $c['asOf'], $c['fy']), "case $i");
            $this->assertSame(
                self::summary($c),
                LeaveAccrual::compute([['from' => $c['join'], 'policy' => $c['policy']]], $c['join'], $c['exit'], $c['usage'], $c['asOf'], $c['fy']),
                "case $i: a timeline of one entry is the single policy",
            );
        }
    }

    /** @return list<array<string, mixed>> random cases with a timeline of 1 to 3 policies and, half the time, an engine start */
    private static function timelineAndStartCases(): array
    {
        mt_srand(self::SEED + 3);
        $cases = [];
        for ($i = 0; $i < self::RUNS; $i++) {
            $c = self::randomCase();
            $timeline = [['from' => mt_rand(0, 3) === 0 ? LeaveCycle::addDays($c['join'], mt_rand(0, 60)) : $c['join'], 'policy' => $c['policy']]];
            $from = $timeline[0]['from'];
            for ($k = mt_rand(0, 2); $k > 0; $k--) {
                $from = LeaveCycle::addDays($from, mt_rand(1, 500));
                $timeline[] = ['from' => $from, 'policy' => self::randomPolicy()];
            }
            $c['policy'] = $timeline;
            if (mt_rand(0, 1) === 1) {
                $c['start'] = ['date' => LeaveCycle::addDays($c['join'], mt_rand(0, 1200)), 'opening_hundredths' => mt_rand(-300, 3000)];
            }
            $cases[] = $c;
        }

        return $cases;
    }

    public function test_a_timeline_and_an_engine_start_equal_a_day_by_day_walk_of_the_calendar(): void
    {
        $withStart = 0;
        $withChange = 0;
        foreach (self::timelineAndStartCases() as $i => $c) {
            $this->assertSame(self::walkEveryDay($c), LeaveAccrual::compute($c['policy'], $c['join'], $c['exit'], $c['usage'], $c['asOf'], $c['fy'], $c['start'] ?? null), "case $i: " . json_encode([
                'timeline' => $c['policy'], 'join' => $c['join'], 'exit' => $c['exit'], 'as_of' => $c['asOf'], 'fy' => $c['fy'], 'start' => $c['start'] ?? null, 'usage' => $c['usage'],
            ]));
            $withStart += isset($c['start']) ? 1 : 0;
            $withChange += count($c['policy']) > 1 ? 1 : 0;
        }
        $this->assertGreaterThan(100, $withStart);
        $this->assertGreaterThan(100, $withChange);
    }

    // ── an engine start with an opening balance ──────────────────────────────────────────────────────────────────────────────────────

    public function test_the_balance_on_the_start_date_is_the_opening_balance(): void
    {
        mt_srand(self::SEED + 4);
        $checked = 0;
        for ($i = 0; $i < 200; $i++) {
            $c = self::randomCase();
            $startDate = LeaveCycle::addDays($c['join'], mt_rand(0, 1500));
            $opening = mt_rand(-300, 3000);
            $usage = array_values(array_filter($c['usage'], static fn (array $u): bool => $u['date'] !== $startDate));   // no leave on the start day itself

            $r = LeaveAccrual::compute($c['policy'], $c['join'], $c['exit'], $usage, $startDate, $c['fy'], ['date' => $startDate, 'opening_hundredths' => $opening]);

            $this->assertSame($opening, $r['opening'], "case $i");
            $this->assertSame([], $r['grant_events'], "case $i: no grant on the start date, even when it is a 1st");
            $this->assertSame(0, $r['entitlement_to_date'], "case $i");
            $this->assertSame(0, $r['carried_in'], "case $i: the opening is this year's days, not carried-in days");
            $this->assertSame(0, $r['used'], "case $i");
            // the start day may also be the last day of the leave year, when the year-end rule runs on the opening at once
            $this->assertSame($opening, $r['balance'] + $r['expired_so_far'], "case $i");
            if ($startDate !== $r['cycle_end']) {
                $this->assertSame($opening, $r['balance'], "case $i: the balance on the start date IS the opening");
                $checked++;
            }
        }
        $this->assertGreaterThan(190, $checked);
    }

    public function test_with_a_start_the_identity_includes_the_opening_and_nothing_before_the_start_counts(): void
    {
        mt_srand(self::SEED + 5);
        foreach (self::timelineAndStartCases() as $i => $c) {
            if (! isset($c['start'])) {
                continue;
            }
            $r = LeaveAccrual::compute($c['policy'], $c['join'], $c['exit'], $c['usage'], $c['asOf'], $c['fy'], $c['start']);
            $this->assertSame($r['carried_in'] + $r['opening'] + $r['entitlement_to_date'] - $r['expired_so_far'] - $r['used'], $r['balance'], "case $i");
            foreach ($r['grant_events'] as $g) {
                $this->assertGreaterThan($c['start']['date'], $g['date'], "case $i: nothing is granted on or before the start date");
            }
            // the same engine with leave before the start removed gives the same answer: that leave is ignored
            $trimmed = array_values(array_filter($c['usage'], static fn (array $u): bool => $u['date'] >= $c['start']['date']));
            $this->assertSame($r, LeaveAccrual::compute($c['policy'], $c['join'], $c['exit'], $trimmed, $c['asOf'], $c['fy'], $c['start']), "case $i");
        }
    }

    public function test_a_start_before_the_join_date_or_without_a_whole_opening_is_refused(): void
    {
        $p = self::policy('yearly', 2100);
        foreach ([
            ['date' => '2026-06-09', 'opening_hundredths' => 100],   // before the join date
            ['date' => '2026-06-10', 'opening_hundredths' => 1.5],
            ['date' => '2026-06-10', 'opening_hundredths' => '100'],
            ['date' => '2026-06-10'],
            ['date' => 'soon', 'opening_hundredths' => 100],
            ['opening_hundredths' => 100],
        ] as $start) {
            try {
                LeaveAccrual::compute($p, '2026-06-10', null, [], '2026-09-15', 4, $start);
                $this->fail('a bad start was accepted: ' . json_encode($start));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        // a start on the join date itself is fine
        $this->assertSame(100, LeaveAccrual::compute($p, '2026-06-10', null, [], '2026-09-15', 4, ['date' => '2026-06-10', 'opening_hundredths' => 100])['balance']);
    }

    public function test_without_a_start_the_result_has_exactly_the_oracle_keys(): void
    {
        $r = LeaveAccrual::compute(self::policy('yearly', 2100), '2026-06-10', null, [], '2026-09-15', 4);

        $this->assertSame(['cycle_start', 'cycle_end', 'entitlement_to_date', 'carried_in', 'expired_so_far', 'used', 'balance', 'grant_events', 'expire_events'], array_keys($r));
        $this->assertSame('opening', array_key_last(LeaveAccrual::compute(self::policy('yearly', 2100), '2026-06-10', null, [], '2026-09-15', 4, ['date' => '2026-07-01', 'opening_hundredths' => 100])));
    }

    // ── the slow, obviously-right walk ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The specification, one calendar day at a time (the Python oracle's method, written again here so that the fast implementation is compared with something that shares none of its
     * period logic), extended with a policy timeline and an engine start. Only the calendar helpers of `LeaveCycle` (themselves tested against PHP's calendar and the oracle) are shared.
     *
     * @param  array{policy: AccrualPolicy|list<array{from: string, policy: AccrualPolicy}>, join: string, exit: ?string, usage: list<array{date: string, hundredths: int}>, asOf: string, fy: int, start?: ?array{date: string, opening_hundredths: int}}  $c
     * @return array<string, mixed>
     */
    private static function walkEveryDay(array $c): array
    {
        $join = $c['join'];
        $exit = $c['exit'];
        $asOf = $c['asOf'];
        $fy = $c['fy'];
        $start = $c['start'] ?? null;
        $timeline = $c['policy'] instanceof AccrualPolicy ? [['from' => $join, 'policy' => $c['policy']]] : $c['policy'];
        $policyAt = static function (string $day) use ($timeline): AccrualPolicy {
            $found = $timeline[0]['policy'];
            foreach ($timeline as $entry) {
                if ($entry['from'] <= $day) {
                    $found = $entry['policy'];
                }
            }

            return $found;
        };

        $byDate = [];
        foreach ($c['usage'] as $u) {
            $byDate[$u['date']] = ($byDate[$u['date']] ?? 0) + $u['hundredths'];
        }

        $begin = $start['date'] ?? $join;
        $cs = LeaveCycle::bounds($fy, $asOf)['start'];
        $ce = LeaveCycle::bounds($fy, $asOf)['end'];
        if ($asOf < $begin) {
            $zero = ['cycle_start' => $cs, 'cycle_end' => $ce, 'entitlement_to_date' => 0, 'carried_in' => 0, 'expired_so_far' => 0, 'used' => 0, 'balance' => 0, 'grant_events' => [], 'expire_events' => []];

            return $start === null ? $zero : $zero + ['opening' => 0];
        }

        $carried = 0;
        $fresh = $start === null ? 0 : max($start['opening_hundredths'], 0);
        $debt = $start === null ? 0 : max(-$start['opening_hundredths'], 0);
        $carriedExpiry = null;
        $grants = [];
        $expires = [];
        $carriedIn = [LeaveCycle::bounds($fy, $begin)['start'] => 0];

        $ts = gmmktime(0, 0, 0, (int) substr($begin, 5, 2), (int) substr($begin, 8, 2), (int) substr($begin, 0, 4));
        $day = $begin;
        $bounds = LeaveCycle::bounds($fy, $day);
        while ($day <= $asOf) {
            if ($day > $bounds['end']) {
                $bounds = LeaveCycle::bounds($fy, $day);
            }
            $p = $policyAt($day);

            // 1. a grant falls due (never on or before an engine start date)
            $due = null;
            if ($start === null || $day > $start['date']) {
                if ($day === $join) {
                    $due = self::walkFirstGrant($p, $join, $bounds['start'], $bounds['end']);
                } elseif ($p->arrives === 'yearly') {
                    $due = $day === $bounds['start'] ? $p->amountHundredths : null;
                } else {
                    $due = substr($day, 8, 2) === '01' ? $p->amountHundredths : null;
                }
            }
            if ($due !== null && ($exit === null || $day < $exit) && LeaveCycle::monthsCompleted($join, $day) >= $p->eligibilityAfterMonths) {
                $granted = $p->maxBalanceHundredths === null ? $due : min($due, max(0, $p->maxBalanceHundredths - ($carried + $fresh - $debt)));
                if ($granted > 0) {
                    $net = $fresh - $debt + $granted;
                    $fresh = $net >= 0 ? $net : 0;
                    $debt = $net >= 0 ? 0 : -$net;
                    $grants[] = ['date' => $day, 'hundredths' => $granted];
                }
            }

            // 2. usage, oldest days first
            if (isset($byDate[$day])) {
                $need = $byDate[$day];
                $take = min($carried, $need);
                $carried -= $take;
                $need -= $take;
                $take = min($fresh, $need);
                $fresh -= $take;
                $need -= $take;
                $debt += $need;
            }

            // 3. end of day
            if ($carriedExpiry === $day) {
                if ($carried > 0) {
                    $expires[] = ['date' => $day, 'hundredths' => $carried, 'reason' => 'carry_expiry'];
                }
                $carried = 0;
                $carriedExpiry = null;
            }
            if ($day === $bounds['end']) {
                $total = $carried + $fresh - $debt;
                if ($total <= 0) {
                    $carry = $total;
                } elseif ($p->unused === 'expire') {
                    $carry = 0;
                } elseif ($p->unused === 'carry_cap') {
                    $carry = min($total, $p->carryCapHundredths);
                } else {
                    $carry = $total;
                }
                if ($total - $carry > 0) {
                    $expires[] = ['date' => $day, 'hundredths' => $total - $carry, 'reason' => 'cycle_end'];
                }
                $carried = max($carry, 0);
                $debt = max(-$carry, 0);
                $fresh = 0;
                $carriedExpiry = null;
                $next = gmdate('Y-m-d', $ts + 86400);
                $carriedIn[$next] = $carry;
                $months = $policyAt($next)->carryExpiryMonths;
                if ($carried > 0 && $months) {
                    $carriedExpiry = gmdate('Y-m-d', strtotime(LeaveCycle::addMonths($next, $months) . ' UTC') - 86400);
                }
            }

            $ts += 86400;
            $day = gmdate('Y-m-d', $ts);
        }

        $grantEvents = array_values(array_filter($grants, static fn (array $g): bool => $g['date'] >= $cs && $g['date'] <= $asOf));
        $expireEvents = array_values(array_filter($expires, static fn (array $e): bool => $e['date'] >= $cs && $e['date'] <= $asOf));
        $used = 0;
        foreach ($byDate as $date => $h) {
            if ($date >= $cs && $date >= $begin && $date <= $asOf) {
                $used += $h;
            }
        }

        $result = [
            'cycle_start' => $cs,
            'cycle_end' => $ce,
            'entitlement_to_date' => array_sum(array_column($grantEvents, 'hundredths')),
            'carried_in' => $carriedIn[$cs] ?? 0,
            'expired_so_far' => array_sum(array_column($expireEvents, 'hundredths')),
            'used' => $used,
            'balance' => $carried + $fresh - $debt,
            'grant_events' => $grantEvents,
            'expire_events' => $expireEvents,
        ];

        return $start === null ? $result : $result + ['opening' => $cs === LeaveCycle::bounds($fy, $begin)['start'] ? $start['opening_hundredths'] : 0];
    }

    private static function walkFirstGrant(AccrualPolicy $p, string $join, string $cycleStart, string $cycleEnd): int
    {
        $half = static fn (int $amount, int $num, int $den): int => intdiv(2 * $amount * $num + $den, 2 * $den);
        $amount = $p->amountHundredths;

        if ($p->arrives === 'yearly') {
            if ($join === $cycleStart || $p->joinerProration === 'none') {
                return $amount;
            }
            if ($p->joinerProration === 'by_month') {
                $months = ((int) substr($cycleEnd, 0, 4) * 12 + (int) substr($cycleEnd, 5, 2)) - ((int) substr($join, 0, 4) * 12 + (int) substr($join, 5, 2)) + 1;

                return $half($amount, $months, 12);
            }

            return $half($amount, LeaveCycle::daysBetween($join, $cycleEnd) + 1, LeaveCycle::daysBetween($cycleStart, $cycleEnd) + 1);
        }

        $joinDay = (int) substr($join, 8, 2);
        if ($joinDay === 1 || $p->joinerProration === 'none') {
            return $amount;
        }
        $dim = LeaveCycle::daysInMonth((int) substr($join, 0, 4), (int) substr($join, 5, 2));

        return $half($amount, $dim - $joinDay + 1, $dim);
    }
}
