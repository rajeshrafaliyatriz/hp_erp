<?php

namespace App\Domain\Gtm\Booking;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The 15-minute times a person can be offered for a call (31 Dec 2026, docs/agentic-crm/briefs/OUTREACH-BOOKING-CONTRACT.md, section 2):
 *   - the days and hours are the organisation's office hours from HR (OfficeHours), in the organisation's own time zone;
 *   - the earliest day is TOMORROW, never today (the owner: "nobody can book the same day"), and the last is 14 days after today;
 *   - a day that is an organisation-wide holiday (HR's `hrms_holidays`, a row with no department or department 0) is not offered;
 *   - a time is offered every 15 minutes, the last one ending at the closing time;
 *   - a time that already has a booked call is not offered: one call per slot for the whole organisation (the common calendar).
 *
 * Reads only. `isOffered` asks the same question for ONE time, with the same rules, so a booking can never be made at a time the page could not have shown.
 */
final class BookingSlots
{
    public const MINUTES = 15;

    public const HORIZON_DAYS = 14;

    /**
     * @return array{timezone: string, office: array, earliest_date: string, days: list<array{date: string, weekday: string, label: string, slots: list<array{start: string, label: string}>}>}
     */
    public static function days(int $tenant, ?CarbonImmutable $now = null, bool $skipTaken = true): array
    {
        $office = OfficeHours::for($tenant);
        $tz = $office['timezone'];
        $today = ($now ?? CarbonImmutable::now())->setTimezone($tz)->startOfDay();
        $first = $today->addDay();
        $last = $today->addDays(self::HORIZON_DAYS);
        $holidays = self::holidays($tenant, $first, $last);
        $taken = self::taken($tenant, $first, $last->endOfDay());

        $days = [];
        for ($day = $first; $day <= $last; $day = $day->addDay()) {
            $hours = $office['days'][$day->dayOfWeekIso] ?? null;
            if ($hours === null || isset($holidays[$day->toDateString()])) {
                continue;
            }
            $slots = [];
            $close = $day->setTimeFromTimeString($hours['end']);
            for ($at = $day->setTimeFromTimeString($hours['start']); $at->addMinutes(self::MINUTES) <= $close; $at = $at->addMinutes(self::MINUTES)) {
                if (! $skipTaken || ! isset($taken[self::key($at)])) {
                    $slots[] = ['start' => $at->toIso8601String(), 'label' => $at->format('H:i')];
                }
            }
            if ($slots !== []) {
                $days[] = ['date' => $day->toDateString(), 'weekday' => $day->format('l'), 'label' => $day->format('D j M'), 'slots' => $slots];
            }
        }

        return ['timezone' => $tz, 'office' => $office, 'earliest_date' => $first->toDateString(), 'days' => $days];
    }

    /** True when `$start` is exactly one of the times `days()` offers right now. */
    public static function isOffered(int $tenant, CarbonImmutable $start, ?CarbonImmutable $now = null): bool
    {
        return self::has(self::days($tenant, $now), $start);
    }

    /** True when `$start` is a real time of the office (right day, hours, step, not today, not a holiday), whether or not somebody already booked it. */
    public static function isOpenTime(int $tenant, CarbonImmutable $start, ?CarbonImmutable $now = null): bool
    {
        return self::has(self::days($tenant, $now, false), $start);
    }

    private static function has(array $offer, CarbonImmutable $start): bool
    {
        $start = $start->setTimezone($offer['timezone']);
        foreach ($offer['days'] as $day) {
            if ($day['date'] !== $start->toDateString()) {
                continue;
            }
            foreach ($day['slots'] as $slot) {
                if (CarbonImmutable::parse($slot['start'])->equalTo($start)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The key a slot has in the table: its start as 'Y-m-d H:i' in the application time zone. */
    public static function key(CarbonImmutable $at): string
    {
        return $at->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i');
    }

    /** @return array<string, true> the slot keys that already have a booked call between two moments */
    private static function taken(int $tenant, CarbonImmutable $from, CarbonImmutable $to): array
    {
        try {
            $rows = DB::table('gtm_outreach_bookings')->where('sub_institute_id', $tenant)->whereNotNull('active_slot')
                ->where('starts_at', '>=', $from->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s'))
                ->where('starts_at', '<=', $to->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s'))->pluck('active_slot');
        } catch (Throwable) {
            return [];
        }

        return array_fill_keys($rows->all(), true);
    }

    /** @return array<string, true> the dates in the range that are an organisation-wide holiday */
    private static function holidays(int $tenant, CarbonImmutable $from, CarbonImmutable $to): array
    {
        try {
            if (! Schema::hasTable('hrms_holidays')) {
                return [];
            }
            $rows = DB::table('hrms_holidays')->where('sub_institute_id', $tenant)->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereNull('department')->orWhere('department', '')->orWhere('department', '0'))
                ->whereDate('from_date', '<=', $to->toDateString())
                ->where(fn ($q) => $q->whereNull('to_date')->orWhereDate('to_date', '>=', $from->toDateString()))
                ->get(['from_date', 'to_date']);
        } catch (Throwable) {
            return [];
        }
        $dates = [];
        foreach ($rows as $row) {
            $start = CarbonImmutable::parse((string) $row->from_date)->startOfDay();
            $end = $row->to_date ? CarbonImmutable::parse((string) $row->to_date)->startOfDay() : $start;
            for ($d = $start; $d <= $end && $d <= $to; $d = $d->addDay()) {
                $dates[$d->toDateString()] = true;
            }
        }

        return $dates;
    }
}
