# S12 census closure — `s_user_jobrole_task` — raw evidence — 17 December 2026

The next checklist row after `gtm_workflows` was `s_user_jobrole_task`. The handover says a real form must be adopted, but a candidate with no real form must be closed with an A1-A4 reason rather than silently left in Stage B.

## Source census row

Command:

```text
rg -n "s_user_jobrole_task" docs/platform-services/field-settings/_evidence/census/entities.csv docs/platform-services/field-settings/CHECKLIST.md
```

Raw row evidence:

```text
docs/platform-services/field-settings/_evidence/census/entities.csv:118:s_user_jobrole_task,User jobrole task,(no menu row) job-role-tasks,no menu row,s_user_jobrole_task,id,sub_institute_id (NULL allowed),,,,,no,no,no,POST api/job-role-tasks,PUT|PATCH api/job-role-tasks/{job_role_task},not started,candidate (to confirm),api (new front end),business record,job-role-tasks,jobroletaskcontroller,3,0,yes,yes,88151,,,,,,,,model $table (new + save),,1,no front-end caller for any write route; no menu row; organisation column allows NULL,
```

The source census says `write_routes_with_front_end_caller = 0`, has no create/edit screen, and records `no front-end caller for any write route`.

## Removed-route source check

Command:

```text
Get-Content app/api/jobrole-tasks/REMOVED.md
```

Relevant raw source:

```text
# `app/api/jobrole-tasks/route.ts` — REMOVED 2026-08-12

**And nothing called it.** Callers across the frontend: 0.
```

This is **verified/read** evidence that the historical route was not a current form or frontend writer. No form file or current writer was found in the named census paths.

## Red-first closure test

Command:

```text
php artisan test tests/Feature/Fields/FieldChecklistTest.php --no-coverage
```

Before adding the explicit generator closure:

```text
   FAIL  Tests\Feature\Fields\FieldChecklistTest
  ✓ every entity of the census has exactly one row
  ✓ every row has a verdict and says why
  ✓ the registered records are exactly the ones that are done
  ✓ the readable checklist is the one made from the rows
  ⨯ the jobrole task candidate is closed when no frontend form or writer exists

  Failed asserting that two strings are identical.
  Expected: 'NOT APPLICABLE'
  Actual:   'NOT REACHED'

  Tests: 1 failed, 4 passed (716 assertions)
  Exit code: 1
```

This is **verified** red-first evidence. The expectation was not weakened; the generator was changed to close only this explicitly evidenced row.

## Generator and green checks

Command:

```text
python -I Docs/platform-services/field-settings/_evidence/census/make_checklist.py
```

Raw output:

```text
rows: 212 | {'NOT APPLICABLE': 115, 'NOT REACHED': 79, 'DONE': 18} | by rule: {'A4': 23, 'B': 79, 'A2': 18, 'registry': 18, 'A3': 3, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

Command:

```text
php artisan test tests/Feature/Fields/FieldChecklistTest.php tests/Feature/Fields/FieldRegistryTest.php --no-coverage
```

Raw output:

```text
   PASS  Tests\Feature\Fields\FieldChecklistTest
  ✓ every entity of the census has exactly one row
  ✓ every row has a verdict and says why
  ✓ the registered records are exactly the ones that are done
  ✓ the readable checklist is the one made from the rows
  ✓ the jobrole task candidate is closed when no frontend form or writer exists

   PASS  Tests\Feature\Fields\FieldRegistryTest
  ✓ the registry as shipped is healthy and holds exactly the registered records that could carry a field
  ✓ every registered record is in the generated census
  ✓ the older hand kept list of tables agrees with the registry until the older screens are retired
  ✓ an entry with no owner check a missing table or a bad guard is reported
  ✓ a request is matched to its guard entry by method and route and nothing else
  ✓ the rules are built from the registry and a typo fails closed
  ✓ the employee rule mirrors the hosts own gate
  ✓ a menu right rule asks the same matrix as the crm routes

  Tests: 13 passed (828 assertions)
  Exit code: 0
```

These results are **verified**. The row is now `NOT APPLICABLE (A3)` with the reason that no current g2gv0 form or frontend caller exists; no registry entry, guard, migration, JSON column, or jsdom form test was invented for a non-existent screen.

## Boundaries

- **Verified:** no product runtime behavior changed; only the census generator, generated checklist, checklist test, evidence, progress, and log changed.
- **Verified:** no database, db3/live MariaDB, organisation data, token, email, SMS, push, or deploy was used.
- **Not verified:** the next S12 census row, full regression, mutation proof, browser proof for the completed modules, MariaDB 10.1/db3, and S13-S20.
