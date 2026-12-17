# S12 `g2g_integration_credentials` raw evidence — 17 December 2026

Scope: the existing encrypted integration vault. The adopted surfaces are the SMS and WhatsApp delivery settings modals and the central Platform Services credential form. The sender-profile modal is not mapped to this entity because its host row is `smtp_details`, not `g2g_integration_credentials`.

## Red-first PHP check

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-integration-red-php-20261217-v2.txt tests/Feature/Fields/FieldIntegrationCredentialTest.php
```

Raw output before the registry and response-id changes:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:01.016, Memory: 86.00 MB

There were 3 failures:

1) Tests\Feature\Fields\FieldIntegrationCredentialTest::test_the_registry_names_the_vault_and_its_token_owned_write_routes
Failed asserting that null is not null.

2) Tests\Feature\Fields\FieldIntegrationCredentialTest::test_the_sms_route_rejects_a_missing_required_answer_before_writing_the_vault
Expected response status code [422] but received 200.

3) Tests\Feature\Fields\FieldIntegrationCredentialTest::test_the_sms_route_saves_the_answer_with_the_tenant_vault_row
Failed asserting that 0 is greater than 0.

FAILURES!
Tests: 3, Assertions: 10, Failures: 3.

finished with exit 1
```

## Red-first frontend check

Command:

```text
node --import tsx --test lib/settings/integration-custom-fields.test.tsx
```

Raw output before the SMS/central form wiring:

```text
TAP version 13
# Subtest: integration custom fields
    # Subtest: shows the required field, blocks an empty SMS save, and sends the answer
    not ok 1 - shows the required field, blocks an empty SMS save, and sends the answer
      failureType: 'testCodeFailure'
      error: 'timed out waiting for the integration custom field'
1..1
# tests 1
# pass 0
# fail 1
```

## Checklist regeneration

Command:

```text
python -u docs/platform-services/field-settings/_evidence/census/make_checklist.py
```

Raw output:

```text
rows: 212 | {'NOT APPLICABLE': 116, 'NOT REACHED': 76, 'DONE': 20} | by rule: {'A4': 23, 'B': 76, 'A2': 18, 'registry': 20, 'A3': 4, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

## Green PHP checks

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-integration-php-final-20261217-v4.txt tests/Feature/Fields/FieldIntegrationCredentialTest.php tests/Feature/Fields/FieldChecklistTest.php tests/Feature/Fields/FieldRegistryTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:02.309, Memory: 96.00 MB

OK (18 tests, 862 assertions)

finished with exit 0
```

The PHP tests cover the registry, token-owned SMS route, required-answer refusal, vault row and answer persistence, central platform integration route, checklist consistency and the older allowlist. No migration, JSON column, db3 access or secret value was used.

## Green frontend and type checks

Frontend command:

```text
node --import tsx --test lib/settings/integration-custom-fields.test.tsx
```

Raw output:

```text
TAP version 13
# Subtest: integration custom fields
    # Subtest: shows the required field, blocks an empty SMS save, and sends the answer
    ok 1 - shows the required field, blocks an empty SMS save, and sends the answer
    # Subtest: shows the required field in the central credential form and sends it with the vault save
    ok 2 - shows the required field in the central credential form and sends it with the vault save
    1..2
ok 1 - integration custom fields
1..1
# tests 2
# pass 2
# fail 0
```

Type command:

```text
node node_modules/typescript/bin/tsc -p C:\Users\MILAN\Downloads\hp_erp\docs\platform-services\field-settings\_evidence\tools\tsconfig.fs-scoped.json
```

Raw output: no output; exit 0.

The fresh checks are **verified**. Not verified here: a real-browser delivery/integration pass, the full regression suites, mutation proof, MariaDB 10.1/db3 execution, deploy rehearsal and later S12/S13-S20 work.
