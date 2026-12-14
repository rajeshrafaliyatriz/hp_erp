# Platform Services - Roles and Permissions: review, fixes and testing

Living log. One menu at a time; this is the first (**Roles and permissions**). Do not start the next Platform Services menu until the owner confirms this one.

**Started:** 14 Dec 2026. **Repos:** hp_erp (Laravel back end, branch `Milan-2`) and g2gv0 (Next.js front end, branch `milan1`). **Committed and pushed on 14 Dec 2026 after the owner's word** ("commit push kri ne pr create kr ane db3 ma pan change kari de"): hp_erp PR #647 (commit `1d1f3dd9`), g2gv0 PR #447 (commit `78cb4bfe`), both from the existing branches into `main`, no new branch. **Merge order: hp_erp first, then g2gv0.**

## 0. Rules for this review

- Tags on every claim: **verified** (I ran it and saw it), **read in source**, **inferred**, **unverified**. A sub-agent's report is **agent-read** until I check it.
- No change to any live user's permissions or administrative access without the owner's word. Live (db3, `128.199.17.97`) was read-only for this work **until the owner wrote on 14 Dec, after the report: "db3 ma pan change kari de je karvanu hoi ee"** (db3 changes are allowed where they are needed). After that: one read-only audit, a schema check, and ONE change set, all in section 5b. Tests use controlled records: in-memory SQLite for automated tests, and a throwaway organisation (sentinel id) on the dev database for the browser pass, removed afterwards and listed in section 5.
- Other sessions are working in the same two repos at the same time. Files I must not touch because someone else had them modified when I started (checked 14 Dec; by the end their owners had committed or reverted them, and none of them is in this change): hp_erp `config/auth.php`, `routes/web.php`, `app/Services/Competency/CapabilityScoreService.php`, `tests/Feature/LoginSecurityTest.php`, `tests/Feature/CapabilityScoreServiceTest.php`; g2gv0 `components/domain/competency/*`, `components/domain/lms/*`, `lib/competency/*`, `lib/lms/*`.
- Finding ids are `RP-nnn` (Roles and Permissions). Existing `F-nnn` ids in the code comments belong to older audits.

## 1. What exists (read in source, 14 Dec)

**Screen:** Organizational Management > User Management > Role and Permissions, `/module/organizational-management/user-management/role-and-permissions` (verified in the browser; it is not a Next route of its own: the shell resolves the component from the address through `hooks/content-map-m1.ts`). It is also the "Roles and permissions" item (`rbac`) in the navbar's Platform services panel. Left list of roles (name, description, user count, search, **Add**), right matrix: modules > menus > submenus with six flags (View, Add, Edit, Delete, Dashboard, Mobile), per-row Select all, per-module column checkboxes, one Save button for the whole matrix.

**Second place that edits roles:** Settings > Roles and access (`/settings?s=roles`, API `/api/organization/roles`; verified in the browser): landing page, e-mail default, `data_scope` (shown, **not enforced**, and the screen says so). It links to the matrix and does not edit rights.

**Front end files (g2gv0):** `components/domain/organization/role-permissions.tsx` (screen), `role-permissions-matrix.tsx`, `hooks/use-role-permissions.ts`, `lib/role-permissions.ts` (tree model and the cascade rules), `services/navigation/menu-rights.ts` (the four calls), `components/settings/sections/roles-access-section.tsx`.

**Endpoints (hp_erp `routes/user-api.php`, controller `app/Http/Controllers/user/tblmenumasterG2gController.php`):**

| Method and path | Gate | What it does |
|---|---|---|
| GET `/user/ajax_user_profiles_g2g` | `api.token` | roles of the caller's organisation with user counts |
| GET `/user/ajax_groupwiserights_g2g?profile_id=` | `api.token` | whole menu tree with one profile's rights |
| POST `/user/save_groupwiserights_g2g` | `profile:admin` | REPLACES all rights of one profile (delete then insert, one transaction) |
| POST `/user/save_user_profile_g2g` | `profile:admin` | creates a role (name, description) |
| GET `/user/ajax_platform_services_rights_g2g` | `api.token` | what the caller can reach in Platform services and AI |
| GET/PUT `/organization/roles` | `api.token` + `profile:admin` | landing page, e-mail, data scope |

**Data:** `tbluserprofilemaster` (a role is a "profile"; `role_key` stable id, `is_system`, `data_scope`, soft delete), `tblgroupwise_rights_g2g` (profile_id, menu_id, can_view/add/edit/delete, dashboard_right, is_mobile, tri-state `right_*` columns, `sub_institute_id` text that holds an id, NULL or a CSV), `tblmenumaster_g2g` (the global menu catalogue), `tbluser.user_profile_id` (ONE profile per user). Rights are read by `App\Support\MenuRight::can()` (individual deny > group deny > individual allow > group allow). Role identity is `App\Support\RoleKey` (role_key, else an exact legacy name match: admin, administrator, organization administrator, hr).

**Where rights are enforced on the API (read in source):** only `menuright:201,*` (about 29 routes), `platformright:` (Platform services and AI routes), `capgate:` (capability writes) and `anyaccess:`. Everything else is `api.token` alone or a role gate (`profile:admin,hr`...). See RP-007.

**Audit:** `g2g_event` -> `g2g_audit_log` (Settings > Audit). The catalogue has a `rights.changed` event with a notification template ("Your access has changed"), but nothing in `app/` emitted it when I started (RP-004; now fixed).

## 2. Findings register

Severity: Critical / High / Medium / Low / Decision (needs the owner). Status: open / fixed / needs decision. Tag = how sure I am today.

| Id | Sev | Finding | Tag | Status |
|---|---|---|---|---|
| RP-001 | Critical | `PUT` and `DELETE /api/user-signup/{id}` were `api.token` only: `tbluserModel::find($id)` with no organisation or role check, so any signed-in person could change ANY user's `user_profile_id`, `is_admin`, `sub_institute_id`, `status`, e-mail and password, and delete any user (DELETE also deleted the organisation's `academic_year` rows). No front-end caller. The legacy `POST/PUT/DELETE /user/add_user[/{id}]` had the same hole through `type=API`: organisation and acting user read from the request, `user_profile_id` writable (it was never in `NEVER_WRITABLE`, in spite of the comment), password writable, delete matched the id alone. | read in source, then **verified by test** (employee token) | **fixed** (see section 4) |
| RP-002 | High | `ajax_groupwiserights_g2g`, `ajax_user_profiles_g2g` and `ajax_sidebar_menu_g2g` took any profile id: any signed-in employee could read another organisation's role matrix, and the sidebar showed whatever profile the request named (a stale profile id also kept showing the old role's menu after a role change). | verified by test | **fixed** |
| RP-003 | High | A save deleted ALL of a role's rights and re-inserted only the listed menus, so every save wiped rights held on hidden menu rows: **388 rows on 41 roles on dev** (Outreach Approvals, Signal Inbox, Compensation, Products, Campaigns, Workflows, Monitoring ...). | verified by test and by the dev audit | **fixed** |
| RP-004 | Medium | No history of any role or rights change: `rights.changed` was in the catalogue and the notification templates and nothing emitted it (0 events, 0 audit rows on dev). | verified (dev audit + test) | **fixed**: a save, a role created, renamed and deleted are recorded |
| RP-005 | High | The legacy Blade role and rights editors (`/user/add_user_profile`, `add_groupwise_rights`, `add_individual_rights`, `user_profile_wise_menu_rights`, the mobile-app rights editors) were reachable by any token holder: `auth` accepts any token and `menu` hands `type=API` straight on. Rename or delete any role, null its organisation, edit rights tables, all by id. | verified by test | **fixed**: gated to administrators (`hrit.role:admin`, serves the Blade session and tokens) |
| RP-006 | Medium | Role creation had no duplicate-name check and no reserved names ("Administrator", "Admin", "HR" with no `role_key` IS that role by the legacy-name fallback). | verified by test | **fixed** |
| RP-007 | Decision | The matrix looks like an access control but the API enforces it on a small part of the routes (`menuright:` ~29, `platformright:`, `capgate:`); of 1,460 write routes, 479 are role-gated, 308 rights-gated, **398 need only a signed-in person and 275 carry no route-level gate** (some of those check inside the controller). Add/Edit/Delete are therefore not enforced for most modules. | verified by route inventory (`_evidence/route_inventory.txt`) | needs decision |
| RP-008 | Medium | The screen is readable by anyone who can see the row but Save is administrator-only and the refusal was a bare 403 message. | read in source | front end: read-only mode (agent track, see section 4) |
| RP-009 | Medium | Switching roles silently discards unsaved edits; no leave-page warning. | read in source | front end (agent track) |
| RP-010 | Medium | The endpoint accepted an action (add/edit/delete) without View. (A child without its parent's View is NOT enforced on purpose: 290 existing grants are leaf-only; see dev audit.) | verified by test | **fixed**: an action implies View |
| RP-011 | Medium | An administrator could save an empty matrix for the Administrator role, or remove Role and Permissions from it. **Already true on dev for profile 37 (tenant 13) and profile 40 (tenant 14).** | verified (dev audit + test) | **fixed**: the Administrator role must keep View on the screen and the menus above it. The two existing cases (profiles 37 and 40) were given the missing View **on db3 on 14 Dec** with the owner's word (section 5b); dev still has them |
| RP-012 | Medium | Whole-matrix replace with no version check: two administrators overwrote each other. | verified by test | **fixed**: `revision` on read, 409 on a stale save (optional on the wire, so an older front end keeps working) |
| RP-013 | Medium | No way to rename, describe or delete a role from the screen. | read in source | **fixed**: `PUT /user/update_user_profile_g2g/{id}`, `DELETE /user/delete_user_profile_g2g/{id}` (administrator only; built-in roles protected; a role with people on it cannot be deleted). Screen: agent track |
| RP-014 | Decision | `data_scope` is shown and stored but nothing reads it (the screen says so honestly). | read in source | needs decision |
| RP-015 | Decision | No "Approve" right in the model (view, add, edit, delete, dashboard, mobile). One profile per user (`user_profile_id`): a person cannot hold two roles. The per-person allow/deny override (`right_*` columns) exists in `MenuRight` and is set on **0 rows**, with no screen. | verified (dev audit) | needs decision |
| RP-016 | Low | `lib/gtg-nav-visibility.ts` lists roles per screen but is documentation only (zero callers, per its own comment). | read in source | left as it is (no effect; deleting it is a cleanup, not a fix) |
| RP-017 | High (data) | **User 55 (tenant 9, active) holds tenant 7's Administrator profile**; user 23 (tenant 1, inactive) holds tenant 6's. Tenant 9's own Administrator profile has no user. Roles belong to one organisation; this person runs tenant 9 with another organisation's role (and a role change in tenant 7 changes their access). Probably written by one of the unguarded paths above. | verified (dev audit) | **db3: user 55 moved to organisation 9's own Administrator profile (section 5b), 14 Dec**; user 23 (inactive) left as it is; dev unchanged; the paths that could write it are closed |
| RP-018 | Medium | `POST /api/import-users` needed only a signed-in person: any employee could bulk-create accounts. | verified by test | **fixed** inside the controller (`admin`, `hr`), after it authenticates the caller, so the answer a bad token gets is unchanged (a route-level gate had changed it and 13 cases of `tests/Security/DirectCallers/GroupYSitesTest` caught that). That test's one "an employee reaches the same gate" expectation for this site is now 403, on purpose |
| RP-019 | Medium | Platform and AI rows, Role and Permissions: 25 active roles on dev hold no View at all and 22 active people sit on them (they see an empty menu). Nothing warns an administrator who creates a role and assigns people before granting screens. | verified (dev audit) | front end: warning on a role with people and no screens (agent track) |
| RP-020 | Low | A role created from the screen was written with `client_id = sub_institute_id`. True of all 20 organisations on dev (and of every profile), but `client_id` is a foreign key to `tblclient`: an organisation whose id has no client of the same id cannot create a role (found while seeding a test organisation: a foreign-key error). | verified on dev | **fixed**: the organisation's own `school_setup.client_id` (NULL when unknown) |
| RP-021 | High | **`POST /api/employees-management` (create a person) had no rule on the role given.** The route is `profile:admin,hr`, `update()` has refused a role at or above the caller's own since it was written, `store()` only checked the profile existed in the organisation. HR could create a person whose role is Administrator (and, with an e-mail address they read, sign in as them). | read in source, then **verified by test** | **fixed**: the same `RolePolicy::refusalToAssign` at creation |
| RP-022 | Medium | The same screen's rank rule ("at or above your own") also stopped an ADMINISTRATOR from making a second administrator, while the LMS screen lets an administrator hand out any role of the organisation (LMS-235). An organisation could not add an administrator from the Employee Directory. | verified by test | **fixed**: administrators are exempt from the rank rule (nobody changes their own role either way). Decided by consistency with LMS-235; easy to revert (section 7) |
| RP-023 | High | **A save still deleted rights the screen never showed** (RP-003 was only half fixed). Found on the real screen: the roles list said the Administrator role had 170 screens, the matrix said "157 of 157". Two causes. (1) 58 active menu rows on dev hang under a hidden or missing parent (old Reports pages, Career Explorer, Front Desk ...): they are in the catalogue and can be held (1,061 grants on 26 roles) but no tree reaches them, and they counted as "listed", so every save deleted them and the audit reported a screen "revoked" that nobody saw. (2) **Four screens sit one level deeper than the matrix draws**: CRM > GTM > "Market Signals" (476) > Market Signals (477), Ingestion Engine (478), Product Portfolio (479), Sales Kit (501). The front end builds only module > menu > submenu, so it never showed or sent them: a save deleted a role's rights on them (31 roles hold View on 477 to 479, 7 on 501) and they could not be granted from the matrix at all. | verified (dev data, tests red then green, real screen) | back end **fixed**: only rows with a place in the tree are editable, counted, versioned or deleted (`RoleRightsService::editableMenus`, mutations M22 and M23). Front end: the tree model now goes to any depth (agent track, section 4) |
| RP-024 | Medium | The audit screen (Settings > Audit) showed a role change as raw JSON clipped to two lines (`{"kind":"matrix_saved","profile_id":123,"profile_name":"HR",...`). | verified on the real screen | **fixed**: the endpoint describes `rights.changed` in a sentence (`Saved the permissions of "HR": granted 2 screens (User Management, Role & Permissions).`); the stored row is untouched, other event types are returned as they are. `RightsChangeText`, 5 unit tests |
| RP-025 | Low | When the roles call is refused (View on the screen revoked while the page was open, or the address typed without the right) the empty state said only "Loading roles..." with grey rows and never a sentence. **Correction of my own first note:** I wrote "for 30 s+", but I had only looked at 8 s after the reload (the 403 itself arrived later: the local server answers one request at a time) and the sub-agent could not reproduce a permanent state (a prompt 403 already showed an error in the old code). So a permanent hang is NOT established; what was certainly missing is a plain sentence in the empty state. | seen at 8 s on the real screen; the sentence verified on the real screen after the fix (T15f) | **fixed**: the empty state says "You do not have access to Role and Permissions. Ask an administrator to give your role View on this screen." (403, no Retry) or the server's sentence with Retry |
| RP-026 | Decision | **Typing the address of a screen you have no right to.** The API refuses (verified: 403 on the list, on a matrix, on a save). But the shell does not hide the screen: it resolves the component from the address in its content map whether or not the sidebar lists it, so what a person sees depends on that screen (here: an empty "Loading roles" panel). And a person whose role has no accessible screen at all (22 on dev, RP-019) sees grey placeholder blocks on EVERY page, for ever, with no sentence. Shared shell (`gtg-app-shell.tsx`), so not changed without the owner's word. | verified on the real screens (employee and HR with no screens) | needs decision (D10) |
| RP-027 | Medium | The Employee Directory's role dropdown (`GET /api/employees-management/reference-data`) read every role row of the organisation, so a role deleted with the new Delete stayed in the list and picking it ended in "That role does not belong to this organisation". Caught by a test written for the new delete. | verified (test red, then green; mutation M26) | **fixed** (`whereNull('deleted_at')`) |
| RP-028 | Low | `g2gv0/services/organization/role-permissions.ts` is a second, older client of the same three endpoints with **no importer** and a header that says a role with no rights rows "is unfiltered, its people see every module". Dead code, and the claim is out of date (checked: such a person gets an empty sidebar, see the probe). | read in source (no importers) + API probe | left in place; part of D7 |

## 3. Workflow checklist (what exists, and how it was verified)

| Workflow | State | Verified by |
|---|---|---|
| View roles and their permissions | works; now behind View on the screen (admin always in); another organisation's role is 404 | API tests (`RolePermissionsApiTest`) |
| Create a role | works; clean name, no reserved or duplicate name, recorded | API tests |
| Edit (rename, describe) a role | **new**; built-in roles keep their name | API tests |
| Delete a role | **new**; never a built-in role, never one people still hold; takes its rights with it | API tests |
| Create or manage "permissions" themselves (the menu rows) | not a tenant feature: the catalogue is created by migrations and seeders; the screen assigns, it does not invent | read in source |
| Assign permissions to a role (the matrix) | works; a save now keeps hidden rows, gives an action View, refuses to strip the Administrator role, refuses a stale revision, records itself | API tests |
| Assign a role to a person | modern path `PUT /api/employees-management/{id}`: own role and rank rules were already in the code and had no test; now 8 tests + 8 real-stack probes; the legacy paths and `/api/user-signup` were open to anyone, now closed; the form's role list no longer offers a deleted role | tests, real stack. **Not clicked through the Employee Directory form in the browser** |
| A person with several roles | **not supported**: `tbluser.user_profile_id` is one column | read in source (decision) |
| Module, screen and action level | module, menu, submenu with View/Add/Edit/Delete/Dashboard/Mobile; **no Approve** | read in source (decision) |
| Default and custom roles | nine standard roles are provisioned per organisation (`StandardRoles`); custom ones from the screen | read in source |
| System-protected roles | enforced now (rename, delete, and the Administrator keeps the screen) | API tests |
| Tenant-specific roles | per organisation; every cross-organisation read or write is 404 | API tests, mutation-checked |
| Sidebar visibility | built on the server from the caller's OWN role (never the profile the request names); a role with NO rights rows gets an EMPTY sidebar (fail closed); the browser keeps it up to 5 minutes (sessionStorage and a 5 minute react-query stale time) | API tests + real-stack probe; the 5 minutes are read in source (D8) |
| Direct URL access | **the API refuses (403) and that is verified; the shell does not hide the screen.** It resolves the component from the address through the content map whether or not the sidebar lists it; a person whose role has no accessible screen at all sees grey placeholder blocks on every page, for ever (RP-026, D10) | browser: employee and HR (right revoked) |
| API authorisation | see RP-007: partial by design | route inventory |
| Effect on people already signed in | server checks are live on every request: **verified** - the administrator removed HR's View and HR's still-valid token was refused (403) on the very next call; a suspended person's token is refused; the sidebar follows within about 5 minutes | browser pass T15, real stack |
| Audit history | `rights.changed` recorded for a matrix save and for a role created, renamed or deleted, and shown on Settings > Audit as a sentence (no notification to every holder) | API tests, real stack, real Settings > Audit screen |

## 4. Code changes (committed 14 Dec: hp_erp `1d1f3dd9` in PR #647, g2gv0 `78cb4bfe` in PR #447)

**Committed with ONLY these paths** (this docs folder follows in a second hp_erp commit). Other sessions are editing the same two working trees (seen at the end of this review: hp_erp `app/Services/Group/GroupDelegates.php`, `app/Services/Lms/LmsSidebar.php`, `app/Console/Commands/CapabilityGroupSidebarCommand.php`, `tests/Feature/GroupSwitchTest.php`, `tests/Feature/CapabilityGroupSidebarCommandTest.php`, `docs/capability-intelligence/17-...md`, `Docs/multi-institute-hierarchy/_evidence/...`; g2gv0 `hooks/content-map-m2.ts`, `lib/competency/capability-module-routes.test.ts`) and none of them belongs to this review.

- hp_erp, modified: `app/Http/Controllers/Api/Organization/OrganizationSettingsController.php`, `.../RoleSettingsController.php`, `app/Http/Controllers/Api/UserImportController.php`, `app/Http/Controllers/HRMS/EmployeeDirectoryController.php`, `app/Http/Controllers/user/tblmenumasterG2gController.php`, `app/Http/Controllers/user/tbluserController.php`, `routes/api.php`, `routes/user-api.php`, `routes/user.php`, `tests/Security/DirectCallers/GroupYSitesTest.php` (my hunk: the import expectation; check the diff for anyone else's hunk). New: `Docs/platform-services/`, `app/Services/Rbac/`, `app/Support/RightsChangeText.php`, `app/Support/RolePolicy.php`, `tests/Feature/EmployeeRoleAssignmentTest.php`, `tests/Feature/RolePermissionsApiTest.php`, `tests/Feature/UserRoleEscalationTest.php`, `tests/Support/BuildsRolePermissionsWorld.php`, `tests/Unit/RightsChangeTextTest.php`.
- g2gv0, modified: `components/domain/organization/role-permissions-matrix.tsx`, `components/domain/organization/role-permissions.tsx`, `hooks/use-role-permissions.ts`, `lib/role-permissions.ts`, `services/navigation/menu-rights.ts`. New: `components/domain/organization/role-permissions-{notices,role-dialogs,role-list,view}.tsx`, `lib/role-permissions/`.

**hp_erp (back end), new**
- `app/Support/RolePolicy.php`: the rules in one place (who may manage roles and people, rank, reserved names, protected roles). LmsGovernanceController and EmployeeDirectoryController keep their own private copies; moving them is a follow-up.
- `app/Services/Rbac/RoleRightsService.php`, `StaleRightsException.php`: the matrix save (RP-003, 004, 010, 011, 012).
- Tests: `tests/Support/BuildsRolePermissionsWorld.php`, `tests/Feature/RolePermissionsApiTest.php` (22 tests), `tests/Feature/UserRoleEscalationTest.php` (14 tests), `tests/Feature/EmployeeRoleAssignmentTest.php` (7 tests). 43 tests. Mutation proof `_evidence/mutate_rp_backend.py`: 18 deliberate breakages (each vulnerability or safeguard put back, one at a time), 18 caught, every file restored byte for byte.

**hp_erp, changed**
- `app/Http/Controllers/user/tblmenumasterG2gController.php`: reads gated and tenant-checked; the sidebar uses the caller's own role; the save goes through the service; role create is validated and recorded; new `updateUserProfileG2g` and `deleteUserProfileG2g`; the token `guard()` it no longer needs is gone.
- `app/Http/Controllers/user/tbluserController.php`: `writeGate()`; create, update, delete and deactivate decide from the token's owner or the Blade session (never the request body), with `RolePolicy`.
- `app/Http/Controllers/HRMS/EmployeeDirectoryController.php`: creating a person now applies the same role rule as every other hand-out of a role (RP-021); an administrator may give the Administrator role (RP-022).
- `routes/api.php`: `/user-signup/{id}` GET, PUT, DELETE are `platform.owner` like the create; `/import-users` is `profile:admin,hr`.
- `routes/user.php`: the legacy role and rights editors are `hrit.role:admin`.
- `routes/user-api.php`: the two new role routes (administrator only).
- (found in the browser pass, RP-023 and RP-024) `RoleRightsService::editableMenus` keeps only rows that have a place in the tree, `revisionOf` covers only those rows, `RoleSettingsController::index` counts screens the same way as the Role and Permissions list, `app/Support/RightsChangeText.php` + `OrganizationSettingsController::audit` give the audit screen a sentence for a rights change, and the Administrator lock-out message no longer repeats the screen name. Tests: `RolePermissionsApiTest` now 25 tests (world gained a row under a hidden parent, an audit row and the audit table), `tests/Unit/RightsChangeTextTest.php` 5 tests; mutations M22 to M25.

**g2gv0 (front end, branch `milan1`, commit `78cb4bfe`, PR #447)** - built by a sub-agent, then re-checked by me (agent-read until I ran it: tests, lint, type check, four mutations of my own, and the real browser pass in section 6b).

- Modified: `services/navigation/menu-rights.ts` (calls: revision, create, update, delete), `hooks/use-role-permissions.ts` (state: shown rights derived from unsaved edits or the server tree, revision remembered after a save, stale and refused states), `lib/role-permissions.ts` (the tree model: any depth, search, counts, messages), `components/domain/organization/role-permissions.tsx` (now a thin join), `role-permissions-matrix.tsx` (read-only mode, search, any depth).
- New: `role-permissions-view.tsx` (the screen), `-role-list.tsx`, `-role-dialogs.tsx` (Add, Edit, Delete, Discard), `-notices.tsx`; tests in `lib/role-permissions/` (tree, service, matrix, view, screen + a fake back end).
- What the person sees: read-only mode when `can_manage` is false (no Save/Add/Edit/Delete, every checkbox disabled, one-line notice); "Discard your unsaved changes?" before another role, Add or Delete (and a leave-page warning while edits are unsaved); "Someone else changed this role... Reload this role" on a 409; "Saved" toast; header strip with "Built-in role", "N of M screens granted" and the people count; amber warning when a role with people has no screens; Edit role (a built-in role's name is locked with the reason) and Delete role (disabled with the reason); Add role with the server's sentence inline; search over screens and roles; **any menu depth** (the fourth-level rows are shown, sent and survive a save); a plain sentence instead of "Loading roles..." when the roles call is refused.
- Not changed on purpose: `services/organization/role-permissions.ts` (dead, re-exported by `services/organization/index.ts`, its URLs lack the `/user` prefix; part of D7).
- Checks: 173 tests in 43 suites pass (I ran them: yes); eslint exit 0; scoped `tsc` exit 0; 28 mutations caught by the agent (it reports two survivors in the first pass, strengthened and caught), and **5 of 5 caught in my own spot check** (`_evidence/mutate_rp_frontend_spotcheck.py`: tree cut at three levels, no ancestor View, read-only off, no revision sent, refused call unexplained), every file restored byte for byte.
- Known and left: leaving the screen through a sidebar link with unsaved edits gives no warning (the Next.js App Router has no hook for it).

## 5. Database

**Dev (202.47.117.220): no schema or data change** (no migration, no row of any real organisation touched; only the controlled test records below, all removed). **db3 (128.199.17.97): no schema change; five data writes with the owner's word, section 5b.**

**Controlled test records, all on the DEV database, all removed:** two throwaway organisations with the sentinel ids 99001 ("A") and 99002 ("B") (rows in `school_setup`, `academic_year`), their roles (`tbluserprofilemaster`, ids 122 to 131 in the first round, 132 to 140 in the second), six people (`tbluser`) with one Sanctum token each (`personal_access_tokens`), their rights (`tblgroupwise_rights_g2g`, copied from an existing administrator profile, only read), their events, audit rows and delivery ledger rows (`g2g_event`, `g2g_audit_log`, `g2g_event_delivery`) and two `tenant_setting` rows. Created by `_evidence/rp_e2e_seed.php`, removed by `_evidence/rp_e2e_cleanup.php` (it deletes only rows that belong to the sentinel organisations and then compares table counts with those recorded before seeding). **Final cleanup, 14 Dec 15:48 IST:** 6 tokens, 372 rights rows, 14 + 14 + 26 delivery, audit and event rows, 2 settings, 6 people, 9 roles, 2 academic years, 2 organisations deleted; **nothing left behind**, 0 orphan rights rows, 0 sentinel profiles. Table counts equal the counts before seeding for every table except `tblgroupwise_rights_g2g` (6,717 -> 6,722): the five extra rows are `menu 2 (Capability Intelligence) View` for profiles 37, 49, 50, 51 and 67, created at 09:56:20 UTC by another session's work in the same database, not by this review.

### 5a. Read-only audit of the DEV database (202.47.117.220, hp_erp), 14 Dec 2026 - verified

Script `_evidence/rp_db_audit.php` (SELECT only), result `_evidence/db-audit-mysql-20261214.json`. (The first attempt to run the same audit on `live` was refused by the permission system ("Unauthorized Access"); it was not retried or worked around. After the owner's word of 14 Dec it ran on db3: section 5b.)

| Measure | Dev result | Meaning |
|---|---|---|
| Rights rows / profiles (active) / menus (status 1, status 0) | 6,717 / 111 (99) / 286 (197, 89) | size |
| Rights rows on a menu the matrix does not list (hidden rows that hold rights) | **388 rows on 41 profiles** (Outreach Approvals 29, Performance Reviews 28, Signal Inbox 27, Compensation 26, Employee Onboarding 24, Send SMS/Notification/Email/WhatsApp, Template Management, Complaint Mgmt 24 each, Agents, Campaigns, Workflows, Monitoring 15 each, Deals, Products 13 each) | RP-003: the next Save of those roles deletes these |
| Rights rows whose menu id no longer exists | 432 | clutter, harmless; a save does NOT clear them (it only replaces rows of menus the matrix lists), so they go with the data clean-up of D4 |
| Duplicate (profile, menu) pairs | 11 | which row wins is arbitrary |
| Tenant stamp on rights rows: NULL / CSV / single id | 3,565 / 38 / 3,114 | known trap, unchanged |
| Rights with an action but no View | 0 | the data respects "an action needs View" |
| Child holds View but its parent does not | 1,399 rows: 1,061 under a hidden parent (26 profiles), 290 under a listed parent (62 profiles), 48 parent row missing | the sidebar drops a child whose parent lacks View; the 290 are invisible grants |
| Individual (`right_*`) allow/deny overrides set | 0 | the feature exists in the precedence code, is never used and has no screen |
| Active users whose profile belongs to ANOTHER organisation | **2** (user 23 tenant 1 on tenant 6's Administrator, inactive; **user 55 tenant 9 on tenant 7's Administrator, active**) | RP-017: a person runs tenant 9 with another organisation's role; tenant 9's own Administrator profile has no user |
| Active users on a profile that holds no View right at all | 22 | they see an empty sidebar |
| `is_admin = 1` but profile is not an administrator | 3 (user 3 tenant 1 on an Employee profile; two are legacy "Admin" with no role_key, which resolve to administrator by name) | the flag and the role disagree |
| Profiles with no `role_key` | 9 (tenants 17 and 22), including "Admin" and "HR" in both | they are read by exact name |
| `is_system` | 66 = 1, 45 = NULL (NULL includes the seeded Admin/HR/Employee of older tenants) | `is_system` alone is not a reliable "protected" marker |
| Administrator profile WITHOUT View on Role and Permissions | **2 (profile 37 tenant 13, profile 40 tenant 14)** | RP-011 is not theoretical: those administrators cannot open the screen |
| Non-administrator profile WITH View on Role and Permissions | 1 (profile 67, tenant 16, Employee) | can read every role's matrix |
| `rights.changed` events / audit rows | 0 / 0 | RP-004: no history of any rights change exists |

### 5b. db3 (`live`, 128.199.17.97, MariaDB 10.1.48, not strict), 14 Dec 2026, with the owner's word - verified

**Step 1, read-only audit** (`_evidence/rp_db_audit.php db3` -> `db-audit-db3-20261214.json`, 39 measures, none errored). **db3 has the same picture as dev**: 7,026 rights rows, 147 profiles, 334 people; administrator profiles 37 (tenant 13) and 40 (tenant 14) without View on Role and Permissions; users 23 (tenant 1, inactive) and 55 (tenant 9, active) on another organisation's Administrator profile; user 3 flagged admin on an Employee profile; 387 rights rows on 40 profiles that sit on hidden menus; 1,390 children with View whose parent has none (1,061 under a hidden parent); 432 rights rows for a menu that no longer exists; 11 duplicate pairs; 42 active profiles with no View at all (4 active people on them); `rights.changed` events 0 (so no history before this work).

**Step 2, schema check** (`_evidence/rp_db_schema_check.php db3`, SHOW COLUMNS only): every table and column the new code reads or writes exists on db3, and the wide columns are wide enough (`g2g_event.payload` and `g2g_audit_log.detail` are `longtext`, `tenant_setting.setting_key` is `varchar(96)`; same on dev). **So no migration is needed on db3.** The menu rows the screens use are the same ids on both hosts (Role and Permissions = 23, Audit = 403).

**Step 3, the change** (`_evidence/rp_db3_apply.php`: dry run first, then `--apply`, ONE transaction, idempotent - a second dry run finds nothing to do; before-image and undo in `_evidence/db3-change-20261214.json`):

| What | Rows | Why |
|---|---|---|
| **A. View on User Management (menu 8) and Role and Permissions (menu 23) for Administrator profiles 37 (tenant 13) and 40 (tenant 14)** | 4 inserted into `tblgroupwise_rights_g2g` (ids 14361 to 14364), View only (the other 21 Administrator profiles hold View on menu 8 and View, or View/Add/Edit/Delete, on menu 23), stamped with the profile's own organisation, only where no row existed | the new back end refuses to save an Administrator role without that View (RP-011), and these administrators (3 active people) could not open the screen at all |
| **B. User 55 (organisation 9) moved from profile 19 (organisation 7's Administrator) to profile 25 (organisation 9's own Administrator)** | 1 `UPDATE tbluser SET user_profile_id = 25`, guarded (still on 19, organisation 9, and organisation 9 has exactly one Administrator profile) | RP-017: a person ran organisation 9 with another organisation's role. The two profiles grant the same menus with the same flags **except menu 481 (Simulation Learning, organisation 7's)**, so the person loses only that; organisation 9 has exactly one person (this one, never signed in) |

**Undo (exact):** `DELETE FROM tblgroupwise_rights_g2g WHERE id IN (14361,14362,14363,14364);` and `UPDATE tbluser SET user_profile_id = 19 WHERE id = 55 AND user_profile_id = 25;`

**Step 4, verification** (`_evidence/rp_db3_verify.php`, read-only, `db3-verify-20261214.json`): the 4 rows are there as planned; user 55 is on profile 25; **the REAL lock-out rule of the new code, run on db3's real rights, accepts profile 37 (91 screens) and profile 40 (78 screens)** (it would have refused both before); administrator profiles without View on the screen: none; active people on another organisation's profile: none; organisations whose only Administrator profile has no active person: none; rights rows 7,030 (7,026 + 4).

**Not changed on db3, on purpose (they need the owner's word, D4):** inactive user 23 on another organisation's profile (cannot sign in, so harmless today), user 3's `is_admin` flag, the 42 profiles that grant no screen (4 active people), the rights under hidden parents, the 432 orphan and 11 duplicate rows.

**Found on db3, for the owner (ops, not code): the audit projector is not running there.** `g2g_event` is current (latest event 14 Dec 10:33 UTC) but `g2g_audit_log` stops at 18 Nov (820 events have no audit row). The new `rights.changed` events will be recorded on db3, but they will not show on Settings > Audit until the scheduler's `events:project` runs on the server. I did not run the backlog: it is a write across every organisation, outside this work. **Code is not deployed by a push**: the two PRs must be merged (back end first) and the server updated before any of this is live.

## 6. Test log

| What | How | Result |
|---|---|---|
| Back-end tests for this work | `php vendor/phpunit/phpunit/phpunit tests/Feature/RolePermissionsApiTest.php tests/Feature/UserRoleEscalationTest.php tests/Feature/EmployeeRoleAssignmentTest.php tests/Unit/RightsChangeTextTest.php` (in-memory SQLite, real routes, middleware, controllers, real Sanctum tokens) | **52 tests, 310 assertions, all pass** (final state, 14 Dec 15:05) |
| Mutation proof | `_evidence/mutate_rp_backend.py`: each vulnerability or safeguard put back, one at a time (user-signup PUT and DELETE, legacy editors, legacy user controller, both reads, hidden-row wipe, stale revision, Administrator lock-out, cross-organisation save, rank rule, own-role change, audit event, reserved name, built-in delete, sidebar profile, import, action without View, HR creating an administrator, administrator creating an administrator, and the late ones: a row the matrix cannot place is editable again, the revision covers unseen rows, Settings counts differently, the audit sentence, a deleted role in the employee form) | **25 of 25 caught** in one final run; every file restored byte for byte (SHA-256) |
| The same endpoints on the REAL stack | local `php artisan serve` against the DEV database, as six throwaway people of two throwaway organisations (99001, 99002), `_evidence/rp_api_probe.cjs`, run on the FINAL code with freshly seeded people | **56 of 56 as expected**: 20 attacks refused (employee, HR, other organisation; user-signup, legacy editors, legacy user routes, import, reads, saves), the administrator flows (matrix with revision, hidden right kept, stale 409, lock-out 422, role create/rename/delete rules), assigning a role through the Employee Directory (8), Settings > Roles and access (8: refusals, same screen count, landing page, invalid data scope), the sidebar follows the caller's own role, **and a person on a role with no rights rows gets an EMPTY sidebar (fail closed; an old comment in the front end says the opposite)** |
| Audit end to end | the real event store, `rp_e2e_project.php` (projects only the test organisations' events), then the audit screen's own endpoint `GET /api/organization/audit?event_type=rights.changed` | every save, role create, rename and delete was recorded with the right actor and reads as a sentence (`Saved the permissions of "HR": granted 2 screens (User Management, Role & Permissions).`); **0 rows to organisation B's administrator**; also seen on the real Settings > Audit screen in the browser pass |
| Hidden right kept through a real save | `rp_e2e_check.php` after the probe | the Employee role of organisation A still holds its right on menu 6 (a hidden menu) after five saves |
| Route inventory before and after | `_evidence/route_inventory.py` over `php artisan route:list --json` | write routes that need only a signed-in person: **398 -> 378** (24 moved to role-gated); no RBAC-related route is left in that group except `POST /user/add_user`, which is decided in the controller now |
| Regression: tests that touch the changed routes and controllers | 46 test files, 948 tests, run in chunks (`_evidence/run_suite_in_chunks.py`; the whole suite in one process dies at a 300 second PHP limit on this machine, and in chunks it takes hours, so this is the narrowed selection) | first run: 19 failures. 13 were MINE (the import route gate changed a bad token's answer): fixed by moving the check into the controller, rerun green (312 tests of `GroupYSitesTest` and the escalation test). **The other 6 are not from this work**: `CrmPricingLifecycleTest::test_the_price_book_routes_are_gone` and `CrmPurchaseOrdersVendorsRoutesGoneTest` (a removed module's controller file still exists), `GtmProspectingForecastRemovedRoutesTest` (2), `ProductCanarySweepTest` (the Sales Kit public route is not in the sweep), `GroupDelegateGatesTest::test_the_two_factor_gate_is_unchanged_for_an_ordinary_status_zero_administrator` (401 where 403 is pinned). Read from their messages; not proven on a clean checkout |
| Regression after the late changes (RP-023 to RP-028) | the four neighbouring files that touch the changed controllers: `EmployeeDirectoryExperienceTest`, `EmployeeFactoryEmployeeNumberTest`, `GroupDelegateGatesTest`, `EmployeeNumberingTest` | 45 tests: 44 pass, 1 failure that is one of the six listed above (`GroupDelegateGatesTest::test_the_two_factor_gate_is_unchanged_for_an_ordinary_status_zero_administrator`, 401 where 403 is pinned; not from this work, inferred) |
| Not run | the other ~650 test files (their subject is untouched) | |
| Front-end tests | `node --max-old-space-size=1024 --import tsx --test "lib/role-permissions/*.test.ts" "lib/role-permissions/*.test.tsx"` (jsdom, real hook, fake back end) | **173 tests in 43 suites, 173 pass** (I ran them); eslint exit 0; scoped `tsc` exit 0 |
| Front-end mutations | the agent tried 28 and caught 28 (two survivors in its first pass were strengthened); I re-did five myself (`_evidence/mutate_rp_frontend_spotcheck.py`: tree cut at three levels, no ancestor View, read-only off, no revision sent, refused call unexplained) | **5 of 5 caught**, files restored byte for byte |
| Browser pass through the real screens | real Chromium on the real screens as admin / HR / employee / the other organisation's admin, section 6b | **78 of 78 checks** (full run 71 + 7 re-checked after fixing my own helper: 37 of 37) |

## 6b. Browser pass through the real screens (14 Dec 2026) - verified

**Setup:** real Chromium (Playwright), the real g2gv0 dev server on `http://localhost:3000`, the real Laravel back end (`php artisan serve`) on `127.0.0.1:8000` against the DEV database, six throwaway people of two throwaway organisations (99001 "A", 99002 "B") signed in by injecting a real Sanctum token (not through the login form: the login and 2FA flows are NOT part of this review). Script `_evidence/rp_browser_pass.cjs`, screenshots `_evidence/screens/`, results `_evidence/browser-pass-results*.json`. Tokens never appear in any file in the repository.

**How it was run, honestly:** the first run (full, 20 scenarios, 78 checks) gave **71 pass, 7 fail**. All 7 were **my test helper's mistake, not the product's**: the product's checkbox (`components/ui/checkbox.tsx`) is a native `<input type=checkbox>`, which never carries `aria-checked`, so my "is it ticked?" read always said "no". That also made three earlier "passes" vacuous (T04b, T10f, T12d counted `0` of nothing). I fixed the helper (`isChecked()`), made T12d prove there are checkboxes on screen, and re-ran the seven scenarios that depended on it (T04, T06, T10, T12, T15, T19, T20): **37 of 37 pass**, including all seven that had failed. The table below is the full run with those checks replaced by the re-run's (`browser-pass-results.json` = merged, `-full-run.json` and `-rerun.json` = the two originals).

| Scenario | Checks | Result |
|---|---|---|
| T01 Administrator of A opens the screen: roles of A only, Add/Save offered, list and header give one number | 4 | all pass |
| T02 Empty custom role (nobody holds it) and an empty role that a person holds (warning) | 3 | all pass |
| T03 Built-in Administrator role: badge, Delete disabled with the reason | 2 | all pass |
| T04 Administrator grants HR View on the screen through the screen; ancestors come along; one audit event | 6 | all pass |
| T05 A save keeps the right held on a hidden menu; the unrelated change is stored; put back | 5 | all pass |
| T06 Unsaved changes: dialog before another role; Keep editing keeps the edit; Discard writes nothing | 3 | all pass |
| T07 Add role: reserved name, duplicate name, spaces collapsed, stored as a custom role | 5 | all pass |
| T08 Edit role: rename and describe; a built-in role keeps its name | 3 | all pass |
| T09 Delete role: blocked while people hold it; confirm; soft-deleted | 4 | all pass |
| T10 Two editors on one role: the second is refused with 409 and told to reload; nothing of theirs written | 7 | all pass |
| T11 Administrator role cannot be stripped of the screen (422, plain sentence, database unchanged) | 3 | all pass |
| T12 HR with View only: read-only (no Add/Save/Edit/Delete, every checkbox disabled), direct save is 403 | 5 | all pass |
| T13 Employee types the address: no roles screen; APIs 403; no matrix leaked | 3 | all pass |
| T14 Organisation B: sees only B; cannot read, rename, delete or write a role of A (404 each) | 3 | all pass |
| T15 Revoking a right works on an open session at once (403 with the old token), and the reload says why | 6 | all pass |
| T16 Search boxes: roles and screens (no match, clear) | 3 | all pass |
| T17 Settings > Audit opens for the administrator | 1 | all pass |
| T18 Layouts at 1024 and 390 px (informational) | 2 | all pass |
| T19 Screens four levels deep: shown, survive a save, can be granted (ancestors come along), module untick clears the branch | 6 | all pass |
| T20 Settings > Roles and access: edit saves at once and survives a reload; same screen count as the other screen | 4 | all pass |

**78 of 78 checks passed.** Console errors recorded: 2 (list below). Non-2xx answers the screens saw: {"C2 POST /user/save_groupwiserights_g2g 409": 1, "H GET /user/ajax_user_profiles_g2g 403": 1}.

- `C2: console: Failed to load resource: the server responded with a status of 409 (Conflict)`
- `H: console: Failed to load resource: the server responded with a status of 403 (Forbidden)`


**Seen on the real screens (screenshots in `_evidence/screens/`):** the Administrator role reads **"161 of 161 screens granted"** in the header and **"161 screens"** in the list (it was "157 of 157" against "170"); **Ingestion Engine** is on the matrix four levels deep with the rights the role holds (`18-fourth-level-row.png`); HR's read-only view with the notice (`11-hr-readonly.png`); the stale-edit banner (`09-stale-revision-banner.png`); the lock-out refusal in plain words (`10-administrator-lockout-refused.png`); the refusal for a revoked person: **"You do not have access to Role and Permissions. Ask an administrator to give your role View on this screen."** (`14-hr-after-revoke.png`); Settings > Audit with one sentence per change (`15-audit-screen.png`); Settings > Roles and access (`20-settings-roles-and-access.png`).

**Layouts:** 1024 px: no page-level horizontal overflow, permissions pane visible. **390 px (phone): no horizontal overflow, the role list fits, but the permissions pane is not visible** (the fixed 320 px list leaves it no room; `16-layout-390x844.png`). This is a desktop administration screen like the rest of the app and was not changed.

**Typing the address without the right (RP-026):** the API says 403 (verified), the page shows grey placeholder blocks and no sentence for a person whose role has no accessible screen at all (`17-denied-a_hr.png`, `17-denied-a_employee.png`; taken in the first run, the shell is unchanged since).

**Not covered by the browser pass:** the Employee Directory form's role dropdown (API and tests only), the `data_scope` dropdown on Settings > Roles and access (the landing-page and e-mail edits were exercised in the browser, the whole endpoint on the real stack), a phone layout beyond the screenshot, the login form.

## 6c. UI/UX review with the Unslop design skill (polish mode, 14 Dec 2026)

The skill's own first step is an honest audit of the real screens (screenshots in `_evidence/screens/`), then "how much to change": heavy slop = full process, light = polish only what the audit found, none = say so and stop. Verdict for this screen: **no slop**. One accent (the product blue) on selection and the one primary action, hairline borders, one icon set (lucide) at one size, no gradients, glows, emoji, exclamation marks, greeting headlines or hype words, equal pane headers (116 px both sides, bottom borders line up), a plain amber/red/grey notice strip for the three states that need words. So the screen was **not redesigned** (the owner said: no unnecessary redesigns where the interface works).

What the audit did find, and why it was left alone or fixed:

| Sign (signs.md) | Where | Decision |
|---|---|---|
| Uppercase tracked table header (`MENU / SCREEN`, `VIEW` ...) | the matrix header | left: it is the product's shared `ui/table` header style. Changing one screen would make it the odd one out. Product-wide suggestion |
| `hover:scale` on checkboxes, `transition-all` | `ui/checkbox.tsx` (shared) | left, same reason |
| Alert-dialog buttons touch each other (`sm:gap-0`) | Discard dialog | left: this is the product's own `AlertDialogFooter` pattern used by 8+ screens. Product-wide suggestion: `sm:gap-2` |
| Placeholder `Search roles...` has an ellipsis, `Search screens` has none | the two search boxes | left (the dominant pattern in the product is the ellipsis: 16 against 6); trivial |
| First column wraps `Role & Permissions` and `Organizational Management` onto two lines at 1440 px | matrix | suggestion: `min-w-[16rem]` on the first column (the table already scrolls sideways when narrow) |
| Matrix re-animates (500 ms fade and rise) on every role switch | matrix | suggestion: a 150 ms fade only. Motion that explains nothing, repeated every click |
| "Main Dashboard: 0 of 0 screens granted" | module header with no sub-screens | suggestion: show nothing, or count the module row itself |

Not slop but real defects found by looking at the screen, fixed: the same role was "176", "170" and "157 of 157" screens on two screens (RP-023); the audit detail was raw JSON (RP-024); "Loading roles..." for ever on a refusal (RP-025). Layouts at 1024 px: no page-level horizontal overflow (checked); the two panes stay usable. The phone width (390 px) is reported in section 6b.

## 7. Decisions needed from the owner

See section 2 (status "needs decision") and **`02-DECISIONS-GUJARATI.md`**: D1 to D12, each with a plain Gujarati explanation, an example and my advice.

## 8. Next

1. The owner reads `01-REPORT-GUJARATI.md` and decides D1 to D11 (`02-DECISIONS-GUJARATI.md`). **On 14 Dec the owner said: commit, push, create the PRs, and change db3 where needed** - done (section 5b; hp_erp PR #647, g2gv0 PR #447).
2. Merge order: **hp_erp first (back end), then g2gv0 (front end)**. **The next Platform Services menu is NOT started until the owner confirms this one.**
3. Done on 14 Dec with the owner's word: the db3 audit, the schema check and the db3 change (section 5b). Still open for the owner: the rest of D4 (user 23, user 3's flag, the profiles that grant no screen), the audit projector that is not running on db3, the shell's "no access" screen (D10), and the same two fixes on DEV if wanted (dev was not touched).
