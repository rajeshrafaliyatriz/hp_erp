# S0 / T3 report: Governance, partner reads, audience preview

Register ids: LMS-235, LMS-236, plus LMS-221 (audience preview), LMS-237 (permission save honesty), LMS-238 (partner reads), which the brief named only by description. No commits, no other file touched, sqlite only.

## Before / after

**LMS-235 users.** Before: HR could create an Administrator, promote anyone or themselves, reset an administrator's password; any profile id, even another tenant's, was accepted. After: `user_profile_id` must be a live profile of the caller's tenant (422 otherwise). Rank: administrator 3 > hr_manager 2 > hr_executive 1 > everyone else 0, by `RoleKey::fromProfile` (role_key, else exact legacy name). A caller assigns, edits, resets or deactivates only below their own rank; an administrator may do anything in the tenant. Nobody changes their own profile (403); editing one's own details with the profile unchanged still works. Create, update, destroy and CSV import all apply it; another tenant's user stays 404.

**LMS-236 roles.** Before: HR could create/rename/delete roles; a role named 'Administrator' (or 'Employee' renamed to it) gave every holder admin rights; duplicates allowed. After: create, update, delete and the matrix save are administrator only (HR 403; reading roles and permissions stays admin/HR). Names are compared trimmed, case-insensitive, inner whitespace collapsed. Every key of `RoleKey::LEGACY_NAMES` and the trait's `LMS_LEGACY_NAMES` is refused on create and rename (422 "reserved"), duplicates in the tenant are refused, and a role that keeps its present name always passes (editing the description of 'Admin' works). New roles keep `role_key` NULL. Renaming never changes a role that has a role_key.

**LMS-237.** The permission save writes exactly what it wrote; the response adds `enforced: false` and a `notice` string (top level, beside `status`, `message`, `data`).

**LMS-238.** `GET governance/trainers`, `vendors`, `integrations` (LmsPartnerController) and `system-health` (LmsGovernanceController) now require admin/HR (403 otherwise). Shapes unchanged.

**LMS-221.** `audiencePreview` requires admin/HR and 404s a course of another tenant, a missing or a deleted one (the same lookup `suggestedAudience` uses).

## Files and lines

- `LmsGovernanceController.php`: `guardAdministrator` ~92; rank helpers, `assignableProfile`, `guardTargetUser` ~112-222; `storeUser` ~520; `updateUser` ~612; `destroyUser` ~702; `importUsers` ~774; role-name helpers ~962; `storeRole`/`updateRole`/`destroyRole` ~1030-1167; `savePermissions` ~1285, ~1364; `systemHealth` ~1488.
- `LmsPartnerController.php`: ~139, ~391, ~588. `LmsCourseController.php`: `audiencePreview` only, ~1348-1376. All under `app/Http/Controllers/Api/`.
- New: `tests/Feature/LmsGovernanceSecurityTest.php` (39 tests), `tests/Feature/LmsCourseAudienceSecurityTest.php` (8 tests).

## Evidence

- **Red first** (unfixed code): governance `Tests: 48, Failures: 22` (every positive control passed; the failures are the negatives). Audience `Tests: 8, Failures: 3`; the employee response was the leak itself ("Colleague Surname", "Engineering", "Site Engineer").
- **Green:** `OK (56 tests, 303 assertions)` for the two files together.
- **Mutation proof** (each guard removed in turn by script, test file run, file restored; `cmp` against a pre-mutation copy identical for all three controllers). All 25 mutations went red: user create, update, destroy and import checks, the self-profile rule, the rank rule, HR on role create/update/delete/permissions, the reserved-name and duplicate checks on create and rename, the rename role_key freeze, each reserved-list source and the whitespace collapse, the `enforced` flag, the four partner/system-health guards, the audience role guard and its 404 (1 to 5 tests red each). One mutation (reserved list without the plain name 'Administrator') first survived and exposed a weak test: profile 6 in my fixture made the duplicate rule refuse first. I added tenant-2 cases where only the reserved rule can refuse; it now goes red.
- **Neighbours:** `phpunit --filter 'Governance|Partner|Course|Lms|Role'` over the whole suite: `Tests: 695, Errors: 5, Failures: 21`. None of the 26 mentions my files: `LmsSessionSecurityTest` 12 (another track in progress, `undefined method LmsSessionController::trainerIdIsValid()`), `LmsDiscussionSecurityTest` 9 (another track), `JobRoleMergeLegacySkillTest` 2, `LegacySkillMigrateTest` 2, `LmsProductLearningTest` 2 (unrelated). `CrmPurchaseOrdersVendorsRoutesGoneTest` 1 fails because `Crm/CrmVendorController.php` exists (unrelated). I did not run these against the unmodified tree, so "not mine" is inferred from the traces.

## Decisions for you to confirm

1. Strict reading of "strictly below": an hr_manager cannot edit or deactivate another hr_manager, and an hr_executive cannot edit an hr_manager. Say if peers should be allowed.
2. Rank uses `RoleKey::fromProfile`, which also treats a profile literally named "Administrator" (empty role_key) as administrator; the trait's own map does not. This only makes HR stricter.
3. Renaming a profile with an EMPTY role_key whose old name was privileged ('Admin', 'HR', ...) now also writes the role_key that name meant, so the rename does not strip every holder. A profile that already has a role_key is untouched.
4. HR can no longer create, rename or delete roles or save the matrix. The Roles tab should hide those buttons for HR (front end, yours).

## Not done / not verified

- Other writers of `tbluser.user_profile_id` (`POST /api/import-users`, the web screens in `routes/user.php`) are outside my files and were not checked.
- `GET permissions` has no `enforced` field (the brief asked for the save response only).
- Real MySQL not exercised. SQLite lacks `CONCAT_WS` and `FIELD`; the two test files register them on the PDO. `tbluserprofilemaster.sub_institute_id` type on the hosts is compared as before.
- Test-harness gotcha for every track: the router keeps one controller instance per route and the LMS controllers memoise identity on it (`lmsIdentityCache`), so a test that calls one endpoint as two different people silently runs the second as the first (my first red run was misleading until I added the flush). Both of my files override `call()` to `flushController()` on every route.

## routes/api.php

No change needed.

## Follow-up (decision 4: the Governance screen)

**Back end** (`LmsGovernanceController::roles`): each role row gains `assignable: bool` (administrator: true for all; otherwise true only when the profile ranks strictly below the caller, the same rule `assignableProfile` enforces) and the response gains top-level `can_manage_roles: bool` (administrator only). Every existing key is kept; `role_key` is read to rank but unset before sending. Tests (4 added to `LmsGovernanceSecurityTest`): the flags per caller (administrator, HR manager, HR executive), "what is marked assignable is exactly what a create then accepts", existing keys kept and no `role_key` leak, tenant 2 sees only its own roles, employee still 403. Red first (3 red before the change), then `OK (60 tests, 332 assertions)` for the two files. Mutation: always-true assignable, administrator-only assignable, `<=` instead of `<`, always-true / missing `can_manage_roles`, leaking `role_key`: all six red.

**Front end** (g2gv0, only the four named files; no `types/role.ts` change):
- `services/lms/governance.ts`: `GovernanceRole.assignable?`, `GovernanceRolesResponse.can_manage_roles?`, `SavePermissionsResponse { enforced?, notice? }`; `roles()` and `savePermissions()` return those types.
- `hooks/use-governance.ts`: `canManageRoles` (true only when the server says `can_manage_roles: true`), `permissionsNotice` (what the last save said), `currentUserId`.
- `governance-panels.tsx` (Roles tab): Add role, rename, delete, the matrix Save button and the matrix checkboxes now follow `canManageRoles`, not `canAdminister`. For HR the list stays visible with the Permissions view button and one muted line: "Only an administrator can add, rename or delete roles or change what they are allowed to do. You can view them here." A permanent, calm note (info icon, muted, `role="note"`) sits at the top of the tab: the legacy rights are saved but are not what the menus or the API use, and the real menu rights live in Role & Permissions (linked via `ROLE_PERMISSIONS_ACCESS_LINK`). After a save it shows the server's own `notice`; it is withdrawn only if a save ever returns `enforced: true`. What the tab writes is unchanged.
- `lms-governance.tsx` (Users tab): the Add/Edit Role picker and the CSV-import role picker list only `assignable` roles (an account's current role stays listed while editing, so the control can show it); the picker is disabled on one's own row with "You cannot change your own role."; the server's 403/422 sentence shows inside the form above the buttons (the top banner skips it while that form is open, so it is not said twice), and is cleared on Cancel and on opening the form. The "All roles" filter still lists every role.

**Checks.** `tsc --noEmit`: 13 errors, all in `lib/signals` (11) and `lib/intelligence-center` (2) as before; none in the four files. `eslint` on the four files: clean, exit 0.

**Not verified.** No browser run; the UI was reasoned from the components. `Select` has no per-option disabled state, so non-assignable roles are not listed rather than listed greyed out. HR still sees Edit and Deactivate on rows of people above them; the server refuses with its message (shown in the form, or in the top banner for a deactivate). If you want those buttons greyed too, it is a small follow-on.

**Heads-up.** The scratchpad file `mutate.py` is shared between tracks. Another track overwrote my first version mid-session, and one of my scripted edits then replaced the mutation list inside THEIR copy before I noticed. Their run evidence is whatever they already pasted; the script itself should be treated as changed. Mine is now `t3_mutate.py`.
