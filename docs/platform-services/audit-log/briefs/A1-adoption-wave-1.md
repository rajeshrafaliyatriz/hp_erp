# A1: adoption wave 1, rich audit events for the highest-value flows (hp_erp back end)

Read first: `briefs/AGENT-RULES.md` (never commit, never `git add`; dev database only), `CONTRACT.md` sections 2 to 4 (the write path), `app/Domain/Audit/Audit.php` and `AuditEntry.php` (the builder), `Catalogue/People.php` and `Adopt/EmployeeChanges.php` (the pattern: one catalogue entry per type, one `Audit::event` call inside the business transaction), `Domain/Audit/ChangeSet.php` (how a field is classified and how a catalogue entry overrides it), and `Docs/platform-services/audit-log/00-PROGRESS.md` section 0. The owner delegated every decision to me: decide small things yourself and report them.

## Why

A new "coverage floor" (`App\Domain\Audit\Floor\ChangeFloor`, registered globally) now records ONE coarse line ("X made a change in Leave: Bulk decision") for every successful change request that wrote no event of its own. This wave replaces the coarse line with a real event (who, which record, what changed in words, before and after where it is a field) for the flows where the detail matters most. A request that writes its own event makes the floor stay silent: you do not need to touch the floor.

## The routes (route universe: `_evidence/coverage/route-universe-dev.json`, find by `uri`)

1. `POST api/organization/modules` (Api\Organization, tblgroupwise_rights_g2g): which modules an organisation may use. Type `rights.module_access_changed` (matches the `rights.*` fail-closed pattern: the audit row is part of the action, so write it INSIDE the transaction and do not swallow its exception). Record which modules were switched on or off, by name.
2. `POST api/import-users` (`importUsers`): ONE event for the batch, `import.users_imported`, with counts (created, updated, skipped, failed), the file name and the organisation; never row contents. Fail open.
3. `POST|PUT|DELETE api/user-signup[/{id}]` (Api\signup_api): `user.created`, `user.updated`, `user.deleted` (the first and third are in `audit.fail_closed`: write them inside the transaction, no try/catch). Fields: only non-secret ones (name, e-mail masked by the classifier, role, status). A password is NEVER passed; the classifier drops it anyway, so do not rely on that.
4. `POST api/school-setup` (create an organisation): `organization.created` with the name (the event belongs to the NEW organisation as tenant; say so in the code comment).
5. `POST|DELETE api/departments-management/{id}/employees` (assign and unassign employees): `employee.department_assigned` / `employee.department_unassigned`, one event per employee moved, `subjectUser` = the employee, before and after department as references.
6. `POST api/shifts/assign`: `attendance.shift_assigned`, per employee, before and after shift.
7. Leave (Api\Leave): `POST api/leave/requests/bulk-decision` (one event per request decided, `leave.decided` already exists as a type name used elsewhere: reuse the SAME type string if the old writers use it, else `leave.request_decided`), `POST api/leave/requests/{id}/cancel`, `DELETE api/leave/requests/{id}`, `POST|PUT|DELETE api/leave/leave-types[/{id}]`, `PATCH api/leave/leave-types/{id}/status`, `PUT api/leave/allocations`, `PUT api/leave/roles`, `PUT api/leave/workflow`. The configuration saves (`allocations`, `roles`, `workflow`) record before and after for the setting that changed, in words.
8. Money (HRMS ledger): `POST api/ledger/salary-payments` and `DELETE api/ledger/salary-payments/{id}`: `payroll.salary_payment_recorded` / `payroll.salary_payment_reversed`. The AMOUNT is `changed_only` (the log says an amount was recorded, not how much): override the field classification in the catalogue entry exactly as `ChangeSet` allows; read it first.

If a route turns out not to exist, to be dead, or already to write an audit event, say so in the report and skip it (do not invent). If a controller file shows as modified in `git status` before you start (another session's work), do NOT edit it: list it as skipped with the reason. NEVER edit: `authController.php`, `EmployeeDirectoryController.php`, `RoleSettingsController.php` (my uncommitted hunks), `app/Services/Events/*`, `AuditEntry.php`, `AuditEnrichment.php`, `AuditContext.php`, `Floor/*`, `config/audit.php`, `bootstrap/*`, `routes/*`.

## How

- New catalogue file `app/Domain/Audit/Catalogue/Adoption.php` (the catalogue loads every file in that folder; a type may be defined in ONE file only; run `grep -rn "'<type>'" app/Domain/Audit/Catalogue` before you add). Each entry: `module` (a key of `config('audit.modules')`: `rbac`, `hrms`, `leave`, `payroll`, `attendance`, `import`, `organization`), `sub_module`, `tier` (`security` for rights and users, else `business`), `label`, `subject`, `summary` (tokens `{actor} {subject} {old:f} {new:f} {with:k|default}`), `fields` for before/after (type reference/status/date/number/text, `kind` status/assignment/relationship where it fits).
- In the controller: put the `Audit::event(...)->tenant()->actor()->subject()->change()->with()->idempotency()->write()` call INSIDE the business transaction, after the business write succeeded, with an idempotency key built from an id the write produced (never a timestamp). Use the RESOLVED identity the controller already has for tenant and actor; never read them from the request body. Do not add a try/catch around the audit call. If the controller has no transaction, wrap the business write and the audit call in `DB::transaction(...)` (check that the controller does not already return mid-way and that nothing in it needs autocommit, e.g. DDL).
- Keep each edit minimal and in the file's style; do not reformat. A bulk operation writes one event per affected record up to 200; above that, one event with the count (say so in `with`).
- Per-file safety: `php -l` after every edit.

## Tests (small)

`tests/Unit/Audit/AuditAdoptionTest.php`: for every NEW type, assert it is in the catalogue exactly once, has module/tier/label/summary, every `ref` it names exists in `config('audit.references')`, no field is named like a secret, and a sample `Audit::event(type)` with sample values on sqlite (copy the `setUp` of `AuditCoreTest`) renders the expected sentence; plus that `rights.module_access_changed` and `user.created`/`user.deleted` fail closed and the rest fail open. Run `php vendor/bin/phpunit tests/Unit/Audit` (17 tests today, must stay green) and, for each controller you edited, any existing test that names it (`grep -rln "<ControllerName>" tests`). No full suite. Do NOT seed or use the sentinel organisations 99301/99302 (another agent has them): I will run the real-stack proof myself after you finish.

## Report (`_evidence/adoption/A1-REPORT.md`, at most 450 words)

A table: route | event type | file and lines changed | transaction (existing or added) | fail mode | skipped and why. Then: tests run and results; every decision; what is NOT done. Last file: `_evidence/adoption/A1_DONE.txt`.
