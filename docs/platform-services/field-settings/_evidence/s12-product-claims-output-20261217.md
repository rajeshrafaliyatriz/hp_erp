# S12 `g2g_product_claims` closure — 2026-12-17

Status: `DONE` as a census closure (`NOT APPLICABLE`, rule `A3`). This is not a product-field adoption: the current source has no g2gv0 form or frontend writer for the claim record.

## Named needs and source read

Read only the next checklist row and the named current readers/routes:

- Census row: `g2g_product_claims`, organisation `sub_institute_id`, `POST api/outreach/claims`, `PUT api/outreach/claims/{id}`, and no create/edit form file.
- Laravel `OutreachClaimsController` has the backend index/store/update routes. They resolve `sub_institute_id` from `resolveApiIdentity()` and are not a current g2gv0 form.
- g2gv0 `services/outreach/gate-service.ts` has only the approved-claims `GET /outreach/claims` reader. Its source comment says this screen does not propose or approve claims; no current POST/PUT caller or claim form was found.

Therefore no tenant-owned user-facing record can currently be resolved for Field settings. No registry entry, guard entry, RecordPolicy adapter, hook, section, or invented UI was added. The existing project dropdown UI remains unchanged.

## Red-first output

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-product-claims-red-20261217.txt tests/Feature/Fields/FieldChecklistTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:01.245, Memory: 82.00 MB

There was 1 failure:

1) Tests\Feature\Fields\FieldChecklistTest::test_product_claim_candidate_is_closed_when_no_frontend_form_or_writer_exists
Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-'NOT APPLICABLE'
+'NOT REACHED'

C:\Users\MILAN\Downloads\hp_erp\tests\Feature\Fields\FieldChecklistTest.php:121

FAILURES!
Tests: 7, Assertions: 720, Failures: 1.

finished with exit 1
```

## Smallest change and green output

The explicit `NO_FRONTEND_FORM` map now contains only this row-specific A3 reason. The generated census artifacts were regenerated.

Generator raw output:

```text
rows: 212 | {'NOT APPLICABLE': 117, 'NOT REACHED': 75, 'DONE': 20} | by rule: {'A4': 23, 'B': 75, 'A2': 18, 'registry': 20, 'A3': 5, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-product-claims-green-20261217.txt tests/Feature/Fields/FieldChecklistTest.php tests/Feature/Fields/FieldRegistryTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:02.253, Memory: 86.00 MB

OK (15 tests, 838 assertions)

finished with exit 0
```

Verified: no migration, JSON column, db3 access, product code change, or new dropdown UI. Unverified: full PHP/frontend regression, mutation proof, fresh browser proof for Outreach Claims, MariaDB 10.1/db3, remaining S12 rows, S13-S20, and reviewer/CI outcome.
