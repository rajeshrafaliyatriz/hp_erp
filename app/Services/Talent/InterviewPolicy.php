<?php

namespace App\Services\Talent;

/**
 * The ONE reader of the interviewer programme's settings (`config/talent_interviews.php`), Talent interviewer programme wave 2, 26 Dec 2026, slice S4.
 *
 * Nothing else reads the config file: a value that is missing, of the wrong kind or out of range is turned into the default here, so a typo in the file (or an environment variable)
 * can never make the blind rule looser than the default by accident, switch the amend window off or make every interview overdue. Slice S8 moves these values to Master Setup, per
 * organisation; this class is then the only place that changes (the `$tenant` argument is there for that day and is ignored today).
 */
final class InterviewPolicy
{
    /** The person sees the others' scorecards once their own is submitted. */
    public const AFTER_OWN = 'after_own';

    public const NEVER = 'never';

    public const ALWAYS = 'always';

    public const VISIBILITIES = [self::AFTER_OWN, self::NEVER, self::ALWAYS];

    /** Who may see the others' scorecards, as a word of VISIBILITIES. Anything else is the default (after_own): an unknown word never opens the door wider. */
    public static function scorecardVisibility(?int $tenant = null): string
    {
        $value = config('talent_interviews.scorecard_visibility');

        return is_string($value) && in_array(strtolower(trim($value)), self::VISIBILITIES, true) ? strtolower(trim($value)) : self::AFTER_OWN;
    }

    /** Hours a submitted scorecard can still be amended by its author (1 to 168; default 24). */
    public static function editWindowHours(?int $tenant = null): int
    {
        return self::whole('edit_window_hours', 24, 1, 168);
    }

    /** Hours after the end of an interview from which a missing scorecard is "overdue" (1 to 720; default 24). */
    public static function overdueAfterHours(?int $tenant = null): int
    {
        return self::whole('overdue_after_hours', 24, 1, 720);
    }

    /** Minutes an interview with no stated length is taken to last (5 to 600; default 60). */
    public static function defaultDurationMinutes(?int $tenant = null): int
    {
        return self::whole('default_duration_minutes', 60, 5, 600);
    }

    /** Days after which an interview that ended is "before scorecards were tracked" for the backfill (0 to 3650; default 1). */
    public static function legacyGraceDays(?int $tenant = null): int
    {
        return self::whole('legacy_grace_days', 1, 0, 3650);
    }

    /** @return array{first_after_minutes: int, repeat_every_hours: int, max: int, window_start: string, window_end: string, manual_nudge_hours: int} */
    public static function reminders(?int $tenant = null): array
    {
        $set = (array) config('talent_interviews.reminders', []);
        $clock = static fn (mixed $value, string $fallback): string => is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : $fallback;

        return [
            'first_after_minutes' => self::clamp($set['first_after_minutes'] ?? null, 60, 0, 1440),
            'repeat_every_hours' => self::clamp($set['repeat_every_hours'] ?? null, 24, 1, 168),
            'max' => self::clamp($set['max'] ?? null, 7, 0, 30),
            'window_start' => $clock($set['window_start'] ?? null, '08:00'),
            'window_end' => $clock($set['window_end'] ?? null, '20:00'),
            'manual_nudge_hours' => self::clamp($set['manual_nudge_hours'] ?? null, 6, 1, 168),
        ];
    }

    private static function whole(string $key, int $default, int $min, int $max): int
    {
        return self::clamp(config('talent_interviews.' . $key), $default, $min, $max);
    }

    private static function clamp(mixed $value, int $default, int $min, int $max): int
    {
        if (is_string($value) && ctype_digit(trim($value))) {
            $value = (int) trim($value);
        }

        return is_int($value) && $value >= $min && $value <= $max ? $value : $default;
    }
}
