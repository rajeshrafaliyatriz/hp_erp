<?php

namespace App\Domain\Gtm\Booking;

use App\Domain\MasterSetup\TenantClock;
use App\Services\Attendance\ShiftWeek;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The days and hours an organisation can take a call, read from what HR has set up (31 Dec 2026; the owner: "the time and the working days follow what the organisation has set in the HR module:
 * 9 to 6 or 10 to 7, Monday to Saturday or Monday to Sunday").
 *
 * HR keeps a weekly pattern per person (`tbluser`: a flag and an in and out time for each weekday) and named shifts (`hrms_shifts`). An organisation has no single "office hours" row, so this takes the
 * answer the shift merge already used to seed its shifts: THE MOST COMMON WEEKLY PATTERN AMONG THE ACTIVE PEOPLE.
 *   - working days   the days that pattern works;
 *   - hours of a day that pattern's own in and out time for the day, when both are real and the day does not run past midnight; else the most common real in and out pair of that weekday among all
 *                    the active people; else the first active shift master that does not run past midnight; else 09:00 to 18:00;
 *   - nobody has a working day recorded: Monday to Friday, with the hours above, and `source` says `default` (the screens say so in words).
 *
 * Pure of side effects: it only reads, and a host without the tables or columns answers the default instead of failing. `timezone` is the organisation's own (Master Setup, Asia/Kolkata when unset).
 */
final class OfficeHours
{
    public const DEFAULT_START = '09:00';

    public const DEFAULT_END = '18:00';

    private const NAMES = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    /**
     * @return array{timezone: string, source: string, days: array<int, array{start: string, end: string}>, summary: string, business_hours: list<array{days_of_week: list<int>, start_time: string, end_time: string}>}
     *                                                                                                                                                                                                        `days` is keyed by the ISO weekday (1 = Monday ... 7 = Sunday)
     */
    public static function for(int $tenant): array
    {
        $groups = self::groups($tenant);
        $fallback = self::shiftHours($tenant);
        $source = 'default';
        $days = [];

        if ($groups !== []) {
            $top = $groups[0];
            $source = 'hr';
            foreach ($top['week'] as $day) {
                if (! $day['is_working']) {
                    continue;
                }
                $iso = array_search($day['weekday'], array_map('strtolower', self::NAMES), true);
                $iso = $iso === false ? null : (int) $iso;
                if ($iso === null) {
                    continue;
                }
                $days[$iso] = self::window($day['in_time'], $day['out_time']) ?? self::commonHours($groups, $day['weekday']) ?? $fallback;
            }
        }
        if ($days === []) {
            $source = 'default';
            foreach ([1, 2, 3, 4, 5] as $iso) {
                $days[$iso] = $fallback;
            }
        }
        ksort($days);

        return [
            'timezone' => TenantClock::timezone($tenant),
            'source' => $source,
            'days' => $days,
            'summary' => self::summary($days),
            'business_hours' => self::businessHours($days),
        ];
    }

    /**
     * "Monday to Saturday, 10:00 to 19:00"; days with different hours are listed one run at a time ("Monday to Friday, 09:00 to 18:00; Saturday, 09:00 to 14:00").
     *
     * @param  array<int, array{start: string, end: string}>  $days
     */
    public static function summary(array $days): string
    {
        $runs = [];
        foreach ($days as $iso => $hours) {
            $last = array_key_last($runs);
            if ($last !== null && $runs[$last]['to'] === $iso - 1 && $runs[$last]['hours'] === $hours) {
                $runs[$last]['to'] = $iso;

                continue;
            }
            $runs[] = ['from' => $iso, 'to' => $iso, 'hours' => $hours];
        }
        $parts = array_map(function (array $r): string {
            $label = $r['from'] === $r['to'] ? self::NAMES[$r['from']] : self::NAMES[$r['from']].' to '.self::NAMES[$r['to']];

            return $label.', '.$r['hours']['start'].' to '.$r['hours']['end'];
        }, $runs);

        return implode('; ', $parts);
    }

    /**
     * The same days as FullCalendar's `businessHours` (0 = Sunday ... 6 = Saturday), days with the same hours together.
     *
     * @param  array<int, array{start: string, end: string}>  $days
     * @return list<array{days_of_week: list<int>, start_time: string, end_time: string}>
     */
    public static function businessHours(array $days): array
    {
        $byHours = [];
        foreach ($days as $iso => $hours) {
            $key = $hours['start'].'-'.$hours['end'];
            $byHours[$key]['hours'] = $hours;
            $byHours[$key]['days'][] = $iso === 7 ? 0 : $iso;
        }

        return array_values(array_map(fn (array $g): array => ['days_of_week' => $g['days'], 'start_time' => $g['hours']['start'], 'end_time' => $g['hours']['end']], $byHours));
    }

    /** A usable window: both times real and the day does not run past midnight. */
    private static function window(?string $in, ?string $out): ?array
    {
        $a = ShiftWeek::minutes($in);
        $b = ShiftWeek::minutes($out);
        if ($a === null || $b === null || $b <= $a) {
            return null;
        }

        return ['start' => sprintf('%02d:%02d', intdiv($a, 60), $a % 60), 'end' => sprintf('%02d:%02d', intdiv($b, 60), $b % 60)];
    }

    /**
     * The most common usable in and out pair of one weekday among every active person's week, most people first.
     *
     * @param  list<array{week: array, n: int}>  $groups
     */
    private static function commonHours(array $groups, string $weekday): ?array
    {
        $count = [];
        foreach ($groups as $g) {
            foreach ($g['week'] as $day) {
                if ($day['weekday'] !== $weekday || ! $day['is_working']) {
                    continue;
                }
                $w = self::window($day['in_time'], $day['out_time']);
                if ($w !== null) {
                    $key = $w['start'].'|'.$w['end'];
                    $count[$key] = ($count[$key] ?? 0) + $g['n'];
                }
            }
        }
        if ($count === []) {
            return null;
        }
        arsort($count);
        [$start, $end] = explode('|', (string) array_key_first($count));

        return ['start' => $start, 'end' => $end];
    }

    /** The first active shift master that does not run past midnight, else 09:00 to 18:00. */
    private static function shiftHours(int $tenant): array
    {
        try {
            if (Schema::hasTable('hrms_shifts')) {
                $rows = DB::table('hrms_shifts')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->orderBy('id')->limit(10)->get(['start_time', 'end_time']);
                foreach ($rows as $r) {
                    $w = self::window((string) $r->start_time, (string) $r->end_time);
                    if ($w !== null) {
                        return $w;
                    }
                }
            }
        } catch (Throwable) {
            // not readable: the default below
        }

        return ['start' => self::DEFAULT_START, 'end' => self::DEFAULT_END];
    }

    /**
     * The weekly patterns of the active people with at least one working day, the most common first.
     *
     * @return list<array{week: array<int, array{weekday: string, is_working: bool, in_time: ?string, out_time: ?string}>, n: int}>
     */
    private static function groups(int $tenant): array
    {
        try {
            $cols = array_map(fn (string $c): string => '`'.$c.'`', ShiftWeek::columnNames());
            sort($cols);
            $rows = DB::select('SELECT '.implode(',', $cols).', COUNT(*) AS n FROM tbluser WHERE sub_institute_id = ? AND status = 1 AND deleted_at IS NULL GROUP BY '.implode(',', $cols).' ORDER BY n DESC, '.implode(',', $cols).' LIMIT 40', [$tenant]);
        } catch (Throwable) {
            return [];
        }
        $groups = [];
        foreach ($rows as $row) {
            $week = ShiftWeek::fromUserRow($row);
            if (ShiftWeek::hasWorkingDay($week)) {
                $groups[] = ['week' => $week, 'n' => (int) $row->n];
            }
        }

        return $groups;
    }
}
