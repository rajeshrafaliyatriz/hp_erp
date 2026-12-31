# PROGRESS-S1: close the open doors, one overdue rule, Grade on the employee, tasks linked to duties

Session S1 of four. Owner: Milan (his messages in the session beat this file; extra asks are done and logged as "extra"). Repos: hp_erp on `Milan-2`, g2gv0 on `milan1`, one shared tree each. Started 30 Dec 2026.
Resume rule: read `00-CONTRACT.md`, `S1-security-and-tasks.md`, this file, then the "Next step" line at the bottom. Evidence tags: verified (ran) / read in source / inferred / unverified.

## Original requirements (pointers, not copies)

- `Docs/week-2026-12-28/00-CONTRACT.md` (rails: nothing on the live DB without Milan's "go"; nothing sent to a real person; only my own paths through the private-index commit tool; no secrets anywhere) and `S1-security-and-tasks.md` (items A, C, D, B). Source of the tasks: `G2G_Audit_and_Week_Plan_2026-12-28.xlsx` rows 1, 5, 8, 12.
- Working prompt (deeper, not bigger): measure the old behaviour first from the rawest source; make the smallest change that reaches the goal and look behind each door; prove it with something outside my own code; ship each item alone; update this file. Cut polish before correctness. About four minutes of tests per item.
- Reply to Milan in simple Gujarati in English letters, picture first, one recommendation, end every message with one status line and a rough percent.

## Plan (order A, C, D, B)

| Item | What | Est. | Status |
|---|---|---|---|
| 0 | Progress file, evidence folder, baselines, own servers | 45 min | done |
| A | Close the AI and data routes (6 web routes + editor + imports + Next routes + webhooks + secrets) | 6.5 h | SHIPPED: hp_erp `83720fccd` (comment on PR #730), g2gv0 `3f5428f9` (PR #520); Milan merges both together |
| C | One overdue rule `TaskOverdue`, places switched, decision page | 4 h | SHIPPED: hp_erp `614a03a1f` + `a0a4fbdbe` (PR #731), g2gv0 `dc270ae0` (comment on #521); Milan merges and answers four yes / no questions |
| D | Grade on Add / Edit Employee (written to `org_designation.level`) | 4 h | SHIPPED: hp_erp `9dcd2d889` (comment on PR #731), g2gv0 `59eaa384` (comment on #521); an HR person checks one example |
| B | Duty links: suggest, edit, proposals, approve | 4.5 h | built and proved (matcher by helper H1, API, Assign Task hints, Duty links tab, dry-run command); shipping |

Sub-steps: A1 inventory, A2 back end, A3 tests, A4 front end, A5 secrets and records, A6 proof. C1 table, C2 rule, C3 switch places, C4 triggers, C5 proof and decision page. D1 baseline, D2 back end, D3 front end, D4 proof. B1 matcher and measurement, B2 API, B3 Assign Task, B4 old-task proposals, B5 proof.
Cut order if time runs short: Duty links tab polish; `throttle`, `mcp/health`, `voice/*`, `mcp/capabilities`; Next-route ratchet; tenant scope of `queryBusinessData`; rule switches beyond the five biggest places; front-end `overdue.ts`. Never cut: the six locks and tests, `getSupervisor` / `ckeditor` / `eval` / key fixes, the rule class with the oracle, the Grade before / after proof, "no link written without a person".

## Item log

| Item | Status | Evidence tag | Commit | Waits for Milan |
|---|---|---|---|---|
| 0 | done | verified | with A | |
| A1 inventory | done: `_evidence/S1/open-doors.md` | verified (route table run), read in source (Next files) | with A | |
| A2 back end | done | verified (probe-before / probe-after on a CSRF-real server) | with A | rotate keys; hit counter after deploy; the webhook question |
| A3 tests | done: Security 101 OK (49 new), Feature+Unit 15 OK | verified | with A | |
| A4 front end | done: 8 Next routes + 2 callers + webhook removed; `node --test` 7 new OK, lib/task suite 565 OK | verified | with A | |
| A5 secrets | done in the untracked `.env` (see below) | verified | n/a (not tracked) | rotate in Supabase / Vercel |
| A6 proof | done | verified | with A | |
| C1 table | done: `_evidence/S1/overdue-places.md` (17 back-end rows in 11 files, 3 front-end places, what stays and why) | verified (old definitions run on org 6), read in source | with C | |
| C2 rule | done: `TaskOverdue` (PHP form + SQL form + helpers), `lib/task/overdue.ts`, one shared boundary table (29 cases) | verified (`TaskOverdueTest`, `TaskOverdueSqlTest`, `lib/task/overdue.test.ts`: 34 OK) | with C | |
| C3 switch places | done: 11 back-end files, 5 front-end files | verified (359 back-end tests OK, 103 Security OK, front-end tests OK, tsc 19 errors none mine) | with C | |
| C4 triggers | helpers only (`becameOverdueOn`, `isNewlyOverdue`, `triggerKey`); no sweep, because S4 chose `development_plan.overdue` for the first workflow and nothing consumes `task.overdue` | read in source (`PROGRESS-S4.md` D6) | with C | |
| C5 proof + decision page | done: the helper agrees on 667 ids (sha256 `a4cc8e71...`), `DECISION-overdue-rule-owner.md` | verified | with C | four yes / no answers (all recommended yes) |
| D1 baseline | done: `_evidence/S1/grade-before-org2.csv`, `grade-before-org6.csv` (ids and numbers): neither organisation has a ladder on dev, so every answer is the default and nobody holds a grade | verified (the real engine, dev, read-only) | with D | |
| D2 back end | done: `EmployeeGrade` service, `grade` in rules / store / update / `checkReferences` / `referenceData` (HR and administrators only) / `show` + update answer (`grade_code`, `grade_text`), audit event `employee.grade_changed` + History group "Job" | verified (`EmployeeGradeTest` 11 OK) | with D | |
| D3 front end | done: Grade box in the Add sheet (Employment step, review row, "grade could not be saved" notice) and the Edit drawer (Work part); drawn only when the organisation has a ladder; sends the code, `""` clears | verified (`employee-grade.test.tsx` 13 OK; drawer and Add-sheet tests 105 OK; eslint clean on my lines; tsc 19 errors none mine) | with D | |
| D4 proof | done: the real route on dev data inside a rolled-back transaction: organisation 2 (44 people) and 6 (21): exactly one person's probation / notice answer differs; row counts, audit entries, policy versions and tokens back to what they were; live `org_designation` columns compared (same as dev; no unique index on `user_id`) | verified | with D | one HR person checks the worked example in `GRADE-on-employee-S1.md` |
| B1 matcher + measurement | done by helper H1: `DutyMatcher` (words, no model) and the hit-rate against the 645 existing links of org 6: only 153 of 645 titles share a word with their duty, so it is a near-duplicate finder; at 0.50 it is right 18 of 20 (90%), at 0.40 21 of 27 (78%) | verified (the real data, read-only; I re-read the table and ran the helper's 12 tests) | with B | |
| B2 API | done: `GET duty-suggestions`, `GET duty-link-proposals`, `POST .../approve`, `POST .../skip` (new route file + provider), Edit Task `jobrole_task_id` (sent only), legacy `PUT /task/{id}` keeps only an own-organisation duty, 3 audit events | verified (`DutyLinksTest` 12 OK) | with B | |
| B3 Assign Task | done: hints under a typed title for ONE person (Attach / Ignore), the attached duty travels with the task while title and person are unchanged. Edit Task screen has no box for the duty yet (back end only) | verified (`duty-links.test.tsx` 14 OK) | with B | |
| B4 old tasks | done: dry-run command `tasks:duty-link-proposals --org=6` and the "Duty links" tab (Approve / Skip / tick several); on org 6 the real service proposes **10 of 998** at 0.50 | verified (dev, read-only: `_evidence/S1/duty-proposals-org6.csv`) | with B | one manager checks the 10 |
| B5 proof | done: +1 link +1 audit entry per approval, +0 for the second; refusals 403 / 404 / 422 write nothing; looking writes nothing | verified | with B | |

### A: what was measured (verified, `Docs/week-2026-12-28/_evidence/S1/probe-before.txt` and `probe-after.txt`, my own server on 8011, APP_ENV=staging so CSRF is real, every sending switch forced off, one 3-hour dev token for user 28 minted and deleted in the same command)

| Call | Before | After |
|---|---|---|
| POST gemini_chat, no token | 419 CSRF mismatch | 401 Token not provided |
| POST gemini_chat, fake token | 419 | 401 Invalid token |
| POST gemini_chat, GOOD token | **419** (the Assign Task autofill fails on any server that is not APP_ENV=local) | **200** `{"ok":true}` (a real Gemini call; autofill works) |
| GET AIassignTask / AICourseGeneration / gammaContent, no token | 200 `status 0` / 400 / 422 | 401 / 401 / 401 |
| GET DeepSeekChat, no token | 401 (its own inside check) | 401 |
| GET getSupervisor, no token | **200 with name, e-mail and mobile** | 401 |
| GET getSupervisor, good token, own organisation | 200 | 200 (Assign Task's observer suggestion is unchanged) |
| GET getSupervisor / AIassignTask, org-6 token naming another organisation's person | 404 / 200 `status 0` | 404 `User not found` / 404 `Employee not found` |

Route table (`route:list --json`, 3,354 routes): routes with no login or role gate 674 before, 660 after (the 6 routes + 2 editor routes + 6 import routes are closed). The unscoped leave-analytics SQL reads leave rows of 4 organisations in 2026 (org 3: 40 rows / 7 people, org 6: 3, org 99501: 2, org 19: 1): a login alone would have left that leak.

## Decisions (Decision: ..., because ...)

- Decision: lock `gemini_chat` and its five neighbours with the existing `api.token` gate on the ROUTE (not inside `geminiChat`), because `AICourseGeneration` and `GammaContentGeneration` call `geminiChat` internally without a token (read in source).
- Decision: exempt `gemini_chat` from CSRF (the route authenticates by token only), because the web group runs CSRF before `api.token`: measured on a CSRF-real server, a signed-out POST, a fake token AND a good token all answered 419 (verified). This also repairs K12's call (same path, Bearer only).
- Decision: the five AI routes and `getSupervisor` carry `LegacyRouteHitCounter` first, because it is the repo's own tool for "does anything outside the repositories call this" and nothing else can answer that (read in source).
- Decision: the editor upload and the six import routes get `['auth','session']` (the Blade group's login check), because every caller is a signed-in Blade page (grep: only `resources/views/lms|HRMS|front_desk|import`), and an anonymous caller could upload any file type or park a CSV and insert it into a table (read in source).
- Decision: `AIassignTask` is locked and its `eval()` removed (JSON parsed by `App\Support\AiTaskReply`), but its write leg is NOT repaired: it hands a plain `Request` to `taskController::store(StoreTaskRequest)` and cannot run (read in source). No caller exists anywhere; recommend deleting it next week (Milan).
- Decision: `mcp/queryBusinessData` is switched off (403 after sign-in) instead of locked, because its SQL (`WHERE 1 = 1`) reads other companies' employee names (measured: 4 organisations) and no screen calls it; `MCP_BUSINESS_DATA_ALL_COMPANIES=true` turns it on for a one-company install. The AI chat's own MCP tool path has the same unscoped SQL: AI work, left for Milan to decide.
- Decision: the legacy `PUT /task/{id}` webhook address leaves the code; `services.n8n.task_update_webhook` (N8N_TASK_UPDATE_WEBHOOK_URL), default OFF, because it sent the whole task row of every organisation to one n8n address on a dev host with a 5-second wait (read in source). Milan's answer can switch it on.
- Decision: the browser webhook is deleted, because the server already posts to the organisation's webhook when a task is made (`services.n8n.task_webhook`, `LegacyTaskController`), so the browser call was a duplicate to a TEST address.
- Decision: the ratchet reads the router directly, not the `route:list` command, because the command reflects on every controller and another session's unfinished route (`CourselessTopController`, S3) stopped it for everybody (verified once).
- Decision: the grade is written as the step's WORDS into the first non-deleted `org_designation` row, because `HireTerms` and promotions already write words and `DbSubjectFacts::grades` reads the first row (read in source).
- Decision: a due date lasts to the end of that day in the organisation's time zone and `time_end` is not used, because all 16 back-end places already read "due today = not overdue" and no place compares `time_end` (read in source).

## Extra (beyond the brief, found by the open-door inventory)

- `getSupervisor` (PII, called by Assign Task), `POST ckeditor` + `ckeditor/create` (anonymous upload), the six `import_*` routes, `ai/chat` (trusted userId / role / organisation / token from the body), `voice/*`, `mcp/capabilities`, `mcp/health` (answered the database host, port, name and user), the literal Gamma key in `AJAXController` (3 places), the token written to the error log by `AICourseGeneration`, the first 10 characters of a shared Gemini key in an error body, the second task webhook in the legacy `PUT /task/{id}`, `GammaContentGeneration` taking organisation and user from the request.
- Frozen for next week (ratchet list): `api/get-standard-list` and four sibling lookups, `skill_dashboard` (7 routes), `getSkillCompetency`, `getUsersMappings`, `collectsct`, `menuLevel2`, `neo4j-test`, `studentLists`, `ajax_checkEmailExist`, and 631 `api`-group routes with no route-level gate.

## Modified files (A)

hp_erp: `routes/web.php`, `bootstrap/app.php`, `config/services.php`, `app/Http/Controllers/AJAXController.php`, `app/Http/Controllers/CkeditorFileUploadController.php`, `app/Http/Controllers/front_desk/taskController.php`, `app/Http/Controllers/Api/Account/AccountController.php` (one column added to `me`), new `app/Support/AiTaskReply.php`; tests: new `tests/Security/DirectCallers/GroupSAiRoutesTest.php`, `tests/Feature/OpenRoutesRatchetTest.php`, `tests/Feature/CkeditorUploadTest.php`, `tests/Unit/AiTaskReplyTest.php`, `tests/Fixtures/open_routes.txt`; evidence: `_evidence/S1/open-doors.md`, `probe-before.txt`, `probe-after.txt`.
g2gv0: `app/api/ai/chat/route.ts`, `app/api/conversation/history/route.ts`, `app/api/mcp/{queryBusinessData,capabilities,health}/route.ts`, `app/api/voice/{synthesize,transcribe}/route.ts`, `lib/crm/request-auth.ts`, `lib/ai/conversation/verified-context.ts` (new), `lib/ai-core/runtime.ts`, `components/shell/gtg-app-shell.tsx`, `components/domain/task/create-task-modal.tsx`; tests: new `lib/ai/ai-routes-signed-in-only.test.ts`, changed `lib/task/priority-screens.test.tsx`.
Not in git: the Supabase service-role line removed from g2gv0's untracked `.env`.

## Issues and fixes

- The existing source-text test `lib/task/priority-screens.test.tsx` asserted that the browser webhook carried the held priority key; the webhook is gone, so it now asserts that nothing in the form posts the task to an outside address (fixed).
- `GroupSAiRoutesTest`: the snapshot was taken before the bad-token fixtures were created (36 false failures on the first run); order fixed (verified: 101 Security tests OK).
- A first ratchet used `route:list`, which broke on another session's route to a controller that does not exist yet; rewritten to read the router (see Decisions).
- ESLint on my front-end files: 3 errors, all in lines I did not touch (`gtg-app-shell.tsx:358` impure call during render; `create-task-modal.tsx:533` set-state-in-effect). Left alone.
- The existing test `GroupYSourceGuardTest` pins `AJAXController` to 4 resolver lookups and 1 plain one: unchanged (I added no lookup).

## Test and verification results

- `tests/Security/DirectCallers/GroupSAiRoutesTest.php` + `GroupYSourceGuardTest` + `GroupYAjaxTest`, isolated bootstrap: OK (101 tests, 355 assertions).
- `tests/Feature/OpenRoutesRatchetTest`, `CkeditorUploadTest`, `LegacyRouteHitCounterTest`, `tests/Unit/AiTaskReplyTest`: OK (15 tests, 89 assertions).
- g2gv0 `lib/ai/ai-routes-signed-in-only.test.ts`: 7 of 7 OK; `lib/task/*.test.ts*`: 565 tests OK after the one assertion above was updated.
- `tsc --noEmit` on g2gv0 (whole project, 4 min 47 s, for the record; `next.config.mjs:45-47` keeps `ignoreBuildErrors: true` until March): **22 errors in 9 files**, none in a file I changed: `.next/types/validator.ts` 6 (generated), `lib/signals/outreach-model.ts` 3, `lib/signals/outreach-filters-model.test.ts` 3, `lib/automation/ready-made.test.ts` 3, `lib/signals/outreach-filters-people.test.tsx` 2, `lib/signals/outreach-filters-companies.test.tsx` 2, `lib/signals/signal-parts.test.tsx` 1, `components/domain/hrms/hrit/leave-management/leave-configuration/components/LeaveTypesTab.tsx` 1, `components/domain/help-guides/help-guide-registry.test.tsx` 1 (verified, measured 30 Dec 2026 with other sessions' uncommitted files in the tree).
- Other `NEXT_PUBLIC_` names in g2gv0's `.env` (names only): `API_BASE_URL_DEV`, `API_BASE_URL_PROD`, `HP_API_URL`, `SUPABASE_URL`, `SUPABASE_ANON_KEY`; `NEXT_PUBLIC_SUPABASE_SERVICE_ROLE_KEY` is no longer in `.env` (no source used it; `git log -S` found it in no commit; the whole Supabase block is unused: no `createClient` anywhere).

### C: what was measured (verified; `_evidence/S1/overdue-places.md`, `overdue-before-org6.txt`, `overdue-after-org6.txt`, `overdue-rule-run-org6.txt`, `overdue-oracle-agreement.txt`; organisation 6 on the dev database, read-only, 30 Dec 2026, 1,643 live tasks)

| Question | Answer |
|---|---|
| How many tasks did the old definitions call overdue? | 555 (My dashboard), 560 (nightly gate), 666 (HR tile, this year), 671 (most places), 667 (calendar). Three words made the difference: ON HOLD (4 tasks), a blank status (111), the day (server UTC day, never the organisation's). |
| How many does the rule call overdue? | **667**, by the PHP form and by the SQL form (the two id lists are identical). |
| Does anything else agree? | A helper given only the plain words wrote its own query and returned the same 667 ids (sha256 `a4cc8e71...` for both lists). |
| Did anything become late recently? | No: none in the last 30 days; the oldest has been late 343 days. A future trigger must use `isNewlyOverdue`. |
| Was the `TaskWorkflowDetector` right before? | It counted ON HOLD as late; now it does not (3 of 8 open tasks in its fixture instead of 4). |

## Decisions (C)

- Decision: the due date lasts to the end of that day in the organisation's time zone (`TenantClock`), because every old place read "due today = not late" and none used the organisation's day (an Indian organisation flipped at 05:30).
- Decision: ON HOLD / ON-HOLD is paused, not late, because the calendar and the Gantt already said so and a paused task's clock is stopped (the owner is asked to confirm, question 1 of `DECISION-overdue-rule-owner.md`).
- Decision: a blank, missing or unknown status is open, because the rest of the code reads a blank as PENDING; the rule can only under-state, never over-state.
- Decision: the academic year (SYEAR) is a scope each screen keeps, not part of the verdict, so the HR tile (662) and My dashboard (551) stay smaller than the company-wide 667.
- Decision: `time_end` and the SLA are not part of the rule, because no old place compared them and the SLA only fills a due date at creation.
- Decision: the Gantt feed keeps the server's day for its own "today" (the verdict is the rule's), because the organisation's day costs one more query and `GanttQueryBudgetTest` / `GanttFeedBudgetTest` pin the feed's queries (8 to 13).
- Decision: no `tasks:scan-overdue` sweep, because `PROGRESS-S4.md` (D6) shows the first workflow uses `development_plan.overdue` and nothing consumes `task.overdue`; `isNewlyOverdue` and `triggerKey` are ready for the day something does.
- Decision: the extension request's "overdue at request" stays, because it is a snapshot on the request's own date, a different question.
- Decision: the front end's `lib/task/overdue-cases.json` is a byte-identical copy of `tests/Fixtures/overdue_cases.json` and its test pins the sha256, because a cross-repository fixture cannot be shared by reference; a change to one must change the other.

## Modified files (C)

hp_erp: new `app/Services/TaskManagement/TaskOverdue.php`, `tests/Fixtures/overdue_cases.json`, `tests/Unit/TaskOverdueTest.php`, `tests/Feature/TaskOverdueSqlTest.php`; switched `app/Services/Dashboard/WorkforceMetricsService.php`, `app/Services/Dashboard/MeDashboardService.php`, `app/Http/Controllers/Api/TaskManagement/ReportController.php`, `WorkspaceController.php`, `DependencyController.php`, `app/Services/TaskManagement/WorkstreamRollup.php`, `GanttFeedService.php`, `app/Domain/Intelligence/Detectors/Hr/TaskWorkflowDetector.php`, `app/Services/Readiness/ReadinessGateRecomputer.php`, `app/Domain/AI/Examples/Sources/TaskSources.php`, `DashboardSources.php`; tests edited on purpose (ON HOLD is paused): `tests/Feature/TaskDashboardQuickFiltersTest.php`, `tests/Unit/Intelligence/Central/TaskWorkflowDetectorTest.php`; docs `DECISION-overdue-rule-owner.md`, `_evidence/S1/overdue-*`, `_evidence/S1/tools/overdue-*.php`.
g2gv0: new `lib/task/overdue.ts`, `lib/task/overdue-cases.json`, `lib/task/overdue.test.ts`, `lib/task/overdue-screens.test.ts`; switched `components/domain/task/calendar-event-mapping.ts`, `components/domain/task/task-detail/date-utils.ts` (`dueBadge` third argument), `properties-list.tsx` (`DueChip` `paused`), `task-detail-panel.tsx`, `components/domain/task/task-workspace.tsx`, `lib/gantt/layout.ts` (`isOverdueOn` words).

## Issues and fixes (C)

- Pinned expectations said an ON HOLD task is overdue (quick-filter chip `[1,5]`, detector counts 4, role scopes 4/5/5/6, the reference list, the person count "3 person(s)"); all changed on purpose to the new rule and the reason written beside each.
- The first full run of the switched tests died on a PHP fatal in another session's untracked file (`AutomationsSwitchOnTemplate::run()` was private; S4 fixed it at 12:02): not mine, not touched; re-run after the fix.
- A shell command with two here-documents would not parse (twice); the front-end files were written with the editor tool instead. Nothing had run, so nothing was lost.

## Test and verification results (C)

- Back end (one run through the shared lock, 359 tests, 2,337 assertions): `TaskOverdueTest`, `TaskOverdueSqlTest`, GroupOverview, Ongoing* (4 files), WorkspaceOngoingAndVisibility, TaskDashboardQuickFilters, MyTasksTodayGroups, DeadlineExtensionApi, MyTalentOnboarding, Ws011 / Ws012, the five Gantt feed tests (budgets included), DependencySchedulePin, TaskPriorityWordsWritePaths, MeDashboardOwnReviewHeldBack, TaskWorkflowDetector (+Ongoing), OnboardingProbationDetector, DependencyScheduleRules, WorkstreamHealth: all OK after the expectation above was fixed (re-run of `TaskWorkflowDetectorTest`: 15 OK). Security `GroupXTaskManagementTest` 77 OK, `GroupXSourceGuardTest` 26 OK.
- Front end: `lib/task/overdue.test.ts` 34 OK (29 table rows, the hash, 4 word tests), `lib/task/overdue-screens.test.ts` 7 OK, `lib/gantt/layout.test.ts` and `lib/task/calendar-ongoing.test.ts` OK (88 together with the first file); `tsc --noEmit`: 19 errors, none in a file I changed (22 before; the 3 in `lib/automation/ready-made.test.ts` were fixed by S4).

### D: what was measured (verified)

| Question | Answer |
|---|---|
| Where does a grade live? | `org_designation.level`, the first non-deleted row of the person (one row per person; no unique index on `user_id`, on dev and on live). `DbSubjectFacts::grades` reads it; `HireTerms` and a promotion write the grade's WORDS there. |
| Who reads a grade today? | Only Probation and notice (and the Master Setup preview). Nothing else; it moves no money. |
| Does the ladder exist on dev? | No: organisations 2 and 6 have 0 steps, so the box stays hidden there until HR saves a list; 5 people of organisation 2 hold words such as "Board of Director" in `level` (kept in the audit entry when replaced). |
| Does giving one person a grade change anyone else? | No: on organisation 2 (44 people) and 6 (21) the engine's answer differs for exactly one person (6 months / 30 days becomes 3 months / 45 days), by the real route and middleware, rolled back. |
| Are two saves at once safe? | The person's `tbluser` row is locked first (the pattern of the Employee record's level and responsibilities); the same grade twice is 1 row and 1 audit entry. A true two-process run was not done (sequential only). |

## Decisions (D)

- Decision: no `tbluser` column and no migration, because the readers already look at `org_designation.level` and a column on `tbluser` would be writable from the legacy forms and the CSV with no ladder check (owner decision D37).
- Decision: the grade's WORDS are written (not the code), as the offer and a promotion already do; a later rewording of a step stops matching older rows, which already holds for every existing row.
- Decision: `grade` carries the CODE; the server refuses a code that is not on the organisation's ladder today, and an organisation with no list gets one plain sentence for HR; clearing (empty) is always allowed.
- Decision: HR and administrators only: the ladder in `reference-data` and `grade_code` / `grade_text` in `show` are sent only to them (both routes are open to any signed-in person).
- Decision: the designation words on the row are not touched and a new row gets an empty designation, as `HireTerms` does for a posting without one: choosing a grade is not choosing a designation.
- Decision: words on a person's row that name no step are shown ("Not on your list: Board of Director") and replaced only when a grade is chosen; "No grade" cannot wipe them, because the form compares with what it loaded.
- Decision: a new person is made first and the grade written after, in its own transaction; if that write fails the answer says `grade_saved: false` and the person exists (like `schedule_saved`).
- Decision: the audit entry is `employee.grade_changed` (words before and after), written in the same transaction as the change, listed under "Job" in the Employee record's History.

## Modified files (D)

hp_erp: new `app/Services/People/EmployeeGrade.php`, `tests/Feature/EmployeeGradeTest.php`, docs `GRADE-on-employee-S1.md`, `_evidence/S1/grade-*` and `_evidence/S1/tools/grade-*.php`; changed `app/Http/Controllers/HRMS/EmployeeDirectoryController.php` (rules, store, update, checkReferences, referenceData, show, two small helpers), `app/Domain/Audit/Catalogue/People.php` (one event), `app/Domain/EmployeeRecord/HistoryGroups.php` (group and title).
g2gv0: new `lib/organization/employee-grade.test.tsx`; changed `services/organization/employee-directory.ts` (types), `components/domain/organization/edit-employee/profile/{profile-model,employee-model,lists-model,work-section,profile-tab}.ts(x)`, `components/domain/organization/employee-directory-parts/add-employee-sheet.tsx`, `lib/organization/employee-drawer-kit.ts` (a ladder for the tests), `lib/organization/employee-profile-model.test.ts` (the field count 24 to 25 and the lists shape, both because a field was added).

## Issues and fixes (D)

- The first run of `EmployeeGradeTest` failed on a table the directory's read asks for (`user_preferences`) and on the shape of the audit payload (`field_key`, `old_display`, `new_display`, not `old`/`new`): the test world and the helper were fixed, not the code.
- The first dev run found no person without a grade row except the administrator, and `role_key` is empty on some rows: the proof now reads roles the way the product does (`RoleKey`) and lets the administrator be person A when nobody else qualifies; organisation 6 covers the insert path.
- A first Python edit aborted on a regular-expression escape inside a quoted string (nothing written); redone with the editor tool.
- ESLint reports one error in `add-employee-sheet.tsx:166` (`setStep(1)` in an effect): not my line, left alone (it was there before).

## Test and verification results (D)

- `tests/Feature/EmployeeGradeTest.php`: 11 OK (96 assertions). The neighbours (the nine grade tests, onboarding grade, hire terms, the whole Employee record folder, the whole Audit unit folder, the directory's role and experience tests) were run together with it: **922 tests, 9,330 assertions, all OK** (13 min 52 s through the shared lock).
- Front end: `lib/organization/employee-grade.test.tsx` 13 OK; with `employee-profile-model`, `employee-profile-draft`, `employee-drawer-shell`, `employee-drawer-tabs`, `lib/fields/add-employee-sheet`, `lib/hrms/add-employee-schedule` and `closure-fe1-add-employee-gender`: 105 OK.
- `tsc --noEmit`: 19 errors in 8 files, none of them mine (the same 19 as after item C). `eslint`: clean on every file I changed except the one old line above.

### B: what was measured (verified; `_evidence/S1/duty-match-hitrate-org6.txt`, `duty-proposals-org6.csv`; organisation 6 on the dev database, read-only)

| Question | Answer |
|---|---|
| How many tasks carry a duty today? | 645 of 1,643 (the audit's "21 of 1,683" was wrong); 998 have no duty and an assignee; 628 of the 645 have a title that differs from the duty's words. |
| Can the matcher reach the true duty at all? | Among the duties of the assignee's own roles: 642 of 645 (99.5%). |
| Does wording find it? | Only 153 of 645 titles share even one word with their duty. The 645 links point to 73 duties (top 20 hold 83%): loose links, not title copies. |
| How right is it where it speaks? | 0.50: first suggestion right 18 of 20 (90%), 3.1% of tasks. 0.40: 21 of 27 (78%), 4.2%. 0.30: 60% right. 0.20: 25% right (not shown to anybody). |
| How many proposals for the old tasks? | **10 of 998** at 0.50 (4 people, 4 duties); 29 at 0.40; 96 at 0.30. |
| A stronger signal? | The duty a person is linked to most often is right for 54% of their tasks and in their top three for 80%; not built (it repeats past links): question 1 in `DUTY-LINKS-S1.md`. |
| The candidate rule | Duties of the assignee's own roles (`jobtitle_id` + every id in `allocated_standards`). On dev organisations 3 and 1 only 31% and 27% of the existing links are to a duty of a role the assignee holds, so for them the rule, not the matcher, is the ceiling. |

## Decisions (B)

- Decision: nothing is linked on its own: suggestions and the list only READ; a link is a person's POST naming the task and the duty, one transaction, one audit entry, and a task that already has a duty is never overwritten, because a wrong link attaches somebody else's procedure and looks normal.
- Decision: two cut-offs, 0.40 for the hint a person may ignore and 0.50 for the manager's list, because the hit-rate table says 78% and 90% right there and 60% at 0.30.
- Decision: the candidates are the duties of the assignee's roles (both columns, all ids), by using `ResolvesTaskDuty::assigneeRoleIds` as it is, so the three creation paths and this one cannot disagree.
- Decision: managers and HR only (`SubjectAuthority::TASK_PRIVILEGED`), and only for people the caller reaches (`PerformanceTeam`): HR and executives everybody, a line manager their team; another organisation's task is 404, somebody else's team 403, a plain employee 403.
- Decision: a skip is an audit event, not a table; the list leaves out tasks with a skip event.
- Decision: the Edit Task API writes the duty only when `jobrole_task_id` is sent (the form never sends it; it is a full replace of the other fields), and `null` removes it.
- Decision: linking an old task does not copy the duty's skills into it (a second write nobody approved); question 2 in `DUTY-LINKS-S1.md`.
- Decision: one person per suggestion (several assignees: none), because a duty belongs to a role.
- Decision: the helper's one deviation from my formula stays: a title word no candidate duty uses weighs a quarter of the heaviest word (41 right of the 60 most confident tasks against 35, better in 98% of 300 resamplings).

## Modified files (B)

hp_erp: new `app/Services/TaskManagement/DutyMatcher.php` (H1), `DutyLinks.php`, `app/Http/Controllers/Api/TaskManagement/DutyLinksController.php`, `app/Console/Commands/TasksDutyLinkProposals.php`, `routes/duty_links.php`, `app/Providers/DutyLinksRoutesServiceProvider.php`, `tests/Feature/DutyLinksTest.php`, `tests/Unit/DutyMatcherTest.php` (H1), docs `DUTY-LINKS-S1.md`, `_evidence/S1/duty-match-hitrate-org6.txt`, `duty-proposals-org6.csv`, `tools/duty-match-eval.php` (H1), `tools/duty-proposals-dry-run.php`; changed `bootstrap/providers.php` (one line), `app/Domain/Audit/Catalogue/TaskManagement.php` (three events), `app/Http/Controllers/Api/TaskManagement/LegacyTaskController.php` (the duty on update), `app/Http/Controllers/front_desk/taskController.php` (the ownership guard on the legacy PUT).
g2gv0: new `services/task/duty-links.ts`, `components/domain/task/duty-suggestions.tsx`, `components/domain/task/duty-links/duty-links-view.tsx`, `lib/task/duty-links.test.tsx`; changed `components/domain/task/task-workspace.tsx` (one tab), `components/domain/task/create-task-modal.tsx` (four small hunks; committed as HEAD plus only these, because another session has uncommitted hunks in the same file).

## Issues and fixes (B)

- The suggestions read their inputs from the query string; the first test sent them in a JSON body (a test client habit), so the controller now reads `input()` (query or body).
- The list came back newest first and the first test assumed oldest first; the order is the product's choice (open work first, then the newest), the test compares the set.
- `withHeaders` stays on the test client between requests: the unauthenticated check needed `flushHeaders()`.
- `bootstrap/providers.php` and `create-task-modal.tsx` hold another session's uncommitted hunks: both are committed as HEAD plus my lines only.
- Helper H1 changed one thing in my brief on purpose (the unused-word weight) and said so with numbers; I kept it.

## Test and verification results (B)

- `tests/Feature/DutyLinksTest.php` 12 OK and `tests/Unit/DutyMatcherTest.php` 12 OK (24 tests, 157 assertions). The audit store in the feature test is the real one.
- Front end: `lib/task/duty-links.test.tsx` 14 OK; the whole `lib/task` and `lib/gantt` suites: **1,053 tests, all OK**; eslint clean on the new files (the one error in `create-task-modal.tsx` is an old line: `setState` in an effect).

## Follow-up 30 Dec (Milan, after #731 and g2gv0 #521 were merged): the ladder on live, where else the grade connects, the 667 explained

Milan's message (his words beat the brief): (1) "db3 live kr ane ... [the ladder] add kri de"; (2) "Overdue ... Alag helper e potani query thi e j 667 task id kadhya: aa samjyo nthi"; (3) "biaj modules ma jya grade na filters k connected hova joi e che k nai, check it and fix it". Evidence tags as above.

| Step | What | Evidence |
|---|---|---|
| F1 live look | read-only on db3: 26 organisations; **no ladder and no Probation and notice rule saved anywhere**; `org_designation` 43 rows, all organisation 2 (38 hold the word NULL in `level`), no person with two rows; nothing typed in Mobility / appraisals / postings for organisations 2 and 6 | verified (`_evidence/S1/grade-ladder-before-and-rehearsal-2026-12-30.txt`, `tools/live-grade-look.php`, `tools/typed-grades-look.php`) |
| F2 the ladder | `php artisan master-setup:seed-grade-ladder` (new): the screen's own example G1 to G5 through the screen's own path (normalise, `PolicyStore::append`, `MasterSetupAudit`), dry run by default, `--confirm-live`, one transaction per organisation, never replaces an existing list, `--undo` (empty version, only while the newest version is the starter). Rehearsed on dev and on live inside a rolled-back transaction (counts unchanged), then applied on **dev and live (db3), organisations 2 and 6 only** | verified (`grade-ladder-seed-2026-12-30.txt`: plain SELECTs; 15 command tests, 3 mutations caught) |
| F3 list | Employee Directory: back end `?grade=<code>` or `?grade=_none`, plus `grade_code` and `grade` per row (HR and administrators only, 403 for others, 422 for a code not on the ladder); front end Grade filter, Grade column, Grade in the Export, only with a ladder | verified (`DirectoryGradeFilterTest` 9, 4 mutations; `directory-grade-screen.test.tsx` 8; `grade-filter.test.tsx` 8) |
| F4 hire terms | the panel said the raw `level` text (the word NULL for 38 people of org 2); now `EmployeeGrade::words`; the caption says which lines come from the offer and which are what the person holds now | verified (`EmployeeGradeTest`, hire-terms tests 36) |
| F5 promotion and appraisal | completing a promotion writes the row every reader reads (`EmployeeGrade::placeOnRow`, locked) instead of `first()` of any row; a blank current grade / designation is filled from the record on creating a promotion, and a blank current grade on an appraisal | verified (`EmployeeGradeTest`, `CurrentGradeFilledTest` 8; 5 mutations caught; 680 neighbour tests OK) |
| F6 the 667 | explained to Milan in the chat (no file change) | n/a |
| F7 real-route proof | the real list on real dev data (organisations 2 and 6), rolled back: the list agrees with the Master Setup reader for every row, each filter keeps exactly the reader's people, 422 / 403 as designed, the hire-terms panel says what the Grade box says | verified (`_evidence/S1/grade-list-dev-proof-org2.txt`, `...-org6.txt`, `tools/grade-list-dev-proof.php`) |

### Decisions (follow-up)

- Decision: the ladder is the screen's own example (G1 to G5), because inventing words for a real organisation is HR's job and this one is the product's own one-click start; HR edits it on the screen like any list.
- Decision: only organisations 2 and 6 (the two he named), not "all 26", because a list changes what an organisation sees in four screens and nobody else asked for it.
- Decision: the writer of the live version is "the system" (`created_by` NULL), not a made-up user, because the audit log must say who really did it; the note on the version says why.
- Decision: no Probation and notice rule was saved on live, because the numbers are HR's to choose; the HR worked example says how to save one.
- Decision: the list's grade filter and column are for HR / administrators only, like the grade on the record, and the filter is *refused* (403) for others rather than ignored, because an ignored filter would still let a colleague find out who holds a grade by watching the count.
- Decision: the Mobility / Performance "current" side is filled **on the server**, not in the forms, because it then also works for imports and API callers and needs no change to two big screens; the forms still show "Not set".
- Decision: Leave policy and Task deadlines get no grade level (the 24 Dec answer stands); the appraisal's grade boxes stay free text: both are questions for Milan in `GRADE-CONNECTIONS-S1.md`.

### Modified files (follow-up)

hp_erp: `app/Console/Commands/MasterSetupSeedGradeLadderCommand.php` (new), `app/Domain/MasterSetup/MasterSetupAudit.php` (the actor may be null), `app/Services/People/EmployeeGrade.php` (`words`, `held`, `codesOf`, `holders`, `placeOnRow`), `HRMS/EmployeeDirectoryController.php` (list filter and columns), `HRMS/EmployeeHireTermsController.php`, `Api/Mobility/MobilityPromotionController.php`, `Api/Performance/PerformanceAppraisalController.php`, tests `MasterSetupSeedGradeLadderTest`, `Talent/DirectoryGradeFilterTest`, `Performance/CurrentGradeFilledTest`, `EmployeeGradeTest` (+3), `docs/agentic-crm/DB-CHANGELOG.md` (row S1-G1), docs `GRADE-CONNECTIONS-S1.md` (new), `GRADE-on-employee-S1.md`, evidence under `_evidence/S1/`.
g2gv0: `lib/organization/grade-filter.ts` (new) and two tests (new), `components/domain/organization/employee-directory.tsx`, `services/organization/employee-directory.ts`, `types/employee.ts` (each holds another session's uncommitted hunks: committed as HEAD plus my hunks only), `lib/fields/directory-csv.ts`, `components/domain/organization/employee-hire-terms.tsx` and two of its tests (the caption).

### Issues and fixes (follow-up)

- `MobilityPromotionController` took any row of the person (`first()`): fixed (F5). Nobody had two rows today, so nothing had gone wrong.
- The Hire terms panel printed the word NULL for 38 people: fixed (F4).
- A test helper named `run()` or `seed()` clashed with PHPUnit's and Laravel's own methods (it is `seedLadder` now).
- A screen that is newer than the server must not draw a control the server cannot serve: the list answer carries `meta.grade_filter` and the screen waits for it (found before pushing, because the live ladder makes the reference data say "there is a ladder" before the new list code is deployed).
- Lesson (for the lead): a pull request that tracks `Milan-2` can be merged within minutes of a push. After a push, check `git merge-base --is-ancestor <commit> origin/main` and `gh pr list --head Milan-2 --state open`; a comment on a merged pull request reaches nobody, so say it in the chat too. This time Milan merged #735 (titled "docs only") a moment after my push, with my code in it.
- `CACHE_STORE`, `QUEUE_CONNECTION` and `SESSION_DRIVER` are `database` in the main `.env`: a command that points the default connection at live would have written cache and queue rows there. The live rehearsal and the live apply were run with them forced to `array` / `sync` (said in the DB changelog row).

## Follow-up 2 (30 Dec evening): "grade vali system ne remove kr"

Milan's words: "but aa kadhi nakh nai jotu grade vali system ne remove kr apdi pase joberole j ee rite na che tu tenant 6 na jobe role ne jo" (after he asked how a grade differs from a user profile and from a job role).

| Step | What | Evidence |
|---|---|---|
| F8 look at tenant 6's job roles | 273 roles; **147 names carry a level word** (manager 42, associate 23, head 20, executive 16, officer 14, senior 12, lead 10, chief 10, director 8, ...): the management ladder is in the names. The other 126 do not, and the developer and engineer roles do not say junior or senior (two people share "Back End Developer", two "Full Stack Developer"). The role table HAS `job_level`, `sequence_order`, `progression_type`: all empty for all 273 roles (and for the 192 of organisation 2). `jobrole_category` is filled (Managerial 76, Technical/Operational 73, ...) | verified (live, read-only: `_evidence/S1/jobrole-vs-grade-tenant6-2026-12-30.txt`, `tools/jobrole-*-look.php`) |
| F9 switched off | the starter list taken back on live (db3) and dev for organisations 2 and 6 (`master-setup:seed-grade-ladder --undo --apply`): the newest version is an empty list = "no list". With no list the Grade box, the Directory filter and column and the Recruitment grade pick are drawn nowhere, and Mobility's pick goes back to the grades typed on jobs. The starter stays in the history (the store never deletes) and one command puts it back | verified (`_evidence/S1/grade-ladder-undo-2026-12-30.txt`; DB changelog row S1-G2) |
| F10 the code | left in `main`, inactive, until Milan says how far "remove" goes | n/a |

### Decisions (follow-up 2)

- Decision: take the data back at once, because it is one reversible command and it is exactly what he saw yesterday's work do; delete no code before he says how far "remove" goes, because the older parts (Master Setup "Designations and grades" of 23 Dec, "Applies to: grade" in Probation and notice of 24 Dec, the Recruitment and Mobility picks) are his own earlier answers and other sessions' merged work.
- Decision: no replacement for "probation and notice by seniority" was built (no job-role level in Master Setup): he did not ask for one, and live has no Probation and notice rule at all, so nothing is lost today. The natural candidates, if he wants one: the job role's own category (Managerial / Technical / ...) as a new level, or the existing "category" and "department" levels.

### The one open question (asked in the chat)

Delete the grade code too? "Only mine" = the Grade box on Add / Edit Employee, the Directory filter and column, the starter-list command, the grade defaults on promotions and appraisals; "everything" = also Master Setup > Designations and grades, "Applies to: grade" in Probation and notice, and the Recruitment and Mobility grade picks. My recommendation: everything, in two steps (mine first), because a half-removed grade is more confusing than none.

## Follow-up 3 (30 to 31 Dec): "grade kadhi nakh ... frontend, backend and database mathi" - the grade system is REMOVED

Milan's words: "nai apde koi dead code ane dead table nai rakhvu, tu ee system ne kadhi j nakh, ane grade atyre je features, cycle, module ni process sathe connected hoi e tya thi kadhi ane proper kr, frontend, backend and database mathi kadhi nakh, clean kr, but carefully double check kri ne ... ek bhi jagya e process, cycle, feature break na thavo joiye." He answered the open question of Follow-up 2: everything goes. The full list, the database table, the decisions, the deploy order and the proof are in `GRADE-REMOVAL-PLAN-S1.md`.

| Step | What | Status (evidence tag) |
|---|---|---|
| R1 back end | Master Setup core without the grade level (`Scope`, `Resolver`, `Impact`, `ScopeLabels`, `SubjectFacts`, `DbSubjectFacts`, Probation and notice); the area, `EmployeeGrade`, `DesignationGrades`, the starter-list command deleted; Employee Directory, hire terms, Mobility (jobs, promotions, filters), appraisals, requisitions, audit catalogues, History, seeder, field labels, the AI job-board source cleaned | done (read in source; `php -l` clean; final search clean: `_evidence/S1/grade-removal-final-search-backend-2026-12-31.txt`) |
| R2 front end | Add / Edit Employee, the directory list / filter / column / download, hire terms, Mobility, Performance, Recruitment, the Master Setup grade form and copy, types, services, three presentation sentences | done (verified: `tsc` 21 errors, none in a touched file; `eslint` the same 2 errors as before; 4,895 of 4,895 tests pass; `_evidence/S1/grade-removal-final-search-frontend-2026-12-31.txt`) |
| R3 database, DEV | the migration and the data tool; copy first, apply, rollback, restore, apply again; the four policy versions deleted | done, DB-CHANGELOG rows S1-G3 and S1-G4 (verified: `_evidence/S1/grade-removal-dev-*-2026-12-31.txt`) |
| R4 proof | back end: 6,314 of 6,317 tests of every file that mentions anything the removal touched pass; the 3 that fail belong to other sessions' work (OrgAccountsApiTest query count; two static scans of the new Intelligence/Findings files); the real routes on the dev schema for organisations 6 and 2: ALL PASSED, everything rolled back, every count equal | verified (`_evidence/S1/grade-removal-dev-proof-org6-2026-12-31.txt`, `...org2...`) |
| R5 database, LIVE | read and copied (live holds the same data as dev: 1 job, 5 appraisals, 43 `level` texts, 4 policy versions); nothing written | **waits for Milan's word after the deploy** (`_evidence/S1/grade-removal-live-before-2026-12-31.txt`) |

### Decisions (follow-up 3)

All in `GRADE-REMOVAL-PLAN-S1.md` ("Decisions"). The four that matter most: `org_designation.level` is dropped with the system (copied first, 5 real texts); the policy versions are deleted by a tool, the audit log is kept; the promotion keeps its first-live-row write, without a grade; an old screen that still sends a grade is ignored, never an error.

### Modified files (follow-up 3)

Back end: see `GRADE-REMOVAL-PLAN-S1.md` "Files". New: `database/migrations/2027_02_10_090000_remove_the_grade_system_columns.php`, `tests/Feature/GradeColumnsRemovalMigrationTest.php`, `tests/Feature/Mobility/MobilityWithoutGradeTest.php`, `tests/Feature/Talent/PostingWithoutGradeTest.php`, `tests/Feature/EmployeeWithoutGradeTest.php`, the three tools in `_evidence/S1/tools/`, the evidence files `_evidence/S1/grade-removal-*`. Docs: banners on the older grade documents, the Master Setup Gujarati guide (7n and 7r now say "removed"), `docs/agentic-crm/DB-CHANGELOG.md` (S1-G3, S1-G4).

### Issues and fixes (follow-up 3) and lessons

- A background task dies when the session restarts (it happened three times). Long test runs now start as a detached process (`Start-Process`, a progress file), not as a Bash background task.
- The helper agent that was removing the front end was cut off mid-way by a restart: the directory list, the services types and the copy file were not done, and its report never came. A final search of the whole repo, not the helper's report, is the check. All of it is now done and searched.
- `w4_apply.php` needs a scratch tree that no longer exists; `grade-removal-apply.php` boots the main tree with the child environment of `w4db.py` instead (mail `array`, queue `sync`, the host proved first).
- The migration's `--pretend` shows nothing if it asks the schema first (every read answers nothing under `--pretend`): it is pretend-aware now, and a test pins it.
- DB-RULES.md says: in a migration ask for a column with information_schema (bound), not `ColumnExists::has`, because a deploy that still has the old helper fails on live's MariaDB 10.1. The migration does that.
- The legacy requisition routes answer JSON only with `type=API` and a `token` in the request, as the front end sends them; a proof without them gets a 500 "View [talent.index] not found". That is not a defect of the removal.
- The old audit entries of another organisation are a 404 for this organisation's administrator, by design: the proof counts only its own.
- The test worlds that build the Mobility and Performance tables from the ORIGINAL migrations must run the new migration after them, or a job insert without `grade` fails on the NOT NULL column (three worlds do now).
- Two comments in another session's weekly-off files (`employee-directory-parts/weekly-off.tsx`, `lib/organization/weekly-off-screen.test.tsx`) still say "the Grade column"; only words, left for that session.

## Waiting for Milan

1. Rotate the Supabase service key (and delete it from Vercel), the Gamma key that sat in `AJAXController` (3 places, in git history), and the OpenRouter keys that sat in git history (G-SEC-25: ever rotated?). Set `GAMMA_API_KEY` on the servers after rotating.
2. Gemini usage graph for the last 30 days; after deploy, the hit counter on the server (`storage/logs/legacy-route-hits.log`): `org=anonymous status=401` lines are outside callers.
3. One question: the back-end task-edit webhook (default now OFF; set `N8N_TASK_UPDATE_WEBHOOK_URL` on the server to switch it on).
4. Merge the hp_erp and g2gv0 pull requests of item A together.
4b. Four yes / no answers on `DECISION-overdue-rule-owner.md` (paused tasks are not late; the due day ends at the company's midnight; a blank status is open; DONE / COMPLETE / CLOSED are finished). My answer is yes to all four; nothing is blocked on them.
5. HR person for one Grade worked example (`GRADE-on-employee-S1.md`: G2 means 3 months and 45 days, the person next to them keeps 6 months and 30 days; is that what the policy expects?); one manager for 20 duty proposals. The starter list (G1 to G5) is now saved for organisations 2 and 6 on dev and live, so the Grade box, filter and column show there; **no Probation and notice rule exists on live**: HR saves one to see the example. Two questions in `GRADE-CONNECTIONS-S1.md`: leave days by grade (my advice: not yet) and a ladder pick in the appraisal (my advice: yes, next).
5b. One manager of organisation 6 checks the 10 duty proposals in Task Management > Duty links (`DUTY-LINKS-S1.md`: expect about 9 of 10 right; do not approve on dev unless meant, it writes) and answers its three questions (a second source from a person's own history; copy the duty's skills on an old link; hide the tab by role). Not 20 proposals: wording alone safely proposes 10.
5c. **The grade system is REMOVED in the code and on dev** (Follow-up 3). Merge the back-end PR first and the front-end PR second (the old back end still demands a promotion's `proposed_grade`), deploy, then tell me "deployed": only then I run, on live, one step at a time and each on your word: the copy again, the migration, the deletion of the four policy versions (`GRADE-REMOVAL-PLAN-S1.md`, "The order that keeps the live site working"). Until then live still has the columns and the (switched-off) data, and works exactly as before.
6. Next week: `AIassignTask`, `conversation/history`, `queryBusinessData`, `voice/*` have no caller (delete?); the AI chat's MCP tool still reads leave rows of all companies; the frozen routes above.

## Next step

The grade removal (Follow-up 3) is built, proved and committed for review in both repos. Next: Milan merges the hp_erp PR, then the g2gv0 PR, deploys, and says "deployed"; then the live database steps in `GRADE-REMOVAL-PLAN-S1.md` (copy, migration, policy versions), one at a time on his word, each with a row in `docs/agentic-crm/DB-CHANGELOG.md` (S1-G3 and S1-G4 hold the dev rows). What waits for Milan is in "Waiting for Milan" above.
