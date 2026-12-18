# S12 — competency certification requirement evidence (17 December 2026)

Scope: `s_competency_certification_requirements` in `hp_erp` (`Milan-2`) and the existing `RequirementDialog` in `g2gv0` (`milan1`). The custom-field section uses the existing `CustomFieldsSection` / `DynamicField` / house `Select` controls; no new dropdown visual was introduced.

## Red-first outputs

### PHP feature test before registry adoption

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

There was 1 error:

1) Tests\Feature\Fields\FieldCompetencyCertificationRequirementTest::test_the_certification_requirement_registry_names_its_tenant_and_write_routes
ErrorException: Attempt to read property "table" on null

There were 2 failures:

1) ...test_the_real_create_route_refuses_a_missing_required_answer_before_creating_a_requirement
Expected response status code [422] but received 201.

2) ...test_the_real_create_route_saves_a_valid_answer_with_the_requirement
Failed asserting that null is identical to 'Annual audit owner'.

Tests: 4, Assertions: 14, Errors: 1, Failures: 2.

finished with exit 2
```

### Frontend form test before export/integration

```text
TAP version 13
# Subtest: certification requirement custom fields
    not ok 1 - renders the required field, blocks an empty create, and sends the answer with the requirement
      error: "Element type is invalid: expected a string (for built-in components) or a class/function (for composite components) but got: undefined."
# tests 1
# pass 0
# fail 1
```

After the product integration, one locator-only harness run failed because `DynamicField` labels the input through the shared `Field` `htmlFor` contract rather than an `aria-label`. The test was corrected to use the existing form-order locator; no product assertion was weakened.

## Green outputs

### PHP feature test

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:00.873, Memory: 88.00 MB

OK (4 tests, 20 assertions)

finished with exit 0
```

### Generated checklist

```text
rows: 212 | {'NOT APPLICABLE': 114, 'NOT REACHED': 81, 'DONE': 17} | by rule: {'A4': 23, 'B': 81, 'A2': 18, 'registry': 17, 'A3': 2, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

The generated row is `DONE (registry)` and its surface matrix proves Add through the existing RequirementDialog; Edit and all unsupported list/detail/report surfaces remain explicitly `NOT BUILT`.

### Checklist and registry tests

```text
FieldChecklistTest:
OK (4 tests, 715 assertions)
finished with exit 0

FieldRegistryTest:
OK (8 tests, 108 assertions)
finished with exit 0
```

### Frontend form test

```text
TAP version 13
# Subtest: certification requirement custom fields
    # Subtest: renders the required field, blocks an empty create, and sends the answer with the requirement
    ok 1 - renders the required field, blocks an empty create, and sends the answer with the requirement
      ---
      duration_ms: 6949.6837
      ...
    1..1
ok 1 - certification requirement custom fields
  ---
  duration_ms: 6951.8972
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
# duration_ms 8794.5612
```

### Scoped TypeScript check

```text
exit=0
```

## Not run / not claimed

- Full Laravel/frontend regression, mutation proof, and S12 browser proof: not run.
- db3/live MariaDB: not touched.
- No migration or JSON column was added; the PHP feature test creates only in-memory test tables.
- S12 still has later NOT REACHED entities; S13 import remains owner-gated and was not started.
