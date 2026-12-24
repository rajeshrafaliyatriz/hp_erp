# S12 `document_folders` output — 17 December 2026

This evidence records the `document_folders` custom-field adoption. The
existing `SearchableSelect` move-folder control remains in both document
screens; the change adds the shared `CustomFieldsSection` only to the existing
New folder dialogs. No new dropdown UI, migration, DDL, or JSON column was
added.

## PHP red test before adoption

Command:

```text
php artisan test tests/Feature/Fields/FieldDocumentFolderTest.php --no-coverage
```

Raw output after correcting a test-only `view_roles` fixture serialization
error (the first attempt failed in the fixture before reaching the product
assertions):

```text
FAIL Tests\Feature\Fields\FieldDocumentFolderTest
⨯ the registry names the folder tenant policy and all write routes
⨯ the real create route refuses a missing required answer before creating a folder
⨯ the real create and patch routes save folder answers
⨯ folder acl stays tenant bound and field role and sensitive rules hold

Failed asserting that null is not null.
Expected response status code [422] but received 200.
Expected response status code [201] but received 200.
Expected response status code [201] but received 200.

Tests: 4 failed (12 assertions)
```

The `201` expectation was then corrected to the existing folder controller's
actual `200` response; no host behavior was changed. The next red run was the
valid pre-adoption contract failure.

## Frontend red contract test before adoption

Command:

```text
node --import tsx --test lib/organization/document-folder-custom-fields.test.tsx
```

Raw output excerpt:

```text
TAP version 13
# Subtest: Document folder custom fields
    # Subtest: wires the shared field section and validation into both existing folder-create forms
    not ok 1 - wires the shared field section and validation into both existing folder-create forms
      error: The input did not match the regular expression /useCustomFields/
    1..1
not ok 1 - Document folder custom fields
1..1
# tests 1
# pass 0
```

The test was intentionally a source-wiring contract because direct mounting
of these document screens in the Node harness imports the existing
`folder-icon-3d.css`, which the harness cannot parse (`Unexpected token ':'`).
An actual browser render was not claimed.

## Final focused checks

PHP command:

```text
php artisan test tests/Feature/Fields/FieldDocumentFolderTest.php tests/Feature/Fields/FieldRegistryTest.php tests/Feature/Fields/FieldChecklistTest.php --no-coverage
```

Raw output:

```text
PASS Tests\Feature\Fields\FieldDocumentFolderTest
  Tests: 4 passed (36 assertions)
PASS Tests\Feature\Fields\FieldRegistryTest
PASS Tests\Feature\Fields\FieldChecklistTest

Tests: 20 passed (884 assertions)
```

Frontend source-contract command:

```text
node --import tsx --test lib/organization/document-folder-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: Document folder custom fields
    # Subtest: wires the shared field section and validation into both existing folder-create forms
    ok 1 - wires the shared field section and validation into both existing folder-create forms
    1..1
ok 1 - Document folder custom fields
1..1
# tests 1
# pass 1
# fail 0
```

Scoped TypeScript command:

```text
npx tsc --noEmit -p C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\tools\tsconfig.fs-scoped.json
```

Raw output: no stdout; exit 0.

Checklist generator command:

```text
python -I Docs/platform-services/field-settings/_evidence/census/make_checklist.py
```

Raw output:

```text
rows: 212 | {'NOT APPLICABLE': 118, 'DONE': 26, 'NOT REACHED': 68} | by rule: {'A4': 24, 'registry': 26, 'B': 68, 'A2': 18, 'A3': 5, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

## Full Field feature-suite result

Command:

```text
php artisan test tests/Feature/Fields --no-coverage
```

Raw result summary:

```text
Tests: 197 passed, 2 failed (5722 assertions)
Failures:
- FieldCrmGuardTest: gtm_workflows is not present in its pre-existing CRM controller map.
- FieldDefinitionApiTest: pre-existing expected module order omits competency.
```

The two failures are outside this slice's changed product paths; the focused
folder, registry, and checklist checks are green. This full suite is not
claimed green.

## What is not verified

No fresh real-browser run, mutation run, full project regression, MariaDB
10.1/db3 write, live schema check, remote document storage upload/download,
deploy rehearsal, merge, push, or PR creation was performed for this slice.
