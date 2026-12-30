<?php

namespace App\Services\Leave\Policy;

/**
 * Cashing in leave days: the pure rules (Master Setup, 22 Dec 2026). No database, no clock; the callers pass numbers in.
 *
 * WHAT THE OWNER DECIDED (22 Dec 2026, `02-DECISIONS-GUJARATI.md` D14): each leave type of the Leave policy says whether its days can be cashed in, how many days a person must KEEP and
 * the MOST that can be cashed in at one time; one day is worth the person's BASIC for the payroll month divided by that month's days; the money goes to a pay head of its own, "Leave
 * encashment"; tax is whatever payroll already does. Days are whole or half days, like every other leave amount.
 *
 * THE RULES (`$rules` are the CLEANED rules of one leave type, `LeavePolicyArea::normaliseRules`):
 *   - `encash` false or missing: nothing can be cashed in;
 *   - the request is at least half a day and a whole number of half days;
 *   - `encash_max_days` (null = no limit): at most that many days in one request;
 *   - `encash_keep_days` (0 = keep nothing): after the request the balance is still at least that.
 *
 * `wired()` is the "whole or absent" gate: the three settings appear in the Leave policy, and the area accepts them, only when everything behind them exists (the API that takes the request,
 * decides it and writes the pay line). Until then a policy cannot name them and a screen cannot show them.
 */
final class LeaveEncashment
{
    /** The setting keys of one leave type that belong to encashment. */
    public const KEYS = ['encash', 'encash_keep_days', 'encash_max_days'];

    /** The controller that takes, decides and pays a request: its existence is the gate (a test may force the answer with config `master_setup.encashment_wired`). */
    public const CONTROLLER = 'App\\Http\\Controllers\\Api\\Leave\\LeaveEncashmentApiController';

    public static function wired(): bool
    {
        // a data provider asks before the application is booted: no configuration yet, so the controller decides
        $forced = app()->bound('config') ? config('master_setup.encashment_wired') : null;

        return is_bool($forced) ? $forced : class_exists(self::CONTROLLER);
    }

    /** @param  array<string, mixed>  $rules */
    public static function allowed(array $rules): bool
    {
        return self::flag($rules['encash'] ?? false);
    }

    /**
     * The problems with a request to cash in `$requestHundredths` of a balance of `$balanceHundredths`, in words a person understands. Empty = fine.
     *
     * @param  array<string, mixed>  $rules
     * @return list<string>
     */
    public static function check(array $rules, int $balanceHundredths, int $requestHundredths): array
    {
        if (! self::allowed($rules)) {
            return ['Days of this leave cannot be cashed in.'];
        }
        if ($requestHundredths < 50 || $requestHundredths % 50 !== 0) {
            return ['Choose a whole number of days or half days to cash in.'];
        }

        $problems = [];

        $max = self::hundredths($rules['encash_max_days'] ?? null);
        if ($max !== null && $requestHundredths > $max) {
            $problems[] = 'At most ' . self::days($max) . ' can be cashed in at one time.';
        }

        $keep = self::hundredths($rules['encash_keep_days'] ?? 0) ?? 0;
        if ($balanceHundredths - $requestHundredths < $keep) {
            $room = $balanceHundredths - $keep;
            $problems[] = $room < 50
                ? 'You have ' . self::days(max($balanceHundredths, 0)) . ' and must keep at least ' . self::days($keep) . ', so nothing can be cashed in now.'
                : 'You must keep at least ' . self::days($keep) . '. You have ' . self::days($balanceHundredths) . ', so at most ' . self::days(intdiv($room, 50) * 50) . ' can be cashed in.';
        }

        return $problems;
    }

    /**
     * What `$requestHundredths` days are worth: BASIC for the month (a whole amount of currency) divided by the days of that month, times the days, rounded half up to a whole amount (the pay
     * table keeps whole currency units only).
     */
    public static function amount(int $basicMonthly, int $monthDays, int $requestHundredths): int
    {
        if ($basicMonthly <= 0 || $monthDays <= 0 || $requestHundredths <= 0) {
            return 0;
        }

        return intdiv($basicMonthly * $requestHundredths + $monthDays * 50, $monthDays * 100);
    }

    /**
     * The most that can be cashed in now (hundredths, half days): what is left above the days to keep, and below the most at a time once the days of the person's waiting requests are counted.
     * The one rule behind the request screen's "you can cash in up to" AND the draft final dues of an exit (so the two can never disagree).
     *
     * @param  array<string, mixed>  $rules  the cleaned rules of one leave type
     */
    public static function room(array $rules, int $balanceHundredths, int $waitingHundredths = 0): int
    {
        $room = $balanceHundredths - (self::hundredths($rules['encash_keep_days'] ?? 0) ?? 0);
        $most = self::hundredths($rules['encash_max_days'] ?? null);
        if ($most !== null) {
            $room = min($room, $most - $waitingHundredths);
        }

        return max(0, intdiv($room, 50) * 50);
    }

    /** "5 days", "1 day", "2.5 days" */
    public static function days(int $hundredths): string
    {
        $text = rtrim(rtrim(number_format($hundredths / 100, 2, '.', ''), '0'), '.');

        return $text . ($hundredths === 100 ? ' day' : ' days');
    }

    private static function hundredths(mixed $days): ?int
    {
        return $days === null || $days === '' ? null : (int) round(((float) $days) * 100);
    }

    private static function flag(mixed $v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 'on';
    }
}
