# C - The seams the merge must keep stable (Stage 0, agent C)

Tags: **[source]** read in code, **[inferred]**, **[unverified]**. Everything here was read from `hp_erp` (`C:\Users\MILAN\Downloads\hp_erp`) and `g2gv0` (`C:\Users\MILAN\Downloads\g2gv0`) on 22 Dec 2026; line numbers are working-tree lines (several hp_erp files are dirty from other sessions).

## 0. Request conventions every consumer relies on [source]

- g2gv0 `lib/laravel-context.ts` + `withLaravelParams` (`:69`): every call carries `sub_institute_id`, `syear`, `type=api`, `token` (query or body), plus the bearer header from `apiClient`. `services/core/api-client.ts`: `apiClient` throws `ApiError` on any non-2xx; `webClient` is the legacy session-shaped client.
- Tenant on the token-bound routes comes from the **token**, not from `sub_institute_id` in the request (`ResolvesApiIdentity::resolveApiIdentity`). The front end still sends it; keep accepting and ignoring it.
- "Status" has two spellings the clients tolerate: `status: 1 | 0` (number) and sometimes `status_code`; `ensureSuccess` helpers throw when `String(status) === '0'` (`shifts.ts:46-52`, `employee-directory.ts:228-235`, `hrms/index.ts:723-730`). A refusal must keep `status: 0` + `message` (+ `errors` for 422).
- PDO emulated prepares stringify every column (`config/database.php`); controllers cast ids and booleans on the way out (`AttendanceAdminController.php:677-713`, `EmployeeScheduleRequestController.php:749-793`). Do not return raw `DB::table` rows where a boolean is read in JS.
- Times: Shift Master returns `start_time/end_time` as `HH:mm` (`ShiftController.php:67-68,336-337`); roster columns come back as `HH:mm:ss` and the clients slice to `HH:mm` (`attendance-grid.tsx:48-51`); `timestamp_diff` is `HH:MM` from the punch routes and `HH:MM:SS` from the corrector (`attendance-day-status.ts:176-184` parses both).

## 1. Routes and shapes to keep

### 1a. Shift Master - `g2gv0/services/organization/shifts.ts`

| Verb path | Gate (`routes/api.php`) | Request | Response keys the client reads | Consumers |
|---|---|---|---|---|
| `GET /api/shifts` (`?status=1`) | `api.token` only (:1858) | - | `status`, `data[]` = `id, name, code, start_time, end_time, is_overnight, break_minutes, grace_minutes, color, description, status, employee_count` (+ `created_at, updated_at` returned) | `shift-master.tsx:95`, `employee-directory-parts/bulk-actions-bar.tsx` |
| `POST /api/shifts` | `profile:admin,hr` (:1861) | `name, code?, start_time, end_time, break_minutes?, grace_minutes?, color?, description?, status, custom_fields?` | 201 `{status:1, message:'Shift created.', data: Shift}`; 422 `{status:0, message, errors}` (also for a duplicate name, case-insensitive) | `shift-master.tsx:167` |
| `PUT /api/shifts/{id}` | same (:1863) | same | `{status:1, message:'Shift updated.', data}`; 404 `{status:0,message:'Shift not found'}` | `:166` |
| `DELETE /api/shifts/{id}` | same (:1864) | - | `{status:1,message:'Shift deleted.'}`; **409** `{status:0, message, employee_count}` when people are on it (soft delete otherwise) | `:183` (the 409 text is shown to the user) |
| `POST /api/shifts/assign` | same (:1862) | `{shift_id, employee_ids[1..2000]}` | `{status:1, message:'Put N employee(s) on X. ...', updated: N}`; 404 unknown shift; 422 inactive shift | `bulk-actions-bar.tsx:110` (reads `message`) |

`is_overnight` is returned as boolean/0/1 and typed `boolean | number` (`shifts.ts:20`). `custom_fields` is validated by the field guard (section 3) and its refusals come back as `errors.custom_fields.<id>` (`personal-info-tab.tsx:230-234`, `shift-master.tsx:172`).

### 1b. Employee Directory - `g2gv0/services/organization/employee-directory.ts`

| Verb path | Gate | Request keys that matter here | Response keys the client reads |
|---|---|---|---|
| `GET /api/employees-management` | token only (:2033) | `q, department_id, jobrole_id, location_id, status, custom filters` | `data[]` row = `id, full_name, ..., department_id, jobtitle_id, status, joined_date, shift_id, shift_name, location_id, location_name, profile_name, department_name, jobrole, jobrole_id`; `meta{total, empty_is_expected, empty_reason}`. **No roster columns in the list** (`EmployeeDirectoryController.php:58-76`). |
| `GET /api/employees-management/reference-data` | token only (:1964) | - | `data{ shifts[{id,name,start_time,end_time}] (active only), departments, locations, centers_required, job_roles, user_profiles, levels_of_responsibility, managers, next_employee_no, default_schedule[{day,working,in_time,out_time}] }` (`:452-467`) |
| `GET /api/employees-management/{id}` | token only (:2034) | - | `data` = list row + `name_suffix, gender, birthdate, ..., total_experience, last_login`, **the 21 roster columns** (`monday..sunday` as 0/1, `<day>_in_date/_out_date` as `HH:mm:ss`), `shift_name, shift_start, shift_end` (`:1553-1592`) |
| `POST /api/employees-management` | `profile:admin,hr` (:2002) | person fields + **`schedule[{day,working,in_time,out_time}]`** (max 7, `day` in the 7 names, times `H:i`) + **`shift_id`** + `custom_fields` | 201 `data{ id, email, invite, invite_link, invite_expires_hours, invite_error, invite_sent }` |
| `PUT /api/employees-management/{id}` | `profile:admin,hr` (:2003) | same keys; **`schedule` and `shift_id` are optional on the server but the Edit form always sends both** | `{status:1, message:'Employee updated.', data: <findForTenant row>}` (`:792-796`) |
| `PATCH .../{id}/status`, `POST .../{id}/invite`, `POST .../{id}/transfer`, `GET .../{id}/transfers`, `POST .../bulk-center` | `profile:admin,hr` | not roster related | keep untouched |

Legacy read the Edit drawer still depends on: `GET /user/add_user/{id}/edit` (`employee-profile-service.ts:34`, via `webClient`) returns `data` = the `API_DETAIL_COLUMNS` subset (`tbluserController.php:88-101`, `:1081`) **including all 21 roster columns**; `employee-directory-sheets.tsx:741-743` takes the roster **only** from here. If this route changes shape, Edit Employee silently shows (and then saves) seven off days (see `C-leads-verified.md` iv). `PUT /user/add_user/{id}` and `POST /user/add_user` stay live for the Blade forms and the mobile app [unverified who else calls them].

### 1c. Attendance, self service - `g2gv0/services/hrms/index.ts`

| Verb path | Gate | Request | Response keys the client reads |
|---|---|---|---|
| `GET /api/attendance/my-attendance` (`?from_date,to_date`, HR may add `employee`/`user_id`) | token | - | `status, message, fromDate, toDate, daysInMonth, workingDays, holidays, presentDays, lateDays, leaveDays, absentDays, percentege` (sic), `calendar[{date, day_name, status 'present'\|'late'\|'absent'\|'leave'\|null, is_working_day, is_holiday, holiday_name, leave_type, day_type, punchin_time, punchout_time, timestamp_diff, work_mode}]`, `attendanceData[]` rows (+`attendance_status, employee_name, department`) - types `:166-199` |
| `POST /api/attendance/punch-in` | token | `employee, indate, intime, work_mode?` | `status, message, attendanceData`; **409** `{status:0,message,data{day,punchin_time,punchout_time,next_action:'regularisation'}}` on a closed day |
| `POST /api/attendance/punch-out` | token | `employee, outdate, outtime` | same |
| `GET /api/attendance/self-summary` | token | - | `date, shift{is_working_day, expected_in, expected_out, expected_minutes, source 'roster'\|'none'}, work_mode, alerts[{id,text,severity,date}], requests[{id,type,pending,approved,rejected}]` (`:625-657`) |
| `GET/POST/DELETE /api/attendance/regularisations`, `POST .../{id}/decision` | token (+ leave approval matrix on decide) | `day, requested_in_time?, requested_out_time?, reason`; decision `status, reviewer_comment` | `RegularisationRow` (`:663-681`) |
| `GET /api/employee-attendance-monthly-report` (`user_id, month=YYYY-MM`) | `api.token` (:1110), HR/exec/auditor or self | - | `data{ employee{id,name,employee_id}, month, summary{total_days, present_days, absent_days, leave_days, holiday_days, late_days, weekend_days, working_days}, daily_report[{date, day_name, status, punchin_time, punchout_time, working_hours, is_late, shift_time, leave{leave_id,leave_type,day_type,reason}, holiday_name}] }`. `employee.has_roster` is **declared optional by the client and not sent** (`:108-113`). |

### 1d. Attendance, reporting and the HR desk

| Verb path | Gate | Response keys the client reads |
|---|---|---|
| `GET /api/attendance/kpi` (`from_date,to_date,department_id,employee_id`) | `profile:admin,hr,executive,auditor` (:1257) | `present_today` ("N%"), `leave_utilization` ("N%"), `active_employees`, `from_date`, `to_date` |
| `GET /api/attendance/weekly-summary` | same | `date_range, department_filter, employee_filter, granularity 'day'\|'week', labels[], present[], absent[], late[], punch_times{label:[{employee_id,day,type,time}]}` |
| `GET /api/attendance/report-filters`, `GET /api/attendance/employees` | same | `departments{id:name}`, `from_date_formatted, to_date_formatted`; `employees[{id, employee_no, first_name, middle_name, last_name, department_id}]` |
| `GET /api/attendance/admin/grid` (`month, department_id?, search?, page?, per_page?`) | `profile:admin,hr` (:1281) | `data{ month, days[{date, day_of, weekday, is_future}], employees[{user_id, name, employee_code, department_id, department_name, has_roster, days{ 'YYYY-MM-DD': {status 'present'\|'incomplete'\|'recorded'\|'absent'\|'weekend'\|'unset'\|'upcoming', in, out, duration, work_mode, edited, shift_in, shift_out} }}], meta{page, per_page, total, total_pages, without_roster} }` |
| `POST /api/attendance/admin/corrections` | same | body `user_id, day, in_time?, out_time?, reason`; `{status, message, data{attendance_id, created_row, before, after{punchin_time,punchout_time,timestamp_diff}}}`; 404 for another tenant's user |
| `GET /api/attendance/admin/edits` (`user_id?, month?, day?`) | same | `data[AttendanceEditRow]` (ids as ints, `created_row` as boolean), `meta{total, returned, limit, truncated}` |
| **Legacy, via `webClient`**: `GET /departmentwise-attendance-report/create` (`from_date, to_date, department_id[], emp_id, employee_id`) | `hrit.role:admin,hr,executive,auditor` (`routes/hrms.php:158,201`) | `status_code, message, empData[{user_id, employee_no, full_name, user_profile, department, department_id, total_att_day, total_ab_day, total_holidays, half_day, late, weekday_off, totalDays, workingDays}]` (`:574-578`) |
| **Legacy**: `GET /show-early-going-hrms-attendance-report` (`date, department_id[], emp_id[]`) | same (`:196`) | `hrmsList[{...attendance row, atten_id, expected_time, is_late, getUser/get_user}]`, `employees, date_formatted, departments` - `expected_time` feeds "early by N min" (`attendance-reports/page.tsx:190-191`) |

### 1e. Office hours - `hrms/index.ts:955-1112`

| Verb path | Gate | Request | Response |
|---|---|---|---|
| `GET /api/attendance/my-office-hours` | token, **no subject param** | - | `data{ current[{weekday, is_working bool\|null, in_time, out_time}], has_schedule, department_id, department_name, template[...]\|null, pending OfficeHoursRequestRow\|null, history[] }` |
| `GET/POST/DELETE /api/attendance/office-hours-requests`, `POST .../{id}/decision` | token; decide needs admin/hr **and** `approve_leave` scope | `week[{weekday,is_working,in_time,out_time}]` (only changed days), `reason`; decision `status 'approved'\|'rejected', reviewer_comment` | `{status, message, scope, count, data[OfficeHoursRequestRow{id,user_id,employee_name,employee_no,department_id,department_name,week[],current_week[],template_week,reason,status,reviewer_comment,reviewed_at,reviewed_by_name,submitted_at,applied_at}]}` |
| `GET /api/attendance/admin/schedules`; `POST` same (save template); `POST .../preview`; `POST .../apply` | `profile:admin,hr` | save `{department_id, week[]}`; preview/apply `{department_id, weekdays[], override_employee_hours?}` | `data[{department_id, department_name, employee_count, has_schedule, week[]}]`; preview/apply `{status, applied, message, data{ department_id, employees, weekdays, includes_weekend, per_weekday[{weekday, is_working, in_time, out_time, is_weekend, already_match, would_change, would_set, employee_set}], employees_touched, total_would_change, total_would_set, override_employee_hours, total_employee_set, employees_left_alone, employees_left_alone_list }}` |

### 1f. Legacy punch routes (stay live for Blade/mobile) [unverified who calls them]

`POST /hrms-attendance-in-time/store`, `POST /hrms-attendance-out-time/store`, `GET /hrms-attendance` (`formType=MyAttendance|UserAttendance`), `POST /hrms-in-time/store`, `POST /hrms-out-time/store`, `POST /hrms/update_user_att`, `GET /multiple_attendance_report/create`, `POST /show-hrms-attendance-report`, `GET /hrms-general-setting`, `POST /hrms-general-setting/store` (`routes/hrms.php:154-163,166,197-198,286`; general setting writes `general_data.sat_late_day` and `half_days_allowed`, read by payroll and leave application). Only the two routes in 1d marked "Legacy" are called by g2gv0 today.

### 1g. Talent offer

`POST /api/talent-offers` accepts `punchintime`, `punchouttime` (`H:i`, optional) and `reportmanager`, `template_id` (`TalentOfferController.php:122-135`); g2gv0 sends them from `recruitment-action-drawer.tsx:360-361`. Keep accepting them; the merge is expected to start **using** them at hire.

## 2. Database seams that other code reads (do not break)

- `tbluser.monday..sunday` (`tinyint(1) NULL DEFAULT 0`) and the 14 `time` columns [A `A-tbluser-compact-columns.csv`]: read by payroll (`saturday_in_date`, `PayrollController.php:4257`), the five attendance screens, the Directory detail, the LMS activity stream (`lmsActivityStreamController.php:581`, string-built column), Blade `add_user`/`edit_user`. **They must stay populated and keep their meaning** if they become a projection.
- `tbluser.shift_id` (nullable, unconstrained, `2026_11_18_100000_create_hrms_shifts_table.php:72-76`): read by Shift Master counts, Directory list/detail joins, delete-protection.
- `hrms_attendances`: `punchin_time`, `punchout_time` (datetime), `timestamp_diff` (varchar `HH:MM`/`HH:MM:SS`), `status` (1/0; screens differ on filtering it), `work_mode`, `in_note`, `out_note`, `day`. No unique index on `(user_id, day)` (`app/Helpers/helpers.php:32` comment); payroll sums COUNT per day (`PayrollController.php:3989-3997`).
- `general_data` (`fieldname = 'sat_late_day' | 'half_days_allowed'`) read by `PayrollController.php:4157-4166` and `leave/ApplyLeaveController.php:85`.
- `hrms_weekdays` (org weekly-off) is **independent** of the roster and read by leave counting and the workforce trend (`LeaveDayCounter.php:181`, `WorkforceTrendService.php:126`); its migration has no tenant column but the live table does (`WorkforceTrendService.php:26-27` note) - read the real column.
- `tbluser.joined_date` (Master Setup, leave accrual, onboarding): `app/Services/Leave/Policy/LeaveBalance.php`, `LeaveEngineSwitch.php`, `LeavePreview.php`, `Payroll/PayrollController.php`, `Api/Onboarding/*`, `Api/Offboarding/*` and 12 more files (grep). The hire writes it from `offer->start_date` (`OfferAcceptanceService.php:130`).
- NULL `role_key` fallback: `App\Support\RoleKey::fromProfile/forUserId` is what every role gate above uses; keep gating through it, never through a profile name.

## 3. Guards and tests that pin the shape

- `config/fields.php:191-217` (`hrms_shifts` guard: `POST api/shifts`, `POST api/shifts/assign` with `id_from_input shift_id`, `PUT api/shifts/{id}`) pinned **exactly** by `tests/Feature/Fields/FieldShiftTest.php:43-53`; behaviour at `:55-142`. `:88-89` (`tbluser` guard: `POST api/employees-management`, `PUT api/employees-management/{id}`) pinned by `tests/Feature/Fields/FieldRegistryTest.php:122-129`; the entity list by `:34,:54`.
- `config/menu_rights_enforcement.php:61-68` (`employee-directory`, includes `api/shifts/assign`), `:163-168` (`shift-master`), `:140-146` (`attendance-admin`: `api/attendance/admin/corrections`, `.../schedules`, `.../schedules/apply`). Global middleware `bootstrap/app.php:133`, default shadow. `MenuRightsEnforcementRulesTest` lists approver-chain and self-service routes that are deliberately **not** judged (`:150-158`): punch-in/out, regularisations, `office-hours-requests` incl. `.../decision`, `schedules/preview`.
- Other tests touching this surface: `tests/Feature/EmployeeDirectoryExperienceTest.php`, `EmployeeRoleAssignmentTest.php`, `EmployeeFactoryEmployeeNumberTest.php`, `OfferAcceptanceManagerTest.php`, `Payroll/GetTotalDaysLeaveCountingTest.php`, `Unit/Intelligence/Hr/AttendanceHealthDetectorTest.php`; g2gv0 `lib/organization/shift-custom-fields.test.tsx`, `lib/fields/employee-directory.test.tsx`, `lib/fields/add-employee-sheet.test.tsx`, `lib/platform/module-scope.test.ts`.

## 4. Audit events, `access_link`s and menu ids in use

### 4a. Menu rows and links [source]

| Menu | id | `access_link` | Where fixed |
|---|---|---|---|
| Attendance Management (parent) | 93 | - | `2026_10_07_110000:50`, `2026_10_09_120000:66`, `2026_09_19_120000:41`; front end `app/dashboard/attendance/page.tsx:25` (`moduleId '5', menuId '93'`) |
| Attendance Tracking | 100 | `/module/hrit-solutions/attendance-management/attendance-tracking` | `hooks/content-map-m5.ts:78` (`submenuId '100'`) |
| Attendance Reports | 101 | `.../attendance-reports` | `:79` |
| Monthly Attendance Report | 309 | `.../monthly-attendance-report` | `2026_09_19_120000_add_monthly_attendance_report_menu.php:36,38`; `:80` |
| Manage Employee Attendance | **433** (pinned) | `.../manage-employee-attendance` | `2026_10_07_110000_add_manage_employee_attendance_menu.php:49,51` + rights `...110100`, `...110200`; `config/menu_rights_enforcement.php:140`; `hooks/content-map-m5.ts:81` |
| My Office Hours | **434** (pinned, `submenuId` fallback must stay 434) | `.../my-office-hours` | `2026_10_09_120000_add_my_office_hours_menu.php:63-64` + rights `2026_10_09_120100`; `:86`; roles EVERYONE (`gtg-nav-visibility.ts:178`) |
| Shift Master | auto id (not pinned) | `/module/organizational-management/organization-setup/shift-master` | `2026_11_18_100100_add_shift_master_menu.php:23` (rights to administrator, hr_manager, hr_executive), `lib/gtg-navigation.ts:46`, `hooks/content-map-m1.ts:32`, `config/menu_rights_enforcement.php:164` |
| Employee Directory | auto | `/module/organizational-management/user-management/employee-directory` | `lib/gtg-navigation.ts:49`, `config/menu_rights_enforcement.php:61` |
| Department Management | auto | `.../organization-setup/department-management` | anchor of the Shift Master row; never set an anchor to status 0 |
| Centers | auto | `.../organization-setup/centers` | `2027_01_10_090400_add_centers_menu_row.php` |

Role visibility for the attendance rows is in `g2gv0/lib/gtg-nav-visibility.ts:142-178` (`attendance-management` and `attendance-tracking` EVERYONE, `attendance-reports` REPORTING, `manage-employee-attendance` HR_ADMIN, `my-office-hours` EVERYONE). Intelligence Center links: `lib/intelligence-center/coverage-registry.ts:67,77-80`, `domains.ts:100,331`. Onboarding journey step links: `app/Domain/Onboarding/Catalogue/Journeys/Hrms.php:20,28`. Approval point `hrms.attendance.regularisation` opens `.../attendance-tracking` (`DomainApprovalPoints.php:50`). `config/platform_services.php:659` labels `hrms_shifts` under module `organization`.

### 4b. Event names

Audit log (catalogue + route declarations):
- `attendance.shift_created`, `attendance.shift_updated`, `attendance.shift_deleted` - route-declared (`app/Domain/Audit/Routes/Hrms.php:86-88`), catalogue by `$crud('attendance','Shifts','shift','attendance.shift',...)` (`Catalogue/Hrms.php:197`; fields name, code, start, end, break, grace, status).
- `attendance.shift_assigned` - written inside `ShiftController::assign` (`:247,:257`), catalogue `Catalogue/Adoption.php:92` (field `shift`, kind assignment; one event per person up to 200, one summary above).
- `attendance.regularisation_requested`, `attendance.regularisation_withdrawn` - `Routes/Hrms.php:89-90`, `Catalogue/Hrms.php:209-221`.
- `attendance.department_hours_saved` (`Routes/Hrms.php:91`), `attendance.office_hours_request_withdrawn` (`:92`), `department.schedule.applied` (written by `DepartmentScheduleController.php:587-626` with before-image; catalogue `Catalogue/Hrms.php:223`).
- `employee.updated` (`EmployeeChanges::record`, `EmployeeDirectoryController.php:737`; catalogue `Catalogue/People.php:8`, **no roster or shift fields**), `employee.department_assigned/unassigned` (`Adoption.php:75,82`), `hrms.employee_status_changed`, `hrms.employee_invited` (`Routes/Hrms.php:52-53`), `import.users_imported` (`UserImportController.php:153`).

Platform events (`g2g_event` via `EventRecorder`):
- `employee.hired` (`EmployeeFactory.php:122`, catalogue `EventCatalogue.php:72`; automation trigger in `Domain/Automation/Registry/Providers/HrmsProvider.php:32`, onboarding launcher reactor), `employee.role_assigned` (`EmployeeFactory.php:157`, Directory `:776,:947,:1120`, Mobility controllers; `EventCatalogue.php:260`).
- `attendance.corrected` (`AttendanceAdminController.php:195-237` with idempotency key `attendance.corrected:admin:edit:{id}`, regularisation path; `EventCatalogue.php:337`), `attendance.regularisation.decided` (`EventCatalogue.php:334`).
- `attendance.office_hours.requested`, `attendance.office_hours.decided` (`EmployeeScheduleRequestController.php:291,500,581`, idempotency `{type}:{requestId}:{decision|raised}`): **no `EventCatalogue` or audit-catalogue entry** [source]; stored regardless, visibility in the audit UI [unverified].

A merge that renames or drops any of these names breaks the audit module views and the `AuditLogProjector` consumers; add new names, keep the old ones.

## 5. What is free to change vs what must not move

Must not move: every path, verb, gate and key in sections 1a-1e; the legacy GET `/user/add_user/{id}/edit` roster subset until Edit Employee stops using it; the two legacy webClient reports until Attendance Reports moves; menu ids 433 and 434 and all `access_link`s in 4a; the three `config/fields.php` guard entries and `FieldShiftTest` expectations; audit event names in 4b; `saturday_in_date` as a populated `time` column (payroll); `general_data` keys; `hrms_attendances` columns and the missing unique index behaviour.

Free to change (no consumer found): `hrms_in_out_times` (no reader), `App\Models\HrmsAttendance` (root, unused), both `HrmsInOutTime` models, `RosterProvenance::IMPORT` (no caller), `HrmsController::getHolidays/getPresentDays/getAbsentDays/getHalfDays` (empty stubs), `HrmsController::hrmsAttendanceReport` unused locals (`:1219-1223`), `updateEmployeeProfile` in `employee-profile-service.ts:37-45` (posts to a route that answers 405), `hrms.ts` mock types `AttendanceRecord`/`ComplianceItem` (`services/hrms/index.ts:21-37`).
