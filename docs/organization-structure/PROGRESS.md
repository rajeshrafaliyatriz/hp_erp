# Organization Structure upgrade: progress

Plan: `docs/organization-structure/PLAN.md`. One step file per step: `docs/organization-structure/steps/STEP-NN.md`.
Update this table after EVERY step (status, date, commit). Run only the step's 2-minute check.

| Step | Title | Size | Who | Done | Date | Commit |
|---|---|---|---|---|---|---|
| 0 | Put this plan in the repo | S | Claude | [x] | 2026-12-02 | e068bbe6 |
| 1 | Database: 4 migrations + helper (DEV only) | M | Claude | [x] | 2026-12-02 | step-1 commit |
| 2 | Centers API + menu row + rights | M | Claude | [x] | 2026-12-02 | step-2 commit |
| 3 | Departments backend | M, high care | Claude | [x] | 2026-12-02 | step-3 commit |
| 4 | Employees backend | M, high care | Claude | [x] | 2026-12-02 | step-4 commit |
| 5 | Transfer, history, bulk assign | M | Claude | [x] | 2026-12-02 | step-5 commit |
| 6 | Structure endpoint, dashboard filter, `org:check` | M | Claude | [x] | 2026-12-02 | step-6 commit |
| 7 | Centers screen | M | Claude | [x] | 2026-12-02 | g2gv0 f8bbd742 |
| 8 | Add / Edit employee with Center → Department | M | Claude | [x] | 2026-12-02 | g2gv0 e44bf648 (saving from the edit drawer was not browser-checked: see the handoff log) |
| 9 | Department Management UI | M | Antigravity | [x] | 2026-12-02 | g2gv0 965cfaf9 |
| 10 | Employee Directory: center column/filter, Transfer, History, bulk assign | M | Antigravity | [x] | 2026-12-02 | g2gv0 d824ac57 |
| 11 | Organization Profile tabs + Structure tree | M | Antigravity | [x] | 2026-12-02 | g2gv0 528431bf |
| 12 | HR dashboard Center filter | S | Antigravity | [x] | 2026-12-02 | g2gv0 66e08009 |
| 13 | Setup checklist card + demo data | S | Antigravity | [x] | 2026-12-02 | c8e1944f |
| 14 | Roll out to db3 + PRs (needs the owner's "go") | M | Claude (the owner said go) | [x] | 2026-12-02 | db3 migrated and verified; hp_erp PR #623, g2gv0 PR #425 (open; the owner merges backend first) |

## Next action
**The backend (steps 1-6) is finished and verified on dev. Next: STEP 7 (Centers screen, g2gv0 branch `milan1`).** Steps 7-12 are frontend. Step 13 touches both. Step 14 is the live rollout and needs the owner's go.

State on 2026-12-02: steps 0-6 are committed on hp_erp `Milan-2` and NOT pushed; the migrations are applied to DEV only (db3/live untouched). Nothing has been written in g2gv0 yet.

API the frontend can rely on now (all verified; tenant always comes from the token):
- Centers: `GET/POST /api/org-locations`, `GET/PUT/DELETE /api/org-locations/{id}` (409 with counts when a center still has people or departments).
- Departments: `location_id` on create/update/list; `?location_id=<id>|none`; `POST /api/departments-management/{id}/duplicate` `{location_ids,copy_roles,copy_documents}`.
- Employees: `location_id` on create/update; `GET /api/employees-management/reference-data` now also returns `locations`, `centers_required` and `location_id` on every department; list/detail rows carry `location_id` + `location_name`; `?location_id=<id>|none`.
- Movement: `POST /api/employees-management/{id}/transfer` `{to_location_id?,to_department_id?,effective_date?,reason*}`, `GET /api/employees-management/{id}/transfers`, `POST /api/employees-management/bulk-center` `{user_ids,location_id|null}`.
- Structure: `GET /api/organization/structure` (a group admin gets every branch, anybody else their own institute).
- HR dashboard: send `location_id=<center>` to `/api/dashboard/hr/summary`; `/api/dashboard/hr/filters` returns `centers`, `centers_available`; `diagnostics.employees_without_center` says how many people a center filter hides.
- Errors for the forms come back as 422 `{message, errors:{location_id:[...]}}`.

## HANDOFF LOG (newest first). Claude updates this after EVERY unit of work
**If Claude stops suddenly (limit reached), Antigravity resumes from the newest line below.** Each line says what is done, which files are saved but NOT committed, and the exact next action. Before continuing: run `git status` in BOTH repos (hp_erp `Milan-2`, g2gv0 `milan1`); any file listed as "uncommitted" is finished work, keep it. Frontend commits go in g2gv0 (`C:\Users\MILAN\Downloads\g2gv0`, branch `milan1`); this file lives in hp_erp.

| When | Step | Done | Uncommitted / half-done | Resume here |
|---|---|---|---|---|
| 2026-12-02 | 13 | DONE and pushed: hp_erp c8e1944f (PR #623: NextStepsService "Add your centers" card + OrgDemoCentersCommand) + g2gv0 51a7a6ba (PR #425: removed misleading "No center" option from EmployeeTransferDialog). Checked: php -l pass, org:demo-centers dry run & --apply idempotent (0 created/0 moved on 2nd run), org:check 0 problems, NextStepsService::forUser returns 'centers' for 0-center admin/hr_manager and omits when >=1 center, dev/live migrations all Ran, eslint 0 new errors, tsc 0 errors in touched files; Chrome steps 9-12 already 49/49 pass. | none | All steps 7-13 done and pushed. Owner merges PRs: backend (hp_erp #623) first, then front end (g2gv0 #425). |
| 2026-12-02 | 12 | DONE and pushed: g2gv0 66e08009 (in PR #425) + step12 scenario in ui-check.cjs (hp_erp Milan-2). Checked: eslint 0 errors, tsc 0 errors in touched files, Chrome step12 7/7 pass (All centers select + React Query key update across Adajan/Pal/All centers + headcount/attendance/department split + "7 people have no center" diagnostics notice). All frontend steps 7-12 done. | none | Step 13: Setup checklist card + demo data (`STEP-13.md`, hp_erp `Milan-2`). |
| 2026-12-02 | 11 | DONE and pushed: g2gv0 528431bf (in PR #425) + step11 scenario in ui-check.cjs (hp_erp Milan-2). Checked: organization-information.tsx untouched, eslint 0 errors, tsc 0 errors in touched files, Chrome step11 12/12 pass (institute admin 3 tabs w/ Centers summary + Structure tree expand/collapse + inactive/unassigned; group admin 4 tabs + Institutes Open switch to Branch 1). | none | Step 12: HR dashboard Center filter (`STEP-12.md`). |
| 2026-12-02 | 10 | DONE and pushed: g2gv0 d824ac57 (in PR #425) + step10 scenario in ui-check.cjs (hp_erp Milan-2). Checked: eslint 0 new errors, tsc 0 errors in touched files, Chrome step10 13/13 pass (Center column/filter incl. No center, bulk Assign center + skipped reasons banner, row-menu & drawer Transfer with live header sync, Transfer History tab). | none | Step 11: Organization Profile tabs + Structure tree (`STEP-11.md`). |
| 2026-12-02 | 9 | DONE and pushed: g2gv0 965cfaf9 (in PR #425) + step9 scenario in ui-check.cjs (hp_erp Milan-2). Checked: eslint 0 new errors, tsc 0 errors in touched files, Chrome step9 17/17 pass (Center column/filter, tree grouped by center, wizard Basics/Review Center + 409 duplicate error, Duplicate to centers created+skipped on 201/422, Edit R5 Center lock). | none | Step 10: Employee Directory center column/filter, Transfer, History, bulk assign (`STEP-10.md`). |
| 2026-12-02 | 9 | Nothing started. STATE OF PLAY on 2 Dec 2026: backend steps 0-6 DONE and PUSHED (hp_erp Milan-2, PR #623); db3 (live) MIGRATED and verified; frontend steps 7 and 8 DONE and PUSHED (g2gv0 milan1, PR #425). Both PRs are open for the owner to merge (backend first, then front end). Step 8 caveat: saving a change from the employee drawer was not browser-checked, because the EXISTING legacy profile endpoint (GET /user/add_user/{id}/edit) crashes for an employee with no job role ('Attempt to read property jobrole on null') and the edit form then sends status 'Active', which the server rejects ('The selected status is invalid'). That is a separate bug, independent of centers. | none | Step 9: Department Management UI (STEP-09.md): Center column + filter in components/domain/organization/department-management/department-list.tsx, a Center select in department-create-wizard.tsx (Basics) and edit-department-dialog.tsx, and a new duplicate-department-dialog.tsx using POST /api/departments-management/{id}/duplicate. Browser scenario: add 'step9' to docs/organization-structure/_check/ui-check.cjs (read the comments there first: the dev server runs effects twice so wait for BOTH reference-data answers; assert on wording only the SERVER produces). Then Steps 10-13. Push to the SAME branches (Milan-2 / milan1): the open PRs update by themselves. |
| 2026-12-02 | 14 | LIVE (db3) MIGRATED on the owner's word, 2 Dec 2026: 5 migrations run one file at a time, preflight + scratch rehearsal + verify all pass, org:check --connection=live prints 0 problems, DB-CHANGELOG rows 101-105 written, evidence in docs/organization-structure/_evidence/db3-rollout-2026-12-02/. Live now has the tables and columns; NO data was written (nobody has a center yet). hp_erp is being pushed and its PR opened next; g2gv0 (Steps 7, 8) after that. | none after the commit | DEPLOY ORDER for the owner: 1) merge + deploy the hp_erp PR (the backend is safe to deploy now: the schema exists on live), 2) merge + deploy the g2gv0 PR. After the backend deploy: run 'composer dump-autoload' only if the server does not do it, then check GET /api/org-locations answers 200 as an admin. Remaining WORK: Step 8 browser check (see its row), Steps 9-13 frontend. |
| 2026-12-02 | 8 | DONE and pushed: g2gv0 e44bf648 (in PR #425). Browser-checked in real Chrome: required center, department list per center, auto-fill, clearing, review row, saved employee has the right center and department, drawer shows the center and the picker. NOT browser-checked: SAVING a change from the employee drawer (see the Step 9 row for why: an existing legacy-endpoint bug, not centers). | none | Nothing for Step 8. Continue at Step 9. |
| 2026-12-02 | 7 | DONE and committed: g2gv0 f8bbd742 (Centers screen, 13 browser checks pass). The reusable browser check is `docs/organization-structure/_check/` (`run-ui-check.sh <scenario>`; scenario `step7` exists; each later step adds one). Lesson: an assertion matched the confirm dialog's own text, not the server's refusal, so assert on wording only the SERVER produces. | none | Step 8. |
| 2026-12-02 | 7 | Started. g2gv0 `milan1` is clean at 96f6c81f. Backend steps 0-6 are done (hp_erp c201137f). | none | Build the Centers screen: copy `components/domain/organization/shift-master.tsx` and `services/organization/shifts.ts` (STEP-07.md). |

## Rules that are easy to forget
- Tenant comes from the token, never from the request. New reads of new columns go behind `OrgLocations::ready()`.
- Never edit an old migration. Additive only. Never run on db3/live before step 14.
- Do not rewrite `organization-information.tsx` or `department-list.tsx`; add small components and mount them.
- This repo tracks `docs/` in lowercase.
