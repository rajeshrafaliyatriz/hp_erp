# S12 — competency career path evidence (17 December 2026)

Scope: `s_competency_career_paths` in `hp_erp` (`Milan-2`) and the existing career-path form in `g2gv0` (`milan1`). The custom-field section uses the existing `CustomFieldsSection` / `DynamicField` / `NativeSelect` family; no new dropdown visual was introduced.

## Red-first outputs

### PHP registry test before the registry entry

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-settings-s12-career-fail-20261217.txt tests/Feature/Fields/FieldCompetencyCareerPathTest.php
```

Raw output:

```text
There was 1 error:

1) Tests\Feature\Fields\FieldCompetencyCareerPathTest::test_the_career_path_registry_names_its_tenant_and_write_routes
ErrorException: Attempt to read property "table" on null

Tests: 1, Assertions: 0, Errors: 1.

finished with exit 2
```

### Checklist test before the census matrix was added

Raw output:

```text
There was 1 failure:

1) Tests\Feature\Fields\FieldChecklistTest::test_the_registered_records_are_exactly_the_ones_that_are_done
Failed asserting that two arrays are identical.
Expected included: s_competency_career_paths
Actual did not include: s_competency_career_paths

Tests: 4, Assertions: 719, Failures: 1.

finished with exit 1
```

The generator then exposed the missing surface matrix, which was added before the green run:

```text
A registered table has no surface matrix in this script: ['s_competency_career_paths']
```

The first PHP functional assertion also failed while locating the dotted JSON key. The raw response was:

```json
{
    "status": 0,
    "success": false,
    "message": "Some custom fields need attention.",
    "data": null,
    "errors": {
        "custom_fields.1": [
            "This field is required."
        ]
    }
}
```

The test-only assertion was corrected to inspect the literal `errors["custom_fields.1"]` key; no product assertion was weakened.

## Green outputs

### Career-path PHP feature test

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:00.811, Memory: 88.00 MB

OK (3 tests, 17 assertions)

finished with exit 0
```

### Generated checklist

```text
rows: 212 | {'NOT APPLICABLE': 114, 'NOT REACHED': 82, 'DONE': 16} | by rule: {'A4': 23, 'B': 82, 'A2': 18, 'registry': 16, 'A3': 2, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

The checklist row is `DONE (registry)` for `s_competency_career_paths`; its matrix proves Add/Edit and marks the remaining surfaces `NOT BUILT`.

### Checklist and registry tests

```text
FieldChecklistTest:
OK (4 tests, 717 assertions)
finished with exit 0

FieldRegistryTest:
OK (8 tests, 105 assertions)
finished with exit 0
```

### Frontend form test

Command: `node --import tsx --test lib/competency/career-path-custom-fields.test.tsx`

```text
TAP version 13
# Subtest: career path custom fields
    # Subtest: renders the required field, blocks an empty create, and sends the answer with the path
    ok 1 - renders the required field, blocks an empty create, and sends the answer with the path
      ---
      duration_ms: 5613.5226
      ...
    1..1
ok 1 - career path custom fields
  ---
  duration_ms: 5614.6022
  type: 'suite'
  ...
1..1
# tests 1
# suites 1
# pass 1
# fail 0
# cancelled 0
# skipped 0
# todo 0
# duration_ms 7285.4633
```

### Scoped TypeScript check

Command: `node node_modules/typescript/bin/tsc -p C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\field-settings\_evidence\tools\tsconfig.fs-scoped.json`

```text
exit=0
```

## Not run / not claimed

- Full Laravel regression, full frontend test suite, mutation tests, and S12 browser proof: not run.
- db3/live MariaDB: not touched.
- No migration or JSON column was added; the PHP feature tests create only in-memory test tables.
- S13–S20 remain unverified and not started.
