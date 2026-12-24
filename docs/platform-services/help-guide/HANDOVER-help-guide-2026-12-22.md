# Help Guide / Support: safe stop, 22 Dec 2026 (final stop 18:45 IST)

Read this file first. It adds to `HANDOVER-help-guide-2026-12-21.md` (sections 2, 4 to 7 there still hold; this file replaces its sections 1, 3 and 6 where they differ). The owner ordered a safe stop at about 13:30 IST on 22 Dec, said "continue" at 14:50, and ordered the FINAL safe stop at 18:40 (he will restart tomorrow, 23 Dec).

## 0. What happened after the first stop (read this before section 3)

- 14:50 resumed; servers + watchdog restarted, tokens re-minted, the seed DRY RUN on dev showed 18 guides usable, 0 refused (`php artisan help:seed-guides --connection=mysql`, nothing written).
- 15:00 round 2 started from `tracks/BRIEF-2026-12-22.md` section 9 (agents C3, E4 and the cold reader cr1 of docs-add-help-guide). The Claude Code process then ended at about 14:55 and these three agents were killed before doing anything: **no repo file changed, no guide promoted, nothing written to the DB** (verified 18:40: dev rows identical to 13:50, events 12, entries 6, rights rows 142; the agents' scratch folders `D:/dev/hg-scratch/c3_`, `e4_`, `cr1_` hold only logs and practice PDFs). A stale browser lock (`D:/dev/hg-sessions/browser.lock`, dead pid) was removed.
- 18:40 FINAL SAFE STOP [ran]: web server, backend 8010 and the watchdog stopped; dev test tokens deleted (0 left); Turbopack cache deleted (`.next/dev/cache` 610 MB, C: 53 GB free); `g2gv0/next-env.d.ts` restored; db3/live read-only check: no Help tables, no menu row, no migration rows (UNTOUCHED). Nothing committed or pushed.
- So the state is exactly the 13:50 state of section 4 below (18 published and built, 11 drafts) plus: new files `tracks/COLD-READER-PROMPT.md` (the reusable cold-reader prompt: fill in SLUG and a prefix) and section 9 of `tracks/BRIEF-2026-12-22.md` (round 2 assignments for C3 and E4, ready to reuse as they are).
- Agents are NOT carried across sessions: start fresh agents from the brief; they read their track files.
- Seed-to-dev decision for tomorrow: do the dry run again, then `--apply` on dev only after the owner's click-through plan is clear (master = organisation 6 is the owner's own company on dev; all 18 guides go there). Remember the design: platform guides live ONCE in the master organisation and every organisation reads them.

## 1. Where we are (honest percent)

- System (backend, both doors, Document Library integration, rights, seed command): about 90%, unchanged. Regression on 22 Dec: Help PHP tests 120 tests / 1501 assertions OK; frontend Help tests 108/108; rights rows for menu 525 stable at 142 [ran].
- Guide content: see the table in section 4 (written from the front matter and `output/manifest.json` at the stop). 18 of about 60 guides were published and built at 13:50 (10 at the start of the day); 11 more guide files are drafts, 4 of them with complete text and a walk that only needs a re-run to pass.
- Whole task: about 45%.
- NOTHING IS COMMITTED OR PUSHED. db3/live is untouched (last read-only check 21 Dec: no Help tables, no menu row 525, no migration rows) [verified 21 Dec; not re-checked 22 Dec, nothing in this session wrote to it].

## 2. What changed on 22 Dec

1. **Web server root cause found**: `g2gv0/.next/dev/cache/turbopack` had grown to 24.9 GB (since 8 Dec). Deleted with the server stopped (C: free 28 to 52 GB). It grew back to 6 to 11 GB during the day, and the Turbopack backend panicked once (about 11:57, "Every task must have a task type"). Fix used: stop the g2gv0 node processes, delete ONLY `.next/dev/cache/turbopack`, restart `next dev -p 3000` with `NODE_OPTIONS=--max-old-space-size=3072`. `next dev --webpack` did not answer `/login` in 400 s, so it was dropped. Cache size at the stop: about 6.2 GB (`du -sh g2gv0/.next/dev/cache`). `g2gv0/next.config.mjs` is modified by another session (not touched); a clean fix would be `experimental.turbopackFileSystemCacheForDev: false` in a private copy.
2. **Watchdog** `hg_web_watch.sh` (scratchpad of the session; copy kept at `D:/dev/hg-scratch/hg_web_watch.sh` if present): probes `/login` every 60 s, three failures in a row restart the web server as above. It is stopped at the safe stop.
3. **One-browser fair lock**: `_evidence/walkthroughs/hg_browser_lib.cjs` `acquireLock()` is a first-come-first-served ticket queue (`D:/dev/hg-sessions/browser.lock` + `browser.lock.queue/`, dead-pid tickets removed, 30-minute stale takeover, 45-minute max wait, `HG_NO_LOCK=1` skips). `hg_remint.cjs` re-mints the 3-hour dev tokens (dev only, synthetic demo people).
4. **Three content tracks** ran from `tracks/BRIEF-2026-12-22.md`: C2 (Organisation, Task, HRMS), D2 (Talent, Capability), E3 (Platform, Documents, General, LMS, CRM, Agentic). Their track files are `tracks/C-content.md`, `tracks/D-content.md`, `tracks/E-content.md`; each ends with the exact resume commands and a "Left behind" table.
5. **Build rule found**: `build.cjs --only <slug>` refuses to build anything if ANY draft guide has a front-matter `summary` over 140 characters (org-shifts.md had 146 and blocked talent-start-here). Keep every summary at 140 or fewer.
6. **Cold reader**: org-profile FAILED (Company Code / Description not kept by the product, "+91 +91" phone, pre-filled boxes, incomplete Example values, icon-only sidebar), org-departments PASSED with small gaps; all fixed in the guides and republished. The newly published guides of 22 Dec have NOT been cold-read yet.

## 3. State of the machine at the stop

At the stop, 13:55 IST 22 Dec [ran]:
- My web server (port 3000), my backend (port 8010) and the watchdog were STOPPED; the 4 dev test tokens and the session file were DELETED (dev token count for `hg%` = 0); no guide runner or Chromium was running; the browser lock queue was empty.
- `g2gv0/.next/dev/cache/turbopack` was deleted (6.2 GB freed; C: 52 GB free). `g2gv0/next-env.d.ts` was restored (a dev run flips its import line to `.next/dev/types/routes.d.ts`; restore with `git checkout -- next-env.d.ts` after every dev run).
- Read-only check at 13:50: DEV has the Help tables, menu row 525 (status 0), 3 migrations recorded, 142 rights rows for menu 525, 6 entries (2 live test entries 1+2 in organisation 19, 4 soft-deleted practice entries 5 to 8), 12 events. DB3/LIVE (128.199.17.97): no Help tables, no menu row, no migration rows, i.e. UNTOUCHED.
- Git: nothing of mine committed. hp_erp on Milan-2, g2gv0 on milan1. A `php -S 127.0.0.1:8000` that is not mine (the normal dev backend) was left alone.
- RESUMED 14:50 IST on the owner's "continue working based on the plan": servers restarted with the watchdog, tokens re-minted, round 2 started from `tracks/BRIEF-2026-12-22.md` section 9 (tracks C3, E4 and a cold reader).

## 4. Guide content state (front matter + manifest at the stop)

Generated by a script from `guides/*/*.md` and `output/manifest.json`. "published, no PDF" means promoted after a passing replay but not built yet: run `node Docs/platform-services/help-guide/build/build.cjs --only <slug> --png` and look at `output/preview/<slug>-1.png`.

| slug | module folder | front matter | PDF |
|---|---|---|---|
| cap-roles-skills | capability-intelligence | draft | no PDF |
| cap-start-here | capability-intelligence | published | PDF built |
| docs-add-help-guide | document-library | published | PDF built |
| docs-start-here | document-library | draft | no PDF |
| docs-upload-organise | document-library | draft | no PDF |
| general-dashboard | general | published | PDF built |
| general-help | general | draft | no PDF |
| hrms-attendance | hrms | draft | no PDF |
| hrms-leave-request | hrms | draft | no PDF |
| hrms-start-here | hrms | published | PDF built |
| org-centers | organizational-management | published | PDF built |
| org-departments | organizational-management | published | PDF built |
| org-employees | organizational-management | published | PDF built |
| org-guided-setup | organizational-management | published | PDF built |
| org-profile | organizational-management | published | PDF built |
| org-roles-permissions | organizational-management | published | PDF built |
| org-shifts | organizational-management | draft | no PDF |
| org-start-here | organizational-management | published | PDF built |
| platform-start-here | platform-services | draft | no PDF |
| talent-candidates | talent-management | published | PDF built |
| talent-offer | talent-management | draft | no PDF |
| talent-onboarding | talent-management | draft | no PDF |
| talent-requisition | talent-management | published | PDF built |
| talent-start-here | talent-management | published | PDF built |
| task-calendar | task-management | published | PDF built |
| task-create-assign | task-management | draft | no PDF |
| task-my-tasks | task-management | published | PDF built |
| task-projects | task-management | published | PDF built |
| task-start-here | task-management | published | PDF built |

29 guide files; 18 published in front matter; 18 built in manifest. (table of 13:50 IST 22 Dec; later rounds change it, always regenerate with the script idea: front matter + `output/manifest.json`).

Blocked or not written (reasons are in the track files): Support and Support Projects guides (the Support rows are scoped to organisation 6, a real company; needs a synthetic organisation that has Support, or the owner's go with masking); LMS, Sales and Marketing and Agentic AI beyond what E3 finished; cap-assess and cap-gaps (only if reachable from a demo organisation).

## 5. Findings to tell the owner (product, not guides), additions of 22 Dec

1. Everything in section 5 of the 21 Dec handover still stands (Organization Profile does not keep Company Code / Description; Save Draft = Save & Publish; no delete in Employee Directory; "Delete job" 500 on dev because `talent_offers.deleted_at` is missing on the dev host; `GET /api/pending-feedback` 404; roles created later get no Help right until granted).
2. Platform Services as the demo administrator [ran, E3]: Schedules answers "Your role does not have access to this screen." (403), AI Stack opens but `GET /api/ai/policies` is 403, Knowledge Graph stays on "Loading sync health" (403). The Documents row of the Platform services list opens a service page whose "In this organisation today" box shows developer text; the library itself opens from its **Open Documents** button.
3. Rights rows for menu 525 were counted 156 once and 142 since; cause not found, no orphan rows [unverified].
4. Dev schema differs from db3 (example above): compare `SHOW COLUMNS` on both hosts before any db3 step.
5. **Employee sees "The guides could not be loaded" on `/platform-services/help-guide`** [E3, ran, at about 11:00 to 13:00 while the web server was being restarted]. Re-checked by the lead at 14:50: the Employee profile of organisations 19 and 20 HAS the view right on menu 525 (can_view 1, add/edit/delete 0) [ran, SELECT], and `GET /api/platform/help-guides` answers 200 for `demo19_emp1` and `demo20_emp1` [ran]. So it was most likely a network failure during a web-server restart [inferred]; a browser check as `demo19_emp1` is still to be done (see the progress log).
6. Product defects from C2 (details in `tracks/C-content.md`): the HRIT Management module page `/module/hrit-solutions` says "This screen is not available yet" even when the module is on; a job role made in the Capability Library stores the department NAME only (`department_id` NULL when two departments share a name, so the New Assignment Department list shows a blank entry); My Tasks quick-add says "for today" but leaves Start Date empty; pressing Assign task posts to an external n8n test webhook (`https://n8n.triz.co.in/webhook-test/task-assigned`, CORS error, task still created); Add Employee Attendance step: the red "Select at least one working day." line stays after a day is ticked; employee profiles get no My Tasks / HRMS / leave screens when a module is switched on (a rights fact; the guides say so in "Before you start").
7. Product defects from E3 (details in `tracks/E-content.md`): Platform Services tile counts differ (grid panel 5, bar 11, console 16); the Document Library has no door for the demo admin (not in the sidebar or the panel; "Find a screen" finds nothing); clicking a document or folder NAME in the grid does nothing (`document-card-grid.tsx`, `<h3 onClick={(e) => e.stopPropagation()}>`); **Open in Document Library** in the Help reader opens a PDF preview, not the details window; `TypeError: Cannot read properties of null (reading 'setItem')` on every PDF reader open; Dashboard Quick Action **Run Payroll** opens Monthly Payroll though the organisation has no HRMS; tenant 19 has two departments named Sales.

## 6. Resume, in this order

1. `git status` in hp_erp (Milan-2) and g2gv0 (milan1) (other sessions move under you). Read this file, then the last entries of `00-PROGRESS.md`, then the "Left behind" table and resume commands at the end of `tracks/C-content.md`, `tracks/D-content.md`, `tracks/E-content.md`.
2. Check memory and disk first (C: free, RAM; the cache folder `g2gv0/.next/dev/cache` should be small: delete `.next/dev/cache/turbopack` with the server stopped if it is over 3 GB).
3. Start the servers (nothing else heavy running):
   - backend: `cd C:/Users/MILAN/Downloads/hp_erp/public && php -d zend_extension=php_opcache.dll -d opcache.enable_cli=1 -d opcache.memory_consumption=256 -d opcache.max_accelerated_files=30000 -S 127.0.0.1:8010 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php` (leave `HELP_GUIDES_MASTER_SUB_INSTITUTE_ID` unset: master = 6; the synthetic two-organisation tests used 19);
   - web: `bash <watchdog>` or by hand `cd C:/Users/MILAN/Downloads/g2gv0 && NODE_OPTIONS=--max-old-space-size=3072 node node_modules/next/dist/bin/next dev -p 3000`; open `http://localhost:3000` (not 127.0.0.1); the first visit to each route takes minutes.
   - tokens: `cd Docs/platform-services/help-guide/_evidence/walkthroughs && node hg_remint.cjs` (3-hour dev tokens in `D:/dev/hg-sessions/session.json`; people `demo19_admin`, `demo19_emp1`, `demo20_admin`, `demo20_emp1`).
4. Quick regression: `php vendor/phpunit/phpunit/phpunit tests/Feature/Help tests/Unit/Help` (expect 120 OK), the 108 frontend Help tests, re-count rights rows for menu 525 (expect 142).
5. Content: build every "published, no PDF" guide; fix the drafts in the order the track files give (blocked ones first need the cause removed); breadth first (every real module gets a start-here guide before any module gets a second); max 3 agents, no agent starts agents, no worktrees; then cold-read each newly published guide with ONE fresh reader at a time and feed failures back.
6. Seed to dev (dry run first, then `--apply`; re-run the dry run to prove idempotency) and check as a user of another organisation; final design review (axe, `web-design-guidelines`, `unslop`, `impeccable`), E2E rerun (`_evidence/hg_api_e2e.cjs`, 28 checks, needs the master override 19 and fresh tokens), `build.cjs` bare run to regenerate `output/manifest.json`.
7. The owner's decisions (simple Gujarati, example, recommendation): **A. the db3 "go"** (order: `zz_probe_` rehearsal, each migration with `--path`, `SHOW CREATE TABLE` evidence, seed with `--apply --i-confirm-db3`; master = organisation 6; ALL db3 organisations, including the Future Varsity ones, will read the guides; compare dev and db3 schema first); **B. Support guides** (synthetic organisation with Support, or masking with the owner's go); **C. breadth before depth** scope (recommended).
8. Final: write `01-REPORT-GUJARATI.md`, clean the test data (every "Left behind" table + the list below), delete tokens (`php hg_mint_sessions.php --delete D:/dev/hg-sessions/session.json`), check `g2gv0/next-env.d.ts`, ask the owner whether to commit to `Milan-2` / `milan1` (private-index recipe, my hunks only in shared files).

## 7. Test data on dev to clean at the very end

Round 1 of 22 Dec (tracks C2, D2, E3), data left behind [from their reports, SELECT-checked by them]:
- Organisation 20: employee "Meera Sample" (`tbluser` 1621) is still ACTIVE (suspend with `node D:/dev/hg-scratch/d2_/d2_suspend_meera.cjs`, or re-walk talent-onboarding whose cleanup suspends her); offer 186 accepted; candidates 1012, 1013, 1015 Rejected and 1014 Hired (cannot be deleted); interview panels 59 and 60 "Walk Panel (no members)" (invisible; remove with `node D:/dev/hg-scratch/d2_/d2_cleanup_panels.cjs`); postings 374 to 377; job role 7347; job role 7348 "Support Coordinator" (Sales, from C2); tasks 6851 to 6854 soft-deleted; Talent Management and Task Management switched ON.
- Organisation 19: HRIT Management ON (undo `node hg_enable_module.cjs demo19_admin "HRIT Management" --off`); leave type "Casual Leave" id 129; four suspended "Asha Patel" people (ids 1538, 1539, 1540, 1566; no screen can delete them); practice documents 286 to 289 and folder 57 soft-deleted (Bin for 30 days) and Help entries 5 to 8 soft-deleted; Help event rows.
- Product defects from D2 (details in `tracks/D-content.md`): the Interview panels member list is empty because `GET /api/feedback` answers 404 when an organisation has no feedback rows and the sheet loads everything in one `Promise.all` (`interview-tools-drawer.tsx` lines 66-80, `feedbackController.php` lines 56-61), so a new organisation deadlocks (a panel needs a member, feedback needs an interview) and existing panels are invisible and cannot be edited or deleted; Shortlist says "Shortlisted" but the stage reads "Screened"; "Delete job" updates `talent_offers.deleted_at` but no migration creates that column, so it fails on ANY host that follows the migrations (corrects the 21 Dec "dev drift" diagnosis; `talent_jobpostingcontroller.php` line 995); Create offer e-mails the candidate at once when mail is on and no approval chain exists (`TalentOfferController::store`, about lines 215-255; the talent-offer guide warns about it); journey status stays "Not Started" after a task is completed.
- cap-assess and cap-gaps are NOT written: the demo organisations have no competencies, frameworks or assessed people ("Generate with AI" would cost money; do not press it).

Synthetic organisation 19: documents 282 + 283, Help entries 1 + 2, 7 events (and E3's practice document 286 is already removed, now in the Bin); organisation 19 org type "Private Limited", suspended Asha Patel (id 1538); organisation 20: Task Management + Talent Management switched ON, archived "Customer Support Revamp" projects, job postings 374 to 377 (cannot be deleted: "Delete job" 500), job role 7347; plus everything in the three "Left behind" tables (Track D2: the accepted offer and new employee "Meera Sample" if it exists, to be suspended in the Employee Directory).

## 8. Rules that bind

Same as section 7 of the 21 Dec handover: branches `Milan-2` / `milan1` only, no new branches or worktrees, max 3 big agents and none starts agents, never `isolation:"worktree"`, dev + db3 only and db3 needs the owner's explicit "go", never plain `migrate` on db3, never send an e-mail/SMS/any message, never print a `?token=` URL, no real person in a screenshot (synthetic orgs 19/20 only; tenant numbers 18 to 21 are REAL organisations on db3), commit only when asked, end each message with one line of status and a rough percent, explain decisions to the owner in simple Gujarati with an example and a recommendation, tag claims verified / read in source / inferred / unverified.

## 9. Resume prompt

The copy-ready prompt is the last block of the chat in which this file was written, and is also stored in section 9 of `HANDOVER-help-guide-2026-12-22.md` below this line once the stop is complete.
