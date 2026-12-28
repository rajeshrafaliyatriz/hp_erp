# HB1 report: the Hiring team made real (Talent round 2, 25 Dec 2026)

Builder H-B1. Started 17:28 IST, last test run 18:24 IST (56 of 90 minutes). No git write command, no `migrate`, no real database, no browser, no agent started. Reader API for H-B2: `...\scratchpad\r2\HB1\HB1_reader_api.md` (written 17:40, updated once for `canRead`). H-B2's own test (`EmployeeHiringTeamEndpointTest`, 18 tests) passes on the reader.

## What it is, in plain words

- The roles in "Add member" come from a new table `talent_team_roles` (per organisation: key that never changes, name <= 30, two flags, optional link to a standard system role, switched on or off, never deleted). HR Manager, Recruiter and Interviewer are added the first time an organisation opens the Hiring team, and the six live rows (exact words "HR Manager" x1, "Recruiter" x2, "Interviewer" x3) match them by label with no data update.
- "Connected to rights management" is four things, and only these: (1) who may read and write the roster and the roles is decided by Roles & Permissions on the Administration screen; (2) a hiring role links to a system role and every member shows the system role they really have and whether it can open Recruitment, with a plain sentence and two links when it cannot (nothing is assigned automatically); (3) the flags drive behaviour: "Assign recruiter" lists members whose active role has `can_recruit`, the interview-panel picker lists `can_interview` members first under "Hiring team"; (4) NOT built: per-person rights; adding someone to a hiring role never changes their system role. The Manage roles dialog says so.

## Corrections from the lead that I applied (both arrived mid-task)

1. Live facts: ids and `role_id` are BIGINT UNSIGNED (migration, Blueprint branch, tests); `tbluserprofilemaster.role_key` is empty on live, so no SQL filter touches it: the linkable system roles, `system_role.key` and the default roles' `profile_id` are all decided in PHP with `RoleKey::fromProfile` (`TalentTeamRoles::profiles`, `firstProfileWithKey`, `HiringTeamReader::systemRoleOf`); the three live labels resolve case-insensitively, trimmed. Test: `HiringRolesTest::test_the_link_is_decided_in_php_so_a_role_with_an_empty_key_still_resolves_by_its_legacy_name` (org 7 set up like live: "HR" and "Admin" resolve by name, a profile called "Recruiter" without a key is not offered, a switched-off profile is not offered).
2. Read gate: the two GET routes now use `anyaccess:admin+hr+recruiter,/module/talent-management/administration@edit` (View alone does NOT read; writes unchanged: add / edit / delete). `HiringTeamReader::canRead()` added (same decision as the GET gate) and `permissionsFor()` docs updated (it stays the decision of the three write gates). The comment block above the routes, the controller docblocks and the service header say so. Tests: `HiringRolesTest::test_a_role_that_only_holds_view_on_the_administration_screen_is_refused_the_read_too_and_a_role_that_holds_edit_may_read` and `HiringTeamRosterTest::test_a_role_that_only_holds_view_..._refused_the_roster_too_...` (both endpoints, plus "nothing of the roster leaks in the 403"); both gate matrices were rewritten (View only: 403 on read; Edit only: may read; Add without Edit may add but cannot read) and the roster matrix also checks `canRead` and that the `permissions` in the answer equal what the three write routes then did.

## Items

| Item | What changed (file:line) | The test | Not done / why |
|---|---|---|---|
| Shared reader | `hp_erp/app/Services/Talent/HiringTeamReader.php` (new): `membershipForUser` :61, `systemRoleFor` :78, `canOpenRecruitment` :97, `rows` :115, `presentMany` :156, `present` :170, `find` :188, `canRead` :220, `permissionsFor` :240, `eligible` :275, `query` :338, `context` :359. `can_open_recruitment`: administrator always true (like the shell, D10), else `MenuRight` View on `/module/talent-management/recruitment`, null when it cannot be known; one rights query per distinct system role, never per member. Tolerates a missing `tbluser.employee_no` (NULL), `talent_team_roles` and `role_id` | `HiringTeamRosterTest` (reader, roster parity, newest live row, removed, other tenant, table absent) | - |
| Hiring roles list | `app/Services/Talent/TalentTeamRoles.php` (new): `DEFAULTS` :55, `index` :124, `standing` :161, `all` :196, `profiles` :270, `ensureFor` :308, `create` :359, `update` :397 (rename keeps `role_key`, rewrites the label copy in one transaction and moves legacy rows onto the role), `resolveForMember` :460. Migration `database/migrations/2027_02_03_100000_create_talent_team_roles_and_member_role_id.php` (new) | `HiringRolesTest` 16 tests | Migration NOT rehearsed on MariaDB (not allowed); sqlite only, `down()` tested |
| Roles routes | `app/Http/Controllers/talent/HiringRolesController.php` (new): `index` :41, `store` :80, `update` :109. `routes/api.php` :408-427 (see hunks). Audit: `app/Domain/Audit/Routes/Recruitment.php` :14, :55-56; `app/Domain/Audit/Catalogue/Recruitment.php` :16, :131, :137 (`role_id` labelled), :144, :150 | `AuditRouteDeclarationTest` 25 OK | - |
| Roster | `app/Http/Controllers/talent/HiringTeamController.php`: `index` :72 (roles, `summary.by_role` from them, `permissions`, `assignable_total/capped`), `assignable` :158 (active users only `status = 1`, not deleted, not members, `q`, cap 50, real `employee_no`), `store` :216 and `update` :313 (`role_id` or legacy label, always writes the label copy, inactive role refused, saving the role a person already holds is not refused), `find/present/initials` moved to the reader | `HiringTeamRosterTest` 21 tests; `FieldTalentTeamMemberTest` 5 OK (fixture gained `employee_no`) | - |
| Gates and enforcement | `routes/api.php` (hunks below); `config/menu_rights_enforcement.php` :207 (`hiring-team` rule gets `api/talent/hiring-roles`, `api/talent/hiring-roles/*`) and :215 (new `offer-templates` rule on the Administration row: POST add, PUT edit, archive and restore as edit, `/preview` in `except`; shadow by default) | `MenuRightsEnforcementRulesTest` 7 OK (every pattern names a real route, no route judged twice) | - |
| Flags drive behaviour | `app/Services/Talent/BulkApplicationService.php` :69, :81 (recruiter list and check use `HiringTeamReader::eligible('can_recruit')`, label fallback `RECRUITER_ROLES` when the table is absent or a label matches no stored role); `.../interview_panel/talent_interviewpanelController.php` :104, :119-123 (`hiring_team: {role}` or null) | `BulkRecruiterAssignmentTest` 24 OK; `HiringTeamRosterTest` (flags, switched-off role, label fallback, picker) | - |
| While here | `app/Services/Org/Concerns/RepointsReferences.php` :55: the department delete / merge count ignores removed `talent_team_members` rows only | `HiringTeamRosterTest::test_the_department_dialog_...` | - |
| FE service | `g2gv0/services/talent/hiring-team.ts`: `DEFAULT_HIRING_ROLE_NAMES` :44, `HiringRole` :47, `normaliseHiringRoles` :206, `normaliseRoster` :253, `roleWriteContext` :318, `hiringTeamService` :329 (`searchAssignable` :341, `add` :349, `update` :356, `roles` :368, `createRole` :387, `updateRole` :392). The closed union and `HIRING_TEAM_ROLES` are gone; the session-expired sentence and `resumeScreeningService` are untouched | panel and dialog tests | - |
| FE panel | `components/domain/talent/administration/hiring-team-panel.tsx`: role cards loop the server's roles, filter options, `RoleCell` :520 (inline role select), `SystemRoleCell` :567 and `NoRecruitmentAccess` :584 (sentence + two links, only when the signed-in person's own menu holds the screen), `AddMemberDialog` :618 (server search, 300 ms, "Showing the first 50 of 312: type to narrow.", real number, default role = first active), refusal state :226, Manage roles button, accurate removal copy, every button follows `permissions`. Search and role filter markup kept | `finish-r2-hiring-team-panel.test.tsx` 14 tests | - |
| FE roles dialog | `components/domain/talent/administration/hiring-roles-dialog.tsx` (new): list, two switches, system-role select with "None", switched-on switch, member count, add-a-role form, help sentence, read-only and old-server notes, own refusal / Try again | `finish-r2-hiring-roles-dialog.test.tsx` 11 tests | **Renaming a role has no control in the dialog** (the brief did not list it; the endpoint supports it and is tested) |
| FE interview picker | `components/domain/talent/recruitment/interview-tools-drawer.tsx` :49-50, :277-292 ("Hiring team" group first, then "Everyone else", role shown); `types/recruitment.ts` :392 (`hiring_team`) | `finish-r2-interview-picker.test.tsx` 3 tests, `closure-fe1-interview-tools.test.tsx` | - |
| Bulk recruiter dialog | not changed: it prints the role the server returns | one new case in `recruitment-bulk-recruiter.test.tsx` (a role the organisation made reads as named) | - |

## Two defects found in the existing front end and fixed (read in source, now pinned by tests)

1. **The Add member dialog never sent the person that was picked.** `hiringTeamService.add` was `{ ...payload, ...contextParams() }` and the context carries the SIGNED-IN person's `user_id`, so the body named the caller, not the employee (the code comment even says the payload's `user_id` is "ignored"). Fixed: context first, payload wins (`add`, `update`). Pinned: `finish-r2-hiring-team-panel.test.tsx` and `hiring-team-custom-fields.test.tsx` assert `body.user_id === 5` (the picked employee). I did not run the old code; this is read in source.
2. **Trap avoided in the new role writes:** the same context carries the caller's own `profile_id`, which in a role body means the linked system role. `roleWriteContext()` strips it; pinned by "a switch saves its own change and nothing else ... does not send the signed-in person's own role as the system role".

## `routes/api.php` hunks (rebuild from HEAD's version of the file)

Hunk 1. OLD:
```
| Who in this institute recruits, screens and interviews.
|
| Reads are gated too, not just writes: the roster names individual employees and
| what they are trusted to do in hiring. Admin and HR maintain it; a recruiter can
| see who else is on the team without being able to change it.
*/
Route::get('talent/hiring-team', [App\Http\Controllers\talent\HiringTeamController::class, 'index'])
    ->middleware('profile:admin,hr,recruiter');
```
NEW:
```
| Who in this institute recruits, screens and interviews.
|
| Reads are gated too, not just writes: the roster names individual employees and
| what they are trusted to do in hiring. Admin and HR maintain it; a recruiter can
| see who else is on the team without being able to change it.
|
| 25 Dec 2026 (Talent round 2): the gates are the rights of the Administration screen in
| Roles & Permissions, OR the role that always had them. A READ needs the administrator, HR
| or recruiter role, or EDIT on the screen; a write needs Add / Edit / Delete on it (or the
| administrator or HR role). View alone is NOT enough to read: many ordinary roles hold View
| on this row so that they see the menu item (on the dev matrix of 21 Dec, 22 of 32 Employee
| profiles and 13 Department head profiles do), and the roster names individual employees
| and what they are trusted to do in hiring. The roster answer carries `permissions`, so the
| screen hides what the server would refuse.
*/
Route::get('talent/hiring-team', [App\Http\Controllers\talent\HiringTeamController::class, 'index'])
    ->middleware('anyaccess:admin+hr+recruiter,/module/talent-management/administration@edit');
// The hiring roles a team member is given a role from: the list, the two flags each carries and the system role each is linked to. Same read gate as the roster (Edit on the screen, not View).
Route::get('talent/hiring-roles', [App\Http\Controllers\talent\HiringRolesController::class, 'index'])
    ->middleware('anyaccess:admin+hr+recruiter,/module/talent-management/administration@edit');
```
(the `talent/hiring-stages` route that follows is untouched)

Hunk 2. OLD:
```
Route::middleware('profile:admin,hr')->group(function () {
    Route::post('talent/hiring-team', [App\Http\Controllers\talent\HiringTeamController::class, 'store']);
    Route::put('talent/hiring-team/{id}', [App\Http\Controllers\talent\HiringTeamController::class, 'update'])->whereNumber('id');
    Route::delete('talent/hiring-team/{id}', [App\Http\Controllers\talent\HiringTeamController::class, 'destroy'])->whereNumber('id');
});
```
NEW:
```
// Writes: the administrator or HR role, or any role holding the right on the Administration screen in Roles & Permissions (Add to add a member or a role, Edit to change one,
// Delete to remove a member). The same rights the `hiring-team` rule of config/menu_rights_enforcement.php judges.
Route::post('talent/hiring-team', [App\Http\Controllers\talent\HiringTeamController::class, 'store'])
    ->middleware('anyaccess:admin+hr,/module/talent-management/administration@add');
Route::put('talent/hiring-team/{id}', [App\Http\Controllers\talent\HiringTeamController::class, 'update'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/talent-management/administration@edit');
Route::delete('talent/hiring-team/{id}', [App\Http\Controllers\talent\HiringTeamController::class, 'destroy'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/talent-management/administration@delete');
Route::post('talent/hiring-roles', [App\Http\Controllers\talent\HiringRolesController::class, 'store'])
    ->middleware('anyaccess:admin+hr,/module/talent-management/administration@add');
Route::put('talent/hiring-roles/{id}', [App\Http\Controllers\talent\HiringRolesController::class, 'update'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/talent-management/administration@edit');
```
No other line of `routes/api.php` was touched by me.

`config/menu_rights_enforcement.php` (only my edit in the file): the `hiring-team` rule's `paths` became `['api/talent/hiring-team', 'api/talent/hiring-team/*', 'api/talent/hiring-roles', 'api/talent/hiring-roles/*']`, and this rule was added after it:
```
'offer-templates' => [
    'menu' => '/module/talent-management/administration',
    'paths' => ['api/talent/admin/offer-templates', 'api/talent/admin/offer-templates/*'],
    'except' => ['api/talent/admin/offer-templates/preview'],
    'actions' => ['POST' => ['add']],
    'action_paths' => ['api/talent/admin/offer-templates/*/archive' => 'edit', 'api/talent/admin/offer-templates/*/restore' => 'edit'],
],
```

## Files

hp_erp, created:
- app/Services/Talent/HiringTeamReader.php
- app/Services/Talent/TalentTeamRoles.php
- app/Http/Controllers/talent/HiringRolesController.php
- database/migrations/2027_02_03_100000_create_talent_team_roles_and_member_role_id.php
- tests/Support/BuildsHiringTeamWorld.php
- tests/Feature/Talent/HiringRolesTest.php
- tests/Feature/Talent/HiringTeamRosterTest.php

hp_erp, changed:
- app/Http/Controllers/talent/HiringTeamController.php
- app/Services/Talent/BulkApplicationService.php
- app/Http/Controllers/talent/interview_panel/talent_interviewpanelController.php
- app/Services/Org/Concerns/RepointsReferences.php
- app/Domain/Audit/Routes/Recruitment.php
- app/Domain/Audit/Catalogue/Recruitment.php
- config/menu_rights_enforcement.php
- routes/api.php (two hunks above; the file also holds the other session's and H-A's edits)
- tests/Support/BuildsBulkRecruitingWorld.php (applies the new migration after the base tables; `buildBulkRecruitingWorld(bool $applyMigration = true, bool $applyHiringRoles = true)`, new `bwHiringRolesMigration()` / `bwApplyHiringRolesMigration()`)
- tests/Feature/Fields/FieldTalentTeamMemberTest.php (fixture: `tbluser.employee_no`, because the controller now reads the real column)

g2gv0, created:
- components/domain/talent/administration/hiring-roles-dialog.tsx
- lib/talent/finish-r2-hiring-team-panel.test.tsx
- lib/talent/finish-r2-hiring-roles-dialog.test.tsx
- lib/talent/finish-r2-interview-picker.test.tsx

g2gv0, changed (CRLF kept: 0 bare LF afterwards in each):
- services/talent/hiring-team.ts
- components/domain/talent/administration/hiring-team-panel.tsx
- components/domain/talent/recruitment/interview-tools-drawer.tsx
- types/recruitment.ts (my hunk is the two lines at :391-392; the file ALSO holds builder B's uncommitted edits, so commit it with B's work or take only that hunk)
- lib/talent/hiring-team-custom-fields.test.tsx
- lib/talent/recruitment-bulk-recruiter.test.tsx (one case added)

Deleted: none. `lib/gtg-navigation.ts` needed no hunk (both access-link constants already existed). Scratch (not for commit): `...\scratchpad\r2\HB1\` (patch scripts, `HB1_*.txt` run logs, `HB1_reader_api.md`).

## Commands and results

Back end (`cd C:/Users/MILAN/Downloads/hp_erp`, `php vendor/phpunit/phpunit/phpunit <file> --no-coverage`, one file at a time, final run 18:2x):
- tests/Feature/Talent/HiringRolesTest.php: OK (16 tests, 207 assertions)
- tests/Feature/Talent/HiringTeamRosterTest.php: OK (21 tests, 339 assertions)
- tests/Feature/Talent/BulkRecruiterAssignmentTest.php: OK (24, 166)
- tests/Feature/Talent/BulkRoutesTest.php: OK (8, 92); BulkRecruitingMigrationTest OK (11, 93)
- earlier the same afternoon, same builder: BulkApplicationListTest 7/50, BulkAuditHandOverTest 13/80, BulkEmailBatchTest 40/339, BulkEmailTest 35/311, BulkTagsTest 39/252, Finish6cBoardCancelledRoundTest 4/27, Finish8bConsentFilterTest 8/84, all OK
- tests/Feature/Fields/FieldTalentTeamMemberTest.php OK (5, 62); FieldRegistryTest OK (8, 183); FieldRouteMatrixTest OK (5, 153)
- tests/Unit/Audit/AuditRouteDeclarationTest.php OK (25, 100); AuditTalentClosureRoutesTest OK (16, 377)
- tests/Feature/MenuRightsEnforcementRulesTest.php OK (7, 275)
- tests/Feature/Talent/ClosureBe4InterviewersTest.php OK (13, 105) (it calls the picker I changed)
- cross-check of H-B2's tests/Feature/Talent/EmployeeHiringTeamEndpointTest.php: OK (18, 212)
- `php -l` clean on all 17 PHP files above; no CRLF in any of them.

Front end (`cd C:/Users/MILAN/Downloads/g2gv0`):
- `node --import tsx --test --test-concurrency=1 lib/talent/finish-r2-hiring-team-panel.test.tsx lib/talent/finish-r2-hiring-roles-dialog.test.tsx lib/talent/finish-r2-interview-picker.test.tsx lib/talent/hiring-team-custom-fields.test.tsx lib/talent/recruitment-bulk-recruiter.test.tsx lib/talent/closure-fe1-recruitment-logic.test.ts lib/talent/closure-fe1-interview-tools.test.tsx lib/talent/focus-return.test.tsx lib/talent/phone-layout.test.tsx lib/talent/closure-fe2-red-tint.test.ts lib/talent/finish-r2-admin-center.test.tsx lib/talent/offer-templates-source.test.ts`: 110 tests, 110 pass, 0 fail (the last two are H-A's files, run only to see that the panel still mounts inside the Administration page)
- `node node_modules/eslint/bin/eslint.js` on the 10 changed or new front end source and test files: exit 0, no output
- `node node_modules/typescript/bin/tsc --noEmit -p tsconfig.json` (26 s): 25 error lines, none in any file I changed or created (they are in `.next/*validator.ts`, help-guides, hrms leave-types, `mobility-center.tsx`, signals files)

## Not done, and why

- A role cannot be renamed from the Manage roles dialog (not in the brief; the PUT supports it and `HiringRolesTest` pins rename, key kept, label copy rewritten).
- The migration was not run on MariaDB 10.1 (I may not touch a database): raw DDL with BIGINT UNSIGNED, `utf8mb4_unicode_ci` stated, keys 8+162 bytes, index names <= 64, probes through `RecordSchema`; the lead or owner rehearses it on `zz_probe_*`.
- No browser run; the Employee drawer and its endpoint are H-B2's.

## Seen and not fixed

- `config/fields.php:1217` comment still says writes are `profile:admin,hr`, and the Fields policy for `talent_team_members` (`edit` = administrator, HR manager, HR executive) is unchanged: a custom role that now passes the route gate with Add / Edit is still judged by that policy for custom-field answers. Not run against a custom role.
- `docs/platform-services/roles-permissions/03-D1-ENFORCEMENT-RULES.md` describes the `hiring-team` rule; not updated.
- "Assign recruiter" still lists a member whose own account was later disabled (`tbluser.status = 0`), as before; the Add picker now excludes disabled people.
- Escape on a select inside the Add dialog closes the whole dialog (known Radix trap, noted in memory); the new tests read the default role before opening a list.
- `can_open_recruitment` answers the question the shell answers (View on the Recruitment row, administrator always in). An HR manager whose profile holds no Recruitment row is shown the sentence although the API admits the HR role: the screen, not the API, is what it says they cannot open.
- With the corrected read gate, a person who holds only View on row 178 sees the menu item and the Hiring team tab shows "You do not have access to this." (H-A removed the page-level guard); the Templates tab has its own gate.
- The roster search box placeholder still says "ID" (filter markup is kept as the brief says; wave 2 converts it).

## Deploy notes

- Front end tolerates an old back end: roles as plain names, no `permissions` (buttons drawn, server decides), members without the new fields, a 404 on `/talent/hiring-roles` (three built-in roles, read-only, no Manage roles button). Tested.
- Back end tolerates a host without the migration: roster in label mode (the three built-in roles, `role_id` null), role writes answer 409 "This feature is not ready on this server yet.", Assign recruiter by label as before. Tested (`bwHiringRolesMigration()->down()`).
- Apply the migration only on the owner's word; the first open of the Hiring team on a host seeds the three roles for that organisation.
