# Stage 0 / B: frozen payroll baseline (read-only, 22 Dec 2026)

Tags: **[verified]** I ran it or saw the rows, **[source]** read in source, **[inferred]**, **[unverified]**.
Code under test: hp_erp branch `Milan-2`, HEAD `a79f05cf0`, `PayrollController.php` blob `db9e73bc` (git status: file unmodified in the working tree) [verified]. Hosts: dev `202.47.117.220` (MariaDB 10.11.9), db3 `128.199.17.97` (MariaDB 10.1.48), database `hp_erp` on both [verified]. Snapshot taken 22 Dec 2026 about 10:54-11:09 IST. Ids and numbers only; no names, emails or phones anywhere in the B- files [verified: grep for `@` finds nothing].

## 0. The five answers

1. **Payable days are computed by one function**, `PayrollController::getTotalDays` (:3901-4205), plus `getSaturdayLateCount` (:4242-4261). Section 1 is the exact data flow.
2. **There is no "closed" payroll month anywhere** [verified]. `payroll_month_locks` has 0 rows on both hosts and `hrms_salary_payments` has 0 rows on both. `employee_monthly_salary_data` has no status column (columns in section 2). The only stored payroll output is 100 payslip rows on each host, in 5 tenant-months. Only ONE of those 5 tenant-months has attendance rows in its month (tenant 7, Aug 2026, 94 payslips), and it looks like a simulation tenant [inferred: every employee punched every calendar day including Sundays, 2,914 = 94 x 31].
3. **Stored-vs-recomputed:** on db3, tenant 7 Aug 2026 reproduces exactly (94 of 94, difference 0) [verified]. The other 6 stored payslips (tenant 1: May 2025, Aug 2025 x3, Jul 2026; tenant 3: Aug 2025) are NOT reproducible: stored 10 / 25 / 28 / 31 / 10 / 30 days, recomputed 0, because neither host holds a single attendance row for those months [verified]. On dev, 93 of tenant 7's 94 stored payslips belong to employee ids that do not exist in dev's `tbluser` at all (ids up to 5149; the roster stops at 478) [verified], so only 1 of them can be compared (difference 0).
4. **The existing code path IS safe to run read-only** (section 4). I ran `getTotalDays` and `getSaturdayLateCount` 2,036 times on dev and 2,165 times on db3 (two request shapes each); the server saw only `SELECT` plus one `SET SESSION TRANSACTION READ ONLY` (22,598 selects on dev, 24,016 on db3). The output is `B-recompute-dev.csv` and `B-recompute-db3.csv`. This, not the stored table, is the real "old system output" for T1.
5. **Attendance-based deductions are dormant everywhere.** `general_data` has 0 rows on both hosts, so `sat_late_day` is unset for every tenant, the Saturday deduction is `0 x count` = 0, and `tenant_setting` has no `payroll.*` row, so the corrected-leave-counting switch is off everywhere [verified]. Only 2 user-months have a counted late 2nd-Saturday punch (tenant 3, Dec 2025 and Feb 2026, same on both hosts). If an organisation switched `sat_late_day` on tomorrow, those would be the only two cuts. Other deductions that ARE live: the sandwich rule (always on, 123-126 user-months), and `approved_lwp` half days (no such row exists, so unexercised).

## 1. Data flow (file:line in `app/Http/Controllers/Payroll/PayrollController.php` unless stated)

**Who runs it and when [source].** Screen: `monthlyPayrollCreate` :2778. For each employee WITHOUT a stored row for (tenant, calendar year, month) it calls `getTotalDays` :2892; an employee WITH a stored row shows the stored `total_day` and nothing is recomputed (:2865-2867). Window: `from_date` = first of the month made with `Carbon::createFromDate` (:2875, keeps the current time of day), `to_date` = `now()` when the month is the current month (:2876-2877) else end of month (:2879); Jan/Feb/Mar use `year + 1` (:2832-2834). So a current-month run is a partial month and changes daily; that is why Dec 2026 is excluded from the baseline. Payslip PDF: `monthlyPayrollPdf` calls it :2195 with string dates (start/end of month). I ran both shapes on every row: 0 differences [verified].
**Employee universe [source]:** `employeeDetails()` `app/Helpers/helpers.php:765-832`: `tbluser.sub_institute_id = tenant` and `tbluser.status = 1` (:770, :773), plus a subordinate filter for non-HR callers. `department_id` of the employee is what `getTotalDays` receives.

**Inside `getTotalDays` [source], in execution order:**

| Step | Lines | What it reads | Rule (as coded, quirks included) |
|---|---|---|---|
| Weekly off | 3917-3928, 3955-3956 | nothing (calendar) | The weekly off is **Sunday only, hard-coded** (`isSunday()`). A Sunday that is a holiday is removed from the weekly-off count. `hrms_weekdays` is never read by this controller (grep: 0 references) [verified]; its Saturday-half / Monday-half settings (tenants 1, 3, 6) do not affect pay. |
| Holidays | 3932-3956 | `hrms_holidays` | tenant match; `from_date` AND `to_date` both inside the month (a holiday crossing a month end is dropped entirely); `FIND_IN_SET(employee department_id, department)`. One day counts per date per holiday row (duplicates count twice). `day_type='half'` is ignored (a half holiday pays a full day). **No `deleted_at` filter**, so a soft-deleted holiday still counts (tenant 6 has one such row on both hosts) [source]. |
| Present days | 3989-4014 | `hrms_attendances` | tenant + user + day in window, grouped by day, **count of rows per day** (two rows on a day count 2; none exist today: 0 rows with att_rows > att_days). **Sundays are skipped** (punches on Sunday never count), and a punch on a holiday date is not counted. No `deleted_at` filter. No time/lateness test: any row = present. Result `att_+`. |
| Leave | 4046-4129 | `hrms_emp_leaves`, `tbluser` membership | per user, `status != 'cancelled'` (rows with NULL status drop out of the SQL: 4 such rows on db3, 2 on dev). Paid statuses `approved` and **`pending`** (:4071; `pending` counts as paid leave unless `payroll.leave_count_from` is set, which it is not anywhere). Each leave date inside the month that is not an attendance day, holiday or Sunday adds `day_type` (1 or 0.5) to `tot_leave_+` (:4098-4101); a leave date ON a holiday/Sunday adds too and decrements the holiday/weekoff counter (:4104-4124), net zero. `approved_lwp` + 0.5 reduces present days (:4108); `approved_lwp` + 1 on an attended day adds to `lwp_-` (:4112). Soft-deleted leave rows are read (corrected counting off). |
| Sandwich | 4150-4153, 4206-4241 | the sets above | **Always applied**; it does not read `general_data.sandwich_leave`. For every Sunday/holiday date whose previous and next day are neither off-days nor attendance days, and which is not a leave date, subtract 1 (`sandwich_-`). |
| Saturday late | 4155-4170, 4242-4261 | `general_data` (`sat_late_day`), `hrms_attendances` JOIN `tbluser` | cutoff = `general_data.fieldvalue` for `fieldname='sat_late_day'` (0 when absent); count = Saturday punch rows in the window whose week-of-month index `WEEK(day,1) - WEEK(first-of-month,1) + 1` is 2 (the 2nd Saturday) and `TIME(punchin_time) > TIME(tbluser.saturday_in_date)` (strictly greater, no grace; NULL roster time never counts). Deduction `sat_late-` = cutoff x count (:4169). |
| Payable days | 4188-4196 | | `totalDays = att + holidays + weekoff + leave - sandwich - lwp - sat_late`; clamp at 0 (:4192); **forced to 0 if att = 0 and leave = 0 and lwp = 0** (:4194). Absent days are not computed (`$noEnrty` is commented out of the formula :4189). |
| Output | 4199-4204 | | `{json: {att_+, holidays_+, weekoff_+, tot_leave_+, sandwich_-, lwp_-, sat_late-}, totalDays}`. The json is handed to the screen; it is **not stored** (`monthlyPayrollStore` stores the pay-head json, :3474, :3494). |

**Roster inputs actually read by payroll [verified by grep and by reading the function]:** `tbluser.status`, `tbluser.department_id`, `tbluser.saturday_in_date`, `tbluser.id/sub_institute_id`. Not read: `shift_id`, `saturday`, every other `*_in_date`/`*_out_date`, `hrms_weekdays`. So the new shift system changes pay only if it changes attendance rows, `saturday_in_date`, or `department_id`.

**From payable days to money [source]:** `getEmpMonthlyData` :2932-3080: for allowance/deduction heads of amount type 1 or 2 with `day_count = 0` the amount is `round(amount / calendar days in month * totalDay)` (:3010, :3013, :3054, :3057); every head is zero when `totalDay = 0` (:3016, :3060). PF is computed from the pro-rated basic. `leave_without_pay` on the payslip = days in month minus recomputed `totalDays` (:2196-2200).

**Where results are stored [source + verified]:** `monthlyPayrollStore` :3257 upserts `employee_monthly_salary_data` keyed (employee_id, month, year, sub_institute_id) (:3512-3573). **The server does not recompute `total_day`: it stores the posted value** (:3493, :3526). It recomputes only the pay (`getEmpMonthlyData` using the posted day count, :3405-3453) and refuses a mismatch of pay. So a stored `total_day` can differ from attendance by design, which is what the 6 non-reproducible rows show. A locked month refuses the save (:3305-3320, `PayrollMonthLock`: locked = `locked_at` set and not reopened after it).
Other readers of the stored table: `MyHrController.php:54,292` (payslip list), `EmployeeMonthlySalaryData` model, `HritSources.php`.

**Existing switch (not on anywhere) [source]:** `LeaveCountingPolicy` (`app/Services/Payroll/LeaveCountingPolicy.php`) reads `tenant_setting` key `payroll.leave_count_from` and, from that month, drops soft-deleted leave, stops counting `pending` as paid and stops rejected/sent-back leave from cancelling a paid holiday or Sunday. `tenant_setting` holds no `payroll%` row on either host [verified], so counting is "today's, line for line".

## 2. Where payroll results live, per host [verified]

Tables that exist on BOTH hosts: `employee_monthly_salary_data` (the payslip table, 100 rows each), `payroll_month_locks` (0), `hrms_salary_payments` (0), `employee_salary_structures`, `payroll_types`, `hrms_emp_payroll_deduction`, `hrms_salary_certificate`. No `payslip`, `salary_slip` or `hrms_payroll` table exists.
`employee_monthly_salary_data` columns: id, sub_institute_id, total_deduction, total_payment, employee_id, received_by, month (varchar, canonical `Aug`; legacy `july` possible), total_day decimal(10,2), year (calendar year), employee_salary_data (pay-head json), salary_amount, created_by/updated_by/deleted_by, created_at/updated_at/deleted_at. **No status, paid or lock column.**
**How "closed" was decided:** by `payroll_month_locks` (the only lock structure; `PayrollMonthLock::state`) and by `hrms_salary_payments` rows. Both are empty, so **no month is closed on either host**. As a fallback the baseline treats "a saved payslip row" as the stored result.

Saved payslip months (identical on both hosts unless marked):

| tenant | month | payslips | stored total_day | attendance rows in that month | locked | reproducible |
|---|---|---|---|---|---|---|
| 1 | Jul 2026 | 1 | 10 | 0 | no | no (recomputed 0) |
| 1 | Aug 2025 | 3 | 25, 28, 31 | 0 | no | no (recomputed 0) |
| 1 | May 2025 | 1 | 10 | 0 | no | no (recomputed 0) |
| 3 | Aug 2025 | 1 | 30 | 0 | no | no (recomputed 0) |
| 7 | Aug 2026 | 94 | 31 each (2,914) | 2,914 | no | **db3: yes, 94/94 equal. dev: 93 payslips are orphans (employee ids not in `tbluser`); 1 comparable, equal** |
| 6, 19, 20, 21 | (none) | 0 | | have attendance | | no stored payroll at all |

"Last 3 closed months per tenant with attendance": none exist. Tenants with attendance rows: 1, 3, 6, 7, 19, 20 on both hosts, plus 21 on dev only. Tenant 99501 (dev, another session's sentinel) has leave rows only and no attendance.

## 3. What the baseline files contain

- `B-baseline-dev.csv`, `B-baseline-db3.csv`: all 100 stored payslip rows per host (the "stored" half). Columns include `total_day`, `total_payment`, `total_deduction`, a sha256 and length of the pay-head json (the json itself is not exported), `emp_attendance_rows_in_month`, `month_locked`, `salary_payment_rows`.
- `B-recompute-dev.csv` (2,036 rows), `B-recompute-db3.csv` (2,165 rows): the existing code path run for every tenant-month that has attendance, a stored payslip or a leave row, up to Nov 2026 (Dec 2026 is open: tenant 6 on db3 and tenant 99501 on dev are excluded), for every user of that tenant who has activity in the month **plus every other active user** (`is_control = 1`); all 1,779 (dev) and 1,911 (db3) idle rows come out 0 [verified], which confirms the "no attendance, no leave means 0" rule at :4194 on real data. Columns: the seven json components, `sat_late_count` (raw count, independent of the cutoff), `total_days_screen` (screen call shape), `total_days_pdf` (PDF call shape), `stored_total_day`, and the two difference columns.
- `B-inputs-*-<host>.csv`: the raw rows the function reads (attendance, leaves, holidays, roster columns, weekdays, settings), so T1 can recompute against a FROZEN copy even if live data moves. Attendance rows are 4,334 (dev) and 4,368 (db3).
- Determinism [verified]: re-running dev gave a byte-identical CSV (same sha256); re-running db3 tenant 6 gave identical rows.

Coverage of the baseline (db3; dev within 3 rows): 2,165 user-months, 247 with payable days > 0, 30 distinct payable-day values from 1 to 31 including .5 values (5.5, 11.5, 12.5), 5 fractional rows, 9 rows with leave days, 3 with a holiday inside the month and payable > 0, 123 with a sandwich cut, 2 with a late 2nd-Saturday punch.

| tenant | months | user-months | with attendance | payable>0 | sum payable days (db3) |
|---|---|---|---|---|---|
| 1 | 6 | 30 | 4 | 4 | 13 |
| 3 | 16 | 1,728 | 23 | 31 | 194.5 |
| 6 | 13 | 169 | 110 | 109 | 1,587 |
| 7 | 1 | 196 | 94 | 94 | 2,914 |
| 19 | 1 | 15 | 3 | 3 | 6 |
| 20 | 1 | 27 | 6 | 6 | 12 |
| total | | 2,165 | | 247 | 4,726.5 (dev 4,718.5) |

dev and db3 differ in 4 of 2,015 shared user-months (all tenant 6, Nov 2026, because db3 has more November punches than the dev copy). 21 rows exist only on dev and 150 only on db3: tenants 19, 20, 21 are test tenants with different rosters on the two hosts, and db3 has one extra tenant-3 month (Nov 2026, 108 rows, 1 with attendance).

## 4. Safe recompute: yes (details in `B-recompute-method.md`)

Read in full before calling: `getTotalDays` (:3901-4205), `calculateLeaveCounts` (pure arithmetic), `getSaturdayLateCount` (one SELECT), `LeaveCountingPolicy::appliesTo` (one SELECT on `tenant_setting`). Every database call in them is a `DB::table(...)->get/first/value/pluck/count`: no INSERT/UPDATE/DELETE/DDL, no queue, no mail, no HTTP, no events [source]. With `$tenantId` passed (as `monthlyPayrollCreate` does), it never touches a session or token. I did NOT call `monthlyPayrollCreate`, `monthlyPayrollStore`, `monthlyPayrollPdf` (these write payslips/PDFs/documents), nor any HTTP endpoint. Two guards were on during every run: the PDO session was `SET SESSION TRANSACTION READ ONLY` (verified `@@session.tx_read_only = 1` before and after; a write should have been refused server-side, not tested on purpose) and a query listener tallied every statement verb (result: SELECT and one SET only).

## 5. Findings that matter for the merge (each [verified] unless marked)

1. **Payroll is not reproducible from stored data for 6 of 100 payslips** (section 0.3). `total_day` is client-supplied and never checked against attendance [source :3493].
2. **The only real parity oracle is a recompute on frozen inputs**, and the live data barely exercises the rules: 0 `approved_lwp` rows, 0 `rejected`/`sent_back` rows, 0 `sat_late_day` settings, 0 closed months. T1 therefore needs fixtures (sentinel orgs 99901-99904) for: late 2nd-Saturday with the cutoff on (0.5 and 1), approved_lwp half and full, a holiday spanning a month end, a half-day holiday, a department-scoped holiday, a Sunday punch, a duplicate punch row, a soft-deleted attendance/holiday/leave row, and the clamp-at-0 and force-0 rules. Section 1 lists each quirk to preserve.
3. **Pay-neutral constraint for the shift merge:** payroll reads only `tbluser.saturday_in_date` (and status, department_id) from the roster, never `shift_id`. Any new system that keeps `hrms_attendances` rows (day, punchin_time) and `tbluser.saturday_in_date` unchanged for existing organisations is pay-neutral; one that moves lateness to a per-shift time must keep `TIME(punchin_time) > TIME(saturday_in_date)` for the 2nd Saturday exactly (strict, no grace) when the cutoff is on. Weekly off is Sunday-only; `hrms_weekdays` Saturday-half is ignored by payroll today, so honouring it would CHANGE pay [inferred] (switch OFF by default, per the owner's answer 1).
4. **Quirks to preserve or consciously list:** soft-deleted holiday still counts; month-spanning holiday dropped; half-day holiday pays full; NULL-status leave rows ignored; `pending` leave pays; sandwich always on; Sunday and holiday punches never count.
5. **Dev data is inconsistent for tenant 7** (93 orphan payslips). Use db3 as the payroll baseline host; use dev only for structure.
6. **Not a payroll input but found:** `hrms_emp_leaves.status` has NULL values on both hosts (tenant 6: 2 on dev, 4 on db3, one `to_date` in Jan 2027). [verified]

## 6. Blockers and open points

- No closed month exists, so "locked/paid" cannot be used as the baseline selector; the baseline is "all months up to Nov 2026 with any activity" [verified].
- The local working tree (HEAD `a79f05cf0`) is what I ran. Whether the code deployed behind dev and db3 is the same is [unverified]; the stored tenant 7 rows agree with it on db3 (94/94), which is consistent but not proof.
- Open month (Dec 2026) is excluded because the screen uses `now()` as the end date (:2877).
- Owner decision needed before T1 is trusted: whether the 6 non-reproducible payslips (tenants 1 and 3) are real, hand-keyed payslips that must stay as they are (they are stored and untouched by any recompute) or test rows.
