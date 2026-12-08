# Capability Intelligence — the 4 tasks done on 4 Dec 2026 (for the CRM task list)

Written for: anyone in the company who has not followed the work — plain words, no code. Titles are at most 160 characters; descriptions have no limit.
Context: these four tasks cover everything done after the owner sent the long "Capability Intelligence – complete review, improvement and implementation" request: review, plan, safety set-up and the first decisions. **No product code, no database content and no git history was changed today** (only three short-lived test-login rows were added and deleted again).

---

## Task 1

**Title:** Capability Intelligence: reviewed all 23 points on the real code and data and found the cause of each problem; nothing was changed

**Description:**
The owner sent one long request with 23 questions about the Capability Intelligence module (how skills, competencies, frameworks, proficiency levels, employee profiles, certificates, development plans, career paths and dashboards work today) and asked for a full review before anything is changed.

What we did
- Three reviewers read the code of the three areas (the libraries, the frameworks, the employee side) and queried the test database ("dev") and the real database ("live") in read-only mode. I re-checked the key lines myself. Nothing was changed anywhere.
- For every one of the 23 points we wrote down how it works today, the root cause, what it should be, how to fix it and how to test the fix.

What we found (plain words, with a real-life example)
- "Full Stack Developer" is not missing. The role list on the Task Competencies tab shows only the first 200 of 2,761 roles in A-to-Z order, and Full Stack is number 999. Typing "Full Stack" finds it.
- An employee who tries to rate themselves in Employee Profiles gets "You do not have permission". The tab calls a service meant for HR only. A working self-rating screen already exists inside My Capability.
- The employee card shows N/A for Employee ID, Joining date and Experience because nobody ever entered them. In the test organisation only 1 of 11 people has an employee number and none has a joining date or experience.
- Two systems live side by side: an older "skill" system and a newer "competency" system. That is why words do not match (KASA versus KASBA), why the competency form shows 8 fields that the server silently throws away, and why one page can say "12 of 12 rated" while another says "no competencies found".
- The Proficiency Scale screen shows 6 levels but the system only uses levels 1 to 5, so level 6 can never be given.
- The Weighting tab lists skill categories, not competency categories, and nothing in the system reads the weights.
- Permissions are uneven: employees can open admin screens, and 51 "save" actions have no role check at all.
- Names shown on development plans are looked up in the wrong table.

Where the proof is: Docs/capability-intelligence/02-REVIEW-23-POINTS.md (every point, with the file and line).
Status: Done. Next: fix the problems in small steps, starting with the quick fixes.

---

## Task 2

**Title:** Capability Intelligence: wrote the gap list, 21 decisions and a step-by-step build plan, and got the plan approved by the owner

**Description:**
Turn the review into a plan the owner can approve, where every step is small, can be tested in a few minutes and is written down.

What we did
- Listed the extra gaps found beyond the owner's 23 points, each in the owner's format (feature name, current situation, problem, real-life example, proposed solution, user benefit, priority, recommendation). There were 21 on the first pass and 2 more were added later from the real screens, so 23 now.
- Listed the decisions only the owner can make (for example: is a skill one of the five building blocks? which five words name the proficiency levels? who sees which screens?). There were 21 on the first pass; one more was added later, so 22 now. Each has options and a recommendation.
- Wrote a step-by-step plan of about 80 small steps in eight groups: set-up and safety, quick fixes, foundations, dashboards, plans / career paths / certificates, design pass, tests, final review. Every step has its own 2-to-3-minute check and updates the documents.
- The owner approved the plan and chose: quick fixes first; test with existing accounts on the test copy only; leave everything uncommitted; use the Unslop design skill and Vercel's web-design guidelines; keep going step by step and stop only at decision points.

Where the proof is: the approved plan file, Docs/capability-intelligence/PROGRESS.md (the one file to resume from), 03-GAP-ANALYSIS.md, 04-DECISIONS.md.
Status: Done (plan approved).

---

## Task 3

**Title:** Capability Intelligence: set up the safety net first - 3 backups, 24 new automated tests, a locked list of 275 access points, design tools

**Description:**
Before changing anything, make sure nothing can be lost and that any later change can be checked.

What we did
- Created one documents folder (Docs/capability-intelligence) with a single resume file (PROGRESS.md), the review, the gap list, the decisions, research notes, design notes, a test log and the evidence.
- Took three backups of all unsaved work onto drive D. Each backup was compared file by file with the originals (the second one: 80 + 8 files, all identical).
- Installed the two design tools the owner asked for (Unslop and Vercel's web-design-guidelines) after reading them, checked their fingerprints, and ran a first design audit of the Dashboard (verdict: mostly designed, light clean-up needed).
- Wrote 24 new automated tests. 22 describe exactly how the gap engine behaves today, including its known mistakes (each named). 2 freeze a list of every Capability access point: 275 routes, 123 of them "save" actions, 56 of those without a role check (5 are meant to be open for self-service, 51 will get a check). Six deliberate breaks were all caught by the tests, and the files were put back exactly.
- Recorded the "before" numbers: backend 38 tests pass, front end 19 tests pass, no new type or style errors.

Where the proof is: Docs/capability-intelligence/07-TEST-LOG.md, tests/Feature/CompetencyEngineCharacterizationTest.php, tests/Feature/CompetencyRouteGateInventoryTest.php, 06-DESIGN-SKILLS.md.
Status: Done.

---

## Task 4

**Title:** Capability Intelligence: researched best practice, photographed 25 real screens as admin, employee and manager, got 9 decisions from the owner

**Description:**
Find out what good looks like, see the screens exactly as real users see them, and get the owner's first decisions.

What we did
- Research: three researchers made about 410 searches and page reads on how large HR products (Workday, SAP, Oracle, Cornerstone and others) and public standards (SFIA, OPM, O*NET, NICE) handle skills, competencies, levels, self-ratings, development plans, career readiness, certificates, dashboards and accessibility. A written report of about 5,000 words with source links has been produced and is waiting for review.
- Real screens: logged in as the administrator, an employee and a manager-type user on the test copy of the test organisation, and took 25 full-page pictures. Nine of the owner's problems were reproduced on real screens: an employee sees the admin Dashboard; the taxonomy shows two levels instead of three; the competency drawer says "Type (KASA)" and has two Archive buttons; Full Stack is missing from the role list until you type; Reconciliation has no buttons; Weighting shows 0%; the scale has 6 levels; the red "no permission" banner; the empty employee card.
- New problems found on the way: a page says "You're meeting every requirement" right under a line showing a gap; the employee picker lists 10 disabled people among 21.
- Measured before fixing: the wrong competency names on plans. The obvious fix (read the other table) would have broken 972 older records, so we now have a safe rule instead (not built yet).
- First decision meeting: the owner answered nine questions (all with the recommended option) and added "we also manage the permissions dynamically", so new permission checks will use the Role & Permissions screen instead of fixed roles.
- One slip, fixed at once: a log file briefly contained two test login keys. They were removed, all three test logins were deleted and checked (none left), and the script was corrected.

Where the proof is: research notes in Docs/capability-intelligence/research/, the pictures in _evidence/2026-12-04/browser-before-2/, GATE1-briefing.md, 04-DECISIONS.md.
Status: Done, except reviewing the written research report and adding its main points to the research notes (pending). Next: start the quick fixes.

---

## Pending for tomorrow (same working style and depth)
1. Read the research report (research/reports/Capability intelligence best practices.md, about 5,000 words), add its main points to 05-RESEARCH.md and mark the research step done.
2. Start the quick-fix slice, one small step at a time, each with its 2-to-3-minute check, a document update and a plain-English note: QF1, QF2, QF3 (rule is decided), QF4, QF5, QF6, QF7, QF30, QF8 and on.
3. Ask the owner the one new decision (DEC22: how the new permission checks work) before the permission fixes and the sidebar step.
4. Servers are stopped; start them only when a browser check needs them. Nothing is committed.
