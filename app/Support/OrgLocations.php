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

    /**
     * The institute's ACTIVE centers as [{value, label}] (value = the center id as text), in the order the HR dashboard's filter uses: sort_order, then name. An empty list when the
     * feature is not installed on this database or the institute has none: the caller says so ("None set up"), it never falls back to free text.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(int $tenantId): array
    {
        if (! self::ready() || $tenantId <= 0) {
            return [];
        }

        return DB::table('org_locations')
            ->where('sub_institute_id', $tenantId)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($center) => ['value' => (string) $center->id, 'label' => (string) $center->name])
            ->values()
            ->all();
    }

    /**
     * Names of the institute's centers by id ([id => name]; active or switched off, never deleted, never another institute's). Ids that are not found are simply absent.
     *
     * @param  array<int, int|string>  $ids
     * @return array<int, string>
     */
    public static function namesByIds(int $tenantId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id): bool => $id > 0)));

        if ($ids === [] || $tenantId <= 0 || ! self::ready()) {
            return [];
        }

        return DB::table('org_locations')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->pluck('name', 'id')
            ->map(fn ($name): string => (string) $name)
            ->all();
    }

    /** Is this id one of the institute's centers (not deleted)? A request that names another institute's center, or none, is ignored by the caller. */
    public static function belongsTo(int $tenantId, int $centerId): bool
    {
        return $centerId > 0 && self::namesByIds($tenantId, [$centerId]) !== [];
    }

    /**
     * The people who work at one center, as a subquery for `->whereIn('user_id', OrgLocations::peopleAt($tenant, $center))`. Every row that carries an employee id
     * (reviews, transfers, exits, onboarding journeys) can be narrowed to a center this way; rows with no employee behind them (postings, applications) cannot.
     */
    public static function peopleAt(int $tenantId, int $centerId): \Closure
    {
        return static function ($query) use ($tenantId, $centerId): void {
            $query->select('id')->from('tbluser')->where('sub_institute_id', $tenantId)->where('location_id', $centerId);
        };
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
