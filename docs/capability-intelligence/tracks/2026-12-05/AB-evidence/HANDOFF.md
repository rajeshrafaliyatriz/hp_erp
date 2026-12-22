# Track AB - C1 / T1 evidence architecture audit and design (READ-ONLY)

STATUS: DONE (7 Dec 2026). One document delivered: `EVIDENCE-ARCHITECTURE.md` (about 285 lines, limit 400). Nothing in any source file or database was changed. No server, browser, token or HTTP call; no test suite run; no agents started. `git status` shows modified source files in the working tree: they belong to other tracks, not to this one.

## FILES
- Created: `Docs/capability-intelligence/tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md`, `.../AB-evidence/HANDOFF.md`.
- Scratch SELECT files (not in the repo): the session scratchpad `ab_q1.sql` to `ab_q6.sql`.

## TESTS
None (read-only audit). The document lists the 12 regression tests the build must have, and the build order S0 to S9.

## HEADLINE FINDINGS (each tagged in the document: code with file:line, dev, live, grep)
1. A course with no quiz certifies on lessons alone (`LmsLearningController.php:153-155`). Scenario B is the opposite of today.
2. Two certificate doors: the learner Claim emits nothing (no evidence, no notice); the event door never produced a certificate on either server and would issue a second one. `lms_certificates` has NO unique key on `enrollment_id` on dev or live although a header and a migration say so; it cannot be added as written because re-issue copies the enrolment id. Draft fix: an `origin_key` column.
3. A quiz pass sets the level from the SCORE (90 percent = 5), not from the course's mapped level. Live: 2 pending proposals say 5 on level-3 courses. Auto-apply is off on every course.
4. `competency_evidence` is empty on both hosts; 131 `task.approved` events on live (org 6) would project as rows naming the APPROVER with no competency the first time the scheduler runs. Fix the projector first (S0).
5. 0 tasks reach a competency (dev 3,920, live 4,196 rows). `task.jobrole_task_id` points into two different id spaces.
6. The existing alert screen is the Capability Gap Inbox; it alerts per competency only. Design: a fourth tab "Needs an assessment" on that screen, backed by a new `lms_course_alerts` table.
7. `lms_course_settings.issue_certificate` is stored and read by no code; `assessment.completed` has a template and nothing emits it.
8. 46 (dev) and 49 (live) active courses with lessons have no valid assessment: the first alert run needs to be silent with one digest. Nobody is "awaiting assessment" today (0 and 0).

## CHECK FOR THE LEAD (three spot checks, SELECT only, nothing to start)
- No enrolment key on certificates: `php Docs/capability-intelligence/_evidence/2026-12-04/q.php live php://stdin` with `SHOW INDEX FROM lms_certificates` : expect no `enrollment_id` unique row, only a plain index.
- The 131-event hazard: `SELECT COUNT(*) FROM g2g_event e JOIN task t ON t.id = e.entity_id WHERE e.type = 'task.approved' AND t.task_allocated_to <> e.actor_id` on live: expect 131; and `SELECT COUNT(*) FROM competency_evidence` : expect 0.
- Pending proposals: `SELECT id, attempt_id, scored_percent, proposed_rating, status FROM competency_assessment_rating_proposal` on live: expect ids 20 and 21 pending with rating 5; `SELECT course_id, proficiency_level FROM course_competency_map WHERE course_id IN (201, 202)` : expect 3.

## MIGRATION DRAFT
None written (the brief asks for DDL as text). The draft statements are in section 2.2 and 2.5 of the document: columns on `competency_evidence`, `lms_certificates.origin_key`, two columns on `lms_course_enroll`, new tables `lms_course_alerts` and `task_competency_link`. All additive, MariaDB 10.1 safe, no JSON.

## OWNER NOTE (plain English)
Today a course with no quiz gives a certificate just for finishing the lessons, and a good quiz score can set someone to Expert on a course meant for Intermediate. This design makes one rule for everything that counts as evidence: a course certificate on its own never moves a level; a passed assessment moves the level to the level the course is mapped to (and never above Advanced by itself, never down, never over a manager's own rating); a task counts only after a manager or HR approves it, and by default only as evidence, not as a level. A course with no assessment shows up on the Capability Gap Inbox as "Needs an assessment" with a button to create one, learners who finished are marked "Awaiting assessment" and are told when it is ready. Example: Meera finishes all lessons of a course that has no quiz; she sees "awaiting assessment", HR sees the alert, HR builds the quiz, Meera gets a notice with a direct link, passes, and only then gets the certificate and the level. Where to see it: Training and Records, Capability Gap Inbox. Next: your five answers, then the build steps S0 to S9.

## DOC ROWS
PROGRESS: Track AB (C1 / T1) evidence architecture audit and design DONE 7 Dec, read-only; build not started; 5 owner questions open.
07-TEST-LOG: no test run (audit); SELECT counts on dev and live are in section 1.3 of the document.

## REQUESTS
None. (Every file the build touches is listed per step in section 5; routes and the migration are for the lead.)

## OPEN QUESTIONS (owner's; section 5 of the document has my recommendation for each)
1. Should a passed assessment move the level by itself or wait for HR approval?
2. May an assessment or a task ever raise someone to Expert (level 5)?
3. The 46 / 49 active courses with lessons and no assessment: alert them all, silently on the first run?
4. A paper with no pass mark: not a valid assessment?
5. Should verified tasks ever raise a level, and is the existing task approver an acceptable verifier?

## NOT VERIFIED
No code was run, so every flow in sections 3 and 4 is a design read from source, not a tested behaviour. Whether the legacy Blade task screen is still reachable was not checked. Which organisations the 11 "no pass mark" papers belong to was not broken down.
