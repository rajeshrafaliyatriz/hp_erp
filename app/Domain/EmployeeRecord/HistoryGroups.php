<?php

namespace App\Domain\EmployeeRecord;

/**
 * THE WORDS AND THE RULES OF THE HISTORY TAB (CONTRACT 4.6) that are only data: the nine groups, which audit type and which field belongs to which group, the titles, and the fields whose values
 * are never shown.
 *
 * Kept apart from HistoryReader so a new field is one line here, and so the reader reads as the steps it takes.
 */
final class HistoryGroups
{
    /** The groups, in the order the screen offers them (and the order the pieces of one audit entry are listed in). */
    public const ALL = ['profile', 'address', 'job', 'reporting', 'status', 'schedule', 'transfer', 'emergency', 'responsibility'];

    /** The audit entry of a profile save: it is split into the groups of the fields it changed. Every other type below belongs to one group. */
    public const UPDATED = 'employee.updated';

    /** The `source` of the integration event a completed promotion writes (MobilityPromotionController); the only `employee.role_assigned` the history lists. */
    public const PROMOTION_SOURCE = 'mobility.promotion';

    /** type => group */
    public const TYPE_GROUP = [
        'employee.role_changed' => 'job',
        'employee.grade_changed' => 'job',
        'employee.role_assigned' => 'job',
        'employee.department_assigned' => 'job',
        'employee.department_unassigned' => 'job',
        'employee_reporting_line.changed' => 'reporting',
        'hrms.employee_status_changed' => 'status',
        'attendance.schedule_assigned' => 'schedule',
        'attendance.shift_assigned' => 'schedule',
        'attendance.schedule_drift_resolved' => 'schedule',
        'employee.emergency_contact_added' => 'emergency',
        'employee.emergency_contact_changed' => 'emergency',
        'employee.emergency_contact_removed' => 'emergency',
        'employee.level_changed' => 'responsibility',
        'employee.responsibility_added' => 'responsibility',
        'employee.responsibility_changed' => 'responsibility',
        'employee.responsibility_removed' => 'responsibility',
    ];

    /** type => the title of its item. */
    public const TITLE = [
        'employee.role_changed' => 'Role changed',
        'employee.grade_changed' => 'Grade changed',
        'employee.role_assigned' => 'Promotion completed',
        'employee.department_assigned' => 'Moved into a department',
        'employee.department_unassigned' => 'Removed from a department',
        'employee_reporting_line.changed' => 'Reporting manager changed',
        'hrms.employee_status_changed' => 'Account status changed',
        'attendance.schedule_assigned' => 'Schedule changed',
        'attendance.shift_assigned' => 'Shift changed',
        'attendance.schedule_drift_resolved' => 'Schedule mismatch resolved',
        'employee.emergency_contact_added' => 'Emergency contact added',
        'employee.emergency_contact_changed' => 'Emergency contact changed',
        'employee.emergency_contact_removed' => 'Emergency contact removed',
        'employee.level_changed' => 'Level of responsibility changed',
        'employee.responsibility_added' => 'Responsibility added',
        'employee.responsibility_changed' => 'Responsibility changed',
        'employee.responsibility_removed' => 'Responsibility removed',
    ];

    /** group => the title of an item that changed several things of that group at once (one thing changed: "{label} changed"). */
    public const GROUP_TITLE = [
        'profile' => 'Profile updated',
        'address' => 'Address updated',
        'job' => 'Job details updated',
        'reporting' => 'Reporting line updated',
        'status' => 'Account status changed',
        'schedule' => 'Schedule changed',
        'responsibility' => 'Level of responsibility changed',
    ];

    /**
     * Fields whose VALUES are never shown, whatever the audit store kept: the address lines, the PIN, the bank, the identity numbers, the date of birth and the e-mail and mobile number
     * (the audit store already keeps no value for a field it classes `changed_only` and only a part of a `masked` one; this list is for a writer that stored one anyway, and it matches the
     * fields the organisation can hide from a colleague: ProfileVisibility). The item still says that the field changed: `hidden: true` and no values.
     */
    public const PERSONAL_FIELDS = ['address', 'address_2', 'pincode', 'landmark', 'bank_name', 'branch_name', 'account_no', 'ifsc_code', 'aadhar_no', 'birthdate', 'email', 'mobile'];

    /**
     * What the Employee Directory writes into a transfer's remarks by itself. They are not a reason somebody typed, so they are never offered as the `note`.
     * (Exact texts, copied from EmployeeDirectoryController: `store`, `update` and `bulkCenter`.)
     */
    public const AUTOMATIC_REMARKS = [
        'Employee created in Employee Directory',
        'Department changed from Employee Directory',
        'Center changed from Employee Directory',
        'Department and center changed from Employee Directory',
        'Center changed (bulk) from Employee Directory',
    ];

    /** field of an audit change (the column of `tbluser` it is) => group. A field that is not here is the profile's. */
    private const FIELD_GROUP = [
        'address' => 'address', 'address_2' => 'address', 'city' => 'address', 'state' => 'address', 'pincode' => 'address', 'country_code' => 'address', 'landmark' => 'address',
        'department_id' => 'job', 'location_id' => 'job', 'jobtitle_id' => 'job', 'allocated_standards' => 'job', 'user_profile_id' => 'job',
        'reporting_manager_id' => 'reporting', 'reporting_method' => 'reporting',
        'status' => 'status',
        'shift_id' => 'schedule', 'shift' => 'schedule', 'week' => 'schedule',
        'subject_ids' => 'responsibility', 'level' => 'responsibility',
    ];

    private const WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /** The group a changed field belongs to. */
    public static function groupOfField(string $field): string
    {
        if (isset(self::FIELD_GROUP[$field])) {
            return self::FIELD_GROUP[$field];
        }

        // The weekly hours: monday, monday_in_date, monday_out_date ... sunday_out_date.
        foreach (self::WEEKDAYS as $day) {
            if ($field === $day || str_starts_with($field, $day . '_')) {
                return 'schedule';
            }
        }

        return 'profile';
    }

    /**
     * The audit types to ask the store for. With a group chosen only the types that can hold an entry of that group: its own types, and the profile save (`employee.updated`) when the group is
     * made of fields; the transfers and the emergency contacts have no fields in a profile save.
     *
     * @return list<string>
     */
    public static function auditTypesFor(?string $group): array
    {
        if ($group === null) {
            return array_merge([self::UPDATED], array_keys(self::TYPE_GROUP));
        }

        $types = array_keys(array_filter(self::TYPE_GROUP, fn (string $of) => $of === $group));

        if (! in_array($group, ['transfer', 'emergency'], true)) {
            $types[] = self::UPDATED;
        }

        return $types;
    }

    /** "Centre" is "Center" everywhere in the product (decision D8), including in the labels stored before it was decided. For LABELS only: the names of the organisation's own records stay as they are. */
    public static function label(string $text): string
    {
        return str_replace(['Centre', 'centre'], ['Center', 'center'], $text);
    }
}
