# B baseline manifest (22 Dec 2026)

Snapshot window 10:54-11:09 IST on 22 Dec 2026. Hosts: dev `202.47.117.220` (MariaDB 10.11.9) and db3 `128.199.17.97` (MariaDB 10.1.48), database `hp_erp`. Code: hp_erp `Milan-2` HEAD `a79f05cf0`, `PayrollController.php` git blob `db9e73bccd456e3fff128a4c7eed5be22909d021`.
Every query below ran on a connection with `SET SESSION TRANSACTION READ ONLY` (`@@session.tx_read_only = 1` checked) [verified]. Re-verify a file with `sha256sum <file>` run inside this folder.

## Checksums (sha256)

| File | rows (excl. header) | sha256 |
|---|---|---|
| `B-baseline-dev.csv` | 100 | `02a766abe0d9017e37a5146d3d3b663e21a41b722acbf012b6fac09011f1d3eb` |
| `B-baseline-db3.csv` | 100 | `85b343293da408e181aad905ab8eee985e087acba6cf2cd1d4a6ab675474dc2b` |
| `B-recompute-dev.csv` | 2036 | `bbb94f14b83738398269cab74b59c0a807e6362cb58a162575e1c5104ce93de1` |
| `B-recompute-db3.csv` | 2165 | `f82016a48ae602e61b37823fc86e5369d65b5dc6e541d117feab70e47c3019b3` |
| `B-inputs-attendance-dev.csv` | 4334 | `1d13d79b67986e79a678f1382f600b603c3c58c502b85412ccebb04a1930c09e` |
| `B-inputs-attendance-db3.csv` | 4368 | `3b7260de1c00f262b55dc9cad1d2b1c7fded084cbda9e4393eb669468411305e` |
| `B-inputs-leaves-dev.csv` | 45 | `8b36754dca847f5503981de75d8396dd8f47cf27bf37bb8007f0077a3eae162f` |
| `B-inputs-leaves-db3.csv` | 45 | `bf88623ba1e58134c613eb8fdd9a7600ac1492cc9486cfd090eb8a142ffbb17d` |
| `B-inputs-holidays-dev.csv` | 28 | `7c6c43ce43f1c80a8a5d51b5a98011ab4e79b392babb24b31536cc09b25776fb` |
| `B-inputs-holidays-db3.csv` | 28 | `7c6c43ce43f1c80a8a5d51b5a98011ab4e79b392babb24b31536cc09b25776fb` |
| `B-inputs-roster-dev.csv` | 362 | `0634cd0ef10799a2edb453f3b1ae7172397db960a67845c8785c2c4609131a74` |
| `B-inputs-roster-db3.csv` | 375 | `c5d89a7519318dbc02896af6a8e4231acdec89032c7600f20572d1182efa64e8` |
| `B-inputs-weekdays-dev.csv` | 21 | `035b4454532dfab93fc8443f5bf780991fa6079689ed92745e5300d402cdbc12` |
| `B-inputs-weekdays-db3.csv` | 21 | `035b4454532dfab93fc8443f5bf780991fa6079689ed92745e5300d402cdbc12` |
| `B-inputs-settings-dev.csv` | 0 | `2591841ecfa4303573c7f5e46feec29a64cdc2b873a52cec0b03344db93af376` |
| `B-inputs-settings-db3.csv` | 0 | `2591841ecfa4303573c7f5e46feec29a64cdc2b873a52cec0b03344db93af376` |

`B-inputs-settings-*.csv` has no data rows: `general_data` and the payroll/attendance/hrit/shift/grace keys of `tenant_setting` are empty on both hosts.

## SQL used

### B-baseline-<host>.csv (stored payslips; the file's first column `host` is added by the script)
```sql
SELECT e.id AS payslip_id, e.sub_institute_id AS tenant, e.employee_id AS user_id, e.month AS month_text, e.year AS year,
  e.total_day, e.total_payment, e.total_deduction, e.salary_amount,
  e.created_at, e.updated_at, e.deleted_at, e.created_by, e.updated_by,
  CHAR_LENGTH(e.employee_salary_data) AS salary_json_len, SHA2(e.employee_salary_data,256) AS salary_json_sha256,
  (SELECT COUNT(*) FROM hrms_attendances a WHERE a.sub_institute_id=e.sub_institute_id AND a.user_id=e.employee_id
     AND a.day BETWEEN STR_TO_DATE(CONCAT(e.year,'-',LEFT(LOWER(e.month),3),'-01'),'%Y-%b-%d') AND LAST_DAY(STR_TO_DATE(CONCAT(e.year,'-',LEFT(LOWER(e.month),3),'-01'),'%Y-%b-%d'))) AS emp_attendance_rows_in_month,
  (SELECT COUNT(*) FROM payroll_month_locks l WHERE l.sub_institute_id=e.sub_institute_id AND l.year=e.year AND LOWER(l.month)=LOWER(e.month)
     AND l.locked_at IS NOT NULL AND (l.reopened_at IS NULL OR l.reopened_at < l.locked_at)) AS month_locked,
  (SELECT COUNT(*) FROM hrms_salary_payments sp WHERE sp.sub_institute_id=e.sub_institute_id AND sp.employee_id=e.employee_id AND sp.year=e.year AND LOWER(sp.month)=LOWER(e.month) AND sp.deleted_at IS NULL) AS salary_payment_rows
FROM employee_monthly_salary_data e ORDER BY e.sub_institute_id, e.year, e.id
```

### B-inputs-attendance-<host>.csv
```sql
SELECT id, sub_institute_id, user_id, day, punchin_time, punchout_time, status, deleted_at FROM hrms_attendances ORDER BY sub_institute_id, user_id, day, id
```

### B-inputs-leaves-<host>.csv
```sql
SELECT id, sub_institute_id, user_id, department_id, leave_type_id, day_type, slot, from_date, to_date, chargeable_days, status, deleted_at FROM hrms_emp_leaves ORDER BY id
```

### B-inputs-holidays-<host>.csv
```sql
SELECT id, sub_institute_id, day_type, department, from_date, to_date, deleted_at FROM hrms_holidays ORDER BY sub_institute_id, from_date, id
```

### B-inputs-roster-<host>.csv
```sql
SELECT id, sub_institute_id, status, department_id, shift_id, saturday, monday_in_date, monday_out_date, tuesday_in_date, tuesday_out_date, wednesday_in_date, wednesday_out_date, thursday_in_date, thursday_out_date, friday_in_date, friday_out_date, saturday_in_date, saturday_out_date, sunday_in_date, sunday_out_date FROM tbluser WHERE sub_institute_id IN (SELECT DISTINCT sub_institute_id FROM hrms_attendances UNION SELECT DISTINCT sub_institute_id FROM employee_monthly_salary_data UNION SELECT DISTINCT sub_institute_id FROM hrms_emp_leaves) ORDER BY sub_institute_id, id
```

### B-inputs-weekdays-<host>.csv
```sql
SELECT id, sub_institute_id, day, day_type, deleted_at FROM hrms_weekdays ORDER BY sub_institute_id, id
```

### B-inputs-settings-<host>.csv
```sql
SELECT 'general_data' src, sub_institute_id, fieldname k, fieldvalue v FROM general_data UNION ALL SELECT 'tenant_setting', sub_institute_id, setting_key, setting_value FROM tenant_setting WHERE setting_key LIKE 'payroll%' OR setting_key LIKE '%leave_count%' OR setting_key LIKE 'attendance%' OR setting_key LIKE 'hrit%' OR setting_key LIKE '%shift%' OR setting_key LIKE '%grace%'
```

### B-recompute-<host>.csv
Not one SQL statement: it is the output of the existing `PayrollController::getTotalDays` and `getSaturdayLateCount`, driven by the harness in `B-recompute-method.md` (which also holds the selection queries). Run log, same for both hosts apart from counts:

| host | rows | statement verbs seen by the server | guard before/after | excluded open or future months |
|---|---|---|---|---|
| dev | 2,036 | SET 1, SELECT 22,598 | 1 / 1 | tenant 99501 Dec 2026 (leave only) |
| db3 | 2,165 | SET 1, SELECT 24,016 | 1 / 1 | tenant 6 Dec 2026 (attendance) |

Determinism: a second dev run produced a byte-identical CSV (same sha256 `bbb94f14b8373839...`); a second db3 run for tenant 6 produced identical rows.

## How T1 uses these
1. Run the harness (`B-recompute-method.md`) against the NEW code on a local clone loaded from `B-inputs-*.csv`, or against a host whose inputs still match, and diff its CSV against `B-recompute-<host>.csv` column by column: `att_plus` .. `sat_late_minus`, `sat_late_count`, `total_days_screen`. Expected: zero differences.
2. To prove the inputs did not drift, re-run the `B-inputs-*` SELECTs and compare sha256 with this table before trusting a diff.
3. `B-baseline-<host>.csv` is the stored half; 6 of its 100 rows (tenants 1 and 3) are not reproducible by design (see `B-payroll-baseline.md` section 0).
