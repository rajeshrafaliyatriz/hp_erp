# Chain Track B: final results (25 Dec 2026)

Commands are run from `C:\Users\MILAN\Downloads\hp_erp` (PHPUnit, always `bash D:/g2g-wpa1-work/phpunit-lock.sh <one file>`) and `C:\Users\MILAN\Downloads\g2gv0` (`node --import tsx --test <files>`, `node node_modules/eslint/bin/eslint.js <files>`, `node node_modules/typescript/bin/tsc --noEmit -p .`).

## New or changed safeguards and where they are proved
| What | Test (file, tests/assertions) | Mutation that proves it (mutations.log) |
|---|---|---|
| `gtm:retire-gtm-screens`: dry run writes nothing; apply writes the before-image FIRST then deletes in one transaction; second apply changes nothing; restore round-trips byte for byte; refuses (exit 1, nothing written) for a child row, a saved workflow (event or agent), a task link, a custom field or value, a report (+ schedule, + share), an agent configuration, a run step | tests/Feature/GtmRetireGtmScreensCommandTest.php, 29 tests / 231 assertions | M1 refusals off: 12 tests fail. M2 no image check: 8 fail, incl. "nothing is deleted when the before-image cannot be written". M3 restore skips the agent: 2 fail. M4 look-alike address selected: 6 fail. M5 tenant agent selected: 7 fail. M6 nothing-to-do guard off: 2 fail |
| `2027_02_02_090000_drop_gtm_health_snapshots_and_renewals` (not run on any host): guarded, repeatable, drops only its two tables, `down()` recreates both EMPTY with the original columns and index names | tests/Feature/GtmDropCustomerSuccessTablesMigrationTest.php, 6 tests / 18 assertions | M7 (unique index forgotten in down): 2 fail. M8 (up drops gtm_deals too): 1 fails. M9 (index forgotten): 2 fail |
| No route, middleware, controller, event, trigger phrase, report or agent of Customer Success or Monitoring is left; the audit wording of the removed events is kept | tests/Feature/GtmCustomerSuccessRemovedRoutesTest.php, 11 tests / 88 assertions | M11b (event offered again): 1 fails. M12/M12b (a renewals route again): 3 and 4 fail. M11 first survived: my assertion could not fail (GtmEvents::all() is a list); fixed, re-proved |
| `crm:group-sidebar` can never bring `/gtm/customers`, `/gtm/monitoring`, `/gtm/prospecting`, `/gtm/forecast` back | tests/Feature/CrmGroupSidebarCommandTest.php, 5 tests / 50 assertions | M10 (`/gtm/customers` back in the Sales group): the new guard test fails |
| The retired addresses are redirect pages (307, replace), the only file of their folder, nothing mapped in the content map, the screens and services deleted | g2gv0 lib/gtm-retired-addresses.test.ts, 9 tests | M13 (wrong target), M14 (page renders a screen again), M15 (Renewals group back in labels.ts): each fails the named test |

## Counts before / after for the files I edited (all green unless noted)
G2gAgentRegistrySnapshotTest 6/50 -> 6/49 (18 -> 17 agents); GtmProspectingForecastRemovedRoutesTest 7/49 -> 7/47; FieldRegistryTest 8/186 -> 8/183; CrmAssignmentMirrorRegistryTest 12/1344 -> 12/1287;
CrmAssignmentMirrorLeanTest 13/164 -> 13/159; CrmAssignmentMirrorTest 46/245 -> 46/244; CrmGroupSidebarCommandTest 4/38 -> 5/50; ReportSafetyTest 20/35 -> 20/37 (15 -> 13 reports); GtmEventsTest 5/159 -> 5/149;
InsightServiceTest 12/126 -> 12/122 (23 -> 21 detectors); DataIntegrityEdgeCasesTest 41/9720 -> 39/8256; QueryCountBoundsTest 3/209 -> 3/195; ReadOnlySqlTest 5/30581 -> 5/25785;
TenantIsolationMatrixTest 42/3403 -> 42/3067; RoleScopeMatrixTest 24/206 -> 24/206; OrganisationReferencesScanTest 5/145 -> 5/145; every other Unit/Intelligence file (phpunit-intel) and the five GtmWorkflow* tests are unchanged in counts and green.
Not mine and failing: ForbiddenDataStaticScanTest (2), SchedulerPreflightTest (1, kg:ingest-hr-activity scheduled twice), OutreachMailersGateTest (1, known APP_URL): see 01-work-log.md.
FieldChecklistTest (found by running the whole Fields folder, 42 files): it failed after `gtm_renewals` left config/fields.php, because the Field Settings checklist still called that record DONE. I took its row out of
docs/platform-services/field-settings/_evidence/checklist.csv and census/entities.csv, the dead entry out of census/make_checklist.py and fixed the counts and one note in CHECKLIST.md (211 entities, 42 DONE). Result: OK (10 tests, 667 assertions).
The other 41 files of the Fields folder were green on the first run.
