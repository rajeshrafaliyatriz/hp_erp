# S12 `org_details` evidence — 18 December 2026

Status: DONE 2026-12-18.

## Red first

PHP command:

```text
C:\Python313\python.exe -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-org-details-red-20261218.txt tests/Feature/Fields/FieldOrgDetailsTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:02.624, Memory: 88.00 MB

There were 5 failures:

1) Tests\Feature\Fields\FieldOrgDetailsTest::test_the_registry_names_the_organisation_profile_and_its_upsert_route
Failed asserting that null is not null.

2) Tests\Feature\Fields\FieldOrgDetailsTest::test_missing_required_answer_is_refused_before_the_profile_row_is_created
Expected response status code [422] but received 200.

3) Tests\Feature\Fields\FieldOrgDetailsTest::test_the_profile_upsert_saves_a_valid_answer_and_returns_its_record_id
Failed asserting that 0 is greater than 0.

4) Tests\Feature\Fields\FieldOrgDetailsTest::test_another_organisation_cannot_read_the_profile_answers_or_update_its_row
Expected response status code [200] but received 404.

5) Tests\Feature\Fields\FieldOrgDetailsTest::test_role_limited_and_sensitive_profile_fields_keep_their_rules
Expected response status code [201] but received 404.

FAILURES!
Tests: 5, Assertions: 18, Failures: 5.

finished with exit 1
```

Frontend command:

```text
node --import tsx --test lib/organization/organization-information-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: Organization Information custom fields
    # Subtest: blocks an empty required answer and sends a filled answer through the existing profile save
    not ok 1 - blocks an empty required answer and sends a filled answer through the existing profile save
      failureType: 'testCodeFailure'
      error: 'timed out waiting for the organisation custom field'
      code: 'ERR_ASSERTION'
      name: 'AssertionError'
      operator: 'fail'
      stack: |
        waitFor (C:\Users\MILAN\Downloads\g2gv0\lib\organization\organization-information-custom-fields.test.tsx:64:35)
        async TestContext.<anonymous> (C:\Users\MILAN\Downloads\g2gv0\lib\organization\organization-information-custom-fields.test.tsx:91:5)
    1..1
not ok 1 - Organization Information custom fields
  type: 'suite'
  location: 'C:\Users\MILAN\Downloads\g2gv0\lib\organization\organization-information-custom-fields.test.tsx:2:2103'
  error: '1 subtest failed'
  code: 'ERR_TEST_FAILURE'
1..1
# tests 1
# pass 0
# fail 1
# cancelled 0
# skipped 0
# todo 0
```

The initial run exited with code 1 after the timeout.

## Final checks

PHP command:

```text
C:\Python313\python.exe -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-org-details-final-20261218.txt tests/Feature/Fields/FieldOrgDetailsTest.php tests/Feature/Fields/FieldRegistryTest.php tests/Feature/Fields/FieldChecklistTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:07.963, Memory: 100.00 MB

OK (22 tests, 895 assertions)

finished with exit 0
```

Frontend command and raw output:

```text
node --import tsx --test lib/organization/organization-information-custom-fields.test.tsx

TAP version 13
# Subtest: Organization Information custom fields
    # Subtest: blocks an empty required answer and sends a filled answer through the existing profile save
    ok 1 - blocks an empty required answer and sends a filled answer through the existing profile save
    1..1
ok 1 - Organization Information custom fields
1..1
# tests 1
# pass 1
# fail 0
```

Generator command and raw output:

```text
C:\Python313\python.exe docs/platform-services/field-settings/_evidence/census/make_checklist.py

rows: 212 | {'NOT APPLICABLE': 119, 'DONE': 27, 'NOT REACHED': 66} | by rule: {'A4': 24, 'registry': 27, 'A2': 18, 'B': 66, 'A3': 6, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

Scoped TypeScript command and raw output:

```text
node node_modules/typescript/bin/tsc -p C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\field-settings\_evidence\tools\tsconfig.fs-scoped.json

tsc exit code: 0
```

## Scope and limits

- The existing Organization Information screen now uses the shared `CustomFieldsSection`, `useCustomFields`, and its existing profile POST route. Existing project dropdown controls remain unchanged.
- The backend derives organisation ownership from the token. The guard selects create validation when the singleton row is absent and edit validation when the token's organisation already has a row; it returns the host row id for answer persistence.
- No migration, DDL, JSON column, db3 command, push, merge, deploy, or PR was performed.
- Fresh browser rendering for Organization Profile, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3 behavior, CI/reviewer outcome, and later S12/S13-S20 remain unverified.
