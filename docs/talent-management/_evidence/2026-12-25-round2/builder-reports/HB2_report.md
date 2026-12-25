# HB2 report: the hiring team in the employee's drawer (Organization > Employee Directory), back end and front end (25 Dec 2026, builder H-B2)

Time used: about the 60-minute box (not timed to the minute). No git write command, no `migrate`, no browser, no dev server, no agent started, no mutant. The other session's uncommitted files were not opened for edit. The only shared file I touched is `routes/api.php` (one exact-string hunk, below). Nothing in `HiringTeamReader`, `TalentTeamRoles`, the roster, the Audit files, `config/menu_rights_enforcement.php`, `admin-center.tsx` or `hiring-team-panel.tsx` was changed or opened for edit.

## What changed (file:line)

### Back end (`C:\Users\MILAN\Downloads\hp_erp`)
- NEW `app/Http/Controllers/HRMS/EmployeeHiringTeamController.php` (78 lines, LF). `show()` :37, `isInDirectory()` :63. Modelled on `EmployeeHireTermsController`. Tenant from the token (`ResolvesApiIdentity`). The person is found with exactly the conditions of `EmployeeDirectoryController::findForTenant` and no wider: `tbluser` row of this id, this organisation, `deleted_at IS NULL`, and `whereNull('group_home_user_id')` guarded by `GroupDelegates::markerColumnExists()`. Not found, other organisation, deleted, delegate, nobody: the same 404 `{status:0, message:'Employee not found'}`. A disabled person (`status` 0) IS found (the directory lists them). Answer `{status:1, message:'Success', data:{employee_id, member: HiringTeamReader::membershipForUser($tenant, $id) | null}}`, every answer (200 and 404) `Cache-Control: no-store, private`. No `Schema::hasTable`, no query on `talent_team_members`, no role / system-role / Recruitment logic: the reader's array is handed on as it is. No audit entry (GET). `show()` of the directory and `routes/employee_record.php` untouched.
- `routes/api.php:3426-3431` one hunk, directly under the hire-terms route (:3424), same tier `profile:admin,hr`, `->whereNumber('id')`. Exact text under "routes/api.php hunks".
- NEW `tests/Feature/Talent/EmployeeHiringTeamEndpointTest.php` (437 lines, LF, 18 tests, 212 assertions), on `TeamScopeWorldTestCase` (tenants 6 and 7), real routes, real Sanctum tokens, in-memory sqlite. `talent_team_members` is built the way `BuildsBulkRecruitingWorld` builds it (no `role_id`), and the REAL migration `2027_02_03_100000_create_talent_team_roles_and_member_role_id.php` (H-B1's, already in the tree) is applied on top where a test is about a host that has it.

### Front end (`C:\Users\MILAN\Downloads\g2gv0`)
- `services/organization/employee-directory.ts` (CRLF kept: 459 CRLF, 0 bare LF, edited by bytes with `HB2\HB2_edit_service.py`): types `HiringTeamSystemRole` :273, `HiringTeamMember` :280, `EmployeeHiringTeam` :299; method `hiringTeam(id)` :438, written BEFORE `hireTerms:` (:448) so it is outside the `hireTerms:`..`bulkCenter:` slice (:451) that `finish-fe3c-hire-terms-panel.test.tsx:291-298` checks. Same request as `hireTerms`: `apiClient.get<...>(\`/employees-management/${id}/hiring-team\`)`, no params, so the credential rides only in the Authorization header. 48 pure insertions in `git diff`.
- `components/domain/organization/edit-employee/profile/profile-tab.tsx` (CRLF kept: 133 CRLF, 0 bare LF, by bytes with `HB2\HB2_edit_profile_tab.py`): import :10, mount :122 `<EmployeeHiringTeam employeeId={employeeId} firstName={employee.first_name} fullName={employee.full_name} />` right after `<EmployeeHireTerms />` inside the Work part, and the comment above it widened. No new tab, no new part.
- NEW `components/domain/organization/edit-employee/profile/employee-hiring-team-model.ts` (123 lines, LF): the pure words. `hiringTeamView(answer, personId, firstName)` :99 gives `{kind:'none'}` (not a member), `{kind:'member', lines, recruitmentSentence}` or null (not an answer); `failureOf(error)` :115 ('retry' for 5xx / network / unparsable body, 'hidden' for every 4xx, read by the error's `status`, not by class); `hiringTeamHref(resolved, link)` :121; `firstNameOf` :52. Labels exactly: "Role in hiring" (name, plus " (inactive role)" only when `role_active === false`), "Status" (Active / Inactive), "Department (on the team)" (name or a dash), "Added on" (`12 Mar 2026` or a dash, through the drawer's own `dayText`, never UTC), "System role" (name, "None" only when the server sends `system_role: null`, a dash when the key is missing). The sentence "<First name>'s system role is <Role>, which cannot open Recruitment." only when `can_open_recruitment === false` and the role has a name (null / true / missing: no sentence, never "no"; no first name: "This person's ..."). A bare "Role" label never exists.
- NEW `components/domain/organization/edit-employee/profile/employee-hiring-team.tsx` (123 lines, LF): `EmployeeHiringTeam` :30. The outer component checks `isHrAdmin(user?.role)` and for anybody else returns null BEFORE the inner component (so no request, no hook that asks anything). Inner: one `hiringTeam(id)` read per person and per try (keyed `[id, attempt]`; the raw answer is kept and turned into lines at render, so the first name arriving later makes no second read). States: loading = a `role="status"` line (sr-only "Loading the hiring team" + a skeleton, no heading yet); 403 / 404 / any 4xx / an answer that is not an answer (including the `{status:1,data:[]}` of the stand-in server) = nothing at all; 5xx / network = heading + `role="alert"` "The hiring team could not be loaded." + a "Try again" button that really reads again (never the server's own words); non-member = heading + "Not on the hiring team." + (when the menu holds the screen) the link "Add to the hiring team"; member = heading + `<dl>` of the five lines + the sentence when it applies + the link "Open hiring team". Both links go to `resolveAccessLink(TALENT_ADMINISTRATION_ACCESS_LINK) + '?tab=hiring-team'` and are drawn ONLY when `resolveAccessLink` returned the address unchanged (otherwise the menu would send the person to the dashboard). Links are `buttonVariants({variant:'outline', size:'sm'})` (32px). Tokens only, no palette class, no `!`, no `...`.
- NEW tests (LF): `lib/hrms/finish-r2-hiring-team-view.test.ts` (21 tests), `lib/hrms/finish-r2-hiring-team-panel.test.tsx` (28 tests: every HR role, all lines and labels, no bare Role, inactive role and row, dashes and "None", the sentence for false and never for null / true / missing, first name from full name, read-only, non-member line, links with and without the screen in the menu, 403 / 404 / 401 / 422 / six not-an-answer bodies draw nothing, 500 / 503 / dropped connection draw one alert with Try again and never the server's words, Try again really reads again, a second failure stays, a 404 after a failure goes quiet, loading line, six non-HR roles make no request, Authorization header and empty query, id as text, five non-numeric ids, person switch never shows the last person, name arriving later makes no second read, code pins: no console, the call sits outside the `hireTerms:`..`bulkCenter:` slice, the address is the one constant, `designBreaches` empty), `lib/hrms/finish-r2-hiring-team-drawer.test.tsx` (14 tests on the real shell and Profile tab: panel under the hire terms and under the work facts, read only when the Work part is open, link with `?tab=hiring-team`, no link when the menu lacks the screen, sentence with the first name "Meera", nothing about Recruitment when null, non-member line, work form and Save button untouched, panel not in the form and no input / button, taken away with the part and read again on reopening, seven tabs and six parts unchanged, a department head makes no request and sees the drawer as it was, 403 and 404 draw nothing and no `[role="alert"]`, an unclaimed request reads as nothing, a 500 draws exactly one alert with Try again and leaves the form, the hire terms and Save alone, Try again reads again and then shows the member).

## routes/api.php hunks (one)

OLD (one line, unique in the file; under the BE-8b comment block):

```
Route::middleware('profile:admin,hr')->get('/employees-management/{id}/hire-terms', [\App\Http\Controllers\HRMS\EmployeeHireTermsController::class, 'show'])->whereNumber('id');
```

NEW (the same line, then the added block):

```
Route::middleware('profile:admin,hr')->get('/employees-management/{id}/hire-terms', [\App\Http\Controllers\HRMS\EmployeeHireTermsController::class, 'show'])->whereNumber('id');

/*
 * Talent round 2 (25 Dec 2026), H-B2: what ONE employee is on the hiring team, for the employee's drawer in Organization > Employee Directory. READ ONLY. The same tier as the hire terms above (`profile:admin,hr`:
 * administrator, hr_manager, hr_executive); the controller finds the person the way the directory does (this organisation, not deleted, not a group delegate) and reads the membership through
 * App\Services\Talent\HiringTeamReader, the one reader the roster on Talent > Administration uses too.
 */
Route::middleware('profile:admin,hr')->get('/employees-management/{id}/hiring-team', [\App\Http\Controllers\HRMS\EmployeeHiringTeamController::class, 'show'])->whereNumber('id');
```

The file is LF; my hunk adds 7 lines. Line numbers move as other builders edit above (the hire-terms route was at :3421 when I started and :3424 a few minutes later): anchor on the hire-terms line, not the number.

## Files created / changed / deleted

hp_erp (back end)
- created `app/Http/Controllers/HRMS/EmployeeHiringTeamController.php`
- created `tests/Feature/Talent/EmployeeHiringTeamEndpointTest.php`
- changed `routes/api.php` (one hunk, shared file)

g2gv0 (front end)
- changed `services/organization/employee-directory.ts` (CRLF)
- changed `components/domain/organization/edit-employee/profile/profile-tab.tsx` (CRLF)
- created `components/domain/organization/edit-employee/profile/employee-hiring-team-model.ts`
- created `components/domain/organization/edit-employee/profile/employee-hiring-team.tsx`
- created `lib/hrms/finish-r2-hiring-team-view.test.ts`
- created `lib/hrms/finish-r2-hiring-team-panel.test.tsx`
- created `lib/hrms/finish-r2-hiring-team-drawer.test.tsx`

Deleted: nothing. Scratch only (`...\scratchpad\r2\HB2\`): `HB2_edit_service.py`, `HB2_edit_profile_tab.py`, `HB2_tsconfig.scoped.json`, run logs `HB2_panel_run1.txt`, `HB2_panel_run2.txt`, `HB2_drawer_run1.txt`, `HB2_regress_fe1.txt`, `HB2_regress_fe2.txt`, `HB2_regress_fe3.txt`, `HB2_tsc_run2.txt`.

Line endings checked with Python bytes after the last edit: the two CRLF files have 0 bare LF; every new file and `routes/api.php` has 0 CRLF.

## Tests run, exact commands, counts

Back end (`cd C:/Users/MILAN/Downloads/hp_erp`, one process at a time, all `--no-coverage`):
- `php vendor/phpunit/phpunit/phpunit tests/Feature/Talent/EmployeeHiringTeamEndpointTest.php --no-coverage`: OK, 18 tests, 212 assertions (run twice, the second time at the very end).
- `.../Finish8bHireTermsEndpointTest.php`: OK 10 tests, 91 assertions.
- `.../tests/Feature/EmployeeRecord/FourProbesTest.php`: OK 52 tests, 659 assertions (a new route under `employees-management` does not need a row there: it is not in `routes/employee_record.php`).
- `.../tests/Feature/EmployeeRecord/EmployeeRecordMariaDb101SafetyTest.php`: OK 7 tests, 44 assertions.
- `.../tests/Feature/EmployeeDirectoryExperienceTest.php`: OK 10 tests, 38 assertions.
- `.../tests/Unit/Audit/AuditRouteDeclarationTest.php`: OK 25 tests, 100 assertions.
- `php -l` on `EmployeeHiringTeamController.php`, `EmployeeHiringTeamEndpointTest.php`, `routes/api.php`: no syntax errors.

Front end (`cd C:/Users/MILAN/Downloads/g2gv0`, `node --import tsx --test <files>`, one process at a time):
- `lib/hrms/finish-r2-hiring-team-view.test.ts`: 21 pass.
- `lib/hrms/finish-r2-hiring-team-panel.test.tsx`: 28 pass (first run failed 24 of 28 with "No QueryClient set": `mountScreen` of the Talent kit has no query client and the panel's sidebar hook needs one; I wrote a local `mountPanel` that wraps the same harness with a `QueryClientProvider`, then 28 of 28).
- `lib/hrms/finish-r2-hiring-team-drawer.test.tsx`: 14 pass.
- `lib/organization/employee-drawer-shell.test.ts lib/organization/employee-profile-model.test.ts lib/fields/edit-employee-tab.test.tsx lib/fields/unslop-design.test.ts`: 54 pass.
- all four `lib/hrms/finish-fe3c-hire-terms-{drawer,panel,page,view}.test.*`: 49 pass (so the `hireTerms:`..`bulkCenter:` slice test and the drawer test, which now also sees an unclaimed hiring-team read, are fine).
- extra safety net, not in the brief (they also mount the drawer): `lib/organization/employee-drawer-tabs.test.ts lib/organization/employee-profile-draft.test.ts lib/hrms/shift-schedule-screens.test.tsx` plus my drawer test again after its type fix: 67 pass.
- `node node_modules/eslint/bin/eslint.js` on the 7 changed or new front-end files: exit 0, no output (run again on the drawer test after its last edit: exit 0).
- scoped `tsc` (`node node_modules/typescript/bin/tsc -p ...\HB2\HB2_tsconfig.scoped.json`, the 7 files plus what they import, 20 seconds): first run one error in my own drawer test (`READ(TERMS)(call)`, the helper takes no argument), fixed; second run clean, exit 0.
- Not run, as the contract says: the whole suite, the wider folders, a full `tsc`, a browser, mutants.

## Where the reader's real shape differed from the note

It did not. `HiringTeamReader::membershipForUser` returns the 13 keys in the order of the note (`id, role_id, role, role_key, role_active, can_recruit, can_interview, active, department_id, department, added_on, system_role, can_open_recruitment`) and my test pins that order and that the endpoint's `member` equals the reader's own array. The migration file name `2027_02_03_100000_create_talent_team_roles_and_member_role_id.php` also exists as the note says. If H-B1 renames it or changes the reader's keys, `EmployeeHiringTeamEndpointTest` is the test that will say so.

## Not done, and why

- Nothing in the brief was left out. Not browser-verified (the contract forbids a browser): the owner should open the Vercel preview, open an employee in Organization > Employee Directory as HR, open the Work part, and check the panel under "Hired on an offer" for a member, for a non-member, and (if possible) for someone whose system role cannot open Recruitment.
- The new endpoint answers 404 on a server that has not deployed it; the panel then draws nothing (tested). On a server that has the endpoint but not the Talent tables it answers `member: null`, so the panel says "Not on the hiring team." (the reader cannot tell "no table" from "not a member", and the brief asks for exactly that).

## Anything I saw and did not fix

1. The panel is for the HR tier only (`profile:admin,hr`, the same as the hire terms), as the brief says. A custom role that the administrator has given Edit on Talent > Administration (the new R&P gate H-B1 builds for the roster writes) can manage the team but will not see this panel in the drawer, because the drawer's route is the role tier, not the rights tier. If the owner wants those roles to see it too, the route would move to `anyaccess:admin+hr,/module/talent-management/administration@view` and the panel's `isHrAdmin` gate would need to follow. I did not change either, because the brief names the tier.
2. For a tenant that does not use Talent at all, an HR person opening the Work part sees "Hiring team / Not on the hiring team." (and no link, if their menu has no Talent > Administration row). It is one quiet line, per the brief, but it is a line on every employee for those tenants.
3. `TeamScopeWorldTestCase`'s `tbluserprofilemaster` has only `id, name, role_key`, so the roles writers (`TalentTeamRoles::profiles()` and `ensureFor`'s system-role link) cannot be exercised in that world. My tests only READ, so it did not matter; I inserted the hiring roles directly instead of calling the seeder, and one test proves a read never seeds them.
4. `routes/api.php` moved by three lines between my two reads (other builders edit it at the same time). The hunk is anchored on the hire-terms line text, not on a number.
5. The IDE shows PHP7103 "convert to string interpolation" hints in my test file (concatenations in message strings). Style hints only; the repo's tests use concatenation widely, so I left them.
