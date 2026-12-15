# Handover, Communication (Platform Services menu 2), 15 Dec 2026 (afternoon, safe stop)

Read this first, then `00-PROGRESS.md` section 11 (the log), then `01-REPORT-GUJARATI.md` (what was done and proved) and `02-DECISIONS-GUJARATI.md` (what the owner decides). It replaces `HANDOVER-COMMUNICATION-2026-12-14.md` as the starting point (that file is still right about the rules and the hazards).

## 1. State in one paragraph

Built, committed, tested and looked at in a real browser: the ledger and its states, the resolver, the three drivers, the delivery clock, the Google send driver (hidden), the API (7 controllers), the four screens, the My Profile channel grid, the safety floor and the modes. **Pushed on 15 Dec at the owner's word and MERGED by him the same day (hp_erp PR #649 at 07:28 UTC, g2gv0 PR #449 at 07:28 UTC) and run once on the live server (`schedule:run`: `communications:dispatch` DONE; heartbeat row on db3: host `lms.triz.co.in`, 1 tick, "0 of 0 due", no error; ledger still 0 rows, no organisation has a `comm.*` setting so all are in Watching only). A cron for `schedule:run` every minute is the owner's to confirm.** Live (db3) has only the two empty-table migrations (changelog row 117). Everything on this PC is cleaned up (section 3). D15 (the rights row) was decided by me at the owner's word ("decide by yourself") and is DONE on dev and live (migration `2027_01_14_110000_add_communication_menu_row`, changelog row 119; the new gate is in the code only, not deployed). What is left is **owner input** (section 5) and a few things only a later pass can do (section 6). **Do not start the next Platform Services menu until the owner says so.**

## 2. Commits (hp_erp on `Milan-2`, g2gv0 on `milan1`), newest first, all pushed 15 Dec (PR #649 and #449)

hp_erp: `8f32b5d5` Gujarati documents + this handover + browser evidence + seed/cleanup + changelog row 118; `1b32d16a` two wording defects of the Details drawer; `969fc9f0` API + routes + 8 API test files + vault fix + scan list; `b001db4d` Google send driver (hidden); `a16e4d0c` live rollout evidence; `3825e56d` rollout tools; `087627d0` CLASSIFICATION; `da094ddb` race proof; `0355ffb1` env keys + contract 9b + briefs; `df704a15` Workflows provider; `416d2dbe` clock registered; `e9ee9c61` WhatsApp status hook; `4727b3e1` Communicator + drivers + dispatcher; `a1fcd8f8` account directory; `50912440` Resolver; `25ffa077` templates; `e7010f7f` T1 pure classes; `2b97aee6` T3a holes; earlier `9c9155b6`, `6078702c`, `15f6a3f6`.
g2gv0: `499cd81b` what the browser pass found (phone Activity as cards, one clear no-access state, edit opens with what is saved, first message in view, wording); `d5d41c23` launcher + registry; `feb112db` the screens; `05cf264b` the three Next send routes refuse.

**Not mine, do not stage:** the audit-log session's `AuditChangeFloor` hunk in `bootstrap/app.php` (my one registration line is committed), the other sessions' rows in `docs/agentic-crm/DB-CHANGELOG.md` (111b), and every other file `git status` lists in either repository.

## 3. Cleaned up on 15 Dec 12:15 IST [verified]

Sentinel organisations 99351 and 99352 (and their people, tokens, rights, mailbox, ledger rows) are removed from the dev database (`_evidence/e2e/cleanup-dev-20261215.json`; a read-only SELECT afterwards shows 0 rows and `g2g_comm_*` back at 0). My back end on port 8040 is stopped. The front end on `localhost:3000` is another session's `next dev` (never stop it); `next-env.d.ts` in g2gv0 shows the usual dev-server rewrite (`./.next/types/routes.d.ts` became `./.next/dev/types/routes.d.ts`): the other session's running `next dev` writes it, and my one failed start on port 3040 (refused: a server was already running there) may have too. I left it alone: run `git checkout -- next-env.d.ts` only when no dev server is running. The session file with the test tokens lives only in the scratchpad (outside the repository; the tokens are deleted with the rows and expired after 3 hours anyway). Sentinels 99201/99202 (Workflows) and any 99301/99302 (audit log) are other sessions': never touch.

To repeat the browser pass later: seed (`com_e2e_seed.php <session file outside the repo>`), start `php artisan serve --host=127.0.0.1 --port=8040 --no-reload`, use the other session's front end on 3000, run `browser_pass.cjs <session> <outDir> [page names|-] [report name]` (it redirects the front end's API calls from 8000 to 8040 inside the browser), then clean up. The script's DENY list keeps it look-only.

## 4. What the browser pass found and fixed, and what it left open

Fixed and photographed again (g2gv0 `499cd81b`, hp_erp `1b32d16a`): the phone Activity table scrolled the whole page sideways (cards below 768 px); an employee saw four red boxes and a useless Retry (one clear "You do not have access to Communication"); the account Edit drawer opened blank (it now opens with the non-secret values the API returns, secrets stay write-only); the first message was not the first on screen; "on In the app"; a name wrapped mid-word; a clipped search placeholder; "a in-app notice"; "the provider already has this message" for an in-app notice.

**Left open, on purpose:** (a) `CommunicationPanel` and `SendMessageDialog` are built but mounted on no screen (D22: the owner says where); (b) the template editor shows raw placeholders (`{payload.task_title}`, `{term:task}`) in the text; (c) My Profile > Notifications has two sets of switches on one page; (d) the Settings sidebar's active item fails colour contrast in axe (shared shell, not mine); (e) the formal Unslop, impeccable and Vercel web-design-guidelines passes were NOT run (the screens were audited by eye against the same lists).

## 5. What the owner must decide or supply

~~D15 rights row~~ DONE (dev row 513 with 22 grants, live row 508 with 25 grants; effective once the back end is deployed); D22 decided by me: not mounted for now, the owner says where when he wants a button; D2 where the five non-communication tiles live; rotate the SMS gateway key (COM-001) and switch live debug off (COM-023); WhatsApp billing in INR before 31 Dec 2026; a Google Cloud OAuth client, a sending mailbox, a WhatsApp number with an approved template, SMS DLT ids, a clock on live (`schedule:run`), the FCM file. Also: the owner's own test address or number appears in five tracked files of other sessions (listed in `00-PROGRESS.md` section 11); not mine, not touched. Full text: `02-DECISIONS-GUJARATI.md`.

## 6. If work continues (in this order, only after the owner has answered)

1. D15: a guarded dev write first (before-image, undo, SELECT, changelog row), then live; then a real-login check of add/edit/delete.
2. D22: mount the panel and the dialog where the owner says; one browser look.
3. The two requests to the Workflows session (`REQUEST-TO-WORKFLOWS-SESSION.md`): list the `communication` provider and amend the docblock; they own those files.
4. SMS and WhatsApp channels on message types, once the gateway and the approved templates exist; real delivery to the two test recipients only, one channel at a time.
5. The formal design-skill passes; the friendly-chips editor; merging the two switch sets (Stage B, D1).
6. Update this file and the memory file `g2g-communication-effort`; then stop and wait.

## 7. Rules that must not slip (short)

Never send any message except to the two allowlisted recipients (values only in the git-ignored `.env`; never print or commit them: scan before every commit, the scan found one slip today); never press Test or Send on the existing Integrations, Communication or Settings > Delivery screens; never push, never create a branch, never delete data or drop a table; own files by explicit path; shared files by index blob; PHPUnit only through `bash D:/g2g-wpa1-work/phpunit-lock.sh`; in g2gv0 never `npx`; no agents starting agents; at most three agents; end every message with a one-line status and a rough percent.
