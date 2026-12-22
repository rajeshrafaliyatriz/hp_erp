# Master Setup end-to-end proof: the sentinel organisations

Written 21 Dec 2026 by a build agent that could not run anything against a database. **The lead runs the scripts and fixes what fails.** Everything below marked "derived" was worked out by hand from the seed and from reading `PayrollController::getTotalDays` and `LeaveAnalyticsService`; none of it has been executed.

Dev database only. Both scripts refuse to run when the connection host is `128.199.17.97` (the deployed database) or `APP_ENV=production`. Nothing here sends any message.

## How to run

```
php docs/platform-services/master-setup/_evidence/e2e/ms_sentinel_seed.php <session-file.json OUTSIDE the repo>
php docs/platform-services/master-setup/_evidence/e2e/ms_sentinel_cleanup.php              # dry run (default): counts only
php docs/platform-services/master-setup/_evidence/e2e/ms_sentinel_cleanup.php --apply      # delete, then count what is left
```

- The seed refuses to run while `ms_sentinel_manifest.json` exists, while any of 99801-99804 is in use, or when the session file would sit inside the repo (it holds live tokens).
- It prints a summary (ids, row counts, the expected numbers) and never a token. Tokens last 3 hours and go only to the session file: one entry per person, keyed `a_admin`, `a_hr`, `a_priya`, `a_ravi`, `a_meera`, `a_karan`, then `b_...`, `c_...`, `d_...`, and `e_admin` (25 tokens). Each entry carries `org`, `person`, `user_id`, `tenant`, `profile_id`, `role_key`, `token`, `user_name`.
- `ms_sentinel_manifest.json` (ids only, no secrets) is written next to the scripts as the seed goes, so even a failed run can be cleaned. It is a runtime file: do not commit it.
- Ids 99501-99504, 99601-99610 and 99701-99702 belong to other sessions and are never touched (the cleanup refuses a manifest that names one).

## The organisations

| Org | Id | Name | What it is for |
|---|---|---|---|
| A | 99801 | MS TEST ORG A (delete me) | the yearly leave policy |
| B | 99802 | MS TEST ORG B (delete me) | the monthly leave policy |
| C | 99803 | MS TEST ORG C (delete me) | the paid-leave policy |
| D | 99804 | MS TEST ORG D (delete me) | never turned on: the old way (the control) |
| E | the id the provisioner returns | MS TEST ORG E (delete me) | made by the real `TenantProvisioner`, nothing added: proves a brand-new organisation's Administrator can open Master Setup and sees the leave policy area with nothing set up |

A-D are hand-built with identical data; the proof sets their policies through the real screens. Each has: the organisation row (in the shape the provisioner writes; outbound email stays off, no parent), an academic year, a thin organisation profile, all nine standard roles (`StandardRoles::ensureFor`), two departments, six people, four leave types, the legacy allocation, a weekly-off pattern, three holidays, last month's attendance and a BASIC pay head with salary structures. No client row (the onboarding seed does not make one either).

## The people (the same six in each of A-D; user name `ms_e2e_<org>_<key>`, e.g. `ms_e2e_a_priya`)

| Person | Key | Role | Department | Joined | Rights | Why |
|---|---|---|---|---|---|---|
| Asha Admin | admin | Administrator | none | not set | copied from profile 19, plus the hidden Master Setup row (`/platform-services/master-setup`) with view, add, edit, delete | opens Master Setup, turns the policy on |
| Hari HR | hr | HR manager | Support | not set | copied from profile 2; the Master Setup row is NOT held; plus the Platform Services module row `/platform-services/workflow?module=hrms` with view only | the "module-row-only" person |
| Priya Patel | priya | Employee | Sales | 2022-06-10 | Main Dashboard (menu 300) view | long-serving; full opening balance |
| Ravi Shah | ravi | Employee | Sales | 2026-04-01 | same | joined on the first day of the leave year (April-March) |
| Meera Joshi | meera | Employee | Sales | 2026-10-15 | same | part-year joiner, for proration |
| Karan Mehta | karan | Employee | Support | 2025-01-06 | same | the other department; no attendance, so his payroll days differ |

All six: `status = 1`, a password hash of an unknown password (they sign in by token only), `employee_no` like `MSA-003`. Salary (BASIC, per month): Priya 52000, Ravi 31200, Meera 26000, Karan 39000 (Asha and Hari have none). Asha and Hari have no joining date, because the brief gives joining dates to the four employees only.

## Seeded leave data (A-D)

- Leave types (active): Casual Leave `LTY001`, Sick Leave `LTY002`, Earned Leave `LTY009`, Leave Without Pay `LTY004`.
- Legacy allocation, leave year **2026**: department rows (`employee_id` NULL) for Sales and for Support, Casual 12, Sick 8, Earned 15; none for Leave Without Pay; no employee rows; no leave requests. (The year is fixed at 2026, April 2026 to March 2027: run the proof before April 2027.)
- Weekly off: seven `hrms_weekdays` rows, Sunday `weekend`, Monday to Saturday `full`.
- Holidays, computed from the run month, `department` = both department ids as a CSV (payroll reads it with `FIND_IN_SET`), one day each: **Test Holiday One** = first Mon-Fri on or after the 10th of the current month, **Test Holiday Two** = first Mon-Fri on or after the 20th of the current month, **Test Holiday Three** = first Mon-Fri on or after the 10th of next month. For a run in December 2026: 2026-12-10 (Thu), 2026-12-21 (Mon; the 20th is a Sunday), 2027-01-11 (Mon; the 10th is a Sunday).
- Attendance: one punch row (09:30-18:30, office) per Monday-Friday of the **previous** month for Priya, Ravi and Meera (a day before someone's joining date gets none; that changes nothing for a run in December 2026 or later, because Meera, the latest joiner, joined on 2026-10-15). Karan has none. No Saturday punches, so the Saturday-late rule never fires.
- Payroll: pay head `BASIC` (allowance, amount type 1, day count 0 = prorated by days) and one salary structure per person with a salary, `{"<BASIC id>": amount}`, for the calendar year(s) payroll searches (the year of the previous month, plus the run month's year when it differs).

## The numbers the proof will check (derived; for a run in December 2026, so the previous month is November 2026)

The seed computes the same figures for the real run month with the same rules and prints them (and writes them to the manifest under `expected`). If the lead runs in another month, trust that printout, not this table.

**Legacy balance before turn-on** (`LeaveAnalyticsService::balancesForEmployee`, year 2026; no leave seeded, so remaining = allocation; nobody is on probation and nobody has an employee-level row):

| Person | Casual | Sick | Earned | Leave Without Pay | Overall remaining |
|---|---|---|---|---|---|
| Priya | 12 | 8 | 15 | 0 (no entitlement) | 35 |
| Ravi | 12 | 8 | 15 | 0 | 35 |
| Meera | 12 | 8 | 15 | 0 | 35 |
| Karan | 12 | 8 | 15 | 0 | 35 |

The legacy figure ignores joining dates, so Meera shows a full 35: that is the "before" the new engine's proration is compared with.

**The previous month, November 2026** (30 days, 1 November is a Sunday): 21 Monday-Friday weekdays, 4 Saturdays, 5 Sundays (1, 8, 15, 22, 29), **0 holidays** (the brief puts the holidays in the current and the next month, so the holiday term of last month's payroll is 0). Attendance rows: Priya 21, Ravi 21, Meera 21, Karan 0.

**Payroll days** (`PayrollController::getTotalDays`, from 2026-11-01 to 2026-11-30; read in source, not executed): `attendance + holidays + weekly offs (Sundays that are not holidays) + leave - sandwich - lwp - Saturday-late`, and 0 when there is no attendance, no leave and no LWP.

| Person | att_+ | holidays_+ | weekoff_+ | tot_leave_+ | sandwich_- | lwp_- | sat_late | payroll days |
|---|---|---|---|---|---|---|---|---|
| Priya | 21 | 0 | 5 | 0 | 0 | 0 | 0 | **26** |
| Ravi | 21 | 0 | 5 | 0 | 0 | 0 | 0 | 26 |
| Meera | 21 | 0 | 5 | 0 | 0 | 0 | 0 | 26 |
| Karan | 0 | 0 | 5 | 0 | 5 | 0 | 0 | **0** |

Why the sandwich is 0 for Priya: every Sunday is followed by a Monday she punched (2, 9, 16, 23, 30 November), so no Sunday sits between two absent days. Why Karan is 0: no punches, so every Sunday is a sandwich (5), the sum is 5 - 5 = 0, and the controller zeroes a person with no attendance anyway.

BASIC for that month (`getEmpMonthlyData`: `round(salary / days in month * payroll days)`, 30 days): Priya round(52000/30 x 26) = 45067, Ravi 27040, Meera round(26000/30 x 26) = 22533, Karan 0 (a zero-day month pays nothing).

## What is deliberately not seeded

- Leave requests, ledger rows (`hrms_leave_ledger`, `g2g_ms_leave_stamp`), policy versions and `tenant_setting` rows: the proof creates them through the screens; the cleanup removes them.
- The leave approval chain and the leave role matrix (`hrms_leave_workflow_settings`, `hrms_leave_role_permissions`): with no matrix row, only an Administrator can configure leave and nobody can approve until a row exists for the role. Add one through Leave Management > Configuration if the proof needs HR to approve.
- The legacy `general_data` leave flags (`sandwich_leave`, `casual_leave_apply`, `half_days_allowed`, `earned_leave_apply`, `sat_late_day`).

## Cleanup

`ms_sentinel_cleanup.php` reads only `ms_sentinel_manifest.json`. A dry run (the default) prints the rows it would delete per table; `--apply` deletes, retries the deletes a foreign key refused after the others, then counts every step again and prints `remaining_rows_per_table`. The run is clean only when that is empty; then the manifest is removed. Otherwise it exits 1 and keeps the manifest.

- An organisation is touched only while `school_setup.SchoolName` still starts "MS TEST ORG" (if another session has taken an id over, it is skipped and named, never deleted).
- Deletes are: any base table with a `sub_institute_id` column, restricted to the manifest organisations (leave rows, ledger, stamps, policy versions, `tenant_setting`, attendance, payroll, allocation, holidays, weekdays, leave types, departments, and the audit events `g2g_event` / `g2g_audit_change` / `g2g_audit_legacy` with their delivery rows); then rights by the organisations' profiles; tokens by their users; then users, profiles, the organisations, and the client the provisioner made for E.
- The audit seal table (`g2g_audit_seal`, tenant 0) is never touched. If a seal run covered the proof's events before the cleanup, a later seal check over that range will see the missing events; the onboarding cleanup does the same.
