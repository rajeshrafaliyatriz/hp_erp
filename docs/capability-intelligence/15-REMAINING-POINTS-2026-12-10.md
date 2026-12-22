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
| A | Competency Library: remove Skill Categories button and dead code; make Submit for approval discoverable; explain "Not submitted" | agent A | done (verified: 71 tests, 8 mutations caught, real browser) |
| B | Skill taxonomy tree (level 2 expands to level 3) and remove the Proficiency Level filter on the Skill tab | agent B | done (verified: 36 tests, 11 mutations caught, real browser) |
| C | Framework default tab = Framework structure; Approvals queue fixes | agent C | done (verified: 6 + 3 + 14 + 7 new tests, 8 mutations caught, real browser) |
| D1 | Local: re-file mis-filed competencies (proved against live) | me | done (verified) |
| D2 | Command `capability:frameworks-cleanup` with tests, dry run first | me | done (verified: 7 tests, 5 mutations caught) |
| D3 | Apply on local, invariants, browser check | me | done (verified) |
| D4 | Apply on DB3, invariants | me | done (verified, 10 Dec) |
| V | Real browser pass as admin, HR executive, employee; reviewer agent on the diffs | me + agent | done (verified: browser twice, reviewer findings fixed, section 7b) |
| F | Commit by explicit file list, push `Milan-2` and `milan1`, open two pull requests, memory notes, final report | me | todo (back end already committed locally: 2fc155f0) |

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

Front end (g2gv0, branch milan1), by the three build tracks (changes in the working tree, committed in the final step):
- Track A: `components/domain/competency/cm-competency-library.tsx` (Skill categories button, Sheet, `taxonomyOpen`, `useTaxonomy('skill')` removed; row-level Submit for approval in the Status cell; the Not submitted help; Open approvals link; I added: a failed submit is drawn as an error, not as the green success banner), `lib/competency/competency-library-screen.test.tsx`, new `lib/competency/library-approval-submit.test.tsx` (18 tests).
- Track B: `components/domain/competency/libraries/taxonomy-manager.tsx` (level-2 arrow that opens level 3, two-level sentence), `libraries/library-tab.tsx` (Proficiency Level filter removed; focus returns to the Taxonomy button), new `lib/competency/skill-taxonomy-levels.test.tsx` (14), `skill-taxonomy-filters.test.tsx` (4).
- Track C: `components/domain/competency/cm-framework-mapping.tsx` (default tab Framework structure, reset on the bare address), `audit/approval-queue.tsx`, `cm-audit.tsx`, `hooks/use-competency-approvals.ts` (usePendingApprovalCount), `lib/competency/approval-record-link.ts`; tests `framework-screen.test.tsx`, `approval-record-link.test.ts`; new `approval-queue-copy.ts`, `approval-queue-fixtures.ts`, `approval-queue-screen.test.tsx` (14), `approval-queue-tab.test.tsx` (7).
- Not mine, not committed: `next-env.d.ts` is modified by the dev server.

Scratch only (not committed): `refile_local.php` (the guarded local re-file), probe SQL files, in the session scratchpad.

## 6. Manifest of the tenant-7 cleanup

**The rule (computed by the command, never a typed list):** a tenant-7 framework row is a copy when it is bound to a job role, was created before today, has an older, role-less, undeleted original of the same name in the same organisation, and NOTHING refers to it (every table with a `framework_id` column, found in `information_schema`, plus the approval queue's framework rows). Hard delete, one transaction, dependants re-checked inside it, exact row count asserted per batch, after-check.

**Local database (`mysql`, 202.47.117.220), 10 Dec 2026:** dry run = 660 copies, ids 354 to 1013, contiguous, 165 each of NPST Teaching Competency Framework / UNESCO ICT-CFT Digital Teaching Competency / NIEPA/NCSL School Leadership Framework / Administrative & Professional Support Competency Framework; 0 held back; originals kept 350, 351, 352, 353 (13 competencies filed under them). Applied: deleted 660. Before that, the 18 mis-filed competencies were re-filed (section 7, issue 3).

**DB3 (`live`, 128.199.17.97), 10 Dec 2026:** dry run immediately before the apply = the same 660 (ids 354 to 1013), 0 held back; originals 350 to 353 hold 18 competencies; 6 tenant-7 frameworks are not copies (the 4 originals and live drafts 1014, 1015). Applied: deleted 660. After: tenant 7 has 6 frameworks (350, 351, 352, 353, 1014, 1015); other tenants unchanged (1 = 24, 3 = 1, 6 = 10); competencies filed under 350 / 351 / 352 / 353 = 9 / 2 / 4 / 3 (18, as before); dangling references 0 in every referencing table. Live drafts 1014 and 1015 (UNESCO ICT-CFT Digital Teaching Competency (Copy), role 7274, cloned on 10 Dec by one user) were left on purpose: they are fresh work, and they are the only remaining duplicates; the owner decides.

No backup file is kept (owner's order). The rows were empty and this manifest describes what was removed (the rule, the names, the counts, the id range). It is a description, not a restore: the removed rows' original ids, creators and timestamps are not kept anywhere (an earlier version of the command's header wrongly said an identical row could be recreated; corrected). Facts established before the delete (investigation, SELECT on both hosts): the 660 copies were created in one second (2026-10-01 11:07:56) by one user, each with the same description and version as its original, none with any dependant.

## 7. Issues found and how they were solved

1. **The "duplicates" are not plain duplicates.** They are 4 originals plus 660 empty per-role copies (4 x 165) made in one second on 2026-10-01 by a bulk load; the app's own Clone and Create cannot do that (no code path creates one framework per role). Solved by a rule based on the rows (above). Recommendation, not built: a duplicate-name check on create and clone, and an approval of any bulk load.
2. **Local competencies pointed at the wrong frameworks** (an id shift): the 13 tenant-7 competencies sat under copies 355 to 358 and 5 tenant-6 competencies under copy 354. Deleting those copies would have orphaned them.
3. **Re-filed on local (D3 decision), proved by competency code against DB3:** NPST-01..04 (ids 455-458) 355 to 350; ICTCFT-01..02 (459-460) 356 to 351; NCSL-01..04 (461-464) 357 to 352; ADMIN-01..03 (465-467) 358 to 353; FSD-SCM/BED/SEC/TST/REQ (tenant 6, ids 443-447) 354 to 348 (live files the same codes under 350-353 and 348). Dry run, then one transaction with per-row assertions: 18 moved; counts after: 348 = 7, 350 = 4, 351 = 2, 352 = 4, 353 = 3. Not a guess from "+5": each row was matched on code, tenant and the original's name.
4. **Found, NOT fixed (out of scope, local data only):** local tenant 6's other competencies 423 to 439 are also filed on frameworks shifted by 2 (for example ITOPS-01..03 under 342 "Product Management Framework" while live has them under 340 "IT Operations and Support"). Frameworks 340 to 349 are not touched by this work, so nothing is lost; tell the owner.
5. **Found: 8 competencies on DB3 carry the lifecycle status `'1'`** (tenant 6, ids 446 to 453), which the migration calls illegal; the cause is `CompetencyLibraryCrudController::store` writing `'status' => 1` (agent finding, to verify at the code). They miss the library's "active" filter. Code fix planned; the 8 live rows are reported to the owner (not changed without his word).
6. **A hard delete of a framework fires the graph trigger on local** (`g2g_kg_s_competency_frameworks_ad` writes `g2g_graph_outbox`; so the graph projection, when it runs, removes the nodes). DB3 has no trigger and no outbox table on this table (S0 read), so the delete there is trigger-free. The local delete wrote 660 outbox rows; that is the intended effect.
9. **A failed Submit for approval was shown in the green success banner** (pre-existing; the new row button made it easy to hit). Fixed: a refusal is drawn as an error (role alert) and the test asserts it.
10. **Pre-existing, not changed:** the shared tab-count pill (`text-[11px] font-bold bg-primary/10 text-primary`) fails an axe colour-contrast check on screens that have one (seen on Libraries & Taxonomy). `library-tab.tsx:264` has a react-hooks/set-state-in-effect lint error that is in HEAD. Both are outside this work; the browser script ignores only the pill and says so.
11. **Role finding for the owner:** on tenant 7 the Auditor and Executive profiles have no menu row for the Audit & Activity Center, so they see "This screen is not available yet" and cannot reach the Approvals tab at all. A Reporting Manager can open it and (correctly) sees the queue without Approve / Reject. An employee who opens the Approvals tab still gets the "Couldn't load the approval queue" error (the server answers 403 to non-readers); the tab itself is not hidden for them. Decision for the owner (menu rights, or hiding the tab).
12. **The screen cannot be opened on a chosen tab from the address** (`cm-audit.tsx` always opens on Activity Timeline), so "Open approvals" from the Library lands on the Timeline and the help line says to choose the Approvals tab.
13. **Two build tracks used the same scratch file name** for their mutation scripts (10 Dec ~15:08 to 15:11) and could have corrupted `cm-competency-library.tsx`. Checked afterwards: no mutation text is left in the file, 71 + 178 tests pass, and the real browser pass ran on it.
8. **The session ended while the three build tracks were running** (10 Dec). Their edits were already in the g2gv0 working tree (10 changed files, 6 new test files) but none had reported. The tracks were resumed from their saved transcripts and told to re-read their own diffs, finish, verify and report. If this happens again: `git status` in g2gv0, read each track's owned files, and re-brief from section 3.
14. **Fresh-reviewer findings (10 Dec) and what became of each** (section 7b below).
7. My first version of the command named a method `run`, which collides with the framework's `Command::run` and made every artisan call fatal for about 3 minutes (found by the first test run, fixed at once; nothing was deleted by then). Lesson: do not name command helpers `run`.

## 7b. The fresh reviewer's findings (a cold read of both diffs, 12 findings) and what was done

| # | Finding | Result |
|---|---|---|
| 1 | The cleanup rule did not require a copy to be untouched; a real role-bound framework somebody had written into could match; no before-image; header claimed recreation | **Fixed in code** (commit 087bd8c8): a copy must also be live (not soft-deleted), have the same description, version and status as its original, and be more than 24 hours old; the dry run prints when and by how many creators the copies were made and the host/database; the false header sentence corrected; 5 new tests, each proven to fail when its rule is removed. The 660 rows already deleted fit the stricter rule by the investigation's facts (identical description and version, one creator, one second), and both databases now give 0 candidates. |
| 2 | On tenant 7 the new level-2 arrow never shows (its skills have no distinct third level) | **True, by design and in the data**; verified on tenant 6 in a real browser; tenant 7 shows a plain two-level sentence. Reported to the owner (section 8 of the plan). |
| 3 | The queue drew "You can see the queue; only HR managers..." for roles the server refuses (employee, recruiter), who then also got a 403 | **Fixed** (Track C): non-readers make no request and see "Approvals are for reviewers"; the sentence is drawn only for readers who cannot decide; test changed so a refusing service cannot hide it. |
| 4 | Stale and contradictory banners after repeated row submits | **Fixed** (Track A): each submit clears every banner; one banner naming the competency; test (success then refusal, and the reverse). |
| 5 | Focus lost after Approve all (Yes) and after a row submit; banners not announced | **Fixed**: focus moves to the result message / the competency's name; always-present polite live region; refusals are alerts. Real browser: after a submit focus was on the competency's name button and the live region read "Submitted for approval: ...". |
| 6 | "Open approvals" landed on the Timeline and could say "no access" while the menu was still loading | **Fixed**: the Audit screen now opens on a tab from the address (`?tab=approvals`), the button pushes it, and is disabled while the menu loads. Real browser (tenant-6 admin): lands on `/audit?tab=approvals` with the Approvals tab selected. For tenant-7 logins the sidebar has no Audit row, so the screen says "You do not have access..." (the designed answer). |
| 7 | The Approve-all copy ("published ... can then be used") is untrue with the approval gate off; "Reason for rejection" label on any note | **Fixed**: wording true in both cases; the label is "Note". |
| 8 | No test pinned that Export is enabled on the new default tab | **Fixed**: test added and proven (remove the clause, red). |
| 9 | The pending count fetches the whole inbox for one number | **Left**, low: silent, fail-safe, once per open, record readers only. A count-only endpoint is a recommendation. |
| 10 | aria-label changes with aria-expanded on the level arrows | **Left**, low and consistent with level 1; noted. |
| 11 | `update()` still validates lifecycle `status` as an integer, so a PUT can write the illegal 1; 8 live rows hold '1' | **Reported, not fixed:** `store` is fixed; `update` and the 8 DB3 rows (tenant 6, ids 446 to 453) need the owner's word. One line each: `UPDATE competency SET status='active' WHERE status='1'` (the migration 2026_08_31_230000 already does exactly that on a host that has not seen new rows). |
| 12 | MariaDB branch untested; `--connection=live` with no second confirmation; UTC cut-off | The command was run for real on both MariaDB hosts (10.11 local, 10.1.48 DB3: dry run and apply, then dry runs again); the cut-off is now 24 hours, not a calendar day; the first line prints host and database. A second confirmation was not added (the dry run is the default and prints what it will delete). |

## 8. Test and verification results

- **S0 (read-only):** tenant 7 skills: `micro_category` equals `sub_category` for 76 of 76 skills on BOTH hosts (so tenant 7 really has two levels); tenants 1 to 6 have many skills with a distinct third level (tenant 6: 113 of 129), so the 3-level tree can be tested on tenant-6 data. Approval gate: only organisation 6 has settings, `gate_on = 0` (OFF) on local; none on DB3. No tenant has framework approvals. `competency.approve_status` NULL ("Not submitted"): tenant 1 (199), tenant 3 (10/11), tenant 7 (13 local, 18 live), tenant 15 (8 live). Triggers on `s_competency_frameworks`: three graph triggers on local (insert, update, delete -> `g2g_graph_outbox`); none on DB3 and no outbox table there. Code that reads a framework's `jobrole_id`: `FrameworkAdoption` (a role's framework), `StudioController` reconciliation; the removed copies have no members and no items, so neither changes.
- **Back end:** `CapabilityFrameworksCleanupCommandTest` 7 tests, 58 assertions pass. Mutations (each made, seen to fail, restored byte-identical): dropping the created-before-today rule fails 2 tests, dropping the "something refers to it" hold fails 4, dropping the organisation filter fails 5, letting an approval of any subject type hold a framework fails 3; removing the per-batch row-count check alone is still caught by two other layers (total and still-exists), and removing all three together fails the rollback test.
- **DB3 before the delete (SELECT, 10 Dec):** framework rows per tenant: 1 = 24, 3 = 1, 6 = 10, 7 = 666; originals 350 to 353 hold 18 competencies; the delete has NOT yet been applied on DB3 (waits for the local browser check, section 3 D4).
- **Store status fix:** `CompetencyDetailsTest` + 7 other competency test files (52 tests, 403 assertions) pass; the new test fails when `'status' => 1` is put back.
- **Front end, final integration run (16 test files, after the reviewer's fixes): 197 tests, 0 fail** (the first run, before the fixes, was 178 of 178). Real browser re-run on the final code: Libraries & Taxonomy 14 of 14, Competency Library 6 of 6, Competency Framework 9 of 9, submit 7 of 7, review 10 of 10 on the final code (the Open approvals steps are their own parts), reporting manager / employee 3 of 3, approve 2 of 2, Open approvals as the tenant-6 admin 3 of 3 (all with axe). Earlier first-run detail:  `eslint` on the 18 changed files: 1 error, pre-existing (`library-tab.tsx:264`, in HEAD). `tsc`: 13 errors, the same 13 in the same files as the saved baseline.
- **Real browser, local dev, test logins per role** (script `cap_browser.cjs` in the scratch folder; test tokens 6482 to 6488, all deleted at the end):
  - Libraries & Taxonomy, Skill tab, admin of tenant 6 (has skills with a third level): no Proficiency Level filter; Taxonomy drawer: 13 level-1 controls; a level-2 row has its own arrow named "Show 2 micro categories under Analytical reasoning Skills" with aria-expanded; opening it shows the third level (list items 0 to 2) and the label becomes "Hide ..."; closing restores it; closing the drawer returns focus to the Taxonomy button. Tenant 7 (admin): the drawer says "These skills have two levels..." and offers no level-2 arrow. axe: no serious or critical problem except the shared tab-count pill (item 10).
  - Competency Library, admin of tenant 7: no "Skill categories" button; the Not submitted help line is shown; 10 row buttons "Submit for approval: {name}"; axe clean.
  - Competency Framework, admin of tenant 7: opens on Framework structure; shows its 4 frameworks (NPST appears twice on the screen, not 166 times); a click on Role requirements selects it and writes `?tab=requirements`; the bare address opens Framework structure again; `?tab=requirements` and `?tab=workflow` still open their tabs; axe clean (9 of 9).
  - Whole approval loop: admin (tenant 7) submits two Not submitted competencies from the row button (success banner each, button disappears); HR executive: the Audit screen's Approvals tab reads "Approvals (2)" with the accessible name "Approvals, 2 waiting" before it is opened; both requests are listed; Approve and Reject are drawn; a pending card has "Open in Competency Library" and it opens the competency drawer on a Pending competency; Approve all asks "Approve 2 requests?" with what it means, Cancel leaves everything waiting; Approve one by one moves the number to none; the Library then shows both as Approved (10 of 10 + 2 of 2). A Reporting Manager sees the queue and the sentence "You can see the queue; only HR managers, HR executives and administrators decide." with no Approve / Reject / Approve all; an employee sees no Submit button and no help line.
  - Test data on local tenant 7 written by that loop was **restored to the exact before-image** by a guarded one-off script (competencies 462 and 463 back to Not submitted with their old `updated_at`; approval rows 6 and 7 and audit rows 6353 to 6356 removed; verified by SELECT).
- **Local after the delete (SELECT):** tenant 7 has exactly 4 frameworks (350 to 353, status unchanged, no role); competencies filed: 348 = 7, 350 = 4, 351 = 2, 352 = 4, 353 = 3; other tenants unchanged (1: 24, 3: 1, 6: 13 rows of which 10 live); dangling references: competency 0, assessments 0, cycles 0, plans 0, items 0, weights 0, mapping reviews 0, approvals (framework) 0.

## 9. Resume instructions (for a session that lost the conversation)

1. Read sections 1 and 2 (what and why), then section 3 (where we are).
2. `git status` in both repos; another session may have uncommitted Task Management work: stage by explicit file list only.
3. Standing rules: hp_erp `Milan-2` and g2gv0 `milan1` only; no new branch; no force-push; no merge by me; `ls-remote` before every push; DB writes only on local `mysql` and DB3 `live`; never run two probes at once; screenshots and session files stay in the scratch folder and are deleted; a test login must be minted with an ABSOLUTE output path.
4. Continue from the first step in section 3 that is not "done (verified)".
