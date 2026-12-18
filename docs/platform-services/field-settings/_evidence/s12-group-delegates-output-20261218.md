# S12 `group_delegates` decision evidence — 2026-12-18

## Scope

The census candidate named `group_delegates` as a business record, but source inspection found that it is a technical pointer created and maintained by `App\\Services\\Group\\GroupDelegates` when a group administrator enters a branch. The Employee Directory form and all listed Employee Directory write routes operate on `tbluser`; none authors or updates a `group_delegates` row. There is no user-authored g2gv0 form for this table, so adding a registry entry or a custom-field guard would create an unsupported record contract.

## Red-first test

Command:

```text
php artisan test tests/Feature/Fields/FieldChecklistTest.php --filter=group_delegate_pointer
```

Raw output:

```text

   FAIL  Tests\\Feature\\Fields\\FieldChecklistTest
  ⨯ group delegate pointer is closed when no user authored record form or writer exists                          0.54s  
  ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────  
   FAILED  Tests\\Feature\\Fields\\FieldChecklistTest > group delegate pointer is closed when no user authored record f…   
  Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-'NOT APPLICABLE'
+'NOT REACHED'

  at tests/Feature/Fields/FieldChecklistTest.php:151
    147▕     {
    148▕         $row = current(array_filter($this->csv('_evidence/checklist.csv'), static fn (array $item): bool => $item['record_table'] === 'group_delegates'));
    149▕ 
    150▕         $this->assertIsArray($row);
  ➜ 151▕         $this->assertSame('NOT APPLICABLE', $row['verdict']);
    152▕         $this->assertSame('A3', $row['rule']);
    153▕         $this->assertStringContainsString('technical pointer', strtolower($row['reason']));
    154▕     }
    155▕ }

  1   tests/Feature/Fields/FieldChecklistTest.php:151


  Tests:    1 failed (3 assertions)
  Duration: 0.92s
```

## Change and generator check

The census checklist classifier now has one explicit `group_delegates` A3 closure. No field registry, guard, migration, or frontend form was added.

Command:

```text
python docs/platform-services/field-settings/_evidence/census/make_checklist.py
```

Raw output:

```text
rows: 212 | {'NOT APPLICABLE': 120, 'DONE': 28, 'NOT REACHED': 64} | by rule: {'A4': 24, 'registry': 28, 'A2': 18, 'A3': 7, 'B': 64, 'A1': 71}
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\CHECKLIST.md
wrote C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\_evidence\checklist.csv
```

## Final check

Command:

```text
php artisan test tests/Feature/Fields/FieldChecklistTest.php
```

Raw output:

```text

   PASS  Tests\\Feature\\Fields\\FieldChecklistTest
  ✓ every entity of the census has exactly one row                                                               0.33s  
  ✓ every row has a verdict and says why                                                                         0.08s  
  ✓ the registered records are exactly the ones that are done                                                    0.09s  
  ✓ the readable checklist is the one made from the rows                                                         0.10s  
  ✓ the jobrole task candidate is closed when no frontend form or writer exists                                  0.08s  
  ✓ the jobrole candidate is closed when only read only lookups exist                                            0.09s  
  ✓ product claim candidate is closed when no frontend form or writer exists                                     0.08s  
  ✓ product master candidate is closed when no frontend form or writer exists                                    0.09s  
  ✓ user profile master is closed as administration settings                                                     0.09s  
  ✓ group delegate pointer is closed when no user authored record form or writer exists                          0.09s  

  Tests:    10 passed (717 assertions)
  Duration: 1.31s
```

## Limits

This closes the census classification only. A fresh browser run, full regression suite, mutation tests, live MariaDB/db3 state, deployment, and production runtime behavior were not run or changed.
