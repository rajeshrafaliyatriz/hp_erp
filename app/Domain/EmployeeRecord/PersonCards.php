<?php

namespace App\Domain\EmployeeRecord;

use App\Services\Group\GroupDelegates;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A PERSON AS THE EMPLOYEE RECORD SHOWS THEM: `{id, name, employee_no, department}` (CONTRACT 4.4), the same four things wherever a person is named (the manager, the chain above them, the
 * people who report to them).
 *
 * Every lookup is limited to ONE organisation, to people who are not deleted, and never returns a group administrator's technical delegate (not an employee). A person who is not found is
 * simply absent: nothing is guessed, and an id of another organisation never gives a name.
 */
final class PersonCards
{
    /** The people of an organisation with their department's name, ready to filter. Columns: id, first_name, middle_name, last_name, user_name, employee_no, reporting_manager_id, status, department_name. */
    public static function query(int $tenantId): Builder
    {
        return DB::table('tbluser as u')
            ->leftJoin('hrms_departments as d', function ($join) use ($tenantId) {
                $join->on('d.id', '=', 'u.department_id')
                    ->where('d.sub_institute_id', '=', $tenantId)
                    ->whereNull('d.deleted_at');
            })
            ->where('u.sub_institute_id', $tenantId)
            ->whereNull('u.deleted_at')
            ->when(GroupDelegates::markerColumnExists(), fn ($query) => $query->whereNull('u.group_home_user_id'))
            ->select(['u.id', 'u.first_name', 'u.middle_name', 'u.last_name', 'u.user_name', 'u.employee_no', 'u.reporting_manager_id', 'u.status', DB::raw('d.department as department_name')]);
    }

    /** @return array{id: int, name: string, employee_no: ?string, department: ?string} */
    public static function card(object $row): array
    {
        $employeeNo = trim((string) ($row->employee_no ?? ''));
        $department = trim((string) ($row->department_name ?? ''));

        return [
            'id' => (int) $row->id,
            'name' => self::name($row),
            'employee_no' => $employeeNo !== '' ? $employeeNo : null,
            'department' => $department !== '' ? $department : null,
        ];
    }

    /**
     * The people of an organisation by id, as cards, keyed by id. Only the ones that exist in this organisation come back.
     *
     * @param list<int> $ids
     * @return array<int, array{id: int, name: string, employee_no: ?string, department: ?string}>
     */
    public static function many(int $tenantId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id) => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $cards = [];
        foreach (self::query($tenantId)->whereIn('u.id', $ids)->get() as $row) {
            $cards[(int) $row->id] = self::card($row);
        }

        return $cards;
    }

    /** The name of a person as the directory writes it: first, middle and last name with one space between the ones that are filled in; the login name only when there is no name at all. */
    public static function name(object $row): string
    {
        $parts = [];

        foreach (['first_name', 'middle_name', 'last_name'] as $column) {
            $part = trim((string) ($row->{$column} ?? ''));

            if ($part !== '') {
                $parts[] = $part;
            }
        }

        return $parts !== [] ? implode(' ', $parts) : trim((string) ($row->user_name ?? ''));
    }
}
