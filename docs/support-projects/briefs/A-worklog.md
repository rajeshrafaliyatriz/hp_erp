# Track A (backend) work log

Resume here in a cold session. Brief: `briefs/A-backend.md`. Spec: `CONTRACT.md` sections 2-6 and 10. Rules: `briefs/COMMON-RULES.md`. Final report: `_evidence/backend/A-report.md`. Splices for shared files: `briefs/A-splices.md`.

Hard limits that matter every minute: PHPUnit (SQLite in memory) only; no dev/live DB, no `artisan migrate`, no servers, no commit, no push, no agents; never touch `D:/g2g-wpa1-work/phpunit.lock`; do NOT edit `routes/api.php`, `routes/platform.php`, `LinkedTaskService.php`, `TaskPublisher.php`, `ProcessController.php`, `DepartmentProcess*`, `docs/agentic-crm/DB-CHANGELOG.md` (write splices instead); no department / role / department-id literal in my files.

## Lead notes received during the work (must be in the final report's test list)

Received while WP-A0 was starting (15 Dec 2026). They belong to **WP-A8 (Gantt feed)**; each needs its own test:

1. **Soft-deleted task on a dependency edge** (real data: tenant 6, dependency ids 21 and 22). The feed must skip such an edge without error and not count it. `DependencyController::dependencyQuery` already filters `predecessor.deleted_at` and `successor.deleted_at`: do the same.
2. **Dependency whose two tasks share NO project** (real data: tenant 3, ids 1 and 2; id 1 has `project_id` NULL, id 2 names a project the tasks are no longer both in). Skip it, never throw, never invent a project for it.
3. **19 of 22 real FS edges join tasks with the SAME due date and NO start dates.** The derived state for those must be `incomplete` (D6), never `violated`. Add a fixture with exactly that shape.

The baseline checker is `_evidence/e2e/sp_invariants.php` (read-only, for information; do not run it).

## Status board

| WP | What | Status |
|---|---|---|
| A0 | Baseline of neighbouring suites | DONE: 35 files, 665 tests, 5,148 assertions, all green (see log) |
| A1 | Characterisation test of the unchanged schedule route (DT-27) | DONE: 18 tests, 98 assertions, green on the UNCHANGED route |
| A2 | Three migrations + tests | DONE: 17 tests, 82 assertions |
| A3 | Project kind / parent / customer in ProjectController + support routes | DONE: 32 tests, 311 assertions |
| A4 | ProjectVisibility at every project-id reader | DONE: 10 tests, 169 assertions (16 readers x 11 subjects). Census leftovers = splices 7 to 11 |
| A5 | TaskScheduleService + TaskEditAccess clause + dependency state class | DONE: pin 21/143, rules unit 35/40, versioned route 28/164, characterisation still 18/98 |
| A6 | Batch route | DONE: 8 tests, 82 assertions |
| A7 | Tickets service + controller + one-home rule | DONE: tickets 17/174, one-home 16/48 |
| A8 | Gantt feed | DONE: GanttFeedTest 10/95, dependencies 8/63, scope+flags 12/79, tickets+budget 8/89; 8 queries steady state, flat |
| A9 | Integrity command | DONE: 5 tests, 64 assertions (counts one assertion per recorded query; was 61 before the schema guard of 15 Dec evening) |
| A10 | Audit `after` values | DONE: TaskAuditAfterValuesTest 5/23 (+ exercised by the route and batch tests) |
| extra | ScheduleScenariosTest (DT-17, 20, 21, 22, 26) | DONE: 7/53 |

**SAFE STOP, 15 Dec 2026 evening (lead's order).** Nothing is half-edited; every file below is syntactically valid (`php -l` on all 41, checked after the last edit). Final folders: `tests/Feature/SupportProjects` OK (222 tests, 1,737 assertions); `tests/Unit/SupportProjects` OK (35 tests, 40 assertions). Neighbouring suites: 44 files all green after one fix (see log). Report: `Docs/support-projects/_evidence/backend/A-report.md`. Splices: `Docs/support-projects/briefs/A-splices.md` (11 splices, none applied). NOT done: my own mutation spot-checks.

## Log (newest last)

- (start) Read COMMON-RULES, A-backend, PROMPT, CONTRACT, 00-PROGRESS. Read TaskScheduleController, TaskEditAccess, TaskAuditService, ProjectTaskLinker, ProjectController, BuildsProjectOptions, ResolvesWorkstreamScope, ResolvesTaskContext.

- **WP-A0 done.** Before I edited any existing file (other sessions' uncommitted work was present), I ran every test file whose name or content mentions ProjectController, DependencyController, TaskSchedule, LinkedTask, CalendarFeed, MyTasks, Workspace, SupportQueueAndProjectLink, TaskReaders (32 files) plus three adjacent ones (DeadlineExtensionApiTest, TaskManagementTimesOnTheWireTest, ScheduleReaderHeldFieldsTest): **35 files, 665 tests, 5,148 assertions, 0 failures, 0 errors, exit 0 for every file.** Nothing was failing before I touched anything. Raw per-file lines: scratchpad `a_baseline/summary.txt` (list in `a_baseline_list.txt`, runner `a_run_suites.sh`; one phpunit process per file because PHPUnit 11 takes one path).
  Files: tests/Feature/{CalendarFeedLinkedEventsTest, CalendarFeedOngoingTest, CrmAssignmentMirror{Command,Lean,Middleware,Ongoing,OrgAccount,Registry,}Test, DevelopmentPlanOriginTest, LinkedTaskServiceTest, MyTasksOngoingTest, MyTasksTodayGroupsTest, OngoingCountsTest, OngoingReportFieldsTest, Platform/Ws011ReadinessOverrideTest, ProcessBuilder/{CharacterizationFixedOnPurpose,Engine,LinkedTaskProcessStep,TaskSync}Test, ReconcileTaskLinksCommandTest, SupportQueueAndProjectLinkTest, TaskDashboardQuickFiltersTest, TaskDetailCanFlagsTest, TaskEvidenceHooksTest, TaskListAndSearchVisibilityTest, WorkspaceApprovalsTest, WorkspaceOngoingAndVisibilityTest, DeadlineExtensionApiTest, TaskManagementTimesOnTheWireTest, ScheduleReaderHeldFieldsTest}.php, tests/Security/DirectCallers/{GroupXSourceGuardTest, GroupXTaskManagementTest}.php, tests/Unit/Intelligence/Central/TaskWorkflowDetectorOngoingTest.php, tests/Unit/TaskManagementControllerImportsTest.php.
- **WP-A1 done.** Created `tests/Feature/SupportProjects/SupportProjectsWorld.php` (trait: hand-built tables copied from the verified dev schema, the real task_links / reminder / (later) my three migrations, people with profile ids 97101+, `api()`, `grantMenu()`, `eventsOf()`), `app/Services/TaskManagement/SupportProjects.php` (constants + a schema guard that is memoised per application instance, never in a static) and `tests/Feature/SupportProjects/ScheduleRouteCharacterisationTest.php`: **18 tests, 98 assertions, OK on the UNCHANGED route.** Pinned: the four SP-28 payloads (due-only; start+due +7; timed with times echoed; resize), the exact JSON answer, the stored row (task_date, planned_start_date, times, updated_by, updated_at), exactly ONE `task.schedule_updated` event with the exact BEFORE-ONLY payload (no `after`), the validator sentence, 403 / 404 / 401 / syear sentences, ongoing + calendar-event + ticket refusals/allowance, the reminder moved with the date.
  Decision recorded: the Calendar path (no `expected`, no `via`) keeps the before-only event and the request-local `due >= start` check; the new fields apply only when `expected` or `via` is present. See report, Contract questions 1 and 2.

- **Files git status said were modified by other sessions at my first edit:** none of my eight editable files (ProjectController, TaskScheduleController, TaskEditAccess, TaskAuditService, ProjectTaskLinker, BuildsProjectOptions, WorkstreamController, DependencyController) was modified; `LinkedTaskService.php`, `routes/api.php`, `routes/platform.php` were (not touched by me).
- **WP-A2 done.** Migrations `2027_01_20_090000_add_support_project_columns_to_task_management_projects`, `..._090100_create_task_management_project_tickets_table`, `..._090200_add_support_projects_menu_row` (the folder's newest was `2027_01_16_120000`). Raw ALTER / CREATE for mysql+mariadb (information_schema with bound values; one ALTER for both columns and both keys), Blueprint for sqlite. Menu row: finds the Support root by access_link, one leaf under it, grants the Administrator (via `RoleKey::satisfies(..., ['admin'])`) only in the tenants for which the root is visible (status 1 and an empty list or a list naming the tenant); 17 tests (`SupportProjectsMigrationsTest`).
- **WP-A3 done.** `ProjectController`: store/update/show/index/archive accept and return `project_kind`, `parent_project_id`, `crm_organization_id` by D1; one controller, two doors (`project_kind` route default); Support list/detail in the contract shape via `SupportProjectPresenter`; `supportOptions`, `implementations` (D4) new; D2 one-home in attachTask/syncTasks. `routes/support_projects.php` written (not yet spliced into routes/api.php: see A-splices.md). Tests: `SupportProjectApiTest` 32.
- **WP-A4 done.** `ProjectVisibility` (`seesAll`, `canSee`, `canSeeId`, `whereVisible`, `visibleSql`, `whereNoneHidden`, `filter`); applied in ProjectController (list, show, linkable-tasks, implementations, options), BuildsProjectOptions, WorkstreamController (via aliased trait scopes), DependencyController (index + milestones + pickers + milestone authority DT-26). Census of the other readers is in the report. Test: `ProjectVisibilityReadersTest` 10.
- **WP-A5 done.** `TaskScheduleService` (+ `DependencyScheduleRules`, `TaskEditAccess` project clause, `TaskAuditService` after/via/batch). The Calendar path (no `expected`, no `via`) is untouched: characterisation 18/98 still green after the refactor. CAS is a locked read + compare in a transaction (not an affected-rows count: see report). Tests above.
- **WP-A6 done.** `ScheduleBatchController` + `TaskScheduleService::batch` (check all, then one transaction; every refusal reported per item; commit-time failure rolls back every row and event).
- **WP-A7 done.** `SupportProjectTickets` + `SupportProjectTicketController`; `ProjectTaskLinker::homeRefusal`. No task is created or filed by linking.
- Neighbouring suites after A3: 35 files all green (665 -> 669 tests: only `TaskManagementControllerImportsTest` grew 60 -> 64, it counts files).

- **WP-A8 done.** `GanttFeedService` + `GanttController` (GET /task-management/gantt). Row model: `key`, `id`, `order` (the kind, the contract's word), `kind`, `position`, `parent`; task rows carry start/due/has_time/inverted/progress/overdue/source/lock/can/version, `project_ids`+`also_in` for a task in two projects; ticket rows carry the derived `task`; `unscheduled[]`; `dependencies[]` with `state`, `implied_date`, derived `project_id`. Lead's three real-data cases are tests in `GanttFeedDependenciesTest` (deleted-task edges skipped; no-shared-project edges skipped; the 22 FS + 1 SS census: 22 incomplete, 1 violated). Budget: 8 queries in the steady state (schema facts cached 60 s), the SAME number for 40 and 400 tasks; 10 with linked tasks on and a group of projects (flat too).
- **WP-A9 done.** `support-projects:integrity` (read-only, exit 0/1, --tenant, --json, --limit); 17 kinds of finding; resets its state per run (found by the test: a second in-process run double-counted).
- **WP-A10 done.** TaskAuditService: `before.planned_start_date`, `after.task_date`, `after.planned_start_date`, top-level `via` / `batch_id`, only when passed; a status event never gains the new keys.
- **Extra tests written** (not a numbered WP): `ScheduleScenariosTest` 7/53 = DT-17, DT-20, DT-21, DT-22, DT-26 (the milestone rule, proved behind an opened route); `ScheduleVersionedRouteTest` gained the one-day-span boundary (27/158).
- **Findings in my own code made by my own tests** (all fixed): (1) the integrity command accumulated its findings between two runs in one process; (2) TaskEditAccess's new project query raised a 500 where a minimal test world has no project tables (now guarded by SupportProjects::projectTablesReady); (3) the schema guard cost 5 queries per request (now one cached entry, 60 s, one `hasColumns`); (4) the first Gantt query count was 15 (schema guard + viewer + rights): cut to 8 by caching, by reading the two menu ids in the viewer query and by deciding both view rights with one MenuRight::viewable.
- Self-check of the grep gate: no role key, no department name and no department id in any file of mine except the route alias `['admin']` in the menu migration (the brief's "grant the Administrator profile only") and `RoleKey::ALIASES['employee']` in the test world trait.
- **Final neighbouring pass (44 files = the 35 of the baseline + 9 more that read files I changed).** 43 files green and ONE failure: `tests/Feature/SupportQueueAndProjectLinkTest.php`, `test_a_person_with_nothing_to_do_with_a_task_cannot_rewrite_or_re_date_it_but_its_people_and_an_administrator_can` answered 500 (`no such column: p.archived_at`, from `TaskEditAccess::runsAProjectHolding`): that suite builds a small projects table. My own regression (WP-A5 clause; the suite had passed after WP-A3). **Fixed**: `SupportProjects::projectTablesReady()` (the cached `projects` schema fact in `app/Services/TaskManagement/SupportProjects.php`) now also requires the columns the clause reads. **Test added**: `ScheduleVersionedRouteTest::test_dt09_a_projects_table_without_a_column_the_authority_check_reads_gives_no_authority_and_no_error`. Re-run after the fix: `SupportQueueAndProjectLinkTest` OK 28/151, `TaskDetailCanFlagsTest` 5/26, `WorkspaceOngoingAndVisibilityTest` 20/112, `TaskListAndSearchVisibilityTest` 8/56. Two other numbers moved in the neighbours and are NOT mine: `TaskManagementControllerImportsTest` 60 to 70 tests (it counts files in the controller and service folders), and `tests/Feature/ProcessBuilder/CharacterizationFixedOnPurposeTest.php` 22 to 24 tests (another session's untracked work). Evidence files: `_evidence/backend/A-neighbour-*.txt`, `A-run-suites.sh`.
- Removed a leftover `fwrite(STDERR, "COUNTS ...")` debug print from `GanttFeedTicketsAndBudgetTest` (the assertion now carries the two counts in its message); re-run alone: 8 / 89.
- **Census completed** (grep `task_management_projects` over all of `app/`): readers outside the brief's folders that still name or accept a hidden Support Project are written up as splices 7 to 11 in `A-splices.md` (CRM organisation and opportunity "linked projects", Calendar milestones / checkpoints / event links, calendar link validation, bulk task import, workstream records) with the table of every reader and my decision in the report, section 6.
- **Report written**: `Docs/support-projects/_evidence/backend/A-report.md` (all sections; evidence tags; 20 contract questions; not-done and not-verified lists).
- **Lead's safe-stop order received and followed**: no new package started (all eleven were already done); nothing reverted or deleted that I did not create.

## Resume point (a fresh session starts here)

1. Nothing is in progress and nothing is red. The backend is complete as far as I can test it on SQLite.
2. **Waiting on the lead / owner** (not on me): apply splice 1 (the `require` in `routes/api.php`) and splice 6 (DB-CHANGELOG rows 129 to 131); decide on splices 2, 4, 7, 8, 9, 10 (recommended) and 3, 5, 8 d, 11 (optional); answer the 20 contract questions of the report, section 7, especially Q1 (`order`), Q5, Q19; run the three migrations on dev only with the owner's word and the `zz_probe_` rehearsal of DB-RULES.
3. **My own unfinished item: mutation spot-checks.** Do them in a scratch copy, never in place (other tracks work in the same tree): copy `app bootstrap config database routes resources tests artisan composer.json phpunit.xml vendor` to a SHORT path with `robocopy /MT` (exclude `vendor\google\apiclient-services`; copy `.env.example` as `.env`, never the real `.env`; a junction for `vendor` loads the original `app/`), set `APP_KEY` in the shell, then for each target below mutate one line, run only the named class, expect a failure, restore the file. Targets and the class expected to catch each are in the report, section 9. `lockForUpdate` removal cannot be caught on SQLite: say so.
4. If the lead says to close census items myself instead of splicing: files not edited by anyone else today are `CalendarFeedService.php`, `CalendarController.php`, `CrmOrganizationController.php`, `CrmOpportunityController.php`, `BulkTaskController.php`, `WorkstreamRecordController.php`, `GlobalSearchController.php`, `BacklogController.php`; edit them exactly as the splices say, add one test per reader to `ProjectVisibilityReadersTest` (a new reader in its `readers()` list is one line), and re-run `CalendarFeedLinkedEventsTest`, `CalendarFeedOngoingTest`, `CommandCenterCalendarTest`.
5. If Q2 / Q3 are answered "record `after` and check the stored pair on every request": one line each in `TaskScheduleService`; `ScheduleRouteCharacterisationTest` must then be changed on purpose (it pins the old before-only payload).
6. If a new project table or column is read by shared code, guard it like `SupportProjects::projectTablesReady()`: other suites build minimal project tables (section 8 of the report).

## Files (every file I created or edited; explicit paths under `C:\Users\MILAN\Downloads\hp_erp\`)

Created, application:
* `app/Console/Commands/SupportProjectsIntegrity.php`
* `app/Http/Controllers/Api/TaskManagement/GanttController.php`
* `app/Http/Controllers/Api/TaskManagement/ScheduleBatchController.php`
* `app/Http/Controllers/Api/TaskManagement/SupportProjectTicketController.php`
* `app/Services/TaskManagement/DependencyScheduleRules.php`
* `app/Services/TaskManagement/GanttFeedService.php`
* `app/Services/TaskManagement/ProjectVisibility.php`
* `app/Services/TaskManagement/SupportProjectPresenter.php`
* `app/Services/TaskManagement/SupportProjectTickets.php`
* `app/Services/TaskManagement/SupportProjects.php`
* `app/Services/TaskManagement/TaskScheduleService.php`
* `routes/support_projects.php`
* `database/migrations/2027_01_20_090000_add_support_project_columns_to_task_management_projects.php`
* `database/migrations/2027_01_20_090100_create_task_management_project_tickets_table.php`
* `database/migrations/2027_01_20_090200_add_support_projects_menu_row.php`

Edited, application (my hunks only; none of the eight was modified by another session when I first edited it):
* `app/Http/Controllers/Api/TaskManagement/ProjectController.php`
* `app/Http/Controllers/Api/TaskManagement/TaskScheduleController.php`
* `app/Http/Controllers/Api/TaskManagement/WorkstreamController.php`
* `app/Http/Controllers/Api/TaskManagement/DependencyController.php`
* `app/Http/Controllers/Api/TaskManagement/Concerns/BuildsProjectOptions.php`
* `app/Services/TaskManagement/TaskEditAccess.php`
* `app/Services/TaskManagement/TaskAuditService.php`
* `app/Services/TaskManagement/ProjectTaskLinker.php`

Created, tests (`tests/Feature/SupportProjects/` unless noted):
* `SupportProjectsWorld.php` (trait)
* `ScheduleRouteCharacterisationTest.php`, `SupportProjectsMigrationsTest.php`, `SupportProjectApiTest.php`, `ProjectVisibilityReadersTest.php`, `DependencySchedulePinTest.php`, `ScheduleVersionedRouteTest.php`, `ScheduleBatchTest.php`, `SupportProjectTicketsTest.php`, `ProjectOneHomeTest.php`, `GanttFeedTest.php`, `GanttFeedDependenciesTest.php`, `GanttFeedScopeAndFlagsTest.php`, `GanttFeedTicketsAndBudgetTest.php`, `SupportProjectsIntegrityCommandTest.php`, `TaskAuditAfterValuesTest.php`, `ScheduleScenariosTest.php`
* `tests/Unit/SupportProjects/DependencyScheduleRulesTest.php`

Created, docs and evidence:
* `Docs/support-projects/briefs/A-worklog.md` (this file), `Docs/support-projects/briefs/A-splices.md`
* `Docs/support-projects/_evidence/backend/A-report.md`, `A-test-names.txt`, `A-run-suites.sh`, `A-neighbour-suites-baseline-35.txt`, `A-neighbour-suites-final-44.txt`, `A-neighbour-baseline-summary.txt`, `A-neighbour-after-a3-summary.txt`, `A-neighbour-final-summary.txt`, `A-neighbour-rerun-after-fix-summary.txt`

Files I did NOT touch although the brief or a splice mentions them: `routes/api.php`, `routes/platform.php`, `app/Services/TaskManagement/LinkedTaskService.php`, `app/Services/Tasks/TaskPublisher.php`, `app/Http/Controllers/Platform/ProcessController.php`, `app/Http/Controllers/HRMS/DepartmentProcess*`, `docs/agentic-crm/DB-CHANGELOG.md`, `app/Http/Controllers/Api/TaskManagement/WorkspaceController.php`, and every other file named in splices 2 to 11.

## Commands to re-run each suite (from `C:\Users\MILAN\Downloads\hp_erp`, PHPUnit 11, SQLite in memory by `phpunit.xml`; no database is contacted)

```
php vendor/phpunit/phpunit/phpunit --no-progress tests/Feature/SupportProjects < /dev/null            -> OK (222 tests, 1737 assertions)
php vendor/phpunit/phpunit/phpunit --no-progress tests/Unit/SupportProjects < /dev/null               -> OK (35 tests, 40 assertions)
php vendor/phpunit/phpunit/phpunit --no-progress tests/Feature/SupportProjects/<Class>.php < /dev/null  (one class; counts in the board above and in the report, section 2)
bash Docs/support-projects/_evidence/backend/A-run-suites.sh <outdir> Docs/support-projects/_evidence/backend/A-neighbour-suites-final-44.txt    -> <outdir>/summary.txt, one line per file; expect 44 lines of `exit=0 | OK (...)`
php -l <file>   for every file in the lists above (expect "No syntax errors detected")
```
A phpunit process takes about 5 minutes for the whole Feature folder on this machine when others are running tests; run folders and neighbour passes one after the other.
