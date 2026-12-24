<?php

namespace App\Domain\Onboarding\Catalogue\Journeys;

use App\Domain\Onboarding\Catalogue\Gate;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Proof\Proof;

/**
 * HRMS: leave, attendance, payroll and expenses.
 *
 * Gate links are `tblmenumaster_g2g.access_link` values read on dev. The leave screen has tabs; `?tab=` opens the right one (the page reads `tab`, see
 * components/domain/hrms/hrit/leave-management/leave-configuration/page.tsx in g2gv0). A "use" step is proved by the person's own rows.
 */
final class Hrms
{
    private const LEAVE_CONFIG = '/module/hrit-solutions/leave-management/leave-configuration';

    // Shifts are managed from HRIT only (Manage Employee Attendance > Shifts); the Organisation > Shift Master menu row was removed on 22 Dec 2026.
    private const SHIFTS = '/module/hrit-solutions/attendance-management/manage-employee-attendance';

    private const PAYROLL_TYPE = '/module/hrit-solutions/payroll-management/payroll-type';

    private const SALARY = '/module/hrit-solutions/payroll-management/salary-structure';

    private const LEAVE_REQUESTS = '/module/hrit-solutions/leave-management/leave-requests';

    private const ATTENDANCE = '/module/hrit-solutions/attendance-management/attendance-tracking';

    private const MY_EXPENSES = '/module/hrit-solutions/expense-management/my-expenses';

    public static function journey(): Journey
    {
        $hr = ['administrator', 'hr_manager', 'hr_executive'];

        return new Journey('hrms', 'HRMS', 'Leave, attendance, payroll and expenses', [
            new Step(
                key: 'hrms.leave_types',
                kind: 'setup',
                scope: 'org',
                title: 'Add your leave types',
                why: 'Employees cannot apply for leave until a type exists.',
                doneWhen: 'At least one active leave type exists',
                gate: Gate::add(self::LEAVE_CONFIG),
                actionLabel: 'Open leave types',
                actionLink: self::LEAVE_CONFIG . '?tab=leave-types',
                audience: $hr,
                proof: Proof::rows('hrms_leave_types', 1, where: [['status', '=', 1]], noun: 'leave type'),
            ),
            new Step(
                key: 'hrms.holidays',
                kind: 'setup',
                scope: 'org',
                title: 'Add your holidays',
                why: 'Holidays tell attendance and leave which days are not working days.',
                doneWhen: 'At least one holiday exists',
                gate: Gate::add(self::LEAVE_CONFIG),
                actionLabel: 'Open holiday calendar',
                actionLink: self::LEAVE_CONFIG . '?tab=holiday-calendar',
                audience: $hr,
                proof: Proof::rows('hrms_holidays', 1, noun: 'holiday'),
            ),
            new Step(
                key: 'hrms.entitlements',
                kind: 'setup',
                scope: 'org',
                title: 'Set yearly leave entitlements',
                why: 'A leave type gives nobody any days until an entitlement is set.',
                doneWhen: 'At least one entitlement exists',
                gate: Gate::edit(self::LEAVE_CONFIG),
                actionLabel: 'Open entitlements',
                actionLink: self::LEAVE_CONFIG . '?tab=entitlements',
                audience: $hr,
                proof: Proof::rows('hrms_leave_allocation', 1, noun: 'entitlement'),
                after: ['hrms.leave_types'],
            ),
            new Step(
                key: 'hrms.shifts',
                kind: 'setup',
                scope: 'org',
                title: 'Define your shifts',
                why: 'Shifts decide when a working day starts and ends for attendance.',
                doneWhen: 'At least one shift exists',
                gate: Gate::add(self::SHIFTS),
                actionLabel: 'Open shifts',
                actionLink: self::SHIFTS,
                audience: $hr,
                proof: Proof::rows('hrms_shifts', 1, noun: 'shift'),
                skippable: true,
            ),
            new Step(
                key: 'hrms.payroll_types',
                kind: 'setup',
                scope: 'org',
                title: 'Add your pay components',
                why: 'Salary structures are built from pay components such as basic pay and allowances.',
                doneWhen: 'At least one pay component exists',
                gate: Gate::add(self::PAYROLL_TYPE),
                actionLabel: 'Open payroll types',
                actionLink: self::PAYROLL_TYPE,
                audience: ['administrator', 'hr_manager'],
                proof: Proof::rows('payroll_types', 1, noun: 'pay component'),
                skippable: true,
            ),
            new Step(
                key: 'hrms.salary_structure',
                kind: 'setup',
                scope: 'org',
                title: 'Set up salary structures',
                why: 'Monthly payroll is worked out from the salary structure of each person.',
                doneWhen: 'At least one salary structure exists',
                gate: Gate::edit(self::SALARY),
                actionLabel: 'Open salary structure',
                actionLink: self::SALARY,
                audience: ['administrator', 'hr_manager'],
                proof: Proof::rows('employee_salary_structures', 1, noun: 'salary structure'),
                after: ['hrms.payroll_types'],
                skippable: true,
            ),
            new Step(
                key: 'hrms.apply_leave',
                kind: 'use',
                scope: 'user',
                title: 'Apply for your first leave',
                why: 'Applying once shows you how requests, approvals and balances work.',
                doneWhen: 'You have applied for leave at least once',
                gate: Gate::add(self::LEAVE_REQUESTS),
                actionLabel: 'Open leave requests',
                actionLink: self::LEAVE_REQUESTS,
                audience: ['*'],
                proof: Proof::rows('hrms_emp_leaves', 1, userColumn: 'user_id', noun: 'leave request'),
                after: ['hrms.leave_types'],
            ),
            new Step(
                key: 'hrms.attendance',
                kind: 'use',
                scope: 'user',
                title: 'Record your attendance',
                why: 'Your attendance record starts with your first punch-in.',
                doneWhen: 'You have punched in at least once',
                gate: Gate::view(self::ATTENDANCE),
                actionLabel: 'Open attendance',
                actionLink: self::ATTENDANCE,
                audience: ['*'],
                proof: Proof::rows('hrms_attendances', 1, userColumn: 'user_id', noun: 'attendance record'),
            ),
            new Step(
                key: 'hrms.expense_claim',
                kind: 'use',
                scope: 'user',
                title: 'Submit your first expense claim',
                why: 'Your approver reviews a submitted claim before it is paid.',
                doneWhen: 'You have submitted an expense claim',
                gate: Gate::add(self::MY_EXPENSES),
                actionLabel: 'Open my expenses',
                actionLink: self::MY_EXPENSES,
                audience: ['*'],
                // A draft is not yet with the approver, so it does not count.
                proof: Proof::rows('hrms_expense_claims', 1, where: [['status', '!=', 'draft']], userColumn: 'employee_id', noun: 'expense claim'),
                skippable: true,
            ),
        ]);
    }
}
