# S12 workflow entity slice — raw evidence — 17 December 2026

Scope: `gtm_workflows` only, the next NOT REACHED census row after the two competency slices. The form is the existing g2gv0 `BuilderDrawer`; custom answers use the existing `CustomFieldsSection` / `DynamicField` / native project dropdown control.

## Red-first PHP feature test

Command:

```text
php artisan test tests/Feature/Fields/FieldGtmWorkflowTest.php --no-coverage
```

After correcting the test-only `DB` import, before the registry/guard implementation:

```text
   FAIL  Tests\Feature\Fields\FieldGtmWorkflowTest
  ⨯ the workflow registry names its tenant and write routes
  ⨯ the real create route refuses a missing required answer before creating a workflow
  ⨯ the real create route saves a valid answer with the workflow
  ✓ a workflow from another organisation cannot be updated

  Attempt to read property "table" on null
  Expected response status code [422] but received 201.
  Failed asserting that null is identical to 'Owner approval required'.

  Tests: 3 failed, 1 passed (14 assertions)
  Exit code: 1
```

This is **verified** red evidence: the registry was absent, the real POST was not stopped by a missing required answer, and the supplied answer was not persisted.

## Red-first frontend form test

Command:

```text
node --import tsx --test lib/workflows/workflow-custom-fields.test.tsx
```

Before the `BuilderDrawer` hook and section were added:

```text
TAP version 13
# Subtest: workflow custom fields
    # Subtest: renders the existing dropdown control and sends its answer with a new workflow
    not ok 1 - renders the existing dropdown control and sends its answer with a new workflow
      failureType: 'testCodeFailure'
      error: 'the workflow form renders the project dropdown control'
      code: 'ERR_ASSERTION'
1..1
# tests 1
# pass 0
# fail 1
```

This is **verified** red evidence: the real workflow drawer did not render the organisation's dropdown field.

## Checklist generator

Command:

```text
python -I Docs/platform-services/field-settings/_evidence/census/make_checklist.py
```

Raw output:

```text
rows: 212 | {'NOT APPLICABLE': 114, 'NOT REACHED': 80, 'DONE': 18} | by rule: {'A4': 23, 'B': 80, 'A2': 18, 'registry': 18, 'A3': 2, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

The generated row is **verified** as DONE (registry) with Add/Edit proven and Page/List/Filter/Download/Import/Report explicitly NOT BUILT.

## Green PHP checks

Command:

```text
php artisan test tests/Feature/Fields/FieldGtmWorkflowTest.php tests/Feature/Fields/FieldChecklistTest.php tests/Feature/Fields/FieldRegistryTest.php --no-coverage
```

Raw output:

```text
   PASS  Tests\Feature\Fields\FieldGtmWorkflowTest
  ✓ the workflow registry names its tenant and write routes
  ✓ the real create route refuses a missing required answer before creating a workflow
  ✓ the real create route saves a valid answer with the workflow
  ✓ a workflow from another organisation cannot be updated

   PASS  Tests\Feature\Fields\FieldChecklistTest
  ✓ every entity of the census has exactly one row
  ✓ every row has a verdict and says why
  ✓ the registered records are exactly the ones that are done
  ✓ the readable checklist is the one made from the rows

   PASS  Tests\Feature\Fields\FieldRegistryTest
  ✓ the registry as shipped is healthy and holds exactly the registered records that could carry a field
  ✓ every registered record is in the generated census
  ✓ the older hand kept list of tables agrees with the registry until the older screens are retired
  ✓ an entry with no owner check a missing table or a bad guard is reported
  ✓ a request is matched to its guard entry by method and route and nothing else
  ✓ the rules are built from the registry and a typo fails closed
  ✓ the employee rule mirrors the hosts own gate
  ✓ a menu right rule asks the same matrix as the crm routes

  Tests: 16 passed (844 assertions)
  Exit code: 0
```

These results are **verified**. The required missing answer produced 422 with no workflow row; the valid answer was saved with the workflow; another organisation's workflow could not be updated; registry and generated checklist checks passed.

## Green frontend check

Command:

```text
node --import tsx --test lib/workflows/workflow-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: workflow custom fields
    # Subtest: renders the existing dropdown control and sends its answer with a new workflow
    ok 1 - renders the existing dropdown control and sends its answer with a new workflow
    # Subtest: sends a changed custom answer with an existing workflow update
    ok 2 - sends a changed custom answer with an existing workflow update
    1..2
ok 1 - workflow custom fields
1..1
# tests 2
# pass 2
# fail 0
```

This is **verified** jsdom evidence for both create and edit payloads and for reuse of the project dropdown control.

## Scoped TypeScript check

Command:

```text
$raw = @(node node_modules/typescript/bin/tsc --noEmit --pretty false 2>&1); $hits = $raw | Select-String -Pattern 'app/platform-services/workflow/_components/automations/builder-drawer.tsx|services/gtm/workflows.ts|lib/workflows/workflow-custom-fields.test.tsx'; if ($hits) { $hits; exit 1 }; 'exit=0'
```

Raw output:

```text
exit=0
```

This is **verified** for the changed g2gv0 workflow source/test paths. The unfiltered project typecheck still reports unrelated pre-existing errors in intelligence-center and signals files; those are **unverified as a full-project green state** and were not changed.

## Boundaries

- **Verified:** no production migration, JSON column, organisation override, push, deploy, email, SMS, or message was used.
- **Verified:** the organisation is taken from the token by the existing workflow controller and field guard; the frontend sends no organisation id.
- **Read:** policy choice follows the existing GTM route split: administrator/executive view, administrator edit.
- **Not verified:** live browser proof for this workflow drawer, full regression, mutation proof, MariaDB 10.1/db3, later S12 entities, and S13-S20.
