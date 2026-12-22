# FO12 inventory: what the OLD competency writers and readers still do (read-only proposal, 7 Dec 2026)

Nothing was changed to make this list: no source file, no database row, no route. It is a list for the owner to approve, one item at a time. A table drop or a row delete is NEVER proposed; every "retire" below means closing a code path (reversible with a git revert), and every table stays as it is.

## In plain English
The new engine reads only `jobrole_competency_map`, `competency_kasba_item`, `competency_kasba_rating`, `competency`, `s_user_jobrole` and `tbluser` (ResolvesCompetencyGap.php:169, 288, 358; ProficiencyService.php:47, 145, 150) [read in code]. The old skill tables (`s_user_skill_jobrole`, `s_skill_matrix`, `s_jobrole_skills`) are read by nothing in it. Most of the old paths are already unreachable from a screen. What is left is: a few server doors with no screen behind them, a few screens that still show old numbers, and six reports that only the AI assistant calls.
Pilot organisations: tenant 6 has 0 old matrix rows and tenant 7 has 0 (SELECT dev = live), so for them the old matrix is already empty. The people who ever used it are in tenants 1, 2 and 3 (8 people, last write 11 Jan 2026).

Tags: [code] read in source; [grep] searched C:\Users\MILAN\Downloads\g2gv0 (components, hooks, services, lib incl. lib/chat-actions and lib/ai) or hp_erp; [frozen] gate from tests/Fixtures/competency-route-gates.json; [dev] / [live] SELECT through q.php. Dev = web.triz.co.in (MariaDB 10.11.9), live = lms.triz.co.in (10.1.48). Every legacy figure below is IDENTICAL on both, so "[dev=live]" means both were run and matched. Reads leave no trace anywhere I could query (the activity log and event store record writes only), so "use" below means writes unless stated.

## The sixteen items
### L1 Legacy role-mapping cell write: PUT and DELETE /competency/role-mapping/cell
1. Route `routes/api.php:963-964`, gate `capgate:...competency-framework@edit / @delete` [frozen]. Only caller chain: `saveCell`/`clearCell` (services/competency/studio.ts:641-653) -> hook (use-competency-studio.ts:290) -> cm-framework-mapping.tsx:342 and :543, both behind `MATRIX_IS_READ_ONLY = true` (:113), so no button reaches them [grep, code].
2. Writes `s_user_skill_jobrole` (87,804 rows, 12 tenants; tenant 6 3,239; tenant 7 5,554) [dev=live]. Newer readers: none in the engine (see top). The Role Requirements tab writes `jobrole_competency_map` instead.
3. Use: the last person-made save was 2026-08-20 (4 rows, tenant 3, user 6). Activity log `mapped_role_competency` 103 rows: 60 are demo rows with one identical timestamp on 29 Jul (tenant 1), 43 by user 6; none since 20 Aug [dev=live]. No event rows (the controller records none) [grep].
4. Breaks if closed: the route-list test `CompetencyRouteGateInventoryTest` (fixture lines) and the old script `_evidence/2026-12-05/qf20_api_check.cjs:31-32`; nothing on a screen. No PHPUnit test calls it [grep tests/].
5. RETIRE NOW (nothing reads or reaches it; one person ever used it after the demo load).
6. Smallest change: delete routes/api.php:963-964 and its two fixture lines (Track C owns both files); later the guarded blocks cm-framework-mapping.tsx:339-345 and :526-550. No DROP.
### L2 The legacy matrix on the Framework screen: GET /role-mapping/roles, GET /role-mapping/matrix, the "Download Mapping Template" export, the hidden CSV import
1. Routes `routes/api.php:961-962`, no role check at the route (the controller only resolves the organisation) [frozen, code]. `getRoles` runs on EVERY open of the Framework screen (use-competency-studio.ts:161); `getMatrix` runs when the default tab opens (cm-framework-mapping.tsx:184, 273-275). On screen the grid is now the competency requirements grid (`requirementsMatrix`, :934+), so the old matrix feeds ONLY the CSV export (`exportMatrix` :506-523, buttons :640-643 and :1129). The import button is hidden by the same constant (:629) [code, grep].
2. Reads `s_user_skill_jobrole` + `s_users_skills` by NAME (RoleMappingController.php:44, 116, 143); StudioController.php:596-600 itself calls it "a skill grid wearing the Competency Framework label" [code]. Same data as L1.
3. Use: reads leave no trace; by code, every Framework-screen opener triggers it. The exported file can no longer be re-imported (import hidden), so it is a template nobody can upload.
4. Breaks: only the export. No test or evidence script looks for "Role Mapping Matrix" or the button text except one old exploration log (qf13-explore-log.txt) [grep].
5. HIDE FIRST (stop calling it, keep the controller one release).
6. Smallest change: drop `getRoles` from the load (use-competency-studio.ts:161), the matrix effect (cm-framework-mapping.tsx:257-276) and the two export buttons; later routes/api.php:961-962.
### L3 Legacy "mapping" KPIs on the Framework screen: GET /competency/studio/summary
1. `routes/api.php:910`, gate none [frozen]; the screen shows "Job Roles Mapped x / y", "Mapping Coverage n%" (cm-framework-mapping.tsx:722-733) and the Mapping Summary donut (:1103-1111).
2. Counts roles from `s_user_skill_jobrole` against `s_jobrole_skills` (62,208 rows global catalogue) (StudioController.php:317-350) [code, dev=live]. 02-REVIEW row 13 measured it: tenant 6 shows 149 of 270 "mapped" while only 9 roles have a real requirement. The Dashboard already counts `jobrole_competency_map` instead (CommandCenterService.php:540).
3. Use: read-only KPI; shown to everyone who opens the screen.
4. Breaks: the three tiles only. Replaced by the Dashboard's tile.
5. HIDE FIRST (a misleading number is worse than none).
6. Smallest change: hide cm-framework-mapping.tsx:719-735 and :1100-1115; later repoint StudioController.php:305-350 the way CommandCenterService.php:540 did.
### L4 Writers of the old matrix `s_skill_matrix` with no screen: POST /employee-profiles/{id}/skills, PUT .../skills/{matrixId}, GET .../available-skills, web POST /skill-matrix/store-bulk
1. `routes/api.php:675, 680, 674` gates `profile:admin,hr,manager` / none [frozen]; `routes/web.php:270` `api.token`. Front-end service functions exist (services/competency/employee-profiles.ts:131-147; hook use-employee-profile.ts:139-166) but the screen no longer destructures them (cm-employee-profiles.tsx:112-122) and `profile-actions.test.ts:65` pins their absence; `updateSkillRating` (services/organization/employee-profile-service.ts:175) has no caller; `store-bulk` has no front-end caller [grep].
2. Table `s_skill_matrix`: 169 rows, 8 people (tenant 1: 63 rows / 3 people, tenant 2: 1 / 1, tenant 3: 53 / 4, plus 52 rows with no tenant and no person), first 2025-08-28, last created 2025-12-12, last updated 2026-01-11 [dev=live]. Nothing newer reads it except the items L5-L8.
3. Use: 0 rows touched in 90 days. The activity-log actions these write, `added_employee_competency` / `updated_employee_competency`, have 0 rows ever [dev=live]; no event rows [grep].
4. Breaks: nothing visible. PlanClosingTest and the career-path test worlds only CREATE the table to feed L8.
5. RETIRE NOW (no caller, no recent write, no value: 52 rows are orphans).
6. Smallest change: routes/api.php:674, 675, 680 (+ web.php:270) and their fixture lines; delete the three unused hook / service functions. Rows stay.
### L5 The Employee Directory "Jobrole Skill" tab: PUT /employee-profiles/{id}/skills/by-skill/{skillId} and its read side
1. `routes/api.php:679`, gate `profile:admin,hr,manager` [frozen]. Caller: employee-directory-sheets.tsx:725 via `saveSkillConfirmations` (services/competency/kasba-rating-by-item.ts:79-100); tab `jobrole-skill` (:129, :880). Its read side is `tbluserController::jobRoleSkills` (user/tbluserController.php:265) reading `s_user_skill_jobrole` [code, grep].
2. Writes `s_skill_matrix` (the four columns hold JSON arrays of `s_skill_knowledge_ability` ids, EmployeeCompetencyProfileController.php:393-490). Newer readers: none.
3. Use: no activity-log row (this writer logs nothing) and no event; the newest `s_skill_matrix` write is 2026-01-11, so no use in 90 days [dev=live]. The tab is the ONLY live writer of the old matrix.
4. Breaks: that tab's confirm ticks. Nothing replaces them (the new engine has no per-statement confirmation).
5. DECIDE: the tab is an owner-facing feature, not leftover plumbing.
6. If retired: hide the tab entry (employee-directory-sheets.tsx:129) first; code later: routes/api.php:679, EmployeeCompetencyProfileController.php:406-520.
### L6 The old matrix reads on Employee Profiles: GET /employee-profiles/{id} (competencies block), GET .../skills/{skillId}/history, the "Old skill matrix" block and the History tab
1. `routes/api.php:673, 681`, gate none at the route (subject check inside) [frozen]. `show()` still reads both old tables (EmployeeCompetencyProfileController.php:211-292) and the gap sign there is current minus required (:255), opposite to the engine. Screen: "Old skill matrix" (cm-employee-profiles.tsx:538-611, only drawn when it has rows), row click -> history (:171, :938-960), and the History tab (:690-717) is built ONLY from this block (`competencyTimeline` :256).
2. Reads `s_skill_matrix` (+ `s_user_skill_jobrole` for "required"). The engine reads neither. The route also carries the card facts (non-legacy), so the route stays.
3. Use: pilots (tenants 6, 7) have 0 rows, so for them the block and the History tab are empty today. 7 active people in tenants 1-3 would lose their old ratings view [dev=live].
4. Breaks: the History tab goes empty for those 7 (replacement: `competency_rating_history`, 3 rows dev / 28 live, written by the one rating writer).
5. HIDE FIRST (stop drawing the block; point History at `competency_rating_history` in a later step).
6. Smallest change: EmployeeCompetencyProfileController.php:211-292 return `competencies: []` (response shape kept); hide cm-employee-profiles.tsx:538-611.
### L7 The Employee Profile "Career" tab count: GET /employee-profiles/{id}/career-path
1. `routes/api.php:689`, gate none [frozen]; caller use-employee-profile.ts:113; shown at cm-employee-profiles.tsx:848-878 ("N required skills").
2. Counts DISTINCT skills in `s_user_skill_jobrole` for each next role (EmployeeCompetencyProfileController.php:1103-1105) and reads `s_user_jobrole.related_jobrole`. The Career Paths screen (CareerPathController explorer) is the new home.
3. Use: reads only; no trace.
4. Breaks: the Career tab of the profile. Replacement: Development and Career Paths.
5. DECIDE (it is a tab, and the count is the legacy skill count, not requirements).
6. If retired: replace the badge text at :878 with the explorer's competency count; route stays one release.
### L8 The "guidance arm" in Plans and Career Paths: `skill_gaps` in GET /development-plans/{id}/gaps and `skill_match` / `required_skills` in career-paths explorer and show
1. DevelopmentPlanController.php:997-1180, CareerPathController.php:437-490, 901-907, 966-1100; screen cm-development-career.tsx:1164, 1190, 1906-1925 ("Skills for this role: Execution guidance, not a competency assessment") [code, grep].
2. Reads `s_user_skill_jobrole` against `s_skill_matrix` by name. Competency answers come from `competencyGapFor` (the engine) and sit beside it; the old arm is labelled as guidance and unrated items are no longer counted as zero.
3. Use: reads; no trace. The code comment says it is kept "because 161 of 164 plans have it" (DevelopmentPlanController.php:1043-1047).
4. Breaks: the "Skills for this role" section, and the explorer percent where no competency is mapped to the target role (today it falls back to the skill percent, cm-development-career.tsx:1164).
5. KEEP for now (plans and paths of the pilots still lean on it where competencies are not mapped yet); re-ask after PL3/FO9 map more roles.
6. Later: delete `skill_gaps` building (DevelopmentPlanController.php:1070-1130) and `matchPercent`/`heldLevels`/`requiredCount` (CareerPathController.php:966-1100), then the section at cm-development-career.tsx:1895-1925.
### L9 Old dashboard KPIs and skill reports that only the AI assistant calls
1. CompetencyDashboardController (7 routes, `routes/api.php:512-518`, gate `token` [frozen]: kpi, workload-heatmap, role-similarity, coverage-scorecards, health-radar, skills-management-funnel, alignment); also `/skill-gaps` (:2133), `/reports/skill-coverage/matrix` and `/reports/skill-trends` (:2149-2150), `/employee-directory/skills/matrix` (:2158), `/skill-heatmap` (:2742). Front-end callers: ONLY `lib/ai/backend/module-catalog.ts:582, 593, 622, 634, 701, 711` and `department-insight.service.ts:145-148` (the chat assistant); no screen [grep]. `/skill-matching/explain` has no back-end route and its only page (skill-matching-explain.tsx) is not routed [grep].
2. Read `s_user_skill_jobrole`, `s_jobrole_skills`, `s_skill_matrix` (CompetencyDashboardController.php:44, 79, 122, 611, 711, 864; other controllers: table names found by grep, internals not read). The Command Center Dashboard does not use them (it reads `competency`, `jobrole_competency_map`: CommandCenterService.php:540). `alignment` is a hard-coded figure (00-ANALYSIS CI-12).
3. Use: AI-assistant reads only; the assistant's use is not logged where I could query.
4. Breaks: assistant answers about "Competency KPI", "skill gaps by department" and "skill heatmap" (they would say "no data").
5. HIDE FIRST: repoint the six catalogue entries to the engine, then close the routes.
6. Smallest change: remove the six entries in module-catalog.ts, then routes/api.php:512-518; `getAttitudeBehaviourMapping` (:764) has no route at all [grep] and can go with the class.
### L10 Assessment counters on dashboards, which read the OLD campaign table `s_competency_assessments`
1. Command Center "Active Assessments", the completion ring and two queues (CommandCenterService.php:528, 570-573, 617, 621); HR dashboard "Assessments" (HrDashboardService.php:171, 203-207); employee home "my assessments" (MeDashboardService.php:801-813); the `hr.capability_development` detector (CapabilityDevelopmentDetector.php:75); AI reports (ModuleDataSourceCatalog.php:347, LmsSources.php:224); the cycle screens (AssessmentCycleController, assessment-workspace.ts).
2. Table: 142 rows, tenant 1 has 140 (looks seeded: its first and last stamps are both 11:42:17, 30 May to 27 Jul), tenant 3 has 2 (the two QF10 rows), 2 cycles; tenants 6 and 7 have none [dev=live]. Activity `launched_assessment` 142 (30 May to 4 Aug 2026), none since.
3. Use: static since 4 Aug; the counters mostly count a seeded set.
4. Breaks if retired: all of those counters; AssessmentScoringService also writes a score back here (AssessmentScoringService.php:396-421).
5. DECIDE: this is the legacy "campaign" feature (00-ANALYSIS B7), not just plumbing; the owner decides if campaigns stay.
6. No code change proposed now.
### L11 The old assessment-request path: POST/DELETE /competency/assessments (the removed "Request Assessment")
1. `routes/api.php:841-842`, gate `subject:people_managers` [frozen]; the screen button was removed in QF10; only `requestReassessment` (services/competency/employee-profiles.ts:207-211, hook use-employee-profile.ts:231) remains and nothing calls it [grep].
2. Writes `s_competency_assessments`. A row made here can never be completed (AssessmentController has no update), which is why QF10 removed the button; exactly 2 such rows exist (tenant 3) [dev=live].
3. Use: last row 2026-08-04; 0 since [dev=live].
4. Breaks: PL5's `assessment.requested` notice is raised from this very method (AssessmentController.php:178 -> RatingRequested::announce; test RatingRequestedNotificationTest, 4 tests). Closing the route would orphan that notice.
5. KEEP the route; HIDE FIRST is already done. Remove only the dead front-end function. DECIDE whether a real "request a rating" flow is wanted (then this path is replaced, not just closed).
6. Smallest change now: delete `requestReassessment` (employee-profiles.ts:207-211, use-employee-profile.ts:231-243). No back-end change.
### L12 The skill detail's old KASBA cards: GET /competency/library/skills/{id}
1. `routes/api.php:585`, gate none [frozen]; 8 cards in `library-detail-modal.tsx:100-111` (Skill Knowledge, Ability, Application, Attitude, Behaviour, Job Role, Proficiency Level) fed by `LibraryController::skillAssociations` (:1136-1180).
2. Reads `s_skill_knowledge_ability` 168,538 rows (tenant 1 149,915; tenant 7 296; tenant 6 none), `s_user_skill_application` 577 (tenants 1-5), `s_user_skill_jobrole`, and 436 skill-level rows of `s_proficiency_levels` [dev=live]. Those 436 rows all have NO tenant, but the query filters on the caller's tenant (LibraryController.php:1150-1155), so the "Proficiency Level" card is empty for everybody [code + SELECT].
3. Use: library reference content, last updated 2025-10-06; read-only (no write path in the new app).
4. Breaks if retired: the only place those 168k descriptors can be seen; they are data of value (seed text for competency items).
5. KEEP (read-only reference). Only relabel the cards as "reference" if the owner wants the two models told apart.
6. No change proposed.
### L13 Old KASA vocabulary FO4 did not reach
1. Left on purpose (identifiers, not words a person reads): route `/competency/library/kasa/{type}` (routes/api.php:639), response key `kasa`, `KASA_TYPES` / `KASA_IDS` / `KasaTabId`, chat triggers "create kasa entry", the CSV importer's old "Type (KASA)" header (lib/competency/competency-import.ts:41-42, so old files still import) [grep; the pinned list is lib/competency/kasba-vocabulary.test.ts:14-18].
2. Not scanned by the vocabulary test (10 front-end + 2 back-end files only): comments in cm-competency-library.tsx:107, 1424, competency-form.tsx:179, 421, CareerPathController.php:30, StudioController.php:18, 833, 864, services/competency/studio.ts:9; the proficiency-scale response key `kasa` (StudioController.php:889). I found no user-visible "KASA" text outside those [grep].
3. Use/Breaks: words only; the client deck still quotes the old card name (02-REVIEW row 8).
4. KEEP the identifiers (renaming a route or key is an API change); HIDE FIRST is not needed.
5. Smallest change (optional): reword the nine comments; extend the test's file list to the files above.
### L14 `/get-kaba`, `s_user_kaba`, `s_kaba`
1. `routes/web.php:271`, `api.token` (not in the frozen list, which covers /competency* only). Only caller: `lib/ai/services/hp-api.ts:156` (assistant), which uses it only when a token is passed; the code says no token is passed today, so it falls back to `/table_data?table=s_user_skill_jobrole` (:160) [grep, code]. It reads `s_library_map` (3,320 rows) and the library tables (SkillMatrixController.php:352-440).
2. `s_user_kaba` 122 rows and `s_kaba` 122 rows (tenant 1: knowledge 24, ability 24, behaviour 40, "attitute" 34), no timestamp columns [dev=live]. No reader of `s_user_kaba` / `s_kaba` in app/, routes/, database/ or g2gv0 [grep]; only docs and one test mention the name.
3. Use: age unknowable (no timestamps); no evidence of use: no reader, no log, no event.
4. Breaks: nothing known; the assistant's job-role skill helper would stay on its `/table_data` branch.
5. HIDE FIRST for the route (stop the assistant calling it), KEEP the two tables (a lookup nobody reads costs nothing; no DROP).
6. Smallest change: remove the id branch in hp-api.ts:156-158; later routes/web.php:271.
### L15 The per-framework weights screen after FO8: GET/PUT /studio/weights, GET/PUT /frameworks/{id}/weights, GET/PUT /studio/weighting-config
1. `routes/api.php:923-927, 953-954`; writes carry the `capgate ...@edit` lock [frozen]. FO8's real weights live elsewhere (`GroupWeightStore`, `s_competency_settings`, `routes/api.php:936-938`); GroupWeightStore.php:17-18 states the old table is "the legacy screen's and nothing in the engine ever read them". Front end: `getWeights` still runs on every Framework open (use-competency-studio.ts:159, 167) but the result is not drawn; `saveWeights` has no UI caller; `/frameworks/{id}/weights` and `weighting-config` have no front-end caller at all [grep].
2. `s_competency_framework_weights`: 15 rows, tenants 1 (6) and 3 (9), 6 non-zero [dev=live]; `weighting` settings scope: 0 rows. One real reader: AssessmentCycleController.php:926 takes `target_threshold` (default 80) from the `weighting` scope.
3. Use: no write since 29 Jul 2026: tenant 1's 6 rows carry one seed stamp (11:42:17), tenant 3's 9 were saved by user 6 (1 activity row `updated_framework_weights`) [dev=live].
4. Breaks: nothing on a screen; the cycle report keeps its default 80.
5. RETIRE NOW the two weight route pairs; HIDE FIRST for `weighting-config` (a cycle reads its default).
6. Smallest change: routes/api.php:923-924, 953-954 (+ fixture lines); drop `getWeights` from the load (use-competency-studio.ts:159-167). Tables stay.
### L16 Two more writers with no screen: /competency/competencies and POST /gemini/save-jd
1. `routes/api.php:830-832` (gates `competency-library@add / @delete`) -> CompetencyController writes a flat SKILL row into `s_users_skills` (CompetencyController.php:89-146); only comments in the front end mention it (cm-competency-library.tsx:257, definitions.ts:6) [grep]. `routes/api.php:2162` (`api.token`) -> SaveJDController writes `s_user_skill_jobrole` (SaveJDController.php:408-435); no caller in g2gv0 (only `/gemini/analyze-jd` is used) [grep]. (`/competency/definitions` is NOT legacy: the new composer and role panels call it.)
2. Same tables as L1 and the skill library (`s_users_skills`: tenant 6 129, tenant 7 76) [dev=live].
3. Use: `/competency/competencies` has no caller. `s_user_skill_jobrole` took three bulk loads in 2026: 19 Jun tenant 13 (2,582 rows, no creator), 25 Jun tenant 14 (5,082, user 44), 1 Oct tenant 7 (3,463 rows in 33 seconds, user 1) [dev=live]; I did not trace which route or script made them (unverified), so I cannot say save-jd was or was not the one.
4. Breaks: nothing known; the Capability Library "Skill" tab writes through `/competency/library/skills` (a different route).
5. RETIRE NOW `/competency/competencies`; DECIDE `save-jd` (an external JD tool might call it; I could not see outside callers).
6. Smallest change: routes/api.php:830-832 (+ fixture lines); for save-jd ask the owner first.

## Checked and left out (no retirement proposed)
`CapabilitySources.php:167-205` reads the skill LIBRARY tables, not the matrix: nothing to do. `LmsSeedCapabilityLoop` is `app/Console/Commands/LmsSeedCapabilityLoop.php` (not under Services) and uses only the new tables (:82, :133): out of scope. `JobRoleMergeService` and `JobrolesBackfillIds` move legacy rows on a role merge: maintenance, must keep. Not examined: the older web/Blade library controllers (`skillLibraryController`, `jobroleLibrary1Controller`, `AJAXController`, `jobrolecontroller`, `SkillDevelopmentController`, `SkillDashboardController`) and the `hpbrain_*` tables; they touch the same old tables and need their own look. Web routes outside `/competency*` are not in the frozen list.

## Table for the owner
| Item | Recommendation | Users affected | Reversible? | Order |
|---|---|---|---|---|
| L4 old matrix writers, no screen | RETIRE NOW | none visible | yes (git revert; rows stay) | 1 |
| L1 role-mapping cell write | RETIRE NOW | none visible (last person to use it: 1 user, 20 Aug) | yes | 2 |
| L15 per-framework weights routes | RETIRE NOW (config: HIDE FIRST) | none visible | yes | 3 |
| L16 /competency/competencies | RETIRE NOW (save-jd: DECIDE) | none visible | yes | 4 |
| L2 legacy matrix + export | HIDE FIRST | everyone who opens Framework (export only) | yes | 5 |
| L3 "Job Roles Mapped" KPIs | HIDE FIRST | everyone who opens Framework | yes | 6 |
| L6 old matrix on profiles + History tab | HIDE FIRST | 7 people in tenants 1-3 | yes | 7 |
| L9 old KPIs and reports | HIDE FIRST (repoint the AI first) | the AI assistant | yes | 8 |
| L14 /get-kaba | HIDE FIRST (tables KEEP) | the AI assistant | yes | 9 |
| L13 KASA leftovers | KEEP identifiers; reword 6 comments | none | yes | 10 |
| L11 assessment request | KEEP route (PL5 depends); drop dead FE function | none | yes | 11 |
| L12 skill detail old cards | KEEP | every skill drawer | yes | none |
| L8 plan and path guidance arm | KEEP for now | plan and path viewers | yes | 12 (after PL3/FO9) |
| L5 Directory "Jobrole Skill" tab | DECIDE | HR using the tab (none since Jan) | yes | owner |
| L7 profile Career tab count | DECIDE | profile viewers | yes | owner |
| L10 assessment counters / campaigns | DECIDE | dashboards, 2 tenants | yes | owner |

## Questions only the owner can answer
1. Keep the Directory "Jobrole Skill" confirm tab (L5)? It is the last live writer of the old matrix. 2. Keep assessment campaigns (L10) and build a real "request a rating" (L11)? 3. May the AI assistant's six old reports (L9) be repointed to the one engine before the old routes close? 4. Is anything outside this repo calling `/gemini/save-jd` (L16)?
