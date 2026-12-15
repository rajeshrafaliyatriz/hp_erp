# Handover, Communication (Platform Services menu 2), 15 Dec 2026 (afternoon)

Read this first, then `00-PROGRESS.md` section 11 (the log), then `01-REPORT-GUJARATI.md` and `02-DECISIONS-GUJARATI.md`. It replaces `HANDOVER-COMMUNICATION-2026-12-14.md` as the starting point (that file is still right about the rules and the hazards).

## 1. State in one paragraph

The back end, the API, the three drivers, the delivery clock and the four screens are built, committed and tested. Nothing is pushed and nothing is deployed. Live (db3) has only the two empty-table migrations (changelog row 117). What is left is **owner input** (D15 rights row, D22 where the module panel goes, the items only he can supply), a second look-only browser pass after the small UI fixes in section 4, and the closing steps in section 6. **Do not start the next Platform Services menu until the owner says so.**

## 2. Commits (hp_erp on `Milan-2`, g2gv0 on `milan1`), newest first, none pushed

hp_erp: `969fc9f0` API + routes + 8 API test files + vault fix + scan list; `b001db4d` Google send driver (hidden); `a16e4d0c` live rollout evidence; `3825e56d` rollout tools; `087627d0` CLASSIFICATION; `da094ddb` race proof; `0355ffb1` env keys + contract 9b + briefs; `df704a15` Workflows provider; `416d2dbe` clock registered; `e9ee9c61` WhatsApp status hook; `4727b3e1` Communicator + drivers + dispatcher; `a1fcd8f8` account directory; `50912440` Resolver; `25ffa077` templates; `e7010f7f` T1 pure classes; `2b97aee6` T3a holes; earlier `9c9155b6`, `6078702c`, `15f6a3f6`.
g2gv0: `d5d41c23` launcher + registry; `feb112db` the screens; `05cf264b` the three Next send routes refuse.

**Uncommitted and mine** (check `git status`): the three Gujarati documents, this handover, `00-PROGRESS.md`, `_evidence/web-reports/browser-2026-12-15/`, `_evidence/e2e/*` and `_evidence/race/com_race.php` (sentinel ids 99351/99352), and the front-end fixes of section 4 if they were made. **Not mine, do not stage:** the audit-log session's `AuditChangeFloor` hunk in `bootstrap/app.php` (my one registration line is already committed), and every other file `git status` lists that is not in this paragraph.

## 3. What is running or left behind on this PC (stop or clean these)

- `php artisan serve --host=127.0.0.1 --port=8040 --no-reload` (a background task of the session; stop it with the harness `TaskStop`, never with `Stop-Process`).
- Dev database: sentinel organisations **99351 and 99352**, three people with 3-hour tokens (`@comm-test.invalid`), a made-up mailbox, four ledger rows. **Clean with** `php Docs/platform-services/communication/_evidence/e2e/com_e2e_cleanup.php` (dev only; it refuses any other host; prints what it deleted and any table whose count differs from before seeding). Sentinels 99301/99302 and 99201/99202 belong to other sessions: never touch.
- Session file with the tokens: the scratchpad's `lead_d2/com_session.json` (outside the repository; never print it; it also expires after 3 hours).
- The front end on `localhost:3000` belongs to another session; do not stop it.

## 4. Small defects found by the browser pass (fix in g2gv0, files under `components/domain/communication/` and `lib/communication/`)

1. Activity: the recipient cell uses `break-all`, so "EmployeeA CommTest" wraps as "EmployeeA Co / mmTest"; use `[overflow-wrap:anywhere]`.
2. Activity: the search box placeholder is clipped at 1440 px; shorten it.
3. Messages: the first type in API order is selected, but the list is grouped by module, so the highlighted item is the last one on screen; select the first in the displayed order.
4. Template editor: "Send this message on In the app" (a capitalised label inside a sentence); use a phrase per channel.
5. Account edit drawer opens blank although `GET /accounts` already returns the non-secret `fields` of each account (the contract text T2 worked from said it would not); pre-fill them, send only what changed, keep secrets write-only.
6. Not mine, report only: the Settings sidebar's active item fails colour contrast in axe.

## 5. What the owner must decide or supply

D15 rights row (a database write); D22 where the module panel and the send dialog go; D2 where the five non-communication tiles live; rotate the SMS gateway key (COM-001) and switch live debug off (COM-023); WhatsApp billing in INR before 31 Dec 2026; a Google Cloud OAuth client, a sending mailbox, a WhatsApp number with an approved template, SMS DLT ids, a clock on live, the FCM file. Full text: `02-DECISIONS-GUJARATI.md`.

## 6. Closing steps, in order

1. Fix the defects of section 4; run `node --import tsx --test lib/communication/*.test.ts`, then `node node_modules/eslint/bin/eslint.js` on the changed files (never `npx`).
2. Re-run only the changed pages: `node browser_pass.cjs <session.json> <outDir> <comma-separated page names> browser-report-rerun.json` (the script is in the scratchpad `lead_d2/`; it needs the other session's front end on 3000 and my back end on 8040).
3. Paint over the two masked test-recipient lines in every Rules screenshot (Pillow), grep the evidence folder for `token=`, then commit the evidence by explicit lowercase `docs/...` path.
4. Run `com_e2e_cleanup.php`; stop the 8040 server; `git checkout -- next-env.d.ts` in g2gv0 only if it is the only unexpected change and was clean before.
5. Update the memory file `g2g-communication-effort`; commit the docs; end with the one-line status.
6. **Stop and wait for the owner.**

## 7. Rules that must not slip (short)

Never send any message except to the two allowlisted recipients (values only in the git-ignored `.env`; never print or commit them); never press Test or Send on the existing Integrations, Communication or Settings > Delivery screens; never push, never create a branch, never delete data or drop a table; own files by explicit path; shared files by index blob; PHPUnit only through `bash D:/g2g-wpa1-work/phpunit-lock.sh`; in g2gv0 never `npx`; no agents starting agents; at most three agents; end every message with a one-line status and a rough percent.
