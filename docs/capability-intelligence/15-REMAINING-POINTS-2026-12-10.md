# Capability Intelligence: the remaining points (10 December 2026)

*Progress document. Written for the owner and for any later session that has lost the conversation. Update it after every step. Repos: back end `hp_erp` (branch `Milan-2`), front end `g2gv0` (branch `milan1`). Databases: local = connection `mysql` (202.47.117.220, MariaDB 10.11), DB3 = connection `live` (128.199.17.97, MariaDB 10.1.48: no JSON, no CTE, no window functions; use `information_schema`, never `Schema::hasTable`).*

## 1. Original requirements (the owner's words, shortened only by removing greetings)

1. **Capability Dashboard** `/module/capability-intelligence/dashboard`: everything looks fine, no change.
2. **Competency Library** `/module/capability-intelligence/competency-library`:
   - Taxonomy drawer still does not show all three levels: level 1 has expand/collapse, level 2 has none, so level 3 cannot be seen. Fix so all three levels can be viewed and navigated.
   - Proficiency Level filter: skills are now KASBA components, why is the filter still shown? Review whether it is needed.
3. **Competency Library, Skill Categories button and approval:**
   - Remove the "Skill Categories" button from this screen.
   - Some competencies have status "Not Submitted". How are they submitted for verification and approval? Which screen reviews, verifies and approves? Explain the complete workflow and check that all required front-end functionality exists.
4. **Competency Framework** `/module/capability-intelligence/competency-framework`:
   - Default tab: opens on "Role Mapping Matrix (View)"; it must open on "Framework Structure" every time.
   - Tenant 7 has many duplicate frameworks: identify and remove them from both the local database and the live database (DB3). Verify associated records and dependencies first so no valid frameworks, mappings or related data are lost.
5. Final instruction: investigate and resolve all points; implement and test through the actual front-end screens.

Standing process rules from the owner (kept): plan first; same quality throughout; keep this progress document and update it after each significant step; do not rely on conversation context; resume from this document; no unsupported assumptions (verify code, database structure, dependencies); parallel agents with clear boundaries and a shared document; efficient, targeted testing then one integration pass; no shortcuts or partial work; continue until all is done and verified; final completion report against the original requirements; never mark a task done unless it is implemented and verified.

## 2. Decisions made with the owner (10 Dec)

| # | Decision | Source |
|---|---|---|
| D1 | Remove the Skill Categories button from the Competency Library. Give the **3-level tree to Libraries & Taxonomy > Skill tab > Taxonomy button** (the shared `TaxonomyManager`). | owner answer |
| D2 | **Hard delete** the empty tenant-7 framework copies on **local and DB3**. Originals 350 to 353 stay. Anything with a dependant stays. | owner answer |
| D3 | On local, **re-file** the mis-filed competencies (13 under 355-358, 5 tenant-6 under 354) to the right originals, proved against live by competency name, **before** deleting. | owner answer |
| D4 | The Proficiency Level filter is not on the Competency Library; it is on Libraries & Taxonomy > Skill tab. Remove it there (the field is already hidden from the Skill form by DEC1/FO5). Keep the API parameter. | my decision, evidence in section 4 |
| D5 | Live drafts 1014 and 1015 (cloned today by one user) are **left** and reported. | my decision (the owner's answer did not name them) |
| D6 | No withdraw-a-submission route is built. Recommended, not built. | my decision |
| D7 | No backup file is kept (owner's standing order); the cleanup is made safe by a computed candidate set, a transaction with assertions and invariants; a compact manifest goes in section 6. | owner standing order |

## 3. Plan and status

Status words: **todo**, **doing**, **done (verified)**, **blocked**.

| Step | What | Who | Status |
|---|---|---|---|
| P0 | This progress document | me | done |
| S0 | Read-only premise checks on raw rows (tenant-7 skill levels, approval status counts, triggers and outbox, `jobrole_id` usage) | me | done (verified) |
| A | Competency Library: remove Skill Categories button and dead code; make Submit for approval discoverable; explain "Not submitted" | agent A | doing |
| B | Skill taxonomy tree (level 2 expands to level 3) and remove the Proficiency Level filter on the Skill tab | agent B | doing |
| C | Framework default tab = Framework structure; Approvals queue fixes | agent C | doing |
| D1 | Local: re-file mis-filed competencies (proved against live) | me | done (verified) |
| D2 | Command `capability:frameworks-cleanup` with tests, dry run first | me | done (verified: 7 tests, 5 mutations caught) |
| D3 | Apply on local, invariants, browser check | me | applied + invariants verified; browser check waits for track C |
| D4 | Apply on DB3, invariants | me | todo |
| V | Real browser pass as admin, HR executive, employee; reviewer agent on the diffs | me + agent | todo |
| F | Commit by explicit file list, push `Milan-2` and `milan1`, open two pull requests, memory notes, final report | me | todo |

## 4. Evidence gathered before building (10 Dec; the three investigations were SELECT / read only)

- **Taxonomy:** the Skill categories drawer (`libraries/taxonomy-manager.tsx`, three hard-coded nested maps at ~:186, ~:325, ~:385) already draws a level-3 list under each level-2 row, but level 2 has no arrow, and level 3 only exists in the data when `micro_category` differs from `sub_category`/`category` (`TaxonomyTree.php:55`). Tenant 7: third level repeats the second on 76 of 76 skills (`02-REVIEW-23-POINTS.md:108`). To re-verify in S0.
- **Proficiency Level filter:** not on the Competency Library (filters there: Status, Framework, Category). It is on `libraries/library-tab.tsx` Skill tab (state ~:181, query ~:208, options ~:372, control ~:885) and applies `where proficiency_level` on `s_users_skills` (`LibraryController.php:673`). Hidden from the form by FO5 (`library-config.ts:150-156`). No test pins the filter.
- **Skill Categories button:** `cm-competency-library.tsx:943` (shown when `rights.write`), Sheet at ~:1539-1566; tests `competency-library-screen.test.tsx:79, 99`. The same tree is reachable at Libraries & Taxonomy (Skill tab Taxonomy button, `library-tab.tsx:784`).
- **Approval workflow:** submit = open a competency, "..." menu, "Submit for approval" (HR/admin), `POST /competency/approvals`, sets `competency.approve_status = 'Pending'` and a row in `s_competency_approvals`. Review = Audit & Activity Center > Approvals tab; decide needs record_owners (administrator, HR manager, HR executive). Gate (`s_competency_settings` approval / `gate_on`) is OFF by default. "Not submitted" = `approve_status` NULL.
- **Framework default tab:** `cm-framework-mapping.tsx:190` falls back to `'matrix'`; deliberate links `?tab=requirements`, `?tab=workflow`, `?tab=framework` must keep working; tests that pin matrix: `framework-screen.test.tsx:123, 144-149, 175-178, 328-331`.
- **Tenant-7 frameworks (verified by SELECT on both hosts):** table `s_competency_frameworks` (soft delete column, no unique index, no database foreign keys). Local 664 rows (498 active, 166 archived); live 666. Originals 350-353 (created 2026-09-30); copies 354-1013 (660 rows, one per job role, 4 x 165, created in one second on 2026-10-01 11:07:56 by one user); live also 1014, 1015 (cloned today). Ids 350-1013 have identical checksums on both hosts. Dependants: items, weights, assessments, cycles, plans, mapping reviews, approvals all 0 for every tenant-7 framework on both hosts. Competencies filed under tenant-7 frameworks: live 18 (on 350-353: 9, 2, 4, 3); local 13 on 355-358 and 5 tenant-6 competencies (443-447) on 354. Safe to delete (no dependant of any kind): local ids 359-1013 (655), live ids 354-1013 (660).
- **Referencing columns:** `s_competency_framework_items.framework_id`, `s_competency_framework_weights.framework_id`, `competency.framework_id`, `s_competency_assessments.framework_id`, `s_competency_assessment_cycles.framework_id`, `s_competency_development_plans.framework_id`, `s_competency_mapping_reviews.framework_id`, `s_competency_approvals` (`subject_type='framework'`), `s_competency_activity_log` (history). Local also has `hpbrain_accreditation_criteria.framework_id` (probably another table; to check in S0).

## 5. Files (filled in as work is done)

Back end (hp_erp, branch Milan-2), by me:
- `app/Console/Commands/CapabilityFrameworksCleanupCommand.php` (new): the cleanup command.
- `tests/Feature/CapabilityFrameworksCleanupCommandTest.php` (new, 7 tests).
- `app/Http/Controllers/Api/Competency/CompetencyLibraryCrudController.php` (one line: `store` writes lifecycle `'active'`, not the number 1) and `tests/Feature/CompetencyDetailsTest.php` (one regression test, proven to fail when the bug is put back).
- `docs/capability-intelligence/15-REMAINING-POINTS-2026-12-10.md` (this file).

Front end (g2gv0, branch milan1), by the three build tracks: filled in when each track reports.

Scratch only (not committed): `refile_local.php` (the guarded local re-file), probe SQL files, in the session scratchpad.

## 6. Manifest of the tenant-7 cleanup

**The rule (computed by the command, never a typed list):** a tenant-7 framework row is a copy when it is bound to a job role, was created before today, has an older, role-less, undeleted original of the same name in the same organisation, and NOTHING refers to it (every table with a `framework_id` column, found in `information_schema`, plus the approval queue's framework rows). Hard delete, one transaction, dependants re-checked inside it, exact row count asserted per batch, after-check.

**Local database (`mysql`, 202.47.117.220), 10 Dec 2026:** dry run = 660 copies, ids 354 to 1013, contiguous, 165 each of NPST Teaching Competency Framework / UNESCO ICT-CFT Digital Teaching Competency / NIEPA/NCSL School Leadership Framework / Administrative & Professional Support Competency Framework; 0 held back; originals kept 350, 351, 352, 353 (13 competencies filed under them). Applied: deleted 660. Before that, the 18 mis-filed competencies were re-filed (section 7, issue 3).

**DB3 (`live`, 128.199.17.97):** dry run = the same 660 (ids 354 to 1013), 0 held back; originals 350 to 353 hold 18 competencies; 6 other tenant-7 frameworks are not copies (the 4 originals and live drafts 1014, 1015). Apply: pending (see section 3).

No backup file is kept (owner's order). What was removed is fully described by this manifest and the rule: the rows were empty.

## 7. Issues found and how they were solved

1. **The "duplicates" are not plain duplicates.** They are 4 originals plus 660 empty per-role copies (4 x 165) made in one second on 2026-10-01 by a bulk load; the app's own Clone and Create cannot do that (no code path creates one framework per role). Solved by a rule based on the rows (above). Recommendation, not built: a duplicate-name check on create and clone, and an approval of any bulk load.
2. **Local competencies pointed at the wrong frameworks** (an id shift): the 13 tenant-7 competencies sat under copies 355 to 358 and 5 tenant-6 competencies under copy 354. Deleting those copies would have orphaned them.
3. **Re-filed on local (D3 decision), proved by competency code against DB3:** NPST-01..04 (ids 455-458) 355 to 350; ICTCFT-01..02 (459-460) 356 to 351; NCSL-01..04 (461-464) 357 to 352; ADMIN-01..03 (465-467) 358 to 353; FSD-SCM/BED/SEC/TST/REQ (tenant 6, ids 443-447) 354 to 348 (live files the same codes under 350-353 and 348). Dry run, then one transaction with per-row assertions: 18 moved; counts after: 348 = 7, 350 = 4, 351 = 2, 352 = 4, 353 = 3. Not a guess from "+5": each row was matched on code, tenant and the original's name.
4. **Found, NOT fixed (out of scope, local data only):** local tenant 6's other competencies 423 to 439 are also filed on frameworks shifted by 2 (for example ITOPS-01..03 under 342 "Product Management Framework" while live has them under 340 "IT Operations and Support"). Frameworks 340 to 349 are not touched by this work, so nothing is lost; tell the owner.
5. **Found: 8 competencies on DB3 carry the lifecycle status `'1'`** (tenant 6, ids 446 to 453), which the migration calls illegal; the cause is `CompetencyLibraryCrudController::store` writing `'status' => 1` (agent finding, to verify at the code). They miss the library's "active" filter. Code fix planned; the 8 live rows are reported to the owner (not changed without his word).
6. **A hard delete of a framework fires the graph trigger on local** (`g2g_kg_s_competency_frameworks_ad` writes `g2g_graph_outbox`; so the graph projection, when it runs, removes the nodes). DB3 has no trigger and no outbox table on this table (S0 read), so the delete there is trigger-free. The local delete wrote 660 outbox rows; that is the intended effect.
8. **The session ended while the three build tracks were running** (10 Dec). Their edits were already in the g2gv0 working tree (10 changed files, 6 new test files) but none had reported. The tracks were resumed from their saved transcripts and told to re-read their own diffs, finish, verify and report. If this happens again: `git status` in g2gv0, read each track's owned files, and re-brief from section 3.
7. My first version of the command named a method `run`, which collides with the framework's `Command::run` and made every artisan call fatal for about 3 minutes (found by the first test run, fixed at once; nothing was deleted by then). Lesson: do not name command helpers `run`.

## 8. Test and verification results

- **S0 (read-only):** tenant 7 skills: `micro_category` equals `sub_category` for 76 of 76 skills on BOTH hosts (so tenant 7 really has two levels); tenants 1 to 6 have many skills with a distinct third level (tenant 6: 113 of 129), so the 3-level tree can be tested on tenant-6 data. Approval gate: only organisation 6 has settings, `gate_on = 0` (OFF) on local; none on DB3. No tenant has framework approvals. `competency.approve_status` NULL ("Not submitted"): tenant 1 (199), tenant 3 (10/11), tenant 7 (13 local, 18 live), tenant 15 (8 live). Triggers on `s_competency_frameworks`: three graph triggers on local (insert, update, delete -> `g2g_graph_outbox`); none on DB3 and no outbox table there. Code that reads a framework's `jobrole_id`: `FrameworkAdoption` (a role's framework), `StudioController` reconciliation; the removed copies have no members and no items, so neither changes.
- **Back end:** `CapabilityFrameworksCleanupCommandTest` 7 tests, 58 assertions pass. Mutations (each made, seen to fail, restored byte-identical): dropping the created-before-today rule fails 2 tests, dropping the "something refers to it" hold fails 4, dropping the organisation filter fails 5, letting an approval of any subject type hold a framework fails 3; removing the per-batch row-count check alone is still caught by two other layers (total and still-exists), and removing all three together fails the rollback test.
- **DB3 before the delete (SELECT, 10 Dec):** framework rows per tenant: 1 = 24, 3 = 1, 6 = 10, 7 = 666; originals 350 to 353 hold 18 competencies; the delete has NOT yet been applied on DB3 (waits for the local browser check, section 3 D4).
- **Store status fix:** `CompetencyDetailsTest` + 7 other competency test files (52 tests, 403 assertions) pass; the new test fails when `'status' => 1` is put back.
- **Local after the delete (SELECT):** tenant 7 has exactly 4 frameworks (350 to 353, status unchanged, no role); competencies filed: 348 = 7, 350 = 4, 351 = 2, 352 = 4, 353 = 3; other tenants unchanged (1: 24, 3: 1, 6: 13 rows of which 10 live); dangling references: competency 0, assessments 0, cycles 0, plans 0, items 0, weights 0, mapping reviews 0, approvals (framework) 0.

## 9. Resume instructions (for a session that lost the conversation)

1. Read sections 1 and 2 (what and why), then section 3 (where we are).
2. `git status` in both repos; another session may have uncommitted Task Management work: stage by explicit file list only.
3. Standing rules: hp_erp `Milan-2` and g2gv0 `milan1` only; no new branch; no force-push; no merge by me; `ls-remote` before every push; DB writes only on local `mysql` and DB3 `live`; never run two probes at once; screenshots and session files stay in the scratch folder and are deleted; a test login must be minted with an ABSOLUTE output path.
4. Continue from the first step in section 3 that is not "done (verified)".
