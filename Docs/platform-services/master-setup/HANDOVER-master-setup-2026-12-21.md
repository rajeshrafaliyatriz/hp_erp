# Master Setup: end-of-day handover, 21 Dec 2026 (safe stop)

Read this first, then `00-PROGRESS.md` (sections 0, 7, 8), then `01-REPORT-GUJARATI.md`, `02-DECISIONS-GUJARATI.md`, `03-USER-GUIDE-GUJARATI.md`. The owner's exact words are in `_original/TASK-AS-PASTED.md`; the approved plan in `PLAN-APPROVED-2026-12-21.md`.

## How far (honest)

About **65% of the whole task**: Stage A (spine, leave engine, payroll counting switch, side-door fixes, central page + HRMS strip + sixth tab in Leave Configuration, wiring ledger, MariaDB 10.1 scan, Gujarati documents) is built, committed and proved in a real browser on DEV (about 95% of Stage A). **db3: 0%. Stage B (other areas): 0 of about 15. Encashment: BLOCKED on four owner answers. Human gates (five unaided people, the owner's walkthrough): NOT RUN.**

## State at the stop (verified)

- **Git, nothing pushed.** hp_erp `Milan-2`: my commits `720eb5d8b cf1888367 4ac8cfb7e fab091941 fd0599ea0 4134a5a28 3cb8d9bb3 ba6c4dd39 dc7e92e57 d840b2e5e 158c3c602 216b8b7dd a65c78cd7` (+ the one that adds this file). g2gv0 `milan1`: `bd2d9c8c 0bc40829 91a2ee14`. Uncommitted of mine: 9 duplicate screenshots on purpose (`_evidence/browser/shots/*-3-when-*`, `*-error-*`, `ui-a-1-list`, `ui-a-4-saved`, `ui-apply-explore`, `*-confirm-*`).
- **DEV database:** the four Master Setup migrations (`2027_01_22_100000` to `100300`) are applied; every sentinel organisation (99801-99804, 99810/99811) and its rows, including the graph-outbox rows, are REMOVED (counts checked: 0 everywhere). The session file with tokens is deleted.
- **db3 (live) is untouched.** None of the four migrations is there; `payroll:leave-count-from` was never applied; no organisation anywhere has the leave engine on.
- **Processes:** my back end (:8080, :8081) and my front-end copy (:3080) are stopped; the copy `C:\Users\MILAN\Downloads\ms-web` is deleted (the junction was removed first; g2gv0's `node_modules` is intact). The shared :3000 dev server was stalled when I left it (not mine; I did not touch it).
- **Tests at the stop:** PHP 591 tests / 318,427 assertions green (Master Setup + Leave + Payroll); front end 208 tests green; golden master 232 rows IDENTICAL; eslint clean on my files; dead-controls 0. See `_evidence/final-tests-20261221.txt`.

## UPDATE 22 Dec 2026 (morning): item 1 below is DONE (db3: four migrations applied with the owner's go, see 00-PROGRESS.md section 8 item 1); the rest stands. About 70% of the whole task.

## What to do next, in this order

1. **db3 with the owner's go** (he already said "dev and db3 together, with safeguards"; a live write still deserves a fresh "go" in the chat): for each migration in order, `zz_probe_ms_*` scratch table with the same DDL first (insert, duplicate refused, drop it), then `php artisan migrate --database=live --path=database/migrations/<file> --force` ONE FILE AT A TIME (never a plain `migrate`: the Workflows session holds two unrelated migrations unapplied there), SELECT-check, then fill "Applied on live" in DB-CHANGELOG rows MS-1..MS-4 (hunk commit with `_evidence/tools/ms_commit_hunks.py`). No organisation gets the engine on. Also produce the READ-ONLY dry-run of `php artisan payroll:leave-count-from` against db3 for the owner (the impact report he asked for); do not `--apply`.
2. **Ask the owner the encashment questions** (D14 in `02-DECISIONS-GUJARATI.md`): which pay head, "basic / 30" or the month's days, how many days to keep, who does the tax. Then build it end to end or leave it hidden.
3. **Stage B**, one area at a time, in the ranked order of `01-REQUIREMENTS-CHECKLIST.md` section 13, each preceded by its owner question (section 14), each closed only on: reader + screen + a flip case in `WiringLedgerTest` + a browser pass, or written BLOCKED. Start with probation / onboarding defaults. Read `docs/agentic-crm/00-PROGRESS.md` before any CRM area; Signals and Ingestion stay frozen.
4. Design debts F1-F3 (`_evidence/design-review-20261221.md`): the phone header shows the draft's date, the Turn on sheet repeats its table, the leave-type tabs clip at 1024 px.
5. The human gates: five unaided people (goal cards in the plan), the owner's own walkthrough with `03-USER-GUIDE-GUJARATI.md`.
6. Tell the owner (they are in the report and the progress file): MS-046 (an unauthenticated, tenant-blind MCP leave route in g2gv0), MS-057, LIM-1, MS-058, MS-062, MS-063 (two requests that together overdraw can both be accepted; the second is refused at approval, by design), the two pre-existing failing tests that are not mine.

## How to run the proof again (the traps are in memory: `g2g-dev-env-tricks-master-setup`)

Back end: `php -d zend_extension=php_opcache.dll -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d opcache.max_accelerated_files=30000 -S 127.0.0.1:8080 <repo>/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php` started from `public/` (without opcache a request costs 7-15 s here). Front end: do NOT depend on the shared :3000; copy g2gv0 (exclude `node_modules .next .git film-studio layout-shots docs`) to `C:\Users\MILAN\Downloads\<name>`, `mklink /J node_modules` to g2gv0's, set `outputFileTracingRoot` and `turbopack: { root: 'C:/Users/MILAN/Downloads' }` in the copy's `next.config.mjs`, `next dev -p 3080`, and robocopy the changed folders into it after each edit; delete it afterwards (remove the junction first). Sentinel organisations: `_evidence/e2e/README.md` (seed with a session file OUTSIDE the repo, then `ms_sentinel_grant_leave_menus.php`, then `GET /api/leave/roles` once per organisation as its administrator). Commit tools: `_evidence/tools/ms_commit_paths.sh` (adds `Docs/` paths by blob) and `ms_commit_hunks.py` (only my hunks of shared files).

## Standing rules (unchanged)

Never push or deploy; hp_erp `Milan-2` and g2gv0 `milan1` only, no new branches or worktrees; commit through a private index, compare blobs after; at most 3 agents, agents never start agents and never commit; nothing sends email/SMS/any message; db3 is LIVE (MariaDB 10.1, non-strict): scratch table first, one file at a time, never delete or drop data; log CRM files touched in `docs/agentic-crm/00-PROGRESS.md`; Gujarati in Latin letters; every message ends with one line of status and a rough percent; say plainly what is NOT verified.

## Resume prompt (copy this into a new chat)

```text
Resume the Platform Services > Master Setup task (owner: Milan). Read, in this order: Docs/platform-services/master-setup/HANDOVER-master-setup-2026-12-21.md, then 00-PROGRESS.md sections 0, 7 and 8, then 02-DECISIONS-GUJARATI.md. The memory notes g2g-master-setup-effort and g2g-dev-env-tricks-master-setup have the traps.

State: Stage A (leave policy end to end: engine, payroll counting switch, side-door fixes, central page + HRMS strip + sixth tab in Leave Configuration) is built, committed on hp_erp Milan-2 and g2gv0 milan1, and proved in a real browser on DEV; nothing is pushed; db3 (live) is untouched; the sentinel test organisations are removed. About 65% of the whole task is done.

Work the way we agreed: plan first and keep 00-PROGRESS.md updated after every step; raw evidence before opinions; every claim tagged verified / read / inferred / unverified; at most 3 agents, written contract, agents never start agents or commit, I review every track myself; small tests, no repeats of green ones; a setting exists only with its reader (add a flip case to WiringLedgerTest); an area is whole or absent; commit through a private index (ms_commit_paths.sh / ms_commit_hunks.py), never push or deploy; db3 is live: scratch table first, one migration file at a time, never a plain migrate, never delete or drop data; Gujarati explanations in Latin letters with an example and a recommendation; end every message with one line of status and a rough percent; no CRM planning, and Signals and Ingestion stay frozen.

Do next, in order: (1) ask me for the go and then apply the four 2027_01_22_10* migrations to db3 safely and produce the read-only payroll:leave-count-from impact report; fill the DB-CHANGELOG "Applied on live" cells; (2) ask me the four encashment questions (D14); (3) Stage B, one area at a time in the order of 01-REQUIREMENTS-CHECKLIST.md section 13, each preceded by its owner question, each closed on reader + screen + flip test + browser pass or written BLOCKED, starting with probation and onboarding defaults; (4) the design debts F1-F3; (5) tell me the open warnings (MS-046, MS-058, MS-062, MS-063, LIM-1). Start a fresh sentinel set only when a browser proof needs it, and remove it afterwards.
```
