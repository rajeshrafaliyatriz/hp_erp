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
| 8 | Add / Edit employee with Center → Department | M | Antigravity | [ ] | | |
| 9 | Department Management UI | M | Antigravity | [ ] | | |
| 10 | Employee Directory: center column/filter, Transfer, History, bulk assign | M | Antigravity | [ ] | | |
| 11 | Organization Profile tabs + Structure tree | M | Antigravity | [ ] | | |
| 12 | HR dashboard Center filter | S | Antigravity | [ ] | | |
| 13 | Setup checklist card + demo data | S | Antigravity | [ ] | | |
| 14 | Roll out to db3 + PRs (needs the owner's "go") | M | Claude (needs the owner's go) | [ ] | | |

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
| 2026-12-02 | 8 | Starting Step 8 (Center -> Department in the add and edit employee forms). Findings so far: the edit drawer ALREADY saves through the validated `PUT /api/employees-management/{id}` (`handleSavePersonalInfo` in `employee-directory-sheets.tsx`), so `location_id` just goes in that payload; the legacy route only loads (its departments are raw rows, so `location_id` comes free). Send `location_id` from the edit form ONLY when the user changed it (an unrelated save must never clear a center). | none yet | Build `components/domain/organization/center-department-fields.tsx`; add `location_id`/`locations`/`centers_required` to `ReferenceData` in `services/organization/employee-directory.ts`; carry `location_id`+`location_name` in the list mapper (`employee-directory.tsx` `toEmployee`) and `types/employee.ts`; use the fields in `employee-directory-parts/add-employee-sheet.tsx` (step 2) and `edit-employee/personal-info-tab.tsx`; show Center in the drawer header (`employee-directory-sheets.tsx` ~line 770). Browser scenario `step8` goes in `docs/organization-structure/_check/ui-check.cjs`. |
| 2026-12-02 | 7 | DONE and committed: g2gv0 f8bbd742 (Centers screen, 13 browser checks pass). The reusable browser check is `docs/organization-structure/_check/` (`run-ui-check.sh <scenario>`; scenario `step7` exists; each later step adds one). Lesson: an assertion matched the confirm dialog's own text, not the server's refusal, so assert on wording only the SERVER produces. | none | Step 8. |
| 2026-12-02 | 7 | Started. g2gv0 `milan1` is clean at 96f6c81f. Backend steps 0-6 are done (hp_erp c201137f). | none | Build the Centers screen: copy `components/domain/organization/shift-master.tsx` and `services/organization/shifts.ts` (STEP-07.md). |

## Rules that are easy to forget
- Tenant comes from the token, never from the request. New reads of new columns go behind `OrgLocations::ready()`.
- Never edit an old migration. Additive only. Never run on db3/live before step 14.
- Do not rewrite `organization-information.tsx` or `department-list.tsx`; add small components and mount them.
- This repo tracks `docs/` in lowercase.
