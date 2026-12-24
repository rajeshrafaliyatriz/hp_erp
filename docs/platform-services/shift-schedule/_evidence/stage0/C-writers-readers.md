# C - Every writer and reader of the roster and the shift data (Stage 0, agent C)

Built from grep over source on 22 Dec 2026, read-only. Tags: **[source]** = read in code, **[inferred]** = follows from code but not run, **[unverified]** = could not be settled from source. Rows from agent A's evidence are marked **[A]** and were not re-run by me.

Line numbers are the **working-tree** lines of 22 Dec 2026. Other sessions have uncommitted edits in `routes/api.php`, `bootstrap/app.php`, `TalentOfferController.php`, `TenantProvisioner.php`, `SchoolSetupController.php`, `tblmenumasterG2gController.php` (hp_erp); line numbers in those files can move. hp_erp = `C:\Users\MILAN\Downloads\hp_erp`, g2gv0 = `C:\Users\MILAN\Downloads\g2gv0`.

## 0. What was searched

- hp_erp `app/ routes/ resources/views/ database/seeders/ database/migrations/ tests/ config/ bootstrap/`; g2gv0 `services/ components/ hooks/ lib/ app/ types/`.
- Static column names: the 21 `tbluser` roster columns (`monday..sunday`, `<day>_in_date`, `<day>_out_date`), `shift_id`, `punchintime`, `punchouttime`.
- Dynamic access: `_in_date`, `_out_date` (as bare substrings), `{$day}`, `$weekday . '_in_date'`, `$dayName`, `$dayLower`, `strtolower(`, `->{$`, `format('l')`, `dayOfWeek`, `WEEKDAYS`, `getColumnListing('tbluser')` (mass-assign paths), `array_intersect_key`. Result: all dynamic readers are in files already listed below; no extra roster reader was found by the sweep. [source]
- Tables: `hrms_shifts`, `hrms_department_schedules`, `hrms_employee_schedule_requests`, `hrms_employee_schedule_request_days`, `hrms_employee_roster_provenance`, `hrms_in_out_times`, `hrms_attendances` (plus `hrms_attendance_edits`, `hrms_attendance_regularisations`, `general_data`, `hrms_weekdays` where they decide lateness or working days).
- **No migration moves roster or attendance data.** The migrations that mention these tables only create or alter columns (`2025_04_30_083830`, `2025_06_12_121910`, `2025_06_26_123509` change the 14 time columns to `time`; `2026_11_18_100000` creates `hrms_shifts` and `tbluser.shift_id`). [source]
- **No hp_erp test exercises** `RosterProvenance`, `DepartmentScheduleController`, `EmployeeScheduleRequestController`, `AttendanceAdminController`, `AttendanceTrackingApiController`, `AttendanceApiController`, `getSaturdayLateCount`, or the `schedule` payload of the Directory. Tests that touch the columns only create them in fixtures (see section 9). [source]

## 1. Counts (details in the sections below)

| Measure | Count |
|---|---|
| Writer code sites of the 21 roster columns | **9** (Directory store, Directory update, legacy `saveData`, legacy `updateData`, `UserImportController`, generic `ImportController`, department apply, request approval, `TblUserSeeder`) |
| ...of which stamp `RosterProvenance` | **4** (Directory update always; Directory store only when `schedule` is posted; department apply; request approval - 3 files) |
| ...of which do **not** stamp | **5** (legacy save, legacy update, CSV import, generic import, seeder) |
| Extra writers of `tbluser.shift_id` only (no roster) | **2** (`ShiftController::assign`, `SeedHritDemoData::assignShifts`); `shift_id` is also written by Directory store/update, legacy save/update and CSV import |
| Writers of `hrms_shifts` | **4** (ShiftController store/update/destroy, SeedHritDemoData::seedShifts) |
| Writers of schedule tables | `hrms_department_schedules` 1; requests + request_days 4 (store, destroy, reject, approve); provenance 1 (`RosterProvenance::record`, 3 callers) |
| Writers of `hrms_in_out_times` / readers | **0 / 0** |
| Writers of `hrms_attendances` | **9** methods (2 Tracking API, 5 legacy `HrmsController`, `AttendanceCorrector::apply` with 2 callers, `GroupDemoSeedCommand`) |
| Related writers (edits, regularisations, general_data) | 6 |
| Readers of the 21 roster columns (backend) | **19** code sites + 2 Blade views |
| Readers of `shift_id` / `hrms_shifts` | **13** read sites (rows SR1-SR4 plus the reads inside SH2-SH4) |
| Readers of `hrms_attendances` that decide late / half-day / absent / present | **~32** sites (section 8), in **9 distinct arrival-lateness rule bodies**, **2 early-going rules**, **9 distinct absence / week-off rules** (section 7) |
| Server code that reads `shift.grace_minutes`, `break_minutes`, `is_overnight` for any decision | **0** [source] |

## 2. WRITERS of the 21 roster columns (and what else they write)

Columns key: **R21** = all 21 roster columns, **F** = the 7 weekday flags, **T** = the 14 time columns, **SID** = `shift_id`. Guard key: **token** = tenant from the bearer token (`resolveApiIdentity`), **session** = tenant from the web session, **request** = tenant taken from request input.

### 2a. Hire / onboard (people are created, roster is not)

| # | Where | R/W | Touches | Tenant guard | Provenance | Notes |
|---|---|---|---|---|---|---|
| H1 | `app/Services/HRMS/EmployeeFactory.php:53-173` (`create`, insert at :93) | W | one `tbluser` row, events `employee.hired` :122, `employee.role_assigned` :157, `s_mobility_transfers` :100 | `sub_institute_id` forced from `$tenantId` :65 | none | Takes whatever `$attributes` the caller passes; **no code in it touches roster or shift** (grep: 0 matches for weekday names, `shift`, `schedule`, `roster`). [source] |
| H2 | `app/Services/Talent/OfferAcceptanceService.php:119-145` | W (via H1) | name, mobile, department, `allocated_standards`, `user_profile_id`, `joined_date` (= `offer->start_date`), `reporting_manager_id`, `location_id` | token / tenant arg | none | The attribute array :121-137 holds **no shift_id, no weekday, no `_in_date`**. The offer's `punchintime/punchouttime` are not read (grep 0 matches in this file). [source] |
| H3 | `app/Http/Controllers/talent/TalentOfferController.php:123-124,190-191` | W | `talent_offers.punchintime`, `punchouttime` (validated `H:i`, saved at offer creation) | `sub_institute_id` from request/token at :187 | n/a | Fillable in `app/Models/talent/TalentOffer.php:24-25`. **Read nowhere in server logic** (section 6, R-OFFER). [source] |
| H4 | `EmployeeDirectoryController.php:540-571` (Add Employee `store`) | W | `tbluser` via H1 **plus** R21 from `schedule` and SID from `shift_id` | token :494 | `hr_directory` only if `schedule` key present (:569) and **after** the insert, outside any transaction | Detailed in 2b D1 |
| H5 | Other people-creators that write no roster and no shift: `app/Services/Organization/TenantProvisioner.php:172` (first admin), `app/Http/Controllers/Api/signup_api/UserSignupController.php:80`, `app/Services/Group/GroupDelegates.php:59` (technical delegate), `app/Http/Controllers/Api/LmsGovernanceController.php:546` (one) and `:887` (CSV, allowlist `IMPORTABLE_USER_COLUMNS` :731-736 excludes roster and shift), `app/Console/Commands/IngestFuturevarsityStaffCommand.php:239` (writes `joined_date` :231), `app/Console/Commands/GroupDemoSeedCommand.php:207` | W | `tbluser` | various; each sets its own tenant | none | None of these files contains a roster or `shift_id` key (grep). So every person they create has flags `0`/NULL and `shift_id` NULL. [source] |

### 2b. Directory (Employee Directory / Organisation add-employee)

| # | Where | R/W | Touches | Tenant guard | Provenance | Notes |
|---|---|---|---|---|---|---|
| D1 | `app/Http/Controllers/HRMS/EmployeeDirectoryController.php:540-571` | W | R21 via `scheduleColumns()` :1901-1928 (`working`/`in_time`/`out_time` per day; a not-working day gets NULL times), SID via `writableFrom` (`shift_id` in `WRITABLE` :128) | token | `RosterProvenance::HR_DIRECTORY` for the weekdays in the payload, :569-571 | Stamp is skipped when `schedule` is not posted. `shift_id` never stamped (no provenance for it exists). [source] |
| D2 | same file `:700-747` (`update`) | W | R21 from `schedule` (:719-721), SID from `shift_id` (:700) | `->where('sub_institute_id',$tenantId)` :734; shift must exist in tenant and not be soft-deleted :1682-1695 | `stampRosterProvenance` inside the transaction :747, only for weekday keys present in the payload (:1875-1882) | Audit: `EmployeeChanges::record` :737 logs `employee.updated`, whose field list (`app/Domain/Audit/Catalogue/People.php:8-29`) has **no weekday, no time, no shift_id** -> a roster or shift change through the Directory leaves no field-level audit. [source] |
| D3 | `:1873-1899` `stampRosterProvenance` | W | `hrms_employee_roster_provenance` (via R-service) | tenant arg | - | Failure is swallowed (:1893-1898) by design. |

### 2c. Legacy form (Blade / `/user/add_user`) and its API twin

| # | Where | R/W | Touches | Tenant guard | Provenance | Notes |
|---|---|---|---|---|---|---|
| L1 | `app/Http/Controllers/user/tbluserController.php:671-702` `saveData` (route `POST user/add_user`, `routes/user.php:64`) | W | every request key that is a `tbluser` column and not in `NEVER_WRITABLE` :111-117 -> **R21 and `shift_id` are writable** | `rp_tenant` (token path via `writeGate` :134) or session :674 | **none** | Times are not normalised here (no `H:i:s` cast), unlike L2. [source] |
| L2 | `:754-830` `updateData` (called from `update` :1454; route `PUT user/add_user/{id}`) | W | same column set; `_in_date/_out_date` cast to `H:i:s` or NULL :799-805 | `->where('sub_institute_id',$sub_institute_id)` :827-829 | **none** | |
| L3 | `:1386-1406` inside `update()` | W | adds `monday..sunday = 0` for every weekday flag not in the request, then L2 writes them | as L2 | none | **Any save through this route that does not post the seven flags sets all seven to 0.** [source] |
| L4 | `resources/views/user/add_user.blade.php`, `edit_user.blade.php` (14 matches each) | R (render) / form posts to L1, L2 | the 14 time inputs and 7 flag boxes | session | - | |

### 2d. Import

| # | Where | R/W | Touches | Tenant guard | Provenance | Notes |
|---|---|---|---|---|---|---|
| I1 | `app/Http/Controllers/Api/UserImportController.php:89-147` (route `POST /api/import-users`, `routes/api.php:2855`) | W | CSV header ∩ `tbluser` columns minus `FORBIDDEN_IMPORT_COLUMNS` :23-29 -> **R21 and `shift_id` pass through** | token :49,118 | **none**; `RosterProvenance::IMPORT` (:63 of the service) is defined and **never called** (grep) | Audit event `import.users_imported` :153 carries counts only. Admin/HR only :61. |
| I2 | `app/Http/Controllers/Import/ImportController.php:278-300` and `:581-592` (`table_name == 'tbluser'`; update `:293`, insert `:300`) | W | whichever columns the mapping posts (`$request->fields`) - not restricted to a list in this file | session | none | [inferred] that roster/shift columns can be mapped; the allowed list lives in the `import_table_fields` table, which only this controller reads. |

### 2e. Department apply, request approval

| # | Where | R/W | Touches | Tenant guard | Provenance | Notes |
|---|---|---|---|---|---|---|
| P1 | `app/Http/Controllers/Api/Attendance/DepartmentScheduleController.php:541-577` (route `POST api/attendance/admin/schedules/apply`) | W | R21 for the weekdays named; a working day with no hours writes the **flag only** :471-474; **a non-working day writes the flag only too, so old in/out times stay behind an off flag** [source] | `->where('sub_institute_id',$tenantId)` :575; department checked in tenant :706-713 | `DEPARTMENT_APPLY` :561-568 inside the transaction | Skips employee-set weekdays unless `override_employee_hours` :441-448. Event `department.schedule.applied` with the before-image :587-626. |
| P2 | `:160-232` `store` (route `POST api/attendance/admin/schedules`) | W | `hrms_department_schedules` (template only) | tenant :211, department in tenant :186 | n/a | Audit route `attendance.department_hours_saved` (`app/Domain/Audit/Routes/Hrms.php:91`). |
| Q1 | `app/Http/Controllers/Api/Attendance/EmployeeScheduleRequestController.php:544-579` `decision` approve | W | R21 for the weekdays in the request (same flag-only rule :538-541) | `->where('sub_institute_id',$tenantId)` :549; scope check `leaveSubjectInScope` :469 | `EMPLOYEE_REQUEST` :571-578 inside the transaction | Roster is not effective-dated: the event note says so :595. |
| Q2 | `:160-302` `store`, `:309-344` `destroy`, `:490-510` reject | W | `hrms_employee_schedule_requests` (+ `_days` with the before-image :274-285) | tenant on every query | n/a | Events `attendance.office_hours.requested` :291, `.decided` :500,:581 (helper :816-831). |

### 2f. Seed / test fixtures

| # | Where | R/W | Notes |
|---|---|---|---|
| S0 | `database/seeders/TblUserSeeder.php:87-106` | W | seeds one admin with `monday=true`, `saturday/sunday=false`, times NULL; no provenance. |
| S1 | tests creating the columns: `tests/Feature/EmployeeDirectoryExperienceTest.php:43-45`, `tests/Support/BuildsRolePermissionsWorld.php:106-109`, `tests/Feature/Leave/LeaveEnginePatchesTest.php:431-432,471-472`, `tests/Intelligence/IntelligenceTestCase.php:63` | fixtures | none asserts on roster behaviour. |

## 3. WRITERS and READERS of `shift_id` and `hrms_shifts`

| # | Where | R/W | Touches | Tenant guard | Notes |
|---|---|---|---|---|---|
| SH1 | `app/Http/Controllers/HRMS/ShiftController.php:77-110` `store`, `:112-147` `update`, `:149-183` `destroy` (soft delete :177-180; refuses with 409 when people are on it :162-175) | W | `hrms_shifts` (`name, code, start_time, end_time, is_overnight (= end <= start :299), break_minutes, grace_minutes, color, description, status`) | token, `where sub_institute_id` | Routes `routes/api.php:1861,1863,1864` under `profile:admin,hr` :1860. Audit routes `attendance.shift_created/updated/deleted` (`Routes/Hrms.php:86-88`). **Break length is validated only `0-600` :279; nothing checks break < shift.** |
| SH2 | `ShiftController.php:193-270` `assign` (route `POST api/shifts/assign`) | W | `tbluser.shift_id` only, in one transaction :226-262; **no roster, no provenance** | token; shift must be active in tenant :210-219; update scoped by tenant :234-237 | Audit event `attendance.shift_assigned` per person up to 200, one summary event above :246-261. |
| SH3 | `app/Console/Commands/SeedHritDemoData.php:169-188` (seed shifts), `:210-225` (set `shift_id` for people with none) | W | `hrms_shifts`, `tbluser.shift_id` | tenant argument | no roster. |
| SH4 | Directory D1/D2 (`shift_id` in `WRITABLE` :128, rule :1648, tenant check :1682-1695) | W | `shift_id` independent of the roster | token | The Edit form posts both `shift_id` and `schedule` as two separate facts (g2gv0 `personal-info-tab.tsx:91,138,218`); **no server or client code copies a shift's hours into the roster** (grep: `start_time`/`end_time` of `hrms_shifts` are read only for display at Directory :450, :1571-1572 and in ShiftController). [source] |
| SH5 | Legacy L1/L2 and import I1 | W | `shift_id` as a raw column | see above | no check that the shift belongs to the tenant (no `checkReferences` on these paths). [source] |
| SR1 | `ShiftController.php:36-74` `index` (+ head-counts :57-63), `find` :327-341, `destroy` count :162-166 | R | `hrms_shifts`, count of `tbluser.shift_id` | token | Route `GET api/shifts` any token (`routes/api.php:1858`). |
| SR2 | `EmployeeDirectoryController.php:75,177-188` (list join + `shift_name`), `:444-450` (reference-data active shifts), `:1554-1572` (`shift_name`, `shift_start`, `shift_end`) | R | `shift_id`, `hrms_shifts` | `sh.sub_institute_id = tenant` in every join | |
| SR3 | `config/fields.php:191-217` (entity `hrms_shifts`, guard on `POST api/shifts`, `POST api/shifts/assign`, `PUT api/shifts/{id}`) read by the custom-field guard | R | record lookup in `hrms_shifts` | org column `sub_institute_id` | [inferred] mechanism; the config is [source]. `DELETE api/shifts/{id}` is not guarded. |
| SR4 | `app/Domain/Onboarding/Catalogue/Journeys/Hrms.php:88` (`Proof::rows('hrms_shifts',1)`), `config/platform_services.php:659`, `app/Domain/Audit/Routes/Hrms.php:25` (label lookup) | R | row counts / names | per catalogue | |

**shift_id and roster are never written together by one writer, and no code reconciles them.** Roster without shift_id: P1, Q1, L1-L3 (when only hours are posted). shift_id without roster: SH2, SH3, and D1/D2 when `schedule` is absent. [source] Agent A's data check of how often they disagree: `A-shift-id-vs-roster-consistency.csv` [A].

## 4. Schedule tables

| Table | Writers | Readers |
|---|---|---|
| `hrms_department_schedules` | P2 `store` :209-223 | `DepartmentScheduleController::index` :102-105, `previewOrApply` :321-326; `EmployeeScheduleRequestController::departmentTemplate` :650-657 |
| `hrms_employee_schedule_requests` | Q2 (`store` insert :253, cancel-previous :241; `destroy` :323; `decision` :491,:552) | `index` :370-409, `decision` :450-454, `pendingFor` :680-691, `historyFor` :699-710 |
| `hrms_employee_schedule_request_days` | Q2 `store` :274 | `decision` :486-488, `daysFor` :732-737 |
| `hrms_employee_roster_provenance` | `app/Services/Attendance/RosterProvenance.php:76-107` `record` (callers: Directory :1885, department apply :561, request approval :571) | same file `forUsers` :127-130 (caller: department apply :375), `forUser` :153 |
| `hrms_in_out_times` | **none** | **none** (only a migration, two unused models, three unused `use` lines, and a code comment in g2gv0 `office-hours.tsx:50`) |
| `hrms_weekdays` (organisation weekly off) | `HolidayApiController.php:292-305`, `leave/HolidayController.php:311-336` | `LeaveDayCounter.php:181`, `WorkforceTrendService.php:126`, `HritSources.php:77`, `HolidayApiController.php:240` - **not read by payroll or by any attendance screen** |

## 5. WRITERS of `hrms_attendances` (punch, correction, regularisation)

| # | Where | R/W | Subject | Tenant guard | Notes |
|---|---|---|---|---|---|
| A1 | `AttendanceTrackingApiController.php:659-728` `punchIn` (route `POST api/attendance/punch-in`, `routes/api.php:1213`) | W | the caller only (`punchSubject` :45-58) | token context | refuses to re-punch a closed day `closedDayRefusal` :628-648. Reads the roster not at all. |
| A2 | `:733-839` `punchOut` | W | caller | token | same refusal :776, :807 |
| A3 | `HrmsController.php:762-882` `hrmsAttendanceInTimeStore` (route `POST hrms-attendance-in-time/store`, `routes/hrms.php:155`, any logged-in user) | W | forced to the caller :821-841 | tenant from session/token :791, row lookup scoped :848-851 | **no closed-day refusal**: an existing row gets its punch-in rewritten :861-864. |
| A4 | `:884-1025` `hrmsAttendanceOutTimeStore` | W | forced to caller | scoped :958-961 | **no closed-day refusal**: the `else` branch overwrites a closed day's punch-out with "now" :994-1015 (the API version refuses). |
| A5 | `:307-420` `hrmsInTimeStore` (route `POST hrms-in-time/store`, `routes/hrms.php:162`, gate `hrit.role:admin,hr,executive,auditor` :158) | W | `user_id` taken from the request in API mode :357 | tenant from token :356 but **the `user_id` is not checked against the tenant**; the duplicate check :394 has no tenant | executive and auditor roles can reach this writer. [source] |
| A6 | `:422-562` `hrmsOutTimeStore` | W | `user_id` from request :471 | as A5 | |
| A7 | `:2773-2988` `updateUserAttendance` (route `POST hrms/update_user_att`, `routes/hrms.php:286`, no role gate in that group) | W | `empId` from the request body | update branch filters only `(day, user_id)` :2890-2903, **no tenant**; insert in the update branch **omits `sub_institute_id`** :2904-2910; add branch has it :2959-2961 | cross-tenant writer; documented in `AttendanceAdminController.php:23-29`. The delete branch calls an empty `destroy()` stub :2739. |
| A8 | `app/Services/Attendance/AttendanceCorrector.php:57-166` `apply` (update :141, insert :154) | W | any employee | `where sub_institute_id` :63; callers check tenant | Callers: `AttendanceAdminController::correct` :146-161 (`profile:admin,hr`, second gate :131-144) and `AttendanceRegularisationApiController::applyCorrection` :574-592 (decision paths :343-356, :370-383). Both also write `hrms_attendance_edits` (:174, :579) and event `attendance.corrected` (:195-237; EventCatalogue :337). Forces `status = 1` :112. |
| A9 | `app/Console/Commands/GroupDemoSeedCommand.php:259` | W | demo | tenant arg | |
| A10 | `AttendanceRegularisationApiController.php:192,203` (store request), `:344,:371` (decision), `:445` (withdraw) | W `hrms_attendance_regularisations` | caller | token | audit routes `attendance.regularisation_requested/withdrawn`, event `attendance.regularisation.decided`. |
| A11 | `HrmsController.php:1350-1665` `generalSettingStore` (`sat_late_day` :1389,:1642-1655; `half_days_allowed` :1400,:1444-1465) | W `general_data` | tenant | session/token | the **only** place the Saturday-late deduction size and the half-day allowance are set. Readers: `PayrollController.php:4157-4166`, `leave/ApplyLeaveController.php:85`. |

## 6. READERS of the 21 roster columns

| # | Where | R | Columns | Tenant guard | Decision it feeds |
|---|---|---|---|---|---|
| RR1 | `Api/HRITDashboard/AttendanceApiController.php:71` (select), `:114-120` | R | `monday_in_date` only (join with `hrms_attendances`) | `apiTenantId` :37 | **late %** on the legacy weekly chart (Monday column for every weekday) |
| RR2 | same file `:343-351` select, `:445-521` loop (`employeeMonthlyReport`, route `GET /api/employee-attendance-monthly-report`, `routes/api.php:1110`) | R | 7 flags + 7 `_in_date` (no `_out_date`) | token, row `status=1` :350, HR-or-self :327-336 | **Monthly Attendance Report** per-day status and `is_late` |
| RR3 | `Api/Attendance/AttendanceDashboardApiController.php:67`, `:159-167` | R | `monday_in_date` only | token context | **late %** on the live weekly chart (`GET /api/attendance/weekly-summary`) |
| RR4 | `AttendanceTrackingApiController.php:205-215`, `:254-272`, `:933-953` (`myAttendance`, `punchStatus`) | R | flags + `<day>_in_date` | token context + readSubject tenant check :121-125 | **Attendance Tracking** calendar status (present/late/absent) |
| RR5 | same `:382-395`, `:418-455` (`rosterForDay`), `:512-526` (alerts) | R | flag, `_in_date`, `_out_date` | token | expected shift window and "late arrivals this month" |
| RR6 | `AttendanceAdminController.php:385-398`, `:437-503` (`grid`, route `GET api/attendance/admin/grid`) | R | all 21 | `where u.sub_institute_id` :349, role gate :314 | **HR grid** cell status and `shift_in/shift_out` |
| RR7 | `DepartmentScheduleController.php:340-353`, `:396-402` | R | flag + times of the weekdays asked | tenant :349 | diff for preview/apply |
| RR8 | `EmployeeScheduleRequestController.php:109-118` (`mine`), `:222-225,:274-285` (before-image), `:631-647` (`weekFromEmployee`) | R | all 21 | tenant :111,:224 | My Office Hours "current week", `has_schedule` |
| RR9 | `EmployeeDirectoryController.php:1553-1592` `findForTenant` (used by `show` :478 and `update` :619) | R | all 21 + `shift_id` | `u.sub_institute_id` :1559 | drawer; **`GET api/employees-management/{id}` has no `profile:` gate (`routes/api.php:2034`), only `api.token`** [source] |
| RR10 | `:1934-1958` `defaultSchedule` (inside `referenceData` :465; route `GET .../reference-data`, any token) | R | flag + times, grouped per weekday | tenant :1940 | the Add form's default week (most common hours) |
| RR11 | `tbluserController.php:883-1081` `edit` (route `GET user/add_user/{id}/edit`) | R | `$editRow->toArray()` (all columns) or `API_DETAIL_COLUMNS` :88-101 incl. all 21 | row filter `where sub_institute_id` at :913-915 (edit) but **in API mode the tenant is `$request->input('sub_institute_id')` :901**, not the token | the Edit drawer's source of roster values; middleware `auth,session,menu` does not bind tenant to token [unverified] |
| RR12 | `:1721-1820` `show` | R | same subset :1820 | tenant from request input in API mode :1739 | |
| RR13 | `HrmsController.php:1166-1174` `hrmsAttendanceReport` (`u.*`), computes `$user_in_set_time` :1219-1223 and **never uses it** | R | all (via `u.*`) | session / `apiTenantId` | no decision (dead) |
| RR14 | `:1716-1860` `earlyGoingHrmsAttendanceReport` (relation `getUser`) | R | flags + `<day>_out_date` | `->where('hrms_attendances.sub_institute_id',...)` :1781 | **Early Going report** |
| RR15 | `:1877-2053` `departmentAttendanceReportCreate`, loop :1974-1993 | R | `<day>_in_date` via one query **per punch** :1978 | `$sub_institute_id` | **Department Attendance report** late count |
| RR16 | `:2226-2464` `multipleAttendanceReportCreate`, select :2337, loop :2395-2404 | R | all 21 | tenant | multi-employee report `is_late` |
| RR17 | `:2536-2669` `DaywiseAttendanceportCreate` :2610-2613 | R | `<day>_in_date/_out_date` | tenant | Daywise A/P/LT/HD/ED (function is broken, see section 7) |
| RR18 | `Payroll/PayrollController.php:4252-4257` `getSaturdayLateCount` | R | `saturday_in_date` | join on `u.sub_institute_id = a.sub_institute_id` :4246-4247 (no tenant argument) | **2nd-Saturday lateness, subtracted from payable days** (:4163-4188). The only roster column payroll reads. [source] |
| RR19 | `lms/lmsActivityStreamController.php:581` `getHrmsPunchInOut` (string-built `u.{$getDay}_in_date`) | R | one weekday's in/out | `where u.sub_institute_id` | LMS "upcoming" punch window |

## 6b. READERS of the talent offer's hours

| # | Where | Notes |
|---|---|---|
| R-OFFER | `talent_offers.punchintime/punchouttime`: written H3; **no server reader**. `OfferLetterRenderer`, `OfferLetterMarkup`, `offer_letter2.blade.php`, `OfferAcceptanceService`, `EmployeeFactory` do not contain `punch`. g2gv0 only echoes the field inside the offer form: `components/domain/talent/recruitment/recruitment-action-drawer.tsx:360-361,498-502`. | [source] |

## 7. READERS that decide late / half-day / absent (the rules)

### 7a. Arrival-lateness rule bodies (9 distinct)

| Rule | Where | Compare | Grace | No roster -> | Notes |
|---|---|---|---|---|---|
| **L-1 Monday column, 2 copies** | `AttendanceApiController.php:114-120`; `AttendanceDashboardApiController.php:159-167` | `H:i:s` text of punch `>` `monday_in_date` for **every** weekday | none | not late | legacy counts rows; new one counts distinct people per bucket |
| **L-2 Monthly report** | `AttendanceApiController.php:509-513` | punch `H:i:s` `>` `<day>_in_date`, only when both punches exist | none | not late | `shift_time` falsy -> not late |
| **L-3 Tracking calendar** | `AttendanceTrackingApiController.php:933-953` | full date-time `>` day + roster start | none | `present` | also counts days with a punch-in and no punch-out |
| **L-4 Tracking alerts** | `:512-526` | `H:i` (minute) `>` `expected_in`; needs **both** in and out columns | none | skipped | a 09:00:30 punch is late in L-3, not late here |
| **L-5 Department report** | `HrmsController.php:1972-1993` | Carbon time-of-day `>` `<day>_in_date`, `!= 0` | none | skipped | one query per punch |
| **L-6 Multi-employee report** | `:2395-2404` | `$punchin_time > $user_day_in` where `$user_day_in` is the **column name string** (`'monday_in_date'`), not its value | n/a | n/a | **broken**: text compare against a column name; true only when the punch time is the literal string `'null'` on a Monday. [source] |
| **L-7 Daywise report** | `:2610-2633` | `$userPunchIn < $attPunchIn`, formatted with `'H:i:S'` (capital S is the English ordinal suffix, a typo) | none | n/a | **broken/dead**: `$from_date`, `$to_date`, `$getUsers`, `$employee_id` are used but never defined (the front half of the function is missing, :2566-2570) |
| **L-8 Payroll Saturday** | `PayrollController.php:4242-4261`, deduction :4157-4188 | `TIME(punchin) > TIME(saturday_in_date)` on the 2nd Saturday only (`WEEK()` arithmetic :4252-4256) | none | not counted | × `general_data.sat_late_day`, subtracted from payable days. **Pay-affecting.** |
| **L-9 Front-end `isLate`** | g2gv0 `components/domain/hrms/hrit/attendance-management/shared/attendance-day-status.ts:243-248` | server `is_late` if boolean, else `in - shift_in > graceMinutes` (default 0; no caller passes the shift's own grace) | param, never fed | `null` | used by the HR grid tile and totals (`totalsFor` :362-387) |

Early-going rules (2): `HrmsController.php:1804-1848` (only evaluated when the day's flag `== 0`, which excludes anyone rostered to work that day; Thursday sets `expected_time` from Saturday :1826) and Daywise `ED` :2635 (dead function).

**Declared but unused:** `hrms_shifts.grace_minutes`, `break_minutes`, `is_overnight` are validated, stored, shown (`shift-master.tsx`) and read by **no** server lateness code (grep of `app routes config`: only ShiftController, SeedHritDemoData and Audit catalogue). [source]

### 7b. Absence / working-day rule bodies (9 distinct)

| Rule | Where | Week-off source | Holidays | Leave |
|---|---|---|---|---|
| **A-1 Monthly report** | `AttendanceApiController.php:452-455,467-477` | per-person flag; **`isset(flag)` is true for 0, so flag 0 = weekend** (NULL would mean working) | `hrms_holidays` of the tenant, **not department-filtered** :417-434 | yes |
| **A-2 Tracking** | `AttendanceTrackingApiController.php:254-285` | any flag truthy -> roster; else **Mon-Sat worked** | department-aware :893-908 | yes; absent only for elapsed days |
| **A-3 HR grid** | `AttendanceAdminController.php:453-485` | `(int)flag === 1`; none -> `unset` | **ignored** | **ignored** (a leave day shows `absent` for a rostered person) |
| **A-4 Legacy Department report** | `HrmsController.php:1998-2038` | **Sundays only** | counted in workingDays only | counted separately |
| **A-5 Legacy MyAttendance** | `:716-719` | none (absent = day-of-month − rows) | none | none |
| **A-6 Payroll payable days** | `PayrollController.php:3917-4014`, :4188 | **Sundays only**, per-day row COUNT | `FIND_IN_SET(dept, department)` :3936 | statuses per `LeaveCountingPolicy` |
| **A-7 Payroll monthly report** | `PayrollController.php:2493-2510` | none: any calendar day with no row/leave/holiday is absent (Sundays included) | `department in (...)` :2475 | yes |
| **A-8 Workforce trend** | `WorkforceTrendService.php:119-190` | org `hrms_weekdays` pattern with half-day weights | weighted | yes |
| **A-9 Dashboards** | `AttendanceApiController.php:122-123`, `AttendanceDashboardApiController.php:175-176`, `WorkforceMetricsService.php:108-158` | none: absent = people − people with both punches | none | none |

Not counted: `LeaveDayCounter` (leave day counting from `hrms_weekdays`), `AttendanceHealthDetector` (missing punch-out and duplicate rows), client row classification at g2gv0 `attendance-reports/page.tsx:736` (`absent > present ? absent : late > 0 ? late : present`, derived from server counts).

## 8. READERS of `hrms_attendances` (other than the rules above)

| Group | Where |
|---|---|
| Today / self | `HrmsController.php:274` (`hrmsInOutTime`, also a stray `print_r` :297), `:635-709` `hrmsAttendance` (API mode takes `user_id` from the request :614, so any employee can read any colleague of the tenant on this open route [source]); `AttendanceTrackingApiController.php:220-247,:396-401,:469-475` |
| HR | `AttendanceAdminController.php:408-414` grid; `AttendanceRegularisationApiController.php:159-164`; `AttendanceCorrector.php:61` |
| Reports | `AttendanceApiController.php:57,:228,:358`; `AttendanceDashboardApiController.php:50,:281`; `HrmsController.php:1166,:1781,:1920,:1970,:2322,:2614` |
| Payroll | `PayrollController.php:2464,:3989,:4244` |
| Dashboards | `WorkforceMetricsService.php:112,:135`; `WorkforceTrendService.php:200` |
| LMS | `SkillDevelopmentController.php:909` (streak) |
| Intelligence / AI | `AttendanceHealthDetector.php:64-165`; `ModuleDataSourceCatalog.php:999`; `HritSources.php:153`; `DashboardSources.php:201`; `Domain/Onboarding/Catalogue/Journeys/Hrms.php:145` |

## 9. g2gv0 (front end)

Writers (calls that change roster, shift or attendance):

| Where | Calls | Sends |
|---|---|---|
| `components/domain/organization/employee-directory-parts/add-employee-sheet.tsx:237` | `POST /employees-management` | `schedule` (7 entries from `default_schedule` or `emptySchedule()`), `shift_id` |
| `components/domain/organization/edit-employee/personal-info-tab.tsx:218` via `employee-directory-sheets.tsx:567` | `PUT /employees-management/{id}` | **always** `schedule` + `shift_id` + the rest |
| `employee-directory-parts/bulk-actions-bar.tsx:110` | `POST /shifts/assign` | `{shift_id, employee_ids}` |
| `components/domain/organization/shift-master.tsx:166-167,183` | `POST/PUT/DELETE /shifts` | shift fields |
| `hooks/use-my-office-hours.ts:105`, `components/.../my-office-hours/page.tsx:157-165` | `POST /attendance/office-hours-requests` | only changed weekdays |
| `hooks/use-office-hours-requests.ts:82` | `POST .../{id}/decision` | status, comment |
| `hooks/use-department-schedules.ts:91,131,155` | `POST /attendance/admin/schedules`, `/preview`, `/apply` | week; weekdays |
| `hooks/use-attendance-admin.ts:316,356` | `POST /attendance/admin/corrections` | `user_id, day, in_time, out_time, reason` |
| `hooks/use-attendance.ts:290-292` | punch in/out | `employee, indate, intime, work_mode` |
| `components/domain/talent/recruitment/recruitment-action-drawer.tsx:360-361` | `POST` talent offer | `punchintime`, `punchouttime` |
| `services/organization/employee-profile-service.ts:44` | `POST /user/add_user/{id}` | a route that answers 405 (a comment in `employee-directory-sheets.tsx:557-563` says so) - dead |

Readers: `hooks/use-attendance.ts:163-164` (my-attendance, self-summary), `hooks/use-monthly-attendance.ts:146`, `attendance-reports/page.tsx:594-615` (kpi, weekly-summary, legacy department report, legacy early-going report), `hooks/use-attendance-admin.ts:135` (grid), `hooks/use-my-office-hours.ts:64`, `hooks/use-department-schedules.ts:61`, `employee-directory.tsx:111` and `employee-directory-sheets.tsx:772-778` (shift label), `add-employee-sheet.tsx:157`.

## 10. Flags (the list the brief asked for)

1. **Writers that do not stamp `RosterProvenance`:** legacy `saveData` and `updateData` (L1, L2, L3), `UserImportController` (I1), generic `ImportController` (I2), `TblUserSeeder` (S0). Directory store skips the stamp when `schedule` is not posted. `RosterProvenance::IMPORT` exists and has no caller. [source]
2. **`shift_id` written without the roster:** `ShiftController::assign`, `SeedHritDemoData::assignShifts`, Directory when only `shift_id` is posted, legacy forms, CSV import. **Roster written without `shift_id`:** department apply, request approval. No writer writes both consistently, and nothing copies a shift's hours into the 14 time columns. [source]
3. **Readers with their own lateness rule:** 9 distinct arrival rules (7a), 2 early-going rules, 9 absence rules (7b). Two of the arrival rules (L-6, L-7) are broken and one early-going rule is inverted (flag `== 0`).
4. **Tenant-guard gaps (writers):** `HrmsController::updateUserAttendance` update by `(day, user_id)` with no tenant and an insert with no `sub_institute_id` (A7); `hrmsInTimeStore`/`hrmsOutTimeStore` take `user_id` from the request without a tenant check on the user (A5, A6); legacy `edit()`/`show()` take the tenant from request input in API mode (RR11, RR12) [unverified whether any middleware overrides it].
5. **Role-guard gap (reader):** `GET api/employees-management/{id}` and `/reference-data` need only a token, so any employee can read a colleague's 21 columns and shift. [source] A comment in `EmployeeScheduleRequestController.php:91-95` and in g2gv0 `services/hrms/index.ts:966-967` says the opposite.
6. **Audit gap:** a roster or `shift_id` change made through the Directory (D2) or the legacy form (L2) produces no field-level audit; `employee.updated` has no such fields. `attendance.office_hours.requested/decided` are written to `g2g_event` but have no entry in the audit catalogue or `EventCatalogue` (stored regardless, `EventRecorder.php:35-75`; whether the audit UI shows them is [unverified]).
7. **Not tested:** the Saturday-late deduction, every roster writer, every roster reader, `RosterProvenance`. [source]
