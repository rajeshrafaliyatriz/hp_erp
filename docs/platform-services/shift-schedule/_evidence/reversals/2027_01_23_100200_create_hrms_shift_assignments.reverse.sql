-- Reverses 2027_01_23_100200_create_hrms_shift_assignments. The table is the schedule HISTORY; tbluser keeps the current roster,
-- so dropping it loses history only (no person's current hours change). Keep a copy first:
--   CREATE TABLE zz_probe_hrms_shift_assignments_backup AS SELECT * FROM hrms_shift_assignments;
DROP TABLE IF EXISTS hrms_shift_assignments;
DELETE FROM migrations WHERE migration = '2027_01_23_100200_create_hrms_shift_assignments';
