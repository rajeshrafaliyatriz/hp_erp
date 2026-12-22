# Stage 0, agent A: schema and data distributions on both hosts (read-only)

Run 2026-12-22 ~10:48 IST. Hosts: `dev` = 202.47.117.220 (MariaDB 10.11.9-log), `db3` = connection `live` = 128.199.17.97 (MariaDB 10.1.48). Same database name `hp_erp` on both.
Method: a PHP-CLI PDO script, credentials parsed from `.env` at runtime, session set to `SET SESSION TRANSACTION READ ONLY`, and a wrapper that refuses any statement not starting with SELECT/SHOW/EXPLAIN. No writes, no DDL, no artisan. No names, emails or phone numbers were selected; only ids and counts.
Tags: [verified] = I ran the query; [source] = read in the repo; [inferred] = my reading.

## 0. Host health [verified]
`select id,user,time,state from information_schema.processlist where command<>'Sleep'`
- dev: 5 non-sleeping threads (my own; four from another login in states Creating sort index / Sending data / Writing to net / Commit; max `time` 6 s). **Nothing in "Waiting for someone to free space".** The dev write-block is not present right now.
- db3: 2 threads (mine). Healthy. Neither host was slow.

## 1. Tables, existence, schema diff

All 14 requested tables exist on BOTH hosts [verified]: hrms_shifts, hrms_attendances, hrms_attendance_regularisations, hrms_attendance_edits, hrms_weekdays, hrms_holidays, hrms_department_schedules, hrms_employee_schedule_requests, hrms_employee_schedule_request_days, hrms_employee_roster_provenance, hrms_in_out_times, general_data, tenant_setting, tbluser. (Outside the list: `hrms_leave_encashment` exists on dev only, not on db3 [verified from the table-name scan; belongs to Master Setup, not this effort].)

SHOW CREATE TABLE files: `A-create-<dev|db3>-<table>.sql` (28 files).
Compact tbluser column table (both hosts): `A-tbluser-compact-columns.csv`.

### Dev vs db3 diff ("a migration is not a schema")
Query: `information_schema.columns` (column_type, is_nullable, column_default, extra, collation), `information_schema.statistics`, `information_schema.key_column_usage`, `information_schema.tables` for the 14 tables, compared host against host. Files: `A-columns-diff-dev-vs-db3.csv`, `A-indexes-diff-dev-vs-db3.csv`, `A-foreign-keys-dev-vs-db3.csv`.
- **Columns: 0 differences** over 14 tables (type, nullability, default, extra, collation all equal) [verified]. A first raw diff showed hundreds of "differences"; they were only 10.11 printing a nullable column's default as the literal string `NULL` and quoting literal defaults (`'office'`) where 10.1 prints empty/unquoted. After normalising, none remain. Do not take a raw `column_default` diff as evidence.
- **Indexes: 0 differences. Engines/collations: all InnoDB / utf8mb4_unicode_ci on both** [verified].
- **Foreign keys: 3 differences, all on `tbluser`, present on db3 only**: `tbluser_jobtitle_id_foreign` (-> s_user_jobrole), `tbluser_sub_institute_id_foreign` (-> school_setup), `tbluser_user_profile_id_foreign` (-> tbluserprofilemaster) [verified]. Consequence: on db3 a `tbluser` row with a tenant id that has no `school_setup` row, or a profile id that does not exist, is rejected; on dev it is accepted. Sentinel/test tenants (99xxx) therefore only insert on db3 if a `school_setup` row exists. [inferred from FK + the 99xxx tenants that exist only on dev]
- **FKs do exist on db3 (MariaDB 10.1.48)**: the hrms_* tables carry FKs to tbluser and school_setup on both hosts (27 FK rows total) [verified]. The progress file's "no FKs" is wrong for the legacy tables; it is only true that new migrations should not add any.
- `tbluser` has 102 columns on both hosts, identical [verified].

### `hrms_weekdays` tenant column [verified + source]
- The create-migration `database/migrations/2025_09_11_053346_hrms_weekdays.php` has NO `sub_institute_id` [source]. No other repo migration adds it (grep of `database/` finds only that file) [source].
- Both hosts DO have `hrms_weekdays.sub_institute_id bigint unsigned NULL` with FK `hrms_weekdays_sub_institute_id` -> school_setup [verified]. So the column was added outside the repo's migrations. The code that filters on it (LeaveDayCounter, HolidayController) is consistent with the live schema, not with the migration. A fresh DB built from migrations would break it.

## 2. Row counts (COUNT(*), not TABLE_ROWS) [verified]
Files: `A-rowcounts-total.csv`, `A-rowcounts-per-tenant.csv` (every table with a tenant column, both hosts).

| table | dev | db3 | tenant column? |
|---|---|---|---|
| hrms_shifts | 8 | 8 | yes (all tenant 6) |
| hrms_attendances | 4334 | 4368 | yes |
| hrms_attendance_regularisations | 5 | 6 | yes (t6) |
| hrms_attendance_edits | 42 | 64 | yes (t6) |
| hrms_weekdays | 21 | 21 | yes (t1, t3, t6 x7) |
| hrms_holidays | 28 (1 soft-deleted) | 28 (1) | yes (t3:4, t6:10, t7:14) |
| hrms_department_schedules | 0 | 0 | yes |
| hrms_employee_schedule_requests | 0 | 1 (pending, t6) | yes |
| hrms_employee_schedule_request_days | 0 | 1 | NO tenant column (child of requests) |
| hrms_employee_roster_provenance | 105 | 98 | yes (dev t6:63 t15:14 t19:21 t99501:7; db3 t6:63 t15:35) |
| hrms_in_out_times | 0 | 0 | yes |
| general_data | **0** | **0** | yes |
| tenant_setting | 0 | 1 (t6, key `comm.mode`) | yes |
| tbluser | 544 | 591 | yes |

Also: `hrms_attendance_edits` has no `deleted_at`; `hrms_attendance_regularisations` 5 approved + 1 pending (db3; dev 4 approved + 1 pending); db3 edits: 63 source `admin`, 1 source `regularisation`; dev 42 all `admin`. Provenance source is 100% `hr_directory`, all 7 weekdays per user (so one user = 7 rows) [verified].
Dev and db3 hold DIFFERENT user populations (dev has 99xxx sentinel tenants, db3 has tenants 17-27 with real-looking counts, e.g. t17 80 users on db3 vs 1 on dev; t15 19 users on dev vs 1 on db3) [verified]. Do not assume dev mirrors db3 for tbluser-driven checks.

## 3. tbluser roster, per tenant
Files: `A-tbluser-status-distribution.csv`, `A-tbluser-per-tenant-roster-summary.csv`, `A-tbluser-roster-fingerprints-top12.csv` (top 12 fingerprints per tenant + a `distinct_total` row; fingerprint = 7 flags then mon_in|mon_out|...|sun_in|sun_out, `N` = NULL).

`status` values [verified]: only 0 and 1. dev 0:17 1:527; db3 0:16 1:575. No NULL, no other value.
**Trap [verified]: `deleted_at IS NOT NULL` is 103 users on both hosts, 102 of them have `status=1`.** All are tenant 7 (196 users with status=1 but only 94 not soft-deleted). Any "active" count that uses only `status=1` overstates tenant 7 by 102.

Roster flag patterns across all users with status=1 and deleted_at NULL [verified]:
- db3: `0000000` = 197, `1111110` (Mon-Sat) = 146, `1111100` (Mon-Fri) = 130.
- dev: `0000000` = 150, `1111110` = 144, `1111100` = 131.
- **Only three patterns exist. Nobody works Sunday; nobody has a custom week (no `1011100`, no Sun/Wed-off).** A week-pattern table needs to model just these three on day one, but must allow more.
- No NULL in monday/saturday/sunday flags (checked monday, saturday, sunday) [verified].

Per tenant on db3, status=1 users (full table in the CSV; columns active / active_not_deleted / has_roster / shift_id not null / Saturday in-out differs from Monday's):
- t3: 108 / 108 / 108 / 0 / **103** (52 Mon-Fri users store `00:00:00`/`00:00:00` for Sat and Sun; 48 work Saturday with a different time, usually 09:00-14:00 vs 09:00-18:00). 9 distinct fingerprints.
- t7: 196 / **94** / 196 / 0 / 100. 93 users have Mon-Sat flags and **all 14 times NULL**; 53+47 have 09:00-18:00 with Sat 09:00-14:00; 4 distinct fingerprints.
- t6: 21 users total, 11 active / 11 / 11 / **11** / 6. 8 distinct fingerprints (every active user is nearly unique: 09:35-18:00, 10:30-19:30, 10:00-06:00 ...). The ONLY tenant with `shift_id` set (see section 4).
- t2: 44 / 44 / 44 / 0 / 1; 42 users flags Mon-Fri with NULL times. t13: 7 active, 6 have roster flags. t18: 23 users, 2 with roster (differs). t1: 5 active, 3 roster. t4, t5: 2 each with roster flags. t17 (80 users), t19-t27: no roster flags at all (0000000).
- "has roster" = any of 7 flags = 1. Several tenants (t2, t7) have flags but NO times: lateness for them cannot come from the roster times. [inferred; check payroll code in Stage C]

Note: the fingerprint CSV counts status=1 users INCLUDING the 102 soft-deleted t7 users (so t7 shows 196, not 94). dev differs: t7 identical to db3; t15 has 19 users with only 1 having roster flags; t17-t22 and the 99xxx tenants are all `0000000`.

## 4. hrms_shifts [verified]
Files: `A-hrms-shifts-rows-and-employee-counts.csv`, `A-hrms-shifts-orphan-shift-ids.csv`, `A-shift-id-vs-roster-consistency.csv`. Identical on both hosts.
- 8 rows, **all tenant 6**, none soft-deleted, all status 1: General (09:00-18:00, break 60, grace 10), Morning 06-14, Afternoon 14-22, Night 22:00-06:00 (`is_overnight=1`), Early 08:00-16:30, Late 11-20, Half Day 09-13 (break 0), Flexible 10-19 (grace 60).
- Employees pointing at a shift: **11 users in the whole database (tenant 6 only)**: 9 on General, 2 on Early. Shifts 2,3,4,6,7,8 have 0 employees. No employee points at another tenant's shift. **No orphan shift_ids** (`A-hrms-shifts-orphan-shift-ids.csv` is empty) on either host.
- `shift_id` is decoupled from the roster times: of those 11 users, **0** have Monday-in equal to their shift's start, 6 differ, 5 have NULL roster times. Examples: General (09:00) users are rostered 09:35, 10:00, 10:30. So today `shift_id` is a label; the roster columns drive behaviour. A migration that "derives the roster from the shift" would change 6 of 11 users. [verified; inferred consequence]
- Tenants 3 and 7 (the big ones, ~300 active users) have no shift catalogue at all.

## 5. hrms_attendances [verified]
Files: `A-attendance-per-tenant-per-month-last6.csv` (months >= 2026-07), `A-attendance-per-tenant-all-time.csv`, `A-attendance-duplicates-user-day.csv`, `A-attendance-punchin-hour-histogram.csv`, `A-attendance-punchin-vs-shift-and-roster.csv`.
"Last 6 months" = day >= 2026-07-01 (today is 2026-12-22); ranges of the data: t1/t3 2025-09..2026-11, t6 2025-11..2026-12-17 (db3), t7 2026-08 only, t19-t21 2026-11-30 only.

- Duplicate (tenant,user_id,day) pairs: **0 on both hosts**, all time. There is no unique index on (user_id, day) (see `A-create-db3-hrms_attendances.sql`); the data just happens to be clean.
- `day != DATE(punchin_time)`: **0** everywhere. `punchout > date of punchin` (overnight crossing): **0** everywhere. No overnight/night-shift punch has ever been recorded.
- `punchout < punchin`: **3 rows on each host** (ids 3, 905, 1171; tenants 1, 3, 6). Id 3 punches out the day BEFORE the in; ids 905 and 1171 punch out 05:55 / 05:46 after a 09:30 / 09:35 in (a 12-hour AM/PM slip). Bad data, not overnight.
- `punchout IS NULL` (open rows): t1 3/10, t3 44/73, t6 470/1362 (db3); t19/t20 100%. High share in t3 and t6: a never-closed punch is the normal case there. In the last 6 months on db3: t3 15 of 22, t6 109 of 203 open (Oct 54/117, Nov 21/27, Dec 5/25).
- `timestamp_diff`: populated for every closed row in t1/t3/t6; and equals out minus in to the minute for 890 of 892 (db3 t6) closed rows (it is minute-truncated; seconds differ). **NULL for ALL of tenant 7 (2328 closed rows) and t19-t21.** So `timestamp_diff` cannot be the sole source of worked hours. 
- `status`: tenant 1, 3, 6, 19-21 all `1`. **Tenant 7 has status 1 (2328 rows with in+out), status 2 (116 rows, no punches, 71 users, no Sundays) and status 4 (470 rows = 94 users x 5 Sundays, no punches).** [verified] Meaning of 2 and 4 is not defined in the table; 4 = Sunday weekly-off and 2 = probably leave/absent marker [inferred, unverified]. Code that treats `status=1` as "present" and counts other statuses as something else must be checked in Stage C.
- **Tenant 7 is a one-shot import**: all 2914 rows created at `2026-09-30 13:33:33`, `created_by` NULL, all days in August 2026, punch-in hour only 7 (745) or 8 (1583) [verified]. It is not live punching.
- Tenant tagging: 1 row (id 2, user 4) has `sub_institute_id=1` while the user belongs to tenant 2 (same on both hosts) [verified].
- Punch-in hour clusters (db3): t6 9h=683, 10h=533 (89% of 1362); t3 9h=19, 10h=15, 11h=10 (spread wide, 4h..20h); t1 spread; t7 7-8h. 
- Versus the shift catalogue (only t6 has one): of 1001 t6 attendance rows whose user has a shift, **13 punched in within 15 min of the shift start, 979 more than 15 min AFTER it, 9 more than 15 min before** (General starts 09:00; users punch 09:35 and 10:30 as their own roster says). Versus the user's own roster in-time for that weekday: 708 rows have a roster time; 457 within 15 min of it, 83 more than 15 min after. Shift start time is therefore a worse predictor than the roster times. [verified]
- Attendance on a roster-off day (user flag=0 that weekday): t6 131 of 1362, t3 11 of 73, t7 5 of 2328. 361 of the t6 rows belong to a user with `status=0` (disabled users, no shift). Attendance rows landing on a holiday date: 98 (dev and db3 equal).

## 6. weekdays, holidays, schedule tables, general_data

hrms_weekdays [verified]: 21 rows on both hosts = tenants 1, 3, 6 x 7 days; distinct `day` = the 7 lowercase English names; distinct `day_type` = `full`, `half`, `weekend`. No NULL tenant, none soft-deleted. t1: Mon-Fri full, Sat half, Sun weekend. t6: Mon-Sat full, Sun weekend. **t3: Mon HALF, Tue-Fri full, Sat HALF, Sun weekend** (a Monday half day is probably a data-entry slip, [inferred]). **Every other tenant with active users (22 tenants on db3 incl. t7 with 196 users) has NO weekday rows**; `LeaveDayCounter` documents a deliberate fallback for that case [source: app/Services/Leave/LeaveDayCounter.php ~167]. File: `A-hrms-weekdays-rows.csv`.

hrms_holidays [verified]: t3 4 rows, t6 10 (1 soft-deleted), t7 14. `day_type` full/half enum, all `full`. The `department` column has THREE shapes:
- t3: numeric CSV with a trailing comma (`'35,61,84,...,45,'`), 36 ids; covers 18 of the 20 departments that t3 active users sit in, so 2 departments see none of the t3 holidays [verified].
- t6: empty string `''` on all 10 rows (reader treats '' and NULL as "all departments") [source: LeaveDayCounter::holidayDates].
- t7: the word `All` on all 14 rows. **The reader uses `FIND_IN_SET(deptId, department) OR department IS NULL OR department = ''`; `'All'` matches none of them, so for every one of t7's 27 departments 0 of its 14 holidays apply** [verified by running the same predicate per department; rule read in source]. Whether other readers (AttendanceTrackingApiController, PayrollController) treat `All` differently is for Stage C.
- 3 of the 14 t7 rows are multi-day ranges (from_date <> to_date).

hrms_department_schedules: 0 rows both hosts. hrms_employee_schedule_requests: 0 dev, 1 pending (t6) db3; request_days 0 / 1. hrms_employee_roster_provenance: see section 2. hrms_in_out_times: 0 rows both hosts (the table is dead data-wise).

general_data [verified]: **0 rows on both hosts.** Keys `sat_late_day`, `sandwich_leave`, `half_days_allowed` (and any key LIKE sat/late/sandwich/half/grace) have no row for any tenant. So every tenant runs on the code defaults. Source: PayrollController.php:4157-4166 reads `sat_late_day` with `?? 0`; ApplyLeaveController.php:82-85 and HrmsController.php:1304-1328 read the other two as `first()` (null when absent). Writers: HrmsController.php ~1387-1654 (these screens have never been saved on either host). The switches in the owner's answer 1 ("OFF by default") match what is stored today: nothing.
tenant_setting [verified]: 1 row on db3 (t6, `comm.mode`), none on dev; nothing shift-related.

## 7. Time-column trap check (14 tbluser columns) [verified]
File: `A-tbluser-time-columns-traps.csv`, `A-tbluser-time-anomalies-per-tenant-weekday.csv`.
- All 14 columns are MySQL type `time` (NULL default) on BOTH hosts, including Sunday. Not timestamp, not varchar. So no string values can be stored; a bad value shows up as `00:00:00` or NULL instead.
- Sentinel: `00:00:00` is stored as a real value. Saturday in/out = `00:00:00` for 52 users (both hosts), **Sunday in/out = `00:00:00` for 200 users**, Mon-Fri never. These are non-working-day placeholders (tenant 3: 52 Mon-Fri users have 00:00:00 for Sat and Sun). 344/391 (dev/db3) users have NULL Sunday, so "no time" has two encodings: NULL and 00:00:00. Anything that compares Saturday with Monday must treat both as "none".
- No value outside 00:00-24:00 and none in 00:00:01-03:59:59 [verified].
- Distinct values per column are tiny (6-8): Mon-in values 08:00..10:30, Mon-out 06:00..19:30.
- **Out before in on a working day (hand-typed 12-hour slips) [verified]:** t3, t6 only. t3: 1 user (Mon-Fri each, out 06:00 vs in 09:30 or similar), t6: 1-4 users per weekday (e.g. in 09:35 out 06:00, in 10:00 out 06:00). This is the same dirty pattern as the 3 attendance rows. The out-before-in rows are not overnight shifts. Night-shift users (in 22:00, out 06:00) do not exist in tbluser; the only overnight definition is the t6 "Night Shift" with 0 employees.
- Working-day flag=1 but both times NULL: t7 93, t2 42, t3/t6 4-5 per weekday (see CSV); real times on a flag=0 day: tenant-level counts in the same CSV.

## 8. Surprises, ranked by effect on the merge
1. [verified] `tbluser.status=1` is not "active": 102 soft-deleted users (all t7) have it. Use `status=1 AND deleted_at IS NULL`.
2. [verified] The roster has only 3 patterns (none/Mon-Sat/Mon-Fri); times exist for 3 tenants (t3, t6, a few in t2/t7/t18), flags-without-times for t2 and t7.
3. [verified] `shift_id` exists for 11 users in one tenant and disagrees with their roster in 6 of 11. The 8-shift catalogue is tenant 6 only.
4. [verified] `general_data` is empty on both hosts: no per-tenant lateness/sandwich/half-day setting exists anywhere.
5. [verified] t7 holidays use `department='All'`; the LeaveDayCounter predicate drops all of them. t3's holiday department list misses 2 of 20 departments.
6. [verified] t7 attendance is a one-shot August 2026 import with status 2/4 rows and no `timestamp_diff`; t6 is the only live-punching tenant with real volume.
7. [verified] Migration is not a schema: `hrms_weekdays.sub_institute_id` + FK are on both hosts but in no repo migration; db3 has 3 tbluser FKs dev lacks; 10.11 vs 10.1 render defaults differently (raw diffs lie). Dev and db3 hold different users for most tenants.
8. [verified] No overnight punch ever recorded (0 rows crossing midnight, 0 rows with day != date(punchin)); 3 punchout<punchin rows are AM/PM or date slips.
9. [verified] No unique index on hrms_attendances (user_id, day); 0 duplicates today.
10. [verified] 1 attendance row has a different tenant than its user (id 2).

## 9. Exact queries (templates; every one is read-only)
```sql
-- health
select id,user,time,state from information_schema.processlist where command<>'Sleep';
-- existence
select table_name from information_schema.tables where table_schema=DATABASE();
-- schema
SHOW CREATE TABLE `<t>`;
SELECT column_name,column_type,is_nullable,column_default,ordinal_position,extra,collation_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=?;
SELECT index_name,non_unique,seq_in_index,column_name FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=?;
SELECT table_name,constraint_name,column_name,referenced_table_name FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND referenced_table_name IS NOT NULL AND table_name IN (...);
-- counts
SELECT COUNT(*) FROM `<t>`;  SELECT sub_institute_id, COUNT(*) FROM `<t>` GROUP BY 1;  SELECT COUNT(*) FROM `<t>` WHERE deleted_at IS NOT NULL;
-- tbluser per tenant (flagany = COALESCE(monday,0)=1 OR ... sunday)
SELECT sub_institute_id, COUNT(*) total, SUM(status=1) active, SUM(status=1 AND deleted_at IS NULL) active_not_deleted,
  SUM(status=1 AND (flagany)) has_roster, SUM(status=1 AND shift_id IS NOT NULL) shift_set,
  SUM(status=1 AND (NOT (saturday_in_date<=>monday_in_date) OR NOT (saturday_out_date<=>monday_out_date))) sat_differs
FROM tbluser GROUP BY sub_institute_id HAVING SUM(status=1)>=1;
-- fingerprint (status=1)
SELECT sub_institute_id, CONCAT_WS('|', COALESCE(monday,'N'),...,COALESCE(sunday,'N'),
  COALESCE(TIME_FORMAT(monday_in_date,'%H:%i:%s'),'N'),COALESCE(TIME_FORMAT(monday_out_date,'%H:%i:%s'),'N'),... sunday) f, COUNT(*)
FROM tbluser WHERE status=1 GROUP BY 1,2 ORDER BY 1,3 DESC;   -- top 12 kept in PHP (10.1 has no window functions)
-- shifts
SELECT s.*, (SELECT COUNT(*) FROM tbluser u WHERE u.shift_id=s.id) emp FROM hrms_shifts s;
SELECT u.shift_id,u.sub_institute_id,COUNT(*) FROM tbluser u LEFT JOIN hrms_shifts s ON s.id=u.shift_id WHERE u.shift_id IS NOT NULL AND s.id IS NULL GROUP BY 1,2;
-- attendance
SELECT sub_institute_id, DATE_FORMAT(day,'%Y-%m') m, COUNT(*), SUM(punchout_time IS NULL), SUM(punchout_time<punchin_time), SUM(day<>DATE(punchin_time)),
  SUM(status=1), SUM(timestamp_diff IS NOT NULL) FROM hrms_attendances WHERE day>='2026-07-01' GROUP BY 1,2;
SELECT sub_institute_id,user_id,day,COUNT(*) FROM hrms_attendances GROUP BY 1,2,3 HAVING COUNT(*)>1;
SELECT sub_institute_id, HOUR(punchin_time), COUNT(*) FROM hrms_attendances WHERE punchin_time IS NOT NULL GROUP BY 1,2;
SELECT ... ABS(TIME_TO_SEC(TIMEDIFF(TIME(a.punchin_time), s.start_time)))<=900 ... FROM hrms_attendances a JOIN tbluser u ON u.id=a.user_id LEFT JOIN hrms_shifts s ON s.id=u.shift_id;
-- holidays reader predicate replayed per department
SELECT COUNT(*) FROM hrms_holidays WHERE sub_institute_id=7 AND deleted_at IS NULL AND (FIND_IN_SET(?,department) OR department IS NULL OR department='');
-- general_data / tenant_setting
SELECT COUNT(*) FROM general_data;  SELECT sub_institute_id,setting_key,LENGTH(setting_value) FROM tenant_setting;
-- time columns
SELECT SUM(c IS NULL),SUM(c='00:00:00'),SUM(c>'00:00:00' AND c<'04:00:00'),SUM(c>='24:00:00' OR c<'00:00:00'),COUNT(DISTINCT c),MIN(c),MAX(c) FROM tbluser;  -- once per each of the 14 columns
```

## 10. Blockers
None. Both hosts reachable and fast. Not verified: the meaning of attendance `status` 2 and 4 (no definition in the schema; Stage C should find the writer), and how AttendanceTrackingApiController/PayrollController treat holiday `department='All'` (only LeaveDayCounter was read).
