<?php

namespace App\Services\Talent;

use App\Domain\MasterSetup\TenantClock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * WHEN AN INTERVIEW STARTS AND ENDS, in the organisation's own clock (Talent interviewer programme, wave 2, 26 Dec 2026, slice S4; plan "Fix on the way" item 6).
 *
 * An interview keeps its day in `interview_date` (a DATETIME that carries 00:00 of its own: only its DAY is read), its start in `time` ("10:30:00", "10:30", "9:05", or "10:30 PM") and its length in
 * `duration` (minutes). The application runs in UTC while the people who typed those values are in the organisation's timezone, so a time read as UTC is hours out (5.5 hours for an Indian
 * organisation): `cancel()` compared the typed time with UTC `now()`. EVERYTHING that asks "has it started" or "has it ended" asks here, and the typed values are read in
 * `TenantClock::timezone($tenant)`. Carbon compares instants, so `now()` (UTC) needs no conversion.
 *
 *   - With a day and a time: it starts then and ends `duration` minutes later (an interview with no length lasts InterviewPolicy::defaultDurationMinutes()).
 *   - With a day and NO readable time: the whole day is still ahead until it is over, so it starts and ends at the end of that day (the rule `cancel()` always had).
 *   - With no day (or one that cannot be read): there is no window at all. It has neither started nor ended: nothing says otherwise.
 *
 * Pure: it reads nothing but what it is given and the organisation's timezone setting.
 */
final class InterviewClock
{
    /**
     * The start and the end of the interview, or null when it has no readable day.
     *
     * @param  object|array<string, mixed>  $schedule  a row (stdClass or array) or the model; only `interview_date`, `time` and `duration` are read
     * @return array{start: CarbonImmutable, end: CarbonImmutable, timed: bool}|null
     */
    public static function window(object|array $schedule, int $tenant): ?array
    {
        $day = InterviewRoster::day(self::field($schedule, 'interview_date'));

        if ($day === null) {
            return null;
        }

        $zone = TenantClock::timezone($tenant);

        try {
            $endOfDay = CarbonImmutable::parse($day . ' 00:00:00', $zone)->endOfDay();
        } catch (\Throwable) {
            return null;
        }

        $time = self::time(self::field($schedule, 'time'));

        if ($time === null) {
            return ['start' => $endOfDay, 'end' => $endOfDay, 'timed' => false];
        }

        try {
            $start = CarbonImmutable::parse($day . ' ' . $time . ':00', $zone);
        } catch (\Throwable) {
            return ['start' => $endOfDay, 'end' => $endOfDay, 'timed' => false];
        }

        $minutes = (int) self::field($schedule, 'duration');
        $minutes = $minutes > 0 ? min($minutes, 24 * 60) : InterviewPolicy::defaultDurationMinutes($tenant);

        return ['start' => $start, 'end' => $start->addMinutes($minutes), 'timed' => true];
    }

    /** Has it begun? An interview with no readable day has not. */
    public static function hasStarted(object|array $schedule, int $tenant, ?CarbonInterface $now = null): bool
    {
        $window = self::window($schedule, $tenant);

        return $window !== null && $window['start']->lessThanOrEqualTo($now ?? CarbonImmutable::now());
    }

    /** Is it over? An interview with no readable day is not. */
    public static function hasEnded(object|array $schedule, int $tenant, ?CarbonInterface $now = null): bool
    {
        $window = self::window($schedule, $tenant);

        return $window !== null && $window['end']->lessThanOrEqualTo($now ?? CarbonImmutable::now());
    }

    /** Did it end MORE than `$hours` hours ago? (The "overdue" test: a scorecard still missing that long after the end.) */
    public static function endedMoreThanHoursAgo(object|array $schedule, int $tenant, int $hours, ?CarbonInterface $now = null): bool
    {
        $window = self::window($schedule, $tenant);

        return $window !== null && $window['end']->addHours(max(0, $hours))->lessThan($now ?? CarbonImmutable::now());
    }

    /**
     * "HH:MM" (24-hour) from the text a time is kept in: "10:30:00", "10:30", "9:05", "2027-01-12 10:30:00", "10:30 PM", "12:15 am". Null when it holds no clock time.
     */
    public static function time(mixed $value): ?string
    {
        $text = trim((string) $value);

        if ($text === '' || preg_match('/(?:^|[\sT])(\d{1,2}):(\d{2})(?::\d{2}(?:\.\d+)?)?\s*([AaPp][Mm])?(?:\s|$|Z|[+-]\d{2}:?\d{2})/', $text, $match) !== 1) {
            return null;
        }

        $hour = (int) $match[1];
        $minute = (int) $match[2];
        $meridiem = strtolower($match[3] ?? '');

        if ($meridiem !== '') {
            if ($hour < 1 || $hour > 12) {
                return null;
            }

            $hour = $hour % 12 + ($meridiem === 'pm' ? 12 : 0);
        }

        return ($hour <= 23 && $minute <= 59) ? sprintf('%02d:%02d', $hour, $minute) : null;
    }

    private static function field(object|array $schedule, string $key): mixed
    {
        if (is_array($schedule)) {
            return $schedule[$key] ?? null;
        }

        return $schedule->{$key} ?? null;
    }
}
