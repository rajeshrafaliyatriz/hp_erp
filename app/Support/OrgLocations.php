<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CENTERS (org_locations) — the one place that knows whether the center columns exist on THIS database.
 *
 * Live is migrated by hand, one file at a time, and a deploy can land before the migration. Any code that reads `hrms_departments.location_id`,
 * `tbluser.location_id` or `org_locations` must ask `OrgLocations::ready()` first, or a deploy that is ahead of the schema answers 500 on the employee directory
 * and the department screens. The same idea as GroupDelegates::markerColumnExists(). Old sqlite test fixtures that build `tbluser` / `hrms_departments` without the
 * column are covered by the same check.
 *
 * Remembered per application instance, so a request pays for the lookup once.
 */
final class OrgLocations
{
    private const KEY = 'org.locations.ready';

    /** True only when the table and ALL the columns exist (departments, employees, movement history): then every center rule can run. */
    public static function ready(): bool
    {
        $app = app();

        if (! $app->bound(self::KEY)) {
            $app->instance(self::KEY, self::lookup());
        }

        return (bool) $app->make(self::KEY);
    }

    /** Forget the remembered answer (tests that build the schema after the first call). */
    public static function forget(): void
    {
        $app = app();

        if ($app->bound(self::KEY)) {
            $app->forgetInstance(self::KEY);
        }
    }

    /** Does this institute have at least one ACTIVE center? False when the feature is not installed on this database. */
    public static function tenantHasCenters(int $tenantId): bool
    {
        if (! self::ready() || $tenantId <= 0) {
            return false;
        }

        return DB::table('org_locations')
            ->where('sub_institute_id', $tenantId)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->exists();
    }

    private static function lookup(): bool
    {
        try {
            return Schema::hasTable('org_locations')
                && Schema::hasColumn('hrms_departments', 'location_id')
                && Schema::hasColumn('tbluser', 'location_id')
                // The movement history stores the center beside the department; a half-migrated database must not 500 on a save.
                && Schema::hasColumn('s_mobility_transfers', 'to_location_id');
        } catch (\Throwable) {
            // Never let a schema probe be the reason a request fails: "not ready" is the safe answer.
            return false;
        }
    }
}
