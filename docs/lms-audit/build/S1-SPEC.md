# S1 spec: one completion door (owner decisions D2, D3, D7)

Read first: `S0-CONTRACT.md` (rules 1-10 apply here too), `06-OWNER-DECISIONS-AND-BUILD-PLAN.md`, `Docs/lms-audit/DB-RULES` equivalent `Docs/agentic-crm/DB-RULES.md` (additive migrations, MariaDB 10.1 safe: no JSON columns, literal `SHOW COLUMNS ... LIKE 'x'` or `Schema::hasColumn`, raw DDL for mysql/mariadb and Blueprint for sqlite, unique timestamp-named files sorted AFTER `2026_12_28_110000`, guarded and repeatable, `down()` removes only what `up()` added), and register ids LMS-003, 004, 021, 024, 035, 036, 040, 045, 054, and the per-screen rows for My Learning (assessment gate, sequential lessons, quiz) and the completion paths.

## The rule in one sentence
A learner's state for a course (not started / in progress / awaiting an assessment / completed) is **computed by one service from lessons, counted sessions and the assessment, and is written to the enrolment and the assignment only by that service** (or by an audited admin override). Nothing else sets `completed`.

## What to build

1. **`CourseCompletion::figures()` fix (LMS-024).** `content_done` counts only progress rows whose `content_id` is a live lesson of THAT course (join `content_master`, `deleted_at IS NULL`, `subject_id = course`), `done` can never exceed `total`. A lesson deleted after a learner did it stops counting; a lesson added later raises the total. Sessions: counted only when the course setting below is on.

2. **Setting (D2).** `lms_course_settings.sessions_count tinyint(1) NOT NULL DEFAULT 1` (additive migration). 1 = today's behaviour (sessions the learner is registered on count toward completion), 0 = sessions never count. Expose it in the settings read/write of `LmsCourseController` (`settingsRules`, the save and the show payload) under the key `sessions_count` (boolean in the API). The front end toggle is built by another track; you only deliver the field and tests.

3. **`App\Services\Lms\CourseLifecycle::syncLearner(int $tenant, int $userId, int $courseId): array`** is the one door. It recomputes the figures and then:
   - **not complete:** if the enrolment is `enrolled` and `done > 0` set `in-progress`; update `lms_assignments.progress` and `status` ('Not Started' / 'In Progress'); never write `Completed`.
   - **complete and the course has a VALID assessment** (`CourseAssessmentGate::assess()['valid']`): the learner is awaiting the assessment exactly as today (keep `awaiting_assessment_since`); completion is written when the quiz is passed, by the existing outcome path (`CourseOutcomeService`), which now also writes the history row and `completed_at`.
   - **complete and NO valid assessment (lessons-only course, D3):** enrolment `completed`, new column `lms_course_enroll.completed_at` set (do NOT overwrite `end_date`, it is the deadline: LMS-054), assignment `Completed` / 100, one history row, and an event. **No certificate and no competency evidence, no rating proposal.** The admin's "Needs an assessment" alert (Capability Gap Inbox) keeps working exactly as today.
   - Idempotent and safe to call from anywhere. Returns the state and the figures.
   Call it from: lesson progress save, session attendance / register / cancel (LMS-045), certificate claim, `completeCourse`, the enrolment admin override, and after a lesson is added or deleted for the learners of that course only if cheap (otherwise leave it lazy: the next read or save recomputes).

4. **The second door (`POST /lms/learning/courses/{id}/complete`, LMS-003, B#50).** It no longer forces completion. It calls `syncLearner` for the caller and returns the state; at 0 of N lessons nothing changes. Keep the route and response keys the front end may read.

5. **Event for lessons-only completion.** Add a NEW event type (for example `course.lessons_completed`) to `EventCatalogue`, emitted once per enrolment (idempotency key like the existing one). Reactors that mint certificates, award competency evidence or propose ratings must NOT handle it. `AchievementAwarder` MAY handle it (a badge for finishing a course is not competency evidence); decide after reading it and explain in the report. Read `CertificateIssuer`, `AchievementAwarder`, `CapabilityEvidenceProjector`, `CourseOutcomeService`, `CourseCertificateIssuer` first and prove with a test that a lessons-only completion creates no `lms_certificates` row, no competency evidence row and no rating proposal.

6. **History table (append-only).** `lms_course_completion_history` (id, sub_institute_id, user_id, course_id, course_version INT NULL, completed_at DATETIME, source VARCHAR(20) in lessons_only | assessment | override, certificate_id BIGINT UNSIGNED NULL, created_at). Additive migration; no foreign keys; index (sub_institute_id, user_id, course_id). Written by the sync, the outcome path and the admin override. Session S2 will use it.

7. **Assignments derive (D7, LMS-035, 036).** In the Assignments list/stats/enrolments responses `status` shows `Overdue` computed on read when `due_date < today` and the learner is not completed (do not rewrite stored rows for that). Stored status changes only via the sync or the audited admin override that S0 already built. Do not break response shapes.

8. **Alerts follow edits (LMS-040 family).** After an AI publish (`AiCourseController` publish) and after a chapter or lesson is created, updated or deleted (`LmsLearningController` storeChapter / storeContent / destroy*), call `CourseAlerts::syncQuietly` for that course so the admin sees "Needs an assessment" at once (see how `LmsCourseController` calls it).

## Tests (PHPUnit, in-memory sqlite, red first, mutation proof, neighbours)
New `tests/Feature/LmsCompletionLifecycleTest.php` (and a small unit test file for the figures if it reads better). Must cover: figures ignore deleted lessons and cap at total; lessons-only course completes at 100% with `completed_at`, history row, event, no certificate / evidence / rating; a course with a valid assessment does NOT complete on 100% (awaiting) and completes on a pass; sessions setting 1 vs 0; `completeCourse` at 0 of N changes nothing; assignment mirrors the enrolment; overdue computed on read; idempotent second call; tenant isolation. Run the existing tests that match `Course|Lms|Completion|Outcome|Assessment|Certificate|Alert|Event` and report any NEW failure (known pre-existing failures: `LmsProductLearningTest` needs a `../g2gf` checkout that is not here; `LmsAssignmentSecurityTest`/`LmsSessionSecurityTest` belong to S0 tracks).

## Files you own
`app/Services/Lms/CourseCompletion.php`, `CourseOutcomeService.php`, `CourseLifecycle.php` (new), `CourseAlerts.php` call sites, `app/Http/Controllers/Api/LmsLearningController.php` (progress, complete, chapter/content methods, certificate claim; NOT the discussion or course-tree methods that S0 changed), `app/Http/Controllers/Api/LmsQuizController.php` (only if needed), `app/Http/Controllers/Api/AiCourseController.php` (publish only), `app/Http/Controllers/Api/LmsCourseController.php` (settings read/write only), `app/Http/Controllers/Api/LmsSessionController.php` (call the sync after attendance/register/cancel), `app/Services/Events/EventCatalogue.php` and the reactors you must teach, new migrations, new tests. Not `routes/api.php` (tell me), not `assignmentController` except the overdue mapping.

## Report
`Docs/lms-audit/build/S1-report.md` as in the S0 contract, plus the migration file names and the exact DDL.
