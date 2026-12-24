<?php

namespace App\Services\Attendance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The three per-organisation switches of the Shift / Attendance / Schedule merge, kept in
 * `tenant_setting` (01-CONTRACT.md section 3.6):
 *
 *   attendance.compliance_pack   gujarat_shops | osh_code | off      default gujarat_shops
 *   attendance.grace_enabled     0 | 1                               default 0 (OFF)
 *   attendance.grace_from        'YYYY-MM' or empty                  default none
 *
 * ── PAY-NEUTRAL BY CONSTRUCTION (decision D2) ─────────────────────────────────────────────────
 * Grace is OFF unless an organisation turns it on, and it can only start from NEXT month: a switch
 * that took effect mid-month would re-score days already worked. Payroll's own Saturday-late rule
 * does not read this class at all, so grace never changes pay in v1.
 *
 * ── WHY A SMALL CLASS AND NOT TenantSettings ────────────────────────────────────────────────────
 * TenantSettings::DEFAULTS is a closed allow-list owned by another module; three keys of this
 * effort are added here, in the same table, with the same `(sub_institute_id, setting_key)` row shape.
 */
class ScheduleSettings
{
    public const PACKS = ['gujarat_shops', 'osh_code', 'off'];

    public const KEY_PACK  = 'attendance.compliance_pack';
    public const KEY_GRACE = 'attendance.grace_enabled';
    public const KEY_FROM  = 'attendance.grace_from';

    /** @return array{compliance_pack:string, grace_enabled:bool, grace_from:?string} */
    public function get(int $tenantId): array
    {
        $stored = [];

        try {
            $stored = DB::table('tenant_setting')
                ->where('sub_institute_id', $tenantId)
                ->whereIn('setting_key', [self::KEY_PACK, self::KEY_GRACE, self::KEY_FROM])
                ->pluck('setting_value', 'setting_key')
                ->all();
        } catch (\Throwable) {
            // No table (a test database that never created it): every default applies.
        }

        $pack = (string) ($stored[self::KEY_PACK] ?? '');
        $from = trim((string) ($stored[self::KEY_FROM] ?? ''));

        return [
            'compliance_pack' => in_array($pack, self::PACKS, true) ? $pack : 'gujarat_shops',
            'grace_enabled'   => (string) ($stored[self::KEY_GRACE] ?? '0') === '1',
            'grace_from'      => preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $from) ? $from : null,
        ];
    }

    /**
     * Save any of the three keys that are present in $values; the rest keep their stored value.
     * `grace_from` may not be earlier than the first day of NEXT month when it CHANGES (an unchanged
     * stored value is accepted, so saving the pack on its own never trips over an old start month).
     * Turning grace on with no start month starts it next month.
     *
     * @param  array<string, mixed> $values
     * @return array{ok:bool, message?:string, errors?:array<string,string[]>, settings?:array, before?:array}
     */
    public function put(int $tenantId, array $values, ?int $actorId, ?CarbonImmutable $now = null): array
    {
        $now    = $now ?? CarbonImmutable::now();
        $before = $this->get($tenantId);
        $next   = $now->startOfMonth()->addMonth()->format('Y-m');
        $errors = [];

        $pack  = $before['compliance_pack'];
        $grace = $before['grace_enabled'];
        $from  = $before['grace_from'];

        if (array_key_exists('compliance_pack', $values)) {
            if (!in_array($values['compliance_pack'], self::PACKS, true)) {
                $errors['compliance_pack'][] = 'Choose Gujarat Shops, OSH Code or Off.';
            } else {
                $pack = (string) $values['compliance_pack'];
            }
        }

        if (array_key_exists('grace_enabled', $values)) {
            $parsed = filter_var($values['grace_enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed === null) {
                $errors['grace_enabled'][] = 'Grace is on or off.';
            } else {
                $grace = $parsed;
            }
        }

        if (array_key_exists('grace_from', $values)) {
            $given = $values['grace_from'];
            if ($given === null || $given === '') {
                $from = null;
            } elseif (!is_string($given) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $given)) {
                $errors['grace_from'][] = 'Use a month like 2027-02.';
            } elseif ($given !== $before['grace_from'] && $given < $next) {
                $errors['grace_from'][] = 'Grace can only start from next month (' . $next . ') or later, so no day already worked is re-scored.';
            } else {
                $from = $given;
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'message' => reset($errors)[0], 'errors' => $errors];
        }

        if ($grace && $from === null) {
            $from = $next;
        }

        $this->store($tenantId, self::KEY_PACK, $pack);
        $this->store($tenantId, self::KEY_GRACE, $grace ? '1' : '0');
        $this->store($tenantId, self::KEY_FROM, $from ?? '');

        return ['ok' => true, 'settings' => $this->get($tenantId), 'before' => $before];
    }

    /**
     * The grace minutes that apply to a person's shift on a date: the shift's own grace when the
     * switch is on and the date is on or after the start month, else 0. This is what feeds
     * `ctx.grace_minutes` of AttendanceDayStatus.
     */
    public function graceMinutesFor(array $settings, ?int $shiftGraceMinutes, string $date): int
    {
        if (!$settings['grace_enabled'] || $settings['grace_from'] === null || $shiftGraceMinutes === null) {
            return 0;
        }

        return substr($date, 0, 7) >= $settings['grace_from'] ? max(0, $shiftGraceMinutes) : 0;
    }

    /**
     * Compliance hints for a week, from the organisation's pack. [] when the pack is off or the
     * evaluator is not available. The wording and the citations are ShiftCompliance's (Track C); this
     * only hands it the week and never states which statute prevails.
     *
     * @return array<int, array<string, mixed>>
     */
    public function warnings(int $tenantId, array $week, int $breakMinutes = 0, ?string $pack = null): array
    {
        $pack ??= $this->get($tenantId)['compliance_pack'];

        if ($pack === 'off' || !class_exists(ShiftCompliance::class)) {
            return [];
        }

        try {
            return array_values(ShiftCompliance::evaluate(ShiftWeek::normalise($week), $breakMinutes, $pack));
        } catch (\Throwable $caught) {
            report($caught);

            return [];
        }
    }

    private function store(int $tenantId, string $key, string $value): void
    {
        $where = ['sub_institute_id' => $tenantId, 'setting_key' => $key];

        if (DB::table('tenant_setting')->where($where)->exists()) {
            DB::table('tenant_setting')->where($where)->update(['setting_value' => $value, 'updated_at' => now()]);

            return;
        }

        DB::table('tenant_setting')->insert($where + ['setting_value' => $value, 'created_at' => now(), 'updated_at' => now()]);
    }
}
