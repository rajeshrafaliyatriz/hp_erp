# AU3 - Audit of COUNTS, PERMISSIONS and SYNCHRONISATION for linked and ongoing tasks

Date 8 Dec 2026. Read-only audit; nothing was changed except this file. Backend `C:\Users\MILAN\Downloads\hp_erp` (branch Milan-2, uncommitted tree as found), front end `C:\Users\MILAN\Downloads\g2gv0` (read only). No server was started or called; the only database access was SELECT through the read-only runner on `mysql` (dev) and `live` (db3).

Claim tags: **[src]** read in source (file named), **[meas]** measured with SELECT (numbers given, query list in section 7), **[inf]** inferred from source without being able to run it.

State of the code audited: `config/task_link_sources.php`, `LinkedTaskService`, `CrmAssignmentMirror`, `MirrorCrmAssignments` middleware, `SyncCrmAssignmentTasks` and the schedule entry exist. **The C9 "ongoing" work (CONTRACT.md section C9) is NOT in the code yet** [src: no `kind => ongoing` anywhere in `config/`, `app/`, no refusal in `TaskStatusWriter::moveTo`, the `org_account` and `organization` entries are still two separate sources]. So section 2 audits both the code as it stands (what it would do to the owner's customer tasks today) and the C9 design (what every reader must change so an ongoing responsibility is counted correctly).

---

## 0. Findings that need a fix, ordered by risk

| # | Risk | Finding | Where |
|---|---|---|---|
| F1 | HIGH (disclosure, new with this work) | The mirror copies CRM personal and commercial data into `task.task_description` (lead email/phone, contact email/phone, invoice total and amount paid, opportunity value, quote total, contract usage, **the first 600 characters of an email body and of a market-signal body**). Task readers have no CRM right check, no per-task ownership check and ignore PRIVATE, so any employee of the organisation can read it: `GET /workspace` (scope `all` is the Dashboard default), `GET /workspace/{id}`, `GET /tasks` (full description), `GET /search` (LIKE on description = an existence oracle), the project "Link task" picker, the Reports engine (Description is a default column), the AI sources. A person without the CRM right to open the record can read it through the task. | section 3.5 |
| F2 | HIGH (the owner's new requirement) | An organisation owner's task is not "ongoing" anywhere. As the code stands it gets `task_date = the assignment day` (`LinkedTaskService::ensure`, `$fields['due_date'] ?? $now->toDateString()`), status PENDING and is never closed (`open => '1 = 1'`), so it is "due today" on day one and **overdue forever** in 9 readers (Dashboard overdue/attention/workload, Productivity and Delay reports, HR "Overdue tasks" tile, Me dashboard, Intelligence insight, Readiness hygiene, AI sources, plus the calendar badge). After C9 sets `task_date NULL`, the overdue readers become right by accident, but **14 readers (table rows 3-14, 18, 19) still count it as active/open/total** (capacity, completion rate, project progress, hygiene, Dashboard "Active"...). `kind` is read from the registry, not stored, so no SQL reader can tell: there is no way to exclude ongoing in SQL without a join. 1 task in each database already has `task_date NULL`, so NULL alone is not a safe marker. | section 2.3 |
| F3 | HIGH (isolation, pre-existing, also reaches mirrored tasks) | Writes on `task` by id with no tenant and no assignee check. **Live:** `lmsActivityStream.store` (`DB::table('task')->where('id', ...)->update(status, reply)`, single and batch form): any user with a web session and the Activity Stream menu right, of any organisation, can set the status of any task id. **Latent:** `PUT/POST task/update-status/{id}` (`TaskUpdateController::updateStatusAndDescription`: `taskModel::find($id)`, overwrites status and description) is dead today because it calls `$request->Token()`, which does not exist (BadMethodCallException, checked by booting the app and calling it); the day that typo is fixed it is a cross-tenant write. Both bypass `TaskStatusWriter`, so no ticket/event sync and (after C9) no ongoing refusal. | section 3.3 |
| F4 | HIGH (permissions and sync) | `task.update`, `task.status`, `task.comment` are not privileged abilities and these endpoints have no ownership check: `PUT /legacy-tasks/{id}` (full replace incl. title, description, due date, owner), `PUT /workspace/{id}/schedule` (any date, **including NULL**), `PUT/DELETE /workspace/{id}/recurrence`, attachments, subtasks, comments, time entries. Any employee can change anyone's task. For a linked task the edit is accepted, shown, then **silently reverted** by the 10-minute sweep (title, description, priority, due date, time) whenever the record changed in the last 24 h; only the assignee change is refused. | sections 3.1, 4 |
| F5 | HIGH (sync) | Delete paths leave the pair inconsistent. A deleted task keeps its `task_links` row, so the record is never given a task again (`SKIP_TASK_GONE`, unique key) and an owner change on an ongoing responsibility creates nothing. A deleted or hard-deleted record, a deleted or cancelled event, leaves the open task in the person's list for ever (counted as "record deleted, task left as is" only for soft-deleted records; a hard-deleted record is not even counted). | section 4.4 |
| F6 | MEDIUM-HIGH (counts) | Status moves made by the mirror when a record closes complete the task with the record's creator as actor. These completions land in "Finished, waiting for approval" (`pending_review`), "Completed this month" (keyed on `updated_at`), the person's completion rate and Recent; `syncFromSource` also bumps `updated_at` of already-finished tasks. Baseline already noisy: dev 952 of 993 completed tasks are "waiting for approval", live 77 of 1,214. | section 2.2 |
| F7 | MEDIUM-HIGH (permissions) | Event visibility is lost: a PRIVATE CRM follow-up becomes a task with `visibility NULL` (= PUBLIC everywhere). Readers disagree on PRIVATE anyway: only `CalendarFeedService`, the AI context builders honour it; My Tasks (subordinates group and detail), the Dashboard, `/tasks`, reports ignore it. | section 3.4 |
| F8 | MEDIUM-HIGH (sync) | Four status writers bypass `TaskStatusWriter` (so the ticket/event hook never runs): `front_desk\taskController::update`, `TaskUpdateController` (dead today, see F3), `lmsActivityStreamController::store`, and `WorkspaceController::approve` (reject writes `ON HOLD` directly). `tasks:reconcile-links`, named in CONTRACT C8 and in a code comment as "the drift report", **does not exist**, and the sweep only re-reads records updated in the last day, so task-side drift is never detected. | section 4.2 |
| F9 | MEDIUM-HIGH (counts, tenancy) | School-year rule. The mirror stamps `TenantSyear::for()` (the `academic_year` table); a tenant with no `academic_year` row gets nothing written (dev tenants 8 and 13 hold 63 tasks and have none); the ticket claim stamps the request's syear; CRM events default to the calendar year; tenants 6 and 3 already hold tasks in two years while `academic_year` lists one. An ongoing task is stamped once and, because the link exists, **disappears from My Tasks at year rollover and is never re-created**. | section 2.4 |
| F10 | MEDIUM (sync) | Claiming a ticket that has an old link returns somebody else's task. `ensure()` returns the existing task without looking at its assignee, `find()` does not look at `deleted_at`; so a ticket that was A's, unassigned, then claimed by B, answers 201 with A's (or a deleted) task id; the task moves only at the next sweep. | section 4.3 |
| F11 | MEDIUM (counts) | Eleven disagreements between places that should agree (card vs list, NULL status, IN PROGRESS spelling, school year, deleted rows, two project progress numbers, two "team" definitions, two calendar readers...). | section 2.2 |
| F12 | MEDIUM (sync) | Recurrence. A recurring mirrored task is cloned into unlinked, PENDING copies (no `task_links`, `visibility` not copied) that nobody keeps in step; recurring a CRM event produces occurrences that **lose `linked_type`/`linked_id`**, so occurrences 2..n are not CRM-linked and not mirrored. | section 4.5 |
| F13 | MEDIUM (counts, permissions) | Two definitions of "my team": `tbluser.employee_id` (54 users on dev; My Tasks Subordinates, Dashboard team, Calendar visibility) and `reporting_manager_id` (102 users; Intelligence, Readiness). Overlap: 1 equal, 4 different. A manager sees different people's mirrored tasks in different screens. | section 2.2 |
| F14 | MEDIUM (sync) | Extension flow on linked tasks: the approver is the task owner (`task_allocated` = the record's creator, or the assignee themself when the creator is not in the organisation); an approved new date on a record-owned due date is silently reverted by the sweep; an ongoing task offers "request extension" and an approval would turn it into a dated, soon-overdue task. | section 4.1 |
| F15 | MEDIUM (history) | No `created` / `assignee changed` audit event for mirrored tasks (direct inserts); status moves are attributed to the record creator; ON HOLD from a ticket writes `delay_reason = 'Updated from the linked record'` with no category (shows as "Uncategorised" in the Delay report). | section 4.6 |
| F16 | MEDIUM (counts) | Capacity check (threshold 10 open tasks) will flag every CRM owner; ongoing tasks add to it permanently. Its name lookup is not tenant-scoped. | section 2.2 |
| F17 | LOW-MEDIUM | A mirrored task can be attached to a project by its "creator" (the record's creator holds it via `task_allocated`/`created_by`) or any privileged user; never-completing tasks then cap the project's progress; `ProjectController::tasks_total` and `WorkstreamRollup` disagree on year/tenant filters. | section 2.2 |
| F18 | LOW-MEDIUM | Organisation owner has two fields (CRM `assigned_to`, Org 360 `owner_user_id`). Registry still has two source types for one customer, so two tasks are possible; after C9 the CRM page will show "Assigned to X" while the task belongs to Y when 360 owner is set. Measured: 0 accounts have a 360 owner today; 6 (dev) / 7 (live) are linked to a CRM organisation and all have the CRM field set. | section 4.1 |
| F19 | LOW | Reports engine counts a CRM meeting twice (event module + mirrored task module); the calendar's de-duplication exists only in the feed. | section 2.2 |
| F20 | LOW | Mirrored descriptions are a snapshot of fields that were true at the last sweep; `describeMany` runs one query per link for event/email/org_account types (N+1 on a 100 row page). | sections 2.1, 4.1 |

---

## 1. Method, and the two things I could not do

I read every task reader and every endpoint that returns or acts on one task (list in section 2.1 and 3.1), the mirror, the registry, the link service, the status writer, both calendars, the recurrence service, the CRM comment/audit traits and the front-end calendar. Counts were measured on dev and live with SELECT (section 7).

Not done: I did not run PHPUnit or call any endpoint (the servers belong to somebody else), so every behavioural claim about HTTP is **[src]** or **[inf]**, not observed. `task_links` has 0 rows on dev (cleaned after the earlier verification run) and does not exist on live, so nothing about link rows could be measured; I measured the underlying CRM, task and calendar tables instead.

---

## 2. COUNTS

### 2.1 Every place a task count or metric is computed (definitions)

"Open" below means `UPPER(COALESCE(status,'PENDING')) <> 'COMPLETED'` unless stated. "NULL date" = `task_date IS NULL`. "Ongoing" = the C9 task (NULL date, PENDING/IN-PROGRESS, never completed by the person).

| # | Reader (file) | Metric and rule | School year | Deleted | Assignee / scope | NULL date | Ongoing (as C9 intends) | Other sources |
|---|---|---|---|---|---|---|---|---|
| 1 | My Tasks cards (`MyTasksController::summary`) | due_today = `DATE(task_date)=today` AND open; on_hold = `UPPER(status)='ON HOLD'`; in_progress = IN (`IN-PROGRESS`,`IN PROGRESS`,`IN-PROGRES`); completed_this_month = COMPLETED AND `updated_at` in this month | yes (request) | yes | `task_allocated_to = me` | not due today | counted in in_progress/on_hold only; no "Ongoing" number exists | same row, no `source` knowledge |
| 2 | My Tasks group tabs (`applyGroup`) | today = start..due overlap AND open (start = `COALESCE(planned_start_date, task_date)`); **due_today = `DATE(task_date)=today` with NO open filter**; upcoming = start > today AND open; recent = `updated_at >= now-7d`; subordinates = assignee in `employee_id = me` (active, not deleted), no date, no PRIVATE filter | yes | yes | me / my reports | dropped from today, due_today, upcoming; kept in all, recent, subordinates (ordered last) | appears in All/Recent only: right for "not due", but there is no "Ongoing responsibilities" section | same |
| 3 | Dashboard cards and chips (`WorkspaceController::summary`, `quickFilter`) | active = open; pending_review = COMPLETED AND approve_status not in (approved,1,yes); blocked_overdue = ON HOLD OR (`task_date < today` AND open); completed_this_month = COMPLETED AND `updated_at` in month; chips: overdue = `task_date < today` AND open; due_today = `task_date = today` AND open; due_week = today..today+6 AND open; unassigned = assignee NULL/0 AND open; approved_review; sent_back; by_status folds 3 in-progress spellings; by_priority | yes | yes | scope `all` = whole organisation (default scope), mine, team (`employee_id`), department | not overdue/due | **counted in Active, by_status, by_priority** | same row |
| 4 | Dashboard workload (`WorkspaceController::workload`) | active_tasks = open; overdue_tasks = `task_date < today` AND open; per assignee; HAVING active > 0 | yes | yes | all assignees; `LEFT JOIN tbluser` on id only (no tenant) | not overdue | **counted in active_tasks** | same |
| 5 | Productivity and Delay reports (`ReportController`) | total, completed, open, overdue (`task_date < today` AND open), completion_rate = completed/total; delays = ON HOLD by `delay_category`, plus overdue list (100) | yes | yes | all assignees; **INNER JOIN `tbluser` on id only** (no tenant) | not overdue | **counted in total/open; lowers completion_rate** | same |
| 6 | Me dashboard (`MeDashboardService::taskSummary`) | status normalised; blank status = "Not started"; **overdue = `task_date < today` AND status IN (PENDING, IN-PROGRESS, IN PROGRESS, ON HOLD)**; past_due_untracked = blank status; due_next_7_days = today..+7 AND not COMPLETED; completion_rate = completed/total; upcoming list requires `task_date NOT NULL` | yes | yes | `task_allocated_to = me` | not overdue, not in upcoming | **counted in total/pending; lowers completion_rate** | same |
| 7 | HR / workforce tiles (`WorkforceMetricsService::overdueTasks`, `blockedTasks`; `HrDashboardService`) | overdue = `DATE(task_date) < today` AND open (blank = PENDING); blocked = ON HOLD; HR also total and completed | mandatory in Workforce, optional in HR (`if ($syear !== null)`) | yes | whole organisation (or one user) | not overdue | **counted in total; lowers completion** | same |
| 8 | Intelligence `TaskWorkflowDetector` | open, overdue (`task_date NOT NULL AND < today` AND open), blocked (ON HOLD), "undated open tasks (not measured)" | **all years by design** | yes | people in `PeopleScope` (`reporting_manager_id` for team) | listed as "not measured" evidence | **counted as open and as undated evidence** | same |
| 9 | `ReadinessGateRecomputer` `task_hygiene` | hygiene % = (total - overdue)/total; overdue = `task_date NOT NULL < today` AND `UPPER(TRIM(status)) NOT IN (COMPLETED, COMPLETE, DONE, CLOSED)` | **none** | **not filtered** | whole organisation | excluded from overdue, kept in total | **inflates the hygiene %** (denominator only) | same |
| 10 | Capacity (`CapacityController`) | open_tasks per proposed assignee, over_capacity if >= 10 | yes | yes | assignees named in the request; names read from `tbluser` with **no tenant filter** | counted | **counted as open load, permanently** | same |
| 11 | Project list (`ProjectController::projectQuery`) | tasks_total = linked tasks with `t.deleted_at IS NULL AND t.sub_institute_id = p.sub_institute_id AND t.syear = p.syear`; tasks_completed = COMPLETED | via project | yes | n/a | counted | counted, never completes | same |
| 12 | Project progress (`WorkstreamRollup::projectTotals`, `ProjectProgress`) | done/total over deliverables and every linked task (any status), done = COMPLETED | project only (**no `t.syear`, no `t.sub_institute_id`**) | yes | n/a | counted | counted, never completes: caps progress | same |
| 13 | Workstream health (`WorkstreamRollup::tasks`, `WorkstreamHealth`) | total, completed, overdue (`task_date` set and `< today`, not COMPLETED), blocked (predecessor unfinished); progress = (deliverables done + tasks completed)/(deliverables not dropped + tasks total) | project only | yes | n/a | counted, not overdue | same as 12 | same |
| 14 | Dependencies milestone counts (`DependencyController`), workstream detail task list (`WorkstreamController`) | same rule as 13; the workstream list reads `task` with no tenant/year condition on `t` | project / none | yes | n/a | not overdue | counted | same |
| 15 | Calendar page "N scheduled tasks" (`task-calendar-view.tsx`) | `visibleTasks.length` of rows loaded from `GET /workspace?from&to&scope` (overlap window: `COALESCE(task_date,planned_start) >= from AND COALESCE(planned_start,task_date) <= to`), paged 100 x max 20; "of M" = server total; overdue badge is client-side: not COMPLETED and **not ON HOLD** and end < today | yes | yes | scope: mine by default, `all` on the Shared tab | NULL date AND NULL start: absent | absent (no "Ongoing" list yet) | the CRM event comes from the feed (kind EVENT), its mirrored task from `/workspace` |
| 16 | Calendar feed and ICS export (`CalendarFeedService`, `CalendarController::index/export`) | `COALESCE(task_date, planned_start) BETWEEN from AND to` (a point, not a span); visibility = self + reports + shares, PRIVATE honoured | yes | yes | `visibleOwnerIds` (TASK_PRIVILEGED = everyone) | absent | absent | de-duplicates a CRM event against its task (point test) |
| 17 | Legacy mobile counts (`Api\TaskController::getTaskCounts/daily/weekly/monthly`) | by **`created_at`** window; status IN ('Completed','In Progress','Pending') (case-insensitive: `IN-PROGRESS`, `ON HOLD` and blank are not matched) | **none** | **not filtered** | tenant; user optional | n/a | counted on its creation day | same |
| 18 | Reports engine: "All Open Tasks", "Tasks by Status", "Tasks by Assignee (per Day)", Events reports (`TaskManagementReportModules`, `SystemReportSeeds`, `ReportQueryExecutionService`) | `status <> 'COMPLETED'` (blank excluded: 145 rows vanish), `group by status` on the raw string (spellings split, NULL group); tenant + `deleted_at` only | **none** | yes | any user who can run the report; joins `tbluser` on id only | counted | counted | the Events and Tasks modules both contain a CRM meeting |
| 19 | AI sources (`TaskSources`, `DashboardSources`, `ModuleDataSourceCatalog`) | COALESCE PENDING; overdue = `task_date < CURDATE()` AND open | optional argument | yes | `tasks.workload` is limited to the user unless admin; `dashboard.overdue_tasks`, `dashboard.task_status` are organisation-wide | not overdue | counted | same |
| 20 | Employee report (`userReportController`) | total and pending/approved/rejected by `approve_status` | yes | yes | one employee | n/a | counted | same |
| 21 | Extension queue badge (`DeadlineExtensionService::awaitingCount`) | pending extension requests this viewer decides (owner = `task_allocated`, or privileged) | yes | n/a | owner / privileged | n/a | an ongoing task can still receive one | same |
| 22 | Notification counters (`NotificationController`) | unread rows in `task_management_notifications` | n/a | n/a | recipient | n/a | **nothing is written for mirrored tasks** (no notification by design, C8) | the assignee learns of a mirrored task only by opening My Tasks |
| 23 | Capability / evidence counts (`TaskEvidenceRecorder`, `TaskCompetencyLinks`, `CapabilityEvidenceProjector`) | evidence rows only for tasks that have a competency link | n/a | n/a | assignee | n/a | none: mirrored tasks have no competency links [src: `task_links` is not read by these classes] | unaffected |
| 24 | Command Center cards | no read of `task` at all [src: no `task` reference in `CommandCenterService`, `CommandCenterAnalytics`, `CommandCenterCalendar`, `CommandCenterController`] | n/a | n/a | n/a | n/a | n/a | n/a |

All 24 readers read the `task` table only and know nothing of `task_links`. **[src]** Consequence: a mirrored task is counted exactly like a hand-made one everywhere, which satisfies "counted identically" for actions, and makes it impossible for any reader to treat an ongoing responsibility differently without new code.

### 2.2 Disagreements between places that should agree

| # | Disagreement | Evidence |
|---|---|---|
| D1 | My Tasks "Due Today" card (open only) vs the list it opens: clicking sets group `due_today` with status "all", and the group has no open filter, so completed tasks due today appear in a list the card did not count. | [src] `MyTasksController::summary` (`due_today` + `<> 'COMPLETED'`) vs `applyGroup` (`whereDate(task_date)` only); `my-tasks-view.tsx:178-181` |
| D2 | In-progress spelling. The cards and the Dashboard `by_status` fold `IN-PROGRESS`/`IN PROGRESS`/`IN-PROGRES`; the status filter on both lists is `UPPER(status) = 'IN-PROGRESS'`, so the card and the list differ by the other spellings. | [src] `MyTasksController::summary` vs `index`; `WorkspaceController::summary` vs `index`. [meas] 8 rows (dev) and 19 rows (live) carry the other spelling. |
| D3 | Blank status. Counted as PENDING (so overdue) by Dashboard, Workload, Productivity, Delay, HR tile, AI, Intelligence; **excluded from overdue** by the Me dashboard (shown as "Not started"), by "All Open Tasks" (`<>` with NULL), by Readiness hygiene (`NOT IN` with NULL) and by `/tasks/counts`. | [src]. [meas] 145 rows with NULL status on both hosts, all past due. |
| D4 | School year: Reports engine, Readiness, `/tasks/counts`, Intelligence (by design), AI (optional), `WorkstreamRollup` project totals have no year condition; every Task Management reader has one. | [src]. [meas] tenant 6 holds 1,635 tasks in 2025 and 5 in 2026; tenant 3 holds 469 in 2025 and 476 in 2026. |
| D5 | Deleted tasks: `/tasks/counts`, `/daily`, `/weekly`, `/monthly` and the Readiness hygiene total include soft-deleted tasks. | [src] no `deleted_at` condition in either |
| D6 | "Overdue" and ON HOLD: backend counts an ON HOLD task past its date as overdue (Dashboard, Reports, HR); the calendar card is drawn "not overdue" when ON HOLD. | [src] `quickFilter 'overdue'` vs `calendar-event-mapping.ts:101` |
| D7 | "Completed this month" is `updated_at` in the month, not a completion date, in My Tasks and the Dashboard. Anything that touches `updated_at` of a completed task moves it into the month: the mirror's field rewrite does this (it runs for a finished task whose record is still open), so do approvals, schedule edits and attachments. | [src] `MyTasksController::summary`, `WorkspaceController::quickFilter completed_month`, `LinkedTaskService::syncFromSource` (`updated_at => now()`; the completed guard only protects the assignee) |
| D8 | Project progress has three numbers for one project: `tasks_total/tasks_completed` (same year and tenant), `progress_basis.tasks` from `WorkstreamRollup` (no year or tenant condition on the task), and the workstream detail list (none). They agree today only because no task crosses a year or tenant. | [src]. [meas] 0 link rows with a year or tenant difference on dev; `ProjectTaskLinker` does not check the task's year when linking, so a row can appear. |
| D9 | "My team": `employee_id` (My Tasks, Dashboard team, Calendar visibility) vs `reporting_manager_id` (Intelligence, Readiness). | [meas] dev: 54 active users have `employee_id`, 102 have `reporting_manager_id`, 1 row equal, 4 different. |
| D10 | Two calendar readers for tasks: the page draws tasks from `GET /workspace` (organisation-wide when scope is `all`, no PRIVATE, overlap window) and events from the feed; the feed's own task reader (used by `GET /calendar` and the ICS export) is restricted to self, reports and shares, honours PRIVATE and uses a point test. | [src] `task-calendar-view.tsx:202`, `CalendarFeedService::tasks` |
| D11 | A CRM meeting is two rows (event + mirrored task): the Reports engine's Events and Tasks modules both count it, My Tasks/Dashboard count the task, the CRM Schedule tab and the Events report count the event. Only the calendar feed de-duplicates. | [src] `TaskManagementReportModules` |
| D12 | Assignee state: **1,080 open tasks belong to disabled or deleted users** (dev and live, identical), counted in the Dashboard's Active/Overdue and Workload but invisible to the people they are assigned to; the mirror adds to this because a record assigned to a disabled user gets no task but an existing task stays with its previous holder. | [meas]; [src] `CrmAssignmentMirror::assigneeProblem` |
| D13 | Assignee joins without a tenant condition: Workload, Productivity, Capacity names, Reports engine `u_assignee`/`u_allocator`, project `linkedTasks`. A department-only task stores a department id in `task_allocated_to` and reads as a stranger of another organisation. | [src]. [meas] 1 task on each host whose assignee belongs to another tenant; 352 tasks whose `task_allocated` (owner) is a user of another tenant; live has 6 tasks whose assignee id matches no user (they vanish from Productivity's inner join but are counted by the Dashboard). |
| D14 | "CRM says 98 leads, My Tasks says n": a task is made only for open records changed in the sweep window (`--since="-1 day"`), never for what was already assigned (no `--all`). Counts of "my leads" and "my lead tasks" differ by design, and there is no reconcile report to show the gap (command missing). | [src] CONTRACT C3, `routes/console.php`; [meas] live tenant 6: 82 open assigned leads |

### 2.3 Ongoing responsibility: what each reader does and what must change

Two facts decide the design. [src] `kind` is read from the registry, not stored (CONTRACT C9), so SQL readers cannot filter it; and [meas] 1 live and 1 dev task already have `task_date NULL` without being ongoing, so NULL is not a marker either.

**What the code does today for an organisation owner** (before C9): `ensure()` inserts `task_date = today`, status PENDING; `open => '1 = 1'` means the mirror never completes it; `syncFromSource` never touches `task_date` (the registry has no `due`). So it is "due today" once, then overdue every later day in readers 3, 4, 5, 6, 7, 8, 9, 19 (and the calendar badge, reader 15). [meas] baseline: dev tenant 6 already has 666 open tasks and all 666 are overdue; the first full backfill (`--all`) would put 21 (live) to 23 (dev) ongoing tasks on user 28 [meas: crm_organizations assigned_to = 28 for 21 of 23 live, 23 of 23 dev] and 21 organisation-owner tasks would join that overdue pile.

**After C9 (`task_date NULL`)**, for each reader:

| Reader | Today's result for a NULL-dated PENDING task | Should the ongoing task count? | Change needed |
|---|---|---|---|
| 1, 2 My Tasks | cards: not due; tabs: only All/Recent/Subordinates | its own "Ongoing responsibilities" section/number | add a section and an `ongoing` summary number; keep out of today/due_today/upcoming (already so) |
| 3 Dashboard Active / by_status / by_priority | counted | as "Ongoing responsibilities", not "Active work due" | exclude from `active`, add `quick.ongoing`; by_status should say so |
| 4 Workload | active_tasks counts it | no, separate column | exclude, add `ongoing_tasks` |
| 5 Productivity | total/open count it; completion_rate falls | no | exclude from total/open/completion_rate |
| 6 Me dashboard | total, pending, completion_rate, priority chart | no for completion_rate and "pending"; yes as its own tile | exclude, add tile |
| 7 HR tiles | total, completion | no | exclude |
| 8 Intelligence | open + "undated (not measured)" noise | no | exclude from open and undated |
| 9 Readiness hygiene | denominator only: % rises | no | exclude from the denominator |
| 10 Capacity | open load, forever | no (or weighted) | exclude |
| 11-14 Projects/workstreams | total never completes: progress capped | n/a (a responsibility is not project work) | refuse linking an ongoing task to a project in `ProjectTaskLinker` and `attachTask`/`syncTasks`; exclude in rollups as a guard |
| 15, 16 Calendar, ICS | absent (no date) | list beside the grid (C9) | needs an endpoint or flag; do not draw in a day cell |
| 17 `/tasks/counts` | counted on creation day only | n/a | none, or exclude |
| 18 Reports engine | "All Open Tasks" lists it with an empty date; "by status" counts it | a report field `kind` / filter | add `source_type` as a report field (join `task_links`) |
| 19 AI sources | counted in totals | no | exclude via the shared helper |
| 21 Extension queue | the assignee gets "Request extension"; an approval writes `task_date` | no extension on an ongoing task | refuse in `DeadlineExtensionController::store` and in `MyTasksController::permissions` |

**What I recommend as the one mechanism** (smallest change that makes the rule enforceable everywhere):

1. Store the kind: add `task_links.kind` (varchar(20) NOT NULL DEFAULT 'action'; additive, MariaDB 10.1 safe) written by `ensure()` from the registry; keep the registry as the source of truth and have the mirror correct it on each pass. This keeps the CONTRACT's "no new column on `task`" and gives SQL a marker: `LEFT JOIN task_links l ON l.task_id = t.id AND l.sub_institute_id = t.sub_institute_id AND l.kind = 'ongoing'`.
2. One helper (for example `App\Support\TaskManagement\TaskRules`) that adds the three predicates every reader needs: `workDue($q)` (not ongoing), `open($q)`, `ongoing($q)`; plus the year and deleted conditions. Replace the 14 inlined copies of `UPPER(COALESCE(status,'PENDING')) <> 'COMPLETED'`.
3. A census test: list every file that queries `task` (the 60 files found by grep) and require each to be registered with its declared treatment, so a new reader cannot ignore the rule.
4. Make the refusal real at every status writer (section 4.2), not only in `TaskStatusWriter::moveTo`.

### 2.4 School-year rule per source (the "SYEAR" column)

[src] My Tasks, Dashboard, reports, calendar page and every detail endpoint filter `SYEAR` with the request's syear (the user's session). The mirror writes `TenantSyear::for($tenant)` (the academic year containing today, else the newest `academic_year` row, else nothing). Consequences:

* **Tenants with no `academic_year` row get no mirrored task at all, silently** in the middleware path (the note exists only in the command's console output). [meas] dev: 20 organisations have users, 15 have an academic year; tenants 13 (45 tasks, year 2026) and 8 (18 tasks, year 2025) have none.
* **Calendar-year stamping already exists and splits tenants**: tenant 6 has 5 tasks under 2026 while its academic year is 2025 (FINDINGS: invisible in My Tasks); tenant 3 has 476 tasks under 2026 and an `academic_year` of 2025 only. The mirror would put tenant 3's mirrored tasks in 2025, the year those users may not be working in. [meas]
* **CRM events** take `now()->year` as syear when none is sent (`CalendarController::maybeDefaultCrmSyear`, `linkedEvents`) [src]; the 3 events on both hosts happen to carry 2025 [meas]. An event stamped with the calendar year and its task stamped with the academic year are in different partitions of the calendar feed and of `CalendarEventWriter::update` (which filters `syear`) [inf].
* **Ongoing tasks and rollover**: the task's `SYEAR` never changes; the link exists, so `ensure()` never creates a second task; in the next academic year the responsibility is invisible in My Tasks, the Dashboard and the reports until somebody reads the old year. Fix: the mirror must re-stamp `SYEAR` of open ongoing tasks to the current year on each pass (or ongoing tasks must be exempt from the year filter).
* The ticket claim stamps the request's syear while the sweep stamps `TenantSyear`: two rules for one feature [src].

---

## 3. PERMISSIONS and TENANT ISOLATION

### 3.1 Who can see or act on one task, per endpoint

Abilities: `task.permission` middleware lists as privileged only `task.delete`, `task.approve`, `project.create/manage`, `workstream.manage`, `dependency.manage`, `milestone.manage`, `notification.manage`, `report.view`, `calendar.manage` [src `TaskPermissionMiddleware`]. **`task.create`, `task.update`, `task.status`, `task.comment` are open to every authenticated user.** TASK_PRIVILEGED = administrator, hr_manager, hr_executive, executive, **reporting_manager, department_head** (tenant-wide) [src `SubjectAuthority`].

| Endpoint | Who may read / act | Tenant | Year | Ownership check | PRIVATE |
|---|---|---|---|---|---|
| `GET my-tasks` | assignee (groups all/today/...); `subordinates` = people whose `employee_id` is the viewer | yes | yes | assignee | no |
| `GET my-tasks/{id}` | assignee, owner (`task_allocated`), a report's task, **any task linked to any project of the organisation and year**, or TASK_PRIVILEGED. `created_by` is not in the list but is in `can.manage` | yes | yes | yes | no |
| `PATCH my-tasks/{id}/status` | assignee only | yes | yes | assignee | n/a |
| `POST my-tasks/quick`, `PUT my-tasks/{id}/project` | self; project link needs creator/holder/privileged and project membership | yes | yes | holder | n/a |
| `GET workspace` | **everyone in the organisation** when scope is `all` (Dashboard default); scopes mine/team/department narrow it. Includes `description` | yes | yes | none | not selected, not filtered |
| `GET workspace/{id}` | **any user of the organisation** (list and detail equal here) incl. comments | yes | yes | none | no |
| `GET workspace/{id}/activity` | any user; no year; archived tasks readable | yes | no | none | no |
| `PUT workspace/{id}` | assignee, owner, creator or TASK_PRIVILEGED; linked assignee change refused | yes | yes | `canEditTask` | no |
| `PATCH workspace/{id}/visibility` | `canEditTask` | yes | yes | yes | sets it |
| `DELETE workspace/{id}`, `DELETE workspace/bulk`, `DELETE legacy-tasks/{id}` | TASK_PRIVILEGED (route) | yes | mixed | route | no |
| `PATCH workspace/{id}/approval` | TASK_PRIVILEGED (route) or the approval chain's role | yes | yes | route | no |
| `POST workspace/{id}/comments` | **any user**, any task of the organisation | yes | yes | none | no |
| `PUT legacy-tasks/{id}` (Edit modal) | **any user**, full replace of title, description, assignee (linked: refused), due date, priority, owner | yes | no | **none** | no |
| `PUT workspace/{id}/schedule` | **any user**; due date may be set or NULLed | yes | no | **none** | no |
| `GET/PUT/DELETE workspace/{id}/recurrence` | any user (PUT/DELETE need task.update = anyone) | yes | yes | none | no |
| `.../attachments` (list, download, upload, restore) | any user of the organisation | yes | no | none | no |
| `.../documents` (`TaskDocumentController`) | assignee, owner, or **RECORD_OWNERS only** (administrator, hr_manager, hr_executive) | yes | no | yes | no |
| `.../time-entries` list/start/stop, `.../subtasks` | any user of the organisation | yes | no | none | no |
| `GET tasks`, `GET search` | any user; full descriptions; search matches inside descriptions | yes | yes | none | no |
| `GET projects/{id}/linkable-tasks` | any user: 50 latest tasks of the organisation (title, status, date, assignee) | yes | yes | none | no |
| `POST deadline-extensions` | the assignee only; decision by owner (`task_allocated`) or privileged | yes | no (join checks `t.syear`) | yes | no |
| `GET support-queue`, `POST support-queue/{id}/claim` | any user (self-service, no person parameter); atomic conditional UPDATE | yes | request | none by design | n/a |
| `PUT calendar/events/{id}`, `PATCH .../reschedule` | event owner only ("You can only edit events you own", `CalendarController::canEdit`); `CalendarEventWriter::update` filters tenant and syear | yes | yes | owner | yes |
| `GET calendar`, ICS export | self + reports + shares; privileged see all | yes | yes | feed | yes |
| `lmsActivityStream.store` (legacy web: `web`+`auth`+`session`+`menu`) | **any web user holding the menu right, of any organisation, any id**; status and reply | **no** | no | **none** | no |
| `PUT/POST task/update-status/{id}` (same wrapper) | dead today (`$request->Token()` does not exist); would be any user, any id, status + description | **no** | no | **none** | no |
| `front_desk\taskController::update` | tenant-scoped now (comment in file), no assignee/owner check, hard-coded external webhook on every update | yes | no | none | no |

### 3.2 List stricter than detail, detail stricter than list

* `GET my-tasks` (assignee only) vs `GET my-tasks/{id}` (assignee, owner, reports, project tasks, privileged): the **record's creator** holds `task_allocated`, so they can open any mirrored task they gave away, can approve its extensions (D14/F14) and `can.manage` it, but it is in nobody's My Tasks list except the assignee's. List narrower than detail: harmless for the screen, but it is an unlisted grant. [src]
* `GET my-tasks/{id}` vs `GET workspace/{id}`: the second has no ownership clause at all, so the "detail is stricter" intention of `MyTasksController::show` is moot: anyone who knows an id reads the task and its comments through the workspace endpoint. [src]
* The Calendar feed (`CalendarFeedService::tasks`: self, reports, shares, PRIVATE honoured) vs the Calendar page (`/workspace` scope all: everyone, PRIVATE ignored). A task a manager cannot see in the ICS export is visible on the page. [src]
* Documents (`TaskDocumentController`: assignee, owner, RECORD_OWNERS) vs attachments (`TaskAttachmentVersionController`: anyone in the organisation) vs the Dashboard's edit right (TASK_PRIVILEGED includes reporting_manager and department_head, who therefore cannot read the documents of a task they may edit or delete). [src]
* Project tasks: `MyTasksController::show` opens every task linked to any project of the organisation (the comment explains: the project's Tasks tab lists them), so a mirrored task attached to a project becomes readable by everyone. `ProjectTaskLinker` lets the **record's creator** (via `created_by`/`task_allocated`) attach it. [src]
* Mirrored task opened from the CRM (source url) vs the CRM record rights: the task's link opens `/module/crm/...`; a user without the record's menu right gets the CRM's own refusal there, while the task they came from showed them the same data (section 3.5). [src]

### 3.3 Tenant isolation, query by query

Good: the mirror itself is tenant-clean. Every query in `CrmAssignmentMirror` carries the tenant on the record, the link, the task, the user and every lookup; `LinkedTaskService` finds links by `(sub_institute_id, task_id)` or `(sub_institute_id, source_type, source_id)`; `describeLink` resolves events, emails and `url_column` with the tenant; `TicketStatusLedger` filters the ticket by tenant; `SupportQueueController` filters tickets by tenant on read and in the claiming UPDATE. [src] The `source` descriptor contains only `type`, `id`, `label`, `url`, so it cannot leak another organisation's record. [src]

Gaps (all pre-existing unless marked):

1. `lmsActivityStreamController::store` (live): `where('id', $request->task_id)->update([...status...])` and the batch form `foreach ($request->status as $taskId => $status)`, no tenant, no assignee; behind `web`, `auth`, `session`, `menu`. [src]
2. `TaskUpdateController::updateStatusAndDescription` (`task/update-status/{id}`, latent): `taskModel::find($id)`, no tenant, no assignee; also overwrites `task_description` and `taskcompletation_remarks`; unreachable only because `$request->Token()` throws BadMethodCallException [meas: called on the booted app]. [src]
3. Assignee/allocator joins on `tbluser` by id only: `WorkspaceController::workload` and `summary` (department scope), `ReportController::productivity` (inner join), `CapacityController` name lookup, `ProjectController::linkableTasks` and `linkedTasks`, `WorkstreamController` detail, the Reports engine `u_assignee`/`u_allocator`. A department-only task (department id stored as assignee) shows a stranger's name. [src] [meas] 1 such task per host; 6 tasks on live whose assignee id exists in no organisation.
4. `WorkstreamRollup::projectTotals/tasks`: the task side has no `sub_institute_id` or `SYEAR` condition (the project carries the tenant). [src]
5. `WorkstreamController` detail `tasks` and `ProjectController::detachTask`: tenant inherited from the workstream/project, none on `t`. [src]
6. The pivot `task_management_project_tasks` has no tenant column [FINDINGS; src], so every reader depends on joining the project.
7. `ResolvesTaskContext::taskContext` and `WorkspaceController::context` fall back to a request-supplied `sub_institute_id` when the user's own is NULL/0; `MyTasksController::context` removed it (G-SEC-28). [meas] 0 of 461 (dev) and 0 of 430 (live) users have a NULL/0 tenant today, so it is latent, but three readers still carry the fallback. [src]
8. `ActivityController`, time entries, attachments: tenant only; no year, so the activity of an archived task and of another year stays readable. [src]

### 3.4 `visibility` for mirrored tasks and how each reader treats it

The mirror inserts no `visibility`, so every mirrored task is NULL. NULL is treated as PUBLIC by every reader that reads the column (`MyTasksController::taskResource`: `=== 'PRIVATE' ? 'PRIVATE' : 'PUBLIC'`; `CalendarFeedService`: `whereNull OR != 'PRIVATE' OR assignee = viewer`). [src] Readers that honour PRIVATE: `CalendarFeedService`, `OrgAgentContextBuilder`, `AskRecords`. Readers that ignore it: My Tasks (subordinates group and detail), Dashboard, `/tasks`, `/search`, the project lists, ReportController, the Reports engine, AI sources, Workstream/Dependency lists. [src] [meas] only 2 live tasks per database are PRIVATE, so today the difference is invisible; it will not be once people mark their lead tasks private.

Specific gap: **an event with `visibility = PRIVATE` yields a PUBLIC task** (`fieldsFor` event kind copies title, description, location, dates, not visibility). The event feed hides the private event from a manager; the mirrored task shows its title and description to everyone. [src: `CalendarEventWriter::create` stores PUBLIC/PRIVATE; `LinkedTaskService::ensure` inserts no visibility]. [meas] 0 PRIVATE events exist now. The CRM-side rule for a lead has no per-person visibility at all (tenant + menu right), so for records the right default is a policy decision (section 5, R2).

### 3.5 Is showing the record's text in the task a disclosure problem?

Yes, for a viewer who can see the task but not the record. [src]

* What is copied (registry `description` templates): lead status, company, **email, phone/mobile**, source, next action, free description; contact organisation, role, **email, phone**; organisation type, industry, **email, phone, website**; opportunity stage, organisation, **value**, next step; quote stage, **total**; sales order **total, carrier**; invoice **total and amount paid**; service contract used/total units; asset serial; **email: To, From, status and the first 600 characters of the body**; market signal source, link and the first 600 characters of its body; GTM deal value and next step; ticket description plus organisation, contact, product, severity, category.
* Who can read a task they are not assigned: every user of the organisation, through the Dashboard (default scope `all`), `GET /tasks`, `GET /workspace/{id}`; managers through My Tasks subordinates (where the manager has no CRM right); everyone through project lists once a project holds it; report builders through the Reports engine's Description column; the AI sources. The CRM side requires `menuright:201,view` (leads) and similar per module; there is no row-level owner filter in the CRM (tenant only, [src] `CrmLeadController`), so the exposure is exactly "people without the module right, reading its rows through the task".
* Search is an oracle: `/search`, `/tasks?search=` and the Dashboard search match `task_description LIKE`, so "@competitor.com" finds who is talking to whom even where a title is shown only.
* The email body excerpt is the most sensitive item; copying it is never needed by the assignee: the CRM record opens from the task.

---

## 4. SYNCHRONISATION

### 4.1 Field by field, per source kind

Legend: **S>T** source change reaches the task, **T>S** task change reaches the source, **-** neither, **revert** the task edit is undone later.

"Sweep" = `tasks:sync-crm-assignments --apply --since="-1 day"` every 10 minutes plus the immediate `MirrorCrmAssignments` terminate hook after a successful write under `api/crm`, `api/gtm`, `api/org-accounts`, `api/signals/outreach`, the promote/convert signal routes and `api/task-management/calendar`. A record is only examined when its own `updated_at` is inside the window. [src]

| Field | CRM record (lead, contact, org, opp, quote, order, invoice, campaign, faq, contract, asset, signal, outreach, GTM) | Support ticket | Calendar event (CRM-linked) | Organisation owner (C9) |
|---|---|---|---|---|
| Title | S>T every sweep for records changed in the last day (template rewrite); T>S none; **a person's edit is reverted**, no refusal on the task side | S>T (`[TT-no] subject`); T>S none; revert | S>T; T>S none; revert | S>T when the name changes; revert |
| Description | S>T whole text rewritten (the person's own notes are lost); T>S none; revert | S>T (description + customer block); revert | S>T (`description` + location); revert | S>T (lifecycle, domain) |
| Assignee | S>T moves the task (unless it is completed); T>S none, **refused with a sentence** on Dashboard save, Edit modal, bulk reassign; **not refused** on `front_desk\taskController::update`, `lmsActivityStream`, `TaskUpdateController` (sweep then snaps back) | S>T moves it (only through the sweep, not through the claim path: F10); T>S none, refused | S>T (owner_id); refused on task side | S>T; C9: 360 owner else CRM `assigned_to`; CRM page keeps showing its own field (F18) |
| Status | S>T only when the record **closes** (completes) or reopens (reopens only if the mirror completed it, mark `source_completed_at`); T>S **none**: finishing the task does not close the lead (by design C3) | **both ways** through `TaskStatusWriter` hook and `TicketStatusLedger` (history, contract hours); reopen COMPLETED -> PENDING (bypasses the transition rule that COMPLETED may only go to IN-PROGRESS) | **both ways**: Planned/Held; Cancelled maps to ON HOLD and is never pushed back; ON HOLD has no event equivalent | S>T ends it only when nobody owns the customer; the person cannot complete it (C9, not coded) |
| Priority | S>T only where the registry maps one (lead/org rating, contract priority); else the task keeps 'Medium' and the person owns it; revert where mapped | S>T (Normal->Medium, High/Urgent->High, Low); T>S none | task owns it | task owns it |
| Start / due date | S>T where the record has a real date (`due`: lead follow-up date, opportunity closing, quote valid-till, order/invoice due, campaign closing, contract due/end, GTM next-step/close/renewal/end); otherwise the assignment day and the TASK owns it. **The deadline-extension approval and `PUT workspace/{id}/schedule` change `task_date` and are reverted** for source-owned dates | task owns the date (assignment day) | S>T date and times (a rescheduled meeting follows); T>S none: moving the task on the calendar does not move the event | none (NULL) |
| Source / type | `task_links` row `(source_type, source_id)`, immutable; `describeLink` gives label and url | `ticket` | `calendar_event`, opens the linked record | `org_account` and `organization` are still separate types (duplicates possible) |
| Organisation / customer info | snapshot in description (names, email, phone), refreshed only when the record changes inside the window | snapshot via lookups | snapshot of the event text only | snapshot |
| Recurring | see 4.5 | | | |
| Comments | **not synced**: `task_management_comments` is read/written only by `WorkspaceController` and `ActivityController` [src: no other file references it]; the record has its own `crm_lead_comments`, `crm_ticket_comments`, ... via `HasCrmComments` | not synced | not synced | not synced |
| Activity / history | task: `g2g_event` (`task.status_changed` ...) read by `ActivityController`; record: `HasCrmAuditTrail`. No cross-write; `crm.ticket.claimed` is an event on the ticket, not on the task | same | same | same |

Sweeper behaviours that make "who owns the field" unpredictable to a person [src]: the same task field is writable on three screens and is reverted only if the record happened to change in the last 24 h; edits to a record not touched for a week persist. A completed task whose record is still open still has its text rewritten and `updated_at` bumped (D7). `syncFromSource` does nothing for a deleted task and `runType` counts it as "its task was deleted".

### 4.2 Status: which writers keep the pair in step

| Writer of `task.status` | Calls `TaskStatusWriter::moveTo` (so the ticket/event hook and the future ongoing refusal run) | Notes |
|---|---|---|
| `MyTasksController::updateStatus` | yes | assignee only |
| `WorkspaceController::update` | yes | |
| `TaskDependencyResolutionService` | yes | |
| `LinkedTaskService::moveTaskStatus` (mirror) | yes (echo flag set) | actor = record creator or assignee |
| `WorkspaceController::approve` (reject) | **no**: writes `status = 'ON HOLD'` directly | a rejected completed ticket task leaves the ticket Closed |
| `front_desk\taskController::update` | **no**: `taskModel::update($data)` of the posted fields incl. `status`; also posts to a hard-coded webhook | transition rule is checked, hook is not |
| `TaskUpdateController::updateStatusAndDescription` | **no** | dead today (throws on `$request->Token()`); cross-tenant once repaired (F3) |
| `lmsActivityStreamController::store` | **no** | no transition rule, no tenant (F3) |
| `LegacyTaskController::update` | n/a (payload has no status) | |

Drift detection: the sweep covers record -> task for records updated in the last day; `tasks:reconcile-links` is named in CONTRACT C8 and in `TaskStatusWriter` ("the reconcile command shows the drift") but **no such command exists** [src: no match in `app/`, `routes/`, `config/`, `bootstrap/`]. So a ticket whose task was completed through a bypassing writer stays Open until somebody edits the ticket, and nobody is told. Also `moveTo` does not check `TaskStatusTransitionService`; the mirror reopens COMPLETED -> PENDING, which the transition rule forbids for people ("only IN-PROGRESS"). [src]

### 4.3 Ticket claim and re-assignment

* `claim`: conditional UPDATE then `ensure()`. `ensure()` returns an existing link's task **without checking its assignee or `deleted_at`**; `find()` does not read `task.deleted_at`. A ticket A held, unassigned, B claims: B gets `201` and A's task id; the ticket says B, the task says A, until the sweep (the claim's `updated_at` puts it in the window, so ~10 minutes), and B's My Tasks is empty meanwhile. A deleted task id is returned the same way. [src]
* The claim path writes no `crm_ticket_status_history` row (it changes the assignee, not the status) and I found no ticket-side audit write in it, only the `g2g_event` `crm.ticket.claimed`; CONTRACT C4 promised "the ticket's own history". [src, ticket audit table not traced: inf]
* Closing a ticket by completing its task bypasses the Support module's edit right and any ticket-side rule (by design, C4/D8); the history row records the task's actor. [src]
* Unassigning a ticket: "record no longer assigned, task left as is" (SKIP_UNASSIGNED): the previous holder keeps an open task for a ticket nobody owns. [src]

### 4.4 Delete and archive

| Event | What happens | Result |
|---|---|---|
| Task deleted (Dashboard, bulk, Edit modal delete) | `task.deleted_at` set; `task_links` row stays; `runType`: "its task was deleted" | the record never gets a task again; reassigning it creates none; for an ongoing responsibility the new owner never gets it; `claim` hands back the dead id. [src] |
| Task deleted as part of a recurrence series (`scope all`, the default of `LegacyTaskController::destroy`) | anchor and all clones soft-deleted | same as above for the anchor |
| Record soft-deleted | task left as is, counted as "record deleted, task left as is" | open task stays in My Tasks, Dashboard, overdue counts, linking to a dead record. [src] |
| Record hard-deleted (e.g. `crm_emails` has no soft-delete column; others may be purged) | the count query inner-joins the record, so it is not counted at all; `describeLink` still builds the url | orphan open task; invisible to the "left behind" counter. [src, inf for purges] |
| Event deleted / Cancelled | deleted: left as is; Cancelled: task ON HOLD, and a person who reopens it is put back on hold by the next sweep | stale open task |
| Project archived | only `task_management_projects.status/archived_at`; tasks, links and counts untouched; `tasks_total` still counts them | active work in an archived project keeps counting [src] |
| Assignee disabled | no task for a new record; an existing task stays with its holder | 1,080 open tasks already belong to disabled users [meas] |

### 4.5 Recurring tasks and mirrored tasks

[src `CalendarRecurrenceService::cloneEntryOnto`, `TaskRecurrenceController`]

* Any user can make any task of the organisation recur (`task.update` is open). The clones copy title, description, priority, owner, assignee, `created_by`, status PENDING. They get **no `task_links` row** and **no `visibility`** (a PRIVATE anchor yields PUBLIC clones). They are therefore ordinary `action` tasks with the CRM text in them; completing one does nothing to the record, and they are counted as extra tasks everywhere.
* After the record is reassigned the anchor moves, the clones stay with the previous holder (series split).
* Recurring a CRM-linked **event**: the event clone copies title, description, location, times, owner, visibility but **not `linked_type`/`linked_id`**. Occurrences 2..n are no longer CRM-linked, so the mirror scope (`linked_type IN (...)`) skips them and the CRM Schedule tab does not list them. The registry comment ("recurrence ... caught by the sweep") is therefore wrong for recurring meetings. [src]
* An ongoing task cannot recur (the service refuses an entry with no date: "This entry has no date to repeat from") [src], which is the correct behaviour.
* `task.recurrence_id` is returned by My Tasks and Dashboard payloads; for a clone it points at a series whose anchor is a linked task, with no marker on the clone.

### 4.6 Comments, activity, history

* Comments: one thread per task in `task_management_comments` (any user can post on any task, section 3.1) and a separate thread on the record. Nothing copies between them; a ticket's comments typed in Support are not on the task and the reverse. [src]
* History: the mirror inserts tasks and rewrites fields with direct `DB::table` calls and records no audit event (`created`, `reassigned`, `workspace_updated` are what the manual paths write). The task's Activity tab therefore starts at the first manual action; an automatic reassignment is not in it. [src: only `SupportQueueController` emits an event]
* Status moves by the mirror carry the record's creator (or the assignee) as actor, so `task.status_changed`, `task_status_history.changed_by` and the Activity feed show a person who did nothing. `TaskStatusProjector` and `TaskExecutionApprovalWorkflow::openFor` also run for these completions (a tenant with an active approval chain gets a chain opened on a task nobody finished). [src, inf for tenants with chains]
* Putting a mirrored task ON HOLD from a ticket writes `delay_reason = 'Updated from the linked record'` and no category (`moveTo`'s `remarks`); the Delay report lists it as "Uncategorised". [src]

---

## 5. Recommended fixes, in the order I would do them

R1 (F1) **Stop copying sensitive text into `task_description`.** Put in the description only what the assignee needs to act: title, stage/status, dates, the open link. Drop email/phone, amounts, and above all the email and signal body excerpts. If the owner wants the detail on the task, show it only through the record's own page (the task already links to it).
R2 (F1, F7) **Make a linked task's visibility follow the record.** At minimum: a mirrored task is created PRIVATE-to-assignee-and-privileged, or every reader (Dashboard `all`, `/workspace/{id}`, `/tasks`, `/search`, Reports engine, AI sources, project pickers) honours a "source-restricted" flag. Copy `visibility` from events. A cheaper form of the same idea: the task readers join `task_links` and, for CRM source types, require the viewer to hold the record's menu right.
R3 (F2) **Implement C9 with a stored kind**: `task_links.kind`, one `TaskRules` helper, the exclusion table in 2.3, a census test, the same refusal at every writer (R5), project/extension refusals, and `SYEAR` re-stamping on rollover.
R4 (F3) **Close the cross-tenant writes**: add tenant and assignee conditions to `lmsActivityStream.store` now, and to `TaskUpdateController` before anyone repairs its `Token()` call; route both through `TaskStatusWriter`.
R5 (F8) **One status writer**: make `front_desk\taskController::update`, the two legacy controllers and `WorkspaceController::approve` call `TaskStatusWriter::moveTo` (or refuse status in them); write `tasks:reconcile-links` (read-only drift report: ticket/event status vs task, assignee vs record, links to deleted tasks or records) and schedule it; add the transition check to the mirror's reopen or document the exception.
R6 (F4) **Ownership on the sub-resources**: apply `canEditTask` to `LegacyTaskController::update`, `TaskScheduleController::update`, recurrence, attachments, subtasks and comments (the same rule `WorkspaceController::update` already uses); for a linked task, refuse edits of the fields the source owns, with the sentence the assignee refusal already uses, instead of reverting later.
R7 (F5) **Delete semantics**: deleting a linked task must either delete its `task_links` row (the record gets a fresh task at the next change) or record a "dismissed" mark the mirror respects and the person can see; deleting a record or event must complete or cancel its open task with a reason; `claim` must reject a link whose task is deleted or held by somebody else (and move it).
R8 (F6, F11) **Counting**: decide one meaning of "completed" for mirror closures (do not put them into approval queues: set `approve_status` to approved-by-system or exclude `source_completed_at` tasks from `pending_review`); do not bump `updated_at` when only text changed on a finished task; add the open filter to the `due_today` group; fold the three in-progress spellings in the list filters; make blank status mean the same in every reader; give the Reports engine and `/tasks/counts` the year and deleted rules.
R9 (F9) **School year**: one rule for the mirror, the claim and CRM events: use the viewer's syear where there is a request, `TenantSyear` otherwise, and when a tenant has no `academic_year` say so in the log instead of writing nothing silently.
R10 (F12, F13, F16-F19) smaller items: carry `linked_type/linked_id` and `visibility` through recurrence clones, or block recurrence on a linked entry; choose one definition of "team"; tenant-scope the assignee joins and the capacity name lookup; fold `org_account` into `organization` (C9) and migrate existing links.

---

## 6. What I could not confirm

* No HTTP call was made; every endpoint statement is from source. The one place I would test first with a throwaway token is `GET /workspace?scope=all` as an Employee with no CRM right after a mirrored lead exists: expected, from source, to return the lead's email and phone.
* Whether the Reports engine's Tasks module is further gated by a menu right was not traced (report-builder access is outside this audit); counted as "any user who can run the report".
* The front-end "N scheduled tasks" number was read from `task-calendar-view.tsx`; I did not run it.
* `task_links` has no rows to measure; D14 and the load figures use the CRM tables.

---

## 7. Measurements (SELECT only; dev = `mysql`, live = `live`)

| What | Dev | Live |
|---|---|---|
| Live (not deleted) task rows | 3,877 | 4,173 |
| `task_date IS NULL` | 1 | 1 |
| `status IS NULL` (all past due) | 145 | 145 |
| `status` spellings | PENDING 2,671; COMPLETED 993; NULL 145; IN-PROGRESS 53; IN PROGRESS 8; ON HOLD 7 | PENDING 2,718; COMPLETED 1,214; NULL 145; IN-PROGRESS 70; IN PROGRESS 19; ON HOLD 7 |
| PRIVATE tasks / NULL visibility | 2 / 3,875 | 2 |
| Completed tasks "waiting for approval" | 952 of 993 | 77 of 1,214 |
| Tasks by organisation and year | t6: 1,635 (2025) + 5 (2026); t7: 1,023 (2025); t3: 469 (2025) + 476 (2026); t13: 45 (2026, no academic year); t8: 18 (2025, no academic year) | t6 1,927 (2025) |
| `academic_year` | 15 of 20 organisations that have users; t3, t6, t7: 2025 only | |
| Open tasks assigned to disabled or deleted users | 1,080 | 1,080 |
| Tasks whose assignee belongs to another tenant / whose assignee id matches no user | 1 / 0 | 1 / 6 |
| Tasks whose owner (`task_allocated`) belongs to another tenant | 352 | 352 |
| Users with NULL or 0 tenant | 0 of 461 | 0 of 430 |
| Users with `employee_id` / `reporting_manager_id` (active) | 54 / 102 (1 equal, 4 different) | |
| CRM organisations / assigned | 23 / 23 (user 28 holds most) | 23 / 23 (28: 21, 43: 1, 382: 1) |
| Org 360 accounts / owner set / linked to CRM org | 50 / 0 / 6 | 68 / 0 / 7 |
| Linked accounts: owner360 vs CRM `assigned_to` | all 6 differ (360 NULL, CRM set) | all 7 differ |
| Open assigned leads, tenant 6 | 99 assigned | 82 |
| Calendar events with a CRM link | 3, all PUBLIC, all syear 2025 | same 3 |
| `task_links` | table present, 0 rows, `source_completed_at` present | table absent |
| Project links to deleted tasks | 5 of 91 | 5 of 92 |
| Link rows whose task year or tenant differs from the project | 0 | n/a |
