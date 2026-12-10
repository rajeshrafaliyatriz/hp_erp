# Survey A: LMS front end and sidebar (agent-reported 2026-12-09)

**Tag for every line below: `read in source` by a read-only Explore agent, NOT yet re-derived by Phase 0. Treat as leads.** `G2G\` = `C:\Users\MILAN\Downloads\g2gv0\`; `ERP\` = hp_erp.

## 1. Sidebar mechanics
- DB-driven; no LMS menu array exists in front-end code. `GET /user/ajax_sidebar_menu_g2g` (`G2G\services\navigation\sidebar.ts`).
- Order and grouping: `ERP\app\Http\Controllers\user\tblmenumasterG2gController.php` `displaySidebarMenu` L51-132 reads `tblmenumaster_g2g` (`status=1`, `visibleToTenant`, `orderBy sort_order`), groups by `parent_id`, `buildMenuTree` L506-528, `canView` L579-584 = `tblgroupwise_rights_g2g.can_view == 1`; a parent with no visible child is dropped.
- Front end: `G2G\hooks\use-sidebar-navigation.ts` flattens by `parent_id` (L38-51), sorts by `sortOrder` then `id` (L53-72), no-children modules become `standalone` (L75-91); `SIDEBAR_HIDDEN_ACCESS_LINKS` (L109) hides only `/module/agentic-ai`. Revocation is row absence (L189-217).
- Role visibility = `tblgroupwise_rights_g2g` per `profile_id`, edited via Role & Permissions (`G2G\services\navigation\menu-rights.ts`).
- **Dead role map:** `G2G\lib\gtg-nav-visibility.ts` L119-138 lists LMS entries, all `EVERYONE`; its own comment (L149-176) says `isMenuVisible` / `canAccessMenu` have zero callers; keys do not match real rows; nothing for Simulation Learning, My Assessment, Gap Inbox, Assessments.
- In-screen gating: `isHrAdmin(user.role)` (`G2G\types\role.ts` L76) in `learning-catalog.tsx` L168, `learning-assignments.tsx` L535, `sessions-calendar.tsx` L175, `use-governance.ts` L46, `learning-delivery-workspace.tsx` L1091; simulations use server `can.add`.
- Route to screen: `G2G\hooks\content-map-m4.ts` L20-38 keyed by `access_link` (fallback `submenuId`); LMS module id 4; Reports module id 6 -> `content-map-reports.ts`. Unmapped row renders "This screen is not available yet" (`gtg-app-shell.tsx` L168-186).
- Seeding migrations: `2026_08_26_140000_add_my_assessment_menu.php` (id 301), `2026_10_14_100400_create_capability_gap_inbox_menu_row.php` (parent 75), `2026_12_03_090100_create_simulation_learning_menu_row.php`.

## 2. Current LMS tree (order = live `sort_order` per snapshot `G2G\docs\client-presentation\content\g2g\g2g-menu-2026-11-28.json`; only listing in the repo)
```
LMS /module/lms (module 4)
 Learning /module/lms/learning
   Learning Dashboard (80)    LmsDashboard
   Learning Catalog (182)     LearningCatalog [Browse | Manage(canAuthor)]
   My Learning (209)          LearningDeliveryWorkspace [Learn|Contents|Assessments|Notes|Discussions]
   My Assessment (301)        CmMyAssessment   (competency component)
 Training & Records /module/lms/training-and-records (75)
   Assignments (81)           [Assignment Queue|Enrollments|Approval Queue|Bulk Operations]
   Sessions & Calendar (82)   [Calendar|List]
   Certifications & Records (83) [Certificates|Learning Transcript|Completion History|Renewals Due]
   Capability Gap Inbox (no id) [Needs a course|Resolved|Dismissed|Needs assessment]
 Administration /module/lms/administration
   Course Builder (84)        [1 Basic|2 Content&Modules|3 Assessments|4 Certification|5 Publish]
   Administration & Governance (85) [Users|Roles&Permissions|Trainers|Vendors|Integrations|Audit Logs|Settings]
 Assessments /module/lms/assessments (155) CmAssessmentWorkspace [Review Cycles|Candidate Assessments|Participant Ratings|Calibration|Approvals|Closed Cycles]
 Simulation Learning /module/lms/simulation-learning (no id) SimulationLearning
Reports module (6), LMS group: employee-analysis-report (151), quiz-progress-report (152), question-wise-report (153)
```
Observations for the sidebar task (inferred): "My Assessment" and "Assessments" are Competency Management components living under LMS; Capability Gap Inbox sits under Training & Records; reports sit in a different module; a learner-facing "My Certificates" is only a tab of an admin-style page.

## 3. Screens and service calls
- All 148 front-end endpoints match a route in `ERP\routes\api.php` (agent checked prefixed groups by hand). `services/lms/index.ts` is now only a re-export (old `lmsService` scaffold removed).
- Dashboard: `use-lms-dashboard.ts` -> `lmsDashboardService` (getEnrolledCourses, getSkillProgress, getAchievements, getStreak, getWeeklyGoal, getRecentActivity, getCalendar, getPeerComparison, updateEnrollment, unenroll, enroll) + `lmsSessionService.list`.
- Catalog: `lmsCatalogService`, direct `lmsDashboardService.enroll`, `assignmentApprovalService.requestEnrollment`; AI sheet -> `aiCourseService`; CSV export client-side.
- My Learning: `use-my-learning.ts` -> `lmsLearningService`, `lmsDiscussionService`, `lmsCertificateService`; `my-learning/quiz` page has no menu row.
- Assignments, Sessions, Records, Gap Inbox, Course Builder, Governance (26 methods), Simulation Learning, 3 reports: see agent text; all wired to services listed in `services/lms/*.ts`.
- Pages outside the menu: `sales-training`, `client-presentation`, `atlas`, `clip`, `film` (static decks, no service calls; `sales-training` index has no inbound menu link).

## 4. Dead, mock or static evidence (all `read in source`)
1. **Authoring is switched off in My Learning:** `learning-delivery-workspace.tsx` L1093 `const canAuthor = false` gates triggers L1376/1397/1485; sheets still mounted. Unreachable: `saveChapter/saveContent/removeChapter/removeContent` (`use-my-learning.ts` L642-703), `delivery\course-authoring.tsx`, six `lmsLearningService` chapter/content methods.
2. **Mark-complete has no button:** `markCourseComplete` / `markingComplete` returned by `useMyLearning` (L467, L767-768) are not destructured at `learning-delivery-workspace.tsx` L1033; `lmsLearningService.completeCourse` has no UI caller. (Contradicts old AUDIT-LMS "Mark as complete" row; re-verify in the browser.)
3. **Backend with no UI:** `aiCourseService.getOutlines` (saved AI outlines cannot be reopened), `lmsCourseBuilderService.questionBank`, `simulationService.versions`, `assignmentApprovalService.review` (chat only), `lmsCatalogService.createCourse` (hook-wrapped, unused); unused hook outputs in `use-ai-course.ts` L347-351, `use-capability-gap-inbox.ts`.
4. `/module/lms/learning/sales-training` has no menu row.
5. Removed dead buttons (comment `quick-actions-widget.tsx` L22-27): Download Certificates, Request Training, Give Feedback.
6. **Integrations are record-only:** `governance-panels.tsx` L818-825 hardcoded `PROVIDERS`; `toggleStatus` flips a string via PUT; no connect/OAuth; "Connected" KPI counts records.
7. Client-only data: sales-training progress in localStorage only; decks static JSON; DB courses mapped to decks by name regex (`learning-delivery-workspace.tsx` L144-155); `COURSE_PLAYER_HOSTS` hardcoded L310.
8. Derived or static: Governance Settings cards computed from KPI/vendor data; Records Transcript, Renewals, KPIs computed client-side (`use-certifications.ts` L674-692); CSV exports built in browser.
9. Hardcoded lists: `CURRENCIES` (`governance-panels.tsx` L374), `VALIDITY_OPTIONS` 7 choices vs server 1-600 months (`create-course-page.tsx` L91-99), `FILE_TYPE_OPTIONS`, `PROFICIENCY_LEVELS`.
10. Silent failures (errors swallowed to empty): `course-quiz-panel.tsx` L113/186; `learning-catalog.tsx` L195; `learning-assignments.tsx` L112/123; `course-audience-panel.tsx` L82/108; `map-existing-course-dialog.tsx` L76; `lms-reports.tsx` L431; `use-my-learning.ts` L233/240/247/253; `use-lms-dashboard.ts` L297; `use-sessions.ts` L118/240.
11. No hardcoded `disabled` controls found.
12. Tabs built as `<div onClick>` (not keyboard-reachable): `capability-gap-inbox.tsx` L404-424, `learning-assignments.tsx` L1022-1040.
13. `G2G\scripts\dead-controls.mjs` scans only `components/domain/talent` and `competency`; `check-api-contract.mjs` only Signals and Portfolio files. LMS is covered by neither.
14. Duplicate client: `G2G\services\competency\course-builder.ts` L84-112 calls the same `/lms/ai/*` routes (used by `competency/libraries/course-builder-panel.tsx`).

## 5. Front-end tests
`npm test` = `node --import tsx --test "lib/**/*.test.ts" "lib/**/*.test.tsx" "packages/**/*.test.ts"`; no vitest/jest/playwright/cypress config; zero tests under `hooks`, `services`, `app`. LMS tests only in `lib/` (awaiting-assessment, needs-assessment, simulation-*, sales-training deck, client-presentation, competency course-certificates, gap-learning-state, chat-actions lms-courses). No test covers dashboard, catalog, assignments, sessions, governance, course builder, My Learning or quiz screens, or the service modules.
