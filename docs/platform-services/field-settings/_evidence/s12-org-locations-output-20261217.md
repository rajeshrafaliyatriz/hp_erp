# S12 `org_locations` — raw check output (17 December 2026)

Status: DONE for the Center Master create/edit adoption. No migration or JSON column was added; db3 was not touched by this step.

## Red first: PHP

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-org-location-red-20261217.txt tests/Feature/Fields/FieldOrgLocationTest.php
```

Raw PHPUnit output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:00.813, Memory: 88.00 MB

There were 3 failures:

1) Tests\Feature\Fields\FieldOrgLocationTest::test_the_registry_names_the_center_tenant_and_write_routes
Failed asserting that null is not null.

2) Tests\Feature\Fields\FieldOrgLocationTest::test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_center
Expected response status code [422] but received 201.

3) Tests\Feature\Fields\FieldOrgLocationTest::test_the_real_create_route_saves_a_valid_answer_with_the_center
Failed asserting that null is identical to 'Primary office'.

FAILURES!
Tests: 4, Assertions: 15, Failures: 3.

finished with exit 1
```

## Red first: frontend

Command:

```text
node --import tsx lib/organization/center-custom-fields.test.tsx
```

Raw output before the adoption:

```text
TAP version 13
# Subtest: Center Master custom fields
    # Subtest: loads the organisation question in Add Center and sends its answer with the center
    not ok 1 - loads the organisation question in Add Center and sends its answer with the center
      failureType: 'testCodeFailure'
      error: 'timed out waiting for the center custom field'
1..1
not ok 1 - Center Master custom fields
```

## Final focused checks

PHP entity test:

```text
OK (5 tests, 35 assertions)
```

Frontend Center Master test:

```text
TAP version 13
# Subtest: Center Master custom fields
    # Subtest: loads the organisation question in Add Center and sends its answer with the center
    ok 1 - loads the organisation question in Add Center and sends its answer with the center
1..1
ok 1 - Center Master custom fields
# tests 1
# pass 1
# fail 0
```

Scoped TypeScript:

```text
exit=0
```

Checklist generator:

```text
rows: 212 | {'NOT APPLICABLE': 118, 'DONE': 21, 'NOT REACHED': 73} | by rule: {'A4': 24, 'registry': 21, 'B': 73, 'A2': 18, 'A3': 5, 'A1': 71}
```

Checklist and registry checks:

```text
OK (21 tests, 878 assertions)
finished with exit 0
```

The test covers the registry and both guarded write routes, required-answer refusal before a host row, answer persistence on create and update, tenant isolation, role-limited visibility, and masking of a sensitive answer. The frontend test mounts the existing Center Master and confirms the custom answer travels in the existing `/api/org-locations` create request.
