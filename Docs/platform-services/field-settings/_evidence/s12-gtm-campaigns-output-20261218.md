# S12 `gtm_campaigns` evidence - 18 December 2026

This slice adopts the existing GTM Campaigns create/edit dialog for organisation custom fields. The existing Kind, Owner, Segment, and Industry pack project `Select` controls remain unchanged; no new dropdown UI was added. No migration, JSON column, db3 write, email, SMS, push, merge, deploy, or PR was performed.

## Red-first runs

### PHP feature test before implementation

Command:

```text
C:\xampp\php\php.exe artisan test --colors=never tests/Feature/Fields/FieldGtmCampaignTest.php
```

Raw output:

```text
FAIL Tests\Feature\Fields\FieldGtmCampaignTest
4 failures:
registry ... Attempt to read property "table" on null
required create expected 422 got 201
valid create answer null expected "Approved by the owner"
role/sensitive test expected 201 got 404
Tests: 4 failed (12 assertions), Duration 1.38s
```

The failing test was written before the registry, guards, and form wiring. The final test keeps the real route, row assertions, tenant isolation, role restriction, and sensitive-field behavior.

### Frontend test before implementation

Command:

```text
node --import tsx --test lib/gtm/campaign-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: GTM campaign custom fields
    # Subtest: renders the shared custom section in the existing campaign dialog and sends its answer with create
    not ok 1 - renders the shared custom section in the existing campaign dialog and sends its answer with create
      ---
      duration_ms: 6017.469
      error: 'timed out waiting for the campaign custom field'
      ...
    1..1
not ok 1 - GTM campaign custom fields
1..1
# tests 1
# pass 0
# fail 1
```

## Smallest change made

- Added the `gtm_campaigns` registry and legacy platform-services allowlist entries, with token-owned `sub_institute_id` scope, the existing administrator/executive policy, and guards for campaign create, member add, and campaign PATCH.
- Added the shared `useCustomFields` hook and `CustomFieldsSection` to the existing Campaign Form dialog for create and edit. The existing project `Select` controls were preserved.
- Sent `custom_fields` in the same GTM create/PATCH request; required answers are validated before the host request and server field errors are applied to the shared section.
- Added PHP and jsdom coverage, the census surface matrix, and the scoped TypeScript manifest.

## Final checks

### PHP focused checks

Command:

```text
C:\xampp\php\php.exe artisan test --colors=never tests/Feature/Fields/FieldGtmCampaignTest.php tests/Feature/Fields/FieldGtmOutreachMessageTest.php tests/Feature/Fields/FieldRegistryTest.php tests/Feature/Fields/FieldChecklistTest.php
```

Raw output:

```text
   PASS  Tests\Feature\Fields\FieldGtmCampaignTest
  ✓ the campaign registry names the existing campaign write routes                                               0.36s
  ✓ the real create route refuses a missing required answer before creating a campaign                           0.21s
  ✓ create and edit save the answer with the campaign                                                            0.15s
  ✓ another organisation cannot update a campaign and role and sensitive rules hold                              0.16s

   PASS  Tests\Feature\Fields\FieldGtmOutreachMessageTest
  ✓ the outreach message registry names the existing message screens and write routes                            0.13s
  ✓ the real create route refuses a missing required answer before creating a message                            0.13s
  ✓ the real create and edit routes save the answers with the message                                            0.15s

   PASS  Tests\Feature\Fields\FieldRegistryTest
  ✓ the registry as shipped is healthy and holds exactly the registered records that could carry a field         0.12s
  ✓ every registered record is in the generated census                                                           0.11s
  ✓ the older hand kept list of tables agrees with the registry until the older screens are retired              0.13s
  ✓ an entry with no owner check a missing table or a bad guard is reported                                      0.12s
  ✓ a request is matched to its guard entry by method and route and nothing else                                 0.12s
  ✓ the rules are built from the registry and a typo fails closed                                                0.11s
  ✓ the employee rule mirrors the hosts own gate                                                                 0.12s
  ✓ a menu right rule asks the same matrix as the crm routes                                                     0.12s

   PASS  Tests\Feature\Fields\FieldChecklistTest
  ✓ every entity of the census has exactly one row                                                               0.12s
  ✓ every row has a verdict and says why                                                                         0.10s
  ✓ the registered records are exactly the ones that are done                                                    0.11s
  ✓ the readable checklist is the one made from the rows                                                         0.11s
  ✓ the jobrole task candidate is closed when no frontend form or writer exists                                  0.10s
  ✓ the jobrole candidate is closed when only read only lookups exist                                            0.10s
  ✓ product claim candidate is closed when no frontend form or writer exists                                     0.09s
  ✓ product master candidate is closed when no frontend form or writer exists                                    0.09s
  ✓ user profile master is closed as administration settings                                                     0.10s
  ✓ group delegate pointer is closed when no user authored record form or writer exists                          0.10s

  Tests:    25 passed (907 assertions)
  Duration: 3.41s
```

### Frontend focused check

Command:

```text
node --import tsx --test lib/gtm/campaign-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: GTM campaign custom fields
    # Subtest: renders the shared custom section in the existing campaign dialog and sends its answer with create
    ok 1 - renders the shared custom section in the existing campaign dialog and sends its answer with create
      ---
      duration_ms: 2814.7259
      ...
    1..1
ok 1 - GTM campaign custom fields
  ---
  duration_ms: 2815.4894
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
# duration_ms 4156.5832
```

### Census generator

Command:

```text
C:\Python313\python.exe docs/platform-services/field-settings/_evidence/census/make_checklist.py
```

Raw output:

```text
rows: 212 | {'NOT APPLICABLE': 120, 'DONE': 30, 'NOT REACHED': 62} | by rule: {'A4': 24, 'registry': 30, 'A2': 18, 'A3': 7, 'B': 62, 'A1': 71}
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

No campaign-related TypeScript error was reported. The three errors are in the pre-existing imported Signals model and remain unverified as unrelated baseline errors; this slice does not change that file.

### Diff hygiene

`git diff --check` completed with no whitespace errors in both repositories. Git emitted only line-ending normalization warnings for existing Windows-working-tree files.

## Senior review answers before commit

(a) Organisation scope: verified in the PHP feature test and read in source: the registry uses `sub_institute_id`; the real campaign controller derives the organisation from the authenticated token; the frontend sends no organisation id.

(b) MariaDB 10.1 / absent column: verified for this change: no migration, DDL, or JSON column was added; the host campaign table is not altered. Live MariaDB behavior is unverified.

(c) Other readers: read in source: `CampaignController`, `routes/gtm.php`, the campaign service, `CampaignsView` / `CampaignFormDialog`, the shared custom-field hook/section, registry tests, and the census generator. Existing campaign Select controls remain unchanged.

(d) Failed test before my change: verified: the red PHP run had 4 failures and the red frontend run timed out waiting for the custom field before implementation; neither expectation was weakened. A post-implementation frontend fixture failure was corrected by adding the existing detail-response fixture required by the page's normal create flow.

(e) Not run: full PHP/frontend regression, fresh browser proof, mutation proof for this slice, MariaDB 10.1/db3 checks, deploy rehearsal, CI/reviewer result, remaining S12 rows, S13-S20.

(f) Files outside the named product/evidence paths: verified: only this slice's explicit hp/g2 files, generated checklist outputs, progress, agentic-CRM progress, evidence, and append-only log are intended. Shared-session modified files were not staged or edited. No push, merge, deploy, reset, stash, force, email, SMS, or chat operation was performed.

## Limits

Verified: focused PHP behavior, frontend campaign create-dialog behavior, registry/checklist consistency, generator output, and diff hygiene. Unverified: full regression, browser rendering, mutation coverage, live schema behavior, db3, deployment, merge, push/PR, CI/reviewer outcome, remaining S12 rows, and S13-S20.

**Not verified:** full PHP/frontend regression, mutation proof, fresh GTM Campaigns browser proof, MariaDB 10.1/db3, deploy rehearsal, remaining S12 rows, S13-S20, and reviewer/CI outcome.
