# Capability Intelligence: the 6 tasks done on 10 Dec 2026 (for the CRM task list)

Written for: anyone in the company who has not followed the work. Plain words, no code. Titles are at most 160 characters; descriptions have no limit. Every statement below was checked on 10 Dec 2026 against the git history of both projects (hp_erp branch Milan-2, g2gv0 branch milan1), the progress documents, the live website and the live database (DB3) in read-only mode. Nothing from earlier days is included. Nothing was sent to anyone.

How the status words are used: **done** = built and checked; **tested** = a test or a real-browser run passed; **merged** = in the main branch (owner merged both pull requests at 11:16 UTC); **live** = seen working on https://g2gv0.vercel.app/ in the evening check; **pending** = not finished.

---

## Task 1

**Title:** Capability Library: Skill categories now show all three levels, and the unused Proficiency Level filter is removed from the Skill tab

**Description:**
The owner reported that the Skill categories list did not show all three levels: level 1 could be opened, level 2 had no arrow, so level 3 could never be seen. The owner also asked why a Proficiency Level filter was still shown when skills are now rated through KASBA components. We first found where these things really live: the three-level tree is on the Libraries & Taxonomy screen (Skill tab, Taxonomy button), and the filter is on the same Skill tab, not on the Competency Library.

**What we did**
- Every level-2 row now has its own arrow that opens level 3, with a proper accessible name ("Show 2 micro categories under ...").
- The Proficiency Level filter was removed from the Skill tab. The data field was already hidden from the Skill form, and the server-side parameter was kept so nothing else breaks.
- Checked the data before building: in organisation 7 every skill has the same third-level name as its second level (76 of 76 skills), so the new arrow does not appear there and the screen shows a plain two-level sentence. In organisation 6, 113 of 129 skills have a real third level, so the tree was tested there.
- New tests: 14 for the levels and 4 for the filters. The progress record notes 36 tests for this part and 11 deliberate breakages that the tests caught. A real browser run as an organisation-6 administrator showed no filter and a working level-2 arrow that opens level 3.
- Live check on 10 Dec evening: the Libraries & Taxonomy page no longer contains the word "Proficiency".

**Where the proof is:** g2gv0 commit 0ff31c4a (libraries/taxonomy-manager.tsx, libraries/library-tab.tsx, lib/competency/skill-taxonomy-levels.test.tsx, skill-taxonomy-filters.test.tsx); pull request g2gv0 #440 (merged 11:16 UTC); docs/capability-intelligence/15-REMAINING-POINTS-2026-12-10.md sections 4 and 8.

**Status:** Done, tested, merged. The filter removal was seen live; the level-2 arrow was not re-checked on live data in the evening (it only shows for skills that have a third level).

---

## Task 2

**Title:** Competency Library: removed the Skill categories button, made Submit for approval easy to find, fixed the Approvals screen and a wrong status value

**Description:**
The owner asked for the Skill categories button to be removed from the Competency Library, and asked how a competency with the status "Not submitted" gets checked and approved, and whether the screens for that exist. The answer from the code: a person with HR or admin rights opens the competency's menu and chooses "Submit for approval" (it becomes "Pending"); the review and decision are made on Audit & Activity Center, Approvals tab. The screens existed, but the first step was hard to find and the Approvals tab had gaps.

**What we did**
- The Skill categories button and its side panel were removed from the Competency Library.
- A Submit for approval button was added in the Status cell of each row, a help line now explains what "Not submitted" means, and an "Open approvals" link takes the person straight to the Approvals tab (the Audit screen can now open on a chosen tab from the address).
- A failed submit used to be shown in the green success banner; it now shows as an error. Old banners are cleared on each submit, focus and screen-reader messages were fixed, and people who are not allowed to read the queue no longer trigger a refused request.
- Back end: creating a competency wrote the status as the number 1 instead of the word "active"; fixed with a new test that fails if the bug is put back.
- A fresh reviewer read both changes cold and raised 12 findings. Seven were fixed, one was true by design, two low-risk ones were left, one needs the owner's decision and one was handled by the command design.
- Tests: the front end integration run passed 197 tests in 16 files; the back end competency tests passed 52 tests. A real browser run on organisation 7 submitted two competencies, approved and rejected them as an HR executive, and the test data was then restored to its exact earlier state.
- Live check on 10 Dec evening: the Competency Library has no Skill categories button and still shows "Not submitted".

**Where the proof is:** g2gv0 commit 0ff31c4a (cm-competency-library.tsx, audit/approval-queue.tsx, cm-audit.tsx, hooks/use-competency-approvals.ts, library-approval-submit.test.tsx, approval-queue tests); hp_erp commit 2fc155f0 (CompetencyLibraryCrudController.php one line, tests/Feature/CompetencyDetailsTest.php); pull requests hp_erp #638 and g2gv0 #440; progress record sections 7, 7b and 8.

**Status:** Done, tested, merged. Pending (owner's decision): 8 competencies on DB3 (organisation 6, ids 446 to 453) still hold the wrong status value "1" and the update route still accepts it; withdrawing a submission was recommended but not built.

---

## Task 3

**Title:** Competency Framework: it now opens on Framework structure, and 660 empty duplicate frameworks of organisation 7 were removed from the local database and DB3

**Description:**
The owner asked for the Competency Framework screen to always open on "Framework structure" (it opened on the role matrix), and for the many duplicate frameworks of organisation 7 to be removed from both the local database and the live database (DB3) without losing any valid data.

**What we did**
- The screen now opens on Framework structure every time. Links that name a tab (for example ?tab=requirements) still work. Tests were updated and one was added so the Export button is enabled on the new first tab.
- We looked at the real rows first. The "duplicates" were 4 original frameworks (ids 350 to 353) plus 660 empty copies, one per job role (4 x 165), all made in one second on 1 Oct 2026 by a bulk load.
- We listed every table that points at a framework and kept any copy that anything refers to. On the local database 13 competencies of organisation 7 and 5 of organisation 6 sat under copies by mistake (an id shift); they were moved to the right originals first, each proved against DB3 by competency code.
- A new command, capability:frameworks-cleanup, does the deletion safely (dry run first, one transaction, safety checks). It has 7 tests and 5 deliberate breakages were caught. After the reviewer's finding it only touches copies that were never edited and shows when and by whom they were made.
- Applied on the local database (660 deleted) and on DB3 (dry run 660, deleted 660). Checked again on the evening of 10 Dec: DB3 organisation 7 has 6 frameworks (the 4 originals and two drafts created today by a user, which were left alone).
- Live check: the Competency Framework screen opens with "Framework structure" selected.

**Where the proof is:** hp_erp commits 2fc155f0 and 087bd8c8 (app/Console/Commands/CapabilityFrameworksCleanupCommand.php, tests/Feature/CapabilityFrameworksCleanupCommandTest.php); g2gv0 commit 0ff31c4a (cm-framework-mapping.tsx, framework-screen.test.tsx); the manifest in docs/capability-intelligence/15-REMAINING-POINTS-2026-12-10.md section 6; a read-only database check on 10 Dec evening.

**Status:** Done, tested, merged; the database changes are applied on local and DB3. No backup file was kept (owner's order). Reported, not fixed: other local competencies (423 to 439) are also filed on shifted frameworks; this is local data only.

---

## Task 4

**Title:** Live-site test of the capability loop, part 1: self-rating, gap detection and automatic course enrolment proven for one employee, plus a crash found and fixed

**Description:**
The owner asked us to run the whole Capability Intelligence loop ourselves on the live website for one employee (Milan Baldaniya, organisation 6, Full Stack Developer) and then write a guide. Before touching anything we read the code and the live database in read-only mode, wrote down what should happen, and recorded the employee's starting position (24 rating rows; 2 of 5 requirements met).

**What we did**
- Three read-only code reviews plus our own checks: how a level is calculated, what can and cannot change it, how automatic enrolment works, and what could send a message to a real person.
- Signed in on https://g2gv0.vercel.app/ as the test administrator and the test employee, read the real menu names and web addresses for both roles, and saved 24 screens as the "before" picture.
- Found at once that the employee's My Capability page and the administrator's assessment Review page crashed. Cause: one old assessment (test 7) stored its multiple-choice options and answer key in an old format. The four question rows were converted to the current format on DB3 (same wording, same answers); the original values are saved in the progress record. My Capability then matched the system's own calculation.
- The employee rated the four Software Testing and Quality items 2 instead of 3, 4, 3, 3 through the real screen. The competency changed from Unverified to Gap on My Capability, Employee Profiles and the Capability Dashboard ("Below the level needed" 2 to 3). The database shows history rows 149 to 152 and events 2803 to 2810.
- Automatic enrolment: after 17 minutes nothing had happened, because the background job that processes these events is not running on the live server (last run 14 Oct). We ran the product's own responder for exactly those four events (12 events were waiting, including another organisation's, which we did not touch). Result: two courses assigned and enrolled with no duplicates.
- Also found: opening My Capability silently starts a 20-minute exam clock, and the expired exam then shows a raw error. All findings (18 numbered in total across both test parts) are listed in the progress record.

**Where the proof is:** docs/capability-intelligence/17-CAPABILITY-LOOP-TEST-2026-12-10.md (baseline, predictions, ledger of every record, findings F-01 to F-18); DB3 rows: rating history 149 to 152, events 2803 to 2810, assignments 362 and 363, enrolments for courses 204 and 211, assessment attempt 1.

**Status:** Steps 0 to 5 of 12 are done and verified on the live site. The progress record is saved in the project but not committed. Pending: the remaining steps (see Task 6).

---

## Task 5

**Title:** Live-site test, part 2: built and published a test course with a quiz in Course Builder, mapped it to Software Testing and Quality, logged four defects

**Description:**
To close the gap found in part 1 the loop needs a course. We built one through the real Course Builder as the administrator, mapped it to the competency, and checked what the employee then sees.

**What we did**
- Created "[TEST 10 Dec] Software Testing in Practice" (course 211): one module with one link lesson, a quiz of four hand-written questions (no paid AI), pass mark 70, 3 attempts, "update capability records when a learner passes" switched on, certificate on. Mapped to Software Testing and Quality. Published with open enrolment; we assigned it to nobody.
- Defects found while building: the quiz cannot be created when "Maximum attempts" is left blank (server error, and the message exposes internal database details); the question form keeps the previous answer tick, so later questions silently had two correct answers (corrected by editing); a course mapped on screen gets no required level; a newly mapped course is not offered to people who already have the gap.
- The employee side was checked: My Learning lists both courses, Assignments shows three rows (two "assigned", Mandatory, due 09 Jan 2027, by "system"), and My Capability shows the next step with the due date, an Open course button and "Why was I assigned this?". Inconsistencies seen: My Capability names only one of the two courses; the Capability Gap Inbox and the employee's Development screen did not change; the dashboard's "ratings over time" moved four older ratings into December.
- Opened the Assign Task dialog (nothing created): the Observer is filled in from the employee's supervisor, which could notify a third person.
- Confirmed the morning's merged front-end changes are live (Tasks 1 to 3).

**Where the proof is:** DB3 rows: course 211 (published), quiz paper 124 with 4 questions, competency mapping row 97, assignments 362 and 363; progress record section 5 (ledger) and findings F-06 to F-18; two read-only database checks on 10 Dec evening.

**Status:** The course is built, published and visible (done and verified). Not done: the development task, development plan, taking the course and quiz as the employee, the competency assessment, and the final before/after comparison.

---

## Task 6

**Title:** Prepared the Gujarati step-by-step testing guide, the progress record and a clean safe stop so the live test can resume tomorrow without losing anything

**Description:**
The owner asked to stop safely, to get a plain Gujarati guide for repeating the test by hand on the live site, and to have everything written down for the next session.

**What we did**
- Wrote the Gujarati guide as a separate document: https://claude.ai/artifact/HjwKoUoZamampPEs1xmEud . It has 12 parts (A to L) with the exact live addresses, which account to use, which button to click, which fields to fill with example values, what result to expect and how to check it. Every step is marked VERIFIED (done live on 10 Dec), NOT TESTED YET (screen exists, flow not run) or KNOWN PROBLEM, and 15 known problems are listed. Screen, button and field names stay in English.
- Updated the progress record (decisions that stay in force, step status, where we stopped, how to resume).
- Safe stop: no development server, browser test or database transaction was left running. The two live sign-in tokens created for the test (ids 6609 and 6610) were deleted from DB3, and the saved sessions and screenshots were deleted from the scratch folder. No task was created and no message was sent. Passwords were not written to any file.
- Wrote this list and a ready-to-paste restart prompt for the next session.

**Where the proof is:** the guide link above; docs/capability-intelligence/17-CAPABILITY-LOOP-TEST-2026-12-10.md (sections 8 and 9), DAILY-TASKS-2026-12-10.md, RESTART-PROMPT-2026-12-10.md; a database check showing both tokens deleted.

**Status:** Documents done. They are saved in the project folder but not committed or pushed (waiting for the owner). The guide is only partly verified: parts F to I were not run end to end and say so.
