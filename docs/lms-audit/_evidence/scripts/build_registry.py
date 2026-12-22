"""Builds Docs/lms-audit/01-FINDINGS-REGISTER.md and .csv from the FINDINGS list below.
Edit FINDINGS (append, never renumber), then run:  python -I Docs/lms-audit/_evidence/scripts/build_registry.py
Tags: verified = observed today (DB read-only, route list, script output); read in source; inferred; unverified.
Priority: P0 breaks security or the learning lifecycle, P1 high, P2 medium, P3 low.
"""
import csv, pathlib

HERE = pathlib.Path(__file__).resolve().parent
ROOT = HERE.parent.parent  # Docs/lms-audit

FIELDS = ["id", "category", "module_submodule", "screen", "component", "current_behaviour", "issue", "expected",
          "frontend_status", "backend_status", "dependent_screens", "improvement", "priority", "tag", "evidence"]


def F(id, category, module, screen, comp, current, issue, expected, fe, be, deps, fix, prio, tag, ev):
    return dict(zip(FIELDS, [id, category, module, screen, comp, current, issue, expected, fe, be, deps, fix, prio, tag, ev]))


FINDINGS = [
    # ---------------- verified in Phase 0 (database read-only on both hosts, 9 Dec 2026) ----------------
    F("LMS-001", "Workflow Gap", "LMS / Learning", "Learning Catalog, My Learning", "Course publish",
      "A course with status 1 is listed and enrolable even with no lesson.",
      "44 of 94 active courses (dev) and 40 of 95 (live) have zero lessons.",
      "A course cannot be published, enrolled or allocated until it has at least one lesson, or it is shown as 'Draft / no content'.",
      "Listed as normal", "No publish gate (status is a 0/1 flag)", "Catalog, My Learning, Assignments, Reports, Dashboard",
      "Publish gate (>= 1 lesson), a Draft state, an admin filter 'no content', hide empty courses from learners", "P1", "verified",
      "db-mysql.json and db-live.json -> invariants.active_courses_with_zero_lessons"),
    F("LMS-002", "Workflow Gap", "LMS / Learning", "Learning Dashboard, My Learning, Assignments", "Allocation to start funnel",
      "Learners are enrolled in bulk and then nothing happens.",
      "1,480 of 1,496 enrolments (dev) and 1,510 of 1,523 (live) are still 'enrolled'; lesson-progress rows 22 / 14; completed 9 / 9; certificates 3 / 4; quiz attempts 9 / 9.",
      "Allocated -> reminded -> started -> progressing is visible to the learner, the manager and the admin, with a 'not started' view and reminders.",
      "Shows enrolled courses", "Allocation writes rows; no reminder or not-started tracking found", "Dashboard, Assignments, Reports, manager team view (missing)",
      "A 'not started / overdue' tracking view, allocation notification, reminder sweep, manager visibility", "P1", "verified",
      "db-*.json -> enroll_by_status, counts"),
    F("LMS-003", "Synchronization Issue", "LMS / Learning", "My Learning, Certifications & Records", "Course completion",
      "A completed enrolment can exist with no lesson-progress row.",
      "5 of 9 completed enrolments (dev) and 3 of 9 (live) have no progress row at all. Cause in source: PUT /enroll/{id} can set 'completed' with no lesson, certificate or event check (survey B).",
      "Completion follows lessons and quiz; a manual override is admin-only and audited.",
      "Exposed: Dashboard My Learning row menu has 'Mark as completed' and 'Move to in progress' (course-widgets.tsx L153-157, L214-223; found by per-screen audit A, which corrected my first reading)", "PUT /enroll/{id} accepts status 'completed'", "Dashboard, History, Certificates, Reports",
      "Remove or gate the PUT path; derive completion from CourseCompletion only", "P1", "verified (counts); cause verified by probe (LMS-038)",
      "db-*.json -> invariants.completed_enrolment_without_any_progress_row; probes/EnrolmentOwnershipProbeTest.php"),
    F("LMS-004", "Synchronization Issue", "LMS / Training & Records", "Dashboard (Achievements), Certifications & Records, Competency", "course.completed event and achievements",
      "Completion does not reliably produce the event that feeds certificates, achievements and competency evidence.",
      "course.completed events: 0 (dev) / 1 (live) against 9 completed enrolments each; lms_user_achievement has 0 rows while 4 achievements exist.",
      "Every completion path emits exactly one event; reactors run; achievements are awarded.",
      "Achievements widget exists", "Event emitted only from the lessons+quiz path (read in source)", "Dashboard, Certificates, Competency evidence, Reports",
      "Single completion door; backfill plan for past completions (owner decision)", "P1", "verified (counts) + read in source (cause)",
      "db-*.json -> invariants.completion_events_vs_completed_enrolments, counts.lms_user_achievement; AUDIT-LMS F-75"),
    F("LMS-005", "Synchronization Issue", "LMS / data integrity", "Catalog, Competency map, My Learning", "Orphans and duplicates",
      "Related rows are left behind or duplicated.",
      "21 competency-map rows point at deleted courses on dev (0 on live); 8 (dev) / 4 (live) progress rows point at deleted lessons; 1 enrolment on a deleted course on both; 3 duplicate (user, course) enrolments on both; 1 session with no course.",
      "Deleting a course or lesson is blocked or cascades with an audit row; (user, course) is unique.",
      "No warning shown", "No unique key on lms_course_enroll; soft-delete does not cascade", "Catalog, Competency, Reports",
      "Unique index (additive migration after owner go), cascade/guard on delete, a read-only integrity command", "P2", "verified",
      "db-*.json -> invariants"),
    F("LMS-006", "Navigation Issue", "LMS / Administration", "Sidebar (Administration, Course Builder, Administration & Governance)", "Menu rights for Employee profiles",
      "Employee profiles that hold the LMS also hold view rights on the admin menus.",
      "8 of the 10 Employee profiles with LMS rights hold Administration (76), Course Builder (84) and Administration & Governance (85) on both hosts. What the learner sees on opening them is not yet observed.",
      "An employee sees only learner entries; admin entries are for admin / HR roles.",
      "Screens gate with isHrAdmin in code (read in source)", "Controllers use guardLmsProfile (read in source)", "Sidebar, Course Builder, Governance",
      "Rights cleanup by migration with a before-image; leaf-only checks (memory traps)", "P1", "verified (rows) + inferred (effect)",
      "db-*.json -> rights_by_profile_name for menus 76, 84, 85"),
    F("LMS-007", "Navigation Issue", "LMS / all", "Sidebar", "Manager and trainer access",
      "Manager roles have no LMS entry in the sidebar, and there is no Trainer role.",
      "reporting_manager, department_head, executive, auditor and recruiter profiles hold no LMS menu right on either host. Trainers exist only as data (lms_trainers, 1 row); the 'teacher' alias matches nothing (read in source).",
      "Managers can see their team's allocations and progress; trainers can run their sessions; each role sees a sidebar that fits its job (requirement 2.1.1).",
      "No manager or team-learning screen exists", "subject:people_managers covers some competency routes only", "Assignments, Sessions & Calendar, Dashboard",
      "Define the 4 audiences (Employee, Manager, Trainer, LMS admin), a team-learning view, rights by migration", "P1", "verified (rows) + read in source",
      "db-*.json -> rights_by_profile_name, profiles_by_role_key; survey-B section 6"),
    F("LMS-008", "Navigation Issue", "LMS / sidebar", "Sidebar", "Order, names, hidden rows",
      "The tree has an order tie, four hidden legacy rows and look-alike names.",
      "Capability Gap Inbox (475) and Certifications & Records (83) both have sort_order 3; hidden rows 77 'Assesment library' (typo), 78, 79, 327 remain with visible children; 'My Assessment' (301, competency component) vs 'Assessments' (155) vs hidden 'Assessment List'; Simulation Learning and Assessments sit at the same level as Learning; LMS reports live under Reports (125); page_type values mix blade / page / empty / NULL.",
      "One clear tree ordered by the learning workflow, one name per concept, role-fit visibility.",
      "Sidebar renders DB rows as is", "Rows seeded by several migrations by access_link", "Sidebar, content map, rights",
      "Proposed tree at the owner gate; implement as migration + sidebar-code folds (never hide an anchor row)", "P2", "verified",
      "db-live.json -> menu_lms_rows; survey-A section 2"),
    F("LMS-009", "Feature Gap", "LMS / Administration", "Course Builder (steps 4-5)", "Course rules",
      "The rules the builder collects apply to few courses.",
      "lms_course_settings has 8 (dev) / 7 (live) rows for 94 / 95 courses; prerequisites 0; alerts 0; integrations 0; vendors 0. AUDIT-LMS F-72 (0 rows) is partly closed, not solved.",
      "Rules are visible per course and enforced; admin sees which courses have rules.",
      "Builder collects settings", "Eligibility check reads settings (read in source)", "Catalog, My Learning, Assignments",
      "Show rule status in the course list; decide defaults at the gate", "P2", "verified",
      "db-*.json -> counts, invariants.settings_rows_vs_courses"),
    F("LMS-010", "Navigation Issue", "LMS / rights", "Sidebar (Capability Gap Inbox, Assessments)", "Rights drift between hosts",
      "Dev and live give different roles the same menu.",
      "On dev, 8 Employee profiles hold Capability Gap Inbox (475) and Assessments (155); on live 0 do. Five migrations exist only on dev (graph outbox tables and CDC triggers on LMS tables, eb_crossref_sync_state, an enterprise-brain menu, g2g_partners drop dated 2026_12_28).",
      "Hosts differ only where a change is deliberately not yet deployed; the sidebar test host mirrors live.",
      "n/a", "n/a", "Sidebar",
      "Align by migration after owner go; keep a drift list in 00-PROGRESS", "P3", "verified",
      "db-diff.txt; db-mysql.json vs db-live.json rights_by_profile_name"),
    F("LMS-011", "Feature Gap", "LMS / analytics", "Sidebar design, Reports", "Usage telemetry",
      "Screen-level LMS usage cannot be measured.",
      "tbl_user_journey_logs holds 9,734 page visits by 30 users, last row 2026-11-03; only 5 LMS menu ids appear (4, 74, 77, 80, 182); My Learning, Assignments, Sessions, Certificates, Course Builder have no visit rows; the row count is identical on both hosts (10,579).",
      "Menu-visit logging covers every screen so ordering can use measured use.",
      "Logging exists for some pages", "Table exists", "Sidebar design, Reports",
      "Add menu-visit logging as a precondition for usage-ranked ordering; until then use task-flow order and a tree test", "P2", "verified",
      "db-usage-lms.json, db-usage-lms-by-menu.json"),
    F("LMS-012", "Backend Gap", "LMS / legacy school stack", "Legacy lms/* web screens", "Dangling routes",
      "Old school-LMS URLs point at controller methods that do not exist.",
      "90 routes in the lms/* web stack (188 project-wide) call a missing controller method; none under api/*. Worst: ONetOnlineDataController 10, lmsDashboardController 7, courseController 6.",
      "No route without a handler.",
      "The new front end does not call them", "Methods missing (script-verified)", "Legacy Blade screens only",
      "Remove or implement; owner decision whether the school LMS is still in use", "P3", "verified",
      "dangling-routes.json, dangling-routes-lms.json, scripts/dangling_routes.php"),
    F("LMS-013", "Frontend Gap", "LMS / API", "Enrol, Certificate verify", "Unused routes",
      "Two back-end routes have no caller.",
      "GET /enroll (the front end uses /enrolled_courses) and the public alias GET /verify/certificate/{code} (the front end uses /lms/learning/certificates/verify/{code}).",
      "One route per purpose.", "No caller", "Present", "-", "Remove or document", "P3", "verified",
      "diff-be-only.json + grep of g2gv0 (11 of 12 first candidates have callers in other service files)"),
    # ---------------- read in source (surveys A and B); to be re-verified in Phase 1 ----------------
    F("LMS-020", "Dead Component", "LMS / Learning", "My Learning", "Authoring sheets",
      "Add / edit / delete chapter and lesson controls cannot be opened.",
      "const canAuthor = false (learning-delivery-workspace.tsx:1093); sheets are mounted; saveChapter, saveContent, removeChapter, removeContent and course-authoring.tsx are unreachable.",
      "Either removed or reachable; authoring lives in Course Builder.", "Dead code", "Routes exist", "Course Builder", "Delete the dead code or restore on purpose", "P3", "read in source",
      "survey-A section 4 item 1"),
    F("LMS-021", "Dead Component", "LMS / Learning", "My Learning", "Course-level completion control",
      "The lesson has a 'Mark as complete' button; the course has no completion control and the course-level API is unused.",
      "learning-delivery-workspace.tsx L1369 renders 'Mark as complete / Completed' for the current LESSON only. markCourseComplete / markingComplete are returned by useMyLearning (L467, L767-768) but not destructured at L1033, and lmsLearningService.completeCourse (POST /lms/learning/courses/{id}/complete) has no UI caller. Finishing the last lesson only records the learner as awaiting an assessment (see LMS-040); the enrolment becomes completed only when a certificate is claimed.",
      "Completion is automatic and visible, or one explicit control exists; the unused route is removed or wired.", "Lesson button only", "POST complete exists, unused", "Certificates, Dashboard, Assignments",
      "Resolve with decision D3, then wire or delete markCourseComplete / completeCourse", "P2", "read in source (browser check pending)",
      "learning-delivery-workspace.tsx L1033, L1369; use-my-learning.ts L465-475; survey-A section 4 item 2 (corrected after reading L1369)"),
    F("LMS-022", "Frontend Gap", "LMS / several", "Course Builder, AI course, Simulation, Assignments", "Back-end capability without UI",
      "Some API methods are never used by a screen.",
      "aiCourseService.getOutlines (60 / 62 saved outlines cannot be reopened), questionBank, simulationService.versions, single assignment review (chat only), createCourse (hook only).",
      "Each capability is reachable or removed.", "No caller", "Routes exist", "AI course sheet, Course Builder",
      "Add 'Saved outlines', question-bank picker, version history; or retire the routes", "P2", "read in source + verified (60 / 62 outline rows)",
      "survey-A section 4 item 3; db-*.json counts.ai_course_outlines"),
    F("LMS-023", "Synchronization Issue", "LMS / Training & Records", "Assignments", "Allocation paths",
      "Four ways to allocate write different rows.",
      "POST lmsAssignment = assignment + enrolment; audience = assignment + enrolment + jobrole map; CSV import = assignment only; competency/learning-assignments = assignment + event, no enrolment; bulkReview flips approval only (reviewed_by from request body). No allocation notifies the learner.",
      "One allocation service: assignment + enrolment + event + notification, whichever door is used.",
      "Four entry points", "Inconsistent writes", "My Learning, Dashboard, Reports, Gap Inbox",
      "Route all four through EnrolmentWriter/LearningAssigner; test each", "P1", "read in source (assignmentController store L295-310, review L615, bulkReview L641-690, import L818-1010 read in full; probe pending; today 0 assignments lack an enrolment)",
      "assignmentController.php; db-*.json invariants.assignment_without_enrolment = 0"),
    F("LMS-024", "Synchronization Issue", "LMS / Administration", "Course Builder, Catalog, My Learning", "Edit, deactivate, delete after allocation",
      "No course versioning; edits and deletes ripple unpredictably.",
      "Deleting a course leaves enrolments, assignments, progress and certificates (1 row exists); deactivating does not hide it from enrolled learners; deleted lessons still count as done; added lessons change the denominator for in-flight learners.",
      "A written rule: what an in-flight learner sees, what happens to completed records (requirement 2.1.4 example 4).",
      "In-place edit", "No version or draft state (LmsCourseController.php:1087-1091)", "My Learning, Reports, Certificates, Competency",
      "Owner decision at the gate; then version snapshot or freeze rule", "P1", "verified (exact logic read in CourseCompletion::figures L70-98 + rows: 1 enrolment on a deleted course, 4 live / 8 dev progress rows on deleted lessons)",
      "CourseCompletion.php figures(): content_done counts lms_content_progress with no join to content_master and isComplete uses done >= total, so a learner who completed A, B, C, after A is deleted and D added, shows 3 of 3 and is complete without doing D; survey-B section 5"),
    F("LMS-025", "Dead Component", "LMS / Administration", "Administration & Governance -> Integrations", "Provider connections",
      "Integrations are a list of records; nothing connects.",
      "Hardcoded PROVIDERS, a toggle that flips a string, no connect or OAuth; 'Connected' KPI counts rows; table has 0 rows. Per owner decision no external platform is built now.",
      "Honest wording ('records only') or removal until a provider is commissioned.", "Looks like a connector", "No outbound client", "Governance KPIs",
      "Relabel or hide; no build", "P2", "read in source + verified (0 rows)",
      "survey-A section 4 item 6; db-*.json counts.lms_integrations"),
    F("LMS-026", "UI/UX Issue", "LMS / several", "Quiz panel, Catalog, Assignments, Audience, Reports, My Learning, Sessions", "Silent failures",
      "Errors become empty states with no message.",
      "About 20 catch sites (course-quiz-panel L113/186; learning-catalog L195; learning-assignments L112/123; course-audience-panel L82/108; use-my-learning L233-253; use-sessions L118/240; lms-reports L431; use-lms-dashboard L297).",
      "A visible error with retry.", "Silent", "-", "All listed screens", "Shared error state", "P2", "read in source", "survey-A section 4 item 10"),
    F("LMS-027", "UI/UX Issue", "LMS / Training & Records", "Capability Gap Inbox, Assignments", "Tab strips",
      "Tabs are div onClick, not keyboard reachable.", "capability-gap-inbox.tsx L404-424; learning-assignments.tsx L1022-1040.",
      "Tabs are real buttons with roles.", "Mouse only", "-", "-", "Use the shared PageTabs", "P2", "read in source", "survey-A section 4 item 12"),
    F("LMS-028", "Navigation Issue", "LMS / Learning", "sales-training, my-learning/quiz", "Pages without a menu row",
      "Reachable only by link.", "/module/lms/learning/sales-training and my-learning/quiz have no menu row; the dead role map lib/gtg-nav-visibility.ts has zero callers and keys that match no row.",
      "Every screen has an entry or is clearly a child of one; one source of truth for role visibility.", "-", "-", "Sidebar", "Fold in the sidebar proposal; delete the dead map", "P3", "read in source", "survey-A sections 1 and 4"),
    F("LMS-029", "Functional Bug", "LMS / security", "Governance, Partner, Assessment APIs", "Role alias mismatch",
      "ADMIN_PROFILES lists super, principal, teacher which LMS_ALIASES does not map.", "Those profile names match nothing in lmsRoleMatches (inferred).",
      "Role lists and aliases agree.", "-", "Inconsistent", "Governance", "Test per role; align", "P2", "inferred", "survey-B section 6"),
    F("LMS-030", "Integration Gap", "LMS / Training & Records", "Certifications & Records (Renewals Due)", "Certificate expiry",
      "Renewal sweep updates a different table.", "certifications:scan-expiry writes s_competency_certifications, not lms_certificates; Renewals Due is computed in the browser (use-certifications.ts L674-692).",
      "LMS certificates expire, remind and renew from one source.", "Computed client-side", "Sweep covers the competency table", "Certificates, Competency",
      "Decide the source of truth; one sweep", "P2", "read in source", "survey-B section 3; survey-A section 4 item 8"),
    F("LMS-031", "Synchronization Issue", "LMS / platform", "Everything that reacts to an event: certificates, achievements, auto-assignment, gap inbox, notifications", "Event reactors have not run since October",
      "The event bus records events but nothing reacts to them any more.",
      "g2g_event_delivery: last completed delivery 2026-10-19 (live) and 2026-10-24 (dev). Since 2026-10-25 not one event has a delivery row on either host (live 1,034 events, dev 391), including types with known consumers (employee.hired, employee.role_assigned, department.changed, competency_kasba_rating.changed). console.php itself warns the scheduler may be inert without an OS cron calling schedule:run (events:project every 5 min, events:react every 10 min, learning:scan-due-assignments daily 07:30). This is the likely root cause of LMS-004 and LMS-036. Cause on each host (no cron vs a failing command) is not yet established.",
      "Every event reaches its consumers within minutes; a health row shows the last run.",
      "Screens show whatever the tables hold", "Reactors exist; schedule not firing (data), not proven why", "Certificates, Achievements, Gap Inbox, Assignments, Dashboard, Reports, Competency evidence",
      "Owner/ops: confirm the OS cron on each host; add a 'last reacted at' health row; replay plan for the missed window (events older than 7 days are skipped by --max-age-days=7)", "P1", "verified (rows); cause unverified",
      "db-event-delivery-freshness.txt; db-events-without-delivery.txt; survey-B section 3"),
    F("LMS-032", "Functional Bug", "LMS / Certificates", "My Learning, Certifications & Records", "Certificate PDF layout",
      "The standard template was recorded as broken under dompdf 3.1.5 (23 Oct, patch ready, not applied).", "Not re-tested today.",
      "A certificate renders on one page with its frame and verify row.", "-", "Template resources/views/lms/certificate.blade.php", "Certificates",
      "Re-render samples; apply patch if still broken", "P2", "unverified", "memory g2g-step4-course-build-state"),
    F("LMS-033", "UI/UX Issue", "LMS / several", "Course AI sheet, My Learning, Sessions & Calendar", "Button nested inside a link",
      "Six 'Open / Download / Join' actions render a <Button> inside an <a>.",
      "ai-course-sheet.tsx L821, L828; learning-delivery-workspace.tsx L477, L507, L562; sessions-calendar.tsx L633. They work (the link opens), but nesting interactive elements is invalid HTML and confuses screen readers and keyboard focus. The existing dead-controls scanner flags them as 'no-handler'; I read each: all 6 are working links, so the scanner reports 0 true dead controls in 86 LMS screens (its self-test passed first).",
      "Links styled as buttons (Button asChild + a).", "Works", "-", "-", "Use asChild", "P3", "verified (read each site)",
      "dead-controls-lms.json"),
    F("LMS-034", "Functional Bug", "LMS / Administration", "Course Builder (API behind it)", "Authorisation of POST /api/lms/courses and PUT /api/lms/courses/{id}",
      "An Employee whose profile merely has the VIEW right on the Course Builder menu can create and edit courses.",
      "Route guard is RequireAnyAccess:admin+hr,/module/lms/administration/course-builder@view, which passes on ANY holder of view on that menu, and LmsCourseController::store/update add only a token check. Probe on in-memory SQLite: employee WITHOUT the right -> 403; employee WITH view -> POST 201 Created and PUT 200 Updated (same as administrator). Rights rows: 8 Employee profiles hold that view right on both hosts, covering 194 active users in 6 tenants (tenant 7: 86, tenant 3: 65, tenant 2: 40, tenants 4, 5, 8: 1 each). Delete and bulk are admin/HR only and were not affected. Not exercised on a real database (read-only rule).",
      "Course create and edit need the add / edit right or an admin / HR role, as the route comment says authoring is 'administrator/HR'.",
      "Screen opens for these employees (no role gate in the builder)", "Gate accepts view as write permission", "Course Builder, Catalog, My Learning, Reports, Competency map",
      "Change the two routes to require @add / @edit (and stop granting Course Builder view to Employee profiles); needs the owner's go because it changes access", "P0", "verified (probe + rights rows)",
      "probes/EmployeeCourseWriteProbeTest.php (run output saved in probe-output-employee-course-write.txt); db-blast-radius-course-builder.json; scripts/anyaccess_routes.py"),
    F("LMS-035", "Synchronization Issue", "LMS / Training & Records + Learning", "Assignments vs My Learning vs Dashboard", "Assignment status vs enrolment status",
      "Two screens give two answers for the same learner and course.",
      "Of 60 assignments on live, 35 disagree: 16 show 'Completed' on Assignments while My Learning's enrolment is still 'enrolled'; 19 show 'In Progress' while the enrolment is 'enrolled'. Only 4 are 'Completed' on both. Source: saveProgress copies progress to the assignment but only claiming a certificate sets the enrolment to 'completed' (code comment in LmsLearningController), while admins can set assignment status by hand (updateStatus / bulkUpdateStatus), so the two drift.",
      "One state per learner and course, shown identically on Assignments, My Learning, Dashboard and Reports.",
      "Both screens read their own table", "Two tables updated by different paths", "Assignments, My Learning, Learning Dashboard, Reports, Certificates",
      "Derive one status from CourseCompletion; make hand-set status an audited override or remove it", "P1", "verified (rows) + read in source (cause)",
      "db-two-screens-disagree.json; LmsLearningController.php saveProgress comment L652-659"),
    F("LMS-036", "Workflow Gap", "LMS / Training & Records", "Assignments, Dashboard (Deadlines)", "Overdue handling",
      "Past-due assignments are mostly not marked overdue.",
      "40 of 60 assignments on live (and dev) are past their due date and not completed, but only 4 carry the status 'Overdue'. The daily learning:scan-due-assignments sweep exists (07:30) but its effect is not visible in the data; see LMS-031 on the scheduler.",
      "Overdue is derived from the due date, shown to the learner and the manager, and triggers a reminder.",
      "Status column shows the stored text", "Sweep depends on the scheduler", "Assignments, Dashboard, manager view (missing), Reports",
      "Compute overdue on read; notify; confirm the scheduler runs on each host", "P2", "verified (rows)",
      "db-two-screens-disagree.json -> assignment_overdue_still_open"),
    F("LMS-037", "Functional Bug", "LMS / Training & Records", "Assignments -> Approval Queue", "Bulk approve / reject",
      "Bulk review records who reviewed from the request body and never creates the enrolment.",
      "bulkReview (assignmentController.php L641-690) sets approval_status, reviewed_by = $request->user_id (a value the caller sends, not the token's user) and reviewed_at; unlike the single review (L615) it never calls ensureEnrolment, so a learner whose enrolment request was approved in bulk does not get the course in My Learning. import (L818-1010) likewise writes lms_assignments only.",
      "Approve in bulk = approve one by one: enrolment created, reviewer taken from the token, same audit.",
      "Approval Queue offers bulk approve", "Two code paths with different effects", "Assignments, My Learning, Audit trail",
      "Make bulkReview loop the single review path; set reviewed_by from the token", "P1", "read in source (code read in full; probe pending)",
      "assignmentController.php L547-690, L818-1010"),
    F("LMS-038", "Functional Bug", "LMS / Learning", "Dashboard (My Learning widget), Catalog, My Learning", "PUT/DELETE /api/enroll (enrolment ownership)",
      "Any signed-in user can complete, edit or delete anyone's enrolment in their organisation, including their own completion with no lesson done.",
      "update() and destroy() of LmsCourseEnrollController take user_id from the request body and use the token only for the tenant; the route has no role gate. Probe on in-memory SQLite: an Employee set their OWN enrolment to 'completed' with 0 lesson-progress rows (HTTP 200), set a COLLEAGUE's enrolment to 'completed' (200), soft-deleted the colleague's enrolment (200, via DELETE /enroll/{course_id} with the colleague's user_id), and CREATED a 'completed' enrolment for a colleague with POST /enroll (200; per-screen audit A found that the course rules run only when status = 'enrolled'). Control: another tenant's enrolment -> 404 (F-71 fix holds). This is the cause of LMS-003 (completed with no progress). Not run on a real database.",
      "Only the learner (or an admin/HR on their behalf) changes an enrolment; 'completed' is derived from lessons, sessions and quiz; every change is audited.",
      "Dashboard row menu exposes the completion action (use-lms-dashboard.ts L391-434)", "No ownership or role check on POST, PUT and DELETE", "Dashboard, My Learning, Assignments, Certificates, Reports, Competency evidence",
      "Take user_id from the token for self-service; admin/HR-only path for others; drop 'completed' from the PUT; backfill/repair decision for existing rows at the gate", "P0", "verified (probe)",
      "probes/EnrolmentOwnershipProbeTest.php (5 tests, 4 fail = confirmed); probe-output-enrolment-ownership.txt; LmsCourseEnrollController.php L396-660"),
    F("LMS-039", "Functional Bug", "LMS / Learning", "Dashboard, Catalog (enrolled and available courses)", "GET /enrolled_courses, /available_courses, /enroll",
      "The read endpoints return the courses of whichever user_id the caller sends.",
      "LmsCourseEnrollController L55 and L145 take user_id from the request body or a header; the token only scopes the tenant, so an Employee can list a colleague's enrolments and job-role-based available courses. Tenant isolation holds (F-71 fix); within the tenant there is no owner check.",
      "A learner reads their own list; admin/HR or the manager of that person read others.",
      "Dashboard sends its own user_id", "No owner check", "Dashboard, Catalog",
      "Use the token's user for self-service; role-gate the 'for another user' form", "P1", "read in source; independently found by the blind auditor (R1) who rated it P1",
      "LmsCourseEnrollController.php L47-70, L138-152; phase1/blind-auditor-report.md R1"),
    F("LMS-040", "Workflow Gap", "LMS / Learning", "My Learning, Assessments tab, Certifications & Records, Capability Gap Inbox (Needs assessment)", "End of course for courses without a valid assessment",
      "For most courses, finishing every lesson ends in 'The assessment for this course is not ready yet'.",
      "Of 55 active courses with lessons on live, only 4 have a valid assessment (a visible quiz paper with live questions AND a pass mark); 48 have no paper, 2 have a paper but no pass mark, 1 has only another organisation's paper. On dev 2 of 50 are valid. A learner who finishes the other 51 is recorded as 'awaiting an assessment'; the enrolment becomes 'completed' only when a certificate is claimed (code comments, Track EV-A, 7 Dec 2026), so those learners cannot complete or certify. This is by design of the 7 Dec change, but it creates a backlog of 51 courses and explains 9 completions and 3 certificates in total.",
      "A decision per course type: lesson-only courses complete on the last lesson (no certificate) OR an assessment is mandatory before publishing; either way the learner and the admin both see what is missing.",
      "My Learning shows the waiting message; Gap Inbox tab lists courses needing an assessment", "CourseAssessmentGate::assess blocks completion", "My Learning, Assignments, Dashboard, Certificates, Reports, Gap Inbox, Course Builder step 3",
      "Owner decision at the gate (D2/D3); bulk 'create assessment' helper in Course Builder; show assessment state in the course list", "P1", "verified (rows replicate the gate set-wise) + read in source",
      "db-assessment-validity.json; scripts/db_assessment_validity.php; CourseAssessmentGate.php L30-100; LmsLearningController.php saveProgress comment"),
]

OLD = [
    ("F-71", "Cross-tenant enrolment write", "fixed in source: courseInTenant() guards store (L419) and update (L532) of LmsCourseEnrollController; probe test pending", "read in source"),
    ("F-72", "Course rules engine never ran", "partly closed: lms_course_settings now 8 (dev) / 7 (live) rows for 94 / 95 courses -> LMS-009", "verified"),
    ("F-73", "Sessions count for nothing", "closed in source for registered learners: app/Services/Lms/CourseCompletion.php counts sessions the learner is on; unregistered sessions deliberately count nowhere; probe pending", "read in source"),
    ("F-74", "No way to sit an LMS assessment", "closed: LmsQuizController routes and 9 attempts / 60 responses on both hosts", "verified (rows)"),
    ("F-75", "course.completed never emitted", "partly open: emitted on one path; 0 (dev) / 1 (live) events against 9 completions -> LMS-004", "verified"),
    ("F-76", "Whitespace not trimmed", "fixed in source: LmsCourseController trims before validation (L137-153); probe pending", "read in source"),
    ("F-77", "Dead service scaffold", "closed: services/lms/index.ts is a barrel of verified services only", "verified"),
]

# ---- blind second auditor findings (LMS-041..072) ----
exec(compile((HERE / 'registry_blind.py').read_text(encoding='utf-8'), 'registry_blind.py', 'exec'))
FINDINGS += BLIND

# ---- per-screen audit agents (phase1/screens-*.json), ids continue after the blind import ----
import json as _json
_CATS = {"Frontend Gap", "Backend Gap", "Integration Gap", "Dead Component", "Feature Gap", "Workflow Gap",
         "Synchronization Issue", "Navigation Issue", "UI/UX Issue", "Functional Bug"}
_next = max(int(f["id"].split("-")[1]) for f in FINDINGS) + 1
_skipped = 0
for _jf in sorted((ROOT / "phase1").glob("screens-*.json")):
    try:
        _items = _json.loads(_jf.read_text(encoding="utf-8"))
    except Exception as _e:
        print("SKIPPED unreadable", _jf.name, _e)
        continue
    for _it in _items:
        if not isinstance(_it, dict) or _it.get("category") not in _CATS or not _it.get("evidence"):
            _skipped += 1
            continue
        _row = {k: str(_it.get(k, "")) for k in FIELDS}
        _row["id"] = "LMS-%03d" % _next
        _row["tag"] = (_it.get("tag") or "read in source") + " (per-screen audit agent, " + _jf.stem + ")"
        FINDINGS.append(_row)
        _next += 1
if _skipped:
    print("skipped malformed per-screen items:", _skipped)

# ---- my own checks of imported rows (probe or re-read), appended to tag and evidence ----
CHECKED = {
    "LMS-076": ("verified (probe: POST /enroll with status completed for a colleague -> 200, row created)", "probes/EnrolmentOwnershipProbeTest.php test 5; probe-output-enrolment-ownership.txt"),
    "LMS-137": ("verified (probe: employee set a colleague's mandatory assignment to Completed, single and bulk -> 200; other tenant -> 404)", "probes/AssignmentStatusWriteProbeTest.php; probe-output-assignment-status-write.txt"),
    "LMS-136": ("re-read by me: import() calls validateToken only and the route has no middleware", "assignmentController.php L818-832; routes list api/lmsAssignment/import middleware = api only"),
    "LMS-235": ("re-read by me: userRules() takes user_profile_id as any integer and storeUser inserts it as sent; guard allows admin and hr", "LmsGovernanceController.php L28-34, L356-372, L408-430"),
    "LMS-236": ("re-read by me: storeRole() writes the name only (no role_key); RoleKey::LEGACY_NAMES maps 'administrator' by name when role_key is empty", "LmsGovernanceController.php L806-845; RoleKey.php L62-85"),
    "LMS-198": ("re-read by me: goNext() calls save(0, ...) which sends status 0 for an existing course", "hooks/use-course-builder.ts L371, L410, L916"),
    "LMS-166": ("re-read by me: the discussions list filters by course_id only, no tenant condition", "LmsLearningController.php L2448-2459; routes list shows no middleware"),
}
for _f in FINDINGS:
    if _f["id"] in CHECKED:
        _f["tag"] += " | " + CHECKED[_f["id"]][0]
        _f["evidence"] += " | " + CHECKED[_f["id"]][1]

# ---- build status (what has been changed in the code since the owner's go of 9 Dec 2026; nothing is committed or deployed) ----
BUILT = {
    "LMS-034": "fixed in code: route asks add / edit (routes/api.php); tests/Feature/LmsCourseBuilderRightsTest.php",
    "LMS-006": "cleanup command written (lms:cleanup-employee-admin-rights), dry-run only on dev; not applied",
    "LMS-038": "fixed in code (T1): tests/Feature/LmsEnrolmentSecurityTest.php",
    "LMS-076": "fixed in code (T1)",
    "LMS-039": "fixed in code (T1): reads naming another user answer 403",
    "LMS-003": "cause fixed (T1): PUT /enroll is admin/HR only, dashboard menu removed; completion door follows in S1",
    "LMS-136": "fixed in code (T2): import admin/HR only and now enrols",
    "LMS-137": "fixed in code (T2): admin/HR only, reason required, audit row; front-end reason dialog built",
    "LMS-037": "fixed in code (T2): bulkReview shares review(), reviewer from the token",
    "LMS-138": "fixed in code (T2): Assignments reads own rows for non-admin",
    "LMS-166": "fixed in code (T2): discussions tenant-scoped",
    "LMS-041": "fixed in code (T2): attendees admin/HR only",
    "LMS-042": "fixed in code (T2): tenant checks on cancel, learner_id, trainer_id",
    "LMS-044": "fixed in code (T2): cancel only from registered; delete refused when attendance exists",
    "LMS-204": "fixed in code (T2): course tree needs an enrolment (also for unpublished courses) or admin/HR",
    "LMS-235": "fixed in code (T3): profile must be in tenant and below caller's rank",
    "LMS-236": "fixed in code (T3): roles administrator-only, reserved and duplicate names refused",
    "LMS-221": "fixed in code (T3): audience preview admin/HR only",
    "LMS-237": "fixed in code (T3): permission save says enforced:false; front-end banner built",
    "LMS-238": "fixed in code (T3): partner reads admin/HR only",
    "LMS-024": "fixed in code (S1 + S2): completion counts only live lessons; S2 adds content_version, the version ledger and completed_version / certificate course_version (migrations not run anywhere)",
    "LMS-021": "decided + built (S1): the course-level door only syncs, it never forces completion",
    "LMS-035": "fixed in code (S1): the sync is the only writer of assignment and enrolment status",
    "LMS-036": "fixed in code (S1): Overdue computed on read",
    "LMS-045": "fixed in code (S1): register / cancel / attendance run the sync",
    "LMS-054": "fixed in code (S1): completed_at added, the deadline (end_date) is no longer overwritten",
    "LMS-004": "partly built (S1): lessons-only courses emit course.lessons_completed; reactions still wait for the server clock (LMS-031)",
    "LMS-031": "monitoring built: System Health card shows the scheduler and event-reaction state (PipelineHealth); the clock itself is a server task (07-SCHEDULER-RUNBOOK.md)",
    "LMS-005": "partly built: duplicate enrolment refused (T1); tenant 6 repaired on dev and live (08-DB-CHANGELOG-LMS.md); other tenants not touched",
    "LMS-001": "fixed in code (S2 + follow-up): POST /lms/courses/{id}/publish refuses a course with no live lesson (422; Product Learning cards exempt), and so do PUT /lms/courses/{id} (draft to live only), POST /lms/courses with status 1 and bulk Activate; tests/Feature/LmsCourseVersionsTest.php + LmsCourseGoLiveGateTest.php (13 mutations red)",
    "LMS-198": "fixed in code (S2): Continue / Save as draft write the stored status; only Publish and Unpublish change it (front-end statusToSave, tested)",
}
for _f in FINDINGS:
    _f["build_status"] = BUILT.get(_f["id"], "open")

# ---- csv ----
with open(ROOT / "01-FINDINGS-REGISTER.csv", "w", newline="", encoding="utf-8-sig") as fh:
    w = csv.DictWriter(fh, fieldnames=FIELDS + ['build_status'])
    w.writeheader()
    w.writerows(FINDINGS)

# ---- md ----
by_cat = {}
for f in FINDINGS:
    by_cat.setdefault(f["category"], []).append(f["id"])
md = ["# LMS findings register", "",
      "Ids `LMS-nnn` (F-71..F-77 also exist in the Talent audit). Generated by `_evidence/scripts/build_registry.py`; the CSV beside it has the same rows for a spreadsheet. Tags: verified = observed today; read in source; inferred; unverified. Priority P0 security or lifecycle break, P1 high, P2 medium, P3 low.", "",
      f"**{len(FINDINGS)} findings** ({sum(1 for f in FINDINGS if f['build_status'] != 'open')} changed in code since the owner's go of 9 Dec, none committed or deployed). By category: " + "; ".join(f"{k} {len(v)}" for k, v in sorted(by_cat.items())), "",
      "## Old findings re-verified (AUDIT-LMS, 5 Sep 2026)", "", "| Old id | Title | Status now | Tag |", "|---|---|---|---|"]
for o in OLD:
    md.append("| AUDIT-LMS " + " | ".join(o) + " |")
md += ["", "## Findings", ""]
for f in FINDINGS:
    md += [f"### {f['id']} - {f['issue'][:90]}{'...' if len(f['issue']) > 90 else ''} ({f['priority']}, {f['category']})", "",
           f"- **Module / screen / component:** {f['module_submodule']} / {f['screen']} / {f['component']}",
           f"- **Current behaviour:** {f['current_behaviour']}",
           f"- **Issue:** {f['issue']}",
           f"- **Expected:** {f['expected']}",
           f"- **Frontend status:** {f['frontend_status']}  |  **Backend status:** {f['backend_status']}",
           f"- **Associated screens:** {f['dependent_screens']}",
           f"- **Required improvement:** {f['improvement']}",
           f"- **Tag:** {f['tag']}  |  **Evidence:** {f['evidence']}",
           f"- **Build status:** {f['build_status']}", ""]
(ROOT / "01-FINDINGS-REGISTER.md").write_text("\n".join(md), encoding="utf-8")
print(len(FINDINGS), "findings written")
