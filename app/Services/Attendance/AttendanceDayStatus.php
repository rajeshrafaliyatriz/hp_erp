<?php

namespace App\Services\Attendance;

use InvalidArgumentException;

/**
 * The ONE rule that says what a person's day was: present, late, absent, on leave, a holiday, a weekend, not yet scheduled, still to come, or missing a punch-out.
 *
 * It replaces the nine different lateness rules the readers carry today (C-writers-readers.md section 7a: Monday's time used for every weekday, seconds compared in one
 * place and minutes in another, a punch compared with a column NAME, and so on). PURE: no database, no clock (the caller passes `today`), no request.
 *
 * ── INPUT ───────────────────────────────────────────────────────────────────
 * $week  ShiftWeek-normalised: 7 entries ['weekday','is_working','in_time','out_time'] (HH:MM or null). 'HH:MM:SS' is accepted and read as HH:MM; '00:00:00' and null
 *        both mean "no time" (the roster columns store both), while '00:00' is a real midnight.
 * $in, $out  'Y-m-d H:i:s' (or 'Y-m-d H:i') punch times, or null.
 * $ctx   date, today ('Y-m-d'), is_holiday, leave (a non-empty string = on leave), grace_minutes (0 unless the organisation switched grace on), has_assignment.
 *
 * ── THE RULE, IN THE ORDER IT IS APPLIED (the first line that matches wins) ─
 *  1. unset       every weekday off AND no assignment row: "Schedule not set". Never absent, late or weekend (D3). A punch is still reported in worked_minutes.
 *  2. weekend     the weekday is not a working day; but if a punch-in exists the person worked: present.
 *  3. holiday     is_holiday.
 *  4. leave       a leave is recorded for the day.
 *  5. upcoming    the date is after today.
 *  6. a punch-in exists:
 *       incomplete  no punch-out and the day is before today (the day is over and the person never punched out);
 *       late        punch-in minute > expected_in + grace;
 *       present     otherwise.
 *  7. no punch-in: absent once the day is over (date < today); on today itself nothing has happened yet, so the day is still `upcoming`.
 *
 * ── LATE ────────────────────────────────────────────────────────────────────
 * Compared to the MINUTE: 09:00:30 is not late against 09:00 and 09:01:00 is. late_minutes counts from expected_in, not from the end of the grace (a person who arrives at
 * 09:12 with a 10 minute grace is late by 12; one who arrives at 09:10 is not late and shows 0). is_late <=> late_minutes > 0. A working day whose shift has flags but no
 * times (organisations that only ever set the days) can never be late.
 *
 * ── OVERNIGHT ───────────────────────────────────────────────────────────────
 * A shift whose out <= in runs into the next day. The punch belongs to the day it STARTED, so the caller passes the START date; expected_in is on that date and expected_out
 * (HH:MM) is on the next. Lateness is measured from midnight of the start date, so a punch at 00:30 the next morning for a 22:00 start is 150 minutes late.
 * worked_minutes = out - in in real minutes (an overnight punch pair spans midnight naturally); null when the pair is out of order (the three AM/PM slips in the data).
 */
final class AttendanceDayStatus
{
    private const DAYS = [1 => 'monday', 2 => 'tuesday', 3 => 'wednesday', 4 => 'thursday', 5 => 'friday', 6 => 'saturday', 7 => 'sunday'];

    /**
     * @param  array<int,array<string,mixed>>  $week
     * @param  array<string,mixed>  $ctx
     * @return array{status:string,is_late:bool,late_minutes:int,expected_in:?string,expected_out:?string,worked_minutes:?int,overnight:bool}
     */
    public static function evaluate(array $week, ?string $in, ?string $out, array $ctx): array
    {
        $date = self::dateParts($ctx['date'] ?? null, 'date');
        $dateKey = sprintf('%04d-%02d-%02d', ...$date);
        $todayKey = isset($ctx['today']) && $ctx['today'] !== '' ? sprintf('%04d-%02d-%02d', ...self::dateParts($ctx['today'], 'today')) : $dateKey;
        $grace = max(0, (int) ($ctx['grace_minutes'] ?? 0));
        $leave = $ctx['leave'] ?? null;
        $onLeave = is_string($leave) ? trim($leave) !== '' : (bool) $leave;

        $weekday = self::DAYS[(int) gmdate('N', gmmktime(0, 0, 0, $date[1], $date[2], $date[0]))];
        $days = self::days($week);
        $day = $days[$weekday];
        $anyWorking = false;
        foreach ($days as $d) $anyWorking = $anyWorking || $d['working'];

        $punchIn = self::stamp($in);
        $punchOut = self::stamp($out);
        $worked = $punchIn !== null && $punchOut !== null && $punchOut >= $punchIn ? $punchOut - $punchIn : null;
        $overnight = $day['working'] && $day['in'] !== null && $day['out'] !== null && $day['out'] <= $day['in'];

        $result = fn(string $status, bool $late = false, int $lateMinutes = 0) => [
            'status' => $status,
            'is_late' => $late,
            'late_minutes' => $lateMinutes,
            'expected_in' => $day['working'] ? self::clock($day['in']) : null,
            'expected_out' => $day['working'] ? self::clock($day['out']) : null,
            'worked_minutes' => $worked,
            'overnight' => $overnight,
        ];

        if (! $anyWorking && ! (bool) ($ctx['has_assignment'] ?? false)) {
            $unset = $result('unset');
            $unset['expected_in'] = $unset['expected_out'] = null;

            return $unset;
        }
        if (! $day['working']) return $result($punchIn !== null ? 'present' : 'weekend');
        if ((bool) ($ctx['is_holiday'] ?? false)) return $result('holiday');
        if ($onLeave) return $result('leave');
        if ($dateKey > $todayKey) return $result('upcoming');

        if ($punchIn === null) return $result($dateKey < $todayKey ? 'absent' : 'upcoming');

        $late = false;
        $lateMinutes = 0;
        if ($day['in'] !== null) {
            $midnight = intdiv(gmmktime(0, 0, 0, $date[1], $date[2], $date[0]), 60);
            $offset = $punchIn - ($midnight + $day['in']);
            if ($offset > $grace) {
                $late = true;
                $lateMinutes = $offset;
            }
        }
        if ($punchOut === null && $dateKey < $todayKey) return $result('incomplete', $late, $lateMinutes);

        return $result($late ? 'late' : 'present', $late, $lateMinutes);
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string,array{working:bool,in:?int,out:?int}> */
    private static function days(array $week): array
    {
        $by = [];
        foreach ($week as $i => $entry) {
            if (! is_array($entry)) continue;
            $name = strtolower((string) ($entry['weekday'] ?? self::DAYS[$i + 1] ?? ''));
            if (in_array($name, self::DAYS, true)) $by[$name] = $entry;
        }
        $out = [];
        foreach (self::DAYS as $name) {
            $e = $by[$name] ?? [];
            $working = (bool) ($e['is_working'] ?? false);
            $out[$name] = [
                'working' => $working,
                'in' => $working ? self::minutes($e['in_time'] ?? null) : null,
                'out' => $working ? self::minutes($e['out_time'] ?? null) : null,
            ];
        }

        return $out;
    }

    private static function minutes(mixed $t): ?int
    {
        if (! is_string($t) || $t === '' || $t === '00:00:00') return null;
        if (! preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', $t, $m)) return null;

        return ((int) $m[1]) * 60 + (int) $m[2];
    }

    private static function clock(?int $minutes): ?string
    {
        return $minutes === null ? null : sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** A punch as minutes since the Unix epoch, truncated to the minute (seconds are never compared); null for no punch. */
    private static function stamp(?string $t): ?int
    {
        if ($t === null || trim($t) === '') return null;
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/', trim($t), $m)) {
            throw new InvalidArgumentException("Unreadable punch time '{$t}'; expected 'Y-m-d H:i:s'.");
        }

        return intdiv(gmmktime((int) $m[4], (int) $m[5], 0, (int) $m[2], (int) $m[3], (int) $m[1]), 60);
    }

    /** @return array{0:int,1:int,2:int} year, month, day */
    private static function dateParts(mixed $d, string $what): array
    {
        if (! is_string($d) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException("ctx['{$what}'] must be a 'Y-m-d' date.");
        }

        return [(int) $m[1], (int) $m[2], (int) $m[3]];
    }
}
