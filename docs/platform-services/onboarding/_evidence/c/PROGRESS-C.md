# Track C (catalogue content): progress

Resume here. Scratch files of this track are in this folder (prefix `c_`). Never run git add/commit/stash/checkout/reset/push. Dev DB (`mysql` = 202.47.117.220, database hp_erp, MariaDB 10.11.9) READ ONLY: every query below is a SELECT or SHOW.
Last updated: 2026-12-21, track finished (all deliverables written and run).

## Deliverables and state

| # | Deliverable | State |
|---|---|---|
| 1 | Research on dev, evidence in this folder | done |
| 2 | 8 journey files `app/Domain/Onboarding/Catalogue/Journeys/*.php` (61 steps: organization 6, hrms 9, talent 9, lms 8, competency 9, task 6, crm 8, platform 6) | done |
| 3 | `tests/Unit/Onboarding/CatalogueIntegrityTest.php` | done: 15 tests, 1144 assertions, OK (`phpunit-integrity-final.txt`); 4 planted defects all caught |
| 4 | `app/Console/Commands/OnboardingVerifyCatalogue.php` | done: dev run 61 steps, 0 problems, 6 notes (`verify-catalogue-dev-final.txt`); never run against live or db3 |
| 5 | `Docs/platform-services/onboarding/CATALOGUE.md` | done |
| 6 | Final report | in the last message of the session |

## Tools in this folder (all read-only)

- `c_q.php "<SELECT/SHOW>" [connection]`: one read-only query, JSON lines.
- `c_cols.php [--conn=x] table...`: columns from information_schema, one line per table.
- `c_rights_matrix.php` -> `rights-matrix-by-role.jsonl`: for every menu row (status 0 and 1), how many dev profiles of each RoleKey hold view/add/edit (same precedence as `MenuRight::can`; role from `RoleKey::fromProfile`).
- `c_show_matrix.php <menu ids>`: compact view of that file (`role view/add/edit(profiles)`).
- `c_audience_check.php` -> `audience-check.txt`: for every step, how many dev profiles of each audience role hold the gate's right.
- `c_usercol_check.php` -> `usercol-check-dev.txt`: proves a per-user column holds real user ids of the same organisation.
- `c_load_catalogue.php`: builds the catalogue and prints one line per step with copy lengths.
- `c_make_snapshots.php` -> `schema-snapshot.json` (56 tables, every column and type, from information_schema on dev) and `links-snapshot.json` (297 menu rows). Re-run it whenever a journey changes, then re-run the test.
- `c_oracle.php` -> `oracle-final.txt`: two-source check (catalogue proof versus a hand-written SQL count) for organisations 14, 3, 6, 7, 1 and 999999: 494 evaluations, 0 mismatches.
- `menu-rows-active.txt`: every `tblmenumaster_g2g` row with status 1, not deleted (202 rows). `all-tables-overview.txt`: all 719 base tables of dev with approximate row counts and flags for tenant / deleted_at / status / user_id columns.

## Key queries and results (all on dev, 21 Dec 2026)

| Question | Query (shortened) | Result |
|---|---|---|
| Which host? | `select @@hostname, version()` and `config('database.connections.mysql.host')` | web.triz.co.in, 10.11.9-MariaDB, host 202.47.117.220 |
| Menu rows | `select count(*), sum(status=1) from tblmenumaster_g2g` | 296 rows, 202 with status 1 |
| Platform rows | `select ... where access_link like '/platform-services%'` | 15 rows, ALL status 0 (communication 513, my-workflows 511, add-process 515, fields-configuration 516, my-approvals 518, event-bus 402, whats-coming 406, workflow?module=* 312, 317, 322, 327, 332, 337, 441); also `/documents` 418 and `/settings?s=audit` 403 are status 0 |
| Roles | `select role_key, count(*) from tbluserprofilemaster group by role_key` | administrator 29, employee 32, hr_manager 19, department_head 13, auditor 8, executive 8, hr_executive 8, recruiter 8, reporting_manager 8, NULL 9 (2 tenants) |
| Provisioning seeds | read `TenantProvisioner` and `SchoolSetupController::DEFAULT_MENU_RIGHTS` | org_details gets name, industry, email, mobile (not address); administrator gets rows 12, 13, 22, 23, 304, 223, 34, 154; employee only the dashboard |
| Tables with no organisation column | `all-tables-overview.txt`, flag `tenant=0` | s_jobrole, document_type, crm_picklist_values, task_management_workstreams, task_management_project_members, crm child tables, and others; `hrms_weekdays` DOES have `sub_institute_id` (CONTRACT section 0 calls it global) |
| Task status values | `select status, count(*) from task group by status` | PENDING 3144, COMPLETED 1033, IN-PROGRESS 174, NULL 145, ON HOLD 21, IN PROGRESS 8 |
| Posting status | `talent_job_postings` | enum Active, Draft, Closed, Inactive, Requested; dev: Active 8, Draft 1, Inactive 125 |
| Expense claim status | `hrms_expense_claims` | draft, submitted, approved, paid, rejected, cancelled |
| Course status | `sub_std_map` | status 1 = 94 published, 0 = 3 |
| Field settings | `g2g_field_meta` | 27 rows with NULL origin, 1 row origin 99501 (a custom field) |
| Legacy departments | departments per tenant | tenants 9, 10, 14: 185, 76, 98 rows with no creator and no timestamps |
| Events | `g2g_event` by type | 145 types, almost all on one organisation: not used as proof |

## Decisions taken (and why)

- No `Proof::event` anywhere: event rows exist for only a few organisations; the tables prove the same actions.
- Personal steps use the person's own `created_by` / `user_id` / `employee_id` / `owner_id` column, each proved to hold real user ids (`usercol-check-dev.txt`). `document_library.owner_id` is NOT reliable (66 of 166), so `created_by` is used.
- `task_management_projects.project_kind` is not used (may not be on every host); a Support project therefore counts as a project (known limit in CATALOGUE.md).
- Platform gates are hidden rows (status 0). The journey is written as the contract says (each step gated by its own platform row); the verify command and the integrity test accept status 0 for the `platform` journey only and say so. The engine must do the same: OPEN QUESTION 1 in CATALOGUE.md.
- Copy uses British spelling (organisation), straight quotes only, no curly apostrophes.

## If a journey changes

1. Edit the journey file. 2. `php Docs/platform-services/onboarding/_evidence/c/c_make_snapshots.php`. 3. `bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Unit/Onboarding/CatalogueIntegrityTest.php`. 4. `php artisan onboarding:verify-catalogue --no-ansi`. 5. `php Docs/platform-services/onboarding/_evidence/c/c_oracle.php`. 6. Update CATALOGUE.md (the test fails if a step key is missing from it).
