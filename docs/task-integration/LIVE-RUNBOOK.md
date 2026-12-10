# Live runbook — linked tasks (NOT executed; every step below that writes needs the owner's "go")

Written 8 Dec 2026. Live = the `live` connection (db3, 128.199.17.97, MariaDB 10.1.48, not strict). Dev already has both migrations. Nothing here was run on live: the only live access in this work was SELECT.

## 0. What ships, in the order it must reach a host
1. **Back end** (hp_erp `Milan-2` -> `main`, owner merges): the new classes load by autoload, no `composer dump-autoload` needed beyond a normal deploy. New config files `config/task_links.php` and `config/task_link_sources.php` (if the host caches config, run `php artisan config:clear` then `config:cache`).
2. **Migrations** (live, one at a time, after the back end is deployed): 
   - `2027_01_10_094000_create_task_links_table.php`
   - `2027_01_10_094100_add_source_completed_at_to_task_links.php`
3. **Front end** (g2gv0 `milan1` -> `main`, owner merges): Vercel build. The new Pick up panel stays hidden until step 5 (the queue answers `enabled:false`).
4. **The switch** `TASK_LINKS_ENABLED=true` in the live `.env`, then `php artisan config:clear` (and `config:cache` if used). Until then nothing linked happens and every screen behaves as before.

Why this order: the code is inert while the switch is off, and `LinkedTaskService::enabled()` also checks that the `task_links` table exists, so a host with the code but without the migration answers "not switched on" instead of failing. The time-zone fix (A6), the edit-form fix (A7) and the project link (A2) need no migration and no switch.

## 1. Before touching live (SELECT only; safe now)
- `SELECT migration FROM migrations WHERE migration LIKE '%task_links%'` must return 0 rows.
- `SHOW TABLES LIKE 'task_links'` must return nothing.
- Dump nothing: the migrations only create a new table and add one nullable column to it; no existing table is changed.
- Check the scheduler really runs on live (the dev scheduler had not run for 63 days): the 10-minute safety net `tasks:sync-crm-assignments` and `crm:tickets-escalate-sla` depend on it. The immediate path (a terminable middleware after every successful CRM / calendar write) does not.

## 2. Probe, then migrate (owner's "go")
Per DB-RULES: first a scratch-table probe on live with the same DDL (create `zz_probe_task_links`, `SHOW CREATE TABLE`, drop it), because live is MariaDB 10.1 and not strict. The DDL uses `BIGINT UNSIGNED`, `VARCHAR(40)`, `TIMESTAMP NULL DEFAULT NULL` (so the first timestamp column does not gain `ON UPDATE` while `explicit_defaults_for_timestamp = 0`), two UNIQUE keys of at most 176 bytes (limit 767 on this row format), no foreign keys, no JSON. Then:

```
php artisan migrate --database=live --path=database/migrations/2027_01_10_094000_create_task_links_table.php
php artisan migrate --database=live --path=database/migrations/2027_01_10_094100_add_source_completed_at_to_task_links.php
```
Never run `migrate --database=live` unscoped (the hosts record different migrations). After each: `SHOW CREATE TABLE task_links` against the dev result in `Docs/agentic-crm/_evidence/task-integration-2026-12-08/db-task-links-dev-after.txt`, and add a row to `DB-CHANGELOG.md`. Rollback: each file's `down()` removes only what its `up()` made.

## 3. Switch on, then look before backfilling
1. Set `TASK_LINKS_ENABLED=true`, clear config.
2. **Dry run, read-only:** `php artisan tasks:sync-crm-assignments --tenant=6 --all` (the default is a dry run). It prints, per type and per person, how many tasks it WOULD create and the largest single-person load. On 8 Dec dev and live both showed about 255 open assigned records, nearly all owned by one person. Decide with the owner whether that backfill is wanted.
3. Only then `... --all --apply` (one transaction per organisation, safe to re-run, never overwrites). Without `--all`, only records changed in the last day are picked up, which is what the scheduled run and the middleware do.

## 4. Support
- The Pick up panel lists open, unassigned tickets of the caller's organisation. It does not need any Support module right. Support's menu is opened for organisation 6 only; other organisations simply see an empty queue.
- Live has 2 tickets (both assigned) and dev has none: expect an empty queue on live until someone logs a ticket without an assignee.

## 5. Checks after the switch (all read-only)
- Run `Docs/task-integration/v1-structural-checks.sql` (every row must be 0) through the read-only runner.
- Open My Tasks as an Employee: a lead assigned to them appears as a task with a "From CRM lead" link.

## 6. Rollback
- Fast: `TASK_LINKS_ENABLED=false` and clear config. Existing linked tasks stay as ordinary tasks; nothing reads `task_links`.
- Full: `php artisan migrate:rollback --database=live --path=<each file>` in reverse order (drops the column, then the table).

## 7. Things the owner should know before "go"
- `front_desk\taskController::update` posts the whole task to a hard-coded external webhook on every legacy update. This work does not touch it and never calls it.
- The project `.env` has `N8N_TASK_WEBHOOK_URL` set and `GTM_OUTREACH_SENDING_ENABLED=true`: nothing in this work sends, but a plain `php artisan serve` on that checkout can.
- Old department-only tasks keep a department id in the person column; the read side now interprets it safely. A person id that is also a department id of the same organisation stays ambiguous in old rows.

## 8. Added 8 Dec (night): ongoing responsibilities, the drift report, the report viewer rule
- **Order is unchanged** (back end, the two migrations, front end, then the switch). The ongoing responsibility needs no extra migration: it is the same `task_links` row with the registry key `nature = ongoing` for the `organization` type. Live has no `task_links` table and no older `org_account` links, so nothing has to be folded on live.
- **After the switch, before any backfill, run the two read-only reports and keep the output:**
  - `php artisan tasks:sync-crm-assignments --tenant=<id> --all` (dry run: now also prints "Ongoing responsibilities: N would be created / moved / ended", records gone, the next-7-days event window, and organisations with no academic year - those get NOTHING until an `academic_year` row exists).
  - `php artisan tasks:reconcile-links --tenant=<id>` (zero rows on a fresh switch; use `--fail-on-drift` in any deploy script that must stop on a disagreement).
- **Ongoing responsibilities appear only when an organization has an owner** (the Organization 360 Owner, else the CRM "Assigned to"). `--all --apply` would create one for every owned customer organization on that tenant: look at the count in the dry run first.
- **Report engine:** with the switch on, the Tasks report shows a linked task only to people who may see it; scheduled and e-mailed reports show unlinked tasks only. Each non-administrator viewer has a cache entry of their own for that module. With the switch off, reports are exactly as before.
- **Not data-migrated:** the seeded "All Open Tasks" report row of an existing organisation keeps its old sort (undated tasks first); only a new organisation gets "undated last". Editing the report's sort in the report builder fixes it per organisation.
- **Rollback of the new parts:** the same switch (`TASK_LINKS_ENABLED=false`) turns every ongoing rule, count exclusion, visibility rule and report rule off at once.

## 9. Done on 9 Dec 2026 (the owner's "go") - read this before the switch
- **On db3 (MariaDB 10.1.48), with a scratch-table probe first:** `2027_01_10_094000_create_task_links_table` (batch 515) and `2027_01_10_094100_add_source_completed_at_to_task_links` (batch 516), each with `--path`. `SHOW CREATE TABLE task_links` equals dev; the table has 0 rows. Evidence: `docs/agentic-crm/_evidence/task-integration-2026-12-09/`. Logged as rows 106-108 of `docs/agentic-crm/DB-CHANGELOG.md`.
- **Read-only checks on db3 with the switch forced on in my own process only (nothing written; `task` stayed at 4,254 rows, `task_links` at 0):** the drift report for tenant 6 shows no disagreement; the mirror dry run for tenant 6 would create 248 tasks (22 ongoing responsibilities), 239 of them for user 28.
- **Decisions of 9 Dec:** (1) a CRM task with no real date is due the assignment day + 3 days (`task_links.grace_days`, tickets 0); (2) NO backfill: start from new assignments only (the 248 are not created); (3) the owner turns the switch on himself after the deploy.
- **Order that is left, all the owner's:** deploy the back end that contains the 3-day grace (a small pull request from `Milan-2`), `php artisan config:clear`, set `TASK_LINKS_ENABLED=true`. From then on a CRM record that is assigned or changed gets its task within seconds (the middleware) or 10 minutes (the sweep). That sweep looks at records changed in the LAST DAY only, so on the first run it also picks up records someone touched in the last 24 hours; it does not backfill the rest.
- **Rollback:** `TASK_LINKS_ENABLED=false` and clear config.