# S1 report: one completion door (D2, D3, D7)

Nothing committed, pushed or migrated. No route change needed. No agents started. Database touched: sqlite in tests only. T2's report existed before I touched `LmsLearningController` / `LmsSessionController` (I re-read both first; T2's changes are intact). Nothing is waiting on T2.

## Per register id (before / after)

| Id | Before | After |
|---|---|---|
| LMS-024 | `done` = every `completed` progress row, whatever lesson it named; deleted lessons stayed "done", bar read 700%, a new lesson hid behind a deleted one | `done` = distinct LIVE lessons of THIS course, never above `total` (`CourseCompletion::lessonFigures`); the course list and the quiz gate use the same rule |
| LMS-003 / 021 | "Mark as complete" forced `completed` + overwrote `end_date` at any lesson count | calls `CourseLifecycle::syncLearner` and returns the state; 0 of N changes nothing; `marked_complete` true only if really complete; every old key kept, plus `state` |
| LMS-035 / 036 | assignment `Completed` at 100% even when a quiz was still owed; Overdue rarely stored | the sync is the only writer (Not Started / In Progress / Completed); a valid assessment keeps it `In Progress` at 100; Overdue is computed on read in list, stats and enrolments (due today is not overdue; pending/rejected are not due); `stored_status` added |
| LMS-004 | one event path | lessons-only: one `course.lessons_completed`; assessment: one `course.completed`; audit rows for overrides |
| LMS-045 | register / cancel / attendance left enrolment, assignment and gate stale; event insert outside try/catch = 500 | all three call the sync; event insert wrapped |
| LMS-054 | completion overwrote the deadline | new `completed_at`; `end_date` untouched by the new door |
| LMS-040 family | alert only at the daily sweep | AI publish, storeChapter/storeContent, destroyChapter/destroyContent call `syncQuietly` |
| D2 | no switch | `lms_course_settings.sessions_count` (default 1), validated, saved, read as boolean; absent key never resets it |

## What was built
- `CourseLifecycle` (new, 358 lines): `syncLearner(tenant, user, course, ?actor)`, `syncLearnerQuietly`, `recordOverride`, `appendHistory`, `stampCompletedAt`. Lessons-only at 100%: enrolment `completed` by a conditional UPDATE (race safe), `completed_at`, assignment `Completed`/100, one history row, one event; the awaiting marker and the "Needs an assessment" alert keep working. A certificate holder (courses 89, 207) is left alone.
- Event `course.lessons_completed` (EventCatalogue L195): consumers `AuditLogProjector` and `AchievementAwarder` only. I let the badge reactor take it (a badge moves no level, writes no evidence, proposes no rating); `CertificateIssuer` and `CapabilityEvidenceProjector` do not.
- `CourseOutcomeService`: stamps `completed_at` once and appends one `assessment` history row (deduplicated); `certify()` and the stale-paper branch go through the door. `completeCourse` settles an earned course through `certify()` (once, idempotent).
- Files: `CourseCompletion.php` (all), `CourseLifecycle.php`, `CourseOutcomeService.php` (L25, 80, 167, 271-273), `LmsLearningController.php` (courses L292; saveProgress L606-750; completeCourse L1726; alert hooks L1051/1111/1204/1424/1525), `LmsSessionController.php` (L691, 762, 877-897, 1006), `LmsCourseController.php` (L187, 254, 328), `AiCourseController.php` L1186, `LmsQuizController.php` L512, `assignmentController.php` (L78-92, 189, 221, 879), `AchievementAwarder.php` L51, `EventCatalogue.php`.

## Migrations (sorted after `2027_01_10_094100`; guarded, repeatable, down removes only what up added; run NEVER on mysql/live by me)
- `2027_01_10_095000_add_sessions_count_to_lms_course_settings.php`: `alter table lms_course_settings add sessions_count tinyint(1) not null default '1'`
- `2027_01_10_095100_add_completed_at_to_lms_course_enroll.php`: `alter table lms_course_enroll add completed_at datetime null`
- `2027_01_10_095200_create_lms_course_completion_history_table.php`: `create table lms_course_completion_history (id bigint unsigned not null auto_increment primary key, sub_institute_id bigint unsigned not null, user_id bigint unsigned not null, course_id bigint unsigned not null, course_version int null, completed_at datetime not null, source varchar(20) not null, certificate_id bigint unsigned null, created_at datetime null) default character set utf8mb4 collate 'utf8mb4_unicode_ci'; alter table ... add index idx_lcch_user_course (sub_institute_id, user_id, course_id)`

The code checks each column or table before using it, so the back end can deploy first. Up, guarded second up and down (twice) are tested on sqlite.

## Evidence
- New tests (60): `LmsCompletionFiguresTest` 7, `LmsCompletionLifecycleTest` 31, `LmsCompletionAuthoringHooksTest` 10, `LmsAssignmentOverdueOnReadTest` 7, `LmsCompletionMigrationsTest` 5. GREEN: `OK (7 / 31 / 10 / 7 / 5 tests)`.
- RED against the unfixed `CourseCompletion` (HEAD copy swapped in, then restored byte-identical): `Tests: 7, Assertions: 19, Errors: 1, Failures: 5`.
- MUTATION: 54 mutations, one guard undone at a time, each restored by string swap and checked byte-identical, no marker left. Every one went red (1 to 12 tests). Two were first NOT caught (conditional-UPDATE race guard; course-tenant check on a NULL-tenant enrolment); I added a test for each and both now go red. Script: scratchpad `s1-mutation-proof.php`, results `s1-mutation-proof-output.txt`.
- NEIGHBOURS (`--filter 'Course|Lms|Completion|Outcome|Assessment|Certificate|Alert|Event|Assignment|Session|Quiz|Enrol|Achievement|Overdue'`): `Tests: 1044, Errors: 1, Failures: 3`, identical to the pre-change baseline: `LmsProductLearningTest` x2 (no `../g2gf`), `GtmEventsTest`, `ProductDrivenDiscoveryTest`. T2's and the other S0 tests pass.

## Changed an existing assertion (confirm)
`CourseOutcomeServiceTest` L376 said "no event at all" for a lessons-only claim. D3 requires one event, so it now says: no event other than one `course.lessons_completed`.

## For you to apply (not my files)
`LmsCourseEnrollController` override call-sites, so an admin override leaves `completed_at` and a history row (helper tested):
- `store`, inside `if ($privileged && $objcourse->status === 'completed')` after the audit: `app(\App\Services\Lms\CourseLifecycle::class)->recordOverride((int) $subInstituteId, (int) $subjectId, (int) $request->course_id, null, (int) $objcourse->id);`
- `update`, after its `LmsAudit::record(...)`: `if ($request->status === 'completed') { app(\App\Services\Lms\CourseLifecycle::class)->recordOverride((int) $subInstituteId, (int) $request->user_id, (int) $request->course_id, $from, (int) $courseEnroll->id); }`

## Not done, and decisions
1. Lessons added or deleted do not re-sync learners (lazy: the next progress save, claim or "Mark complete"). No backfill of learners already at 100% on lessons-only courses (D4 repair is separate).
2. `updateChapter` / `updateContent` do not sync the alert (they change no lesson count).
3. An assignment overridden to `Completed` alone is reverted to the derived state at the learner's next action; to keep a completion, override the enrolment.
4. A pass that came before the last session was attended still waits for Claim / "Mark complete" (as today).
5. Badge "courses this month" reads `end_date` (also in `SkillDevelopmentController`), so a lessons-only completion may not count; use `COALESCE(completed_at, end_date)` in both. Not testable on sqlite (`DATE_FORMAT`).
6. Front end: toggle for `sessions_count`; the Enrolments tab badge shows `Overdue` as "inactive"; `reason` for T2's status calls.
7. S2: re-opening must null `completed_at`; a second `course.lessons_completed` for the same enrolment hits the idempotency key and is silently dropped.
8. Not verified: MariaDB 10.1 (DDL printed from Laravel's MySQL grammar, not executed); `events:react` actually delivering to the badge reactor (cron, LMS-031).
