# S12 `department_sops` output — 17 December 2026

This evidence records the Department Management SOP upload/edit adoption. The
existing project `SelectInput` Status dropdown remains in use; no new dropdown
component was introduced. When there is no document file, the existing service
uses the JSON route body. When a file is present, custom answers are encoded as
`custom_fields[<field id>]` multipart parts so Laravel receives the same
`custom_fields` map.

## PHP red test before adoption

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\department-sop-red-20261217.txt tests/Feature/Fields/FieldDepartmentSopTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:00.912, Memory: 88.00 MB

There were 4 failures:

1) Tests\Feature\Fields\FieldDepartmentSopTest::test_the_registry_names_the_sop_tenant_and_all_form_write_routes
Failed asserting that null is not null.

2) Tests\Feature\Fields\FieldDepartmentSopTest::test_the_real_create_route_refuses_a_missing_required_answer_before_creating_an_sop
Expected response status code [422] but received 201.
Failed asserting that 201 is identical to 422.

3) Tests\Feature\Fields\FieldDepartmentSopTest::test_the_real_create_and_post_update_routes_save_sop_answers
Failed asserting that null is identical to 'SOP owner note'.

4) Tests\Feature\Fields\FieldDepartmentSopTest::test_cross_tenant_sop_access_and_role_and_sensitive_rules_hold
Expected response status code [201] but received 404.
Failed asserting that 404 is identical to 201.

FAILURES!
Tests: 4, Assertions: 13, Failures: 4.

finished with exit 1
```

## Frontend red contract replay

The test was authored before the frontend implementation, but its initial red
run was accidentally omitted. To avoid claiming an unrun red-first result, a
temporary `enabled: false` mutation was applied to both SOP custom-field hooks,
the source was restored exactly, and the test was run again. This replay is
recorded as a red contract check, not as a pre-implementation run.

Command:

```text
node --import tsx lib/organization/department-sop-custom-fields.test.tsx
```

Raw output under the temporary mutation:

```text
TAP version 13
# Subtest: Department SOP custom fields
    # Subtest: renders the required field, blocks an empty upload, and sends the answer with the SOP
    not ok 1 - renders the required field, blocks an empty upload, and sends the answer with the SOP
      error: 'timed out waiting for the SOP custom field'
    # Subtest: renders the edit field and sends a changed answer with the SOP update
    not ok 2 - renders the edit field and sends a changed answer with the SOP update
      error: 'timed out waiting for the SOP edit custom field'
    1..2
not ok 1 - Department SOP custom fields
1..1
# tests 2
# pass 0
# fail 2
```

## Final focused and regression checks

PHP focused command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\department-sop-php-focused-20261217.txt tests/Feature/Fields/FieldDepartmentSopTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:01.023, Memory: 88.00 MB

OK (4 tests, 34 assertions)

finished with exit 0
```

Frontend focused command after exact restore:

```text
node --import tsx lib/organization/department-sop-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: Department SOP custom fields
    # Subtest: renders the required field, blocks an empty upload, and sends the answer with the SOP
    ok 1 - renders the required field, blocks an empty upload, and sends the answer with the SOP
    # Subtest: renders the edit field and sends a changed answer with the SOP update
    ok 2 - renders the edit field and sends a changed answer with the SOP update
    1..2
ok 1 - Department SOP custom fields
1..1
# tests 2
# pass 2
# fail 0
# cancelled 0
# skipped 0
# todo 0
```

Scoped TypeScript command:

```text
node node_modules/typescript/bin/tsc -p C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\field-settings\_evidence\tools\tsconfig.fs-scoped.json
```

Raw output: no stdout; exit 0.

Checklist command raw output:

```text
rows: 212 | {'NOT APPLICABLE': 118, 'DONE': 25, 'NOT REACHED': 69} | by rule: {'A4': 24, 'registry': 25, 'B': 69, 'A2': 18, 'A3': 5, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

Combined PHP command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\department-sop-php-combined-20261217.txt tests/Feature/Fields/FieldDepartmentSopTest.php tests/Feature/Fields/FieldDepartmentRuleTest.php tests/Feature/Fields/FieldDepartmentPolicyTest.php tests/Feature/Fields/FieldDepartmentTest.php tests/Feature/Fields/FieldChecklistTest.php tests/Feature/Fields/FieldRegistryTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:11.181, Memory: 104.00 MB

OK (32 tests, 992 assertions)

finished with exit 0
```

No migration, DDL, JSON column, db3 write, browser run, full-project
regression, mutation run, deploy rehearsal, merge, or push was performed for
this slice.
