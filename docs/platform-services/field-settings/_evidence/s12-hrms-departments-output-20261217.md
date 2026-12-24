# S12 `hrms_departments` raw evidence — 2026-12-17

This file preserves the raw outputs for the department entity slice. The test tables are in-memory; no migration or db3 write was run.

## Red-first PHP test

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-department-red-20261217.txt tests/Feature/Fields/FieldDepartmentTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:01.247, Memory: 90.00 MB

There were 4 failures:

1) Tests\Feature\Fields\FieldDepartmentTest::test_the_registry_names_the_department_tenant_and_all_write_route_families
Failed asserting that null is not null.

C:\Users\MILAN\Downloads\hp_erp\tests\Feature\Fields\FieldDepartmentTest.php:45

2) Tests\Feature\Fields\FieldDepartmentTest::test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_department
Expected response status code [422] but received 201.
Failed asserting that 201 is identical to 422.

C:\Users\MILAN\Downloads\hp_erp\vendor\laravel\framework\src\Illuminate\Testing\TestResponseAssert.php:45
C:\Users\MILAN\Downloads\hp_erp\vendor\laravel\framework\src\Illuminate\Testing\TestResponse.php:175
C:\Users\MILAN\Downloads\hp_erp\tests\Feature\Fields\FieldDepartmentTest.php:76

3) Tests\Feature\Fields\FieldDepartmentTest::test_the_real_create_and_update_routes_save_department_answers
Failed asserting that null is identical to 'Primary department note'.

C:\Users\MILAN\Downloads\hp_erp\tests\Feature\Fields\FieldDepartmentTest.php:92

4) Tests\Feature\Fields\FieldDepartmentTest::test_another_organisation_cannot_update_a_department_and_role_and_sensitive_rules_hold
Expected response status code [201] but received 404.
Failed asserting that 404 is identical to 201.

C:\Users\MILAN\Downloads\hp_erp\vendor\laravel\framework\src\Illuminate\Testing\TestResponseAssert.php:45
C:\Users\MILAN\Downloads\hp_erp\vendor\laravel\framework\src\Illuminate\Testing\Concerns\AssertsStatusCodes.php:26
C:\Users\MILAN\Downloads\hp_erp\tests\Feature\Fields\FieldDepartmentTest.php:118

FAILURES!
Tests: 4, Assertions: 13, Failures: 4.

finished with exit 1
```

## Red-first g2gv0 form test

Command:

```text
node --import tsx lib/organization/department-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: Department custom fields
    # Subtest: renders the required field, blocks an empty create, and sends the answer with the department
    not ok 1 - renders the required field, blocks an empty create, and sends the answer with the department
      ---
      duration_ms: 5841.5004
      location: 'C:\\Users\\MILAN\\Downloads\\g2gv0\\lib\\organization\\department-custom-fields.test.tsx:2:2106'
      failureType: 'testCodeFailure'
      error: 'timed out waiting for the department custom field'
      code: 'ERR_ASSERTION'
      name: 'AssertionError'
      operator: 'fail'
      stack: |-
        waitFor (C:\\Users\\MILAN\\Downloads\\g2gv0\\lib\\organization\\department-custom-fields.test.tsx:59:35)
        async TestContext.<anonymous> (C:\\Users\\MILAN\\Downloads\\g2gv0\\lib\\organization\\department-custom-fields.test.tsx:89:5)
        async Test.run (node:internal/test_runner/test:980:9)
      ---
    # Subtest: renders the edit field and sends a changed answer with the department update
    not ok 2 - renders the edit field and sends a changed answer with the department update
      ---
      duration_ms: 4295.5144
      location: 'C:\\Users\\MILAN\\Downloads\\g2gv0\\lib\\organization\\department-custom-fields.test.tsx:2:4751'
      failureType: 'testCodeFailure'
      error: 'timed out waiting for the department edit custom field'
      code: 'ERR_ASSERTION'
      name: 'AssertionError'
      operator: 'fail'
      stack: |-
        waitFor (C:\\Users\\MILAN\\Downloads\\g2gv0\\lib\\organization\\department-custom-fields.test.tsx:59:35)
        async TestContext.<anonymous> (C:\\Users\\MILAN\\Downloads\\g2gv0\\lib\\organization\\department-custom-fields.test.tsx:134:5)
        async Test.run (node:internal/test_runner/test:980:9)
      ---
    1..2
not ok 1 - Department custom fields
  ---
  duration_ms: 10141.9604
  type: 'suite'
  location: 'C:\\Users\\MILAN\\Downloads\\g2gv0\\lib\\organization\\department-custom-fields.test.tsx:2:2050'
  ---
1..1
```

## Route shape read during the fix

Command:

```text
php artisan route:list --path=departments-management | Select-String 'departments-management'
php artisan route:list --path=reporting-line | Select-String 'reporting-line'
```

Raw output:

```text
  POST            api/departments-management departments-management.store › HRMS\DepartmentManagementController@store
  GET|HEAD        api/departments-management departments-management.index › HRMS\DepartmentManagementController@index
  GET|HEAD        api/departments-management/employees ................. HRMS\DepartmentManagementController@employees
  GET|HEAD        api/departments-management/export ....................... HRMS\DepartmentManagementController@export
  POST            api/departments-management/reorder ..................... HRMS\DepartmentManagementController@reorder
  GET|HEAD        api/departments-management/{departments_management} departments-management.show › HRMS\DepartmentManagementController@show
  PUT|PATCH       api/departments-management/{departments_management} departments-management.update › HRMS\DepartmentManagementController@update
  DELETE          api/departments-management/{departments_management} departments-management.destroy › HRMS\DepartmentManagementController@destroy
  POST            api/departments-management/{id}/duplicate ............ HRMS\DepartmentManagementController@duplicate
  POST            api/departments-management/{id}/employees ...... HRMS\DepartmentManagementController@assignEmployees
  DELETE          api/departments-management/{id}/employees .... HRMS\DepartmentManagementController@unassignEmployees
  PATCH           api/departments-management/{id}/head ................... HRMS\DepartmentManagementController@setHead
  POST            api/departments-management/{id}/merge .................... HRMS\DepartmentManagementController@merge
  PATCH           api/departments-management/{id}/parent ............... HRMS\DepartmentManagementController@setParent
  POST       api/reporting-line/assign ........................................ Api\Org\ReportingLineController@assign
  POST       api/reporting-line/bulk ...................................... Api\Org\ReportingLineController@bulkAssign
  POST       api/reporting-line/department-head .................... Api\Org\ReportingLineController@setDepartmentHead
```

## Final focused PHP test

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-department-green2-20261217.txt tests/Feature/Fields/FieldDepartmentTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:00.923, Memory: 88.00 MB

OK (4 tests, 45 assertions)

finished with exit 0
```

## Final focused g2gv0 form test

Command:

```text
node --import tsx lib/organization/department-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: Department custom fields
    # Subtest: renders the required field, blocks an empty create, and sends the answer with the department
    ok 1 - renders the required field, blocks an empty create, and sends the answer with the department
      ---
      duration_ms: 6438.9881
      ...
    # Subtest: renders the edit field and sends a changed answer with the department update
    ok 2 - renders the edit field and sends a changed answer with the department update
      ---
      duration_ms: 308.042
      ...
    1..2
ok 1 - Department custom fields
  ---
  duration_ms: 6748.6599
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
```

## Scoped TypeScript check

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
rows: 212 | {'NOT APPLICABLE': 118, 'DONE': 22, 'NOT REACHED': 72} | by rule: {'A4': 24, 'registry': 22, 'B': 72, 'A2': 18, 'A3': 5, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

## Final combined PHP checks

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\department-php-combined-20261217.txt tests/Feature/Fields/FieldDepartmentTest.php tests/Feature/Fields/FieldChecklistTest.php tests/Feature/Fields/FieldRegistryTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:05.363, Memory: 98.00 MB

OK (20 tests, 889 assertions)

finished with exit 0
```
