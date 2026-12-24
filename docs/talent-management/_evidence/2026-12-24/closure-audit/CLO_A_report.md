# CLO_A: closure audit of T-A1 to T-A41 (g2gv0 front end, branch milan1)

Read-only. Judged from the CURRENT working tree, not from the progress notes. All 41 items reached.

## How it was checked
- Read every file named by the items (hooks/use-recruitment.ts, components/domain/talent/{recruitment,administration,dashboard,onboarding,offboarding,mobility-succession,performance}, app/careers, services/talent, lib/recruitment-vocabulary.ts) plus the hp_erp controllers and routes for API shapes.
- Ran five test files, one process at a time (`node --import tsx --test <file>`): lib/talent-recruitment-contract.test.ts 22/22 pass, lib/talent-recruitment-screen.test.tsx 5/5, lib/talent/lifecycle-screens.test.ts 23/23, lib/talent/lifecycle-dialogs.test.tsx 7/7, lib/talent/recruitment-bulk-screen.test.tsx 14/14. No lint, no server, no HTTP.
- Working tree: the only Talent file cited here with uncommitted changes is components/domain/talent/recruitment/recruitment-action-drawer.tsx (another session: interview custom fields, savedNotice, payload custom_fields); lib/talent/interview-schedule-custom-fields.test.tsx is untracked (same session). Every drawer line cited below (:54-63, :129, :327, :348, :476) is unchanged by that diff. All other uncommitted files in g2gv0 are non-Talent.
- "no test" = I found no test that mounts or calls the code in question (the Administration centre, the job form and the candidate form are mounted by no test).

## One line per item
ID | status | evidence | what is needed to close | effort | owner?

T-A1 | FIXED | hooks/use-recruitment.ts:228,233 read hires and job_level (back end sends them: hp_erp CandidateDropoffController.php:214,219). Pinned by lib/talent-recruitment-contract.test.ts "reads job_level as the priority and hires as the filled count" and lib/talent-recruitment-screen.test.tsx "shows the priority, the filled count and the creator by name" | nothing | - | no

T-A2 | FIXED | use-recruitment.ts:190,204,231 resolvePerson (a "—" when nobody can be named, never the id); recruitment-center.tsx:1300 (Created by), :1509-1521 (interviewer names), :1563/:1577 ("Reports to", was "Approved by"). Pinned by contract "shows the creator by NAME...", "names the interviewers and dashes the one nobody can name", "shows the offer's report manager by name" and screen "shows a dash, not the id" | nothing | - | no

T-A3 | FIXED | candidate-application-form.tsx:36-40 blank start values, comment :76-82. No test (browser run in the progress file only) | optional mount test | S | no

T-A4 | FIXED | admin-center.tsx:518 "View workflow" calls loadWorkflowDetails (:253-272); the drawer shows a spinner or the error, never blank (:713-727); back end route takes wf-12 (hp_erp routes/api.php:3174-3175). No test | optional test | S | no

T-A5 | FIXED | admin-center.tsx:132-142,196-226 (auditError, loading cleared in finally), :605-610 shows a load error with Try again instead of "Nothing recorded". No test | - | - | no

T-A6 | FIXED | lib/recruitment-vocabulary.ts:66 (Critical), job-posting-form.tsx:532. Pinned by contract "offers Critical among the priorities and reads a stored value in any case" | nothing | - | no

T-A7 | NEEDS-OWNER (reporting manager shipped) | Reporting manager: job-posting-form.tsx:536, saved as hiring_manager_id :407, back end talent_jobpostingcontroller.php:246,267-273. Designation and grade are still not in the form, and talent_job_postings has no such columns (no migration, controller has none). No test | owner decides whether a posting should carry designation and grade; then migration (dev and live need his word), controller, form, tests | M | YES

T-A8 | FIXED | candidate-application-form.tsx:10-15,239-242 and app/careers/[slug]/jobs/[id]/page.tsx import lib/recruitment-vocabulary.ts; grep finds no second copy of the lists. No test pins the import | nothing | - | no

T-A9 | FIXED | job-posting-form.tsx:354-361 the "must be in the future" rule runs only when the deadline was changed. No test | - | - | no

T-A10 | FIXED | job-posting-form.tsx:99-122,247-290: description replaced only while empty or auto-written, skills merged once per role, a department change clears only the role. No test | - | - | no

T-A11 | FIXED | recruitment-center.tsx:430-437 afterFilterChange resets the page and the ticks (also :1086 on page size). recruitment-bulk-screen.test.tsx "by recruiter ... changing the filter drops the ticks" pins the ticks; the page reset itself has no test | optional test | S | no

T-A12 | FIXED | recruitment-center.tsx:604-620 Shortlist and Reject ask first; :530-545 a failure is shown as a notice. No test | - | - | no

T-A13 | FIXED | recruitment-center.tsx:557-581: Offer and Hired give a notice, a failed move says so. Test "a card cannot be dragged into Offer or Hired" pins the Offer drop only; the Hired drop and the failed-move notice have no test | optional test | S | no

T-A14 | NEEDS-OWNER (status keep shipped) | Reschedule keeps the stored status: recruitment-action-drawer.tsx:327 and :147 (no test). No Cancel: the Interviews row menu recruitment-center.tsx:1531-1538 has none; the server refuses it (talent_interviewschedulescontroller.php:272 list has no Cancelled); the status filter still offers "Cancelled" (:752) which can never match | owner decides the cancel rule (what happens to the application); back end accepts Cancelled; then a row action with confirm and a test | M | YES

T-A15 | FIXED | recruitment-action-drawer.tsx:54-63 every field has a visible Label htmlFor; salary digits only (:476) and above zero (:348). Pinned by contract "keeps only digits in an amount...". Residual outside the item: icon-only Edit/Delete buttons interview-tools-drawer.tsx:324-331 and the filters :300-306,:414-419 have no accessible name | optional: aria-labels | S | no

T-A16 | FIXED | interview-tools-drawer.tsx:100-111 required fields and validScore; deletes have .catch at :356 and :474. validScore pinned by contract "accepts a score only as a whole number from 1 to 10"; the rest no test | - | - | no

T-A17 | FIXED | Type column gone (mapInterview has no type); Round from round_no (use-recruitment.ts:197-209, recruitment-center.tsx:1503); Recruiter from the real assignment (use-recruitment.ts:283-303); the job-creator guess survives only for a server that sends no recruiter_id (:285-290,:315). Tests: contract "has no round at all...", recruitment-bulk-service "readAssignment", recruitment-bulk-screen "a null recruiter is nobody, not the job's creator" | nothing | - | no

T-A18 | FIXED | use-recruitment.ts:427-449, recruitment-center.tsx:328-329,:1368-1383. Screen test "shows the priority, the filled count..." asserts the server total and "Page 1 of 4" | nothing | - | no

T-A19 | FIXED | recruitment-format.ts:97-102 seedSalary used by buildOfferDefaults (drawer :129); expected salary digits only (candidate-application-form.tsx:104,243). Contract "seeds the salary only from one plain number". Leftover: scripts/offer-defaults.test.mjs (not in npm test) is a stale copy and FAILS its last check | delete or update that script | S | no

T-A20 | FIXED | talent-dashboard.tsx:263-272,720 map requisitions to job-openings, interviews to interviews, offers to offers; the keys match hp_erp TalentDashboardController.php:441-443. No test (actionQuery is not exported) | - | - | no

T-A21 | OPEN | job-posting-form.tsx:263-267 still puts token=session.token in the query of fetch(`${APP_URL}/jobrole_library/create?...`); raw fetches also at :170 and :228. No test | send it as Authorization: Bearer (hp_erp authMiddleware.php:64 accepts it; keep type=API, MenuMiddleware.php:32) and go through apiClient; check against the real route | S | no

T-A22 | FIXED | recruitment-center.tsx:273-280,:1657-1666 tone default for Shortlist/Approve/Accept/Move, destructive for Reject/Delete; components/ui/confirm-dialog.tsx:29,40,73. No test | - | - | no

T-A23 | FIXED | candidate-detail-panel.tsx:163-170 (the hard-coded Active dot is gone), :254 shows the file name, not the path. No test | - | - | no

T-A24 | FIXED | admin-center.tsx:77-82,228-251 400 ms debounce, Enter applies at once; placeholder :407 is "Search workflows" (no "Press Enter"). No test | - | - | no

T-A25 | FIXED | hiring-team-panel.tsx:90-92,340-364 Remove asks first; the tab is "Hiring team" (admin-center.tsx:351,684-686). No test | - | - | no

T-A26 | OPEN | candidate-application-form.tsx:186 window.alert after a saved application (the only blocking alert left in Talent code). No test | inline notice or toast, then close | S | no

T-A27 | FIXED | talent-dashboard.tsx:462-483 moving From past To carries To along, and the reverse. No test | - | - | no

T-A28 | PARTIAL | Dashboard copy cleaned (talent-dashboard.tsx:357 "Your session has expired"). Three service errors still read "Your Laravel session is unavailable. Please sign in again.": services/talent/dashboard.ts:20, hiring-team.ts:30, mobility.ts:210 (recruitment.ts already says it properly). No test | reword the three | S | no

T-A29 | FIXED | recruitment-center.tsx:1011-1046 bulk buttons open real dialogs, More is a menu; candidate-detail-panel.tsx:317-339 Interviews tab lists interviews, :432-437 Notes shows the feedback. Tests lib/talent/recruitment-bulk-*.test.tsx (screen file 14/14) | nothing | - | no

T-A30 | FIXED | no uppercase tracked labels, Sparkles, gradient or blur left in components/domain/talent or app/careers (source scan; only conic-gradient donuts and skeleton pulses remain); app/careers/[slug]/page.tsx:44 note. No test | optional source-scan test | S | no

T-A31 | FIXED | performance-center.tsx:253-261 and performance-route.ts. Pinned at helper level by lifecycle-screens "opens Compensation from the Compensation row and Reviews from the Reviews row" (the screen is not mounted) | nothing | - | no

T-A32 | FIXED | recruitment-vocabulary.ts:86-108, job-posting-form.tsx:152,419,550-557 (Draft/Active/Inactive/Closed, case-insensitive, Requested read-only); back end update() rule talent_jobpostingcontroller.php:847. Contract "a posting's status is compared without regard to case" (3 tests). Residual: the create form still offers only Active/Inactive (job-posting-form.tsx:54-55, stale comment) although store() accepts draft (:245) | add Draft to CREATE_STATUS_OPTIONS | S | no

T-A33 | PARTIAL | Fixed: offerId consumed once and stripped from the address (onboarding-center.tsx:264-283), a stale id never carries over, the 422 shows inside the dialog, Start is disabled with nothing chosen (onboarding-sheets.tsx:537-); lifecycle-screens and lifecycle-dialogs tests pass. Not fixed: resolveAccessLink still falls back to /dashboard (hooks/use-sidebar-navigation.ts:328), so recruitment-center.tsx:1609 can push /dashboard?offerId=... for an HR profile without the Onboarding row (the guard :334 is a role check). No test | hide the item or check the menu row when the resolved path is /dashboard | S | no

T-A34 | FIXED | admin-center.tsx:82,144-180 (latest-request guard), :228-236 debounce. No test | - | - | no

T-A35 | FIXED | mobility-center.tsx:323-324,2540,2679 (saved ladder, else typed grades plus "Add a new grade..."); lifecycle-screens "lists the tenant grades, then the add entry"; lib/talent/mobility-grade-ladder.test.tsx mounts the real centre (not run by me) | nothing | - | no

T-A36 | FIXED | admin-center.tsx:133-142,358 every click on Audit bumps auditRefresh. No test | - | - | no

T-A37 | FIXED | offboarding-center.tsx:156,177,383 blankExitCaseForm() when the form opens; lifecycle-screens "dates the form from WHEN IT OPENS" | nothing | - | no

T-A38 | OPEN | recruitment-center.tsx:132 todayKey = dateKey(new Date().toISOString()) is the UTC date; the same pattern writes applied_date at candidate-application-form.tsx:173. toDateKey(new Date()) already exists (recruitment-format.ts:77). No test | use toDateKey at both places | S | no

T-A39 | OPEN | candidate-application-form.tsx:183 console.warn only; nothing is shown when screening fails. Also app/api/screenCandidate/route.ts:100 gate is only cookie presence (the cold review's "row 6 weak"). No test | show "saved, screening did not run"; the gate is a separate decision | S (notice) | gate: YES

T-A40 | PARTIAL | Fixed: dead result var gone; custom location has aria-label (job-posting-form.tsx:518). Open: the [context] effect dependency relies on stable() (job-posting-form.tsx:72,203; latent, needs a session with no user_id); orphaned POST /gemini/analyze-jd (hp_erp routes/api.php:2257; no g2gv0 caller; AiModuleRegistry.php:92 lists it as an AI consumer) | depend on primitives (S); owner decides keep or retire the route | S | route: YES

T-A41 | FIXED | refusal screens with no Try again: Recruitment (recruitment-center.tsx:671), Dashboard (talent-dashboard.tsx:372), Administration (admin-center.tsx:284), Onboarding (onboarding-center.tsx:476-489), Offboarding (offboarding-center.tsx:726), Mobility (mobility-center.tsx:1020), Performance (performance-center.tsx:550-561). Tests: screen "says what is missing and who can grant it, and draws no Try again button", lifecycle-dialogs "says what a refusal is and offers nothing to press", contract isAccessDenied (all pass) | nothing | - | no

## Seen outside the list (not counted)
- recruitment-action-drawer.tsx:84-87 prints raw created_at, updated_at and start_date strings in the job details (formatDay exists).
- scripts/offer-defaults.test.mjs: 8 pass, 1 FAIL (stale copy of buildOfferDefaults), outside `npm test`.
- Interview status filter offers "Cancelled" (recruitment-center.tsx:752) that the server can never store.

FIXED 32 | PARTIAL 3 | OPEN 4 | NOT-A-BUG 0 | NEEDS-OWNER 2

## OPEN and PARTIAL, sorted by effort (all S, about 15 to 45 minutes each)
1. T-A38 OPEN: UTC "today" in the calendar and in applied_date (2 lines).
2. T-A28 PARTIAL: three "Laravel session" messages (3 strings).
3. T-A26 OPEN: window.alert after Candidate Apply.
4. T-A39 OPEN: screening failure only console.warn (notice; the cookie-only gate is a separate decision).
5. T-A33 PARTIAL: Start onboarding can push /dashboard?offerId=... when the Onboarding row is not visible.
6. T-A40 PARTIAL: [context] effect dependency (front end); the orphaned /gemini/analyze-jd route needs the owner.
7. T-A21 OPEN: token in the query string of the jobrole_library call (use Bearer, check the real route).
Needs the owner (M): T-A7 (designation and grade need a back-end column), T-A14 (Cancel interview needs a back-end status and a rule).
