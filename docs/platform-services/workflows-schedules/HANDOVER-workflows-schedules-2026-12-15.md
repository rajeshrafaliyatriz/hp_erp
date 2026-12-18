# Handover, Workflows and Schedules, end of 15 Dec 2026

Read `00-PROGRESS.md` section 14 first (it is the current truth; sections 2, 3, 5 and 9 were corrected the same evening). This file only says where things are and what to do next. The 14 Dec handover (`HANDOVER-workflows-schedules-2026-12-14.md`) is history.

**Stop rule:** do not start any other Platform Services menu until the owner says so. Nothing in this file is permission to push, deploy, delete data or touch live.

## Update, 15 Dec night (the owner answered; see `00-PROGRESS.md` 14.10)

- **WS-025 is DONE in code and data:** the strict gate is committed (`40b33d35`); the Administrator Add/Edit/Delete ticks are on dev and db3 (84 rows each; undo: `_evidence/db/ws025_admin_write_ticks.php <mysql|live> undo <before-image>`). It takes effect on live only when the code is deployed. The old text below that says the gate is "in NO commit" is history.
- **The live My workflows menu row is applied** (db3 row 511, 25 Administrator grants, migration batch 540).
- **System jobs writes stay on the view right** (the owner said no).
- **Stage B is approved in principle and the PLAN IS WRITTEN: `STAGE-B-PLAN.md`** (from three read-only inventories, 8 claims checked). Next: the owner's word on the order, then S0 (golden masters) and S1 (the `approval` step and a read-only inbox, as an addition), BEFORE any old engine is touched. Department Process is being changed by the Process Builder session; GTM has its own rules (`docs/agentic-crm/SESSION-RULES.md`).
- **Stage B S0 and S1 are BUILT and committed (15 Dec night, `00-PROGRESS.md` 14.11):** the approval step, the approvals inbox (`/api/platform/automations/inbox`, `.../approvals/{id}/decide`, the screen `/platform-services/my-approvals`), the old engines' characterisation tests. Dev menu row applied (id 518); **db3 menu row waits for the owner's go**; the screen has not been driven in a real browser yet. Next in the plan: a browser pass of My approvals, the owner's decisions (which roles get the door, a deadline), then S2 (Talent onboarding launcher). NOTE: g2gv0 `941a0194` is now on `origin/milan1` (another session pushed it).
- **Still open for the owner:** `auto_decisions_enabled`, WS-021 (only the 7 `ApprovalEngine` points are affected; leave falls back to its settings chain), the live clock (a server person), push and deploy.
- **In this shared checkout never run a plain `git commit`** (it swept in another session's staged line once): use a private index, see 14.10 point 7.

## Where things are (read from git and the databases on 15 Dec, evening)

| Thing | State |
|---|---|
| hp_erp, branch `Milan-2` | equals `origin/Milan-2`: other sessions pushed it, not me; my back-end, T3 repairs, docs and evidence are all in commits |
| g2gv0, branch `milan1` | **1 commit ahead, NOT pushed:** `941a0194`, the whole front end of this work (139 files) |
| WS-025 write gate | in NO commit and NOT in the working tree. Patch `_evidence/t3/ws025-write-gate-PENDING-OWNER-DECISION.patch`, held test `_evidence/t3/Ws025ChainWriteGateTest.php.PENDING`. Way back: `git apply <patch>` then move the test into `tests/Feature/Platform/Ws025ChainWriteGateTest.php`. Only after the owner decides (progress 14.8, point 1) |
| Dev database | six `g2g_automation*` tables, empty of real data; menu row 511 `/platform-services/my-workflows`; **no sentinel rows left** (verified over 489 tables) |
| Live database (db3, MariaDB 10.1.48) | the same six tables, empty; menu row NOT applied; nothing ticks there |
| Servers of mine | none running (8010 and 3010 are free) |
| Other sessions' servers | 8050 and 3050 are theirs: do not stop them |

## What to do next, in this order (each needs the owner's word where it says so)

1. Wait for the owner's decisions (progress 14.8). Do nothing about WS-025, Stage B, the live menu row, the live clock, push or deploy without his word.
2. Embed the panel in the Capability Intelligence, LMS, HR and Performance screens: `AutomationsPanel` takes `module` and `allowedScopes`; those screens are other sessions' files, so ask first. Performance needs a provider class under `app/Domain/Automation/Registry/Providers/` and an entry in `config/automation.php`.
3. Design audits on the rendered screens. Unslop's audit step is DONE (`_evidence/design/unslop-audit-2026-12-15.md`: no slop in my files, three small refinements waiting for the owner's word). Still to run: impeccable's `critique` and `audit`, and the Vercel web-design-guidelines. The screenshots of 15 Dec are in `D:\dev\wf-browser-2026-12-15\`; the browser scripts are `_evidence/browser/` (`wf_browser_lib.cjs`). Fix with a test first; the front-end tests are `node --import tsx --test <file>` from the g2gv0 folder (never `npx`).
4. The "Schedules" launcher entry, its header text and the registry text (`packages/platform-services-core/src/registry.ts` and the launcher): shared files, ask the session that is editing them.
5. A before/after route inventory and a golden-master of the old engines; the whole PHPUnit suite in chunks (always through `bash D:/g2g-wpa1-work/phpunit-lock.sh <files>`).
6. Team and role scopes in a real browser.

## How to repeat the proofs (all on DEV, with throwaway organisations 99201 and 99202)

1. Seed: `php docs/platform-services/workflows-schedules/_evidence/e2e/sentinel_seed.php <session-file OUTSIDE the repo>`.
2. Start my API server on 8010 (`php artisan serve --host=127.0.0.1 --port=8010`); for the browser also `next dev -p 3010` in g2gv0 and the route trick in `wf_browser_lib.cjs` (requests to 8000 are re-routed to 8010).
3. Proofs: `e2e_api.py` (46 + 7 checks), `e2e_failure.py` (24 checks), `e2e_concurrency.py`, `e2e_crash.py`; the scheduler proof is `e2e_scheduler_create.py` (a once-only reminder a few minutes ahead), then stop the web server, then `e2e_scheduler_loop.php <minutes> <log>`, then `e2e_scheduler_read.php <automation id> <since UTC>`.
4. **Never run `php artisan schedule:work` or a plain `schedule:run` on dev:** it would also fire `communications:dispatch`, `reports:send-scheduled`, `gtm:tick` and other sessions' tasks. `e2e_scheduler_once.php` keeps only `automations:tick`.
5. Clean up: stop my servers, `php .../sentinel_cleanup.php`, then `php .../sentinel_cleanup_graph_outbox.php` (the first script misses `g2g_graph_outbox`), then `php .../sentinel_remaining_check.php` (must say `[]`), delete the session file.

## Traps met on 15 Dec

- A heredoc in the shell tool failed several times on long text: write the file with the Write tool and run it.
- `sentinel_cleanup_graph_outbox.php` used to write its before-image under one fixed name and overwrote the first one (fixed: the name has a time stamp now). The 157-row first image is lost; its counts and ids are in `sentinel_cleanup_graph_outbox_output_20261215_first-run_157-rows.txt`.
- Unseen means "not found" (404), not 403: a check that expects 403 for another organisation's or another person's record is wrong.
- The whole-project `tsc` is blocked by another session's generated `.next/dev` file: use `_evidence/resume-2026-12-15/tsconfig.mine.json`.
- The mutation scripts refuse to run while a file changed in the last 90 seconds, and they mutate engine files for minutes: never edit `app/Domain/Automation/**` or start the e2e server while one runs.
- The Field Settings session (hp-erp-6b) will only add new files plus small hunks at the end; it told me it will not touch my files, and it asked me to say if I touch custom fields, the Employee Directory or the employee import (I do not).

## Update, 15 Dec late night, second round (`00-PROGRESS.md` 14.12 and 14.13)

- **Done on the owner's words:** the dead Talent workflow tables are DROPPED on dev and db3 (`_evidence/db/talent_workflow_tables.php`); the My approvals menu row is on db3 (row 513); HR manager, department head and reporting manager hold View + Edit on it (dev 36 rows, db3 55; `_evidence/db/my_approvals_role_door.php` has dry, probe, apply and undo; roles created later do not have it); WS-021 and the automatic-decision switch were decided and built (14.12).
- **"My approvals" is ONE list** (14.13): the workflows' questions (answered on the page) and, read only, what waits in the older engines, each with a link to the screen that decides it. Leave and attendance items follow the leave module's own gate (`LeaveDecisionAuthority`, which USES the module's trait). If the older engines cannot be read the page says so (`older_unavailable`).
- **Commits, local, NOT pushed:** hp_erp `b3984420`, `8b80608b` (and the docs commit that follows them); g2gv0 `f4bf47c0`, `bad4afdc`.
- **Proofs to repeat** (dev, throwaway organisations 99201/99202): `_evidence/e2e/e2e_approval.py` (44 checks), `_evidence/browser/wf_pass_11_my_approvals.cjs`, `wf_pass_11b_my_approvals_scoped.cjs`, `wf_pass_12b_builder_approval.cjs`, the mutation scripts QR-50 to QR-68 and FM-26 to FM-31. For the browser pass you need `older_items_fixture.php seed`; **at the end run `older_items_fixture.php clean` BEFORE `sentinel_cleanup.php`** (the general cleanup does not know the leave tables and the database refuses it). Next 16 allows one dev server per folder: if another session runs one (it did, port 3050), point `WF_WEB` at it and keep your own Laravel on 8010.
- **Read only on both hosts:** `_evidence/db/older_items_probe.php <mysql|live>`.
- **Still open for the owner:** a deadline for an approval question (not built); what to do with the 38 old pending leave steps; the live clock (a server person); push and deploy; the rest of Stage B (S2 to S5, `STAGE-B-PLAN.md`), each after his word.

## Update, 15 Dec evening, safe stop (read this first)

The safe-stop handover with the exact resume point, the verified state of both repositories, both databases and the processes, the owner's instructions and the working style is **`HANDOVER-SAFE-STOP-workflows-schedules-2026-12-15.md`**. It supersedes the "still open" lists above.
