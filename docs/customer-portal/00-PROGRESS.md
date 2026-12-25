# Customer Portal: progress and resume point

**Resume here.** Read this file, then [PROMPT.md](PROMPT.md), [PLAN.md](PLAN.md) and [CONTRACT.md](CONTRACT.md). Do not redo finished steps.

## Where the work happens

| Thing | Value |
|---|---|
| Back-end worktree (private, detached) | `D:\Vivek Work\laravel\hp_erp_portal` (from `origin/Milan-2` = `d2b4c4ebf`) |
| Front-end worktree (private, detached) | `D:\Vivek Work\next\g2gv0_portal` (from `origin/milan1` = `298cd24e`) |
| Untouched copy for baseline tests | `D:\Vivek Work\laravel\hp_erp_portal_base` (`d2b4c4ebf`) |
| Shared trees | `hp_erp` and `g2gv0`: **never touch** (another session's uncommitted files in `hp_erp`) |
| Publish | push `Milan-2` and `milan1`, fast-forward only; no merge, no deploy, no force |
| Live DB | `db3`, MariaDB 10.1.48: only migrations `2027_02_01_090000`–`090600`; `zz_probe_` scratch table first (DB-RULES), `--pretend`, one `--path` at a time; no data writes; no menu rows |
| Dev DB | 202.47.117.220: `/tmp` disk full (25 Dec), unusable |
| Throwaway rehearsal server | `D:\dev\portal-mariadb101` (official MariaDB 10.1.48, port 3307) |
| Evidence | `D:\dev\portal-evidence` |
| Never | send e-mail/SMS/WhatsApp; print or store secrets or personal data |

Back-end tests need `APP_KEY="base64:..."` in the environment (no `.env` in the worktree).

## Steps

| # | Step | State |
|---|---|---|
| 1 | Fetch, worktrees, docs, contract, baseline tests | done. The full-suite baseline was stopped (slow, and it lacked `APP_KEY`); targeted runs are compared instead |
| 2 | Security fix: `/table_data` | **done**, commit `318998a5b` |
| 3 | Migrations, config, route stubs, pointer registries | done: `abbee153f`; tests updated in `7204e2f7c` |
| 3b | Rehearsal on local MariaDB 10.1.48 | **done**: up, down, up and repeat all pass on a copy of live's 668 table definitions |
| 4 | Three agents: A lifecycle back end, B portal auth/API, C portal screens | A done `e54df69e2`, B done `7581a8714` (both reviewed). C done: front-end worktree commit `e0ce0b0e` (reviewed; upload cap added) |
| 5 | Agent D: G2G screens; integration | running (front-end worktree) |
| 6 | Proof run; then `db3` | back-end proof **done** (API flow on MariaDB 10.1.48, 46 of 46); portal screen pass **done** (25 of 25); **db3 done** (batches 589-595). G2G screen pass after D |
| 7 | Push, compare links, Gujarati report | todo |

## Facts found (checked against code and data, 24–25 Dec)

See the table in [PLAN.md](PLAN.md). Added on 25 Dec: ticket statuses are `Open`, `Wait For Response`, `Closed`; quote stages `Draft, Sent, Accepted, Rejected, Revised, Expired`; invoice stages `Draft, Sent, Paid, Credit Invoice, Cancelled`; task statuses `PENDING, IN-PROGRESS, ON HOLD, COMPLETED`; quote and invoice PDFs write a copy into the document library (the portal must not).

## Decisions

| # | Decision |
|---|---|
| D1 | "Product" is `g2g_product_master` (`product_master_id`); `crm_products` rows are all soft-deleted on live |
| D2 | No "Support Project". One ordinary project per customer product, category `implementation` |
| D3 | Customers see only items published to them (default deny) |
| D4 | Task-to-customer is derived from project, ticket and event links; one optional field otherwise |
| D5 | Portal auth has its own tables; never Sanctum, never `tbluser` |
| D6 | All contacts of a customer see quotes and invoices; staff can switch billing or tickets off per contact |
| D7 | One customer product per deal (unique on tenant + opportunity); a product-project link has no unique key, so a product merge never breaks |
| D8 | Portal invite mail uses the employee-invitation path (`MailSender` + tenant gate): a secret link must not be stored in the message ledger |
| D9 | One login for several suppliers: the same e-mail or mobile at two tenants asks which, only after the password matched |

## Issues found

| # | Issue | State |
|---|---|---|
| I1 | `GET /table_data` answered anonymously: reset tokens, AI keys, database passwords, 2FA secrets and password hashes were readable | fixed in `318998a5b`, **not deployed**; rotate keys and passwords after deploy |
| I2 | Dev DB server disk full | owner's to fix |
| I3 | Wider anonymous `table_data` reads by tenant number (e.g. `crm_contacts`) | report only |
| I4 | The task mentions a screenshot that never arrived | report |

## Tests and evidence

| When | What | Result |
|---|---|---|
| 25 Dec | `TableDataCredentialStoresTest` (new) | 5 pass |
| 25 Dec | existing `/table_data` security tests (with `APP_KEY`) | 344 pass |
| 25 Dec | guard tests: product/organisation/contact pointers, audit routes, send sites | 86 pass after registering the new columns |
| 25 Dec | 40 test files that touch the changed code (1,077 tests) | 10 failures: 9 hard-coded pointer counts and 1 test world without the ticket tables. Fixed; those 6 files then 173 tests, 1 more count, fixed |
| 25 Dec | migration and MariaDB 10.1 safety tests (16 files) | 156 pass |
| 25 Dec | rehearsal: `090000`–`090600` on MariaDB 10.1.48 with live's table definitions, no rows | up, down (668 tables again), up, and re-run with the record cleared: all pass |
| 25 Dec | rehearsal: `090700` (menu) with sample menu and profile rows | one row; rights for the Administrator role only; repeat changes nothing; down removes it |
| 25 Dec | lifecycle, portal access-control, ticket, won-deal and audit tests after integration | 9, 15+3, 59 and 135 pass; 27 pass after adding the Customer Success account step |
| 25 Dec | API flow on MariaDB 10.1.48 with live's structure and invented rows: win deal, start implementation, finish a task, invite, activate, log in by e-mail and mobile, products, timeline, quotes, invoices, both PDFs, FAQ, ticket with file, internal note and customer reply, second organisation, wrong-token calls, portal totals against SQL | 46 of 46 (one first failed because my script used a wrong task address) |
| 25 Dec | portal in a real browser (Chrome, 360 and 1280 px) on the local servers: activate, home, timeline, new request with a file, staff reply, customer reply, invoice and PDF download, help, account, sign out, sign in, wrong password, quote | 25 of 25; no sideways scroll; axe WCAG 2.x A/AA no serious or critical fault; the one console warning is Playwright's screenshot caret style |
| 25 Dec | portal proxy: traversal paths, a staff path, a cross-site write | 404, 404, 403 |
| 25 Dec | front end `tsc` and eslint | 125 errors before and after, none in portal files; eslint clean |
| 25 Dec | `portal:backfill` (dry run, apply, repeat) and `portal:demo` on MariaDB | as described; the demo password is refused when the organisation is not listed (401) |
| 25 Dec | db3: the seven files on `zz_probe_` tables, then applied | 12 statements 0 warnings; 9 new tables empty, 8 new columns, no row changed. [evidence](evidence/db3-schema-2026-12-25.txt) |

## Log

- 25 Dec: plan approved; fetched; worktrees created; task, prompt and plan saved.
- 25 Dec: security fix committed. Contract written. Eight migrations written (none run anywhere).
- 25 Dec: agents started. Rehearsal server: `D:\dev\portal-mariadb101` (server, data, schema). Start it with `mysqld.exe --defaults-file=data\my.ini --bind-address=127.0.0.1 --port=3307` plus live's settings (`sql_mode=NO_ENGINE_SUBSTITUTION`, large prefix, Barracuda, compact default row format). `schema.sql` marks live's 52 `Dynamic` tables, which `SHOW CREATE TABLE` does not print. Database `portal_rehearsal`.
- 25 Dec: end-to-end scripts are in the session scratchpad (seed, flow). Local back end: `php artisan serve --port=8011` from the back-end worktree with `DB_*` and `DB3_*` pointed at the rehearsal server, `DOCUMENTS_DISK=local`, `PORTAL_URL=http://127.0.0.1:3011`.
- 25 Dec: db3 migrations applied. Menu file `090700` not applied.
