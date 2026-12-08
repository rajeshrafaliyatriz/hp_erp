# Capability Intelligence: final report on your 23 points

> **Note of 8 December 2026 (owner's order): the evidence files were deleted.** The folder `_evidence/` (about 900 files: screenshots, check scripts, raw outputs and the before-image backups written by the database commands), the migration-draft copies and scripts inside `tracks/`, and the safe-copy backups (`D:\g2g-capability-safecopy`) no longer exist, and they were never committed. This document still names them in many places; read those names as history. What remains is this record: the plans, decisions, findings, test log, checklists and reports. The migrations themselves are in `database/migrations`. **The 'undo' commands written in the ledgers still exist as commands, but the before-image file each one needs is gone, so they can no longer be run.**

> **Update of 8 December afternoon: the Capability dashboard was fully redesigned** (plain-language summary sentence, a to-do list first, a real calendar, one shared kit for every module's dashboard). Record, research, decisions and checks: `14-DASHBOARD-REDESIGN.md`.

**For:** the product owner. **Written:** Monday 7 December 2026, evening (track RV1, a review of the records; no code or data was changed to write it).
**How to read it.** Every status sentence ends with a cite: (TL: date + step) is a row of the test log, (PR: step) is a row of the progress file. Each check names its KIND: **code test** (automatic tests on an in-memory copy or a pretend screen, no real server), **real API** (a script calling the running dev back end), **real browser** (a browser driven on the dev front end), **SELECT** (a read-only database query, dev or live), **read** (read in the source only). I never write "works" for something that was only code-tested; I write "built and tested in code, checked on dev by ...". "Dev" is the test copy of the app and its database; "live" is db3. Test logins: admin = user 28 (Scholar Clone), employee = user 63 (Milan Baldaniya), user 42 (Rajesh) as a plain employee.
**One re-check I ran for this report:** a SELECT on dev and on live of which database steps exist (section 4). It matched the records.

## 0. Update of 7 December, late evening: your final decisions, built and checked

*Written for the owner, in plain words. The detailed evidence of every step is in `07-TEST-LOG.md`, the working list is `13-IMPLEMENTATION-CHECKLIST.md`.*

**In one paragraph.** Everything in your "Final Business Decisions and Implementation Approval" is built, tested and pushed to the same two branches and pull requests, including the last reconnection of the old skill tables (second push `c5afcc47` / `bfc2be5a`). The database changes are applied on **both** the live database (db3) and the local database, each with a saved "before" copy and a way back. Three things deliberately wait for you, and one thing I could not do because I have no access to your server (the scheduler's timer). Nothing was deployed, no pull request was merged, nothing was force-pushed, no e-mail or message was sent.

### What happened to each of your sections
| Your section | Result |
|---|---|
| 1 Scheduler and e-mail | **Built, not switched on.** E-mail from events is OFF by default; two jobs that act for good (escalating 37 waiting leave steps, deleting 48 old trashed documents) are HELD until you release them; the broken `sync:data` job is gone; the overdue-plan and credential checks run daily at 07:00 India time; a read-only "pre-flight" command shows exactly what the first start would do. The 104 expired credentials were corrected earlier. The only missing piece is the server's timer line: I cannot reach your server (see "What I need from you"). |
| 2, 3 Git and database steps | Pushed to `Milan-2` and `milan1` (never forced, nothing merged by me). Database steps applied on **db3 and local**, before-images saved. |
| 4 Screens | All five screens: sentence case, write buttons hidden from people who may not use them (the server still refuses them), a confirmation before every destructive action, the progress ring and trend arrows fixed, the shared status badge readable (2 to 1 became 6 to 9 to 1). Seen in a real browser as administrator and employee. |
| 5 Legacy skills | Audited fully. **The skill library is not legacy: it is the live Skill item store and stays.** The old role-skill rows (87,804) are migrated as a non-enforcing reference with a complete old-to-new map: every old row has exactly one map row, the old tables are byte-for-byte unchanged (checked by checksum), nothing was dropped or deleted. 96 old matrix ratings became real ratings (with their own dates), 168 level descriptions were carried over, HR can "promote" a reference into a real requirement. The graph edge, the AI assistant reports, the Directory tab and the skill drawer now read the new data (shapes unchanged); the clean-up of unused old code waits for 30 days of usage counters. |
| 6 Taxonomy | Done earlier: five standard groups, Behavior/behavioural merged in organisation 3, organisation 1's 199 competencies untouched except the 177 already filed by their own category. |
| 7 Approval gate | OFF. Organisation 6's competencies were approved (30 on db3). |
| 8 New engine for all organisations | Previews for every organisation, then a rollout command with waves, a before-image and a rollback. **ON for 17 organisations on db3. Held: organisation 7** (see decisions). |
| 9 Weights | Unfiled competencies keep an equal share; the 9-box still ignores self-ratings. |
| 10 Permissions | HR Executives cannot change the switches or weights; an employee cannot read **or overwrite** HR's private note about them (I found and closed the overwrite hole myself); pickers show only active people of the right organisation and no longer stop at 500; frameworks are adopted only when active; a default level per framework competency can be set. |
| 11 Course, assessment, certificate | A certificate now needs a passed, valid assessment. A course with no assessment raises one alert on the Capability Gap Inbox (a new tab), learners who finished the lessons are "awaiting assessment" with their progress kept, and each is told once when an assessment is published. A passed assessment never writes Expert and never lowers a level. |
| 14 Tasks as evidence | A finished task can count as evidence for the competencies it is linked to; only **another person's** approval verifies it; a level changes only if you switch that rule on (it is OFF). |
| 15 Data cleanup | Expired statuses corrected; manager conflicts and missing employee facts reported with nothing guessed (4 conflicting managers, all organisation 6); the "test ratings" mechanism is built, **and on 8 Dec the 24 fixture ratings of group 1 were marked on db3**. |
| 16, 17 Quality and testing | See the numbers below. |

### Numbers
- **Tests, all passing:** backend 140 files / 1,116 tests; frontend 77 files / 774 tests; the type-check shows only the 13 old errors that were there before; the trial merge with `main` has no conflicts.
- **Real checks** (the real code with real logins on the dev database, each with a cleanup record): evidence and certificates all matched; the "no assessment" story 16 of 16; tasks as evidence 21 of 21; permissions 20 of 20; screens 60 of 60, 54 of 58, 38 of 42 (the misses were each looked at: timing slips in my own check scripts, and one phone-width scroll the screenshot shows is fine).
- **Pull requests:** backend https://github.com/rajeshrafaliyatriz/hp_erp/pull/628 (head `c5afcc47`, mergeable, clean); frontend https://github.com/zeeltank/g2gv0/pull/432 (head `bfc2be5a`, mergeable; the Vercel build was still running when I looked). **Merge the backend first.**

### What changed in the live database (db3), all with a saved before-copy and a way back
Additive tables and columns for evidence, certificates, alerts, task links, the legacy map and the test-ratings flag; two in-app notice templates; the legacy map and 68,008 non-enforcing role-skill references; 96 ratings, 168 level rows and 23 new wrapper competencies (organisations 1 to 3); the three engine switches ON for organisations 1 to 6 and 8 to 20. The old skill tables were not changed. The code that reads all this is **not deployed**, so nothing on your live site behaves differently yet.

### Decisions I need from you (none blocks the rest)
1. **Organisation 7's engine switch: DONE on db3 (7 Dec night), on my decision after you asked me to decide.** Turning it on changes 821 of its 1,300 measured rows: 393 requirements have no target (they would read "no target" instead of "met"), 657 rest on people rating themselves (they would read "unverified"), and the people "meeting every requirement" go from 9 to 0. That is the honest result of your own rules, but it is a big visible change and HR could first set the missing targets. One line applies it: `php artisan capability:engine-rollout --tenant=7 --include-large --apply --connection=live`.
2. **The test ratings: DONE on db3 on 8 Dec after your yes (the 24 ratings of group 1 are marked; the admin's own 10 are left alone; the undo command is in `07-TEST-LOG.md`). Earlier text, kept for the record: the permission layer had blocked the write and I did not work around it.** My decision: mark group 1 (24 ratings) and leave group 2 (the admin's own 10). Run: `php artisan capability:mark-test-ratings --tenant=6 --only=assessor:325 --apply --connection=live`, or approve it for me. Two groups: 24 ratings written by one account in 15 seconds on 14 October (people 28, 33, 61), and 10 ratings the admin gave themselves. Marking them makes them stop counting (they stay on file). Say "mark group 1", "mark group 2" or both.
3. **Five draft frameworks** (four in organisation 1, one in organisation 3) cannot be adopted until someone activates them. Intended, but they are now visible as blocked.
4. **The role-merge feature deletes duplicate legacy skill rows** when two roles are merged. I left it alone (about 118 places read that table and most do not look at a "deleted" mark). Do you want it changed, with every reader taught about deleted rows?
5. **Course certificates after deploy.** Only 4 of 98 courses on db3 have a valid assessment today, so after deploy almost no course will certify until HR publishes one. The new tab lists exactly which courses. If you would rather phase this in, tell me.

### What I need from you for the scheduler (the one thing I could not do)
I have no access to your server's timer. Before adding it: (1) on the server run `php artisan scheduler:preflight` (read-only; it must say 0 failing); (2) check there is no existing timer (`crontab -l -u <web user>`); (3) add exactly one line: `* * * * * cd /path/to/hp_erp && php artisan schedule:run >> /dev/null 2>&1`. Release the two held jobs only on purpose, by removing their names from `SCHEDULER_HOLD`. Also **the server's `.env` must contain `NEO4J_URI`** (the example is in `.env.example`); without it four screens' data calls fail, including the gap behind My Capability. This comes from the graph work that is already on `main`, not from this work.

### Deploy order
Backend pull request first (then `php artisan config:clear` and `composer dump-autoload`), then the frontend pull request. The database changes are already in place, so nothing needs running except what is listed above. To go back: every database step has a rollback command in `10-LIVE-DEPLOY-CHECKLIST.md` and in the ledger of `07-TEST-LOG.md`.

---

## 1. One page

**In one sentence:** on the test copy, 20 of your 23 points are built and checked, 2 are partly built and 1 (point 9) was a question, not a build; **none of the new code is on the live site yet**, and the live database holds only the database half of five changes.

| Group | Count | What is counted |
|---|---|---|
| DONE (finished, nothing left) | 24 / 5 / 4 | 24 of your decisions answered (DEC1-DEC24); 5 changes applied on the live database (HR rights 80 rows, sidebar rights 239 rows, three new database pieces); 4 read-only reviews finished (TE1 role and route matrix, TE2 other-organisation probe, FO12 old-code inventory, UX design audit) |
| BUILT BUT NOT LIVE | 22 + 25 | 22 of the 23 points (20 built, 2 partly) and 25 of the 34 extra items (23 built, 2 partly) are built on dev, none deployed; plus 3 database steps ready on dev only and 6 switches that are OFF everywhere |
| NOT DONE | 16 | listed below |
| WAITS ON YOU | 30 | the numbered list in section 5; items 1-5 are goes (merge, second pair, live database steps, the taxonomy seed) |

**Step count, quoted not recomputed:** the progress file says 67 of 79 steps (about 85%) on the afternoon of 7 Dec; that was written before FO11, TE2, the UX audit and the FO12 inventory were finished, and no later total exists (PR: Monday afternoon row).

**Built but not live, in three parcels (git status read 7 Dec evening):** (a) the first batch is committed and pushed in two pull requests, back end #628 and front end #432, recorded as clean and waiting for you (PR: Monday step 1); (b) the Competency Taxonomy is in two local commits, not pushed; (c) everything else built on 7 Dec is uncommitted: 104 entries outside Docs in the back-end repo and 96 in the front-end repo (an untracked folder counts as one entry, so these are sizes, not file counts). **Switches built and OFF everywhere:** three engine switches (no target is not met, self-rating is unverified, stale after N days), the approval gate, the plan-closing switch, the role-fit weights switch (TL: 2026-12-07 whole-set; checklist section TE6).

**Not done (16):** (1) the six design passes UX1-UX6 (the audit is done, your direction is awaited); (2) TE3, the end-to-end story test: deliberately NOT run on 7 Dec (lead's note in PROGRESS): it needs `events:react`, which delivers every pending notification of every organisation, and e-mail is open for organisations 6 and 15; it should be run once the owner has answered the scheduler and e-mail questions, on a copy or with the e-mail gate closed; (3) TE4 (phone, tablet, keyboard, accessibility script) and TE5 (data-tidy proposals): being written right now, not reviewed or run; (4) retiring old code (FO12: inventory only); (5) real work becoming competency evidence (GAP6); (6) the fourth notice "approval waiting" and the schedule lines for the other three (held for the scheduler answer); (7) the Framework screen still opens on a grid of dashes (GAP23) and its "Job Roles Mapped" tiles still count the old table; (8) "View all gaps" and "2 of 5" on the Dashboard (GAP32); (9) the Approvals screen has never been opened in a browser and two writers' refusals ran only in code tests (GAP33); (10) an employee starting their own plan, and "Ask for a course"; (11) a screen to set a default level per framework member, and a switch for plan closing; (12) marking old test ratings as test data and making the engine skip them (DEC19); (13) the taxonomy seed (never run anywhere) and the taxonomy tables on live; (14) managing a third skill-category level, a "criticality" import column, moving old skill competency-type values; (15) any look at the new pages on the live site, the dark theme, or widths under 1000 px; (16) GAP25, GAP27, GAP28, which wait for your answer.

## 2. Your 23 points

### 1. Redesign Capability Health - BUILT, polish pass not done
**Was wrong:** a busy wall of numbers; a rating a person gave about themselves counted as assessor-rated.
**True now:** the Dashboard answers "Are we ready? Can I trust it? What next?" then the biggest gaps with a Fix button and a By Center card; the old figures sit one click down. A self-entered rating now counts as self-rated (dev organisation 6: 30 of 56, was 20; live organisation 6: 25 of 80, was 11).
**Steps / see it:** DA1, DA2, QF29 done; UX1 (design polish) not done. Capability Intelligence > Dashboard, admin 28.
**Evidence:** DA2 code tests plus real browser 24 of 25 (the one miss was a wording slip in my test, the picture is right) (TL: 2026-12-05 DA2 + FO1d Dashboard part). QF29 real API + real browser 4 of 4, SELECT oracle on dev and live (TL: 2026-12-05 QF29).
**Limit:** "View all gaps" not built; "2 below" not "2 of 5" (GAP32); unverified and stale rows show only for an organisation that switches them on (all OFF).
**Where the evidence is:** `_evidence/2026-12-05/da2/`, `qf29/`.

### 2. Dashboards for admin and employee - BUILT (a manager view too)
**Was wrong:** an employee saw the whole admin Dashboard; no employee landing page; no manager view; the sidebar showed admin screens to employees and fewer screens to managers than to employees.
**True now:** an employee is sent to My Capability ("2 of 3 requirements met", one next step, level bars, coming up); the Dashboard numbers, approvals queue and campaign data are for the roles that read people records; a manager can switch the Dashboard to "My direct reports" (a view filter, not a security limit); the sidebar follows what the server answers.
**Steps / see it:** QF24, QF28, DA3, DA4, DA5. Talent > My Capability as 63; Dashboard as 28; user 42 with a borrowed manager profile on dev.
**Evidence:** QF24 real API 59 of 59 + real browser 33 of 33 (TL: 2026-12-05 QF24); DA3 real browser 35 of 35 (TL: 2026-12-05 DA3); DA4 real API + browser 31 of 31, borrowed profile put back (TL: 2026-12-07 DA4); QF28 real API 21 of 21 (TL: 2026-12-05 QF28).
**Limit:** the sidebar rights are already on live but the pages are not (section 4); the manager's "What next" cards still offer admin jobs the manager may not do.
**Where the evidence is:** `_evidence/2026-12-05/qf24/`, `da3/`, `qf28/`, `_evidence/2026-12-07/da4/`.

### 3. Skill Taxonomy to Competency Taxonomy - BUILT, empty everywhere
**Was wrong:** competencies had no taxonomy; "Category" showed the framework name; 199 "migrated" sat in a category column.
**True now:** the button reads "Skill categories"; a two-level tree (group, then category), a "Needs a category" queue and a Category field exist, with a seed that has a dry run, an apply and a rollback. SELECT today: dev tables exist and hold 0 rows; live tables do not exist. Live dry run: 14 groups, 65 competencies filed, 201 in the queue.
**Steps / see it:** QF1, FO2. Competency Library > Competency taxonomy, admin 28 (empty).
**Evidence:** real API 34 of 34, real browser 12 of 12, 3 deliberate breakages caught (TL: 2026-12-07 FO2).
**Limit:** not on live; the seed was never run; the tree queries and the migration were not tested on the live MariaDB 10.1; code is in two local commits, not pushed; three answers wait for you (section 5, item 6).
**Where the evidence is:** `_evidence/2026-12-05/fo2/`, `tracks/2026-12-05/I-fo2/HANDOFF.md`.

### 4. Competencies connected to development plans - BUILT
**Was wrong:** plans looked up competency names in the old skills table (another organisation's words); nothing stored the start, the target or the source; "completed" meant every action ticked.
**True now:** right names (QF3); a plan stores competency, starting level, target level and source (PL1); a plan has a named approver and a recorded decision, and the person ticks their own actions (PL2a); a plan closes only when the one engine says the gap is met, or a manager gives a reason (PL2b, switch OFF).
**Steps / see it:** QF3, PL1, PL2a, PL2b. Talent > Development & Career Paths > open a plan, 28 and 63.
**Evidence:** QF3 SELECT oracle on dev and live (tenant 1: 812 rows, 0 changed; tenant 6: 14 rows corrected) (TL: 2026-12-05 QF3); PL1 real check 50 of 50 (TL: 2026-12-05 PL1); PL2a real API 51 of 51 + browser 58 of 58 (TL: 2026-12-07 PL2a); PL2b real check 50 of 50 (TL: 2026-12-07 PL2b).
**Limit:** the 165 existing plans keep empty start and target (not back-filled); with plan closing ON, organisation 1's 45 completed plans each need a reason (they point at older skills); no screen turns plan closing on; live holds 25 plans stuck "pending approval", 8 naming the person as their own approver.
**Where the evidence is:** `_evidence/2026-12-05/qf3/`, `pl1/`, `pl2a/`, `pl2b/`.

### 5. Skill form versus competency details - BUILT
**Was wrong:** the Skill form had 31 fields, about 15 of them competency facts; the Competency form silently threw 8 fields away.
**True now:** ten competency details are saved in their own small table and read back; the Skill form holds only Title, the three category levels, Description and Status; the other 24 columns are hidden but kept, and a save cannot blank them.
**Steps / see it:** QF4, FO3, FO5. Competency Library > create or open > Edit; Capability Library > Skill > Edit, 28.
**Evidence:** FO3 real check 56 of 56, and after the audit-column fix an API-only re-run 27 of 27 that asserts the audit rows (TL: 2026-12-05 FO3 (track A) and REVIEW FINDING); FO5 real check 16 of 16 (TL: 2026-12-05 FO4 + FO5); QF4 real browser 17 of 17 (PR: QF4).
**Limit:** the table is on live but the code is not; the 244 existing competencies start empty; moving old skill competency-type values onto competencies is a data decision, not done.
**Where the evidence is:** `_evidence/2026-12-05/fo3/`, `qf4/`, `tracks/2026-12-05/B-fo4-fo5/HANDOFF.md`.

### 6. How skill levels work - BUILT
**Was wrong:** three unrelated things called "level"; a six-level scale beside an engine that only knows five.
**True now:** your five words (Awareness to Strategic Leadership) show on the Proficiency tab, rating panels, role requirements and the profile; level 6 stays in the data, hidden; HR can write "what this level looks like" (up to 500 characters per level) and the rating screens show it; a decimal such as 2.8 is shown as "between Working Knowledge and Applied Expertise".
**Steps / see it:** QF18, FO7. Competency Framework > Proficiency Scale (28); open a competency > levels; My Capability (63).
**Evidence:** QF18 real browser 14 of 14 (TL: 2026-12-05 QF18); FO7 real API 22 of 22 + real browser 21 of 21 (TL: 2026-12-07 FO7).
**Limit:** the server still accepts a level number up to 20 when a scale level is added (read in source, 7 Dec; the write is now behind the matrix lock and no button offers it); six other places still print a raw decimal; no AI helper exists to draft descriptions.
**Where the evidence is:** `_evidence/2026-12-05/qf18/`, `fo7/`.

### 7. KASBA directly on roles and tasks - BUILT
**Was wrong:** no way to see what a role or task needs by Knowledge, Ability, Skill, Behaviour, Attitude.
**True now:** "What this role needs" and "What this task needs" appear inside the existing panels, worked out from the requirements already used, so nothing new has to be kept up to date.
**Steps / see it:** FO6. Competency Framework > Role Requirements and Task Competencies, 28.
**Evidence:** real API 48 of 48 + real browser 17 of 17; SELECT oracle with 0 differences over every role and mapped task of tenants 6 and 7 on dev and live (TL: 2026-12-05 FO6).
**Limit:** read-only by your choice (DEC2 = A); a task shows no level because a task has none; a direct KASBA-to-role map (option C) was not built.
**Where the evidence is:** `_evidence/2026-12-05/fo6/`.

### 8. Why skills are separate from KASBA - BUILT (words only)
**Was wrong:** "KASA" (four kinds) beside five kinds in screens, chat and AI wording.
**True now:** one KASBA vocabulary in the job-role card, Capability screen, the chat action "Add a KASBA entry", one AI prompt and five AI dataset strings.
**Steps / see it:** FO4. Capability Library tabs; a job role > KASBA attributes, 28.
**Evidence:** a source-reading wording test (14 checks, 7 failed first) and a code test of the skill controller; no browser run (TL: 2026-12-05 FO4 + FO5).
**Limit:** no table, route or scale was renamed; the client deck still quotes the old card name; what the AI says after the prompt change was not measured.
**Where the evidence is:** `_evidence/2026-12-05/fo4/`.

### 9. Do we still need competencies - DECISION, nothing to build
**Was wrong:** it was unclear whether KASBA on roles makes competencies redundant.
**True now:** yes, keep them: 21 tables carry a competency id (SELECT on live). You chose "keep them and show an automatic breakdown" (DEC2 = A).
**Steps / see it:** none to build; the breakdown is point 7.
**Evidence:** decision log DEC2 (PR: GATE1); SELECT recorded in the review (PR: point 9).
**Limit:** the FO12 inventory lists the old skill-era code that could be retired; nothing was retired.
**Where the evidence is:** `02-REVIEW-23-POINTS.md` point 9, `tracks/2026-12-05/Z-fo12-inventory/FO12-INVENTORY.md`.

### 10. Taxonomy drawer shows three levels - BUILT
**Was wrong:** the drawer showed two of the three stored category levels.
**True now:** category, sub-category and the third level are shown as stored, a level that only repeats its parent is hidden, and the drawer is titled "Skill categories".
**Steps / see it:** QF5. Competency Library > Skill categories, 28.
**Evidence:** code tests (3 breakages caught), SELECT oracle on dev and live tenants 6 and 7, real browser 10 of 10 (TL: 2026-12-05 QF5).
**Limit:** the third level is read-only; renaming, adding or deleting it needs server support and was not built.
**Where the evidence is:** `_evidence/2026-12-05/qf5/`.

### 11. "KASA" and "Archive Skill" - BUILT
**Was wrong:** stale words and two archive buttons; archive saved a value nothing treated as hidden and restore overwrote the review state.
**True now:** the words read Framework, Category, Criticality and "Archive competency"; an archived competency leaves the pickers, keeps its name where it is already used, and stops counting in gaps; archive and restore each write one audit row and a restore puts the earlier review state back.
**Steps / see it:** QF1, QF2a, QF2b, FO11. Competency Library > open a competency, 28.
**Evidence:** QF1 real browser 18 of 18; QF2a 5 of 5; QF2b real check 39 of 39 (TL: 2026-12-05 QF1, QF2a, QF2b (track D)); FO11 real API 17 of 17 (TL: 2026-12-07 FO11).
**Limit:** 0 archived competencies exist on dev or live, so no number moves today (SELECT, PR: Monday afternoon row); the task panel does not yet draw the reason words "archived" / "not approved".
**Where the evidence is:** `_evidence/2026-12-05/qf1/`, `qf2b/`, `fo11/`.

### 12. Competency approval screen - BUILT, gate OFF, screen not seen
**Was wrong:** "Approved" was a label, not a gate; self-approval, a dead link, an optional reject reason.
**True now:** a real gate behind a per-organisation switch, OFF everywhere: only approved competencies can be used, "Approve existing", a reject needs a reason, a self-approval switch, editing an approved competency sends it back; with the gate on, unapproved items leave the gap (FO11).
**Steps / see it:** FO10, FO11. Audit & Activity Center > Approvals, 28.
**Evidence:** real check 53 of 53 plus a SELECT oracle (TL: 2026-12-05 FO10 (track H)); FO11 17 of 17.
**Limit:** the Approvals screen was never opened in a browser and the course and task writers' refusal ran only in code tests (GAP33); switching the gate on today would empty every gap of tenant 6, because all 22 of its requirements sit on unapproved competencies (TL: 2026-12-07 FO11).
**Where the evidence is:** `_evidence/2026-12-05/fo10/`, `fo11/`.

### 13. Competency Framework screen - PARTLY (two named pieces left)
**Was wrong:** 17 writes had no role lock; "Add Competency" lost what was typed; Clone copied the wrong framework; delete did not ask; "Job Roles Mapped 149 / 270" counted an old table.
**True now:** the 17 writes carry the matrix lock; Add competency saves what is typed; delete asks; Clone copies the framework in view; the Weighting, Proficiency, Reconciliation and Role Requirements tabs were changed (points 6, 17, 18); a framework can be adopted (point 14).
**Steps / see it:** QF4, QF19, QF20, FO9 done. Competency Framework, admin 28 (an employee still SEES write buttons; the server refuses them).
**Evidence:** QF20 real backend 28 of 28 (TL: 2026-12-05 QF20); QF19 real browser 11 of 11, nothing written; TE2 probe: 201 passed, 0 failed (TL: 2026-12-07 TE2).
**Limit:** missing: the old "Job Roles Mapped" tiles (FO12 item L3, "hide first") and the first-open grid of dashes (GAP23); write buttons still drawn for roles that cannot use them (UX3).
**Where the evidence is:** `_evidence/2026-12-05/qf19/`, `qf20/`, `te2/`.

### 14. Why frameworks, why competencies - BUILT
**Was wrong:** a framework was a label that nothing read.
**True now:** you chose "an approved model roles can adopt" (DEC3 = A): preview, tick, confirm, and only the missing requirements are added; nothing already required is changed. Membership is the competency's own framework field.
**Steps / see it:** FO9. Competency Framework > Reconciliation > "Use framework", 28.
**Evidence:** real API 25 of 25, an independent ledger oracle ALL PASS, real browser 15 of 15 (TL: 2026-12-07 FO9).
**Limit:** 8 of organisation 6's 10 frameworks have no default level per member and no screen sets one, so adopting them adds nothing; a draft framework can be adopted.
**Where the evidence is:** `_evidence/2026-12-05/fo9/`.

### 15. Is a framework a bundle of competencies - BUILT (same step)
**Was wrong:** a bundle by filing only; tenant 7 holds 660 empty stub frameworks of 664 (PR: point 14-15).
**True now:** yes by filing, and now by use: adopting a framework turns its members into a role's requirements (point 14).
**Steps / see it:** FO9. As point 14.
**Evidence:** as point 14 (TL: 2026-12-07 FO9).
**Limit:** the 660 stubs are untouched; no default levels.
**Where the evidence is:** `_evidence/2026-12-05/fo9/`.

### 16. Task Competencies: search and "Full Stack" - BUILT
**Was wrong:** 200 of 2,761 catalogue roles from every industry were offered A to Z; Full Stack Developer was number 999; a failed load read "No roles match".
**True now:** your organisation's own roles come first (266; Full Stack Developer at position 105), typing searches all roles, and the box says "Loading roles" or "could not be loaded".
**Steps / see it:** QF6. Competency Framework > Task Competencies, 28.
**Evidence:** real API + real browser 11 of 11 (TL: 2026-12-05 QF6).
**Limit:** the review found 4 custom roles with no catalogue tasks that cannot be picked (measured before QF6, not re-measured); I found no record that tasks written by the organisation itself were covered by QF6 (unverified).
**Where the evidence is:** `_evidence/2026-12-05/qf6/`.

### 17. What is Reconciliation - BUILT
**Was wrong:** four lists with no buttons, cut at 50 without saying so, and advice that did not clear a row.
**True now:** each list shows its real count and 50 more on request, rows have a button to the screen that fixes them, and each list says what clears a row. After FO9 the lists read one membership source and clear: live organisation 6 "no framework" 17 to 0 and "not applied" 6 to 8; organisation 7 "no framework" 2,251 to 0.
**Steps / see it:** QF16, FO9. Competency Framework > Reconciliation, 28.
**Evidence:** QF16 real browser 10 of 10 and a 2,251-row code test (TL: 2026-12-05 QF16); the live and dev counts are the track's read-only controller run (TL: 2026-12-07 FO9).
**Limit:** those numbers move when the back end is deployed without any data change; "Filed under #354" still shows an id, not a name.
**Where the evidence is:** `_evidence/2026-12-05/qf16/`.

### 18. Weighting shows Skill Taxonomy - BUILT, nothing to weigh yet
**Was wrong:** the tab listed skill categories as competency categories with percentages nothing read.
**True now:** the false list is gone; a real panel sets a weight per taxonomy group and an overall "Role fit %", behind a switch that is OFF; with no weights saved every group counts equally.
**Steps / see it:** QF17, FO8. Competency Framework > Weighting & Configuration, 28.
**Evidence:** QF17 real browser 6 of 6 (TL: 2026-12-05 QF17); FO8 SELECT places check dev t6 13 of 13 and t7 13 of 13, real browser 24 of 24 with two throwaway groups (TL: 2026-12-07 FO8).
**Limit:** the taxonomy is empty on dev and absent on live, so no real organisation has a group to weigh; the arithmetic was proved on hand-worked numbers and on real ratings with a made-up in-memory taxonomy.
**Where the evidence is:** `_evidence/2026-12-05/qf17/`, `_evidence/2026-12-07/fo8/`.

### 19. Are proficiency levels working - BUILT
**Was wrong:** a six-level scale with "Create New Scale" beside an engine of five; level 6 could never be rated.
**True now:** five levels with your words, no Create New Scale, Edit Scale or delete, level 6 hidden not deleted, a description per level and honest decimals (point 6).
**Steps / see it:** QF18, FO7. Competency Framework > Proficiency Scale, 28.
**Evidence:** as point 6 (TL: 2026-12-05 QF18; 2026-12-07 FO7).
**Limit:** the level cap of 20 on the server remains (point 6); the engine still compares a decimal level with a whole target.
**Where the evidence is:** `_evidence/2026-12-05/qf18/`, `fo7/`.

### 20. Employee self-rating permission - BUILT
**Was wrong:** an employee saw "You do not have permission"; HR could rate their own record; the picker offered 10 disabled people; two engines disagreed on one page.
**True now:** your own row shows the self-rating panel; HR cannot rate their own record through the HR path (refused, with a pointer to My Capability); the picker lists the 11 active people; the grid, card, sidebar and export read the one engine.
**Steps / see it:** QF7, QF8. Talent > Employee Profiles > your own row > Competency Ratings, 63.
**Evidence:** QF7 real server probe + real browser 20 of 20; QF8 real API + browser 24 of 24 as 28, 63 and 42 (TL: 2026-12-05 QF7, QF8).
**Limit:** the History tab and a collapsed "old matrix" block still read the old matrix (FO12 L6); managers cannot rate their reports (DEC9 = look only); 10 self-entered ratings (dev and live) and 24 old test ratings (live, 14 Oct) are still in the data and not marked as test data (DEC19, section 5 item 22).
**Where the evidence is:** `_evidence/2026-12-05/qf7/`, `qf8/`.

### 21. Employee card N/A and Actions - BUILT, data still to fill
**Was wrong:** six "N/A" and a four-item Actions menu that failed for employees.
**True now:** the card reads the Employee Directory and says "Not recorded" with where to add it; the Actions menu is gone; Employee Number, Joined Date and Experience are on the Add and Edit forms; every new employee gets an Employee ID; a hire copies the offer's manager.
**Steps / see it:** QF9-QF13. Talent > Employee Profiles > a person, 28 and 63.
**Evidence:** QF9 SELECT oracle 0 differences for 11 people + real browser 12 of 12; QF10 36 of 36; QF13 21 of 21 with every save aborted (TL: 2026-12-05 QF9, QF10, QF13). QF11 and QF12 were built and tested in code with SELECT dry runs only; no real create or accepted offer was run (TL: 2026-12-05 QF11, QF12).
**Limit:** 11 tenant-6 people lack joined date and experience (one has an Employee ID); 4 manager mismatches wait for you; no offer has ever been accepted anywhere.
**Where the evidence is:** `_evidence/2026-12-05/qf9/`, `qf10/`, `qf13/`.

### 22. Certifications: expiry and download - BUILT, reminders dormant
**Was wrong:** four different "expiring soon" windows; no download; employees could add nothing; two kinds of certificate mixed.
**True now:** one 90-day window everywhere; My Certifications lists course certificates with a Download PDF (a real PDF came back); employees submit their own credential for HR to verify; the register has a read-only Course certificates tab; a verified credential downloads as a one-page PDF in the Learning look; reminders at 90, 60 and 30 days.
**Steps / see it:** QF14, QF15, PL4a, PL4b, PL4c, PL4d. Talent > My Certifications (63); Talent > Certifications (28).
**Evidence:** QF14 real browser 14 of 14; QF15 12 of 12 incl. an HTTP 200 PDF (TL: 2026-12-05 QF14, QF15); PL4a + PL4d real API + browser 48 of 48 (TL: 2026-12-07 PL4a + PL4d); PL4c 26 of 26 (TL: 2026-12-07 PL4c); PL4b code tests and a dry run only (PR: PL4b).
**Limit:** reminders and expiry marking need the scheduler, not confirmed running; its first run would send 25 reminders at once and live holds 62 credentials past their date but not marked; a course certificate does not count as competency evidence; no public verify page for credential PDFs.
**Where the evidence is:** `_evidence/2026-12-05/qf14/`, `qf15/`, `pl4/`, `pl4c/`.

### 23. Plans and career paths - BUILT
**Was wrong:** any employee could read colleagues' plans and change career paths; no approve step; no reminders; steps without requirements.
**True now:** plans, learning and the explorer are per person; career-path writes carry the lock; plan approval, own ticking and closing as in point 4; an in-app "plan overdue" notice; career paths show requirements per step and a person's next role with an evidence-only label (Ready now, Close, Still developing, Not enough information).
**Steps / see it:** QF21, QF22, PL1, PL2a, PL2b, PL3, PL5. Talent > Development & Career Paths, 28 and 63.
**Evidence:** QF22 real API 17 of 17 + browser 8 of 8 (TL: 2026-12-05 QF22); PL3 real API 29 of 29 + browser 27 of 27 (TL: 2026-12-07 PL3); PL5 real write check 14 of 14 and dry-run oracle 18 of 18 (TL: 2026-12-07 PL5).
**Limit:** tenant 6's only path has 3 of 4 steps with no requirements, so the readiness labels are proved by code tests, not on a real person; an employee cannot start their own plan; the notice template is on dev only and nothing is scheduled.
**Where the evidence is:** `_evidence/2026-12-05/qf22/`, `pl3/`, `pl5/`.

## 3. Extras beyond your 23 points (the 34 items of the gap list)

Result: 23 built on dev, 2 partly, 2 rule or operations only, 7 not built. State is "dev" unless stated; none is deployed.

| Gap | What | State | Cite |
|---|---|---|---|
| 1 | self-rating counted as proof | built, switch OFF | FO1b (TL: 2026-12-05 FO1a-c) |
| 2 | a missing target counted as met | built, switch OFF | FO1a (same row) |
| 3 | two gap numbers on two screens | built | QF8, FO1d rest (TL: 2026-12-07 FO1d rest) |
| 4 | no "what level 3 looks like" | built | FO7 (TL: 2026-12-07 FO7) |
| 5 | ratings never go stale | built, switch OFF | FO1c; no rating older than 117 days today |
| 6 | real work never becomes evidence | NOT built | needs scheduler and your rule |
| 7 | forms throw data away | built | QF4, FO3 |
| 8 | other organisations' names | built | QF3 |
| 9 | open permissions | built; reads left open on purpose | QF20-QF25 (TL: 2026-12-05 QF20, QF22-QF25) |
| 10 | screens shown to wrong roles | built; rights also on live | QF28 (TL: 2026-12-05 LIVE apply) |
| 11 | no manager view | built | DA4 (TL: 2026-12-07 DA4) |
| 12 | no notifications | PARTLY: 3 of 4 notices, nothing scheduled | PL5 (TL: 2026-12-07 PL5) |
| 13 | four "expiring" windows | built | QF14 |
| 14 | archive means nothing | built | QF2b, FO11 |
| 15 | import dialog crashes | built | QF26 (real browser 10 of 10) |
| 16 | hire path, employee number, managers | built; data fill left | QF9-QF13 |
| 17 | dev and live differ | rule only | every number here says which |
| 18 | engine had no tests | built | SU6 (TL: 2026-12-04 SU6) |
| 19 | three career engines, four plan forms | PARTLY: one plan store, one readiness engine; old guidance code stays | PL1, PL3; FO12 L7, L8 |
| 20 | library items deletable while used | built | QF27 (real browser 11 of 11) |
| 21 | scheduler probably not running | operations question | your answer (section 5 item 2) |
| 22 | My Capability said "meeting every requirement" | built | QF30 (real browser 7 of 7) |
| 23 | Framework opens on a grid of dashes | NOT built | UX3 |
| 24 | archive left no audit row | built | QF2b |
| 25 | employee can read HR's private note | NOT built | your answer (item 23) |
| 26 | a space lost after a tag | built here; 2 other files untouched | QF10 |
| 27 | people picker open to everyone | NOT built, on purpose | item 24 |
| 28 | role-map read shows another organisation's names | NOT built, on purpose | needs a data tidy first |
| 29 | audit column cut at 50 characters | built; also on live | TL: 2026-12-05 REVIEW FINDING |
| 30 | pickers saw only 25 competencies | built (up to 200; no search box) | QF2b |
| 31 | no screen for the engine switches | built | FO1d rest (real browser 15 of 15) |
| 32 | "2 of 5" and "View all gaps" | NOT built | DA2 follow-up |
| 33 | Approvals screen never browsed | NOT done | before the gate is switched on |
| 34 | engine wording differed from your answers | built; ten places follow | DEC23, DEC24; FO1d rest |

**Found and closed on the way (real faults, each checked):** a division by zero made the role-fit list fail for 12 of 18 roles on dev organisation 7 (TL: 2026-12-07 FO1d rest); an HR reader could pass another organisation's person to the career explorer and get an answer, now refused (TL: 2026-12-07 PL3); the first plan-notice sweep would have announced a backlog of 141 expired credentials and 118 overdue plans, so both sweeps now default to 30 days (TL: 2026-12-07 PL5); a plan rename failed with a server error because the audit column was too short (TL: 2026-12-05 REVIEW FINDING).

## 4. Dev, live and deployed code

| Piece | Dev (test copy) | Live database (db3) | Code on the live site |
|---|---|---|---|
| HR Manager add, edit, delete rights | applied, 12 rows (tenants 6, 7) | applied, 80 rows, 18 organisations | locks not enforced until the back end is deployed |
| Sidebar rights | applied (tenants 6, 7) | applied, 60 hidden + 179 view-only rows, 42 profiles | pages are old code |
| `competency_detail` table (FO3) | yes | yes (batch 499) | no |
| Plan origin columns (PL1) | yes | yes (batch 500) | no |
| Audit column to text | yes | yes (batch 501) | no |
| Taxonomy tables (FO2) | yes, 0 rows | absent | no (two local commits) |
| Plan decision columns (PL2a) | yes | absent | no (uncommitted) |
| In-app notice rows (PL5) | yes, 3 rows | absent | no (uncommitted) |
| Engine switches, approval gate, plan closing, role-fit weights | OFF | OFF (no rows) | n/a |

Sources: TL: 2026-12-05 LIVE (db3) apply; checklist section TE6; **SELECT on dev and live, 7 Dec evening, by me**, which showed live holds exactly three of this effort's database pieces (batches 499-501; the Centers pieces before them belong to other work) and the taxonomy tables, plan decision columns and notice rows are absent there.
**Deployed code:** none of the new code. First batch: pull requests #628 (back end) and #432 (front end), pushed, clean at last record (I did not re-check GitHub). On 5 Dec you said live has no customers and organisation 6 is your own company (PR: 5 Dec row). **Consequence worth knowing:** because the sidebar is decided by the rights rows, the live sidebar may already hide six screens from employees and show managers new ones while the pages behind them are old code (inferred; I did not open the live site).
**The second batch** (taxonomy, plan approval, own credentials, one engine everywhere, plan closing, credential PDF, my direct reports, group weights, notices, career readiness, level descriptions, framework adoption, archived leaves the gap) needs its own commits, three database steps and a deploy; whole-set tests on 7 Dec evening: back end 85 files, 689 tests, 4,850 assertions; front end 54 files, 596 tests; type check = the 13 old errors; lint 0 new (TL: 2026-12-07 whole-set). The 6,788-test full suite was never run, by rule.

## 5. Your open decisions and questions (30), each with my recommendation

1. Merge #628 (back end), pull on the server, then merge #432. **Recommend:** yes, in that order, after reading section 6.
2. Is the scheduler (one `schedule:run` a minute) running on the server? Nobody knows. **Recommend:** ask whoever runs the server this week; reminders, expiry marking and the learning loop are dormant until then.
3. Send the taxonomy and the 7 Dec work as a second pair of pull requests? **Recommend:** yes, after the first pair is live and checked.
4. Run the three database steps on live (taxonomy tables, plan decision columns, in-app notices)? **Recommend:** the first two with the second pair (additive, the back end tolerates their absence); the notices only when you want them and the scheduler answer is in.
5. Taxonomy seed: read the live dry run (14 groups, 65 filed, 201 in the queue) and approve apply on dev first, then live. **Recommend:** dev now, live after the second pair.
6. Taxonomy small answers: is "General" the right starting category; merge the one spelling pair (organisation 3: Behavior and behavioural); give organisation 1 (199 "migrated") the five standard groups (not built). **Recommend:** yes, yes, yes.
7. Approval gate: run "Approve existing" before switching it on, and a browser pass of the Approvals screen first. **Recommend:** keep it OFF until both are done.
8. Engine switches per organisation. Organisation 7 would change most: people meeting every requirement 9 to 0, 657 requirements unverified, gaps stay 193 (preview, PR: FO1d, DEC23). **Recommend:** your own organisation 6 first, after reading its preview.
9. Plan closing for organisation 1 (45 completed plans, 160 plans on older skills): ANSWERED 7 Dec: they are test rows, leave them; keep the switch OFF there (it would ask a reason for each test plan). (DEC25)
10. The 25 live plans stuck "pending approval" (8 name the person as their own approver): ANSWERED 7 Dec by the owner: organisation 1's employees and plans are TEST data (only its KASBA library is real), so leave them; no bulk decision and no re-link are needed. (DEC25)
11. May an employee start their own development plan from "Plan this move"? **Recommend:** yes, a self-service route (DEC20 points that way); not built.
12. Credentials: does a course certificate count as evidence of a competency; reminders for a credential nobody verified; does an HR-entered pending credential count toward compliance (246 rows on tenant 7)? **Recommend:** not yet; no; leave as is.
13. Credential PDF: any HR-verified credential counts as internal; no public verify page; "(Expired)" on expired ones; the verifier's name in the signature slot. **Recommend:** keep all four; decide the public page later.
14. Notices: remind a plan put on hold (built: no); announce the last 30 days only (built); e-mail later; the fourth notice "approval waiting". **Recommend:** keep as built; no e-mail yet; build the fourth with the scheduler.
15. May an HR Executive change the engine switches, group weights and the plan switch (the matrix edit right decides; the HR Manager holds it)? **Recommend:** leave it to the HR Manager and administrators.
16. Role-fit weights: when typed numbers reach 100, should "Not filed" keep an equal share? **Recommend:** yes, so unfiled competencies cannot vanish.
17. 9-box: leave out every self-rated level (built: only a self-rated pass is left out)? **Recommend:** keep as built (DEC23).
18. Does a category change, or editing level descriptions, on an approved competency send it back for approval (gate on)? Built: no to both. **Recommend:** keep.
19. Frameworks: a screen to set a default level per member; require an active framework to adopt. **Recommend:** yes to both.
20. Old code (FO12): approve the 4 "retire now" and 5 "hide first" items in order; answer four questions (keep the Directory "Jobrole Skill" tab; keep assessment campaigns; repoint the AI assistant's six old reports; does anything outside call `/gemini/save-jd`). **Recommend:** yes to the nine; ask about save-jd before closing it.
21. Design (UX audit): may the shared status badge change (133 files use it); sentence case on buttons and tabs; hide write buttons from roles that cannot use them. **Recommend:** yes to all three, Plans and Paths first.
22. Data tidy (TE5, being written now): 4 manager mismatches, 11 people's missing facts, test ratings (the engine does not yet skip marked rows), 62 credentials past date, others. **Recommend:** read TE5's file first; one item at a time, dry run first.
23. May an employee read HR's private note about them (GAP25)? **Recommend:** no, HR only; one small build after your answer.
24. May employees see the whole staff list in pickers (GAP27)? **Recommend:** leave open until a recruiter-aware tier exists.
25. Dashboard: show the work queues on first sight (closed today); should every Fix open the Gap Inbox; different "What next" cards for a team view? **Recommend:** leave as built.
26. My Capability: hide the old empty boxes for a role with no requirements; an "Ask for a course" feature. **Recommend:** hide the boxes yes; the feature later.
27. A "My department" view for department heads, like "My direct reports". **Recommend:** later, same pattern.
28. A second box for the observable signs of a level (0 rows exist). **Recommend:** no.
29. Hide soft-deleted competencies behind requirement rows (dev organisation 7: 93, organisation 15: 26; none on live). **Recommend:** after the test data is cleaned.
30. Real work as evidence (GAP6): should a completed task count, and who verifies it? **Recommend:** later; it needs the scheduler and your rule.

## 6. Risks when the second pair is deployed

1. **Order.** Back end first, front end second; the front end tolerates an older back end, never the reverse. The second pair must come after the first pair is merged (checklist).
2. **Locks.** The matrix locks are ON everywhere the moment the back end is live. HR rights are on live for the 18 organisations that existed on 5 Dec; an organisation or HR profile created later has no such rows (inferred) and would be refused until granted. The emergency lever is `COMPETENCY_MATRIX_GATES_OFF` or an exempt list, not set by default.
3. **Numbers move with no data change.** Reconciliation lists change (point 17); the role-fit list stops failing for roles with no level; an archived competency leaves every gap (0 exist today).
4. **Plan approval word.** A plan update no longer accepts an approval status word; a plan is approved through the decision step. Anything old that sets it directly will be refused (checklist; inferred for outside callers).
5. **Reminders.** When the scheduler starts, the first credential scan sends 25 reminders at once; the register holds 62 past-date rows to be marked (PR: PL4b). Tell people first.
6. **Notices.** Not scheduled; the template rows are absent on live, so the sweeps record nothing there. If added later they announce only the last 30 days by default.
7. **Switches.** The approval gate would empty tenant 6's gaps; plan closing on organisation 1 would need a reason for 45 plans; engine switches change organisation 7 visibly (section 5 items 7-9).
8. **Empty taxonomy.** The taxonomy and the weights panel show nothing to edit until the tables exist and the seed runs; the queue on live would start at 201.
9. **Untested on live's database version.** The taxonomy tree queries and its migration were not tested on MariaDB 10.1 (TL: 2026-12-07 FO2). The TE2 probe refuses to run against anything but dev.
10. **No browser check of the live site, ever.** After deploy, run the read-only places check on live (checklist) and open the Dashboard and My Capability by hand.
11. **Server git.** Never commit evidence pictures: the server's plain pull refuses on them; use fetch plus a fast-forward merge, then rebuild the class map.
12. **Dev is not live.** Tenant 6 holds 22 competencies on dev and 30 on live; a number checked on dev can differ on live.

## 7. Recommendations, in order

1. Merge the first pair as in section 5 item 1; then run the read-only checks on live and look at the Dashboard and My Capability once.
2. Get the scheduler answer (item 2); until then treat every reminder as off.
3. Approve the second pair (items 3-4); I would send the taxonomy last, with its seed dry run read first.
4. Switch nothing on yet. Then, in order: engine switches on organisation 6 after the preview; "Approve existing" and a browser pass of Approvals before the gate; the plan-closing switch only after the re-link proposal is read.
5. Read TE5's data-tidy file when it lands and approve items one at a time with a dry run and a before-image.
6. Approve the design direction (item 21), then the six polish passes; run the TE4 accessibility script once as a baseline.
7. Approve the four "retire now" old-code items, then the "hide first" five (item 20).
8. Close the small gaps: a browser pass of Approvals (GAP33), the first-open Framework grid (GAP23), an employee starting their own plan, a default-level screen for frameworks.
9. Housekeeping: delete the three login tokens still alive on dev (6437, 6438, 6441), the scratch folder on drive D from the release check, and take a fresh safe copy; keep every document and picture out of commits.
10. Fill the progress file's old step table and the review file's status table from this report: they still say "todo" and "findings written" for finished work.

## Notes on this report

- **Where the records disagree:** the step table in the progress file still marks FO7, FO8, FO9, FO11, DA4, PL2 to PL5 as todo or ready, while the "Resume here" rows and the test log show them done; the review file's own status table says "findings written" for all 23. I followed the test log and the Resume rows.
- **Counts** in section 1 are of my own groupings (23 points, 34 gap items); the plan's "79 steps" is a different grouping and is quoted, not recomputed.
- **Not checked by me:** GitHub (no HTTP allowed), the live site, any screen. Everything else rests on the cited rows.
