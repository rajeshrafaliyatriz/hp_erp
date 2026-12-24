-- Reverses 2027_01_23_100100_create_hrms_shift_days. The table holds only a copy of each shift's weekly pattern.
-- Before dropping, keep a copy if anyone edited a pattern through the new editor:
--   CREATE TABLE zz_probe_hrms_shift_days_backup AS SELECT * FROM hrms_shift_days;
DROP TABLE IF EXISTS hrms_shift_days;
DELETE FROM migrations WHERE migration = '2027_01_23_100100_create_hrms_shift_days';
