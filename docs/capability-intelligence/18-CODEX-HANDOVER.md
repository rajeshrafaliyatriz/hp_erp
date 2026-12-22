# 18 · Codex handover: Capability Intelligence (written 11 Dec 2026 by Claude Code)

> Written for: Codex (OpenAI), which has **no access** to the earlier Claude conversations, and for the owner who will paste `19-CODEX-RESUME-PROMPT.md`.
> Everything here was checked on 10-11 Dec 2026 against the code, DB3 (read-only unless stated) and the live site. Tags: **[verified]** seen working or failing on the live site or in DB3; **[read in source]** read in the code only; **[inferred]** a reasoned guess; **[unverified]** not checked. If a tag is missing, treat the line as [read in source].
> **No passwords, tokens or API keys are in this file.** Ask the owner for the two test passwords when you need to sign in. Never write them to any file.

## 0. Mandatory reading, in this order

1. This file.
2. `docs/capability-intelligence/17-CAPABILITY-LOOP-TEST-2026-12-10.md` (progress record of the live test: request, decisions, predictions, baseline, ledger of every record created, findings F-01 to F-35, before/after, section 11 = final report and the 13 gaps).
3. `docs/capability-intelligence/17b-GUJARATI-GUIDE-UPDATES-2026-12-11.md` (the verified step-by-step journey with exact URLs; to be finished at the end).
4. `docs/capability-intelligence/PROGRESS.md` (the programme's one resume point), `02-REVIEW-23-POINTS.md` (**the original 23 questions and the root cause of each**), `03-GAP-ANALYSIS.md`, `04-DECISIONS.md` (owner decisions), `13-IMPLEMENTATION-CHECKLIST.md`, `15-REMAINING-POINTS-2026-12-10.md` (the morning work of 10 Dec, merged), `14-DASHBOARD-REDESIGN.md`, `05-RESEARCH.md`, `06-DESIGN-SKILLS.md` (design rules for screens), `07-TEST-LOG.md`, `10-LIVE-DEPLOY-CHECKLIST.md`, `12-FINAL-REPORT.md`, `DAILY-TASKS-2026-12-10.md`, and the folders `research/` and `tracks/`.

## 1. Who the owner is and how to work with him

- Milan Baldaniya, non-technical owner of the product. Explain findings and decisions **in simple Gujarati with practical examples** (screen, button, field names and technical terms stay in English). Use plain English in documents.
- He wants evidence, not claims: verify before saying something works; separate "done and verified" from "built but not verified".
- He wants you to continue without stopping unnecessarily. Stop only for an important business decision, missing access, a safety concern or a genuine blocker.
- Do not ask him to approve decisions already listed in section 8.
- Standing rules (from many earlier sessions): never send e-mail, SMS or any message; only the branches `Milan-2` (hp_erp) and `milan1` (g2gv0), no new branches, no force-push, never merge pull requests yourself (the owner merges, back end first); stage files by explicit list; no screenshots or backup files kept inside the repositories; run no two probes at once.

## 2. Project overview and business objective

G2G "Gaps to Growth" is a multi-tenant HRMS / learning platform. **Capability Intelligence** measures what each employee can do against what their job role requires, finds gaps, and closes them through learning and verified evidence. The objective is **one interconnected system, not a set of bug fixes**:

Employee Self-Assessment -> Competency Gap Identification -> Automatic Course Enrolment -> Development Plan -> Learning and Practical Tasks -> Assessment and Verification -> Competency Improvement -> Gap Reduction -> Capability Progress Tracking.

All modules must show consistent facts. Proficiency may rise only on valid, verified evidence under approved rules: **completing a course alone must not raise proficiency** unless the approved verification rules support it.

## 3. Repositories, stack, architecture

| | Back end | Front end |
|---|---|---|
| Local path | `C:\Users\MILAN\Downloads\hp_erp` | `C:\Users\MILAN\Downloads\g2gv0` (also `...\g2gv0\services\lms`) |
| Remote | https://github.com/rajeshrafaliyatriz/hp_erp.git | https://github.com/zeeltank/g2gv0.git |
| Branch | `Milan-2` | `milan1` |
| Stack | Laravel 11 (PHP), Sanctum tokens, MariaDB | Next.js 16, React, shadcn/ui, Tailwind, TypeScript |
| Deployed | API host https://hp.triz.co.in (uses DB3) | https://g2gv0.vercel.app (Vercel) |
| Latest commit | `77568647` (10 Dec 16:37) | `0ff31c4a` (10 Dec 16:37) |
| Working tree 11 Dec | 4 uncommitted documents in `Docs/capability-intelligence/` (see section 15) plus this file, 19 and the repair note | clean |

Deployment order: back end first, then front end. Pull requests #638 (hp_erp) and #440 (g2gv0) were merged on 10 Dec 11:16 UTC and are live. The deployed front end can be older or newer than the repo: always check the live site.

Architecture facts you need:
- The front end calls the API with the token in the request (the login is a GET with the e-mail and password in the web address; that is finding F-15, to be fixed). Screens live under `app/module/...` and `components/domain/...`; menu rows come from the table `tblmenumaster` (rights per profile) and the front end maps them to `/module/<module>/<screen>` addresses (`lib/gtg-navigation.ts`, `hooks/content-map-*.ts`).
- Events: the table `g2g_event` is the event store; reactors (`app/Services/Events/*`) consume events and write `g2g_event_delivery`. They run only when `php artisan events:react` runs (`app/Console/Commands/ReactEvents.php`). **No scheduler runs it on the live server** [verified].
- Gap engine: `app/Http/Controllers/Api/Competency/Concerns/ResolvesCompetencyGap.php` (`competencyGapFor`), with `app/Services/Competency/{EngineRules,EngineSwitches,EngineEvidence,CapabilityCoverage,ProficiencyService,RatingWriter,EvidenceRules,EvidenceSettings}.php`. A competency's measured level = weighted mean of its KASBA items' usable ratings (`competency_kasba_rating`, per item). States: met, gap, unverified (self-rated only), stale, no_target, unmeasured. Tenant 6 switches: `no_target_is_not_met=1`, `self_rating_is_unverified=1`, `stale_after_days=180` (`s_competency_settings`).
- **Level changes only through per-item rating rows** written by `RatingWriter`: self (`POST /competency/my-rating`), HR manual, library, assessment proposals approved (`AssessmentScoringService::approve`), course quiz (only when the course mapping has a level and auto-apply is on, else a proposal), task evidence (only if `task_moves_level` is on; default off).

## 4. Databases (no credentials here; they are in `.env`)

| Name | Laravel connection | Host | Notes |
|---|---|---|---|
| Local / dev DB | `mysql` | 202.47.117.220 (MariaDB 10.11) | **Not** what the live site uses |
| **DB3 = live** | `live` | 128.199.17.97, database `hp_erp` (MariaDB **10.1.48**) | What https://g2gv0.vercel.app and hp.triz.co.in really use. No JSON columns, no CTEs, no window functions; use `information_schema`, never `Schema::hasTable/hasColumn`; a migration is not a schema: `SHOW COLUMNS` on both hosts, diff the `migrations` table. Five LMS/calendar migrations were once missing on live. |

- **Tenant 6** (organisation "Scholar Clone", sub_institute_id 6) is the owner's own test organisation on live: you may work there. Tenant 7 is a different organisation: never touch it. `sub_institute_id` is text/NULL/CSV in some rights tables: never scope a grant on it.
- Test users: admin `scholarclone@gmail.com` = user 28 (profile Admin); employee `milanbaldaniya29@gmail.com` = user 63 (profile Employee, job role 4342 Full Stack Developer, reporting manager Rajesh Rafaliya = user 42, who holds the Employee profile). User 35 is user 63's direct report: never touch. `tbluser.status` is 1/0 (not 'active').
- Backend tests use SQLite in memory (`phpunit.xml`), so they never touch a real database.
- Read-only probe pattern (recreate; the scratch scripts may be gone): a tiny PHP script that boots Laravel, sets `config(['database.default' => 'live']); DB::purge();`, accepts only `select/show/describe`, and prints rows as JSON. Engine probe: an anonymous class using the trait `ResolvesCompetencyGap` calling `competencyGapFor(6, 63, 4342)`.

## 5. What was built and verified before this test (do not redo)

- 23-point review and fixes, dashboard redesign (twice), Task Management work, LMS audit and build, remaining points of 10 Dec (3-level skill tree, Skill categories button and Proficiency filter removed, row-level Submit for approval, Approvals fixes, Framework opens on Framework structure, 660 empty tenant-7 framework copies deleted on local and DB3 by `capability:frameworks-cleanup`, `store()` status fix). See `15-REMAINING-POINTS-2026-12-10.md`, `PROGRESS.md`, `DAILY-TASKS-2026-12-10.md`.

## 6. The live end-to-end test (10-11 Dec 2026) and its result

Setup: live site, tenant 6, employee user 63 (job role Full Stack Developer: 5 required competencies, all required level 3), competency **444 Software Testing and Quality** (items 712 knowledge, 713 skill, 714 skill, 715 behaviour), admin user 28.

**Gap (2.0) to Met (3.4):**

| Moment | 444 as the engine says |
|---|---|
| 10 Dec baseline | measured 3.3, **Unverified** (self ratings 3, 4, 3, 3 only) |
| after the employee's self-rating 2, 2, 2, 2 | measured 2.0, **Gap 1.0** (self-rated) |
| after courses assigned, task done and approved, course 211 quiz passed 75% and its proposal approved | **still Gap 1.0** (nothing counted) |
| after the assessment (9 of 12 = 75%) and admin approval of four item proposals (3, 3, 3, 5) | measured **3.4, Met**, no longer self-rated only |

Verified cross-screen results are in 17 section 11.3; the before/after table is 17 section 11.2.

### Actions: frontend versus scripts

| Action | How |
|---|---|
| Sign-in, menu map, all screen captures | Playwright through the real front end |
| Self-rating of items 712-715 | frontend (My Capability > Rate my own capability) |
| Automatic enrolment of courses 204 and 211 | **script** `lt_dispatch_one.php` ran the product's own `CapabilityGapResponder::dispatch` for 4 named events (nothing runs it on live). Not a frontend action |
| Course 211: build, quiz, mapping, publish | frontend (Course Builder) |
| Task 4967: assign, evidence link, complete, approve | frontend |
| Development plan 2248: create, approve, actions, ticks | frontend |
| Course 211 lesson, quiz (attempt 25), proposal 22 approval | frontend |
| Assessment test 8 (8 questions, 2 per item) | **script** `lt_author_test.php` inserted it as a draft with the generator's own row shape (the product has no manual authoring screen and the owner banned the paid AI); then **publish, taking it and approving proposals 23-26 were frontend** |
| Repair of legacy assessment test 7 (question rows 35-38) | **direct database update** (before-image in 17 section 5) |
| Deleting test login tokens | direct database delete of the exact token ids |

No competency rating or gap value was edited directly in the database.

### Records on DB3 (tenant 6; named "[TEST 10 Dec]" where a name exists; all kept)

- **Course 211** "[TEST 10 Dec] Software Testing in Practice" (`sub_std_map` 211, published; 1 link lesson (content 277); quiz paper `question_paper` 124 with 4 questions (`lms_question_master` 523-526, kasba_item_id NULL); settings pass 70, 3 attempts, auto-apply ON, certificate ON; mapping `course_competency_map` 97 with **proficiency_level NULL**). Employee: assignment 363 Completed 100%, enrolment completed, quiz attempt `lms_quiz_attempt` 25 (3 of 4 = 75%, passed), certificate `s_competency_certifications` 5 (CERT-2026-00211-00063), evidence rows `competency_evidence` 2 (assessment_passed, rule `assessment_no_course_level`) and 3 (certificate_issued, rule `certificate_alone`), proposal `competency_assessment_rating_proposal` 22 (competency level, approved) which wrote `competency_kasba_rating` 15766 (kasba_item_id NULL, ignored by the engine) and history 153.
- **Course 204** "Software Testing and Quality" (made earlier by the owner's course engine; mapping row 96 level 3 primary; paper 123 with 10 questions, pass 70, 3 attempts, auto-apply **off**). Assignment 362 and an enrolment exist; **its quiz was never sat** (remaining test).
- **Task 4967** "Write unit tests for delivered codes" (catalogue task `jobrole_task_id` 100478), allocated by 28 to 63, completed by 63, approved by 28; `task_competency_link` 1 (444, level NULL); `competency_evidence` 1 (task_approved, verified by 28, rule `task_rule_off`); events 2817-2820.
- **Plan** `s_competency_development_plans` 2248 (starting_level 2.00, target 3, approved by 28, progress 100%, status Completed); actions 2676 and 2677 (manual ticks). Older plan 2247 is the owner's earlier one.
- **Assessment** `competency_assessment_test` 8 (draft written by Claude, published, untimed, pass 60%), questions 43-50, attempts: 1 (legacy test 7, closed empty as `scored` by the failed first submit), 2 (test 8, 9 of 12), proposals 23-26 approved (items 712, 713, 714 = 3; item 715 = 5), ratings `competency_kasba_rating` for items 712-715 (source `assessment`, assessor 28), history 154-157. Legacy test 7: attempt 1, now superseded.
- **Learning**: assignments 361 (HR "Assign Learning" route, course 201, no enrolment), 362, 363; enrolments 204, 205, 206, 207, 211.
- **Self ratings** items 712-715 were 3, 4, 3, 3 and are now overwritten (history rows 149-152 keep the old values).
- Events 2803-2833 are this test's footprint. The gap responder has 8 older undelivered events (4 `course_mapped` of 23 Oct for courses 201-204; 4 from **tenant 7** on 10 Dec): **never run `events:react` unscoped**.

## 7. The 13 gaps (source of truth: 17 section 11.5) and the extra findings

F-numbers are the findings in 17. Each gap below has a plan step in section 11.

| Gap | Severity | Current behaviour and root cause | Affected |
|---|---|---|---|
| **G1** Crash after an assessment is scored | critical | `ai-assessment/my-result` returns decimals as text ("75.00"); `cm-assessment-result.tsx:103` calls `percent.toFixed(0)`; types in `services/competency/ai-assessment.ts` say `number`. My Capability and My Competency Assessment both die (F-30). | g2gv0 `components/domain/competency/cm-assessment-result.tsx`, `services/competency/ai-assessment.ts`; hp_erp `AiAssessmentController::myResult` (~:986) |
| **G2** Legacy assessment data crashes two screens and cannot score | high | `AiAssessmentController::mine` (:591) and `AssessmentReviewController` (:130) pass stored JSON through; test 7 stored options as `{"A":..}` and the key as a letter, while screens expect a list (`assessment-paper.tsx:136`, `cm-assessment-console.tsx:270`) and `AssessmentScoringService::scoreMultipleChoice` (:105-111) compares text exactly (F-01, F-02). Repaired for test 7 on DB3 only. | same files; DB table `competency_assessment_question` |
| **G3** Timer starts on view; expired attempt blocks the next test | high | `POST competency/ai-assessment/start` is called when My Capability / My Competency Assessment loads; the server starts the clock on first open (`start()` :927-972; `attemptFor` :1121); the lapsed page shows "0:00 left" + raw 422; `submit` resolves the attempt by person, so test 7's expired attempt rejected test 8's first submit (F-04, F-16, F-29) | `AiAssessmentController`; g2gv0 `cm-my-assessment.tsx` and the embedded paper in My Capability, `assessment-paper.tsx` |
| **G4** Automatic enrolment not running; new courses not offered to current gap holders; duplicates | high | Needs `events:react`; no scheduler on live (last run 14 Oct); `handleCourseMapped` only serves the Gap Inbox waiting list; `assignCourse` de-duplicates only statuses `assigned, in-progress, pending`, so HR's "Not Started" rows duplicate; `ReactEvents` has no tenant/event scoping (F-08, F-09, F-11) | `app/Services/Events/CapabilityGapResponder.php` (:115, :227, :287), `app/Console/Commands/ReactEvents.php`, `routes/console.php`, server cron (outside the repo), `LearningAssignmentController`, `Events/LearningAssigner.php` |
| **G5** Course Builder cannot set a level; auto-apply is a no-op; blank attempts = HTTP 500; wrong tick carries over | high | Builder sends `{competency_id}` only to `POST competency/course-map` (row has level NULL, is_primary 0); `CourseOutcomeService` then writes rule `assessment_no_course_level`; `POST lms/assessments` with `attempt_allowed: null` hits a NOT NULL column; the question form keeps "Option 1 is correct" ticked (F-06, F-07, F-10, F-25) | g2gv0 `components/domain/lms/course-builder/create-course-page.tsx` (~:1305 mapping panel), `components/domain/competency/course-competency-inline-panel.tsx`; hp_erp `CourseCompetencyMapController`, `LmsAssessmentController`, `app/Services/Lms/{QuizScoringService,CourseOutcomeService,CourseAssessmentGate}.php` |
| **G6** Quiz proposal at competency level; approval says success but the level does not move | high | `LmsQuizController` (:410) makes a proposal with `kasba_item_id` NULL; `AssessmentScoringService::approve` writes a competency-level row via `RatingWriter::writeAssessmentResult`; the engine rolls up item rows only (F-26). Quiz questions carry no `kasba_item_id` (`lms_question_master` column exists, all NULL). | `LmsQuizController.php`, `AssessmentScoringService.php` (:570-657), `RatingWriter.php`, `ProficiencyService.php` |
| **G7** Verified task is evidence only; no screen for the rule; evidence not visible | medium | `EvidenceRules` rule `task_rule_off`; setting `task_moves_level` in `s_competency_settings` has no screen; Employee Profiles > Evidence repository reads uploaded files only (F-19, F-35) | `EvidenceRules/EvidenceSettings/EngineEvidence.php`; g2gv0 `cm-employee-profiles.tsx`, task evidence panel |
| **G8** Plans are not linked to courses/tasks, emit no events, complete by ticking | medium | Plan actions are free text; `PlanApproval`/create emit nothing; progress is the share of ticked actions (F-23, F-24) | `DevelopmentPlanController.php`; g2gv0 `cm-development-career.tsx`; tables `s_competency_development_plans` and its actions table (find it in the controller) |
| **G9** No overall score or time line; history inconsistent; dashboard re-dates ratings | medium | `competency_rating_history` is per item; Employee Profiles > Competency history reads legacy `s_skill_matrix`; the dashboard "Ratings over time" counts current rows by `rated_at` (F-05, F-13) | `CapabilityProgressController.php`, `CommandCenterService.php`, `cm-employee-profiles.tsx`, `cm-capability-progress.tsx`, `cm-command-center-view.tsx` |
| **G10** Career readiness cannot move | medium | "3 of 4 steps have no requirements, so readiness cannot be measured": next roles carry no `jobrole_competency_map` rows | `CareerPathController.php`, `jobrole_competency_map`, `cm-development-career.tsx` |
| **G11** Tiles and labels that do not update | low | Gap Inbox counts only "no course" requests; Development & Career "Learning assigned" stays 1; dashboard "Assessments completed: No data yet"; profile "Latest assessment: No assessment yet"; Rating proposals mixes quiz and test; My Capability names one of two courses (F-12, F-14, F-15, F-28, F-34, F-35) | `CapabilityGapController.php`, `CommandCenterService.php`, `cm-my-capability-view.tsx`, assessment console |
| **G12** Security and safety | security | Login is a GET with the password in the web address; an API error shows SQL and the database host (LMS controllers return `error => $e->getMessage()`); the front end calls a missing `POST send-notification` (404); Assign Task and plan forms fill the observer/approver from the supervisor (F-15, F-17, F-21) | login route and front end login; LMS controllers; task create modal `components/domain/task/create-task-modal.tsx` |
| **G13** Manager role | deferred | Manager verification and reassessment not designed or tested. **Owner decision 3: out of scope now; keep documented as deferred, not as done.** | n/a |

Findings F-03 ("not assigned" text while an assignment exists) and F-22 are minor/not product findings; F-03 is folded into G11. If you find more, add them to 17 section 11.5 and to your checklist.

## 8. Approved decisions (do not ask again)

From the owner on 11 Dec 2026:
1. **Resolve all 13 gaps** (G13 is deferred by decision 3), one by one, in dependency order, each with root cause, expected behaviour, affected modules, solution, implementation, tests and documentation update before the next.
2. **Repair the eight competencies with status '1' on DB3** (tenant 6, ids 446-453), after verifying them, with a before-image and a rollback (section 13). **Done by Claude on 11 Dec 2026 and verified** (section 13).
3. **No manager role testing** (deferred).
4. **Commit and push the documents** (after a secrets check; docs only). Status: section 15.

Standing, earlier decisions: DB writes only on local `mysql` and DB3 `live`; tenant 6 only for live tests; no paid AI for assessments (write them by hand); only users 63 and 28 are targeted in live tests; never click "Send reminder"; never use the Course Builder "Assign course / Departments / Job roles / All" options; name test records "[TEST 10 Dec]"-style and keep them; ask before anything destructive; dynamic role-based permissions and tenant isolation must be preserved; "do not increase proficiency just because a course was completed unless the approved rules support it"; the architectural decisions in `04-DECISIONS.md` apply.

## 9. Owner decision: automatic R1-R5 (11 Dec 2026)

`20-OWNER-DECISION-AUTOMATIC-R1-R5.md` supersedes the earlier “discuss with the owner” instruction. Do **not** ask the owner about R1-R5 again. The system runs automatically by default; people handle exceptions only. A bare course completion, certificate, development-plan tick or self-rating never raises proficiency.

- **Evidence gate:** only an auto-scored quiz/assessment at or above its pass mark with at least two scored questions per capability item, or a task approved by a different person, may raise a level automatically. Written answers wait until marking is complete. A result that would lower an existing assessor/assessment/manual rating goes to a person; verified evidence may lower a self-only rating.
- **Audit gate:** every automatic change writes `competency_rating_history` with source and reason and retains the evidence/proposal row with status `auto_applied`. No email, SMS, notification or other message is sent.
- **R1 / P7 quiz and assessment:** item-tied quiz questions use assessment bands (90/75/60/40 -> levels 5/4/3/2), at least two scored questions per item, capped by the course mapping and level 4. Untied questions apply the pass-band result to all mapped items, capped by mapped/required level and 4. No course level uses the competency required level as cap. Newly mapped courses with a level default their existing “Update capability records when a learner passes” switch ON. Level 5 requires an assessment at 90%+ or a person. Remove competency-level proposal rows with `kasba_item_id NULL` from the automatic path.
- **R2 / P9 tasks:** `task_moves_level` is ON for tenant 6 and defaults from the tenant setting. Three verified task approvals by a different person within 180 days raise below-target items to the highest linked task level, or the role requirement when no task level is stated, capped at 4. Evidence appears in Employee Profiles > Evidence repository and Capability Progress.
- **R3 / P11 score:** score is `100 * sum(weight * attainment) / sum(weight)` across required role competencies; attainment is measured/required capped at 1, with self-only or stale values weighted at 0.5 and unmeasured at 0. Weight comes from `s_competency_framework_weights`, otherwise mandatory=2 and optional=1. Store MariaDB-safe monthly parent snapshots plus child competency rows; update on each rating change and roll up by scheduler. One history source feeds all screens.
- **R4 / P12 readiness:** readiness is the weighted share of next-role requirements met. `Ready` is >=80% with no mandatory competency over one level short; `Almost ready` is 60–79%; otherwise `Not ready`. If HR has not defined next-role requirements, use current-role requirements +1 capped at 5, label it “Derived, not defined by HR”, and never write derived rows to `jobrole_competency_map`.
- **R5 / P10 plans:** when a gap causes enrolment, create/reuse one open plan per person/competency, system-approved, with linked Training actions and a verified target milestone. Progress is computed from linked course completion plus quiz pass, approved tasks and reached target. A target plan completes only when verified target level is reached; otherwise it becomes `Awaiting evidence`. Untargeted plans still complete when all actions are done. Emit `development_plan.created`, `.progressed` and `.completed` events.
- **P8 consequence:** enrolment runs immediately after the single gap-causing event commits; the scheduler is catch-up only. Duplicate detection covers all real statuses and recent completions. HR “Assign Learning” also creates enrolment. The 12 old undelivered events are skipped with a reason only in a separately approved, tenant-6-scoped operation; tenant 7 remains untouched.

Any new ambiguity must be recorded and resolved from the automatic decision document or source evidence, not by asking the owner about R1-R5.

## 10. Plan dependencies and a hint on order

Order: P0-P6 are complete; then P7 automatic quiz/assessment application; P8 immediate per-event enrolment with scheduler catch-up; P9 task evidence and settings; P10 linked target-based plans; P11 score and history; P12 career readiness; P13 stale tiles; P15 automatic live retest; P16 Gujarati guide; P17 close. Security deployment compatibility and the disabled-token investigation must be completed before any deployment.

## 11. Implementation plan (numbered; keep the Status column current; update 17 and this checklist after each verified step)

Common acceptance for every step: relevant automated tests pass; the fix is exercised on the **live front end** for a front-end-visible change (after deployment) or in a local dev front end against a safe database before that; no rating or gap is edited directly; a progress entry is written in `17-...md` (new section "12. Codex progress") before the next step.

| # | Step | Status |
|---|---|---|
| P0 | Preflight: read all documents, `git status` both repos, run the read-only DB checks of section 15, confirm live site answers, ask the owner for the two passwords only when a live sign-in is needed | **DONE and documented in 17 section 12**; read-only state verified, no live writes |
| P1 | **Repair the 8 competency statuses** (decision 2; section 13) | **DATA REPAIR DONE and code half BUILT/TESTED locally** (8 rows now 'active'; `update()` normalises legacy numeric input; regression coverage passes). Live code deployment not yet done. |
| P2 | **G1** fix the `toFixed` crash | **BUILT/TESTED locally and live/browser result screens verified**; frontend/backend numeric-contract tests pass; the stored attempt was not modified |
| P3 | **G2** make assessment option/answer data robust | **BUILT/TESTED locally; live dry-run verified** (`--tenant=6 --connection=live` found 0 remaining legacy questions); application deployment pending |
| P4 | **G3** explicit Start, attempt-by-test lookup, expiry handling | **BUILT/TESTED locally**; frontend and backend lifecycle tests pass; deployment and live/browser verification pending |
| P5 | **G12** security and safety items | **BUILT/TESTED locally** (POST login, safe API errors, stale notification call removed, explicit Observer); deployment and live/browser verification pending |
| P6 | **G5** Course Builder level, attempts, tick | **BUILT/TESTED locally** (per-competency level/primary controls preserve full mappings; blank attempts use `0 = Unlimited`; fresh question drafts reset answer state); deployment and live/browser verification pending |
| P7 | **G6** quiz to rating integration and automatic assessment application | **BUILT/TESTED locally; course-201 automatic quiz application live-verified**: item ratings, history, `auto_applied` evidence and no approval click; fresh automatic assessment path remains a separate live check |
| P8 | **G4** enrolment automation, immediate event dispatch and duplicate fix | **BUILT/TESTED locally and live-verified for a new employee gap**; immediate event dispatch created one enrolment and prevented duplicates; scoped catch-up remains available |
| P9 | **G7** task evidence rule, setting screen and visibility (automatic R2) | **BUILT/TESTED locally**; live defaults/evidence are read safely and the current task is below threshold; three-task threshold and profile browser read-back remain pending |
| P10 | **G8** plan linkage and automatic progress (automatic R5) | **BUILT/TESTED locally and live-verified for course-201**; automatic plan linked course/milestone, progressed and completed from verified quiz evidence |
| P11 | **G9** history and overall score (after R3) | **BUILT/TESTED locally and partially live-verified**; course-201 history rows and overall score are visible; monthly snapshot and every cross-screen consumer remain pending |
| P12 | **G10** career readiness (after R4) | **BUILT/TESTED locally**; automatic thresholds and derived-role fallback; deployment/live verification pending |
| P13 | **G11** stale tiles and labels | **BUILT/TESTED locally**; assignment-source and current-assessment count fixes; deployment/live verification pending |
| P14 | **G13** manager role | **DEFERRED** (decision 3; no implementation or testing) |
| P15 | Remaining test: course 204 quiz, then the **complete end-to-end repeat** through the front end (section 14) | **IN PROGRESS**: course-201 automatic loop is live-verified; task threshold, course-204/new-gap repeat, all cross-screen read-backs and final guide remain pending |
| P16 | Update the Gujarati guide (17b, then the Claude Doc / a document the owner can read) | todo |
| P17 | Final documents, commit by explicit file list, push (only when the owner says), report to the owner in simple Gujarati | todo |

Each step in detail (Problem and Root cause are in section 7; keep them in mind):

**P0 Preflight.** Expected: you know the exact state. Changes: none. Files: all documents above. Instructions: read the list; run `git status -sb` and `git log -3` in both repos; run the read-only checks (section 15: DB3 ledger rows, course 211 published, live site login page 200). Tests: none. Acceptance: a short note "preflight done" in 17 section 12.

**P1 Status repair.** Problem: eight competencies on DB3 hold lifecycle status '1' instead of the migration's allowed words, so the library's "active" filter misses them (`CompetencyLibraryCrudController::store` wrote 1 before the 10 Dec fix; `update()` still validates `status` as an integer and can write it again). Expected: they read the correct lifecycle status everywhere. Required changes: data repair on DB3 (section 13) and make `update()` validate/normalise the lifecycle value like `store()`. Files: `app/Http/Controllers/Api/Competency/CompetencyLibraryCrudController.php`, `tests/Feature/CompetencyDetailsTest.php`. Test: the new regression test must fail when the old behaviour is put back; browser: Competency Library lists the eight as Active. Acceptance: SELECT shows no row with status '1' in tenant 6; rollback documented. **Status: code half built and tested locally; live data repair remains verified; no deployment yet.**

**P2 G1 crash.** Required changes: in `cm-assessment-result.tsx` wrap every numeric display in `Number(...)` and guard null; change the types in `services/competency/ai-assessment.ts` to what the API really sends or convert in the service layer; make `AiAssessmentController::myResult`, `mine` and the review endpoints return numbers (`(float)`), keeping the response backward compatible. Tests: add a front-end test that renders the result with string values (`node --import tsx --test lib/competency/<name>.test.tsx`); back end feature test asserts numeric JSON types. Acceptance: after submitting an assessment, My Capability and My Competency Assessment render with the score; browser check on the dev front end, then live after deployment. **Status: built and tested locally; deployment and live/browser verification pending.**

**P3 G2 legacy data.** Required changes: normalise on read in `mine` and the review controllers (map to list; answer letter to text), keep `generate()` writing lists; add an artisan command (dry-run first, transaction, before-image printed, local and live) to convert stored legacy rows; scorer accepts both a letter and a text key (but stores text going forward). Tests: unit tests for the normaliser, scorer test for letter keys. Acceptance: a legacy-shaped test renders, takes and scores correctly; no screen crashes on any stored shape.

**P4 G3 timer and attempts.** Required changes: remove the automatic `start` on page load; add an explicit **Start** button that calls `start` (confirm the time limit first); `submit` must resolve the attempt from the answered questions' test; expired attempts are closed (status expired) by `start`/`mine` rather than blocking; show a friendly message instead of the raw 422 "The answers field is required"; an untimed test has no clock. Files: `AiAssessmentController.php` (`start`, `submit`, `attemptFor`, `secondsRemaining`), g2gv0 `cm-my-assessment.tsx`, `assessment-paper.tsx`, the paper embedded in My Capability. Tests: back end feature tests (two tests for one role, one expired attempt, submit the second), front end test that no `start` happens on mount. Acceptance: opening My Capability changes no attempt; the first submit of a new test succeeds after an old attempt expired.

**P5 G12 security.** Built locally: login is explicit POST with a body and GET `/login` refuses credentials; the existing CSRF middleware permits only the unauthenticated `type=API` login POST, while other web POSTs retain their token/CSRF requirements; LMS and capability-dashboard unexpected errors are reported server-side through `ApiFailure` without exposing exception text; the stale `/api/send-notification` call was removed; and the task Observer is visible/editable with a supervisor offered but never silently selected. The plan `Approver` picker was already visible/editable and was not changed. Tests: `LoginSecurityTest`, `LoginResponseCharacterizationTest`, `ApiFailureTest`, `auth-login.test.ts` and `edit-form-guards.test.ts` pass locally. Deployment and live/browser verification are pending. No DB3 data or notifications were changed.

**P6 G5 Course Builder.** Built locally: `CourseCompetencyInlinePanel` now exposes a per-mapped-competency target level (1-5 or no target) and editable `Primary` flag, and every sync sends the complete mapping so an add/remove/edit cannot wipe existing values. Blank quiz attempts are normalized to the existing `0 = Unlimited` sentinel because DB3's `question_paper.attempt_allowed` is non-nullable. New question creation uses a fresh draft factory so correct-option state cannot carry from another draft. Tests: `course-competency-mapping.test.ts`, `question-draft.test.ts`, `course-builder-screen.test.tsx` and `CourseAlertHooksTest` pass; failure-proof runs showed the mapping and nullable-attempt regressions fail when the fix is removed. Targeted ESLint still reports the panel's pre-existing `react-hooks/set-state-in-effect` finding; no new P6 lint category was introduced. Deployment and live/browser verification are pending; no DB3 data changed.

**P7 G6 quiz to rating.** Owner decision 20 is implemented locally: missing tenant evidence settings default to automatic, item-tied quizzes require at least two scored questions per item, untied legacy quizzes apply the score band to all mapped items, course/role targets and the hard cap of 4 are enforced, and new quiz proposal rows are item-keyed. `RatingWriter` writes the engine-visible item rows and history; automatic rows are `auto_applied`; protected lowerings stay pending. Employee assessment submit and later written-answer marking call the same automatic application service. Existing NULL-item legacy proposal rows remain auditable and are excluded from automatic application; no destructive cleanup was performed. Files: `EvidenceSettings`, `EvidenceRules`, `QuizScoringService`, `AssessmentScoringService`, `AssessmentReviewController`, `AiAssessmentController`, `RatingWriter`, and the assessment result service/component. Tests: `EvidenceRulesTest`, `CourseOutcomeServiceTest`, `CourseOutcomeControllersTest`, `AssessmentAutomaticApplicationTest`, `AssessmentResultContractTest`, and `EvidenceOnePathTest` pass. Deployment and live verification remain pending because the login transition and disabled-token security item must be closed first.

**P8 G4 enrolment.** Built locally: `CapabilityEventDispatcher` runs the capability responder after the originating transaction commits, so a new gap or new course mapping is processed without waiting for a server cron; `ReactEvents` still supports tenant/event-id scoped catch-up. `handleCourseMapped` assigns current gap holders, duplicate detection covers every non-deleted assignment status, and HR `Assign Learning` repairs the LMS enrolment as well as preventing duplicate assignment rows. Tests: `CapabilityEventDispatchTest`, `UserOrganizationTest`, `LoginSecurityTest` plus the existing enrolment suites pass; tenant-7 scoped catch-up is covered. A read-only DB3 check currently finds 10 pending capability events in tenant 6 and 4 in tenant 7, not the earlier documented count of 12; no `skipped` ledger write was made until the exact old-event scope is confirmed, and tenant 7 was untouched. Deployment/live verification is pending.

**P9 G7 task evidence.** Built locally under automatic R2: `EvidenceSettingsController` and the frontend settings panel expose `evidence_mode`, `task_moves_level`, minimum verified tasks and the 180-day window; defaults are automatic, ON, three tasks and 180 days. `EmployeeCompetencyProfileController` includes task-ledger evidence in `Employee Profiles > Evidence repository` with legacy-schema guards. Existing `TaskEvidenceRecorder` remains the one writer and requires a different verifier. Tests: 67 focused task/evidence tests, 280 assertions, plus frontend lint pass. Deployment/live verification is pending.

**P10 G8 plans.** Built locally under automatic R5: `CapabilityPlanService` creates/reuses one system-approved plan per open employee/competency gap, links training to the course and adds a verified target milestone. `course.completed`, `task.approved` and `competency.rating_changed` update linked action progress and emit `development_plan.created`, `.progressed` or `.completed`; a target plan stays open at 100% until the verified roll-up reaches its target. Migration `2026_12_11_120000_add_automatic_capability_plan_links.php` is additive and MariaDB 10.1-safe (information_schema checks, scalar columns only). `CapabilityPlanServiceTest` proves course completion alone leaves the plan active and a verified target completes it. DB3 pre-image: tenant 6 had 2 existing plans and 6 actions; snapshot tables were absent; required link columns were absent except the pre-existing plan `target_level`. The additive migration was then applied successfully; post-check confirms the existing row counts are unchanged. The application code is still awaiting deployment.

**P11 G9 history and score.** Built locally under R3. `CapabilityScoreService` calculates the weighted required-competency score, applies the 0.5 self-only/stale factor, and writes MariaDB 10.1-safe monthly parent/child snapshots. Capability Progress and Employee Profiles now consume the shared score/history contract, and Capability Progress shows the score tile. `CapabilityScoreServiceTest` passed 1 test/6 assertions; nearby engine tests passed 15/87. An optional-column compatibility failure was reproduced and fixed with information-schema guards. Deployment and live verification remain pending.

**P12 G10 readiness.** Built locally under R4. `CareerReadiness::automatic` applies the weighted 80/60 thresholds and the mandatory-shortfall guard. `CareerPathController` reuses the R3 weights and derives current-role requirements +1 (capped at 5) only in the response when HR has not defined next-role requirements; the UI labels that result `Derived, not defined by HR`. `CareerPathNextRoleLabelTest`/`CareerPathNextRoleExplorerTest` passed 16/140 and the broader readiness run passed 12/69; the threshold failure proof was restored. Deployment and live verification remain pending.

**P13 G11 tiles.** Built locally. Assignment lists and plan metrics include both `competency` and automatic `capability_gap` sources; profile latest-assessment data reads the newest submitted current/legacy attempt; dashboard progress/monthly analytics count submitted current attempts with a legacy fallback; old-schema plan responses remain compatible until the additive migration is present. The command-center suites passed 41/1,622 and plan/read-guard suites 24/152; frontend dashboard tests passed 74 tests and targeted lint passed. Deployment/browser acceptance remains part of P15.

**P14 G13 manager.** Deferred by the owner. Do nothing; keep the entry visible. No Manager role was built or tested.

**P15 Remaining test and full repeat.** The local build is ready to sit course 204 and repeat the complete automatic loop with a new gap, but this cannot honestly be called live-verified until the owner authorizes deployment and supplies the two test-account passwords. No live DB write was attempted. Before execution, keep the login transition and disabled/deleted-token security regression green, then record the browser and DB before/after evidence in section 12 of 17.

**P16 Gujarati guide.** Update `17b-...md` and the guide itself with the final verified journey, exact URLs, accounts, buttons, example values, expected results, before/after comparison; mark anything not deployed or not verified.

**P17 Close.** Update 17, 18 (checklist), PROGRESS.md; commit by explicit file list; push only when the owner says; summarise to the owner in simple Gujarati.

## 12. Known bugs and limitations (besides the gaps)

- The Claude Doc version of the Gujarati guide (https://claude.ai/artifact/HjwKoUoZamampPEs1xmEud) still has the 10 Dec text for parts F to J; 17b has the verified replacement.
- Employee Profiles' Competency ratings and Career path tabs partly read legacy `s_skill_matrix` and role data [read in source].
- The 8 undelivered gap-responder events (section 6) will fire when a scheduler is first installed unless dealt with in P8.
- DB3 is MariaDB 10.1.48: no JSON/CTE/window functions in migrations or queries.

## 13. Backup and rollback procedures

- **Rule:** before any DB write on live, SELECT the affected rows and keep the before-image in the progress document (the owner does not want backup files inside the repositories); use a transaction and assert row counts; no `DROP`, no `TRUNCATE`, no mass delete without the owner's word.
- **Status repair (decision 2): DONE 11 Dec 2026, verified.** Verified before the change: exactly 8 rows in `competency` (tenant 6, ids 446-453) had `status = '1'`; all `approve_status = 'Approved'`, none deleted, `updated_at` 2026-12-07 09:51; tenant 6's other competencies use `draft` (17) and `published` (5); the column is `varchar(32)` default `'active'`; the migration `2026_08_31_230000_competency_approval_state.php` states that a stored '1' means `'active'` and converts it that way; `CompetencyLibraryCrudController::store` now writes `'active'`. Dependants (unchanged by a status word): 23 `competency_kasba_item` rows, 0 `jobrole_competency_map`, 0 `course_competency_map`. **Before-image** (id, code, framework_id; all `status '1'`, `approve_status 'Approved'`): 446 CUSTOMER-SUPPORT-MANAGEMENT 340; 447 STRATEGIC-ALIGNMENT 342; 448 PSC-DISC 349; 449 PSC-DEMO 349; 450 PSC-ARCH 349; 451 PSC-PROP 349; 452 PSC-STAK 349; 453 PSC-DATA 349. **Change:** one transaction, `UPDATE competency SET status='active' (updated_at kept) WHERE sub_institute_id=6 AND id BETWEEN 446 AND 453 AND status='1'`, asserted 8 rows. **After:** 8 rows `active`, no `status '1'` left in the whole table. **Front end check:** on the live Competency Library with Status = Active, 8 of 8 are listed. **Rollback:** `UPDATE competency SET status = '1' WHERE sub_institute_id = 6 AND id IN (446,447,448,449,450,451,452,453) AND status = 'active'` (those ids only; do not use a broader filter). Still to do in code: `update()` validates `status` as an integer and could write '1' again (P1).
- Legacy assessment test 7 rows 35-38: original `options` and `correct_option` are in 17 section 5 (restore by writing them back).
- Test sessions: the live login creates a Sanctum token in `personal_access_tokens`; delete exactly the ids you created at the end (done for 6609, 6610, 6612, 6613).

## 14. End-to-end repeat (P15): what must be verified through the front end

On https://g2gv0.vercel.app/ (menu addresses are in 17 section 6b; Gujarati journey in 17b), as employee 63 and admin 28 on tenant 6: self-assessment identifies the gap; courses are enrolled by the system without a manual command and not duplicated; the plan links to the course/task and its progress updates by itself; the assessment starts only on Start, never crashes and never shows a wrong clock; verified evidence raises the level under the approved rules (not for a bare course completion); the gap closes; My Capability, Capability Progress, Employee Profiles, Capability Dashboard, Development & Career Paths, My Learning, Assignments, My Certifications, Certificates & Records, Assessment console and Rating proposals all agree; previous and current levels and the history are visible; career readiness reflects the new level where requirements exist. Manager role is excluded. Do not use scripts to bypass a missing screen and then call the workflow complete: if a screen is missing, that is a defect to build.

## 15. Current state at the moment of handover (11 Dec 2026)

- **Documents (hp_erp, `Docs/capability-intelligence/`, git shows `Docs` upper-case):** untracked `17-CAPABILITY-LOOP-TEST-2026-12-10.md`, `17b-GUJARATI-GUIDE-UPDATES-2026-12-11.md`, `DAILY-TASKS-2026-12-10.md`, `RESTART-PROMPT-2026-12-10.md`, plus the new `18-CODEX-HANDOVER.md` and `19-CODEX-RESUME-PROMPT.md` and a changed `PROGRESS.md` line. **Commit and push: see the last line of this section.**
- **Tests:** back end `php artisan test --filter=<Name>` (SQLite in memory; the cleanup command has `CapabilityFrameworksCleanupCommandTest`, the library has `CompetencyDetailsTest`; the competency feature tests live in `tests/Feature`, e.g. `CompetencyEngineCharacterizationTest`, `CompetencyRouteGateInventoryTest`). Front end: `node --import tsx --test lib/competency/<file>.test.tsx` (the package script is `npm test`); type check and lint with `node node_modules/typescript/bin/tsc --noEmit` and `node node_modules/eslint/bin/eslint.js <file>` (in g2gv0 `npx` resolves the wrong tool). Morning results on 10 Dec: 197 front-end tests (16 files), 52 competency back-end tests, 7 cleanup tests, all passing. No automated tests were added on 11 Dec.
- **Deployment:** the 10 Dec changes are live; no code was changed on 11 Dec; every defect above exists on live today.
- **DB3:** holds the records in section 6; the 8 competency statuses were repaired to `'active'` on 11 Dec (section 13).
- **Pending actions transferred to Codex:** the code half of P1 (`update()` normalisation and its test) and everything else in section 11. The document commit and push are done.

**Commit and push: DONE.** Commit `c3452da0` on `Milan-2` (pushed 11 Dec 2026) holds documents 17, 17b, 18 (first version), 19, DAILY-TASKS-2026-12-10, RESTART-PROMPT-2026-12-10 and the PROGRESS.md note. Nothing from the front end repository changed. No pull request exists for it; the owner merges.
