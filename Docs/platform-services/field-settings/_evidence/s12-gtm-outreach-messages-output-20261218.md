# S12 `gtm_outreach_messages` evidence — 18 December 2026

This slice adopts the existing GTM Outreach message dialogs for organisation custom fields. The existing Account and Contact native `<select>` controls remain unchanged; no new dropdown UI was added. No migration, JSON column, db3 write, email, SMS, push, merge, deploy, or PR was performed.

## Red-first runs

### PHP feature test before implementation

Command:

```text
C:\xampp\php\php.exe artisan test --colors=never tests/Feature/Fields/FieldGtmOutreachMessageTest.php
```

Raw output:

```text
FAIL Tests\Feature\Fields\FieldGtmOutreachMessageTest
3 failures:
registry names... ErrorException Attempt to read property "table" on null
create route expected 422 got 201
create/edit save answer null expected "Review with the owner"
Tests: 3 failed (9 assertions), Duration 1.15s
```

The first two fixture corrections added the outreach automation and marketing migrations because the real host route reads those existing tables/columns. They were test-fixture corrections, not application changes. The output above is the valid red behavior run against the complete fixture.

### Frontend test before implementation

Command:

```text
node --import tsx --test lib/gtm/outreach-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: Outreach message custom fields
    # Subtest: renders the shared custom section in the existing message dialog and sends its answer with the draft
    not ok 1 - renders the shared custom section in the existing message dialog and sends its answer with the draft
      ---
      duration_ms: 5049.502
      failureType: 'testCodeFailure'
      error: 'timed out waiting for the outreach custom field'
      code: 'ERR_ASSERTION'
      name: 'AssertionError'
      operator: 'fail'
      ...
1..1
# tests 1
# pass 0
# fail 1
```

## Smallest change made

- Added the `gtm_outreach_messages` registry and legacy platform-services allowlist entries, with token-owned `sub_institute_id` scope, existing administrator/executive policy, and guards for create, edit, and submit routes.
- Added the shared `useCustomFields` hook and `CustomFieldsSection` to the existing New message and editable message dialogs.
- Sent `custom_fields` in the same GTM create/PATCH request; required answers are validated before the host request and server field errors are applied to the shared section.
- Added the GTM service payload type and one frontend jsdom test. Existing Account and Contact dropdowns were not replaced or added to.
- Added the census surface matrix and regenerated the checklist.
- The sequence bulk-submit route remains a lifecycle action without one record id or a custom-field form, so it was not given a record guard that could not safely identify a record.

## Final checks

### PHP focused checks

Command:

```text
C:\xampp\php\php.exe artisan test --colors=never tests/Feature/Fields/FieldGtmOutreachMessageTest.php tests/Feature/Fields/FieldRegistryTest.php tests/Feature/Fields/FieldChecklistTest.php
```

Raw output:

```text
   PASS  Tests\Feature\Fields\FieldGtmOutreachMessageTest
  ✓ the outreach message registry names the existing message screens and write routes                            0.35s
  ✓ the real create route refuses a missing required answer before creating a message                            0.16s
  ✓ the real create and edit routes save the answers with the message                                            0.16s

   PASS  Tests\Feature\Fields\FieldRegistryTest
  ✓ the registry as shipped is healthy and holds exactly the registered records that could carry a field         0.12s
  ✓ every registered record is in the generated census                                                           0.12s
  ✓ the older hand kept list of tables agrees with the registry until the older screens are retired              0.10s
  ✓ an entry with no owner check a missing table or a bad guard is reported                                      0.11s
  ✓ a request is matched to its guard entry by method and route and nothing else                                 0.10s
  ✓ the rules are built from the registry and a typo fails closed                                                0.11s
  ✓ the employee rule mirrors the hosts own gate                                                                 0.10s
  ✓ a menu right rule asks the same matrix as the crm routes                                                     0.11s

   PASS  Tests\Feature\Fields\FieldChecklistTest
  ✓ every entity of the census has exactly one row                                                               0.09s
  ✓ every row has a verdict and says why                                                                         0.09s
  ✓ the registered records are exactly the ones that are done                                                    0.09s
  ✓ the readable checklist is the one made from the rows                                                         0.09s
  ✓ the jobrole task candidate is closed when no frontend form or writer exists                                  0.09s
  ✓ the jobrole candidate is closed when only read only lookups exist                                            0.09s
  ✓ product claim candidate is closed when no frontend form or writer exists                                     0.09s
  ✓ product master candidate is closed when no frontend form or writer exists                                    0.09s
  ✓ user profile master is closed as administration settings                                                     0.09s
  ✓ group delegate pointer is closed when no user authored record form or writer exists                          0.09s

  Tests:    21 passed (877 assertions)
  Duration: 2.61s
```

### Frontend focused check

Command:

```text
node --import tsx --test lib/gtm/outreach-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: Outreach message custom fields
    # Subtest: renders the shared custom section in the existing message dialog and sends its answer with the draft
    ok 1 - renders the shared custom section in the existing message dialog and sends its answer with the draft
      ---
      duration_ms: 3453.3526
      ...
    1..1
ok 1 - Outreach message custom fields
  ---
  duration_ms: 3454.4506
  type: 'suite'
  ...
1..1
# tests 1
# pass 1
# fail 0
# cancelled 0
# skipped 0
# todo 0
# duration_ms 4723.0749
```

### Census generator

Command:

```text
C:\Python313\python.exe docs/platform-services/field-settings/_evidence/census/make_checklist.py
```

Raw output:

```text
rows: 212 | {'NOT APPLICABLE': 120, 'DONE': 29, 'NOT REACHED': 63} | by rule: {'A4': 24, 'registry': 29, 'A2': 18, 'A3': 7, 'B': 63, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

### Scoped TypeScript

Command:

```text
node node_modules/typescript/bin/tsc -p C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\field-settings\_evidence\tools\tsconfig.fs-scoped.json
```

Raw output:

```text
lib/signals/outreach-model.ts(119,151): error TS2322: Type '"region_country"' is not assignable to type '"region" | "product" | "sub_product" | "icp"'.
lib/signals/outreach-model.ts(119,178): error TS2322: Type '"region_state"' is not assignable to type '"region" | "product" | "sub_product" | "icp"'.
lib/signals/outreach-model.ts(119,201): error TS2322: Type '"region_city"' is not assignable to type '"region" | "product" | "sub_product" | "icp"'.
```

The new outreach component, service, and test produced no TypeScript errors in this run. The three errors are in the pre-existing imported Signals model and remain unverified as unrelated baseline errors; this slice does not change that file.

### Diff hygiene

`git diff --check` completed with no whitespace errors in either repository. Git emitted only line-ending normalization warnings for existing Windows-working-tree files.

## Senior review answers before commit

(a) Organisation scope: verified in the PHP feature test and read in source: the registry uses `sub_institute_id`; the real route derives the organisation from the authenticated token; the frontend sends no organisation id.

(b) MariaDB 10.1 / absent column: verified for this change: no migration, DDL, or JSON column was added; the host table is not altered. Live MariaDB behavior is unverified.

(c) Other readers: read in source: `OutreachController`, the GTM service, the existing MessagesPanel, the shared custom-field hook/section, registry tests, and the census generator. Existing Account/Contact dropdown callers remain unchanged.

(d) Failed test before the change: verified: the PHP red run had 3 failures and the frontend red run timed out waiting for the custom field; neither expectation was weakened.

(e) Not run: full PHP/frontend regression, fresh browser proof, mutation proof for this slice, MariaDB 10.1/db3 checks, deploy rehearsal, CI/reviewer result, remaining S12 rows, S13-S20.

(f) Files outside the named product/evidence paths: verified: only this slice's explicit hp/g2 files, checklist outputs, agentic-CRM progress line, evidence, and append-only log are intended. Shared-session modified files were not staged or edited. No push, merge, deploy, reset, stash, force, email, SMS, or chat operation was performed.

## Limits

Verified: focused PHP behavior, frontend create-dialog behavior, registry/checklist consistency, generator output, and diff hygiene. Unverified: full regression, browser rendering, mutation coverage, live schema behavior, db3, deployment, merge, push/PR, and CI.
