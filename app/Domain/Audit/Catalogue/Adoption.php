<?php

/**
 * Adoption wave 1: the flows where the detail matters most, replacing the coarse "made a change" line of the coverage floor with a real event (who, which record, what changed in
 * words, before and after where it is a field). One entry per event type; the call sits in the controller, inside the business transaction.
 *
 * What is NOT in an entry on purpose: a secret (no password field exists anywhere below), an amount of money (`amount` is overridden to `changed_only`, so the log says an amount was
 * recorded, not how much), free text a person typed (a leave comment or reason can hold health details: only structured facts are recorded).
 *
 * Fail closed or open is decided by `config('audit.fail_closed')`, not here: `rights.module_access_changed`, `user.created` and `user.deleted` fail closed, every other type fails open.
 */
return [
    // ---- Roles and Permissions: which modules an organisation may use -------------------------------------------------------------------------------------------------------
    'rights.module_access_changed' => [
        'module' => 'rbac', 'sub_module' => 'Module access', 'tier' => 'security', 'label' => 'Modules switched on or off', 'subject' => 'organisation', 'changes' => false,
        'summary' => '{actor} changed which modules {subject} uses: switched on {with:switched_on|nothing}; switched off {with:switched_off|nothing}',
        'fields' => [
            'modules_on' => ['label' => 'Modules switched on', 'type' => 'text', 'kind' => 'added'],
            'modules_off' => ['label' => 'Modules switched off', 'type' => 'text', 'kind' => 'removed'],
        ],
    ],

    // ---- Imports --------------------------------------------------------------------------------------------------------------------------------------------------------------
    // ONE event per file, with counts and the file name. Never a row of the file.
    'import.users_imported' => [
        'module' => 'import', 'sub_module' => 'People import', 'tier' => 'business', 'label' => 'People imported from a file', 'subject' => 'organisation', 'changes' => false,
        'summary' => '{actor} imported people from the file "{with:file|a file}" into {subject}: {with:created|0} created, {with:updated|0} updated, {with:skipped|0} skipped, {with:failed|0} failed',
    ],

    // ---- User accounts created by the platform owner (api/user-signup) --------------------------------------------------------------------------------------------------------
    'user.created' => [
        'module' => 'hrms', 'sub_module' => 'User accounts', 'tier' => 'security', 'label' => 'User account created', 'subject' => 'user',
        'summary' => '{actor} created the user account of {subject}',
        'fields' => [
            'first_name' => ['label' => 'First name'],
            'last_name' => ['label' => 'Last name'],
            'user_name' => ['label' => 'Username'],
            'email' => ['label' => 'Email'],
            'user_profile_id' => ['label' => 'Role', 'type' => 'reference', 'ref' => 'role', 'kind' => 'assignment'],
            'status' => ['label' => 'Account status', 'type' => 'status', 'kind' => 'status', 'map' => ['1' => 'Active', '0' => 'Suspended']],
            'is_admin' => ['label' => 'Administrator of the organisation', 'type' => 'bool'],
            'department_id' => ['label' => 'Department', 'type' => 'reference', 'ref' => 'department'],
            'sub_institute_id' => ['label' => 'Organisation', 'type' => 'reference', 'ref' => 'organisation', 'kind' => 'relationship'],
        ],
    ],
    // The role of an existing account is NOT a field here: it is `employee.role_changed` (People.php), which fails closed, exactly as in the Employee Directory.
    'user.updated' => [
        'module' => 'hrms', 'sub_module' => 'User accounts', 'tier' => 'security', 'label' => 'User account updated', 'subject' => 'user',
        'summary' => '{actor} updated the user account of {subject}',
        'fields' => [
            'first_name' => ['label' => 'First name'],
            'last_name' => ['label' => 'Last name'],
            'user_name' => ['label' => 'Username'],
            'email' => ['label' => 'Email'],
            'status' => ['label' => 'Account status', 'type' => 'status', 'kind' => 'status', 'map' => ['1' => 'Active', '0' => 'Suspended']],
            'is_admin' => ['label' => 'Administrator of the organisation', 'type' => 'bool'],
            'department_id' => ['label' => 'Department', 'type' => 'reference', 'ref' => 'department'],
            'sub_institute_id' => ['label' => 'Organisation', 'type' => 'reference', 'ref' => 'organisation', 'kind' => 'relationship'],
        ],
    ],
    'user.deleted' => [
        'module' => 'hrms', 'sub_module' => 'User accounts', 'tier' => 'security', 'label' => 'User account deleted', 'subject' => 'user', 'changes' => false,
        'summary' => '{actor} deleted the user account of {subject}',
    ],

    // ---- Organisations ------------------------------------------------------------------------------------------------------------------------------------------------------
    // The event belongs to the NEW organisation (it is its tenant), not to the organisation of the person who created it.
    'organization.created' => [
        'module' => 'organization', 'sub_module' => 'Organisation setup', 'tier' => 'business', 'label' => 'Organisation created', 'subject' => 'organisation', 'changes' => false,
        'summary' => '{actor} created the organisation {subject}',
    ],
    // One event per component added (departments, roles, tasks, skills, KASBA items, competencies). `with` carries the industry, the pack version and how many rows were created, reused and left alone.
    'organization.industry_pack_applied' => [
        'module' => 'organization', 'sub_module' => 'Organisation setup', 'tier' => 'business', 'label' => 'Industry pack content added', 'subject' => 'organisation', 'changes' => false,
        'summary' => '{actor} added the {with:component|starter content} of the {with:industry|industry} pack to {subject}',
    ],

    // ---- Departments: employees moved in and out ----------------------------------------------------------------------------------------------------------------------------
    // One event per employee moved. A request that moves more than 200 people writes ONE event carrying the count (`with.employees`), and says so (`with.individual_events`).
    'employee.department_assigned' => [
        'module' => 'hrms', 'sub_module' => 'Department assignment', 'tier' => 'business', 'label' => 'Employee moved into a department', 'subject' => 'employee',
        'summary' => '{actor} moved {subject} into {with:department|a department}',
        'fields' => [
            'department_id' => ['label' => 'Department', 'type' => 'reference', 'ref' => 'department', 'kind' => 'assignment'],
        ],
    ],
    'employee.department_unassigned' => [
        'module' => 'hrms', 'sub_module' => 'Department assignment', 'tier' => 'business', 'label' => 'Employee removed from a department', 'subject' => 'employee',
        'summary' => '{actor} removed {subject} from {with:department|a department}',
        'fields' => [
            'department_id' => ['label' => 'Department', 'type' => 'reference', 'ref' => 'department', 'kind' => 'removed'],
        ],
    ],

    // ---- Attendance: shifts -------------------------------------------------------------------------------------------------------------------------------------------------
    // No audit reference exists for a shift, so the shift is recorded by NAME (looked up when the event is written, so a later rename cannot rewrite history).
    'attendance.shift_assigned' => [
        'module' => 'attendance', 'sub_module' => 'Shifts', 'tier' => 'business', 'label' => 'Employee put on a shift', 'subject' => 'employee',
        'summary' => '{actor} put {subject} on the shift {with:shift|a shift}',
        'fields' => [
            'shift' => ['label' => 'Shift', 'type' => 'text', 'kind' => 'assignment'],
        ],
    ],

    // ---- Leave: requests ----------------------------------------------------------------------------------------------------------------------------------------------------
    // `leave.request_decided`, not `leave.decided`: `leave.decided` is the notification event of the single decision (NotificationDispatcher turns it into a message to the
    // applicant, and reads fields this event does not carry). An audit event of the same name would send a notice and break on a missing field.
    'leave.request_decided' => [
        'module' => 'leave', 'sub_module' => 'Leave decisions', 'tier' => 'business', 'label' => 'Leave request decided', 'subject' => 'employee',
        'summary' => '{actor} decided a {with:leave_type|leave} request of {subject} for {with:dates|the requested dates}: {with:outcome|decided}',
        'fields' => [
            'status' => [
                'label' => 'Request status', 'type' => 'status', 'kind' => 'status',
                'map' => [
                    'pending' => 'Pending', 'approved' => 'Approved', 'approved_lwp' => 'Approved (loss of pay)', 'rejected' => 'Rejected', 'sent_back' => 'Sent back',
                    'cancelled' => 'Cancelled', 'withdrawn' => 'Withdrawn', 'waiting_next_approver' => 'Approved at this stage, waiting for the next approver',
                ],
            ],
        ],
    ],
    'leave.request_cancelled' => [
        'module' => 'leave', 'sub_module' => 'Leave requests', 'tier' => 'business', 'label' => 'Approved leave cancelled', 'subject' => 'employee',
        'summary' => '{actor} cancelled the approved {with:leave_type|leave} of {subject} for {with:dates|the requested dates}',
        'fields' => [
            'status' => [
                'label' => 'Request status', 'type' => 'status', 'kind' => 'status',
                'map' => ['approved' => 'Approved', 'approved_lwp' => 'Approved (loss of pay)', 'cancelled' => 'Cancelled'],
            ],
        ],
    ],
    'leave.request_withdrawn' => [
        'module' => 'leave', 'sub_module' => 'Leave requests', 'tier' => 'business', 'label' => 'Leave request withdrawn', 'subject' => 'employee',
        'summary' => '{actor} withdrew the pending {with:leave_type|leave} request of {subject} for {with:dates|the requested dates}',
        'fields' => [
            'status' => ['label' => 'Request status', 'type' => 'status', 'kind' => 'status', 'map' => ['pending' => 'Pending', 'withdrawn' => 'Withdrawn']],
        ],
    ],

    // ---- Leave: configuration -----------------------------------------------------------------------------------------------------------------------------------------------
    'leave.type_created' => [
        'module' => 'leave', 'sub_module' => 'Leave types', 'tier' => 'business', 'label' => 'Leave type created', 'subject' => 'leave_type',
        'summary' => '{actor} created the leave type "{with:name}"',
        'fields' => [
            'leave_type' => ['label' => 'Name'],
            'sort_order' => ['label' => 'Display order', 'type' => 'number'],
            'status' => ['label' => 'Status', 'type' => 'status', 'kind' => 'status', 'map' => ['1' => 'Enabled', '0' => 'Disabled']],
            'carry_forward' => ['label' => 'Carry forward', 'type' => 'bool'],
        ],
    ],
    'leave.type_updated' => [
        'module' => 'leave', 'sub_module' => 'Leave types', 'tier' => 'business', 'label' => 'Leave type updated', 'subject' => 'leave_type',
        'summary' => '{actor} updated the leave type "{with:name}"',
        'fields' => [
            'leave_type' => ['label' => 'Name'],
            'sort_order' => ['label' => 'Display order', 'type' => 'number'],
            'status' => ['label' => 'Status', 'type' => 'status', 'kind' => 'status', 'map' => ['1' => 'Enabled', '0' => 'Disabled']],
            'carry_forward' => ['label' => 'Carry forward', 'type' => 'bool'],
        ],
    ],
    'leave.type_status_changed' => [
        'module' => 'leave', 'sub_module' => 'Leave types', 'tier' => 'business', 'label' => 'Leave type switched on or off', 'subject' => 'leave_type',
        'summary' => '{actor} {with:action|changed the status of} the leave type "{with:name}"',
        'fields' => [
            'status' => ['label' => 'Status', 'type' => 'status', 'kind' => 'status', 'map' => ['1' => 'Enabled', '0' => 'Disabled']],
        ],
    ],
    'leave.type_deleted' => [
        'module' => 'leave', 'sub_module' => 'Leave types', 'tier' => 'business', 'label' => 'Leave type deleted', 'subject' => 'leave_type', 'changes' => false,
        'summary' => '{actor} deleted the leave type "{with:name}"',
    ],
    // One event per department and leave type whose yearly entitlement really changed (the screen saves the whole grid; the cells that did not change write nothing).
    'leave.allocation_changed' => [
        'module' => 'leave', 'sub_module' => 'Leave entitlements', 'tier' => 'business', 'label' => 'Yearly leave entitlement changed', 'subject' => 'leave_type',
        'summary' => '{actor} changed the yearly {with:leave_type|leave} entitlement of {with:department|a department} {with:detail} (leave year {with:year})',
        'fields' => [
            'value' => ['label' => 'Days a year', 'type' => 'number'],
        ],
    ],
    // One event per role whose leave permissions changed.
    'leave.roles_changed' => [
        'module' => 'leave', 'sub_module' => 'Leave roles', 'tier' => 'business', 'label' => 'Leave permissions of a role changed', 'subject' => 'leave_role',
        'summary' => '{actor} changed what the role "{with:role_name}" may do in Leave',
        'fields' => [
            'scope' => ['label' => 'Whose leave the role covers', 'type' => 'status', 'kind' => 'status', 'map' => ['Self' => 'Their own', 'Team' => 'Their team', 'Department' => 'Their department', 'Organization' => 'The whole organisation']],
            'approve_leave' => ['label' => 'May approve leave', 'type' => 'bool'],
            'view_reports' => ['label' => 'May view reports', 'type' => 'bool'],
            'configure_settings' => ['label' => 'May change Leave settings', 'type' => 'bool'],
            'bulk_operations' => ['label' => 'May decide in bulk', 'type' => 'bool'],
            'escalation_rights' => ['label' => 'May escalate', 'type' => 'bool'],
            'user_management' => ['label' => 'May manage leave users', 'type' => 'bool'],
            'status' => ['label' => 'Role is in use', 'type' => 'bool'],
        ],
    ],
    'leave.workflow_changed' => [
        'module' => 'leave', 'sub_module' => 'Leave approval workflow', 'tier' => 'business', 'label' => 'Leave approval workflow changed', 'subject' => 'organisation',
        'summary' => '{actor} changed the leave approval workflow of {subject}',
        'fields' => [
            'reporting_manager_enabled' => ['label' => 'Reporting manager approves', 'type' => 'bool'],
            'department_head_enabled' => ['label' => 'Department head approves', 'type' => 'bool'],
            'hr_enabled' => ['label' => 'HR approves', 'type' => 'bool'],
            'multi_level_enabled' => ['label' => 'Several approval levels', 'type' => 'bool'],
            'multi_level_count' => ['label' => 'Number of approval levels', 'type' => 'number'],
            'escalation_enabled' => ['label' => 'Escalate a request nobody has decided', 'type' => 'bool'],
            'escalation_time' => ['label' => 'Escalate after', 'type' => 'number'],
            'escalation_unit' => ['label' => 'Escalation time is counted in', 'type' => 'status', 'kind' => 'status', 'map' => ['hours' => 'Hours', 'days' => 'Days']],
            'escalate_to' => ['label' => 'Escalate to', 'type' => 'status', 'kind' => 'status', 'map' => ['department-head' => 'Department head', 'hr' => 'HR', 'admin' => 'Administrator']],
        ],
    ],

    // ---- Payroll: salary payments -------------------------------------------------------------------------------------------------------------------------------------------
    // `amount` is overridden to changed_only: the log says a payment was recorded or reversed for that month, never how much. The sentence does not name the amount either.
    'payroll.salary_payment_recorded' => [
        'module' => 'payroll', 'sub_module' => 'Salary payments', 'tier' => 'business', 'label' => 'Salary payment recorded', 'subject' => 'employee',
        'summary' => '{actor} recorded a salary payment for {subject} for {with:period|a month}',
        'fields' => [
            'month' => ['label' => 'Salary month'],
            'year' => ['label' => 'Salary year', 'type' => 'number'],
            'amount' => ['label' => 'Amount', 'type' => 'money', 'class' => 'changed_only'],
            'paid_on' => ['label' => 'Paid on', 'type' => 'date'],
        ],
    ],
    'payroll.salary_payment_reversed' => [
        'module' => 'payroll', 'sub_module' => 'Salary payments', 'tier' => 'business', 'label' => 'Salary payment reversed', 'subject' => 'employee',
        'summary' => '{actor} reversed a salary payment for {subject} for {with:period|a month}',
        'fields' => [
            'month' => ['label' => 'Salary month'],
            'year' => ['label' => 'Salary year', 'type' => 'number'],
            'amount' => ['label' => 'Amount', 'type' => 'money', 'class' => 'changed_only'],
            'paid_on' => ['label' => 'Paid on', 'type' => 'date'],
        ],
    ],
];
