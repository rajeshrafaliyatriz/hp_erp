# C - The twelve suspected defects, each checked against the exact source (Stage 0, agent C)

Reproduction by reading, nothing was run. Tags: **[source]** read in code, **[inferred]** follows from code, **[unverified]** not settled from source. Line numbers are working-tree lines of 22 Dec 2026. `hp_erp` = `C:\Users\MILAN\Downloads\hp_erp`, `g2gv0` = `C:\Users\MILAN\Downloads\g2gv0`. Agent A's data files are cited as **[A]** where a point depends on stored data; I did not re-run them.

| # | Lead | Verdict |
|---|---|---|
| i | Monday-only readers | **TRUE** |
| ii | Thursday reads the Saturday column | **PARTLY TRUE** (display value only; the comparison is correct) |
| iii | Monthly Report and Tracking disagree for a person with no roster | **TRUE** (three screens, three answers) |
| iv | Edit Employee always posts `schedule` | **TRUE**, and worse than stated (list row has no roster) |
| v | My Office Hours "blank" seeds Mon-Fri 09:00-18:00 | **PARTLY TRUE** (code is real; reachable only for NULL-flag rows) |
| vi | `/dashboard/attendance` role gate | **TRUE** (only `employee` passes) |
| vii | `hrms_in_out_times` referenced by nothing | **TRUE** |
| viii | Duplicate `HrmsAttendance` models | **TRUE** (the root one is dead) |
| ix | Shift Master hardcoded values, break check, delete error | **TRUE** on all three |
| x | Hire writes no shift/roster; offer hours unread | **TRUE** |
| xi | `api/shifts` writes and menu-rights coverage | Route gate **TRUE**; "no menu-rights rule" is **FALSE** (a rule exists, in shadow) |
| xii | `config/fields.php` guards and the tests that pin them | as stated, details below |

---

## (i) Monday-only readers - TRUE [source]

- `hp_erp/app/Http/Controllers/Api/HRITDashboard/AttendanceApiController.php`
  - `:71` selects `tbluser.monday_in_date` and no other day's column.
  - `:114-120` `$lateCount = $dayRecords->filter(fn($rec) => $rec->punchin_time && $rec->monday_in_date && Carbon::parse($rec->punchin_time)->format('H:i:s') > $rec->monday_in_date)`. The loop at `:101` walks Mon..Sat labels, so Tuesday to Saturday punches are compared with the **Monday** start. Rows are counted (`->count()`), so a person with two rows is two lates.
- `hp_erp/app/Http/Controllers/Api/Attendance/AttendanceDashboardApiController.php`
  - `:67` same select, `:159-167` same comparison, but `->pluck('user_id')->unique()->count()` (distinct people).
- Reach: the front end calls the second one (`g2gv0/services/hrms/index.ts:758-759` -> `/attendance/weekly-summary`, used at `attendance-reports/page.tsx:603`). The first is the legacy `GET /api/attendance-weekly` (`routes/api.php:1102`, no gate except tenant resolution; its own comment calls it "dead").
- Consequences [inferred]: a person whose Monday start is NULL is never late on any day; a person whose Saturday starts later than Monday is late every Saturday; there is no grace. Payroll reads a different column (`saturday_in_date`, `PayrollController.php:4257`; row RR18 in `C-writers-readers.md`), so the two lateness charts and the payroll deduction can disagree about the same punch.

## (ii) Thursday branch uses `saturday_out_date` - PARTLY TRUE [source]

`hp_erp/app/Http/Controllers/HRMS/HrmsController.php:1823-1827`:

```
if ($day == 'Thu' && isset($e->getUser['thursday']) && $e->getUser['thursday'] == 0) {
    if ($e->getUser['thursday_out_date'] && $e->getUser['thursday_out_date'] > date('H:i:s', strtotime($e->punchout_time))) {
        $e['is_late'] = 1;
        $e['expected_time'] = $e->getUser['saturday_out_date'];   // <- :1826
```

- The **test** at `:1824` uses `thursday_out_date` (correct). Only the **value returned** for display (`expected_time`, :1826) is Saturday's. All other days return their own column (`:1808,1814,1820,1832,1838,1844`).
- The front end turns `expected_time` into "early by N minutes" (`g2gv0/.../attendance-reports/page.tsx:190-191`), so on a Thursday the minutes are computed against Saturday's out-time (usually earlier, 14:00 on half-day Saturdays [A fingerprints]) and read as less early than they are.
- A second, bigger fault in the same method, not in the lead: every branch is guarded by `<day flag> == 0`, i.e. the report is only evaluated on a day the person is **not** rostered to work (`:1805,1811,1817,1823,1829,1835`; the Sunday branch `:1841` has no `isset`). Someone rostered to work Thursday is never evaluated. [source]

## (iii) Monthly Attendance Report vs Attendance Tracking, a person with no roster - TRUE [source]

"No roster" in the data = the seven flags are `0` (column default `0`, nullable [A `A-tbluser-compact-columns.csv`]) and the fourteen times are NULL. For that person:

**Monthly Attendance Report** (`AttendanceApiController::employeeMonthlyReport`, `GET /api/employee-attendance-monthly-report`)
- `:454-455` `$isWorkingDay = isset($employee->$dayLower) ? (int)$employee->$dayLower : 1;` `isset()` is true for `0`, so the flag `0` is **0 = off**; only a NULL flag would default to "working".
- `:473-476` `elseif ($isWorkingDay === 0) { status = 'weekend'; $weekendCount++ }` (after holiday and leave tests :467-472). So **every day of the month comes back `weekend`**; `working_days = totalDays - weekend - holidays` = 0 (`:539-540,560`); absent 0, late 0.
- Holidays: every `hrms_holidays` row of the tenant, **no department filter**, no `deleted_at` filter (`:417-423`). It does not filter `hrms_attendances.status` (`:358-363`) and requires `tbluser.status = 1` (`:350`).

**Attendance Tracking** (`AttendanceTrackingApiController::myAttendance`, `GET /api/attendance/my-attendance`)
- `:257-263` `$hasRoster` = any weekday flag non-empty. None -> false.
- `:272` `$isWorkingDay = $hasRoster ? !empty($employee->{$dayName}) : !$date->isSunday();` -> **Monday to Saturday worked**, Sunday off.
- `:280-285` absent for an elapsed working day with no punch and no leave; `:287-289` those days count in `workingDays`; holidays are department-aware (`:893-908`); rows are filtered `status = 1` (`:234`); late comes from `punchStatus` (:933-953), which with no `<day>_in_date` returns `present`.

**HR grid** (`AttendanceAdminController::grid`, `:453-485`) is the third answer: `hasRoster` = any flag `=== 1`; none -> `unset` for every past day; and it **ignores holidays and leave** (a rostered person's leave day or holiday shows `absent`).

Where they agree: a person whose flags are set but whose times are NULL (dev tenant 2 has 42 such people [A `A-tbluser-roster-fingerprints-top12.csv`]) gets the same working days in Monthly and Tracking and no lateness in either. The disagreement is specific to **all-zero flags**.

`g2gv0/.../shared/attendance-day-status.ts:279-319` repairs this in the browser (`weekend -> unset/unknown`), but the server field it needs (`employee.has_roster`) is **not sent** by the monthly report (`:546-550`), so the front end shows `unknown` for those people. [source]

## (iv) Edit Employee always posts `schedule` - TRUE, and the failure path is real [source]

Front end:
- `g2gv0/components/domain/organization/edit-employee/personal-info-tab.tsx:218` `await onSave({ ...rest, ..., schedule, ...answers })` - `schedule` is in **every** save, whatever the person edited. State at `:101` starts as `emptySchedule()` and `:146` replaces it with `scheduleFromEmployee(employee)`.
- The `employee` prop is `mergedEmployee` = `{...listRow, ...(profileData?.data || {})}` (`employee-directory-sheets.tsx:741-743`). The roster values come **only** from `profileData`, the legacy `GET /user/add_user/{id}/edit` (`employee-profile-service.ts:34`). The Directory's own detail (`directoryRecord`, `:404-408`, which does carry the 21 columns) is merged **only for `total_experience`** (`:766`).
- The directory **list row has no roster columns** (`hp_erp/.../EmployeeDirectoryController.php:58-76` `LIST_COLUMNS` lists none).
- If the legacy profile call fails (the sheet's own comment at `employee-directory-sheets.tsx:861` says it can: "Attempt to read property jobrole on null" for a person with no job role), `profileData` is undefined, `scheduleFromEmployee(listRow)` reads `Number(undefined) === 1` -> false for all seven days (`attendance-grid.tsx:45-58`), times null -> a schedule of **seven off days**.

Back end, what `PUT /api/employees-management/{id}` does with it:
- Validation `:1662-1666` accepts `schedule` (`day`, `working`, `in_time`, `out_time`).
- `:719-721` merges `scheduleColumns()` into the update payload. `scheduleColumns` `:1901-1928` writes, for each entry, the flag `1/0` and `<day>_in_date`/`<day>_out_date` as `H:i:s` or **NULL when the day is not working**.
- `:732-747` updates `tbluser` (tenant-scoped :734) and `stampRosterProvenance` re-stamps **all seven weekdays as `hr_directory`** (:1875-1882, :747).
- There is **no request, no approval, no preview**. The route is `profile:admin,hr` (`routes/api.php:2003`), so it is HR's authority; but nothing asks HR whether the roster should change.

So: (a) any unrelated edit (a phone number) rewrites the roster from a possibly stale browser copy and overwrites a colleague's later approval (lost update); (b) it re-stamps seven weekdays as HR-set, which makes a later "Apply to department" stop protecting hours an employee had approved (`RosterProvenance.php:167-170`); (c) when the profile call failed, **one click on "Save changes" wipes a person's whole roster to seven off days with NULL times** - and the audit (`employee.updated`) does not list roster fields (`app/Domain/Audit/Catalogue/People.php:8-29`). The same wipe is possible from `PUT /user/add_user/{id}` through `update()` `:1386-1406`, which sets every unposted weekday flag to `0`.

## (v) My Office Hours "blank" seeds Mon-Fri 09:00-18:00 - PARTLY TRUE [source + inferred]

Code (true):
- `g2gv0/components/domain/hrms/hrit/attendance-management/my-office-hours/page.tsx:96-104`: if `hasSchedule && current.length > 0` seed = the person's own week ("mine"); else if a department template exists seed = the template; else `{ entries: emptySchedule(), from: 'blank' }`.
- `emptySchedule()` (`.../employee-directory-parts/attendance-grid.tsx:32-39`) = Monday to Friday `working: true`, `09:00` to `18:00`; Saturday and Sunday off, no times.

What is sent (`page.tsx:122-133,157-165`): only the weekdays that **differ from `current`**, as `{weekday, is_working, in_time, out_time}` plus a mandatory reason. With `current` = seven `is_working:false` days, the blank seed sends **five** entries (Mon-Fri, working, 09:00-18:00); Saturday and Sunday are equal and not sent. If `current` is empty every entry differs and all **seven** are sent.

Reachability (the part the lead misses):
- `has_schedule` is `collect($current)->contains(fn($d) => $d['is_working'] !== null)` (`EmployeeScheduleRequestController.php:132`), and `weekFromEmployee` gives `is_working: null` only when the **column is NULL** (`:636-640`). `tbluser.monday..sunday` are `tinyint(1) NULL DEFAULT 0` [A], and Agent A's fingerprints show no-roster people with flags `0|0|0|0|0|0|0`, not NULL. So for those people `is_working` is `false`, `has_schedule` is **true**, and the screen opens as "mine" with every day off, not as "blank".
- The comment at `:125-131` ("False when no weekday has ever been set - 2,008 of 2,283 active employees") is therefore **[inferred] wrong for default-0 rows**: the "never set" and "set, not working" states collapse into the same `false`. Whether db3 holds NULL flags is [unverified] (A's db3 fingerprints would settle it).

## (vi) `/dashboard/attendance` role gate - TRUE [source]

`g2gv0/app/dashboard/attendance/page.tsx:17`: `if (!user || !['employee', 'manager', 'hr'].includes(user.role)) return <AccessDeniedPage .../>`. The same literal is at `app/dashboard/attendance-report/page.tsx:17`.

`user.role` is typed `Role` (`components/auth/gtg-auth.tsx:31`), and `Role` is `'employee' | 'reporting_manager' | 'department_head' | 'hr_executive' | 'hr_manager' | 'administrator' | 'executive' | 'auditor' | 'recruiter'` (`types/role.ts:15-24`). `'manager'` and `'hr'` are **not members**, so only `employee` passes; administrators, both HR roles, managers, executives and auditors get "Access required to view attendance tracking."

Reachable: `lib/intelligence-center/domains.ts:100,331` and `model.ts:159` link to `/dashboard/attendance`; `lib/platform/module-scope.ts:55` lists both paths as HRMS paths. The real menu screens (`/module/hrit-solutions/attendance-management/*`) go through `hooks/content-map-m5.ts:78-86` and `lib/gtg-nav-visibility.ts:142-178` (EVERYONE / REPORTING / HR_ADMIN) and are not affected.

## (vii) `hrms_in_out_times` referenced by nothing - TRUE [source]

- A grep for `hrms_in_out_times` in `app routes resources config database/seeders tests` finds the creating migration `2025_09_11_053302_hrms_in_out_times.php` only. No `DB::table`, no `->from`, no raw SQL.
- Two models exist and are used by no query: `app/Models/HrmsInOutTime.php`, `app/Models/HRMS/HrmsInOutTime.php` (empty classes). They are `use`d (never instantiated) at `HrmsController.php:8`, `LeaveReportController.php:8`, `LeaveSummaryReportController.php:8`.
- `HrmsController::hrmsInOutTime` (`:220-305`, route `hrms-inout-time`, `routes/hrms.php:161`) is named after it but reads `hrms_attendances` (`:274`) and ends in a stray `print_r` (`:297`).
- g2gv0 mentions it only in a comment (`manage-employee-attendance/office-hours.tsx:50`). Rows: 0 on dev and db3 [A `A-rowcounts-total.csv`].

## (viii) Duplicate `HrmsAttendance` models - TRUE [source]

| Model | Differs by | Used where |
|---|---|---|
| `app/Models/HRMS/HrmsAttendance.php` | has `getUser()` and `getDepartment()` (`hasOneThrough` users -> departments) | `HrmsController.php:6` (every use: `:274,394,406,506,517,635,659,670,848,866,958,988,1781,2948`), `AttendanceTrackingApiController.php:7` (`:220,689,712,763,795`) |
| `app/Models/HrmsAttendance.php` | has only `getUser()` | **imported but never called** by `LeaveReportController.php:6` and `LeaveSummaryReportController.php:6` (grep shows the `use` line only) |

Neither declares `$table`; both resolve to `hrms_attendances` by Laravel's naming rule [inferred]. The root one is dead and can be removed after the HRMS one becomes the single model. A lowercase `hrmsAttendance::` at `HrmsController.php:2948,2974` resolves to the HRMS class through the same `use` (PHP class names are case-insensitive) [inferred].

## (ix) Shift Master (`g2gv0/components/domain/organization/shift-master.tsx`) - TRUE on all three [source]

- **Hardcoded colours and defaults:** `:20` `COLORS = ['#2563eb', '#16a34a', '#d97706', '#dc2626', '#7c3aed', '#0891b2', '#db2777', '#475569']`; `:34-44` `EMPTY_FORM` = start `09:00`, end `18:00`, break `'60'`, grace `'0'`, colour `COLORS[0]`, active; `:125` and `:203` fall back to `COLORS[0]`; the swatches are inline `style={{ backgroundColor }}` (`:397`). No design token is used; the shift colour is user data, but the 8-colour palette and the 09:00-18:00/60-minute defaults are code constants.
- **Break validation:** `:145-147` `if (workedMinutes(form.start_time, form.end_time, 0) <= breakMinutes) return setFormError('The break has to be shorter than the shift.')`. This is **client-only**: the server rule is `break_minutes nullable|integer|min:0|max:600` (`ShiftController.php:279`) and `grace_minutes ... max:240` (`:280`); `payload()` `:288-306` stores whatever passes. Start == end counts as a 24-hour shift in both places (`workedMinutes` :52-56; server `is_overnight = end <= start` :299).
- **Delete error routed to the wrong state:** `:187-191` the catch of `confirmDelete` does `setDeleting(null); setNotice(error.message)`. The 409 text ("3 employees are on this shift...") goes to `notice`, rendered at `:301-303` as a neutral grey card (`text-muted-foreground`), while real failures use the red `error` block (`:305-312`). The save path correctly uses `formError` (`:171-174`).
- Also: grace, break and overnight are saved and displayed (`:234`) but read by **no** server lateness code (`C-writers-readers.md` section 7a).

## (x) Hire writes no shift or roster; where the offer's hours are read - TRUE [source]

- `hp_erp/app/Services/Talent/OfferAcceptanceService.php:119-145`: `$this->employees->create($tenantId, $actorId ?? 0, [ first_name, middle_name, last_name, email, mobile, department_id, allocated_standards, user_profile_id, joined_date => $offer->start_date, reporting_manager_id ] + location_id, [ department_id, location_id, effective_date, remarks, event_payload ])`. No `shift_id`, no weekday, no `_in_date`.
- `hp_erp/app/Services/HRMS/EmployeeFactory.php:53-173`: sets password, tenant, `user_name`, status, audit columns, role ids, `employee_no`; inserts at `:93`; writes `s_mobility_transfers` `:100-119`; events `employee.hired` `:122-133` and `employee.role_assigned` `:156-170`. A grep for `shift|schedule|roster|monday...sunday|punch|_in_date|_out_date` in both files returns **no match**.
- `talent_offers.punchintime/punchouttime`: validated `TalentOfferController.php:123-124`, saved `:190-191`, fillable `app/Models/talent/TalentOffer.php:24-25`, column from `2026_05_06_000000_add_reportmanager_punch_times_to_talent_offers_table.php:16-17`. **No server reader**: a grep for `punchintime|punchouttime` over `app routes resources config database/seeders` finds only those lines; `OfferLetterRenderer`, `OfferLetterMarkup`, `offer_letter2.blade.php`, `OfferAcceptanceService`, `EmployeeFactory` contain no `punch`. The only other place is the offer form in g2gv0 (`recruitment-action-drawer.tsx:360-361,498-502`), which sends and echoes it. So the hours HR types into the offer are stored and never used. Acceptance reaches the service from two entry points (`TalentOfferController` :32-33 and `OfferResponseController` :37), both through the same factory.

## (xi) `routes/api.php:1857-1866` and menu-rights coverage

Route [source]:
```
1857 Route::prefix('shifts')->middleware('api.token')->group(function () {
1858     Route::get('/', index);                       // any token
1860     Route::middleware('profile:admin,hr')->group(function () {
1861         Route::post('/', store);
1862         Route::post('/assign', assign);
1863         Route::put('/{id}', update)->whereNumber('id');
1864         Route::delete('/{id}', destroy)->whereNumber('id');
```
Writes are role-gated (`profile:admin,hr` = administrator, hr_manager, hr_executive) and nothing else.

Menu rights [source]: **a rule already exists.** `config/menu_rights_enforcement.php:163-168`:
- `'shift-master'`: menu `/module/organizational-management/organization-setup/shift-master`, `paths ['api/shifts','api/shifts/*']`, `except ['api/shifts/assign']`, `actions ['POST' => ['add']]` (so PUT -> edit, DELETE -> delete by default, as the config's header comment says).
- `api/shifts/assign` sits under `'employee-directory'` (`:63`, `action_paths ... 'api/shifts/assign' => 'edit'` :67).
- The engine is a global middleware (`bootstrap/app.php:133`, `->append(EnforceMenuRights::class)`), default `MENU_RIGHTS_MODE=shadow` (`config/menu_rights_enforcement.php:35`), and `MenuRightsEnforcementRulesTest::test_by_default_everything_is_shadow_and_nothing_is_enforced` asserts every rule ships in shadow.
- **No test names `shift-master` or `api/shifts`** in `MenuRightsEnforcementRulesTest` (its required-rule list at `:227-228` omits it). So the V2 prompt's "add `EnforceMenuRights` rules for POST/PUT/DELETE `api/shifts` (role-gated only today)" is stale: the rule exists, is unenforced (shadow) and is untested. What is missing is a test, and any rule for the new endpoints.
- Not covered by any menu-rights rule and not role-gated beyond the token: `GET api/shifts`, `GET api/employees-management/{id}` and `/reference-data`.

## (xii) `config/fields.php` guards and the tests that pin them [source]

- `hrms_shifts` (`config/fields.php:191-217`): `guard` = `POST api/shifts` (surface `create`, `id_from data.id`), `POST api/shifts/assign` (`edit`, `id_from_input shift_id`), `PUT api/shifts/{id}` (`edit`). **`DELETE api/shifts/{id}` has no guard entry.** Policy `role_set`, view/edit = administrator, hr_manager, hr_executive; `org_column sub_institute_id`; `deleted_column deleted_at`.
- `tbluser` (`config/fields.php:50-103`): `guard` = `POST api/employees-management` (`create`, `id_from data.id`) and `PUT api/employees-management/{id}` (`edit`) (`:88-89`). `exclude_when_set group_home_user_id`. Sections include `attendance` (`:70`).
- Tests that pin them:
  - `tests/Feature/Fields/FieldShiftTest.php:39-53` `test_the_registry_names_the_shift_and_all_write_routes` asserts the **exact three-entry guard array** with `assertSame` - adding, removing or re-ordering an entry (for example a guard for a new `POST api/shifts/{id}/...`) fails it. Behaviour tests `:55-142` post to `/api/shifts`, `/api/shifts/assign`, `PUT /api/shifts/{id}` and read `tbluser.shift_id` after assign (`:99-110`).
  - `tests/Feature/Fields/FieldRegistryTest.php:34,:54` assert the set of registered entities (includes `tbluser` and `hrms_shifts`); `:118-129` assert `guardMatch` for the Directory: POST collection -> `tbluser/create/data.id`; PUT `{id}` -> `edit`; GET, PATCH, `{id}/invite` and a literal `.../12` -> no match.
  - `tests/Feature/EmployeeDirectoryExperienceTest.php:103,175` exercise `PUT /api/employees-management/{id}` (experience, department/center), `tests/Feature/EmployeeRoleAssignmentTest.php:42-112` the role rules and `reference-data`. **None of them posts `schedule` or `shift_id`.**
  - g2gv0: `lib/organization/shift-custom-fields.test.tsx`, `lib/fields/employee-directory.test.tsx`, `lib/fields/add-employee-sheet.test.tsx` (fixtures carry `shift_id`, `default_schedule`).
