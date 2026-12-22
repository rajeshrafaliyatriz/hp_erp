# 01-CONTRACT: the one interface the three tracks build against (22 Dec 2026)

Track A = backend (hp_erp app code, migrations, config). Track B = frontend (g2gv0). Track C = tests + parity (hp_erp `tests/`, `_evidence/parity/`). Nobody edits another track's files. If the contract is wrong, STOP and tell the lead; do not improvise a different shape.
Evidence behind every decision is in `00-PROGRESS.md` section 4a and `_evidence/stage0/` (A-, B-, C-, D- files).

## 0. Decisions that shape everything (all recorded in 00-PROGRESS.md section 5)

- **D1 One writer.** `App\Services\Attendance\RosterWriter` is the ONLY code that writes the 21 `tbluser` roster columns and `tbluser.shift_id` from now on. Every path calls it (hire, Directory add/edit, shift assign, department apply, request approval). The two legacy bulk writers (Blade `tbluserController`, CSV `UserImportController`, generic `ImportController`) keep their own write (behaviour must not change) and then call `RosterWriter::reconcileFromColumns()` so history and provenance exist.
- **D2 Pay-neutral.** Payroll reads only `tbluser.status`, `department_id`, `saturday_in_date` and `hrms_attendances` (B-payroll-baseline). RULES: (a) NO code in `app/Http/Controllers/Payroll/**` or `LeaveDayCounter` / `LeaveCountingPolicy` changes; (b) no migration or backfill rewrites any existing person's roster columns or `hrms_attendances` rows; (c) the 21 columns stay populated with the same meaning (`NULL` and `00:00:00` both mean "no time"; a non-working day is written as flag 0 + NULL times, exactly like `EmployeeDirectoryController::scheduleColumns`). T1 diffs payroll output byte-for-byte against `_evidence/stage0/B-recompute-db3.csv`.
- **D3 No roster = "not set".** Three screens give three answers today (Monthly: all weekend; Tracking: Mon-Sat absent; HR grid: `unset`). The one rule: a person with all 7 flags 0 AND no assignment row has status `unset` ("Schedule not set"), never absent/late/weekend. Display only; payroll unaffected. (Refines the approved prompt's "must read exactly as today": there is no single "today".)
- **D4 A shift is a weekly pattern.** Per-weekday working flag + start + end (Saturday 09:00-14:00 must be representable; tenants 3 and 7 prove it), plus break, grace, colour, category. `hrms_shifts.start_time/end_time` stay as the headline hours (the first working weekday's times) so `/api/shifts` consumers keep working.
- **D5 Assignment is effective-dated.** `hrms_shift_assignments` keeps history with a 7-day snapshot. v1 takes effect immediately (no future-dated assignments). Existing people get NO assignment row until HR changes them; on the first change the writer first writes a BASELINE row from their current columns (`source='baseline'`, `valid_from = COALESCE(joined_date,'2000-01-01')`, `valid_to = yesterday`), then the new row.
- **D6 shift_id never silently disagrees.** The writer sets `shift_id` and the 21 columns together. Legacy disagreement (6 of 11 people on db3/dev) is SHOWN as `drift` and fixed only by an explicit HR choice ("use shift hours" or "keep these hours as custom"), never auto-fixed.
- **D7 One status function** (`AttendanceDayStatus`, pure). Replaces the 9 lateness rules in the readers listed in section 5. Grace and the working-week are OFF-by-default switches in `tenant_setting` (section 4). Payroll's own Saturday-late SQL is NOT touched (so grace never changes pay in v1; say so on screen and in the report).
- **D8 Compliance is data, warn only.** `config/shift_compliance.php` is generated from `_evidence/stage0/D-compliance-rules.json` (default_enabled rules only on by default). Statute precedence OSH 8h vs Shops 10h is UNSETTLED: product shows Gujarat Shops pack by default and never claims precedence; OSH pack is selectable but not default.
- **D9 One home.** Screen = HRIT Management > Attendance Management > Manage Employee Attendance (menu id 433, `access_link` unchanged) with tabs `Attendance | Shifts | Schedules | History` (query `?tab=attendance|shifts|schedules|history`). The old "Office hours" tab and its `DepartmentCard` editor are removed. My Office Hours (434) stays the employee self-service row, no-subject endpoint. Organisation > Shift Master page becomes a redirect to `?tab=shifts`; the Employee Directory drawer shows a read-only schedule summary + "Change schedule" which opens the SAME assign dialog as the Schedules tab (no second roster editor).
- **D10 Preserve (must not move):** every path/verb/gate/key in `_evidence/stage0/C-contract-seams.md` sections 1a-1g; menu ids 433/434 and every `access_link`; `config/fields.php` guards and `FieldShiftTest`; audit event names (add new, keep old); `tbluser.joined_date` readers; `general_data` keys; legacy `GET /user/add_user/{id}/edit` roster subset. `/api/shifts` responses may only ADD keys.
- **D11 db3 / MariaDB 10.1:** no JSON column type, no FKs on NEW tables, no `Schema::hasTable/hasColumn` (use `information_schema`), `week` snapshot is a TEXT holding a JSON string. Migration slot `2027_01_23_10*`. Each migration idempotent (skip if table/column exists, checked via information_schema) and has a reversal SQL file in `_evidence/reversals/`.

## 1. Tables (Track A; migration files `2027_01_23_10*`)

1. `2027_01_23_100000_add_category_to_hrms_shifts`: `hrms_shifts.category varchar(16) NULL` (`general|morning|evening|night|flexible|custom`). Default for existing rows: derive in the migration (`is_overnight=1` -> night; start < 12:00 and end <= 17:00 -> morning; start >= 12:00 -> evening; else general).
2. `2027_01_23_100100_create_hrms_shift_days`: `id, sub_institute_id bigint unsigned, shift_id bigint unsigned, weekday varchar(9)` (lowercase `monday`..`sunday`), `is_working tinyint(1) default 1, start_time time null, end_time time null, created_at, updated_at`; UNIQUE `(shift_id, weekday)`; index `(sub_institute_id)`. The same migration seeds 7 rows for every existing `hrms_shifts` row: times = the shift header; the working mask = the tenant's most common non-empty flag pattern among active people (`status=1 AND deleted_at IS NULL`), else Mon-Fri. Idempotent.
3. `2027_01_23_100200_create_hrms_shift_assignments`: `id, sub_institute_id, user_id, shift_id bigint null, kind varchar(10)` (`shift|custom|baseline`), `week text` (JSON string: 7 objects `{weekday,is_working,in_time,out_time}` with `HH:MM` or null), `valid_from date, valid_to date null, source varchar(24), set_by bigint null, note varchar(191) null, created_at, updated_at`; index `(sub_institute_id, user_id, valid_to)`, `(sub_institute_id, shift_id)`. Current row = `valid_to IS NULL`.
4. `2027_01_23_100300_create_hrms_department_shift_defaults`: `id, sub_institute_id, department_id, shift_id, updated_by null, created_at, updated_at`; UNIQUE `(sub_institute_id, department_id)`.
5. No menu migration (tabs live under row 433). If Track A finds a rights gap, it reports it; it does not hide or delete menu rows.

## 2. PHP classes (Track A implements, Track C tests; signatures are fixed)

Namespace `App\Services\Attendance`.
**Ownership:** Track A writes `ShiftWeek` and `RosterWriter` (and everything that calls them). Track C writes `AttendanceDayStatus`, `ShiftCompliance` and `config/shift_compliance.php` (pure, no DB) AND all tests, test-first. Track A calls `ShiftCompliance::evaluate` and `AttendanceDayStatus::evaluate` through the fixed signatures below; if C's class is not on disk yet when A needs it, A codes against the signature and re-checks later (never writes its own copy). Track A adopts `AttendanceDayStatus` in the readers (section 5) LAST.

```php
final class ShiftWeek {
  public const DAYS = ['monday','tuesday','wednesday','thursday','friday','saturday','sunday'];
  /** week = list of 7: ['weekday'=>string,'is_working'=>bool,'in_time'=>?string 'HH:MM','out_time'=>?string 'HH:MM'] in DAYS order. */
  public static function normalise(array $week): array;            // sorts to DAYS order, fills missing days as off, '00:00:00'/'' -> null, 'HH:MM:SS' -> 'HH:MM', non-working => times null
  public static function fromUserRow(object|array $row): array;     // from the 21 tbluser columns; flag null => off
  public static function toUserColumns(array $week, ?array $onlyWeekdays = null): array; // ['monday'=>1|0,'monday_in_date'=>'HH:MM:SS'|null,...]; off => flag 0 + NULL times
  public static function equals(array $a, array $b): bool;          // after normalise
  public static function isOvernight(?string $in, ?string $out): bool; // out <= in (both set)
  public static function workedSpanMinutes(?string $in, ?string $out): int; // overnight-aware (adds 24h when out<=in)
  public static function headline(array $week): array;              // ['start_time'=>?,'end_time'=>?] of the first working weekday
}
```

```php
final class RosterWriter {
  // $change: ['shift_id'=>?int, 'week'=>?array (custom), 'weekdays'=>?string[] (subset to write; null = all 7),
  //           'override_employee_hours'=>bool (default false), 'note'=>?string]
  public function preview(int $tenantId, array $userIds, array $change): array;
  //   returns ['employees'=>int,'employees_touched'=>int,'total_would_change'=>int,'employees_left_alone'=>int,
  //            'employees_left_alone_list'=>[['user_id'=>int,'weekdays'=>string[]]], 'per_weekday'=>[...], 'warnings'=>[compliance...]]
  public function apply(int $tenantId, array $userIds, array $change, string $source, ?int $actorId): array;
  //   one DB transaction per user; idempotent (identical week + shift => no-op, counted as 'unchanged'); returns
  //   ['updated'=>int,'unchanged'=>int,'left_alone'=>int,'message'=>string]
  public function forHire(int $tenantId, int $userId, ?string $offerIn, ?string $offerOut, ?int $departmentId, ?int $actorId): ?array;
  //   order: (1) offer hours -> a tenant shift whose working weekdays all have exactly these times, else a custom week on the
  //   organisation's usual working days; (2) department default shift; (3) null (stays "not set"). Never invents hours.
  public function reconcileFromColumns(int $tenantId, int $userId, string $source, ?int $actorId): void;
  //   records baseline/assignment + provenance from the CURRENT columns after a legacy writer; writes no tbluser column.
  public function current(int $tenantId, int $userId): array;
  //   ['kind'=>'shift'|'custom'|'unset','shift_id'=>?int,'shift_name'=>?string,'color'=>?string,'category'=>?string,
  //    'week'=>array,'drift'=>bool,'drift_detail'=>?array,'source'=>?string,'since'=>?string]
  public function weekFor(int $tenantId, int $userId, \Carbon\CarbonInterface $date): array; // effective-dated; falls back to the columns
}
```
`RosterProvenance` gets two new constants: `SHIFT_ASSIGN = 'shift_assign'`, `HIRE = 'hire'` (keep the existing four; `IMPORT` finally gets a caller). Employee-chosen weekdays (`employee_request`) are skipped by `apply()` unless `override_employee_hours`.

```php
final class AttendanceDayStatus {
  // $ctx: ['date'=>'YYYY-MM-DD','today'=>'YYYY-MM-DD','is_holiday'=>bool,'leave'=>?string,'grace_minutes'=>int (0 unless switch on),'has_assignment'=>bool]
  // $week: ShiftWeek-normalised week; $in/$out: 'Y-m-d H:i:s' datetimes or null.
  public static function evaluate(array $week, ?string $in, ?string $out, array $ctx): array;
  //   ['status'=>'present'|'late'|'absent'|'leave'|'holiday'|'weekend'|'unset'|'upcoming'|'incomplete',
  //    'is_late'=>bool,'late_minutes'=>int,'expected_in'=>?string 'HH:MM','expected_out'=>?string 'HH:MM',
  //    'worked_minutes'=>?int,'overnight'=>bool]
}
```
Rules (one function): all 7 flags off and `has_assignment=false` -> `unset`; non-working weekday -> `weekend` (unless a punch exists: then `present`); `is_holiday` -> `holiday`; `leave` -> `leave`; date > today -> `upcoming`; working day with punch-in: late when `punch_in_time > expected_in + grace` (compared to the minute: `H:i`, never seconds), `incomplete` when no punch-out on a past day, else `present`/`late`; working day without punch: `absent` once the day is over. **Overnight:** a shift whose `out <= in` runs into the next day; a punch-in belongs to the day it STARTED, `expected_out` is on the next day, `worked_minutes` adds 24h when `out <= in`.

```php
final class ShiftCompliance {
  public static function packs(): array;                           // ['gujarat_shops'=>..., 'osh_code'=>..., 'off'=>...]
  public static function evaluate(array $week, int $breakMinutes = 0, string $pack = 'gujarat_shops'): array;
  //   list of ['rule_id'=>string,'severity'=>'warn','weekday'=>?string,'message'=>string,'citation'=>string,'source_url'=>string]
}
```
Metrics evaluated: `daily_hours` (span minus break, per working weekday), `weekly_hours` (sum), `spread_over` (span incl. breaks), `rest_interval_after` (continuous work > N h needs a break >= M min), `weekly_rest` (at least one non-working day / 24 consecutive hours), `night_work` (informational, window overlap). Overtime metrics are NOT evaluated (need actual hours). Only rules with `default_enabled=true` run in a pack unless the pack lists others. The message always names the clause (e.g. "Over 10 hours on Monday. Gujarat Shops and Establishments Act 2019 s.12 (as amended 2026).") and never states precedence.

## 3. HTTP API (Track A builds, Track B consumes). Base `/api`. Same envelope as today: `{status:1|0, message, data...}`; refusals keep `status:0` + `message` (+ `errors` on 422). Gates: `api.token`, writes `profile:admin,hr`, tenant from the token.

**3.1 Shifts (existing routes, additive).**
- `GET /api/shifts` adds per row: `category`, `days:[{weekday,is_working,in_time,out_time}]` (7), `warnings:[{rule_id,weekday,message,citation}]`, `people_count` (alias of `employee_count`). Existing keys unchanged.
- `POST /api/shifts`, `PUT /api/shifts/{id}` accept optional `days[]` (same shape) and `category`. If `days` is absent: the 7 days are built from the headline `start_time/end_time` on the tenant's usual working days. Response `data` = the shift row as in GET, plus `warnings[]`. Headline `start_time/end_time` are derived from `days` when given. `custom_fields` guard unchanged.
- `DELETE /api/shifts/{id}` unchanged (409 with people on it).
- `POST /api/shifts/assign` body `{shift_id, employee_ids[], weekdays?:string[], override_employee_hours?:bool, preview?:bool}`. `preview:true` returns `{status:1, data:{...RosterWriter::preview...}}` and writes nothing. Without `preview` it writes through `RosterWriter::apply(... source='shift_assign')` and returns the existing `{status:1,message,updated}` plus `unchanged, left_alone`. Existing callers (bulk bar) keep working.
- `POST /api/shifts/check` body `{days[], break_minutes?, pack?}` -> `{status:1,data:{warnings[]}}` (no write; for the editor's live hints).

**3.2 Schedules overview (new, read).**
- `GET /api/attendance/admin/schedule-overview?department_id=&shift_id=&search=&state=all|unset|drift|custom|pending&page=&per_page=` (admin,hr) -> `data:{employees:[{user_id,name,employee_code,department_id,department_name,kind,shift_id,shift_name,shift_color,category,week:[7],drift:bool,drift_detail:{shift_week,own_week}|null,source,since,pending_request:bool}], meta:{page,per_page,total,total_pages,counts:{all,unset,drift,custom,pending}}}`.
- `GET /api/attendance/admin/shift-people?shift_id=` is NOT needed; use the overview filter.
- `GET /api/attendance/admin/schedule-history?user_id=` -> `data:[{id,kind,shift_id,shift_name,week,valid_from,valid_to,source,set_by_name,note}]`.
- `POST /api/attendance/admin/schedule-drift/resolve` body `{user_id, choice:'use_shift'|'keep_hours'}` -> `use_shift` applies the shift's week (writer); `keep_hours` stores a `custom` assignment from the current columns and clears `shift_id`.

**3.3 Department default (new).**
- `GET /api/attendance/admin/department-defaults` -> `data:[{department_id,department_name,employee_count,shift_id|null,shift_name|null}]`; `PUT .../department-defaults` body `{department_id, shift_id|null}`. Saving a default does NOT rewrite anyone (hire uses it; "apply to people" is the assign dialog's department option). The existing `/attendance/admin/schedules*` routes stay (template week) but `apply` now goes through `RosterWriter::apply(source='department_apply')` and keeps its response shape.

**3.4 Self-service (additive).** `GET /api/attendance/my-office-hours` adds `data.shift:{id,name,color,category}|null`, `data.kind`, `data.week` (current, 7). `has_schedule` becomes true only when at least one flag is 1 (fixes the "no roster = open on all-off" lie). Request/decision routes unchanged; approval writes through the writer (`source='employee_request'`).

**3.5 Employee Directory.** `GET /api/employees-management/reference-data` adds `data.department_default_shifts:{"<department_id>":<shift_id>}` and each `data.shifts[]` adds `color, category, days`. `GET /api/employees-management/{id}` adds `data.schedule_summary` = `RosterWriter::current()` output (keeps the 21 columns). `POST/PUT /api/employees-management`: `shift_id` posted alone => the writer projects the shift's week; `schedule` posted => custom week (and clears `shift_id` unless it equals a matching shift); both absent => schedule untouched. PUT with neither never writes roster columns (fixes "Edit always posts schedule"). The tenant check on `shift_id` moves into the writer.

**3.6 Switches (read and write).** `GET/PUT /api/attendance/admin/schedule-settings` -> `{compliance_pack:'gujarat_shops'|'osh_code'|'off', grace_enabled:bool, grace_from:'YYYY-MM'|null}` stored in `tenant_setting` keys `attendance.compliance_pack`, `attendance.grace_enabled`, `attendance.grace_from` (defaults: `gujarat_shops`, off, null). `PUT` refuses `grace_from` earlier than the first day of NEXT month. Readers: `ShiftCompliance`, and the status adapter that sets `ctx.grace_minutes` (= the person's shift grace when `grace_enabled` and the date is on/after `grace_from`, else 0).

**3.7 Hire.** `OfferAcceptanceService::accept` calls `RosterWriter::forHire(...)` AFTER `EmployeeFactory::create` succeeds, inside try/catch that logs and never blocks the hire. `EmployeeDirectoryController::store` calls the writer for `shift_id`/`schedule` (and `forHire` when neither is given and a department default exists). CSV `UserImportController` and the legacy form call `reconcileFromColumns` after their own write.

## 4. Audit and events (additive)
New: `attendance.schedule_assigned` (per person up to 200 then a summary, with before/after weeks), `attendance.schedule_drift_resolved`, `attendance.shift_defaults_saved`, `attendance.schedule_settings_saved`. Keep `attendance.shift_assigned` firing on assign. Add the Directory roster fields (`shift_id`, 7 flags, 14 times) to the `employee.updated` field list so a roster change through the Directory is no longer invisible. Register `attendance.office_hours.requested/decided` in the audit catalogue.

## 5. Readers that adopt `AttendanceDayStatus` (Track A, in this priority)
1. `AttendanceDashboardApiController` + legacy `HRITDashboard/AttendanceApiController` (Monday-only bug RR1/RR3) -> per weekday via `ShiftWeek`.
2. `AttendanceApiController::employeeMonthlyReport` (RR2): send `employee.has_roster`; no-roster => `unset` days, not weekend.
3. `AttendanceTrackingApiController` (RR4/RR5): calendar + alerts (minute comparison, one rule).
4. `AttendanceAdminController::grid` (RR6): leave- and holiday-aware; adds `is_late`, `late_minutes`.
5. `HrmsController`: fix L-6 (`multipleAttendanceReportCreate` compares to a column NAME) and the early-going condition/Thursday `expected_time`; do not rewrite the rest. L-7 Daywise is dead: leave it.
Not touched: payroll (L-8/A-6/A-7), `LeaveDayCounter`, `WorkforceTrendService`. List any other disagreement you see in 00-PROGRESS section 8 instead of fixing it.

## 6. Frontend contract (Track B)
- Files under `components/domain/hrms/hrit/attendance-management/manage-employee-attendance/`: `page.tsx` becomes a tab shell (tabs per D9, deep-linkable `?tab=`), new `shifts-tab.tsx`, `shift-editor.tsx` (drawer with the 7-day week grid, break, grace, category chips, colour from tokens, live compliance hints from `POST /shifts/check`), `schedules-tab.tsx` (overview table, filters `state`, bulk select, requests inbox as a segment, department defaults panel), `assign-schedule-dialog.tsx` (shared: shift picker, weekdays, preview counts, "override employee-set days" toggle, compliance warnings, apply), `week-strip.tsx` (compact 7-cell strip, colour = shift colour, off days muted, overnight marked). Delete `office-hours.tsx`'s `DepartmentCard` editor after its useful parts (preview/apply protection, employee-set skip) live in the dialog; keep `office-hours-proposals.tsx` as the requests segment.
- Services/hooks: extend `services/organization/shifts.ts` (types + `check`, `assign` with `preview`), new `services/hrms/schedules.ts` + `hooks/use-schedule-overview.ts`, `use-department-defaults.ts`, `use-schedule-settings.ts`. Types mirror section 3 exactly.
- Organisation: `components/domain/organization/shift-master.tsx` replaced by a redirect component (copy the pattern and test of `lib/platform/merged-screens-redirects.test.ts`; the `content-map-m1.ts` entry keeps its key); never set the menu row to status 0; fold in code if the sidebar must hide it.
- Directory: `edit-employee/personal-info-tab.tsx` replaces the roster editor with `ScheduleSummary` + "Change schedule" (opens the assign dialog for one person). It sends `shift_id`/`schedule` ONLY when the person actually changed them. `add-employee-sheet.tsx`: shift picker preselected from `department_default_shifts` when a department is chosen, week strip preview, custom hours behind "Custom hours".
- My Office Hours: shows the person's shift chip + week strip; remove the false "starts blank" copy; keep the request flow.
- Fix: `app/dashboard/attendance/page.tsx` role gate (use the `Role` ids that exist); replace hardcoded `amber/emerald/sky/violet/rose` classes in files you touch with semantic tokens; HR grid uses server `is_late`/`late_minutes`.
- Design: run the `impeccable` and `unslop` skills on the new screens; compact; no explanatory paragraphs (labels, empty states, chips, week strip); verify at 1440 and 390 with screenshots under `_evidence/screens/`. Never edit `components/ui/*`.
- Tests: node:test files under `lib/**` (the repo's `npm test` glob) for pure helpers (week strip model, payload builders, redirect map, no-change => no-schedule-sent).

## 7. Tests (Track C owns `tests/Unit/Attendance/**`, `tests/Feature/ShiftSchedule/**`, `_evidence/parity/**`)
Red first against the signatures in section 2. Required files: `ShiftWeekTest` (NULL vs 00:00:00, off-day columns, Saturday half-day, overnight span), `AttendanceDayStatusTest` (table-driven: 22:00-06:00, 23:59, 00:00, grace on/off, unset, holiday/leave precedence, minute comparison 09:00:30), `ShiftComplianceTest` (fixtures hand-computed from `D-statute-limits.md` quotes; never asserts precedence), `RosterWriterTest` (idempotent, employee-set skip, override, baseline row on first change, hire resolution order, reconcile writes no column), `ShiftApiTest` (additive shapes, 409 delete, preview writes nothing, tenant isolation), `HireIntegrationTest` (offer hours -> shift/custom, department default, nothing -> unset, writer failure never blocks the hire). T1 harness in `_evidence/parity/`: re-runs the B recompute for the frozen tenant-months and diffs against `B-recompute-db3.csv`/`dev.csv`, and also asserts input checksums of `saturday_in_date` and `hrms_attendances` rows are unchanged (B-inputs-*.csv); mutation: flip one payroll-read column and see it fail.

## 8. Ground rules for every track (from the owner's memory notes)
You may NOT start other agents. Disjoint files only. Scratch prefix `ss_`. Run DB-touching probes one at a time. No git commits, no push, no branch changes (the lead commits through a private index). Files other sessions have uncommitted edits in (hp_erp: `routes/api.php`, `bootstrap/app.php`, `TenantProvisioner.php`, `SchoolSetupController.php`, `TalentOfferController.php`, `tblmenumasterG2gController.php`, `docs/agentic-crm/DB-CHANGELOG.md`; g2gv0: `hooks/content-map-m5.ts`, `packages/platform-services-core/src/registry.ts`, `lib/platform/icons.tsx`, launcher files): change them by the smallest possible hunk, with `Edit` on the exact lines, and list every such hunk in your report so the lead can commit it alone. Dev DB (202.47.117.220) is writable today; use sentinel org ids 99901-99904 for any test data and delete it when done; never touch db3 (the lead does the rollout). Ports: API 8090, front end 3090 (check free first). Tag claims verified/source/inferred/unverified. Write a status block at the end of your report: done / not done / blocked, files changed, tests run with real output.
