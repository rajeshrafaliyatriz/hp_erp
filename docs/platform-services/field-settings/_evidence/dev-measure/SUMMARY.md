# Measurement summary, dev and db3 (15 Dec 2026, SELECT-only; verified: I ran `fs_measure.php` on both and read both JSON files)

Scripts and raw output in this folder: `fs_measure.php`, `fs_measure-mysql-20261215.json` (dev, 202.47.117.220), `fs_measure-live-20261215.json` (db3, 128.199.17.97), `schema-*-20261215.sql` (SHOW CREATE TABLE as each host really has it). The session was made read-only first; no answer text, no person's data was read.

| Fact | Dev (MariaDB 10.11.9) | db3 / live (MariaDB 10.1.48) |
|---|---|---|
| SQL mode | strict | `NO_ENGINE_SUBSTITUTION` only (non-strict: a too-long value is silently cut) |
| Default row format / large prefix | Dynamic | **Compact**, `innodb_large_prefix = 1`, Barracuda (the 767-byte index prefix still applies to Compact tables; new tables must say `ROW_FORMAT=DYNAMIC`) |
| `tblcustom_fields` | 3 rows, 27 columns, 4 foreign keys (`sub_institute_id` -> `school_setup`, three -> `tbluser`) | 3 rows, **identical 27 columns and keys** |
| `tblfields_data` | 4 rows, 5 columns, key to the definition | 4 rows, identical |
| `g2g_custom_field_values` | **0** rows | **21** rows: 20 on `tbluser` (18 of them empty), 1 on `hrms_emp_leaves`; all organisation 6; longest value 10 characters; 0 orphans; 0 answers whose organisation differs from their record's |
| Definitions | 3, all organisation 6, private, active, `user_type` NULL, no duplicates (`hrms_emp_leaves`/text, `tbluser`/dropdown, `tbluser`/text) | the same 3 |
| Real columns left behind by the K-12 path | none | none |
| Menu row for Field settings | **none** | **none** |
| `g2g_field_meta`, `g2g_field_org_state` | absent (not created yet) | absent |
| Organisations / branches | 24 organisations; 3 branches under 1 parent | 25 organisations; **8 branches under 1 parent**; 4 delegate accounts |
| Group admins / platform owners (active) | 1 / 2 | 1 / 2 |
| Biggest organisation by `tbluser` rows | 196 (org 7), then 108, 45 | 196 (org 7), 108, 80 |
| Biggest CRM organisation | leads 99, contacts 109, organisations 26, opportunities 21 (org 6) | leads 104, contacts 104, organisations 22, opportunities 19 (org 6) |

## Rights on the Platform Services module rows (flags by role key; view / add / edit / delete = number of profiles holding it)

- **Dev:** administrator 18 profiles with view; add / edit / delete on the six module rows (organization, hrms, talent, lms, competency, task) held by only **4 of 18**; the CRM row by 18 of 18. `hr_manager`: view on the hrms row (2 profiles, with add and edit), lms (1), competency (1).
- **db3:** administrator 14 profiles with view (15 on hrms); add / edit / delete: **0** on organization, talent, lms, competency, task; 1 profile on hrms; **14 of 14** on the CRM row. **No `hr_manager` profile holds any of these rows.**

## What it settles

- FS-019: the three tables have no column differences between dev and db3.
- FS-038: db3 holds 21 saved answers (not 5 as on 2 Nov) and 3 definitions, all in organisation 6; dev holds none: characterise on db3's rows, SELECT-only.
- FS-003 / FS-028: on db3 an HR role cannot load or save custom values at all, and 14 of 14 administrators lack write flags on the non-CRM module rows; a Field Settings row of its own plus a guarded top-up is needed on both hosts.
- Scale: the biggest organisation has 196 people on both hosts and 104 leads at most; a 100,000-answer scratch table is far above the real ceiling.
- Plan error corrected: the planning review said the biggest organisation had about 1,000 employees; the measured number is 196.
- Index and row-format rules for the migration: db3's key tables are `ROW_FORMAT=COMPACT` with the 767-byte prefix limit; every new table is created `ROW_FORMAT=DYNAMIC`; `varchar(191)` utf8mb4 (764 bytes) is the longest indexed string.
