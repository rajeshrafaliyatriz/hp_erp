<?php

namespace App\Services\HRMS;

use Illuminate\Support\Facades\DB;

/**
 * THE NEXT EMPLOYEE NUMBER (QF11, 5 Dec 2026; owner point 21; decision DEC10 = "the Employee Directory is the master").
 *
 * This rule used to be a private method of EmployeeDirectoryController, and only the Add Employee form used it - to SUGGEST a number in a box the person could clear. Nothing
 * ASSIGNED one: a cleared box, and every Talent hire (OfferAcceptanceService -> EmployeeFactory::create), left the new person with no Employee ID. On live 282 of 299 people have none.
 *
 * It lives here now, and EmployeeFactory::create() uses it whenever no number was supplied. The form's suggestion and the automatic number come from the same code, so they cannot differ.
 *
 * ── THE RULE IS MOVED UNCHANGED (F-162) ─────────────────────────────────────
 *
 * The first version only saw pure digits (`employee_no REGEXP '^[0-9]+$'`, then the max). Real data does not look like that: on live, tenant 1 holds `EMP001, EMP001, 1, EMP001`,
 * and tenants 2, 3 and 7 hold nothing but `EMP001`. The regex excluded every prefixed value, so an organisation whose whole workforce is EMP001..EMP050 was offered "1" - forever -
 * which is how EMP001 came to be duplicated eleven times across five tenants.
 *
 * It reads the shape the organisation actually uses: the most common prefix, the widest zero-padding in that group, and one past its highest number.
 * EMP001 -> EMP002. 7 -> 8. Nothing at all -> 1.
 *
 * ── WHAT IT DOES NOT DO ─────────────────────────────────────────────────────
 *
 * There is no unique index on `employee_no` (live holds EMP001 on eleven rows across five tenants, so one cannot be added without a business decision). Two people created in
 * the same instant could therefore be given the same number; HR creates people one at a time, and EmployeeDirectoryController still refuses a typed number somebody already holds.
 *
 * Numbers of people who were later deleted still count, so a number is never given to two different people over time.
 */
final class EmployeeNumbering
{
    /** The number the next person in this organisation should get. */
    public static function forTenant(int $tenantId): string
    {
        return self::next(
            DB::table('tbluser')
                ->where('sub_institute_id', $tenantId)
                ->whereNotNull('employee_no')
                ->where('employee_no', '!=', '')
                ->pluck('employee_no')
        );
    }

    /**
     * The pure rule, over the numbers an organisation already holds.
     *
     * @param  iterable<mixed>  $existing
     */
    public static function next(iterable $existing): string
    {
        $groups = [];

        foreach ($existing as $value) {
            // "EMP001" -> ["EMP", "001"];  "7" -> ["", "7"];  "ABC" -> no match
            if (!preg_match('/^(.*?)(\d+)$/', trim((string) $value), $m)) {
                continue;
            }

            $prefix = $m[1];
            $digits = $m[2];

            $groups[$prefix] ??= ['count' => 0, 'max' => 0, 'width' => 1];
            $groups[$prefix]['count']++;
            $groups[$prefix]['max'] = max($groups[$prefix]['max'], (int) $digits);
            $groups[$prefix]['width'] = max($groups[$prefix]['width'], strlen($digits));
        }

        if ($groups === []) {
            return '1';
        }

        /*
         * Most common wins. On a tie between a prefixed scheme and bare numbers the PREFIXED scheme comes first (what the code has always done; the comment that stood here said the
         * plain-number group "breaks a tie", which the comparator does not do - a tenant with three EMP001s and one "1" is an organisation that uses EMP either way).
         */
        uksort($groups, function ($a, $b) use ($groups) {
            return [$groups[$b]['count'], $a === '' ? 1 : 0]
                <=> [$groups[$a]['count'], $b === '' ? 1 : 0];
        });

        $prefix = array_key_first($groups);
        $chosen = $groups[$prefix];

        return $prefix . str_pad((string) ($chosen['max'] + 1), $chosen['width'], '0', STR_PAD_LEFT);
    }
}
