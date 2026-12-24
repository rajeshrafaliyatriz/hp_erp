<?php

namespace App\Services\Attendance;

/**
 * A working week as plain data, and the one place that converts it to and from the 21 `tbluser`
 * roster columns.
 *
 * ── THE SHAPE ──────────────────────────────────────────────────────────────────────────────────
 * A week is a list of seven entries, Monday first:
 *
 *     ['weekday' => 'monday', 'is_working' => true, 'in_time' => '09:00', 'out_time' => '18:00']
 *
 * Times are 'HH:MM' or null. A non-working day always carries null times.
 *
 * ── "NO TIME" IS STORED TWO WAYS, AND BOTH MEAN THE SAME THING ─────────────────────────────────
 * `tbluser`'s time columns hold NULL and also the literal `00:00:00` (52 users on Saturday, 200 on
 * Sunday: a non-working-day placeholder). Anything that compares weeks must treat them alike, so the
 * normaliser maps '00:00:00' and '' to null. The one exception is `fromUserRow`: on a WORKING day, a
 * single zero side next to a real time is a genuine midnight start or end (a 00:00-08:00 shift), only
 * both sides empty or zero is the placeholder.
 *
 * ── PURE ───────────────────────────────────────────────────────────────────────────────────────
 * No database, no clock, no container. Everything here is static and unit-testable on its own
 * (decision D4 and the section 2 signatures of Docs/platform-services/shift-schedule/01-CONTRACT.md).
 */
final class ShiftWeek
{
    public const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /**
     * Sort to Monday..Sunday, fill missing days as off, map '00:00:00' / '' to null, 'HH:MM:SS' to
     * 'HH:MM', and drop the times of a non-working day.
     *
     * Accepts the list shape above, a map keyed by weekday name, and the Employee Directory's own
     * spelling (`day` / `working`) and a shift day's (`start_time` / `end_time`).
     *
     * @param  array<int|string, mixed> $week
     * @return array<int, array{weekday:string,is_working:bool,in_time:?string,out_time:?string}>
     */
    public static function normalise(array $week): array
    {
        $byDay = [];

        foreach ($week as $key => $entry) {
            $entry = is_object($entry) ? (array) $entry : $entry;
            if (!is_array($entry)) {
                continue;
            }

            $weekday = $entry['weekday'] ?? $entry['day'] ?? (is_string($key) ? $key : null);
            $weekday = is_string($weekday) ? strtolower(trim($weekday)) : null;
            if ($weekday === null || !in_array($weekday, self::DAYS, true)) {
                continue;
            }

            $working = self::truthy($entry['is_working'] ?? $entry['working'] ?? false);
            $in      = self::time($entry['in_time'] ?? $entry['start_time'] ?? null);
            $out     = self::time($entry['out_time'] ?? $entry['end_time'] ?? null);

            $byDay[$weekday] = [
                'weekday'    => $weekday,
                'is_working' => $working,
                'in_time'    => $working ? $in : null,
                'out_time'   => $working ? $out : null,
            ];
        }

        $out = [];
        foreach (self::DAYS as $day) {
            $out[] = $byDay[$day] ?? ['weekday' => $day, 'is_working' => false, 'in_time' => null, 'out_time' => null];
        }

        return $out;
    }

    /** Seven non-working days. */
    public static function allOff(): array
    {
        return self::normalise([]);
    }

    /** Is at least one weekday a working day? */
    public static function hasWorkingDay(array $week): bool
    {
        foreach (self::normalise($week) as $day) {
            if ($day['is_working']) {
                return true;
            }
        }

        return false;
    }

    /**
     * A week from the 21 `tbluser` columns. A NULL flag is off; a flag of 0 is off and its stored times
     * are ignored (stale hours behind an off flag are not a schedule).
     *
     * @param  object|array<string, mixed> $row
     */
    public static function fromUserRow(object|array $row): array
    {
        $row  = is_object($row) ? (array) $row : $row;
        $week = [];

        foreach (self::DAYS as $day) {
            $flag    = $row[$day] ?? null;
            $working = $flag !== null && (int) $flag === 1;
            $in      = $row[$day . '_in_date'] ?? null;
            $out     = $row[$day . '_out_date'] ?? null;

            if ($working) {
                // '00:00:00' is the placeholder of an unused day, and ALSO a real midnight. On a working day it is the placeholder only when both sides are empty or
                // zero (or the other side is missing); a working day with ONE side zero and the other a real time is a shift that starts (or ends) at midnight.
                $inReal  = self::isRealTime($in);
                $outReal = self::isRealTime($out);
                $in      = $inReal ? $in : (self::isZeroTime($in) && $outReal ? '00:00' : null);
                $out     = $outReal ? $out : (self::isZeroTime($out) && $inReal ? '00:00' : null);
            }

            $week[] = ['weekday' => $day, 'is_working' => $working, 'in_time' => $in, 'out_time' => $out];
        }

        return self::normalise($week);
    }

    /** A time that is set and is not the '00:00:00' placeholder. */
    private static function isRealTime(mixed $value): bool
    {
        $text = $value === null ? '' : trim((string) $value);

        return $text !== '' && $text !== '00:00:00' && self::time($text) !== null;
    }

    private static function isZeroTime(mixed $value): bool
    {
        return $value !== null && trim((string) $value) === '00:00:00';
    }

    /**
     * The `tbluser` column values for a week: `['monday' => 1|0, 'monday_in_date' => 'HH:MM:SS'|null, ...]`.
     * A non-working day is flag 0 and NULL times, exactly as EmployeeDirectoryController::scheduleColumns
     * has always written it.
     *
     * @param string[]|null $onlyWeekdays write only these weekdays (null = all seven)
     */
    public static function toUserColumns(array $week, ?array $onlyWeekdays = null): array
    {
        $only    = $onlyWeekdays === null ? null : array_map('strtolower', $onlyWeekdays);
        $columns = [];

        foreach (self::normalise($week) as $day) {
            if ($only !== null && !in_array($day['weekday'], $only, true)) {
                continue;
            }

            $working = $day['is_working'];
            $columns[$day['weekday']]               = $working ? 1 : 0;
            $columns[$day['weekday'] . '_in_date']  = $working && $day['in_time'] !== null ? $day['in_time'] . ':00' : null;
            $columns[$day['weekday'] . '_out_date'] = $working && $day['out_time'] !== null ? $day['out_time'] . ':00' : null;
        }

        return $columns;
    }

    /** The 21 column names, in no particular promise of order. */
    public static function columnNames(): array
    {
        $names = [];
        foreach (self::DAYS as $day) {
            $names[] = $day;
            $names[] = $day . '_in_date';
            $names[] = $day . '_out_date';
        }

        return $names;
    }

    /** Two weeks are equal after normalising both. */
    public static function equals(array $a, array $b): bool
    {
        return self::normalise($a) === self::normalise($b);
    }

    /** Does a shift from $in to $out run past midnight? True when both are set and out is not after in. */
    public static function isOvernight(?string $in, ?string $out): bool
    {
        $i = self::minutes($in);
        $o = self::minutes($out);

        return $i !== null && $o !== null && $o <= $i;
    }

    /** Minutes between in and out, adding 24h when out is not after in. 0 when either is missing. */
    public static function workedSpanMinutes(?string $in, ?string $out): int
    {
        $i = self::minutes($in);
        $o = self::minutes($out);

        if ($i === null || $o === null) {
            return 0;
        }

        return $o > $i ? $o - $i : $o + 1440 - $i;
    }

    /**
     * The headline hours of a week: the first working weekday's start and end. This is what
     * `hrms_shifts.start_time / end_time` keep holding so /api/shifts consumers do not change.
     *
     * @return array{start_time:?string,end_time:?string}
     */
    public static function headline(array $week): array
    {
        foreach (self::normalise($week) as $day) {
            if ($day['is_working']) {
                return ['start_time' => $day['in_time'], 'end_time' => $day['out_time']];
            }
        }

        return ['start_time' => null, 'end_time' => null];
    }

    /**
     * A week in one short line for audit sentences and messages: "Mon-Fri 09:00-18:00, Sat 09:00-14:00".
     * Consecutive working days with the same hours are one run; non-working days are left out.
     */
    public static function describe(array $week): string
    {
        $short = ['monday' => 'Mon', 'tuesday' => 'Tue', 'wednesday' => 'Wed', 'thursday' => 'Thu', 'friday' => 'Fri', 'saturday' => 'Sat', 'sunday' => 'Sun'];
        $runs  = [];

        foreach (self::normalise($week) as $day) {
            if (!$day['is_working']) {
                continue;
            }

            $hours = $day['in_time'] !== null || $day['out_time'] !== null
                ? ($day['in_time'] ?? '?') . '-' . ($day['out_time'] ?? '?')
                : 'no hours';
            $last = count($runs) - 1;

            if ($last >= 0 && $runs[$last]['hours'] === $hours && $runs[$last]['next'] === $day['weekday']) {
                $runs[$last]['to']   = $day['weekday'];
                $runs[$last]['next'] = self::DAYS[array_search($day['weekday'], self::DAYS, true) + 1] ?? null;
            } else {
                $runs[] = [
                    'from'  => $day['weekday'],
                    'to'    => $day['weekday'],
                    'hours' => $hours,
                    'next'  => self::DAYS[array_search($day['weekday'], self::DAYS, true) + 1] ?? null,
                ];
            }
        }

        if ($runs === []) {
            return 'No working days';
        }

        return implode(', ', array_map(
            fn ($run) => ($run['from'] === $run['to'] ? $short[$run['from']] : $short[$run['from']] . '-' . $short[$run['to']]) . ' ' . $run['hours'],
            $runs
        ));
    }

    /** 'HH:MM' (or 'HH:MM:SS') to minutes since midnight, null when empty or unparseable. */
    public static function minutes(?string $time): ?int
    {
        $t = self::time($time, keepMidnight: true);
        if ($t === null) {
            return null;
        }

        return ((int) substr($t, 0, 2)) * 60 + (int) substr($t, 3, 2);
    }

    /**
     * 'H:i', 'H:i:s' or a datetime to 'HH:MM'; null for empty and for the '00:00:00' placeholder.
     * The 'HH:MM' spelling '00:00' is kept as midnight: only the stored-column placeholder is "no time".
     */
    public static function time(mixed $value, bool $keepMidnight = false): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);
        if ($text === '' || $text === '00:00:00') {
            return $keepMidnight && $text === '00:00:00' ? '00:00' : null;
        }

        if (!preg_match('/(\d{1,2}):(\d{2})/', $text, $m)) {
            return null;
        }

        $h = (int) $m[1];
        $i = (int) $m[2];
        if ($h > 24 || $i > 59) {
            return null;
        }

        return str_pad((string) $h, 2, '0', STR_PAD_LEFT) . ':' . $m[2];
    }

    private static function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
