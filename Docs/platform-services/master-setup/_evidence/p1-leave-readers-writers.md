<!-- Phase 1 evidence agent, Master Setup, 21 Dec 2026. Read-only: no DB query, no git state change, no file edited except this one and p1-encashment-payroll-path.md. Working tree read as-is. -->

# Every reader and writer of leave data (hp_erp Milan-2 + g2gv0 milan1)

**Tags.** `[V path:line]` = I read that line in the working tree. `[I]` = inferred from what I read. `[U]` = could not be verified (needs a DB or the mobile app, neither allowed).
**Snapshot.** hp_erp `0c3649e96` (21 Dec 2026 12:17 IST), g2gv0 `5c97f32f`; `git status --short` taken at about 12:20 with `GIT_OPTIONAL_LOCKS=0` (read-only). The tree moved while I worked (104 lines at first, 136 at the second look): other sessions are adding files all the time.

**Column key.**
- *Tenant*: `Y-tok` = tenant from the Sanctum token (`resolveApiIdentity`); `Y-sess` = session; `REQ` = tenant taken from request input (trusted, not checked); `USER` = no tenant predicate, scoped only through a `user_id` join; `N` = no tenant predicate at all.
- *Dirty*: is the file in the other sessions' `git status`? Result for every leave, payroll and attendance file in this document: **no** (see section 9). Exceptions are marked.
- *Mob*: `M` = the controller has a `type=API` branch that answers through `is_mobile()` (`app/Helpers/helpers.php:17-42` returns JSON when `type=="API"`), which is the mobile/legacy contract. `T` = token JSON used by the Next.js app. The mobile app source is in neither repo, so whether the app really calls each `M` route is `[U]`.
- *R/W*: R reads, W writes, R/W both.

---

## 1. Core business-rule services (`app/Services/Leave`)

| file:line | function | R/W | what | Tenant | Dirty | Mob |
|---|---|---|---|---|---|---|
| `LeaveAnalyticsService.php:30-33` | `leaveYearBounds` | – | Leave year = `Y-04-01` to `(Y+1)-03-31`, hardcoded | n/a | no | T |
| `:36-44` | `leaveTypes` | R | `hrms_leave_types` where status=1, deleted_at null, ordered by `sort_order` | Y (param) | no | T |
| `:51-60` | `leaveTypeIdByCode` | R | resolves a type by its `LTY` code, **falls back to hardcoded primary keys** passed by the caller | Y | no | T |
| `:67-108` | `consumedByType` | R | used days = SUM(`chargeable_days`) of `hrms_emp_leaves` with status IN (approved, pending, approved_lwp), `deleted_at` null, `u.status=1`, `from_date>=Apr1 AND to_date<=Mar31`; `approved_lwp` goes to a synthetic "Leave Without Pay" bucket [V :83,:91-93,:101]. NULL `chargeable_days` counts as 0 (legacy rows never consume) | Y | no | T |
| `:115-194` | `entitlementByType` | R | entitlement per type per employee from `hrms_leave_allocation` (`year = Y` equality, `:141`), department row, employee row overrides; **LTY009 and LTY001 special-cased** (`:135-136`, `:177-189`) with `tbluser.probation_period_to`; cap `MAX_OPENING_LEAVE = 180` (`:24`, `:189`) | Y | no | T |
| `:201-240` | `balancesForEmployee` | R | total / used / remaining; `remaining = total>0 ? total-used : 0` (`:219`); `tbluser` read by id with no tenant (`:203`) | Y except `:203` | no | T |
| `:243-259` | `requestsQuery` | R | base list query, year-bounded, `deleted_at` null | Y | no | T |
| `:273-284` | `requestDays` | R | returns stored `chargeable_days`; falls back to calendar `countDays` only if NULL (`:283`) | n/a | no | T |
| `LeaveDayCounter.php:63-125` | `breakdown`/`daysFor` | R | per-day weight: holiday = excluded, weekly-off weight 0, half = 0.5, half-day request halves the weight (`:116`) | Y | no | T |
| `:138-160` | `weekdayWeights` | R | `hrms_weekdays` (`:144`). **A tenant with no rows gets 1.0 for every day** (`:130-137`) | Y | no | T |
| `:170-209` | `holidayDates` | R | `hrms_holidays`; `FIND_IN_SET(dept, department)` OR blank = org-wide (`:186-191`) | Y | no | T |
| `LeaveApprovalWorkflow.php:192-198` | `settingsChainFor` | R | `hrms_leave_workflow_settings` via model | Y | no | T |
| `:264-305` | `openFor` | W | inserts frozen chain rows into `hrms_leave_approval_steps` | Y | no | T |
| `:340-372` | `conditionContextFor` | R | reads `hrms_emp_leaves` `chargeable_days`, `leave_type_id`, `user_id` to feed condition chains (`leave_days > N`) | Y | no | T |
| `:381-426` `:509-680` `:847-852` | `reopenFor` / `recordDecision` / `closeOpenSteps` | W | step rows only. **Nothing in this class writes `hrms_emp_leaves.status`**: the only touches are the reads at `:342` and `:997` [V grep]. So an SLA `auto_approve` (`:797-845`, off by default `config/leave.php:31`) closes the step and leaves the request `pending` [I] | Y | no | T |
| `:861-1050` | `escalateOverdue` | R/W | steps joined to `hrms_emp_leaves` where `l.status='pending'`, `l.deleted_at` null (`:996-1003`) | Y | no | T |
| `LeaveNotifier.php`, `Notifications/RecipientResolver.php:234,273` | notify | R | steps + one `hrms_emp_leaves.user_id` lookup | Y | no | T |

## 2. New API controllers (`app/Http/Controllers/Api/Leave`, routes `routes/api.php:1124-1192`)

All resolve tenant from the token through `ResolvesLeaveContext::leaveContext` (`:105-122`). Year: `syear`/`year` param, else April rule (`:129-141`). The FE sends `syear` = `school_setup.syear` from login (`authController.php:572,712`; `g2gv0 lib/laravel-context.ts:56,73`).

| file:line | function | R/W | what | Tenant | Dirty | Mob |
|---|---|---|---|---|---|---|
| `Concerns/ResolvesLeaveContext.php:119-120` | `leaveContext` | – | `from = Y-04-01`, `to = (Y+1)-03-31` for every leave API controller | Y | no | T |
| `:140` | `normaliseLeaveYear` | – | default year `date('n')>=4 ? date('Y') : date('Y')-1`; server tz is UTC (`config/app.php:86` per cold review 07 B9) | n/a | no | T |
| `Concerns/ResolvesLeaveAuthority.php:100` | `leaveAuthority` | R | `hrms_leave_role_permissions` by role name; also used by attendance regularisation and office-hours requests (`AttendanceRegularisationApiController.php:44`, `EmployeeScheduleRequestController.php:70`), `LeavePolicy.php:19`, `LeaveDecisionAuthority.php:25` | Y | no | T |
| `LeaveRequestApiController.php:51-117` | `index` | R | list, scoped by `applyLeaveScope`, year-bounded | Y | no | T |
| `:123-177` | `show` | R | one request + `balancesForEmployee` (`:156`) | Y | no | T |
| `:182-488` | `store` | R/W | year check `:264`; `chargeable_days` from `LeaveDayCounter` `:275-292`; overlap `:297-315`; **balance check only if `$entitled > 0`** `:347`; payload `status='pending'` + `chargeable_days` `:362-376`; upsert on same start date incl. `sent_back` `:411-445`; opens chain `:434-451`. No transaction, no row lock | Y | no | T |
| `:492-722` | `decision` | R/W | status guard `pending` only `:544`; permission `:561`, scope `:566`, no self-approval `:575`; chain step `:596-689`; final write via `applyDecision` `:691` | Y | no | T |
| `:729-880` | `bulkDecision` | R/W | same, many ids | Y | no | T |
| `:915-982` | `cancel` | W | status `approved`/`approved_lwp` only, and only before `from_date` (`:945-959`) -> `cancelled`; balance returns "on its own" because status leaves CONSUMING (`:905-908`) | Y | no | T |
| `:984-1039` | `destroy` (withdraw) | W | pending only, owner only; **soft delete** `deleted_at` (`:1027-1030`) | Y | no | T |
| `:1065-1112` | `applyDecision` | W | `UPDATE ... WHERE id AND sub_institute_id`, **no `status='pending'` predicate** (`:1099-1102`) | Y | no | T |
| `:1317-1352` | `transform` | R | `requestDays` for display | Y | no | T |
| `LeaveDashboardController.php:26-80` | `index` | R | counts by status; `on_leave_today`; **`available_balance` = `balancesForEmployee(...)['overall']['remaining']`** (`:57-62`) | Y | no | T |
| `:86-135` `:137-177` `:179-215` | `trend`/`departmentSummary`/`typeDistribution` | R | counts by status, `DATE_FORMAT(from_date,'%Y-%m')`, 12 months of the April-March year | Y | no | T |
| `:219-262` | `upcomingHolidays` | R | `hrms_holidays` (`:228`) | Y | no | T |
| `LeaveOptionsController.php:96-128` | `balances` | R | `balancesForEmployee` for one subject | Y | no | T |
| `LeaveReportApiController.php:105` | `DAYS_EXPR` | R | SQL copy: `COALESCE(chargeable_days, (DATEDIFF+1)*day_type)` | Y | no | T |
| `:115-185` | `summary` | R | counts + `SUM(DAYS_EXPR)` for approved, pending, approved_lwp (`:133`) | Y | no | T |
| `:187-245` | `register` | R | one row per request | Y | no | T |
| `:246-341` | `balance` | R | `entitlementByType` + `consumedByType`; **`remaining = total>0 ? total-used : 0`** repeated at `:319` | Y | no | T |
| `LeaveTypeApiController.php:32-89` | `index` | R | types + department allocation grid; returns `carry_forward` (`:66`) | Y | no | T |
| `:91-224` | `store` | W | insert/update type; **`carry_forward` saved (`:121,:163`) but read by nothing that computes** | Y | no | T |
| `:226-276` `:278-329` | `toggleStatus`/`destroy` | W | status flip / soft delete (`:316-319`); delete refused if used unless `force` (`:302-313`) | Y | no | T |
| `:331-342` | `nextLeaveTypeCode` | R | next `LTY` number per tenant | Y | no | T |
| `:348-390` | `syncAllocation` | W | **writes `hrms_leave_allocation` department rows** for the type's quota (side effect of saving a type) | Y | no | T |
| `LeaveAllocationApiController.php:56-135` | `index` | R | grid + employee overrides + headcount | Y | no | T |
| `:141-262` | `save` | W | whole grid for a year; value<=0 soft-deletes (`:211-221`); inserts `employee_id` NULL | Y | no | T |
| `HolidayApiController.php:23-70` `:73-126` `:128-185` `:187-230` | holidays CRUD | R/W | `hrms_holidays`; empty `department` = org-wide, stored as `''` (`:350-352`) | Y | no | T |
| `:233-258` `:261-320` | `weekdays`/`storeWeekdays` | R/W | `hrms_weekdays` | Y | no | T |
| `LeaveWorkflowApiController.php:32-130` `:132-243` | workflow/roles | R/W | `hrms_leave_workflow_settings`, `hrms_leave_role_permissions` | Y | no | T |
| `LeaveDistributionApiController.php:26-78` | `index` | R | latest leave per user, join fixed to `lt.id = l.leave_type_id` (`:54`) | Y | no | T |
| `Api/MyHrController.php:157-215` | `summary` | R | `balancesForEmployee` (`:163`) for the signed-in user, own `leaveYear()` copy (`:705-715`) | Y | no | T |

## 3. Legacy controllers (web.php, hrms.php, api.php)

| file:line | function | R/W | what | Tenant | Dirty | Mob |
|---|---|---|---|---|---|---|
| `leave/ApplyLeaveController.php:49-91` | `index` | R | leave types, **history bounded by hardcoded `-04-01`/`-03-31` (`:76-77`)**, and the four `general_data` keys returned to the client (`:81-84`) | Y (`apiTenantId`) | no | M |
| `:130-154` | `getHolidays` | R | `hrms_holidays` (`:140`) | **Y-sess only** (`:132`) | no | – |
| `:156-253` | `store` | W | insert/update `hrms_emp_leaves` with **no `chargeable_days`, no validation, no overlap, no balance, no status** (`:205-246`); forces `$type="API"` at `:183` so it always answers JSON | Y (`apiTenantId` `:178`) | no | M |
| `:352-382` | `getYearwiseleave` | R | year bounds `-04-01/-03-31` (`:375-376`) | Y | no | M |
| `:384-421` | `updateLeave` | W | status -> `cancelled` by id+tenant (`:402-411`); **no check that the caller owns it, no `from_date` rule** | Y | no | M |
| `:256-266` | `importOldLeave` | W | `Excel::import(new LeaveImport)`; **`App\Imports\LeaveImport` does not exist** (`:6`; `app/` has no `Imports` dir) so the route fails [V ls] | – | no | – |
| `leave/LeaveAuthorisationController.php:25-110` | `index`/`leaveAuthorisation` | R | leaves for approval; tenant from **request input when `type=API`** (`:30,72`) | **REQ** | no | M |
| `:113-176` | `leaveAuthorisationStore` | W | `UPDATE hrms_emp_leaves SET status=... WHERE id` **by id only** (`:153-163`); returns inside its loop (`:166-169`); no permission, scope, chain or status guard | **REQ + N** | no | M |
| `leave/LeaveTypeController.php:41-80` `:92-180` `:222-263` | CRUD | R/W | writes `leave_type_id` code **from the request** (`:147`), resurrects deleted rows (`deleted_at=>null` `:154`); does not touch `carry_forward` | Y | no | M |
| `leave/HolidayController.php:61-97` `:116-186` `:223-260` `:262-340` | CRUD + `storeWeekdays` | R/W | `hrms_holidays` (requires non-empty `department` array `:143`, writes a single day with `department` CSV `:158`, `day_type='Full'` `:162`), `hrms_weekdays` (`:311-336`) | Y | no | M |
| `leave/leave_report/LeaveReportController.php:136-229` | `leaveReportShow` | R | date-overlap list; tenant from request when `type=API` (`:139`) | **REQ** | no | M |
| `leave/leave_summary_report/LeaveSummaryReportController.php:77-241` | `leaveSummaryReportShow` | R | **second, legacy balance**: allocation read `:106,:182-199`; used days = `countDays(...,'')` calendar days (`:155,:165`); `leave_type_id=>9` and `=>1` hardcoded (`:188,:194`); `LTY009`/`LTY001` (`:209-218`); cap 180 (`:140,:223`); year `-04-01/-03-31` (`:126-127`) | Y | no | M |
| `:245-278` | `leaveLists` | R | same year bounds (`:266-267`) | Y | no | M |
| `leave/leaveEncashmentController.php:161-319` | `index` | R | third, separate balance + gross/31; see File 2 | **REQ** (`:168-171`) | no | M |
| `:321-363` | `store` | – | writes nothing | **REQ** | no | M |
| `HRMS/HrmsLeaveController.php:20-72` | `index` | R | allocation list | **REQ** (`:22,:27`) | no | M |
| `:94-157` `:160-200` | `store`/`insertData` | W | `hrms_leave_allocation`; tenant from token or session (`:109`). **`department_id=="All"` branch iterates `hrms_leave_allocation` rows and uses their `id` as a department id** (`:126-129`) | Y | no | M |
| `:220-277` `:279-293` | `update`/`destroy` | W | `UPDATE ... WHERE id` and **hard `DELETE ... WHERE id`** with no tenant (`:246-262`, `:287`) | **N** | no | M |
| `HRMS/HrmsController.php:1270-1345` | `generalSettingIndex` | R | the five `general_data` leave keys (`:1304-1328`) and `whereNotIn('leave_type_id',['LTY001','LTY009'])` (`:1312`) | Y | no | M |
| `:1350-1660` | `generalSettingStore` | W | writes `sandwich_leave` (`:1402-1420`), `casual_leave_apply` (`:1423-1442`), `half_days_allowed` (`:1444-1470`), `earned_leave_apply` (`:1473-1490`), `sat_late_day` (`:1642-1660`). Route group `hrit.role:admin,hr,executive,auditor` (`routes/hrms.php:158,197-198,210`) | Y | no | M |
| `:1118-1263` | `hrmsAttendanceReport` | R | `hrms_emp_leaves` joined, **no status filter, no `deleted_at`** (`:1176-1185`); holidays whole-inside range (`:1187-1191`) | Y | no | M |
| `:1877-2050` | `departmentAttendanceReportCreate` | R | leaves `status='approved'` only (`:1923-1924`); holiday join `hh.department = hd.id` exact match (`:1943-1948`); half-day count by id list (`:1964`) | Y | no | M |
| `:2224-2460` | `multipleAttendanceReportCreate` | R | leaves **no status, no `deleted_at`** (`:2342-2354`); holidays whole-inside (`:2357-2361`) | Y | no | M |
| `:2534-2650` | `DaywiseAttendanceportCreate` | R | holidays (`:2568-2572`), leaves with **no status, no `deleted_at`**, `oRwhereBetween` (`:2583-2587`) | Y | no | M |
| `HRITDashboard/LeaveDistribution.php:57-67` | `leaveDistribution` | R | latest leave per user via `MAX(id)`, **no `deleted_at`, no status; joins `lt.leave_type_id = l.leave_type_id` (code to int) so the type name never resolves** (`:64`); route `routes/api.php:1113` | via `u` | no | T |

**Routes (legacy):** `routes/web.php:181` `leave-type`; `:187` `holiday`; `:188` `leave-apply` (resource); `:189-199` `get-employees`, `my-leave`, `my-leave-update`, `get-leave`, `import-leave`, `holiday.weekdays`, `getHolidays`; `:202-204` `leave-authorisation`, `show-leave-authorisation`, `leave-authorisation-store`; `:207-209` `leave-report*`, `get-emp-list`; `:212-216` `leave-summary-report*`, `emp-list`, `leavelist`. `routes/hrms.php:29,35-36` `hrms/holiday`, `holiday_weekdays`; `:197-198` `hrms-general-setting`, `…/store`; `:233` `hrms/designation_leave` (resource -> `HrmsLeaveController`); `:234` `hrms/leave_encashment` (resource -> only `index`/`store` exist). `routes/api.php:477` `POST /api/designation_leave` (`api.token`). The `resources/views` tree has no `leave/` folder and `HRMS/` holds only `department` [V ls], so the non-API branch of every legacy leave controller has no Blade to render; **all live traffic is the `type=API` JSON branch** [I].

## 4. Attendance, which reads leave as an overlay

| file:line | function | R/W | what | Tenant | Dirty | Mob |
|---|---|---|---|---|---|---|
| `Api/Attendance/AttendanceTrackingApiController.php:852-884` | `leaveDates` | R | leave days for the calendar: **`status='approved'` only, so `approved_lwp` is missing**; `deleted_at` null (`:859-860`) | Y | no | T |
| `:889-915` | `holidayDates` | R | blank/`0` department = org-wide (`:894-903`) | Y | no | T |
| `:257-300` | calendar loop | – | weekly off from per-employee `tbluser` flags, else "all but Sunday" (`:256-272`); order punch, leave, absent (`:276-285`) | Y | no | T |
| `:541-560` | `myRequestSummary` | R | pending/approved/rejected counts | Y | no | T |
| `Api/Attendance/AttendanceDashboardApiController.php:231-340` | `kpi` | R | **April-March window built from `Carbon::now()->year` (wrong Jan-Mar)** `:312-314`; `status='approved'` only; `SUM((DATEDIFF+1)*day_type)` no `deleted_at`, no `chargeable_days`; **entitlement assumed 30 days per employee** (`:335-336`) | Y | no | T |
| `Api/HRITDashboard/AttendanceApiController.php:183-285` | `KPI` | R | same code duplicated (`:249-272`), route `routes/api.php:1102` | Y | no | T |
| `:289-420` | `employeeMonthlyReport` | R | approved leaves (`:365-373`, status filter `:369`), holidays (`:413`) | Y | no | T |
| `Api/Attendance/AttendanceAdminController.php:437-502`, `DepartmentScheduleController.php`, `EmployeeScheduleRequestController.php` | rosters | R/W | weekly-off store #2: `tbluser` weekday flags (not `hrms_weekdays`) | Y | no | T |
| `Services/Dashboard/WorkforceTrendService.php:126-148` `:217-246` | `weeklyPattern`/`leaveDays` | R | `hrms_weekdays`, `hrms_holidays`, approved+lwp leave days in a calendar month | Y | no | T |

## 5. Payroll (details in `p1-encashment-payroll-path.md`)

| file:line | function | R/W | what | Tenant | Dirty | Mob |
|---|---|---|---|---|---|---|
| `Payroll/PayrollController.php:3901-4154` | `getTotalDays` | R | leave query **no tenant, no `deleted_at`, status != cancelled, raw SQL interpolation** (`:4020-4027`); paid = approved+pending (`:4030,:4047-4055`); lwp only `approved_lwp` (`:4057-4063`); Sunday-only weekly off (`:3922-3928`); holidays by `FIND_IN_SET` on a non-blank CSV (`:3932-3937`) | USER | no | M (`type=API`) |
| `:2114-2294` | `monthlyPayrollPdf` | R | recomputes **LWP = daysInMonth − getTotalDays** live (`:2195-2199`); called by HR route and by `MyHrController.php:118-119` | Y | no | M |
| `:2356-2527` | `payrollReport` | R | its own `countDays` calendar-day sums, `status != cancelled`, no `deleted_at` (`:2413,:2438,:2449`) | Y | no | M |
| `:2778-2930` `:2932-3080` `:3257-3640` | create / `getEmpMonthlyData` / store | R/W | consume `getTotalDays`; saved rows keep stored `total_day` | Y | no | M |

## 6. Dashboards and other service-layer readers

| file:line | function | R/W | what | Tenant | Dirty | Mob |
|---|---|---|---|---|---|---|
| `Services/Dashboard/MeDashboardService.php:671-741` | `leave` | R | **a different entitlement rule**: year = latest allocation year `<= date('Y')` (`:678-682`), personal else department sum (`:708-727`); returns `allocated_days` only, no used/remaining; pending = `LOWER(status) IN ('pending','applied','')` (`:703-706`) | Y | no | T |
| `HrDashboardService.php:191-193` `:195-197` `:359-363` `:456-461` | pending count, holidays | R | `LOWER(status)='pending'`, `deleted_at` null | Y | no | T |
| `DashboardActivityFeed.php:92-106` | `leaveDecisions` | R | approved/rejected, newest | Y | no | T |
| `Services/Group/GroupOverviewService.php:51` | group card | R | reads the HR dashboard's `pending_leave_requests` figure (no table) | Y | no | T |
| `Domain/Onboarding/Catalogue/Journeys/Hrms.php:48,61,74,131` | setup proofs | R | step "done" when `hrms_leave_types`/`hrms_holidays`/**`hrms_leave_allocation >= 1 row`**/`hrms_emp_leaves` has rows | Y | **yes: untracked `app/Domain/Onboarding/`** | – |

## 7. AI, intelligence, audit, graph, platform approvals

| file:line | function | R/W | what | Tenant | Dirty | Mob |
|---|---|---|---|---|---|---|
| `Domain/AI/Examples/Sources/HritSources.php:34-50` | `hrms.leave_types` | R | includes `carry_forward` | Y | no | – |
| `:57-75` `:77-92` | holidays / weekdays | R | | Y | no | – |
| `:94-117` | `hrms.leave_allocation` | R | SUM per year/type: "total_days_granted" | Y | no | – |
| `:119-148` | role permissions / workflow settings | R | | Y | no | – |
| `:328-345` | payroll deductions | R | `hrms_emp_payroll_deduction` totals | Y | no | – |
| `Domain/AI/Reports/ModuleDataSourceCatalog.php:722-760` | `hrms.leave_requests` | R | `chargeable_days`, status as stored, `deleted_at` null | Y | no | – |
| `Domain/AI/Examples/Sources/DashboardSources.php:51-53` `:149` | pending approvals, holidays | R | | Y | no | – |
| `Domain/Intelligence/Detectors/Hr/LeaveAttentionDetector.php:59-117` | detector | R | steps overdue; excludes deleted leave | Y | no | – |
| `Domain/Automation/Approval/DomainApprovals.php:179-190`, `DomainApprovalPoints.php:156-170` | "My approvals" | R | steps ⨝ leaves, pending only | Y | no | T |
| `Services/Graph/GraphSchema.php:411-423` | graph projection | R | `hrms_emp_leaves` -> `LeaveRequest` node, `days = chargeable_days` | outbox | no | – |
| `Services/Fields/Policies/LeavePolicy.php:52`, `config/fields.php:424-498` | custom fields | R | leave request/type/holiday custom fields (write to the fields store, not to leave tables) | Y | no | T |
| `Domain/Audit/Catalogue/Adoption.php:105-170` | audit catalogue | – | `leave.*` event definitions incl. `carry_forward`; write floor covers `Api\\Leave`, `Payroll`, `Controllers\\HRMS` (`config/audit.php:178`) | – | **adjacent files dirty** (`config/audit.php`, `ChangeFloor.php`, `AuditChangeFloor.php`) | – |
| `Services/Platform/WorkflowConditionEvaluator.php:12-13`, `WorkflowChainSelector.php:102` | chain conditions | R | `leave_days`, `leave_type_id`, `department_id` fed by `conditionContextFor` | Y | no | – |
| `Services/Org/DepartmentMergeService.php:67-68,642-675` | merge | W | repoints `hrms_emp_leaves.department_id`, `hrms_leave_allocation.department_id`, rewrites `hrms_holidays.department` CSV | Y | no | – |
| `Console/Commands/DepartmentsDedupe.php:61-62` | dedupe | W | same table list | Y | no | – |

## 8. Console, scheduler, seeders, imports, public scripts

| file:line | what | R/W | Tenant | Dirty |
|---|---|---|---|---|
| `Console/Commands/EscalateOverdueLeaveApprovals.php`, `routes/console.php:302-307` | `leave:escalate` hourly (the **only** scheduled leave command; no accrual, rollover or carry-forward job exists) | R/W steps | Y | no |
| `Console/Commands/SchedulerPreflightCommand.php:164-171` | counts steps waiting >24h | R | Y | no |
| `database/seeders/TblMenuMasterSeeder.php:1422` | menu row 138 "Leave Encashment" (tenants "1,2,3") | W menu | – | no |
| `database/seeders/*` (Performance, Competency, Tenant6*, TblUser, AgenticCatalogue) | matched "leave" only as a word; **no seeder writes leave tables** [V rg] | – | – | no |
| `public/excel_upload/Import_xlsx_data.php:113,152` | generic importer maps `hrms_emp_leaves.user_id` | W | N [I] | no |
| `public/custom_queries.txt:125-128` | a pasted SQL note: seeds `hrms_leave_allocation` for tenant 47 from `tbluser.openingleave`, leave type pk 9, year 2024 | – | – | no |
| migrations that shaped the data | `2026_07_25_100300` carry_forward; `…100400` status enum; `2026_09_05_160000` chargeable_days backfill; `…190000` steps; `2026_10_07_120000` department schedules | – | – | no |

## 9. `general_data` keys and other legacy leave inputs

| key / column | written | read | enforced server-side? |
|---|---|---|---|
| `general_data.sandwich_leave` | `HrmsController.php:1402-1420` | `HrmsController.php:1304`, `ApplyLeaveController.php:81` (returned to client) | **No.** Payroll runs the sandwich rule unconditionally (`PayrollController.php:4100-4101`) |
| `casual_leave_apply` | `:1423-1442` | `HrmsController.php:1306`, `ApplyLeaveController.php:82` | No |
| `earned_leave_apply` | `:1473-1490` | `HrmsController.php:1310`, `ApplyLeaveController.php:83` | No |
| `half_days_allowed` | `:1444-1470` (also stores `extra_field1 = $leaveIds`) | `HrmsController.php:1328`, `ApplyLeaveController.php:84` | No |
| `sat_late_day` | `:1642-1660` | `PayrollController.php:4106-4118` | **Yes, payroll only** |
| `tbluser.openingleave`, `CL_opening_leave`, `probation_period_from/to` | user/onboarding screens | `leaveEncashmentController.php:184,218,275`, `LeaveSummaryReportController.php:116` (selected), `LeaveAnalyticsService.php:124,164` (`probation_period_to` only) | partly |

## 10. Hardcoded leave year, `LTY` codes and primary keys (complete list)

| place | what |
|---|---|
| `ResolvesLeaveContext.php:119-120,140` | April-March window and default year for **every** leave API controller |
| `LeaveAnalyticsService.php:30-33` | same, used for all consumed / entitlement / list queries |
| `MyHrController.php:705-715` | a second copy of the same rule |
| `ApplyLeaveController.php:76-77,375-376`; `LeaveSummaryReportController.php:126-127,266-267` | `-04-01`/`-03-31` string concatenation |
| `leaveEncashmentController.php:194-210` | April start computed from "today" |
| `AttendanceDashboardApiController.php:312-314`, `HRITDashboard/AttendanceApiController.php:249-251` | `Carbon::now()->year` + April-March: wrong in Jan-Mar |
| `MeDashboardService.php:678-682` | **calendar** year `date('Y')` as the cap for the allocation year |
| `PayrollController.php:2375-2377,2832-2834,2937-2938,3292-3294` + `Traits/Helpers.php:77-80` | payroll year = FY start year, Jan-Mar stored as year+1 |
| `Traits/Helpers.php:82-99` | **`getYears()` = 2021-2025 and `getPairYears()` = 2021-2022 .. 2025-2026, fixed lists** feeding the legacy leave summary/apply screens and the payroll year dropdowns (`PayrollController.php:1508`) |
| `LeaveAnalyticsService.php:135-136,177-189` | `LTY009` (earned), `LTY001` (casual), fallback pk **9 / 1** |
| `LeaveSummaryReportController.php:188,194,209-218` | pk **9 / 1** hardcoded, `LTY009`/`LTY001` |
| `leaveEncashmentController.php:272` | `LTY001` |
| `HrmsController.php:1312` | excludes `LTY001`,`LTY009` from the "other types" list |
| `LTY004` | **no occurrence** in `app`, `routes`, `config`, `database/seeders`, `tests` [V rg]. Only `LTY001`/`LTY009` are special-cased |
| `LeaveAnalyticsService.php:24` | cap 180 days; `LeaveSummaryReportController.php:140,223` same |
| `AttendanceDashboardApiController.php:335-336`, `HRITDashboard/AttendanceApiController.php:268-269` | "ASSUMING 30 LEAVE DAYS PER EMPLOYEE" |
| `g2gv0 components/domain/hrms/hrit/leave-management/leave-reports/services/leave-reports-data.ts:132-141` | default report range from 1 April |
| `g2gv0 lib/mcp/server/sql/leaveSqlUtils.ts` (`getYearFromDate`) + `leaveBalanceQueries.ts:22,89` | allocation year = calendar year of the report start date |

## 11. g2gv0 (milan1)

| file:line | function | R/W | what | Dirty |
|---|---|---|---|---|
| `services/hrms/leave.ts:499-775` | `leaveService` | R/W | every call to `/api/leave/*` incl. `/balances` (`:544`), `/requests` (`:551,:574`), `/decision` (`:592`), `/leave-types` (`:685-713`), `/allocations` (`:533-537`), `/weekdays` (`:745-747`), `/workflow` (`:754`), `/roles` (`:769-771`) | no |
| `hooks/use-leave.ts:98-218` | `useLeaveDashboard` | R | `getBalances` (`:127`) -> dashboard balance cards | no |
| `hooks/use-leave.ts:353-460` | apply / decide / withdraw / cancel | W | | no |
| `hooks/use-leave.ts:560-575` | reports | R | summary + register + balance | no |
| `hooks/use-leave.ts:618-675` `:683-712` | types, holidays, weekdays | R/W | | no |
| `components/domain/hrms/hrit/leave-management/services/leave-mappers.ts:125-181` | `available_balance`, `mapBalanceSnapshot` | R | KPI + balance snapshot (display only) | no |
| `leave-dashboard/components/LeaveBalanceSnapshot.tsx:27-70` | balance bars (used / total) | R | | no |
| `leave-requests/components/LeaveRequestDetailsDrawer.tsx:138,296-299` | per-type balances from request detail | R | | no |
| `leave-requests/components/LeaveApplyDrawer.tsx:82,210` | apply form; sends `dayType`, no client-side day counting or balance check | W | | no |
| `leave-reports/page.tsx:373-383`, `components/LeaveReportsSections.tsx:447-471` | balance report table + CSV | R | | no |
| `leave-reports/services/leave-reports-data.ts:132-141` | April range default | – | | no |
| `leave-configuration/page.tsx:46-69`; `components/LeaveTypesTab.tsx`, `EntitlementsTab.tsx:226-238`, `HolidayCalendarTab.tsx`, `ApprovalWorkflowTab.tsx`, `RolesAccessTab.tsx` | config tabs | R/W | `carryForward` + `annualQuota` per type; department x type grid; weekly-off; **no UI for `general_data` keys** | no |
| `components/domain/hrms/hrit/my-hr/page.tsx:125,171,280-298`; `services/hrms/my-hr.ts:82` | My HR | R | `leave_balances` from `/api/my-hr/summary` | no |
| `components/domain/main-dashboard/me/me-dashboard.tsx:1013-1037`; `types/me-dashboard.ts:261` | Me dashboard | R | "Entitlement {year}" = `allocated_days`, plus the allocation note | no |
| `hooks/use-attendance.ts:29,142,165-166` | attendance page | R | `leaveBalance` + `getUpcomingHolidays` | no |
| `components/domain/hrms/hrit/attendance-management/**` (tracking calendar, month grid, monthly report, `shared/attendance-day-status.ts:44`) | attendance | R | `leave` day state (only "approved") | no |
| `lib/chat-actions/g2g/actions-hrit.ts:1-25` | AI chat actions | W | `apply_leave`, `decide_leave` call the same `/api/leave/*` | no |
| `lib/ai/backend/module-catalog.ts:168-347` `directory.service.ts:100` | AI data tools | R | `/leave/*` endpoints | no |
| **`lib/mcp/server/sql/leaveBalanceQueries.ts:10-128`** | **MCP `leave_balance_risk`, `leave_type_exhaustion`** | R | **a fourth balance**: `allocation(year=calendar year of start date)` minus `weighted days` (DATEDIFF+1 x day_type) of every status except `rejected` (`leaveSqlUtils.ts:buildNotRejectedClause`); **no `sub_institute_id` anywhere in `lib/mcp`**, so the SQL spans all tenants; uses `WITH` (CTE), which MariaDB 10.1 does not support | no |
| `lib/mcp/server/sql/leaveConsumptionQueries.ts`, `leaveUtilizationQueries.ts`, `employeeLeaveQueries.ts`, `departmentLeaveQueries.ts`, `leavePatternQueries.ts` | 12 more analytics queries | R | same family, same absence of tenant scope; connect straight to MariaDB with `DB_HOST/DB_USER/...` (`lib/mcp/server/datasource/mariadb.ts:27-60`) | no |
| `app/api/mcp/queryBusinessData/route.ts:1-60` | the HTTP entry | – | zod-validates `analysisType` and dates; **no session or tenant check in this file** [V]; a Next middleware may exist `[U]` | no |

## 12. Route to controller map for every leave route

`routes/api.php` (token, Next.js): 
`1126 GET /api/leave/dashboard` LeaveDashboardController@index | `1127 /trend` @trend | `1128 /department-summary` | `1129 /type-distribution` | `1130 /holidays/upcoming` @upcomingHolidays | `1133 /options` LeaveOptionsController@index | `1134 /balances` @balances | `1137 GET /requests` LeaveRequestApiController@index | `1138 POST /requests` @store | `1139 POST /requests/bulk-decision` | `1140 GET /requests/{id}` @show | `1141 POST /requests/{id}/decision` | `1148 POST /requests/{id}/cancel` | `1149 DELETE /requests/{id}` @destroy | `1154-1157 /reports/{catalog,summary,register,balance}` LeaveReportApiController | `1160-1164 /leave-types` GET, POST, PUT {id}, PATCH {id}/status, DELETE {id} LeaveTypeApiController | `1167-1170 /holidays` GET, POST, PUT {id}, DELETE {id}; `1171-1172 /weekdays` GET, POST HolidayApiController | `1181 GET /allocations`, `1182 PUT /allocations` LeaveAllocationApiController | `1185-1188 /workflow` GET, PUT; `/roles` GET, PUT LeaveWorkflowApiController | `1192 /distribution` LeaveDistributionApiController | `1113 GET /api/leave-distribution` HRITDashboard\LeaveDistribution@leaveDistribution | `477 POST /api/designation_leave` HrmsLeaveController@store (api.token) | `3868 GET /api/my-hr/summary` MyHrController@summary | `3870 GET /api/my-hr/payslips/{month}/{year}/pdf` MyHrController@payslipPdf | `1102 /KPI-HRITDashboard` HRITDashboard\AttendanceApiController@KPI | `1109 /employee-attendance-monthly-report` @employeeMonthlyReport | `1211,1225` attendance tracking | `1262-1263 /weekly-summary, /kpi` AttendanceDashboardApiController | `3825-3827,3845-3847` HR and Me dashboard (summary, signals).
`routes/web.php` and `routes/hrms.php`: listed in section 3.

## 13. Tests that pin any of this

**hp_erp/tests (PHPUnit)** - none pins balance, day counting or payroll days. [V rg: no hit for `LeaveAnalyticsService`, `LeaveDayCounter`, `getTotalDays`, `balancesForEmployee`, `chargeable_days` in `tests/` outside fixtures]

| test | what it pins |
|---|---|
| `Feature/Leave/LeaveApprovalCharacterisationTest` | chain resolution (settings ladder vs platform chain), conditions (`leave_days`, type, dept), freeze per request, step decisions incl. `approved_lwp` echo (`:409`), send-back/reopen, escalation. Does **not** touch balance or `hrms_emp_leaves.status` writes |
| `Feature/Automation/DomainApprovalsTest` | "My approvals" lists leave steps by the module's own rule; closed/deleted leave not listed (`:259`) |
| `Unit/Intelligence/Hr/LeaveAttentionDetectorTest` | overdue steps, tenant isolation, deleted leaves excluded (`:176`), non-pending not counted (`:226`) |
| `Unit/Intelligence/Adversarial/*` (TenantIsolation, RoleScope, QueryCountBounds, ReadOnlySql, DataIntegrity) + `Intelligence/Fixtures/HrTables.php` | tables exist in fixtures; detectors never throw |
| `Feature/Fields/LeaveFieldsTest`, `FieldLeaveTypeTest`, `FieldHolidayTest`, `FieldRegistryTest`, `ListFilterTest`, `Platform/FieldSettingsCharacterisationTest` | custom fields on leave request / type / holiday; routes; tenant and role rules. `LeaveFieldsTest.php:147` writes `leave_type_id='LTY001'` |
| `Feature/ModuleDataSourceExactCountTest` | `hrms.leave_requests` AI source counts |
| `Feature/OngoingCountsTest`, `OngoingCountersWorld.php`, `GroupOverviewTest` | pending-leave figure on dashboards / group card |
| `Feature/SchedulerPreflightTest` | steps-waiting counter (`hrms_leave_approval_steps`) |
| `Feature/Platform/Ws021ChainVoidedTest`, `ApprovalEngineCharacterisationTest`, `Support/BuildsDomainApprovalWorld.php`, `Support/Sb0Fixtures.php` | chain behaviour |
| `Unit/Graph/GraphSchemaTest` | `hrms_emp_leaves` is one of the 48 projected tables |
| `Unit/Onboarding/CatalogueIntegrityTest` (untracked) | proof tables/columns exist, incl. `hrms_leave_types` (`:284-288`) |
| `Security/DirectCallers/GroupXPayrollTest` | payroll **entry points refuse bad tokens** only; no arithmetic |
| `Unit/Audit/AuditChangeFloorTest` | write floor |
| `phpunit.xml:32-33` | runs on in-memory SQLite: no `FIND_IN_SET`, no row locks (cold review 07 B5) |

**g2gv0 `lib/**/*.test.*`:** `lib/fields/leave-apply-drawer.test.tsx`, `lib/fields/leave-apply-request.test.tsx`, `lib/leave/leave-type-custom-fields.test.tsx`, `lib/leave/holiday-custom-fields.test.tsx` (custom fields in the leave dialogs only); `lib/platform/my-approvals-screen.test.tsx`, `lib/chat-actions/g2g/actions-modules.test.ts`, `lib/intelligence-center/*` (navigation/links). **No test pins the dashboard balance cards, `mapBalanceSnapshot`, the reports balance table, the MCP SQL, or the April-March range.**

## 14. MUST PATCH or be fed by a facade (engine-on organisation must see ONE balance)

**A. Balance read seam (feed these from one facade, `[I]` design):**
1. `LeaveAnalyticsService::entitlementByType`, `consumedByType`, `balancesForEmployee` (`:115,:67,:201`). Five token-API callers reach the number through here: `LeaveRequestApiController::show` (`:156`) and `store` (`:322`), `LeaveDashboardController::index` (`:57`), `LeaveOptionsController::balances` (`:114`), `LeaveReportApiController::balance` (`:256,:263`), `MyHrController::summary` (`:163`). Patch once, five consumers follow.
2. `ResolvesLeaveContext.php:119-120,140` + `LeaveAnalyticsService::leaveYearBounds` + `MyHrController::leaveYear` (`:705-715`): the cycle. Without this a non-April cycle is cut off (store refuses dates outside the year, `:264`).
3. `LeaveRequestApiController::store` `:347` (enforce even when entitlement 0 for engine orgs), `:362-376` (stamp `chargeable_days`, paid/LOP), `applyDecision :1099-1102` (add `status='pending'` predicate), and a lock at `:297-360` (no transaction today).

**B. Other balance numbers that would disagree if left alone:**
4. `MeDashboardService::leave` (`:671-741`) - different year rule, shows allocation only.
5. `AttendanceDashboardApiController::kpi` (`:312-340`) and `HRITDashboard\AttendanceApiController::KPI` (`:249-285`) - fixed 30 days, calendar-year bug.
6. `LeaveSummaryReportController::leaveSummaryReportShow` (`:77-241`) - legacy balance with pk 9/1; `leaveEncashmentController::index`.
7. `HritSources.php:94-117` (AI says "total_days_granted" from the allocation table) and `ModuleDataSourceCatalog.php:722-760`.
8. **g2gv0 `lib/mcp/server/sql/*` (14 queries) and `app/api/mcp/queryBusinessData/route.ts`**: re-implements balance in SQL, ignores tenant.
9. `Domain/Onboarding/Catalogue/Journeys/Hrms.php:74` - the "entitlements" step is "done" when `hrms_leave_allocation` has a row; if the engine becomes the entitlement source for an org this proof reads the wrong table.

**C. Writers that bypass the engine (close or redirect for engine orgs):**
10. `ApplyLeaveController::store` (`:156-253`) and `updateLeave` (`:384-421`); `LeaveAuthorisationController::leaveAuthorisationStore` (`:113-176`) - need an owner decision on the mobile contract first (cold review 07 item 10).
11. Allocation writers: `LeaveAllocationApiController::save` (`:141-262`), `LeaveTypeApiController::syncAllocation` (`:348-390`), `HrmsLeaveController::store/update/destroy` (`:94-293`). If the engine projects its annual total into `hrms_leave_allocation` (cold review 07 item 3), these become read-only for engine orgs.
12. `LeaveTypeApiController::store` (`:121,:163`) and legacy `LeaveTypeController::store`: `carry_forward` boolean must be fed or removed.

**D. Calendar and day counting (`chargeable_days` source):**
13. `LeaveDayCounter::weekdayWeights/holidayDates` (`:138-209`) is the leave calendar. Attendance (`tbluser` flags, `AttendanceTrackingApiController.php:256-272`) and payroll (Sunday only, `PayrollController.php:3922-3928`) use two others. Unifying is a pay change (cold review 07 item 1).

**E. Payroll and attendance consumers of leave rows:**
14. `PayrollController::getTotalDays` (`:4020-4063`), `monthlyPayrollPdf` (`:2176-2200`), `payrollReport` (`:2413,:2438`). See File 2.
15. Attendance overlay `approved`-only filters: `AttendanceTrackingApiController.php:859`, `HRITDashboard/AttendanceApiController.php:369`, `AttendanceDashboardApiController.php:319`, `HrmsController.php:1924`. `approved_lwp` shows as absent.
16. `HrmsController.php:1176,2342,2583` read leave rows with no status filter and no `deleted_at`; the join at `:1923-1924` filters `approved` but also has no `deleted_at`.

## 15. CAN STAY (no consumer of the balance number, or config only)

`LeaveApprovalWorkflow` (steps), `LeaveNotifier`, `RecipientResolver`, `DomainApprovals*`, `LeaveAttentionDetector`, `SchedulerPreflightCommand`, `EscalateOverdueLeaveApprovals`, `GraphSchema` (reads `chargeable_days`), `Adoption.php` audit catalogue, `DepartmentMergeService`/`DepartmentsDedupe` (but **register any new table in both lists**, cold review 07 item 4), `LeaveWorkflowApiController` and `hrms_leave_role_permissions` (approval rights), `HolidayApiController` and the weekdays editor (the calendar store itself), `LeaveDashboardController` status counts (not balance), `LeaveDistributionApiController`, FE display components that only render `/api/leave/*` numbers (`LeaveBalanceSnapshot`, `LeaveRequestDetailsDrawer`, `my-hr/page.tsx`, `me-dashboard.tsx`): they follow the API, **except** the `me-dashboard` figure, which follows `MeDashboardService`, a separate path (item 4).

## 16. Dirty by another session (`git status --short`, filtered to leave / payroll / attendance / hrms and nearby)

**No leave, payroll, attendance or HRMS controller, service, model, route-map or test file is modified or untracked in either repo** at 12:20 IST. The command was `GIT_OPTIONAL_LOCKS=0 git status --short` then a case-insensitive filter on `leave|payroll|attendance|hrms|holiday|weekday|onboarding|audit|routes/|DB-CHANGELOG|config/|migrations|MenuRight` (hp_erp) and `leave|payroll|attendance|hrms|holiday|my-hr|dashboard|platform|page-tabs|services/|hooks/|mcp` (g2gv0). What it returned, grouped by why it matters:

hp_erp, adjacent to the leave work:
- ` M app/Domain/Audit/AuditQuery.php`, ` M app/Domain/Audit/Floor/ChangeFloor.php`, ` M app/Http/Middleware/AuditChangeFloor.php`, ` M config/audit.php`, ` M app/Http/Controllers/Api/Audit/AuditController.php`: the write-floor audit that covers `Api\\Leave`, `Payroll`, `Controllers\\HRMS` (`config/audit.php:178`).
- ` M app/Support/MenuRight.php`, ` M routes/platform.php`: menu rights and platform routes.
- ` M docs/agentic-crm/DB-CHANGELOG.md`: next changelog row is contested (cold review 07 item 15).
- `?? app/Domain/Onboarding/`, `?? app/Http/Controllers/Platform/OnboardingController.php`, `?? tests/Unit/Onboarding/`, `?? tests/Feature/Onboarding/`, `?? database/migrations/2027_01_20_100000_create_g2g_onboarding_state.php`, `…100100_add_onboarding_menu_row.php`: contains the leave-table proofs (item 9).
- `?? app/Domain/MasterSetup/`, `?? app/Http/Controllers/Api/MasterSetup/`, `?? app/Providers/MasterSetupServiceProvider.php`, `?? config/master_setup.php`, `?? routes/master_setup.php`, `?? app/Domain/Audit/Catalogue/MasterSetup.php`, `?? database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php`, `…100100_add_master_setup_menu_row.php`, `?? tests/Unit/MasterSetup/`: the Master Setup effort's own files, already in progress (`config/master_setup.php:19` names `LeavePolicyArea`). I did not read them.
- 4 staged deletions (`D `) of `Docs/platform-services/field-settings/_evidence/...`: sweep into any commit that uses the real index.
- Many untracked `Docs/...` evidence files and `_card*`/`_evidence_card6*` logs: not code.

g2gv0:
- ` M components/shared/scaffolds/page-tabs.tsx` (no leave/payroll screen imports it [V rg]), ` M components/shell/gtg-platform-services-launcher.tsx`, ` M hooks/use-platform-services-access.ts`, ` M lib/platform/{access-links.ts,icons.tsx,module-scope.ts}`, ` M packages/platform-services-core/src/{registry.ts,types.ts}`, ` M lib/ui-regression/platform-launcher-panel.test.tsx` (pins the seven-per-column launcher), ` M services/platform/access.ts`, ` M app/platform-services/audit-log/*`, ` M services/audit/*`.
- `?? app/platform-services/{help-guide,onboarding}/`, `?? hooks/use-help-guides.ts`, `?? services/{help-guides,onboarding-guide}/`.
- None of `services/hrms/leave.ts`, `hooks/use-leave.ts`, `components/domain/hrms/**`, `lib/mcp/**`, `app/api/mcp/**` is dirty.

## 17. Findings this pass adds beyond docs 03 and 07

1. **g2gv0 MCP server is a second leave-analytics stack with no tenant predicate** (`lib/mcp/server/sql/*`, 6 files, 14 queries; `datasource/mariadb.ts` reads `DB_*` env). It is not in either background doc. Its CTE syntax cannot run on MariaDB 10.1 (live), so it presumably points at a newer host `[U]`.
2. **HR dashboards assume 30 days of entitlement for everyone** (`AttendanceDashboardApiController.php:335-336`, `HRITDashboard/AttendanceApiController.php:268-269`), a fifth entitlement rule.
3. **`approved_lwp` is invisible to four attendance overlays** (item 15), while `getTotalDays` honours it.
4. **A rejected or sent-back leave overlapping a holiday or a Sunday still cuts the paid holiday or weekly-off count** (`PayrollController.php:4025` excludes only `cancelled`; `:4066-4073` decrement is not status-gated). See File 2.
5. **`HrmsLeaveController::store` "All" branch** uses allocation row ids as department ids (`:126-129`); `update`/`destroy` have no tenant predicate (`:246-262,:287`).
6. **`LeaveImport` class is missing**, so legacy leave import 500s (`ApplyLeaveController.php:6,262`).
7. **Legacy leave Blade views do not exist**; the `type=API` branch is the whole live surface of the legacy controllers.
8. **Fixed year lists** `Traits/Helpers.php:82-99` end at 2025 / 2025-2026: legacy leave summary, apply and payroll-deduction year pickers cannot select a 2026 year.
9. `hrms-general-setting/store` (the only writer of `sandwich_leave`, `half_days_allowed`, `sat_late_day`) sits in a role group that includes `executive` and `auditor` (`routes/hrms.php:158,197-198`).
10. `LeaveAuthorisationController`, `LeaveReportController`, `leaveEncashmentController` take the **tenant from request input when `type=API`** (`LeaveAuthorisationController.php:30,72,117`; `LeaveReportController.php:139`; `leaveEncashmentController.php:169,329`).
