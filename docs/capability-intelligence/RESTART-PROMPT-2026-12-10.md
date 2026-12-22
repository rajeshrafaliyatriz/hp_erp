# Restart prompt for the next session (written 10 Dec 2026, copy everything below the line)

---

Continue the Capability Intelligence live end-to-end test exactly where we stopped on 10 Dec 2026. I am the owner (non-technical). Use simple words with me. Do not ask me to explain the project again; everything is in the files below.

**Step 1: read these, in this order, before doing anything**
1. `C:\Users\MILAN\Downloads\hp_erp\docs\capability-intelligence\17-CAPABILITY-LOOP-TEST-2026-12-10.md` (the progress record: request, decisions, predictions, baseline, ledger of every record created, findings F-01 to F-18, step status, where we stopped, resume steps, helper script in section 10).
2. `...\docs\capability-intelligence\DAILY-TASKS-2026-12-10.md` (the six tasks for 10 Dec) and `...\docs\capability-intelligence\15-REMAINING-POINTS-2026-12-10.md` (the morning work: skill tree, approvals, Framework tab, tenant-7 cleanup; merged).
3. `C:\Users\MILAN\.claude\projects\c--Users-MILAN-Downloads-hp-erp\memory\MEMORY.md` and the note `g2g-capability-loop-live-test-dec10.md`.
4. The Gujarati guide (a Claude Doc): https://claude.ai/artifact/HjwKoUoZamampPEs1xmEud . Parts F to I are marked NOT TESTED YET; update them as you verify them.

**Step 2: verify the current state read-only before changing anything**
- `git status` in hp_erp (branch Milan-2) and g2gv0 (branch milan1). Expected: hp_erp has three uncommitted documents (17-CAPABILITY-LOOP-TEST..., DAILY-TASKS-2026-12-10.md, RESTART-PROMPT-2026-12-10.md); g2gv0 clean. Another session may have other work: stage by explicit file list only. Do not push or merge unless I say so.
- DB3 (connection `live`, 128.199.17.97), SELECT only, through the scratch `q.php` pattern: user 63's 444 self-ratings are 2, 2, 2, 2; assignments 361, 362, 363; enrolments 204, 205, 206, 207, 211; course 211 "[TEST 10 Dec] Software Testing in Practice" is published (sub_std_map status 1) with quiz paper 124 (4 questions) and competency mapping row 97; no task or development plan was created by us.
- The live site still answers at https://g2gv0.vercel.app/login. Ask me for the two passwords (admin scholarclone@gmail.com = user 28, employee milanbaldaniya29@gmail.com = user 63). Never write them to any file. Our old live sessions were deleted.

**What we completed on 10 Dec**
- Morning: Capability Intelligence remaining points (skill tree with 3 levels, Proficiency filter and Skill categories button removed, row-level Submit for approval and Approvals fixes, Framework opens on Framework structure, 660 empty tenant-7 framework copies deleted on local and DB3, store() status fix). Commits hp_erp 2fc155f0, 087bd8c8, 77568647 and g2gv0 0ff31c4a; PRs hp_erp #638 and g2gv0 #440 merged at 11:16 UTC; seen live.
- Afternoon, live test steps 0 to 6 of 12 (all verified): sign-in and menu map; baseline of 24 screens; employee self-rated competency 444 (Software Testing and Quality) 2, 2, 2, 2 and it became Gap on three screens; automatic enrolment ran only after I dispatched the four rating events by script (nothing runs them on live) and enrolled courses 204 and 211; test course 211 built and published through Course Builder; legacy assessment test 7 repaired on DB3 (question rows 35 to 38, before-image in doc 17).
- Safe stop: tokens 6609 and 6610 deleted from DB3; scratch sessions and screenshots deleted; no processes left.

**Where we stopped**
Step 7 (development task): the Task Management Dashboard > Assign Task dialog was opened and explored only. Nothing was created. Stopped at "tick Milan Baldaniya, then the Observer fills itself from his supervisor".

**Still pending (about half of the test)**
7 Development task for competency 444 (Assign Task, then edit the task to add "What finishing this task shows", employee completes it, admin approves). 8 Development plan (Development & Career Paths > Create development plan; form not yet opened). 9 Employee takes courses 204 and 211 and passes the quiz (pass mark 70; the correct answers are in the table in guide step E3); check whether course 204 (auto-apply off) only makes a proposal and course 211 (auto-apply on, no level on its mapping) writes a rating, and whether HR approval of a quiz proposal really raises the level (suspected defect: not proven). 10 Competency assessment for 444: no paid AI; I author an MCQ-only test with at least 2 scored questions per item, store it with the generator's row shape (AiAssessmentController.php lines ~225-262), admin publishes it through the screen, employee takes it, admin approves each proposal. 11 Re-measure with the engine probe and the 12-screen snapshots. 12 Consistency pass, before/after table, gap list with recommendations (what happens now, what should happen, real-life example, fix, benefit; discuss before implementing anything), and have a cold reviewer check the Gujarati guide against the run. Also still open: 8 live competencies hold the wrong status '1' (needs my word), my decision on code fixes for the defects found (F-01 to F-18).

**Decisions and approvals that stay in force**
Live site is the target; both accounts are test accounts and ratings may be changed; no paid AI; no direct database edits of ratings or gaps (use screens; the only script exceptions so far are the legacy test repair, the single-event responder dispatch and token cleanup, all logged); only users 63 and 28 may ever be targeted; never click "Send reminder"; never use the course "Assign course / Departments / Job roles / All" options; never run `events:react` unscoped (it also processes tenant 7); choose the task Observer deliberately; name every record "[TEST 10 Dec]" and keep them; ask before anything destructive; no new branches (Milan-2 and milan1 only), no force-push, no merges by you; never send e-mail, SMS or any message; no screenshots or backup files kept in the repositories; update the progress record after every step and run no two probes at once.

**Current status**
Code: nothing uncommitted in g2gv0; hp_erp has only the three documents. Database: DB3 holds the ledger records in doc 17 section 5. Tests: the morning test sets passed (197 front end tests, 52 competency back end tests, 7 cleanup tests); no new automated tests today. Deployment: the morning front-end changes are live; no code was changed in the afternoon.

**Exact next step**
After the read-only checks, sign in as admin and open https://g2gv0.vercel.app/module/task-management/task-management-dashboard > Assign Task: Department Development, Job Role Full Stack Developer, tick only Milan Baldaniya, set the Observer to Scholar Clone (not the supervisor), choose a software-testing task from the 35 catalogue tasks, description "[TEST 10 Dec] ...", Start date today, priority Medium, then Assign task. Record the new task id in the ledger, then continue with step 7 as written in doc 17 section 9.
