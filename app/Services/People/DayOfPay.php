<?php

namespace App\Services\People;

use App\Domain\MasterSetup\TenantClock;
use App\Services\Attendance\ShiftSchema;
use App\Services\Attendance\WorkingDays;
use Carbon\CarbonImmutable;

/**
 * "ONE DAY OF PAY": the number a month's pay is divided by to get the value of one day (S2 / D, 30 Dec 2026). ONE rule, ONE setting (Master Setup > Leaving the company > one day of pay), read by
 * everything OUTSIDE payroll that has to turn a month's pay into a day: the leave cash-in (`LeaveEncashmentPayroll::estimate` and `::plan`, so the screen and the pay line agree) and the draft
 * final dues of an exit (`FinalDuesDraft`). Both therefore always say the same thing about the same person and month.
 *
 *   calendar_days        every calendar day of the month (28 to 31): what payroll divides by today, and the default, so nothing changes for an organisation that chose nothing;
 *   fixed_30             always 30;
 *   shift_working_days   the days of the month the person's OWN shift counts as working: the calendar days less their weekly offs (a 5-day person has about 22, a 6-day person about 26).
 *                        A public holiday is a paid day and stays in. A person with no recorded week keeps Sunday as the weekly off, as payroll does (WorkingDays, the fallback).
 *
 * PAYROLL ITSELF IS NOT CHANGED, and the reason matters: payroll multiplies each pay head by (paid days / days of the month), and its paid days INCLUDE the weekly offs and holidays. Dividing by
 * working days there would overpay (31 / 21 = 148 %). Divisor and paid days are a pair, so payroll stays on calendar days; this setting is for the places that value ONE day. The card of the final
 * dues shows payroll's own figure next to the chosen one whenever they differ.
 */
final class DayOfPay
{
    public const LABELS = [
        LeavingPolicy::BASIS_CALENDAR => 'Every calendar day of the month',
        LeavingPolicy::BASIS_FIXED_30 => 'A fixed 30 days',
        LeavingPolicy::BASIS_SHIFT => 'The working days of the person\'s own shift',
    ];

    /** The days of a calendar month: what payroll divides by. */
    public static function monthDays(int $year, int $month): int
    {
        return CarbonImmutable::create($year, $month, 1)->daysInMonth;
    }

    /**
     * The number to divide one month's pay by.
     *
     * @param  ?string  $basis  one of LeavingPolicy::BASES; null reads the organisation's saved choice as of `$asOf` (today when null)
     */
    public static function divisor(int $tenant, int $userId, int $year, int $month, ?string $basis = null, ?string $asOf = null): int
    {
        $days = self::monthDays($year, $month);
        $basis ??= LeavingPolicy::dayOfPayBasis($tenant, $asOf ?? TenantClock::today($tenant));

        return match ($basis) {
            LeavingPolicy::BASIS_FIXED_30 => 30,
            LeavingPolicy::BASIS_SHIFT => self::shiftWorkingDays($tenant, $userId, $year, $month, $days),
            default => $days,
        };
    }

    /** The calendar days of the month less the person's weekly offs (never below 1). A host without the shift tables has no weekly offs to take off but Sunday, as payroll. */
    private static function shiftWorkingDays(int $tenant, int $userId, int $year, int $month, int $days): int
    {
        $from = sprintf('%04d-%02d-01', $year, $month);
        $to = sprintf('%04d-%02d-%02d', $year, $month, $days);

        $calendar = WorkingDays::forUsers($tenant, [$userId], $from, $to, ['fallback' => true])[$userId] ?? null;
        if ($calendar === null) {
            return $days;
        }

        // `not_set` cannot happen with the fallback on; counted as working so that a person whose week is unknown is never valued at MORE than a calendar day
        return max(1, $days - $calendar->count('weekly_off'));
    }

    /** True when the host can say what the shift of a person is (the choice `shift_working_days` is only meaningful then). */
    public static function shiftKnown(): bool
    {
        return ShiftSchema::ready();
    }
}
