<?php

/**
 * HR (people, expenses, the department library, templates, holidays, shifts, regularisation, office hours): the change routes the coverage floor reads the record for
 * (see Floor/RouteDeclarations.php for what each key means). The events are the types of `../Catalogue/Hrms.php`. No controller is edited.
 *
 * Not declared on purpose, because the controller already writes its own event (the floor stays silent for those): leave types, leave requests and decisions, leave allocations,
 * the leave workflow and roles, department create/update/duplicate/merge/assign/unassign, employee create/update/transfer/bulk centre, shift assignment, attendance
 * corrections, office-hours requests and their decisions, regularisation decisions, salary payments.
 */

$tenant = 'sub_institute_id';
$table = fn (string $name, array $label) => ['table' => $name, 'tenant' => $tenant, 'label' => $label];

$category = $table('hrms_expense_categories', ['name']);
$claim = $table('hrms_expense_claims', ['claim_no', 'title']);
$advance = $table('hrms_expense_advances', ['advance_no', 'purpose']);
$employee = $table('tbluser', ['first_name', 'last_name']);
$policy = $table('department_policies', ['title']);
$rule = $table('department_rules', ['title']);
$sop = $table('department_sops', ['title']);
$process = $table('department_processes', ['name']);
$template = $table('templates', ['name']);
$holiday = $table('hrms_holidays', ['holiday_name']);
$shift = $table('hrms_shifts', ['name']);
$regularisation = ['table' => 'hrms_attendance_regularisations', 'tenant' => $tenant, 'label' => [], 'label_ref' => ['user_id' => 'user']];

return [
    // ---- Expenses: categories ----------------------------------------------------------------------------------------------------------------------------------------------
    'DELETE api/expenses/categories/{id}' => $category + ['type' => 'hrms.expense_category_deleted'],
    'POST api/expenses/categories' => $category + ['type' => 'hrms.expense_category_created', 'create' => true],
    'PUT api/expenses/categories/{id}' => $category + ['type' => 'hrms.expense_category_updated'],

    // ---- Expenses: claims (approvals first) ---------------------------------------------------------------------------------------------------------------------------------
    'POST api/expenses/claims/{id}/approve' => $claim + ['type' => 'hrms.expense_claim_approved'],
    'POST api/expenses/claims/{id}/reject' => $claim + ['type' => 'hrms.expense_claim_rejected'],
    'POST api/expenses/claims/{id}/cancel' => $claim + ['type' => 'hrms.expense_claim_cancelled'],
    'POST api/expenses/claims/{id}/pay' => $claim + ['type' => 'hrms.expense_claim_paid'],
    'POST api/expenses/claims/{id}/submit' => $claim + ['type' => 'hrms.expense_claim_submitted'],
    'DELETE api/expenses/claims/{id}' => $claim + ['type' => 'hrms.expense_claim_deleted'],
    'POST api/expenses/claims' => $claim + ['type' => 'hrms.expense_claim_created', 'create' => true],
    'PUT api/expenses/claims/{id}' => $claim + ['type' => 'hrms.expense_claim_updated'],

    // ---- Expenses: advances -------------------------------------------------------------------------------------------------------------------------------------------------
    'POST api/expenses/advances/{id}/approve' => $advance + ['type' => 'hrms.expense_advance_approved'],
    'POST api/expenses/advances/{id}/reject' => $advance + ['type' => 'hrms.expense_advance_rejected'],
    'POST api/expenses/advances/{id}/cancel' => $advance + ['type' => 'hrms.expense_advance_cancelled'],
    'POST api/expenses/advances/{id}/pay' => $advance + ['type' => 'hrms.expense_advance_paid'],
    'POST api/expenses/advances' => $advance + ['type' => 'hrms.expense_advance_requested', 'create' => true],

    // ---- People: account status, invitation --------------------------------------------------------------------------------------------------------------------------------
    'PATCH api/employees-management/{id}/status' => $employee + ['type' => 'hrms.employee_status_changed', 'subject' => 'employee'],
    'POST api/employees-management/{id}/invite' => $employee + ['type' => 'hrms.employee_invited'],

    // ---- The department library ---------------------------------------------------------------------------------------------------------------------------------------------
    'DELETE api/department-policies/{id}' => $policy + ['type' => 'hrms.department_policy_deleted'],
    'POST api/department-policies' => $policy + ['type' => 'hrms.department_policy_created', 'create' => true],
    'PUT api/department-policies/{id}' => $policy + ['type' => 'hrms.department_policy_updated'],
    'DELETE api/department-rules/{id}' => $rule + ['type' => 'hrms.department_rule_deleted'],
    'POST api/department-rules' => $rule + ['type' => 'hrms.department_rule_created', 'create' => true],
    'PUT api/department-rules/{id}' => $rule + ['type' => 'hrms.department_rule_updated'],
    'DELETE api/department-sops/{id}' => $sop + ['type' => 'hrms.department_sop_deleted'],
    'POST api/department-sops' => $sop + ['type' => 'hrms.department_sop_created', 'create' => true],
    'PUT api/department-sops/{id}' => $sop + ['type' => 'hrms.department_sop_updated'],
    'POST api/department-sops/{id}' => $sop + ['type' => 'hrms.department_sop_updated'], // the same edit, sent as a form with a file
    'DELETE api/department-processes/{id}' => $process + ['type' => 'hrms.department_process_deleted'],
    'POST api/department-processes/{id}/publish' => $process + ['type' => 'hrms.department_process_published'],
    'POST api/department-processes' => $process + ['type' => 'hrms.department_process_created', 'create' => true],
    'PUT api/department-processes/{id}' => $process + ['type' => 'hrms.department_process_updated'],

    // ---- HR templates ------------------------------------------------------------------------------------------------------------------------------------------------------
    'DELETE api/templates/{template}' => $template + ['type' => 'hrms.template_deleted', 'param' => 'template'],
    'POST api/templates/{id}/restore/{version}' => $template + ['type' => 'hrms.template_restored', 'param' => 'id'],
    'POST api/templates' => $template + ['type' => 'hrms.template_created', 'create' => true],
    'PUT api/templates/{template}' => $template + ['type' => 'hrms.template_updated', 'param' => 'template'],

    // ---- Leave: holiday calendar and weekly-off pattern ---------------------------------------------------------------------------------------------------------------------
    'DELETE api/leave/holidays/{id}' => $holiday + ['type' => 'leave.holiday_deleted'],
    // Proven EXPLAINED by the oracle on 21 Dec (spec_hrms_leave_attendance.json LA-01). The generic-floor tests switch the declarations off (audit.floor.declarations) instead of relying on this route being undeclared.
    'POST api/leave/holidays' => $holiday + ['type' => 'leave.holiday_created', 'create' => true],
    'PUT api/leave/holidays/{id}' => $holiday + ['type' => 'leave.holiday_updated'],
    'POST api/leave/weekdays' => ['type' => 'leave.weekly_off_saved'],
    'POST api/designation_leave' => ['type' => 'leave.designation_allocation_saved'],

    // ---- Attendance: shifts, regularisation requests, office hours ---------------------------------------------------------------------------------------------------------
    'DELETE api/shifts/{id}' => $shift + ['type' => 'attendance.shift_deleted'],
    'POST api/shifts' => $shift + ['type' => 'attendance.shift_created', 'create' => true],
    'PUT api/shifts/{id}' => $shift + ['type' => 'attendance.shift_updated'],
    'DELETE api/attendance/regularisations/{id}' => $regularisation + ['type' => 'attendance.regularisation_withdrawn'],
    'POST api/attendance/regularisations' => $regularisation + ['type' => 'attendance.regularisation_requested', 'create' => true],
    'POST api/attendance/admin/schedules' => ['type' => 'attendance.department_hours_saved'],
    'DELETE api/attendance/office-hours-requests/{id}' => ['type' => 'attendance.office_hours_request_withdrawn'],
];
