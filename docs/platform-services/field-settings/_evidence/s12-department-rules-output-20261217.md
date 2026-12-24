# S12 `department_rules` output — 17 December 2026

This evidence records the red-first checks and the final checks for the
Department Management Rules tab. The existing project `SelectInput` controls
for Category and Status remain in the form; no new dropdown component was
introduced.

## PHP red test before adoption

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\department-rule-red-20261217.txt tests/Feature/Fields/FieldDepartmentRuleTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:00.992, Memory: 88.00 MB

There were 4 failures:

1) Tests\\Feature\\Fields\\FieldDepartmentRuleTest::test_the_registry_names_the_rule_tenant_and_write_routes
Failed asserting that null is not null.

2) Tests\\Feature\\Fields\\FieldDepartmentRuleTest::test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_rule
Failed asserting that 201 is identical to 422.

3) Tests\\Feature\\Fields\\FieldDepartmentRuleTest::test_the_real_create_and_update_routes_save_rule_answers
Failed asserting that null is identical to 'Rule owner note'.

4) Tests\\Feature\\Fields\\FieldDepartmentRuleTest::test_cross_tenant_rule_access_and_role_and_sensitive_rules_hold
Failed asserting that 404 is identical to 201.

Tests: 4, Assertions: 13, Failures: 4.
```

## Frontend red test before adoption

Command:

```text
node --import tsx lib/organization/department-rule-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: Department rule custom fields
    # Subtest: renders the required field, blocks an empty create, and sends the answer with the rule
    not ok 1 - renders the required field, blocks an empty create, and sends the answer with the rule
      error: 'timed out waiting for the rule custom field'
    # Subtest: renders the edit field and sends a changed answer with the rule update
    not ok 2 - renders the edit field and sends a changed answer with the rule update
      error: 'timed out waiting for the rule edit custom field'
    1..2
not ok 1 - Department rule custom fields
1..1
# tests 2
# pass 0
# fail 2
```

## Final focused and regression checks

PHP focused command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\department-rule-php-focused-20261217.txt tests/Feature/Fields/FieldDepartmentRuleTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:00.876, Memory: 88.00 MB

OK (4 tests, 33 assertions)

finished with exit 0
```

Frontend focused command:

```text
node --import tsx lib/organization/department-rule-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: Department rule custom fields
    # Subtest: renders the required field, blocks an empty create, and sends the answer with the rule
    ok 1 - renders the required field, blocks an empty create, and sends the answer with the rule
    # Subtest: renders the edit field and sends a changed answer with the rule update
    ok 2 - renders the edit field and sends a changed answer with the rule update
    1..2
ok 1 - Department rule custom fields
1..1
# tests 2
# pass 2
# fail 0
```

Scoped TypeScript command:

```text
node node_modules/typescript/bin/tsc -p C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\field-settings\_evidence\tools\tsconfig.fs-scoped.json
```

Raw output: no stdout; exit 0.

Checklist command raw output:

```text
rows: 212 | {'NOT APPLICABLE': 118, 'DONE': 24, 'NOT REACHED': 70} | by rule: {'A4': 24, 'registry': 24, 'B': 70, 'A2': 18, 'A3': 5, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

Combined PHP command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\department-rule-php-combined-20261217.txt tests/Feature/Fields/FieldDepartmentRuleTest.php tests/Feature/Fields/FieldDepartmentPolicyTest.php tests/Feature/Fields/FieldDepartmentTest.php tests/Feature/Fields/FieldChecklistTest.php tests/Feature/Fields/FieldRegistryTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:08.616, Memory: 100.00 MB

OK (28 tests, 957 assertions)

finished with exit 0
```

No migration, DDL, JSON column, db3 write, browser run, full-project
regression, mutation run, deploy rehearsal, merge, or push was performed for
this slice.
