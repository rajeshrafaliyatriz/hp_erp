# Support Projects + Gantt — CONTRACT v1.0 (15 Dec 2026)

Written by the lead after Step 1 (evidence in `_evidence/`, findings `SP-nn` in `00-PROGRESS.md`) and the research reports A, B, C (`_evidence/research/`). Every track works from this file. A change to it is a written amendment at the bottom with a date and a reason, never a silent edit. Tags: `verified` / `read in source` / `inferred` / `unverified` as in SESSION-RULES.

Status: **decisions D1–D15 are made (D15: our own Gantt component, decided after research A); the design was approved by the owner on 15 Dec 2026; owner decisions 1 and 2 (section 11) have defaults I proceed on, decision 3 is moot.**

## 0. What this builds, in one paragraph

A **Support Project** is an ordinary row of `task_management_projects` that is marked `SUPPORT`, belongs to one **customer organisation** (`crm_organizations`), may hang under one **main project** (the existing G2G project, say), is run by whichever departments and people the tenant chooses, and holds its own tasks (ordinary `task` rows, filed once) and linked tickets (`crm_tickets`). One reusable **Gantt** shows a project, or a main project with its Support Projects, and saves every drag to the database through the one schedule route that the Task Calendar already uses (hardened). Nothing is copied: My Tasks, Task Calendar and Task Management read the same `task` rows.

## 1. Evidence that drives the decisions (short)

| Ref | Fact | Used by |
|---|---|---|
| SP-13 | 93.5% of live tasks have only a due date; no project-linked task spans more than one day | D8, D9, DT-01..06 |
| SP-15/16 | 13 real projects; none has a customer organisation; G2G = tenant 6 project 7 and its window ended 5 Sep 2026 | D1, DT-22 |
| SP-17 | 19 of 22 real FS edges have equal due dates; none has a start date | D6, DT-14/15 |
| SP-24 | task dates have 10+ writers; only drag-to-reschedule goes through the schedule route | D5, D6 |
| SP-26 + B | readers label a two-project task with the lower project id; the report join duplicates it; tools give a task one home | D2 |
| SP-27 | no version or percent-complete column; audit payload is before-only | D5, D11 |
| SP-28/29/30 | the Calendar drag contract; one unexplained stale-read; dev DB is remote (3–4.5 s per write) | D5, tests |
| code | `LinkedTaskService::visibleToSql`: "anyone when it is on a project" | D3 |
| code | `TaskEditAccess`: only assignee / giver / creator / privileged role | D5 |
| code | `ProjectController::canManage` = creator / manager / sponsor; project list is tenant-wide | D12 |
| B | every documented main→child structure is one main with many children; roll-up is computed, read-only, shown beside the children | D1, D4 |

## 2. Decisions

**D1 — A Support Project is a project row, not a new system.** Add to `task_management_projects`: `project_kind varchar(20) NOT NULL DEFAULT 'STANDARD'` (`STANDARD` | `SUPPORT`) and `parent_project_id bigint unsigned NULL` (a loose pointer, no foreign key, DB-RULES 5; indexed). The customer is the existing `crm_organization_id`; departments are the existing `task_management_project_departments` (+ `department_id` = primary); manager, sponsor, members, workstreams, milestones, dependencies and `ProjectProgress` are all reused unchanged.
Rules: `SUPPORT` requires `crm_organization_id` (exists, this tenant, not deleted). A parent must be `STANDARD`, in the same tenant and `syear`, not archived, itself without a parent (depth 1). `STANDARD` projects keep working exactly as today. A child whose dates fall outside the parent's window is allowed and shown with a soft note (SP-16: the real main project's window is already over).
*Rejected:* a separate `support_projects` table (a second project system with its own workstreams, tasks, progress: forbidden by the owner and by `crm_organization_id`'s migration comment); a link table (weaker scheduling, B); only a parent pointer without a kind (cannot list "Support Projects", cannot have a parentless one); the many-to-many task link as the connection (D2).

**D2 — A task has one home.** Implementation tasks are filed only in the Support Project. The link to the main project is project-to-project. The main project's Gantt and card show its Support Projects as a group beside its own work. `ProjectTaskLinker::link` refuses to file a task into a `SUPPORT` project when the task is already filed in another project ("This task already belongs to <project>").
*Why:* readers label a two-project task with the lower project id (`MIN(project_id)`), the report builder's pivot join duplicates it, B found tools avoid double counting by giving a task one home. The one real two-project task (tenant 6) keeps working; the Gantt shows an "also in <project>" chip for it.

**D3 — Tickets are linked, not copied, and never widen who can see a ticket's task.** New table `task_management_project_tickets(id, sub_institute_id, project_id, ticket_id, created_by, created_at, updated_at)`, unique `(sub_institute_id, ticket_id)` (a ticket belongs to at most one project), key `(sub_institute_id, project_id)`, no foreign keys, `NULL DEFAULT NULL` timestamps (DB-RULES). Linking requires: the ticket exists in this tenant and is not deleted; if both the ticket and the project name a customer organisation they must match; the caller holds Support → Tickets view and Support Projects edit.
The ticket's own linked task (`task_links`, source `ticket`) is **not** filed in `task_management_project_tasks`: filing would make it visible tenant-wide (`visibleToSql`: "anyone when it is on a project") and leak ticket text. The Gantt feed derives it: a ticket shows as a row; if it has a live linked task and the viewer may see that task (`LinkedTaskService::visibleToSql`), the task's bar is drawn on the ticket's row with a ticket badge. Linking never creates a task. With `TASK_LINKS_ENABLED` off (live, per memory) a ticket is a row with status only and work on it is done with ordinary tasks; with it on, assigning the ticket (existing claim / mirror) produces the one task. Ticket status counts beside progress ("3 tickets open"); tickets are not in the task percentage.

**D4 — Roll-up (default; owner can change it).** A main project's own percentage is unchanged. Its card and Gantt group show "Customer implementations: N active · M late", computed on read from its Support Projects. Not added into the main percentage.

**D5 — One write path for dates, hardened.** `PUT /api/task-management/workspace/{id}/schedule` stays the single-task route. Its logic moves into `App\Services\TaskManagement\TaskScheduleService` (used by the controller and by the batch route; no copy). Additions, all optional so the Calendar keeps working byte for byte:
- `expected: {planned_start_date, due_date}` → compare-and-set on the **date values** (`UPDATE … WHERE id = ? AND task_date <=> ? AND planned_start_date <=> ?`, affected rows decide). `task.updated_at` is a one-second timestamp (SP-11) and cannot detect two writes in the same second. Mismatch → HTTP 409, `code: "schedule_changed"`, the current dates and the name of who changed them.
- `via: "gantt" | "calendar" | …` → recorded in the audit event; when `via` is present dates must be strict `YYYY-MM-DD` (422 otherwise: an ISO string with `Z` lands a day early east of Greenwich, SP-10), and a COMPLETED task is refused ("Reopen it first").
- The audit event gains the **after** values (`after.task_date`, `after.planned_start_date`) and `via` in `detail` (SP-27: before-only today).
- Optional `include=dependencies` returns the derived state of the moved task's edges so the screen can show a violation at once.
Same refusals as today: `task.update` ability, `TaskEditAccess::can`, ongoing responsibility, source-owned date (`sourceOwnedRefusal`), `due ≥ start`, reminders recomputed. **`TaskEditAccess::can` also admits a person who creator/manages/sponsors a non-archived project (same tenant and year) that holds the task** (owner decision 2, default yes): one rule for the schedule route, the Edit modal and the Dashboard save.
`POST /api/task-management/schedule/batch` `{via, moves:[{task_id, planned_start_date?, due_date?, expected?}]}` applies all moves in ONE transaction through the same service: all or nothing, per-item reasons on failure. Used by "Move dependents".

**D6 — Dependencies are derived on read and never silently applied.** The existing routes, types (FS/SS/FF/SF) and lag (days, may be negative) stay; the cycle and same-project rules stay. State of an edge, computed from the current dates every time (writers are many, SP-24): `ok`, `violated`, `incomplete`. With due-only tasks an edge is `incomplete` ("dates incomplete", dotted grey) unless the successor's due date is before the predecessor's, which is `violated` (SP-17: 19 of 22 real edges are same-day). A move never rewrites another task. "Move dependents" shows a preview and sends one batch. Lag stays in calendar days as `DependencyController::schedule()` defines it (working-day lag is not in v1; limit 2).

**D7 — A Gantt feed, reusable.** `GET /api/task-management/gantt` (section 5). One query plan for any scope (one project, a main project with its Support Projects, several projects, a person, a department). At most 8 queries regardless of row count. Tickets and tasks are filtered by the viewer's visibility.

**D8 — Undated work is first-class.** A due-only task is drawn as a deadline marker (diamond) on its due date and is movable; its left handle "adds a start date" and turns it into a bar. A task with no due date sits in the **Unscheduled** tray; dropping it on a day sets `due_date` only. No default duration is invented (SP-13/14: 0.7% of tasks have effort).

**D9 — Dates are dates.** Local calendar days, `yyyy-MM-dd`, never `toISOString()`. A Gantt move sends only date keys, so a task's time of day (80 of 139 real tenant-6 project tasks have one) is untouched. Proved in Asia/Kolkata and America/Los_Angeles.

**D10 — Concurrency and failure.** Optimistic move with rollback; a pending-moves map keyed by task id with a sequence number; a refetch never overwrites a task that has a move in flight (SP-29). 409 → a plain sentence with "Use mine" / "Keep theirs". Any other failure → the bar returns, the server's sentence is shown with Retry.

**D11 — Audit.** Every Gantt date change writes `task.schedule_updated` with before, after and `via=gantt`; a batch writes one event per task with a shared batch id in `detail`.

**D12 — Access, with no role names and no department names.**
- *Menu right* (Role & Permissions, per profile, per verb): new leaf `/module/crm/support/projects` ("Support Projects") under the Support root (matched by `access_link`, never by id; DB-RULES "Menu and rights": Administrator profile of tenant 6 only until the owner says otherwise). The new routes use `platformright:/module/crm/support/projects,<view|add|edit|delete>`.
- *Project authority* is the existing creator / manager / sponsor, extended to the task rule in D5.
- *Visibility of a SUPPORT project* in the generic Task Management readers (project list and detail, project options, workstreams, dependencies, the Gantt feed): its creator, manager, sponsor, members, a holder of the Support Projects view right, or a `TASK_PRIVILEGED` viewer. One helper, `ProjectVisibility`, applied at every reader that takes a project id (the "list stricter than detail" trap): list, detail, options, `WorkstreamController`, `DependencyController` filters, the feed.
- *Who can be assigned / see* = members of the project; "add people from department X" is a convenience that reads `tbluser.department_id`, never a department name. A person not yet on the team is flagged "Not on the team" with a one-click add.
- *No new tenant setting* unless the four tenant shapes (section 9) prove one is needed (H4). Departments come from `hrms_departments` (a tree: `parent_id`, `head_user_id`) as the tenant defines them.

**D13 — Year scope.** Support Projects follow the request `syear` like every project; a parent shares it. A project does not cross an academic year (the three real tenants' year runs to 2027-03-31). Documented limit 3.

**D14 — Nothing is sent.** No email, SMS or message is added or triggered. Existing reminder recompute on a due-date move stays. SLA-escalation and reminder sweeps are never run in tests.

**D15 — The Gantt engine: our own component on the B1 core (decided 15 Dec 2026, evidence `_evidence/research/A-gantt-engines.md`, two of its claims re-verified by the lead).** The component's public interface is engine-agnostic (the feed in, intents and a commit callback out), so a library could replace the renderer later without touching a screen.
*Why not a library:* (1) the approved design needs behaviour no candidate gives without fighting its model, which assumes start plus duration: due-only deadline diamonds with an "add a start" handle, an Unscheduled tray whose drop sets only the due date, locks with reasons, ticket-badged bars, derived `ok / violated / incomplete` edges with a "Move dependents" preview, a 409 "Use mine / Keep theirs", date-only discipline, the typed-date popover that WCAG 2.5.7 needs, treegrid roles; research A: "we will need our own non-drag path regardless". (2) Risk to the core feature: SVAR's open issue #36 loses a drag under React 19 (our stack); DHTMLX Community has no React wrapper (the official one is PRO) and only a synchronous veto; Bryntum's React 19 / keyboard / ARIA could not be verified (docs unreachable). (3) Weight: gzip-9 of a minimal import is SVAR 88 KB, DHTMLX 272 KB, Bryntum 544 KB; ours is a few tens of KB. (4) Scale: the largest real project has 74 tasks, so DHTMLX's virtualisation is not a differentiator; ours windows rows above 200. (5) Licence: SVAR, DHTMLX Community and Bryntum Community are all MIT now (the lead's earlier "GPL" memory was wrong), so no cost question reaches the owner; what the paid tiers add (auto-scheduling, critical path, baselines, calendars) is out of scope (section 8).
*What this replaces:* the PROMPT's "one-day spike per candidate". No external engine is spiked: the deciding gates are fit and accessibility, not raw speed, and a spike costs about as much as the thin renderer. The evidence that matters is measured on our own component: a 600-task fixture, drag frame time and query count, real pointer events, two time zones (Step 4).
*Revisit trigger:* if the real-browser drag or keyboard tests find defects in our own drag that cannot be fixed within a day, adopt SVAR (MIT) behind the same interface and run its spike then. *(Owner decision 3, a paid library, is moot: no purchase is needed.)*

## 3. Data model (additive, guarded, DB-RULES)

Three migration files, named after `2027_01_16_120000_drop_dead_talent_workflow_tables` (re-list the folder first), each run on dev first, one at a time with `--path`; live only after the owner's "go", probe table first (`zz_probe_`), a DB-CHANGELOG row each.

1. `2027_01_20_090000_add_support_project_columns_to_task_management_projects`: `project_kind` (default `'STANDARD'`), `parent_project_id` NULL, indexes `(sub_institute_id, project_kind)` and `(parent_project_id)`. Raw `ALTER` for mysql/mariadb, Blueprint for sqlite; existence checked with the literal `SHOW COLUMNS … LIKE 'x'` form or `Schema::hasColumn`, never `ColumnExists::has()` (DB-RULES). No data update.
2. `2027_01_20_090100_create_task_management_project_tickets_table` as in D3 (`DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci` stated; no JSON; any index over a varchar ≤ 191).
3. `2027_01_20_090200_add_support_projects_menu_row`: modelled on `2026_10_12…` (the Support rows) and `2027_01_16_100300_add_process_builder_menu_row` (find by `access_link`, idempotent `down()` that keeps a row someone else was granted).
A read-only command `support-projects:integrity` lists: a parent that is missing / another tenant / not `STANDARD` / itself a child, a `SUPPORT` project without a customer organisation, a ticket link to a missing or other-tenant ticket or project.

## 4. Scheduling contract: scenario → expected rows (these are the tests, written first)

| Id | Scenario | Request (from the Gantt) | Expected |
|---|---|---|---|
| DT-01 | Move a due-only task by Δ days | `{due_date: due+Δ}` | `task_date` changes; `planned_start_date` stays NULL; time of day untouched; one event with before and after |
| DT-02 | Move a task with start and due by Δ | both dates +Δ | both change; duration unchanged |
| DT-03 | Resize the end of a task with a start | `{due_date: new}` (start sent too, unchanged) | `due ≥ start` or 422 |
| DT-04 | Resize the start | `{planned_start_date: new}` | `start ≤ due` or 422 |
| DT-05 | Left handle of a due-only task ("add a start date") | `{planned_start_date: new}` | a one-span bar appears; due unchanged |
| DT-06 | Start after due | any | 422 "The start date cannot be after the due date." Nothing written |
| DT-07 | Timed task moved | date keys only | `time_start` / `time_end` unchanged |
| DT-08 | Caller is not assignee / giver / creator / privileged / project authority | any | 403 with today's sentence; bar reverts |
| DT-09 | Caller manages a project that holds the task | any | allowed (D5) |
| DT-10 | Ongoing responsibility | any date | never on the Gantt; route answers 422 as today |
| DT-11 | Source-owned date (calendar-event task) | due change | 422 with the existing sentence; bar shows a lock |
| DT-12 | Ticket-linked task | date move | allowed (the task owns the date); title / description / priority stay locked |
| DT-13 | COMPLETED task via the Gantt | any | 422 "Reopen it first"; bar not draggable |
| DT-14 | FS edge, predecessor moved later than the successor's start | — | edge becomes `violated`; no other task written |
| DT-15 | FS edge between due-only tasks | — | `incomplete`, unless successor due < predecessor due (`violated`) |
| DT-16 | "Move dependents" | batch of N moves | one transaction; one failure → nothing written, per-item reasons |
| DT-17 | Cycle / cross-project edge | create edge | the existing 422 sentences |
| DT-18 | Stale write (`expected` ≠ stored) | any | 409 `schedule_changed` + current dates + who; nothing written |
| DT-19 | Failed save (network / 500) | — | bar returns to the server state; sentence + Retry; nothing changed |
| DT-20 | Task in two projects (legacy) | move | one row changes; both projects show it; "also in" chip |
| DT-21 | Move outside the project window | any | allowed; soft note "outside project dates"; the project window is never edited |
| DT-22 | Weekend | any | allowed (existing data does it); weekends shaded, nothing skipped |
| DT-23 | Two people move the same task in the same second | both send `expected` | exactly one succeeds, the other 409 |
| DT-24 | Drop an Unscheduled task on a day | `{due_date: day}` | `due` set; `start` stays NULL |
| DT-25 | `via` present with an ISO datetime string | `2026-12-18T18:30:00.000Z` | 422 (strict date-only) |
| DT-26 | Milestone moved | existing milestone route, date-only | project authority required (today the route has none: gap to fix for `SUPPORT` projects) |
| DT-27 | Calendar drag (no `expected`, no `via`) | exactly the SP-28 payloads | byte-identical behaviour to today (characterisation test) |

## 5. API (all `{status, message, data}`; context = bearer or `token`, `sub_institute_id`, `syear`, as `ResolvesTaskContext`)

Support Projects (rights `platformright:/module/crm/support/projects,<verb>`; implemented by routing to the existing `ProjectController` methods with a route default `project_kind=SUPPORT`, so no logic is copied; the generic `/task-management/projects` routes force `STANDARD` on create and hide `SUPPORT` rows a viewer may not see):
- `GET /api/support-projects` list: id, code, name, status, `customer {id,name}`, `parent {id,name}`, `manager {id,name}`, `departments [{id,name,primary}]`, start, due, `progress {percent, done, total}`, `counts {tasks, overdue, tickets_open}`, `can {edit}`. Filters: search, status, customer, parent, department.
- `POST /api/support-projects` create: `name`, `crm_organization_id`, `manager_id` required; `parent_project_id`, `department_ids[]` (optional: a flat tenant has none), `primary_department_id`, `member_ids[]`, `start_date`, `due_date`, `description`.
- `GET|PUT /api/support-projects/{id}`, `POST /api/support-projects/{id}/archive` (existing archive).
- `GET /api/support-projects/options`: customers (search), main projects, departments, users.
- `GET /api/support-projects/{id}/tickets`, `POST …/tickets {ticket_id}`, `DELETE …/tickets/{ticket_id}`, `GET /api/support-projects/ticket-options?search=&project_id=`.
- `GET /api/task-management/projects/{id}/implementations`: a main project's Support Projects with counts and progress (D4).
Gantt feed `GET /api/task-management/gantt`: `project_id` or `project_ids[]`, `include_children=1`, `assignee_id[]`, `status[]`, `department_id`, `from`, `to`, `include=tickets,milestones,dependencies`. Returns `meta {today, week_start:1, weekend_days, range, viewer, task_links_enabled}`, flat `rows[]` with `parent` and `order` (`project` | `workstream` | `task` | `ticket` | `milestone`), `dependencies[]` (`id, type, lag_days, predecessor, successor, state, implied_date`), `unscheduled[]`. A task row: `id, title, status, assignee {id,name,department}, start, due, has_time, progress (0 or 100 by status, or the subtask ratio where subtasks exist), overdue, source {kind,label,url}|null, lock {reason}|null, can {move, edit, link}, version {planned_start_date, due_date}`; also `project_ids` when it is in more than one.
Schedule: `PUT /api/task-management/workspace/{id}/schedule` (D5) and `POST /api/task-management/schedule/batch`. 409 body: `{status:0, code:"schedule_changed", message, current:{planned_start_date, due_date, updated_by_name, updated_at}}`.
Reused unchanged: `POST /workspace` (create a task with `project_id`, `workstream_id`), `PUT /workspace/{id}` (edit), `/dependencies`, `/milestones`, `/projects/{id}/tasks` (linker).

## 6. Permission matrix the tests generate (profile × tenant × action; deny by default)

Actions: view list; view detail; create; edit; archive; link ticket; read ticket details; read the feed; move a task; move a milestone; create / delete a dependency. Subjects: menu-right holders (each verb alone), creator, manager, sponsor, member, assignee, giver, privileged role, a person with no relation, a person with no rights at all (`a_plain`), and another tenant's administrator. Another tenant's id is always **404**, never 403.

## 7. Front end

Reusable Gantt under `components/domain/gantt/` with a pure model in `lib/gantt/` (scale, positions, snapping, dependency geometry, date helpers: unit-tested, no DOM). Adapters per module (Support Projects, Projects & Workstreams, the Dependencies tab) feed it from the one endpoint; the old read-only tab in `dependencies-view.tsx` is replaced by it (no twin). Behaviour, keyboard map, states and the failure UX are in `briefs/B-frontend.md`. Screens: Support → Support Projects (list), project detail with tabs **Timeline | Tasks | Tickets**, a short create form (name, customer, main project, department(s), manager, team, dates). The design gate: a light-mode mock-up of list, create form and timeline is published privately and approved before these screens are coded; the Gantt core and the backend do not wait for it.

## 8. Out of scope in v1 (stated limits)

1. Critical path with durations (the existing chain-length count stays). 2. Working-day lag and holiday calendars (weekends are shaded, nothing is skipped). 3. Projects spanning academic years. 4. Cross-project dependencies (the existing same-project rule stays). 5. SLA-deadline markers on the timeline (no precedent in any tool read; tickets are rows). 6. New notifications. 7. Changing the Deadline-extension approval rule (reported to the owner).

## 9. Verification (maps to PROMPT Step 4)

Four tenant shapes (sentinels 99601 Customer Support; 99602 Customer Success only; 99603 no departments; **99604 multi-institute hierarchy: to be added by Track C after reading `Docs/multi-institute-hierarchy/`**) through identical code; grep gate: no department or role literal in new code; `ProjectVisibility` applied at every project-id reader (a test per reader); invariant SQL (second task per ticket, orphan, start after due, parent not `STANDARD`, cross-tenant link) returns zero rows on dev and, after the owner's "go", live; the Calendar feed and My Tasks API show the same stored dates after a Gantt move and the reverse; CPM oracle (independent script) agrees on FS/SS/FF/SF + lag; real browser in two time zones, 1440 and 390 px, axe-core; query-count and server-time budgets (the dev DB is remote: no wall-clock claim); mutation proofs on `TaskScheduleService`, `ProjectVisibility`, `TaskEditAccess`; neighbouring suites before and after (TaskManagement, LinkedTask, CalendarFeed, SupportQueueAndProjectLink, Process Builder); three strangers on the 14-step scenario.

The scenario is built from the real Future Varsity onboarding (SP, S1-e): clean the source workbook; create institutes, centres, departments; dry-run; rehearse in a rolled-back transaction; apply per institute; verify with `org:check`; set reporting lines; check the directory in the browser; invites only on the owner's word; tested rollback. Tickets: "branch switch says the delegate record is inconsistent"; "placeholder e-mails need real values".

## 10. Tracks and file ownership (at most 3 agents; no agent commits; no agent starts servers or agents)

- **A — backend** owns: the three migrations, `app/Services/TaskManagement/{TaskScheduleService,ProjectVisibility,GanttFeedService,SupportProjectTickets}.php`, `app/Http/Controllers/Api/TaskManagement/{GanttController,SupportProjectTicketController,ScheduleBatchController}.php`, `app/Console/Commands/SupportProjectsIntegrity.php`, `routes/support_projects.php`, `tests/Feature/SupportProjects/`, `tests/Unit/SupportProjects/`. Edits (minimal, own hunks only): `ProjectController`, `TaskScheduleController`, `TaskEditAccess`, `TaskAuditService`, `ProjectTaskLinker`, `BuildsProjectOptions`, `WorkstreamController`/`DependencyController` (visibility). **Shared files it must NOT edit but hand to the lead as exact splices:** `routes/api.php` (one `require` line), `routes/platform.php`, `LinkedTaskService.php`, `TaskPublisher.php`, `docs/agentic-crm/DB-CHANGELOG.md`.
- **B — front end** owns: `components/domain/gantt/`, `lib/gantt/`, `components/domain/support-projects/`, `services/support-projects/`, the Support route pages, tests under `lib/**`. Edits: `dependencies-view.tsx` (swap the old tab), `services/task/index.ts` (send `expected` / `via`). Hand-off splices: `hooks/content-map-crm.ts`, `packages/platform-services-core/src/registry.ts` if needed.
- **C — verification harness** owns: `Docs/support-projects/_evidence/**`, fixtures (shape D, the real-onboarding world), the CPM oracle, the browser journeys, invariant SQL, the permission-matrix generator, the grep gate, mutation scripts (they take `D:/g2g-wpa1-work/phpunit.lock` once for the whole run and are never stopped from outside).

## 11. Owner decisions (asked in simple Gujarati; I proceed on the default)

1. Does a main project's percentage include its Support Projects? **Default: no, shown beside** (D4).
2. May a project's manager change the dates of any task in their project, not only tasks they created or gave? **Default: yes** (D5). A permission widening, shared by the Calendar and the Edit modal.
3. Paid Gantt library? **Default: none without his written yes** (D15).
Also for his information (not a decision): a task's assignee can still push their own due date later directly, bypassing the extension request (SP-08); unchanged.

## Amendments

- **A1 (15 Dec 2026, lead).** D15 decided: our own component, no external engine, no per-engine spike (reasons and revisit trigger in D15). Owner decision 3 (paid library) is moot. Section 7 and `briefs/B2-screens-and-gantt.md` already read "no Gantt library unless D15 says so": D15 says none.
- **A2 (16 Dec 2026, lead; decisions on Track A's questions Q1-Q20 and Track B1's CQ-1..CQ-10, evidence `_evidence/backend/A-report.md` s.7, `_evidence/frontend/B1-report.md` s.8).** Section 5 is corrected to what the producer sends (the producer is the truth; B1 already reads it):
  - *Feed rows:* `key` (`kind:id`), `id`, `kind` (`project | workstream | task | ticket | milestone`; the field `order` carries the same word because section 5 named it, clients read `kind`), `position` (the sibling number, the display order) and `parent` (the parent's `key`). Task rows also carry `also_in`, `project_id`, `workstream_id`; ticket rows `ticket_no`, `organization {id,name}`, `redacted` and an embedded `task` (the derived bar; a viewer without the Tickets right gets `title`, `ticket_no`, `organization` null and `redacted: true`, and still sees the linked task's dates, status and `can`: intended); group rows `counts`, `progress_basis`, `archived`, `code`; milestone rows `version.target_date`. `meta` adds `viewer {id, privileged}`; `meta.weekend_days` and `meta.week_start` are ISO weekday numbers (Monday = 1 ... Sunday = 7; default `[6, 7]` and `1`).
  - *Lists and dates:* the Support list answers `data.projects` plus `pagination`, like the generic list. A Support item carries both `start`/`due` and `start_date`/`due_date`; clients read `start`/`due` (drop the other when both clients are done). A task with no due date is in `rows` (a row with no bar) AND in `unscheduled[]`: a client draws it in the tray only. The 409 `current.updated_at` is ISO-8601 with an offset.
  - *`include`:* absent = `tickets,milestones,dependencies`; `none` = none. `PUT .../schedule?include=dependencies` returns `data.dependencies[]` in the feed's edge shape.
  - *Batch:* `moves[]` 1 to 100 (`ScheduleBatchController::MAX_MOVES`); the answer is `results[] {index, task_id, ok, moved, status, code, message, current, schedule}` plus `batch_id`, with codes `forbidden | not_found | validation | refused | schedule_changed | rolled_back`. A "Move dependents" proposal of more than 100 moves is refused on the screen ("Too many tasks to move at once"), never split: all or nothing.
  - *D6 corrected:* the due-only exception adds the lag and covers start-to-start. FS: `violated` iff the successor's due is before the predecessor's due + lag; SS: the same with the predecessor's start; FF and SF have no due-only exception; with lag 0 this is the old sentence. `DependencyScheduleRules` is the rule; B1's `edgeState` is proved equal to it over 114,688 cases (`_evidence/frontend/B1-evidence/diff-edgestate.*`): re-run that after any change to the PHP class.
  - *Accepted as built (Q5, Q6, Q7, Q9, Q10, Q12, Q15, Q16, Q17, Q18; CQ-5, CQ-10):* linking a ticket needs Projects EDIT and Tickets VIEW only; archive needs the edit right and the controller's manage rule; D2 (one home) holds in both directions; an implementation is "late" when its due date is past or any of its tasks is overdue, "active" when not archived and not completed; the feed costs 8 queries (7 privileged) in the steady state, the same for 40 and 400 tasks, a cold schema cache adds about 5 once a minute; a PRIVATE task is shown only to its assignee; a dependency filter on a hidden project answers an empty list; a main project's id on a Support route is 404; a `lock` reason is computed only for tasks that stand for a calendar event and for completed tasks (a date owned by a CRM record is refused at write time).
  - *Client:* the Gantt's schedule writes use B1's own `fetch` (`scheduleTask`, `scheduleBatch`) because `ApiError` keeps only `message`, `errors`, `detail`; they are the only schedule writers on the Gantt and `ApiError` stays unchanged (CQ-9).
  - *For the owner, defaults stand until he answers (`02-DECISIONS-GUJARATI.md` decisions 5 to 8):* Q2/Q3 the Calendar path keeps today's before-only audit event and request-local date check (recommended: record the new value and check the stored pair there too); Q8/CQ-7 milestones are drawn and open the existing milestone form, **no milestone drag in v1** (`can.move` for a milestone stays "privileged only", exactly what the server does; a date-only milestone route and splice 3 only on his word); Q19 the tasks of a Support Project stay readable by id to the whole organisation (the existing project-task rule, unchanged); Q20 the project name on a person's own task chip is unchanged (splice 8d not applied).
  - *Splices applied 16 Dec 2026* (`_evidence/e2e/sp_apply_splices.py`, idempotent): 1 (`require` of `routes/support_projects.php` at the end of `routes/api.php`), 2, 4, 6 (DB-CHANGELOG rows 129-131), 7, 8 a-c, 9, 10. Not applied: 3 (owner's word), 5, 8 d and 11 (optional; revisit). *Migrations run on dev 16 Dec 2026,* one at a time, batches 549, 550, 551 (evidence `_evidence/db/dev-{before,after}-*-20261216.txt`); live not touched.
