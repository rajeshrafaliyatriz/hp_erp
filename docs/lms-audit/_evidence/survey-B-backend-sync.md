# Survey B: LMS back end, routes, data model, synchronisation (agent-reported 2026-12-09)

**Tag for every line below: `read in source` by a read-only Explore agent (lines marked "inferred" are inferences), NOT yet re-derived by Phase 0. Treat as leads.** Working tree: `routes/api.php` has two uncommitted lines (not LMS).

## 0. Headlines
- **Two LMS stacks share the name.** `routes/lms.php` = school-ERP LMS (syllabus, chapter/topic, lesson plans, question papers, MBTI, flashcards), session/CSRF web, legacy tables, `bootstrap/app.php:14-15` wraps it `['web','auth','session','menu']`; the `menu` middleware builds the sidebar and enforces no per-route right. The corporate LMS (courses, enrolment, quiz, certificates, sessions, simulations) is `routes/api.php:1328-1718` under `/api`.
- No LMS-specific `subject:` middleware; `subject:` tiers appear only on `/competency/*`. `/api/lms/*` auth is mostly inside controllers (`ResolvesLmsIdentity`, `guardLmsProfile`) plus `anyaccess:` on a few routes.
- `routes.txt` is a captured `ReflectionException` (loindicatorController, 2026-09-02), not a route dump. Do not use.
- Sync is by shared service classes, the `g2g_event` store, DB triggers and scheduled sweeps. No Eloquent observers or LMS jobs. `ai.php` has no LMS course routes.
- Not surveyed by agent B: `g2gv0/services/lms` (covered by survey A).

## 1. Route areas (api.php line ranges; guard T = token only, A = in-controller admin/hr)
- Catalog `1485-1486,1624,1630-1635`: `lms/courses` index/kpis/filters/show (T); store/update `anyaccess:admin+hr,/module/lms/administration/course-builder@view`; destroy/bulk `anyaccess:admin+hr`. Enrolment CRUD `1328-1330,1716-1718` (`LmsCourseEnrollController`, T).
- Course builder `1666-1674` chapters/content/upload (T + A); AI course `1709-1715` (`AiCourseController`); course-competency map `747-749` (`profile:admin,hr` on writes).
- Assignment `1337-1351` (`lms\assignment\assignmentController`; store needs `anyaccess:admin+hr,/module/lms/training-and-records/assignments@add`; review/bulkReview A); audience `1494,1622-1623`; gap-driven `competency/learning-assignments` `927-931` (`subject:people_managers`).
- Player `1646-1689` (`LmsLearningController`, T); quiz `1658-1661` (`LmsQuizController`, T).
- Assessments `1409-1442` (`LmsAssessmentController`; writes A; admin list includes `super`, `principal`, `teacher`).
- Certificates `1675-1684` (verify routes public; list `scope=all`, download-any, reissue need A).
- Reports `1426-1428` (`LmsReportController`, A). Governance `1368-1400` (`LmsGovernanceController`, `LmsPartnerController`). Sessions `1697-1706` (`LmsSessionController`). Simulations `1450-1483` (`anyaccess` + `throttle:simulation-assets`). Capability gap `758-768` (`profile:admin,hr`).
- Corporate "dashboard" = KPI endpoints (`lms/courses/kpis`, `lmsAssignment/stats`, `lms/sessions/stats`, `lms/governance/kpis`); the legacy `lmsdashboard` routes are in `lms.php:96-97`.

## 2. Data model (migrations/models, not the live schema)
Course = legacy `sub_std_map` (`standard_id` = department id validated against `hrms_departments`, `LmsCourseController.php:780-784`; `subject_id` polymorphic). Main tables: `chapter_master`, `content_master` (subject_id = course), `lms_course_settings` (course_id UNIQUE), `lms_course_prerequisites`, `course_jobrole_map`, `course_competency_map`, `question_paper`, `lms_course_enroll` (no unique on user+course; no SoftDeletes trait, `deleted_at` hand-written), `lms_assignments`, `lms_content_progress` (UNIQUE user+content), `lms_quiz_attempt`/`_response`, `lms_certificates` (UNIQUE number, code, origin_key), `lms_virtual_classroom`, `lms_session_registrations`, `lms_course_alerts`, `lms_course_competency_effectiveness`, `lms_user_achievement`, `lms_trainers`, `lms_vendors`, `lms_integrations`, `ai_course_outlines`, `g2g_simulation*`, `capability_course_requests*`, `g2g_event` (UNIQUE tenant+idempotency_key). Caveats: `lms_course_enroll` only created by a guarded no-op migration (live uses ENUM('in-progress','completed','enrolled','pending'), new DBs VARCHAR(20)); migration files dated `2027_01_10_*` exist (later than today); base `tblmenumaster_g2g` has no CREATE migration.

## 3. Synchronisation: mechanisms
- Shared services: `CourseCompletion::figures` (`:70-98`, recomputed on every read), `EnrolmentWriter` (only writer of enrolments), `CourseOutcomeService`, `CourseCertificateIssuer`, `CourseAssessmentGate`.
- `EventRecorder::record` is the only writer of `g2g_event` (`:34-76`); `events:project` every 5 min, `events:react` every 10 min (`console.php:115,178`); `console.php:142-145` warns the scheduler may be inert without an OS cron.
- MySQL triggers write `g2g_graph_outbox` for `lms_assignments`, `lms_course_enroll`, `lms_session_registrations`, `lms_virtual_classroom`, `course_competency_map`, `sub_std_map` (`2026_12_04_000000...:541-620`); `g2g:graph-drain` every minute.
- Sweeps: `learning:scan-due-assignments` daily 07:30; `certifications:scan-expiry` updates `s_competency_certifications`, NOT `lms_certificates`; `lms:sync-course-assessments` has no schedule entry.
- Denormalised values: `lms_assignments.progress/status`, `lms_course_enroll.status/end_date/awaiting_assessment_since`, effectiveness aggregates, alert counters. No `Cache::` in LMS code.

## 4. What each write action actually writes
| Action | Writes |
|---|---|
| Allocate `POST lmsAssignment` (`assignmentController.php:301-311`) | `lms_assignments` + `lms_course_enroll` in one transaction; no event/notification |
| Allocate via audience (`LmsCourseController.php:1434-1480`) | `lms_assignments`, `lms_course_enroll`, `course_jobrole_map`; no event |
| Allocate via `lmsAssignment/import` (`:998`) | `lms_assignments` ONLY, no enrolment, so learner may not see it in My Learning (inferred from `EnrolmentWriter.php:12-18`) |
| Allocate via `competency/learning-assignments` (`LearningAssignmentController.php:263-268`) | `lms_assignments` + event `learning_assignment.changed` when `competency_id` set; no `ensureEnrolment` (grep) |
| `lmsAssignment/bulkReview` (`:674-684`) | flips `approval_status` only (no enrol/revoke, unlike `review()` `:604-627`); `reviewed_by` from request body |
| `POST/PUT /enroll` (`LmsCourseEnrollController.php:453-488,560`) | `lms_course_enroll` only; PUT can set `completed` with no lessons, certificate or event |
| Save progress (`saveProgress` `:610-715`) | upsert `lms_content_progress`; enrolment enrolled -> in-progress; `lms_assignments.progress/status`; last lesson sets `awaiting_assessment_since`; no event/notification/aggregate |
| Mark complete (`:1731-1750` / `:1783-1825`) | enrolment completed + assignment Completed; `course.completed` emitted only if lessons, sessions and quiz all pass -> `CertificateIssuer`, `AchievementAwarder` |
| Submit quiz (`LmsQuizController.php:371-391`, `CourseOutcomeService.php`) | attempt row; on pass: rating proposals, competency evidence, certificate (if lessons+sessions done), enrolment completed, assignment Completed (progress untouched); events `assessment.completed`, `course.completed`, `certification.issued`; effectiveness recorded on every submit |
| Edit course (`LmsCourseController.php:1008-1012`) | `sub_std_map`, settings, prerequisites, alerts; touches no enrolment/assignment/progress/certificate |
| Edit chapter/lesson (`:1077-1500`) | `chapter_master` / `content_master` only; no recompute, no alert sync |
| Activate/deactivate (bulk) | `sub_std_map.status` + alert sync; no event |
| Delete course (`:1062-1067,1138-1142`) | soft-deletes `sub_std_map`; enrolments, assignments, progress, certificates remain |
| AI publish (`AiCourseController.php:1145-1178`) | course, chapters, lessons, scope maps, outline link; no alert sync, no event |
| Session register/attendance (`LmsSessionController.php:592-603,758,775`) | `lms_session_registrations`; attendance emits `training_attendance.changed`; completion recomputed on read |
| Simulation progress | `g2g_simulation_progress` only |
No separate completion/history table: the enrolment row and `g2g_event` are the record. `course.completed` is not a notifying event (`NotificationDispatcher::NOTIFIES` `:56-95`).

## 5. Versioning and edit-after-allocation (read in source)
No course versioning, snapshot or draft state (`sub_std_map.status` is 0/1; `LmsCourseController.php:1087-1091` says so). Edits are in place. Added lessons raise the denominator on next read; deleted lessons still count as done (`content_done` has no join to `content_master`, `CourseCompletion.php:76-81`; inferred: done can exceed total). Completed enrolments are never reopened. Deactivating a course does not hide it from enrolled learners (My Learning has no `s.status` filter `LmsLearningController.php:227-236`; catalogue does). Quiz paper = newest non-deleted paper for the course (`CourseAssessmentGate.php:44-52`); an attempt on a no-longer-valid paper certifies nothing. Certificate snapshots title/name/description/tags/`expires_at` at issue. Only simulations are truly versioned.

## 6. Menu rows and rights
No migration creates `tblmenumaster_g2g` or the base LMS rows (live data only; inferred). Migrations add rows by `access_link` (ids differ between connections): `2026_12_03_090100` (Simulation Learning), `2026_08_26_140000` + `2026_09_05_100600` (My Assessment), `2026_09_30_110000..110300` (My Certifications), `2026_10_14_100400` (Gap Inbox), `2026_09_05_100500` (report rows 125/151/152/153), `2026_09_05_100700`, `2026_11_22_100300`. Artisan: `simulations:grant`, `CapabilityAlignSidebarRightsCommand`, `CapabilityGrantHrRightsCommand`. `MenuRight::can`: individual deny > group deny > individual allow > group allow > default deny.
Checks by layer: web LMS routes = authentication only; `/api/lms/*` = `ResolvesLmsIdentity` maps admin -> administrator, hr -> hr_manager/hr_executive, manager -> hr_manager/reporting_manager (identity from token, never body); `super`, `principal`, `teacher` are in `ADMIN_PROFILES` but absent from `LMS_ALIASES` so match nothing (inferred); `anyaccess` passes on role alias or `<access_link>@view|add|edit|delete`; `subject:people_managers` = administrator, hr_manager, hr_executive, reporting_manager, department_head (tenant-wide) on `competency/learning-assignments`; `capgate:/module/lms/assessments@...` on assessment cycles; `menuright` exists but no LMS route uses it.
By role: Employee = token only (own data); Manager = no LMS role gate, assigning needs admin/hr or the `assignments@add` right; **Trainer is not a role** (`lms_trainers` is a data entity; the `teacher` alias is non-functional); Admin/HR pass `admin+hr`.

## 7. Unfinished routes
16 of 98 `[Class::class,'method']` targets in `lms.php` point at methods that do not exist (checked by script; expect BadMethodCallException, inferred): `ONetOnlineDataController` 10 methods (`:65-76`), `lomasterController::ajax_ChapterwiseLOmaster` (`:94`), `locategoryController::ajax_SubjectwiseLoCategory` (`:122`), `loindicatorController::ajax_LoMasterwiseLoIndicator` (`:124`), `lmsDashboardController::teacherIndex` (`:97`), `examWiseProgressReportController::ajax_LMS_SubjectWiseExam` (`:208`), `contentController::setBookSession` (`:325`). Empty scaffold controllers with routes: `assignmentSubmissionController`, `annotateAssignmentController` (`:201,203`), `studentReportController`, `examWiseProgressReportController` (`:205,207`), `palController` (`:140`), `lomasterController`, `loindicatorController`, `locategoryController`, `lmsDoubtController`, `lmsDoubtConversationController`, `skillLibraryController1`, `ONetOnlineDataController`. `LmsCourseEnrollController::show()` empty (`:499-502`), no route to it. `lms_integrations` holds config only ("tokenless by design", `config/platform_services.php:648-650,699-705`); nothing connects to a provider (inferred). No TODO / "not implemented" strings in `app/Http/Controllers/lms/**` or `Api/Lms*`.

## 8. Tests
LMS feature tests: `CourseAlert{Endpoints,Hooks,Service,SweepCommand}Test`, `CourseAssessmentGateTest`, `CourseCertificateRegisterTest`, `CourseOutcomeControllersTest`, `CourseOutcomeServiceTest`, `LmsProductLearningTest`, `LmsSimulation{Adversary,Api,Assets,Upload,V2}Test`, `tests/Unit/LmsSimulationGlbInspectorTest.php`; helpers `BuildsCourseAlertWorld`, `BuildsEvidenceWorld`, `SimulationTestWorld`. **Zero test files** for `/learning/progress`, `lmsAssignment`, `EnrolmentWriter`, audience assignment, `LearningAssigner`, `AchievementAwarder`, `/api/lms/courses`, `/api/lms/sessions`, `/lms/ai`. `phpunit.xml`: suites Unit + Feature only, sqlite `:memory:`, array cache/session/mail, `QUEUE_CONNECTION=sync`, memory 3G. `TEST_INFRA.md` is a tenant-15 reconciliation doc (names `run_tenant15_proofs.py` and `test:tenant15-reconciliation`, neither exists); nothing LMS-specific.
