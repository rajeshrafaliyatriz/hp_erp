# S12 `hrms_shifts` evidence — 18 December 2026

Status: DONE 2026-12-18.

## Red first

PHP command:

```text
C:\Python313\python.exe -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-shifts-red-20261218.txt tests/Feature/Fields/FieldShiftTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:00.906, Memory: 88.00 MB

There were 4 failures:

1) Tests\Feature\Fields\FieldShiftTest::test_the_registry_names_the_shift_and_all_write_routes
Failed asserting that null is not null.

2) Tests\Feature\Fields\FieldShiftTest::test_missing_required_answer_is_refused_before_creating_a_shift
Expected response status code [422] but received 201.

3) Tests\Feature\Fields\FieldShiftTest::test_create_update_and_assign_routes_save_shift_answers
Failed asserting that null is identical to 'Main shift note'.

4) Tests\Feature\Fields\FieldShiftTest::test_another_organisation_cannot_update_a_shift_and_role_and_sensitive_rules_hold
Expected response status code [201] but received 404.

FAILURES!
Tests: 4, Assertions: 13, Failures: 4.

finished with exit 1
```

Frontend command:

```text
node --import tsx --test lib/organization/shift-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: Shift Master custom fields
    # Subtest: blocks an empty required answer and sends a filled answer with the new shift
    not ok 1 - blocks an empty required answer and sends a filled answer with the new shift
      failureType: 'testCodeFailure'
      error: 'timed out waiting for the shift custom field'
    1..1
not ok 1 - Shift Master custom fields
1..1
# tests 1
# pass 0
# fail 1
```

The initial frontend run exited with code 1 after the timeout.

## Final checks

PHP command:

```text
C:\Python313\python.exe -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-shifts-final-20261218.txt tests/Feature/Fields/FieldShiftTest.php tests/Feature/Fields/FieldOrgDetailsTest.php tests/Feature/Fields/FieldRegistryTest.php tests/Feature/Fields/FieldChecklistTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:05.630, Memory: 102.00 MB

OK (26 tests, 931 assertions)

finished with exit 0
```

Frontend command and raw output:

```text
node --import tsx --test lib/organization/shift-custom-fields.test.tsx

TAP version 13
# Subtest: Shift Master custom fields
    # Subtest: blocks an empty required answer and sends a filled answer with the new shift
    ok 1 - blocks an empty required answer and sends a filled answer with the new shift
    1..1
ok 1 - Shift Master custom fields
1..1
# tests 1
# pass 1
# fail 0
```

Generator command and raw output:

```text
C:\Python313\python.exe docs/platform-services/field-settings/_evidence/census/make_checklist.py

rows: 212 | {'NOT APPLICABLE': 119, 'DONE': 28, 'NOT REACHED': 65} | by rule: {'A4': 24, 'registry': 28, 'A2': 18, 'B': 65, 'A3': 6, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

Scoped TypeScript command and raw output:

```text
node node_modules/typescript/bin/tsc -p C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\field-settings\_evidence\tools\tsconfig.fs-scoped.json

tsc exit code: 0
```

## Scope and limits

- The existing Shift Master dialog now uses the shared `CustomFieldsSection` and `useCustomFields`; existing colour buttons, time inputs, status switch, and project controls remain unchanged.
- The POST create and PUT update routes are guarded. The existing Employee Directory assignment route is also guarded; its `shift_id` body value is used only as the record id, and organisation ownership still comes from the token.
- No migration, DDL, JSON column, db3 command, push, merge, deploy, or PR was performed.
- Fresh browser rendering for Shift Master, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3 behavior, CI/reviewer outcome, and later S12/S13-S20 remain unverified.
