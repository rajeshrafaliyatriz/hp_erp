# PR: hp_erp `Milan-2` into `main`: Organisation Management, back end

Compare: https://github.com/rajeshrafaliyatriz/hp_erp/compare/main...Milan-2

## What changes

- **Employee record API (13 new routes, `routes/employee_record.php`, controllers in `app/Http/Controllers/Api/EmployeeRecord/`, logic in `app/Domain/EmployeeRecord/`).** Emergency contacts (list, add, edit, remove; exactly one primary), responsibilities per person with a level 1 to 7, one History list from the Audit Log and business records (names, not ids; "recorded since" date, nothing back-filled), Certificates (Library files, LMS certificates and competency credentials in one list; a download path only where the viewer may fetch it), Reporting (manager and method options, who reports to whom) and one Options endpoint (relationships, dial codes, reporting methods, levels).
- **Organisation profile (3 new routes, `routes/org_profile.php`).** Sister companies can be edited and deleted by id; the profile now keeps the registered address in six parts (the old one-line text is still written for the screens that read it); the logo URL is returned.
- **Small patches to shared files**: `EmployeeDirectoryController` (country code, level must exist, private fields hidden from colleagues in `show()`, `data.ignored` lists keys that were sent and not saved, manager change recorded, transfer recorded in the Audit Log), `tbluserController` (no crash for a person without a job role; an API read of another organisation is refused), `DocumentLibraryController` (`kind=files|certificates|all`; a typed title of 3 to 191 characters is kept), `OrganizationProfileController` (show and save only), Audit catalogue (`People`, `Organization`, new `EmployeeRecord`), `config/audit.php` (`Api\EmployeeRecord` is an HR module).
- **Five migrations, written and rehearsed on a scratch MariaDB 10.11, NOT applied anywhere.**

## Migrations: apply one at a time, only when the owner says so

Always `--pretend` first, always `--path`, never plain `php artisan migrate`.

| File | Adds | Undo |
|---|---|---|
| `2027_01_27_100000_create_employee_emergency_contacts_table` | table `employee_emergency_contacts` | `migrate:rollback --path=<file>` (drops the table and its rows) |
| `2027_01_27_100100_create_employee_responsibilities_table` | table `employee_responsibilities` | same |
| `2027_01_27_100200_add_country_code_to_tbluser` | `tbluser.country_code` CHAR(2) NULL | same (drops the column). On live MariaDB 10.1 an `ALTER TABLE tbluser` briefly locks the table: run it outside working hours |
| `2027_01_27_100300_add_structured_registered_address_to_org_details` | six nullable `registered_*` columns on `org_details` | same |
| `2027_01_27_110000_reorder_organisation_sidebar_rows` | moves 11 Organisation menu rows (sort order, parent, icon) in `tblmenumaster_g2g`, matched by `access_link`; saves a before-image | `migrate:rollback --path=<file>` restores the before-image |

```
php artisan migrate --pretend --path=database/migrations/<file>.php
php artisan migrate --force   --path=database/migrations/<file>.php
```

The sidebar migration is the last one. It refuses to run until it is run with `ORG_SIDEBAR_ACCEPT_REVEALS=1`, because a role that can see a page but not its old folder will newly see that page (the dry run lists each role and organisation). Run its `--pretend` on each host, read the list, and only then run it. Rights rows are never changed; no row gets status 0.

Deploy order: either order works. Before a migration is applied the code still works (readers answer empty, writers answer "This feature is not ready on this server yet"). The front-end PR (`PR-g2gv0.md`) shows one plain sentence when a route is missing.

## Checks run (integrator, 24 Dec 2026; outputs in `docs/organization-management/_evidence/`)

- PHPUnit `tests/Feature/EmployeeRecord`: 420 tests; `tests/Feature/OrgProfile`: 122 tests; `MariaDb101SafetyTest`: 43 tests; `tests/Unit/Audit` and the Audit scope test pass with the `config/audit.php` line. After the merge with `origin/Milan-2` the first two suites were run again: 542 tests, all pass.
- Route diff against the table before the work: 3151 to 3167, 16 added (the 16 above), 0 removed, 0 middleware changed.
- `php -l` on 72 files; Pint on the 59 new files.
- Migrations: pretend, run, run again (no change) and rollback on a scratch MariaDB 10.11.
- Sidebar migration: rehearsed on a scratch copy of the menu table: 11 rows moved, every right identical, undo identical.

## Not verified (please test)

- Nothing was run against dev or live data (no database login was available to the build); every row count and real-save read-back is unverified.
- MariaDB 10.1 (live) itself: the rules are checked by tests of the SQL, not by a 10.1 server.
- The 403 for an API read of another organisation in `tbluserController` `edit()` and `show()` may refuse a group or platform admin or a mobile app that names another organisation on purpose.
- The transfer's new Audit Log line has no test of its own.
- Role rights on the new routes were tested with fakes, not with your real roles.

## Decisions taken by the build (change any of them)

D1 no PIN data is added (a typed, checked PIN field); D2 "multiple responsibilities" = several statements per person with a level; D3 the 7 level definitions stay platform data, nobody edits them; D4 Reporting method is a list (Direct, Matrix) and changes nothing yet; D6 relationships are a fixed list served by one route; D7 Direct Deposit removed; D9/D13 responsibilities shown at role level. The full table is in `docs/organization-management/00-PROGRESS.md`.

## Known follow-ups (not in this PR)

`UserImportController` should refuse `country_code`; email, mobile and birthdate are stored in full in audit rows (suggest `changed_only`); the profile read shows GSTIN and PAN to any signed-in person of the organisation (older behaviour).

🤖 Generated with [Claude Code](https://claude.com/claude-code)
