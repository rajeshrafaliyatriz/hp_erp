-- Reverses 2027_01_23_100300_create_hrms_department_shift_defaults. Defaults are read only at hire and by the Add Employee form.
--   CREATE TABLE zz_probe_hrms_department_shift_defaults_backup AS SELECT * FROM hrms_department_shift_defaults;
DROP TABLE IF EXISTS hrms_department_shift_defaults;
DELETE FROM migrations WHERE migration = '2027_01_23_100300_create_hrms_department_shift_defaults';
