# The approved prompt (V2), used verbatim for this task

Approved 2026-12-22 together with the owner's three answers (see 00-PROGRESS.md section 0).


**Task.** Merge Shift Master, Attendance and Schedule Management into one system under HRIT Management, wired to Talent Management, Organisation Management and the Employee Directory. Build it completely. Then run the small test set in section 7. Then stop, so I can push and go live.

**My answers already given.** (a) Pay-neutral first. (b) Dev and db3 together, with the safeguards in section 3. (c) Finish the full development first; test a small number of the most important checks after.

**0. Keep your place.** Create `Docs/platform-services/shift-schedule/` with `00-PROGRESS.md` (my original task pasted verbatim in `_original/`, the plan, status, decisions, files changed, issues, test results). Update it after every step. Tag every claim *verified*, *read in source*, *inferred* or *unverified*. Keep evidence in `_evidence/`. A new session reads the progress file first; never rely on the conversation.

**1. What this really is.** Three things are glued together: the shift catalogue (`hrms_shifts`, a label that nothing reads), a person's weekly hours (the 21 `tbluser` roster columns, which attendance and payroll really read, not effective-dated, empty for about 88% of people), and what actually happened (`hrms_attendances`). Hire, CSV import, provisioning, the legacy form, the Directory and department apply each write a different subset. The offer's `punchintime/punchouttime` are lost at hire. The job is one model, one writer, and every entry path going through it. It is not a screen merge.

**2. Stage 0: raw evidence, read-only, before any design.** Save outputs in `_evidence/`.
a. `SHOW CREATE TABLE` and `COUNT(*)` per distinct value on both hosts for `hrms_shifts`, `tbluser` (shift_id, roster, joined_date, status), `hrms_attendances`, `hrms_weekdays`, `hrms_holidays`, `hrms_department_schedules`, the request and provenance tables, `general_data`. Parse credentials from `.env`; the live host is the `live` connection. A migration is not a schema.
b. Per tenant, group active employees by roster fingerprint; chart punch-in/out times and midnight-crossing punches. The shift catalogue you propose must come from this, not from invented names.
c. Grep every writer and reader of the 21 columns and `shift_id`.
d. Record the real request log of the four existing screens.
e. Read the statute text (Gujarat S&E Act 2019 as amended 2026 from the gazette; Factories Act 1948 ss.51-66 with Gujarat amendments; OSH Code 2020 and notified rules). Quote the gazette. Secondary guides conflict.
f. **Freeze a payroll baseline before changing any code:** run the existing engine for the last 3 closed months of each tenant that has attendance; save per-employee payable days and Saturday-late counts.

**3. Design: decide yourself, record each decision with its evidence.** Invariants:
- *Shift* = reusable weekly pattern (per weekday: working flag, start, end; break, grace, overnight). Saturday half-days must be representable. *Assignment* = employee to shift, effective-dated with history and before-image; department default; per-day exceptions only through the existing request and HR-approval flow. *Attendance* = what happened.
- **One roster writer.** Hire, Directory add/edit, import, department apply, request approval, shift assign and the legacy form all call it. It stamps `RosterProvenance` and writes the audit event. The 21 columns stay as a derived projection so payroll and legacy readers work unchanged. `shift_id` can never disagree with the hours.
- **One pure late/half-day/missing-punch function** used by Tracking, the HR grid, dashboards and the Monthly Report; delete the copies. `grace_minutes` and any working-week change sit behind a per-organisation switch, OFF by default, effective only from the next payroll month. Do not touch payroll's weekly-off logic.
- A person with no roster today must read exactly as today until HR acts. Backfill by preview, before-image and undo; never silently.
- Overnight: a punch belongs to the shift day it began in.
- Compliance: check shift patterns against the statute as data, shown as warnings that cite the clause, jurisdiction configurable, never a hard block.
- Hire: the offer's hours and the department default become the new hire's assignment through the one writer, inside `EmployeeFactory`/`OfferAcceptanceService` (the employee record at acceptance stays, Talent D3). Organisation add-employee preselects the department default. Include the 152 Future Varsity people on db3 in the reviewed backfill.
- One home: HRIT Management hosts catalogue, assignments, department defaults, requests and the attendance grid. Organisation Shift Master and the Directory drawer link or redirect (use the merged-screens redirect pattern and its test). Keep menu rows 433 and 434 and their `access_link`s working. Never set an anchor menu row to status 0. My Office Hours stays a no-subject self-service row. Add `EnforceMenuRights` rules for POST/PUT/DELETE `api/shifts` (role-gated only today).
- Preserve: `/api/shifts` and `/api/employees-management` response shapes, the `config/fields.php` guards and `FieldShiftTest`, audit event names, Master Setup's reads of `tbluser.joined_date`, tenant isolation (read the actual `hrms_weekdays` column, the migration has no tenant), and the NULL `role_key` fallback on dev. Talent interview schedules are unrelated.
- Database: MariaDB 10.1-safe; free migration slot (check; Master Setup holds `2027_01_22_10*`, Help Guide `2027_01_21_*`, Onboarding `2027_01_20_10*`); DB-CHANGELOG row added by patch, never restore another session's copy. Dev first. Then db3 **one file at a time** with a `zz_probe_` rehearsal, before-image and undo script. No drops or deletes of data. If dev is write-blocked, use the local clone recipe.

**4. Leads to verify by reproduction before fixing** (tag each): Monday-only readers (`AttendanceApiController.php:71,115`; `AttendanceDashboardApiController.php:67,160`); Thursday reads the Saturday column (`HrmsController.php:1823-1827`); Monthly Report versus Tracking for a person with no roster; Edit Employee always posts `schedule` (bypasses approvals; if the profile call fails every day becomes off); My Office Hours "blank" seeds Mon-Fri 9-18; `/dashboard/attendance` role gate rejects administrators; dead `hrms_in_out_times`; duplicate `HrmsAttendance` models; Shift Master hardcoded colours and defaults and delete errors going to the wrong state; unsaved department drafts lost on tab switch; hardcoded palette classes.

**5. Frontend.** Use `impeccable`, `unslop` (heydamir/unslop) and `web-design-guidelines`, plus `docs/frontend/design-tokens.md`: semantic tokens only, never edit `components/ui/*`. Compact. The design must tell people what to do without paragraphs (clear labels, empty states, the shift colour on the week grid). Every step must work in the UI: create a shift, assign people, see the roster, approve a request, correct attendance. Screenshots at 1440 and 390.

**6. Running it.** Plan with a dependency graph. At most 3 big agents at once, none may start agents, disjoint files, written contract between the backend and frontend tracks, unique scratch prefix `ss_`, no `isolation: worktree`. Commit only on Milan-2 (hp_erp) and milan1 (g2gv0), explicit paths through a private index, read `git diff --cached --name-only` before every commit. Never push or deploy. Files other sessions have uncommitted edits in (`TalentOfferController`, `TenantProvisioner`, `SchoolSetupController`, `routes/api.php`, `bootstrap/app.php`, `tblmenumasterG2gController`): change by one-hunk patch only. Check ports and sentinel org ids are free before use. End every message with a one-line status and rough percent.

**7. The small test set (after the build; do not repeat green tests).**
T1. *Pay parity:* the new system reproduces the frozen baseline with zero differences; mutate one rule to see it fail.
T2. *One real browser walk:* create a shift, assign it, hire through a Talent offer; the person shows the same shift and hours in Directory, HRIT grid and My Office Hours, and the same late status after a punch.
T3. *Roles and tenants:* the sidebar endpoint per role over real HTTP as oracle; a second tenant cannot read or write the first one's shifts.
T4. *Compliance fixtures* computed by hand from the gazette.
T5. *Existing suites* around the change (`FieldShiftTest`, `EmployeeDirectoryExperienceTest`, `MenuRightsEnforcementRulesTest`, the payroll leave-counting test, `AttendanceHealthDetectorTest`, g2gv0 `npm test`), and read the CI run.

**8. Finish.** Check every requirement against what exists and mark nothing done that was not verified. Write the report in simple Gujarati: what changed, the workflow step by step, what was tested and what was not, what remains, the screen URLs I can open, and exactly what I must do to go live (PRs to merge, deploy, which db3 migrations ran and in which order). Say plainly anything unverified.
