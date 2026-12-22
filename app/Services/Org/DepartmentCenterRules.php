<?php

namespace App\Services\Org;

use App\Services\Group\GroupDelegates;
use App\Support\OrgLocations;
use Illuminate\Support\Facades\DB;

/**
 * THE CENTER RULES FOR DEPARTMENTS (plan docs/organization-structure/PLAN.md, R2-R6) in one place, so the controller edits stay small and every write path
 * (create, update, move under another parent, merge, duplicate) answers the same way.
 *
 *   R2  a department has 0 or 1 center; NULL = institute-wide;
 *   R3  duplicate name: conflict when same parent AND same name AND (either center is NULL OR both are equal) - so Sales@Adajan and Sales@Pal can sit side by
 *       side, but an institute-wide Sales and Sales@Adajan cannot;
 *   R4  a sub-department has the SAME center as its parent when the parent has one;
 *   R5  a department's center can change only while it has no employees and no sub-departments;
 *   R6  merge only inside one center (a centered source into an institute-wide target is allowed; the reverse is not).
 *
 * Every method returns null / false / the old behaviour when the center columns are not on this database yet (OrgLocations::ready()), so a deploy that is ahead
 * of the migration keeps working exactly as before.
 */
final class DepartmentCenterRules
{
    /** A request value to a center id: anything that is not a positive integer means "institute-wide" (NULL). */
    public static function normalise($value): ?int
    {
        $id = (int) $value;

        return $id > 0 ? $id : null;
    }

    /** The center a department sits in (NULL when institute-wide or when centers are not installed). */
    public static function centerOf(int $tenantId, int $departmentId): ?int
    {
        if (! OrgLocations::ready() || $departmentId <= 0) {
            return null;
        }

        $loc = DB::table('hrms_departments')
            ->where('id', $departmentId)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->value('location_id');

        return $loc !== null ? (int) $loc : null;
    }

    public static function centerName(int $tenantId, ?int $locationId): ?string
    {
        if (! $locationId || ! OrgLocations::ready()) {
            return null;
        }

        $name = DB::table('org_locations')->where('id', $locationId)->where('sub_institute_id', $tenantId)->value('name');

        return $name !== null ? (string) $name : null;
    }

    /** The error text when `$locationId` is not an ACTIVE, undeleted center of this institute; null when it is fine (or when none was asked for). */
    public static function centerUsable(int $tenantId, ?int $locationId): ?string
    {
        if ($locationId === null) {
            return null;
        }

        if (! OrgLocations::ready()) {
            return 'Centers are not set up on this database yet.';
        }

        $ok = DB::table('org_locations')
            ->where('id', $locationId)
            ->where('sub_institute_id', $tenantId)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->exists();

        return $ok ? null : 'Center not found, or it is inactive.';
    }

    /**
     * CREATE: which center a new department gets, and the error if the request cannot be honoured.
     * R4: under a centered parent the child is IN that center - auto-filled when the request does not say, refused when it names another one.
     *
     * @return array{0: ?int, 1: ?string} [center to store, error]
     */
    public static function forCreate(int $tenantId, int $parentId, $requested, bool $provided): array
    {
        $location = $provided ? self::normalise($requested) : null;

        if ($provided && $location !== null && ($error = self::centerUsable($tenantId, $location))) {
            return [null, $error];
        }

        $parentCenter = $parentId > 0 ? self::centerOf($tenantId, $parentId) : null;

        if ($parentCenter !== null) {
            if ($provided && $location !== null && $location !== $parentCenter) {
                return [null, 'A sub-department must be in the same center as its parent (' . (self::centerName($tenantId, $parentCenter) ?? 'its center') . ').'];
            }

            return [$parentCenter, null];
        }

        return [$location, null];
    }

    /** R4 for an EXISTING department that is moved under `$parentId` (or whose center is changed): the parent's center, if it has one, must be this one. */
    public static function forMove(int $tenantId, int $parentId, ?int $locationId): ?string
    {
        $parentCenter = $parentId > 0 ? self::centerOf($tenantId, $parentId) : null;

        if ($parentCenter !== null && $parentCenter !== $locationId) {
            return 'A sub-department must be in the same center as its parent (' . (self::centerName($tenantId, $parentCenter) ?? 'its center') . ').';
        }

        return null;
    }

    /**
     * R3. `$name` is compared the way the old check did (the column collation is case-insensitive). Soft-deleted rows never count.
     * An institute-wide department (`$locationId` NULL) conflicts with ANY same-named department at that level; a centered one conflicts with an institute-wide
     * one and with one in the SAME center.
     */
    public static function duplicateExists(int $tenantId, int $parentId, string $name, ?int $locationId, ?int $ignoreId = null): bool
    {
        $query = DB::table('hrms_departments')
            ->where('sub_institute_id', $tenantId)
            ->where('parent_id', $parentId)
            ->where('department', $name)
            ->whereNull('deleted_at')
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId));

        if (OrgLocations::ready() && $locationId !== null) {
            $query->where(fn ($w) => $w->whereNull('location_id')->orWhere('location_id', $locationId));
        }

        return $query->exists();
    }

    /** R5: why the center of this department cannot change right now, or null when it can. */
    public static function centerChangeBlocker(int $tenantId, int $departmentId): ?string
    {
        $employees = DB::table('tbluser')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('department_id', $departmentId)
            ->when(GroupDelegates::markerColumnExists(), fn ($q) => $q->whereNull('group_home_user_id'))
            ->count();

        $children = DB::table('hrms_departments')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('parent_id', $departmentId)
            ->count();

        if ($employees === 0 && $children === 0) {
            return null;
        }

        $parts = [];
        if ($employees > 0) {
            $parts[] = $employees . ' employee' . ($employees === 1 ? '' : 's');
        }
        if ($children > 0) {
            $parts[] = $children . ' sub-department' . ($children === 1 ? '' : 's');
        }

        return 'This department still has ' . implode(' and ', $parts) . ', so its center cannot be changed. Transfer the employees first (or move the sub-departments).';
    }

    /** R6: merging is allowed inside one center; a centered source may go into an institute-wide target, never the other way round. */
    public static function mergeBlocker(int $tenantId, object $source, object $target): ?string
    {
        if (! OrgLocations::ready()) {
            return null;
        }

        $from = isset($source->location_id) && $source->location_id !== null ? (int) $source->location_id : null;
        $to = isset($target->location_id) && $target->location_id !== null ? (int) $target->location_id : null;

        if ($from === $to || ($from !== null && $to === null)) {
            return null;
        }

        return 'Departments can only be merged inside the same center. "' . $source->department . '" is in '
            . ($from === null ? 'no center (institute-wide)' : (self::centerName($tenantId, $from) ?? 'another center'))
            . ' and "' . $target->department . '" is in ' . (self::centerName($tenantId, $to) ?? 'another center') . '.';
    }
}
