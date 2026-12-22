# Track B2A - My Tasks, Dashboard (Workspace), Task Calendar feed, task list and search: ongoing, source, counts, visibility

Read `COMMON-RULES.md` first. Audit rows: AU1 A01-A16, A33 (read), section 5 (who may see) and F1/F2/F3/F6 of section 2; AU3 F1, F6, F7, F11 (My Tasks and Dashboard parts), 2.2 and 3.4; AU2 R1-R3, R5-R10, R12.

## Goal
Every task reader you own shows a task with `source = {type,id,label,url,kind}`, treats an ongoing responsibility as its own thing (never "due", never "overdue", never "active work", never "completed by a person"), counts agree with the lists they open, and a linked task is only shown to people allowed to see it (C10.4).

## You own exactly these files
`app/Http/Controllers/Api/TaskManagement/MyTasksController.php`, `WorkspaceController.php`, `TaskListController.php`, `GlobalSearchController.php`, `CalendarController.php` (only the feed response and its ICS export), `app/Services/TaskManagement/CalendarFeedService.php`, and new tests `tests/Feature/MyTasksOngoingTest.php`, `WorkspaceOngoingAndVisibilityTest.php`, `TaskListAndSearchVisibilityTest.php`, `CalendarFeedOngoingTest.php` (extend `CalendarFeedLinkedEventsTest.php` if that is simpler; it is yours too).
Do NOT edit `LinkedTaskService.php`, `TaskStatusWriter.php`, `TaskBulkActionController.php`, `LegacyTaskController.php`, `TaskScheduleController.php`, `DeadlineExtension*`, `ProjectController.php`, `ProjectTaskLinker.php`, dashboards/reports/services of track B2B, `config/task_link_sources.php`, routes, migrations, any front-end file.

## Work items
**My Tasks (A01-A04).**
1. `group=ongoing` (assignee = me, `source.kind` ongoing). `all` still lists them (sorted last as today). `today`, `due_today`, `upcoming`, `recent` exclude them (use `LinkedTaskService::whereNotOngoing`), even when a start date exists. `subordinates` is unchanged.
2. `summary`: the four tiles exclude ongoing; add `ongoing` (count of my ongoing tasks). `group=due_today` gets the same "not completed" predicate as its tile. The `IN-PROGRESS` status filter matches the three spellings the tile counts. New `completed_since=YYYY-MM-DD` (C10.8).
3. `show`/`index`: `source` includes `kind` (it comes from `describe*()` already). `permissions()` gains `complete` and `set_due_date` (C10.3); for an ongoing task `complete=false`, `set_due_date=false`, `request_extension=false`; for others `complete` = `update_status`, `set_due_date` = `manage`.
4. `updateStatus`: confirm the refusal from `moveTo` comes back as HTTP 422 `{status:0,message}` before anything else is written (read the code order; the reply/remark write must not happen on a refusal). Test it.

**Dashboard / Workspace (A05-A12).**
5. `resource()` (list and detail) adds `source` (use `describeMany` once per page, not per row) and `ongoing` is derivable from `source.kind`. List accepts `kind=ongoing|action`; when `kind=ongoing` the `from`/`to` date window is not applied (an ongoing task has no date) but scope and visibility are.
6. `summary`: `active`, `by_status`, `by_priority`, `blocked_overdue`, `pending_review`, `overdue`, `due_today`, `due_week`, `completed_this_month` exclude ongoing (`whereNotOngoing`); add `ongoing`. `workload`: `active_tasks` excludes ongoing, add `ongoing_tasks` beside it, and tenant-scope the assignee join (A08 note).
7. `update` (A09): ask `ongoingRefusal` for `'complete'` (status COMPLETED) and `'date'` (a due date that differs) BEFORE the first write; answer 422 `{status:0,message}`. A refused edit writes nothing. Do not let an edit write `task_date` for an ongoing task in any way.
8. `destroy` (A10): refuse `'delete'` for ongoing before writing. (Bulk delete is another track's file; mention it in your report.)
9. `approve` reject (A12): the direct write of `ON HOLD` bypasses the status writer. Keep the write but afterwards tell the linked record in the same try/catch style `TaskStatusWriter` uses: `app(LinkedTaskService::class)->onTaskStatusChanged($tenant,$id,'ON HOLD',$actorId)` (a ticket must not stay Closed while its task is on hold).
10. **Visibility (F6, C10.4):** index and show use `LinkedTaskService::whereVisibleTo($query,'t',$viewerId,$privileged)` where `$privileged = SubjectAuthority::userSatisfies($userId, SubjectAuthority::TASK_PRIVILEGED)`. Select `visibility` where the resource needs it. An unlinked task is unchanged: add a test that proves a plain task is still listed to a colleague.

**Task list, search (A15, A16).** Same visibility rule; add `source` to each row; search matches title for linked tasks the caller may not see only through the rule above (i.e. such tasks are simply absent, so the LIKE on description is no oracle).

**Calendar feed (A13, A14, A33).** TASK entries carry `source`. The response gains a top-level `ongoing` array (C10.2) with the same visibility rules as task entries (owner, direct reports, calendar shares, privileged, PRIVATE hidden), never placed in a day, never counted as scheduled. ICS export excludes them (no date). Investigate AU2 R12 "Shared + My Team": write a test that shows whether an event is dropped by the feed while its task is not drawn by the grid's scope; if it reproduces and the fix is inside your files, fix it; if it needs the front end or `/workspace` scope, say so in the report.

## Facts to verify yourself
- The Task Calendar grid reads TASKS from `GET /workspace?from&to&scope`, not from the feed (AU2 R12); events and milestones come from `/calendar`. Confirm in `C:\Users\MILAN\Downloads\g2gv0\components\domain\task\task-calendar-view.tsx` (read only) before deciding how much weight the feed's `ongoing` list gets.
- Existing tests that touch your files must stay green: `tests/Feature/SupportQueueAndProjectLinkTest.php`, `TaskManagementTimesOnTheWireTest.php`, `CalendarFeedLinkedEventsTest.php`, `LinkedTaskServiceTest.php`, and any `*MyTasks*`, `*Workspace*`, `*Calendar*` test you find with `grep -l`.
- `visibility`, `approve_status` and `task_links` may be missing from other tests' sqlite fixtures: guard with `LinkedTaskService::enabled()` and `Schema::hasColumn` exactly where the existing code already does.

## Report
As in COMMON-RULES. Add a table: audit row -> closed / not closed -> test name.
