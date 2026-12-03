<?php

namespace App\Services\Org;

use App\Services\Group\GroupAccess;
use App\Services\Group\GroupActor;
use App\Services\Group\GroupDelegates;
use App\Support\OrgLocations;
use Illuminate\Support\Facades\DB;

/**
 * THE ORGANIZATION TREE: Organization -> institutes -> centers -> departments, with head counts (docs/organization-structure/PLAN.md, section 7.2).
 *
 *   caller is a group admin (GroupAccess::resolve)  -> the parent institute and every live branch of it, one entry each;
 *   anybody else                                      -> their own institute only (the parent's NAME is shown as the organization, nothing else about it).
 *
 * Who may see other institutes is decided ONLY by GroupAccess, never by a request value or by holding the Administrator profile.
 *
 * "People" means the same thing as the headcount tile (WorkforceMetricsService::activeEmployeeQuery): status 1, not deleted, not terminated, and never a group
 * delegate (a helper account that is not a person). So the numbers here, in the Centers list and on the HR dashboard agree.
 *
 * Per institute:
 *   centers[]           every non-deleted center (inactive ones too, flagged), each with its departments and head counts;
 *   institute_wide      the departments that belong to no center (location_id NULL), with the people in them (they may also have a center);
 *   unassigned_employees  people with no center - the ones a center filter hides;
 *   employees_without_department  people with no department.
 *
 * On a database where the center columns do not exist yet, `centers` is empty, every department is institute-wide and everybody is unassigned, so the
 * screen still renders.
 */
final class OrgStructureService
{
    /** @return array<string, mixed> */
    public function build(int $callerTenantId, ?GroupActor $actor): array
    {
        $own = $this->school($callerTenantId);

        if ($actor !== null) {
            $parentId = $actor->parentId;
            $ids = array_merge([$parentId], array_map(fn ($child) => (int) $child->id, GroupAccess::children($parentId)));
            $organization = $this->school($parentId);
        } else {
            $parentId = $own && ! empty($own->parent_sub_institute_id) ? (int) $own->parent_sub_institute_id : null;
            $ids = [$callerTenantId];
            $organization = $parentId ? $this->school($parentId) : $own;
        }

        $institutes = [];

        foreach ($ids as $id) {
            $institute = $this->institute($id);

            if ($institute === null) {
                continue;
            }

            $institute['is_current'] = $id === $callerTenantId;
            $institute['is_parent'] = $parentId !== null && $id === $parentId;
            $institutes[] = $institute;
        }

        return [
            'organization' => $organization ? ['id' => (int) $organization->id, 'name' => $organization->SchoolName] : null,
            'is_group_admin' => $actor !== null,
            'centers_installed' => OrgLocations::ready(),
            'institutes' => $institutes,
        ];
    }

    /**
     * Employees for one department, limited to the same institute visibility
     * boundary as the structure graph. The graph deliberately receives only
     * display-safe fields; it must never become a second employee-directory
     * export endpoint.
     *
     * @return array<int, array<string, mixed>>
     */
    public function employees(int $callerTenantId, ?GroupActor $actor, int $departmentId): array
    {
        $tenantIds = $this->visibleInstituteIds($callerTenantId, $actor);

        $department = DB::table('hrms_departments')
            ->where('id', $departmentId)
            ->whereIn('sub_institute_id', $tenantIds)
            ->whereNull('deleted_at')
            ->first(['id', 'sub_institute_id']);

        if ($department === null) {
            return [];
        }

        $ready = OrgLocations::ready();

        return DB::table('tbluser as u')
            ->leftJoin('s_user_jobrole as j', function ($join) use ($department) {
                $join->on('u.jobtitle_id', '=', 'j.id')
                    ->where('j.sub_institute_id', '=', $department->sub_institute_id)
                    ->whereNull('j.deleted_at');
            })
            ->when($ready, fn ($query) => $query->leftJoin('org_locations as loc', function ($join) use ($department) {
                $join->on('u.location_id', '=', 'loc.id')
                    ->where('loc.sub_institute_id', '=', $department->sub_institute_id)
                    ->whereNull('loc.deleted_at');
            }))
            ->where('u.sub_institute_id', $department->sub_institute_id)
            ->where('u.department_id', $departmentId)
            ->where('u.status', 1)
            ->whereNull('u.deleted_at')
            ->whereNull('u.terminated_date')
            ->when(GroupDelegates::markerColumnExists(), fn ($query) => $query->whereNull('u.group_home_user_id'))
            ->orderBy('u.first_name')
            ->orderBy('u.last_name')
            ->get(array_merge([
                'u.id',
                'u.first_name',
                'u.middle_name',
                'u.last_name',
                'u.employee_no',
                'u.status',
                'u.department_id',
                'u.location_id',
                DB::raw("TRIM(CONCAT_WS(' ', NULLIF(u.first_name, ''), NULLIF(u.middle_name, ''), NULLIF(u.last_name, ''))) as full_name"),
                DB::raw('j.jobrole as jobrole'),
            ], $ready ? [DB::raw('loc.name as location_name')] : []))
            ->map(fn ($employee) => [
                'id' => (int) $employee->id,
                'full_name' => (string) ($employee->full_name ?: 'Unnamed employee'),
                'employee_no' => $employee->employee_no,
                'status' => (int) $employee->status,
                'department_id' => $employee->department_id !== null ? (int) $employee->department_id : null,
                'location_id' => $employee->location_id !== null ? (int) $employee->location_id : null,
                'location_name' => $ready ? $employee->location_name : null,
                'jobrole' => $employee->jobrole,
                'institute_id' => (int) $department->sub_institute_id,
            ])
            ->values()
            ->all();
    }

    /** One institute's branch of the tree, or null when it does not exist. */
    public function institute(int $sid): ?array
    {
        $school = $this->school($sid);

        if (! $school) {
            return null;
        }

        $ready = OrgLocations::ready();

        $people = fn () => DB::table('tbluser')
            ->where('sub_institute_id', $sid)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->whereNull('terminated_date')
            ->when(GroupDelegates::markerColumnExists(), fn ($q) => $q->whereNull('group_home_user_id'));

        $total = (int) $people()->count();

        $perDepartment = $people()
            ->whereNotNull('department_id')
            ->groupBy('department_id')
            ->select('department_id', DB::raw('COUNT(*) as n'))
            ->pluck('n', 'department_id');

        $perCenter = $ready
            ? $people()->whereNotNull('location_id')->groupBy('location_id')->select('location_id', DB::raw('COUNT(*) as n'))->pluck('n', 'location_id')
            : collect();

        $unassigned = $ready ? (int) $people()->whereNull('location_id')->count() : $total;

        $departments = DB::table('hrms_departments')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->orderBy('sort_order')
            ->orderBy('department')
            ->get(array_merge(['id', 'department', 'parent_id'], $ready ? ['location_id'] : []));

        $row = fn (object $d) => [
            'id' => (int) $d->id,
            'name' => (string) $d->department,
            'parent_id' => (int) $d->parent_id,
            'employees_count' => (int) ($perDepartment[$d->id] ?? 0),
        ];

        $wide = $departments->filter(fn ($d) => ! $ready || $d->location_id === null)->map($row)->values()->all();

        $centers = $ready
            ? DB::table('org_locations')
                ->where('sub_institute_id', $sid)
                ->whereNull('deleted_at')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'status'])
                ->map(function ($c) use ($departments, $perCenter, $row) {
                    $mine = $departments->filter(fn ($d) => $d->location_id !== null && (int) $d->location_id === (int) $c->id)->map($row)->values()->all();

                    return [
                        'id' => (int) $c->id,
                        'name' => $c->name,
                        'code' => $c->code,
                        'status' => (int) $c->status,
                        'departments_count' => count($mine),
                        'employees_count' => (int) ($perCenter[$c->id] ?? 0),
                        'departments' => $mine,
                    ];
                })
                ->values()
                ->all()
            : [];

        return [
            'id' => (int) $school->id,
            'name' => $school->SchoolName,
            'short_code' => $school->ShortCode,
            'employees_count' => $total,
            'centers' => $centers,
            'institute_wide' => [
                'departments_count' => count($wide),
                'employees_count' => (int) array_sum(array_column($wide, 'employees_count')),
                'departments' => $wide,
            ],
            'unassigned_employees' => $unassigned,
            'employees_without_department' => max(0, $total - (int) $perDepartment->sum()),
        ];
    }

    private function school(int $id): ?object
    {
        return DB::table('school_setup')
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->first(['id', 'SchoolName', 'ShortCode', 'parent_sub_institute_id']) ?: null;
    }

    /** @return array<int, int> */
    private function visibleInstituteIds(int $callerTenantId, ?GroupActor $actor): array
    {
        if ($actor === null) {
            return [$callerTenantId];
        }

        return array_values(array_unique(array_merge(
            [(int) $actor->parentId],
            array_map(fn ($child) => (int) $child->id, GroupAccess::children((int) $actor->parentId)),
        )));
    }
}
