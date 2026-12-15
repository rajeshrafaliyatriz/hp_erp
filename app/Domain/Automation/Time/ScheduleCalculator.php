<?php

declare(strict_types=1);

namespace App\Domain\Automation\Time;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Turns a ScheduleRule into instants (Docs/platform-services/workflows-schedules/CONTRACT.md section 5). Pure: no database, no framework, and it never reads
 * the clock or PHP's default time zone; every instant it works with comes in as an argument. All results are UTC.
 *
 * What a rule means: the rule picks LOCAL calendar dates (and a local time of day in the rule's zone); each pick is turned into one UTC instant by
 * localToUtc(). The one exception is `hourly`, which counts ELAPSED hours from its anchor and so never meets a daylight-saving change at all.
 *
 * Daylight saving (the RFC 5545 convention, also Python's PEP 495 fold=0), the only place it is decided:
 *  - a local time that does NOT exist (clocks spring forward) uses the UTC offset from before the gap: 02:30 on 2026-03-08 in New York is 07:30 UTC, the
 *    same instant as 03:30 EDT;
 *  - a local time that happens TWICE (clocks fall back) is the FIRST of the two: 01:30 on 2026-11-01 in New York is 05:30 UTC (EDT), not 06:30 UTC (EST).
 * PHP's own constructor is not used for this: it picks the first time in New York but the second in London and Lord Howe.
 *
 * Speed and termination: no unbounded loop. A rule without `count` jumps arithmetically to the period that holds the instant asked about, so a rule that
 * started ten years ago costs the same as one that started today. A rule with `count` (at most 10,000) is walked from its first occurrence. A rule that
 * matches nothing (a yearly rule on 30 February) is cut off 20 years after the instant asked about, and next() answers null.
 */
final class ScheduleCalculator
{
    private const DAY = 86400;

    /** next() looks this many years past the instant it is given, and no further (upcoming() chains next(), so each of its steps gets its own 20 years). */
    private const HORIZON_YEARS = 20;

    /** The most dates upcoming() returns, whatever it is asked for, so that a rule that never ends cannot make it run away. */
    private const UPCOMING_LIMIT = 1000;

    private const WEEKDAY_INDEX = ['MO' => 0, 'TU' => 1, 'WE' => 2, 'TH' => 3, 'FR' => 4, 'SA' => 5, 'SU' => 6];

    private const SEGMENT_CACHE_LIMIT = 4000;

    /** @var array<string, array{0: list<int>, 1: list<int>}> "zone|year" => [segment start instants, UTC offsets in force from each]; filled on first use */
    private static array $segments = [];

    /**
     * The UTC instant of a local date and time in a zone, by the daylight-saving convention described on the class.
     *
     * @param  string  $date  'YYYY-MM-DD'
     * @param  string  $time  'HH:MM', 24-hour
     * @param  string  $tz  an IANA zone name (a fixed offset such as '+05:30' also works, though a ScheduleRule never holds one)
     *
     * @throws \InvalidArgumentException when the date, the time or the zone is not valid
     */
    public function localToUtc(string $date, string $time, string $tz): CarbonImmutable
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $d) !== 1 || ! checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
            throw new \InvalidArgumentException("The date must be a real date written year-month-day, for example 2026-12-21; got '{$date}'.");
        }
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $t) !== 1) {
            throw new \InvalidArgumentException("The time must be hours and minutes on a 24-hour clock, for example 09:30; got '{$time}'.");
        }
        try {
            new \DateTimeZone($tz);
        } catch (\Throwable) {
            throw new \InvalidArgumentException("The time zone '{$tz}' is not recognised.");
        }
        $wall = self::daysFromCivil((int) $d[1], (int) $d[2], (int) $d[3]) * self::DAY + (int) $t[1] * 3600 + (int) $t[2] * 60;

        return self::instant(self::resolve($wall, $tz));
    }

    /**
     * The first occurrence STRICTLY after $afterUtc, in UTC; null when the rule is finished or has none in the 20 years after $afterUtc.
     */
    public function next(ScheduleRule $rule, CarbonInterface $afterUtc): ?CarbonImmutable
    {
        $after = $afterUtc->getTimestamp();
        $found = self::occurrences($rule, $after, self::horizon($after), 1);

        return $found === [] ? null : self::instant($found[0]);
    }

    /**
     * Every occurrence with $afterUtc < t <= $toUtc, ascending, at most $limit of them.
     *
     * @return list<CarbonImmutable>
     */
    public function between(ScheduleRule $rule, CarbonInterface $afterUtc, CarbonInterface $toUtc, int $limit = 1000): array
    {
        return array_map(self::instant(...), self::occurrences($rule, $afterUtc->getTimestamp(), $toUtc->getTimestamp(), $limit));
    }

    /**
     * The next $n occurrences after $afterUtc (at most 1,000): each one is found the way next() finds it from the one before, so a rule that repeats every
     * ten years still gives five dates. Fewer come back when the rule runs out, or has nothing in the 20 years after the last one.
     *
     * @return list<CarbonImmutable>
     */
    public function upcoming(ScheduleRule $rule, CarbonInterface $afterUtc, int $n = 5): array
    {
        $n = min($n, self::UPCOMING_LIMIT);
        $found = [];
        for ($cursor = $afterUtc->getTimestamp(); count($found) < $n; $cursor = end($found)) {
            $next = self::occurrences($rule, $cursor, self::horizon($cursor), 1);
            if ($next === []) {
                break;
            }
            $found[] = $next[0];
        }

        return array_map(self::instant(...), $found);
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------------
    // Occurrences
    // ---------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * @return list<int> UTC epoch seconds, ascending, with $after < t <= $to
     */
    private static function occurrences(ScheduleRule $rule, int $after, int $to, int $limit): array
    {
        if ($limit < 1 || $to <= $after) {
            return [];
        }

        return $rule->freq === 'hourly' ? self::hourly($rule, $after, $to, $limit) : self::dated($rule, $after, $to, $limit);
    }

    /**
     * once, daily, weekly, monthly and yearly: the rule picks local dates, each one becomes one instant.
     *
     * @return list<int>
     */
    private static function dated(ScheduleRule $rule, int $after, int $to, int $limit): array
    {
        $tz = $rule->tz;
        $startDay = self::dayNumber($rule->start);
        $untilDay = $rule->until === null ? null : self::dayNumber($rule->until);
        $count = $rule->count;
        $seconds = self::secondsOfDay($rule->time);

        // An occurrence on local date D cannot be later than $after unless D is within two days of $after's own local date (offsets never differ by a day), and
        // none on a date after $to's local date (plus one, for the same reason) can be on or before $to.
        $minDay = self::floorDiv($after + self::offsetAt($tz, $after), self::DAY) - 2;
        $maxDay = self::floorDiv($to + self::offsetAt($tz, $to), self::DAY) + 1;
        if ($untilDay !== null && $untilDay < $maxDay) {
            $maxDay = $untilDay;
        }

        // A counted rule has to be walked from its first date to know which occurrence is which; any other rule jumps straight to the dates that matter.
        $found = [];
        $ordinal = 0;
        foreach (self::dates($rule, $startDay, $count === null ? $minDay : $startDay, $maxDay) as $day) {
            if ($count !== null && ++$ordinal > $count) {
                break;
            }
            if ($day < $minDay) {
                continue;
            }
            $instant = self::resolve($day * self::DAY + $seconds, $tz);
            if ($instant <= $after) {
                continue;
            }
            if ($instant > $to) {
                break;
            }
            $found[] = $instant;
            if (count($found) >= $limit) {
                break;
            }
        }

        return $found;
    }

    /**
     * hourly: elapsed hours from the anchor (the start date at the rule's time), so a daylight-saving change cannot add or drop one. `until` is the LOCAL date
     * of the occurrence, so an occurrence is kept or dropped one at a time rather than the loop stopping at the first date past it.
     *
     * @return list<int>
     */
    private static function hourly(ScheduleRule $rule, int $after, int $to, int $limit): array
    {
        $tz = $rule->tz;
        $anchor = self::resolve(self::dayNumber($rule->start) * self::DAY + self::secondsOfDay($rule->time), $tz);
        $step = $rule->interval * 3600;
        $untilDay = $rule->until === null ? null : self::dayNumber($rule->until);
        // From this instant on, no local date can still be on or before `until` (no offset is a day or more), so the loop can stop.
        $bound = $untilDay === null ? PHP_INT_MAX : ($untilDay + 2) * self::DAY;

        $found = [];
        for ($k = $after < $anchor ? 0 : intdiv($after - $anchor, $step) + 1; ; $k++) {
            if ($rule->count !== null && $k >= $rule->count) {
                break;
            }
            $instant = $anchor + $k * $step;
            if ($instant > $to || $instant >= $bound) {
                break;
            }
            if ($untilDay !== null && self::floorDiv($instant + self::offsetAt($tz, $instant), self::DAY) > $untilDay) {
                continue;
            }
            $found[] = $instant;
            if (count($found) >= $limit) {
                break;
            }
        }

        return $found;
    }

    /**
     * The local dates the rule selects, as epoch-day numbers, ascending: none before the start date or before $fromDay, none after $toDay. Whole periods that
     * end before $fromDay are skipped by arithmetic, so $fromDay far from the start costs nothing. Weeks start on Monday and the week that holds the start date
     * is week 0; the month and the year that hold it are month 0 and year 0 (RFC 5545 with WKST=MO). A day that a month does not have is skipped, not moved.
     *
     * @return \Generator<int, int>
     */
    private static function dates(ScheduleRule $rule, int $startDay, int $fromDay, int $toDay): \Generator
    {
        $interval = $rule->interval;

        switch ($rule->freq) {
            case 'once':
                if ($startDay >= $fromDay && $startDay <= $toDay) {
                    yield $startDay;
                }

                return;

            case 'daily':
                $skip = $fromDay > $startDay ? intdiv($fromDay - $startDay + $interval - 1, $interval) : 0;
                for ($day = $startDay + $skip * $interval; $day <= $toDay; $day += $interval) {
                    yield $day;
                }

                return;

            case 'weekly':
                $offsets = array_map(static fn (string $code): int => self::WEEKDAY_INDEX[$code], $rule->byweekday);
                $week0 = $startDay - self::weekdayIndex($startDay); // the Monday of week 0
                $week = $fromDay > $startDay ? self::floorDiv(self::floorDiv($fromDay - $week0, 7), $interval) * $interval : 0;
                for (;; $week += $interval) {
                    $monday = $week0 + 7 * $week;
                    if ($monday > $toDay) {
                        return;
                    }
                    foreach ($offsets as $offset) {
                        $day = $monday + $offset;
                        if ($day < $startDay || $day < $fromDay) {
                            continue;
                        }
                        if ($day > $toDay) {
                            return;
                        }
                        yield $day;
                    }
                }

                // no break needed: the loop above only ends by return

            case 'monthly':
                [$startYear, $startMonth] = self::civil($startDay);
                $month0 = $startYear * 12 + $startMonth - 1;
                $index = 0;
                if ($fromDay > $startDay) {
                    [$fromYear, $fromMonth] = self::civil($fromDay);
                    $index = self::floorDiv($fromYear * 12 + $fromMonth - 1 - $month0, $interval) * $interval;
                }
                for (;; $index += $interval) {
                    $total = $month0 + $index;
                    $year = intdiv($total, 12);
                    $month = $total % 12 + 1;
                    $first = self::daysFromCivil($year, $month, 1);
                    if ($first > $toDay) {
                        return;
                    }
                    foreach (self::datesInMonth($rule, $year, $month, $first) as $day) {
                        if ($day < $startDay || $day < $fromDay) {
                            continue;
                        }
                        if ($day > $toDay) {
                            return;
                        }
                        yield $day;
                    }
                }

            case 'yearly':
                [$startYear] = self::civil($startDay);
                $index = 0;
                if ($fromDay > $startDay) {
                    [$fromYear] = self::civil($fromDay);
                    $index = self::floorDiv($fromYear - $startYear, $interval) * $interval;
                }
                for (;; $index += $interval) {
                    $year = $startYear + $index;
                    if (self::daysFromCivil($year, 1, 1) > $toDay) {
                        return;
                    }
                    $daysInMonth = self::daysInMonth($year, (int) $rule->month);
                    $dayOfMonth = $rule->bymonthday[0] === -1 ? $daysInMonth : $rule->bymonthday[0];
                    if ($dayOfMonth > $daysInMonth) {
                        continue; // 29 February in a year that is not a leap year, 30 February always: skipped, not moved
                    }
                    $day = self::daysFromCivil($year, (int) $rule->month, $dayOfMonth);
                    if ($day < $startDay || $day < $fromDay) {
                        continue;
                    }
                    if ($day > $toDay) {
                        return;
                    }
                    yield $day;
                }
        }
    }

    /**
     * The dates one month of a monthly rule selects, ascending: the listed days of the month (31 in a 30-day month is skipped, -1 is the last day), or the
     * first to fourth or last given weekday.
     *
     * @return list<int>
     */
    private static function datesInMonth(ScheduleRule $rule, int $year, int $month, int $first): array
    {
        $daysInMonth = self::daysInMonth($year, $month);

        if ($rule->bysetpos !== null) {
            $weekday = self::WEEKDAY_INDEX[$rule->byweekday[0]];
            if ($rule->bysetpos > 0) {
                return [$first + self::floorMod($weekday - self::weekdayIndex($first), 7) + 7 * ($rule->bysetpos - 1)];
            }
            $last = $first + $daysInMonth - 1;

            return [$last - self::floorMod(self::weekdayIndex($last) - $weekday, 7)];
        }

        $days = [];
        foreach ($rule->bymonthday as $dayOfMonth) {
            $dayOfMonth = $dayOfMonth === -1 ? $daysInMonth : $dayOfMonth;
            if ($dayOfMonth > $daysInMonth) {
                continue;
            }
            $day = $first + $dayOfMonth - 1;
            if ($days === [] || $days[array_key_last($days)] < $day) { // "31" and "the last day" can be the same day: once
                $days[] = $day;
            }
        }

        return $days;
    }

    /** 20 years after an instant (29 February moves to 28 February where the later year has none). */
    private static function horizon(int $after): int
    {
        [$year, $month, $day] = self::civil(self::floorDiv($after, self::DAY));
        $year += self::HORIZON_YEARS;

        return self::daysFromCivil($year, $month, min($day, self::daysInMonth($year, $month))) * self::DAY + self::floorMod($after, self::DAY);
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------------
    // Local time to UTC (the daylight-saving policy lives here and nowhere else)
    // ---------------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * @param  int  $wall  the local date and time read as if it were UTC (epoch seconds)
     * @return int the UTC instant, by the convention described on the class
     */
    private static function resolve(int $wall, string $tz): int
    {
        [$starts, $offsets] = self::segments($tz, self::civil(self::floorDiv($wall, self::DAY))[0]);
        $last = count($starts) - 1;

        // Each stretch of time with one UTC offset gives one candidate (wall - offset); it is real only if it falls inside its own stretch. Two real candidates
        // mean the clocks went back over this time: the earlier one is the first time it happened.
        $first = null;
        for ($i = 0; $i <= $last; $i++) {
            $candidate = $wall - $offsets[$i];
            if ($candidate >= $starts[$i] && ($i === $last || $candidate < $starts[$i + 1]) && ($first === null || $candidate < $first)) {
                $first = $candidate;
            }
        }
        if ($first !== null) {
            return $first;
        }

        // No real candidate: the clocks went forward over this time, so it never happened. Use the offset from before the gap.
        for ($i = 1; $i <= $last; $i++) {
            if ($wall >= $starts[$i] + $offsets[$i - 1] && $wall < $starts[$i] + $offsets[$i]) {
                return $wall - $offsets[$i - 1];
            }
        }

        return $wall - $offsets[0]; // cannot happen with real zone data; the wall time is far from every change
    }

    /** The UTC offset in seconds in force at a UTC instant. */
    private static function offsetAt(string $tz, int $instant): int
    {
        [$starts, $offsets] = self::segments($tz, self::civil(self::floorDiv($instant, self::DAY))[0]);
        $i = count($starts) - 1;
        while ($i > 0 && $starts[$i] > $instant) {
            $i--;
        }

        return $offsets[$i];
    }

    /**
     * The UTC offsets in force from the start of the year before $year to the end of the year after it, as parallel lists: the instant each stretch starts and
     * its offset in seconds. Read once per zone and year from PHP's time-zone data (getTransitions, which also answers beyond 2037) and kept.
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    private static function segments(string $tz, int $year): array
    {
        $key = $tz . '|' . $year;
        if (isset(self::$segments[$key])) {
            return self::$segments[$key];
        }
        if (count(self::$segments) >= self::SEGMENT_CACHE_LIMIT) {
            self::$segments = [];
        }

        $zone = new \DateTimeZone($tz);
        $begin = self::daysFromCivil($year - 1, 1, 1) * self::DAY;
        $end = self::daysFromCivil($year + 2, 1, 1) * self::DAY;
        $transitions = $zone->getTransitions($begin, $end);

        $starts = [];
        $offsets = [];
        if (is_array($transitions) && $transitions !== []) {
            foreach ($transitions as $transition) {
                $starts[] = (int) $transition['ts'];
                $offsets[] = (int) $transition['offset'];
            }
        } else { // a zone with no history to list (a fixed offset)
            $starts[] = $begin;
            $offsets[] = $zone->getOffset(new \DateTimeImmutable('@' . $begin));
        }

        return self::$segments[$key] = [$starts, $offsets];
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------------
    // Small calendar arithmetic on whole numbers (days counted from 1970-01-01, proleptic Gregorian; no PHP date functions, so no default time zone)
    // ---------------------------------------------------------------------------------------------------------------------------------------------------

    private static function instant(int $epochSeconds): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp($epochSeconds, 'UTC');
    }

    /** 'YYYY-MM-DD' (already validated by ScheduleRule) as a day number. */
    private static function dayNumber(string $date): int
    {
        return self::daysFromCivil((int) substr($date, 0, 4), (int) substr($date, 5, 2), (int) substr($date, 8, 2));
    }

    /** 'HH:MM' (already validated by ScheduleRule) as seconds after midnight. */
    private static function secondsOfDay(string $time): int
    {
        return (int) substr($time, 0, 2) * 3600 + (int) substr($time, 3, 2) * 60;
    }

    /** 0 for Monday to 6 for Sunday (day 0, 1970-01-01, was a Thursday). */
    private static function weekdayIndex(int $day): int
    {
        return self::floorMod($day + 3, 7);
    }

    private static function floorDiv(int $a, int $b): int
    {
        $quotient = intdiv($a, $b);

        return ($a % $b !== 0 && ($a < 0) !== ($b < 0)) ? $quotient - 1 : $quotient;
    }

    private static function floorMod(int $a, int $b): int
    {
        return $a - self::floorDiv($a, $b) * $b;
    }

    private static function isLeapYear(int $year): bool
    {
        return ($year % 4 === 0 && $year % 100 !== 0) || $year % 400 === 0;
    }

    private static function daysInMonth(int $year, int $month): int
    {
        return match ($month) {
            2 => self::isLeapYear($year) ? 29 : 28,
            4, 6, 9, 11 => 30,
            default => 31,
        };
    }

    /** Day number of a calendar date (Howard Hinnant's days_from_civil). */
    private static function daysFromCivil(int $year, int $month, int $day): int
    {
        $year -= $month <= 2 ? 1 : 0;
        $era = intdiv($year >= 0 ? $year : $year - 399, 400);
        $yearOfEra = $year - $era * 400;
        $dayOfYear = intdiv(153 * ($month + ($month > 2 ? -3 : 9)) + 2, 5) + $day - 1;
        $dayOfEra = $yearOfEra * 365 + intdiv($yearOfEra, 4) - intdiv($yearOfEra, 100) + $dayOfYear;

        return $era * 146097 + $dayOfEra - 719468;
    }

    /**
     * Calendar date of a day number (Howard Hinnant's civil_from_days).
     *
     * @return array{0: int, 1: int, 2: int} year, month, day
     */
    private static function civil(int $days): array
    {
        $days += 719468;
        $era = intdiv($days >= 0 ? $days : $days - 146096, 146097);
        $dayOfEra = $days - $era * 146097;
        $yearOfEra = intdiv($dayOfEra - intdiv($dayOfEra, 1460) + intdiv($dayOfEra, 36524) - intdiv($dayOfEra, 146096), 365);
        $dayOfYear = $dayOfEra - (365 * $yearOfEra + intdiv($yearOfEra, 4) - intdiv($yearOfEra, 100));
        $monthIndex = intdiv(5 * $dayOfYear + 2, 153);
        $month = $monthIndex < 10 ? $monthIndex + 3 : $monthIndex - 9;

        return [$yearOfEra + $era * 400 + ($month <= 2 ? 1 : 0), $month, $dayOfYear - intdiv(153 * $monthIndex + 2, 5) + 1];
    }
}
