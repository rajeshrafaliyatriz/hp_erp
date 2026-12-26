<?php

/*
|--------------------------------------------------------------------------
| Menu rights on the write routes (D1, 14 Dec 2026), phased in
|--------------------------------------------------------------------------
|
| The Add / Edit / Delete ticks of Role and Permissions were a sidebar hint on most of the API. This file names the modules whose WRITE routes now ask for them, and how hard.
| The engine, and everything it never judges, is described in App\Support\MenuRightsEnforcement; the log it writes is read with `php artisan rights:shadow-report`.
|
|   MENU_RIGHTS_MODE=shadow          (the default) count what would be refused, refuse nothing
|   MENU_RIGHTS_MODE=enforce         refuse (HTTP 403, code menu_right_denied) every ruled write whose role does not hold the right
|   MENU_RIGHTS_MODE=off             the kill switch: nothing is read, written or refused
|
|   MENU_RIGHTS_ENFORCE_RULES=a,b    enforce just these rules while the mode is shadow: the phased flip, one module at a time, once the report is clean for it
|   MENU_RIGHTS_HOLD_RULES=a         keep these rules in shadow while the mode is enforce: the brake for one module that turned out to need a data fix first
|
| A rule's own `mode` (below) pins it. Order of precedence: off > hold list > enforce list > the rule's own mode > the global mode.
|
| Changing any of these in .env needs `php artisan config:clear` (or a deploy that rebuilds the config cache).
*/

$list = fn (string $key): array => array_values(array_filter(array_map('trim', explode(',', (string) env($key, '')))));

return [

    'mode' => env('MENU_RIGHTS_MODE', 'shadow'),

    'enforce_rules' => $list('MENU_RIGHTS_ENFORCE_RULES'),

    'hold_rules' => $list('MENU_RIGHTS_HOLD_RULES'),

    // An administrator is never refused: the matrix gives them every right, and a missing row must not lock an organisation's own administrator out (profiles 37 and 40 had no View on
    // the Role and Permissions screen at all). Turn it off only to see, in shadow, which administrators lack rows.
    'administrator_bypass' => true,

    /*
    | A rule:
    |   'menu'         the access_link of the menu row whose Add / Edit / Delete decide (resolved on each host, never a numeric id), or a LIST of them when the same write is sent from
    |                 more than one screen: the right on ANY of them is enough
    |   'paths'        request-path patterns the rule judges (Request::is, `*` = anything, slashes included), each optionally led by the methods it is for: 'DELETE api/x/*'
    |   'except'       patterns it never judges: a person's OWN record, their own leave, their own password - self-service is not the screen's right (same shape as 'paths')
    |   'actions'      optional, per method, the rights of which the caller needs ANY (default: POST add|edit, PUT and PATCH edit, DELETE delete)
    |   'action_paths' optional, pattern => right(s), fixes the right for one path whatever the method (use it to split a POST that only creates from one that only saves)
    |   'mode'         optional pin: off | shadow | enforce
    |
    | The first rule whose paths match wins, so list a narrower rule before a broader one.
    |
    | WHAT IS DELIBERATELY NOT HERE (docs/platform-services/roles-permissions/03-D1-ENFORCEMENT-RULES.md has the reasons, route by route):
    |   - self-service writes: leave applications, expense claims and advances, punches, regularisations, office hours, one's own review self-rating, notes, saved views, process-step
    |     claim and complete, onboarding next steps, one's own documents. The controller already answers for "your own".
    |   - approver-chain writes: leave and expense decisions, attendance and requisition decisions. They are decided by who the item was routed to (hrms_leave_role_permissions,
    |     ExpenseRoles), not by a screen right.
    |   - POSTs that only READ (report filters, previews, analytics) and the public candidate links.
    |   - the document stores (owner/ACL in the controller, one endpoint used by four screens), the report builder, travel visit.
    |   - the Compliance Library (settings/institute_detail is one URL for four forms: only formName=complaince_library is this screen) and the legacy Blade resources nothing calls.
    */
    'rules' => [

        // ---- employees ------------------------------------------------------------------------------------------------------------------------------------------------------
        'employee-directory' => [
            'menu' => '/module/organizational-management/user-management/employee-directory',
            'paths' => ['api/employees-management', 'api/employees-management/*'],
            // the task colour is the Task Calendar sidebar's; restoring a document is done from the Document Library
            'except' => ['api/employees-management/*/task-card-color', 'api/employees-management/*/documents/*/restore'],
            // POST on the collection creates; every other write is an action on one person (transfer, invite, documents, status) or a bulk action
            'action_paths' => ['api/employees-management' => 'add', 'api/employees-management/*' => 'edit'],
        ],

        // ---- compensation: payroll (one rule per screen, because each screen is its own menu row) -------------------------------------------------------------------
        'payroll-types' => [
            'menu' => '/module/hrit-solutions/payroll-management/payroll-type',
            'paths' => ['payroll-type/store', 'payroll-type/destroy/*'],
            'action_paths' => ['payroll-type/destroy/*' => 'delete'],   // POST used as delete; /store is an upsert (add OR edit)
        ],
        'salary-structure' => [
            'menu' => '/module/hrit-solutions/payroll-management/salary-structure',
            'paths' => ['employee-salary-structure/store', 'rollover-employee-salary-structure/store'],
            'action_paths' => ['rollover-employee-salary-structure/store' => 'add'],
        ],
        'payroll-deductions' => [
            'menu' => '/module/hrit-solutions/payroll-management/payroll-deduction',
            'paths' => ['payroll-deduction/store', 'payroll-deduction/orphans/resolve'],
            'action_paths' => ['payroll-deduction/orphans/resolve' => 'edit'],
        ],
        'monthly-payroll' => [
            'menu' => '/module/hrit-solutions/payroll-management/monthly-payroll-report',
            'paths' => ['monthly-payroll-store', 'monthly-payroll-lock', 'monthly-payroll-delete/*'],
            'action_paths' => ['monthly-payroll-lock' => 'edit', 'monthly-payroll-delete/*' => 'delete'],
        ],
        'employee-ledger' => [
            'menu' => '/module/hrit-solutions/payroll-management/employee-ledger',
            'paths' => ['api/ledger/salary-payments', 'api/ledger/salary-payments/*'],
            'actions' => ['POST' => ['add']],
        ],

        // ---- compensation: performance (the screens are hidden rows 49 and 50, one component; appraisals, bonus and compensation are the pay-bearing tabs) ------------------
        'performance-compensation' => [
            'menu' => ['/module/talent-management/performance-reviews-and-appraisals', '/module/talent-management/compensation'],
            'paths' => ['api/performance/appraisals', 'api/performance/appraisals/*', 'api/performance/bonus', 'api/performance/bonus/*', 'api/performance/compensation', 'api/performance/compensation/*'],
            'actions' => ['POST' => ['add']],   // POST creates (and /bulk creates); approving or rejecting a record is a PUT .../decision (edit)
        ],
        'performance' => [
            'menu' => '/module/talent-management/performance-reviews-and-appraisals',
            // PUT on a review is the subject's own self-rating, the manager's fields or HR's dates, decided field by field in the controller: never judged here. Notes, attachments and
            // saved views are the caller's own.
            'paths' => ['api/performance/cycles', 'api/performance/cycles/*', 'api/performance/reviews/bulk', 'DELETE api/performance/reviews/*', 'api/performance/reviews/*/advance',
                'api/performance/reviews/*/reminder', 'api/performance/goals', 'api/performance/goals/*', 'api/performance/calibration-sessions', 'api/performance/calibration-sessions/*'],
            'action_paths' => ['api/performance/reviews/bulk' => 'add', 'api/performance/reviews/*/advance' => 'edit', 'api/performance/reviews/*/reminder' => 'edit',
                'api/performance/cycles/*/launch' => 'edit', 'api/performance/cycles/*/close' => 'edit', 'api/performance/cycles/*/reopen' => 'edit', 'api/performance/calibration-sessions/*/lock' => 'edit'],
        ],

        // ---- leave (configuration only; applying, withdrawing and cancelling are the caller's own, deciding is the approval chain's) ----------------------------------------
        'leave-configuration' => [
            'menu' => '/module/hrit-solutions/leave-management/leave-configuration',
            'paths' => ['api/leave/leave-types', 'api/leave/leave-types/*', 'api/leave/holidays', 'api/leave/holidays/*', 'api/leave/weekdays', 'api/leave/allocations', 'api/leave/workflow', 'api/leave/roles'],
            'actions' => ['POST' => ['add']],
            'action_paths' => ['api/leave/weekdays' => 'edit'],   // POST saves (replaces) the weekly-off pattern
        ],

        // ---- expenses (categories and paying; claims and advances are the caller's own, approve and reject are the approval chain's) -------------------------------------------
        'expense-categories' => [
            'menu' => '/module/hrit-solutions/expense-management/expense-categories',
            'paths' => ['api/expenses/categories', 'api/expenses/categories/*'],
            'actions' => ['POST' => ['add']],
        ],
        'expense-claim-payment' => [
            // the Pay button of a claim is on two screens: Unpaid Expense Claims and Expense Approvals
            'menu' => ['/module/hrit-solutions/expense-management/unpaid-expense-claims', '/module/hrit-solutions/expense-management/expense-approvals'],
            'paths' => ['api/expenses/claims/*/pay'],
            'action_paths' => ['api/expenses/claims/*/pay' => 'edit'],
        ],
        'expense-advance-payment' => [
            'menu' => '/module/hrit-solutions/expense-management/employee-advances',
            'paths' => ['api/expenses/advances/*/pay'],
            'action_paths' => ['api/expenses/advances/*/pay' => 'edit'],
        ],

        // ---- attendance (the HR desk; punches, regularisations and office-hours requests are the caller's own) ---------------------------------------------------------------
        'attendance-admin' => [
            'menu' => '/module/hrit-solutions/attendance-management/manage-employee-attendance',
            // corrections, the weekly template and applying it to people (a payroll input); .../schedules/preview is a dry run and is not listed
            'paths' => ['api/attendance/admin/corrections', 'api/attendance/admin/schedules', 'api/attendance/admin/schedules/apply',
                // Schedules tab (shift / attendance / schedule merge): resolving a shift-vs-hours mismatch, a department's default shift, the compliance and grace switches
                'api/attendance/admin/schedule-drift/resolve', 'api/attendance/admin/department-defaults', 'api/attendance/admin/schedule-settings'],
            'actions' => ['POST' => ['edit']],
        ],

        // ---- organisation structure ---------------------------------------------------------------------------------------------------------------------------------------
        'department-employees' => [
            // putting people into a department (and taking them out) is sent from Department Management, and the route's own gate also lets anyone with View on the Employee
            // Directory do it: the right on EITHER screen is enough, or enforcing would newly refuse somebody who passes today
            'menu' => ['/module/organizational-management/organization-setup/department-management', '/module/organizational-management/user-management/employee-directory'],
            'paths' => ['api/departments-management/*/employees'],
            'action_paths' => ['api/departments-management/*/employees' => 'edit'],
        ],
        'department-management' => [
            // departments, and the processes, SOPs, policies and rules of a department. None of these 25 writes had a route gate: only the buttons were hidden
            'menu' => '/module/organizational-management/organization-setup/department-management',
            'paths' => ['api/departments-management', 'api/departments-management/*', 'api/department-processes', 'api/department-processes/*', 'api/department-sops', 'api/department-sops/*',
                'api/department-policies', 'api/department-policies/*', 'api/department-rules', 'api/department-rules/*',
                'api/department-process-runs/*/cancel', 'api/department-process-runs/*/steps/*/skip'],   // claim and complete are the assignee's own
            'except' => ['api/departments-management/*/employees'],   // its own rule just above: either screen's right will do
        ],
        'shift-master' => [
            // shifts are managed from HRIT only: the Organisation > Shift Master menu row was removed on 22 Dec 2026, so the right is the one on Manage Employee Attendance
            'menu' => '/module/hrit-solutions/attendance-management/manage-employee-attendance',
            'paths' => ['api/shifts', 'api/shifts/*'],
            'except' => ['api/shifts/assign', 'api/shifts/check'],   // assign: its own rule below; check is a dry run (compliance hints for the editor) and writes nothing
            // that desk has Add and Edit but no Delete right (nothing there deletes an attendance row), so deleting a shift needs Edit
            'actions' => ['POST' => ['add'], 'DELETE' => ['edit']],
        ],
        'shift-assignment' => [
            // putting people on a shift is sent from the Employee Directory's bulk bar AND from the Schedules tab of Manage Employee Attendance: the right on either screen is enough
            'menu' => ['/module/organizational-management/user-management/employee-directory', '/module/hrit-solutions/attendance-management/manage-employee-attendance'],
            'paths' => ['api/shifts/assign'],
            'action_paths' => ['api/shifts/assign' => 'edit'],   // the dry run (`preview`) is sent to the same path and is judged too: it reads nothing the caller could not see on either screen
        ],
        'centers' => [
            'menu' => '/module/organizational-management/organization-setup/centers',
            'paths' => ['api/org-locations', 'api/org-locations/*'],
            'actions' => ['POST' => ['add']],
        ],
        'organization-profile' => [
            'menu' => '/module/organizational-management/organization-setup/organization-profile',
            'paths' => ['api/organization/profile'],
            'actions' => ['POST' => ['edit']],   // one POST saves the whole form
        ],
        'disciplinary-library' => [
            'menu' => '/module/organizational-management/compliance-and-discipline/disciplinary-library',
            'paths' => ['settings/discliplinary_management', 'settings/discliplinary_management/*'],   // (sic) the route is spelled this way
            'actions' => ['POST' => ['add']],
        ],

        // ---- talent: recruitment, onboarding, offboarding, mobility -------------------------------------------------------------------------------------------------------
        'recruitment' => [
            'menu' => '/module/talent-management/recruitment',
            // not listed: the analytics POSTs (api/talent-acquisition/*, reads) and the three public candidate links (careers apply, assessment answer, offer response)
            'paths' => ['api/job-postings', 'api/job-postings/*', 'api/job-applications', 'api/job-applications/*', 'api/interview-schedules', 'api/interview-schedules/*',
                'api/interview-panel/*', 'api/interviews/*/decision', 'api/talent-offers', 'api/talent-offers/*', 'api/talent-screening-results',
                'api/talent/applications/*/assessment/invite', 'api/talent/applications/*/shortlist', 'api/talent/assessment/blueprints', 'api/talent/assessment/blueprints/*',
                // round-wise tests (interviewer programme, wave 2, 26 Dec 2026): `blueprints/*` already covers the paper, publish, copy-plan, pause and reorder routes; a sitting is decided again here
                'api/talent/assessment/sittings/*',
                'api/talent/resume-screenings', 'api/talent/resume-screenings/*'],
            'except' => ['api/job-postings/*/decision'],   // the requisition approval step: decided by the approval chain
            'action_paths' => ['api/interview-panel/store' => 'add', 'api/interview-panel/update/*' => 'edit', 'api/interview-panel/delete/*' => 'delete',
                'api/interviews/*/decision' => 'edit', 'api/talent/applications/*/assessment/invite' => 'edit',
                // the shortlist decision after the tests (interviewer programme, 26 Dec 2026): a decision about an existing candidate is an Edit of the Recruitment screen
                'api/talent/applications/*/shortlist' => 'edit',
                // the plan of tests of a role (wave 2): everything on an existing test is an Edit; copying a plan to another role makes tests there, so it is an Add
                'api/talent/assessment/blueprints/*/paper' => 'edit', 'api/talent/assessment/blueprints/*/paper/publish' => 'edit', 'api/talent/assessment/blueprints/*/pause' => 'edit',
                'api/talent/assessment/blueprints/reorder' => 'edit', 'api/talent/assessment/blueprints/*/copy-plan' => 'add', 'api/talent/assessment/sittings/*' => 'edit'],
        ],
        'hiring-team' => [
            'menu' => '/module/talent-management/administration',
            // the roster, and the hiring roles list it gives roles from (a role is switched off with a PUT, never deleted): both are the Administration screen's own Add / Edit / Delete
            'paths' => ['api/talent/hiring-team', 'api/talent/hiring-team/*', 'api/talent/hiring-roles', 'api/talent/hiring-roles/*'],
            'actions' => ['POST' => ['add']],
        ],
        // The offer letter templates are the other half of the same screen (Administration > Templates). `preview` only renders a letter and saves nothing, so it is never judged;
        // archive and restore change a template, which is an Edit (every other POST here creates one).
        'offer-templates' => [
            'menu' => '/module/talent-management/administration',
            'paths' => ['api/talent/admin/offer-templates', 'api/talent/admin/offer-templates/*'],
            'except' => ['api/talent/admin/offer-templates/preview'],
            'actions' => ['POST' => ['add']],
            'action_paths' => ['api/talent/admin/offer-templates/*/archive' => 'edit', 'api/talent/admin/offer-templates/*/restore' => 'edit'],
        ],
        'onboarding' => [
            'menu' => '/module/talent-management/onboarding',
            // not listed: api/onboarding/next-steps/* is the signed-in person's own dashboard widget
            'paths' => ['api/onboarding/journeys', 'api/onboarding/journeys/*', 'api/onboarding/tasks', 'api/onboarding/tasks/*', 'api/onboarding/assets/*', 'api/onboarding/documents/*',
                'api/onboarding/notes/*', 'api/onboarding/probation/*', 'api/onboarding/stages/*'],
        ],
        'offboarding' => [
            'menu' => '/module/talent-management/offboarding',
            'paths' => ['api/offboarding/cases', 'api/offboarding/cases/*'],
        ],
        'mobility' => [
            'menu' => '/module/talent-management/mobility-and-succession',
            'paths' => ['api/mobility/*'],
        ],
    ],
];
