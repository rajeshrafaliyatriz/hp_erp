# Track A (backend): Support Projects and the Gantt. Final report

Written by Track A (backend), 15 Dec 2026, evening, at the lead's end-of-day safe stop. Status of this document: `agent-read` until the lead re-runs the tests and spot-checks two claims.
Spec: `Docs/support-projects/CONTRACT.md` sections 2 to 6 and 10. Brief: `briefs/A-backend.md`. Resume point and the list of every file: `briefs/A-worklog.md`. Shared-file edits I could not make: `briefs/A-splices.md`.

Evidence tags used on every claim: **[verified]** I ran the command or read the primary source myself (named); **[read in source]** I read repo code; **[inferred]** my reasoning from named facts; **[unverified]** I could not check it.

## 1. State at the safe stop

All eleven work packages (WP-A0 to WP-A10) are built. Every file I created or edited is syntactically valid (`php -l` on the 23 application, migration and route files I created or edited and on all 18 test files: no error) [verified, 15 Dec, after the last edit of application code]. Nothing is half-edited. Nothing is committed or pushed; no database, server or agent was used.

Five lines:

1. WP-A0..A10 are built and green on SQLite: `tests/Feature/SupportProjects` OK (222 tests, 1,737 assertions) and `tests/Unit/SupportProjects` OK (35 tests, 40 assertions) [verified: the two commands of section 12, run last on 15 Dec after the final edit of the application code].
2. Neighbouring suites: baseline 35 files, 665 tests, 5,148 assertions, all green before my first edit; at the end 44 files, 787 tests, 6,048 assertions, all green, after ONE regression of mine that the neighbouring suite `SupportQueueAndProjectLinkTest` caught and I fixed with a guard and a test (section 8).
3. One splice is REQUIRED for the feature to exist on a running server (one `require` line at the end of `routes/api.php`), plus the three DB-CHANGELOG rows; six more are recommended, five of them close places that would still name or accept a hidden Support Project (CRM organisation and opportunity tabs, Calendar milestones and checkpoints, Calendar link check, bulk task import, global search): `briefs/A-splices.md`, 11 numbered splices, none applied.
4. NOT done and NOT verified: my own mutation spot-checks (stopped at the safe stop; the lead will mutate; targets and recipe in section 9), everything MariaDB (the raw DDL of the three migrations, `FOR UPDATE`), real concurrency, the real route table (splice 1 is not applied), any browser.
5. Twenty contract questions (section 7); the three that matter most: Q1 (the feed's `order` field carries the row KIND, the contract's literal word), Q5 (the "due-only" violated rule is generalised to lags), Q19 (tasks filed in a Support Project stay readable by id to the whole organisation: the existing project-task rule, not changed).

## 2. At a glance

| WP | What | Tests: PHPUnit tests / assertions (class) | Status |
|---|---|---|---|
| A0 | Baseline of neighbouring suites before any edit | 35 files, 665 / 5,148 | done |
| A1 | Characterisation of the unchanged schedule route (DT-27) | 18 / 98 `ScheduleRouteCharacterisationTest` | done, green before AND after the refactor |
| A2 | Three guarded migrations | 17 / 82 `SupportProjectsMigrationsTest` | done (SQLite only) |
| A3 | Project kind, parent, customer; Support routes; implementations | 32 / 311 `SupportProjectApiTest` | done |
| A4 | `ProjectVisibility` (D12) at every reader | 10 / 169 `ProjectVisibilityReadersTest` (16 readers x 11 subjects) | done for the readers in the brief's folders; census leftovers are splices 7 to 11 |
| A5 | Schedule service, project authority, dependency state | 21 / 143 `DependencySchedulePinTest`; 28 / 164 `ScheduleVersionedRouteTest`; 35 / 40 `DependencyScheduleRulesTest` (Unit) | done |
| A6 | Batch route | 8 / 82 `ScheduleBatchTest` | done |
| A7 | Tickets service, controller, one-home rule | 17 / 174 `SupportProjectTicketsTest`; 16 / 48 `ProjectOneHomeTest` | done |
| A8 | Gantt feed | 10 / 95 `GanttFeedTest`; 8 / 63 `GanttFeedDependenciesTest`; 12 / 79 `GanttFeedScopeAndFlagsTest`; 8 / 89 `GanttFeedTicketsAndBudgetTest` | done |
| A9 | `support-projects:integrity` | 5 / 61 `SupportProjectsIntegrityCommandTest` | done |
| A10 | Audit `after` values | 5 / 23 `TaskAuditAfterValuesTest` | done |
| extra | DT-17, DT-20, DT-21, DT-22, DT-26 | 7 / 53 `ScheduleScenariosTest` | done |

Feature folder total 222 tests / 1,737 assertions; Unit folder 35 / 40. (The per-class numbers in the table add up to 1,734 assertions; the folder run says 1,737 because `SupportProjectsIntegrityCommandTest` asserts once per query it records, and the guard of section 8 added three schema-probe queries: that class now reads 5 / 64 when run alone [verified], the table shows its count at the time the package was finished, 61.) All test classes are in `tests/Feature/SupportProjects/` and `tests/Unit/SupportProjects/`. Test method names, per file: `_evidence/backend/A-test-names.txt` (196 methods; the data providers of `DependencySchedulePinTest`, `ProjectOneHomeTest`, `SupportProjectApiTest` and `DependencyScheduleRulesTest` expand them to the PHPUnit counts above).

Every test reads stored rows (the task row, the audit events, the link rows, the migrated schema), not only the status code; the refusal tests assert that nothing was written. [read in source: the test files; verified by running them]

## 3. Per work package

Commands are run from `C:\Users\MILAN\Downloads\hp_erp` as `php vendor/phpunit/phpunit/phpunit --no-progress <path> < /dev/null`. The last line of each class run was `OK (N tests, M assertions)` with the numbers of section 2 [verified when each package was finished; the whole folders were re-run at the end: see "Final folder runs" below].

### WP-A0 Baseline
* Files: none in the app. Evidence: `_evidence/backend/A-run-suites.sh` (one phpunit process per file, because PHPUnit 11 takes one path), `A-neighbour-suites-baseline-35.txt`, `A-neighbour-baseline-summary.txt`.
* What: before my first edit I ran every test file whose name or content mentions ProjectController, DependencyController, TaskSchedule, LinkedTask, CalendarFeed, MyTasks, Workspace, SupportQueueAndProjectLink or TaskReaders (32 files) and three adjacent ones (`DeadlineExtensionApiTest`, `TaskManagementTimesOnTheWireTest`, `ScheduleReaderHeldFieldsTest`). Result: 35 files, 665 tests, 5,148 assertions, exit 0 for every file [verified: raw per-file lines in `A-neighbour-baseline-summary.txt`].
* Other sessions: at my first edit `git status` showed `LinkedTaskService.php`, `routes/api.php`, `routes/platform.php` modified by others and none of the eight files I may edit [verified then; recorded in the worklog].

### WP-A1 Characterisation of the unchanged route (DT-27)
* Created: `tests/Feature/SupportProjects/SupportProjectsWorld.php` (a trait, not a test: hand-built tables, the real `task_links`, reminder and lifecycle migrations, my three migrations, people with profile ids 97101+, `api()`, `grantMenu()`, `eventsOf()`, sqlite shims for `CONCAT_WS`, `CONCAT`, `LOCATE`, `FIND_IN_SET`, `FIELD`, `DATEDIFF`, `DATABASE`, and it loads `routes/support_projects.php` the way `routes/api.php` will), `app/Services/TaskManagement/SupportProjects.php`, `tests/Feature/SupportProjects/ScheduleRouteCharacterisationTest.php`.
* Tests (18 / 98): the four SP-28 payloads (due-only; start+due +7 days; timed with times echoed; resize), the exact JSON answer, the stored row (`task_date`, `planned_start_date`, times, `updated_by`, `updated_at`), exactly ONE `task.schedule_updated` event with the exact before-only payload, the validator sentence, the 403 / 404 / 401 / school-year sentences, ongoing and calendar-event and ticket refusals or allowances, and the reminder moving with the date.
* Result: green on the UNCHANGED route first [verified], and still 18 / 98 after the whole refactor of WP-A5 [verified in the final folder run].
* Decision: the Calendar's requests (neither `expected` nor `via`) keep exactly today's behaviour: before-only event, request-local `due >= start`. See Q2, Q3.

### WP-A2 Schema
* Created: `database/migrations/2027_01_20_090000_add_support_project_columns_to_task_management_projects.php`, `..._090100_create_task_management_project_tickets_table.php`, `..._090200_add_support_projects_menu_row.php`; `tests/Feature/SupportProjects/SupportProjectsMigrationsTest.php`.
* What they do [read in source; each tested on SQLite]: (1) `project_kind` varchar(20) NOT NULL DEFAULT 'STANDARD' and `parent_project_id` bigint unsigned NULL on `task_management_projects`, keys `tm_projects_tenant_kind_idx (sub_institute_id, project_kind)` and `tm_projects_parent_idx (parent_project_id)`, one raw ALTER built from per-element guards (bound `information_schema` queries) for mysql/mariadb, Blueprint plus `Schema::hasIndex` for sqlite. (2) NEW `task_management_project_tickets` (id, sub_institute_id, project_id, ticket_id, created_by, created_at, updated_at; UNIQUE `tm_project_ticket_unique (sub_institute_id, ticket_id)`, KEY `tm_project_ticket_project_idx (sub_institute_id, project_id)`; no foreign key; utf8mb4_unicode_ci stated for the mysql family; NULL DEFAULT NULL timestamps). (3) One leaf menu row "Support Projects" at `/module/crm/support/projects` under the row `/module/crm/support`, level root+1, status 1, tenant list '', and View/Add/Edit/Delete for the Administrator profile ONLY, in the organisations for which the Support root is visible (status 1 and an empty list or a list naming the organisation); never overwrites a right; `down()` removes the Administrators' grants and removes the row only when no other profile holds a right on it.
* Tests (17 / 82), named in `A-test-names.txt`: the columns migration adds the kind with its default and a nullable parent and two keys; a second run changes nothing and loses no data; a host that has the columns already gets only the missing keys; `down()` removes only what `up()` added; a host with no projects table is left alone; the tickets migration creates the table with the unique key and no foreign keys, the database itself refuses a second project for one ticket in one organisation, a second run keeps the rows and `down()` drops only that table; the menu migration adds one leaf under the Support root and grants only the Administrators of the organisations that see the root, a root listed for several organisations grants exactly those (16 is not 6), a root open to everyone grants every organisation's Administrator, a hidden root gets the leaf and nobody is granted, a host without the Support branch is left alone, a second run makes no second row and never overwrites a right somebody set, `down()` removes the row and its Administrator grants and nothing else, and keeps the row when another profile was given a right on it.
* Not verified: any MariaDB/MySQL behaviour (the raw DDL and `information_schema` forms ran only through the sqlite branch). The DB-RULES list was followed by reading (additive, guarded, no FK, no JSON, utf8mb4_unicode_ci stated, `down()` symmetrical) [read in source]; the changelog rows are splice 6.

### WP-A3 Project kind, parent, customer
* Created: `app/Services/TaskManagement/SupportProjectPresenter.php` (the Support list and detail shape), `routes/support_projects.php`, `tests/Feature/SupportProjects/SupportProjectApiTest.php`.
* Changed (my hunks only): `app/Http/Controllers/Api/TaskManagement/ProjectController.php` (+361 lines): `index`, `store`, `update`, `show`, `archive`, the kind-aware validator, `parentProblem()`, `kindColumns`, the Support filters (customer, parent, department, search incl. the customer's name), `supportOptions()`, `implementations()` (D4), `projectGate` (404 before 403 on the Support routes), `supportNotReady` (503), `primary_department_id` alias.
* Routes: one controller, two doors. The Support routes (`/api/support-projects/...`, middleware `platformright:/module/crm/support/projects,<view|add|edit>`) call the SAME `ProjectController` methods with a route default `project_kind=SUPPORT`; the kind is read from `$request->route('project_kind')`, never from the body (a body field named `project_kind` is ignored and a test proves it). The generic routes behave as STANDARD, and never return a Support row the viewer may not see.
* Rules (D1) implemented and tested both ways: a Support Project needs an existing, undeleted customer organisation of the tenant and cannot clear it; the parent must exist in the same tenant and school year, be STANDARD, have no parent of its own, not be archived; a STANDARD project cannot have a parent; an unchanged parent is not re-checked on update (an archived parent does not block an edit of the child); description, priority, dates are optional for SUPPORT (null description, default priority 'Medium').
* Tests (32 / 311): create / update / show / list / archive on both doors, every refusal with its sentence, the kind never taken from the body, a STANDARD project exactly as before, a STANDARD id asked on a Support route is 404, 503 on a host without the migration, implementations with total / active / late, the list filters.
* Decisions: Q11, Q13, Q17, Q10, Q7.

### WP-A4 Visibility (D12)
* Created: `app/Services/TaskManagement/ProjectVisibility.php`; `tests/Feature/SupportProjects/ProjectVisibilityReadersTest.php`.
* Rule: a SUPPORT project is seen by its creator, manager, sponsor and members, by a holder of the VIEW right on the menu row `/module/crm/support/projects`, and by a `SubjectAuthority::TASK_PRIVILEGED` person; by nobody else, and "nobody else" gets 404 / an empty list / no option, never 403. A main project is seen by the whole organisation as always. Applied as SQL (`whereVisible`, `visibleSql`, `whereNoneHidden`) and per row (`canSee`, `canSeeId`); nothing is added for a person who sees everything and nothing while the migration has not run.
* Changed: `ProjectController` (list, show, linkable tasks, implementations, options), `Concerns/BuildsProjectOptions.php`, `WorkstreamController.php` (the two scope methods of the trait overridden through an aliased `use`), `DependencyController.php` (dependency list with and without the project filter, milestone list and pickers, the workstream picker), new users `TaskScheduleService`, `SupportProjectTickets`, `SupportProjectTicketController`, `GanttFeedService`.
* Tests (10 / 169): 16 readers (project list, detail, linkable tasks, workstreams, workstream detail, dependencies, dependencies filtered by project, the project picker of the dependencies screen, milestones, milestones filtered, the project picker and the workstream picker of the milestones screen, a main project's implementations, the Gantt feed of one project, of a main project with its implementations, and of a person) each asked by every one of 11 subjects of CONTRACT section 6; one expected set of subjects is compared with what each reader answers, so a looser or stricter reader is a named failure; another organisation's administrator sees nothing in any reader; a hidden project is "not found" and never "forbidden"; a filter on a hidden project is an empty list; a main project and everything in it stays visible to the whole organisation; the Support screens read the same visibility behind their own view right; an individual deny on the view right wins over the group tick; membership is read live; pagination counts only what the viewer may see; a host before the migration filters nothing.
* The census of the other readers is section 6.

### WP-A5 Schedule service, project authority, dependency state
* Created: `app/Services/TaskManagement/TaskScheduleService.php` (`update`, `batch`, `plan`, `commit`, nested `BatchRefused`), `app/Services/TaskManagement/DependencyScheduleRules.php` (`schedule()` moved verbatim out of `DependencyController`, output pinned first; `state()` ok / violated / incomplete).
* Changed: `TaskScheduleController.php` (thin: delegates `update()` to the service; `show()` kept), `TaskEditAccess.php` (the clause: the creator, manager or sponsor of a non-archived project of the task's tenant and school year that holds the task; guarded by `SupportProjects::projectTablesReady()`), `TaskAuditService.php` (WP-A10), `DependencyController::schedule()` (delegates).
* Behaviour: a request with neither `expected` nor `via` is the old route, byte for byte (WP-A1 proves it). A request with either is "versioned": compare-and-set on the two date values (locked read inside a transaction, 409 `schedule_changed` carrying the `current` dates, who and when), strict `YYYY-MM-DD` when `via` is present, COMPLETED refused when `via` is present, the stored-pair check ("The start date cannot be after the due date."), audit `after`, `via`, `batch_id`, optional `include=dependencies`.
* Tests: `DependencySchedulePinTest` (21 / 143: today's output for FS / SS / FF / SF and lags, written and green BEFORE the code moved), `DependencyScheduleRulesTest` (Unit, 35 / 40: the state function), `ScheduleVersionedRouteTest` (28 / 164: DT-01 to DT-13, DT-18, DT-23, DT-25, the states of DT-14 and DT-15, the one-day-span boundary, the project-authority matrix incl. archived / other year / other organisation, and the guard test of section 8). DT-23 (two people, same second) is simulated by two sequential calls with the same `expected`.
* Not verified: that the locked read really locks (`lockForUpdate` is a no-op on SQLite): Q4.

### WP-A6 Batch
* Created: `app/Http/Controllers/Api/TaskManagement/ScheduleBatchController.php`; `TaskScheduleService::batch` (all moves are planned and checked first with a reason per item; then ONE transaction; a failure at commit time rolls back the rows AND the events: `BatchRefused`).
* Tests (8 / 82) `ScheduleBatchTest` (DT-16): a batch is written in one act with one event per task sharing a `batch_id`; one refused move in the middle leaves every row untouched and every move has its own reason; every refusal is reported, not only the first; a failure after the first write (injected) rolls back every row and every event; the batch is judged move by move by the caller's authority over each task; the request's shape is validated before anything is looked at; a batch moves dates only and ignores hours it was never meant to carry; it needs a token and a school year.
* Note: on SQLite the injected "outsider" change in the mid-failure test rolls back too (one connection), so that test asserts the batch wrote nothing to the later task.

### WP-A7 Tickets and the one-home rule
* Created: `app/Services/TaskManagement/SupportProjectTickets.php` (`mayReadTickets`, `viewRights`, `listFor`, `link`, `unlink`, `options`), `app/Http/Controllers/Api/TaskManagement/SupportProjectTicketController.php`.
* Changed: `ProjectTaskLinker.php` (`homeRefusal()` and the call in `link()`), `ProjectController::attachTask` and `syncTasks` (the same refusal).
* Rules: the link is a row of `task_management_project_tickets`, unique per (tenant, ticket); the ticket must be of the tenant, undeleted, and of the project's customer; no task is created and none is filed in `task_management_project_tasks` (a ticket's own task filed there would be readable by the whole organisation through `LinkedTaskService::visibleToSql`: the Gantt derives the ticket's bar instead); the listing withholds a ticket's text from a viewer without Support, Tickets, View. D2 (one home): a task in a Support Project cannot also sit in another project, in both directions; two ordinary projects are unchanged; re-filing into the same project (moving between workstreams) is allowed.
* Tests (17 / 174 and 16 / 48): with `TASK_LINKS_ENABLED` on and off; the link, unlink, listing, redaction, picker, the tenant / customer / rights / uniqueness refusals; the one-home rule through the linker, `attachTask`, `syncTasks`, both directions, and the ordinary two-project task still working.

### WP-A8 Gantt feed
* Created: `app/Services/TaskManagement/GanttFeedService.php`, `app/Http/Controllers/Api/TaskManagement/GanttController.php` (`GET /api/task-management/gantt`).
* Shape: flat `rows[]` in depth-first display order with `key`, `id`, `order` (= the kind, the contract's word: Q1), `kind`, `position`, `parent`; task rows with start, due, has_time, inverted, progress, overdue, source, lock, can, version, `project_ids` and `also_in`; ticket rows with the derived `task` bar and redaction without Tickets view; `unscheduled[]` (also kept in `rows`); `dependencies[]` with `state`, `implied_date`, a derived `project_id`, `blocking`; PRIVATE tasks only to their assignee; ongoing responsibilities and deleted tasks excluded; `meta` with today, week, weekend days, viewer, linked-tasks flag, range.
* Query budget: 8 queries for a project manager and 7 for a privileged person in the steady state (warm schema cache, one cached schema fact set per minute), THE SAME number for 40 and for 400 tasks, flat with linked tasks on and a group of projects (10, flat) [verified: `GanttFeedTicketsAndBudgetTest`, the assertion is `assertSame(count40, count400)` and `<= 8`]. A cold schema cache costs about 5 more queries (the schema facts: one `hasColumns`, three `hasTable` / `hasColumns` for the projects facts, one `hasTable` for tickets) once per minute per connection: Q12.
* Tests: `GanttFeedTest` (10 / 95), `GanttFeedDependenciesTest` (8 / 63), `GanttFeedScopeAndFlagsTest` (12 / 79), `GanttFeedTicketsAndBudgetTest` (8 / 89). The lead's three real-data cases are in section 4.

### WP-A9 Integrity command
* Created: `app/Console/Commands/SupportProjectsIntegrity.php`: `php artisan support-projects:integrity {--tenant=} {--json} {--limit=200}`; read-only (the test records every query and asserts only SELECT / PRAGMA / WITH), exit 0 clean / 1 with findings, counts exact while the list is capped.
* Finding codes (17): `parent_missing`, `parent_other_tenant`, `parent_other_year`, `parent_not_standard`, `parent_is_child`, `child_not_support`, `support_no_customer`, `customer_missing` (missing, other tenant, or deleted organisation), `ticket_link_ticket_missing`, `ticket_link_ticket_other_tenant`, `ticket_link_ticket_deleted`, `ticket_link_project_missing`, `ticket_link_project_other_tenant`, `ticket_link_project_not_support`, `ticket_link_customer_mismatch`, `task_two_homes`, `ticket_task_filed`.
* Tests (5 / 61): a healthy world reads clean; every kind of orphan is PLANTED by writing the broken row and must be named with the right row ids; it writes nothing and says the same thing twice; `--tenant` and `--limit`; on a host before the migration it says so and exits 0.
* Found by my own test and fixed: a second in-process run double-counted (state is now reset per run).

### WP-A10 Audit
* Changed: `app/Services/TaskManagement/TaskAuditService.php`: `before.planned_start_date`, `after.task_date`, `after.planned_start_date`, top-level `via` and `batch_id`, each ONLY when the caller passes it. An event that passes none is byte for byte what it was; a status event never gains the new keys.
* Tests (5 / 23) `TaskAuditAfterValuesTest`: the new keys, the untouched old shapes (`array_keys` compared), the status projector still reads `after.status` (it detects a reopen), the real route records after / via, the old reader of `before.task_date` finds the old due date in old and new events alike, the Activity feed lists the event.
* Consumers checked by grep [read in source]: the status projector, the Activity feed, `BackfillExtensionDates` (reads `payload.before.task_date`).

### Extra: scenarios the brief did not number
`ScheduleScenariosTest` (7 / 53): DT-17 (cycle, cross-project edge, self edge and duplicate keep the existing sentences and write nothing), DT-20 (a task in two projects is one row with two project labels, both Gantts show the same dates), DT-21 (a move outside the project's dates is allowed and the project's own dates and `updated_at` do not move), DT-22 (a weekend is allowed; the feed says the weekend days), DT-26 (the milestone rule: privileged as before; today the route's own `milestone.manage` gate still stops a plain-role manager; behind an opened route the controller must be the only gate and refuses a stranger, a team member and a Support manager acting on a MAIN project).

### Final folder runs
* `tests/Feature/SupportProjects`: `OK (221 tests, 1728 assertions)` in the run before the fix of section 8 [verified, `exit=0`]; after the fix (one guard, one new test) and the removal of a leftover debug print from `GanttFeedTicketsAndBudgetTest` (re-run alone afterwards: 8 / 89): `OK (222 tests, 1737 assertions)`, `exit=0` [verified: the final run started after the last edit of application code and before the debug print was removed; the file that lost the print was re-run alone].
* `tests/Unit/SupportProjects`: `OK (35 tests, 40 assertions)`, `exit=0` [verified, run after the fix].

## 4. The lead's three real-data Gantt cases (mid-task note)

All three are tests in `tests/Feature/SupportProjects/GanttFeedDependenciesTest.php` (8 / 63, green):

1. Edges that point at soft-deleted tasks (tenant 6, ids 21 and 22): `test_dependencies_that_point_at_a_deleted_task_are_skipped_without_an_error_and_are_not_counted`, plus `test_an_edge_to_a_task_that_does_not_exist_at_all_or_to_itself_or_of_another_organisation_is_skipped_too`. The feed filters `predecessor.deleted_at` and `successor.deleted_at` like `DependencyController::dependencyQuery`; the edge is not in `dependencies[]`, not counted, no error.
2. Edges whose two tasks share no project (tenant 3, ids 1 and 2; one task has no project at all, the other names a project they are no longer both in): `test_edges_between_tasks_that_share_no_project_are_skipped_and_no_project_is_invented`. Skipped, never thrown, no `project_id` made up.
3. 19 of 22 real FS edges with the same due date and no start dates: `test_the_real_census_19_same_day_edges_with_no_starts_are_incomplete_and_only_the_one_contradiction_is_violated` builds the exact shape (22 FS edges, 19 of them same-day with no starts, plus one SS) and asserts `incomplete` for those, never `violated`; the one real contradiction is the only `violated`. Also `test_an_edge_between_two_dated_tasks_says_ok_or_violated_and_the_date_it_implies`.

The pure state function is also pinned in `tests/Unit/SupportProjects/DependencyScheduleRulesTest.php` (35 / 40). The baseline checker `_evidence/e2e/sp_invariants.php` was not run (the lead's note said "for information; do not run it").

## 5. Neighbouring suites: before and after

Raw lines: `_evidence/backend/A-neighbour-baseline-summary.txt` (35 files) and `A-neighbour-final-summary.txt` (44 files) and `A-neighbour-rerun-after-fix-summary.txt`; the runner is `A-run-suites.sh`.

| Moment | Files | Tests | Assertions | Result |
|---|---|---|---|---|
| Baseline, before my first edit (WP-A0) | 35 | 665 | 5,148 | all OK [verified] |
| After WP-A3 (before the A5 clause existed) | 35 | 669 | 5,170 | all OK [verified: `A-neighbour-after-a3-summary.txt`; only `TaskManagementControllerImportsTest` grew, 60 to 64: it counts files] |
| Final, 15 Dec evening (44 files = the 35 + 9 more: Evidence, Competency, Audit and Menu-rights suites) | 44 | 787 | 6,048 | 43 OK in the first pass; `SupportQueueAndProjectLinkTest` 1 failure; after the fix it is OK (28 / 151) and the other three suites that read the edit rule were re-run OK [verified] |

Differences between the baseline and the final over the same 35 files, with the cause of each [verified by comparing the two summaries file by file]:
* `tests/Unit/TaskManagementControllerImportsTest.php` 60 / 412 to 70 / 471: it scans the imports of controller and service files, so it grows with every file added to those folders (mine and other sessions'); not a behaviour change.
* `tests/Feature/ProcessBuilder/CharacterizationFixedOnPurposeTest.php` 22 / 200 to 24 / 209: another session's untracked work (`tests/Feature/ProcessBuilder/` is untracked and was written to at 18:24 today); not mine.
* `tests/Feature/SupportQueueAndProjectLinkTest.php` 28 / 151 to a failure to OK 28 / 151 again: section 8.
* The 9 added files (`BackfillEvidenceCommandsTest` 7/48, `EvidenceBackfillTest` 12/90, `TaskCompetencyLinkEndpointsTest` 16/78, `TaskEvidenceRecorderTest` 25/90, `TaskEvidenceStrengthTest` 4/18, `Unit/Audit/AuditChangeFloorTest` 5/66, `Unit/Audit/AuditCoreTest` 10/63, `MenuRightsEnforcementRulesTest` 7/253, `MenuRightsEnforcementTest` 24/126) were added because they read the files I changed (the audit service, `routes/api.php` rules). All OK.

## 6. Census of the readers of a project id (WP-A4: "list what you found and decided")

Method: `grep task_management_projects` over all of `app/` (28 files, 78 hits), then the readers that return a project's NAME or id to a person [read in source]. Decision per reader:

| Reader (file: line) | What it returns | Decision |
|---|---|---|
| `ProjectController` index / show / linkable tasks / workstreams / implementations / options | the project | gated by `ProjectVisibility`, tested |
| `Concerns/BuildsProjectOptions.php` (project pickers) | project names | gated, tested |
| `WorkstreamController` (through the trait's two scope methods) | workstream list, detail, editors, links | gated, tested |
| `DependencyController` (list, `project_id` filter, milestone list, pickers; milestone writers) | edges, milestones, project names | gated, tested; the milestone writers get the DT-26 rule |
| `GanttFeedService`, `SupportProjectTickets`, `SupportProjectTicketController` | my own readers | gated, tested |
| `GlobalSearchController.php:75` | project name or code in the global search | NOT gated: splice 4 |
| `BacklogController.php:283, 332` | project name on a backlog item; filing under a project | NOT gated: splice 5 (optional) |
| `CrmOrganizationController.php:730`, `CrmOpportunityController.php:979` | the "linked projects" tab: id, code, name, status, priority of every project whose customer is the record | NOT gated, a real leak (the customer of a Support Project is exactly the organisation): splice 7 |
| `CalendarFeedService.php:238, 280` (milestones, checkpoints) | every project's milestones and checkpoints in the date range, with the project's name | NOT gated: splice 8 a to c |
| `CalendarFeedService.php:105, 160` and `WorkspaceController.php:1085` | the project NAME on a person's own task chip, and on an event linked to a project | left; optional splice 8 d: Q20 |
| `CalendarController.php:648` (`linkedTargetExists`) | accepts a link to any project of the tenant | NOT gated: splice 9 |
| `front_desk/BulkTaskController.php:675, 699` | the bulk CSV import files tasks into a project by code or name | NOT gated: splice 10 |
| `WorkstreamRecordController` (writes only) | resolves a workstream by tenant only | optional splice 11 (status code only) |
| `MyTasksController.php:198` and `LinkedTaskService::visibleToSql` (line 200) | a task filed in any project is readable by id by the whole organisation | not changed (existing rule; the file has another session's edits): Q19 |
| `TaskManagementReportModules.php:197` (report builder "projects") | all projects to anyone with the Reports right | not touched (another session's uncommitted work): section 9 |
| `AI/Examples/Sources/TaskSources.php:214`, `AuditLogController.php:175` | the AI examples source (administrator scope); the audit viewer's project filter | left, reasons in splice section 12 |
| `WorkstreamRollup`, `DepartmentMergeService`, `DepartmentsDedupe`, `OrganisationReferences` | no route returns their project rows | no change |

## 7. Decisions where the contract was silent, and contract questions

Each row: what I did (a decision, safest reading) and the question for the lead or the owner. Q-numbers are used in `A-splices.md`.

| Q | Topic | What I did | Question or recommendation |
|---|---|---|---|
| 1 | The feed's `order` field | CONTRACT 5 names `order`; I send `order` carrying the row KIND (the contract's literal word), plus `kind` (same value) and `position` (the display index) | Is `order` meant to be the display position? If so, the client must read `position`. One-line change in `GanttFeedService` |
| 2 | Audit `after` values | recorded only for versioned requests (with `expected` or `via`); the Calendar path stays before-only so DT-27 / WP-A1 stay byte-identical | Recommend recording `after` for every schedule write (one line in the service); needs your word because it changes the Calendar's event payload |
| 3 | Stored-pair `start <= due` | enforced only for versioned requests; the legacy route keeps its request-local `due >= start` check | Recommend enforcing it everywhere; same reason as Q2 |
| 4 | Compare-and-set | a locked read plus a compare inside one transaction, not "UPDATE ... WHERE date = expected" and counting affected rows (MariaDB reports 0 affected rows for an UPDATE that changes nothing) | `lockForUpdate` cannot be exercised on SQLite: unverified; please re-check on MariaDB |
| 5 | D6 "due-only" rule | FS: violated iff the successor's due is before the predecessor's due plus lag; SS: the analogue with the predecessor's start; FF and SF have no due-only exception; at lag 0 this equals the literal rule | Confirm the generalisation to lags |
| 6 | Tickets | search text = ticket number, title, organisation (plus the task's title on the derived bar); linking needs Projects EDIT plus Tickets VIEW only, no creator / manager / sponsor check; the customers must agree only when BOTH the ticket and the project name one, and a ticket with no organisation can be linked | Should linking also require authority over the project? Should a ticket with no customer be linkable? |
| 7 | Archive verb | `POST /api/support-projects/{id}/archive` needs the edit right AND the controller's manage rule; the contract names no verb | Confirm edit, or add a delete right |
| 8 | DT-26 milestones | the rule lives in `DependencyController` (privileged, or creator / manager / sponsor of a SUPPORT project for that project's milestones); the three milestone routes still carry `milestone.manage` so a plain-role manager is stopped at the door today; a milestone's feed `can.move` is "privileged only" | Splice 3 widens the route and then `can.move` should follow; owner's word needed |
| 9 | D2 one home | enforced in BOTH directions, at the linker, `attachTask` and `syncTasks` | The contract lists one direction explicitly; confirm both |
| 10 | D4 "active" and "late" | active = not archived and status not COMPLETED / ARCHIVED; late = active AND (its own due date is past OR it holds an overdue task) [read in `ProjectController::implementations`] | Confirm the definition |
| 11 | List wrapper | the Support list answers `data.projects` plus `pagination`, like the generic project list | Confirm the client reads that |
| 12 | Query budget | 8 queries (7 privileged) in the steady state; a cold schema cache costs about 5 more once a minute per connection [inferred from the five schema probes in `SupportProjects::schema()`] | The brief says "at most 8": accepted as warm-cache |
| 13 | Support item dates | both `start` / `due` and `start_date` / `due_date` are sent | Drop one once the client is chosen |
| 14 | Tasks with no due date | appear in `rows` AND in `unscheduled[]` | Confirm the client does not double-draw them |
| 15 | PRIVATE tasks | the feed shows a PRIVATE task only to its assignee, even to a privileged viewer: the Calendar's rule; the Dashboard's `LinkedTaskService::visibleToSql` also shows it to a privileged viewer [read in source, line 184] | Confirm which rule the Gantt follows |
| 16 | Dependency filter by a hidden project | answers an empty list, not 404, so that hidden equals missing | Confirm |
| 17 | A STANDARD id on a Support route | 404 | Confirm |
| 18 | `lock` reason | computed only for tasks that stand for a calendar event and for completed tasks; a date owned by a CRM record is refused by the server at write time, not predicted by the feed | The client may want a lock reason for those too: needs a source mapping |
| 19 | Tasks of a Support Project | stay readable by id to the whole organisation: `MyTasksController::show` (line 198) and `LinkedTaskService::visibleToSql` treat "filed in any project of this organisation" as visible; D12 hides the project RECORD, not its tasks. I did NOT file a ticket's own task in a project for this reason | If the owner wants the tasks hidden too, those two rules need "and the project is visible"; `LinkedTaskService.php` is another session's file |
| 20 | Project name on a person's own task chip | unchanged: the Dashboard and Calendar name the project that holds the viewer's own task, even a hidden Support Project; the Gantt feed withholds a hidden project's name | Optional splice 8 d if the owner wants it hidden there too |

Where the contract was silent and a question was not needed, the decisions are inside the work package sections above.

## 8. The one regression I made, and how it was found

* Symptom [verified]: in the final neighbouring pass, `tests/Feature/SupportQueueAndProjectLinkTest.php` failed: `test_a_person_with_nothing_to_do_with_a_task_cannot_rewrite_or_re_date_it_but_its_people_and_an_administrator_can` expected 403 and got 500: `PDOException ... no such column: p.archived_at` raised from `TaskEditAccess::runsAProjectHolding` (the WP-A5 clause), reached through `LegacyTaskController::update`.
* Cause [read in source]: that suite builds a small `task_management_projects` table with no `archived_at`; my guard `SupportProjects::projectTablesReady()` only asked whether the two TABLES exist. The same suite had passed after WP-A3 (the clause did not exist yet) and was not in the set I re-ran after WP-A5: it was caught only by the final full pass.
* Fix: `app/Services/TaskManagement/SupportProjects.php`: the cached schema fact `projects` now also requires the columns the clause reads (`task_id`, `project_id` on the link table; `sub_institute_id`, `syear`, `status`, `archived_at`, `created_by`, `manager_id`, `sponsor_id` on the projects table), so a host or fixture lacking one answers "no project grants anything", which is what the check did before it existed. The only user of the guard is `TaskEditAccess` [verified by grep].
* Test added: `ScheduleVersionedRouteTest::test_dt09_a_projects_table_without_a_column_the_authority_check_reads_gives_no_authority_and_no_error` (passes with the fix [verified]); it first proves the manager CAN move the task while every column exists, then drops `archived_at` and asserts 403 (not 500), nothing moved, and the assignee still can. I did not run it against the old guard (no mutation while other runs were in flight); the failing neighbouring test is the evidence that the old guard produced the 500 [inferred].
* After the fix [verified]: `SupportQueueAndProjectLinkTest` OK (28 tests, 151 assertions); `TaskDetailCanFlagsTest` 5 / 26, `WorkspaceOngoingAndVisibilityTest` 20 / 112, `TaskListAndSearchVisibilityTest` 8 / 56 OK (`A-neighbour-rerun-after-fix-summary.txt`).
* Lesson for the lead's mutation round: other suites build minimal copies of the project tables; a new column or table read by shared code must be guarded the same way. Other shared code of mine that reads project columns: `ProjectVisibility` (guarded by `SupportProjects::ready()`, which asks for my two columns), `ProjectController::projectQuery` (the parent join only when ready), `DependencyController` (visibility only when ready), `WorkstreamController` (through `ProjectVisibility`). All of these passed the 44-file pass.

## 9. Not done, and not verified

Not done:
* **My own mutation spot-checks were NOT run** (I stopped at the safe stop; I had decided to run them in a scratch copy, not in place, because other tracks work in the same tree). So the sentence "every test can fail" is [inferred] from reading the assertions, not shown by mutation, except where noted. Targets I would mutate, and the test I expect to catch each [inferred from the test names]: `ProjectVisibility::canSee` (drop the creator, manager, sponsor, member, view-right or privileged branch, or `whereVisible` to a no-op) -> `ProjectVisibilityReadersTest::test_every_reader_gives_a_support_project_to_the_same_people_and_to_nobody_else` (names the reader and the subject); `TaskEditAccess::runsAProjectHolding` (drop the archived, year or tenant condition) -> the three `test_dt09_*` tests; `TaskScheduleService` (the COMPLETED refusal, the strict date, the stored-pair `>`, the compare of `expected`) -> `test_dt13_*`, `test_dt25_*`, `test_dt06_*`, `test_dt18_*`, `test_dt23_*`; removing `lockForUpdate` is NOT detectable on SQLite (survives); `DependencyScheduleRules::state` (`<` to `<=`) -> the unit test and `DependencySchedulePinTest` and `GanttFeedDependenciesTest`; `GanttFeedService` (the ongoing, PRIVATE, deleted exclusions, the shared-project skip) -> `GanttFeedTest::test_a_deleted_task_an_ongoing_responsibility_and_somebody_elses_private_task_are_not_drawn` and `GanttFeedDependenciesTest`; `SupportProjectTickets` customer match -> `SupportProjectTicketsTest`; `ProjectTaskLinker::homeRefusal` -> `ProjectOneHomeTest`; `ProjectController::parentProblem` archived check -> `SupportProjectApiTest`; the batch rollback (`throw` to `continue`) -> `ScheduleBatchTest` (mid-failure); the menu migration's tenant check -> `SupportProjectsMigrationsTest`; each integrity finding -> `test_every_kind_of_orphan_is_named_with_the_row_it_is_in`. Recipe for a scratch copy (a real copy of `vendor`, not a junction: a junction loads the original `app/`): copy `app bootstrap config database routes resources tests artisan composer.json phpunit.xml vendor` with `robocopy /MT` excluding `vendor\google\apiclient-services`, use a short path, never copy `.env`.
* Splices 1 to 11 are written but NOT applied (not mine to apply). Until splice 7 to 10 are applied, the CRM tabs, the Calendar, the link check and the bulk import can still name or accept a hidden Support Project (section 6).
* The report builder's "projects" table (`TaskManagementReportModules.php:197`) lists every project, Support Projects included, to anyone with the Reports right: not touched (another session has uncommitted changes in that file); needs a row filter by `ProjectVisibility::visibleSql`.
* `docs/agentic-crm/DB-CHANGELOG.md` rows 129 to 131: splice 6 (the file is another session's).

Not verified:
* Everything MariaDB / MySQL [unverified]: the three migrations were run only through their sqlite branch; the raw ALTER and CREATE, the `information_schema` guard queries, `SELECT ... FOR UPDATE`, time columns returning `HH:MM:SS`, the `FIELD()` / `CONCAT_WS` shims being faithful. No `zz_probe_` rehearsal was done (not allowed). DB-RULES says rehearse before live.
* Real concurrency [unverified]: DT-23 is two sequential calls; the lock is untestable on SQLite.
* The real route table [unverified]: `routes/api.php` does not yet `require` my file; the test world loads `routes/support_projects.php` under `Route::middleware('api')->prefix('api')`, which is what the framework wraps around a required routes file [inferred from `routes/audit.php`]. After splice 1, run `php artisan route:list --path=support-projects`.
* The menu migration against the REAL menu tree [unverified]: tested on a tiny tree; whether `/module/crm/support` exists on dev and live as the migration expects was not read (no database access); the memory says organisation 6 only.
* Wall-clock time and large data [unverified]: only query COUNTS are asserted; the feed caps at 3,000 tasks (`MAX_TASKS`).
* No browser, no frontend (Tracks B and C). The client contract (the field names) is what CONTRACT section 5 says plus Q1, Q11, Q13, Q14.
* That every hunk in my eight edited files is mine [inferred]: at my first edit none of the eight was modified by another session, and I have not seen another session's diff in them since; I did not re-audit `git diff` line by line at the end.
* Other sessions' uncommitted work (`LinkedTaskService.php`, `routes/api.php`, `routes/platform.php`, `TaskManagementReportModules.php`, `tests/Feature/ProcessBuilder/`) was not touched and not analysed beyond the neighbouring-suite numbers.

## 10. Files

The complete list of every file I created or edited, with explicit paths, is in `briefs/A-worklog.md` section "Files". Created: 11 files under `app/` (1 command, 3 controllers, 7 services), `routes/support_projects.php`, 3 migrations; edited: the 8 existing files of the brief (`ProjectController`, `TaskScheduleController`, `WorkstreamController`, `DependencyController`, `Concerns/BuildsProjectOptions`, `TaskEditAccess`, `TaskAuditService`, `ProjectTaskLinker`). Tests created: 16 classes plus the world trait in `tests/Feature/SupportProjects/`, 1 class in `tests/Unit/SupportProjects/`. Evidence: `_evidence/backend/` (this report, the test names, the neighbouring-suite lists and summaries, the runner).

## 11. Splices

`briefs/A-splices.md` lists 11 numbered splices with the exact anchor and replacement for each, and a table at its head: 1 REQUIRED (`require __DIR__.'/support_projects.php';` at the end of `routes/api.php`); 6 REQUIRED (DB-CHANGELOG rows 129 to 131, renumber at splice time); 2, 4, 7, 8 (a to c), 9, 10 RECOMMENDED; 3, 5, 8 (d), 11 OPTIONAL. Section 12 there lists readers that need nothing from me; section 13 is for information (no change to `routes/platform.php` is needed; the optional D1 shadow rule).

## 12. How to re-run

```
cd C:\Users\MILAN\Downloads\hp_erp
php vendor/phpunit/phpunit/phpunit --no-progress tests/Feature/SupportProjects < /dev/null
php vendor/phpunit/phpunit/phpunit --no-progress tests/Unit/SupportProjects < /dev/null
php vendor/phpunit/phpunit/phpunit --no-progress tests/Feature/SupportProjects/<Class>.php < /dev/null   (one class)
bash Docs/support-projects/_evidence/backend/A-run-suites.sh <outdir> Docs/support-projects/_evidence/backend/A-neighbour-suites-final-44.txt   (the 44 neighbouring files, one process each; <outdir>/summary.txt)
php artisan support-projects:integrity --json   (read-only; after the migrations and splice 1 on a host that has a database; NOT run by me)
```
Result of the last run (15 Dec, after the final application edit): Feature `OK (222 tests, 1737 assertions)`, Unit `OK (35 tests, 40 assertions)`, both `exit=0` [verified].

For the lead's two spot-checks, the cheapest to verify: (a) the folder run above (expect 222 tests / 1,737 assertions and 35 / 40); (b) the section 8 claim: in `app/Services/TaskManagement/SupportProjects.php` revert the `projects` fact to the two `hasTable` calls and run `SupportQueueAndProjectLinkTest` (expect the 500) and `ScheduleVersionedRouteTest --filter test_dt09_a_projects_table` (expect a failure).
