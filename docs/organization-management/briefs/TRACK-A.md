# Track A brief: the Employee record back end (hp_erp, branch Milan-2)

You are a build agent. You write code, tests and migration files in `d:\Vivek Work\laravel\hp_erp`. Work alone inside your file list (`CONTRACT.md` section 1, row A). Other tracks edit other files in the same working tree at the same time.

## Read first, in this order
1. `docs/organization-management/CONTRACT.md` (all of it; it is the agreement) and `02-CROSSWALK.md`.
2. `docs/organization-management/_evidence/E2-backend-crosswalk.md` (back-end facts with file and line; they were read by an agent and some were re-checked by the integrator; re-read the line yourself before you rely on it).
3. `docs/agentic-crm/DB-RULES.md` (migration rules for MariaDB 10.1 on live).
4. `docs/organization-management/_original/TASK-AS-PASTED.md`: you serve points 1, 4, 7, 9, 10, 11 and 12 (the owner's words, with the reasoning in 02-CROSSWALK).

## Patterns to copy (read them, then write in the same style)
- A small module with its own provider and route file: `app/Providers/MasterSetupServiceProvider.php`, `routes/geo.php`, `app/Http/Controllers/Api/Geo/GeoController.php`.
- How a controller gets the caller and tenant from the token: `GeoController`, `DocumentLibraryController::forEmployee`, `EmployeeDirectoryController::resolveApiIdentity`.
- Viewer rules: `app/Support/SubjectAuthority.php` (`HR_ELEVATED`, `RECORD_OWNERS`, `PEOPLE_MANAGERS`, `RECORD_READERS`) and `AuditViewer::canViewHistoryOf`. Reuse them; do not copy their logic.
- The Audit catalogue and adoption: `app/Domain/Audit/Adopt/EmployeeChanges.php`, `Catalogue/People.php`, `Catalogue/Organization.php`, `ChangeSet.php`, `config/audit.php`. Find how a catalogue file is registered and how an event is recorded from a controller.
- Tests that call a real controller on in-memory tables with sentinel tenants: `tests/Feature/EmployeeOptionsScopeTest.php`, `tests/Feature/EmployeeDirectoryExperienceTest.php`; the route-map style: `tests/Feature/GeoApiTest.php`. `phpunit.xml` runs sqlite in memory.

## Deliverables, in this order (finish and prove each before the next)
1. **Migrations** (CONTRACT 2.1, 2.2, 2.3): three files named `2027_01_27_100000_…`, `…100100_…`, `…100200_…`. Guarded with `information_schema` through one small helper in your domain (not `Schema::hasTable`). No foreign keys. A working `down()`. Proof: run each on the local scratch MariaDB (see below) with `--path=` and `--pretend` first, then for real, then `SHOW COLUMNS`/`SHOW CREATE TABLE`, then `migrate:rollback --path=… --step=1`, then run it again (repeatable). Save the outputs in `docs/organization-management/_evidence/trackA-migrations.txt`. Run `vendor/bin/phpunit --filter MariaDb101SafetyTest` and keep the result.
2. **Options** (CONTRACT 2.5, 4.1) and `resources/data/locations/dial-codes.json` (copy `docs/organization-management/_evidence/dial-codes.json` byte for byte).
3. **Access** class: one place that answers "may this caller read this person" and "may this caller write", from the token; it returns the right HTTP refusal (CONTRACT 3). Every new controller uses it.
4. **Emergency contacts** (4.2): service, controller, validation exactly as written, primary rule, limit 5, audit events (`employee.emergency_contact_*`; details carry the relationship and `is_primary` only: never the name, number or e-mail).
5. **Responsibility** (4.3): the level reader and writer (`PUT …/level`) and the responsibilities list (limit 20). The level number comes from `s_level_responsibility`; the write stores the lowest row id of that level in `tbluser.subject_ids`. Audit `employee.level_changed` with level names before and after.
6. **Reporting** (4.4): manager, method (with `is_listed`/`other_value`), chain (stop at a loop, at most 5), direct reports (active people, at most 50, plus the full count), and the constant `manager_receives` with a comment naming the files it was read from (E2 section 4: leave `ResolvesLeaveAuthority`, expense claims, advances, travel).
7. **Certificates** (4.5): the merged reader. Include the person's own NULL-tenant `lms_certificates` rows; join Library index copies to their source item through `source_system`/`source_table`/`source_id` and do not list them twice; state `expiring` within 60 days; no silent "your own". Read how `LmsLearningController::certificates` computes `expiry_state` and keep the same meaning.
8. **History** (4.6): the merged reader over the audit store, `s_mobility_transfers` and `org_designation` with the de-duplication rule, names instead of ids, `hidden` for personal fields, `recorded_since` per group, cursor paging of 30. Find the audit store's table and columns yourself (start from `AuditController::history`). The new catalogue declarations are in deliverable 9.
9. **Shared patches** (CONTRACT 5), last, once, as small diffs, then re-read your own diff line by line: `EmployeeDirectoryController`, `DocumentLibraryController`, `tbluserController`, Audit `Catalogue/People.php` (+ your new `Catalogue/EmployeeRecord.php` registered where the others are), `Routes/Hrms.php`; and change the label "Centre" at `People.php:34` to "Center" (decision D8). For each, run the existing tests that cover that file (find them with grep: tests mentioning `EmployeeDirectoryController`, `DocumentLibraryController`, `EmployeeChanges`, `Catalogue`) and keep the output. If a patch would need more than a few lines or could change behaviour other modules depend on, stop and describe it in your report instead of making it.
10. **Report** at `docs/organization-management/_evidence/reports/TRACK-A-REPORT.md` (format in CONTRACT 0.9) and a short summary as your final message.

## Tests you must write (targeted; do not run the whole suite)
- Per new route, a four-probe test generated from one list: own record 200, a person of another tenant 404, a caller with no right 403 (a manager of someone else, a plain employee for a write), no token 401. Use sentinel tenant ids (for example 91001 and 91002).
- Emergency contacts: validation (every rule in 4.2, including +91 with 9 digits), primary rule, limit 5 gives 409, delete promotes the oldest, another person's contact id gives 404, audit entry has no name/number.
- Responsibility: level from a stored row id that is not the lowest id of its level; from a comma list `"33,34"`; from a value that matches no row (returns null, no error); `PUT level` stores the lowest id; `null` clears.
- Certificates: NULL-tenant LMS row of this person is listed; an LMS row of another person with NULL tenant is not; index copies are not listed twice; non-HR viewer of another person gets 403.
- History: a department change made through `update()` and its `s_mobility_transfers` row within two minutes are one item; address changes appear with `hidden:true`; the transfer reason is hidden from a manager and shown to HR; `recorded_since` is null when nothing exists; nothing is invented for an employee with no entries.
- Directory patches: unknown keys come back in `data.ignored`; `country_code` saves and rejects `XX`; `show()` redacts for a viewer who is not self, HR or manager; a manager change emits `employee_reporting_line.changed`; the legacy edit returns a response, not an exception, for an employee with no job role.

## Local scratch database (optional, for migrations)
MariaDB 10.11 on 127.0.0.1:3399, database `hp_erp_om`, user `root`, empty password, strict mode (already running; do not start or stop it). Give the connection only through the environment of the one command, for example:
`APP_ENV=testing APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3399 DB_DATABASE=hp_erp_om DB_USERNAME=root DB_PASSWORD= CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php artisan migrate --pretend --path=database/migrations/<file>.php`
The repo creates no `tbluser`; create the minimal stub your migration needs by hand in that database (`CREATE TABLE tbluser (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, pincode VARCHAR(20) NULL)`), and say so in your report. Never connect to any other host.

## Route diff (proof that only the intended routes are new)
After the routes exist: `php artisan route:list --json` with throwaway environment variables (as above, sqlite in memory) and compare with `C:\Users\vivek\AppData\Local\Temp\claude\s\874180747743\scratchpad\routes-before.json` (3,151 routes). Save the diff to `_evidence/trackA-route-diff.txt`. Only the routes of CONTRACT section 4 may be new.

## Rules
- Do not run `git add`, `commit`, `push`, `checkout`, `stash`, `reset`. Do not format files you did not write (Pint `--test` and `pint <your files>` only).
- Do not edit `routes/api.php`, `bootstrap/providers.php`, any front-end file, or Track C's files.
- No password, token or real address in any file. Nothing is applied to dev or live.
- Messages shown to people are plain sentences, no table names or ids.
- If the contract is wrong or impossible somewhere, build the nearest safe thing, and list the departure first in your report.
