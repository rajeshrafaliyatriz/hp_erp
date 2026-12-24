<?php

namespace App\Services\Leave\Policy;

use InvalidArgumentException;

/**
 * What happens when someone applies for leave: how a request is paid when the days run out (`splitForRequest`), and whether the application itself is allowed (`checkApplication`).
 * Pure functions, no database.
 */
final class LeaveRules
{
    /**
     * How a request is paid, in hundredths of a day. Identical to the reference calculator's `apply_request` (oracle A11):
     *  - an UNPAID leave type: every day is loss-of-pay and nothing is ever blocked;
     *  - `block`: the whole request is paid when it fits in the balance (a negative balance counts as 0 available), otherwise the WHOLE request is refused (nothing paid, no loss-of-pay);
     *  - `unpaid_extra`: the part that fits is paid, the rest is loss-of-pay;
     *  - `allow_negative`: the whole request is paid when it fits in `balance + negative_limit` (never below zero room), otherwise the WHOLE request is refused.
     *
     * @return array{paid_days: int, lop_days: int, blocked: bool}
     */
    public static function splitForRequest(AccrualPolicy $policy, int $balanceHundredths, int $requestHundredths): array
    {
        if ($requestHundredths < 0) {
            throw new InvalidArgumentException('A request cannot be for a negative number of days.');
        }
        $request = $requestHundredths;

        if (! $policy->paid) {
            return ['paid_days' => 0, 'lop_days' => $request, 'blocked' => false];
        }

        $available = max($balanceHundredths, 0);

        if ($policy->runsOut === 'block') {
            return $request <= $available
                ? ['paid_days' => $request, 'lop_days' => 0, 'blocked' => false]
                : ['paid_days' => 0, 'lop_days' => 0, 'blocked' => true];
        }

        if ($policy->runsOut === 'unpaid_extra') {
            $paid = min($request, $available);

            return ['paid_days' => $paid, 'lop_days' => $request - $paid, 'blocked' => false];
        }

        $room = max($balanceHundredths + $policy->negativeLimitHundredths, 0);

        return $request <= $room
            ? ['paid_days' => $request, 'lop_days' => 0, 'blocked' => false]
            : ['paid_days' => 0, 'lop_days' => 0, 'blocked' => true];
    }

    /**
     * The problems with an application, in words a person understands; an empty list means it is fine. `$cleanRules` are the cleaned rules of the leave type (days, not hundredths;
     * a missing or null `min_days` / `max_days` means no limit).
     *
     * The five rules:
     *  - shorter than `min_days`, or longer than `max_days` (the request is `$requestHundredths`, in hundredths of a day);
     *  - a half day when `half_day` is off;
     *  - less than `notice_days` days between today and the first day (exactly the notice is enough);
     *  - a first day before `today - backdate_days` (`backdate_days` 0 = a day that has passed cannot be applied for; today itself is fine).
     *
     * A first day that has already passed is judged by the back-dating rule ONLY: the notice rule is about applying ahead, and applying it as well would make the back-dating allowance
     * useless whenever a notice period is set. `$toDate` is checked to be a real date; no rule reads it (the length of the request is `$requestHundredths`, already counted by the caller).
     *
     * @param  array<string, mixed>  $cleanRules
     * @return list<string>
     */
    public static function checkApplication(array $cleanRules, string $fromDate, string $toDate, int $requestHundredths, bool $isHalfDay, string $today): array
    {
        $from = LeaveCycle::check($fromDate);
        LeaveCycle::check($toDate);
        $today = LeaveCycle::check($today);

        $problems = [];

        $min = self::hundredths($cleanRules['min_days'] ?? null);
        if ($min !== null && $requestHundredths < $min) {
            $problems[] = 'Each application for this leave must be for at least ' . self::days($min) . '.';
        }

        $max = self::hundredths($cleanRules['max_days'] ?? null);
        if ($max !== null && $requestHundredths > $max) {
            $problems[] = 'Each application for this leave can be for at most ' . self::days($max) . '.';
        }

        if ($isHalfDay && ! self::flag($cleanRules['half_day'] ?? true)) {
            $problems[] = 'Half days are not allowed for this leave.';
        }

        $notice = (int) ($cleanRules['notice_days'] ?? 0);
        $backdate = (int) ($cleanRules['backdate_days'] ?? 0);
        $daysAhead = LeaveCycle::daysBetween($today, $from);

        if ($daysAhead >= 0) {
            if ($notice > 0 && $daysAhead < $notice) {
                $problems[] = 'This leave must be applied for at least ' . $notice . ' ' . ($notice === 1 ? 'day' : 'days') . ' ahead.';
            }
        } elseif (-$daysAhead > $backdate) {
            $problems[] = $backdate > 0
                ? 'This leave can only be applied for up to ' . $backdate . ' ' . ($backdate === 1 ? 'day' : 'days') . ' after it was taken.'
                : 'This leave cannot be applied for a day that has already passed.';
        }

        return $problems;
    }

    private static function hundredths(mixed $days): ?int
    {
        return $days === null || $days === '' ? null : (int) round(((float) $days) * 100);
    }

    /** "1 day", "2 days", "2.5 days" */
    private static function days(int $hundredths): string
    {
        $text = rtrim(rtrim(number_format($hundredths / 100, 2, '.', ''), '0'), '.');

        return $text . ($hundredths === 100 ? ' day' : ' days');
    }

    private static function flag(mixed $v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 'on';
    }
}
