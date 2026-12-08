# Is the task complete? Every line of the task and of the approved plan against the evidence

8 Dec 2026. "Evidence" = files in `Docs/agentic-crm/_evidence/task-integration-2026-12-08/`. **Verdict at the end.**

## A. The task, sentence by sentence

### 1.1.1 Task Calendar <-> Task Management <-> Project Management
| Sentence | State | Evidence / note |
|---|---|---|
| Task created in the Task Calendar appears in My Tasks | DONE, verified (Add Task and Assign Task, real browser + DB) | `after-a2-ui/`, `after-a1-ui/a1-assign-db.txt` |
| If it has a project it appears in the project's Tasks and Workstream sections | DONE, verified. A task linked to a project but no workstream shows in the Tasks tab only (existing meaning of "workstream"); with a workstream it is in that workstream's list | `after-a2-a7-api.txt`, `a2-workstream.txt` |
| Changes to title, description, status, priority, deadline are synchronized everywhere | DONE, verified: it is one `task` row read by every screen | `a3-one-row-everywhere.txt` |
| No manual creation in several modules | DONE |  |
| Not covered: "Add Event" (a calendar event, not a task) linked to a project stays an event; it does not become a task | by design: the brief speaks of tasks | |

### 1.1.2 Support tickets
| Sentence | State | Evidence |
|---|---|---|
| Any employee can pick up an unassigned ticket into My Tasks | DONE, verified. Needs no Support right (on dev the Employee has none) | `a4-ticket-scenario-raw.txt`, `after-a4-ui/` |
| Title, description, priority and other details carried | DONE (ticket number, customer, contact, product, severity, category go into the description) | same |
| Ticket assigned to that employee in Support | DONE, verified | same |
| Ticket and task stay connected; status synchronization | DONE, both ways, through the ticket's own status code (history rows, contract hours); verified Open -> Closed -> Open -> Wait For Response | same, `v1-structural-after-a5.txt` |
| Two people picking at once: one wins | DONE, verified with 10 real two-process races (and a mutant that shows two winners) | `v5-race-*.txt` |
| Manage and track support work from Task Management | DONE: status, comments, source chip with link; reassigning such a task in Task Management is refused with the reason (the ticket owns its assignee) | tests; browser check of the refusal message pending (see D) |

### 1.1.3 CRM
| Sentence | State | Evidence / note |
|---|---|---|
| Identify all CRM submodules, menus, tabs, features where work is assigned | DONE: menu tree + an independent scan of every assignee-style column + the registry (19 work tables + calendar events) | `menu-tree-crm-sales-marketing.txt`, `registry-vs-assignee-columns.txt` |
| Assigned from any relevant section -> appears in My Tasks | DONE, verified on dev for 12 kinds over real HTTP and in the real My Tasks screen: lead, contact, organization, opportunity, quote, sales order, campaign, Outreach person, Outreach company, CRM follow-up event, ticket (pick-up and by edit), GTM deal. Unit-tested only (no open rows on dev): invoice, FAQ, service contract, asset, signal inbox, email, GTM renewal, GTM campaign. **Organisation 360 owner: added on the owner's decision and verified (a5-org360-owner.txt)** | `a5-*.txt`, `after-a5-ui/` |
| Lead follow-ups, customer follow-ups, sales activities, meetings, other responsibilities | DONE: follow-ups and meetings are calendar events linked to a lead/contact/organization/opportunity/ticket (verified); leads, customers (organizations), deals, quotes, orders, campaigns are tasks. "Sales activities" logged with no assignee or date are not work items | |
| Each task keeps its connection to the CRM record and opens it | DONE, verified for every kind (chip + working address) | `a5-my-tasks-sources.txt`, `a5-ui-search-result.json` |
| Assignments, deadlines, status synchronized between CRM and Task Management | **PARTLY, by design.** Assignment: record -> task (verified); a change of assignee made on the task is refused with the reason, so the two cannot disagree. Deadline: record -> task wherever the record has a real date (invoice, order and contract due date, quote valid-till, opportunity and campaign closing date, event date/time); where the record has no date the task owns the date and edits to it are not written back. Status: record -> task for every kind (a closed/won/lost/converted/paid record completes its task, a reopened one reopens it: verified on a lead); **task -> record only for tickets and calendar events.** Finishing a task does NOT convert a lead or close an opportunity, because that is a decision a person makes in the CRM | `a5-close-reopen.txt`, `CONTRACT.md` C2/C3. **Owner decision needed if you want more** |
| Employees need not recreate CRM tasks by hand | DONE | |

### 1.2 Bugs
| Bug | State | Evidence |
|---|---|---|
| 1.2.1 time five hours behind | DONE, verified in a real browser under 3 zones (was "6 h ago" in India) | `e1-browser-labels.json`, `after-a6/` |
| 1.2.2 details disappear when assigning | DONE, verified in a real browser, saved row read back | `after-a7/` |
| 1.2.3 calendar project tasks missing in the project | DONE, verified | `after-a2-ui/` |

## B. The approved plan
| Plan item | State |
|---|---|
| Start-here rules (no sends, additive DB, live SELECT-only, no push/merge/deploy, <= 3 agents none starting agents, no duplicate screens) | kept. Nothing sent; live only read with SELECT; nothing committed or pushed; no new menu entry (the pick-up panel is inside My Tasks) |
| Step 1 raw evidence E1-E5 | DONE (`FINDINGS.md`) |
| Step 2 contract | DONE (`CONTRACT.md`; C3 rewritten to the owner's decision) |
| Step 3 build, failing test first, mutation-proven | DONE (service 12, project/claim/guard 15, import guard, front end 18+35+more, CRM mirror 72, race harness) |
| V1 reconciliation oracle on dev tenant 6 and live | PARTLY: structural SQL (10 checks, all 0 over 15 linked tasks of 11 kinds) on dev; not on live because the table is not there (live untouched). The shipped read-only command `tasks:sync-crm-assignments` is the dry-run/backfill |
| V2 time zones | DONE |
| V3 role matrix | PARTLY: Admin, Employee who is a member / the manager / not part; Employee without a Support right picking up a ticket; other organisation refused. Dev tenant 6 has no Reporting Manager profile |
| V4 mutation proofs | DONE |
| V5 race | DONE |
| V6 baseline, tsc, eslint, axe | tsc: 13 known errors, none in task files; eslint: 2 errors, both already at HEAD; full PHPUnit run: see FINAL-REPORT section 6. **axe not run**; browser checks at 1440 px only |
| V7 acceptance script run by the reporters | **NOT DONE** (script ready: `ACCEPTANCE-SCRIPT.md`) |
| Step 5 report + live runbook (not executed) | DONE (`FINAL-REPORT.md`, `LIVE-RUNBOOK.md`) |

## C. What this does not and cannot cover
1. Reporter confirmation (V7).
2. Live: both migrations, the switch and the first backfill need the owner's "go". DDL was run on dev (MariaDB 10.11 strict) only; live is 10.1.48.
3. About 255 open assigned records exist on dev and on live (nearly all owned by user 28): they get tasks only when the owner runs the backfill.
4. Mobile width and accessibility (axe) were not run.

## D. Items that were open and are now closed (later on 8 Dec)
- Organisation 360 owner: DONE and verified on dev through the Organizations screen's own route (set, customer wording, move, clear): `a5-org360-owner.txt`.
- Reassignment refusal: DONE; seen in the real Edit modal: `after-reassign-guard/reassign-refused.png`.
## Still open
- Full PHPUnit run: two attempts died on PHP's 300-second limit (the application's own `set_time_limit(300)` resets it mid-run); a third run with `set_time_limit` disabled is running. Result goes in FINAL-REPORT section 6.

## Verdict
The three integrations and the three bugs are **built and verified by me on dev**, including the Organisation 360 owner and the reassignment guard. The task is **not yet "complete" in the sense of your plan**, because (1) the people who reported it have not confirmed it, (2) the final full-suite run is not in, and (3) nothing is on live (by design, until you say go). Everything else in the task text is covered, with the one deliberate limit that finishing a task does not change a CRM record's stage.

## E. The owner's new requirements (8 Dec, night), line by line
| Requirement | State | Evidence / note |
|---|---|---|
| Organization owner is an ONGOING responsibility, not a one-time task | DONE, verified on dev MariaDB through the real routes | `after-ongoing/ongoing-api.txt` |
| Stays active while the employee is the owner | DONE (no date, no completion by a person) | same; unit tests (C2 175 tests) |
| Moves automatically when the owner changes; ends with no owner; reopens the same task | DONE, verified (owner 35 -> 63 -> cleared: same task id; holder follows) | same |
| One "Look after customer" task can never be completed by completing it | DONE, verified (422 with the sentence on status, Edit, extension, delete) | same |
| Calls, follow-ups, meetings, renewals, support work are independent tasks | DONE by design (calendar events/tickets/GTM renewals are their own tasks, kind `action`); unit-tested | C2, LinkedTaskServiceTest |
| No duplicate customer-ownership responsibilities | DONE (one link per CRM organization; `org_account` folded in; unique key) | C2 tests |
| Direct link to Organization 360 | DONE (`source.url` = the CRM organization page that holds the 360 view) | evidence above |
| Reuse the existing task architecture | DONE (same `task` row + `task_links`; no new screen, no new menu) | |
| Unified visibility: audit of every place tasks are displayed/managed/filtered/counted, both repos | DONE: `audit/AU1` (backend readers), `AU2` (front-end screens), `AU3` (counts, permissions, sync) | |
| One source of truth, no duplicate records per screen | DONE (one row; calendar feed dedupe; mirror idempotent; claim returns one live task) | tests |
| Consistency of title/description, assignee, status, priority, dates, source/type, org info, recurrence, comments, counts, permissions, tenant isolation, navigation | DONE in code for My Tasks, Dashboard, Calendar, list, search, dashboards, readiness, AI/report sources, projects, dependencies, legacy screens (tracks B2A/B2B/F2). PARTLY: report engine viewer rule, workstream list, a few "No due date" prints (FINAL-REPORT 7) | tracks/*-report.md |
| Ongoing responsibilities without a deadline use an appropriate display, not artificial dates | DONE in code ("Ongoing" badge, own list/group, no day cell). Front-end display verified by unit tests, lint and types only; NOT seen in a browser | F2 report |
| Comprehensive testing: responsive, accessibility, permissions, sync, regression | PARTLY, by the owner's instruction to cut testing: axe at 1440 and 390 px on three screens (clean), real-MariaDB end-to-end, several hundred targeted backend tests and 88 front-end tests; NOT run: full-suite re-run, browser with ongoing data, role matrix for new readers | FINAL-REPORT 6 |
| Update the completeness report with real details, test results, blockers | DONE | this file, FINAL-REPORT |
| Git/PR workflow for both projects | see FINAL-REPORT 8 | |

## Verdict (updated 8 Dec, night)
The three integrations, the three bugs, the organization-owner ongoing responsibility and the unified display are **built**; the pieces I could check against the real dev database and browser passed. The task is **still not "complete" in the owner's sense** because: (1) the reporters have not confirmed; (2) the full-suite re-run, a browser look at the new "Ongoing" screens with data, and a role matrix for the new readers were skipped on the owner's instruction; (3) the report engine's viewer rule and four smaller readers are open (FINAL-REPORT 7); (4) nothing is on live (by design, until the owner says "go").
