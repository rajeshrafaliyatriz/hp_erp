# Prompt for Antigravity: finish the Centers feature (Steps 9 to 13)

> Paste this whole file as the prompt, or just say: "Read `C:\Users\MILAN\Downloads\hp_erp\docs\organization-structure\ANTIGRAVITY-PROMPT.md` and follow it."

## The job

You are finishing a feature that is already designed, built in part, verified in part, and pushed: **Centers inside an institute** (Organization > Institutes > **Centers** > Departments > Employees). A center (Adajan, Pal...) is a place inside ONE institute, not a tenant.

Two repos on this PC:

| Repo | Folder | Branch | Open PR |
|---|---|---|---|
| backend (Laravel) | `C:\Users\MILAN\Downloads\hp_erp` | `Milan-2` | hp_erp #623 |
| front end (Next.js) | `C:\Users\MILAN\Downloads\g2gv0` | `milan1` | g2gv0 #425 |

**Done and pushed:** backend steps 0-6, the database change on db3 (live), front end steps 7 (Centers screen) and 8 (Center then Department in the add and edit employee forms).
**Yours, in this order, one at a time:** Step 9, 10, 11, 12 (front end), then Step 13 (backend). Nothing else.

## Read first, in this order (nothing else before these)

1. `hp_erp\docs\organization-structure\PROGRESS.md`: the **HANDOFF LOG** (the newest row says where to resume), the list of API endpoints you can rely on, the rules.
2. `hp_erp\docs\organization-structure\steps\STEP-NN.md` for the step you are on. For Steps 9-12 also `PLAN.md` section 5 (business rules R1-R12) and section 8 (front end design, wireframes, the files to edit).
3. The existing screen the step says to copy. **Open it and read it before you write anything.**

If a file or line the step quotes is not where it says, search for the quoted code. If it is still missing, stop and report. Do not guess.

## The loop for every step

1. Read the step and the pattern file. Copy how the nearest existing screen does the same thing.
2. Make the **smallest change** that does the step. Add small new components and mount them. Never rewrite `department-list.tsx` (1,500+ lines) or `organization-information.tsx`. Keep existing behaviour of everything you do not need to touch.
3. Check yourself (commands below): eslint, tsc, then the browser check for that step.
4. Commit in the right repo: `org-structure step N: <title>`. Tick the step in `PROGRESS.md`. **Add a row at the TOP of the HANDOFF LOG table** saying what is done, which files are saved but not committed, and the exact next action. Do this after every step and also after any half-finished piece, so the owner can hand over to someone else at any moment.
5. Push to the **same branch** (`Milan-2` / `milan1`). The open PRs update by themselves. Never create a new branch or a new PR. Before pushing, `git fetch` and look at `git status -sb`; if the remote moved, merge it, never force-push.

## Rules (if you must break one, stop and ask the owner)

- **Never touch db3 / live** (host 128.199.17.97). Dev only. Steps 9-12 need no migration. The Step 13 command is a dry run by default and must never be run with `--confirm-live`.
- **No passwords or tokens in any file or commit.** The demo account password belongs to the owner; ask them for it, pass it through an environment variable.
- The institute always comes from the login token. Never treat a `sub_institute_id` sent from the browser as authority.
- Do **not add sidebar rows** (only "Centers" exists). Extend the existing screens.
- Use the existing UI pieces (`DataTable`, `Dialog`, `ConfirmDialog`, `Select`, `SearchableSelect`, `Switch`...). Invent no new visual language, add no library.
- Stage files **by name** (`git add path`). Other people's uncommitted changes may be in the folder; never `git add .` and never revert what you did not write.
- Do not run the whole test suite. One small check per step.
- This repo tracks `docs/` in **lowercase**. Never create `Docs/`.

## How to check each step (2-3 minutes, not more)

**Lint** (in `g2gv0`; do not use `npx`, it picks the wrong version):
`node node_modules/eslint/bin/eslint.js <the files you touched>`
The repo already has errors in some big files. The rule is **zero NEW errors**: compare each file against its committed version (`git show HEAD:<file>`), the count must not go up.

**Types** (about 1 minute): `node node_modules/typescript/bin/tsc --noEmit -p tsconfig.json`. Filter the output to your files; it must be empty.

**Browser** (real Chrome, dev backend, port 3001; never use or kill port 3000, that is the owner's own server). From `hp_erp`:
`UI_EMAIL=demo.branch1.admin@g2g-demo.example UI_PW=<the demo password> bash docs/organization-structure/_check/run-ui-check.sh stepN`
Scenarios `step7` and `step8` already exist in `docs/organization-structure/_check/ui-check.cjs`. **Add a `stepN` scenario by copying them** (read the comments at the top of that file first). The runner starts and stops its own servers and deletes the test data it creates. For Step 11 also sign in as `demo.group.admin@g2g-demo.example` (same password).

Traps already paid for, so you do not pay again:
- `next dev` runs effects twice, so pages that load reference data get **two** answers and the second one applies later. Forms (Add Employee) reset when it lands. Wait for both answers before typing (the `step8` scenario shows how).
- Assert on wording **only the server produces**. A check that matched the confirm dialog's own text passed while the real server call was still running.
- Do not use `page.waitForURL` after sign-in (it waits for the page `load` event, which the dashboard can take minutes to fire). The scenarios wait for the stored session instead.
- Never call `getLaravelContext()` bare inside a component that uses it in an effect dependency (silent endless fetch loop). Use `React.useMemo(() => getLaravelContext(), [])`, as the other screens do.
- Select options are in a portal: `button[role="combobox"][aria-label="..."]` opens `[role="listbox"]` with `[role="option"]`. Do not press Escape inside a sheet: it closes the sheet.

## The steps, with the depth that is not obvious from the step files

**Step 9: Department Management UI** (`STEP-09.md`). Files: `services/organization/index.ts` (department bodies are built field by field: add `location_id` to create and update), `department-management/department-list.tsx`, `department-create-wizard.tsx` (Basics step only), `edit-department-dialog.tsx`, new `duplicate-department-dialog.tsx`.
- List rows already carry `location_id` and `location_name`; the list accepts `?location_id=<id>` or `?location_id=none`.
- Offer **active centers only** in pickers (`centerService.list` in `services/organization/centers.ts`, filter `status === 1`).
- Server refusals arrive as `ApiError` with the server's sentence: duplicate name in a center 409; changing the center of a department that has people or sub-departments 409 ("Transfer the employees first"); a child in another center than its parent 422. Show the sentence, do not invent your own. Lock the center select (read-only, with the sentence) when the department has people or children.
- Parent select: only parents of the same center or institute-wide ones.
- **Duplicate to centers:** `POST /api/departments-management/{id}/duplicate` body `{location_ids:[..], copy_roles, copy_documents}` (both copy flags default on). Answer: `201` with `data.created[] {location_id, location_name, department_id, roles_copied, documents_copied}` and `data.skipped[] {location_id, reason}`; `422` when nothing was created (the reasons are still in `data.skipped`). Show both lists.

**Step 10: Employee Directory** (`STEP-10.md`). Files: `employee-directory.tsx`, `services/organization/employee-directory.ts` (`EmployeeFilters`, `listParams`), `employee-directory-parts/bulk-actions-bar.tsx`, `employee-directory-sheets.tsx` (the drawer, 1,000+ lines: add small components, do not restructure), new transfer dialog and history list.
- Rows already carry `location_id` and `location_name`. Filter with `?location_id=<id>` or `none` ("No center").
- **Assign center** (bulk): `POST /api/employees-management/bulk-center` `{user_ids (max 200), location_id | null}` answers `data.updated` and `data.skipped[] {id, reason}`; show the skipped list. `location_id` must be present in the body (null clears).
- **Transfer:** `POST /api/employees-management/{id}/transfer` `{to_location_id?, to_department_id?, effective_date?, reason*}`. Reason is required; the date is today or past. The server refuses with a clear 422 for: department in another center than the one chosen, "already there", unknown or inactive center. Show its sentence next to the field it names (`errors.to_location_id` / `errors.to_department_id`). The center list and department list must follow the same rule as the add form (reuse `components/domain/organization/center-department-fields.tsx`).
- **History:** `GET /api/employees-management/{id}/transfers`: rows with `effective_date`, `from_department`, `to_department`, `from_location`, `to_location`, `remarks` (the reason), `created_by_name`. Newest first. Older rows have null centers: show a dash.
- A first center (none -> a center, same department) writes no history row by design.
- Known existing bug, not yours to fix here: for an employee who has no job role, the drawer's legacy profile load fails ("Attempt to read property 'jobrole' on null") and saving the drawer's Personal Details then fails with "The selected status is invalid". Transfer and History do not depend on it, so use an employee that works for your browser check (give one a job role first, or use the API to create one with a job role) and do not be confused by that banner.

**Step 11: Organization Profile tabs and Structure tree** (`STEP-11.md`). New `organization-profile-tabs.tsx` wraps the **unchanged** `OrganizationInformation` as the "Profile" tab; mount it in `hooks/content-map-m1.ts` in place of the current Organization Profile component. New small `institutes-tab.tsx`, `centers-summary.tsx`, `organization-structure-tree.tsx`.
- `GET /api/organization/structure` answers `data = { organization{id,name}, is_group_admin, centers_installed, institutes[] }`. Each institute: `id, name, short_code, is_current, is_parent, employees_count, unassigned_employees, employees_without_department, centers[] {id, name, code, status, departments_count, employees_count, departments[] {id, name, parent_id, employees_count}}, institute_wide {departments_count, employees_count, departments[]}`. An institute admin gets exactly one institute; a group admin gets the parent and every branch.
- Institutes tab: visible only when `groupService.me()` says `is_group_admin` (`services/group/index.ts`). Its **Open** button must reuse what the header switcher does (`components/shell/tenant-switcher.tsx`: `groupService.switchTo(id)`, then `applySwitchedSession` from `useAuth()`); do not write a second way to switch.
- Tree row "No center: N people" = `unassigned_employees`. Inactive centers are shown, marked.
- Do not change the profile save flow.

**Step 12: HR dashboard center filter** (`STEP-12.md`). Files: `services/dashboard/hr-dashboard.ts`, `hooks/use-hr-dashboard.ts` (add `locationId` to the React Query key, or a filter change will show stale numbers), `components/domain/main-dashboard/hr/hr-dashboard.tsx`, `types/hr-dashboard.ts`.
- Send `location_id=<center id>` to `/api/dashboard/hr/summary`. `/api/dashboard/hr/filters` returns `centers [{value,label}]`, `centers_available`, `centers_reason`. The old `locations` keys are a different thing (job-role text) and stay untouched.
- `data.diagnostics.employees_without_center` is how many people a center filter hides: show "N people have no center".
- Headcount, the attendance tile and the department split must all follow the filter (the server already does this).

**Step 13: setup card and demo command** (`STEP-13.md`, backend `hp_erp`). `app/Services/Onboarding/NextStepsService.php`: an "Add your centers" card (outstanding when the institute has 0 centers; for administrator and hr_manager), copying the existing `departments` step. Resolve the Centers menu by `access_link`, never by a numeric id (ids differ between hosts). New `app/Console/Commands/OrgDemoCentersCommand.php` (`org:demo-centers`): dry run by default, `--apply` to write, `--confirm-live` required for any non-dev connection and **you never use it**; copy the safety style of `GroupDemoSeedCommand`. Idempotent: running it twice changes nothing the second time. After `--apply` on dev, `php artisan org:check` must print `0 problems`. Group delegates (helper accounts with a `group_home_user_id`) are never counted or listed.

## When all five steps are done

1. All five rows in `PROGRESS.md` are ticked and the HANDOFF LOG has a final row.
2. Both branches are pushed (the same two open PRs).
3. Write the owner one short message: what works, what you checked in the browser, what you could not check and why. The owner merges the PRs, **backend first**, then the front end.
