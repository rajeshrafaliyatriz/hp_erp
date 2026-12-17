# S12 `hrms_leave_types` checklist regeneration — 17 December 2026

Command from `hp_erp`:

```text
python docs/platform-services/field-settings/_evidence/census/make_checklist.py
```

Raw output:

```text
rows: 212 | {'NOT APPLICABLE': 116, 'NOT REACHED': 77, 'DONE': 19} | by rule: {'A4': 23, 'B': 77, 'A2': 18, 'registry': 19, 'A3': 4, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

Follow-up command from `hp_erp`:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-leave-checklist-final-20261217.txt tests/Feature/Fields/FieldLeaveTypeTest.php tests/Feature/Fields/FieldChecklistTest.php tests/Feature/Fields/FieldRegistryTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:02.720, Memory: 98.00 MB

OK (18 tests, 867 assertions)

finished with exit 0
```

Result: generator and follow-up checks exited successfully. The `hrms_leave_types` row is now included as `DONE` by the registry rule; the generated matrix records the Add/Edit evidence and explicitly marks other surfaces not built.
