# S12 `department_policies` raw evidence — 2026-12-17

The policy slice uses the existing `department_policies` table and existing department-policy routes. The tests create in-memory tables; no migration or db3 write was run.

## Red-first PHP

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-department-policy-red-20261217.txt tests/Feature/Fields/FieldDepartmentPolicyTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:00.878, Memory: 88.00 MB

There were 4 failures:

1) Tests\Feature\Fields\FieldDepartmentPolicyTest::test_the_registry_names_the_policy_tenant_and_write_routes
Failed asserting that null is not null.

C:\Users\MILAN\Downloads\hp_erp\tests\Feature\Fields\FieldDepartmentPolicyTest.php:55

2) Tests\Feature\Fields\FieldDepartmentPolicyTest::test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_policy
Expected response status code [422] but received 201.
Failed asserting that 201 is identical to 422.

C:\Users\MILAN\Downloads\hp_erp\vendor\laravel\framework\src\Illuminate\Testing\TestResponseAssert.php:45
C:\Users\MILAN\Downloads\hp_erp\vendor\laravel\framework\src\Illuminate\Testing\TestResponse.php:175
C:\Users\MILAN\Downloads\hp_erp\tests\Feature\Fields\FieldDepartmentPolicyTest.php:73

3) Tests\Feature\Fields\FieldDepartmentPolicyTest::test_the_real_create_and_update_routes_save_policy_answers
Failed asserting that null is identical to 'Policy owner note'.

C:\Users\MILAN\Downloads\hp_erp\tests\Feature\Fields\FieldDepartmentPolicyTest.php:90

4) Tests\Feature\Fields\FieldDepartmentPolicyTest::test_cross_tenant_policy_access_and_role_and_sensitive_rules_hold
Expected response status code [201] but received 404.
Failed asserting that 404 is identical to 201.

C:\Users\MILAN\Downloads\hp_erp\vendor\laravel\framework\src\Illuminate\Testing\TestResponseAssert.php:45
C:\Users\MILAN\Downloads\hp_erp\vendor\laravel\framework\src\Illuminate\Testing\Concerns\AssertsStatusCodes.php:26
C:\Users\MILAN\Downloads\hp_erp\tests\Feature\Fields\FieldDepartmentPolicyTest.php:116

FAILURES!
Tests: 4, Assertions: 13, Failures: 4.

finished with exit 1
```

## Red-first g2gv0

Command:

```text
node --import tsx lib/organization/department-policy-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: Department policy custom fields
    # Subtest: renders the required field, blocks an empty create, and sends the answer with the policy
    not ok 1 - renders the required field, blocks an empty create, and sends the answer with the policy
      ---
      duration_ms: 4598.9004
      location: 'C:\\Users\\MILAN\\Downloads\\g2gv0\\lib\\organization\\department-policy-custom-fields.test.tsx:2:2099'
      failureType: 'testCodeFailure'
      error: 'timed out waiting for the policy custom field'
      code: 'ERR_ASSERTION'
      name: 'AssertionError'
      operator: 'fail'
      stack: |-
        waitFor (C:\\Users\\MILAN\\Downloads\\g2gv0\\lib\\organization\\department-policy-custom-fields.test.tsx:59:35)
        async TestContext.<anonymous> (C:\\Users\\MILAN\\Downloads\\g2gv0\\lib\\organization\\department-policy-custom-fields.test.tsx:82:5)
        async Test.run (node:internal/test_runner/test:980:9)
      ...
    # Subtest: renders the edit field and sends a changed answer with the policy update
    not ok 2 - renders the edit field and sends a changed answer with the policy update
      ---
      duration_ms: 4248.7005
      location: 'C:\\Users\\MILAN\\Downloads\\g2gv0\\lib\\organization\\department-policy-custom-fields.test.tsx:2:4709'
      failureType: 'testCodeFailure'
      error: 'timed out waiting for the policy edit custom field'
      code: 'ERR_ASSERTION'
      name: 'AssertionError'
      operator: 'fail'
      stack: |-
        waitFor (C:\\Users\\MILAN\\Downloads\\g2gv0\\lib\\organization\\department-policy-custom-fields.test.tsx:59:35)
        async TestContext.<anonymous> (C:\\Users\\MILAN\\Downloads\\g2gv0\\lib\\organization\\department-policy-custom-fields.test.tsx:125:5)
        async Test.run (node:internal/test_runner/test:980:9)
        async Test.run (node:internal/test_runner/test:980:9)
      ...
    1..2
not ok 1 - Department policy custom fields
  ---
  duration_ms: 8849.7324
  type: 'suite'
  error: '2 subtests failed'
  ...
1..1
```

## Final focused PHP

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-department-policy-green-20261217.txt tests/Feature/Fields/FieldDepartmentPolicyTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:00.911, Memory: 88.00 MB

OK (4 tests, 33 assertions)

finished with exit 0
```

## Final focused g2gv0

Command:

```text
node --import tsx lib/organization/department-policy-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: Department policy custom fields
    # Subtest: renders the required field, blocks an empty create, and sends the answer with the policy
    ok 1 - renders the required field, blocks an empty create, and sends the answer with the policy
      ---
      duration_ms: 12395.3101
      ...
    # Subtest: renders the edit field and sends a changed answer with the policy update
    ok 2 - renders the edit field and sends a changed answer with the policy update
      ---
      duration_ms: 232.1159
      ...
    1..2
ok 1 - Department policy custom fields
  ---
  duration_ms: 12630.2964
  type: 'suite'
  ...
1..1
# tests 2
# suites 1
# pass 2
# fail 0
# cancelled 0
# skipped 0
# todo 0
# duration_ms 12638.313
```

## Scoped TypeScript

Command:

```text
npx tsc -p C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\field-settings\_evidence\tools\tsconfig.fs-scoped.json
```

Raw output: no stdout/stderr; exit code `0`.

## Checklist generator

Command:

```text
python -I docs/platform-services/field-settings/_evidence/census/make_checklist.py
```

Raw output:

```text
rows: 212 | {'NOT APPLICABLE': 118, 'DONE': 23, 'NOT REACHED': 71} | by rule: {'A4': 24, 'registry': 23, 'B': 71, 'A2': 18, 'A3': 5, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

## Combined PHP checks

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\department-policy-php-combined-20261217.txt tests/Feature/Fields/FieldDepartmentPolicyTest.php tests/Feature/Fields/FieldDepartmentTest.php tests/Feature/Fields/FieldChecklistTest.php tests/Feature/Fields/FieldRegistryTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:03.494, Memory: 100.00 MB

OK (24 tests, 923 assertions)

finished with exit 0
```
