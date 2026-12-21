<?php

namespace App\Services\Payroll;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * From which payroll month the CORRECTED leave counting applies, per organisation. Master Setup, 21 Dec 2026.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * WHY THIS IS A SWITCH AND NOT A FIX
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * `PayrollController::getTotalDays` counts `pending` leave as paid, counts withdrawn (soft-deleted) leave at all, and lets a rejected or
 * sent-back leave that overlaps a holiday or a Sunday cut the paid holiday or weekly off. The owner decided (Part 9 answer 3 of
 * PLAN-APPROVED-2026-12-21.md) that this is fixed for EVERY organisation, but only from the next payroll month: earlier months, locked
 * months and regenerated old payslips keep today's arithmetic, so history does not move.
 *
 * So the corrected counting is gated by one value per organisation, `tenant_setting.payroll.leave_count_from`, a `Y-m` string:
 *
 *     no value, or a value that is not a real Y-m   -> never applies (today's counting, line for line)
 *     value 2027-01                                 -> applies to the payroll month 2027-01 and every later one, never to 2026-12 or earlier
 *
 * THE DEFAULT IS "NEVER", DELIBERATELY. Nothing in the application writes the value. Only the command `payroll:leave-count-from --apply`
 * does, after its dry run has been read, so merging this class changes no payslip anywhere.
 *
 * ── WHY THIS READS `tenant_setting` DIRECTLY AND NOT THROUGH `TenantSettings::get()` ─────────────────────────────────────────────
 *
 * `TenantSettings::DEFAULTS` is the allow-list for both `get()` and `save()`, and `payroll.leave_count_from` is not in it, so `get()`
 * would answer null for it however it was stored. The same is true of `payroll.flat_cap_behaviour`, which `FlatCapRule` also reads
 * straight from the table; this class follows that precedent (same table, same unique key `(sub_institute_id, setting_key)`).
 *
 * A failure to read the setting is treated as "not set": a payroll run must never fail, or change its answer, because a settings read did.
 */
class LeaveCountingPolicy
{
    public const KEY = 'payroll.leave_count_from';

    /** Resolved per organisation, so a payroll run of 122 employees asks once (the same shape as FlatCapRule). */
    private static array $cache = [];

    /** The first payroll month (`Y-m`) that uses the corrected counting, or null when the organisation has none. */
    public static function startMonth(int $tenant): ?string
    {
        if ($tenant <= 0) {
            return null;
        }

        if (array_key_exists($tenant, self::$cache)) {
            return self::$cache[$tenant];
        }

        try {
            $stored = DB::table('tenant_setting')
                ->where('sub_institute_id', $tenant)
                ->where('setting_key', self::KEY)
                ->value('setting_value');
        } catch (\Throwable) {
            // The table is not there (an old or partial schema): same answer as "not set". Not cached, so a later call can still read it.
            return null;
        }

        return self::$cache[$tenant] = self::validMonth($stored);
    }

    /**
     * Does the corrected counting apply to the payroll month that `$fromDate` falls in?
     *
     * True only when a start month is set AND the month of `$fromDate` is on or after it. With no setting the answer is always false.
     *
     * @param string $fromDate first day of the payroll month being counted, `Y-m-d` (anything Carbon can parse); a value that does not parse is false
     */
    public static function appliesTo(int $tenant, string $fromDate): bool
    {
        $start = self::startMonth($tenant);

        if ($start === null) {
            return false;
        }

        try {
            $month = Carbon::parse($fromDate)->format('Y-m');
        } catch (\Throwable) {
            return false;
        }

        // Zero-padded Y-m strings sort the same way as the months they name.
        return $month >= $start;
    }

    /** `Y-m` with a real month, or null. */
    public static function validMonth(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) === 1 ? $value : null;
    }

    /** Forget what was read. For tests, and for a command that has just written the setting. */
    public static function flush(): void
    {
        self::$cache = [];
    }
}
