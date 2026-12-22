<?php

declare(strict_types=1);

namespace Tests\Unit\Automation\Time;

use App\Domain\Automation\Time\ScheduleCalculator;
use App\Domain\Automation\Time\ScheduleRule;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every expected instant here was worked out by hand (offset arithmetic, a calendar) and then checked against python-dateutil and the IANA data in Python's
 * zoneinfo, never by running the code under test. Comments give the arithmetic where it is not obvious. The thousands-of-rules proof is the oracle in
 * Docs/platform-services/workflows-schedules/_evidence/oracle; these are the cases a person can read.
 *
 * Reference facts: Asia/Kolkata is UTC+05:30 all year (09:00 there is 03:30 UTC); Asia/Kathmandu is UTC+05:45; 2026-12-21 is a Monday.
 */
class ScheduleCalculatorTest extends TestCase
{
    private ScheduleCalculator $calculator;

    private string $defaultZone;

    protected function setUp(): void
    {
        $this->calculator = new ScheduleCalculator();
        $this->defaultZone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        date_default_timezone_set($this->defaultZone);
    }

    /** A valid rule: a daily 09:00 rule in Kolkata starting on Monday 2026-12-21, with the given changes. */
    private function rule(array $changes = []): ScheduleRule
    {
        return ScheduleRule::fromArray(array_replace([
            'freq' => 'daily', 'interval' => 1, 'byweekday' => [], 'bymonthday' => [], 'bysetpos' => null, 'month' => null,
            'time' => '09:00', 'tz' => 'Asia/Kolkata', 'start' => '2026-12-21', 'until' => null, 'count' => null,
        ], $changes));
    }

    private function at(string $utc): CarbonImmutable
    {
        return CarbonImmutable::parse($utc, 'UTC');
    }

    /** An instant as text, straight from the object (no conversion), so a result that is not in UTC cannot pass. */
    private function z(CarbonInterface $instant): string
    {
        return $instant->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * @param  list<CarbonInterface>  $instants
     * @return list<string>
     */
    private function zs(array $instants): array
    {
        return array_map($this->z(...), $instants);
    }

    /** @return list<string> the next $n occurrences after an instant, as text */
    private function after(ScheduleRule $rule, string $utc, int $n): array
    {
        return $this->zs($this->calculator->upcoming($rule, $this->at($utc), $n));
    }

    private function next(ScheduleRule $rule, string $utc): ?string
    {
        $next = $this->calculator->next($rule, $this->at($utc));

        return $next === null ? null : $this->z($next);
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------------
    // localToUtc: the daylight-saving policy
    // ---------------------------------------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> zone, local date, local time, UTC instant */
    public static function localTimes(): array
    {
        return [
            // New York: clocks go forward 02:00 -> 03:00 on 2026-03-08 (07:00 UTC); back 02:00 -> 01:00 on 2026-11-01 (06:00 UTC)
            'NY just before the gap (EST, -5)' => ['America/New_York', '2026-03-08', '01:59', '2026-03-08T06:59:00Z'],
            'NY 02:00 does not exist: offset before the gap, so 07:00 UTC' => ['America/New_York', '2026-03-08', '02:00', '2026-03-08T07:00:00Z'],
            'NY 02:30 does not exist: 02:30 + 5 h = 07:30 UTC' => ['America/New_York', '2026-03-08', '02:30', '2026-03-08T07:30:00Z'],
            'NY 03:00 exists (EDT, -4)' => ['America/New_York', '2026-03-08', '03:00', '2026-03-08T07:00:00Z'],
            'NY 00:30 before the repeat (EDT)' => ['America/New_York', '2026-11-01', '00:30', '2026-11-01T04:30:00Z'],
            'NY 01:30 happens twice: the first (EDT, -4) is 05:30 UTC' => ['America/New_York', '2026-11-01', '01:30', '2026-11-01T05:30:00Z'],
            'NY 02:30 after the repeat (EST, -5)' => ['America/New_York', '2026-11-01', '02:30', '2026-11-01T07:30:00Z'],
            // London: forward 01:00 -> 02:00 on 2026-03-29 (01:00 UTC); back 02:00 -> 01:00 on 2026-10-25 (01:00 UTC)
            'London 00:30 before the gap (GMT)' => ['Europe/London', '2026-03-29', '00:30', '2026-03-29T00:30:00Z'],
            'London 01:30 does not exist: offset before the gap (0), so 01:30 UTC' => ['Europe/London', '2026-03-29', '01:30', '2026-03-29T01:30:00Z'],
            'London 02:30 exists (BST, +1)' => ['Europe/London', '2026-03-29', '02:30', '2026-03-29T01:30:00Z'],
            'London 00:59 before the repeat (BST)' => ['Europe/London', '2026-10-25', '00:59', '2026-10-24T23:59:00Z'],
            'London 01:30 happens twice: the first (BST, +1) is 00:30 UTC' => ['Europe/London', '2026-10-25', '01:30', '2026-10-25T00:30:00Z'],
            'London 02:30 after the repeat (GMT)' => ['Europe/London', '2026-10-25', '02:30', '2026-10-25T02:30:00Z'],
            // Lord Howe: forward 02:00 -> 02:30 on 2026-10-04 (+10:30 to +11:00, at 15:30 UTC the day before); back 02:00 -> 01:30 on 2026-04-05 (at 15:00 UTC on 4 Apr)
            'Lord Howe 01:59 before the 30-minute gap (+10:30)' => ['Australia/Lord_Howe', '2026-10-04', '01:59', '2026-10-03T15:29:00Z'],
            'Lord Howe 02:00 does not exist: 02:00 - 10:30 = 15:30 UTC' => ['Australia/Lord_Howe', '2026-10-04', '02:00', '2026-10-03T15:30:00Z'],
            'Lord Howe 02:15 does not exist: 02:15 - 10:30 = 15:45 UTC' => ['Australia/Lord_Howe', '2026-10-04', '02:15', '2026-10-03T15:45:00Z'],
            'Lord Howe 02:29 does not exist: 15:59 UTC' => ['Australia/Lord_Howe', '2026-10-04', '02:29', '2026-10-03T15:59:00Z'],
            'Lord Howe 02:30 exists (+11): 15:30 UTC, the same instant as 02:00' => ['Australia/Lord_Howe', '2026-10-04', '02:30', '2026-10-03T15:30:00Z'],
            'Lord Howe 01:15 before the 30-minute repeat (+11)' => ['Australia/Lord_Howe', '2026-04-05', '01:15', '2026-04-04T14:15:00Z'],
            'Lord Howe 01:30 happens twice: the first (+11) is 14:30 UTC' => ['Australia/Lord_Howe', '2026-04-05', '01:30', '2026-04-04T14:30:00Z'],
            'Lord Howe 01:45 happens twice: the first (+11) is 14:45 UTC' => ['Australia/Lord_Howe', '2026-04-05', '01:45', '2026-04-04T14:45:00Z'],
            'Lord Howe 01:59 happens twice: the first is 14:59 UTC' => ['Australia/Lord_Howe', '2026-04-05', '01:59', '2026-04-04T14:59:00Z'],
            'Lord Howe 02:00 after the repeat (+10:30) is 15:30 UTC' => ['Australia/Lord_Howe', '2026-04-05', '02:00', '2026-04-04T15:30:00Z'],
            // zones that never change
            'Kolkata in June (+5:30)' => ['Asia/Kolkata', '2026-06-01', '09:00', '2026-06-01T03:30:00Z'],
            'Kolkata in January (+5:30, no daylight saving)' => ['Asia/Kolkata', '2026-01-15', '09:00', '2026-01-15T03:30:00Z'],
            'Kathmandu in June (+5:45)' => ['Asia/Kathmandu', '2026-06-01', '09:00', '2026-06-01T03:15:00Z'],
            'Kathmandu in January (+5:45)' => ['Asia/Kathmandu', '2026-01-15', '09:00', '2026-01-15T03:15:00Z'],
            'UTC' => ['UTC', '2026-06-01', '09:00', '2026-06-01T09:00:00Z'],
            // beyond 2037 (PHP's data stops listing changes there, and the calculator must not)
            'NY in July 2040 (EDT)' => ['America/New_York', '2040-07-01', '09:00', '2040-07-01T13:00:00Z'],
            'NY 02:30 on the second Sunday of March 2040 does not exist' => ['America/New_York', '2040-03-11', '02:30', '2040-03-11T07:30:00Z'],
        ];
    }

    #[DataProvider('localTimes')]
    public function test_a_local_time_becomes_one_utc_instant(string $zone, string $date, string $time, string $utc): void
    {
        $this->assertSame($utc, $this->z($this->calculator->localToUtc($date, $time, $zone)));
    }

    public function test_a_time_that_does_not_exist_is_the_same_instant_as_the_time_after_the_gap(): void
    {
        $c = $this->calculator;

        $this->assertEquals($c->localToUtc('2026-03-08', '03:30', 'America/New_York'), $c->localToUtc('2026-03-08', '02:30', 'America/New_York'), '02:30 is 03:30 EDT');
        $this->assertEquals($c->localToUtc('2026-03-29', '02:30', 'Europe/London'), $c->localToUtc('2026-03-29', '01:30', 'Europe/London'), '01:30 is 02:30 BST');
        $this->assertEquals($c->localToUtc('2026-10-04', '02:45', 'Australia/Lord_Howe'), $c->localToUtc('2026-10-04', '02:15', 'Australia/Lord_Howe'), '02:15 is 02:45 +11');
    }

    public function test_a_time_that_happens_twice_is_never_the_second_one(): void
    {
        $c = $this->calculator;

        // the second 01:30 in New York is EST: 06:30 UTC; in London it is GMT: 01:30 UTC; in Lord Howe it is +10:30: 15:00 UTC
        $this->assertNotEquals('2026-11-01T06:30:00Z', $this->z($c->localToUtc('2026-11-01', '01:30', 'America/New_York')));
        $this->assertNotEquals('2026-10-25T01:30:00Z', $this->z($c->localToUtc('2026-10-25', '01:30', 'Europe/London')));
        $this->assertNotEquals('2026-04-04T15:00:00Z', $this->z($c->localToUtc('2026-04-05', '01:30', 'Australia/Lord_Howe')));
    }

    public function test_the_result_is_an_immutable_carbon_in_utc(): void
    {
        $instant = $this->calculator->localToUtc('2026-12-21', '09:00', 'Asia/Kolkata');

        $this->assertInstanceOf(CarbonImmutable::class, $instant);
        $this->assertSame('UTC', $instant->getTimezone()->getName());
        $this->assertSame(0, $instant->getOffset());
    }

    public function test_localToUtc_refuses_what_is_not_a_date_a_time_or_a_zone(): void
    {
        foreach ([['2026-02-30', '09:00', 'UTC'], ['21-12-2026', '09:00', 'UTC'], ['2026-12-21', '9:00', 'UTC'], ['2026-12-21', '24:00', 'UTC'], ['2026-12-21', '09:00', 'Mars/Phobos']] as [$date, $time, $zone]) {
            try {
                $this->calculator->localToUtc($date, $time, $zone);
                $this->fail("{$date} {$time} {$zone} should have been refused");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------------
    // Every frequency, once, with a hand-computed answer
    // ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_once_fires_at_the_start_date_and_time_and_then_never(): void
    {
        $rule = $this->rule(['freq' => 'once']);

        $this->assertSame('2026-12-21T03:30:00Z', $this->next($rule, '2026-12-14T00:00:00Z'), '09:00 in Kolkata is 03:30 UTC');
        $this->assertSame('2026-12-21T03:30:00Z', $this->next($rule, '2026-12-21T03:29:59Z'));
        $this->assertNull($this->next($rule, '2026-12-21T03:30:00Z'), 'strictly after: the instant itself is not after itself');
        $this->assertNull($this->next($rule, '2027-01-01T00:00:00Z'));
        $this->assertSame(['2026-12-21T03:30:00Z'], $this->after($rule, '2026-12-01T00:00:00Z', 5), 'one occurrence, however many are asked for');
    }

    public function test_hourly_counts_elapsed_hours_from_the_start_date_and_time(): void
    {
        $rule = $this->rule(['freq' => 'hourly', 'interval' => 6]); // anchor 2026-12-21 09:00 IST = 03:30 UTC

        $this->assertSame(['2026-12-21T03:30:00Z', '2026-12-21T09:30:00Z', '2026-12-21T15:30:00Z', '2026-12-21T21:30:00Z', '2026-12-22T03:30:00Z'], $this->after($rule, '2026-12-01T00:00:00Z', 5));
        $this->assertSame('2026-12-21T15:30:00Z', $this->next($rule, '2026-12-21T10:00:00Z'));
        $this->assertSame('2026-12-21T09:30:00Z', $this->next($rule, '2026-12-21T03:30:00Z'), 'the anchor is an occurrence; strictly after it is the next one');
    }

    public function test_an_hourly_rule_keeps_the_minute_of_its_start_time(): void
    {
        $rule = $this->rule(['freq' => 'hourly', 'time' => '09:30', 'tz' => 'UTC']);

        $this->assertSame(['2026-12-21T09:30:00Z', '2026-12-21T10:30:00Z', '2026-12-21T11:30:00Z'], $this->after($rule, '2026-12-21T00:00:00Z', 3));
    }

    public function test_daily_repeats_every_n_days_from_the_start_date(): void
    {
        $rule = $this->rule(['interval' => 3]);

        $this->assertSame(['2026-12-21T03:30:00Z', '2026-12-24T03:30:00Z', '2026-12-27T03:30:00Z', '2026-12-30T03:30:00Z'], $this->after($rule, '2026-12-01T00:00:00Z', 4));
        $this->assertSame('2026-12-24T03:30:00Z', $this->next($rule, '2026-12-21T03:30:00Z'));
    }

    public function test_weekly_uses_the_chosen_weekdays_of_weeks_that_start_on_monday(): void
    {
        $rule = $this->rule(['freq' => 'weekly', 'byweekday' => ['WE', 'MO']]);

        $this->assertSame(
            ['2026-12-21T03:30:00Z', '2026-12-23T03:30:00Z', '2026-12-28T03:30:00Z', '2026-12-30T03:30:00Z', '2027-01-04T03:30:00Z', '2027-01-06T03:30:00Z'],
            $this->after($rule, '2026-12-01T00:00:00Z', 6),
        );
    }

    public function test_weekly_never_fires_before_the_start_date_even_inside_the_first_week(): void
    {
        // 2026-12-23 is a Wednesday: the Monday of that week (21 Dec) is before the start, so the first run is the Wednesday itself.
        $rule = $this->rule(['freq' => 'weekly', 'byweekday' => ['MO', 'WE'], 'start' => '2026-12-23']);

        $this->assertSame(['2026-12-23T03:30:00Z', '2026-12-28T03:30:00Z', '2026-12-30T03:30:00Z', '2027-01-04T03:30:00Z'], $this->after($rule, '2026-12-01T00:00:00Z', 4));
    }

    public function test_weekly_every_second_week_counts_from_the_week_that_holds_the_start_date(): void
    {
        // Start Wednesday 2026-12-23: that week (Monday 21 Dec) is week 0, so its Monday is skipped and the next run is Monday 4 Jan (week 2), then 18 Jan.
        $rule = $this->rule(['freq' => 'weekly', 'interval' => 2, 'byweekday' => ['MO'], 'start' => '2026-12-23']);

        $this->assertSame(['2027-01-04T03:30:00Z', '2027-01-18T03:30:00Z', '2027-02-01T03:30:00Z'], $this->after($rule, '2026-12-01T00:00:00Z', 3));
    }

    public function test_a_sunday_belongs_to_the_week_that_began_on_the_monday_before_it(): void
    {
        // Start Sunday 2026-12-20 (last day of the week of Monday 14 Dec = week 0). Every second week on Monday: week 2 starts Monday 28 Dec.
        $rule = $this->rule(['freq' => 'weekly', 'interval' => 2, 'byweekday' => ['MO', 'SU'], 'start' => '2026-12-20']);

        $this->assertSame(['2026-12-20T03:30:00Z', '2026-12-28T03:30:00Z', '2027-01-03T03:30:00Z', '2027-01-11T03:30:00Z'], $this->after($rule, '2026-12-01T00:00:00Z', 4));
    }

    public function test_monthly_on_the_31st_skips_the_months_that_have_no_31st(): void
    {
        $rule = $this->rule(['freq' => 'monthly', 'bymonthday' => [31], 'tz' => 'UTC', 'start' => '2026-01-01']);

        $this->assertSame(
            ['2026-01-31T09:00:00Z', '2026-03-31T09:00:00Z', '2026-05-31T09:00:00Z', '2026-07-31T09:00:00Z', '2026-08-31T09:00:00Z', '2026-10-31T09:00:00Z', '2026-12-31T09:00:00Z', '2027-01-31T09:00:00Z'],
            $this->after($rule, '2025-12-31T00:00:00Z', 8),
            'February, April, June, September and November have no 31st: skipped, not moved to the 30th',
        );
    }

    public function test_monthly_on_the_last_day_follows_the_length_of_each_month(): void
    {
        // 23:59 in Kathmandu (+5:45) is 18:14 UTC
        $rule = $this->rule(['freq' => 'monthly', 'bymonthday' => [-1], 'time' => '23:59', 'tz' => 'Asia/Kathmandu', 'start' => '2027-01-01']);
        $this->assertSame(['2027-01-31T18:14:00Z', '2027-02-28T18:14:00Z', '2027-03-31T18:14:00Z'], $this->after($rule, '2026-12-31T00:00:00Z', 3));

        $leap = $this->rule(['freq' => 'monthly', 'bymonthday' => [-1], 'tz' => 'UTC', 'start' => '2028-01-01']);
        $this->assertSame(['2028-01-31T09:00:00Z', '2028-02-29T09:00:00Z', '2028-03-31T09:00:00Z'], $this->after($leap, '2027-12-31T00:00:00Z', 3), '2028 is a leap year');
    }

    public function test_monthly_with_several_days_and_the_last_day_never_repeats_a_date(): void
    {
        $both = $this->rule(['freq' => 'monthly', 'bymonthday' => [31, -1], 'tz' => 'UTC', 'start' => '2026-01-01']);
        $this->assertSame(['2026-01-31T09:00:00Z', '2026-02-28T09:00:00Z', '2026-03-31T09:00:00Z'], $this->after($both, '2025-12-31T00:00:00Z', 3), 'on 31 January "31" and "the last day" are one date');

        $several = $this->rule(['freq' => 'monthly', 'bymonthday' => [15, -1, 1], 'tz' => 'UTC', 'start' => '2026-01-01']);
        $this->assertSame(
            ['2026-01-01T09:00:00Z', '2026-01-15T09:00:00Z', '2026-01-31T09:00:00Z', '2026-02-01T09:00:00Z', '2026-02-15T09:00:00Z', '2026-02-28T09:00:00Z', '2026-03-01T09:00:00Z'],
            $this->after($several, '2025-12-31T00:00:00Z', 7),
        );
    }

    public function test_monthly_on_the_first_monday_skips_a_first_monday_before_the_start_date(): void
    {
        // 2026-01-05 is the first Monday of January, but the rule starts on the 15th, so January has no run.
        $rule = $this->rule(['freq' => 'monthly', 'byweekday' => ['MO'], 'bysetpos' => 1, 'tz' => 'UTC', 'start' => '2026-01-15']);

        $this->assertSame(['2026-02-02T09:00:00Z', '2026-03-02T09:00:00Z', '2026-04-06T09:00:00Z', '2026-05-04T09:00:00Z', '2026-06-01T09:00:00Z'], $this->after($rule, '2025-12-31T00:00:00Z', 5));
    }

    public function test_monthly_on_the_last_friday_follows_the_clocks_of_its_zone(): void
    {
        // 18:00 London: GMT (UTC) until 29 March, BST (UTC+1) after. Last Fridays: 30 Jan, 27 Feb, 27 Mar, 24 Apr, 29 May.
        $rule = $this->rule(['freq' => 'monthly', 'byweekday' => ['FR'], 'bysetpos' => -1, 'time' => '18:00', 'tz' => 'Europe/London', 'start' => '2026-01-01']);

        $this->assertSame(['2026-01-30T18:00:00Z', '2026-02-27T18:00:00Z', '2026-03-27T18:00:00Z', '2026-04-24T17:00:00Z', '2026-05-29T17:00:00Z'], $this->after($rule, '2025-12-31T00:00:00Z', 5));
    }

    public function test_monthly_every_third_month_on_the_second_tuesday(): void
    {
        // 10:15 New York: EST (-5) in January, EDT (-4) in April, July and October. Second Tuesdays: 13 Jan, 14 Apr, 14 Jul, 13 Oct.
        $rule = $this->rule(['freq' => 'monthly', 'interval' => 3, 'byweekday' => ['TU'], 'bysetpos' => 2, 'time' => '10:15', 'tz' => 'America/New_York', 'start' => '2026-01-01']);

        $this->assertSame(['2026-01-13T15:15:00Z', '2026-04-14T14:15:00Z', '2026-07-14T14:15:00Z', '2026-10-13T14:15:00Z'], $this->after($rule, '2025-12-31T00:00:00Z', 4));
    }

    public function test_monthly_every_second_month_counts_from_the_start_month(): void
    {
        $rule = $this->rule(['freq' => 'monthly', 'interval' => 2, 'bymonthday' => [15], 'tz' => 'UTC', 'start' => '2026-01-20']);

        // the 15th of January is before the start; month 1 (February) is skipped by the interval; so March, May, July
        $this->assertSame(['2026-03-15T09:00:00Z', '2026-05-15T09:00:00Z', '2026-07-15T09:00:00Z'], $this->after($rule, '2025-12-31T00:00:00Z', 3));
    }

    public function test_yearly_on_the_leap_day_skips_the_years_that_have_none(): void
    {
        $rule = $this->rule(['freq' => 'yearly', 'month' => 2, 'bymonthday' => [29], 'tz' => 'UTC', 'start' => '2026-01-01']);

        $this->assertSame(['2028-02-29T09:00:00Z', '2032-02-29T09:00:00Z', '2036-02-29T09:00:00Z'], $this->after($rule, '2025-12-31T00:00:00Z', 3));
    }

    public function test_yearly_every_second_year_counts_from_the_start_year(): void
    {
        $rule = $this->rule(['freq' => 'yearly', 'interval' => 2, 'month' => 2, 'bymonthday' => [29], 'tz' => 'UTC', 'start' => '2026-01-01']);
        $this->assertSame(['2028-02-29T09:00:00Z', '2032-02-29T09:00:00Z', '2036-02-29T09:00:00Z'], $this->after($rule, '2025-12-31T00:00:00Z', 3), '2026, 2028, 2030, 2032: the leap years among them');

        $everyTenth = $this->rule(['freq' => 'yearly', 'interval' => 10, 'month' => 12, 'bymonthday' => [25], 'tz' => 'UTC', 'start' => '2026-01-01']);
        $this->assertSame(['2026-12-25T09:00:00Z', '2036-12-25T09:00:00Z', '2046-12-25T09:00:00Z'], $this->after($everyTenth, '2025-12-31T00:00:00Z', 3));
    }

    public function test_yearly_on_the_last_day_of_february(): void
    {
        $rule = $this->rule(['freq' => 'yearly', 'month' => 2, 'bymonthday' => [-1], 'tz' => 'UTC', 'start' => '2026-01-01']);

        $this->assertSame(['2026-02-28T09:00:00Z', '2027-02-28T09:00:00Z', '2028-02-29T09:00:00Z'], $this->after($rule, '2025-12-31T00:00:00Z', 3));
    }

    public function test_a_date_before_the_start_in_the_first_year_is_not_an_occurrence(): void
    {
        // 8 March 2026 is before the start (1 June 2026), so the first run is 8 March 2027.
        $rule = $this->rule(['freq' => 'yearly', 'month' => 3, 'bymonthday' => [8], 'tz' => 'UTC', 'start' => '2026-06-01']);

        $this->assertSame('2027-03-08T09:00:00Z', $this->next($rule, '2025-01-01T00:00:00Z'));
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------------
    // Daylight saving across whole series
    // ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_daily_rule_at_a_time_that_does_not_exist_runs_once_that_day_at_the_instant_after_the_gap(): void
    {
        // New York 02:30: EST 07:30 UTC on 7 Mar, the gap on 8 Mar (07:30 UTC = 03:30 EDT), EDT 06:30 UTC on 9 Mar. One run a day throughout.
        $rule = $this->rule(['time' => '02:30', 'tz' => 'America/New_York', 'start' => '2026-03-07']);

        $this->assertSame(['2026-03-07T07:30:00Z', '2026-03-08T07:30:00Z', '2026-03-09T06:30:00Z'], $this->after($rule, '2026-03-01T00:00:00Z', 3));
    }

    public function test_a_daily_rule_at_a_time_that_happens_twice_runs_once_at_the_first(): void
    {
        // New York 01:30: EDT 05:30 UTC on 31 Oct and on 1 Nov (the first 01:30), EST 06:30 UTC on 2 Nov. No run at 06:30 UTC on 1 Nov.
        $rule = $this->rule(['time' => '01:30', 'tz' => 'America/New_York', 'start' => '2026-10-31']);

        $found = $this->after($rule, '2026-10-30T00:00:00Z', 4);

        $this->assertSame(['2026-10-31T05:30:00Z', '2026-11-01T05:30:00Z', '2026-11-02T06:30:00Z', '2026-11-03T06:30:00Z'], $found);
        $this->assertNotContains('2026-11-01T06:30:00Z', $found);
    }

    public function test_the_london_changes(): void
    {
        $spring = $this->rule(['time' => '01:30', 'tz' => 'Europe/London', 'start' => '2026-03-28']); // 29 March: 01:30 does not exist
        $this->assertSame(['2026-03-28T01:30:00Z', '2026-03-29T01:30:00Z', '2026-03-30T00:30:00Z'], $this->after($spring, '2026-03-01T00:00:00Z', 3));

        $autumn = $this->rule(['time' => '01:30', 'tz' => 'Europe/London', 'start' => '2026-10-24']); // 25 October: 01:30 happens twice
        $this->assertSame(['2026-10-24T00:30:00Z', '2026-10-25T00:30:00Z', '2026-10-26T01:30:00Z'], $this->after($autumn, '2026-10-01T00:00:00Z', 3));
    }

    public function test_the_lord_howe_changes_with_their_30_minute_shift(): void
    {
        // 4 October: 02:00-02:30 does not exist; 02:15 is read with the offset from before (+10:30): 15:45 UTC the day before.
        $spring = $this->rule(['time' => '02:15', 'tz' => 'Australia/Lord_Howe', 'start' => '2026-10-03']);
        $this->assertSame(['2026-10-02T15:45:00Z', '2026-10-03T15:45:00Z', '2026-10-04T15:15:00Z'], $this->after($spring, '2026-10-01T00:00:00Z', 3));

        // 5 April: 01:30-02:00 happens twice; 01:45 is the first (+11): 14:45 UTC the day before.
        $autumn = $this->rule(['time' => '01:45', 'tz' => 'Australia/Lord_Howe', 'start' => '2026-04-04']);
        $this->assertSame(['2026-04-03T14:45:00Z', '2026-04-04T14:45:00Z', '2026-04-05T15:15:00Z'], $this->after($autumn, '2026-04-01T00:00:00Z', 3));
    }

    public function test_a_rule_in_a_zone_without_daylight_saving_never_moves(): void
    {
        $kolkata = $this->rule(['start' => '2026-06-30']);
        $this->assertSame(['2026-06-30T03:30:00Z', '2026-07-01T03:30:00Z'], $this->after($kolkata, '2026-06-01T00:00:00Z', 2));

        $kathmandu = $this->rule(['tz' => 'Asia/Kathmandu', 'start' => '2026-06-01']);
        $this->assertSame(['2026-06-01T03:15:00Z', '2026-06-02T03:15:00Z'], $this->after($kathmandu, '2026-05-01T00:00:00Z', 2), '09:00 at +05:45 is 03:15 UTC');
    }

    public function test_a_wall_clock_daily_rule_moves_with_the_clocks_and_an_hourly_one_does_not(): void
    {
        // Daily 09:00 in New York is 14:00 UTC on 7 Mar (EST) and 13:00 UTC from 8 Mar (EDT): the local time is what stays.
        $daily = $this->rule(['time' => '09:00', 'tz' => 'America/New_York', 'start' => '2026-03-07']);
        $this->assertSame(['2026-03-07T14:00:00Z', '2026-03-08T13:00:00Z', '2026-03-09T13:00:00Z'], $this->after($daily, '2026-03-01T00:00:00Z', 3));

        // Every 24 elapsed hours from 09:00 EST on 7 Mar is 14:00 UTC every time: 10:00 EDT after the change. The elapsed time is what stays.
        $hourly = $this->rule(['freq' => 'hourly', 'interval' => 24, 'time' => '09:00', 'tz' => 'America/New_York', 'start' => '2026-03-07']);
        $this->assertSame(['2026-03-07T14:00:00Z', '2026-03-08T14:00:00Z', '2026-03-09T14:00:00Z'], $this->after($hourly, '2026-03-01T00:00:00Z', 3));
    }

    public function test_hourly_across_the_spring_change_loses_no_hour_and_adds_none(): void
    {
        // Every hour from 00:30 EST: 05:30, 06:30, 07:30 (= 03:30 EDT), 08:30 UTC. Local 02:30 never occurs, and no elapsed hour is skipped.
        $rule = $this->rule(['freq' => 'hourly', 'time' => '00:30', 'tz' => 'America/New_York', 'start' => '2026-03-08']);

        $this->assertSame(['2026-03-08T05:30:00Z', '2026-03-08T06:30:00Z', '2026-03-08T07:30:00Z', '2026-03-08T08:30:00Z', '2026-03-08T09:30:00Z'], $this->after($rule, '2026-03-08T00:00:00Z', 5));
    }

    public function test_hourly_across_the_autumn_change_runs_through_the_repeated_hour(): void
    {
        // Every hour from 00:30 EDT (04:30 UTC): 04:30, 05:30 (01:30 EDT), 06:30 (01:30 EST), 07:30 (02:30 EST), 08:30 UTC. The repeated local hour runs twice.
        $rule = $this->rule(['freq' => 'hourly', 'time' => '00:30', 'tz' => 'America/New_York', 'start' => '2026-11-01']);

        $this->assertSame(['2026-11-01T04:30:00Z', '2026-11-01T05:30:00Z', '2026-11-01T06:30:00Z', '2026-11-01T07:30:00Z', '2026-11-01T08:30:00Z'], $this->after($rule, '2026-11-01T00:00:00Z', 5));
    }

    public function test_a_yearly_rule_on_the_day_the_clocks_go_forward(): void
    {
        // 8 March 02:30 in New York: the gap in 2026 (07:30 UTC, the same instant as 03:30 EDT); a plain EST morning in 2027 and 2028 (also 07:30 UTC).
        $rule = $this->rule(['freq' => 'yearly', 'month' => 3, 'bymonthday' => [8], 'time' => '02:30', 'tz' => 'America/New_York', 'start' => '2026-01-01']);

        $this->assertSame(['2026-03-08T07:30:00Z', '2027-03-08T07:30:00Z', '2028-03-08T07:30:00Z'], $this->after($rule, '2025-12-31T00:00:00Z', 3));
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------------
    // count and until
    // ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_until_is_the_last_local_date_and_includes_it(): void
    {
        $rule = $this->rule(['tz' => 'UTC', 'until' => '2026-12-23']);

        $this->assertSame(['2026-12-21T09:00:00Z', '2026-12-22T09:00:00Z', '2026-12-23T09:00:00Z'], $this->after($rule, '2026-12-01T00:00:00Z', 10));
        $this->assertNull($this->next($rule, '2026-12-23T09:00:00Z'));
    }

    public function test_count_stops_after_that_many_occurrences(): void
    {
        $rule = $this->rule(['tz' => 'UTC', 'count' => 3]);

        $this->assertSame(['2026-12-21T09:00:00Z', '2026-12-22T09:00:00Z', '2026-12-23T09:00:00Z'], $this->after($rule, '2026-12-01T00:00:00Z', 10));
        $this->assertNull($this->next($rule, '2026-12-23T09:00:00Z'));
    }

    public function test_count_and_until_together_end_at_whichever_comes_first(): void
    {
        $this->assertSame(
            ['2026-12-21T09:00:00Z', '2026-12-22T09:00:00Z', '2026-12-23T09:00:00Z'],
            $this->after($this->rule(['tz' => 'UTC', 'count' => 10, 'until' => '2026-12-23']), '2026-12-01T00:00:00Z', 10),
            'until comes first',
        );
        $this->assertSame(
            ['2026-12-21T09:00:00Z', '2026-12-22T09:00:00Z'],
            $this->after($this->rule(['tz' => 'UTC', 'count' => 2, 'until' => '2026-12-30']), '2026-12-01T00:00:00Z', 10),
            'count comes first',
        );
    }

    public function test_count_is_counted_from_the_first_occurrence_not_from_the_moment_you_ask(): void
    {
        // Mondays from 21 Dec, three of them: 21 Dec, 28 Dec, 4 Jan. Asking after 28 Dec still finds the third, and nothing after it.
        $rule = $this->rule(['freq' => 'weekly', 'byweekday' => ['MO'], 'tz' => 'UTC', 'count' => 3]);

        $this->assertSame('2027-01-04T09:00:00Z', $this->next($rule, '2026-12-29T00:00:00Z'));
        $this->assertNull($this->next($rule, '2027-01-04T09:00:00Z'));
        $this->assertSame(['2026-12-21T09:00:00Z', '2026-12-28T09:00:00Z', '2027-01-04T09:00:00Z'], $this->after($rule, '2026-12-01T00:00:00Z', 10));
    }

    public function test_count_counts_only_real_occurrences(): void
    {
        // Monthly on the 31st, three of them, from January: 31 Jan, 31 Mar, 31 May (February and April have none and do not use up the count).
        $rule = $this->rule(['freq' => 'monthly', 'bymonthday' => [31], 'tz' => 'UTC', 'start' => '2026-01-01', 'count' => 3]);

        $this->assertSame(['2026-01-31T09:00:00Z', '2026-03-31T09:00:00Z', '2026-05-31T09:00:00Z'], $this->after($rule, '2025-12-31T00:00:00Z', 10));
    }

    public function test_hourly_count(): void
    {
        $counted = $this->rule(['freq' => 'hourly', 'time' => '00:00', 'tz' => 'UTC', 'count' => 3]);
        $this->assertSame(['2026-12-21T00:00:00Z', '2026-12-21T01:00:00Z', '2026-12-21T02:00:00Z'], $this->after($counted, '2026-12-01T00:00:00Z', 10));
        $this->assertNull($this->next($counted, '2026-12-21T02:00:00Z'));
    }

    public function test_hourly_until_is_the_local_date_of_each_occurrence(): void
    {
        // Every 6 hours from 20:00 IST on 21 Dec, until 22 Dec. 20:00 IST = 14:30 UTC. The run at 02:00 IST on 23 Dec is 20:30 UTC on 22 Dec: its UTC date is
        // still the 22nd, but its local date is the 23rd, so it is NOT included. Five runs.
        $rule = $this->rule(['freq' => 'hourly', 'interval' => 6, 'time' => '20:00', 'until' => '2026-12-22']);

        $this->assertSame(
            ['2026-12-21T14:30:00Z', '2026-12-21T20:30:00Z', '2026-12-22T02:30:00Z', '2026-12-22T08:30:00Z', '2026-12-22T14:30:00Z'],
            $this->after($rule, '2026-12-01T00:00:00Z', 20),
        );
    }

    public function test_until_before_the_first_matching_day_leaves_nothing(): void
    {
        // Tuesday start, Mondays only, until the Sunday after: no Monday in range.
        $rule = $this->rule(['freq' => 'weekly', 'byweekday' => ['MO'], 'start' => '2026-12-22', 'until' => '2026-12-27']);

        $this->assertNull($this->next($rule, '2026-12-01T00:00:00Z'));
        $this->assertSame([], $this->after($rule, '2026-12-01T00:00:00Z', 5));
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------------
    // Rules that never match, and speed
    // ---------------------------------------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function rulesThatNeverMatch(): array
    {
        return [
            'yearly on 30 February' => [['freq' => 'yearly', 'month' => 2, 'bymonthday' => [30]]],
            'yearly on 31 April' => [['freq' => 'yearly', 'month' => 4, 'bymonthday' => [31]]],
            'leap day every fourth year from a year that is two before a leap year' => [['freq' => 'yearly', 'interval' => 4, 'month' => 2, 'bymonthday' => [29], 'start' => '2026-01-01']],
            'the 31st every twelfth month from February' => [['freq' => 'monthly', 'interval' => 12, 'bymonthday' => [31], 'start' => '2026-02-15']],
        ];
    }

    #[DataProvider('rulesThatNeverMatch')]
    public function test_a_rule_that_never_matches_returns_null_quickly(array $changes): void
    {
        $rule = $this->rule($changes + ['tz' => 'UTC']);

        $started = hrtime(true);
        $next = $this->calculator->next($rule, $this->at('2026-12-14T00:00:00Z'));
        $upcoming = $this->calculator->upcoming($rule, $this->at('2026-12-14T00:00:00Z'), 5);
        $between = $this->calculator->between($rule, $this->at('2026-12-14T00:00:00Z'), $this->at('2030-12-14T00:00:00Z'));
        $milliseconds = (hrtime(true) - $started) / 1e6;

        $this->assertNull($next);
        $this->assertSame([], $upcoming);
        $this->assertSame([], $between);
        $this->assertLessThan(50, $milliseconds, 'three questions about a rule that never matches took ' . round($milliseconds, 1) . ' ms');
    }

    public function test_an_occurrence_more_than_20_years_away_counts_as_none(): void
    {
        $inside = $this->rule(['freq' => 'once', 'start' => '2046-06-01']);
        $outside = $this->rule(['freq' => 'once', 'start' => '2047-06-01']);

        $this->assertSame('2046-06-01T03:30:00Z', $this->next($inside, '2026-12-14T00:00:00Z'));
        $this->assertNull($this->next($outside, '2026-12-14T00:00:00Z'), 'the horizon is 20 years after the instant asked about, 2046-12-14');
        $this->assertSame(['2047-06-01T03:30:00Z'], $this->after($outside, '2027-12-14T00:00:00Z', 1), 'asked from a year later, the same occurrence is inside the horizon');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> a rule that started ten years ago, and what comes next after 2026-12-14 00:00 UTC */
    public static function rulesFromTenYearsAgo(): array
    {
        $old = ['tz' => 'UTC', 'start' => '2016-12-14']; // a Wednesday

        return [
            // 3,652 days from 2016-12-14 to 2026-12-14; 3,652 = 7 x 521 + 5, so a run fell on 2026-12-09 and the next is 2026-12-16
            'daily every 7 days' => [$old + ['interval' => 7], '2026-12-16T09:00:00Z'],
            'weekly Monday and Friday' => [$old + ['freq' => 'weekly', 'byweekday' => ['MO', 'FR']], '2026-12-14T09:00:00Z'],
            'weekly Monday and Friday with a count of 10,000' => [$old + ['freq' => 'weekly', 'byweekday' => ['MO', 'FR'], 'count' => 10000], '2026-12-14T09:00:00Z'],
            'monthly on the 1st, 15th and last day' => [$old + ['freq' => 'monthly', 'bymonthday' => [1, 15, -1]], '2026-12-15T09:00:00Z'],
            'monthly on the first Monday' => [$old + ['freq' => 'monthly', 'byweekday' => ['MO'], 'bysetpos' => 1], '2027-01-04T09:00:00Z'],
            'yearly on 25 December every second year' => [$old + ['freq' => 'yearly', 'interval' => 2, 'month' => 12, 'bymonthday' => [25]], '2026-12-25T09:00:00Z'],
            // 3,652 days = 87,648 hours from 2016-12-14 09:00 to 2026-12-14 09:00; 2026-12-14 00:00 is 87,639 hours in; 87,639 = 7 x 12,519 + 6
            'hourly every 7 hours' => [$old + ['freq' => 'hourly', 'interval' => 7], '2026-12-14T01:00:00Z'],
        ];
    }

    #[DataProvider('rulesFromTenYearsAgo')]
    public function test_a_rule_that_started_ten_years_ago_answers_correctly_and_fast(array $changes, string $expected): void
    {
        $rule = $this->rule($changes);

        $started = hrtime(true);
        $next = $this->next($rule, '2026-12-14T00:00:00Z');
        $milliseconds = (hrtime(true) - $started) / 1e6;

        $this->assertSame($expected, $next);
        $this->assertLessThan(50, $milliseconds, 'next() took ' . round($milliseconds, 2) . ' ms; the limit is 50');
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------------
    // between() and upcoming()
    // ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_between_excludes_the_first_instant_and_includes_the_last(): void
    {
        $rule = $this->rule(['tz' => 'UTC']);

        $found = $this->zs($this->calculator->between($rule, $this->at('2026-12-21T09:00:00Z'), $this->at('2026-12-24T09:00:00Z')));

        $this->assertSame(['2026-12-22T09:00:00Z', '2026-12-23T09:00:00Z', '2026-12-24T09:00:00Z'], $found);
    }

    public function test_between_honours_its_limit_and_an_empty_or_backwards_window(): void
    {
        $rule = $this->rule(['tz' => 'UTC']);
        $from = $this->at('2026-12-01T00:00:00Z');
        $to = $this->at('2027-12-01T00:00:00Z');

        $this->assertSame(['2026-12-21T09:00:00Z', '2026-12-22T09:00:00Z'], $this->zs($this->calculator->between($rule, $from, $to, 2)));
        $this->assertCount(345, $this->calculator->between($rule, $from, $to), '21 Dec 2026 to 30 Nov 2027 is 11 + 334 = 345 daily runs (the 1 Dec run is at 09:00, after the window closes at 00:00): below the limit, so all of them');
        $this->assertCount(1000, $this->calculator->between($rule, $from, $this->at('2030-12-01T00:00:00Z')), 'the default limit is 1,000');
        $this->assertSame([], $this->calculator->between($rule, $from, $to, 0));
        $this->assertSame([], $this->calculator->between($rule, $to, $from));
        $this->assertSame([], $this->calculator->between($rule, $from, $from));
    }

    public function test_upcoming_returns_the_next_n_and_fewer_when_the_rule_runs_out(): void
    {
        $this->assertCount(5, $this->calculator->upcoming($this->rule(), $this->at('2026-12-01T00:00:00Z')), 'five by default');
        $this->assertSame([], $this->calculator->upcoming($this->rule(), $this->at('2026-12-01T00:00:00Z'), 0));
        $this->assertSame([], $this->calculator->upcoming($this->rule(), $this->at('2026-12-01T00:00:00Z'), -3));
        $this->assertSame(['2026-12-21T03:30:00Z', '2026-12-22T03:30:00Z'], $this->after($this->rule(['count' => 2]), '2026-12-01T00:00:00Z', 5));
    }

    public function test_upcoming_gives_five_dates_for_a_rule_that_repeats_every_ten_years(): void
    {
        // each date is found the way next() finds it from the one before, so the 20-year horizon of next() does not shorten the list
        $rule = $this->rule(['freq' => 'yearly', 'interval' => 10, 'month' => 12, 'bymonthday' => [25], 'tz' => 'UTC', 'start' => '2026-01-01']);

        $this->assertSame(
            ['2026-12-25T09:00:00Z', '2036-12-25T09:00:00Z', '2046-12-25T09:00:00Z', '2056-12-25T09:00:00Z', '2066-12-25T09:00:00Z'],
            $this->after($rule, '2025-12-31T00:00:00Z', 5),
        );
        $this->assertSame('2026-12-25T09:00:00Z', $this->next($rule, '2025-12-31T00:00:00Z'));
    }

    public function test_upcoming_gives_fewer_than_asked_for_when_the_rule_ends(): void
    {
        // Every tenth 25 December until 2040: only 2026 and 2036 fall before the end, so two dates come back although five were asked for.
        $ended =$this->rule(['freq' => 'yearly', 'interval' => 10, 'month' => 12, 'bymonthday' => [25], 'tz' => 'UTC', 'start' => '2026-01-01', 'until' => '2040-01-01']);

        $this->assertSame(['2026-12-25T09:00:00Z', '2036-12-25T09:00:00Z'], $this->after($ended, '2025-12-31T00:00:00Z', 5));
    }

    public function test_upcoming_is_capped_at_a_thousand_so_an_endless_rule_cannot_run_away(): void
    {
        $endless = $this->rule(['freq' => 'hourly', 'tz' => 'UTC']);

        $this->assertCount(1000, $this->calculator->upcoming($endless, $this->at('2026-12-01T00:00:00Z'), 100000));
        $this->assertCount(1000, $this->calculator->upcoming($endless, $this->at('2026-12-01T00:00:00Z'), 1000));
        $this->assertCount(999, $this->calculator->upcoming($endless, $this->at('2026-12-01T00:00:00Z'), 999));
    }

    public function test_every_result_is_an_immutable_carbon_in_utc_in_ascending_order(): void
    {
        $rule = $this->rule(['freq' => 'weekly', 'byweekday' => ['FR', 'MO', 'WE'], 'tz' => 'America/New_York']);

        $found = $this->calculator->upcoming($rule, $this->at('2026-12-01T00:00:00Z'), 12);

        $previous = null;
        foreach ($found as $instant) {
            $this->assertInstanceOf(CarbonImmutable::class, $instant);
            $this->assertSame('UTC', $instant->getTimezone()->getName());
            $this->assertTrue($previous === null || $instant->getTimestamp() > $previous, 'ascending, no repeats');
            $previous = $instant->getTimestamp();
        }
        $next = $this->calculator->next($rule, $this->at('2026-12-01T00:00:00Z'));
        $this->assertInstanceOf(CarbonImmutable::class, $next);
        $this->assertSame('UTC', $next->getTimezone()->getName());
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------------
    // The instants it is given, and what it does not depend on
    // ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_strictly_after_holds_for_fractions_of_a_second(): void
    {
        $rule = $this->rule(['tz' => 'UTC']);

        $this->assertSame('2026-12-21T09:00:00Z', $this->next($rule, '2026-12-21T08:59:59.999999Z'), 'a microsecond before is before');
        $this->assertSame('2026-12-22T09:00:00Z', $this->next($rule, '2026-12-21T09:00:00.000001Z'), 'a microsecond after the occurrence is after it');
        $this->assertSame('2026-12-22T09:00:00Z', $this->next($rule, '2026-12-21T09:00:00Z'));
    }

    public function test_an_instant_given_in_another_zone_is_the_same_instant(): void
    {
        $rule = $this->rule();
        $inTokyo = CarbonImmutable::parse('2026-12-21 12:29:59', 'Asia/Tokyo'); // 03:29:59 UTC

        $this->assertSame('2026-12-21T03:30:00Z', $this->z($this->calculator->next($rule, $inTokyo)));
        $this->assertSame('2026-12-21T03:30:00Z', $this->z($this->calculator->next($rule, Carbon::parse('2026-12-21 03:29:59', 'UTC'))), 'a mutable Carbon is accepted too');
    }

    public function test_it_never_reads_the_clock(): void
    {
        $rule = $this->rule(['freq' => 'weekly', 'byweekday' => ['MO'], 'tz' => 'Europe/London', 'time' => '01:30']);
        $expected = $this->after($rule, '2026-12-01T00:00:00Z', 5);

        Carbon::setTestNow('1999-01-01 00:00:00');
        $this->assertSame($expected, $this->after($rule, '2026-12-01T00:00:00Z', 5));
        Carbon::setTestNow('2046-06-01 00:00:00');
        $this->assertSame($expected, $this->after($rule, '2026-12-01T00:00:00Z', 5));
    }

    public function test_it_does_not_depend_on_the_default_time_zone_of_php(): void
    {
        $dst = $this->rule(['time' => '02:30', 'tz' => 'America/New_York', 'start' => '2026-03-07']);
        $fall = $this->rule(['time' => '01:30', 'tz' => 'Europe/London', 'start' => '2026-10-24']);
        $hourly = $this->rule(['freq' => 'hourly', 'time' => '00:30', 'tz' => 'America/New_York', 'start' => '2026-03-08']);
        $expected = [$this->after($dst, '2026-03-01T00:00:00Z', 3), $this->after($fall, '2026-10-01T00:00:00Z', 3), $this->after($hourly, '2026-03-08T00:00:00Z', 5)];

        foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago', 'America/New_York', 'Australia/Lord_Howe', 'UTC'] as $zone) {
            date_default_timezone_set($zone);
            $this->assertSame($expected, [$this->after($dst, '2026-03-01T00:00:00Z', 3), $this->after($fall, '2026-10-01T00:00:00Z', 3), $this->after($hourly, '2026-03-08T00:00:00Z', 5)], "default zone {$zone}");
            $this->assertSame('2026-03-08T07:30:00Z', $this->z($this->calculator->localToUtc('2026-03-08', '02:30', 'America/New_York')), "default zone {$zone}");
        }
    }

    public function test_the_same_answer_from_a_fresh_calculator_and_a_warm_one(): void
    {
        $rule = $this->rule(['time' => '02:30', 'tz' => 'America/New_York', 'start' => '2026-03-07']);

        $first = $this->after($rule, '2026-03-01T00:00:00Z', 3);
        $second = (new ScheduleCalculator())->upcoming($rule, $this->at('2026-03-01T00:00:00Z'), 3);

        $this->assertSame($first, $this->zs($second));
    }
}
