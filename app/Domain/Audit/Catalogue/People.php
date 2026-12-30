<?php

/**
 * People: the employee profile (Employee Directory). One entry for ordinary edits, one for a change of role (a security matter, so it fails closed: no audit row, no change).
 * The fields are the columns of `tbluser` the Employee Directory save may write.
 */
// The roster columns of `tbluser` (the shift and the seven weekdays' flags and times). A save that writes them outside RosterWriter (the legacy form, a host that has
// not run the schedule migrations yet) is no longer invisible; the Directory's own roster changes are audited as `attendance.schedule_assigned`.
$roster = ['shift_id' => ['label' => 'Shift', 'kind' => 'assignment']];
foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $weekday) {
    $roster[$weekday] = ['label' => ucfirst($weekday) . ' working day', 'type' => 'status', 'kind' => 'status', 'map' => ['1' => 'Working', '0' => 'Off']];
    $roster[$weekday . '_in_date'] = ['label' => ucfirst($weekday) . ' starts at'];
    $roster[$weekday . '_out_date'] = ['label' => ucfirst($weekday) . ' ends at'];
}

return [
    'employee.updated' => [
        'module' => 'hrms', 'sub_module' => 'Employee profile', 'tier' => 'business', 'label' => 'Employee profile updated', 'subject' => 'employee',
        'summary' => '{actor} updated the profile of {subject}',
        'fields' => [
            'name_suffix' => ['label' => 'Title'],
            'first_name' => ['label' => 'First name'],
            'middle_name' => ['label' => 'Middle name'],
            'last_name' => ['label' => 'Last name'],
            'email' => ['label' => 'Email'],
            'mobile' => ['label' => 'Mobile'],
            'gender' => ['label' => 'Gender'],
            'birthdate' => ['label' => 'Date of birth', 'type' => 'date'],
            // Where a person lives and banks is personal data: the log says that it changed, never the value (`changed_only`). The city, the state and the country say little by themselves and stay plain.
            'address' => ['label' => 'Address', 'class' => 'changed_only'],
            'address_2' => ['label' => 'Address line 2', 'class' => 'changed_only'],
            'city' => ['label' => 'City'],
            'state' => ['label' => 'State'],
            'pincode' => ['label' => 'PIN code', 'class' => 'changed_only'],
            'country_code' => ['label' => 'Country'],
            'bank_name' => ['label' => 'Bank name', 'class' => 'changed_only'],
            'branch_name' => ['label' => 'Bank branch', 'class' => 'changed_only'],
            'employee_no' => ['label' => 'Employee number'],
            'joined_date' => ['label' => 'Joining date', 'type' => 'date'],
            'qualification' => ['label' => 'Qualification'],
            'total_experience' => ['label' => 'Total experience (years)', 'type' => 'number'],
            'department_id' => ['label' => 'Department', 'type' => 'reference', 'ref' => 'department'],
            'location_id' => ['label' => 'Center', 'type' => 'reference', 'ref' => 'center', 'kind' => 'relationship'],
            'jobtitle_id' => ['label' => 'Job role', 'type' => 'reference', 'ref' => 'jobrole', 'kind' => 'assignment'],
            'reporting_manager_id' => ['label' => 'Reporting manager', 'type' => 'reference', 'ref' => 'user', 'kind' => 'relationship'],
            'reporting_method' => ['label' => 'Reporting method'],
            // `tbluser.subject_ids` holds a row id of the levels table (the lowest one of the chosen level), not the level: the Employee record's History turns it into the level's name when it reads.
            'subject_ids' => ['label' => 'Level of responsibility'],
            'status' => ['label' => 'Account status', 'type' => 'status', 'kind' => 'status', 'map' => ['1' => 'Active', '0' => 'Suspended']],
        ] + $roster,
    ],
    // The grade of a person (Master Setup > Designations and grades): the words of the step, before and after. Written by App\Services\People\EmployeeGrade inside the save that changes it.
    'employee.grade_changed' => [
        'module' => 'hrms', 'sub_module' => 'Employee profile', 'tier' => 'business', 'label' => 'Employee grade changed', 'subject' => 'employee',
        'summary' => '{actor} changed the grade of {subject} from {old:grade|not set} to {new:grade|not set}',
        'fields' => [
            'grade' => ['label' => 'Grade', 'kind' => 'assignment'],
        ],
    ],
    'employee.role_changed' => [
        'module' => 'rbac', 'sub_module' => 'Role assignment', 'tier' => 'security', 'label' => 'Employee role changed', 'subject' => 'employee',
        'summary' => '{actor} changed the role of {subject} from {old:user_profile_id|none} to {new:user_profile_id}',
        'fields' => [
            'user_profile_id' => ['label' => 'Role', 'type' => 'reference', 'ref' => 'role', 'kind' => 'assignment'],
        ],
    ],
];
