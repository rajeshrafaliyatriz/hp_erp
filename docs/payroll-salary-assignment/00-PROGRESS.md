# Futureversity Group: salary structures into live DB3 (progress)

**Read this first after any compaction or new session.** Then read the approved plan: `C:\Users\vivek\.claude\plans\pasted-content-id-1847-i-want-tranquil-marshmallow-of-72446e77-09a0-4e0e-a562-fd9b98acfe04.md`.

Aggregates only in this file: **no salary figures, no names, no personal identifiers, no credentials.** Private material (backup, per-person plan, rollback) lives outside the repo in `D:\dev\fv-salary-db3-20261223\`.

## Original requirement (owner's task, 23 Dec 2026, paraphrased without credentials)
Assign salary structures directly in live DB3 (`128.199.17.97`, db `hp_erp`; credentials were given in the task message and are passed as environment variables at run time, never stored) for the Futureversity Group staff listed in the owner's Excel workbook (`C:\Users\vivek\Downloads\Employee details -HRMS.xlsx`).
1. Identify the group, its institutes and centres in DB3. Match every Excel employee to the existing employee record (names, codes, institute and centre). **No duplicate employees.**
2. Structure per employee: Basic 50% of gross, HRA 25%, Special Allowance 25% (total exactly equals gross). Confirm the HRA formula with the owner and check monthly vs annual before writing.
3. Direct live implementation on the existing payroll architecture: reuse components, compute per employee, keep tenant / institute / centre / employee links, preserve existing history, **no duplicate structures**, total = gross, **backup before updating, transactions, rollback**, skip ambiguous or unmatched people and report them. Must show correctly in the existing Payroll screens. No payslips, no payments, no unrelated records, no unnecessary code changes.
4. Verify real DB3 records afterwards and report in **simple Gujarati**: totals, matched, assigned, institute-wise and centre-wise counts, updated structures, skipped people, gross and component totals, backup and update status, screen URLs.
Also: strict confidentiality of salary data. Execution framework supplied by the owner: plan first, keep this progress file, resume from it, no assumptions, parallel agents where safe, targeted testing, final verification report.

## Decisions (owner, 23 Dec 2026)
| # | Decision | Source |
|---|---|---|
| D1 | HRA = 25% of **Gross** (Basic 50 / HRA 25 / Special 25) | owner answered the confirmation question |
| D2 | "Current Salary" = **monthly gross**, used as is | owner answered |
| D3 | Tenant 17 head id 20 "Basic" (fixed 10,000): the 10,000 was added casually, follow the sheet. Read as: reuse it, set fixed amount to 0 | owner's free-text answer (interpretation flagged to owner) |

Defaults chosen by the build (all in the approved plan): structure year 2026; whole-rupee split with Special Allowance as the balancing figure; skip and report conflicts, unmatched, single-key people; no employees created; `tbluser` untouched.

Build decision (made during pre-flight, to be reported to the owner): **D4**, a workbook row whose employee code or email also belongs to a *different* employee record is settled only when DOB, PAN and joining date back one record (at least one agrees, none disagrees) AND every other candidate is contradicted by at least one of them. Otherwise it stays ambiguous and is skipped. This settled 5 people (HR data defects: 2 employees share one employee code, and 3 emails sit on the wrong record). Each is listed in the private notes and goes in the report so the owner can confirm.

## Status
| Step | State |
|---|---|
| 0 Progress doc and private folders | DONE |
| 1 Pre-flight (read-only dry-run against live, hash the workbook) | DONE 23 Dec 2026 (re-run again right before apply) |
| 2 Dry-run report | DONE: 170 people in the workbook = 157 to assign + 3 salary conflicts + 10 not in the system |
| 3 Independent Python expected-rows check (helper agent, no DB access) | DONE 23 Dec 2026: an independent re-implementation of the policy (Python, from the workbook and a tbluser snapshot only) gives the SAME 157 people, the same tenant for each, and the same Basic / HRA / Special amount for each (0 differences); the same skipped rows (3 salary conflicts, 10 people not in the system = 17 rows). Its judgement calls (all applied literally, all reported to the owner): 4 matches where code + email + name agree but DOB / joining date / PAN differ in the DB; 1 name-only match corroborated by joining date (NAEMD:14); 3 people whose salary exists only in the "All Verticals" digest |
| 4 Backup outside repo + manifest | DONE twice. The first backup (~18:58) was superseded after the review fixes; the **final backup** was taken read-only right before the apply (both payroll tables dumped, per-row hashes, plan frozen from the same snapshot, server identity recorded; 0 payroll rows exist for the 157 people; plan hash unchanged) |
| 5 Rollback script written and rehearsed | DONE: rehearsal on session-only temporary copies (apply + forced failure + rollback = copies restored exactly); rollback dry-run on the real tables after the apply (all 8 tenants, rolled back at the end) = tables would match the backup exactly; `after/rollback.sql` written |
| 6 Script review (helper agent, no DB access) | DONE 23 Dec 2026; every blocker and major finding fixed or decided (day_count kept as '1', disclosed; tenant-coverage guard; journal read-back; lock before COMMIT; guarded rehearsal session; fingerprint allow-list; split force / ignore-payroll flags) |
| 7 Apply, one transaction per tenant | **DONE 23 Dec 2026 (~19:27 IST)**: tenant 25 first (verified, rollback dry-run), then 24, 19, 21, 22, 20, 18, 17. All 8 transactions committed; 157 of 157 planned people written |
| 8 Verification V1 to V3 | **DONE**: V1 database checks 16 of 16 passed; V2 + V3 the application's own readers 26 of 26 passed |
| 9 DB-CHANGELOG row | DONE (`PAY-1`, counts only) |
| 10 Gujarati report | In the final chat message (not stored here: it names people) |

## Facts established (read-only, 23 Dec 2026, live DB3, MariaDB 10.1.48 non-strict)
- Group = tenant 17 "Future Varsity (Group)"; branches 18 NAEMD, 19 NASM, 20 LSI, 21 NAFDI, 22 IMSR, 23 LG, 24 GAPA, 25 NAMG (`school_setup.parent_sub_institute_id` = 17). WACP (26) and ADI (27) are stand-alone. School year 2026.
- Centres = `org_locations` per tenant, linked by `tbluser.location_id`.
- Payroll = `payroll_types` (pay heads per tenant) + `employee_salary_structures` (one row per employee, year, tenant; JSON of head id to amount). Before this work: structure rows only for tenants 1, 3, 4, 6, 7; none for tenants 17 to 27; AUTO_INCREMENT 129 (structures) and 23 (heads).
- Pay heads in tenants 17 to 27 before this work: only id 20 "Basic" (Flat, fixed 10,000) and id 21 "PF" (12%) in tenant 17.
- Engine facts that shaped the design: Save on the Salary Structure screen clamps a Flat head with a non-zero fixed amount onto every employee; structure amounts are monthly; Jan to Mar payroll reads year + 1; the employee list inner-joins the profile master.
- The Employee Details drawer has no salary tab, so no frontend change is needed or made.
- Workbook: 12 sheets. 8 institute sheets (160 people with code, email, name) duplicated by the "All Verticals" digest; WACP 4 and ADI 4 people; Directors has no salary.
- Dry-run before approval: 160 people matched one active user each (0 ambiguous); 157 to assign, 3 salary conflicts, 10 unmatched, 1 single-key match to corroborate.
- Pre-flight with the strict matching (23 Dec 2026, workbook SHA-256 `cd8998bb...295ed87`): **157 to assign** (tenant 17: 74, 18: 19, 19: 8, 20: 19, 21: 11, 22: 18, 24: 5, 25: 3), basic + HRA + special equals gross exactly; skipped: 3 salary conflicts between sheets (FVEG:39, FVEG:42, FVEG:72) and 10 people who are not in the system (WACP 4, ADI 4, 2 FVEG people who appear only in the "All Verticals" digest). Plan hash is in `plan/summary.json` (private).
- Live DB facts for the apply: InnoDB; session `sql_mode` = NO_ENGINE_SUBSTITUTION (the apply session sets strict mode); REPEATABLE READ; server time zone is IST while the app writes UTC (config/app.php), so inserted timestamps are UTC strings; `employee_salary_structures.year` is a `year(4)` column; `payroll_types` has FKs to `tbluser` (created/updated/deleted by) and `school_setup`, no triggers; the DB user has all privileges.
- The Salary Structure screen's own insert sets only `created_at` (no `created_by`, no `updated_at`); the apply mirrors that exactly.
- Screen visibility: all 157 appear on the Salary Structure screen (profile join). The Salary Structure Report also inner-joins `hrms_departments`: 156 of 157 appear; 1 person (tenant 18) has no department in the system and will not show in that report. Not fixed (`tbluser` is out of scope); reported to the owner.

## Modified files and database objects
**Live DB3 (`hp_erp`), 23 Dec 2026** (counts and ids only; the per-row detail is in the private journal):
- `payroll_types`: **23 rows inserted** (ids 23 to 45): Basic, HRA and Special Allowance (earning, Flat, fixed amount 0, status 1, `day_count` '1') for tenants 18, 19, 20, 21, 22, 24 and 25 (3 each); HRA and Special Allowance for tenant 17. **1 row updated**: id 20 (tenant 17 "Basic") fixed amount '10000' to '0' (decision D3).
- `employee_salary_structures`: **157 rows inserted** (ids 129 to 285), year 2026, in each person's own tenant. By tenant: 17: 74, 18: 19, 19: 8, 20: 19, 21: 11, 22: 18, 24: 5, 25: 3. **0 existing structure rows were changed** (none existed for these people).
- Nothing else: no `tbluser` row, no payslip, no payment, no other tenant, no other pay head (PF id 21 is untouched).
- Money totals (gross and the three components, per institute and for the group) are deliberately **not** written in this repo file: they are in the private `after\verify-report.json` and in the owner's report. The check result: the three components add up to the gross exactly, for every person and in total, and equal the plan.
- AUTO_INCREMENT before: pay heads 23, structures 129. After: 46 and 286 (checked after the apply).

**Repo files** (documentation only; no code, no migration, nothing committed): this folder, and one row `PAY-1` in `docs/agentic-crm/DB-CHANGELOG.md`.

**Outside the repo (private, never commit):** `D:\dev\fv-salary-db3-20261223\` with `scripts\` (plan, backup, apply, rollback, verify, readers), `before\` (backup + SHA-256 manifest, taken right before the apply; the first backup is in `before-superseded-1\`), `plan\frozen.json`, `after\journal.json` (every id written), `after\rollback.sql`, verify and rollback reports, `independent\` (the second implementation's result).

## Issues found and how they were handled
- 5 workbook rows had a code or email that also sits on a different employee record (HR data defects). Rule D4 settles a row only when DOB / PAN / joining date back exactly one record; otherwise it is skipped. 5 people were settled this way; reported to the owner.
- The Salary Structure screen clamps a Flat head's non-zero fixed amount onto every employee, so the new heads are Flat with fixed amount 0, and head 20's 10,000 was reset (D3).
- `day_count`: the new heads use '1' (same as the group's existing Basic and PF). The old Blade page (`/employee-salary-structure`) hides heads with `day_count` 1 and would post 0 for them if someone saves from it; the new frontend does not. Disclosed to the owner: do not Save from the old page, and check "Day wise count" before the first payroll run (the label and the engine disagree on which value pro-rates).
- PF in the engine counts only heads named exactly BASIC, D.A or GRADE PAY; our head is "Basic". Not part of this task; flagged.
- Jan to Mar 2027 payroll reads 2027 structures: use the existing Roll Over screen.
- 1 person (tenant 18) has no department in the system, so the Salary Structure Report hides them (the Salary Structure screen shows them). `tbluser` is out of scope, not changed.
- Skipped, reported separately: 3 people whose two sheets give different salaries (conflict, not guessed) and 10 people not in the system (none created).
- A pre-apply code review by a second agent found one blocker (a failure after COMMIT treated as a rollback), two other blockers (day_count, tenant coverage) and several majors; all were fixed or decided before the first live write.

## Verification results
- Independent re-implementation (Python, no DB): the same 157 people and amounts, 0 differences.
- Rehearsal on session-only copies (with a PHP guard against real-table writes): negative test refused, apply, read-back, rollback restored the copies exactly.
- After the apply, V1 from the database (`fv_verify.php --all`): **16 of 16 checks passed**: every tenant has exactly one Basic, HRA, Special Allowance head; every planned person has exactly one structure with the planned amounts that add up to gross; the journal rows exist exactly as written; no extra rows in tenants 17 to 27; no duplicates in the whole table; every backed-up row unchanged except head 20; the only new rows are the journal's 23 and 157; `tbluser` of the planned people unchanged; per-tenant and centre-wise totals equal the plan.
- Rollback dry-run on the real tables (rolled back at the end): all 8 tenants, 157 structure rows and 23 heads would be deleted, head 20 restored, tables would match the backup exactly.
- V2 and V3 with the application's own code (read-only session): Payroll Type screen, Salary Structure screen (2026) and Salary Structure Report for all 8 tenants, Performance current CTC (gross x 12) and the monthly payroll engine for a sampled month: **26 of 26 passed**. No browser was used: the owner should look at the screens (URLs are in the report).

## Log
- 23 Dec 2026 18:35: plan approved by the owner; private folders and this file created. Another session is working in the repo (Organisation Management); none of its files are touched or committed by this work.
- 23 Dec 2026 18:45: pre-flight with strict matching run (read-only). First strict version found 5 people whose code or email sits on two records; added rule D4 (identity facts settle it); plan is now 157. No write to live DB3 so far.
- Private scripts (outside the repo): `D:\dev\fv-salary-db3-20261223\scripts\` (`fv_lib.php`, `fv_plan.php`, `fv_meta.php`, `fv_visibility.php`, `fv_backup.php`, `fv_apply.php`, `fv_apply_lib.php`, `fv_rollback.php`, `fv_verify.php`, `fv_readers.php`).
- 23 Dec 2026 ~19:00 to 19:20: second-agent code review delivered; fixes applied to the apply, rollback and verify scripts; first backup moved aside; **final backup** taken; `--mode=check` passed; rehearsal on session-only copies passed.
- 23 Dec 2026 ~19:27 IST (13:57 UTC): **apply**: tenant 25 (3 people) committed, `fv_verify.php` 15 of 15 passed, rollback dry-run for tenant 25 passed; then tenants 24, 19, 21, 22, 20, 18, 17 committed. 157 of 157. Whole-plan verify 16 of 16, rollback dry-run on all tenants OK, `after/rollback.sql` written.
- 23 Dec 2026: application readers (V2/V3) 26 of 26 passed; `DB-CHANGELOG.md` row `PAY-1` added. Nothing is committed to git (owner has not asked).
- 24 Dec 2026: owner asked to remove the old Blade page `/employee-salary-structure` (its Save would zero day_count 1 heads). Done in code only, no database change: `resources/views/payroll/employee_salary_structure/index.blade.php` deleted; `PayrollController::employeeSalaryStructure` and `employeeSalaryStructureStore` answer HTTP 410 to any request that is not `type=API`. The new frontend always sends `type=API`, so it is unchanged. The menu rows in `tblmenumaster_g2g` (ids 106, 311) already point to the new screens, so no menu row was touched. Roll Over page kept.
