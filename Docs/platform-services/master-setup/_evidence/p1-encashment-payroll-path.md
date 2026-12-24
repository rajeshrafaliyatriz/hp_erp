<!-- Phase 1 evidence agent, Master Setup, 21 Dec 2026. Read-only: no DB query, no git state change. Nothing here was executed, including the SQL in section 5. -->

# Encashment, the payroll path, and how a one-off amount reaches a payslip

**Tags.** `[V path:line]` = I read that line in the working tree. `[I]` = inferred. `[U]` = could not verify (needs a database, which I may not query).
All line numbers are in `app/Http/Controllers/Payroll/PayrollController.php` unless a path is given. Snapshot: hp_erp `0c3649e96`, 21 Dec 2026 12:17 IST. **No file named here is modified or untracked** in `git status` (see File 1, section 16).

---

## 1. `leaveEncashmentController` (`app/Http/Controllers/leave/leaveEncashmentController.php`, 364 lines)

**Routes.** `Route::resource('leave_encashment', leaveEncashmentController::class)` inside `Route::group(['prefix' => 'hrms', 'middleware' => ['auth','session','menu']])` (`routes/hrms.php:232-234`). A resource registers seven routes; the class defines two public methods, `index` (`:161`) and `store` (`:321`) [V grep]. `create`, `show`, `edit`, `update`, `destroy` have no method, so they would fail with a missing-method error [I]. No `hrit.role` gate on this group (the payroll group at `routes/hrms.php:68-123` has one; this one does not). Menu row 138 "Leave Encashment", parent 119, `access_link` empty (`database/seeders/TblMenuMasterSeeder.php:1420-1430`). **No Next.js screen exists**: g2gv0 mentions encashment only in a note saying the Encashment and Carry Forward reports were removed because they exported a plain balance CSV (`components/domain/hrms/hrit/leave-management/leave-reports/services/leave-reports-data.ts:49-58`). There is no `resources/views/leave/` folder [V ls], so the Blade view named at `:314` (`leave.leave_encashment`) does not exist; only the `type=API` JSON branch can answer [I].

**`index` (`:161-319`) - what it does.** For every active employee with a salary structure for `syear`, it builds a row: pay heads by name, leave types with the department allocation, taken days, pending days, a gross, a per-day rate and an amount, and keeps the row only if pending days >= 5 (`:305-307`).

**What is stubbed or broken** (all [V]):
1. **Tenant from the request**: `type=API` takes `sub_institute_id` and `syear` from request input (`:168-171`; same in `store` `:328-331`). `payrollTenantId()` is not used.
2. **`user_id <= emp_id`** (`:224`): "taken leave" selects every leave of every user whose id is lower than or equal to the employee's. Because `$leaveId[...]` dedupes by leave id (`:232-235`), each leave is credited to the first employee in loop order whose id is >= the leave owner's id, which is the wrong person most of the time.
3. **Taken days are per employee, not per type** (`:269-270`): `PENDING = allotted(type) - taken(all types)`.
4. **Taken-day count is calendar days**: `countDays(from,to,day_type,'')` (`:234`), no `chargeable_days`, no holiday or weekly-off exclusion, no `deleted_at`, statuses `NOT IN (cancelled, rejected, approved_lwp)` so pending and sent_back count (`:225`).
5. **`LTY001` hardcoded** (`:272`) with the probation override from `tbluser.CL_opening_leave` (`:218,:275`); only casual leave gets it. `LTY009` (earned) is ignored here, so earned leave takes the plain department allocation.
6. **Year is inconsistent**: allocation joined on `hla.year = $syear` (`:250`), taken-leave window computed from today's date with April hardcoded (`:194-210`).
7. **Pay-head list hardcoded by name** `'BASIC','GRADE PAY','D.A','HRA','OTHER ALLOW'` (`:285`); heads are looked up by `payroll_types.payroll_name` per tenant row (`:243`). **`/ 31`** is the day divisor (`:293`), not the month length. Payroll proper divides by the real month length (`:3006`).
8. **`$gross_salary` is accumulated inside the per-leave-type loop and never reset** (`:285-291` inside `foreach ($getLeaveData ...)`): an employee with N qualifying leave types has the gross counted N times.
9. **One row per employee**: `$encashmentData[$leaveVal->emp_id] = $leaveVal` (`:306`) overwrites, so only the last qualifying leave type survives.
10. **`store` writes nothing.** The body loops over `emp_id[]` and `amount[]` and does no write; the only logic is a commented-out legacy SQL that inserted `hs_hr_employee_deduction ... deduction_type = '16'` (`:342-356`). It then calls `is_mobile($type, "leave_encashment.index", $res)` with **`$res` never defined** (`:358`), and the `catch (Exception $e)` refers to `App\Http\Controllers\leave\Exception`, which does not exist (no `use Exception`), so it never catches [V]. Result: a warning-turned-exception, HTTP 500 [I].
11. No audit, no idempotency, no lock check, no payroll month, no head id: **nothing in this controller reaches payroll**.

**The one useful fact.** The old system filed encashment as a row in the per-employee, per-month **deduction table** under a fixed head (`deduction_type '16'`, `:342-348`). That is the same shape as today's `hrms_emp_payroll_deduction` (section 2).

---

## 2. Is there an existing, supported way to add a one-off earning or adjustment without editing the core calculation?

**Yes.** It is the **Payroll Deduction** screen, and it works for earnings as well as deductions.

| piece | where |
|---|---|
| table | `hrms_emp_payroll_deduction` (`id, month varchar(20), year, employee_id, deduction_type, deduction_type_id, deduction_amount, sub_institute_id, created_by, ..., deleted_at`) [V `database/migrations/2025_09_11_053252_hrms_emp_payroll_deduction.php:15-28`] |
| key the calculation reads | `(sub_institute_id, employee_id, month, year, deduction_type = payroll_types.id)` [V `:2959,:2972`] |
| amount column | `deduction_amount` (despite the name it is added to **either** an allowance or a deduction head) |
| screen | Next.js `components/domain/hrms/hrit/payroll-management/payroll-deduction/page.tsx`, hook `hooks/use-payroll-deduction.ts`. The hook's own comment: "captures a per-employee adjustment on top of the salary structure, which Monthly Payroll then folds into the payslip" (`:34-42`); category `'1'` = Allowance, `'2'` = Deduction (`:12-15`) |
| routes | `GET /payroll-deduction` -> `payrollDeduction` (`:1446-1511`), `POST /payroll-deduction/store` -> `payrollDeductionStore` (`:1514-1588`); `routes/hrms.php:92-93`, inside `hrit.role:admin,hr` (`:68-123`) |
| orphan repair | `GET /payroll-deduction/orphans`, `POST .../resolve` (`routes/hrms.php:100-101`, `:1608-1760`) |

**How the amount reaches the payslip total** (quoted):

1. Read and add to the structure amount, for an **allowance** head:
   `$checkAllowance = DB::table('hrms_emp_payroll_deduction')->where('employee_id',$request->emp_id)->where([... 'month'=>$request->month,'year'=>$searchedYear,'deduction_type'=>$payrollType->id])->first(); $payrollAmount=$employeeSalaryDetails[$payrollType->id]; if(isset($checkAllowance->deduction_amount)){ $payrollAmount = ($payrollAmount + $checkAllowance->deduction_amount); }` (`:2957-2963`). The same for a deduction head (`:2970-2995`).
2. Pro-rate, **unless the head is flagged day-count 1**: `if($value['allowance'][1] == 1 && $value['allowance'][4]==0) { $allowence = round(($allowence / $payrollMonthDays) * $request->totalDay); }` and the same for `amount_type == 2` (`:3009-3014`); `[4]` is `payroll_types.day_count`, set by the "Day Wise Count" checkbox (`g2gv0 PayrollTypeDialog.tsx:275-283`, saved `'1'`/`'0'` at `services/hrms/payroll.ts:524`). A head with `day_count = '1'` is **not** pro-rated.
3. Sum: `$totalallowance = $totalallowance + $allowence;` (`:3026`); `$employeefinalDisplayData['total_payment'] = ($totalallowance - $totaldeduction);` (`:3072`).
4. Save: `monthlyPayrollStore` recomputes the same function and refuses the whole save if the posted totals differ (`:3405-3465`), then stores `total_payment` into `employee_monthly_salary_data` (`:3491`, upsert `:3553-3640`).
5. Payslip: `net_salary = total_payment` (`:2211`); the per-head table shows the stored month figure per head (`:2219-2233`).

**Conditions and traps** (each [V] unless marked):
- **The head must be in the employee's salary structure**: both branches are guarded by `isset($employeeSalaryDetails[$payrollType->id])` (`:2957,:2970`). A head with a stored 0 passes `isset` [I: whether the structure screen lets HR save an explicit 0 line is not verified]. A head absent from the structure is skipped and the adjustment row is **silently ignored**.
- **Zeroed when paid days are 0**: `if($totalDay==0){ $allowence = 0; }` (`:3016-3018`) and `if($totalDay==0){ $deduction = 0; }` (`:3060-3062`), and `getTotalDays` itself forces 0 when there is no attendance, leave or LWP (`:4143-4145`). An encashment or arrears for someone who did not work the month vanishes. Pay that person through `hrms_salary_payments` (a ledger of money actually paid, `database/migrations/2026_11_21_100000_create_hrms_salary_payments_table.php:1-15`), which is not a payslip line.
- **PF base**: heads named `BASIC`, `GRADE PAY`, `D.A` feed `$totalSal` (`:3023-3025`) and PF is 12% of it when `$totalSal < 15000`, capped 1800 (`:3045-3052`). A one-off added to a head with one of those names changes PF. A head with another name does not.
- **Amount column**: `deduction_amount` is `bigInteger` in the migration (`:22`), so whole currency units only; `deduction_type` is `tinyInteger` (`:20`, max 127 signed) while `payroll_types.id` is a global auto-increment. A migration is not a schema: **check both on each host before relying on it** [U] (query C in section 5). On a non-strict 10.1 host an id above 127 would be clamped silently [I].
- **Month and year spelling**: the write canonicalises the month (`:1541-1552`, F-143) but stores `year = $request->year` as sent (`:1522,:1557`), while the read uses `$searchedYear`, which is **year + 1 for Jan, Feb, Mar** (`:2936-2939,:2959`). The screen's year list is `Helpers::getYears()` = 2021..2025 (`:1508`; `app/Traits/Helpers.php:82-90`) and the hook sends the chosen year unchanged (`services/hrms/payroll.ts:664-665`). So a Jan-Mar 2026 adjustment filed as "2025" is never found; "2026" is not offered. `[I]` from those four reads; the live rows were reported as 11 of 12 unreachable in F-173 (`:1590-1607`).
- **No lock check on the write**: `payrollDeductionStore` never calls `PayrollMonthLock` (`:1514-1588`); the lock is enforced only when the month is saved (`:3292-3320`). Editing an adjustment after the month is locked is harmless to the stored payslip until someone reopens and re-saves it.
- **No uniqueness, no source, no reference**: the migration has no unique index and no `source`/`ref` column (`:15-28`), and the store is an update-or-insert on (month, year, employee, type, tenant) (`:1555-1577`). A second writer on the same head overwrites the first.
- **Tenant**: `payrollDeductionStore` takes `sub_institute_id` from the request (`:1518`) behind the admin/HR gate; the read side uses `payrollTenantId` (`:1452`).
- The same table is read for AI totals (`Domain/AI/Examples/Sources/HritSources.php:328-345`).

**Smallest safe addition, if the engine needs a first-class encashment or arrears line.** None of it touches the core calculation:
1. A tenant pay head "Leave encashment" (`payroll_type = 1`, `day_count = '1'`, a name outside `BASIC / GRADE PAY / D.A / PF / PT`) created through the existing `payrollStore` (`:172-268`), and put into each employee's structure at 0 through the existing structure screen. No PHP edit.
2. A small writer class that upserts **the same row** (`hrms_emp_payroll_deduction`) with the canonical month, the year spelled the way the read expects (`+1` for Jan-Mar), `PayrollMonthLock::isLocked` checked first (`app/Services/Payroll/PayrollMonthLock.php:20-22`), and an idempotency check of its own (the table has none). New code, new file; zero lines of `PayrollController` change.
3. Only if the "head must be in the structure" rule is unacceptable: widen the two guards at `:2957` and `:2970` (`isset(...)` to `isset(...) || adjustment row exists`). That is the only PayrollController edit I would accept, two lines plus a pre-loaded set of adjustment head ids.
4. The `totalDay == 0` zeroing (`:3016,:3060`) is the one behaviour a leave-encashment line cannot get around; paying a leaver the encashment as a payslip line needs either a change there or a `hrms_salary_payments` entry.

---

## 3. How payroll reads weekly-off, holiday, leave and attendance for one employee (`getTotalDays`, `:3901-4154`)

Called once per employee with `from_date`, `to_date`, `department_id`, `emp_id` (`monthlyPayrollCreate` `:2885-2892`, payslip PDF `:2194-2195`); also the route `GET /getTotalDays` (`routes/hrms.php:228`, `hrit.role:admin,hr`).

| input | how it is read | configurable per tenant? | where |
|---|---|---|---|
| **weekly off** | every **Sunday** in the window; `isSunday()` | **No, hardcoded.** `hrms_weekdays` (leave) and `tbluser` weekday flags (attendance) are not read | `:3920-3928`, again `:4000` |
| **holiday** | `hrms_holidays` rows with **both** `from_date` and `to_date` inside the month and `FIND_IN_SET(<employee department>, department)`; one count per date; `day_type` (full/half) ignored; Sunday holidays are removed from the weekly-off list (`:3955-3956`) | Rows are per tenant; **the rule is fixed**: a blank `department` (the new API's "whole organisation", `HolidayApiController.php:350-352`) never matches, and a holiday spanning the month boundary is dropped | `:3932-3956` |
| **attendance** | `hrms_attendances` rows per day, **non-Sunday only**, `COUNT(*)` per day, summed (so a duplicate punch adds a day), holidays excluded, no `deleted_at` or status filter | No | `:3989-4014` |
| **leave** | `hrms_emp_leaves` for the employee (`user_id` interpolated into SQL), `status != 'cancelled'`, **no tenant, no `deleted_at`**; window `(from>=start AND to<=end) OR from LIKE 'YYYY-MM%' OR to LIKE 'YYYY-MM%'`; only days inside the run's month; **paid = status IN (approved, pending)**; `day_type` added per day (`chargeable_days` is not used) | No | `:4020-4078` |
| **LWP** | `approved_lwp` only: half-day reduces attendance by 0.5 (`:4057-4059`), full day adds 1 to the LWP deduction only if the date has attendance (`:4061-4063`) | No | `:4057-4063` |
| **sandwich** | `calculateLeaveCounts`: a Sunday or holiday with no neighbour that is a day-off or a present day is deducted. Unconditional: `general_data.sandwich_leave` is **not read** here | No (the `general_data` switch has no effect on payroll) | `:4100-4101`, `:4155-4190` |
| **Saturday late** | `general_data.sat_late_day` x count of **second-Saturday** punches later than `tbluser.saturday_in_date` | **Yes**: the weight is per tenant (`general_data`); the "2nd Saturday" rule and the comparison are fixed | `:4106-4118`, `:4191-4210` |
| **payable days** | `att + holidays + weekoff + leave - sandwich - lwp - sat_late`, floored at 0, forced 0 if no attendance, leave or LWP | No | `:4137-4145` |
| **pay per head** | `amount / daysInMonth x totalDay` (real month length) for heads with `day_count = 0`; flat for `day_count = 1`; the older `monthlyPayrollReport` divides by **30** | head list, type, amount_type, day_count, sort order, percentage: **per tenant** (`payroll_types`); the divisor is fixed | `:3006-3057`; `:1957-1967` |
| **PF / PT** | PF 12% of BASIC+GRADE PAY+D.A when under 15,000, cap 1,800; PT per `Helpers::getPT`; heads recognised by **name** | per employee `tbluser.pf_deduction / pt_deduction` Y/N; thresholds fixed | `:3023-3052`; `:522-560` |
| **flat-cap behaviour** | `tenant_setting['payroll.flat_cap_behaviour']`, default list in `config/payroll.php` (tenant 47) | **Yes** (the only payroll tenant setting) | `app/Services/Payroll/FlatCapRule.php:31-47`; `config/payroll.php` |
| **payroll year** | FY start year; Jan-Mar stored as year + 1 | No | `:2832-2834,:2937-2938,:3292-3294,:2375-2377`; `app/Traits/Helpers.php:77-80` |

**Defect found while reading (not in the earlier docs).** The leave query returns every non-cancelled status, but the per-day loop adjusts the holiday and weekly-off counters **without checking status**: `if(in_array($checkLeave,$holidayDates)){ $holiday--; }` (`:4066-4068`) and `if(in_array($checkLeave,$weekDays)){ $weekday_off--; }` (`:4071-4073`). Only the `totLeaveDay` additions are gated by `$leaveStatus = ["approved","pending"]` (`:4030,:4047-4055`). So a **rejected or sent-back** leave that overlaps a holiday or a Sunday removes the paid holiday or weekly off and adds nothing back; the same for a soft-deleted leave of any non-cancelled status. `$leaveDates[] = $checkLeave` (`:4075`) also feeds the sandwich rule for those statuses. [V reads; effect on a payslip is arithmetic from those lines, [I].]

---

## 4. Where leave-derived days are computed, what would change, and what is locked

**Three independent computations of "leave days" in `PayrollController`, plus the stored value.**

| output | how it gets its leave days | calls `getTotalDays`? | would change if `getTotalDays` stopped counting `pending` and `deleted_at` rows? |
|---|---|---|---|
| Monthly Payroll screen (`monthlyPayrollCreate`, `:2778-2930`) | **if a saved row exists** for the employee-month, shows its stored `total_day` (`:2865-2867`); otherwise `getTotalDays` (`:2885-2892`) | only for unsaved employee-months | **Yes for unsaved months; no for saved months** |
| `getEmpMonthlyData` (`:2932-3080`) | takes `totalDay` from the request (`:2935`); never recomputes it | no | No |
| `monthlyPayrollStore` (`:3257-3640`) | stores the **posted** `total_day` (`:3493`); verifies totals by calling `getEmpMonthlyData` with that same posted number (`:3405-3453`). The server never re-derives the day count | no | No: a saved month keeps its `total_day` and `total_payment` |
| **Payslip PDF** (`monthlyPayrollPdf`, `:2114-2294`) | prints the stored `total_day` (`:2172`) but computes **`leave_without_pay = daysInMonth - getTotalDays(live)`** (`:2194-2199`); the older loop that counted `approved_lwp` rows (`:2179-2192`) is overwritten by that line | **yes, every time the PDF is built** | **Yes, for any month, locked or not.** Callers: HR route `routes/hrms.php:107`, employee self-service `MyHrController.php:118-119`, and `storeDoc` at save time (`:3638`, snapshot kept in the document library) |
| **Payroll Report / Register** (`payrollReport`, `:2356-2527`) | its own `countDays` calendar-day sums: LWP `status="approved_lwp"` (`:2413`), "leave" = **every other status except cancelled** (`:2438`), no `deleted_at`, whole-range days even when the leave crosses the month; absent = day with no leave, attendance or holiday row (`:2493-2510`); holidays matched by `department in (...)` exact (`:2475`) | **no** | **No** (it has its own definition and would keep counting pending, rejected, sent_back and deleted rows) |
| `monthlyPayrollReport` (`:1865-2039`) | `total_day` typed in by the user; `/ 30` (`:1957-1967`) | no | No |
| Legacy attendance reports in `HrmsController` (`:1176,:1923,:2342,:2583`) | their own leave reads | no | No |

**What is monthly-locked.** `payroll_month_locks` holds `(sub_institute_id, month 'Aug', year, locked_at, reopened_at, ...)`; "locked" = `locked_at` set and not reopened since (`app/Services/Payroll/PayrollMonthLock.php:34-58`). It is enforced in **one place**: `monthlyPayrollStore` (`:3292-3320`). Consequences:
- Locked month, stored payslip rows (`total_day`, `total_payment`, `employee_salary_data`) and the stored PDF: **not recomputed** (re-save is refused).
- The on-demand payslip PDF (HR download and `MyHrController`) for the same month **is** recomputed, so the printed LWP can drift from the printed `total_day` [I].
- `deleteMonthlyPayrolls` (`:3789-3875`) has **no lock check** (the only match for "lock" in those lines is the word "docblock" [V rg]) and deletes by `id` with no tenant predicate (`:3842`), so a locked month can still be removed.
- `payrollDeductionStore` has no lock check either (section 2).
- **Year spelling of the lock for Jan-Mar [I]**: the screen sends the financial-year start year to the lock endpoint (`g2gv0 month-lock-card.tsx:59,89`; `page.tsx:336`), the lock endpoint stores `year` as sent (`:3226-3230`), while `monthlyPayrollStore` checks the lock at `year + 1` for Jan-Mar (`:3292-3307`). A Jan-Mar lock may therefore never be found by the save. Query A in section 5 reports both spellings.

---

## 5. Read-only SQL: leave rows that would change, per tenant, last three months, and whether the month is locked

**Nothing here was run.** Run as a SELECT-only user. **db3 is the live database** (cold review 07 B11, `DB-RULES.md:5,71`), so even a read needs the owner's word. Syntax checked by eye only.

Definitions used, copied from the code:
- "last 3 months" = the three complete calendar months before the run date (edit the three offsets to include the current month).
- A leave row is in payroll's candidate set when `status <> 'cancelled'` and its dates overlap the month (`:4025`; payroll's own window is `from>=start AND to<=end OR from LIKE month OR to LIKE month`, which differs only for a leave that spans a whole month).
- **Affected** = `(status='pending' AND deleted_at IS NULL)` (would stop being paid) OR `deleted_at IS NOT NULL` (would stop counting at all).
- Month key: `ELT(MONTH(),...)` (locale-proof), compared case-insensitively on the first three letters because stored months were once `'july'` (`database/migrations/2026_09_07_110000_canonicalise_payroll_month.php`).
- Tenant = the **employee's** tenant (`tbluser.sub_institute_id`), because `getTotalDays` has no tenant predicate and finds leaves through `user_id`.

```sql
-- QUERY 0 (optional) - what am I connected to? Read-only.
SELECT @@version AS version, @@sql_mode AS sql_mode, @@time_zone AS time_zone,
       @@lc_time_names AS lc_time_names, @@collation_connection AS collation_connection;

-- QUERY C (optional) - column shapes on THIS host. A migration is not a schema.
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND (   (TABLE_NAME = 'hrms_emp_leaves'            AND COLUMN_NAME IN ('status','from_date','to_date','deleted_at','chargeable_days','sub_institute_id','day_type'))
       OR (TABLE_NAME = 'payroll_month_locks'        AND COLUMN_NAME IN ('month','year','locked_at','reopened_at'))
       OR (TABLE_NAME = 'employee_monthly_salary_data' AND COLUMN_NAME IN ('month','year','total_day','deleted_at'))
       OR (TABLE_NAME = 'hrms_emp_payroll_deduction' AND COLUMN_NAME IN ('deduction_type','deduction_amount','month','year')) )
ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- QUERY A - per tenant and month.
SELECT
    u.sub_institute_id                                                              AS tenant,
    CONCAT(ELT(MONTH(m.ms),'Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'),
           ' ', YEAR(m.ms))                                                         AS month_label,
    COUNT(DISTINCT CASE WHEN l.status = 'pending' AND l.deleted_at IS NULL
                        THEN l.id END)                                              AS pending_live_rows,
    COUNT(DISTINCT CASE WHEN l.deleted_at IS NOT NULL THEN l.id END)                AS deleted_rows_any_status,
    COUNT(DISTINCT CASE WHEN l.deleted_at IS NOT NULL
                         AND l.status IN ('approved','pending') THEN l.id END)      AS deleted_rows_paid_today,
    COUNT(DISTINCT CASE WHEN (l.status = 'pending' AND l.deleted_at IS NULL)
                          OR l.deleted_at IS NOT NULL
                        THEN l.user_id END)                                         AS users_affected,
    COUNT(DISTINCT CASE WHEN u.status = 1
                         AND ((l.status = 'pending' AND l.deleted_at IS NULL)
                              OR l.deleted_at IS NOT NULL)
                        THEN l.user_id END)                                         AS active_users_affected,
    COUNT(DISTINCT CASE WHEN l.sub_institute_id IS NULL
                          OR l.sub_institute_id <> u.sub_institute_id
                        THEN l.id END)                                              AS rows_stamped_with_another_tenant,
    COUNT(DISTINCT CASE WHEN s.id IS NOT NULL
                         AND ((l.status = 'pending' AND l.deleted_at IS NULL)
                              OR l.deleted_at IS NOT NULL)
                        THEN l.user_id END)                                         AS affected_users_with_saved_payslip,
    MAX(CASE WHEN lk.locked_at IS NOT NULL
              AND (lk.reopened_at IS NULL OR lk.reopened_at < lk.locked_at)
             THEN 1 ELSE 0 END)                                                     AS locked_by_payroll_year,
    MAX(CASE WHEN lk2.locked_at IS NOT NULL
              AND (lk2.reopened_at IS NULL OR lk2.reopened_at < lk2.locked_at)
             THEN 1 ELSE 0 END)                                                     AS locked_by_fy_year_jan_to_mar_only
FROM (
        SELECT CAST(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01') AS DATE) AS ms
  UNION ALL SELECT CAST(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 2 MONTH), '%Y-%m-01') AS DATE)
  UNION ALL SELECT CAST(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 3 MONTH), '%Y-%m-01') AS DATE)
     ) AS m
JOIN hrms_emp_leaves l
       ON l.from_date <= LAST_DAY(m.ms)
      AND COALESCE(l.to_date, l.from_date) >= m.ms
      AND l.status <> 'cancelled'
JOIN tbluser u
       ON u.id = l.user_id
LEFT JOIN payroll_month_locks lk
       ON lk.sub_institute_id = u.sub_institute_id
      AND LEFT(LOWER(lk.month), 3) = LOWER(ELT(MONTH(m.ms),'Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'))
      AND lk.year = YEAR(m.ms)
LEFT JOIN payroll_month_locks lk2
       ON lk2.sub_institute_id = u.sub_institute_id
      AND MONTH(m.ms) IN (1, 2, 3)
      AND LEFT(LOWER(lk2.month), 3) = LOWER(ELT(MONTH(m.ms),'Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'))
      AND lk2.year = YEAR(m.ms) - 1
LEFT JOIN employee_monthly_salary_data s
       ON s.sub_institute_id = u.sub_institute_id
      AND s.employee_id = l.user_id
      AND LEFT(LOWER(s.month), 3) = LOWER(ELT(MONTH(m.ms),'Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'))
      AND s.year = YEAR(m.ms)
      AND s.deleted_at IS NULL
GROUP BY u.sub_institute_id, m.ms
HAVING pending_live_rows > 0 OR deleted_rows_any_status > 0
ORDER BY u.sub_institute_id, m.ms;

-- QUERY B - one line per tenant over the three months: rows, distinct people, months locked.
SELECT
    a.tenant,
    a.months_with_affected_rows,
    a.months_already_locked,
    a.pending_live_rows,
    a.deleted_rows_any_status,
    a.deleted_rows_paid_today,
    d.distinct_users_affected,
    d.distinct_active_users_affected
FROM (
    SELECT
        x.tenant,
        COUNT(*)                                   AS months_with_affected_rows,
        SUM(GREATEST(x.locked_by_payroll_year, x.locked_by_fy_year_jan_to_mar_only)) AS months_already_locked,
        SUM(x.pending_live_rows)                   AS pending_live_rows,
        SUM(x.deleted_rows_any_status)             AS deleted_rows_any_status,
        SUM(x.deleted_rows_paid_today)             AS deleted_rows_paid_today
    FROM (
        SELECT
            u.sub_institute_id AS tenant,
            m.ms,
            COUNT(DISTINCT CASE WHEN l.status = 'pending' AND l.deleted_at IS NULL THEN l.id END)      AS pending_live_rows,
            COUNT(DISTINCT CASE WHEN l.deleted_at IS NOT NULL THEN l.id END)                           AS deleted_rows_any_status,
            COUNT(DISTINCT CASE WHEN l.deleted_at IS NOT NULL AND l.status IN ('approved','pending') THEN l.id END) AS deleted_rows_paid_today,
            MAX(CASE WHEN lk.locked_at  IS NOT NULL AND (lk.reopened_at  IS NULL OR lk.reopened_at  < lk.locked_at)  THEN 1 ELSE 0 END) AS locked_by_payroll_year,
            MAX(CASE WHEN lk2.locked_at IS NOT NULL AND (lk2.reopened_at IS NULL OR lk2.reopened_at < lk2.locked_at) THEN 1 ELSE 0 END) AS locked_by_fy_year_jan_to_mar_only
        FROM (
                SELECT CAST(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01') AS DATE) AS ms
          UNION ALL SELECT CAST(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 2 MONTH), '%Y-%m-01') AS DATE)
          UNION ALL SELECT CAST(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 3 MONTH), '%Y-%m-01') AS DATE)
             ) AS m
        JOIN hrms_emp_leaves l
               ON l.from_date <= LAST_DAY(m.ms) AND COALESCE(l.to_date, l.from_date) >= m.ms AND l.status <> 'cancelled'
        JOIN tbluser u ON u.id = l.user_id
        LEFT JOIN payroll_month_locks lk
               ON lk.sub_institute_id = u.sub_institute_id
              AND LEFT(LOWER(lk.month), 3) = LOWER(ELT(MONTH(m.ms),'Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'))
              AND lk.year = YEAR(m.ms)
        LEFT JOIN payroll_month_locks lk2
               ON lk2.sub_institute_id = u.sub_institute_id AND MONTH(m.ms) IN (1, 2, 3)
              AND LEFT(LOWER(lk2.month), 3) = LOWER(ELT(MONTH(m.ms),'Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'))
              AND lk2.year = YEAR(m.ms) - 1
        GROUP BY u.sub_institute_id, m.ms
        HAVING pending_live_rows > 0 OR deleted_rows_any_status > 0
    ) AS x
    GROUP BY x.tenant
) AS a
JOIN (
    SELECT
        u.sub_institute_id AS tenant,
        COUNT(DISTINCT l.user_id)                                         AS distinct_users_affected,
        COUNT(DISTINCT CASE WHEN u.status = 1 THEN l.user_id END)         AS distinct_active_users_affected
    FROM (
            SELECT CAST(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01') AS DATE) AS ms
      UNION ALL SELECT CAST(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 2 MONTH), '%Y-%m-01') AS DATE)
      UNION ALL SELECT CAST(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 3 MONTH), '%Y-%m-01') AS DATE)
         ) AS m
    JOIN hrms_emp_leaves l
           ON l.from_date <= LAST_DAY(m.ms) AND COALESCE(l.to_date, l.from_date) >= m.ms AND l.status <> 'cancelled'
    JOIN tbluser u ON u.id = l.user_id
    WHERE (l.status = 'pending' AND l.deleted_at IS NULL) OR l.deleted_at IS NOT NULL
    GROUP BY u.sub_institute_id
) AS d ON d.tenant = a.tenant
ORDER BY a.tenant;
```

**Reading the result.** `months_already_locked` out of `months_with_affected_rows` is the answer to "how many of those months are already locked". Those months' stored payslips will not move; the on-demand PDF LWP line still will (section 4). `affected_users_with_saved_payslip` (Query A) counts people whose month is saved: their stored figures stay, so they would show a difference between the stored `total_day` and any fresh recomputation. `rows_stamped_with_another_tenant` is the F-136 class (leave stamped with one tenant, owned by a user of another); payroll still counts those rows because it joins through `user_id`.

**MariaDB 10.1 (live) versus 10.11 (dev) - what differs for this SQL.**
1. **No `WITH` (CTE) before 10.2.1, no window functions before 10.2.0.** The months are therefore a `UNION ALL` derived table, not a recursive CTE, and everything works unchanged on both. (g2gv0's MCP SQL uses `WITH` and cannot run on 10.1; see File 1.)
2. **`DATE_FORMAT(...,'%b')` follows `@@lc_time_names`.** Avoided with `ELT(MONTH(),...)`, which is the same on both. Query 0 prints `lc_time_names` anyway.
3. **sql_mode.** Live is non-strict, dev strict. The statements are SELECT-only and group-by-complete, so both accept them; `ONLY_FULL_GROUP_BY` is not a default on either, and every non-aggregate selected column is a grouping column or a function of one.
4. **Collation.** Column versus `LOWER(ELT(...))` is column-versus-expression, which compares under the column's collation on both hosts. Two columns of different collation compared directly could raise "Illegal mix of collations" on one host and not the other; this SQL never does that (`lk.month` and `s.month` are each compared to the expression, not to each other). `utf8mb4_unicode_ci` ignores case but not length, hence `LEFT(LOWER(..),3)` for the `'july'`/`'Jul'` rows.
5. **`YEAR` columns.** `payroll_month_locks.year` and `employee_monthly_salary_data.year` are `YEAR` in the create migrations (`...220000_create_payroll_month_locks_table.php:36`; `2025_09_11_052852_employee_monthly_salary_data.php`), but the later add-fields migration declares `integer` if the column was missing (`2025_09_25_060836_...php:19-21`). Comparison with `YEAR(m.ms)` is valid for either type; **Query C shows which one each host has**.
6. **Zero dates.** A non-strict host can hold `0000-00-00` in `from_date` or `to_date`; such a row fails `COALESCE(to_date, from_date) >= m.ms` and drops out of the count on both hosts. Strict hosts reject those on insert, not on read.
7. **`START TRANSACTION READ ONLY`** is accepted by both (10.0+); it is optional and not included above because the account should simply have SELECT only.
8. **Time zone.** `CURDATE()` uses the session time zone; the app writes UTC (`config/app.php:86`, cold review 07 B9). Around midnight on the 1st the "last 3 months" can shift by a month. Pin it by replacing `CURDATE()` with a literal date such as `DATE '2026-12-21'` in all three places.
9. **Index use.** `l.from_date <= LAST_DAY(m.ms)` joins a derived table and cannot use an index on a function, which on `hrms_emp_leaves` (hundreds to a few thousand rows per tenant per [U]) is fine on both; 10.1 materialises the derived table, 10.11 may merge it; the result is the same.
10. **`HAVING` on a select alias** is accepted by MariaDB 10.1 and 10.11 (and MySQL); strict SQL engines would not, so do not paste it into another database unchanged.

---

## 6. Summary for the engine

1. Encashment is not built: `store` writes nothing (`:321-363`), `index` mixes other employees' leaves (`:224`), and nothing reaches payroll.
2. A supported, working one-off path exists: the Payroll Deduction screen writing `hrms_emp_payroll_deduction`, folded in at `:2959-2995` and `:3007-3073`. It needs a flat (`day_count='1'`) head already in the employee's structure, a year spelled `+1` for Jan-Mar, a non-zero paid-day count, and it ignores the month lock on write. A writer class using that table needs no `PayrollController` edit.
3. `getTotalDays` is read by three outputs; only the unsaved-month screen and every payslip PDF LWP line recompute from it. Saved and locked months keep their stored figures. `payrollReport` has its own, different, leave definition and does not change.
4. The lock guards `monthlyPayrollStore` only; `deleteMonthlyPayrolls` and the deduction store ignore it, and for Jan-Mar the lock's year spelling may not match the one the save checks.
5. Payroll weekly-off is Sunday-only and holiday matching drops organisation-wide holidays; neither follows `hrms_weekdays` or the new holiday API. Unifying them is a pay change.
