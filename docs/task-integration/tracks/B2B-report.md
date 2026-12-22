# Track B2B report - counts, dashboards, reports, projects, legacy readers (8 Dec 2026)

Tags: verified = I ran it; read in source = file read, not run; inferred; unverified.
Per the lead's speed instruction: no mutation proofs, no broad regression (one run of my tests plus direct neighbours).

## Result in one paragraph
Ongoing responsibilities are out of every "work" count in my files, projects and dependencies refuse them before writing, the readers that hid or crashed on a mirrored task are fixed, and the report engine's Tasks module has Source / Kind fields. Not done: the viewer rule (C10.4) is NOT applied inside the report engine (its files are not mine; only a helper is provided), and the mutation proofs were skipped on purpose.

## Tests run [verified]
- `php -d max_execution_time=0 vendor/bin/phpunit --no-progress --colors=never <21 test files>` = **OK (293 tests, 1470 assertions)**. The 21 files: my 5 new files, TaskWorkflowDetectorTest, CentralQueryBoundsTest, ModuleDataSourceExactCountTest, GroupOverviewTest, WorkstreamHealthTest, SupportQueueAndProjectLinkTest, TaskManagementControllerImportsTest, GroupXTaskManagementTest, TestRatingsReadersTest, UsableCompetenciesEngineReadersTest, UsableCompetenciesArchiveFlowTest, FoEngineEverywhereRadarAndProgressTest, ModuleAutoRegistrationTest, DashboardLinkResolverMyCapabilityTest, ExpiryWindowSingleSourceTest, TaskManagementTimesOnTheWireTest.
- `php -l` clean on every PHP file I touched [verified]. The blade file was rendered by a test [verified].
- Failing-first [verified]: OngoingCountsTest (13 tests: 12 failed + 1 error before the code, green after) and OngoingProjectsTest (7 of 7 red before, green after). OngoingLegacyReadersTest, OngoingReportFieldsTest and TaskWorkflowDetectorOngoingTest were written AFTER their fixes and were never run red [verified: honest gap]. Their rules are therefore not mutation- or red-proven.

## New test files (all mine)
`tests/Feature/OngoingCountersWorld.php` (shared in-memory fixture, trait, not a test), `OngoingCountsTest` (13), `OngoingProjectsTest` (7), `OngoingLegacyReadersTest` (7), `OngoingReportFieldsTest` (4), `tests/Unit/Intelligence/Central/TaskWorkflowDetectorOngoingTest` (2).

## Files changed (all in my list)
- `app/Services/Dashboard/MeDashboardService.php`: total, completion_rate, status donut, priority bars, upcoming list exclude ongoing; new `ongoing` count (held now, not completed); "due in 7 days" = today..today+6; clock is `now()`.
- `HrDashboardService.php` (Total Tasks / Completed), `WorkforceMetricsService.php` (overdue and blocked tiles): ongoing excluded.
- `Api/TaskManagement/ReportController.php` (productivity, delays), `CapacityController.php` (open_tasks; name lookup now tenant-scoped).
- `Services/Readiness/ReadinessGateRecomputer.php` task_hygiene: ongoing and soft-deleted out of numerator and denominator.
- `Domain/Intelligence/Detectors/Hr/TaskWorkflowDetector.php`: ongoing out of the population (open, overdue, undated, blocked, reopened).
- `Domain/AI/Conversation/OrganisationContext.php` "Open tasks": not COMPLETED, not ongoing.
- `Domain/AI/Examples/Sources/TaskSources.php` (workload, status, priority, schedule; `CURDATE()` replaced by the application date), `DashboardSources.php` (overdue_tasks, task_status), `Domain/AI/Reports/ModuleDataSourceCatalog.php` (`tasks.my_tasks` gets `kind` and `source`).
- `Domain/Reports/TaskManagement/TaskManagementReportModules.php`: fields `source_label` ("Source"), `source_kind` ("Kind"), sort-only `task_date_undated_last`; LEFT JOIN `task_links` only when `LinkedTaskService::enabled()`; helpers `kindSql`, `sourceLabelSql`, `scopeToViewer`. `SystemReportSeeds.php`: "All Open Tasks" sorts undated last.
- `Services/TaskManagement/ProjectTaskLinker.php`, `Api/TaskManagement/ProjectController.php` (attachTask, syncTasks before its delete, options, linkableTasks + `source`, tasks_total/tasks_completed, linkedTasks excludes ongoing + `source`), `WorkstreamRollup.php` (project totals and per-workstream tasks: same tenant/year as the card, ongoing out), `DependencyController.php` (store/update refuse 'dependency'; picker excludes ongoing; nodes and picker carry `source`).
- `Api/TaskController.php` (mobile counts): `deleted_at IS NULL`, ongoing out, statuses compared on UPPER/TRIM against the canonical words, new `On Hold` bucket, buckets merged by canonical name.
- `front_desk/taskController.php`: `index` (+ checkList) `deleted_at`; `taskAnalysisReport` and `edit` loader INNER to LEFT joins; `edit` also `deleted_at` and 404 when no row. `user/userReportController.php` (employeeReport joins to LEFT), `AJAXController.php` (employee task list: tenant + `deleted_at`), `lms/lmsActivityStreamController.php` (getTaskAssigned, getObserverAssigned: `deleted_at`), `resources/views/lms/newActivityStream.blade.php` (the two unguarded `Carbon::parse($value->task_date)`).

## Audit rows: closed / not closed
| Row | State | Test |
|---|---|---|
| AU1 A17, A18, A19 | closed | OngoingCountsTest: productivity, delay report, capacity (+name scope) |
| A28, A30 | closed | OngoingProjectsTest: owner link, manager link, replace-all, pickers, figures, dependencies |
| A29 | closed through A28 + rollup filters | OngoingProjectsTest (project figures, same tasks counted) |
| A23, A24, A32 | read only, not my files (A24 `DeadlineExtension*` is another track) | none |
| B01, B02, B03, B04/B05 | closed | OngoingCountsTest (Me, HR card, overdue/blocked tiles) |
| B06 | closed | OngoingLegacyReadersTest (mobile counts) |
| B07, B08, B09, B10, B13 | closed | OngoingCountsTest; TaskWorkflowDetectorOngoingTest |
| B11 | closed (kind, source columns) | OngoingCountsTest my_tasks |
| B12 | PARTLY: fields and sort done; viewer rule only as a helper (see below); the Events double count is only noted | OngoingReportFieldsTest |
| C01, C02, C03, C05, C09 | closed | OngoingLegacyReadersTest |
| C08 | edited (LEFT joins) but NOT run: employeeReport needs ~8 tables | none [unverified] |
| C04, C07 | not mine (lead's file / not in list) | n/a |
| F1, F2 (my readers), F6 (report) | F1 closed; F2 done on pickers, nodes, my_tasks; F6 helper only | as above |
| AU3 sec. 2 rows 5-14, 17, 19; F16, F17; D8 | closed in my files. F17: ProjectController and WorkstreamRollup now use the same tenant/year/ongoing/deleted filters; `WorkstreamController` detail list (not mine) still has none | OngoingProjectsTest |
| AU3 D3 (blank status), D9/F13 (two "team" meanings), F11 rest | not touched | n/a |
| AU2 R7/R28 (7 vs 8 days), R16, R26, R28 server side | closed | OngoingCountsTest, OngoingProjectsTest, OngoingReportFieldsTest |

## Found outside my files (not changed)
1. `app/Domain/Reports/ReportQueryExecutionService.php` + `Api/Reports/ReportController.php` + the two mailers: the engine takes no viewer and caches ONE result per organisation (`cacheKey`), so C10.4 cannot be applied from my files. Needed: after `buildBaseQuery`, call `TaskManagementReportModules::scopeToViewer($query, $primary->key, $viewerId, $privileged)` and put the viewer in the cache key; scheduled reports have no viewer (decide: run as the owner). Until then a Tasks report shows every task (incl. CRM text in Description) to whoever may run it [read in source].
2. The seeded "All Open Tasks" row already stored in `reports` for existing organisations keeps the old sort; only new organisations get the new seed. Fixing it is a data update (not allowed to me). The new sort field is available to anybody who edits the report.
3. `WorkstreamController.php` (~lines 290-300) workstream task list: no tenant/year/ongoing condition on `task` [read in source, AU3 3.3 item 5].
4. `Api/TaskManagement/ReportController::productivity` still INNER JOINs `tbluser` by id without the tenant (AU3 D13); not changed (outside the figure rules).
5. Front end: `GET /dashboard/me/summary` now carries `ongoing`; the legacy `/tasks/counts` rows carry a new `On Hold` key (additive). The "Due in 7 days" text needs no change (today..today+6 is 7 days).
6. `git stash list` shows `stash@{0}: On main: leftover from interrupted main pull` (not mine, only listed).

## Decisions for the lead
- `Kind` when linked tasks are off is `action` (true: no task is linked), not empty; `Source` is empty.
- HR task card shows no "+ N ongoing" figure (the card is three figures by design); Me dashboard has `ongoing`. Employee report `total_task` still counts ongoing because the same page lists those rows (C10.6).
- Legacy `/tasks/*` counts (created today/week/month) now exclude ongoing, which the brief did not list.
- `ProjectTaskLinker::link` refuses only linking, never un-linking (`project_id` null still works).
- The deprecated `PUT /projects/{id}/tasks` refuses the whole request if ANY id is ongoing, before it deletes anything.
- `ProjectController::linkedTasks` no longer lists a linked ongoing task, so the list matches the card.
- Project progress now ignores tasks of another year/organisation linked to the project (it used to count them; the card did not). On live this could move a percentage if such links exist (measured 0 on dev; live unmeasured).
- Line endings: my first scripted edits flipped five files to CRLF; I restored LF (`git diff --stat` shows only real changes). Two later scripted edits used binary-safe writes.

## Not proven / unverified
- SQL was run on SQLite only. MariaDB 10.1 (live) and 10.11 (dev) were not exercised: the new SQL is plain `NOT EXISTS`, `CASE`, `COALESCE`, `IN` [inferred portable]. `whereColumn('t.syear','p.syear')` relies on MySQL's case-insensitive column names (`task.SYEAR`) [inferred; ProjectController already does it].
- With linked tasks off, behaviour "exactly as before" was tested for Me, HR card, productivity, report fields and the detector, not for each remaining reader [partly verified; the helpers return `1 = 1`, read in source].
- No mutation proof for any rule. Rules covered only by tests written after the fix: legacy readers, report fields/sort/visibility helper, detector.
- `employeeReport` LEFT join edit, and the `Api/TaskController` yearly month grouping on MariaDB (`MONTH`, `MONTHNAME` were stubbed on SQLite) are unverified.
- No browser, no server, no database write; real column names checked with the read-only runner on dev and live (task.*, tbluser.*, task_links on dev only; absent on live) [verified].
