<?php

namespace App\Services\Org;

use App\Support\OrgLocations;
use Illuminate\Support\Facades\DB;

/**
 * THE CENTER RULES FOR EMPLOYEES (docs/organization-structure/PLAN.md, R7 and R8). One answer for create and update, so the add form, the edit form and the
 * API cannot disagree.
 *
 *   R7  if the employee's department has a center, the employee's center IS that center (filled in when the request does not say, refused when it names another);
 *       if the department is institute-wide, the center is free: any active center of the institute, or none;
 *   R8  when the institute has at least one active center, a NEW employee must have one (create only; an existing employee is never forced).
 *
 * `resolve()` is called by EmployeeDirectoryController::store() and ::update() only. It is deliberately NOT called from EmployeeFactory: the Talent offer-accept
 * path creates employees through the factory with no center input, and R8 must not break it.
 *
 * On a database where the center columns do not exist yet (OrgLocations::ready() false) it does nothing, so a deploy that is ahead of the migration keeps
 * working exactly as before.
 */
final class EmployeeCenterRules
{
    /**
     * @param  bool  $isCreate         true for a new employee
     * @param  bool  $hasLocation      the request carries a location_id key
     * @param  mixed $requested        its value (anything that is not a positive integer means "no center")
     * @param  bool  $hasDepartment    the request carries a department_id key
     * @param  ?int  $departmentId     the department the employee will have AFTER the save (the request's, else the current one)
     * @param  ?int  $existingLocation the employee's center now (null on create)
     * @return array{0: ?int, 1: bool, 2: ?string} [center to store, whether to write the column, error message]
     */
    public static function resolve(
        int $tenantId,
        bool $isCreate,
        bool $hasLocation,
        $requested,
        bool $hasDepartment,
        ?int $departmentId,
        ?int $existingLocation
    ): array {
        if (! OrgLocations::ready()) {
            return [null, false, null];
        }

        // An update that touches neither the center nor the department leaves the center alone (and is not re-validated: an old mismatch stays editable).
        if (! $isCreate && ! $hasLocation && ! $hasDepartment) {
            return [$existingLocation, false, null];
        }

        $location = $hasLocation ? DepartmentCenterRules::normalise($requested) : ($isCreate ? null : $existingLocation);
        $deptCenter = $departmentId ? DepartmentCenterRules::centerOf($tenantId, $departmentId) : null;

        if ($deptCenter !== null) {
            if ($hasLocation && $location !== null && $location !== $deptCenter) {
                return [null, false, 'This department belongs to center ' . (DepartmentCenterRules::centerName($tenantId, $deptCenter) ?? 'another center')
                    . '. Choose that center, or a department of the center you picked.'];
            }

            $location = $deptCenter;
        }

        // A center the employee ALREADY has stays valid even if it was deactivated since; only a NEW choice must be an active center of this institute.
        if ($location !== null && $location !== $existingLocation && ($error = DepartmentCenterRules::centerUsable($tenantId, $location))) {
            return [null, false, $error];
        }

        if ($isCreate && $location === null && OrgLocations::tenantHasCenters($tenantId)) {
            return [null, false, 'Choose a center.'];
        }

        return [$location, $isCreate || $location !== $existingLocation, null];
    }

    public static function departmentName(int $tenantId, ?int $departmentId): ?string
    {
        if (! $departmentId) {
            return null;
        }

        $name = DB::table('hrms_departments')->where('id', $departmentId)->where('sub_institute_id', $tenantId)->value('department');

        return $name !== null ? (string) $name : null;
    }
}
