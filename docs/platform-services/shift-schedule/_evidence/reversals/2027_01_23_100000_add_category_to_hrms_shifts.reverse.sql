-- Reverses 2027_01_23_100000_add_category_to_hrms_shifts (a new nullable label column; nothing reads it for pay).
-- Run on the SAME host the migration ran on, after the code that reads `category` is no longer deployed.
ALTER TABLE hrms_shifts DROP COLUMN category;
DELETE FROM migrations WHERE migration = '2027_01_23_100000_add_category_to_hrms_shifts';
