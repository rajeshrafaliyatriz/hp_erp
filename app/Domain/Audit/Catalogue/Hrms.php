<?php

/**
 * HR: the events of its change screens that wrote no event of their own, in the words a person who works in HR knows (expenses, shifts, regularisation requests, holidays,
 * the department library, templates, the employee's account status, the weekly-off pattern, office hours).
 *
 * These types are written by the coverage floor from the route declarations in `../Routes/Hrms.php` (no controller was changed): the floor reads the record before and after
 * the request, so a before/after is real. Types are grouped by the audit section (`module`) the person works in: `hrms` (People), `leave`, `attendance`.
 *
 * Pay: no salary, CTC, bank or tax column is tracked anywhere in this file. An expense claim's total is a reimbursement the employee asked for, not their pay.
 *
 * A type whose route changes a table WITHOUT an organisation column, or a route that has no single record (a whole-week save), has `changes => false` and a sentence that does
 * not use {subject}: it says who did what and when, and no values.
 */

$on = ['1' => 'Active', '0' => 'Inactive'];
$claimStatuses = ['draft' => 'Draft', 'submitted' => 'Submitted', 'approved' => 'Approved', 'rejected' => 'Rejected', 'paid' => 'Paid', 'cancelled' => 'Cancelled'];
$advanceStatuses = ['requested' => 'Requested', 'approved' => 'Approved', 'rejected' => 'Rejected', 'paid' => 'Paid', 'claimed' => 'Claimed', 'cancelled' => 'Cancelled'];
$libraryStatuses = ['Active' => 'Active', 'Draft' => 'Draft', 'Archived' => 'Archived'];
$processStatuses = ['draft' => 'Draft', 'active' => 'Active', 'archived' => 'Archived'];
$departmentRef = ['label' => 'Department', 'type' => 'reference', 'ref' => 'department', 'kind' => 'relationship'];

/** The three types of a screen that creates, changes and deletes one kind of record. */
$crud = function (string $module, string $subModule, string $subject, string $prefix, string $noun, string $article, array $fields, string $created = 'added', string $updated = 'changed', string $removed = 'removed') {
    $base = ['module' => $module, 'sub_module' => $subModule, 'tier' => 'business', 'subject' => $subject];
    $nounTitle = ucfirst($noun);

    return [
        "{$prefix}_created" => $base + ['label' => "{$nounTitle} {$created}", 'summary' => "{actor} {$created} {$article} {$noun} {subject}", 'fields' => $fields],
        "{$prefix}_updated" => $base + ['label' => "{$nounTitle} {$updated}", 'summary' => "{actor} {$updated} the {$noun} {subject}", 'fields' => $fields],
        "{$prefix}_deleted" => $base + ['label' => "{$nounTitle} {$removed}", 'changes' => false, 'summary' => "{actor} {$removed} the {$noun} {subject}"],
    ];
};

// Policies and SOPs have a version and a review date; a rule has neither (it has the rule text instead): a column the table does not have would make the floor's read fail.
$libraryFields = fn (bool $isRule) => [
    'title' => ['label' => 'Title'],
    'code' => ['label' => 'Code'],
    'category' => ['label' => 'Category'],
    'status' => ['label' => 'Status', 'type' => 'status', 'kind' => 'status', 'map' => $libraryStatuses],
    'department_id' => $departmentRef,
    'effective_date' => ['label' => 'Effective from', 'type' => 'date'],
] + ($isRule
    ? ['rule_definition' => ['label' => 'Rule']]
    : ['version' => ['label' => 'Version'], 'review_date' => ['label' => 'Review on', 'type' => 'date']]);

$types = [];

// ---- Expenses: categories (the configuration) --------------------------------------------------------------------------------------------------------------------------------
$types += $crud('hrms', 'Expense categories', 'expense_category', 'hrms.expense_category', 'expense category', 'the', [
    'name' => ['label' => 'Name'],
    'code' => ['label' => 'Code'],
    'max_amount' => ['label' => 'Spending limit', 'type' => 'money'],
    'requires_receipt' => ['label' => 'Receipt required', 'type' => 'bool'],
    'status' => ['label' => 'Status', 'type' => 'status', 'kind' => 'status', 'map' => $on],
], 'added', 'changed', 'deleted');

// ---- Expenses: claims (an approval flow) -------------------------------------------------------------------------------------------------------------------------------------
$claim = ['module' => 'hrms', 'sub_module' => 'Expense claims', 'tier' => 'business', 'subject' => 'expense_claim'];
$claimStatus = ['label' => 'Status', 'type' => 'status', 'kind' => 'status', 'map' => $claimStatuses];
$decisionFields = [
    'status' => $claimStatus,
    'decided_by' => ['label' => 'Decided by', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment'],
    'decision_note' => ['label' => 'Note'],
];

$types += [
    'hrms.expense_claim_created' => $claim + [
        'label' => 'Expense claim started', 'summary' => '{actor} started the expense claim {subject}',
        'fields' => ['title' => ['label' => 'Title'], 'description' => ['label' => 'Description'], 'total_amount' => ['label' => 'Total claimed', 'type' => 'money'], 'status' => $claimStatus],
    ],
    'hrms.expense_claim_updated' => $claim + [
        'label' => 'Expense claim edited', 'summary' => '{actor} edited the expense claim {subject}',
        'fields' => ['title' => ['label' => 'Title'], 'description' => ['label' => 'Description'], 'total_amount' => ['label' => 'Total claimed', 'type' => 'money'], 'status' => $claimStatus],
    ],
    'hrms.expense_claim_submitted' => $claim + [
        'label' => 'Expense claim submitted', 'summary' => '{actor} submitted the expense claim {subject} for a decision',
        'fields' => ['status' => $claimStatus, 'approver_id' => ['label' => 'Sent to', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment']],
    ],
    'hrms.expense_claim_cancelled' => $claim + [
        'label' => 'Expense claim cancelled', 'summary' => '{actor} cancelled the expense claim {subject}',
        'fields' => ['status' => $claimStatus],
    ],
    'hrms.expense_claim_approved' => $claim + [
        'label' => 'Expense claim approved', 'summary' => '{actor} approved the expense claim {subject}',
        'fields' => $decisionFields,
    ],
    'hrms.expense_claim_rejected' => $claim + [
        'label' => 'Expense claim rejected', 'summary' => '{actor} rejected the expense claim {subject}',
        'fields' => $decisionFields,
    ],
    // Marking a claim paid is bookkeeping on the claim; the payment reference and amounts are not tracked here.
    'hrms.expense_claim_paid' => $claim + [
        'label' => 'Expense claim marked paid', 'summary' => '{actor} marked the expense claim {subject} as paid',
        'fields' => ['status' => $claimStatus, 'paid_by' => ['label' => 'Paid by', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment']],
    ],
    'hrms.expense_claim_deleted' => $claim + [
        'label' => 'Expense claim draft deleted', 'changes' => false, 'summary' => '{actor} deleted the draft expense claim {subject}',
    ],
];

// ---- Expenses: advances ------------------------------------------------------------------------------------------------------------------------------------------------------
$advance = ['module' => 'hrms', 'sub_module' => 'Expense advances', 'tier' => 'business', 'subject' => 'expense_advance'];
$advanceStatus = ['label' => 'Status', 'type' => 'status', 'kind' => 'status', 'map' => $advanceStatuses];

$types += [
    'hrms.expense_advance_requested' => $advance + [
        'label' => 'Advance requested', 'summary' => '{actor} asked for the advance {subject}',
        'fields' => ['purpose' => ['label' => 'Purpose'], 'advance_amount' => ['label' => 'Amount asked', 'type' => 'money'], 'needed_by' => ['label' => 'Needed by', 'type' => 'date'], 'status' => $advanceStatus],
    ],
    'hrms.expense_advance_approved' => $advance + [
        'label' => 'Advance approved', 'summary' => '{actor} approved the advance {subject}',
        'fields' => ['status' => $advanceStatus, 'decided_by' => $decisionFields['decided_by'], 'decision_note' => $decisionFields['decision_note']],
    ],
    'hrms.expense_advance_rejected' => $advance + [
        'label' => 'Advance rejected', 'summary' => '{actor} rejected the advance {subject}',
        'fields' => ['status' => $advanceStatus, 'decided_by' => $decisionFields['decided_by'], 'decision_note' => $decisionFields['decision_note']],
    ],
    'hrms.expense_advance_cancelled' => $advance + [
        'label' => 'Advance cancelled', 'summary' => '{actor} cancelled the advance {subject}',
        'fields' => ['status' => $advanceStatus],
    ],
    'hrms.expense_advance_paid' => $advance + [
        'label' => 'Advance marked paid', 'summary' => '{actor} marked the advance {subject} as paid',
        'fields' => ['status' => $advanceStatus, 'paid_by' => ['label' => 'Paid by', 'type' => 'reference', 'ref' => 'user', 'kind' => 'assignment']],
    ],
];

// ---- People: the account status of one employee ------------------------------------------------------------------------------------------------------------------------------
$types += [
    // Suspending also ends every sign-in of the person (the controller does that); the audit row says who changed the status and from what to what.
    'hrms.employee_status_changed' => [
        'module' => 'hrms', 'sub_module' => 'Employee profile', 'tier' => 'business', 'label' => 'Employee account status changed', 'subject' => 'employee',
        'summary' => '{actor} changed the account of {subject} from {old:status|a previous status} to {new:status}',
        'fields' => ['status' => ['label' => 'Account status', 'type' => 'status', 'kind' => 'status', 'map' => ['1' => 'Active', '0' => 'Suspended']]],
    ],
    // The invitation itself (an email) is sent by the controller; this row records only that someone invited the person.
    'hrms.employee_invited' => [
        'module' => 'hrms', 'sub_module' => 'Employee profile', 'tier' => 'business', 'label' => 'Employee invited', 'subject' => 'employee', 'changes' => false,
        'summary' => '{actor} sent a sign-in invitation to {subject}',
    ],
];

// ---- The department library: policies, rules, SOPs, processes ------------------------------------------------------------------------------------------------------------------
$types += $crud('hrms', 'Department policies', 'department_policy', 'hrms.department_policy', 'department policy', 'the', $libraryFields(false));
$types += $crud('hrms', 'Department rules', 'department_rule', 'hrms.department_rule', 'department rule', 'the', $libraryFields(true));
$types += $crud('hrms', 'Department SOPs', 'department_sop', 'hrms.department_sop', 'department procedure (SOP)', 'the', $libraryFields(false));

$processFields = [
    'name' => ['label' => 'Name'],
    'code' => ['label' => 'Code'],
    'category' => ['label' => 'Category'],
    'status' => ['label' => 'Status', 'type' => 'status', 'kind' => 'status', 'map' => $processStatuses],
    'department_id' => $departmentRef,
    'current_version' => ['label' => 'Published version', 'type' => 'number'],
];
$types += $crud('hrms', 'Department processes', 'department_process', 'hrms.department_process', 'department process', 'the', $processFields);
$types['hrms.department_process_published'] = [
    'module' => 'hrms', 'sub_module' => 'Department processes', 'tier' => 'business', 'label' => 'Department process published', 'subject' => 'department_process',
    'summary' => '{actor} published the department process {subject}',
    'fields' => ['status' => $processFields['status'], 'current_version' => $processFields['current_version']],
];

// ---- HR templates (letters, documents) ---------------------------------------------------------------------------------------------------------------------------------------
// The template text itself is not tracked (it is long); name, status and the version number are.
$templateFields = [
    'name' => ['label' => 'Name'],
    'status' => ['label' => 'Status', 'type' => 'status', 'kind' => 'status', 'map' => ['draft' => 'Draft', 'published' => 'Published', 'archived' => 'Archived']],
    'version' => ['label' => 'Version', 'type' => 'number'],
];
$types += $crud('hrms', 'HR templates', 'hr_template', 'hrms.template', 'template', 'the', $templateFields);
$types['hrms.template_restored'] = [
    'module' => 'hrms', 'sub_module' => 'HR templates', 'tier' => 'business', 'label' => 'Template restored to an earlier version', 'subject' => 'hr_template',
    'summary' => '{actor} restored an earlier version of the template {subject}', 'fields' => ['version' => $templateFields['version']],
];

// ---- Leave: the holiday calendar and the weekly-off pattern (configuration) -------------------------------------------------------------------------------------------------
$types += $crud('leave', 'Holidays', 'holiday', 'leave.holiday', 'holiday', 'the', [
    'holiday_name' => ['label' => 'Holiday'],
    'from_date' => ['label' => 'From', 'type' => 'date'],
    'to_date' => ['label' => 'To', 'type' => 'date'],
    'day_type' => ['label' => 'Day type', 'type' => 'status', 'kind' => 'changed', 'map' => ['full' => 'Full day', 'half' => 'Half day']],
    'description' => ['label' => 'Description'],
]);
$types['leave.weekly_off_saved'] = [
    'module' => 'leave', 'sub_module' => 'Holidays', 'tier' => 'business', 'label' => 'Weekly-off pattern saved', 'changes' => false,
    'summary' => '{actor} saved the weekly-off pattern (which weekdays are full, half or off)',
];
// The older allocation screen (days per department and leave type): one save covers many cells, so it names no single record.
$types['leave.designation_allocation_saved'] = [
    'module' => 'leave', 'sub_module' => 'Leave allocation', 'tier' => 'business', 'label' => 'Leave allocation saved', 'changes' => false,
    'summary' => '{actor} saved leave days for a department on the allocation screen',
];

// ---- Attendance: shifts, regularisation requests, office hours ---------------------------------------------------------------------------------------------------------------
// Shifts are in the section of `attendance.shift_assigned` (Adoption.php): one screen, one section.
$types += $crud('attendance', 'Shifts', 'shift', 'attendance.shift', 'shift', 'the', [
    'name' => ['label' => 'Name'],
    'code' => ['label' => 'Code'],
    'start_time' => ['label' => 'Starts at'],
    'end_time' => ['label' => 'Ends at'],
    'break_minutes' => ['label' => 'Break (minutes)', 'type' => 'number'],
    'grace_minutes' => ['label' => 'Grace (minutes)', 'type' => 'number'],
    'category' => ['label' => 'Category'],
    'status' => ['label' => 'Status', 'type' => 'status', 'kind' => 'status', 'map' => $on],
], 'created', 'changed', 'deleted');

$regularisation = ['module' => 'attendance', 'sub_module' => 'Regularisation', 'tier' => 'business', 'subject' => 'attendance_regularisation'];
$types += [
    'attendance.regularisation_requested' => $regularisation + [
        'label' => 'Attendance correction requested', 'summary' => '{actor} asked for an attendance correction',
        'fields' => [
            'day' => ['label' => 'Day', 'type' => 'date'],
            'requested_in_time' => ['label' => 'Punch-in asked'],
            'requested_out_time' => ['label' => 'Punch-out asked'],
            'reason' => ['label' => 'Reason'],
            'status' => ['label' => 'Status', 'type' => 'status', 'kind' => 'status', 'map' => ['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected']],
        ],
    ],
    'attendance.regularisation_withdrawn' => $regularisation + [
        'label' => 'Attendance correction withdrawn', 'changes' => false, 'summary' => '{actor} withdrew an attendance correction request',
    ],
    // Already written by the apply step through the event store; without an entry it landed in the module `department`, which no module view shows.
    'department.schedule.applied' => [
        'module' => 'attendance', 'sub_module' => 'Office hours', 'tier' => 'business', 'label' => 'Department office hours applied', 'subject' => 'department', 'changes' => false,
        'summary' => '{actor} applied the weekly office hours to the people of the department {subject}',
    ],
    // Saving a department's weekly office hours does not move anyone yet: the apply step (already audited) does.
    'attendance.department_hours_saved' => [
        'module' => 'attendance', 'sub_module' => 'Office hours', 'tier' => 'business', 'label' => 'Department office hours saved', 'changes' => false,
        'summary' => '{actor} saved the weekly office hours of a department',
    ],
    'attendance.office_hours_request_withdrawn' => [
        'module' => 'attendance', 'sub_module' => 'Office hours', 'tier' => 'business', 'label' => 'Office-hours request withdrawn', 'changes' => false,
        'summary' => '{actor} withdrew a request to change their office hours',
    ],
    // Written through the event store (EmployeeScheduleRequestController); until now they had no entry and landed in a module no view shows.
    'attendance.office_hours.requested' => [
        'module' => 'attendance', 'sub_module' => 'Office hours', 'tier' => 'business', 'label' => 'Office-hours change requested', 'changes' => false,
        'summary' => '{actor} asked to change their office hours',
    ],
    'attendance.office_hours.decided' => [
        'module' => 'attendance', 'sub_module' => 'Office hours', 'tier' => 'business', 'label' => 'Office-hours request decided', 'changes' => false,
        'summary' => '{actor} {with:decision|decided} an office-hours request',
    ],

    // ---- Shift / attendance / schedule merge: ONE writer of a person's week (RosterWriter) ------------------------------------------------------------------------------
    // One event per person up to 200; above that ONE event with the count (`with.employees`), and `with.individual_events` says so. `before_week` and `after_week` carry all seven days.
    'attendance.schedule_assigned' => [
        'module' => 'attendance', 'sub_module' => 'Schedules', 'tier' => 'business', 'label' => 'Employee schedule changed', 'subject' => 'employee',
        'summary' => '{actor} changed the schedule of {subject}: {with:week|new hours}',
        'fields' => [
            'shift' => ['label' => 'Shift', 'type' => 'text', 'kind' => 'assignment'],
            'week' => ['label' => 'Weekly hours', 'type' => 'text'],
        ],
    ],
    // "Use the shift's hours" or "keep these hours as custom": the explicit choice for somebody whose columns disagree with their shift.
    'attendance.schedule_drift_resolved' => [
        'module' => 'attendance', 'sub_module' => 'Schedules', 'tier' => 'business', 'label' => 'Schedule mismatch resolved', 'subject' => 'employee',
        'summary' => '{actor} resolved the schedule of {subject}: {with:choice|a choice}',
        'fields' => [
            'shift' => ['label' => 'Shift', 'type' => 'text', 'kind' => 'assignment'],
            'week' => ['label' => 'Weekly hours', 'type' => 'text'],
        ],
    ],
    // Saving a department's default shift moves nobody: it is read at hire and by the Add Employee form.
    'attendance.shift_defaults_saved' => [
        'module' => 'attendance', 'sub_module' => 'Schedules', 'tier' => 'business', 'label' => 'Department default shift saved', 'subject' => 'department',
        'summary' => '{actor} set the default shift of the department {subject}: {with:shift|none}',
        'fields' => [
            'shift' => ['label' => 'Default shift', 'type' => 'text', 'kind' => 'assignment'],
        ],
    ],
    'attendance.schedule_settings_saved' => [
        'module' => 'attendance', 'sub_module' => 'Schedules', 'tier' => 'business', 'label' => 'Schedule settings saved', 'subject' => 'organisation',
        'summary' => '{actor} changed the schedule settings of the organisation',
        'fields' => [
            'compliance_pack' => ['label' => 'Working-hours rules', 'type' => 'text'],
            'grace_enabled' => ['label' => 'Grace minutes', 'type' => 'status', 'kind' => 'status', 'map' => ['0' => 'Off', '1' => 'On']],
            'grace_from' => ['label' => 'Grace starts', 'type' => 'text'],
        ],
    ],
];

return $types;
