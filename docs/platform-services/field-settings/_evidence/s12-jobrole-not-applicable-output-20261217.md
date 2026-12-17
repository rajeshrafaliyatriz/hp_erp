# S12 census closure — `s_user_jobrole` — raw evidence — 17 December 2026

The next checklist row after `s_user_jobrole_task` was `s_user_jobrole`. The source census records no create/edit screen and zero frontend callers for its write routes. Current g2gv0 usages are read-only lookups for recruitment, LMS and AI flows.

## Source read

Command:

```text
rg -n "s_user_jobrole|jobroletaxonomies|JobroleTax|jobrole.*post" app components services hooks lib
```

Relevant raw matches:

```text
lib\ai\services\hp-api.ts:110:    `/table_data?table=s_user_jobrole&filters[industries]=...`
lib\ai\services\hp-api.ts:124:    `/table_data?table=s_user_jobrole&filters[jobrole]=...`
components\domain\talent\recruitment\job-posting-form.tsx:164:      table: 's_user_jobrole',
components\domain\talent\recruitment\job-posting-form.tsx:208:      table: 's_user_jobrole',
```

These are **verified/read** lookup uses. No current form or frontend writer for the listed `POST api/jobroletexonomies` / `PUT|PATCH api/jobroletexonomies/{jobroletexonomy}` routes was found.

## Red-first closure test

Command:

```text
php artisan test tests/Feature/Fields/FieldChecklistTest.php --no-coverage
```

Before the explicit generator closure:

```text
   FAIL  Tests\Feature\Fields\FieldChecklistTest
  ✓ every entity of the census has exactly one row
  ✓ every row has a verdict and says why
  ✓ the registered records are exactly the ones that are done
  ✓ the readable checklist is the one made from the rows
  ✓ the jobrole task candidate is closed when no frontend form or writer exists
  ⨯ the jobrole candidate is closed when only read only lookups exist

  Failed asserting that two strings are identical.
  Expected: 'NOT APPLICABLE'
  Actual:   'NOT REACHED'

  Tests: 1 failed, 5 passed (720 assertions)
  Exit code: 1
```

This is **verified** red-first evidence. The closure expectation was added before the generator exception.

## Generator and green checks

Command:

```text
python -I Docs/platform-services/field-settings/_evidence/census/make_checklist.py
php artisan test tests/Feature/Fields/FieldChecklistTest.php tests/Feature/Fields/FieldRegistryTest.php --no-coverage
```

Raw output:

```text
rows: 212 | {'NOT APPLICABLE': 116, 'NOT REACHED': 78, 'DONE': 18} | by rule: {'A4': 23, 'B': 78, 'A2': 18, 'registry': 18, 'A3': 4, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv

   PASS  Tests\Feature\Fields\FieldChecklistTest
  ✓ every entity of the census has exactly one row
  ✓ every row has a verdict and says why
  ✓ the registered records are exactly the ones that are done
  ✓ the readable checklist is the one made from the rows
  ✓ the jobrole task candidate is closed when no frontend form or writer exists
  ✓ the jobrole candidate is closed when only read only lookups exist

   PASS  Tests\Feature\Fields\FieldRegistryTest
  ✓ the registry as shipped is healthy and holds exactly the registered records that could carry a field
  ✓ every registered record is in the generated census
  ✓ the older hand kept list of tables agrees with the registry until the older screens are retired
  ✓ an entry with no owner check a missing table or a bad guard is reported
  ✓ a request is matched to its guard entry by method and route and nothing else
  ✓ the rules are built from the registry and a typo fails closed
  ✓ the employee rule mirrors the hosts own gate
  ✓ a menu right rule asks the same matrix as the crm routes

  Tests: 14 passed (832 assertions)
  Exit code: 0
```

These results are **verified**. The row is now `NOT APPLICABLE (A3)` with an explicit read-only-lookup reason; no registry entry, guard, migration, JSON column, or invented UI was added.

## Boundaries

- **Verified:** no product runtime behavior, database, token, organisation data, live db3, email, SMS, push, or deploy was used.
- **Not verified:** the next S12 census row, full regression, mutation proof, browser proof for completed modules, MariaDB 10.1/db3, and S13-S20.
