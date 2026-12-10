# Track EV-A - HANDOFF (C1 / T1 common evidence path, back end S0-S5)

7 Dec 2026. Tags: [unit] test run here, [src] read in source, [select] SELECT on dev (q.php), [unrun] written, not run (contract). Nothing committed; no server, token, HTTP or database write.

## STATUS
DONE for S0, S1 (drafts), S2, S3, S4, S5. 176 tests green (mine + neighbours) [unit]. Both CHECK scripts written, not run. Two failures in the neighbourhood are not mine (see TESTS). Back end only: no g2gv0 file.

## DECISIONS I MADE (overrule any)
1. Setting key `evidence_mode` (off | proposal | automatic; default proposal), scope `evidence` in `s_competency_settings`; a course with `auto_apply_rating`=1 is automatic for that course unless the organisation says `off`.
2. Cap 4 is in code (`EvidenceSettings::HARD_CAP`): a stored 5 reads as 4; an assessment or a task never writes level 5. The two live proposals that say 5 stay pending and untouched; the rule writes its own level beside them.
3. Evidence and level are written AT THE PASS (as the proposal always was, whatever the sessions); the certificate, `course.completed` and the completed enrolment follow when lessons AND sessions are done (at the pass, or later through the Claim button).
4. NOT a valid assessment: no paper, no live question, hidden, pass mark NULL or 0, or only another organisation's paper. While invalid `LmsQuizController::show` says `can_start=false` and `start` answers 422 with the awaiting sentence, so nobody can pass "by completing" and then hit "already passed" once it is fixed.
5. The completion arithmetic is now ONE class (`CourseCompletion`); the controller's private methods delegate.
6. A learner who holds a certificate (any door) is returned it untouched and never marked awaiting (courses 89 and 207 on live).
7. Per-item levels from cited questions are kept, capped by the decided level. Everything new degrades quietly before the migration runs (old behaviour, no evidence, no marker).

## FILES
Changed: `app/Services/Events/CapabilityEvidenceProjector.php` (S0), `CertificateIssuer.php` (calls the one door; no more `G2G-` numbers), `app/Services/Lms/QuizScoringService.php`, `app/Http/Controllers/Api/LmsLearningController.php` (claim, completeCourse, course payload, quizGate, saveProgress; the dead `resolveCourseSkillId` moved into the issuer), `LmsQuizController.php` (submit, show, start; null-safe settings).
New: `app/Services/Competency/EvidenceSchema, EvidenceSettings, EvidenceRules, EvidenceRecorder`; `app/Services/Lms/CourseCompletion, CourseAssessmentGate, CourseCertificateIssuer, CourseOutcomeService`; five drafts in `EV-A-core/migration-draft/`; tests below; `tests/Support/BuildsEvidenceWorld.php`; `_evidence/2026-12-07/ev-a/` (run log, `orig-before/` = the five changed files as they were, oracle .sql / .php, happy-path .php, dev oracle output).
Untouched: RatingWriter, ProficiencyService, EngineRules, EngineEvidence, routes, bootstrap, config, every `Docs/capability-intelligence/*.md`.

## TESTS (`bash D:/g2g-wpa1-work/phpunit-lock.sh <files>`; details in `_evidence/.../ev-a-run-log.txt`)
- `EvidenceProjectorTest` (7) S0 incl. the 131-event live shape = 0 rows. Failing first `Tests: 7, Assertions: 1, Errors: 7`; breakage (person = approver) 2 failures.
- `EvidenceMigrationDraftTest` (4), `EvidenceRulesTest` (11), `EvidenceRecorderTest` (10), `CourseAssessmentGateTest` (8): each with a named breakage, 1 failure, restored. For these four the classes were written with their tests, not before: honest note.
- `CourseOutcomeServiceTest` (15): audit tests 1, 3, 4 (live proposals as fixtures), 5, 6, 7, 8, 12 (late event door). Failing first: 14 of 14 errored; then the old event door minted a second `G2G-` certificate. 3 breakages, restored.
- `CourseOutcomeControllersTest` (11): REAL `LmsQuizController` / `LmsLearningController`, real Sanctum tokens. Failing first against the old controllers `Tests: 11, Assertions: 27, Errors: 4, Failures: 6` (claim on a course with no quiz certified: 201 not 422).
- `EvidenceOnePathTest` (3): audit test 12 as a source scan (only RatingWriter writes ratings; only EvidenceRules picks the level; one certificate door; no `G2G-`). Breakage: a second rating writer fails it.
- The brief's grep list (lms, quiz, certif, evidence, enrol; 304 tests) ran too: 3 failures, none in my area and none touching a file I changed: `LmsProductLearningTest` x2 (needs `../g2gf`, absent here), `Unit/SnippetEvidenceTest` (a source scan of a GTM Signals file). Also `Unit/Gtm/GtmEventsTest` (unregistered gtm.* event names) in the wider neighbour run.
- Every cmp after a breakage: identical (9 of 9).

## CHECK FOR THE LEAD (write, do not run; `_evidence/2026-12-07/ev-a/`)
1. `php Docs/capability-intelligence/_evidence/2026-12-07/ev-a/ev_assessment_oracle.php mysql` then `... live`: SELECT only (each statement checked as one SELECT, named connection only). Classifies every active course with lessons like the gate and compares with the audit: dev 46 (org 1 = 9, org 3 = 33, org 7 = 4), live 49 (org 1 = 9, org 3 = 35, org 6 = 1, org 7 = 4), 67 papers on another organisation's course, 1 / 2 certificates on a no-assessment course, 0 learners awaiting; prints `no_pass_mark` and the first-run alert count apart. The same four statements run through q.php on DEV today [select]: 46 = 46, 67 = 67, 1 = 1, 0 = 0, and `no_pass_mark` 2 (org 1). Live not run.
2. `php Docs/capability-intelligence/_evidence/2026-12-07/ev-a/ev_happy_path.php --run` (DEV only, refuses live; without `--run` it only pre-flights). One throwaway learner + token + 3 throwaway courses through the real controllers: A pass -> ONE `CERT-` certificate, ONE assessment evidence row (level 3), 3 on every item, never 5, same calls again = no count moves; B level-5 course -> 4; C no assessment -> 422 "not ready yet", awaiting marker, nothing issued. `finally` deletes by id and prints `LEDGER delete <table>: n` lines, then `LEDGER COMPLETE` or `LEFTOVER`. Needs the five migrations on dev first (it checks and stops).

## MIGRATION DRAFT (`EV-A-core/migration-draft/`, names 091500-091900, none in `database/migrations`)
`091500_extend_competency_evidence` (8 columns + `uq_ce_fact` + 2 keys; refuses to add the key over duplicate facts) - `091600_add_origin_key_to_lms_certificates` (`origin_key` + UNIQUE + the idempotent back-fill of originals only) - `091700_add_awaiting_columns_to_lms_course_enroll` (2 datetimes + key) - `091800_create_lms_course_alerts_table` (for the next track) - `091900_create_task_competency_link_table` (read by the projector). Guarded, repeatable, no JSON, information_schema, utf8mb4_unicode_ci. [unit] twice on the old shape on sqlite; the MariaDB 10.1 side is [unrun].

## OWNER NOTE
A course now certifies only after a real, passed assessment; a course with lessons and no assessment no longer hands out a certificate for opening files: the learner is told "the assessment is not ready yet, your progress is saved". A pass moves the level to the level the course teaches (never above Advanced, never down, never over a manager's rating) once the organisation switches that on; until then HR still gets a pending suggestion, now capped. Example: 100% on a level-3 course used to propose Expert; it now says level 3. Certificates already issued stay valid.

## DOC ROWS
PROGRESS: C1/T1 S0-S5 back end done, drafts 091500-091900 waiting for dev. 07-TEST-LOG: EV-A 176 tests green; failing-first and 9 breakages in `ev-a-run-log.txt`; dev oracle 46 = 46.

## REQUESTS (nothing needed in `routes/*`, `bootstrap`, `config`)
1. ORDER: S0 (projector) must be deployed before the scheduler is switched on (131 live approvals would otherwise be credited to the approver). With the drafts not run the projector still writes nothing for tasks (correct: none is linked).
2. R2 of the audit: the Claim button now emits `certification.issued` and a pass emits `assessment.completed`; templates 14 and 4 have an ACTIVE e-mail channel. The SCH e-mail valve (`NOTIFY_EMAIL_MODE`, default off) must be in place before `events:react` is scheduled.
3. For EV-B, the response fields (all optional for an older front end): course payload `awaiting_assessment`, `awaiting_since`, `certificate_blocked_reason`; `saveProgress` `awaiting_assessment`; `completeCourse` `awaiting_assessment`, `awaiting_since`; claim 422 `data.awaiting_assessment` + the sentence; quiz `show` with no valid paper `has_quiz:false, assessment_valid:false, assessment_reason`; with an invalid paper `can_start:false`, `locked_reason`; submit `certificate_available` (true only when a certificate exists), `course_completed`, `awaiting_assessment`, `certificate_pending_reason` (`sessions_outstanding`). The player must stop offering "Claim" while `awaiting_assessment`.
4. For the S6 track: `CourseAssessmentGate::assess($tenant, $course)` returns `{valid, reason, paper_id, pass_mark, questions}` with reasons `no_course|no_paper|no_questions|hidden|no_pass_mark|other_organisation`; `syncLearner`, `awaitingSince`, `lessonCount` are there; the marker is cleared on a pass and KEPT when the assessment turns valid (it is the list of people to tell; `assessment_ready_notified_at` is the ledger). Alert rows (`lms_course_alerts`) and every notice are theirs.
5. Task side (EV-C): `EvidenceRules::forTask`, `EvidenceRecorder::record/withdraw` and the `task_*` settings are ready; `TaskEvidenceRecorder` and the link endpoints are not built.

## OPEN QUESTIONS (owner)
1. Pass mark 0 or none on 2 org-1 courses with a paper (dev) and similar on live: they will raise `no_pass_mark` alerts. Is 60 percent (the Intermediate band) the number to suggest?
2. When `evidence_mode` goes to `automatic` for the pilot organisation (6): after the S9 dry run, as the audit proposed?
