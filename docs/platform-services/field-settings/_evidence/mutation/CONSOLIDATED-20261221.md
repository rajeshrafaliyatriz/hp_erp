# Consolidated mutation record, 21 Dec 2026 (S15)

Each harness breaks one safeguard at a time in the real source, runs the tests that must catch it, expects red, and restores the file byte for byte. Run one after another on 21 Dec 2026, nothing else editing those files (the PHP ones queue on the shared PHPUnit lock).

| Harness | Mutations | Killed | Survivors | Files restored byte for byte |
|---|---|---|---|---|
| `mutate_fields_server.py` (isolation, rights, required, options, guard) | 25 | 25 | none | yes |
| `mutate_fields_server_review.py` (audit, dead tabs, move in section, numbers, older routes adapter) | 9 | 9 | none | yes |
| `mutate_fields_listfilter.py` (list columns and filters) | 12 | 12 | none | yes |
| `mutate_fields_list_frontend.py` | 13 | 13 | none | yes |
| `mutate_fields_review_fixes.py` (editor panel, CSV, Add/Edit employee, Leave, shim) | 49 | 48 | **A2** | yes |
| **Total** | **108** | **107** | **1, equivalent** | yes |

**A2 "Create Employee is available while the questions are still being fetched"** survives by construction: Create is on the last step and Next is disabled while the questions load (mutation A1 is killed), so no person can be on the Review step while they load. The second guard is belt and braces.

**Two false alarms, fixed in the harness, not in the product.** In the full run L1 and L3 reported `ANCHOR PROBLEM`: the lines they mutate now also exist in the Leave type and Holiday code (`services/hrms/leave.ts` three times, `hooks/use-leave.ts` twice), so the one-line anchor was ambiguous and nothing was mutated. Their anchors were made unique (three-line and three-line) and L1 and L3 were re-run alone: both killed, file restored.

**Not covered:** the 11 records adopted in the S12 batch of 21 Dec have the same per-record tests (red first) but no harness of their own; a mutation of `config/fields.php` entries (for example a policy broader than the host's) is not part of any harness yet.
