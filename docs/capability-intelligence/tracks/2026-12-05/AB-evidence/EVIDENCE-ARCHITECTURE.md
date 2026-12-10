# Track AB - one evidence architecture for course, assessment, certificate and task (audit and design)

Read-only audit, 7 Dec 2026. Nothing was edited, no row was written, no server or token was used. Tags on every claim: **[code]** read in source (`file:line`), **[dev]** SELECT on dev, **[live]** SELECT on live (MariaDB 10.1.48), **[grep]** a search, **[design]** my proposal. "Dev" is the `mysql` connection, "live" is 128.199.17.97. Paths are in `C:\Users\MILAN\Downloads\hp_erp` unless marked g2gv0.

## 0. In plain English

- **Today a course with no quiz certifies on lesson completion alone.** The quiz gate returns "passed" when no quiz exists [code `app/Http/Controllers/Api/LmsLearningController.php:153-155`]. That is the exact opposite of your Scenario B. Where a quiz exists, a certificate really does wait for a pass, so Scenario A is half true.
- **A certificate has two doors that do not know each other.** The learner's "Claim certificate" writes a certificate and emits nothing: no event, no evidence, no notice [code `LmsLearningController.php:2467-2525`]. The event door (`CertificateIssuer`) has never produced a certificate on either server [dev/live: 0 numbers start with `G2G-`] and would create a second, differently numbered one for the same enrolment.
- **A passed quiz moves a level by its SCORE, not by the course's level.** 90 percent or more writes level 5 [code `app/Services/Competency/AssessmentScoringService.php:44-50`, `app/Services/Lms/QuizScoringService.php:501`]. The course's own mapped level is read but not used. On live, two passes (90 and 100 percent on level-3 courses) wait as pending proposals that say 5 [live]. Auto-apply is off on every course [dev/live: 0 of 8 / 7].
- **Evidence is nearly empty.** `competency_evidence` holds 0 rows on dev and live. 131 approved tasks on live never became evidence (no delivery row exists for the projector on live, so it has never run there), and when it does, each row would name the approver, not the person who did the work [live, code `app/Services/Events/CapabilityEvidenceProjector.php:120`].
- **No task is linked to a competency.** 0 of 4,148 live tasks reach a competency [live].
- **The admin alert screen exists**: the Capability Gap Inbox, status "Needs a course", button "Create course" [code g2gv0 `components/domain/lms/gap-inbox/capability-gap-inbox.tsx:63-68,238-247`]. It alerts per competency, never per course.
- **The design in one sentence:** every fact (assessment passed, certificate issued, task verified) becomes one idempotent evidence row through one recorder; one rule class decides if and how far it may move a level (never above the course's mapped level, never above Advanced by itself, never lowering, never over a person's own judgement); the move is written by the existing `RatingWriter` and read by the existing `ProficiencyService`. Nothing in the roll-up changes.

## 1. The current flow, end to end

**1.1 A learner finishes a course (every step with its trigger)**

| # | Step | Trigger | Where |
|---|---|---|---|
| 1 | Lesson progress saved; enrolment `enrolled` to `in-progress`; assignment shows "Completed" at 100 percent | each lesson ping | `LmsLearningController.php:609-762` (715-739) [code] |
| 2 | "Finished" = lessons done plus sessions attended | computed on read | `:203-230` [code] |
| 3 | "Mark as complete" sets the enrolment to `completed` for ANY progress (a declaration) | learner button | `:1747-1796` [code] |
| 4 | `course.completed` is recorded only if all done AND the quiz gate passed | same request | `:1829-1859` [code]; live has 1 such event [live] |
| 5 | Quiz gate: no `question_paper` row = open; a row = needs a submitted, passed, fully marked attempt | claim or complete | `:144-191` [code] |
| 6 | Quiz start needs all lessons done; one open attempt; no retry after a pass; `max_attempts` | learner | `LmsQuizController.php:142-258` [code] |
| 7 | Submit: pass = percent at or above `lms_course_settings.passing_score`; no score set = passed by completing | learner | `:266-381` (325-336) [code] |
| 8 | After a pass: one pending proposal per mapped competency, rating from SCORE bands; written only if the course has `auto_apply_rating` | same request | `QuizScoringService.php:479-588`, `applyRating 618-665` [code] |
| 9 | Certificate, door 1 (Claim): lessons, sessions, quiz gate, then insert `CERT-...`, status `active`; NO event | learner button | `LmsLearningController.php:2355-2534` [code] |
| 10 | Certificate, door 2: reactor on `course.completed`; `G2G-...`, status `issued`; emits `certification.issued` | `events:react` | `app/Services/Events/CertificateIssuer.php:60-163` [code] |
| 11 | `certification.issued` goes to the evidence projector (row with no competency: the payload has none) and to a notice (in-app and e-mail templates both active) | `events:project`, `events:react` | `CertificateIssuer.php:141-146`; templates 13, 14 [code, dev/live] |
| 12 | A rating write appends history and emits `competency.rating_changed`; the responder re-derives the gap, assigns a mapped course or raises a Gap Inbox row | `events:react` | `RatingWriter.php:466-581`; `CapabilityGapResponder.php:115-218,376-497` [code] |
| 13 | Levels, gaps and every dependent view are derived on read; nothing is stored, nothing to recalculate | every page load | `ProficiencyService.php:41-106`; `EventCatalogue.php:60-67` [code] |

Steps 11 and 12 need the scheduler (`routes/console.php:109,165`). On live there is no delivery row for `certificate_issuer` or `capability_evidence_projector` [live].

**1.2 Your rules against today** (A = Scenario A, B = Scenario B, C = common, T = tasks)

| Rule | Today | Gap | file:line |
|---|---|---|---|
| A1 content alone never certifies or raises a level | False for a course with no quiz; the "Mark as complete" declaration also sets `completed` with no gate | Scenario B | `LmsLearningController.php:153-155,1777-1796` |
| A2 pass by configured criteria and retry rules | True where `passing_score` is set (live 4 of 7 settings rows); no score = pass by completing | require an explicit score for any level effect | `LmsQuizController.php:96-107,325-336` |
| A3 certificate only after the pass | True on the claim door when a paper exists; the event door checks only "enrolment is completed" | one shared issuer | `CertificateIssuer.php:172-197` |
| A4 certificate recorded as competency evidence | No (claim door silent; event door row has no competency) | new | `:141-146` |
| A5 assessment result recorded as evidence | No (attempt row plus a pending proposal only) | new | `QuizScoringService.php:536-561` |
| A6 level updated by configured rules | Partly: score bands, HR approval by default | map level and a cap | `QuizScoringService.php:501-505` |
| A7 gap and views recalculated | True on read; closing a request or assignment needs `events:react` | none for views | `ProficiencyService.php:41` |
| B1 de-duplicated, actionable alert on the existing screen, tracked | No: the Inbox raises only "no course for a competency" | new tab and table | `CapabilityGapResponder.php:199-208` |
| B2 "awaiting assessment", progress kept | No such state; the enrolment enum has no such value | two columns | `lms_course_enroll.status` enum [dev/live] |
| B3 notify learners when the assessment is published, direct link | No | new notice | none |
| C1 course to competency with a level | True: `course_competency_map.proficiency_level` | tenant 1 maps have NULL levels | `CourseCompetencyMapController.php:129-294` |
| C2 assessment to competency | Through the course; questions may cite KASBA items | keep | `QuizScoringService.php:678-714` |
| C3 never the highest level by itself | False: 90 percent = 5 | cap | `AssessmentScoringService.php:44-50` |
| C4 never a downgrade; never over a manual rating | True | keep | `RatingWriter.php:125,437-458` |
| C5 traceable, historical results kept | Partly: attempts kept; history has source, ref, course; evidence not linked | evidence ids | `RatingWriter.php:500-519` |
| C6 idempotent certificate, rating, notice | Rating yes (UNCHANGED guard); certificate no key; events yes | origin key | see 1.4 H1; `uq_event_idem` [dev/live] |
| C7 tenant isolation | Mostly; 67 papers sit on another organisation's course | same-tenant test | 1.4 H7 |
| C8 several competencies per course | True | keep | `course_competency_map` unique `(course_id, competency_id)` [dev] |
| C9 already-completed courses | Handled nowhere | dry-run back-fill | 3.1 step 7 |
| T1 task linked to competencies | No table; 0 tasks reach a competency | new link table | 1.3 |
| T2 completion creates evidence with task and employee | No (`task.completed` is DROPPED) | new | `EventCatalogue.php:508-512` |
| T3 optional manager or HR verification | Exists: PATCH `/workspace/{id}/approval`, permission `task.approve` | reuse | `routes/api.php:2255`; `WorkspaceController.php:525-660` |
| T4 verified evidence counts by a configured rule | None | new rule | none |
| T5 repeats create no duplicates | No: re-approval is unguarded and the event has no key | key per task | `WorkspaceController.php:525-660`; `TaskAuditService.php:110-117` |

**1.3 Measured (SELECT, read-only)**

| Measure | Dev | Live |
|---|---|---|
| LMS courses (not deleted, with lessons or enrolments) / active | 90 / 89 | 92 / 91 |
| Active courses with a visible paper that has questions, same organisation | 8 (org 1: 2, org 6: 6) | 6 (org 1: 2, org 6: 4) |
| Active courses with at least 1 lesson and NO valid assessment | 46 (org 1: 9, org 3: 33, org 7: 4) | 49 (org 1: 9, org 3: 35, org 6: 1, org 7: 4) |
| ...of those mapped to a competency | 10 | 10 |
| Course-competency map rows / with a level | 77 / 18 (org 1: 48 with none; org 6: 13 rows whose courses no longer exist; org 7: 8 with none) | 61 / 12 (org 1: 49 with none; org 3: 8; org 6: 4) |
| Papers (not deleted) / without questions / hidden | 87 / 1 / 0 | 85 / 1 / 0 |
| Papers whose course belongs to another organisation | 67 | 67 |
| Course settings rows / with pass score / auto-apply on / `issue_certificate`=1 | 8 / 6 / 0 / 8 | 7 / 4 / 0 / 7 |
| Quiz attempts / submitted / passed | 9 / 7 / 3 | 9 / 7 / 3 |
| Certificates | 3 (all `CERT-`) | 4 (all `CERT-`) |
| Certificates on a course with NO assessment | 1 (org 3 course 89) | 2 (course 89; org 6 course 207, 25 Nov) |
| Certificates without a passed attempt where a paper exists / duplicate (user, course) | 0 / 0 | 0 / 0 |
| Unique key on `lms_certificates.enrollment_id` | absent | absent |
| Completed enrolments / declared complete with a paper but no pass | 9 / 1 | 9 / 2 (org 6, courses 203, 204) |
| Enrolments that would be "awaiting assessment" today | 0 | 0 |
| Rating proposals | 2 approved (old source name, no competency) | 1 approved (100 percent, rating 5), 2 pending (90 and 100 percent, both propose 5 on a level-3 course) |
| `lms_quiz` ratings in `competency_kasba_rating` | 0 | 4 (one person, each from 2 or 3 to 5) |
| `competency_evidence` rows | 0 | 0 |
| `task.approved` / `task.reopened` / `course.completed` / `certification.issued` events | 0 / 0 / 0 / 0 | 131 (org 6) / 2 / 1 / 0 |
| Tasks (all rows) / completed / approved | 3,920 / 1,017 / 44 | 4,196 (4,148 not deleted) / 1,215 / 1,910 |
| Tasks with a duty (all rows) / reaching a competency through the duty map | 1,186 / 0 | 1,186 / 0 |
| Gap Inbox rows | 0 | 3 (org 6, all `course_created`) |

Reading: nobody is "awaiting assessment" yet, so the back-fill for Scenario B touches no learner today, but 46 (dev) and 49 (live) active courses would raise an alert on the first run.

**1.4 Hazards found while reading** (each needs a fix or a decision before the build)

- **H1** `CertificateIssuer.php:20-21` and migration `2026_08_11_000200` say a unique index on the enrolment exists. It does not on either host [dev SHOW CREATE TABLE, live SHOW INDEX]. It also cannot simply be added: a re-issue copies `enrollment_id` [code `LmsLearningController.php:1996`]. Use an "origin key" instead (section 2.5).
- **H2** If a `CERT-` certificate exists and `course.completed` arrives later, door 2 inserts a `G2G-` one: different number, no key collides [code `CertificateIssuer.php:95-118`; no `(user, course)` key, SHOW INDEX].
- **H3** The projector stores the approver as the person, writes no competency, and keys on the event id [code `CapabilityEvidenceProjector.php:120-126`]. In 131 of 131 live events the approver is not the assignee, and the assignee sits only in `before.task_allocated_to` [live]. First `events:project` after the scheduler is enabled would write 131 wrong rows. Fix first (build step S0).
- **H4** `lms_course_settings.issue_certificate` is stored and read by no code [grep]. `assessment.completed` has a template and a recipient and nothing emits it [grep].
- **H5** `lms_course_enroll.status = 'completed'` means "declared", not "passed" [code `:1777-1796`; live courses 203 and 204].
- **H6** `task.jobrole_task_id` is ambiguous: 114 tasks match `s_jobrole_task`, 644 match `s_user_jobrole_task` [live]; the task screens read the second [code `Competency/TaskInstructionController.php:105`]. Organisation 6's map rows use the shared key and organisation 7's the tenant key (42 and 918 rows) [dev/live].
- **H8** A legacy Blade task controller stamps `approved_by` and `approved_on` (even on a new task) and records no event [grep `app/Http/Controllers/front_desk/taskController.php:938-941,981-982`; whether that screen is still reachable was not checked]. Anything approved there would produce no evidence, and its stamp must never be read as a verification: only the approve route is the verifier.
- **H7** The quiz and certificate checks look up the paper by `(subject_id, sub_institute_id)`; 67 papers point at another organisation's course [dev/live]. A "valid assessment" must test that paper and course share the organisation.

## 2. One common evidence architecture

**2.1 The idea [design].** `ProficiencyService::rollUp` already derives a level from `competency_kasba_rating` on every read, and `RatingWriter` is the only writer of that table [grep: no other insert or update in `app`]. So the single calculation path already exists; evidence must feed it, not replace it.

```
fact: assessment passed | certificate issued | task verified | credential verified
  -> EvidenceRecorder::record()      one idempotent row in competency_evidence
  -> EvidenceRules::decide()         level or none + the reason (pure, settings in)
  -> RatingWriter::writeCompetency() only when a level is allowed (source + source_ref_id)
  -> competency.rating_changed       the existing responder, unchanged
  every screen keeps reading ProficiencyService::rollUp (unchanged)
```

**2.2 Does `competency_evidence` fit? Yes, with additive columns [design].** It has `kasba_type`, `item_id`, `competency_id`, `source_type`, `source_id`, `outcome`, `direction`, `dismissed_*`, `note`, `recorded_by` [dev/live SHOW CREATE TABLE, identical]. It has no organisation-wide uniqueness, no verification state, no course or task reference, no record of what the rule decided. It is also not `s_competency_evidence` (uploaded files) nor `competency_rating_history` (the audit of level moves) [code `CapabilityEvidenceProjector.php:32-44`]. No `weight` column is added: weights stay on `competency_kasba_item.weight` where the roll-up reads them [code `ProficiencyService.php:71`].

Draft DDL as text (MariaDB 10.1, additive, no JSON; the table is empty on live and on dev, so the unique key cannot conflict [live, dev: 0 rows]):

```
ALTER TABLE competency_evidence
  ADD COLUMN course_id bigint(20) unsigned NULL AFTER competency_id,
  ADD COLUMN task_id bigint(20) unsigned NULL AFTER course_id,
  ADD COLUMN verification varchar(12) NOT NULL DEFAULT 'system' AFTER direction,   -- system|recorded|verified|rejected|withdrawn
  ADD COLUMN verified_by bigint(20) unsigned NULL, ADD COLUMN verified_at datetime NULL,
  ADD COLUMN level_allowed tinyint(3) unsigned NULL,   -- what the rule allowed; NULL = evidence only
  ADD COLUMN rule_key varchar(40) NULL, ADD COLUMN applied_note varchar(191) NULL,
  ADD UNIQUE KEY uq_ce_fact (sub_institute_id, user_id, source_type, source_id, competency_id),
  ADD KEY idx_ce_course (sub_institute_id, course_id), ADD KEY idx_ce_task (sub_institute_id, task_id);
```
`source_type` values: `lms_assessment` (id = attempt), `lms_certificate` (id = certificate), `task` (id = task); the existing event-keyed negative rows (`task.rejected`, `task.reopened`) stay as they are. New rows always carry a competency (a fact with no mapped competency writes no evidence row; the certificate row already exists in `lms_certificates`). A NULL competency never collides in a unique key, so old rows are harmless.

**2.3 The evidence-to-level rule, smallest configurable set [design].** Stored in the existing settings store `s_competency_settings`, scope `evidence`, no `scope_id`, one row per key, read like `EngineSwitches` (never throws, missing = default) [code `EngineSwitches.php:28-107`]. Defaults cannot over-grant, and the defaults change no level anywhere on deploy: evidence rows are always written (so the history builds), only the level effect is gated by these keys.

| Key | Default | Meaning |
|---|---|---|
| `assessment_moves_level` | `proposal` | `off`, `proposal` (a pending row for HR, today's behaviour) or `automatic`. A course with `auto_apply_rating`=1 stays automatic for that course. |
| `assessment_level_basis` | `course_level` | A pass certifies exactly the level in `course_competency_map.proficiency_level`. `score_capped` = the score band, never above that level. |
| `max_auto_level` | 4 | No automatic write goes above this. Level 5 (Expert, "can teach it") always needs a person [code `AssessmentScoringService.php:45`]. |
| `assessment_needs_pass_mark` | on | No explicit `passing_score` = the pass still opens the certificate (today's rule) but moves no level. |
| `task_moves_level` | off | Verified tasks record evidence and show strength; they raise nothing until switched on. |
| `task_min_verified` | 3 | When on: this many verified, not withdrawn tasks on the competency... |
| `task_window_days` | 180 | ...within this many days. |

**Fixed rules, not configurable (they are what makes it safe):** a source with no level (map level NULL, link level NULL) writes no level; the written level is `min(source level, max_auto_level)`; never lowers (`allow_lower=false`); never replaces a `manual` rating (`ASSESSOR_SOURCES`, no `force`); a certificate alone never moves a level; a task approved by its own assignee is not verified; archived or unapproved competencies are skipped (`UsableCompetencies::hiddenIds`, `app/Support/Competency/UsableCompetencies.php:139`); a failed attempt writes no evidence (the attempt row is the history). When a rule holds a write back, the evidence row says why (`applied_note`) and, for assessments, the existing pending proposal stays for a person.

**2.4 Where the single calculation happens [design].** `ProficiencyService::rollUp`, `EngineEvidence` and `EngineRules` need NO change: `lms_quiz` is already a test source [code `EngineRules.php:63`], and `task_verified` writes the approver as `assessor_id`, so it never reads as a self-rating [code `EngineRules.php:86-98`]. What must change is who decides the level: `QuizScoringService::proposeRatings` and `applyRating` (lines 479-665) stop choosing a level from the score and ask `EvidenceRules`; `RatingWriter` is unchanged (it already carries `source`, `source_ref_id`, `course_id`). One new unit test greps that only `RatingWriter` writes `competency_kasba_rating` and only `EvidenceRules` chooses an automatic level. **Traceability for the person:** `CapabilityProgressController` already lists a competency's rating history (`:86`, via `RatingWriter::historyFor`, which returns source, source ref, course and note); it gains the evidence ids so "why is my level 3?" answers with the attempt, the certificate number or the task, and the attempt rows stay for good (nothing in this design deletes an attempt, response or evidence row).

**2.5 Other additive DDL (text, all MariaDB 10.1) [design]**

```
-- one original certificate per enrolment; re-issues leave origin_key NULL (NULLs never collide)
ALTER TABLE lms_certificates ADD COLUMN origin_key varchar(40) NULL, ADD UNIQUE KEY uq_cert_origin (origin_key);  -- 'enrol:<enrolment id>'
-- awaiting assessment + the "published" notice ledger
ALTER TABLE lms_course_enroll ADD COLUMN awaiting_assessment_since datetime NULL, ADD COLUMN assessment_ready_notified_at datetime NULL;
-- the course alert (the Gap Inbox's second grain)
CREATE TABLE lms_course_alerts (id bigint unsigned AUTO_INCREMENT PRIMARY KEY, sub_institute_id bigint unsigned NOT NULL,
  course_id bigint unsigned NOT NULL, kind varchar(24) NOT NULL DEFAULT 'missing_assessment', reason varchar(24) NOT NULL,
  status varchar(12) NOT NULL DEFAULT 'open', affected_count int unsigned NOT NULL DEFAULT 0, times_seen int unsigned NOT NULL DEFAULT 1,
  raise_count int unsigned NOT NULL DEFAULT 1, first_raised_at datetime NOT NULL, last_seen_at datetime NOT NULL,
  resolved_at datetime NULL, resolved_by bigint unsigned NULL, paper_id bigint unsigned NULL,
  dismissed_reason varchar(191) NULL, dismissed_at datetime NULL, reviewer_id bigint unsigned NULL,
  created_at timestamp NULL, updated_at timestamp NULL, deleted_at timestamp NULL,
  UNIQUE KEY uq_lca (sub_institute_id, course_id, kind), KEY idx_lca_status (sub_institute_id, status));
-- a task linked to one or more competencies
CREATE TABLE task_competency_link (id bigint unsigned AUTO_INCREMENT PRIMARY KEY, sub_institute_id bigint unsigned NOT NULL,
  task_id bigint unsigned NOT NULL, competency_id bigint unsigned NOT NULL, level tinyint unsigned NULL,
  origin varchar(12) NOT NULL DEFAULT 'manual', created_by bigint unsigned NULL, created_at timestamp NULL, deleted_at timestamp NULL,
  UNIQUE KEY uq_tcl (sub_institute_id, task_id, competency_id), KEY idx_tcl_comp (sub_institute_id, competency_id));
```
Why the certificate key is `origin_key` and not `enrollment_id` (H1). Why `reason` on the alert: `no_paper`, `no_questions`, `hidden`, `no_pass_mark`. Why a new alert table rather than `capability_course_requests`: that table is unique on `(tenant, competency_id)` with a NOT NULL competency, and a course can map several competencies [dev/live SHOW CREATE TABLE]. The new rows still appear on the same screen (section 3.2).

**"A valid assessment" [design]:** a `question_paper` row, not deleted, `sub_institute_id` equal to the course's (H7), `show_hide` = 1, at least one live question in `question_ids`, and an explicit `passing_score`. Measured: 1 paper without questions on each host, 0 hidden [dev/live]; 10 papers sit on courses with no settings row, so no pass mark.

## 3. The three sequences

Names marked NEW are to be built; the rest exist. All new services read the organisation from the resolved identity, never from the request.

**3.1 Scenario A: the course has a valid assessment**

1. Last lesson saved: `LmsLearningController::saveProgress` (existing, 609-762) calls NEW `CourseOutcomeService::evaluate(user, course)`. Content complete and assessment valid: nothing is issued; the learner sees the quiz.
2. Learner sits the quiz: `LmsQuizController::start` / `submit` (existing, retry rules unchanged: `max_attempts`, no retry after a pass). The attempt row is saved first (`:338-351`); a fail ends here (attempt kept as history; no evidence, certificate or level).
3. At `:355`, in place of `proposeRatings`, call `CourseOutcomeService::onAttemptSubmitted(attempt)`. It runs only if passed, `awaiting_review` = 0 and the content is complete, and does these in one transaction:
   a. NEW `CourseCertificateIssuer::issue()` (one door; the Claim route and `CertificateIssuer` both call it): honours `issue_certificate`, uses `CERT-`, status `active`, expiry from the course, `origin_key = 'enrol:<id>'`. A second call finds the key and returns the same certificate.
   b. NEW `EvidenceRecorder::record()` once per mapped competency for the attempt (`lms_assessment`, source id = attempt id) and once for the certificate (`lms_certificate`, id = certificate id, `level_allowed` NULL).
   c. NEW `EvidenceRules::decide()`; if a level is allowed, `RatingWriter::writeCompetency` with source `lms_quiz`, `source_ref_id` = attempt id, `course_id`, `allow_lower=false`, per-item levels from cited questions kept (`perItemRatings`, `:678-714`) but capped. Otherwise the existing pending proposal remains for HR.
   d. Enrolment `completed` with end date, assignment `Completed`, awaiting marker cleared.
4. After the transaction: record `course.completed` (key `course.completed:<enrolment>`, existing consumer `AchievementAwarder`), `assessment.completed` (key `assessment.completed:<tenant>:<attempt>`, template 3 exists, nothing emits it today) and, from step 3a, `certification.issued` (existing key `certification.issued:<tenant>:<certificate>`). `CertificateIssuer` becomes a thin caller of the same issuer, so a late event cannot create a second certificate (H2).
5. The gap and every dependent view update on the next read. The responder (`events:react`) closes the Gap Inbox request and the assignment; nothing waits on it for correctness.
6. Idempotency keys: certificate `origin_key`; evidence `uq_ce_fact`; rating `RatingWriter::decide` returns UNCHANGED for an equal level; events `uq_event_idem (tenant, key)` [dev/live].
7. Already-completed courses (C9): a report-only command lists every passed attempt with no evidence row, what the rule would write and the 2 pending live proposals that say 5; `--apply` writes evidence rows only (never levels, never certificates) and is idempotent.

**3.2 Scenario B: the course has no valid assessment**

1. Triggers, all calling NEW `CourseAssessmentGate::sync(tenant, course)`: course activated (`LmsCourseController` store, update, `bulk` activate at `:1130-1134`), any assessment change (`LmsAssessmentController` store, update, destroy, storeQuestion, updateQuestion, destroyQuestion, generateQuestions), a learner finishing the content, and a daily sweep `lms:sync-course-assessments` (dry-run by default; the scheduler is a safety net, not a dependency).
2. An alert is raised when the course is active, has at least one lesson (shell courses with none are skipped: 5 (dev) and 3 (live) completed enrolments sit on empty courses in orgs 19-21 [dev/live]) and has no valid assessment. One row per `(organisation, course, kind)`; later calls only bump `last_seen_at`, `times_seen` and `affected_count` (the pattern of `raiseOrUpdateRequest`, `CapabilityGapResponder.php:376-497`).
3. Notice only on a real transition (created, reopened): NEW event `lms.assessment_missing` (entity `lms_course_alert`, key `lms.assessment_missing:<tenant>:<alert>:<raise_count>`) to the existing admin recipients (`RecipientResolver::capabilityAdmins`, `:340`, at most 5 people), in-app template only, `action_path` = the Inbox tab. First run: raise silently and send ONE digest per organisation, not 49 notices.
4. **The screen: the Capability Gap Inbox** (g2gv0 `components/domain/lms/gap-inbox/capability-gap-inbox.tsx`, route `/module/lms/training-and-records/capability-gap-inbox`, menu `lib/gtg-navigation.ts:79`). Add a fourth tab to `TABS` (`:77-81`): "Needs an assessment", beside "Needs a course". Row: course, reason, learners waiting, days open, status. Buttons: **Create assessment** (opens the Course Builder at `?course_id=ID&step=3`; the builder already reads `course_id` and has step 3 "Assessments and Quizzes", `create-course-page.tsx:107-115,802`, the `step` parameter is new), **Link an existing assessment** (re-points a paper, `LmsAssessmentController::update`), **Dismiss** with a reason (existing dialog). Reading endpoint: extend `CapabilityCourseRequestController::index` with `kind=assessment` (profile admin or hr, organisation from the token, as today).
5. Learners who finished the content: `CourseAssessmentGate::syncLearner` sets `awaiting_assessment_since` (the date they finished); progress rows are untouched; no certificate, evidence or level; no repeating (`lessonGate` stays satisfied, `LmsQuizController.php:468`).
6. The admin creates, links and publishes (paper visible, at least one question, pass mark): the next `sync` finds a valid assessment, sets the alert `resolved` (`resolved_at`, `resolved_by`, `paper_id`) and emits `lms.assessment_ready` once per waiting enrolment (key `lms.assessment_ready:<tenant>:<enrolment>`, `assessment_ready_notified_at` as the ledger, 200 per batch). Template in-app only; `action_path` `/module/lms/my-learning?course_id={course_id}` (the same deep link as template 18; `learning-delivery-workspace.tsx:1060-1085`).
7. The learner takes the assessment; from there it is Scenario A step 2. A pass issues the certificate, then evidence and level.
8. Edits later: removing the last question or hiding the paper reopens the alert (`raise_count` + 1, one new notice); an alert is never deleted.

**3.3 Tasks (T1)**

1. Link: `task_competency_link` rows. NEW endpoints on the task form (several competencies, optional level 1-4). At task create or update, if the task has a duty, copy the duty's competencies from `jobrole_task_competency_map` (origin `duty`, tenant key) so a later map edit never rewrites history. Today 0 tasks reach a competency (1.3).
2. Completion: `TaskStatusWriter::moveTo(... COMPLETED)` (existing, `:61`) calls NEW `TaskEvidenceRecorder` (after commit, inside try/catch like `completeCourse`): one row per linked competency, `source_type` `task`, `source_id` = task id, `user_id` = `task_allocated_to`, `task_id`, `verification` `recorded`. A task with no link writes nothing. Level: none yet.
3. Verification: the existing approve route (PATCH `/workspace/{id}/approval`, `task.approve`) already emits `task.approved` (`TaskAuditService.php:111`). NEW: the same request, after its update (`WorkspaceController.php:622-654`), calls `TaskEvidenceRecorder::verify()`: row `verified` with `verified_by` = approver and `verified_at`. If the approver is the assignee the row stays `recorded`, `applied_note` = "approved by the person themselves". A task approval chain (`TaskExecutionApprovalWorkflow`) counts only when its final decision is reached, as the route already behaves.
4. Withdrawal: `task.reopened` (`TaskStatusWriter.php:152`) or a rejection sets `verification = withdrawn` on the positive row; the existing negative rows stay.
5. Rule: `EvidenceRules::forTask` counts `verified` rows for the person and competency inside `task_window_days`. With `task_moves_level` off (default) it only records. With it on and the count at or above `task_min_verified`: level = the highest link level among them, at most `max_auto_level`, written by `RatingWriter` with source `task_verified`, `assessor_id` = the latest verifier, `allow_lower=false`.
6. Idempotency: `uq_ce_fact` on `(organisation, user, 'task', task id, competency)`; a second approval or replay updates the same row. `task.approved` carries no key today; add `task:<id>:approved:<approve_on>` to the event so a re-approval cannot repeat the notice [design].
7. Replay and history: the projector is fixed (S0): person = `before.task_allocated_to`, task id as source, skips unlinked tasks. The 131 live events then project to 0 rows until links exist. A replay never writes a rating (`ReplayMode` guard, as every reactor).

**3.4 Events and notices** (every new event also needs an `EventCatalogue::SHIPPED` entry with a named consumer, or the G-EVT-01 test fails; `EventCatalogue.php:69`)

| Event | New? | To | Template (channel) | Idempotency key |
|---|---|---|---|---|
| `lms.assessment_missing` | new | HR and admin, at most 5 (`RecipientResolver::capabilityAdmins`, cap at `:53,323`) | new, in-app only | `lms.assessment_missing:<tenant>:<alert>:<raise_count>` |
| `lms.assessment_ready` | new | the waiting learner | new, in-app only | `lms.assessment_ready:<tenant>:<enrolment>` |
| `course.completed` | exists | achievement badge | none | `course.completed:<enrolment>` (`LmsLearningController.php:1857`) |
| `certification.issued` | exists | the learner | 13 in-app; 14 e-mail is ACTIVE (R2) | `certification.issued:<tenant>:<certificate>` (`CertificateIssuer.php:150`) |
| `assessment.completed` | exists, never emitted | the learner | 3 in-app; 4 e-mail is ACTIVE (R2) | `assessment.completed:<tenant>:<attempt>` |
| `competency.rating_changed` | exists | gap responder | none | once per competency per write (`RatingWriter.php:557-581`) |
| `task.approved` | exists | evidence | none | add `task:<id>:approved:<approve_on>` (T5) |

**3.5 Class map.** Extend: `LmsQuizController::submit`, `QuizScoringService::proposeRatings` and `applyRating`, `LmsLearningController` (`saveProgress`, `completeCourse`, `issueCertificate`, course payload), `CertificateIssuer` (becomes a caller of the shared issuer), `CapabilityEvidenceProjector` (S0), `CapabilityCourseRequestController::index` (`kind=assessment`), `LmsAssessmentController` and `LmsCourseController` (gate hooks), `RecipientResolver`, `NotificationDispatcher::NOTIFIES`, `EventCatalogue`, `TaskStatusWriter::moveTo`, `WorkspaceController::approve`, `TaskAuditService`, `CapabilityProgressController`, and in g2gv0 the Gap Inbox, the course builder, the learning workspace and their services. New: `EvidenceRules`, `EvidenceRecorder`, `EvidenceSettings`, `CourseAssessmentGate`, `CourseOutcomeService`, `CourseCertificateIssuer`, `TaskEvidenceRecorder`, commands `lms:sync-course-assessments` and `evidence:backfill` (both dry-run by default), one draft migration, two template rows. Unchanged: `RatingWriter`, `ProficiencyService`, `EngineRules`, `EngineEvidence`, `CapabilityGapResponder`.

## 4. "Awaiting assessment": where it lives and how the learner sees it

- **Stored** in the two new columns on `lms_course_enroll` (2.5), not as a new `status` value. The enum is `in-progress`, `completed`, `enrolled`, `pending` [dev SHOW CREATE TABLE] and the code lists statuses by name: `LmsQuizController.php:162` and `LmsLearningController.php:1764` accept only three of them, so a new value would lock a learner out of the quiz the day it is published. The marker is a cache plus a notice ledger; the truth is recomputed from lessons, sessions, the paper and the attempts.
- **Learner view:** `GET /lms/learning/courses/{id}` and the `completeCourse` response gain `awaiting_assessment` and `awaiting_since`; the existing `certificate_blocked_reason` (`:1894`) carries the sentence "You have finished the lessons on 3 Dec. The assessment for this course is not ready yet; we will tell you when it is. Your progress is saved." The "Claim certificate" button (g2gv0 `learning-delivery-workspace.tsx:1211-1226`) is hidden while awaiting; My Learning shows the badge "Awaiting assessment".
- **Direct link:** `/module/lms/my-learning?course_id={course_id}`, which opens the course and its quiz panel (`course-quiz-panel.tsx`) [code].
- **Reports:** `completed` enrolments include declared completions (9 on each host [dev/live]); a later step should count "passed" separately. Not part of this build.

## 5. Risks, regression tests, build order, owner questions

**Risks**
- **R1** First-run flood: 49 alerts (live). Mitigation: silent first run, one digest, skip courses with no lessons.
- **R2** `certification.issued` (template 14) and `assessment.completed` (template 4) have an ACTIVE e-mail template [dev/live], so `events:react` would e-mail on first run. Coordinate with the e-mail safety valve (Track AC) or add the new notices in-app only; do not reuse the e-mail rows.
- **R3** Changing `issueCertificate` touches every learner's Claim button: ship it behind the same default behaviour for courses that have a valid assessment, and keep the route.
- **R4** A paper with no pass mark today passes by completing; the new "valid assessment" turns 11 papers into `no_pass_mark` alerts (10 plus 1 [dev/live]). Acceptable but visible; the alert reason says so.
- **R5** The scheduler decides when `events:project` and `events:react` run (`routes/console.php:109,165`); everything the learner or admin must see in the same request is done synchronously, so a stopped scheduler never blocks a certificate or a level.
- **R6** Cross-organisation papers (H7) and the two task id spaces (H6): every join carries the organisation on both sides; new tests assert it.
- **R7** Writing `competency_evidence` from the projector on a live backlog: S0 must land before the scheduler is turned on.

**Regression tests that must exist** (one small file per behaviour; each saves-then-reads back)
1. No assessment: finishing all lessons issues no certificate, no evidence, no level; the learner is awaiting; one alert; a second sync keeps one alert and sends no second notice.
2. Publish: the alert resolves; each waiting learner is notified once; a rerun notifies nobody; a learner who finished later is not notified for earlier edits.
3. Pass: exactly one certificate, one evidence row per mapped competency, level = `min(map level, max_auto_level)`; resubmit, claim, replay and a late `course.completed` change nothing (no second certificate, same number).
4. 100 percent on a level-3 course writes 3, not 5 (the live pending proposals as fixtures); a level-2 course after a level-4 rating changes nothing and records why.
5. A `manual` rating is not replaced; the pending proposal stays.
6. Fail, then pass inside `max_attempts`: no evidence on the fail, certificate on the pass; `awaiting_review` > 0 issues nothing.
7. Course with three competencies: each at its own level; one held back does not block the others.
8. Tenant isolation: another organisation's paper is not a valid assessment; its alert, evidence and endpoints return 404 for another organisation's ids and 403 for the wrong role.
9. Already-completed enrolments: the dry-run writes nothing; `--apply` twice writes once; no certificate and no level is ever created by it.
10. Tasks: linked and completed = `recorded`, counts nothing; approved by another person = `verified`; approved by the assignee = not verified; re-approval = one row; reopened = `withdrawn`; unlinked task = nothing; rule off = no level; rule on with 3 tasks = `min(link level, 4)`; never lowers.
11. Projector: the person is the assignee, never the approver (the 131-event case as fixture).
12. One path: only `RatingWriter` writes ratings; only `EvidenceRules` chooses an automatic level; claim door and event door give the same single certificate.

**Build order** (small steps; each is safe alone because every new rule defaults to today's behaviour or to "off")

| Step | What | Files touched |
|---|---|---|
| S0 | Fix the projector before any scheduler run: person, task id key, skip unlinked | `app/Services/Events/CapabilityEvidenceProjector.php`, 1 test |
| S1 | Draft migration (2.2, 2.5), run by the lead on dev; certificate `origin_key` back-filled for the 4 live rows | draft folder only; `database/migrations` by the lead |
| S2 | `EvidenceRules`, `EvidenceRecorder`, `EvidenceSettings` (pure, unit-tested with fixed settings) | `app/Services/Competency/Evidence*.php` |
| S3 | `CourseAssessmentGate`, `CourseOutcomeService`, `CourseCertificateIssuer` | `app/Services/Lms/*.php` |
| S4 | Re-point the Claim route and `CertificateIssuer`; honour `issue_certificate`; awaiting fields in the course payload | `LmsLearningController.php`, `CertificateIssuer.php` |
| S5 | Re-point the quiz result to `CourseOutcomeService`; level from `EvidenceRules` | `LmsQuizController.php`, `QuizScoringService.php` |
| S6 | Scenario B back end: gate hooks in the two LMS controllers, alerts, events, in-app templates, sweep command | `LmsAssessmentController.php`, `LmsCourseController.php`, `CapabilityCourseRequestController.php`, `EventCatalogue.php`, `NotificationDispatcher.php`, `RecipientResolver.php`, new command; routes by the lead |
| S7 | Front end: Inbox tab, builder `step` parameter, learner banner and badge | g2gv0 `gap-inbox/*`, `create-course-page.tsx`, `learning-delivery-workspace.tsx`, `services/lms/capability-gap.ts`, `services/lms/learning.ts`, hooks, tests |
| S8 | Tasks: link table endpoints, task-form picker, `TaskEvidenceRecorder` hooks in `TaskStatusWriter` and `WorkspaceController::approve`, evidence strength on My capability | Task Management controllers and UI, `CapabilityProgressController.php` |
| S9 | Back-fill dry-run for completed courses and the 131 events; report to the owner | new command |

**Questions only the owner can answer (with my recommendation)**
1. **Should a passed assessment move the level by itself, or wait for HR?** Recommendation: automatic, at the course's mapped level, capped at Advanced, never lowering, never over a manual rating. Start the pilot organisation (6) on `automatic` after the S9 dry-run; leave others on `proposal`.
2. **May an assessment or a task ever raise someone to level 5 (Expert)?** Recommendation: no; level 5 stays a manager or HR rating. The two live proposals that say 5 on level-3 courses stay pending for HR to decide.
3. **The 46 / 49 active courses with lessons and no assessment (35 of them in organisation 3):** alert them all? Recommendation: yes, silently on the first run with one digest per organisation, and leave the 2 existing live certificates without an assessment (course 89, course 207) valid and untouched.
4. **A paper with no pass mark:** Recommendation: it is not a valid assessment; the course shows the reason `no_pass_mark` and the admin sets a score (60 percent is the Intermediate band today).
5. **Should verified tasks ever raise a level?** Recommendation: not yet; keep `task_moves_level` off, show "3 verified tasks" as strength, and confirm that the existing task approver (manager or HR with `task.approve`) is an acceptable verifier. If you switch it on: 3 verified tasks within 180 days, level at most the link level and never above 4.
