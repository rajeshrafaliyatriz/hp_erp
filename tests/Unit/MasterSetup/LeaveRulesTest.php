<?php

namespace Tests\Unit\MasterSetup;

use App\Services\Leave\Policy\AccrualPolicy;
use App\Services\Leave\Policy\LeaveRules;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rules of an application (`LeaveRules::checkApplication`), every branch and both sides of every boundary, and how a request is paid when the days run out
 * (`LeaveRules::splitForRequest`, beyond the 13 oracle cases). "Today" is Tuesday 15 September 2026 throughout.
 */
class LeaveRulesTest extends TestCase
{
    private const TODAY = '2026-09-15';

    /**
     * @param  array<string, mixed>  $rules
     * @return list<string>
     */
    private function check(array $rules, string $from = '2026-09-25', ?string $to = null, int $request = 100, bool $half = false, string $today = self::TODAY): array
    {
        return LeaveRules::checkApplication($rules, $from, $to ?? $from, $request, $half, $today);
    }

    // ── nothing to enforce ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_leave_type_with_no_limits_accepts_an_ordinary_application(): void
    {
        $this->assertSame([], $this->check([]));
        $this->assertSame([], $this->check(['min_days' => null, 'max_days' => null, 'notice_days' => 0, 'half_day' => true, 'backdate_days' => 0]));
        $this->assertSame([], $this->check(['min_days' => '', 'max_days' => '']), 'an empty box means no limit');
    }

    // ── shortest and longest ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_shortest_application(): void
    {
        $rules = ['min_days' => 2.0];

        $this->assertSame([], $this->check($rules, request: 200), 'exactly the minimum is allowed');
        $this->assertSame([], $this->check($rules, request: 201));
        $this->assertSame(['Each application for this leave must be for at least 2 days.'], $this->check($rules, request: 199));
        $this->assertSame(['Each application for this leave must be for at least 2 days.'], $this->check($rules, request: 100));
    }

    public function test_the_shortest_application_in_half_days_and_one_day(): void
    {
        $this->assertSame([], $this->check(['min_days' => 0.5], request: 50));
        $this->assertSame(['Each application for this leave must be for at least 0.5 days.'], $this->check(['min_days' => 0.5], request: 49));
        $this->assertSame(['Each application for this leave must be for at least 2.5 days.'], $this->check(['min_days' => 2.5], request: 249));
        $this->assertSame([], $this->check(['min_days' => 2.5], request: 250));
        $this->assertSame(['Each application for this leave must be for at least 1 day.'], $this->check(['min_days' => 1.0], request: 50), 'one day is "1 day", not "1 days"');
    }

    public function test_the_longest_application(): void
    {
        $rules = ['max_days' => 5.0];

        $this->assertSame([], $this->check($rules, request: 500), 'exactly the maximum is allowed');
        $this->assertSame([], $this->check($rules, request: 499));
        $this->assertSame(['Each application for this leave can be for at most 5 days.'], $this->check($rules, request: 501));
        $this->assertSame(['Each application for this leave can be for at most 5 days.'], $this->check($rules, request: 3000));
        $this->assertSame(['Each application for this leave can be for at most 1 day.'], $this->check(['max_days' => 1.0], request: 150));
        $this->assertSame(['Each application for this leave can be for at most 3.5 days.'], $this->check(['max_days' => 3.5], request: 351));
    }

    public function test_a_request_between_the_shortest_and_the_longest(): void
    {
        $rules = ['min_days' => 2.0, 'max_days' => 4.0];

        $this->assertSame(['Each application for this leave must be for at least 2 days.'], $this->check($rules, request: 150));
        $this->assertSame([], $this->check($rules, request: 300));
        $this->assertSame(['Each application for this leave can be for at most 4 days.'], $this->check($rules, request: 450));
    }

    // ── half days ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_half_days(): void
    {
        $this->assertSame(['Half days are not allowed for this leave.'], $this->check(['half_day' => false], request: 50, half: true));
        $this->assertSame([], $this->check(['half_day' => false], request: 100, half: false), 'a whole day is fine when half days are off');
        $this->assertSame([], $this->check(['half_day' => true], request: 50, half: true));
        $this->assertSame([], $this->check([], request: 50, half: true), 'half days are allowed unless a rule says otherwise');
    }

    // ── notice ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_notice_period(): void
    {
        $rules = ['notice_days' => 3];
        $message = ['This leave must be applied for at least 3 days ahead.'];

        $this->assertSame([], $this->check($rules, from: '2026-09-18'), 'exactly the notice (today + 3) is enough');
        $this->assertSame([], $this->check($rules, from: '2026-09-19'));
        $this->assertSame($message, $this->check($rules, from: '2026-09-17'), 'today + 2 is one day short');
        $this->assertSame($message, $this->check($rules, from: '2026-09-16'));
        $this->assertSame($message, $this->check($rules, from: self::TODAY), 'a leave that starts today has no notice');
    }

    public function test_a_notice_of_one_day_is_worded_in_the_singular(): void
    {
        $this->assertSame(['This leave must be applied for at least 1 day ahead.'], $this->check(['notice_days' => 1], from: self::TODAY));
        $this->assertSame([], $this->check(['notice_days' => 1], from: '2026-09-16'));
    }

    public function test_notice_counts_whole_calendar_days_across_a_month_and_a_leap_day(): void
    {
        $rules = ['notice_days' => 3];

        $this->assertSame([], $this->check($rules, from: '2027-01-02', today: '2026-12-30'), '30 Dec to 2 Jan is 3 days');
        $this->assertSame(['This leave must be applied for at least 3 days ahead.'], $this->check($rules, from: '2027-01-01', today: '2026-12-30'));
        $this->assertSame([], $this->check($rules, from: '2028-03-01', today: '2028-02-27'), '27 Feb to 1 Mar in a leap year is 3 days (29 Feb exists)');
        $this->assertSame(['This leave must be applied for at least 3 days ahead.'], $this->check($rules, from: '2027-03-01', today: '2027-02-27'), 'in a common year it is 2');
    }

    public function test_no_notice_means_today_is_fine(): void
    {
        $this->assertSame([], $this->check(['notice_days' => 0], from: self::TODAY));
    }

    // ── back-dating ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_day_that_has_passed_cannot_be_applied_for_when_back_dating_is_zero(): void
    {
        $message = ['This leave cannot be applied for a day that has already passed.'];

        $this->assertSame([], $this->check(['backdate_days' => 0], from: self::TODAY), 'today is not in the past');
        $this->assertSame($message, $this->check(['backdate_days' => 0], from: '2026-09-14'));
        $this->assertSame($message, $this->check([], from: '2026-09-14'), 'no rule at all = backdate 0');
        $this->assertSame($message, $this->check([], from: '2025-01-01'));
    }

    public function test_back_dating_by_up_to_n_days(): void
    {
        $rules = ['backdate_days' => 2];

        $this->assertSame([], $this->check($rules, from: '2026-09-14'), 'one day back');
        $this->assertSame([], $this->check($rules, from: '2026-09-13'), 'exactly the window (today - 2) is allowed');
        $this->assertSame(['This leave can only be applied for up to 2 days after it was taken.'], $this->check($rules, from: '2026-09-12'), 'one day beyond the window');
        $this->assertSame(['This leave can only be applied for up to 1 day after it was taken.'], $this->check(['backdate_days' => 1], from: '2026-09-13'));
        $this->assertSame([], $this->check(['backdate_days' => 1], from: '2026-09-14'));
    }

    public function test_a_back_dated_application_is_not_also_refused_for_short_notice(): void
    {
        // notice 3 + back-dating 5: someone applying for the day before yesterday has used the back-dating allowance; "3 days ahead" cannot also apply to them.
        $this->assertSame([], $this->check(['notice_days' => 3, 'backdate_days' => 5], from: '2026-09-13'));
        // beyond the window only the back-dating rule speaks
        $this->assertSame(
            ['This leave can only be applied for up to 1 day after it was taken.'],
            $this->check(['notice_days' => 3, 'backdate_days' => 1], from: '2026-09-13'),
        );
        $this->assertSame(
            ['This leave cannot be applied for a day that has already passed.'],
            $this->check(['notice_days' => 3, 'backdate_days' => 0], from: '2026-09-14'),
        );
    }

    public function test_back_dating_across_a_year_end(): void
    {
        $this->assertSame([], $this->check(['backdate_days' => 3], from: '2026-12-29', today: '2027-01-01'));
        $this->assertSame(['This leave can only be applied for up to 3 days after it was taken.'], $this->check(['backdate_days' => 3], from: '2026-12-28', today: '2027-01-01'));
    }

    // ── several problems, order, bad input ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_problem_is_listed_in_a_stable_order(): void
    {
        $problems = $this->check(['min_days' => 2.0, 'half_day' => false, 'notice_days' => 5], from: '2026-09-16', request: 50, half: true);

        $this->assertSame([
            'Each application for this leave must be for at least 2 days.',
            'Half days are not allowed for this leave.',
            'This leave must be applied for at least 5 days ahead.',
        ], $problems);
    }

    public function test_the_longest_and_a_past_date_together(): void
    {
        $this->assertSame([
            'Each application for this leave can be for at most 2 days.',
            'This leave cannot be applied for a day that has already passed.',
        ], $this->check(['max_days' => 2.0], from: '2026-09-01', request: 900));
    }

    #[DataProvider('badDates')]
    public function test_a_date_that_is_not_a_date_is_refused(string $from, string $to, string $today): void
    {
        $this->expectException(InvalidArgumentException::class);
        LeaveRules::checkApplication([], $from, $to, 100, false, $today);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> */
    public static function badDates(): iterable
    {
        yield 'bad from' => ['2026-02-30', '2026-09-25', self::TODAY];
        yield 'bad to' => ['2026-09-25', 'tomorrow', self::TODAY];
        yield 'bad today' => ['2026-09-25', '2026-09-25', '15/09/2026'];
    }

    // ── splitForRequest, beyond the oracle's 13 cases ────────────────────────────────────────────────────────────────────────────────

    private function policy(string $runsOut, int $negativeLimit = 0, bool $paid = true): AccrualPolicy
    {
        return new AccrualPolicy('yearly', 2100, 'none', 'expire', 0, null, null, $runsOut, $negativeLimit, 0, $paid);
    }

    public function test_a_zero_day_request_is_never_blocked_and_costs_nothing(): void
    {
        foreach (['block', 'unpaid_extra', 'allow_negative'] as $mode) {
            $this->assertSame(['paid_days' => 0, 'lop_days' => 0, 'blocked' => false], LeaveRules::splitForRequest($this->policy($mode, 100), 0, 0), $mode);
            $this->assertSame(['paid_days' => 0, 'lop_days' => 0, 'blocked' => false], LeaveRules::splitForRequest($this->policy($mode, 100), -50, 0), $mode . ' in debt');
        }
    }

    public function test_one_hundredth_over_the_balance(): void
    {
        $this->assertSame(['paid_days' => 0, 'lop_days' => 0, 'blocked' => true], LeaveRules::splitForRequest($this->policy('block'), 1800, 1801));
        $this->assertSame(['paid_days' => 1800, 'lop_days' => 1, 'blocked' => false], LeaveRules::splitForRequest($this->policy('unpaid_extra'), 1800, 1801));
        $this->assertSame(['paid_days' => 1801, 'lop_days' => 0, 'blocked' => false], LeaveRules::splitForRequest($this->policy('allow_negative', 100), 1800, 1801));
        $this->assertSame(['paid_days' => 1900, 'lop_days' => 0, 'blocked' => false], LeaveRules::splitForRequest($this->policy('allow_negative', 100), 1800, 1900), 'exactly at the limit');
        $this->assertSame(['paid_days' => 0, 'lop_days' => 0, 'blocked' => true], LeaveRules::splitForRequest($this->policy('allow_negative', 100), 1800, 1901));
    }

    public function test_an_unpaid_leave_type_is_loss_of_pay_whatever_the_balance_and_mode(): void
    {
        foreach (['block', 'unpaid_extra', 'allow_negative'] as $mode) {
            foreach ([-500, 0, 900, 5000] as $balance) {
                $this->assertSame(['paid_days' => 0, 'lop_days' => 700, 'blocked' => false], LeaveRules::splitForRequest($this->policy($mode, 100, paid: false), $balance, 700), "$mode, balance $balance");
            }
        }
    }

    public function test_a_negative_request_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LeaveRules::splitForRequest($this->policy('block'), 1000, -1);
    }

    public function test_whatever_the_balance_and_request_a_split_always_adds_up(): void
    {
        foreach (['block', 'unpaid_extra', 'allow_negative'] as $mode) {
            for ($balance = -400; $balance <= 400; $balance += 50) {
                for ($request = 0; $request <= 900; $request += 25) {
                    $r = LeaveRules::splitForRequest($this->policy($mode, 300), $balance, $request);
                    $label = "$mode balance $balance request $request";
                    if ($r['blocked']) {
                        $this->assertSame(0, $r['paid_days'] + $r['lop_days'], $label . ': a blocked request pays and deducts nothing');
                        $this->assertNotSame('unpaid_extra', $mode, $label . ': extra days are paid as loss of pay, never refused');
                    } else {
                        $this->assertSame($request, $r['paid_days'] + $r['lop_days'], $label . ': paid + loss of pay is the whole request');
                    }
                    $this->assertGreaterThanOrEqual(0, $r['paid_days'], $label);
                    $this->assertGreaterThanOrEqual(0, $r['lop_days'], $label);
                    if ($mode === 'unpaid_extra') {
                        $this->assertLessThanOrEqual(max($balance, 0), $r['paid_days'], $label . ': never pays more than the balance');
                    }
                    if ($mode === 'block') {
                        $this->assertSame(0, $r['lop_days'], $label);
                    }
                }
            }
        }
    }

    // ── the policy value object refuses what the specification does not define ───────────────────────────────────────────────────────

    public function test_a_policy_the_specification_does_not_define_is_refused(): void
    {
        $bad = [
            'arrives' => fn () => new AccrualPolicy('weekly', 100, 'none', 'expire', 0, null, null, 'block', 0, 0, true),
            'negative amount' => fn () => new AccrualPolicy('yearly', -1, 'none', 'expire', 0, null, null, 'block', 0, 0, true),
            'joiner' => fn () => new AccrualPolicy('yearly', 100, 'by_week', 'expire', 0, null, null, 'block', 0, 0, true),
            'by_month on a monthly grant' => fn () => new AccrualPolicy('monthly', 100, 'by_month', 'expire', 0, null, null, 'block', 0, 0, true),
            'unused' => fn () => new AccrualPolicy('yearly', 100, 'none', 'burn', 0, null, null, 'block', 0, 0, true),
            'negative carry cap' => fn () => new AccrualPolicy('yearly', 100, 'none', 'carry_cap', -1, null, null, 'block', 0, 0, true),
            'negative ceiling' => fn () => new AccrualPolicy('yearly', 100, 'none', 'expire', 0, -1, null, 'block', 0, 0, true),
            'carry expiry 0' => fn () => new AccrualPolicy('yearly', 100, 'none', 'carry_cap', 100, null, 0, 'block', 0, 0, true),
            'carry expiry 13' => fn () => new AccrualPolicy('yearly', 100, 'none', 'carry_cap', 100, null, 13, 'block', 0, 0, true),
            'runs out' => fn () => new AccrualPolicy('yearly', 100, 'none', 'expire', 0, null, null, 'panic', 0, 0, true),
            'negative limit' => fn () => new AccrualPolicy('yearly', 100, 'none', 'expire', 0, null, null, 'allow_negative', -1, 0, true),
            'negative eligibility' => fn () => new AccrualPolicy('yearly', 100, 'none', 'expire', 0, null, null, 'block', 0, -1, true),
        ];

        foreach ($bad as $label => $make) {
            try {
                $make();
                $this->fail("a policy with a bad $label was accepted");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_edges_of_what_is_allowed_are_accepted(): void
    {
        $this->assertSame(0, (new AccrualPolicy('yearly', 0, 'none', 'expire', 0, 0, null, 'block', 0, 0, false))->amountHundredths);
        $this->assertSame(12, (new AccrualPolicy('yearly', 100, 'none', 'carry_cap', 100, null, 12, 'block', 0, 60, true))->carryExpiryMonths);
        $this->assertSame(1, (new AccrualPolicy('yearly', 100, 'none', 'carry_cap', 100, null, 1, 'block', 0, 0, true))->carryExpiryMonths);
        $this->assertSame('by_day', (new AccrualPolicy('monthly', 100, 'by_day', 'expire', 0, null, null, 'block', 0, 0, true))->joinerProration);
    }
}
