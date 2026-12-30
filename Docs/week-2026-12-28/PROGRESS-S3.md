# PROGRESS-S3: competency-to-course links, "Needs your attention", verify and smoke-test

Session S3 of the week plan (28 Dec 2026 to 3 Jan 2027). Owner: Milan. Started 30 Dec 2026. Back end `hp_erp` on `Milan-2`, front end `g2gv0` on `milan1`, one shared tree.

## RESUME (read this first after any compaction or in a new session)

Read in this order, and do not trust the chat: 1. this file, 2. `PROMPT-S3-deeper.md` (the approved deeper brief: measure first, build second, prove with something other than the author), 3. `S3-capability-insights-and-smoke.md`, 4. `00-CONTRACT.md`. The approved plan also sits at `C:\Users\MILAN\.claude\plans\pasted-content-id-1037-i-want-floating-taco.md`.
Milan's messages in the session beat all of it, including work that is in none of it ("extra" lines below). Talk to him in simple Gujarati in English letters, a picture first, ONE recommendation, last line = status + rough percent.
Passwords Milan typed in chat (an admin and an employee login of tenant 6) are NOT in this file or anywhere on disk: hand them to a login call through an environment variable only.

## Original requirements (pointers, not copies)

- Source of tasks: `C:\Users\MILAN\Downloads\G2G_Audit_and_Week_Plan_2026-12-28.xlsx`, rows 2 (Talent round-2 migrations), 4 (My interviews), 7 (smoke test of the 26 Dec release), 9 (competency-to-course links), 10 (management findings with an action).
- A: repair competency-to-course links, rank the competencies without a course (Top 20), "Add a course". B: top five findings with "Create task" on the dashboard. C: smoke sheet, My interviews check, Talent migration check, `lib/signals` tests.
- Rails (contract section 3): live database only on Milan's "go"; nothing sent; the shared tree (commit only my own paths through the private index, never force-push, no stash / reset / clean / merge / pull / add -A); no secrets in any file.

## Plan table

| Item | What | Depends on | Who | Status | Evidence tag | Commit | Waits for Milan |
|---|---|---|---|---|---|---|---|
| 0 | PROGRESS-S3.md, PROMPT-S3-deeper.md, own server on 8013 | none | me | DONE | verified | with the first commit | - |
| 0b | Measured lines for A, B, C (read-only) | 0 | me | DONE (see Measured) | verified | with the first commit | - |
| A1 | Classify every link (per organisation), reproduce 21 and 9 | 0b | me | DONE: 21 distinct broken rows on dev (not 30), 0 on live | verified | with the first commit | - |
| A2 | Repair command (dry run, apply, rollback), dev run, before / after | A1 | builder 1 | in progress (builder A writing it) | - | - | nothing: live has 0 broken links |
| A3 | Top 20 without a course (one public method + GapsPanel section) | A2 | builder 1 | in progress | - | - | - |
| A4 | "Add a course": narrow append + picker | A3 | builder 1 | in progress | - | - | - |
| B1 | Ground truth for one real manager, pick function, card | 0b | builder 2 | in progress (real endpoint answer measured; builder B writing the card) | - | - | - |
| B2 | "Task created" lookup (idempotency key), modal props hunk | B1 | builder 2 | in progress | - | - | - |
| B3 | Real-token tiers, real render at 1280 and 390 px | B2 | me | not started | - | - | - |
| R | Independent reviewer on the diff of A and of B | A4, B3 | helper | not started | - | - | - |
| C1 | Release flows on dev, read-only look at live | 0b | me | DONE: 5 flows PASS on dev, 4 seen on live, ticket card seen on live | verified | with the first commit | open a quote without an order on live (button not seen) |
| C2 | My interviews on the real wire (fixture, blind rule, forbidden fields) | 0b | me | DONE: PASS (dev wire + live screen) | verified | with the first commit | - |
| C3 | Talent migrations by schema, pending list, held list | 0b | me | DONE: 10 of 10 recorded on both hosts; dev 1 and live 9 pending (held) | verified | with the first commit | his word per held file (table below) |
| C4 | `lib/signals` tests (4 known failures) | none | me | DONE: 4 failures found, 2 fixed by a test-only change, 2 left for Harshit | verified | with the first commit | decision: does the place text come back in the Ingestion History list? |
| S | SMOKE-SHEET.md, CRM log line, PRs, Gujarati summary | all | me | SMOKE-SHEET.md written; the rest waits for A and B | verified | - | merge and deploy |

## Measured (one line each: what = value on host, query or file:line, evidence tag)

A (30 Dec, read-only through `s3_db.py` = the sanctioned `w4db.py` credential wrapper pointed at the main tree; scripts kept in the session scratchpad, SELECT / SHOW only; detail lists in `evidence-s3/`):
- Measured: `course_competency_map` rows = 98 on dev (org 1: 48, org 3: 8, org 6: 34, org 7: 8) and 80 on live (org 1: 49, org 3: 8, org 6: 23); SHOW COLUMNS identical on both hosts (no status / deleted_at / marker column); verified.
- Measured: BROKEN rows on dev = 21 DISTINCT, not 30. All 21 have a course row that is gone from `sub_std_map` (org 6: 13, org 7: 8). 9 of them (org 6, map ids 59-67, competency ids 397-405) ALSO have the competency row gone: the audit's "21 + 9" counts those 9 twice. 0 rows with a soft-deleted course or competency, 0 with another organisation's, 0 with a NULL organisation; verified.
- Measured: BROKEN rows on live = 0 of 80; verified. The repair is a dev data clean-up; live needs no repair "go" today.
- Measured: competencies on dev = 288 rows, 267 not deleted (21 soft-deleted, all org 6), 78 with a link row, 67 with a WORKING link (course exists, same organisation, not deleted), 189 with no link row; so 200 of 267 have no working course (189 + 11 whose only links are broken, 8 of them in org 7 and 3 in org 6). The audit's "210 without a course" = 288 - 78 and counts the 21 deleted competencies; verified.
- Measured: competencies on live = 289 rows, none deleted, 70 with a working link, 219 with no link row at all (org 1: 156, org 3: 25, org 6: 11, org 7: 18, org 15: 8, org 2: 1); verified.
- Measured: the 15 distinct deleted course ids on dev (45, 47, 123, 126, 127, 132-135, 180, 181, 183-186) are mentioned only in `ai_course_outlines` (1 row) and `course_jobrole_map` (7 rows, also dangling); no title survives anywhere, so a relink by title is impossible and all 21 would be "retire" on dev; verified. `course_jobrole_map` is a sibling broken-link table: reported, not in scope.
- Measured: the competency autopilot's per-organisation switch is a JSON file on the app server's own disk (`G2gCompetencyAutopilot::settings`, `Storage::disk('local')`), not in the database: I can read it for dev, not for live; read in source.

B (30 Dec, dev, my own server on 8013, a short-lived token minted for exactly the two accounts Milan named inside one script and deleted in `finally`; token never printed or stored):
- Measured: `GET /api/intelligence/insights?severity=attention&per_page=50` as admin 28 (org 6, role administrator, scope organization) = HTTP 200, 8 findings (4 high, 4 attention), 21 detectors ran (11 ok, 10 insufficient_data, 0 error), first call 9.1 s (cold), later calls 2-3 s; `overview.top` = deal_health, task_workflow (overdue), ai_usage (quota refused), scheduler_reliability, signal_yield; two of the five are Platform-domain operator findings; verified.
- Measured: the same call as employee 63 (org 6, role employee, scope self) = 5 findings, among them an ORGANISATION-audience commercial finding (deal_health: the employee's profile holds the CRM menu right), so scope "self" does not mean every finding is about the caller; verified.
- Measured: every finding of one run carries the same `as_of` (`generated_at`), so "then newest" cannot order anything; keys end in the date (`hr.task_workflow:overdue:t6:organization0::2026-12-30`); verified.

C (30 Dec, read-only on both hosts through `s3_db.py`; full outputs in `evidence-s3/`):
- Measured: all 10 Talent migrations (2027_02_03_100000, 2027_02_03_110000, 2027_02_04_080000 to 150000) are RECORDED: dev batches 591-600, live batches 598, 599, 604-611; the audit's "not applied" is stale; verified.
- Measured: `talent_team_roles` (0 rows), `talent_candidate_competency_scores` (0 rows), `talent_team_members.role_id` (column present, 6 rows), `talent_candidate_assessments.fit_percent` and `.strategy` (columns present, table has 0 rows), `talent_interview_interviewers` (0 rows) exist on BOTH hosts; verified (SHOW COLUMNS with a literal, never a bound LIKE).
- Measured: pending files (in the shared main tree of 814 files) = dev 1 (`2027_02_02_090000_drop_gtm_health_snapshots_and_renewals`: a DROP, CH-2) and live 9 (the 9 held on 28 Dec: graph outbox codify, three Knowledge Graph tables, two Knowledge Graph menu files, `g2g_partners` DROP, design-template seed, sidebar reorder); the Social migrations 2027_02_06 to 08 are recorded on both hosts; verified. `migrations` last batch dev 627, live 623.
- Measured: the brief's migration command cannot run: `w4db.py` sets its scratch tree to `D:\dev\w1-scratch\hp_erp`, which now holds only a `vendor` junction; my `s3_db.py` points the same wrapper at the main tree; verified.
- Measured: tenant 6's two profiles (administrator 16, employee 17) hold a view right on `/module/talent-management` AND on the leaf `/module/talent-management/my-interviews` on BOTH hosts (dev menu id 529, live 525; 73 profiles on dev and 54 on live hold the leaf), so an employee on a panel can reach the screen; verified (SELECT).
- Measured: My interviews on the real wire (dev, my server, real HTTP, a token per account, fixture made through the product's own `POST /api/interview-schedules`, removed afterwards: counts before = after, 21 / 0 / 124): the employee's list shows the fixture in bucket "earlier" (counts upcoming 0, earlier 1, feedback_due 1); the brief answers 200 with the keys interview, candidate_pack, my_scorecard, others, feedback_state; 0 key paths outside those wrapper keys and 0 forbidden key names (email, mobile, salary, offer, notes, rank, scores, url...); 15 HR-only values searched in the raw body, 3 matches, all explained (the 9-letter stage key sits inside the words "interviewer" and "Interview Scheduled"; the two panel names are the deliberate `interview.panel[]`); the candidate's e-mail, mobile, expected salary and resume path are absent; another panel's interview and a missing id give the SAME 404 body; blind rule: `others` = hidden (0 of 2 submitted), still hidden after the employee submitted (1 of 2), visible only after the admin's own submit (one card; its keys name, kind, status, recommendation, recommendation_label, criteria, comments, strengths, concerns, submitted_at, edited, edited_at; no forbidden key name); the employee (no HR rights) saved a draft and submitted (HTTP 200) and read it back as submitted; PASS; verified.
- Measured: the write flows of the 26 Dec release on the real wire on dev (my server, mail log driver, empty n8n webhook, `TASK_LINKS_ENABLED=1`; admin token minted and deleted; everything made was removed by id, proved by SELECT): (F5) templates: list 200, save 201, read back present; (F0) create task through the product's `POST /task` in the front end's own shape: 200, row read back (assigned to the admin, org 6, PENDING), the idempotency row written, the SAME key again = 200 `replayed: true`, same task, still one task with that title; (F3) Repeat every 2 days until +9 days: 200, `created_count` 3, copies on the 3 expected days, a second identical call 0; (F4) Time: start 201, list shows running, stop 200 with 1 minute, list after stop not running and `total_minutes` 1; (F1) quote to order: quote 78 converted: 201, read back `salesOrderId`, a second click = 422 "This Quote already has Sales Order ...", the order removed afterwards (`crm_sales_orders` back to 10); (F2) ticket card: NOT exercised on dev because organisation 6 has 0 tickets there (the 42 tickets belong to organisations 99610, 99601, 19, ...); verified. Statuses all as expected; no log line from my server.
- Measured: hiring roles on the real wire on dev: `GET talent/hiring-roles` 200 (ready, 3 built-in roles, the admin may add / edit / delete), `POST` 201 with the row read back (name, can_recruit, can_interview, organisation 6), the new role is in the list, `PUT` rename + can_interview off read back, an empty name = 422 "Give the role a name."; my role removed by id; note the first read seeds the 3 built-in roles of an organisation (the product's lazy seed); verified. Competency fit: `GET talent/applications/{id}/assessment` for the fixture application answers 200 with `data: []` (dev holds 0 sittings: no value can exist), so the fit VALUE is not shown on dev with real data; the read path is covered by `TalentAssessmentResultTest` and `CandidatePackTest` (result below); competency papers call DeepSeek, so no sitting was seeded this week; read in source + test run.
- Measured: LIVE, read-only, the real app `g2gv0.vercel.app` (tenant 6) in a real browser (Chromium with QUIC switched off: with it on, every script file of the page was reset by this network), through the real login form with the two accounts Milan named; only navigation and tab / row opens, no write; per page: document 200, settled, rows drawn, no error text on screen. ADMIN: dashboard settles; Quotes 9 rows; a quote detail shows its "Send quote" button (not pressed) but no "Convert to order" on that quote (probably already converted or in a menu: NOT verified on live; the wire proof is on dev); Tickets 7 rows, a ticket detail shows the **"Open task"** card (so the task-link flag is ON in production); Task board 25 rows with the tabs Tasks 803, Approvals 6, Extensions 3, Backlog, Analytics, Activity, Subtasks, **Time**, Files, How to do it, Extensions, and the words Repeat and Template; Recruitment (KPI cards, 7 tabs) with the filter bar: Candidates 6 controls, Interviews 3 controls and 21 rows, Offers 3 controls and 14 rows; My interviews opens. EMPLOYEE: My interviews opens with "You are not on any interview yet." in plain words; Recruitment answers "You don't have access to this screen". The one issue on EVERY page for BOTH accounts: `GET /api/ai/action-requests` answers 403 (a red console error on each screen; the AI gateway's call, owner S1 / AI area, not mine). Screenshots stay on this machine (real names), not in git; verified.
- Measured: `POST /task` (the modal's create) writes NO in-app notification row (0 rows in `task_management_notifications` for the task): the assignee notice of that path is the Firebase push attempt (`sendTaskNotification`; no key file on this machine, so nothing can leave); the in-app row belongs to the legacy-task path (`LegacyTaskController`); verified (SELECT) and read in source.
- Measured: on the shared dev database a total row count moves by itself (someone else's writes: the task total went 4582 to 4583 to 4584 while my own rows were removed): cleanup is proved by ids and titles, not by totals; verified.
- Measured: `lib/signals` tests, run by me: 1,098 tests, 1,094 pass, 4 fail (the 4 known): `company-opportunities-screen.test.tsx:218` (tab "Web Search" leaves the source at "all": `signal-list.tsx:155-162` resets the tab when the search params change; the AI-source link of Harshit's commit 498fdea4, the Connectors-tab AI sources, NOT mine) and `geo-ingestion.test.tsx` x3 (`TypeError ... reading 'imported'` at `signals-received.tsx:135`: the test's fake server never answered the Connectors > Signals received call that the Ingestion Engine opens on since 5 Dec). My test-only fix (the fake server answers `/signals/ingestion/received/*` with a valid empty page) makes 2 of the 3 pass; the third now fails on its LAST assertion: the redesigned Ingestion History list (`ingestion-history.tsx`, Harshit 5 Dec) no longer prints each item's place beside its name (`Place:` only exists inside the signal detail, `ingestion-engine-view.tsx:604`): owner Harshit, Milan decides whether the place text comes back; verified.

## Decisions (one line each: what, because)

- Decision: helpers are capped at 2 builders at a time plus one reviewer, they never start agents and they return text, because the contract allows one or two helpers and the four sessions share one usage limit.
- Decision: "retire" a broken link = remove the row with its before-image saved (`--rollback` puts it back), not a marker, because `course_competency_map` has no marker column and eight readers count any row as "has a course" (a marker would need a live migration and eight reader edits). Milan can overrule.
- Decision: the repair records no event, because a repair must not enrol or notify anyone (`competency.course_mapped` enrols and notifies the people waiting).
- Decision: "Add a course" is one narrow append beside the existing sync `store` (which deletes the course's other links), sharing its after-write code, because posting a partial list to `store` would delete links.
- Decision: the five findings are picked client-side from `GET /api/intelligence/insights?severity=attention&per_page=50`: best finding of each detector in the service's own order, then fill; the brief's "then newest" is empty (one run, one `as_of`), so the tie-break is the service's key order.
- Decision: the card shows for scope team, department or organization only (employees keep their own widget), and not at all when `meta.detectors_run` is 0 or the call is refused.
- Decision: "Task created" is remembered with the existing `idempotency_key` of the task create (key built on the server from the finding's fingerprint, the manager and the ISO week), because there is no source column on `task` and no new table is needed. The guard is retry-safe, not race-safe.
- Decision: live is looked at read-only with the two logins Milan typed; live screenshots stay out of git (real names).
- Decision: no new live migration is planned for A, B or C.

## Extras (asked by Milan in the session, not in the briefs)

_none yet_

## Files changed

Shipped / to ship with Part C (docs and one test-only fix):
- hp_erp: `Docs/week-2026-12-28/PROGRESS-S3.md`, `PROMPT-S3-deeper.md`, `SMOKE-SHEET.md`, `evidence-s3/*` (12 evidence files, no secrets, no names).
- g2gv0: `lib/signals/geo-ingestion.test.tsx` (test-only: the fake server answers the Connectors > "Signals received" call with a valid empty page).
Items A and B (written by two helpers, reviewed and run by me): listed here when they are committed.
Scripts used for the measurements stay in the session scratchpad (SELECT / SHOW only, a host proof before anything is read, a token minted and deleted inside one script): `s3_db.py` (the sanctioned `w4db.py` wrapper pointed at the main tree), `s3_a_measure1/2.php`, `s3_c_measure1/2.php`, `s3_b_measure1.php`, `s3_c_wire_interviews.php`, `s3_c_flows.php`, `s3_c_talent_wire.php`, `s3_live_look.cjs`.

## Issues found and solutions

- The S3 brief's migration command no longer runs: `w4db.py` sets its scratch tree to `D:\dev\w1-scratch\hp_erp`, which now holds only a `vendor` junction (read in source). Solved for this session by `s3_db.py` (same credential handling, main tree).
- The audit's "Talent round-2 migrations not applied" is stale: applied on live 26 Dec (598 / 599) and on dev 28 Dec (591 / 592); all 10 files of the programme are recorded on both hosts (verified).
- The audit's "21 + 9 broken links" double-counts: 21 distinct rows on dev, 0 on live (verified). "210 without a course" counted 21 deleted competencies (verified).
- EVERY live page, for both accounts, fires `GET /api/ai/action-requests` and gets 403 (a red console error on each screen). Not an S3 file: the AI gateway's call; owner S1 / the AI area. Suggested fix: do not call it for a person without the right.
- `geo-ingestion.test.tsx`: crash fixed by a test-only change; the redesigned Ingestion History list no longer prints each item's place beside its name (Harshit's `ingestion-history.tsx`); `company-opportunities-screen.test.tsx:218` (the AI-source tab link, `signal-list.tsx:155-162`): both left for Harshit; Milan decides whether the place text returns.
- `course_jobrole_map` also holds 7 dangling course ids on dev (the same deleted courses): reported, out of scope.
- A live headless Chrome on this network resets its script downloads (ERR_CONNECTION_RESET / ERR_INTERNET_DISCONNECTED) when QUIC is on: launch with `--disable-quic`. Git Bash rewrites leading-slash arguments: set `MSYS_NO_PATHCONV=1` for path arguments.
- A task create also tries a Firebase push, may post to an n8n address, and the browser modal posts the title to an n8n TEST address until S1 removes it; `POST /task` writes no in-app notice (the legacy-task path does). Any test that creates a task must neutralise all three.

## Test and verification results

Part C (run by me, 30 Dec 2026):
- `TalentAssessmentResultTest` + `CandidatePackTest` through the shared lock: OK, 58 tests, 775 assertions (the read path of "competency fit"; `fit_percent`, `strategy`, `competencies` per round).
- `lib/signals` front-end tests: 1,098 tests, 1,094 pass, 4 fail (the 4 known); after my test-only fix of `geo-ingestion.test.tsx`: that file 2 of 3 pass.
- Real-wire runs on dev (each removed what it made by id): My interviews (PASS), write flows (PASS), hiring roles (PASS); live read-only look (PASS on 6 screens + 2 tabs + 3 details; one noise issue). Details: `SMOKE-SHEET.md`, `evidence-s3/`.
Parts A and B: filled in when the helpers' work is reviewed and run.

## Waiting for Milan (live "go" lines)

### Pending Talent / other migrations (C.3, measured 30 Dec 2026, read-only; nothing applied by S3)

All 10 Talent round-2 and interviewer migrations are recorded on both hosts: nothing of them waits. What is pending is the same set as on 28 Dec (`evidence-s3/C3-talent-migrations-{dev,live}.txt`). Each needs your word for THAT file; I never run any of them. Rehearse on `zz_probe_` copies first (DB-RULES), one file at a time, never a plain `migrate`.

| File | Host | What it does, in plain words | Safe? | Your "go" line to copy |
|---|---|---|---|---|
| `2027_02_02_090000_drop_gtm_health_snapshots_and_renewals` | dev | removes two empty tables of the retired Customer Success screens (already done on live on 26 Dec). Its own rule: only after the new back end runs on dev and `gtm:tick --daily` has run | a DROP: needs your word | go: apply 2027_02_02_090000_drop_gtm_health_snapshots_and_renewals on dev |
| `2026_12_28_110000_drop_g2g_partners_table` | live | removes the table of the retired Partner Network (0 rows when checked on 26 Nov). The current code only mentions it in a comment (read in source), so the deployed back end must be the current main first; back it up before (`php artisan signals:backup-tables --tables=g2g_partners`) | a DROP: needs your word | go: apply 2026_12_28_110000_drop_g2g_partners_table on live (after the back end is deployed and the table is backed up) |
| `2026_12_04_000000_codify_g2g_graph_outbox_schema` | live | writes down in git the graph "outbox" table and 144 triggers on 48 live tables that were made by hand earlier; applying it drops and re-creates those triggers | touches 48 live tables (another team's graph work, out of scope this week): needs your word | go: apply 2026_12_04_000000_codify_g2g_graph_outbox_schema on live (only with the Knowledge Graph team) |
| `2026_12_21_000001_create_g2g_competency_relationship_candidates_table`, `2026_12_21_000002_create_g2g_competency_relationship_candidate_events_table`, `2026_12_21_000003_create_graph_health_governance_tables` | live | three new tables for the Knowledge Graph team's review screens (additive; the "DROPS" tag is their `down()`) | additive, nothing reads them until their screens are deployed | go: apply the three 2026_12_21_00000[1-3] files on live (one at a time) |
| `2026_12_21_000004_add_knowledge_graph_health_menu_entries`, `2026_12_22_000001_add_knowledge_graph_competency_relationships_menu_entries` | live | menu rows and rights for those screens | changes what the Administrator profile sees in the sidebar: your word | go: apply the two Knowledge Graph menu files on live |
| `2027_01_21_000002_seed_design_template_samples` | live | adds the ready-made certificate / ID card / circular / letter templates as platform rows every organisation sees (idempotent) | every organisation's Template Management changes: your word | go: apply 2027_01_21_000002_seed_design_template_samples on live |
| `2027_01_27_110000_reorder_organisation_sidebar_rows` | live | puts the Organization sidebar into the flat order of eight pages you asked for | changes the sidebar of EVERY user (you asked for the order, not yet for "live") | go: apply 2027_01_27_110000_reorder_organisation_sidebar_rows on live |

### From item A (nothing to run on live today)
- The course-link repair has NOTHING to repair on live (0 broken of 80, measured). It is a dev clean-up (21 rows). If one day a live dry run finds rows, the go line will be per organisation, with the competency autopilot's state beside it (that switch is a file on the server: only a server person can read it).

## Lessons and traps for the lead (the lead folds them into memory; I do not edit MEMORY.md)

- A task create also tries a Firebase push to the assignee's phone (`taskController::sendTaskNotification`), posts to `N8N_TASK_WEBHOOK_URL` if set, and the browser modal posts to an n8n test URL until S1 removes it: any test that creates a task must neutralise all three.
- The backend test workflow was removed on 22 Dec at Milan's request: no machine but the developer's runs the PHP tests.
