<!-- verbatim final report of a read-only sub-agent, saved 2026-12-21 by the Master Setup session; agent-read until re-checked -->

**Scope note.** `hp_erp/.env` has `DB_HOST=202.47.117.220`, which is on your do-not-query list, so I ran no DB queries. Everything below comes from source, migrations and tests. Where a source comment quotes live row counts, I call it a quote, not something I verified. The working tree was read as-is.

## 1. LEAVE CONFIG: what exists

**Tables.** All are scoped by `sub_institute_id`.
- `hrms_leave_types`: `leave_type` varchar(30), `leave_type_id` (an LTY001-style code), `sort_order`, `status`, and `carry_forward` (boolean, added later). [verified in source: database/migrations/2025_09_11_053201_employee_salary_structures.php:14-25; 2026_07_25_100300_add_carry_forward_to_hrms_leave_types_table.php:17]
- `hrms_leave_allocation`: `(department_id, employee_id nullable, leave_type_id, year, value)`. This is the only entitlement store. [verified in source: 2025_09_11_053324_hrms_leave_allocation.php:14-21]
- `hrms_emp_leaves`: `day_type`, `slot`, dates, `chargeable_days`, and a status enum of approved, pending, rejected, cancelled, approved_lwp and sent_back. [verified in source: 2026_07_25_100400_extend_hrms_emp_leaves_status_enum.php:20; 2026_09_05_160000_add_chargeable_days_to_hrms_emp_leaves_table.php:37]
- `hrms_holidays`: `holiday_name`, `day_type` full or half, a `department` CSV, and a date range. [verified in source: 2025_09_11_053242_hrms_holidays.php]
- `hrms_weekdays`: day and `day_type` of full, half or weekend. Its migration has no `sub_institute_id`, but the code queries one, so the live table has drifted from the migration. [verified in source: 2025_09_11_053346_hrms_weekdays.php; app/Services/Dashboard/WorkforceTrendService.php:25-29]
- `hrms_leave_workflow_settings` (approver ladder plus escalation), `hrms_leave_role_permissions` (a role matrix) and `hrms_leave_approval_steps` (a chain frozen per request). [verified in source: 2026_07_25_100100_*.php:15-33]
- `general_data` is a legacy per-tenant key/value store. It holds `sandwich_leave`, `casual_leave_apply`, `earned_leave_apply`, `half_days_allowed` and `sat_late_day`. [verified in source: app/Http/Controllers/HRMS/HrmsController.php:1304-1328, 1402-1490, 1642]
- `tenant_setting` plus `TenantSettings` is an allow-listed org settings store. It already defines `org.working_days` ('1111100') and `org.financial_year_start_month` ('4'). [verified in source: app/Services/Organization/TenantSettings.php:56-65]
- The Fields platform adds org-defined custom fields on leave requests, leave types and holidays. [verified in source: config/fields.php:424-461]

**API (all token-scoped).**
- `/api/leave/*` is in routes/api.php:1120-1188. [verified in source]
- `LeaveTypeApiController`, `LeaveAllocationApiController`, `HolidayApiController` (including weekdays), `LeaveWorkflowApiController` and `LeaveRequestApiController` back the config screens.
- Business rules live in `app/Services/Leave/LeaveAnalyticsService.php`, `LeaveDayCounter.php` and `LeaveApprovalWorkflow.php`.

**Frontend.** The page is `g2gv0/.../leave-configuration/page.tsx:46-69` with five tabs: Leave Types, Entitlements, Approval Workflow, Holiday Calendar (including the weekly-off pattern) and Roles & Access. [verified in source]
- Configurable per leave type: name, sort order, status, `carryForward` (a boolean) and `annualQuota` for one department or all of them. [verified in source: g2gv0/services/hrms/leave.ts:310-331; LeaveTypesTab.tsx:54-62]
- The Entitlements tab is a department × type grid. The API also returns per-employee overrides, but `EntitlementsTab.tsx` has no override UI. [verified in source: grep found no 'override' in that file]
- Nothing in g2gv0 touches the legacy `general_data` settings (sandwich, half-days-allowed, casual max at once). They exist only in the Blade screen. [verified in source: grep of g2gv0]

**Fields that exist today.**
- Leave type: name, sort order, status, carry-forward flag.
- Annual days per department × type × year.
- Per-employee override, API only.
- Holidays and the weekly-off pattern.
- Approval ladder: reporting manager, department head, HR, multi-level count, escalation time, unit and target.
- A role permission matrix.
- Platform-engine conditional chains by leave type, days or department. [verified in tests: LeaveApprovalCharacterisationTest.php:358]
- Org-defined custom fields.

**Policy concepts MISSING.**
- Accrual frequency (yearly or monthly) and joiner proration.
- Carry-forward cap or expiry. The flag exists but nothing reads it (see §2).
- Encashment rules and negative or advance balance.
- Sandwich rule, in `general_data` only.
- Half-day eligibility: `half_days_allowed` is in `general_data` only.
- Probation eligibility. Probation is hardcoded in two places, with `probation_period_to` read from `tbluser`.
- Gender or category eligibility.
- Minimum and maximum days per request, and notice period.
- Document-required rule.
- A paid or unpaid flag per leave type, and automatic LOP conversion.
- Comp-off.
- Employee category dimension. Allocation is keyed only by department with an optional employee override.
- A policy version per year.

[inferred from absence: grep of app/ and database/migrations]

## 2. HARDCODING and balance computation

- **Leave year is hardcoded April–March.** [verified in source: ResolvesLeaveContext.php:119-120, 140; LeaveAnalyticsService.php:30-33; ApplyLeaveController.php:76-77; leaveEncashmentController.php:194-210]
  - `org.financial_year_start_month` is read by no leave code. [verified in source: grep]
  - Attendance dashboards use `Carbon::now()->year`, which is wrong from January to March. [verified in source: AttendanceDashboardApiController.php:312-314; HRITDashboard/AttendanceApiController.php:250]
- **Casual and Earned are special-cased by code string.** `'LTY009'` and `'LTY001'` get probation override logic, with fallback primary keys 9 and 1. [verified in source: LeaveAnalyticsService.php:135-189]
  - The legacy summary report hardcodes `leave_type_id` 9 and 1 as primary keys. [verified in source: LeaveSummaryReportController.php:188, 194]
- **Entitlement is capped at 180 days.** [verified in source: LeaveAnalyticsService.php:24]
- **Balance is computed on read, not stored.** Entitlement is the allocation row. Used days are the sum of `chargeable_days` for approved, pending and approved_lwp rows. [verified in source: LeaveAnalyticsService.php:67-108, 201-240]
- **No accrual, proration, carry-forward or year-rollover job exists.** The only scheduled leave command is `leave:escalate`. [verified in source: routes/console.php:302; grep of app/Console]
  - Allocation rows are created only through the config screens. A source comment says live tenant 6 "allocated for 2025 and has not rolled forward". [quoted from source: MeDashboardService.php:673-682]
  - `MeDashboardService` falls back to "latest year with rows", which is a different rule from `LeaveAnalyticsService`. [verified in source]
- **`carry_forward` is decorative.** It is read only by the config API, the audit catalogue, the AI data source and tests. [verified in source: grep]
- **Application checks** (`LeaveRequestApiController::store`):
  - The request must fall inside the April–March year (:264).
  - Chargeable days exclude weekly offs and holidays (:275-292).
  - It must not overlap existing leave (:297-315).
  - The balance check runs only if `entitled > 0` (:347). Tenants with no allocation can take unlimited leave.
  - Status is always `pending` (:375).
- **Cancel** is allowed only before the leave starts (:954).

## 3. APPROVAL and ATTENDANCE link

- **Approved leave does NOT write attendance rows.** `hrms_attendances` has no leave, absent or LOP column. [verified in source: 2025_09_11_053511_create_hrms_attendances_table.php]
- **Leave is a read-time overlay.** Attendance tracking uses the order punch, then leave, then absent. [verified in source: AttendanceTrackingApiController.php:276-285]
  - The overlay reads only `status='approved'` (:859).
  - A day with `approved_lwp` leave and no punch therefore shows as `absent`.
  - A half-day leave marks the whole day as 'leave'.
- **There is no LOP marking.** LWP is a decision-time status chosen by the approver (`approved_lwp`, LeaveRequestApiController.php:25). It is never derived from policy or balance.
- **Late has no grace period.** It is simply after the roster start (:949). `hrms_shifts.grace_minutes` exists but only ShiftController and a seeder reference it. [verified in source: grep]
- **Weekly off comes from a different place in each module.**
  - Leave day-counting uses `hrms_weekdays` (LeaveDayCounter.php:138-160).
  - Attendance uses the per-employee `tbluser` day flags, with an "everything except Sunday" fallback (AttendanceTrackingApiController.php:257-272).
  - Payroll is Sunday-only (§4).
  - The department-schedule migration documents the first two plus `org.working_days`, which is read by nothing. [verified in source: 2026_10_07_120000_create_hrms_department_schedules_table.php:14-30]
- **Approval chain.** `decision()` enforces the `approve_leave` permission, scope, no self-approval, step order and a pending-only guard. [verified in source: LeaveRequestApiController.php:544-604]
  - Auto-approve and auto-reject on SLA are OFF by default (config/leave.php:31).

## 4. PAYROLL link

- **Controller and tables.**
  - `app/Http/Controllers/Payroll/PayrollController.php` is 4,211 lines. There is no payroll service layer beyond `FlatCapRule` and `PayrollMonthLock`.
  - Tables: `payroll_types` (pay heads), `employee_salary_structures`, `employee_monthly_salary_data`, `hrms_emp_payroll_deduction`, `payroll_month_locks`, `hrms_salary_payments`.
  - Payroll is a manual HR-run screen. It is not scheduled.
- **How it counts days.** `getTotalDays()` computes payable days as `att + holidays + weekoffs + leave − sandwich − lwp − sat_late`. [verified in source: PayrollController.php:4137]
  - Leave counted as paid is `status IN ('approved','pending')` (:4030, 4047-4055).
  - LWP is subtracted only for `approved_lwp` rows (:4057-4063).
  - Leave type is never consulted. A leave type cannot be marked unpaid.
- **How it pays.** Each pay head is `amount / daysInMonth × totalDay` (:3006-3057). Month-length division is fixed.
  - There is no tenant config for 26/30/calendar-day pay basis.
  - An older path divides by 30 (:1957).
  - The payslip PDF recomputes LWP live as `daysInMonth − totalDays` (:2194-2200).
- **Encashment.** `leaveEncashmentController` is a stub. [verified in source]
  - `store()` writes nothing and references an undefined `$res` (:321-363).
  - The index hardcodes `LTY001`, the pay-head list `BASIC / GRADE PAY / D.A / HRA / OTHER ALLOW`, `gross / 31`, and "show only if pending ≥ 5" (:272, 285, 293, 305).
  - It also has a `user_id <=` bug that mixes in other employees' leaves (:224).
- **What is tenant-configurable today.**
  - Pay heads (`payroll_types`) per tenant.
  - `general_data.sat_late_day`.
  - `tenant_setting['payroll.flat_cap_behaviour']`.
  - The payroll month lock.
  - Everything else below is hardcoded.
- **Hardcoded payroll rules.**
  - PF at 12% when basic is under ₹15,000, capped at ₹1,800 (:3045-3051).
  - Heads matched by name: 'PF', 'PT', 'BASIC', 'GRADE PAY', 'D.A' (:3023, 3036-3045).
  - Sat-late means the 2nd Saturday only (:4203).
  - Tenant 47 default in `config/payroll.php`. [verified in source]

## 5. OTHER HRMS config

| Item | Exists? | Where stored | Hardcoded? | Next.js screen |
|---|---|---|---|---|
| Working hours | Yes | 14 `tbluser` columns per employee; department template table | Sunday-only fallbacks | Department schedule (yes) |
| Weekly offs | Yes, 3–4 copies | `hrms_weekdays`, `tbluser` flags, `org.working_days` (unread) | Payroll Sunday-only | Leave config tab |
| Shifts | Yes | `hrms_shifts` (name, times, break, grace) | Grace unused | Yes (ShiftController) |
| Grace and late mark | Partial | `hrms_shifts.grace_minutes` (unused) | Late = any minute after roster start | No |
| Overtime | No | — | — | No |
| Holidays | Yes | `hrms_holidays` | Payroll applies different rules | Yes |
| Employee types (permanent, contract, probation) | No | — | — | No |
| Departments | Yes | `hrms_departments` | — | Yes |
| Notice period | Offboarding case dates only; no policy | — | — | No |
| Probation | Window dates on `tbluser`; confirmation decision on onboarding journeys; no length policy | — | Probation override coded for Casual and Earned | Onboarding tab |
| Expense categories and limits | Yes | `hrms_expense_categories.max_amount` (migration:58-67) | — | Yes |
| Performance cycle | Yes | `s_performance_cycles` | — | Yes |

[verified in source for all rows: migrations and controllers named in earlier sections; overtime and employee types are [inferred] from grep absence]

## 6. TENANT SAFETY

- **Scoped:** all new `/api/leave/*` controllers resolve the tenant from the token (`ResolvesLeaveContext`). `general_data` and `tenant_setting` reads carry `sub_institute_id`. [verified in source]
- **Unscoped or request-trusted reads and writes.**
  - `LeaveAuthorisationController::leaveAuthorisationStore` updates `hrms_emp_leaves` by `id` only (:153-155). With `type=API` it takes `sub_institute_id` from the request (:117).
  - `leaveEncashmentController::index` takes the tenant from the request when `type=API` (:168-171).
  - `getTotalDays` leave query has no tenant or `deleted_at` filter (PayrollController.php:4020-4027). The tenant is implicit through `user_id`.
  - `balancesForEmployee` reads `tbluser` by id with no tenant (LeaveAnalyticsService.php:203). The later queries are scoped, so it is minor.
  - The `hrms_weekdays.sub_institute_id` column is absent from the migration. A fresh DB built from migrations would error in `LeaveDayCounter`, `HolidayApiController` and `WorkforceTrendService`.
  - `leaveTypeIdByCode` falls back to global primary keys 9 and 1 (LeaveAnalyticsService.php:51-60).

## 7. GAPS and BUGS in the leave → attendance → payroll chain

1. **HIGH.** Payroll pays withdrawn leave. Withdrawal sets `deleted_at`, but the payroll leave query ignores it (4020-4027).
2. **HIGH.** Payroll counts `pending` leave as paid (4030, 4047). Pending leave also draws down the balance but shows as absent in attendance, so the three modules disagree.
3. **HIGH.** The legacy approval endpoint (`leave-authorisation-store`) bypasses the permission check, scope, the chain and the F-126 status guard.
   - It updates by id only, so it is cross-tenant.
   - `status` can be set to `''`.
   - It returns inside its loop, so only the first row is processed.
   - It leaves `hrms_leave_approval_steps` out of sync. [verified in source: LeaveAuthorisationController.php:153-166]
4. **HIGH.** The legacy apply path (`leave-apply`, including its `type=API` branch) inserts rows with no `chargeable_days`, no validation, no overlap check and no balance check (ApplyLeaveController.php:215-246). Balance code treats NULL as 0 days (LeaveAnalyticsService.php:101), so legacy-created leave never reduces balance.
5. **HIGH.** There is no paid/unpaid flag on leave type, and no LOP conversion rule. This blocks Org C's configurable paid-leave policy.
6. **HIGH.** Three calendars for "what is a working day": leave (`hrms_weekdays`), attendance (per-employee flags) and payroll (Sunday-only).
   - Payroll holidays require a non-empty department CSV match and both dates inside the month. That drops org-wide holidays and holidays spanning month boundaries. [verified in source: PayrollController.php:3932-3937]
   - `LeaveDayCounter` treats an empty department as org-wide (:186-191).
7. **MED.** `general_data` sandwich, casual-at-once, earned and half-days-allowed settings are saved by the Blade screen but enforced nowhere server-side.
   - Payroll runs the sandwich calculation unconditionally (:4101).
   - The new API ignores these settings entirely.
8. **MED.** No accrual, no rollover and no carry-forward logic. The `carry_forward` checkbox does nothing. Allocation must be hand-seeded each April.
9. **MED.** Leave year is hardcoded in six or more places, and `org.financial_year_start_month` is unread.
10. **MED.** The payroll month lock does not gate leave decisions or cancellations. The payslip PDF recomputes LWP live, so it can drift from stored `total_day`. [verified in source: grep PayrollMonthLock usage; PayrollController.php:2194-2200]
11. **MED.** Encashment is a stub, with the bugs listed in §4.
12. **MED.** Entitlement 0 means unlimited leave (:347). A cap of 180 days applies silently.
13. **LOW.** Payroll `$totalAtt` sums punch rows per day, so a duplicate punch can inflate pay days (:3982-3987). Payroll also forces `totalDays = 0` when there is no attendance, leave or LWP (:4143).
14. **LOW.** Late has no grace. `approved_lwp` and half-day leave render incorrectly in the attendance overlay.

## 8. Existing tests (names only)

**PHPUnit** (`hp_erp/tests`):
- `Feature/Leave/LeaveApprovalCharacterisationTest`: workflow, chain, escalation, conditions.
- `Feature/Fields/LeaveFieldsTest`, `FieldLeaveTypeTest`, `FieldHolidayTest`.
- `Unit/Intelligence/Hr/LeaveAttentionDetectorTest`, `AttendanceHealthDetectorTest`.
- `Unit/Audit/AuditAdoptionTest`: leave-type audit.
- `Security/DirectCallers/GroupXPayrollTest`: payroll auth gates only.

**Jest/Vitest** (g2gv0): `lib/fields/leave-apply-drawer.test.tsx`, `lib/fields/leave-apply-request.test.tsx`, `lib/leave/leave-type-custom-fields.test.tsx`.

No tests cover balance computation, `LeaveDayCounter`, payroll day computation or encashment. [verified in source: grep of tests/ for chargeable, balancesForEmployee, getTotalDays and sandwich found only incidental hits]

## Implications for Master Setup

[inferred]
- **Reuse `tenant_setting` / `TenantSettings`.** It is the org settings store, with an allow-list and defaults. Migrate or surface the `general_data` leave and payroll flags into it.
- **Resolve one working-calendar source of truth** (weekly off plus holidays) used by leave, attendance and payroll, ahead of any Org A/B/C policy work. Items 5–6 in §7 undermine any policy built on top.
- **Build the missing leave primitives as data.**
  - Per leave type: paid flag, accrual mode (yearly or monthly), proration, carry-forward cap and expiry, encashment rate, min/max per request and notice.
  - An accrual and rollover job.
  - A stored ledger or snapshot of balances. Balance is currently derived on the fly from `chargeable_days`.
- **Retire or gate the legacy paths** (`leave-authorisation-store`, `leave-apply`, `leave_encashment`) before layering policy on the new API. The legacy paths bypass enforcement, so tenant policy would not be honoured there.

Key files:
- C:/Users/MILAN/Downloads/hp_erp/app/Services/Leave/LeaveAnalyticsService.php
- C:/Users/MILAN/Downloads/hp_erp/app/Services/Leave/LeaveDayCounter.php
- C:/Users/MILAN/Downloads/hp_erp/app/Http/Controllers/Api/Leave/LeaveRequestApiController.php
- C:/Users/MILAN/Downloads/hp_erp/app/Http/Controllers/Payroll/PayrollController.php
- C:/Users/MILAN/Downloads/hp_erp/app/Http/Controllers/leave/LeaveAuthorisationController.php
- C:/Users/MILAN/Downloads/hp_erp/app/Http/Controllers/leave/leaveEncashmentController.php
- C:/Users/MILAN/Downloads/hp_erp/app/Services/Organization/TenantSettings.php
- C:/Users/MILAN/Downloads/g2gv0/components/domain/hrms/hrit/leave-management/leave-configuration/page.tsx
