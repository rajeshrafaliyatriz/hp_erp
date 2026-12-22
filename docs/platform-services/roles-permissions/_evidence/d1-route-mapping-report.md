# D1 mapping: API write routes to the menu screens they serve

Read-only research for phase 1 (shadow mode) of menu-right enforcement on the API. Nothing in either repository was changed; no server, database or sub-agent was used.

- Inputs: `d1_routes.json` (`php artisan route:list --json`, 1473 write routes = POST/PUT/PATCH/DELETE, counting a route once even if it answers PUT and PATCH) and `d1_menu_dump.json` (286 menu rows).
- Method: for each candidate module the routes were matched to the React screen that calls them (g2gv0 `services/` call site -> hook -> page -> `hooks/content-map-m*.ts` accessLink -> verbatim row in the menu dump), then to the controller to read who may act on what. 430 of the 1473 write routes are placed in one of the 16 rules below; the rest belong to modules the brief skips (LMS, CRM, competency, task management, agentic, account, auth, platform) or are listed at the end.
- Tags: [verified] = I read it in source during this run; [inferred] = deduced, not read.
- Route classes used in every table: `gated` = an ordinary write of the screen (the matrix should apply); `approver` = a decision made by the approval chain / routed approver (tagged so it can be left out of the first set); `read_post` = POST that only reads (map to view, never add); `self` = a person acting on their OWN record (must NOT be blocked by the admin screen's matrix); `public` = unauthenticated candidate/token routes; `unmapped` = could not be tied to a screen; `other_screen` = lives in the prefix but serves another screen.
- The machine-readable twin is `d1_mapping.json` (same entries, plus per-route detail under `paths[].uris`).

## Read this first

- Key every rule on access_link, never on a menu id: rows 490-499 and 502 (expenses, travel visit, employee ledger, centers) are auto-increment or migration-pinned ids that can differ per host (g2gv0 hooks/content-map-m5.ts:51-55 and content-map-m3.ts:56-64 comments). The ids printed here are those of d1_menu_dump.json only.
- POST is not a verb of intent in the legacy routes: POST routes that only READ exist in payroll (report filters), leave (2 legacy report filters), attendance (schedule preview) and recruitment (analytics). Mapping every POST to add would log false would-blocks on every report view; the per-route action column and the read_post class say which.
- Approver-chain routes (leave decision and bulk-decision, expense claim and advance approve/reject, attendance regularisation and office-hours decision, requisition decision) are decided by who the item is routed to and by hrms_leave_role_permissions, not by a screen right. They are tagged class=approver in `paths`. Recommendation: do not count them against the first shadow set, or read their log separately.
- Self-service lists are EXCLUSIONS: the owner's own record (leave apply/withdraw/cancel, expense claims and advances, punches, regularisations, office-hours requests, one's own review self-rating, notes and saved views, process-step claim and complete, onboarding next-steps, one's own documents) must never be blocked by an admin screen's matrix.
- Hidden screens: 49 and 50 (Performance and Compensation, one component), 107/166/167 (legacy HRIT sub-rows) and 418 (Document Library) are status 0. A shadow rule keyed on a hidden row only means something if profiles hold rights rows for it; measure tblgroupwise_rights_g2g coverage for those ids before reading the log. [inferred]
- Two existing gates already mix role OR view-right: api/departments-management/* and api/job-postings* use anyaccess:admin+hr,<screen>@view (RequireAnyAccess), so anyone holding VIEW on the screen already passes every write. A shadow rule at add/edit/delete shows exactly who those people are.
- Identity: legacy Blade-origin routes (payroll, legacy attendance, settings/*) are reached by the React app with type=API and token as parameters and by Blade with a session (middleware authMiddleware, SessionMiddleware, MenuMiddleware; hrit.role resolves both). The shadow logger must resolve identity from either source. Note that withLaravelParams (g2gv0 lib/laravel-context.ts:69-82) also puts user_id, profile_id and sub_institute_id in every request: those are client-supplied, never the identity to log.

## Surprises

- PUT api/employees-management/{id}/task-card-color lives under employees-management but serves the Task Calendar sidebar (routes/api.php:2011-2018 comment; calendar-sidebar.tsx:126). Same for api/shifts/assign (called from the Employee Directory bulk bar, not Shift Master) and POST .../documents/{id}/restore (called from the Document Library).
- Report Builder is not an HR screen: its only hosts are CRM Reports and Task Management Reports, and its writes are owner-scoped saved reports.
- The Documents API has no admin screen: api/account/documents and api/documents/folders are owner-ACL and are shared by four callers (Document Library, My Department Documents, Department > Documents tab, Settings profile documents); the IDMS API (api/v1/documents*) belongs to /documents_new, which has no menu row and no inbound link.
- settings/institute_detail is a multi-form endpoint (formName organization_details, addDepartment, addTask, complaince_library); only complaince_library is the Compliance Library screen.
- Performance: one PUT (api/performance/reviews/{id}) is used by the employee (self rating), the row's manager and HR, with field-level checks inside the controller; a matrix Edit on screen 49 would block employees' self-reviews unless the route is excluded.
- Department processes, SOPs, policies and rules (and department-process-runs) have NO route middleware at all, and the run start/cancel/skip actions have no role check in the controller: only the React tab hides the buttons. A shadow rule on screen 13 is the first thing that will show who edits department content.
- Read-only oversight roles can write on three legacy routes: hrms-in-time/store, hrms-out-time/store and hrms-general-setting/store (shift and general attendance settings) are gated hrit.role:admin,hr,executive,auditor (routes/hrms.php:158-210), although SubjectAuthority documents executive and auditor as 'read the organisation and change nothing'. No React caller; reachable with a token (type=API). [verified route gate; controller body not read]
- Several writes have no role or rights gate and no React caller (orphans or legacy Blade): user/add_user (POST, PUT, DELETE), hrms/update_user_att, api/designation_leave, api/job-role-tasks, api/jobroletexonomies, api/skills, api/jobrole-skill/store, api/skill_dashboard. They are listed under unmapped; they are ungated rather than hard to map.

## Summary

| rule | screens (menu id) | mapped write routes | approver | read-via-POST | self-service | other (public / unmapped / other screen) | confidence |
|---|---|---|---|---|---|---|---|
| employee-directory | 22 | 10 | 0 | 0 | 6 | 9 | high |
| payroll | 105, 106, 108, 109 view-only, 110 view-only, 140, 307 view-only, 308 view-only, 310 view-only, 311 view-only, 498 | 22 | 0 | 11 | 1 | 0 | high |
| leave | 103, 104 view-only, 165 | 15 | 2 | 2 | 3 | 27 | high |
| expenses | 491 self-only, 492, 493, 495, 497 | 9 | 4 | 0 | 7 | 0 | high |
| performance | 49 (hidden) | 32 | 0 | 0 | 9 | 0 | medium |
| attendance | 100, 433, 434 self-only | 6 | 2 | 1 | 8 | 6 | high |
| documents | 418 hidden (related), 419 (related) | 0 | 0 | 0 | 19 | 10 | low |
| department-governance | 13 | 23 | 0 | 0 | 2 | 0 | high |
| recruitment | 47, 178 | 35 | 1 | 4 | 0 | 4 | high |
| onboarding | 48 | 26 | 0 | 0 | 2 | 0 | high |
| org-structure | 12, 13, 489, 502 | 20 | 0 | 0 | 0 | 69 | high |
| disciplinary-compliance | 206, 207 | 6 | 0 | 0 | 0 | 0 | medium |
| report-builder | - | 0 | 0 | 0 | 0 | 15 | low |
| offboarding | 171 | 10 | 0 | 0 | 0 | 0 | medium |
| mobility | 52 | 16 | 0 | 0 | 0 | 0 | medium |
| travel-visit | 499 self-only | 0 | 0 | 0 | 3 | 0 | high |

"mapped" = gated + approver + read-via-POST. `approver` and `read-via-POST` are already included in "mapped". Counts are routes, not endpoints used: legacy Blade routes with no React caller are in the "other" column, not in "mapped".

### Suggested use for the first shadow set

- **Safe to configure now (single screen, clean exclusions, evidence read in source):** employee-directory, payroll (writes plus the 11 read-via-POST routes as `view`), expenses (categories 493, pay 497/495; leave the claim/advance owner routes and approve/reject out), attendance (HR desk 433 only; punches, regularisations and office-hours requests are self-service), leave configuration 165 (the 11 config writes), onboarding 48, org-structure (12, 13, 489, 502), recruitment 47 and hiring team 178 (exclude the 4 public candidate routes), department-governance 13 (exclude claim/complete).
- **Configure with a condition:** performance (hidden row 49; exclude `PUT api/performance/reviews/{id}`, notes, attachments and saved-views; check that profiles hold rights rows for 49), disciplinary-compliance (206 needs a `formName=complaince_library` test), and every `class=approver` route (leave decision, expense/advance approve/reject, attendance decisions, requisition decision): read their log separately.
- **Do not map (nothing sensible to attach):** documents (owner-ACL, four callers, plus an IDMS page with no menu row) and report-builder (hosted by CRM and Task Management reports; owner-scoped).
- **Extra, same shape, not requested:** offboarding 171, mobility 52. travel-visit is self-service only, so no rule should exist for it.

## 1. `employee-directory` - Employee Directory

**Confidence: high.** One screen, content-map binding verified, every write already carries profile:admin,hr so the matrix can only narrow it. Medium for the three routes with a caller outside the screen (invite, document restore, shifts/assign) and for the excluded task-card-color route.

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 22 | 1 | Employee Directory | `/module/organizational-management/user-management/employee-directory` | write |

### Write routes (current middleware, count, matrix action)

25 write routes in this rule: 10 gated, 0 approver, 0 read-via-POST, 6 self-service, 0 public, 8 unmapped, 1 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| POST | `api/employees-management` | EmployeeDirectoryController@store | api.token, profile:admin,hr | gated | 22 | add | create employee |
| DELETE | `api/employees-management/{}/documents/{}` | DocumentLibraryController@destroyForEmployee | api.token, profile:admin,hr | gated | 22 | edit | documents tab (could also be read as delete) |
| POST | `api/employees-management/{}/documents/{}/restore` | DocumentLibraryController@restoreForEmployee | api.token, profile:admin,hr | gated | 22 | edit | FE caller is the Document Library trash view (menu 418) |
| PUT | `api/employees-management/{}` | EmployeeDirectoryController@update | api.token, profile:admin,hr | gated | 22 | edit |  |
| POST | `api/employees-management/{}/documents` | DocumentLibraryController@storeForEmployee | api.token, profile:admin,hr | gated | 22 | edit | Edit Employee sheet > documents tab |
| POST | `api/employees-management/{}/invite` | EmployeeDirectoryController@invite | api.token, profile:admin,hr | gated | 22 | edit | also called from Settings > People and access (no menu row) |
| PATCH | `api/employees-management/{}/status` | EmployeeDirectoryController@setStatus | api.token, profile:admin,hr | gated | 22 | edit | activate / deactivate |
| POST | `api/employees-management/{}/transfer` | EmployeeDirectoryController@transfer | api.token, profile:admin,hr | gated | 22 | edit |  |
| POST | `api/employees-management/bulk-center` | EmployeeDirectoryController@bulkCenter | api.token, profile:admin,hr | gated | 22 | edit | bulk bar |
| POST | `api/shifts/assign` | ShiftController@assign | api.token, profile:admin,hr | gated | 22 | edit | cross-prefix: called from the Employee Directory bulk bar (bulk-actions-bar.tsx:110) |
| POST | `user/add_user_past_education` | tbluserPastEducationController@store | auth+session+menu(legacy) | self | - | - | legacy Blade, answers for the caller (routes/user.php:23 comment); no React caller |
| PUT/PATCH | `user/add_user_past_education/{}` | tbluserPastEducationController@update | auth+session+menu(legacy) | self | - | - | legacy Blade, answers for the caller (routes/user.php:23 comment); no React caller |
| DELETE | `user/add_user_past_education/{}` | tbluserPastEducationController@destroy | auth+session+menu(legacy) | self | - | - | legacy Blade, answers for the caller (routes/user.php:23 comment); no React caller |
| POST | `user/user_rating_details` | UserRatingDetailController@store | auth+session+menu(legacy) | self | - | - | legacy Blade, answers for the caller (routes/user.php:23 comment); no React caller |
| PUT/PATCH | `user/user_rating_details/{}` | UserRatingDetailController@update | auth+session+menu(legacy) | self | - | - | legacy Blade, answers for the caller (routes/user.php:23 comment); no React caller |
| DELETE | `user/user_rating_details/{}` | UserRatingDetailController@destroy | auth+session+menu(legacy) | self | - | - | legacy Blade, answers for the caller (routes/user.php:23 comment); no React caller |

Not part of the rule (listed so nothing is lost):

- **other_screen** (1): PUT `api/employees-management/{}/task-card-color`  Reason(s): Task Calendar sidebar (task management), profile:admin only
- **unmapped** (8): POST `user/add_user`; PUT/PATCH `user/add_user/{}`; DELETE `user/add_user/{}`; POST `user/show_user_report`; POST `user/user_document/{}`; POST `user/user_report`; PUT/PATCH `user/user_report/{}`; DELETE `user/user_report/{}`  Reason(s): legacy Blade Employee Directory; no role gate; no React caller; legacy Blade document upload, superseded by api/employees-management/{id}/documents; legacy Blade report CRUD; no React caller; legacy Blade report search (POST used as a read); no React caller

### Self-service routes (must NOT be blocked by this screen's matrix)

- `POST user/add_user_past_education` - legacy Blade, answers for the caller (routes/user.php:23 comment); no React caller
- `PUT/PATCH user/add_user_past_education/{}` - legacy Blade, answers for the caller (routes/user.php:23 comment); no React caller
- `DELETE user/add_user_past_education/{}` - legacy Blade, answers for the caller (routes/user.php:23 comment); no React caller
- `POST user/user_rating_details` - legacy Blade, answers for the caller (routes/user.php:23 comment); no React caller
- `PUT/PATCH user/user_rating_details/{}` - legacy Blade, answers for the caller (routes/user.php:23 comment); no React caller
- `DELETE user/user_rating_details/{}` - legacy Blade, answers for the caller (routes/user.php:23 comment); no React caller
- Evidence: None among api/employees-management: every write is profile:admin,hr (routes/api.php:1952-2022). [verified] The caller's own profile is edited through api/account/* (skipped by the brief).
- Evidence: Legacy Blade user/add_user_past_education* and user/user_rating_details* answer for the caller per the comment at routes/user.php:23 [inferred from that comment, controllers not read]. No React caller.

### POST semantics (`post_as` = mixed)

Mixed. POST on the bare collection (POST api/employees-management) is CREATE. Every other POST is an action on one person or a bulk action (transfer, invite, bulk-center, document upload, document restore, shifts/assign) and reads as EDIT. Updates use PUT (not POST), the status change uses PATCH, and there is NO delete route for an employee (deactivation is PATCH .../status). Suggested mapping: POST ^api/employees-management$ -> add; every other write -> edit.

### Evidence

- [verified] g2gv0 hooks/content-map-m1.ts:35 binds EMPLOYEE_DIRECTORY_ACCESS_LINK (lib/gtg-navigation.ts:49) to the EmployeeDirectory component; menu 22 status 1.
- [verified] g2gv0 services/organization/employee-directory.ts:283 create, :292 update, :301 status, :319 invite, :328 transfer, :343 bulk-center.
- [verified] hp_erp routes/api.php:1952-2022: group api.token, inner profile:admin,hr; task-card-color is its own profile:admin group (:2018) whose comment (:2011) names the Task Calendar sidebar.
- [verified] g2gv0 components/domain/organization/employee-directory-parts/bulk-actions-bar.tsx:90 (bulkCenter), :110 (shiftService.assign = POST api/shifts/assign), :129 (setStatus).
- [verified] g2gv0 components/domain/organization/edit-employee/upload-doc-tab.tsx:112,150 -> services/account/index.ts:958,972 (employee documents upload and delete).
- [verified] g2gv0 components/domain/documents/document-library-view.tsx:528 calls restoreEmployeeDocument (services/account/index.ts:629): the Document Library page, not the directory.
- [verified] g2gv0 components/settings/sections/people-access-section.tsx:193 calls invite from Settings > People and access; components/domain/task/calendar-sidebar.tsx:126 calls task-card-color.

### Caveats

- PUT api/employees-management/{id}/task-card-color is NOT a directory write; keep it out of the rule.
- Legacy Blade user/add_user (POST, PUT|PATCH, DELETE), user/user_document/{id} and user/user_report* sit behind auth,session,menu only (routes/user.php:64-67) with no role gate and no React caller (updateEmployeeProfile in services/organization/employee-profile-service.ts:37 has no callers; only fetchEmployeeProfile is used, employee-directory-sheets.tsx:392). Listed as unmapped. [verified route list; controller-internal checks not read]

## 2. `payroll` - Payroll Management (HRIT)

**Confidence: high.** High for the screen mapping: all 11 pages are bound in the content map and each page's hook is the only React caller of its URL. Medium for the add/edit/delete reading of the upserts, which only the request body can settle.

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 105 | 1 | Payroll Type | `/module/hrit-solutions/payroll-management/payroll-type` | write |
| 106 | 1 | Salary Structure | `/module/hrit-solutions/payroll-management/salary-structure` | write |
| 107 | 0 (hidden) | Rollover Salary Structure | `/module/hrit-solutions/payroll-management/rollover-salary-structure` | related (hidden alias or read-only sibling) |
| 108 | 1 | Payroll Deduction | `/module/hrit-solutions/payroll-management/payroll-deduction` | write |
| 109 | 1 | Form 16 | `/module/hrit-solutions/payroll-management/form-16` | view only (POST reads) |
| 110 | 1 | Salary Certificate | `/module/hrit-solutions/payroll-management/salary-certificate` | view only (POST reads) |
| 140 | 1 | Monthly Payroll | `/module/hrit-solutions/payroll-management/monthly-payroll-report` | write |
| 307 | 1 | Bank-wise Payment Advice | `/module/hrit-solutions/payroll-management/payroll-bank-report` | view only (POST reads) |
| 308 | 1 | Employee Payroll History | `/module/hrit-solutions/payroll-management/payroll-history` | view only (POST reads) |
| 310 | 1 | Payroll Register | `/module/hrit-solutions/payroll-management/payroll-register` | view only (POST reads) |
| 311 | 1 | Salary Structure Report | `/module/hrit-solutions/payroll-management/salary-structure-report` | view only (POST reads) |
| 498 | 1 | Employee Ledger | `/module/hrit-solutions/payroll-management/employee-ledger` | write |

### Write routes (current middleware, count, matrix action)

23 write routes in this rule: 11 gated, 0 approver, 11 read-via-POST, 1 self-service, 0 public, 0 unmapped, 0 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| POST | `api/ledger/salary-payments` | EmployeeLedgerController@recordSalaryPayment | api.token, profile:admin,hr | gated | 498 | add | record a salary payment (refused on one's own salary in the controller) |
| DELETE | `api/ledger/salary-payments/{}` | EmployeeLedgerController@reverseSalaryPayment | api.token, profile:admin,hr | gated | 498 | delete | reverse a salary payment |
| POST | `api/my-hr/form-16/{}/generate` | MyHrController@generateForm16 | auth:sanctum | self | - | - | My HR (menu 305): own Form 16 (authMiddleware:sanctum) |
| POST | `employee-payroll-history` | PayrollController@employeePayrollHistory | auth+session+menu(legacy), hrit.role:admin,hr | read_post | 308 | view | report filter |
| POST | `employee-salary-structure` | PayrollController@employeeSalaryStructure | auth+session+menu(legacy), hrit.role:admin,hr | read_post | 106 | view | POST form of the list (Blade); React uses GET |
| POST | `employee-salary-structure/store` | PayrollController@employeeSalaryStructureStore | auth+session+menu(legacy), hrit.role:admin,hr | gated | 106 | mixed | upsert per employee and year |
| POST | `form16-get-employees-list` | PayrollController@getEmployeeLists | auth+session+menu(legacy), hrit.role:admin,hr | read_post | 109 | view | lookup |
| POST | `form16-report` | PayrollController@form16Report | auth+session+menu(legacy), hrit.role:admin,hr | read_post | 109 | view | report filter |
| POST | `hrms-salary-certificate-report` | PayrollController@hrmsSalaryCertificateReport | auth+session+menu(legacy), hrit.role:admin,hr | read_post | 110 | view | generates a certificate, writes no row |
| POST | `hrms-salary-certificate-report/{}` | PayrollController@hrmsSalaryCertificateReport | auth+session+menu(legacy), hrit.role:admin,hr | read_post | 110 | view | generates a certificate, writes no row |
| POST | `monthly-payroll-delete/{}` | PayrollController@deleteMonthlyPayrolls | auth+session+menu(legacy), hrit.role:admin,hr | gated | 140 | delete | POST used as delete |
| POST | `monthly-payroll-lock` | PayrollController@monthlyPayrollLock | auth+session+menu(legacy), hrit.role:admin,hr | gated | 140 | edit | route is GET/POST: GET reads the lock, POST sets it |
| POST | `monthly-payroll-report` | PayrollController@monthlyPayrollReport | auth+session+menu(legacy), hrit.role:admin,hr | read_post | 140 | view | report filter (Blade) |
| POST | `monthly-payroll-store` | PayrollController@monthlyPayrollStore | auth+session+menu(legacy), hrit.role:admin,hr | gated | 140 | mixed | save a month run |
| POST | `payroll-bank-wise-report` | PayrollController@payrollBankWiseReport | auth+session+menu(legacy), hrit.role:admin,hr | read_post | 307 | view | report filter |
| POST | `payroll-deduction/orphans/resolve` | PayrollController@resolveDeductionOrphan | auth+session+menu(legacy), hrit.role:admin,hr | gated | 108 | edit | resolve one mis-spelled adjustment |
| POST | `payroll-deduction/store` | PayrollController@payrollDeductionStore | auth+session+menu(legacy), hrit.role:admin,hr | gated | 108 | mixed | upsert (insert or update by key) |
| POST | `payroll-report` | PayrollController@payrollReport | auth+session+menu(legacy), hrit.role:admin,hr | read_post | 310 | view | report filter |
| POST | `payroll-type/destroy/{}` | PayrollController@payrollDestroy | auth+session+menu(legacy), hrit.role:admin,hr | gated | 105 | delete | POST used as delete |
| POST | `payroll-type/store` | PayrollController@payrollStore | auth+session+menu(legacy), hrit.role:admin,hr | gated | 105 | mixed | upsert: body id>0 = edit, else add (PayrollController::payrollStore) |
| POST | `rollover-employee-salary-structure/store` | PayrollController@rolloverEmployeeSalaryStructure | auth+session+menu(legacy), hrit.role:admin,hr | gated | 106 | add | rollover dialog on the Salary Structure page (legacy row 107 is hidden) |
| POST | `salary-structure-report` | PayrollController@showSalaryStructureReport | auth+session+menu(legacy), hrit.role:admin,hr | read_post | 311 | view | report filter |
| POST | `show-monthly-payroll-report` | PayrollController@monthlyPayrollReport | auth+session+menu(legacy), hrit.role:admin,hr | read_post | 140 | view | report filter (Blade) |

### Self-service routes (must NOT be blocked by this screen's matrix)

- `POST api/my-hr/form-16/{}/generate` - My HR (menu 305): own Form 16 (authMiddleware:sanctum)
- Evidence: Payroll has no self-service writes in these prefixes: every route is admin,hr. The employee's own payroll is api/my-hr/* (payslips, salary certificate, Form 16): GET reads plus POST api/my-hr/form-16/{year}/generate, which creates the caller's own Form 16 - keep it out of any rule (My HR, menu 305, every role, own data only: content-map-m5.ts:100).

### POST semantics (`post_as` = mixed)

Everything is POST (legacy Blade style) and one POST URI serves both add and edit. Four groups. (a) UPSERT - add or edit is decided by the data, not the verb: payroll-type/store (body id > 0 = edit), employee-salary-structure/store, payroll-deduction/store, monthly-payroll-store -> class them mixed and pass when the caller holds add OR edit. (b) DELETE sent as POST: payroll-type/destroy/{id}, monthly-payroll-delete/{month}. (c) ACTIONS: monthly-payroll-lock (POST sets or clears the lock, GET reads it), payroll-deduction/orphans/resolve (edit), rollover-employee-salary-structure/store (add). (d) READS sent as POST - the report filter forms - must be mapped to view, never add. Only api/ledger/* is REST.

### Evidence

- [verified] g2gv0 hooks/content-map-m5.ts:69,90-99 bind payroll-type 105, salary-structure 106, payroll-deduction 108, monthly-payroll-report 140, salary-certificate 110, form-16 109, payroll-bank-report 307, payroll-history 308, payroll-register 310, salary-structure-report 311, employee-ledger 498 to their page components.
- [verified] g2gv0 services/hrms/payroll.ts:516 (save type), :535 (delete type), :604 (structure save), :619 (rollover), :673 (deductions), :730 (monthly store), :775 (lock), :795 (delete month), :817 form16, :845 certificate, :870 bank, :892 history, :915 register, :956 orphan resolve, :969 structure report.
- [verified] hooks -> pages: use-payroll.ts:121,131,139 -> payroll-type/page.tsx:21; use-salary-structure.ts:222,239 -> salary-structure/page.tsx:33; use-payroll-deduction.ts:196 and use-deduction-orphans.ts:131 -> payroll-deduction/page.tsx; use-monthly-payroll.ts:282,297 and month-lock-card.tsx:89 -> monthly-payroll/page.tsx:33.
- [verified] hp_erp routes/hrms.php:68-123 (hrit.role:admin,hr group for every payroll config/report route) and :213-229 (monthly payroll store/lock/delete); routes/api.php:1924-1936 (ledger, profile:admin,hr on the two writes).
- [verified] hp_erp PayrollController payrollStore: `if ($request->id > 0)` = update, else create (app/Http/Controllers/Payroll/PayrollController.php:212).

### Caveats

- Identity: these Blade-origin routes accept a bearer token OR a Blade session (hrit.role resolves both: bootstrap/app.php alias comment; routes/hrms.php:55-66). The React app sends type=API and the token as parameters (services/hrms/payroll.ts:6 comment). A shadow logger that reads only the bearer header will miss session callers.
- All writes are already hrit.role:admin,hr / profile:admin,hr, so the matrix can only narrow admin and HR (for example a payroll-clerk role); nobody else reaches them today.
- Menu rows: 105-311 have pinned ids, 498 (Employee Ledger) is an auto-increment row (content-map-m5.ts:51-55): key the rule on access_link. Hidden legacy row 107 (Rollover Salary Structure) has no React page - rollover is a dialog of 106.
- api/onboarding/journeys/{id}/payroll (PUT) belongs to the Onboarding screen and api/performance/compensation* to the Performance Center, not to the Payroll pages.
- Of the 11 payroll screens only 105, 106, 108, 140 and 498 have real writes; 109, 110, 307, 308, 310 and 311 are report screens whose only POST routes are reads (view). Giving those six screens "add" would be meaningless; the matrix needs only View for them.

## 3. `leave` - Leave Management (HRIT)

**Confidence: high.** Configuration writes (165) and the request flow (103) are bound by content map, hooks and page tabs. Medium only for decision/bulk-decision: they are decided by the approval chain and approve_leave, not by a screen right, and are shared by two screens (102 and 103).

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 103 | 1 | Leave Requests | `/module/hrit-solutions/leave-management/leave-requests` | write |
| 104 | 1 | Leave Reports | `/module/hrit-solutions/leave-management/leave-reports` | view only (POST reads) |
| 165 | 1 | Leave Configuration | `/module/hrit-solutions/leave-management/leave-configuration` | write |
| 166 | 0 (hidden) | Leave Allocation | `/module/hrit-solutions/leave-management/leave-allocation` | related (hidden alias or read-only sibling) |
| 167 | 0 (hidden) | Holiday Master | `/module/hrit-solutions/leave-management/holiday-master` | related (hidden alias or read-only sibling) |

### Write routes (current middleware, count, matrix action)

45 write routes in this rule: 11 gated, 2 approver, 2 read-via-POST, 3 self-service, 0 public, 27 unmapped, 0 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| PUT | `api/leave/allocations` | LeaveAllocationApiController@save | none | gated | 165 | edit | Entitlements tab (hidden legacy row 166); bulk save |
| POST | `api/leave/holidays` | HolidayApiController@store | none | gated | 165 | add | Holiday Calendar tab (hidden legacy row 167) |
| PUT | `api/leave/holidays/{}` | HolidayApiController@update | none | gated | 165 | edit |  |
| DELETE | `api/leave/holidays/{}` | HolidayApiController@destroy | none | gated | 165 | delete |  |
| POST | `api/leave/leave-types` | LeaveTypeApiController@store | none | gated | 165 | add | Leave Types tab |
| PUT | `api/leave/leave-types/{}` | LeaveTypeApiController@store | none | gated | 165 | edit |  |
| DELETE | `api/leave/leave-types/{}` | LeaveTypeApiController@destroy | none | gated | 165 | delete |  |
| PATCH | `api/leave/leave-types/{}/status` | LeaveTypeApiController@toggleStatus | none | gated | 165 | edit | toggle active |
| POST | `api/leave/requests` | LeaveRequestApiController@store | none | self | 103 | add | apply for leave; subject is the caller unless the caller is elevated (leaveSubject) |
| DELETE | `api/leave/requests/{}` | LeaveRequestApiController@destroy | none | self | 103 | delete | withdraw OWN pending request |
| POST | `api/leave/requests/{}/cancel` | LeaveRequestApiController@cancel | none | self | 103 | edit | cancel OWN approved leave (an in-scope approver may also cancel) |
| POST | `api/leave/requests/{}/decision` | LeaveRequestApiController@decision | none | approver | 103 | edit | approve/reject; needs approve_leave in hrms_leave_role_permissions; never one's own; also offered on the Leave Dashboard (102) |
| POST | `api/leave/requests/bulk-decision` | LeaveRequestApiController@bulkDecision | none | approver | 103 | edit | needs approve_leave AND bulk_operations |
| PUT | `api/leave/roles` | LeaveWorkflowApiController@saveRoles | none | gated | 165 | edit | Roles and Access tab |
| POST | `api/leave/weekdays` | HolidayApiController@storeWeekdays | none | gated | 165 | edit | replaces the weekly-off pattern (POST = save) |
| PUT | `api/leave/workflow` | LeaveWorkflowApiController@saveWorkflow | none | gated | 165 | edit | Approval Workflow tab |
| POST | `leave-report-show` | LeaveReportController@leaveReportShow | auth+session+menu(legacy) | read_post | 104 | view | legacy Blade report filter; no React caller |
| POST | `leave-summary-report-show` | LeaveSummaryReportController@leaveSummaryReportShow | auth+session+menu(legacy) | read_post | 104 | view | legacy Blade report filter; no React caller |

Not part of the rule (listed so nothing is lost):

- **unmapped** (27): POST `api/designation_leave`; POST `holiday`; POST `holiday.weekdays`; PUT/PATCH `holiday/{}`; DELETE `holiday/{}`; POST `hrms/designation_leave`; PUT/PATCH `hrms/designation_leave/{}`; DELETE `hrms/designation_leave/{}`; POST `hrms/holiday`; PUT/PATCH `hrms/holiday/{}`; DELETE `hrms/holiday/{}`; POST `hrms/holiday_weekdays`; POST `hrms/leave_encashment`; PUT/PATCH `hrms/leave_encashment/{}`; DELETE `hrms/leave_encashment/{}`; POST `import-leave`; POST `leave-apply`; PUT/PATCH `leave-apply/{}`; DELETE `leave-apply/{}`; POST `leave-authorisation`; POST `leave-authorisation-store`; PUT/PATCH `leave-authorisation/{}`; DELETE `leave-authorisation/{}`; POST `leave-type`; PUT/PATCH `leave-type/{}`; DELETE `leave-type/{}`; POST `my-leave-update`  Reason(s): legacy Blade apply-leave resource; no React caller; legacy Blade approvals; no React caller; legacy Blade bulk import; no React caller; legacy Blade holiday master (row 167 hidden); no React caller; legacy Blade leave types; no React caller; legacy Blade weekly-off; no React caller; legacy Blade; no React caller; orphan: api.token only and no FE caller

### Self-service routes (must NOT be blocked by this screen's matrix)

- `POST api/leave/requests` - apply for leave; subject is the caller unless the caller is elevated (leaveSubject)
- `DELETE api/leave/requests/{}` - withdraw OWN pending request
- `POST api/leave/requests/{}/cancel` - cancel OWN approved leave (an in-scope approver may also cancel)
- Evidence: POST api/leave/requests - subject resolved against the caller; employee_id is honoured only for elevated roles, else 403 'You may only act on your own leave' [verified ResolvesLeaveContext.php:70-102].
- Evidence: DELETE api/leave/requests/{id} - 'You can only withdraw your own leave request' [verified LeaveRequestApiController.php:1000-1008]; FE services/hrms/leave.ts:622.
- Evidence: POST api/leave/requests/{id}/cancel - applicant cancels own approved leave; an approver in scope may also cancel [verified LeaveRequestApiController.php:930-940].

### POST semantics (`post_as` = mixed)

Mostly REST in api/leave: POST = create (leave-types, holidays, requests), PUT = update, PATCH = toggle status, DELETE = delete. Exceptions: POST api/leave/weekdays SAVES (replaces) the weekly-off pattern = edit; PUT api/leave/allocations, /workflow and /roles are bulk saves = edit; POST requests/{id}/decision, requests/bulk-decision and requests/{id}/cancel are ACTIONS. The legacy Blade routes (leave-apply, leave-type, holiday...) are Laravel resources and are not called by React.

### Evidence

- [verified] g2gv0 hooks/content-map-m5.ts:86-89 binds leave-dashboard 102, leave-requests 103, leave-reports 104, leave-configuration 165.
- [verified] g2gv0 components/domain/hrms/hrit/leave-management/leave-configuration/page.tsx:161-178 renders the tabs leave-types, entitlements (EntitlementsTab.tsx:181 saveAllocations), approval-workflow, holiday-calendar, roles-access.
- [verified] g2gv0 services/hrms/leave.ts:532 allocations, :569 apply, :586 decision, :599 bulk, :622 withdraw, :637 cancel, :697-706 types, :729-733 holidays, :739 weekdays, :748 workflow, :763 roles; hooks/use-leave.ts:184 (decide on the Leave Dashboard), :345-449 (Leave Requests), :658-859 (configuration).
- [verified] hp_erp routes/api.php:1114-1186 (Route::prefix('leave'), NO middleware on the group - the controllers carry the control).
- [verified] hp_erp app/Http/Controllers/Api/Leave/Concerns/ResolvesLeaveAuthority.php:86-160 and the controllers: configure_settings guards holidays (HolidayApiController.php:83,138,197,271), leave types (LeaveTypeApiController.php:98,203,245), workflow and roles (LeaveWorkflowApiController.php:58,144), allocations (LeaveAllocationApiController.php:147); approve_leave guards decision (LeaveRequestApiController.php:560) and bulk_operations the bulk (:754-758).
- [verified] g2gv0 lib/chat-actions/g2g/registry.ts:91-93: the AI chat calls applyLeave and decideRequest with the user's own token, so those two POSTs also arrive from outside any screen.

### Caveats

- Leave already has its OWN per-tenant permission table (hrms_leave_role_permissions: approve_leave, configure_settings, bulk_operations, scope) enforced inside the controllers. A matrix rule is a second, independent gate: expect disagreements in the shadow log between the two models, especially for approvers who hold approve_leave but no Edit on screen 103.
- The decision routes cannot be safely put behind Edit on 103: a reporting manager approves without being HR. Recommend logging them but reading them separately, or leaving them out of the first set.
- Rows 166 (Leave Allocation) and 167 (Holiday Master) are status 0 and have no React page; their functions are tabs of 165, so allocations and holidays map to 165, not to those rows. Row 104 (Leave Reports) is read-only in React.

## 4. `expenses` - Expense Management (HRIT)

**Confidence: high.** The controllers enforce ownership and the approval chain themselves and the route file says so; the only matrix-shaped writes are categories (493) and pay (497/495). The self-service split is explicit in code.

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 491 | 1 | My Expenses | `/module/hrit-solutions/expense-management/my-expenses` | self-service only |
| 492 | 1 | Expense Approvals | `/module/hrit-solutions/expense-management/expense-approvals` | write |
| 493 | 1 | Expense Categories | `/module/hrit-solutions/expense-management/expense-categories` | write |
| 494 | 1 | Expense Dashboard | `/module/hrit-solutions/expense-management/expense-dashboard` | related (hidden alias or read-only sibling) |
| 495 | 1 | Employee Advances | `/module/hrit-solutions/expense-management/employee-advances` | write |
| 496 | 1 | Advance Summary | `/module/hrit-solutions/expense-management/advance-summary` | related (hidden alias or read-only sibling) |
| 497 | 1 | Unpaid Expense Claims | `/module/hrit-solutions/expense-management/unpaid-expense-claims` | write |

### Write routes (current middleware, count, matrix action)

16 write routes in this rule: 5 gated, 4 approver, 0 read-via-POST, 7 self-service, 0 public, 0 unmapped, 0 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| POST | `api/expenses/advances` | ExpenseAdvanceController@store | api.token | self | 495 | add | request own advance |
| POST | `api/expenses/advances/{}/approve` | ExpenseAdvanceController@approve | api.token | approver | 495 | edit | routed manager or HR; never one's own advance |
| POST | `api/expenses/advances/{}/cancel` | ExpenseAdvanceController@cancel | api.token | self | 495 | edit | owner only |
| POST | `api/expenses/advances/{}/pay` | ExpenseAdvanceController@pay | api.token, profile:admin,hr | gated | 495 | edit | HR/admin (profile:admin,hr) |
| POST | `api/expenses/advances/{}/reject` | ExpenseAdvanceController@reject | api.token | approver | 495 | edit | routed manager or HR; never one's own advance |
| POST | `api/expenses/categories` | ExpenseCategoryController@store | api.token, profile:admin,hr | gated | 493 | add | profile:admin,hr |
| PUT | `api/expenses/categories/{}` | ExpenseCategoryController@update | api.token, profile:admin,hr | gated | 493 | edit |  |
| DELETE | `api/expenses/categories/{}` | ExpenseCategoryController@destroy | api.token, profile:admin,hr | gated | 493 | delete |  |
| POST | `api/expenses/claims` | ExpenseClaimController@store | api.token | self | 491 | add | file own claim (employee_id = caller) |
| PUT | `api/expenses/claims/{}` | ExpenseClaimController@update | api.token | self | 491 | edit | owner only, draft or rejected |
| DELETE | `api/expenses/claims/{}` | ExpenseClaimController@destroy | api.token | self | 491 | delete | owner only, draft |
| POST | `api/expenses/claims/{}/approve` | ExpenseClaimController@approve | api.token | approver | 492 | edit | routed manager or HR; never one's own claim |
| POST | `api/expenses/claims/{}/cancel` | ExpenseClaimController@cancel | api.token | self | 491 | edit | owner only |
| POST | `api/expenses/claims/{}/pay` | ExpenseClaimController@pay | api.token, profile:admin,hr | gated | 497 | edit | HR/admin (profile:admin,hr); the button is also on Expense Approvals (492) |
| POST | `api/expenses/claims/{}/reject` | ExpenseClaimController@reject | api.token | approver | 492 | edit | routed manager or HR; never one's own claim |
| POST | `api/expenses/claims/{}/submit` | ExpenseClaimController@submit | api.token | self | 491 | edit | owner only |

### Self-service routes (must NOT be blocked by this screen's matrix)

- `POST api/expenses/advances` - request own advance
- `POST api/expenses/advances/{}/cancel` - owner only
- `POST api/expenses/claims` - file own claim (employee_id = caller)
- `PUT api/expenses/claims/{}` - owner only, draft or rejected
- `DELETE api/expenses/claims/{}` - owner only, draft
- `POST api/expenses/claims/{}/cancel` - owner only
- `POST api/expenses/claims/{}/submit` - owner only
- Evidence: Claim writes (POST claims, PUT/DELETE claims/{id}, submit, cancel) and advance create/cancel: each controller method refuses a non-owner with 'You can only ... your own ...' (403) [verified lines above].

### POST semantics (`post_as` = mixed)

REST for categories and claims (POST create, PUT update, DELETE delete). POST is also the verb of every workflow ACTION: claims/{id}/submit, cancel, approve, reject, pay and advances/{id}/cancel, approve, reject, pay. Advances have no PUT/DELETE: an advance is created, then moved by actions. Map by URI suffix, not by verb.

### Evidence

- [verified] hp_erp routes/api.php:1871-1921 and its header comment: claims are decided by the controller (owner / routed manager / HR) with `can` flags; the only route-level gate is profile:admin,hr on categories writes and the two pay routes.
- [verified] hp_erp ExpenseClaimController.php:210 (own edit), :272 (own delete), :296 (own submit), :319 (own cancel), :331-338 (approve/reject share mayDecide), :359 (cannot settle own claim), :435-438 (cannot decide own); ExpenseAdvanceController.php:202 (own cancel), :242 (cannot pay own), :280-283.
- [verified] g2gv0 hooks/content-map-m5.ts:70-76 binds expense-dashboard 494, my-expenses 491, employee-advances 495, advance-summary 496, unpaid-expense-claims 497, expense-approvals 492, expense-categories 493 (matched by accessLink only).
- [verified] g2gv0 components/domain/hrms/hrit/expense-management/claim-form-dialog.tsx:177-178 (create/update claim, My Expenses), shared.tsx:230-267 (ClaimDetailDialog: approve/reject/pay/delete/cancel/submit, mounted by My Expenses, Expense Approvals and Unpaid Claims), employee-advances/page.tsx:117,375-395, expense-categories/page.tsx:112-128.

### Caveats

- approve/reject are decided by whoever the item was ROUTED to (approver_id) or HR, not by screen rights (ExpenseRoles::mayDecide). They are tagged class=approver; a manager who approves needs no Edit on Expense Approvals today.
- ClaimDetailDialog (shared.tsx) is mounted by three screens, so claims/{id}/pay can be sent from 492 or 497; list both screens for pay. Rows 490-499 are auto-increment per host: key on access_link.

## 5. `performance` - Performance Reviews and Appraisals (Talent)

**Confidence: medium.** One component serves every route (PerformanceCenter, all tabs), so the screen is certain. Medium because the screen row (49) is hidden (status 0) and reached only from the Talent Dashboard, because a manager tier (people_managers) writes goals and reminders without being HR, and because the same PUT api/performance/reviews/{id} carries the employee's self rating.

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 49 | 0 (hidden) | Performance Reviews & Appraisals | `/module/talent-management/performance-reviews-and-appraisals` | write |
| 50 | 0 (hidden) | Compensation | `/module/talent-management/compensation` | related (hidden alias or read-only sibling) |

### Write routes (current middleware, count, matrix action)

41 write routes in this rule: 32 gated, 0 approver, 0 read-via-POST, 9 self-service, 0 public, 0 unmapped, 0 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| POST | `api/performance/appraisals` | PerformanceAppraisalController@store | subject:record_owners | gated | 49 | add | subject:record_owners (HR); the Compensation tab is menu 50 (alias, same component) |
| PUT | `api/performance/appraisals/{}` | PerformanceAppraisalController@update | subject:record_owners | gated | 49 | edit |  |
| DELETE | `api/performance/appraisals/{}` | PerformanceAppraisalController@destroy | subject:record_owners | gated | 49 | delete |  |
| PUT | `api/performance/appraisals/{}/decision` | PerformanceAppraisalController@decision | subject:record_owners | gated | 49 | edit | approve or reject a record, subject:record_owners |
| POST | `api/performance/appraisals/bulk` | PerformanceAppraisalController@bulk | subject:record_owners | gated | 49 | add | subject:record_owners |
| DELETE | `api/performance/attachments/{}` | PerformanceActivityController@destroyAttachment | none | self | 49 | delete | own attachment only |
| POST | `api/performance/bonus` | PerformanceBonusController@store | subject:record_owners | gated | 49 | add | subject:record_owners (HR); the Compensation tab is menu 50 (alias, same component) |
| PUT | `api/performance/bonus/{}` | PerformanceBonusController@update | subject:record_owners | gated | 49 | edit |  |
| DELETE | `api/performance/bonus/{}` | PerformanceBonusController@destroy | subject:record_owners | gated | 49 | delete |  |
| PUT | `api/performance/bonus/{}/decision` | PerformanceBonusController@decision | subject:record_owners | gated | 49 | edit | approve or reject a record, subject:record_owners |
| POST | `api/performance/bonus/bulk` | PerformanceBonusController@bulk | subject:record_owners | gated | 49 | add | subject:record_owners |
| POST | `api/performance/calibration-sessions` | PerformanceCalibrationController@store | subject:record_owners | gated | 49 | add | subject:record_owners |
| PUT | `api/performance/calibration-sessions/{}` | PerformanceCalibrationController@update | subject:record_owners | gated | 49 | edit |  |
| DELETE | `api/performance/calibration-sessions/{}` | PerformanceCalibrationController@destroy | subject:record_owners | gated | 49 | delete |  |
| PUT | `api/performance/calibration-sessions/{}/calibrate` | PerformanceCalibrationController@calibrate | subject:record_owners | gated | 49 | edit |  |
| POST | `api/performance/calibration-sessions/{}/lock` | PerformanceCalibrationController@lock | subject:record_owners | gated | 49 | edit |  |
| POST | `api/performance/compensation` | PerformanceCompensationController@store | subject:record_owners | gated | 49 | add | subject:record_owners (HR); the Compensation tab is menu 50 (alias, same component) |
| PUT | `api/performance/compensation/{}` | PerformanceCompensationController@update | subject:record_owners | gated | 49 | edit |  |
| DELETE | `api/performance/compensation/{}` | PerformanceCompensationController@destroy | subject:record_owners | gated | 49 | delete |  |
| PUT | `api/performance/compensation/{}/decision` | PerformanceCompensationController@decision | subject:record_owners | gated | 49 | edit | approve or reject a record, subject:record_owners |
| POST | `api/performance/compensation/bulk` | PerformanceCompensationController@bulk | subject:record_owners | gated | 49 | add | subject:record_owners |
| POST | `api/performance/cycles` | PerformanceCycleController@store | profile:admin,hr | gated | 49 | add | profile:admin,hr |
| PUT | `api/performance/cycles/{}` | PerformanceCycleController@update | profile:admin,hr | gated | 49 | edit |  |
| DELETE | `api/performance/cycles/{}` | PerformanceCycleController@destroy | profile:admin,hr | gated | 49 | delete |  |
| POST | `api/performance/cycles/{}/close` | PerformanceCycleController@close | profile:admin,hr | gated | 49 | edit |  |
| POST | `api/performance/cycles/{}/launch` | PerformanceCycleController@launch | profile:admin,hr | gated | 49 | edit |  |
| POST | `api/performance/goals` | PerformanceGoalController@store | subject:people_managers | gated | 49 | add | subject:people_managers (reporting_manager, department_head, HR) |
| PUT | `api/performance/goals/{}` | PerformanceGoalController@update | subject:people_managers | gated | 49 | edit |  |
| DELETE | `api/performance/goals/{}` | PerformanceGoalController@destroy | subject:people_managers | gated | 49 | delete |  |
| PUT | `api/performance/notes/{}` | PerformanceActivityController@updateNote | none | self | 49 | edit | own note only |
| DELETE | `api/performance/notes/{}` | PerformanceActivityController@destroyNote | none | self | 49 | edit | own note only |
| POST | `api/performance/reviews/bulk` | PerformanceReviewController@bulk | profile:admin,hr | gated | 49 | add | profile:admin,hr |
| PUT | `api/performance/reviews/{}` | PerformanceReviewController@update | none | self | 49 | edit | MIXED: the subject writes self_rating/self_comments, the row manager writes manager fields, HR writes dates (reviewWritableFields); no route middleware |
| DELETE | `api/performance/reviews/{}` | PerformanceReviewController@destroy | profile:admin,hr | gated | 49 | delete | profile:admin,hr |
| POST | `api/performance/reviews/{}/advance` | PerformanceReviewController@advance | profile:admin,hr,manager | gated | 49 | edit | profile:admin,hr,manager |
| POST | `api/performance/reviews/{}/reminder` | PerformanceReviewController@sendReminder | subject:people_managers | gated | 49 | edit | subject:people_managers |
| POST | `api/performance/reviews/{}/attachments` | PerformanceActivityController@storeAttachment | none | self | 49 | add | own review attachments |
| POST | `api/performance/reviews/{}/notes` | PerformanceActivityController@storeNote | none | self | 49 | add | comment on own review (or one you manage); controller refuses others |
| POST | `api/performance/saved-views` | PerformanceSavedViewController@store | none | self | 49 | edit | a saved view belongs to its owner |
| PUT | `api/performance/saved-views/{}` | PerformanceSavedViewController@update | none | self | 49 | edit | a saved view belongs to its owner |
| DELETE | `api/performance/saved-views/{}` | PerformanceSavedViewController@destroy | none | self | 49 | edit | a saved view belongs to its owner |

### Self-service routes (must NOT be blocked by this screen's matrix)

- `DELETE api/performance/attachments/{}` - own attachment only
- `PUT api/performance/notes/{}` - own note only
- `DELETE api/performance/notes/{}` - own note only
- `PUT api/performance/reviews/{}` - MIXED: the subject writes self_rating/self_comments, the row manager writes manager fields, HR writes dates (reviewWritableFields); no route middleware
- `POST api/performance/reviews/{}/attachments` - own review attachments
- `POST api/performance/reviews/{}/notes` - comment on own review (or one you manage); controller refuses others
- `POST api/performance/saved-views` - a saved view belongs to its owner
- `PUT api/performance/saved-views/{}` - a saved view belongs to its owner
- `DELETE api/performance/saved-views/{}` - a saved view belongs to its owner
- Evidence: PUT api/performance/reviews/{id}: field-level writer list per caller (PerformanceReviewController.php:640-660; 'You may not change this review' 403 at :717): the subject may write self_rating and self_comments, the row manager the manager fields, HR the dates. A matrix Edit on 49 would wrongly block employees' self-reviews [verified].
- Evidence: notes and attachments: 'You may only comment on your own review' / 'You may only change your own note' [verified PerformanceActivityController.php:258,293]. saved-views: owner only [verified PerformanceSavedViewController.php:148].

### POST semantics (`post_as` = mixed)

REST: POST = create, PUT = update, DELETE = delete. Actions are POST (cycles/{id}/launch, close; reviews/{id}/advance, reminder; calibration-sessions/{id}/lock) or PUT (decision, calibrate). The bulk endpoints (reviews/bulk, appraisals/bulk, bonus/bulk, compensation/bulk) are creates.

### Evidence

- [verified] g2gv0 hooks/content-map-m3.ts:48 binds menu 49 and :49 binds menu 50 (Compensation) to the SAME PerformanceCenter; components/domain/talent/performance/performance-center.tsx:120 MAIN_TABS: goals, reviews, appraisals, compensation, bonus, calibration, nine-box.
- [verified] g2gv0 services/talent/performance.ts:897-929 cycles, :941-972 reviews, :995-1012 goals, :1018-1049 appraisals, :1055-1090 compensation, :1096-1127 bonus, :1133-1183 calibration, :1219-1274 notes and attachments, :1280-1304 saved views.
- [verified] g2gv0 components/domain/talent/dashboard/talent-dashboard.tsx:253 links to TALENT_PERFORMANCE_ACCESS_LINK (the only inbound link); hp_erp routes/api.php:2898-3040 (routes, with profile:/subject: gates per route).
- [verified] hp_erp app/Support/SubjectAuthority.php:71-135: record_owners = administrator, hr_manager, hr_executive; people_managers = those plus reporting_manager and department_head, tenant-wide.

### Caveats

- Menu 49 and 50 are status 0 (hidden). A shadow rule resolves rights by access_link; measure that profiles hold rights rows for 49 before reading the log, otherwise every non-admin logs would-block. [inferred]
- PEOPLE_MANAGERS (reporting_manager, department_head) write goals and send reminders: if the matrix gives those roles no Add/Edit on 49 the shadow log will show it; they are not HR.

## 6. `attendance` - Attendance Management (HRIT)

**Confidence: high.** The route file documents the self-service / HR split explicitly and the three screens (100, 433, 434) are bound to their page components and hooks. Medium only for the two decision routes (approval chain, no route middleware).

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 100 | 1 | Attendance Tracking | `/module/hrit-solutions/attendance-management/attendance-tracking` | write |
| 101 | 1 | Attendance Reports | `/module/hrit-solutions/attendance-management/attendance-reports` | related (hidden alias or read-only sibling) |
| 309 | 1 | Monthly Attendance Report | `/module/hrit-solutions/attendance-management/monthly-attendance-report` | related (hidden alias or read-only sibling) |
| 433 | 1 | Manage Employee Attendance | `/module/hrit-solutions/attendance-management/manage-employee-attendance` | write |
| 434 | 1 | My Office Hours | `/module/hrit-solutions/attendance-management/my-office-hours` | self-service only |

### Write routes (current middleware, count, matrix action)

20 write routes in this rule: 3 gated, 2 approver, 1 read-via-POST, 8 self-service, 0 public, 6 unmapped, 0 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| POST | `api/attendance/admin/corrections` | AttendanceAdminController@correct | profile:admin,hr | gated | 433 | edit | month grid correction, profile:admin,hr |
| POST | `api/attendance/admin/schedules` | DepartmentScheduleController@store | profile:admin,hr | gated | 433 | edit | Office hours tab: department template |
| POST | `api/attendance/admin/schedules/apply` | DepartmentScheduleController@apply | profile:admin,hr | gated | 433 | edit | bulk write of tbluser weekday columns (a payroll input) |
| POST | `api/attendance/admin/schedules/preview` | DepartmentScheduleController@preview | profile:admin,hr | read_post | 433 | view | dry run, writes nothing |
| POST | `api/attendance/office-hours-requests` | EmployeeScheduleRequestController@store | none | self | 434 | add | propose own week; no employee id accepted |
| DELETE | `api/attendance/office-hours-requests/{}` | EmployeeScheduleRequestController@destroy | none | self | 434 | delete | own pending row only |
| POST | `api/attendance/office-hours-requests/{}/decision` | EmployeeScheduleRequestController@decision | none | approver | 433 | edit | HR approval panel on Manage Employee Attendance; needs admin/hr AND approve_leave (no route middleware) |
| POST | `api/attendance/punch-in` | AttendanceTrackingApiController@punchIn | none | self | 100 | add | subject is ALWAYS the caller (punchSubject); a different employee id = 403 |
| POST | `api/attendance/punch-out` | AttendanceTrackingApiController@punchOut | none | self | 100 | add | subject is ALWAYS the caller (punchSubject); a different employee id = 403 |
| POST | `api/attendance/regularisations` | AttendanceRegularisationApiController@store | none | self | 100 | add | always raised for the caller |
| DELETE | `api/attendance/regularisations/{}` | AttendanceRegularisationApiController@destroy | none | self | 100 | delete | withdraw own request |
| POST | `api/attendance/regularisations/{}/decision` | AttendanceRegularisationApiController@decision | none | approver | 100 | edit | approval reuses the leave matrix (approve_leave); queue shown on Attendance Tracking |
| POST | `hrms-attendance-in-time/store` | HrmsController@hrmsAttendanceInTimeStore | auth+session+menu(legacy) | self | - | - | legacy Blade punch in/out; routes/hrms.php:144-150 says OPEN, employees punch; no React caller |
| POST | `hrms-attendance-out-time/store` | HrmsController@hrmsAttendanceOutTimeStore | auth+session+menu(legacy) | self | - | - | legacy Blade punch in/out; routes/hrms.php:144-150 says OPEN, employees punch; no React caller |

Not part of the rule (listed so nothing is lost):

- **unmapped** (6): POST `get-employees-list`; POST `hrms-general-setting/store`; POST `hrms-in-time/store`; POST `hrms-out-time/store`; POST `hrms/update_user_att`; POST `show-hrms-attendance-report`  Reason(s): legacy Blade attendance writer; auth/session/menu only (no role gate); no React caller; legacy Blade report and lookups (POST used as a read); no React caller; legacy Blade shift and general settings; hrit.role:admin,hr,executive,auditor; no React caller

### Self-service routes (must NOT be blocked by this screen's matrix)

- `POST api/attendance/office-hours-requests` - propose own week; no employee id accepted
- `DELETE api/attendance/office-hours-requests/{}` - own pending row only
- `POST api/attendance/punch-in` - subject is ALWAYS the caller (punchSubject); a different employee id = 403
- `POST api/attendance/punch-out` - subject is ALWAYS the caller (punchSubject); a different employee id = 403
- `POST api/attendance/regularisations` - always raised for the caller
- `DELETE api/attendance/regularisations/{}` - withdraw own request
- `POST hrms-attendance-in-time/store` - legacy Blade punch in/out; routes/hrms.php:144-150 says OPEN, employees punch; no React caller
- `POST hrms-attendance-out-time/store` - legacy Blade punch in/out; routes/hrms.php:144-150 says OPEN, employees punch; no React caller
- Evidence: punch-in, punch-out: punchSubject (AttendanceTrackingApiController.php:45-58) [verified]. regularisations POST/DELETE and office-hours-requests POST/DELETE: 'always raised for the caller' / 'scoped to the caller's own pending row' (services/hrms/index.ts:850, routes/api.php:1296-1312) [verified].

### POST semantics (`post_as` = mixed)

POST is create for punch-in/out (a punch is a new event), regularisations and office-hours-requests, and an ACTION for .../decision. admin/corrections and admin/schedules(/apply) are edits written with POST. admin/schedules/preview is a dry run sent as POST (view). DELETE is a withdrawal of one's own pending request. There is no PUT.

### Evidence

- [verified] hp_erp routes/api.php:1199-1330: 'Self service - my attendance calendar and punches' (punch-in, punch-out, regularisations) stay open; profile:admin,hr,executive,auditor for reports; profile:admin,hr for the HR attendance desk (admin/*); office-hours-requests have NO route gate on purpose (comment :1296-1330); self-service comment at :1200 and :1242.
- [verified] hp_erp AttendanceRegularisationApiController.php:70,247 (decision needs approve_leave) and EmployeeScheduleRequestController.php:44-53,623 (office-hours decision needs admin/hr AND approve_leave).
- [verified] hp_erp AttendanceTrackingApiController.php:45-58 punchSubject: 'You may only record your own attendance' (403).
- [verified] g2gv0 hooks/content-map-m5.ts:77,80,85 bind 100, 433, 434; services/hrms/index.ts:819-828 punch, :843-877 regularisations, :923 corrections, :986-1030 office hours, :1046-1103 schedules.
- [verified] g2gv0 callers: components/.../attendance-tracking/components/regularisation-drawer.tsx:130,168 (self) and regularisation-queue.tsx:69 (approver) both on screen 100; hooks/use-attendance.ts:290-292 (punch); hooks/use-attendance-admin.ts:316,356, use-department-schedules.ts:91, use-office-hours-requests.ts:82 -> manage-employee-attendance/{month-grid,office-hours,office-hours-proposals}.tsx (433); hooks/use-my-office-hours.ts:105,129 -> my-office-hours/page.tsx (434).

### Caveats

- api/shifts (Shift Master) belongs to the org-structure rule; api/shifts/assign belongs to the Employee Directory. Neither is an attendance write.
- hrms/update_user_att (legacy) rewrites attendance with auth/session/menu only and no React caller: an ungated route, not a mapping problem.

## 7. `documents` - Documents

**Confidence: low.** Do not enforce the matrix on these routes. They are owner-ACL by design (the controller 404s on 'not yours'), and the same endpoints are called from four different places (Document Library, My Department Documents, Department > Documents tab, Settings profile documents), so a screen right cannot be attached to the URL. Only two sub-families have a clear screen, and they are mapped under other rules: api/employees-management/{id}/documents* (employee-directory) and api/departments-management/{id}/documents* (org-structure, screen 13).

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 418 | 0 (hidden) | Document Library | `/documents` | related (hidden alias or read-only sibling) |
| 419 | 1 | My Department Documents | `/module/organizational-management/organization-setup/my-department-documents` | related (hidden alias or read-only sibling) |

### Write routes (current middleware, count, matrix action)

29 write routes in this rule: 0 gated, 0 approver, 0 read-via-POST, 19 self-service, 0 public, 10 unmapped, 0 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| POST | `api/account/documents` | DocumentLibraryController@store | api.token | self | - | - | shared by Document Library, My Department Documents, Department Documents tab and the Settings profile-documents block (components/settings/sections/profile-documents-block.tsx); owner ACL in the controller |
| PUT/PATCH | `api/account/documents/{}` | DocumentLibraryController@update | api.token | self | - | - | owner (or share-editor) only |
| DELETE | `api/account/documents/{}` | DocumentLibraryController@destroy | api.token | self | - | - | owner (or share-editor) only |
| POST | `api/account/documents/{}/duplicate` | DocumentLibraryController@duplicate | api.token | self | - | - | owner or ACL in the controller |
| POST | `api/account/documents/{}/restore` | DocumentLibraryController@restore | api.token | self | - | - | owner or ACL in the controller |
| POST | `api/account/documents/{}/shares` | DocumentShareController@store | api.token | self | - | - | owner or ACL in the controller |
| DELETE | `api/account/documents/{}/shares/{}` | DocumentShareController@destroy | api.token | self | - | - | owner or ACL in the controller |
| POST | `api/account/documents/{}/versions` | DocumentLibraryController@uploadVersion | api.token | self | - | - | owner or ACL in the controller |
| POST | `api/account/documents/{}/versions/{}/restore` | DocumentLibraryController@restoreVersion | api.token | self | - | - | owner or ACL in the controller |
| POST | `api/account/documents/folders/{}/shares` | DocumentFolderShareController@store | api.token | self | - | - | owner or ACL in the controller |
| DELETE | `api/account/documents/folders/{}/shares/{}` | DocumentFolderShareController@destroy | api.token | self | - | - | owner or ACL in the controller |
| POST | `api/documents/folders` | DocumentFolderController@store | api.token | self | - | - | folder ACL in the controller |
| PATCH | `api/documents/folders/{}` | DocumentFolderController@update | api.token | self | - | - | folder ACL in the controller |
| DELETE | `api/documents/folders/{}` | DocumentFolderController@destroy | api.token | self | - | - | folder ACL in the controller |
| POST | `api/documents/folders/{}/duplicate` | DocumentFolderController@duplicate | api.token | self | - | - | folder ACL in the controller |
| POST | `api/documents/folders/{}/move` | DocumentFolderController@move | api.token | self | - | - | folder ACL in the controller |
| POST | `api/documents/folders/resolve-path` | DocumentFolderController@resolvePath | api.token | self | - | - | folder ACL in the controller |
| POST | `api/documents/{}/star` | DocumentStarController@star | api.token | self | - | - | personal star |
| DELETE | `api/documents/{}/star` | DocumentStarController@unstar | api.token | self | - | - | personal star |

Not part of the rule (listed so nothing is lost):

- **unmapped** (10): POST `api/v1/documents`; PATCH `api/v1/documents/{}`; DELETE `api/v1/documents/{}`; POST `api/v1/documents/{}/confirm`; POST `api/v1/documents/{}/tags`; POST `api/v1/documents/{}/versions`; POST `api/v1/documents/{}/versions/{}/restore`; POST `api/v1/search/parse`; DELETE `api/v1/trash/documents/{}`; POST `api/v1/trash/documents/{}/restore`  Reason(s): IDMS API behind /documents_new: no menu row; IDMS API behind /documents_new: no menu row and no inbound link; IDMS search parser behind /documents_new: no menu row

### Self-service routes (must NOT be blocked by this screen's matrix)

- `POST api/account/documents` - shared by Document Library, My Department Documents, Department Documents tab and the Settings profile-documents block (components/settings/sections/profile-documents-block.tsx); owner ACL in the controller
- `POST api/account/documents/folders/{}/shares` - owner or ACL in the controller
- `DELETE api/account/documents/folders/{}/shares/{}` - owner or ACL in the controller
- `PUT/PATCH api/account/documents/{}` - owner (or share-editor) only
- `DELETE api/account/documents/{}` - owner (or share-editor) only
- `POST api/account/documents/{}/duplicate` - owner or ACL in the controller
- `POST api/account/documents/{}/restore` - owner or ACL in the controller
- `POST api/account/documents/{}/shares` - owner or ACL in the controller
- `DELETE api/account/documents/{}/shares/{}` - owner or ACL in the controller
- `POST api/account/documents/{}/versions` - owner or ACL in the controller
- `POST api/account/documents/{}/versions/{}/restore` - owner or ACL in the controller
- `POST api/documents/folders` - folder ACL in the controller
- `POST api/documents/folders/resolve-path` - folder ACL in the controller
- `PATCH api/documents/folders/{}` - folder ACL in the controller
- `DELETE api/documents/folders/{}` - folder ACL in the controller
- `POST api/documents/folders/{}/duplicate` - folder ACL in the controller
- `POST api/documents/folders/{}/move` - folder ACL in the controller
- `POST api/documents/{}/star` - personal star
- `DELETE api/documents/{}/star` - personal star
- Evidence: Everything under api/account/documents, api/documents/folders and api/documents/{id}/star is the caller's own files or ACL-shared ones (owner / share-editor checks inside the controllers) [verified for DocumentLibraryController; folder and share controllers not read].

### POST semantics (`post_as` = mixed)

Mixed. POST creates (upload, folder, share) and also ACTS (duplicate, restore, move, star, versions/restore); updates are PUT|PATCH (account/documents/{id}, documents/folders/{id}); deletes are DELETE. Moves are POST .../move. The IDMS API adds POST .../confirm and .../tags.

### Evidence

- [verified] g2gv0 components/domain/documents/my-department-documents.tsx:263-432 and department-documents-tab.tsx:295-483 call the same accountService.uploadDocument / createFolder / deleteFolder / moveFolder as document-library-view.tsx:598-950; hooks/content-map-m1.ts:34 binds menu 419 (My Department Documents).
- [verified] g2gv0 app/documents/page.tsx renders DocumentLibraryView; menu 418 (/documents) is status 0 (hidden) and has no content-map entry (it is a Next route, not a /module/ screen).
- [verified] hp_erp app/Http/Controllers/Documents/DocumentLibraryController.php:733-745 (destroy where owner_id = caller), :772-784 (restore), :876-935 (versions) - owner scoped; :1360 comment: 404 for both 'no such document' and 'not yours'.
- [verified] g2gv0 app/documents_new/_lib/idms-api.ts:183,221,334 calls api/v1/documents*; grep finds no menu row for /documents_new and no inbound link to it.

### Caveats

- api/v1/documents* (7 writes), api/v1/trash/documents* (2) and api/v1/search/parse (1) serve /documents_new, a page with no menu row. A rule is impossible until the page has a row.
- Other 'documents' routes belong to their own modules and are mapped there: api/onboarding/*/documents (onboarding), api/offboarding/cases/*/documents (offboarding), api/department-sops/{id}/document (department-governance), api/competency/*/documents and api/crm/*/documents (skipped).

## 8. `department-governance` - Department processes, SOPs, policies, rules

**Confidence: high.** High for processes, SOPs, policies and rules: they are tabs of one screen (Department Management, 13). Medium for the process-run actions: claim and complete are assignee actions, and start/cancel/skip have no role check at all.

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 13 | 1 | Department Management | `/module/organizational-management/organization-setup/department-management` | write |

### Write routes (current middleware, count, matrix action)

25 write routes in this rule: 23 gated, 0 approver, 0 read-via-POST, 2 self-service, 0 public, 0 unmapped, 0 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| POST | `api/department-policies` | DepartmentPolicyController@store | none | gated | 13 | add | Process tab > Policies and Rules |
| PUT | `api/department-policies/{}` | DepartmentPolicyController@update | none | gated | 13 | edit |  |
| DELETE | `api/department-policies/{}` | DepartmentPolicyController@destroy | none | gated | 13 | delete |  |
| POST | `api/department-process-runs/{}/cancel` | DepartmentProcessRunController@cancel | none | gated | 13 | edit | the controller has no role check |
| POST | `api/department-process-runs/{}/steps/{}/claim` | DepartmentProcessRunController@claimStep | none | self | 13 | edit | only the assignee (or a role-matched claimer) may act |
| POST | `api/department-process-runs/{}/steps/{}/complete` | DepartmentProcessRunController@completeStep | none | self | 13 | edit | only the assignee (or a role-matched claimer) may act |
| POST | `api/department-process-runs/{}/steps/{}/skip` | DepartmentProcessRunController@skipStep | none | gated | 13 | edit | the controller has no role check |
| POST | `api/department-processes` | DepartmentProcessController@store | none | gated | 13 | add | Process tab > Processes |
| PUT | `api/department-processes/{}` | DepartmentProcessController@update | none | gated | 13 | edit |  |
| DELETE | `api/department-processes/{}` | DepartmentProcessController@destroy | none | gated | 13 | delete |  |
| PUT | `api/department-processes/{}/canvas` | DepartmentProcessController@updateCanvas | none | gated | 13 | edit |  |
| POST | `api/department-processes/{}/duplicate` | DepartmentProcessController@duplicate | none | gated | 13 | add |  |
| POST | `api/department-processes/{}/history/{}/restore` | DepartmentProcessController@restoreVersion | none | gated | 13 | edit |  |
| POST | `api/department-processes/{}/publish` | DepartmentProcessController@publish | none | gated | 13 | edit |  |
| POST | `api/department-processes/{}/runs` | DepartmentProcessRunController@start | none | gated | 13 | edit | start a run; the controller has no role check |
| POST | `api/department-processes/{}/tasks/publish` | DepartmentProcessController@publishTasks | none | gated | 13 | edit |  |
| POST | `api/department-processes/convert-source` | DepartmentProcessController@convertSource | none | gated | 13 | add |  |
| POST | `api/department-rules` | DepartmentRuleController@store | none | gated | 13 | add | Process tab > Policies and Rules |
| PUT | `api/department-rules/{}` | DepartmentRuleController@update | none | gated | 13 | edit |  |
| DELETE | `api/department-rules/{}` | DepartmentRuleController@destroy | none | gated | 13 | delete |  |
| POST | `api/department-sops` | DepartmentSopController@store | none | gated | 13 | add | Process tab > SOPs |
| POST | `api/department-sops/{}` | DepartmentSopController@update | none | gated | 13 | edit | POST /{id} is the multipart update (the FE sends _method=PUT) |
| PUT | `api/department-sops/{}` | DepartmentSopController@update | none | gated | 13 | edit | POST /{id} is the multipart update (the FE sends _method=PUT) |
| DELETE | `api/department-sops/{}` | DepartmentSopController@destroy | none | gated | 13 | delete |  |
| DELETE | `api/department-sops/{}/document` | DepartmentSopController@removeDocument | none | gated | 13 | edit | removes the attached file; no FE caller found |

### Self-service routes (must NOT be blocked by this screen's matrix)

- `POST api/department-process-runs/{}/steps/{}/claim` - only the assignee (or a role-matched claimer) may act
- `POST api/department-process-runs/{}/steps/{}/complete` - only the assignee (or a role-matched claimer) may act
- Evidence: claim and complete of a process step: only the assignee (or, for a role-typed step, a caller whose role matches) may act - a 403 otherwise [verified DepartmentProcessRunController.php:290-300,357-363]. These are the only self-service-shaped routes in this family; tagged self.

### POST semantics (`post_as` = mixed)

REST except: POST api/department-sops/{id} is the UPDATE (multipart upload cannot use a real PUT; the FE sends POST with _method=PUT, services/organization/index.ts:1067-1074), so both POST and PUT on {id} are edit. Process lifecycle verbs are POST actions (publish, duplicate, runs, history/{v}/restore, tasks/publish, convert-source). Run steps are POST actions (claim, complete, skip, cancel).

### Evidence

- [verified] g2gv0 components/domain/organization/department-management/process-tab.tsx:11-60: sub-sections Processes, SOPs, Policies, Rules of the department drawer; department-detail-page.tsx:79-84 tabs overview, employees, jobroles, process, org-signals, documents; hooks/content-map-m1.ts:31 binds DEPT_MANAGEMENT_ACCESS_LINK to DepartmentList.
- [verified] g2gv0 services/organization/index.ts:1048-1126 (SOP, policy, rule CRUD), :1139-1228 (processes), :1255-1291 (runs); no caller of department-process APIs outside components/domain/organization/department-management (grep).
- [verified] hp_erp routes/api.php:2029-2092 (department-sops, -policies, -rules, -processes, -process-runs groups: no middleware); DepartmentProcessRunController.php:290-300 (claim: 'Your role does not match who this step is for'), :357-363 (complete: 'This step is assigned to somebody else').

### Caveats

- None of these 25 writes has route middleware: today only the React tab hides the buttons (components pass canManage). This is the largest ungated write family among the candidates; a shadow rule on screen 13 will show exactly who edits department content.
- The department-creation wizard (department-create-wizard.tsx:601-603) mounts the same SOP/policy/rule tabs with canManage always true: the same endpoints are called from the create flow, still screen 13.

## 9. `recruitment` - Recruitment (Talent Acquisition)

**Confidence: high.** Screen 47 is one component with six tabs (requisitions, job-openings, candidates, interviews, offers, signals) and services/talent/recruitment.ts is its only caller. Medium for requisition decision (approval chain) and for the hiring-team panel, which lives on screen 178.

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 47 | 1 | Recruitment | `/module/talent-management/recruitment` | write |
| 178 | 1 | Administration | `/module/talent-management/administration` | write |

### Write routes (current middleware, count, matrix action)

39 write routes in this rule: 30 gated, 1 approver, 4 read-via-POST, 0 self-service, 4 public, 0 unmapped, 0 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| DELETE | `api/interview-panel/delete/{}` | talent_interviewpanelController@destroy | profile:admin,hr,recruiter | gated | 47 | delete | verb in the URI |
| POST | `api/interview-panel/store` | talent_interviewpanelController@storeinterviewer | profile:admin,hr,recruiter | gated | 47 | add | verb in the URI |
| PUT | `api/interview-panel/update/{}` | talent_interviewpanelController@update | profile:admin,hr,recruiter | gated | 47 | edit | verb in the URI |
| POST | `api/interview-schedules` | talent_interviewschedulescontroller@store | profile:admin,hr,recruiter | gated | 47 | add |  |
| PUT | `api/interview-schedules` | talent_interviewschedulescontroller@customUpdate | profile:admin,hr,recruiter | gated | 47 | edit | customUpdate, id in body |
| PUT/PATCH | `api/interview-schedules/{}` | talent_interviewschedulescontroller@update | profile:admin,hr,recruiter | gated | 47 | edit |  |
| DELETE | `api/interview-schedules/{}` | talent_interviewschedulescontroller@destroy | profile:admin,hr,recruiter | gated | 47 | delete |  |
| POST | `api/interviews/{}/decision` | InterviewController@recordDecision | profile:admin,hr,recruiter | gated | 47 | edit | record an interview outcome |
| POST | `api/job-applications` | talent_jobapplicationcontroller@store | profile:admin,hr,recruiter | gated | 47 | add | staff adds a candidate |
| POST | `api/job-applications/{}/status` | talent_jobapplicationcontroller@updateStatus | profile:admin,hr,recruiter | gated | 47 | edit | no FE caller found |
| PUT/PATCH | `api/job-applications/{}` | talent_jobapplicationcontroller@update | profile:admin,hr,recruiter | gated | 47 | edit |  |
| DELETE | `api/job-applications/{}` | talent_jobapplicationcontroller@destroy | profile:admin,hr,recruiter | gated | 47 | delete |  |
| POST | `api/job-postings` | talent_jobpostingcontroller@store | anyaccess:admin+hr,recruitment@view | gated | 47 | add | today anyaccess:admin+hr,recruitment@view |
| POST | `api/job-postings/{}/decision` | talent_jobpostingcontroller@decideRequisition | none | approver | 47 | edit | requisition approval step (RequisitionApprovalWorkflow); no route middleware |
| PUT/PATCH | `api/job-postings/{}` | talent_jobpostingcontroller@update | anyaccess:admin+hr,recruitment@view | gated | 47 | edit | today anyaccess:admin+hr,recruitment@view |
| DELETE | `api/job-postings/{}` | talent_jobpostingcontroller@destroy | anyaccess:admin+hr,recruitment@view | gated | 47 | delete | today anyaccess:admin+hr,recruitment@view |
| POST | `api/talent-acquisition/dropoff` | CandidateDropoffController@getDropoff | none | read_post | 47 | view | analytics queries sent as POST |
| POST | `api/talent-acquisition/funnel` | CandidateDropoffController@getFunnelData | none | read_post | 47 | view | analytics queries sent as POST |
| POST | `api/talent-acquisition/kpis` | TalentAcquisitionController@getKpis | api.token | read_post | 47 | view | analytics queries sent as POST |
| POST | `api/talent-acquisition/requisitions` | CandidateDropoffController@getRequisitions | none | read_post | 47 | view | analytics queries sent as POST |
| POST | `api/talent-offers` | TalentOfferController@store | profile:admin,hr,recruiter | gated | 47 | add |  |
| POST | `api/talent-offers/{}/accept` | TalentOfferController@accept | profile:admin,hr,recruiter | gated | 47 | edit | offer lifecycle actions |
| POST | `api/talent-offers/{}/candidate-link` | TalentOfferController@candidateLink | profile:admin,hr,recruiter | gated | 47 | edit | offer lifecycle actions |
| POST | `api/talent-offers/{}/decision` | TalentOfferController@decideOffer | profile:admin,hr,recruiter | gated | 47 | edit | offer lifecycle actions |
| POST | `api/talent-offers/{}/reject` | TalentOfferController@reject | profile:admin,hr,recruiter | gated | 47 | edit | offer lifecycle actions |
| POST | `api/talent-screening-results` | talent_screening_results_controller@store | profile:admin,hr,recruiter | gated | 47 | add |  |
| POST | `api/talent/applications/{}/assessment/invite` | TalentAssessmentController@invite | profile:admin,hr,recruiter | gated | 47 | edit |  |
| POST | `api/talent/assessment/blueprints` | TalentAssessmentController@storeBlueprint | profile:admin,hr,recruiter | gated | 47 | add |  |
| DELETE | `api/talent/assessment/blueprints/{}` | TalentAssessmentController@destroyBlueprint | profile:admin,hr,recruiter | gated | 47 | delete |  |
| POST | `api/talent/hiring-team` | HiringTeamController@store | profile:admin,hr | gated | 178 | add | Talent Administration > Hiring team panel (profile:admin,hr) |
| PUT | `api/talent/hiring-team/{}` | HiringTeamController@update | profile:admin,hr | gated | 178 | edit |  |
| DELETE | `api/talent/hiring-team/{}` | HiringTeamController@destroy | profile:admin,hr | gated | 178 | delete |  |
| POST | `api/talent/resume-screenings` | ResumeScreeningController@store | profile:admin,hr,recruiter | gated | 47 | add |  |
| PUT | `api/talent/resume-screenings/{}` | ResumeScreeningController@update | profile:admin,hr,recruiter | gated | 47 | edit | no FE caller found |
| DELETE | `api/talent/resume-screenings/{}` | ResumeScreeningController@destroy | profile:admin,hr,recruiter | gated | 47 | delete | no FE caller found |

Not part of the rule (listed so nothing is lost):

- **public** (4): POST `api/candidate-assessment/{}/answer`; POST `api/candidate-assessment/{}/submit`; POST `api/careers/{}/postings/{}/apply`; POST `api/offer-response/{}`  Reason(s): candidate token link; throttle only; public careers page; throttle only

### Self-service routes (must NOT be blocked by this screen's matrix)

- none among the mapped prefixes.
- Evidence: No staff self-service. Three external, unauthenticated-by-design routes sit in the same prefixes and must never be matrix-gated: api/careers/{slug}/postings/{id}/apply, api/candidate-assessment/{token}/answer|submit, api/offer-response/{token} (throttle only; the candidate is not a user) [verified route list].

### POST semantics (`post_as` = mixed)

Mixed. REST for job-postings, job-applications, interview-schedules (POST create, PUT|PATCH update, DELETE). interview-panel puts the verb in the URI (POST /store, PUT /update/{id}, DELETE /delete/{id}). Offers and interviews are POST ACTIONS (accept, reject, decision, candidate-link). api/talent-acquisition/{kpis,dropoff,funnel,requisitions} are analytics reads sent as POST = view. PUT api/interview-schedules with no id is customUpdate (id in the body).

### Evidence

- [verified] g2gv0 hooks/content-map-m3.ts:46 binds menu 47 to RecruitmentCenter; components/domain/talent/recruitment/recruitment-center.tsx:123,135 tabs requisitions, job-openings, candidates, interviews, offers, signals.
- [verified] g2gv0 services/talent/recruitment.ts:50-75 postings, :103-117 applications, :135-138 interviews, :145-191 offers, :210 screening, :221-227 panel, :256 interview decision, :262-281 analytics, :275 requisition decision, :314-374 assessments.
- [verified] g2gv0 components/domain/talent/administration/admin-center.tsx:44,662 mounts HiringTeamPanel (services/talent/hiring-team.ts:134-156); hooks/content-map-m3.ts:52 binds menu 178.
- [verified] hp_erp routes/api.php:332-482: profile:admin,hr,recruiter on applications, interviews, offers, screening; job-postings use anyaccess:admin+hr,/module/talent-management/recruitment@view; job-postings/{id}/decision has no middleware (:364).

### Caveats

- recruiter is a separate role: three role gates (admin,hr,recruiter) are wider than admin,hr. A matrix that gives recruiters rights only on 47 will fit; the hiring-team panel (178, admin,hr only) is a different screen.
- job-postings writes already pass for anyone with VIEW on 47 (anyaccess ...@view); a shadow rule at add/edit/delete shows who that is.

## 10. `onboarding` - Onboarding (Talent)

**Confidence: high.** Every staff write is profile:admin,hr and called only from OnboardingCenter (services/talent/onboarding.ts); one screen, no ambiguity. Only the two next-steps routes are not part of it.

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 48 | 1 | Onboarding | `/module/talent-management/onboarding` | write |

### Write routes (current middleware, count, matrix action)

28 write routes in this rule: 26 gated, 0 approver, 0 read-via-POST, 2 self-service, 0 public, 0 unmapped, 0 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| POST | `api/onboarding/assets/{}/return` | OnboardingWorkstreamController@returnAsset | profile:admin,hr | gated | 48 | edit |  |
| PUT/POST | `api/onboarding/documents/{}` | OnboardingDocumentController@update | profile:admin,hr | gated | 48 | edit | route is PUT/POST: POST exists for the multipart update |
| DELETE | `api/onboarding/documents/{}` | OnboardingDocumentController@destroy | profile:admin,hr | gated | 48 | delete |  |
| POST | `api/onboarding/journeys` | OnboardingJourneyController@store | profile:admin,hr | gated | 48 | add | profile:admin,hr |
| PUT | `api/onboarding/journeys/{}` | OnboardingJourneyController@update | profile:admin,hr | gated | 48 | edit |  |
| DELETE | `api/onboarding/journeys/{}` | OnboardingJourneyController@destroy | profile:admin,hr | gated | 48 | delete |  |
| POST | `api/onboarding/journeys/{}/acknowledge-policy` | OnboardingWorkstreamController@acknowledgePolicy | profile:admin,hr | gated | 48 | edit |  |
| POST | `api/onboarding/journeys/{}/assets` | OnboardingWorkstreamController@storeAsset | profile:admin,hr | gated | 48 | add |  |
| POST | `api/onboarding/journeys/{}/benefits` | OnboardingWorkstreamController@storeBenefit | profile:admin,hr | gated | 48 | add |  |
| POST | `api/onboarding/journeys/{}/documents` | OnboardingDocumentController@store | profile:admin,hr | gated | 48 | add |  |
| POST | `api/onboarding/journeys/{}/notes` | OnboardingNoteController@store | profile:admin,hr | gated | 48 | add |  |
| PUT | `api/onboarding/journeys/{}/payroll` | OnboardingWorkstreamController@savePayroll | profile:admin,hr | gated | 48 | edit | payroll block of an onboarding journey (not the Payroll screens) |
| POST | `api/onboarding/journeys/from-offer/{}` | OnboardingJourneyController@storeFromOffer | profile:admin,hr | gated | 48 | add |  |
| POST | `api/onboarding/next-steps/dismiss` | NextStepsController@dismiss | api.token | self | - | - | per-user 'what should I do next' guidance widget, role read from the token (services/onboarding/next-steps.ts:4-19,58,64); not part of the Onboarding hub |
| POST | `api/onboarding/next-steps/restore` | NextStepsController@restore | api.token | self | - | - | per-user 'what should I do next' guidance widget, role read from the token (services/onboarding/next-steps.ts:4-19,58,64); not part of the Onboarding hub |
| PUT | `api/onboarding/notes/{}` | OnboardingNoteController@update | profile:admin,hr | gated | 48 | edit |  |
| DELETE | `api/onboarding/notes/{}` | OnboardingNoteController@destroy | profile:admin,hr | gated | 48 | delete |  |
| PUT | `api/onboarding/probation/{}` | OnboardingProbationController@update | profile:admin,hr | gated | 48 | edit |  |
| POST | `api/onboarding/probation/{}/confirm` | OnboardingProbationController@confirm | profile:admin,hr | gated | 48 | edit | no FE caller found |
| POST | `api/onboarding/probation/{}/extend` | OnboardingProbationController@extend | profile:admin,hr | gated | 48 | edit | no FE caller found |
| POST | `api/onboarding/probation/{}/terminate` | OnboardingProbationController@terminate | profile:admin,hr | gated | 48 | edit | no FE caller found |
| PUT | `api/onboarding/stages/{}` | OnboardingJourneyController@updateStage | profile:admin,hr | gated | 48 | edit |  |
| POST | `api/onboarding/stages/{}/complete` | OnboardingJourneyController@completeStage | profile:admin,hr | gated | 48 | edit |  |
| POST | `api/onboarding/tasks` | OnboardingTaskController@store | profile:admin,hr | gated | 48 | add |  |
| PUT | `api/onboarding/tasks/{}` | OnboardingTaskController@update | profile:admin,hr | gated | 48 | edit |  |
| DELETE | `api/onboarding/tasks/{}` | OnboardingTaskController@destroy | profile:admin,hr | gated | 48 | delete |  |
| POST | `api/onboarding/tasks/{}/complete` | OnboardingTaskController@complete | profile:admin,hr | gated | 48 | edit |  |
| POST | `api/onboarding/tasks/bulk` | OnboardingTaskController@bulk | profile:admin,hr | gated | 48 | add |  |

### Self-service routes (must NOT be blocked by this screen's matrix)

- `POST api/onboarding/next-steps/dismiss` - per-user 'what should I do next' guidance widget, role read from the token (services/onboarding/next-steps.ts:4-19,58,64); not part of the Onboarding hub
- `POST api/onboarding/next-steps/restore` - per-user 'what should I do next' guidance widget, role read from the token (services/onboarding/next-steps.ts:4-19,58,64); not part of the Onboarding hub
- Evidence: api/onboarding/next-steps/dismiss and restore: the signed-in person's own guidance state (the server reads the role from the token); never matrix-gate [verified route middleware, service header comment and caller].

### POST semantics (`post_as` = mixed)

REST (POST create, PUT update, DELETE delete) plus POST ACTIONS (complete, acknowledge-policy, confirm, extend, terminate, return, from-offer). PUT|POST api/onboarding/documents/{id} accepts both verbs (POST for multipart): both are edit. PUT api/onboarding/journeys/{id}/payroll saves the journey's payroll block.

### Evidence

- [verified] g2gv0 hooks/content-map-m3.ts:47 binds menu 48 to OnboardingCenter; services/talent/onboarding.ts:557-776 are the only callers of api/onboarding/* writes.
- [verified] g2gv0 services/onboarding/next-steps.ts:58,64 call next-steps/dismiss and restore; both routes are api.token only (a guidance widget for the signed-in person).

### Caveats

- Menu 48 is the whole Onboarding hub; rows 169, 179, 180 (Talent Onboarding, Employee Onboarding) are hidden legacy rows with no React page.

## 11. `org-structure` - Organisation structure (profile, departments, shifts, centers)

**Confidence: high.** Four screens, each bound by content map to a component that calls exactly these services. Medium for departments-management/{id}/employees (shared with Employee Directory by the existing gate) and for merge (no middleware).

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 12 | 1 | Organization Profile | `/module/organizational-management/organization-setup/organization-profile` | write |
| 13 | 1 | Department Management | `/module/organizational-management/organization-setup/department-management` | write |
| 489 | 1 | Shift Master | `/module/organizational-management/organization-setup/shift-master` | write |
| 502 | 1 | Centers | `/module/organizational-management/organization-setup/centers` | write |

### Write routes (current middleware, count, matrix action)

89 write routes in this rule: 20 gated, 0 approver, 0 read-via-POST, 0 self-service, 0 public, 50 unmapped, 19 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| POST | `api/departments-management` | DepartmentManagementController@store | anyaccess:admin+hr,department-management@view | gated | 13 | add | today anyaccess:admin+hr,department-management@view |
| PUT/PATCH | `api/departments-management/{}` | DepartmentManagementController@update | anyaccess:admin+hr,department-management@view | gated | 13 | edit |  |
| DELETE | `api/departments-management/{}` | DepartmentManagementController@destroy | anyaccess:admin+hr,department-management@view | gated | 13 | delete |  |
| POST | `api/departments-management/{}/documents` | DocumentLibraryController@storeForDepartment | profile:admin,hr | gated | 13 | edit | Department > Documents tab (profile:admin,hr) |
| POST | `api/departments-management/{}/documents/folders` | DocumentFolderController@storeForDepartment | profile:admin,hr | gated | 13 | edit | Department > Documents tab (profile:admin,hr) |
| POST | `api/departments-management/{}/documents/folders/resolve-path` | DocumentFolderController@resolvePathForDepartment | profile:admin,hr | gated | 13 | edit | Department > Documents tab (profile:admin,hr) |
| POST | `api/departments-management/{}/duplicate` | DepartmentManagementController@duplicate | anyaccess:admin+hr,department-management@view | gated | 13 | add |  |
| POST | `api/departments-management/{}/employees` | DepartmentManagementController@assignEmployees | anyaccess:admin+hr,department-management@view,employee-directory@view | gated | 13 | edit | also reachable with employee-directory@view |
| DELETE | `api/departments-management/{}/employees` | DepartmentManagementController@unassignEmployees | anyaccess:admin+hr,department-management@view,employee-directory@view | gated | 13 | edit | also reachable with employee-directory@view |
| PATCH | `api/departments-management/{}/head` | DepartmentManagementController@setHead | anyaccess:admin+hr,department-management@view | gated | 13 | edit |  |
| POST | `api/departments-management/{}/merge` | DepartmentManagementController@merge | none | gated | 13 | edit | merge has NO route middleware |
| PATCH | `api/departments-management/{}/parent` | DepartmentManagementController@setParent | anyaccess:admin+hr,department-management@view | gated | 13 | edit |  |
| POST | `api/departments-management/reorder` | DepartmentManagementController@reorder | anyaccess:admin+hr,department-management@view | gated | 13 | edit | merge has NO route middleware |
| POST | `api/org-locations` | OrgLocationController@store | api.token, profile:admin,hr | gated | 502 | add | Centers |
| PUT | `api/org-locations/{}` | OrgLocationController@update | api.token, profile:admin,hr | gated | 502 | edit |  |
| DELETE | `api/org-locations/{}` | OrgLocationController@destroy | api.token, profile:admin,hr | gated | 502 | delete |  |
| POST | `api/organization/profile` | OrganizationProfileController@save | profile:admin,hr | gated | 12 | edit | save the organisation profile (one POST for the whole form) |
| POST | `api/shifts` | ShiftController@store | api.token, profile:admin,hr | gated | 489 | add | Shift Master |
| PUT | `api/shifts/{}` | ShiftController@update | api.token, profile:admin,hr | gated | 489 | edit |  |
| DELETE | `api/shifts/{}` | ShiftController@destroy | api.token, profile:admin,hr | gated | 489 | delete |  |

Not part of the rule (listed so nothing is lost):

- **other_screen** (19): POST `api/organization/delivery/profiles`; PUT `api/organization/delivery/profiles/{}`; DELETE `api/organization/delivery/profiles/{}`; POST `api/organization/delivery/profiles/{}/test`; POST `api/organization/delivery/sms`; DELETE `api/organization/delivery/sms`; PUT `api/organization/delivery/sms/status`; POST `api/organization/delivery/sms/test`; POST `api/organization/delivery/whatsapp`; DELETE `api/organization/delivery/whatsapp`; PUT `api/organization/delivery/whatsapp/status`; POST `api/organization/delivery/whatsapp/test`; POST `api/organization/modules`; PUT `api/organization/roles/{}`; PUT `api/organization/settings`; POST `api/organization/setup/roles`; POST `settings/organization_data`; PUT/PATCH `settings/organization_data/{}`; DELETE `settings/organization_data/{}`  Reason(s): Settings page sections (no menu row); admin-only already; legacy Blade organisation data; hrit.role:admin already; no React caller
- **unmapped** (50): POST `api/job-role-tasks`; PUT/PATCH `api/job-role-tasks/{}`; DELETE `api/job-role-tasks/{}`; POST `api/jobrole-skill/store`; POST `api/jobroletexonomies`; PUT/PATCH `api/jobroletexonomies/{}`; DELETE `api/jobroletexonomies/{}`; POST `api/reporting-line/assign`; POST `api/reporting-line/bulk`; POST `api/reporting-line/department-head`; POST `api/skills`; PUT/PATCH `api/skills/{}`; DELETE `api/skills/{}`; POST `application`; PUT/PATCH `application/{}`; DELETE `application/{}`; DELETE `hrms-job-title/destroy/{}`; POST `hrms-job-title/store`; POST `hrms/add_department`; PUT/PATCH `hrms/add_department/{}`; DELETE `hrms/add_department/{}`; POST `jobrole`; PUT/PATCH `jobrole/{}`; DELETE `jobrole/{}`; POST `jobrole_library`; PUT/PATCH `jobrole_library/{}`; DELETE `jobrole_library/{}`; POST `knowledge_ability`; PUT/PATCH `knowledge_ability/{}`; DELETE `knowledge_ability/{}`; POST `level_of_responsibility`; PUT/PATCH `level_of_responsibility/{}`; DELETE `level_of_responsibility/{}`; POST `organization_dashboard`; PUT/PATCH `organization_dashboard/{}`; DELETE `organization_dashboard/{}`; POST `profeciency_level`; PUT/PATCH `profeciency_level/{}`; DELETE `profeciency_level/{}`; POST `school_setup/insert_data`; POST `school_setup/master_setup`; PUT/PATCH `school_setup/master_setup/{}`; DELETE `school_setup/master_setup/{}`; POST `school_setup/sub_std_map`; POST `school_setup/sub_std_map/store`; PUT/PATCH `school_setup/sub_std_map/{}`; DELETE `school_setup/sub_std_map/{}`; POST `skill_dashboard`; PUT/PATCH `skill_dashboard/{}`; DELETE `skill_dashboard/{}`  Reason(s): Capability library tables; no route middleware and no FE caller; competency domain is out of scope; Capability library; no route middleware and no FE caller; legacy Blade dashboards; no React caller; legacy Blade skill and job-role library (Capability domain); no React caller; legacy Blade; no React caller; legacy school-ERP Blade; no React caller; profile:admin,hr; no FE caller found

### Self-service routes (must NOT be blocked by this screen's matrix)

- none among the mapped prefixes.
- Evidence: None. All writes are admin,hr or admin; the legacy school-ERP and skill-library Blade resources have no React caller and are listed as unmapped, not as self-service.

### POST semantics (`post_as` = mixed)

REST on shifts, org-locations and departments-management (POST create, PUT|PATCH update, DELETE delete). Departments add POST ACTIONS (reorder, duplicate, merge, employees assign) and PATCH actions (head, parent); DELETE .../employees is a bulk unassign (the FE sends it as POST with _method=DELETE, services/organization/index.ts:1032-1036). POST api/organization/profile saves the whole form (edit). Legacy Blade routes are resource-style and unused by React.

### Evidence

- [verified] g2gv0 hooks/content-map-m1.ts:30 Organization Profile 12 (OrganizationProfileTabs -> organization-information.tsx:464,574 -> services/organization/index.ts:683 POST organization/profile), :31 Department Management 13 (DepartmentList), :32 Shift Master 489 (ShiftMaster -> services/organization/shifts.ts:61-84), :33 Centers 502 (CenterMaster -> services/organization/centers.ts:67-81).
- [verified] g2gv0 services/organization/index.ts:689-871 departments-management create/update/delete/duplicate/merge/head/parent/reorder, :1023-1033 employees assign/unassign, services/account/index.ts:775-802 department documents.
- [verified] hp_erp routes/api.php:1766-1830 (departments-management group with anyaccess), :1846 (shifts: api.token + profile:admin,hr on writes), :1861-1870 (org-locations: profile:admin,hr on writes).

### Caveats

- api/organization/{modules,settings,roles/{id},delivery/*,setup/roles} are Settings page sections with no menu row (admin or admin,hr already): other_screen, not part of this rule.
- api/departments-management/* already uses anyaccess:admin+hr,<dept screen>@view: anyone holding VIEW on screen 13 passes every write today (and employee-directory@view passes assign/unassign employees).

## 12. `disciplinary-compliance` - Disciplinary Library and Compliance Library

**Confidence: medium.** Disciplinary (207) is a single-purpose endpoint called only by DisciplinaryManagement: high on its own. Compliance (206) shares its URL with other forms and needs a formName condition: medium. Neither route has any role or rights gate today (auth/session/menu only).

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 206 | 1 | Compliance Library | `/module/organizational-management/compliance-and-discipline/compliance-library` | write |
| 207 | 1 | Disciplinary Library | `/module/organizational-management/compliance-and-discipline/disciplinary-library` | write |

### Write routes (current middleware, count, matrix action)

6 write routes in this rule: 6 gated, 0 approver, 0 read-via-POST, 0 self-service, 0 public, 0 unmapped, 0 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| POST | `settings/discliplinary_management` | discliplinaryManagementController@store | auth+session+menu(legacy) | gated | 207 | add | Disciplinary Library; auth/session/menu only today |
| PUT/PATCH | `settings/discliplinary_management/{}` | discliplinaryManagementController@update | auth+session+menu(legacy) | gated | 207 | edit |  |
| DELETE | `settings/discliplinary_management/{}` | discliplinaryManagementController@destroy | auth+session+menu(legacy) | gated | 207 | delete |  |
| POST | `settings/institute_detail` | instituteDetailController@store | auth+session+menu(legacy) | gated | 206 | add | ONLY when formName=complaince_library; the URI is shared with other forms |
| PUT/PATCH | `settings/institute_detail/{}` | instituteDetailController@update | auth+session+menu(legacy) | gated | 206 | edit | ONLY when formName=complaince_library |
| DELETE | `settings/institute_detail/{}` | instituteDetailController@destroy | auth+session+menu(legacy) | gated | 206 | delete | ONLY when formName=complaince_library |

### Self-service routes (must NOT be blocked by this screen's matrix)

- none among the mapped prefixes.
- Evidence: None identified. discliplinaryManagementController.php has no role check (store/update/destroy at :136,:279,:340 resolve the actor via g2gActorId); whether any employee may legitimately file a disciplinary record is a product decision, not visible in code.

### POST semantics (`post_as` = add)

REST: POST = create only, PUT|PATCH = update, DELETE = delete. The React app sends PUT as multipart PUT (putForm) for the compliance library and plain PUT for disciplinary records. BUT settings/institute_detail is a shared legacy endpoint: the body field formName selects the form (organization_details, addDepartment, addTask, complaince_library), so a URI-only rule would over-reach.

### Evidence

- [verified] g2gv0 hooks/content-map-m1.ts:37-38 binds COMPLIANCE_LIBRARY_ACCESS_LINK (206) to ComplianceLibraryManagement and DISCIPLINARY_LIBRARY_ACCESS_LINK (207) to DisciplinaryManagement.
- [verified] g2gv0 services/organization/index.ts:1296-1340 (compliance CRUD with formName=complaince_library; disciplinary CRUD); callers components/domain/hrms/compliance-discipline/compliance-library-management.tsx:184,227,249 and disciplinary-management.tsx:420,445; no other FE caller of settings/institute_detail.
- [verified] hp_erp app/Http/Controllers/settings/instituteDetailController.php:162,213 (store branches on formName: organization_details, addDepartment, addTask, complaince_library), :353-362 (update), :451-460 (destroy); routes/settings.php:9,59.

### Caveats

- The rule for 206 must test formName=complaince_library in the request (query or body) before applying; otherwise addDepartment and addTask writes would be attributed to the Compliance Library screen.

## 13. `report-builder` - Report Builder (shared engine)

**Confidence: low.** It is not an HR screen. The only mounts are CRM Reports (scope=crm) and Task Management Reports (scope=task_management), both out of this brief, and the writes are a user's own saved reports (owner or share-editor), so there is no admin screen right to attach.

### Screens (`menu_links`)

No menu row: the engine has no screen of its own (see the reason above).

### Write routes (current middleware, count, matrix action)

15 write routes in this rule: 0 gated, 0 approver, 0 read-via-POST, 0 self-service, 0 public, 15 unmapped, 0 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|

Not part of the rule (listed so nothing is lost):

- **unmapped** (15): POST `api/report-builder`; POST `api/report-builder/folders`; PUT `api/report-builder/folders/{}`; DELETE `api/report-builder/folders/{}`; POST `api/report-builder/preview`; PUT `api/report-builder/{}`; DELETE `api/report-builder/{}`; POST `api/report-builder/{}/drilldown`; POST `api/report-builder/{}/schedules`; PUT `api/report-builder/{}/schedules/{}`; DELETE `api/report-builder/{}/schedules/{}`; POST `api/report-builder/{}/send-email`; POST `api/report-builder/{}/send-mobile`; POST `api/report-builder/{}/shares`; DELETE `api/report-builder/{}/shares/{}`  Reason(s): shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports

### Self-service routes (must NOT be blocked by this screen's matrix)

- none among the mapped prefixes.
- Evidence: The 15 writes are the caller's own saved reports, folders, schedules and shares plus run-like POSTs (preview, drilldown, send-email, send-mobile); owner checks verified for update and destroy (ReportController.php:157,200), the rest [inferred].

### POST semantics (`post_as` = mixed)

REST (POST create, PUT update, DELETE delete) for reports, folders, schedules and shares, plus POST for preview, drilldown, send-email and send-mobile (reads or sends).

### Evidence

- [verified] g2gv0 components/domain/crm/crm-reports-shell.tsx:56 (ReportsShell scope="crm") and components/domain/task/tm-reports-shell.tsx:16 (scope="task_management") are the only mounts; hooks/content-map-crm.ts:113 and content-map-m6.ts:9.
- [verified] hp_erp app/Http/Controllers/Api/Reports/ReportController.php:157 (update: owner or share-editor else 403), :200 (destroy: 'Only the owner can remove this report'); routes/api.php:4749 group with no middleware.

### Caveats

- No menu row exists for the engine itself; any rule would have to be keyed on the host scope, not on the URI.

## 14. `offboarding` - Offboarding (Talent) - not in the brief

**Confidence: medium.** Extra entry (not requested): screen binding verified, route gates verified, but self-service not examined beyond the two stacked subject gates (record_owners = admin and HR only).

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 171 | 1 | Offboarding | `/module/talent-management/offboarding` | write |

### Write routes (current middleware, count, matrix action)

10 write routes in this rule: 10 gated, 0 approver, 0 read-via-POST, 0 self-service, 0 public, 0 unmapped, 0 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| POST | `api/offboarding/cases` | OffboardingController@store | subject:hr_elevated, subject:record_owners | gated | 171 | add | subject:hr_elevated + subject:record_owners |
| PUT | `api/offboarding/cases/{}` | OffboardingController@update | subject:hr_elevated, subject:record_owners | gated | 171 | edit |  |
| DELETE | `api/offboarding/cases/{}` | OffboardingController@destroy | subject:hr_elevated, subject:record_owners | gated | 171 | delete |  |
| POST | `api/offboarding/cases/{}/clearance` | OffboardingController@updateClearance | subject:hr_elevated, subject:record_owners | gated | 171 | edit | case actions |
| POST | `api/offboarding/cases/{}/closure-decision` | OffboardingController@decideClearance | subject:hr_elevated, subject:record_owners | gated | 171 | edit | case actions |
| POST | `api/offboarding/cases/{}/comments` | OffboardingController@addComment | subject:hr_elevated, subject:record_owners | gated | 171 | edit | case actions |
| POST | `api/offboarding/cases/{}/documents` | OffboardingController@updateDocuments | subject:hr_elevated, subject:record_owners | gated | 171 | edit | case actions |
| POST | `api/offboarding/cases/{}/documents/{}/upload` | OffboardingController@uploadDocument | subject:hr_elevated, subject:record_owners | gated | 171 | edit | case actions |
| POST | `api/offboarding/cases/{}/exit-interview` | OffboardingController@updateExitInterview | subject:hr_elevated, subject:record_owners | gated | 171 | edit | case actions |
| POST | `api/offboarding/cases/{}/status` | OffboardingController@updateStatus | subject:hr_elevated, subject:record_owners | gated | 171 | edit | case actions |

### Self-service routes (must NOT be blocked by this screen's matrix)

- none among the mapped prefixes.
- Evidence: None at route level: every route needs hr_elevated AND record_owners.

### POST semantics (`post_as` = mixed)

REST on cases (POST create, PUT update, DELETE delete); every sub-resource write is a POST action (clearance, closure-decision, comments, documents, exit-interview, status) = edit.

### Evidence

- [verified] g2gv0 hooks/content-map-m3.ts:51 binds menu 171 to OffboardingCenter; services/talent/offboarding.ts:193-210 calls api/offboarding/*.

### Caveats

- Not part of the requested list; included because it is the same shape as onboarding and costs nothing to add.

## 15. `mobility` - Mobility and Succession (Talent) - not in the brief

**Confidence: medium.** Extra entry (not requested): screen binding and route gates verified; self-service not examined (every route is profile:admin,hr).

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 52 | 1 | Mobility & Succession | `/module/talent-management/mobility-and-succession` | write |

### Write routes (current middleware, count, matrix action)

16 write routes in this rule: 16 gated, 0 approver, 0 read-via-POST, 0 self-service, 0 public, 0 unmapped, 0 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| POST | `api/mobility/applications` | MobilityApplicationController@store | profile:admin,hr | gated | 52 | add | profile:admin,hr |
| PUT | `api/mobility/applications/{}` | MobilityApplicationController@update | profile:admin,hr | gated | 52 | edit |  |
| POST | `api/mobility/jobs` | MobilityJobController@store | profile:admin,hr | gated | 52 | add | profile:admin,hr |
| PUT | `api/mobility/jobs/{}` | MobilityJobController@update | profile:admin,hr | gated | 52 | edit |  |
| DELETE | `api/mobility/jobs/{}` | MobilityJobController@destroy | profile:admin,hr | gated | 52 | delete |  |
| POST | `api/mobility/pools` | MobilityTalentPoolController@store | profile:admin,hr | gated | 52 | add | profile:admin,hr |
| POST | `api/mobility/pools/{}/members` | MobilityTalentPoolController@addMember | profile:admin,hr | gated | 52 | edit |  |
| DELETE | `api/mobility/pools/{}/members/{}` | MobilityTalentPoolController@removeMember | profile:admin,hr | gated | 52 | edit |  |
| POST | `api/mobility/promotions` | MobilityPromotionController@store | profile:admin,hr | gated | 52 | add | profile:admin,hr |
| PUT | `api/mobility/promotions/{}` | MobilityPromotionController@update | profile:admin,hr | gated | 52 | edit |  |
| POST | `api/mobility/successions` | MobilitySuccessionController@store | profile:admin,hr | gated | 52 | add | profile:admin,hr |
| PUT | `api/mobility/successions/{}` | MobilitySuccessionController@update | profile:admin,hr | gated | 52 | edit |  |
| DELETE | `api/mobility/successions/{}` | MobilitySuccessionController@destroy | profile:admin,hr | gated | 52 | delete |  |
| POST | `api/mobility/transfers` | MobilityTransferController@store | profile:admin,hr | gated | 52 | add | profile:admin,hr |
| PUT | `api/mobility/transfers/{}` | MobilityTransferController@update | profile:admin,hr | gated | 52 | edit |  |
| POST | `api/mobility/transfers/{}/completion-decision` | MobilityTransferController@decideTransfer | profile:admin,hr | gated | 52 | edit |  |

### Self-service routes (must NOT be blocked by this screen's matrix)

- none among the mapped prefixes.
- Evidence: None at route level: every route is profile:admin,hr.

### POST semantics (`post_as` = mixed)

REST (POST create, PUT update, DELETE delete); pool members are POST/DELETE sub-resources (edit); transfers/{id}/completion-decision is a POST action.

### Evidence

- [verified] g2gv0 hooks/content-map-m3.ts:50 binds menu 52 to MobilityCenter; services/talent/mobility.ts:228-248 calls api/mobility/*.

### Caveats

- Not part of the requested list.

## 16. `travel-visit` - Travel Visit (self-service only) - not in the brief

**Confidence: high.** Every write is the caller's own trip; there is nothing for a matrix to gate. Listed so nobody adds a rule for it.

### Screens (`menu_links`)

| menu id | status | menu name | access_link (verbatim) | role in this rule |
|---|---|---|---|---|
| 499 | 1 | Travel Visit | `/module/hrit-solutions/travel-visit` | self-service only |

### Write routes (current middleware, count, matrix action)

3 write routes in this rule: 0 gated, 0 approver, 0 read-via-POST, 3 self-service, 0 public, 0 unmapped, 0 other screen.

| methods | uri | controller@method | current middleware | class | screen | action | note |
|---|---|---|---|---|---|---|---|
| POST | `api/travel-visits/start` | TravelVisitController@start | api.token | self | 499 | add | the caller's own trip only (TravelVisitController start/points/end) |
| POST | `api/travel-visits/{}/end` | TravelVisitController@end | api.token | self | 499 | add | the caller's own trip only (TravelVisitController start/points/end) |
| POST | `api/travel-visits/{}/points` | TravelVisitController@addPoints | api.token | self | 499 | add | the caller's own trip only (TravelVisitController start/points/end) |

### Self-service routes (must NOT be blocked by this screen's matrix)

- `POST api/travel-visits/start` - the caller's own trip only (TravelVisitController start/points/end)
- `POST api/travel-visits/{}/end` - the caller's own trip only (TravelVisitController start/points/end)
- `POST api/travel-visits/{}/points` - the caller's own trip only (TravelVisitController start/points/end)
- Evidence: api/travel-visits/start, {id}/end, {id}/points - own trip only [verified].

### POST semantics (`post_as` = add)

POST = create/append only (start a trip, add position fixes, end it). No updates or deletes.

### Evidence

- [verified] hp_erp routes/api.php:1935-1941 comment: 'start/points/end are the caller's OWN trip only'; TravelVisitController.php:171-221 (employee_id = caller). g2gv0 hooks/content-map-m5.ts:101 binds menu 499.

### Caveats

- Do not create a shadow rule for this prefix.

## Write routes in these prefixes that I could not map

Everything below was found in the candidate prefixes and is NOT in any rule's `paths` (so a shadow rule will not look at it). The reason is the important column: most are legacy Blade routes with no React caller, a few are ungated orphans, and some are shared engines.

| rule family | methods | uri | current middleware | why not mapped |
|---|---|---|---|---|
| employee-directory | PUT | `api/employees-management/{}/task-card-color` | api.token, profile:admin | other_screen: Task Calendar sidebar (task management), profile:admin only |
| employee-directory | POST | `user/add_user` | auth+session+menu(legacy) | unmapped: legacy Blade Employee Directory; no role gate; no React caller |
| employee-directory | PUT/PATCH | `user/add_user/{}` | auth+session+menu(legacy) | unmapped: legacy Blade Employee Directory; no role gate; no React caller |
| employee-directory | DELETE | `user/add_user/{}` | auth+session+menu(legacy) | unmapped: legacy Blade Employee Directory; no role gate; no React caller |
| employee-directory | POST | `user/show_user_report` | auth+session+menu(legacy) | unmapped: legacy Blade report search (POST used as a read); no React caller |
| employee-directory | POST | `user/user_document/{}` | auth+session+menu(legacy) | unmapped: legacy Blade document upload, superseded by api/employees-management/{id}/documents |
| employee-directory | POST | `user/user_report` | auth+session+menu(legacy) | unmapped: legacy Blade report CRUD; no React caller |
| employee-directory | PUT/PATCH | `user/user_report/{}` | auth+session+menu(legacy) | unmapped: legacy Blade report CRUD; no React caller |
| employee-directory | DELETE | `user/user_report/{}` | auth+session+menu(legacy) | unmapped: legacy Blade report CRUD; no React caller |
| leave | POST | `api/designation_leave` | api.token | unmapped: orphan: api.token only and no FE caller |
| leave | POST | `holiday` | auth+session+menu(legacy) | unmapped: legacy Blade holiday master (row 167 hidden); no React caller |
| leave | POST | `holiday.weekdays` | auth+session+menu(legacy) | unmapped: legacy Blade weekly-off; no React caller |
| leave | PUT/PATCH | `holiday/{}` | auth+session+menu(legacy) | unmapped: legacy Blade holiday master (row 167 hidden); no React caller |
| leave | DELETE | `holiday/{}` | auth+session+menu(legacy) | unmapped: legacy Blade holiday master (row 167 hidden); no React caller |
| leave | POST | `hrms/designation_leave` | auth+session+menu(legacy) | unmapped: legacy Blade; no React caller |
| leave | PUT/PATCH | `hrms/designation_leave/{}` | auth+session+menu(legacy) | unmapped: legacy Blade; no React caller |
| leave | DELETE | `hrms/designation_leave/{}` | auth+session+menu(legacy) | unmapped: legacy Blade; no React caller |
| leave | POST | `hrms/holiday` | auth+session+menu(legacy) | unmapped: legacy Blade holiday master (row 167 hidden); no React caller |
| leave | PUT/PATCH | `hrms/holiday/{}` | auth+session+menu(legacy) | unmapped: legacy Blade holiday master (row 167 hidden); no React caller |
| leave | DELETE | `hrms/holiday/{}` | auth+session+menu(legacy) | unmapped: legacy Blade holiday master (row 167 hidden); no React caller |
| leave | POST | `hrms/holiday_weekdays` | auth+session+menu(legacy) | unmapped: legacy Blade weekly-off; no React caller |
| leave | POST | `hrms/leave_encashment` | auth+session+menu(legacy) | unmapped: legacy Blade; no React caller |
| leave | PUT/PATCH | `hrms/leave_encashment/{}` | auth+session+menu(legacy) | unmapped: legacy Blade; no React caller |
| leave | DELETE | `hrms/leave_encashment/{}` | auth+session+menu(legacy) | unmapped: legacy Blade; no React caller |
| leave | POST | `import-leave` | auth+session+menu(legacy) | unmapped: legacy Blade bulk import; no React caller |
| leave | POST | `leave-apply` | auth+session+menu(legacy) | unmapped: legacy Blade apply-leave resource; no React caller |
| leave | PUT/PATCH | `leave-apply/{}` | auth+session+menu(legacy) | unmapped: legacy Blade apply-leave resource; no React caller |
| leave | DELETE | `leave-apply/{}` | auth+session+menu(legacy) | unmapped: legacy Blade apply-leave resource; no React caller |
| leave | POST | `leave-authorisation` | auth+session+menu(legacy) | unmapped: legacy Blade approvals; no React caller |
| leave | POST | `leave-authorisation-store` | auth+session+menu(legacy) | unmapped: legacy Blade approvals; no React caller |
| leave | PUT/PATCH | `leave-authorisation/{}` | auth+session+menu(legacy) | unmapped: legacy Blade approvals; no React caller |
| leave | DELETE | `leave-authorisation/{}` | auth+session+menu(legacy) | unmapped: legacy Blade approvals; no React caller |
| leave | POST | `leave-type` | auth+session+menu(legacy) | unmapped: legacy Blade leave types; no React caller |
| leave | PUT/PATCH | `leave-type/{}` | auth+session+menu(legacy) | unmapped: legacy Blade leave types; no React caller |
| leave | DELETE | `leave-type/{}` | auth+session+menu(legacy) | unmapped: legacy Blade leave types; no React caller |
| leave | POST | `my-leave-update` | auth+session+menu(legacy) | unmapped: legacy Blade; no React caller |
| attendance | POST | `get-employees-list` | auth+session+menu(legacy), hrit.role:admin,hr,executive,auditor | unmapped: legacy Blade report and lookups (POST used as a read); no React caller |
| attendance | POST | `hrms-general-setting/store` | auth+session+menu(legacy), hrit.role:admin,hr,executive,auditor | unmapped: legacy Blade shift and general settings; hrit.role:admin,hr,executive,auditor; no React caller |
| attendance | POST | `hrms-in-time/store` | auth+session+menu(legacy), hrit.role:admin,hr,executive,auditor | unmapped: legacy Blade shift and general settings; hrit.role:admin,hr,executive,auditor; no React caller |
| attendance | POST | `hrms-out-time/store` | auth+session+menu(legacy), hrit.role:admin,hr,executive,auditor | unmapped: legacy Blade shift and general settings; hrit.role:admin,hr,executive,auditor; no React caller |
| attendance | POST | `hrms/update_user_att` | auth+session+menu(legacy) | unmapped: legacy Blade attendance writer; auth/session/menu only (no role gate); no React caller |
| attendance | POST | `show-hrms-attendance-report` | auth+session+menu(legacy), hrit.role:admin,hr,executive,auditor | unmapped: legacy Blade report and lookups (POST used as a read); no React caller |
| documents | POST | `api/v1/documents` | api.token, throttle:120,1, throttle:30,1 | unmapped: IDMS API behind /documents_new: no menu row and no inbound link |
| documents | PATCH | `api/v1/documents/{}` | api.token, throttle:120,1 | unmapped: IDMS API behind /documents_new: no menu row and no inbound link |
| documents | DELETE | `api/v1/documents/{}` | api.token, throttle:120,1 | unmapped: IDMS API behind /documents_new: no menu row and no inbound link |
| documents | POST | `api/v1/documents/{}/confirm` | api.token, throttle:120,1 | unmapped: IDMS API behind /documents_new: no menu row |
| documents | POST | `api/v1/documents/{}/tags` | api.token, throttle:120,1 | unmapped: IDMS API behind /documents_new: no menu row |
| documents | POST | `api/v1/documents/{}/versions` | api.token, throttle:120,1, throttle:30,1 | unmapped: IDMS API behind /documents_new: no menu row |
| documents | POST | `api/v1/documents/{}/versions/{}/restore` | api.token, throttle:120,1 | unmapped: IDMS API behind /documents_new: no menu row |
| documents | POST | `api/v1/search/parse` | api.token, throttle:120,1 | unmapped: IDMS search parser behind /documents_new: no menu row |
| documents | DELETE | `api/v1/trash/documents/{}` | api.token, throttle:120,1 | unmapped: IDMS API behind /documents_new: no menu row and no inbound link |
| documents | POST | `api/v1/trash/documents/{}/restore` | api.token, throttle:120,1 | unmapped: IDMS API behind /documents_new: no menu row |
| recruitment | POST | `api/candidate-assessment/{}/answer` | throttle:120,1 | public: candidate token link; throttle only |
| recruitment | POST | `api/candidate-assessment/{}/submit` | throttle:10,1 | public: candidate token link; throttle only |
| recruitment | POST | `api/careers/{}/postings/{}/apply` | throttle:5,1 | public: public careers page; throttle only |
| recruitment | POST | `api/offer-response/{}` | throttle:10,1 | public: candidate token link; throttle only |
| org-structure | POST | `api/job-role-tasks` | none | unmapped: Capability library tables; no route middleware and no FE caller; competency domain is out of scope |
| org-structure | PUT/PATCH | `api/job-role-tasks/{}` | none | unmapped: Capability library tables; no route middleware and no FE caller; competency domain is out of scope |
| org-structure | DELETE | `api/job-role-tasks/{}` | none | unmapped: Capability library tables; no route middleware and no FE caller; competency domain is out of scope |
| org-structure | POST | `api/jobrole-skill/store` | none | unmapped: Capability library; no route middleware and no FE caller |
| org-structure | POST | `api/jobroletexonomies` | none | unmapped: Capability library tables; no route middleware and no FE caller; competency domain is out of scope |
| org-structure | PUT/PATCH | `api/jobroletexonomies/{}` | none | unmapped: Capability library tables; no route middleware and no FE caller; competency domain is out of scope |
| org-structure | DELETE | `api/jobroletexonomies/{}` | none | unmapped: Capability library tables; no route middleware and no FE caller; competency domain is out of scope |
| org-structure | POST | `api/organization/delivery/profiles` | api.token, profile:admin,hr | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | PUT | `api/organization/delivery/profiles/{}` | api.token, profile:admin,hr | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | DELETE | `api/organization/delivery/profiles/{}` | api.token, profile:admin,hr | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | POST | `api/organization/delivery/profiles/{}/test` | api.token, profile:admin,hr, throttle:4,1 | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | POST | `api/organization/delivery/sms` | api.token, profile:admin,hr | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | DELETE | `api/organization/delivery/sms` | api.token, profile:admin,hr | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | PUT | `api/organization/delivery/sms/status` | api.token, profile:admin,hr | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | POST | `api/organization/delivery/sms/test` | api.token, profile:admin,hr, throttle:4,1 | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | POST | `api/organization/delivery/whatsapp` | api.token, profile:admin,hr | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | DELETE | `api/organization/delivery/whatsapp` | api.token, profile:admin,hr | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | PUT | `api/organization/delivery/whatsapp/status` | api.token, profile:admin,hr | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | POST | `api/organization/delivery/whatsapp/test` | api.token, profile:admin,hr, throttle:4,1 | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | POST | `api/organization/modules` | profile:admin | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | PUT | `api/organization/roles/{}` | api.token, profile:admin | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | PUT | `api/organization/settings` | api.token, profile:admin | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | POST | `api/organization/setup/roles` | profile:admin | other_screen: Settings page sections (no menu row); admin-only already |
| org-structure | POST | `api/reporting-line/assign` | profile:admin,hr | unmapped: profile:admin,hr; no FE caller found |
| org-structure | POST | `api/reporting-line/bulk` | profile:admin,hr | unmapped: profile:admin,hr; no FE caller found |
| org-structure | POST | `api/reporting-line/department-head` | profile:admin,hr | unmapped: profile:admin,hr; no FE caller found |
| org-structure | POST | `api/skills` | none | unmapped: Capability library tables; no route middleware and no FE caller; competency domain is out of scope |
| org-structure | PUT/PATCH | `api/skills/{}` | none | unmapped: Capability library tables; no route middleware and no FE caller; competency domain is out of scope |
| org-structure | DELETE | `api/skills/{}` | none | unmapped: Capability library tables; no route middleware and no FE caller; competency domain is out of scope |
| org-structure | POST | `application` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | PUT/PATCH | `application/{}` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | DELETE | `application/{}` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | DELETE | `hrms-job-title/destroy/{}` | auth+session+menu(legacy) | unmapped: legacy Blade; no React caller |
| org-structure | POST | `hrms-job-title/store` | auth+session+menu(legacy) | unmapped: legacy Blade; no React caller |
| org-structure | POST | `hrms/add_department` | auth+session+menu(legacy) | unmapped: legacy Blade; no React caller |
| org-structure | PUT/PATCH | `hrms/add_department/{}` | auth+session+menu(legacy) | unmapped: legacy Blade; no React caller |
| org-structure | DELETE | `hrms/add_department/{}` | auth+session+menu(legacy) | unmapped: legacy Blade; no React caller |
| org-structure | POST | `jobrole` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | PUT/PATCH | `jobrole/{}` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | DELETE | `jobrole/{}` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | POST | `jobrole_library` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | PUT/PATCH | `jobrole_library/{}` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | DELETE | `jobrole_library/{}` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | POST | `knowledge_ability` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | PUT/PATCH | `knowledge_ability/{}` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | DELETE | `knowledge_ability/{}` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | POST | `level_of_responsibility` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | PUT/PATCH | `level_of_responsibility/{}` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | DELETE | `level_of_responsibility/{}` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | POST | `organization_dashboard` | auth+session+menu(legacy) | unmapped: legacy Blade dashboards; no React caller |
| org-structure | PUT/PATCH | `organization_dashboard/{}` | auth+session+menu(legacy) | unmapped: legacy Blade dashboards; no React caller |
| org-structure | DELETE | `organization_dashboard/{}` | auth+session+menu(legacy) | unmapped: legacy Blade dashboards; no React caller |
| org-structure | POST | `profeciency_level` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | PUT/PATCH | `profeciency_level/{}` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | DELETE | `profeciency_level/{}` | auth+session+menu(legacy) | unmapped: legacy Blade skill and job-role library (Capability domain); no React caller |
| org-structure | POST | `school_setup/insert_data` | auth+session+menu(legacy) | unmapped: legacy school-ERP Blade; no React caller |
| org-structure | POST | `school_setup/master_setup` | auth+session+menu(legacy) | unmapped: legacy school-ERP Blade; no React caller |
| org-structure | PUT/PATCH | `school_setup/master_setup/{}` | auth+session+menu(legacy) | unmapped: legacy school-ERP Blade; no React caller |
| org-structure | DELETE | `school_setup/master_setup/{}` | auth+session+menu(legacy) | unmapped: legacy school-ERP Blade; no React caller |
| org-structure | POST | `school_setup/sub_std_map` | auth+session+menu(legacy) | unmapped: legacy school-ERP Blade; no React caller |
| org-structure | POST | `school_setup/sub_std_map/store` | auth+session+menu(legacy) | unmapped: legacy school-ERP Blade; no React caller |
| org-structure | PUT/PATCH | `school_setup/sub_std_map/{}` | auth+session+menu(legacy) | unmapped: legacy school-ERP Blade; no React caller |
| org-structure | DELETE | `school_setup/sub_std_map/{}` | auth+session+menu(legacy) | unmapped: legacy school-ERP Blade; no React caller |
| org-structure | POST | `settings/organization_data` | auth+session+menu(legacy), hrit.role:admin | other_screen: legacy Blade organisation data; hrit.role:admin already; no React caller |
| org-structure | PUT/PATCH | `settings/organization_data/{}` | auth+session+menu(legacy), hrit.role:admin | other_screen: legacy Blade organisation data; hrit.role:admin already; no React caller |
| org-structure | DELETE | `settings/organization_data/{}` | auth+session+menu(legacy), hrit.role:admin | other_screen: legacy Blade organisation data; hrit.role:admin already; no React caller |
| org-structure | POST | `skill_dashboard` | none | unmapped: legacy Blade dashboards; no React caller |
| org-structure | PUT/PATCH | `skill_dashboard/{}` | none | unmapped: legacy Blade dashboards; no React caller |
| org-structure | DELETE | `skill_dashboard/{}` | none | unmapped: legacy Blade dashboards; no React caller |
| report-builder | POST | `api/report-builder` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |
| report-builder | POST | `api/report-builder/folders` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |
| report-builder | PUT | `api/report-builder/folders/{}` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |
| report-builder | DELETE | `api/report-builder/folders/{}` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |
| report-builder | POST | `api/report-builder/preview` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |
| report-builder | PUT | `api/report-builder/{}` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |
| report-builder | DELETE | `api/report-builder/{}` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |
| report-builder | POST | `api/report-builder/{}/drilldown` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |
| report-builder | POST | `api/report-builder/{}/schedules` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |
| report-builder | PUT | `api/report-builder/{}/schedules/{}` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |
| report-builder | DELETE | `api/report-builder/{}/schedules/{}` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |
| report-builder | POST | `api/report-builder/{}/send-email` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |
| report-builder | POST | `api/report-builder/{}/send-mobile` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |
| report-builder | POST | `api/report-builder/{}/shares` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |
| report-builder | DELETE | `api/report-builder/{}/shares/{}` | none | unmapped: shared engine hosted by CRM Reports and Task Management Reports; writes are owner-scoped saved reports |

### Candidate-family write routes assigned to no rule (22)

These are the legacy Role and Permissions editors (`user/add_groupwise_rights`, `user/add_individual_rights`, `user/add_user_profile`, `user/mobile_app_menu_rights`, `user/user_profile_wise_menu_rights`, the `*_g2g` rights endpoints). They are outside this brief (the Role and Permissions review RP-005 already gated them to administrators, `hrit.role:admin` / `profile:admin`).

- POST `user/add_groupwise_rights` - auth+session+menu(legacy), hrit.role:admin
- PUT/PATCH `user/add_groupwise_rights/{add_groupwise_right}` - auth+session+menu(legacy), hrit.role:admin
- DELETE `user/add_groupwise_rights/{add_groupwise_right}` - auth+session+menu(legacy), hrit.role:admin
- POST `user/add_individual_rights` - auth+session+menu(legacy), hrit.role:admin
- PUT/PATCH `user/add_individual_rights/{add_individual_right}` - auth+session+menu(legacy), hrit.role:admin
- DELETE `user/add_individual_rights/{add_individual_right}` - auth+session+menu(legacy), hrit.role:admin
- POST `user/add_mobileapp_menu_rights` - auth+session+menu(legacy), hrit.role:admin
- PUT/PATCH `user/add_mobileapp_menu_rights/{add_mobileapp_menu_right}` - auth+session+menu(legacy), hrit.role:admin
- DELETE `user/add_mobileapp_menu_rights/{add_mobileapp_menu_right}` - auth+session+menu(legacy), hrit.role:admin
- POST `user/add_user_profile` - auth+session+menu(legacy), hrit.role:admin
- PUT/PATCH `user/add_user_profile/{add_user_profile}` - auth+session+menu(legacy), hrit.role:admin
- DELETE `user/add_user_profile/{add_user_profile}` - auth+session+menu(legacy), hrit.role:admin
- POST `user/ajax_userProfile_Data_Create` - auth+session+menu(legacy), hrit.role:admin
- DELETE `user/delete_user_profile_g2g/{id}` - profile:admin
- POST `user/mobile_app_menu_rights/store` - auth+session+menu(legacy), hrit.role:admin
- POST `user/mobile_app_menu_rights/update` - auth+session+menu(legacy), hrit.role:admin
- POST `user/save_groupwiserights_g2g` - profile:admin
- POST `user/save_user_profile_g2g` - profile:admin
- PUT `user/update_user_profile_g2g/{id}` - profile:admin
- POST `user/user_profile_wise_menu_rights` - auth+session+menu(legacy), hrit.role:admin
- PUT/PATCH `user/user_profile_wise_menu_rights/{user_profile_wise_menu_right}` - auth+session+menu(legacy), hrit.role:admin
- DELETE `user/user_profile_wise_menu_rights/{user_profile_wise_menu_right}` - auth+session+menu(legacy), hrit.role:admin

### Families skipped by the brief (not examined)

LMS (`lms/*`, `api/lms/*`), CRM (`api/crm/*`, `api/gtm/*`, `api/signals/*`, `api/portfolio/*`, `api/product-master/*`, `api/outreach/*`), competency (`api/competency*`, `api/skill_library`), task management (`api/task-management/*`, `task`, `api/task`), agentic (`api/agentic/*`, `api/agent/*`, `api/ai/*`, `ai/*`), account (`api/account/*` except the documents sub-family which is reported under `documents`), auth (`login`, `api/auth/*`, OTP routes), platform (`api/platform/*`).

## Cross-check against the rule file already in the working tree

After the mapping was done I read (read-only) the untracked `hp_erp/config/menu_rights_enforcement.php` (209 lines, someone else's work in progress). Its rule list agrees with this report on every point that matters; nothing in it contradicts the evidence above. Points worth knowing:

- Same exclusions as the classes here: self-service writes, approver-chain decisions, POST-as-read routes (analytics, previews, report filters), public candidate links, the document stores, report builder, travel visit, and the Compliance Library (`formName`) are all left out; the header comment says so [verified, file lines 49-56].
- `api/shifts/assign` sits in its employee-directory rule, as found here (first matching rule wins, so it never reaches shift-master) [verified].
- It excepts `api/employees-management/*/documents/*/restore` from employee-directory (this report maps it to menu 22 with a caveat); either is defensible, the caller is the Document Library.
- It judges `api/departments-management/*` (including `{id}/employees`) against menu 13 only. The route gate it would sit beside admits `employee-directory@view` for assign/unassign employees (RequireAnyAccess on that route), so in enforce mode a person with Employee Directory rights and no Department Management rights would be refused where today they pass: list both screens (`alt_screens` in `d1_mapping.json`) or except that path. [inferred from the two files]
- `expense-claim-payment` already lists both screens (Unpaid Expense Claims and Expense Approvals), matching `alt_screens` for `claims/{id}/pay`.
- Payroll is split one rule per screen with the 11 read-via-POST routes left out, matching the "report screens need View only" finding.
