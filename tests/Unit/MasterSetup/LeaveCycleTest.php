<?php

namespace Tests\Unit\MasterSetup;

use App\Services\Leave\Policy\LeaveCycle;
use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The leave year and the calendar arithmetic under the leave engine, worked out by hand for start months 1 (January), 4 (April), 7 (July) and 12 (December), the last day of a year, and
 * the leap day. The day arithmetic is also swept against PHP's own `DateTimeImmutable` over 110 years (every day of 1990 to 2100, leap years 1992 ... 2096 and the non-leap 2100 included), so a slip in the integer calendar cannot hide.
 */
class LeaveCycleTest extends TestCase
{
    /** @return iterable<string, array{0: int, 1: string, 2: string, 3: string}> start month, date, expected start, expected end */
    public static function bounds(): iterable
    {
        // start month 4 (the module's long-standing April year)
        yield 'apr: mid year' => [4, '2026-09-15', '2026-04-01', '2027-03-31'];
        yield 'apr: first day' => [4, '2026-04-01', '2026-04-01', '2027-03-31'];
        yield 'apr: last day' => [4, '2027-03-31', '2026-04-01', '2027-03-31'];
        yield 'apr: day after the last day' => [4, '2027-04-01', '2027-04-01', '2028-03-31'];
        yield 'apr: january belongs to the year that began the April before' => [4, '2026-01-10', '2025-04-01', '2026-03-31'];
        yield 'apr: leap day is in the year ending 31 Mar 2028' => [4, '2028-02-29', '2027-04-01', '2028-03-31'];
        yield 'apr: day before the leap day' => [4, '2028-02-28', '2027-04-01', '2028-03-31'];
        yield 'apr: 1 Mar after the leap day' => [4, '2028-03-01', '2027-04-01', '2028-03-31'];
        // start month 1 (calendar year)
        yield 'jan: mid year' => [1, '2026-06-30', '2026-01-01', '2026-12-31'];
        yield 'jan: first day' => [1, '2026-01-01', '2026-01-01', '2026-12-31'];
        yield 'jan: last day' => [1, '2026-12-31', '2026-01-01', '2026-12-31'];
        yield 'jan: leap year runs to 31 Dec' => [1, '2028-02-29', '2028-01-01', '2028-12-31'];
        // start month 7 (July-June)
        yield 'jul: first day' => [7, '2026-07-01', '2026-07-01', '2027-06-30'];
        yield 'jul: last day' => [7, '2026-06-30', '2025-07-01', '2026-06-30'];
        yield 'jul: leap day' => [7, '2028-02-29', '2027-07-01', '2028-06-30'];
        yield 'jul: december' => [7, '2026-12-25', '2026-07-01', '2027-06-30'];
        // start month 12 (December-November)
        yield 'dec: first day' => [12, '2026-12-01', '2026-12-01', '2027-11-30'];
        yield 'dec: last day' => [12, '2026-11-30', '2025-12-01', '2026-11-30'];
        yield 'dec: 31 Dec' => [12, '2026-12-31', '2026-12-01', '2027-11-30'];
        yield 'dec: january' => [12, '2027-01-01', '2026-12-01', '2027-11-30'];
        // start month 3 and 2: the year END can be the leap day
        yield 'mar: the year ends on the leap day' => [3, '2028-02-29', '2027-03-01', '2028-02-29'];
        yield 'mar: the next year ends 28 Feb' => [3, '2028-03-01', '2028-03-01', '2029-02-28'];
        yield 'feb: start on 1 Feb, ends 31 Jan' => [2, '2028-02-29', '2028-02-01', '2029-01-31'];
    }

    #[DataProvider('bounds')]
    public function test_the_leave_year_containing_a_date(int $startMonth, string $date, string $start, string $end): void
    {
        $this->assertSame(['start' => $start, 'end' => $end], LeaveCycle::bounds($startMonth, $date));
    }

    public function test_every_day_of_four_years_belongs_to_exactly_one_contiguous_leave_year_for_every_start_month(): void
    {
        for ($month = 1; $month <= 12; $month++) {
            $date = new DateTimeImmutable('2026-01-01');
            $last = new DateTimeImmutable('2029-12-31');
            $previous = null;
            while ($date <= $last) {
                $iso = $date->format('Y-m-d');
                $b = LeaveCycle::bounds($month, $iso);

                $this->assertLessThanOrEqual($iso, $b['start'], "start month $month, $iso");
                $this->assertGreaterThanOrEqual($iso, $b['end'], "start month $month, $iso");
                $this->assertSame(sprintf('%02d-01', $month), substr($b['start'], 5), "start month $month, $iso: a year starts on the 1st of the start month");
                $length = LeaveCycle::daysBetween($b['start'], $b['end']) + 1;
                $this->assertContains($length, [365, 366], "start month $month, $iso: length $length");
                $this->assertSame($b['end'], LeaveCycle::endOfMonth($b['end']), 'a year ends on the last day of a month');

                if ($previous !== null && $previous['end'] !== $b['end']) {
                    // the day after the last day of a year starts the next one
                    $this->assertSame(LeaveCycle::addDays($previous['end'], 1), $b['start'], "start month $month, $iso");
                    $this->assertSame($iso, $b['start']);
                }
                $previous = $b;
                $date = $date->add(new DateInterval('P1D'));
            }
        }
    }

    #[DataProvider('badStartMonths')]
    public function test_a_start_month_outside_1_to_12_is_refused(int $month): void
    {
        $this->expectException(InvalidArgumentException::class);
        LeaveCycle::bounds($month, '2026-09-15');
    }

    /** @return iterable<string, array{0: int}> */
    public static function badStartMonths(): iterable
    {
        yield 'zero' => [0];
        yield 'thirteen' => [13];
        yield 'negative' => [-4];
    }

    #[DataProvider('badDates')]
    public function test_a_date_that_is_not_a_real_date_is_refused(string $date): void
    {
        $this->assertFalse(LeaveCycle::isDate($date));
        $this->expectException(InvalidArgumentException::class);
        LeaveCycle::bounds(4, $date);
    }

    /** @return iterable<string, array{0: string}> */
    public static function badDates(): iterable
    {
        yield 'empty' => [''];
        yield 'not a date' => ['soon'];
        yield 'day 30 of february' => ['2026-02-30'];
        yield 'leap day in a common year' => ['2027-02-29'];
        yield 'month 13' => ['2026-13-01'];
        yield 'single digits' => ['2026-6-5'];
        yield 'with a time' => ['2026-06-05 10:00:00'];
        yield 'mariadb zero date' => ['0000-00-00'];
        yield 'slashes' => ['05/06/2026'];
    }

    // ── startMonthOf ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    #[DataProvider('payloads')]
    public function test_the_start_month_of_a_payload(mixed $value, int $expected): void
    {
        $this->assertSame($expected, LeaveCycle::startMonthOf(['cycle_start_month' => $value]));
    }

    /** @return iterable<string, array{0: mixed, 1: int}> */
    public static function payloads(): iterable
    {
        yield 'january' => [1, 1];
        yield 'july' => [7, 7];
        yield 'december' => [12, 12];
        yield 'a digit string' => ['7', 7];
        yield 'zero falls back to April' => [0, 4];
        yield 'thirteen falls back' => [13, 4];
        yield 'a fraction falls back' => [7.5, 4];
        yield 'words fall back' => ['july', 4];
        yield 'null falls back' => [null, 4];
        yield 'true falls back' => [true, 4];
    }

    public function test_a_payload_without_the_setting_starts_in_april(): void
    {
        $this->assertSame(4, LeaveCycle::startMonthOf([]));
        $this->assertSame(4, LeaveCycle::startMonthOf(['leave_types' => []]));
    }

    // ── calendar helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    #[DataProvider('monthAdditions')]
    public function test_adding_months_clamps_to_the_last_day_of_the_month(string $date, int $n, string $expected): void
    {
        $this->assertSame($expected, LeaveCycle::addMonths($date, $n));
    }

    /** @return iterable<string, array{0: string, 1: int, 2: string}> */
    public static function monthAdditions(): iterable
    {
        yield '31 Jan + 1 is the end of Feb, not 3 Mar' => ['2027-01-31', 1, '2027-02-28'];
        yield '31 Jan + 1 in a leap year' => ['2028-01-31', 1, '2028-02-29'];
        yield '29 Feb + 12 lands on 28 Feb' => ['2028-02-29', 12, '2029-02-28'];
        yield '29 Feb + 48 is the next leap day' => ['2028-02-29', 48, '2032-02-29'];
        yield '31 Mar - 1 is the end of Feb' => ['2027-03-31', -1, '2027-02-28'];
        yield '31 Aug + 1 is 30 Sep' => ['2026-08-31', 1, '2026-09-30'];
        yield 'plain' => ['2026-04-01', 3, '2026-07-01'];
        yield 'across the year' => ['2026-11-15', 3, '2027-02-15'];
        yield 'twelve months' => ['2026-04-01', 12, '2027-04-01'];
        yield 'backwards across the year' => ['2026-02-10', -3, '2025-11-10'];
        yield 'two years back' => ['2026-04-01', -24, '2024-04-01'];
        yield 'zero' => ['2026-04-30', 0, '2026-04-30'];
    }

    public function test_adding_days_and_counting_days_agree_with_the_php_calendar_for_110_years(): void
    {
        $date = new DateTimeImmutable('1990-01-01');
        $last = new DateTimeImmutable('2100-12-31');
        $step = new DateInterval('P1D');
        $checked = 0;
        while ($date <= $last) {
            $iso = $date->format('Y-m-d');
            $this->assertSame($date->add($step)->format('Y-m-d'), LeaveCycle::addDays($iso, 1), "$iso + 1");
            $this->assertSame($date->sub($step)->format('Y-m-d'), LeaveCycle::addDays($iso, -1), "$iso - 1");
            if ($checked % 37 === 0) {
                $this->assertSame($date->add(new DateInterval('P400D'))->format('Y-m-d'), LeaveCycle::addDays($iso, 400), "$iso + 400");
                $this->assertSame(400, LeaveCycle::daysBetween($iso, LeaveCycle::addDays($iso, 400)));
                $this->assertSame(-1, LeaveCycle::daysBetween(LeaveCycle::addDays($iso, 1), $iso));
            }
            $this->assertSame((int) $date->format('t'), LeaveCycle::daysInMonth((int) $date->format('Y'), (int) $date->format('n')), $iso);
            $this->assertSame($date->format('Y-m-t'), LeaveCycle::endOfMonth($iso), $iso);
            $date = $date->add($step);
            $checked++;
        }
        $this->assertGreaterThan(40000, $checked);
    }

    public function test_days_between_counts_the_leap_day(): void
    {
        $this->assertSame(365, LeaveCycle::daysBetween('2026-04-01', '2027-04-01'));
        $this->assertSame(366, LeaveCycle::daysBetween('2027-04-01', '2028-04-01'));
        $this->assertSame(0, LeaveCycle::daysBetween('2026-04-01', '2026-04-01'));
        $this->assertSame(1, LeaveCycle::daysBetween('2028-02-28', '2028-02-29'));
        $this->assertSame(2, LeaveCycle::daysBetween('2028-02-28', '2028-03-01'));
        $this->assertSame(1, LeaveCycle::daysBetween('2027-02-28', '2027-03-01'));
    }

    public function test_leap_years_follow_the_gregorian_rule(): void
    {
        $this->assertSame(29, LeaveCycle::daysInMonth(2028, 2));
        $this->assertSame(28, LeaveCycle::daysInMonth(2027, 2));
        $this->assertSame(28, LeaveCycle::daysInMonth(1900, 2));
        $this->assertSame(29, LeaveCycle::daysInMonth(1992, 2));
        $this->assertSame(29, LeaveCycle::daysInMonth(2000, 2));
        $this->assertSame(28, LeaveCycle::daysInMonth(2100, 2));
        $this->assertSame(31, LeaveCycle::daysInMonth(2026, 12));
        $this->assertSame(30, LeaveCycle::daysInMonth(2026, 11));
    }

    #[DataProvider('monthsOfService')]
    public function test_whole_months_of_service(string $join, string $date, int $expected): void
    {
        $this->assertSame($expected, LeaveCycle::monthsCompleted($join, $date), "joined $join, on $date");
    }

    /** @return iterable<string, array{0: string, 1: string, 2: int}> */
    public static function monthsOfService(): iterable
    {
        yield 'the join day itself' => ['2026-04-01', '2026-04-01', 0];
        yield 'one day before the first month is done' => ['2026-04-01', '2026-04-30', 0];
        yield 'exactly one month' => ['2026-04-01', '2026-05-01', 1];
        yield 'exactly six months' => ['2026-04-15', '2026-10-15', 6];
        yield 'one day short of six months' => ['2026-04-15', '2026-10-14', 5];
        yield 'before the join date' => ['2026-04-15', '2026-04-14', 0];
        yield 'joined 31 Jan: 27 Feb is not a month' => ['2027-01-31', '2027-02-27', 0];
        yield 'joined 31 Jan: 28 Feb is a month (clamped)' => ['2027-01-31', '2027-02-28', 1];
        yield 'joined 31 Jan: 30 Mar is still one' => ['2027-01-31', '2027-03-30', 1];
        yield 'joined 31 Jan: 31 Mar is two' => ['2027-01-31', '2027-03-31', 2];
        yield 'joined 31 Jan in a leap year: 28 Feb is not yet' => ['2028-01-31', '2028-02-28', 0];
        yield 'joined 31 Jan in a leap year: 29 Feb is' => ['2028-01-31', '2028-02-29', 1];
        yield 'joined on the leap day: one year later is 28 Feb' => ['2028-02-29', '2029-02-28', 12];
        yield 'joined on the leap day: the day before' => ['2028-02-29', '2029-02-27', 11];
        yield 'joined on the leap day: 29 Mar is one month' => ['2028-02-29', '2028-03-29', 1];
        yield 'fifteen years' => ['2011-06-10', '2026-06-10', 180];
    }

    public function test_check_returns_a_good_date_and_refuses_a_bad_one(): void
    {
        $this->assertSame('2028-02-29', LeaveCycle::check('2028-02-29'));
        $this->assertTrue(LeaveCycle::isDate('2026-12-31'));
        $this->assertFalse(LeaveCycle::isDate('2026-12-32'));
        $this->assertSame([2028, 2, 29], LeaveCycle::parse('2028-02-29'));
        $this->expectException(InvalidArgumentException::class);
        LeaveCycle::check('2027-02-29');
    }
}
