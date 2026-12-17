# S12 `tbluserprofilemaster` closure — 2026-12-17

Status: `DONE` as a census closure (`NOT APPLICABLE`, rule `A4`). This is not a product-field adoption: the current g2gv0 surface is administration-only role configuration.

## Named needs and source read

Read the next checklist row and its named current page/routes, then read the existing role settings surface:

- Census row: `tbluserprofilemaster`, organisation `sub_institute_id (NULL allowed)`, `POST api/organization/setup/roles`, `PUT api/organization/roles/{id}`, and `app/organization/setup/page.tsx` as the setup container.
- g2gv0 `app/organization/setup/page.tsx` exposes a button that provisions the platform's nine standard roles; it has no role-record input form.
- g2gv0 `components/settings/sections/roles-access-section.tsx` is the current administration table. Its editable controls save only `data_scope`, landing page, and email-notification settings through `PUT /organization/roles/{id}`.
- Laravel `OrganizationSetupController` provisions standard platform vocabulary through `StandardRoles`; `RoleSettingsController` tenant-scopes the existing profile and validates only those administration settings.

The table is tenant-owned, but the current screen does not author a user/business record. Its values are platform administration settings, so Field settings custom answers do not apply. No registry entry, guard entry, RecordPolicy adapter, hook, section, migration, JSON column, or new dropdown UI was added.

## Red-first output

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-role-profile-red-20261217.txt tests/Feature/Fields/FieldChecklistTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:01.371, Memory: 84.00 MB

There was 1 failure:

1) Tests\Feature\Fields\FieldChecklistTest::test_user_profile_master_is_closed_as_administration_settings
Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-'NOT APPLICABLE'
+'NOT REACHED'

C:\Users\MILAN\Downloads\hp_erp\tests\Feature\Fields\FieldChecklistTest.php:131

FAILURES!
Tests: 8, Assertions: 724, Failures: 1.

finished with exit 1
```

## Smallest change and green output

The checklist generator now has one explicit `ADMINISTRATION_ONLY` entry for `tbluserprofilemaster`, returning rule A4 with the source-backed reason above. The generated census artifacts were regenerated.

Generator raw output:

```text
rows: 212 | {'NOT APPLICABLE': 118, 'NOT REACHED': 74, 'DONE': 20} | by rule: {'A4': 24, 'B': 74, 'A2': 18, 'registry': 20, 'A3': 5, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

Command:

```text
python -u docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py D:\dev\field-role-profile-green-20261217.txt tests/Feature/Fields/FieldChecklistTest.php tests/Feature/Fields/FieldRegistryTest.php
```

Raw output:

```text
PHPUnit 11.5.55 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: C:\Users\MILAN\Downloads\hp_erp\phpunit.xml

Time: 00:02.406, Memory: 86.00 MB

OK (16 tests, 842 assertions)

finished with exit 0
```

Verified: only checklist classification, generated census artifacts, evidence, progress and log changed; no product behavior, migration, JSON column, db3 access, or UI changed. Unverified: full PHP/frontend regression, mutation proof, fresh browser proof for Role & Access, MariaDB 10.1/db3, remaining S12 rows, S13-S20, and reviewer/CI outcome.
