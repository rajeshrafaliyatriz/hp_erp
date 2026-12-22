# Track B2A report: My Tasks, Dashboard (Workspace), task list, search, Calendar feed (8 Dec 2026)

Tags: verified = I ran it; read = read in source; inferred; unverified. No server, no DB write, no commit, no sub-agent. Read-only runner used once on dev for SQL syntax.

## Result in one line
All work items of the brief are coded and tested. 3 existing tests outside my files are red or at risk (2 red by contract, listed below). Mutation proofs were done for most rules; the ones skipped or not provable are listed under "Not mutation-proven".

## Files changed (all in my list unless marked)
- `app/Http/Controllers/Api/TaskManagement/MyTasksController.php`: `group=ongoing`; ongoing out of today/due_today/upcoming/recent; `due_today` group excludes finished; IN-PROGRESS = 3 spellings; `completed_since`; summary tiles exclude ongoing + new `ongoing`; `can.complete`, `can.set_due_date`; ongoing => complete/set_due_date/request_extension false.
- `.../WorkspaceController.php`: `source` (+kind) on list, detail, update response; `kind=ongoing|action`; window skipped for `kind=ongoing`; summary/chips/by_status/by_priority exclude ongoing + `ongoing`; workload excludes ongoing, adds `ongoing_tasks`, tenant-scoped assignee join; update/destroy refuse before writing; reject tells the ticket/event; linked-task visibility (list, detail, cards); IN-PROGRESS filter = 3 spellings.
- `.../TaskListController.php`, `.../GlobalSearchController.php`: visibility rule + `source` per row.
- `.../CalendarController.php` (index only): response gains `ongoing`.
- `app/Services/TaskManagement/CalendarFeedService.php`: TASK entries carry `source`; ongoing never in a day; new `ongoing()`; event dedupe also asks the Dashboard visibility.
- New tests: `MyTasksOngoingTest` (15), `WorkspaceOngoingAndVisibilityTest` (20), `TaskListAndSearchVisibilityTest` (8), `CalendarFeedOngoingTest` (12).
- NOT in your list: `tests/Feature/TaskReadersWorld.php` (a trait, not a test: the shared in-memory fixture of the four tests; unique name, no collision). Delete or fold it if you object.

## Commands and results (verified, last run)
`php -d max_execution_time=0 vendor/bin/phpunit tests/Feature/<File>.php --no-progress --colors=never`
- MyTasksOngoingTest OK 15/64; WorkspaceOngoingAndVisibilityTest OK 20/111; TaskListAndSearchVisibilityTest OK 8/56; CalendarFeedOngoingTest OK 12/69.
- Neighbours OK: CalendarFeedLinkedEventsTest, TaskDashboardQuickFiltersTest, SupportQueueAndProjectLinkTest (28), TaskManagementTimesOnTheWireTest, LinkedTaskServiceTest (35).
- `php -l` clean on all 6 source files and the 5 test files.
- Red tests were seen before the code (first run: My Tasks 9 failed/2 errors, Workspace 14 of 18, List/Search 8 of 8 incl. missing `source`, Calendar 11 failed/errored); then green.
- Dev SQL syntax of the new workload and visibility predicates checked with ro.php on `mysql` (verified). Live has no `task_links`, so none of it runs there (switch off, tests prove old behaviour).

## EXISTING TESTS THAT GO RED BY CONTRACT (files not mine; please fix or authorise me)
1. `tests/Feature/MyTasksTodayGroupsTest.php::test_today_due_is_what_today_used_to_show` (~line 104): expects `[2, 3, 6]`; task 3 is COMPLETED. C10.2 / brief item 2 make `group=due_today` exclude finished, so it must be `[2, 6]` (and the docblock "finished or not" is now wrong). verified red.
2. `tests/Feature/TaskDetailCanFlagsTest.php::test_the_creator_can_manage_but_nobody_unrelated_can_do_anything` (~line 133): asserts exactly 7 `can` keys; C10.3 adds `complete` and `set_due_date`. Add both to the `array_fill_keys` list. verified red.
(SupportQueueAndProjectLinkTest was red for 2 tests mid-session because its `tbluser` fixture lacked `employee_id`/`deleted_at`, which the visibility SQL reads; another track fixed it, it is green now. Any other fixture that GETs `/workspace/{id}` with linked tasks on needs those two columns.)

## Audit rows
| Row | Status | Test |
|---|---|---|
| A01 My Tasks list/groups | closed | `test_the_ongoing_group_lists_my_open_responsibilities_and_nobody_elses`, `test_all_still_lists_them_after_the_dated_work`, `test_today_due_today_upcoming_and_recent_never_include_one_even_with_a_start_date`, `test_subordinates_is_unchanged...` |
| A02 summary tiles, due_today, IN-PROGRESS, completed_since | closed | `test_the_four_tiles_leave_ongoing_out...`, `test_the_due_today_list_leaves_out_the_finished...`, `test_the_in_progress_filter_matches_the_three_spellings...`, `test_completed_since_is_the_list_behind...` |
| A03 detail source.kind + can | closed | `test_every_row_and_the_detail_carry_source_with_its_kind`, `test_an_ongoing_task_cannot_be_completed_dated_or_extended...`, `test_every_other_task_has_the_two_new_keys...` |
| A04 updateStatus refusal | closed, confirmed (no code change: moveTo refuses before any write, controller returns 422 before the `reply` write) | `test_completing_an_ongoing_task_is_refused_before_anything_is_written` |
| A05 Dashboard list | closed (source, kind, visibility) | `test_every_row_and_the_detail_carry_source...`, `test_the_list_takes_a_kind...`, `test_a_linked_task_is_shown_only_to_the_people_who_may_see_it` |
| A06 Dashboard detail | closed (404 for a hidden linked task, source) | same + `..._on_a_project_...`, `..._private_linked_task_...` |
| A07 cards/chips/analytics | closed | `test_no_card_chip_or_chart_counts_a_responsibility_as_work`, `test_every_chip_and_card_number_is_the_number_of_rows_it_lists` |
| A08 workload | closed | `test_workload_leaves_a_responsibility_out_of_active_work...` |
| A09 update | closed | `test_an_edit_that_would_date/complete_a_responsibility_is_refused...`, `test_a_responsibility_can_still_be_renamed...`, `test_a_normal_task_is_dated_edited_and_completed_as_before` |
| A10 destroy | Dashboard destroy closed; bulk delete and `LegacyTaskController::destroy` NOT (other tracks' files, no ongoing refusal there) | `test_archiving_a_responsibility_is_refused...` |
| A11 follow-up | no change (see residual 3) | - |
| A12 reject | closed | `test_sending_back_a_completed_tickets_task_puts_the_ticket_back_too`, `test_approving_leaves_the_ticket_alone...` |
| A13 feed | closed (TASK source, ongoing list, never in a day) | `CalendarFeedOngoingTest` (shape, stray date, visibility, private) |
| A14 events dedupe | closed + tightened (see R12) | `test_an_event_whose_task_the_dashboard_would_hide...` |
| A15 /tasks | closed | `TaskListAndSearchVisibilityTest` (list tests) |
| A16 search | closed (hidden linked task is absent, so no LIKE oracle; `source` on hits) | search tests |
| A33 recurrence (read) | read: `CalendarRecurrenceService.php:46-49` refuses an undated task. A stray start date would let a responsibility recur; the `'recurrence'` refusal belongs to that file's owner. | - |
| AU3 F1 (my readers) | closed for Dashboard list/detail, /tasks, search; NOT for project picker, report engine, AI sources | list/search tests |
| AU3 F6 | my readers exclude ongoing from `pending_review`; stamping mirror completions approved is in TaskStatusWriter (read, not mine) | - |
| AU3 F7 / 3.4 PRIVATE | linked PRIVATE honoured in my readers; unlinked PRIVATE unchanged by contract (still not hidden in Dashboard/My Tasks subordinates). PRIVATE event -> PUBLIC task is the mirror's. | `..._private_linked_task_...` |
| AU3 F11 / 2.2 D1, D2 | closed for My Tasks and Dashboard | tests above |
| AU2 R1-R3, R5-R10 | backend half closed (source.kind, group, counts, can.request_extension=false); screens are F2 | - |
| AU2 R12 | half closed, see below | `test_r12_known_gap...` |

## R12 (Shared + My Team): reproduces, two causes
- Confirmed in `task-calendar-view.tsx` (read): tasks from `GET /workspace?from&to&scope=<viewScope>`, events from `/calendar` with `kind !== 'TASK'`.
- Cause 1 (fixed in my file): the feed dropped an event when its task was visible by a calendar share, but the Dashboard (C10.4) hides a linked task from a sharer who is not assignee/giver/manager/on a project. Both vanished. The dedupe now also applies `visibleToSql`; the event stays for that viewer. verified, mutation-proven.
- Cause 2 (NOT fixable in backend): scope. A manager on "My Department" whose report is in another department: grid does not draw the task, feed drops the event (feed does carry the TASK entry; the screen discards it). Test `test_r12_known_gap_...` pins it. Needs F2: draw the feed's TASK entries for linked events, or the endpoint must be told the scope (not in C10; I did not invent it).
- Recommendation for the ongoing list beside the grid: read `data.ongoing` of `/calendar` (same rules as events), not `/workspace?kind=ongoing`.

## Mutation proofs (label -> red test; every one "restored identical", own script with its own backup file)
My Tasks: group-ongoing-removed, today-etc-keep-ongoing, due_today-no-open-test, tiles-count-ongoing, ongoing-number-zero, in-progress-one-spelling, completed_since-keeps-ongoing / -ignored, can.complete / set_due_date / request_extension ongoing, can.complete-ignores-assignee, can.set_due_date-ignores-manage, updateStatus-writes-remark-after-refusal, group-ongoing-includes-ended, index/show source removed: all red.
Workspace: list/show/update no-source, kind-ongoing-ignored, kind-action-ignored (first SURVIVED, test strengthened, now red), window-applied-to-ongoing, ongoing-count-zero, kind-ongoing-includes-ended, summary active/pending_review/blocked_overdue/completed_this_month/by_status/by_priority, 7 chip definitions, workload active/overdue/ongoing_tasks/having/tenant join, update complete/date refusal, destroy refusal, reject-hook, priorities-without-assignee-join, vis. at index/show/summary cards/summary priorities, in-progress-one-spelling: all red.
Feed: tasks-keep-ongoing, ongoing visibility/private/ended/no-source/tenant join (first SURVIVED, test added, red), task-entry-no-source, event-dedupe-ignores-dashboard-visibility, controller-without-ongoing: all red.
List/Search: visibility removed, no-source, user_id missing: all red.

## Not mutation-proven (plainly)
- `applyVisibility` `enabled()` guard in WorkspaceController (survived: it only saves a profile lookup while the switch is off; equivalent).
- `CalendarFeedService::ongoing()` early `return []` when the switch is off (equivalent: `NOT (1 = 1)` returns nothing anyway; kept to save a query on live).
- Not mutated after the lead's stop order: the final Workspace IN-PROGRESS filter was mutated (red); nothing else pending. Switch-off tests exist for each reader but I did not mutate the switch itself.
- Broad regression was not run (per instruction); only my 4 files and direct neighbours; one earlier combined run of 9 files in one process (134 tests) was green before the last two edits.

## Decisions the lead should know
1. "Ongoing" list/count/`kind=ongoing` = ongoing AND not COMPLETED (an ended responsibility is not held any more; it stays in `all`). Same definition for My Tasks group, both `ongoing` counts, the feed list. Change if you want ended ones shown.
2. `completed_since` also leaves out ongoing so the card and the list agree.
3. Workload still lists a person who holds only responsibilities (HAVING active > 0 OR ongoing > 0).
4. Workspace cards, chips and charts also use linked-task visibility (not only the list), so numbers equal rows. Workload (tenant-wide aggregate, counts only) is not visibility-filtered.
5. Pre-existing bug found and fixed: `GET /workspace?scope=department` was a 500 (the by_priority query filtered `assignee.department_id` with no join). verified in sqlite, mutation-proven.
6. Feed TASK entries are not C10.4-filtered (share model; the feed selects no description).

## Outside my files / not done (residual)
1. My Tasks tiles On Hold / In Progress exclude ongoing but `group=all&status=...` includes an ongoing task in that status: card and list can differ by those. There is no `kind` param on My Tasks (not in C10); ask if you want one.
2. Bulk delete (`TaskBulkActionController`), `LegacyTaskController::destroy`/update, `TaskScheduleController`, DeadlineExtension*, `ProjectTaskLinker`, `CalendarRecurrenceService`: no ongoing refusal there (other tracks).
3. WorkspaceController `followUp` copies a linked task's description (CRM text) into an unlinked clone every colleague can see; `comment` and `updateVisibility` use `findTenantTask` without the C10.4 rule. Not in my brief; not changed.
4. `status=PENDING` filter on the Dashboard excludes blank-status rows while `by_status.PENDING` counts them (AU3 D3); not changed.
5. Me/HR/productivity/capacity/readiness counters, report engine, AI sources, project pickers: B2B.
6. Front end must read `data.ongoing` (calendar), `summary.ongoing`, `source.kind`, `can.complete/set_due_date`, `ongoing_tasks` (workload): API only is done.
