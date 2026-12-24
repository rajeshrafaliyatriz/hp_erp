<?php

namespace App\Services\Leave\Policy;

use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Domain\MasterSetup\DbSubjectFacts;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\TenantClock;
use InvalidArgumentException;

/**
 * The leave year (the "cycle") and the small calendar arithmetic the leave engine needs, in plain integers so no timezone, daylight-saving or locale can change an answer.
 *
 * Dates are ISO strings `YYYY-MM-DD` throughout (they sort and compare correctly as strings). The leave year is the organisation's financial year: it starts on the 1st of month S
 * (1 = January ... 12 = December; the default is April, which is what the module has always used) and ends on the last day of the month before.
 *
 * `addMonths` CLAMPS the day to the last day of the target month (31 January + 1 month = 28 or 29 February, never 3 March). That is the meaning the reference calculator fixed
 * (oracle A5): a person who joined on the 31st completes a month at the end of a shorter month.
 */
final class LeaveCycle
{
    public const DEFAULT_START_MONTH = 4;

    /**
     * The leave year that contains `$date`.
     *
     * @return array{start: string, end: string}
     */
    public static function bounds(int $fyStartMonth, string $date): array
    {
        self::assertStartMonth($fyStartMonth);
        [$year, $month] = self::parse($date);
        $startYear = $month >= $fyStartMonth ? $year : $year - 1;
        if ($startYear < 1) {
            throw new InvalidArgumentException("The leave year containing '$date' starts before the year 1.");
        }

        // The year ends on the last day of the month before it starts again: December of the same year when it starts in January, otherwise the month before, a year on.
        $endMonth = $fyStartMonth === 1 ? 12 : $fyStartMonth - 1;
        $endYear = $fyStartMonth === 1 ? $startYear : $startYear + 1;

        return [
            'start' => self::format($startYear, $fyStartMonth, 1),
            'end' => self::format($endYear, $endMonth, self::daysInMonth($endYear, $endMonth)),
        ];
    }

    /** The month the leave year starts in, from a policy payload (`cycle_start_month`). Missing or not a whole number 1..12 gives the default, April. */
    public static function startMonthOf(array $policyPayload): int
    {
        $v = $policyPayload['cycle_start_month'] ?? null;
        if (is_string($v) && $v !== '' && ctype_digit(trim($v))) {
            $v = (int) $v;
        }

        return is_int($v) && $v >= 1 && $v <= 12 ? $v : self::DEFAULT_START_MONTH;
    }

    /**
     * The month the leave year starts in FOR ONE ORGANISATION, as the real leave screens must read it (Track 1c). April, exactly as the module has always had it, unless the organisation's
     * leave engine is on; then the month the organisation-level policy in force today says (`cycle_start_month`; April when there is no such policy). This is the one place the old code
     * asks, so a leave year can never start in two different months on two different screens.
     */
    public static function startMonthFor(int $tenant): int
    {
        if (! LeaveEngineSwitch::isOn($tenant)) {
            return self::DEFAULT_START_MONTH;
        }

        $resolver = new Resolver(new PolicyStore(), new DbSubjectFacts());
        $org = $resolver->organisationDefault($tenant, LeavePolicyArea::KEY, TenantClock::today($tenant));

        return self::startMonthOf($org?->payload ?? []);
    }

    /**
     * The leave year that contains TODAY, for one organisation: its own start month (April unless its leave engine is on) and its own day (`TenantClock`, not the server's). The reader of the two
     * attendance dashboards (Master Setup B15a): they used to take April of this calendar year to March of the next, which from January to March is a year that has not begun.
     *
     * @return array{start: string, end: string}
     */
    public static function currentYearFor(int $tenant): array
    {
        return self::bounds(self::startMonthFor($tenant), TenantClock::today($tenant));
    }

    // ── calendar helpers (public: the accrual and the preview use them; one implementation) ─────────────────────────────────────────────

    /** True for a real calendar date written `YYYY-MM-DD`. */
    public static function isDate(string $date): bool
    {
        if (strlen($date) !== 10 || $date[4] !== '-' || $date[7] !== '-') {
            return false;
        }
        $year = substr($date, 0, 4);
        $month = substr($date, 5, 2);
        $day = substr($date, 8, 2);
        if (! ctype_digit($year) || ! ctype_digit($month) || ! ctype_digit($day)) {
            return false;
        }

        return (int) $year >= 1 && checkdate((int) $month, (int) $day, (int) $year);
    }

    /** The date unchanged when it is a real `YYYY-MM-DD` date; otherwise an exception that says what was wrong. */
    public static function check(string $date): string
    {
        if (! self::isDate($date)) {
            throw new InvalidArgumentException("'$date' is not a date (expected YYYY-MM-DD).");
        }

        return $date;
    }

    /** @return array{0: int, 1: int, 2: int} year, month, day of a valid date */
    public static function parse(string $date): array
    {
        if (! self::isDate($date)) {
            throw new InvalidArgumentException("'$date' is not a date (expected YYYY-MM-DD).");
        }

        return [(int) substr($date, 0, 4), (int) substr($date, 5, 2), (int) substr($date, 8, 2)];
    }

    public static function daysInMonth(int $year, int $month): int
    {
        return match ($month) {
            2 => ($year % 4 === 0 && ($year % 100 !== 0 || $year % 400 === 0)) ? 29 : 28,
            4, 6, 9, 11 => 30,
            default => 31,
        };
    }

    /** `$date` plus `$n` calendar months (negative allowed), the day clamped to the target month's last day. */
    public static function addMonths(string $date, int $n): string
    {
        [$year, $month, $day] = self::parse($date);
        $total = $year * 12 + ($month - 1) + $n;
        if ($total < 12) {
            throw new InvalidArgumentException("Adding $n months to '$date' goes before the year 1.");
        }
        $y = intdiv($total, 12);
        $m = $total % 12 + 1;

        return self::format($y, $m, min($day, self::daysInMonth($y, $m)));
    }

    /** `$date` plus `$n` days (negative allowed). */
    public static function addDays(string $date, int $n): string
    {
        return self::fromDayNumber(self::toDayNumber($date) + $n);
    }

    /** Whole days from `$from` to `$to` (negative when `$to` is earlier). */
    public static function daysBetween(string $from, string $to): int
    {
        return self::toDayNumber($to) - self::toDayNumber($from);
    }

    /** The last day of the month `$date` falls in. */
    public static function endOfMonth(string $date): string
    {
        [$year, $month] = self::parse($date);

        return self::format($year, $month, self::daysInMonth($year, $month));
    }

    /**
     * Whole months of service completed on `$date` by someone who joined on `$join`: the largest k >= 0 with `addMonths($join, k) <= $date` (0 before the join date).
     * Someone who joined on 31 January has completed one month on 28 February (29 in a leap year).
     */
    public static function monthsCompleted(string $join, string $date): int
    {
        if ($date < $join) {
            return 0;
        }
        $j = self::parse($join);
        $d = self::parse($date);
        $k = ($d[0] - $j[0]) * 12 + ($d[1] - $j[1]);
        if (self::addMonths($join, $k) > $date) {
            $k--;
        }

        return max(0, $k);
    }

    // ── internals ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private static function assertStartMonth(int $month): void
    {
        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException("The leave year start month must be 1 to 12, got $month.");
        }
    }

    private static function format(int $year, int $month, int $day): string
    {
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /** Days since 1970-01-01 of a valid date (civil-calendar arithmetic, proleptic Gregorian). */
    private static function toDayNumber(string $date): int
    {
        [$y, $m, $d] = self::parse($date);
        if ($m <= 2) {
            $y--;
        }
        $era = intdiv($y, 400);
        $yoe = $y - $era * 400;
        $doy = intdiv(153 * ($m + ($m > 2 ? -3 : 9)) + 2, 5) + $d - 1;
        $doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;

        return $era * 146097 + $doe - 719468;
    }

    private static function fromDayNumber(int $z): string
    {
        $z += 719468;
        if ($z < 0) {
            throw new InvalidArgumentException('That date is before the year 0.');
        }
        $era = intdiv($z, 146097);
        $doe = $z - $era * 146097;
        $yoe = intdiv($doe - intdiv($doe, 1460) + intdiv($doe, 36524) - intdiv($doe, 146096), 365);
        $doy = $doe - (365 * $yoe + intdiv($yoe, 4) - intdiv($yoe, 100));
        $mp = intdiv(5 * $doy + 2, 153);
        $d = $doy - intdiv(153 * $mp + 2, 5) + 1;
        $m = $mp < 10 ? $mp + 3 : $mp - 9;
        $y = $yoe + $era * 400 + ($m <= 2 ? 1 : 0);

        return self::format($y, $m, $d);
    }
}
