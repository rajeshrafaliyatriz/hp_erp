# HANDOVER - Future Varsity group: branch-switch fix and employee onboarding (session of 14 Dec 2026)

Written for: a fresh Claude Code session that continues this work on 15 Dec 2026 without today's conversation. Verified at the safe stop (about 18:45 IST, 14 Dec 2026). Tags: **verified** (measured or run at the safe stop), **read** (source/log), **inferred**, **unverified**.

This session is identified by its scratchpad id `041c2eee-d9fe-4d0f-8a02-aa7925ad955b` and by the owner's folder `Downloads\futur vercity emplooyees\_onboarding-2026-12-14\`. Several OTHER sessions work in the same repo at the same time (Roles and Permissions, Workflows and Schedules, Communication, Capability). Nothing below claims their work.

## 0. Where the work stands (read this first)

| Thing | State |
|---|---|
| A. Fix of "The delegate record for this branch is inconsistent..." | **DONE.** Code committed `3ab86609` on `Milan-2`, pushed, **PR #645 MERGED into main on 2026-12-14 10:33 UTC** (verified with `gh pr view`). db3 repair done (one dead row deleted). Whether the BACKEND is deployed to hp.triz.co.in is **unverified** (deploy is the owner's step). |
| B. Onboarding of Future Varsity employees into db3 | **DONE for 169 of 181 people**: 152 added + 17 already present (blanks filled). **Not written: 12 people** (11 for ADI/WACP, 1 for NASM). Live data is in db3 now (verified at the stop: 152 people, 9 centers, 74 departments, 113 job roles, 152 history rows all present, unchanged by anyone since). |
| Repo docs of this session | **UNCOMMITTED** (see section 9). Not pushed. A backup copy is in the owner's folder (`repo-docs-backup\`). |
| Anything running | **Nothing started by this session is running.** No background task, no migration, no deployment. (Four `node` processes exist on the PC from 09:54 and 12:41; they are not from this session and were not touched.) |
| What changed since the work: | **WACP (tenant 26) and ADI (tenant 27) now exist in db3** (created 14 Dec 11:22 and 11:23 UTC by someone else, `parent_sub_institute_id` NULL, one user each). The 11 held people can now be onboarded (section 11, step 3). |

## 1. Objectives of this session
1. The Future Varsity group admin (user 585, `admin@futurevarsity.edu.in`) got "The delegate record for this branch is inconsistent; run `php artisan group:reap` and tell an operator" when entering a branch from the switcher. Owner: "analyse the db3 database first, then solve it". Later: "push it to both branches and make one PR, I will merge" (only the back end changed, so only hp_erp has a PR).
2. Owner: onboard the Future Varsity employees (Excel sheets in `Downloads\futur vercity emplooyees\`) into db3, institute-wise and center-wise, with proper mapping so that nothing is left out and no link is broken. Nothing may be emailed or texted.

## 2. Problems found
- **A.** `group_delegates` row 1 (group admin 585, branch NAEMD = tenant 18) pointed at delegate user 607, whose `tbluser` row had been hard-deleted (who did it is **unknown**: db3 has no user-audit table; `group:demo-seed --remove` only soft-deletes). The row was marked revoked at 09:50 UTC. `GroupDelegates::existing()` threw. The message's advice was a dead end: `group:reap` only marks such a row revoked and `existing()` threw before looking at `revoked_at`. Only NAEMD was affected: the other 7 branches were checked with the real code, read-only.
- **B.** The 9 Excel files are **one workbook saved under 9 names** (every sheet content-hashed: identical). Reading all 9 would have created every employee 9 times. Source data is messy (swapped columns, invalid Aadhaar/PAN, same code on two people, same email on two people, no email for ~20 people). tbluser.email is NOT NULL and globally unique. The app only accepts a reporting manager from the SAME institute.

## 3. Work completed (this session, verified)
**A. Branch-switch fix**
- `app/Services/Group/GroupDelegates.php`, `existing()`: a pointer row whose delegate user is gone is now dropped and `forEntering()` builds a fresh delegate (authority lives in `group_admins`, checked before). A pointer at a LIVE user that is not this admin's delegate is still refused (409), nothing touched, and the message no longer says `group:reap`.
- `tests/Feature/GroupSwitchTest.php`: two new tests. The hard-delete + reaper + re-enter test fails with 409 on the original code and passes now (mutation-checked). The live-user guard test passes both ways (it pins that the fix did not loosen that case). **GroupSwitchTest 25/25, re-run at the stop: OK (25 tests, 154 assertions).**
- db3: one guarded `DELETE` of `group_delegates` id 1 (WHERE pins all four ids + NOT EXISTS user 607, rolled back unless exactly 1 row). Before-image and `revert.sql` in `Docs/multi-institute-hierarchy/_evidence/fv-naemd-dangling-delegate-2026-12-14/`. DB-CHANGELOG **row 111**. At the stop `group_delegates` has rows for tenants 19, 20, 21 and 24 and **none for NAEMD yet** (the next click on NAEMD creates it).
- Commit `3ab86609` (10 files: the fix, the tests, the DB-CHANGELOG row, the 00-PROGRESS section, the evidence folder), PR #645 (merged).
- 9 stale tests fail with or without the fix (8 in `tests/Security/GroupDelegateCurrentBehaviourTest.php`, 1 in `GroupDelegateGatesTest`): they pin the old resolver that accepted a status-0 token; commit `4e187781` made it refuse (401). Not touched.

**B. Employee onboarding into db3** (DB-CHANGELOG **row 111b**; evidence `Docs/multi-institute-hierarchy/_evidence/fv-employee-onboarding-2026-12-14/`, no personal data)
- Row counts before -> after: `tbluser` 439 -> 591 (+152), `org_locations` 25 -> 34 (+9), `hrms_departments` 1,269 -> 1,343 (+74), `s_user_jobrole` 5,108 -> 5,221 (+113), `s_mobility_transfers` 105 -> 257 (+152); `school_setup`, `tbluserprofilemaster`, `group_admins`, `group_delegates` unchanged. Delta equalled the created ids.
- People added per institute: group (tenant 17) 79, NAEMD (18) 4, NASM (19) 8, LSI (20) 20, NAFDI (21) 13, IMSR (22) 18, GAPA (24) 6, NAMG (25) 4. 140 reporting lines linked. 17 existing people got blank fields filled (never overwritten); one guarded UPDATE gave an existing director his job role.
- Method: dry run -> rehearsal of the real writes in ONE transaction on db3 that was rolled back -> apply, one transaction per institute -> delta check -> second dry run plans 0 new rows (idempotent). Verification after apply: 0 departments/centers/job roles pointing nowhere, 0 managers outside their institute, 0 reporting loops, 0 duplicate employee numbers, 0 people without a role. The app's own `php artisan org:check --connection=live`: the only FAIL is 6 NAEMD rows that were inconsistent BEFORE this run.
- Nothing emailed or texted; `EmployeeFactory::issueInvite` never called; new people have a random password nobody knows (cannot sign in until invited); no `employee.hired` events recorded.
- Rollback `fv_rollback.php` was tested in check mode (runs inside a transaction, rolls back; proved it returns every table to its pre-import count). It is NOT applied.

## 4. Work partially completed
- Onboarding: see section 5 for the 12 people not written and the open items. Browser/UI check of the Employee Directory and the group switcher with the new people: **not done**. Sign-in of a new person: **not possible/not tried** (no invites).
- Repo docs: written, uncommitted.

## 5. Not done / pending decisions (nothing here was approved by the owner yet)
1. **WACP (26) and ADI (27)**: the institutes exist now but are top-level orgs (parent NULL), not under the group (17). Decide: attach to group 17 (`php artisan group:link link ...`, check the command's help first; `GroupAccess::attach` enforces depth two), then add their 11 people (8 staff + 3 directors) with the importer (section 11).
2. **NASM's Institute Incharge** exists only as user 582 inside NAEMD (created 21 Nov by user 479; 7 competency ratings and 7 roster-provenance rows reference her). So she was not added to NASM and NASM's 8 staff have no reporting manager. Decision: move her (tbluser tenant + profile + those two tables) or leave.
3. **6 NAEMD people** whose center and department disagree (ids 564, 574, 575, 577, 578, 579; `org:check` R7 FAIL, pre-existing). Proposal: move each to the same-center department (the Kalyan/Ghatkopar admissions departments, the Support department, a new Institutional Leadership one). Needs a yes: it changes existing data.
4. 21 people have placeholder emails `<name>@onboarding.invalid`; 13 have `NOCODE-<tenant>-NN` codes; HR must enter the real values. Two emails in the sheet belong to a different person already in db3 (check which is right).
5. NAEMD's 16 existing people keep `FV-00NN` numbers while the sheet has JESE codes (not overwritten). Decide whether to replace.
6. 12 demo employees (`@g2g-demo.example`, 6 each in NASM and LSI) still count in headcounts. Decide whether to soft-delete.
7. 19 reporting lines to somebody in another institute cannot be stored (the app refuses). Nothing to do unless the rule changes.
8. Not imported on purpose: salary (Payroll keeps it in salary structures; the Directory has no salary field), the official contact number (no column), invalid Aadhaar/PAN values. All 168 employee rows' issues are in the owner's Excel report.
9. IMSR and LG: all 18 people of the "IMSR & LG" sheet were put in IMSR (the All Verticals sheet lists them all as IMSR, nobody as LG). One of them is not in All Verticals at all.

## 6. Decisions
**Approved by the owner (his words):** solve the db3 error after analysing db3; push and make one PR (he merged it); onboard the employees into db3 institute-wise and center-wise with nothing left out; (earlier, standing) nothing is ever emailed or texted.
**Made by me, NOT yet reviewed by the owner:** the center rule (the Center column wins unless the Location text names a specific center while the column says the generic FV-Malad; where both a generic and a specific place are named, the column wins); canonical department names = the owner's NAEMD names where one exists, otherwise the sheet's; one department row per center (plan rule D1); job roles created per department row (plan D5); IMSR&LG -> IMSR; people who are somebody's manager get the "Reporting Manager" profile, everyone else "Employee", nobody gets admin or HR rights; invalid Aadhaar/PAN left blank, swapped DOB/DOJ and swapped Aadhaar/PAN columns fixed; same code on two people in one institute: the first row keeps it; no `employee.hired` events; created_by = 585.

## 7. Changes by layer
- **Frontend:** none by this session. **API:** none (the existing switch endpoint now answers 200 instead of 409 in the dangling-delegate case). **Backend code:** `GroupDelegates.php` only. **Migrations:** none run by this session. **Database (db3, data only):** DB-CHANGELOG row 111 (one row deleted) and row 111b (the import). Dev database (202.47.117.220): untouched.

## 8. Files and paths
- Code merged: `app/Services/Group/GroupDelegates.php`, `tests/Feature/GroupSwitchTest.php`.
- Repo evidence (no personal data): `Docs/multi-institute-hierarchy/_evidence/fv-naemd-dangling-delegate-2026-12-14/`, `Docs/multi-institute-hierarchy/_evidence/fv-employee-onboarding-2026-12-14/` (README, row counts before/after, verification, org:check output).
- Progress log: `docs/multi-institute-hierarchy/00-PROGRESS.md` (two 14 Dec sections). DB log: `docs/agentic-crm/DB-CHANGELOG.md` (rows 111 and **111b**). Row 111b is labelled `111b` because the Workflows session already owns 112 and other sessions are still appending; do not renumber it to a sequence number without re-reading the file.
- **Personal data and tools (owner's PC, NOT in the repo):** `C:\Users\MILAN\Downloads\futur vercity emplooyees\_onboarding-2026-12-14\` : `FV-onboarding-report-14Dec2026.xlsx` (6 sheets, the owner reads this), `fv_extract.py` (workbook -> raw), `fv_normalize.py` (raw -> clean records + issues), `fv_import.php` (`--apply`, `--rehearse`, default dry run, `--tenant=N`), `fv_rollback.php` (check mode default, `--apply` to undo), `fv_director_role_fix.php`, `fv_report.py`, `fv_report_export.php`, `working-data\` (raw and normalised JSON), `rollback-data\` (created ids, before-images of the filled blanks, row counts, verification), `repo-docs-backup\`. The scripts have the old scratchpad path in a `SP` constant and the workbook path in `SRC`: change them to the owner's folder before running.
- Memory: `g2g-fv-employee-onboarding-dec2026.md`, `g2g-multi-institute-hierarchy.md` (14 Dec paragraph).

## 9. Git state at the stop (verified)
- hp_erp, branch `Milan-2` (no worktree). Local is 0 behind and **8 ahead** of `origin/Milan-2`: those 8 commits are other sessions' unpushed work, **not this session's**. This session's only commit, `3ab86609`, is pushed and merged (PR #645).
- **This session's UNCOMMITTED changes in hp_erp:** `docs/agentic-crm/DB-CHANGELOG.md` (only my row 111b plus the corrected timestamp of my row 111; the other added rows 113-117 are other sessions'), `docs/multi-institute-hierarchy/00-PROGRESS.md` (my 14 Dec "later" section), the new folder `Docs/multi-institute-hierarchy/_evidence/fv-employee-onboarding-2026-12-14/`, and this handover file. Everything else in `git status` (controllers, routes, platform-services docs, LmsSidebar, tests...) belongs to other sessions: **unverified/not mine, do not commit it**.
- g2gv0, branch `milan1`: **nothing from this session**; its uncommitted files are other sessions' (Role and Permissions, audit log, automations, capability).
- Not committed because the owner has not asked for it. When he does: `git add` only the four paths above (the shared DB-CHANGELOG must be staged by hunk or after the other sessions have committed theirs). Repo trap: git tracks `docs/` in lowercase while the disk folder is `Docs/`; check `git diff --cached --name-only | grep -c '^Docs/'` is 0 before committing.

## 10. Testing evidence
Run in this session: GroupSwitchTest 25/25 (twice, last at the stop); new test fails 409 on the original file; Overview, NextSteps, LoginResponse suites green; 9 stale tests fail identically without my change. Import: dry run, rolled-back rehearsal (190 people inside, 42 after = unchanged), apply with row-count delta, org:check, idempotent second dry run, rollback check mode, read-only db3 re-check at the stop. **Not run:** the full test suite, any browser/UI check, any sign-in as a new person, the g2gv0 tests.

## 11. Next steps, in dependency order (resume here)
1. Re-verify (read-only): `git status` in both repos, `git log --since="2026-12-14"`, `gh pr view 645`, and db3: tenants 17-27, my 152 people, `group_delegates`. Read the other sessions' handovers under `Docs/platform-services/*/` and `Docs/capability-intelligence/21-*`, especially anything that touches `EmployeeDirectoryController`, `MenuRight` or the menu-rights shadow log (they are uncommitted in the working tree).
2. Ask the owner: attach WACP (26) and ADI (27) to the group? Then run `php artisan group:link` (read its help; one institute at a time).
3. Onboard the 11 held people: in `fv_normalize.py` set `SHEET_TENANT['WACP']=26`, `SHEET_TENANT['ADI']=27`, `SCOPE_TENANT['ADI']=27`, `SCOPE_TENANT['WACP']=26`; re-run extract + normalise. **First check that tenants 26 and 27 have `tbluserprofilemaster` rows with role_key `employee` and `reporting_manager`** (new orgs may have none; the importer takes the profile ids from that table). Create their centers (the sheet says FV-Malad for all 11). **Back up `rollback-data\created-ids-and-before-images.json` before running `--apply` again** (a new apply overwrites `fv_created.json`); use `--tenant=26` and `--tenant=27`; dry run, then `--rehearse`, then `--apply`; add a DB-CHANGELOG row with a unique label.
4. Owner decisions in section 5 items 2, 3, 5, 6 (each is a small guarded script with a before-image).
5. Look at the result in a real browser: group switcher into each institute, Employee Directory, Organization > Centers, Departments; check the new people's counts against the Excel report. Do not send invites until the owner says so.
6. When the owner asks: commit the four paths of section 9 (and only those).

## 12. Known limitations and risks
- The 152 people cannot sign in until invited; placeholder emails must be replaced first or an invite would go nowhere.
- Role/menu-rights enforcement (the Roles and Permissions session's shadow-mode `EnforceMenuRights`) may change what Employee and Reporting Manager profiles see; nothing here was checked against it.
- The importer matches existing people by email, then by name inside the institute; two different people with one name in one institute would be merged. Not present in today's data.
- Pre-existing and not mine: the 6 R7 rows, 12 demo employees, 9 stale security tests.
- The DB-CHANGELOG row 111 (already merged) says "10:19 PC clock"; that was the PHP/UTC clock (15:49 IST). The uncommitted working copy has the correction.
- A dead `group_delegates` row would now be healed by the code, but the backend deploy to production is unverified; until then only the db3 data repair protects NAEMD (done).
