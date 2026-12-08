# Final report - Task Management as the one place for every employee's work

8 Dec 2026 (night). Backend `hp_erp` branch `Milan-2`, front end `g2gv0` branch `milan1`. **Live was only ever read (SELECT). Nothing is merged or deployed.** The code is committed and pushed to the two existing branches/PRs (see section 8); the owner merges, backend first.

Legend: **verified** = I ran it (real dev database, real routes, real browser, or the named tests) and kept evidence in `Docs/agentic-crm/_evidence/task-integration-2026-12-08/`. **agent-run** = a helper ran it and said so in its report (`Docs/task-integration/tracks/*-report.md`); I re-ran only what is marked "re-run". **Not run** = said plainly in section 6. **Confirmed by reporter** = not yet: the people who reported these problems must tick `ACCEPTANCE-SCRIPT.md`.

## 1. The original acceptance lines (A1-A8) - unchanged and still verified on dev
| # | Line | State |
|---|---|---|
| A1 | A task made in the Task Calendar (Add Task / Assign Task) is in My Tasks, once | verified (real browser + DB), earlier in the day |
| A2 | Its project link reaches the project's Tasks and Workstream; a failed link is a failure | verified |
| A3 | An edit reads the same everywhere | verified |
| A4 | Any employee can pick up an unassigned ticket; details carried; status both ways; two claimants -> one winner | verified (HTTP, browser, 10 real two-process races). Since then: a ticket's description travels with its task in the sweep too (D13), and a claim now always returns a LIVE task (a deleted old task is replaced, a previous holder's task moves to the claimant) - test-proven, not re-run in a browser |
| A5 | Every CRM place with an assignee gives that person a task | verified on dev earlier; re-shaped tonight (section 2) |
| A6 | "just now" in any browser time zone | verified earlier (3 zones) |
| A7 | Editing never wipes the form | verified earlier |
| A8 | Nothing sends; no new menu entries; additive migrations | nothing sent (all my servers had every send switch off); no menu rows; migrations additive, run on DEV only |

## 2. The owner's new requirements (8 Dec, night)
**2.1 The organization owner is an ONGOING RESPONSIBILITY, not a one-time task.** CONTRACT C9.
- One responsibility per customer, keyed by the CRM organization. Holder = the Organization 360 owner, else the CRM "Assigned to". A change to either moves the SAME task; no holder, an archived 360 account or a deleted organization ends it (completed from the record's side, marked); an owner appearing again reopens the same task. A prospect with no CRM organization has none. The old `org_account` source is folded in (old links are re-pointed, never a second task).
- No due date (`task_date` NULL), never overdue, never in a calendar day cell; a person cannot complete, date, extend, delete or repeat it (refused with a sentence, before anything is written, on every writer I found: Dashboard save, Edit modal save, schedule, extension request and approval, delete alone and bulk, recurrence, status route, the old Activity Stream and the old task controller).
- Calls, follow-ups, meetings, renewals and tickets are separate action tasks and complete independently (calendar-event tasks keep `kind = action` even when they open the organization).
- It opens the CRM organization page (the Organization 360 view).
- **verified on the real dev MariaDB through the real routes** (`after-ongoing/ongoing-api.txt`): owner set -> task with NULL date and `kind: ongoing`; not in the "today" list, counted in `summary.ongoing`; completing, dating, extending and deleting refused with the sentences; owner moved to another employee -> same task id moved; owner cleared -> same task held by the CRM assignee; the new read-only drift report shows zero disagreements.

**2.2 One task shown the same way everywhere, no duplicates.** CONTRACT C10 (API shapes), audit in `audit/AU1`, `AU2`, `AU3` (every place that shows, counts, filters or links a task, in both repos).
- One `task` row is the only copy; `task_links` ties it to its record (unique keys prevent duplicates). Every task payload carries `source = {type, id, label, url, kind}`.
- Counts: ongoing is out of active/open/overdue/completion/capacity/readiness/workflow/AI-source/report figures and has its own `ongoing` number (My Tasks, Dashboard, Employee dashboard). The card and the list it opens use one definition (Due Today, In Progress, Finished this month).
- Visibility: a linked task (it carries CRM text) is shown only to its assignee, the person who gave it, the assignee's manager, project members or an administrator; PRIVATE follows the record.
- Record-driven changes are not "work": a ticket the customer closed or a lead the CRM lost completes its task without opening an approval chain, writing competency evidence, or counting as rework (`from_source`).
- Ownership: only a task's assignee, giver, creator or an administrator may change it through the Edit modal or the schedule route (any employee could rewrite any task before). Fields the record owns (title, description, priority, its real date) cannot be edited on the task; they are refused with the reason instead of being silently written back.
- Display (front end): "Ongoing" badge instead of "No due date", an "Ongoing responsibilities" group/list on My Tasks, the Dashboard and the Task Calendar (never in a day cell), no Complete / Ask for more time / Repeat / Reminder / Create follow-up / Delete on it, source chip on every row that has a source, real buttons for keyboard use, narrow-screen column folding, the Organization 360 owner hint.
- Drift report: new read-only `php artisan tasks:reconcile-links` (promised in C8, did not exist): record gone, closed record with open task, reopened record with done task, assignee, ticket/event status, ongoing with a date or in a stale school year, replaced link types.
- Shell accessibility fixes found at 390 px: the closed mobile drawer is now `inert`, the account button has an accessible name.

## 3. Bugs (unchanged from the earlier report)
1.2.1 time five hours behind (client parser + an offset on every emitter), 1.2.2 form wipes on Department/Job Role (guards + read-side fix), 1.2.3 project tasks missing (one transaction / self-service link). Verified earlier in a real browser.

## 4. What was built (files)
Backend new: `LinkedTaskService`, `TaskEditAccess`, `ProjectTaskLinker`, `ProjectLinkRefused`, `CrmMirror/*`, `TicketStatusLedger`, `ApiTime`, `SupportQueueController`, `MirrorCrmAssignments` (middleware), commands `tasks:sync-crm-assignments` and `tasks:reconcile-links`, `config/task_links.php`, `config/task_link_sources.php`, migrations `2027_01_10_094000_create_task_links_table` and `2027_01_10_094100_add_source_completed_at_to_task_links` (run on dev only). Changed: the My Tasks, Workspace, Legacy task, Schedule, Recurrence, Deadline extension, Bulk action, Project, Dependency, Workstream, Capacity, Report, task list and search controllers; `CalendarFeedService`, `CalendarRecurrenceService`, `TaskStatusWriter`, `TaskStatusProjector`, the dashboards/readiness/intelligence/AI/report services named in `tracks/B2B-report.md`, the old task, activity-stream and user-report controllers, `routes`, `bootstrap/app.php`.
Front end: `types/task-management.ts`, `services/task/index.ts`, `lib/task/*` (kind, ongoing display, server time, edit guards, source chip, support queue, project link) with tests, the My Tasks, Dashboard, Calendar, detail panel, edit modal, project, Employee dashboard, bell and toast components named in `tracks/F2-report.md`, `gtg-sidebar.tsx`, `gtg-user-menu.tsx`.

## 5. Decisions taken (all in CONTRACT.md C9/C10)
D9 linked-task visibility; D10 ongoing derived from the registry, not stored; D11 a record's change is not work; D12 a CRM task with no real date keeps the assignment day as its due date (this is the biggest driver of "overdue" numbers; the bulk backfill `--all` stays the owner's explicit call); D13 a ticket's own description travels with its task; D14 a cancelled/deleted event ends its task; D15 recurring CRM follow-ups keep their link and get tasks only for the next 7 days; D16 holder rules for the organization responsibility; D17 source-owned fields are refused, not reverted.

## 6. Test results - what was and was NOT run
The owner told me to cut testing time, so this is deliberately lighter than the first plan. Every figure below is real; every gap is listed.
**Run, passing:**
- Foundation and write-side guards (mine, mutation-proven: 27 proofs, each turned the named test red when the rule was undone): `LinkedTaskServiceTest` 35 tests / 142 assertions, `SupportQueueAndProjectLinkTest` 28 / 151, `ReconcileTaskLinksCommandTest` 4 / 19.
- My Tasks / Dashboard / calendar feed / list / search (agent B2A, mutation-proven by the agent): 55 new tests; **re-run by me with the neighbours, 9 files: 139 tests / 654 assertions OK** (after I corrected two existing expectations the contract changed: "Due Today" list no longer lists finished tasks; the `can` map has two new keys).
- CRM mirror (agent C2, 50 mutation proofs): **re-run by me, `--filter CrmAssignmentMirror`: 175 tests / 2,192 assertions OK** (after my ticket-description change).
- Counts, dashboards, reports, projects, legacy readers (agent B2B): 21 files, 293 tests / 1,470 assertions OK (agent-run, not re-run by me; no mutation proofs; three of its five test files were written after the fix and never seen red).
- Front end: **re-run by me: 88 unit tests OK** (53 new + 35 edit-form guards); 29 mutation proofs (agent). `tsc`: 13 errors, all in `lib/signals` and `lib/intelligence-center` (none in task files; same as HEAD). `eslint`: 2 errors, both already at HEAD (`create-task-modal.tsx`, `notifications-menu.tsx`).
- `php -l` on all 98 changed/new files: clean.
- Real MariaDB (dev) end-to-end of the organization responsibility: see 2.1.
- Real browser (earlier in the day): A1, A2, A4, A5 (12 kinds), A6, A7 and the reassignment refusal at 1440 px. Tonight: axe (WCAG 2 A/AA) on My Tasks, Dashboard and Task Calendar as an Employee: **0 violations at 1440 px**; at 390 px two faults in the shared shell (closed drawer focusable, account button unnamed) on every page, fixed, then My Tasks re-checked: **0 violations at 390 px**; no sideways page scroll on any of the three screens at either width. This ran BEFORE an ongoing task was on screen.
- Full PHPUnit suite, chunked: chunks 1-10 of 17 ran on the tree as it was before tonight's agents; **all 62 failing test names in them also fail on a clean copy of HEAD** (evidence `v6-baseline-head-failures-*`), so none is caused by this work.
**NOT run:** chunks 11-17 and any full-suite re-run on the final code; the real-browser check with an ongoing task on screen (the F2 screens were never rendered by me: the badge, ongoing list, hidden controls, edit-modal note, Dashboard chip, calendar list are verified only by unit tests, lint and type checks); the 390 px pass on Dashboard/Calendar with data; a role matrix with real tokens for the new readers; the new SQL of tracks C2 and B2B on MariaDB 10.1 (sqlite only; written as plain NOT EXISTS / CASE / COALESCE); mutation proofs for track B2B; the `employeeReport` left-join edit and the mobile monthly counts (stubbed on sqlite).

## 7. Open items and risks (honest)
1. **Not confirmed by the reporters** (`ACCEPTANCE-SCRIPT.md` has new scenarios N1-N8).
2. **Live untouched**: both migrations, `TASK_LINKS_ENABLED`, the first dry run and any backfill need the owner's "go" (`LIVE-RUNBOOK.md`; run `tasks:sync-crm-assignments` and `tasks:reconcile-links` as dry runs first). Live is MariaDB 10.1.48 and not strict; the DDL was only run on dev.
3. **Report engine: closed later the same night.** The Tasks module now shows a linked task only to people who may see it (a person's id; scheduled and e-mailed reports run as "nobody" and show unlinked tasks only; the cache has an entry per non-administrator viewer; with the switch off nothing changes). Still open: the already-seeded "All Open Tasks" report row of existing organisations keeps the old sort (a data update, not made), and a report that joins the Tasks module as a SECONDARY module is not scoped.
4. **Backfill is deliberate**: about 255 open assigned records exist on dev and on live, nearly all owned by user 28; nothing makes tasks for them until the owner runs the dry run and then `--all --apply`. With D12 (assignment-day due date) a rep holding ~100 leads would see ~100 overdue rows a day later.
5. Task Calendar "Shared + My Team / My Department": an event can still vanish when its owner is outside the screen's scope (the grid draws tasks from `/workspace`, events from `/calendar`); the backend half is fixed, the screen half (draw the feed's TASK entries or pass the scope) is not.
6. Found and CLOSED later the same night (not mutation-proven, no tests of their own, by the owner's instruction): the workstream task list now has tenant, year and ongoing conditions and carries `source`; the productivity and delays reports join users within the tenant; the Dashboard follow-up no longer copies a linked task's CRM description into the clone; comments, the visibility flip, approve, archive, follow-up and the task history/comments read apply the viewer rule (a hidden linked task answers 404); the Dashboard save refuses edits to record-owned fields like the Edit modal does; line endings are not treated as a change (a browser textarea returns LF for CRLF text). Still open: project schedule, dependency and workstream-detail screens print "No due date" for an undated task (an ongoing task cannot be in a project or dependency, so this affects only forgotten dates); the Task Calendar "Shared + My Team / My Department" edge (item 5).
7. B2B changed project progress to ignore tasks of another year/organisation linked to a project (the card already did): on live this could move a percentage if such links exist (0 on dev; live unmeasured).
8. Hard-coded external webhook in `front_desk\taskController::update` posts the whole task on every legacy update. Not changed, never called by this work. The owner's decision.
9. The project `.env` has the n8n webhook set and `GTM_OUTREACH_SENDING_ENABLED=true`: a plain `php artisan serve` there can send. Every server I started had those off.
10. Two other Claude sessions on this machine share the git identity; a git stash "leftover from interrupted main pull" exists in `hp_erp` and is not mine. Commits here are by explicit file paths only.
11. Line endings: g2gv0 files show "LF will be replaced by CRLF" warnings (repo setting); one helper's scripted edit flipped five files to CRLF and restored them to LF.
12. Old department-only tasks keep a department id in the person column (read side now safe).

## 8. Git
Backend: commit(s) on `Milan-2` (already the branch of open PR #632 into `main`); front end: commit(s) on `milan1` (open PR #436). Pushed without force after `git fetch` + `git ls-remote`. The PRs got a comment describing the added commits. The owner merges, backend first.
