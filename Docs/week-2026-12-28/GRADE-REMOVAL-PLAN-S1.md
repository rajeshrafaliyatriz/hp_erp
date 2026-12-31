# Removing the grade system: what went, the order, the proof (S1, 30 to 31 Dec 2026)

**Status (31 Dec 2026): the code and the DEV database are DONE and proved; nothing is merged, nothing is deployed, the LIVE database is untouched and waits for Milan's word after the deploy.**

Milan's words (his words beat the brief): "nai apde koi dead code ane dead table nai rakhvu, tu ee system ne kadhi j nakh, ane grade atyre je features, cycle, module ni process sathe connected hoi e tya thi kadhi ane proper kr, frontend, backend and database mathi kadhi nakh, clean kr, but carefully double check kri ne: grade kadhi nakhvi, but ek bhi jagya e process, cycle, feature break na thavo joiye."

## What "the grade system" was (all of it is gone)

1. **The ladder and a person's grade:** Master Setup > Designations and grades (area `org.grades`; `DesignationGrades`, `EmployeeGrade`, `DesignationGradesArea`, the starter-list command), a person's grade kept as words in `org_designation.level` (`GradeFacts`, `DbSubjectFacts::grades`), the **grade level of every Master Setup rule** (`Scope::GRADE`, `Resolver`, `Impact`, `ScopeLabels`, "Applies to: a grade" in Probation and notice), the Grade box on Add / Edit Employee, the Employee Directory Grade filter / column / download, the grade line of "Hired on an offer", the event `employee.grade_changed`.
2. **Every module's own grade field:** Recruitment requisitions (`designation_id`, `grade_id` = ladder codes; `HireTerms::designationAndGrade`), Mobility (job `grade`, promotion `current_grade` / `proposed_grade`, the grade filter and ladder of the job board, the "Add a new grade" picker), Performance appraisals (`current_grade`, `proposed_grade`), the Talent dashboard's wording, the audit catalogue and History text of those, the field labels of the appraisal form, the AI source of the internal job board.
3. **Database:** the grade-only columns (below) and the four `org.grades` versions of `g2g_ms_policy_version`.
4. **Tests, fakes, seeders and docs** of all of it.

**Not part of it, never touched:** the school ERP's student grades and marks (`standard.grade_id`, LMS, syllabus, `allow_grades`), Payroll's "GRADE PAY" head, exam / assessment "graded", Signals' evidence grades, competency and proficiency levels, "level of responsibility", the job role's own `job_level`, custom fields people named "Grade".

## The database, measured on dev AND live (all organisations; `_evidence/S1/grade-removal-inventory-before-2026-12-30.txt`, `grade-removal-live-before-2026-12-31.txt`)

| Object | Data (live = dev) | What was done on dev | Live |
|---|---|---|---|
| `talent_job_postings.designation_id`, `grade_id` | 0 rows hold a value | dropped | waits |
| `s_mobility_jobs.grade` (was NOT NULL, no default) | 1 row (organisation 3, "G5") | copied, dropped | waits |
| `s_mobility_promotions.current_grade`, `proposed_grade` | 0 | dropped | waits |
| `s_performance_appraisals.current_grade`, `proposed_grade` | 5 appraisals (organisations 1 and 3: G3, G3, G4, G5, "2"; proposed G4, "2") | copied, dropped | waits |
| `talent_internal_jobs.grade`, `talent_succession_plans.grade` | 0 (nothing read them) | dropped | waits |
| `org_designation.level` (was NOT NULL) | organisation 2: 38 rows say the word `NULL`, 5 hold org-chart texts ("Board of Director" x2, "Apex Authority", "Accounts Head", "Branch Head") | copied, dropped | waits |
| `g2g_ms_policy_version`, area `org.grades` | 4 versions (ids 102-105 on dev, 3-6 on live: the starter ladder and its "taken back" version, organisations 2 and 6; mine) | copied, deleted | waits |
| audit rows (`g2g_event`, `g2g_audit_log`, `g2g_audit_change`) | the 4 "saved Designations and grades" entries | **kept**: the log is sealed; the viewer shows them with the plain words (proved) | n/a |

No table is dropped. No index existed on any dropped column (checked on both hosts). The school ERP's `standard.grade_id` and the like are not in the list.

## Decisions

- Decision: drop `org_designation.level`, because it is the grade system's only home on a person (the original table's NOT NULL column, which nothing but grade code read: checked in `app/`, `routes/`, `resources/`, seeders and the front end), and a column nobody reads is the "dead table" he asked to be rid of. The 43 values are copied first (38 are the word `NULL`, 5 are org-chart texts) and come back with one command.
- Decision: delete the four `org.grades` policy versions with a tool (copy first, dry run first), not with a migration, because the policy store is append-only inside `app/` (a test forbids UPDATE / DELETE there) and a data change does not belong in a schema migration (`DB-RULES.md`). The audit log of those saves is kept.
- Decision: the promotion keeps the better write it was given on 30 Dec (the person's FIRST LIVE designation row, the person's own record locked first so two clicks leave one row) with the grade left out, because going back to "any row" would make a promotion land on a deleted row.
- Decision: the "current designation" and "current grade" defaults of a promotion and an appraisal (30 Dec follow-up) are removed with the grade; the forms are as they were before the grade work.
- Decision: the old migration `2027_01_29_130000_add_designation_and_grade_to_talent_job_postings` stays as history (it has run on both hosts, and a test of the baseline migrations names it); the new migration takes the columns out. A fresh install runs both and ends with no column.
- Decision: a grade an OLD screen still sends (on a save, or as `?grade=` in a list) is not listened to and breaks nothing: every controller reads only the keys it validates. Proved in tests and on dev.
- Decision: the migration is guarded (information_schema, the form DB-RULES verified on MariaDB 10.1 and 10.11), repeatable, shows every statement under `--pretend`, and its `down()` gives the columns back empty; the values come back from the copy.

## The order that keeps the live site working (this matters)

The live site runs the OLD code, which reads and writes these columns (a Mobility job needs `grade`, a promotion needs `proposed_grade`). So:

1. Milan merges the back-end PR, then the front-end PR (the old back end still demands a promotion's `proposed_grade`, so a new front end on the old back end would break promotions: **back end first**), and deploys.
2. Only then, and only on Milan's word for each step, on LIVE: (a) `grade-removal-data.php live backup <folder>` again (the data may have changed since 31 Dec), (b) `grade-removal-apply.php live up --owner-go` (one file, the before and after image, `--pretend` first), (c) `grade-removal-data.php live policy-rows <folder> --apply --owner-go`, (d) the real-route proof on live is not possible (it writes, even rolled back, on the deployed host): a no-login look at the deployed screens instead, and the inventory again. Each step gets a row in `docs/agentic-crm/DB-CHANGELOG.md` (S1-G3 and S1-G4 hold dev now).
3. Undo, if ever asked: `grade-removal-apply.php live rollback --owner-go`, then `grade-removal-data.php live restore <folder> --apply --owner-go`. Tested on dev: the inventory after the round trip is identical to the one before.

## The proof ("carefully double check")

| What | Result | Where |
|---|---|---|
| Back end: every test file that mentions anything the removal touched (MasterSetup, Talent, Mobility, Performance, EmployeeRecord, Audit, Fields, Leave, Automation ...) | 6,317 tests in 296 files run on 31 Dec: 6,314 pass; the 3 that fail are not about the grade: `OrgAccountsApiTest` (query count 76, limit 70: the sign-in checks of every request grew since 22 Dec) and two static scans of `app/Domain/Intelligence/Findings/*` (another session's new files). Each batch: Master Setup 2,771 OK; Talent + Mobility + Performance + Employee record 1,480 OK; the rest 2,066 with those 3 | `batch1_out.txt` to `batch3_out.txt` (scratchpad), summarised in `PROGRESS-S1.md` |
| Back end: new tests for what must still work | Mobility promotion / job / filters, appraisal, requisition, Employee Directory and the migration | `tests/Feature/Mobility/MobilityWithoutGradeTest.php` (12), `tests/Feature/Talent/PostingWithoutGradeTest.php` (4), `tests/Feature/EmployeeWithoutGradeTest.php` (4), `tests/Feature/GradeColumnsRemovalMigrationTest.php` (6) | in the repo |
| Master Setup wiring | `php artisan master-setup:wiring`: 489 setting-reader pairs, every reader exists | run 31 Dec |
| Front end: `tsc` | 21 errors, none in a file this work touched (the others: stale `.next` types, another session's signals and weekly-off tests, the help-guide registry test) | 31 Dec |
| Front end: `eslint` on every changed source file | 2 errors, both there before (a `setState` in an effect in the directory view mode and the add-employee sheet) | 31 Dec |
| Front end: tests of master-setup, organization, hrms, fields, talent | 4,895 of 4,895 pass (1313 + 377 + 331 + 749 + 2125) | 31 Dec |
| The real routes on the real dev schema, rolled back (organisations 6 and 2): Employee Directory (list, old `?grade=`), reference data, one person, hire terms, an edit that still sends a grade, History, Mobility filters / jobs / overview / promotions (create, complete, readiness), appraisals (list, create), requisitions (list, create with old codes), all 15 Master Setup areas, `org.grades` is a 404, Probation and notice (scopes, resolve, history, impact), onboarding probation, offboarding notice default, Talent dashboard, Audit Log incl. the four old entries, a plain employee's refusals; every count equal after the rollback | **ALL PASSED**, both organisations | `_evidence/S1/grade-removal-dev-proof-org6-2026-12-31.txt`, `...-org2-...txt` |
| The way back on dev | up, rollback, restore from the copy: the inventory is IDENTICAL to the one before; then up again | `_evidence/S1/grade-removal-dev-*-2026-12-31.txt` |
| A final search for any word of the grade system | back end and front end: only the unrelated hits listed under "Not part of it", the two migration files, the tests that assert the grade is gone, and two stale comments in another session's weekly-off files | `PROGRESS-S1.md` |

## Files

Back end (hp_erp, `Milan-2`): deleted the Master Setup grade classes, `EmployeeGrade`, `DesignationGrades`, the starter-list command, 18 grade-only test files and their test world; edited the Employee Directory and hire-terms controllers, `HireTerms`, the three Mobility controllers, the appraisal controller, the requisition controller, the Master Setup core (`Scope`, `Resolver`, `Impact`, `ScopeLabels`, `SubjectFacts`, `Resolution`, `DbSubjectFacts`, the Probation and notice area and policy), the audit catalogues, History, the seeder, `config/fields.php`, the AI talent source, comments; new: the migration, four tests, the tools in `Docs/week-2026-12-28/_evidence/S1/tools/` (`grade-removal-data.php`, `grade-removal-apply.php`, `grade-removal-dev-proof.php`). Front end (g2gv0, `milan1`): deleted the Master Setup grade form and its helpers, the directory grade filter, and the grade-only tests; edited the Add / Edit Employee forms, the directory list and its download, hire terms, the Mobility, Performance and Recruitment screens, the Master Setup copy and types, the services and the presentation sentences; new: two payload tests.
