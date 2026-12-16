# Process Builder — deeper plan

> Status: planning only. Nothing has been changed in either repo or in any database; every database touch so far was a read-only SELECT/SHOW on dev and live. Facts marked **measured** come from the real databases, **read in source** from the code on disk today (15 Dec 2026).

## TL;DR
- **What is wrong, in one line:** "Process Builder" is two unconnected systems — a text-to-tasks page (Platform Services → "Add process", 3 live rows) and a visual builder with a run engine (Department → Process tab, 8 live rows) — and *neither keeps its tasks in step with Task Management* (live proof: run 1 step in progress, its task untouched since 5 Oct). The dropdowns you noticed are constants in six places; the live menu has 10 modules with 62 visible sub-modules (11 top-level entries counting the dashboard), while the picker offers 8 constants and no sub-modules.
- **What I will build:** one process model (the Department engine, given a *scope*: organisation / module + sub-module / department), one run engine, tasks that appear in My Tasks / Task Calendar / Task Management with a "Process · step 3 of 7" chip and **stay in step both ways**, a dynamic module picker, groups you can create, templates as data, a step-list editor instead of the text box (the old text becomes an *import* that shows every mistake), a central hub plus department and module entry points on the same data, and migration of every existing row.
- **Your three answers (15 Dec):** tasks are created as one process but each step is assigned only when the previous one is done; database changes on dev and live (db3) with safeguards; I commit only my own files by explicit path and never push.
- **How you will know it is right:** database queries, existing + new tests (proven able to fail), a real-browser run of nine jobs, an independent graph checker, a cold reviewer, and your own walkthrough (Gujarati steps and URLs at the end).
- **Order of work:** §7. **Not tested / not claimed** unless done: live behaviour, deploy, the cron clock, real users' timing.

## 0. What you asked for, and how this plan answers it

Your paste asks for two things, in order: (A) before rewriting the task, answer four questions; (B) write the prompt that asks for exactly that, and use it for the complete Process Builder task. This plan is therefore: §1 evidence so far, §2 your four answers, §3 the sharpened prompt, §4 the build plan that the sharpened prompt drives, §5 verification, §6 your decisions, §7 the order of work.

## 1. Evidence so far (raw, not digested)

| # | Fact | Source | Tag |
|---|------|--------|-----|
| E1 | There are **two unrelated process systems**. S1 = Platform Services "Add Process" (`/platform-services/add-process`, tables `g2g_process*`). S2 = Department Management → Department → Process tab (tables `department_process*`). They share no table, no API and no screen. | code + DB | measured |
| E2 | S1 is a *document*: free text in a mini-language → parsed into JSON → "publish" writes ALL tasks at once into `task`. No steps table, no order, no runs. Progress = count of completed tasks joined to `task.status`. | `ProcessController`, `ProcedureParser`, `TaskPublisher` | read in source |
| E3 | S2 is a *real engine*: steps with typed assignee (`assignee_type/value`), SLA (`sla_value/unit`), linked SOP/policy/rule, edges with `condition`, `trigger_type` enum(manual,event,scheduled), immutable versions on publish, runs (`subject_type/id`), run steps with `task_id`/`due_at`/`outcome`, run events. Canvas = `@xyflow/react` + dagre. | `SHOW COLUMNS` on both hosts | measured |
| E4 | **Dev and live have identical structure** for all 11 process tables (143 columns each, empty diff). | `SHOW COLUMNS` diffed | measured |
| E5 | **Data to preserve (live, tenant 6 only):** S1 = 3 processes (1 published → 4 tasks, all still PENDING); S2 = 8 processes (1 soft-deleted), 5 published versions, 1 running run (1 raised task). **Dev:** S1 = 0 rows; S2 = 2 processes, 0 versions, 0 runs. | `COUNT(*)` + row reads | measured |
| E6 | The Module dropdown comes from `config/platform_services.php` `modules` = 8 keys (organization, hrms, talent, lms, competency, task, crm, events). The live menu table has **11 level-1 entries — 10 modules with children plus the dashboard** (it adds Agentic AI, Support (tenant 6 only), Reports (hidden)) and **62 visible level-2 sub-modules** (117 rows incl. hidden), with screens at level 3 (Department Management = id 13 under "Organization Setup" id 7). Sub-modules are not offered at all. `events` is offered although it is not a user module. | `tblmenumaster_g2g` live | measured |
| E7 | Process groups and procedures are a TypeScript constant (`lib/platform/process-templates.ts`): a handful of canned texts, per module, nobody can add one. S2 has an open `category` string with 33 config categories (incl. "custom") and 32 starter templates (176 steps), so S2 already allows free groups. S1's constant has 14 procedures in 8 groups; **CRM has no group at all, so for Sales & Marketing the group/procedure pickers are not even shown** (`groups.length > 0` guard). | code | read in source |
| E8 | The text parser silently drops the actor if anything follows `(Role)` (e.g. a full stop), so that step raises **no task**; actors are free text and are never resolved to a person or role; all tasks are raised at once with a fixed due date (7 days, 2 for approvals); 40-step cap. | `ProcedureParser.php` lines 192-239 | read in source |
| E9 | There is **no menu row** for `/platform-services/add-process` on dev or live; the screen is reached from the nine-grid launcher/registry. Platform Services menu rows are hidden (`status 0`) per module. | `tblmenumaster_g2g` both hosts | measured |
| E10 | Tasks are written by `TaskPublisher` (plain `task` row, `status='PENDING'`, idempotency key). The task side has ONE status writer `TaskStatusWriter::moveTo()` which emits `task.status_changed` and calls `LinkedTaskService::onTaskStatusChanged()`; `LinkedTaskService` + `task_links` + `config/task_link_sources.php` already make "one task per source record, status kept equal both ways, no echo". Process-raised tasks are **not** linked tasks today. | code | read in source |
| E11 | The Workflows & Schedules session deliberately left Department Process on its own engine (its decision D1) and built no approval step (D8). That engine is automation (notice / task / wait). | their `02-DECISIONS-GUJARATI.md` | read in source |
| E12 | GTG design system rule: `docs/frontend/design-tokens.md` "preserves existing GTG design language. No redesign, no new colors, no new typography"; never edit `components/ui/*`. Tests: `node --import tsx --test` + jsdom (no Playwright in package.json; a managed Chromium exists on D:). | docs + package.json | read in source |
| E13 | 6 other Claude sessions are open on this machine (one appeared during this planning); both repos have many uncommitted files of other efforts. | `ListAgents`, `git status` | measured |

(The three exploration reports and the design critic's review are folded into §4.6 and §4.7.)

## 2. Your four questions

### 2.1 What a top professional would do that you are not asking for
1. **Fix the model before the screens.** Today's confusion is a data-model problem (a *document* next to an *engine*), not a styling problem. A BPM/workflow architect writes a one-page decision record first: template → published version → run → step → task; what is shared between organisation / department / module; and where the border with Workflows & Schedules sits (people-work over days vs automation — ServiceNow documents the same split as Playbooks vs Flows).
2. **Make "easy" a number.** Time a real first-time author on four jobs (make a 4-step process, assign it, run it, see what is pending) *before*, and again *after*. You asked for "easy to understand"; a professional measures it.
3. **Treat the data migration as a deliverable.** The 3 + 8 live processes and their 5 raised tasks move with a dry-run, a row-by-row parity report and a rehearsed rollback. Nothing else makes "preserve existing valid data" provable.
4. **Define what happens to work in flight:** a run stays pinned to the version it started on (S2 already stores `process_version`); what if the assignee is disabled, the task is reassigned or deleted in Task Management, or an SLA lapses. This is where process engines really break.
5. **Define "a valid process" as a pure function that blocks Publish:** exactly one start, every step reachable, every path reaches an end, every decision has all its outcomes wired, every task step has an assignee rule.
6. **Accessibility and all-states design:** WCAG 2.2 AA including 2.5.7 (any drag — reorder, connect — needs a click alternative), keyboard-only authoring, empty / loading / error / 60-step / long-title states, 390 px.
7. **Threat-model rights and tenants:** who authors centrally vs per department/module, who may start, who may complete a step for someone else; two-tenant ID-guessing probes.
8. **Ship behind a switch** and keep the old screen reachable until parity is proven — the live database is shared with sibling sessions.
9. **Use the user's words.** "Procedure" and "Module Process Group" are internal words; a professional label-tests them and replaces them (Steps; Group).
10. **Pin today's behaviour with characterization tests before moving any engine code.** The Department engine has no tests at all (PB-15); extracting it into a service without a "golden master" of what start / claim / complete / skip / cancel do today would be a guess. The tests are written against the *current* controller first, must pass, and must still pass after the move.

### 2.2 The rawest material to start from (instead of what has been digested for you)
- **The databases themselves, both hosts** — `SHOW COLUMNS`, `COUNT(*)`, the real rows, the `task` rows they raised and their status, the menu and rights rows — not the migrations, not memory notes, not earlier audits (a migration is not a schema). *Already started: E4–E6, E9.*
- **The running product, not its code:** HAR + DOM + screenshots from driving today's Add Process screen and Department → Process tab, plus My Tasks and Task Calendar, as a real signed-in user at 1440/1024/390 px, at pinned commits of both repos.
- **Source and tests at pinned commits** as executable specification: `ProcessController`, `ProcedureParser`, `TaskPublisher`, `TaskStatusWriter`, `LinkedTaskService`, `DepartmentProcessController/RunController`.
- **Industry primary sources, not blog summaries:** OMG BPMN 2.0.2 normative PDF (formal/13-12-09: user task vs manual task, lanes); Pega Academy "Designing a case life cycle" (stages → processes → steps; assignments vs automation); ServiceNow Flow Designer / Playbooks documentation; Process Street help pages on templates, runs, dynamic due dates, conditional logic; WCAG 2.2 normative text and Understanding pages (2.5.7, 2.1.1, 4.1.2, 1.4.3). Each saved with URL, date and a paragraph "what we take / what we reject".
- **The only real usage evidence that exists:** who made the 3 + 8 rows and what they did with them (one person, tenant 6; 1 of 3 Platform processes ever published, its 4 tasks still PENDING; 1 run). There is no telemetry — I will say so rather than invent users.

### 2.3 Specific methods and tools
- **Data:** read-only SQL through the app's own connection with the live guard (`DB_CONNECTION=live CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync`); dev-vs-live column diff; `COUNT(*)`, never `TABLE_ROWS`; a read-only check script (not `migrate --pretend`, which cannot see guarded migrations).
- **Domain:** template→version→run→step→task lifecycle (the Process Street / Pega model); BPMN used only for vocabulary (user task, gateway, lane), not as an engine; a written decision record with the rejected options.
- **UX:** Nielsen's 10 heuristics on annotated screenshots → jobs list → first-time-user think-aloud (before/after) → **Unslop (approved) in polish mode, bound to the GTG tokens**, **impeccable** audit, **web-design-guidelines** review — all run on the *rendered* screens, as the Workflows session did; WCAG 2.2 AA with axe-core and a keyboard-only pass. Components from `components/ui/*` (never edited) and the already-installed `@xyflow/react` + dagre.
- **Build:** additive migrations only (new tables / nullable columns; no renames — live is MariaDB 10.1); an idempotent data-migration command (dry-run → apply → re-run → rollback rehearsal); ONE `ProcessRunEngine` used by every entry point; Task Management integration through the **existing** `LinkedTaskService` / `task_links` (`source.type = process_step`), which by CONTRACT C10.1 gives My Tasks, Task Calendar, dashboard, search and reports a source chip for free; validator as a pure function.
- **Test:** PHPUnit through `D:/g2g-wpa1-work/phpunit-lock.sh` with two-tenant tests; front end `node --import tsx --test` + jsdom; real browser with the managed Chromium on D: (token + cookie injection, `localhost` not `127.0.0.1`); mutation proofs for new tests (the repo's `_evidence/mutation` pattern); a differential test of the validator against `networkx` (installed, 3.6.1).
- **Parallelism:** at most 3 agents, disjoint files, one written contract; agents never start agents, never commit, no worktrees; I review every hunk.

### 2.4 What, other than you or me, would show the result is right
1. **The database.** SELECT-based assertions: migrated rows match field by field; after "start process" the `task` row exists with the right assignee, due date and status and a `task_links` row; after the task is completed in Task Management the run step and run progress change; the audit row exists.
2. **Existing regression suites** (PHPUnit incl. the sibling Workflows/Roles suites; front-end tests; the 13 known `tsc` errors as baseline) stay green, and the new tests are **proven able to fail** by mutation.
3. **A real browser:** Playwright trace, screenshots and HAR through the actual UI for each job, an axe-core report, a keyboard-only run, three widths.
4. **An independent implementation:** `networkx` agrees with my validator on thousands of random graphs (same idea as the Workflows session's python-dateutil check).
5. **A cold reviewer** that sees only the requirements table and the diff.
6. **A two-tenant probe:** tenant A's token against tenant B's process / run / step ids must get 404/403.
7. **Humans:** a before/after first-time-user test (3–5 people, same four jobs), and **your own walkthrough** using the Gujarati steps and URLs I give you.
8. **Structure parity** between dev and live stays an empty diff after any later deploy.

## 3. The sharpened prompt

Same task, same scope, nothing dropped from your nine sections — the extra length of your original went into instructions I already follow; what is added here is *method*. Saved at execution start as `docs/platform-services/process-builder/PROMPT.md` and used as the spec for the whole task.

````
# Platform Services → Process Builder: one process system, proven

GOAL. Today there are two disconnected "process" features: Platform Services → Add Process
(text → tasks) and Department Management → Department → Process tab (visual builder + runs).
Make them ONE process system that a first-time, non-technical person can author, run and
track, whose tasks live in the existing Task Management and never beside it.

1. EVIDENCE FIRST — before any design (saved under `_evidence/`; tag every claim
   measured / read in source / inferred):
   a. Both databases: SHOW COLUMNS + COUNT(*) of every process table, every real row, the
      `task` rows they raised and their live status, the menu and rights rows; diff dev vs live.
   b. The running screens as a real user (Add Process, Department → Process, My Tasks,
      Task Calendar): HAR + DOM + screenshots at 1440/1024/390; time a first-time author
      building a 4-step process; list every stumble.
   c. Source and tests of both repos at pinned commits.
   d. Primary industry sources, saved with URL and date: OMG BPMN 2.0.2, Pega case life
      cycle, ServiceNow Flow Designer vs Playbooks, Process Street templates/runs, WCAG 2.2.
   e. The real module and sub-module list from the menu table, not a config constant.

2. DECIDE ON THE EVIDENCE — one short decision record per decision, with the rejected
   options: the lifecycle (template → version → run → step → task); what the two existing
   systems are really for and whether they are one; which kinds of process exist and who
   creates, manages, assigns, performs and tracks each; how central (Platform Services) and
   decentralised (department, module) management see the same data; the border with
   Workflows & Schedules, and the contracts of Audit Log, Communication and Roles &
   Permissions; what a running process does when its template changes. What is mine to
   decide, I decide. A real business decision comes to me in simple Gujarati: what it is, a
   practical example, your recommendation.

3. BUILD (no mock data, no temporary workaround, no second task system):
   dynamic module/sub-module picker; custom process groups; templates as data; structured
   steps (who, when, instructions, evidence, branches) in place of free text; publish
   blocked by a pure validity check; one run engine; task creation and completion kept in
   step both ways through the existing linked-task mechanism, so the tasks show in Task
   Management, My Tasks, Task Calendar and the other task screens; a central hub plus
   department and module entry points on the same data; every existing row migrated
   (dry-run, parity report, rollback) and every old address still working; rights, tenant
   isolation, audit, notifications through the platform contracts that already exist.

4. DESIGN. Research and choose the design skills (web), use Unslop (approved) in polish mode
   bound to the GTG tokens, plus impeccable and web-design-guidelines, on the rendered
   screens. From the screen alone a first-time user must see what it is for, how to create
   a process, define its steps, assign people, run it, what is done, what is pending and
   what happens next — the layout teaches, no explanatory paragraphs, no jargon. WCAG 2.2
   AA incl. a click alternative to every drag. Empty, loading, error, very-long and
   many-steps states. First-time-user timing before and after.

5. PROOF THAT IS NOT ME (raw output of each in the final report): database assertions after
   every flow; existing suites green; new tests shown able to fail; real-browser trace +
   axe; an independent oracle for the validator; two-tenant probe; a cold reviewer; my own
   walkthrough. Anything not run is listed as NOT TESTED.

6. WORKING RULES (unchanged): plan + one progress document + resume notes after every
   step; at most 3 agents, disjoint files, one written contract, they never start agents,
   no worktrees; branches Milan-2 / milan1 only; other sessions' files untouched, stage by
   explicit path; DB-RULES + a DB-CHANGELOG row for every database change; nothing is ever
   sent; nothing is marked done until built and verified; stop only on a real blocker and
   then save everything needed to resume.

7. DELIVER: a completion report (features, bugs resolved with root cause, fix and proof,
   modified files, tests and results, integration and compatibility, remaining issues);
   in simple Gujarati what was wrong, what was decided, what improved, how it works and what
   was tested; the screen URLs and the steps for me to verify myself; what was not tested.
````

## 4. Build plan

### 4.1 More evidence I verified myself while the agents read (all **read in source**, line-level)
- **S2's run engine already exists but is not wired to Task Management** (`DepartmentProcessRunController`): `completeStep` (l.329-419) writes only `department_process_run_steps`; it never calls `TaskStatusWriter`, so the raised task stays PENDING; completing the task in My Tasks never reaches the run (no `task_links` row, so `LinkedTaskService::onTaskStatusChanged` finds nothing). Live proof: run 1, step 2 `in_progress`, task 3686 `PENDING`, nothing touched since 5 Oct.
- A task is raised **only for `task`-type steps with a resolved assignee** (l.611); `approval`, `decision`, `milestone`, `sub_process` steps never reach anybody's task list. `role` assignee = "awaits a claim" (l.653). Assignee kinds: specific user, department head, run-context field only.
- `activateStep` refuses to re-activate a node it already tracked (l.573) — so no rework loop; `validateGraph` (`DepartmentProcessController` l.934-1075) already blocks loops, requires one Start / an End / labelled decision branches / assignees on task+approval / reachability. **I reuse and extract this validator; I do not write a second one.**
- S2 cannot hold an organisation- or module-level process: `index`/`store` require `department_id` and call `departmentBelongsToTenant` (l.267-275, 395-399); `department_processes.department_id` and `department_process_runs.department_id` are NOT NULL.
- **Rights:** every Platform process route sits inside `platformright:/platform-services/workflow?module={module},view` (`routes/platform.php` l.161) — a person holding *view* on any one of the seven module rows can create, publish and delete processes (the same WS-025 flaw the Workflows session fixed for its own routes with one right per verb, l.127-160). The process screen has no menu row of its own. The Department routes (`routes/api.php` l.2063-2092) have no rights check beyond tenant.
- S1 `delete` leaves the raised tasks behind by design; live shows the result: tenant 16's process id 4 was deleted and its 4 tasks (4560-4563) are still PENDING and ownerless. The "Process" word does not appear on those tasks at all.
- The linked-task mechanism needs **no new concept** for this: `LinkedTaskService::ensure(tenant, syear, type, sourceId, assignee, actor, fields)` creates task + `task_links` row atomically and idempotently (unique key tenant+type+source), `describeTarget` supplies the chip label/url, `TaskStatusWriter::moveTo` is "the only place `task.status` is written" and calls `onTaskStatusChanged`; `task_links` exists on live with 0 rows and the switch `TASK_LINKS_ENABLED` is off there.

### 4.2 Decisions I will take (each written up with the rejected options at execution start)
| # | Decision | Why (evidence) |
|---|----------|----------------|
| M1 | **One model = evolve S2 (`department_process*`) with a `scope`** (`organization` / `module` / `department`); S1 tables are frozen read-only after their 3 rows are migrated. | S2 already has versions, typed assignees, SLA, conditions, runs, events (E3); S1 has only a text blob and 3 rows (E2, E5). Cheaper and safer than rebuilding S2's engine. |
| M2 | **No ALTER of existing columns.** `department_id = 0` means "no department" (the DB-RULES convention: shared rows use 0, never NULL). Add only nullable/defaulted columns: `scope_type`, `module_key`, `submodule_key`, `start_policy`, `is_template`, `legacy_ref`. | DB-RULES "additive only"; live is MariaDB 10.1, non-strict. |
| M3 | **One run engine service** extracted from the controller (`App\Domain\Process\RunEngine`), called by the run screens, by the task hook and by a scheduler for wait steps. Behaviour for existing runs unchanged (tests first). | Today the logic is private controller methods; a second caller (the task hook) needs it. |
| M4 | **Task Management is the one place "done" is recorded.** Every human step (task, approval, decision, milestone) gets a linked task (`source_type = process_step`, `source_id = run_step_id`) through `LinkedTaskService::ensure` — handled explicitly in `LinkedTaskService` beside `TICKET`/`EVENT`, **not** by an entry in `config/task_link_sources.php` (the CRM mirror sweeps that whole registry). The in-request hook for `process_step` links is the primary path and **does not depend on `TASK_LINKS_ENABLED`** (a `process_step` link only exists once someone has started a run with the new engine, so nothing changes for anyone else); the 15-minute reconcile sweep is a safety net for direct writers, and only where the clock runs — live's cron may not (`workflows-schedules/04-LIVE-CLOCK-RUNBOOK.md`), so I will not claim the sweep on live until its heartbeat advances. The chip itself still needs the switch. The *giver* of every step's task is the person who started the run (today the engine makes the previous step's completer the giver, `raiseTaskForRun` l.695-708); the assignee gets the normal in-app "New task" bell notice (`NotificationController::notify`, the helper `LegacyTaskController::notifyAssignee` uses) and nothing else. "Mark done" in the run view and in My Tasks both go through `TaskStatusWriter::moveTo`; its hook advances the run; the opposite direction is guarded against echo like the ticket/event links. Decision/approval steps need an outcome, so completing them from My Tasks is refused with a sentence and a link to the run (same refusal pattern as the ongoing-responsibility rule). | "Do not create a second task system" + CONTRACT C1/C2/C10.1 (chip on every task screen for free). |
| M5 | **One run, assigned step by step — your answer to Q1 (15 Dec).** Starting a process creates the whole run in one go (every step is visible on the run as *upcoming*, so "what is done / pending / next" is always on screen); a step's task goes to its person only when the previous step is completed; steps drawn in parallel branches are assigned together. Upcoming steps need **no new rows**: they are read from the run's pinned snapshot (the monitor already does this), so no schema change and no half-assigned tasks cluttering Task Management. | **Owner decision.** Also what keeps My Tasks and the Task Calendar to work that is really someone's turn. |
| M6 | **Dynamic scope picker** from `tblmenumaster_g2g` (level 1 = module, level 2 = sub-module; tenant-visible, status 1) + "Whole organisation" + departments; stored as stable slug from `access_link`, label denormalised; old registry keys map through `MODULE_LANDING_HREF`. | E6: 10 real modules / 62 visible sub-modules vs 8 constants. |
| M7 | **Custom groups:** new tenant table `process_groups` (key, label, scope, sort); the 33 config categories stay as read-only system groups; a creatable combobox lets a user add a group in place. `category` (already an open string) keeps holding the key. | E7 — S2 already allows an open string; only the way to *create* one is missing. |
| M8 | **Templates are data:** system templates stay in `config/department_processes.php` (32 today) and the 14 canned S1 procedures are converted into structured templates there; users can "Save as template". | "Procedure" dropdown replaced by "Start from a template". |
| M9 | **The text mini-language becomes an Import**, never the authoring surface: paste → preview with each problem marked on its line → opens the step editor. Actors are matched to real roles/people; unmatched ones stay visibly unassigned. | E8 — a trailing full stop silently removes a task. |
| M10 | **Rights:** a dedicated menu row (hidden leaf under root 1, copied from the `2027_01_12_150000_add_my_workflows_menu_row` pattern, Administrator only by default, matched by `access_link` because ids differ per host; ✔ the Roles & Permissions matrix already admits any hidden `/platform-services/%` row — `RoleRightsService::editableMenus` — so it shows there and survives saves) and one `platformright` per verb (view/add/edit/delete), `\|`-alternative to the module row so decentralised module tabs still work. Run actions: the assignee, plus an admin override that records a reason. | WS-025-style flaw above; Platform Services rule "admin-only by default, opt-in per item". |
| M11 | **Boundaries:** Workflows & Schedules owns triggers and automation; the Process Builder keeps emitting its existing `process.*` events (already written, not in `EventCatalogue::SHIPPED`). I file a `REQUEST-TO-WORKFLOWS-SESSION.md` for a "start a process" action and event triggers; I do not edit their files. Audit Log and Communication: use their contracts, app notices only. | Their D1/D8; avoids duplicate responsibility. |
| M12 | **Old things keep working:** the address `/platform-services/add-process` stays and becomes the hub (every module tab builds `…/add-process?module=<key>` from the registry, so nothing else changes); `/api/platform/process*` keeps answering (frozen, reading migrated data) until you say remove; `/api/department-processes*` is untouched in shape; the Department tab keeps its address and gains the shared editor. | "Preserve existing valid data and useful functionality". |
| M13 | **Engine completeness needed by M5:** an AND-join (a step with several incoming branches waits for all taken branches), a run ends when no step is active (not on the first End reached), `claim`/`skip` check the run status, `cancel` closes the run's open tasks, outcome-required steps cannot be completed without an outcome, a non-decision step with two outgoing edges becomes "both start together". Loops stay forbidden at publish (rework = a decision with a "send back" branch to an earlier *copy* of the step, or a new run). | PB-14; the migrated S1 run is four parallel steps and must not close on the first one. |
| M14 | **Who does a step:** a named person · a role (anyone with it may take it; fixes the converted-SOP 403, PB-13) · the department head · the person who started the run · the previous step's doer · the subject's manager — each shown in plain words in the step drawer; "nobody yet" is a visible state and blocks Publish. Due = *N hours/days after the step becomes active* (editable), shown as a date on the run. | PB-05, PB-13; "assign responsibilities" in your section 6. |
| M15 | **Engineering guardrails** (each has a test): saving a step list carries the version it was loaded from and a stale save is refused with a clear sentence (today last-write-wins, PB-20); the hub list is paged and searched on the server; "Start" is idempotent per click; step instructions are plain text rendered escaped (no HTML stored or injected); titles are validated to 191 characters (PB-28) and a process to a sane maximum of steps; due dates are computed and shown in the organisation's time zone. | PB-19, PB-20, PB-24, PB-28. |

### 4.3 Findings register so far (becomes the progress document's register; PB = Process Builder)
Tags: **M** measured on the databases, **S** read in source, **I** inferred (to be verified at execution).

| id | Finding | Tag |
|----|---------|-----|
| PB-01 | Two process systems with no link (E1). | M,S |
| PB-02 | Module list = 8 constants; the live menu has 10 modules / 62 visible sub-modules (+ the dashboard); Agentic AI, Support, Reports missing; `events` offered; no sub-modules. | M |
| PB-03 | Process groups are a TypeScript constant; CRM has none so its pickers are hidden; nobody can add a group. | S |
| PB-04 | "Procedure": 14 canned texts + a mini-language; a full stop after `(Role)` silently removes the task; unread lines do not block publish. | S |
| PB-05 | Actors are free text; assignee chosen per task from one flat list of all active staff; "Nobody chosen" is skipped silently; due date fixed at 7 days (2 for approvals) with no control to change it. | S |
| PB-06 | Publish raises every task at once (S1, and S2's "Assign and Publish"). | S |
| PB-07 | **No task sync in either direction** in S2: completing a step does not complete the task, completing the task does not advance the run, cancelling a run leaves its tasks open. Live: run 1 step 2 `in_progress`, task 3686 `PENDING`. | S,M |
| PB-08 | `approval` / `decision` / `milestone` steps raise no task: their people have no inbox. | S |
| PB-09 | **The tasks a process raised are probably invisible.** The 5 process-raised tasks of tenant 6 on live carry `SYEAR='2026'`, but the school year the login hands the front end for tenant 6 is `school_setup.syear = '2025'` (2,075 of its tasks are 2025) and My Tasks / Workspace filter on it with `=` (`MyTasksController` l.589, `WorkspaceController` l.282, 1051). Tenant 16's year is `2026`, so its 4 orphans are visible. To be confirmed through the API as the real assignees in Phase 1. | M,S |
| PB-10 | S1 routes sit behind the Workflow **view** right of any one module row: a view-only holder can create, publish, delete (the WS-025 flaw). No menu row of its own. | S |
| PB-11 | S2 routes check token + tenant only; `EnforceMenuRights` has a rule but runs in `shadow` (refuses nothing); the screen shows write controls to anyone who can open the page (auditors too). | S |
| PB-12 | S1 delete removes the link rows and orphans the tasks. Live: tenant 16's process 4 is gone, tasks 4560-4563 are PENDING and ownerless. | M |
| PB-13 | S2 converted SOP actor text becomes a `role` assignee that matches no real role key → every user gets 403 on that step. | I |
| PB-14 | S2 engine edge cases: a non-decision step with ≥2 outgoing edges can never complete; `claim`/`skip` ignore run status; `wait_delay` has no duration input; `is_required` has no UI; `GET /department-processes/{id}/runs` answers 422; Restore → draft blocks Start; PUT can set `active` without publishing; any End closes the run leaving sibling branches open; no AND-join; no rework loop. | S,I |
| PB-15 | S2 has **no feature tests** (back or front end); `npm test` does not even glob `components/**`. | S |
| PB-16 | Process-definition writes write no audit event; `process.*` run events exist but are not in `EventCatalogue::SHIPPED`, so nothing can react to them. | S |
| PB-17 | Launcher/registry call it "Add process", status `in-progress`; its own text promises "saving the derived workflow as a chain", which does not exist. | S |
| PB-18 | Words that mislead: "Procedure", "Read it", stage "3. Workflow" (a documentation-only tag `[approval:flow.key]` that governs nothing — a control that looks real and is not). | S |
| PB-19 | S1 list: no search, no paging, module filter client-side; S2 library spins for ever if the templates call fails. | S |
| PB-20 | Canvas save is last-write-wins; the run engine takes no row locks. | S |
| PB-21 | Adding one module to the picker today means editing **six places** (`config/platform_services.php`, `registry.ts`, `access-links.ts` ×2 lists, `module-scope.ts`, `RequirePlatformRight.php`) plus a menu row — that is the "hard-coded" feeling you describe. Meanwhile the **live module tree already exists at runtime** (`ajax_sidebar_menu_g2g` → `buildModuleTree`, any depth) and the sub-header already uses it. | S |
| PB-22 | S1 has **no edit screen** (the API has PUT, the page never calls it) though a message says "save it again"; Delete is drawn only when the process has tasks; due days are shown but cannot be changed. | S |
| PB-23 | Edit-after-publish (API only): task refs are positional (`step-N`), so inserting a step shifts them and a later publish skips a *changed* step as "already raised"; old tasks stay open and stale. | I |
| PB-24 | `index` has no module filter: a holder of one module's row receives every module's procedure text; the list is silently capped at 50 while the page prints "N processes". | S |
| PB-25 | The cause of PB-09 is visible in code: S1 passes `$scope->syear`, a property `AiRequestScope` does not have, so SYEAR always falls back to the calendar year (`TaskPublisher` l.67); S2 never passes one; Task Management lists filter on the session's school year. | S |
| PB-26 | Parser silent failures (no issue shown): `(HR).`, `… (Finance) [approval]` (actor not last), a `[aproval]` typo, a note such as `(see form)` read as the actor; over 40 steps everything after is dropped, including `Completion:`. | S |
| PB-27 | S1 has no tests at all (parser, controller, tables, screen). | S |
| PB-28 | `TaskPublisher` cuts titles at 255 but `task.task_title` is `varchar(191)`: a long step title errors on strict dev and is silently cut on live. The fix is one line (255 → 191) and must keep the signature, because the Workflows session's committed `CoreProvider` calls `TaskPublisher::publish` by named arguments. The process tables are used by exactly three controllers, one command (`ScanDepartmentProcessDueSteps`), `routes/console.php` and `config/department_processes.php` — a small, bounded blast radius. | S |
| PB-29 | Department **merge** and **duplicate** ignore processes (SOPs/policies/rules are moved or copied; processes keep pointing at the old department). | S |
| PB-30 | The Platform Services screen shows the label "Add process" with a "WIP" badge; the owner's word "Process Builder" is only the name of K12's tab. | S |

### 4.4 Screens (Unslop direction, derived from the product, bound to GTG tokens)
- **Direction.** *Product:* lets an organisation write down how recurring work gets done, then run it so every step lands as a task for a named person and progress is visible. *Character:* exact, calm, operational. *World:* the routing slip on a work order — steps stamped done. *Moment:* the process map and the run progress, drawn with care (the only place colour carries meaning: done / now / next / blocked). *Signature:* one **step rail** — a thin row of numbered ticks — used identically in the list row, the run header and the task chip; nowhere else. (Unslop's own rule is to show this direction before editing and wait; your approval of this plan is that checkpoint — tell me if you want a different character.)
- **Hub** `/platform-services/add-process` (address kept so every module tab and bookmark keeps working; `?module=` pins one module; opens a process at `…/add-process/{id}` and a run at `…/add-process/runs/{id}`): title "Process builder"; one table (name · where · group · step rail · running · status · updated); left column "Where" = whole organisation / modules and sub-modules with counts / departments; chips for group and status; one primary button "New process". The table is the screen; no cards. **First visit (empty):** one plain sentence, the primary button, and three starter templates that fit the module in view — the first-time user's way in; nothing else.
- **New process** (side sheet, four inputs): name · where it belongs (searchable, cascading) · group (create in place) · start from (template / blank / paste a list). One primary action "Create and edit steps".
- **Workspace** (tabs Steps · Map · Runs · History): **Steps** is the editor — a numbered list, inline add, per-step side drawer (who, when, instructions, evidence, linked SOP/policy, outcomes for decisions); problems appear as a short list with "go to step" links and block Publish; **Map** is the existing xyflow canvas reused (no second canvas) with a click alternative to every drag; **Runs** lists running/finished with the rail; **History** shows versions with a real preview, and the audit trail.
- **Run view:** header "Waiting on {person}, due {date}" + rail; steps with owner, due, state; "Open task" link; complete / skip / reassign for those allowed; events folded.
- **In Task Management / My Tasks / Task Calendar:** an ordinary task row with the existing source chip reading "Process · {name} · step 3 of 7" that opens the run (no new component: C10.1 `source`).
- **Department tab and module tabs:** the same workspace component, pre-filtered; "Open in Process builder" link — one implementation, three entry points (no duplicate screens).
- **Accessibility and states:** reorder by buttons as well as drag (WCAG 2.5.7); `aria-current="step"` on the current step; the rail is an image with a text equivalent; visible focus; 390 px collapses the left column into a select; empty / loading / error / 60 steps / very long titles all drawn.

### 4.5 Design skills: what I researched and what I will use
Searched for the best Claude Code design skills for production enterprise UI (Anthropic's `frontend-design`, UI/UX Pro Max, Taste Skill, accessibility reviewers) and for Unslop itself.
- **Use:** **Unslop** (heydamir/unslop, CC BY 4.0, already installed — its 9 passes, 4 px grid, one accent, quiet chrome; run in *polish mode* because the GTG token document says no new colours or typography), **impeccable** (installed v4.13.1; its *Operate* mode — "scanability, consistency, native expectations outrank expression" — is the right one for an admin app; its rendered-screenshot loop), **web-design-guidelines** (installed; Vercel Web Interface Guidelines review), plus **axe-core** and a keyboard-only pass for WCAG 2.2 AA.
- **Considered and not used:** *Taste Skill* (commercial licence required for company tooling), *UI/UX Pro Max* (generates its own palettes and type, which GTG's tokens forbid; heavier on tokens), *frontend-design* (strong baseline but pushes bold aesthetics; the product's rule is "preserve the existing design language").
- **How they are applied (as the Workflows session did):** on the *rendered* screens at 1440 / 1024 / 390 px, with before/after screenshots; Unslop's audit list and impeccable's critique are saved under `_evidence/design/` and every finding is fixed or listed.
- **Sources:** [Snyk — top Claude skills for UI/UX engineers](https://snyk.io/articles/top-claude-skills-ui-ux-engineers/), [Composio — 10 best design skills](https://composio.dev/blog/top-design-skills), [Unslop README](https://raw.githubusercontent.com/heydamir/unslop/main/README.md), [WCAG 2.2 SC 2.5.7 Dragging Movements](https://www.w3.org/WAI/WCAG22/Understanding/dragging-movements), [Pega — designing a case life cycle](https://academy.pega.com/topic/designing-case-life-cycle/v1), [ServiceNow Flow Designer vs Playbooks](https://www.servicenow.com/community/workflow-automation-articles/playbooks-faq-workflow-automation-coe/ta-p/2359958), [Process Street — templates and runs](https://www.process.st/help/docs/templates/), [OMG BPMN 2.0.2](https://www.omg.org/spec/BPMN/).

### 4.5b Your section-2 questions, answered from the evidence
| You asked | Answer today (measured) | Answer after the build |
|-----------|-------------------------|------------------------|
| Actual purpose of each system? | S1 *Add Process*: turn a pasted procedure into tasks (a document that raises tasks once). S2 *Department Process*: a department's reusable, versioned flow with a run engine. Your guess ("departmental = standard procedures; platform = assign tasks") is close, but S2 is the real engine and S1 only a task-raiser. | One *process* = a versioned template; each use of it is a *run*; each human step of a run is a task in Task Management. |
| Difference departmental vs platform-level? | Only where they are entered; they share no data. | Not a type difference: a **scope** on the same process (whole organisation / module + sub-module / department). |
| Independent or one architecture? | Independent today, and both raise tasks with the same publisher. | One architecture, three entry points. |
| What types of process exist? | S2 has 33 categories and 32 templates; S1 has 8 module groups. | Scope (organisation / module / department) × group (system + your own) × state (template, draft, published, archived); runs are manual today, event/scheduled via the Workflows session later. |
| Create / manage / assign / perform / track? | Create: type a mini-language (S1) or draw a graph (S2). Assign: pick a person per task, or a role nobody can match. Perform: do the task in Task Management (S1) or press Complete in a separate monitor (S2). Track: count of done tasks (S1) / pinned run (S2) — never both. | Create: pick where + group + template. Steps: who / when / instructions in a list. Perform: the task in My Tasks or the run view — same result. Track: the rail and "waiting on" line, everywhere. |
| Centralised vs decentralised? | A shared `?module=` pin exists; the process list filters client-side and has no module rights of its own. | Central hub sees all (needs the process right); module and department tabs are the same screen filtered to their scope and authorised per verb. |

### 4.6 What the three exploration agents added (agent-read; the ones I re-checked myself are marked ✔)
**Integration facts that change the design**
- ✔ **Nothing pushes "task completed".** `task.completed` is a dropped event (never emitted); `task.status_changed` has only the status projector as consumer and fires twice per My Tasks change; two legacy writers (`front_desk/taskController:1059`, `TaskUpdateController:80-86`) write `task.status` directly with no event and no hook. So the only dependable signal is `TaskStatusWriter::moveTo → LinkedTaskService::onTaskStatusChanged`. → **Hook for instant sync + a 15-minute reconcile sweep** (the scheduler already runs `process-runs:scan-due` every 15 min) for anything that bypassed the hook or happened while the switch was off.
- ✔ **`TASK_LINKS_ENABLED` is off by default and is not in `.env` — also on dev.** Off means no `source` on any payload, therefore no chip. `LinkedTaskService::ensure` does not check the switch (it only needs the table), so links can be written always; the chip and the instant hook need the switch. Tests and the browser pass run with the switch on; live behaves as the owner flips it after his deploy.
- ✔ **Do not add `process_step` to `config/task_link_sources.php`.** `CrmAssignmentMirror` loops the whole registry (l.94-139), so an entry there would enrol process steps in the CRM sweep. Handle `process_step` explicitly in `LinkedTaskService` beside `TICKET` / `EVENT` (`describeTarget`, `onTaskStatusChanged`), plus a label for report SQL (`TaskManagementReportModules:46-58` prints NULL for an unregistered type).
- **Task screens that will carry the chip:** `my-tasks-view`, `task-workspace`, `task-detail-panel`, `project-detail-view` (`task-source-chip.tsx` "From {label} · Open"). The Task Calendar *grid* has no chip (its drawer does) — so "appears in the calendar" is checked as: the task is on the day, and its drawer shows the chip.
- `TaskPublisher` raises no bell notice, no `task.created` event and no `task_links` row, and cuts titles at 255 while `task.task_title` is `varchar(191)` (PB-28: strict dev errors, non-strict live truncates silently). The assignee's bell uses the Task screen's own notifier (`NotificationController::notify`, as `LegacyTaskController:298` does) — an in-app notice only.
- **Frozen to me** (named in the Workflows contract, §229): `EventCatalogue`, `ReactEvents`, `AuditLogProjector`, `RequirePlatformRight`. My gates therefore use the existing `platformright:<link>|<link>,<verb>` syntax; `process.*` events keep going through `EventRecorder::record()` (auto-enriched by the Audit session's work) and I file `REQUEST-TO-AUDIT-LOG-SESSION.md` / `REQUEST-TO-WORKFLOWS-SESSION.md` for catalogue entries and a "start a process" action instead of editing their files.
- Workflows & Schedules has `notify` (in-app), `create_task`, `wait`, `lms.enrol`; **no approval, no "start process", no task trigger** — so there is no overlap to remove today, only a border to keep (their D1 says Department Process / Add Process stay on legacy engines until the owner approves "Stage B"; this task is that approval for processes).

**Collisions** (re-read the live `git status` before every edit)
- The **Audit Log** session has uncommitted hunks in `EventRecorder.php`, `bootstrap/app.php`, `routes/api.php` (+3 at the end), 16 controllers (one of which, `DepartmentManagementController`, imports their uncommitted `Audit` class), and in the front end `packages/platform-services-core/src/{index,registry,sections,types}.ts` and `app/platform-services/{page,whats-coming/page}.tsx`. **`registry.ts` (where `platform.add-process` lives) is theirs-dirty**, so my rename of the label is made last and staged as a single hunk with `git apply --cached` (never the whole file).
- **Clean and therefore mine to edit:** `routes/platform.php`, `config/platform_services.php`, `app/Services/Tasks`, `app/Services/TaskManagement`, `components/shell`, `department-management/*`, `components/domain/task`, `app/platform-services/add-process/*`, `lib/platform/process*.ts`, `lib/platform/icons.tsx`.
- **Taken:** ports 8000/3000, 8010/3010, 8020/3020, 8040; sentinel organisations 99001/2, 99201/2, 99301/2, 99351/2 → **I use ports 8050/3050 and sentinel organisations 99401/99402** (confirm free at start). Migrations: newest is `2027_01_15_092000_create_g2g_audit_legacy` (untracked) → mine start at `2027_01_16_09xxxx`. DB-CHANGELOG: HEAD has rows to 118, the working copy is out of step (row 111b, no 118) → I take the next free number at the moment of writing and stage only my row.
- **Rights facts:** there is no `profile:admin` any more (the comment at `config/platform_services.php:29-30` is stale); `POST /process` carries `module` in the body but `PUT/DELETE/publish` do not, so they fall back to "view on any one of the seven rows"; `EnforceMenuRights` is global and in `shadow` mode, with a rule for `api/department-processes*` (writes, run cancel/skip — not claim/complete) and none for `api/platform/process*`.
- PHPUnit: always through `D:/g2g-wpa1-work/phpunit-lock.sh` (one process at a time); `routes/api.php` is CRLF.

**SESSION-RULES** (Agentic-CRM rules that sibling sessions also follow): log after every task, tag claims, spot-check two claims of every agent report (done below), stop after two failed checks, "brief and mock-up approved before code" — this task is not CRM so that gate does not bind it, but I still draw static mock-ups from the real tokens first and check them with Unslop/impeccable before building (no stop for approval unless you ask for one).

**Spot checks of agent claims (2 per report):** Agent A: `module-scope.ts` slug map and the sub-header `?module=` link builder ✔; `AiRequestScope` has no `syear` property ✔. Agent B: run engine raises tasks only for `task` steps and never calls the task writer ✔ (l.611, 329-419); `validateGraph` content ✔ (l.934-1075). Agent C: `RequirePlatformRight` fallback and the platform group wrapper ✔ (`routes/platform.php` l.161); `LinkedTaskService::ensure` / `onTaskStatusChanged` signatures ✔ (l.525, 685). **No claim found wrong.** Correction to *my own* brief to the agents: config has 33 categories (not 34).

## 5. Verification — what "done" means and who says so
Nothing is marked done until the evidence below exists as a file under `docs/platform-services/process-builder/_evidence/`.

| Gate | Evidence (raw output kept) | Checked by |
|------|---------------------------|-----------|
| G0 baseline | PHPUnit **before** any edit for the files my shared-file edits can reach — `tests/Feature/LinkedTaskServiceTest`, `MyTasksOngoingTest`, `CalendarFeedLinkedEventsTest`, `CalendarFeedOngoingTest`, the `CrmAssignmentMirror*` tests, `tests/Feature/Automation/*`, the platform route tests — plus front-end `npm test` and `tsc` (13 known errors). New tests go in `tests/Feature/Process/` with a `tests/Support/BuildsProcessWorld.php` fixture builder, the pattern `BuildsAutomationWorld` already uses. | the tools |
| G1 schema | `SHOW CREATE TABLE` / `SHOW COLUMNS` after each migration on dev; read-only check script; later the dev-vs-live diff must be empty | the database |
| G2 migration | S1→S2 command: dry-run, apply, re-run (0 changes), parity report row by row, rollback rehearsal; the 4 live tasks re-linked. **Rehearsed first on dev** (which has no S1 rows) by copying live's 3 + 8 processes, their steps/edges/versions/run and the 5 tasks — read by SELECT from live — into sentinel organisation 99401; live is touched only afterwards, last, with the same command | the database |
| G3 engine | PHPUnit: activate / complete in run view / complete in My Tasks / reopen / cancel / reassign / disabled assignee / outcome-required / parallel / wait; echo guard; idempotency | PHPUnit + mutation proofs |
| G4 sync | after each flow, SELECT the `task`, `task_links`, `department_process_run_steps` and audit rows; SYEAR equals the tenant's school year | the database |
| G5 rights | one test per verb × role (admin, module-row holder, personal-row holder, employee, other tenant): view-only cannot write; other tenant gets 404 | PHPUnit |
| G6 validator | PHP validator vs `networkx` on ≥5,000 random graphs (agree on every one) | independent implementation |
| G7 front end | `node --test` for pure logic and jsdom screens (placed under `lib/`, because `npm test` does not glob `components/`); `tsc`, `eslint` (the repo's own binary) clean for my files | the tools |
| G8 real browser | sentinel organisations 99401 / 99402 on dev, back end :8050, front end :3050 (both confirmed free first); jobs J1–J9 at 1440 / 1024 / 390 px; trace, screenshots, axe, keyboard-only; sentinels removed at the end | real Chromium |
| G9 design | Unslop audit, impeccable critique, web-design-guidelines review on rendered screens; before/after | skills + me, findings listed |
| G10 cold review | a fresh reviewer given only the requirements table and the diff | independent agent |
| G11 your check | your own walkthrough with the URLs and steps I give you in Gujarati | you |

**Jobs J1–J9 (all through the real UI):** J1 create from a template under a module and sub-module; J2 create a custom group in place; J3 paste a list with mistakes and see them marked; J4 reorder and edit steps by keyboard and by buttons; J5 publish is blocked, then allowed; J6 start a run and see the task in My Tasks, with the chip, and in Task Calendar; J7 complete in My Tasks → run advances; complete in the run view → task completed; J8 the same process opens from the Department tab and from a module tab; J9 a second organisation and a view-only user cannot see or change it.

**Not tested / not claimed unless I do it:** live (db3) behaviour, deployment, the cron clock, and anything needing real users' timing (I will give you the 4-job script to time with 3–5 people).

## 6. Your decisions (all three answered 15 Dec 2026) and what I decided myself
**Your answers.**
1. **Task timing:** the process is created in one go, but each step is assigned to its person only after the previous one is done (→ M5).
2. **Database scope: dev AND live (db3), with safeguards** — dry-run, `zz_probe_<change>` scratch table on live, before-image, tested undo, one migration file at a time with `--path=`, verify by SELECT, one row in `docs/agentic-crm/DB-CHANGELOG.md` per change; nothing deleted or dropped; no deploy by me. The live data move (3 + 8 processes, 5 tasks) is the *last* live step and comes with a row-by-row parity report.
3. **Git:** commit only my own files, by explicit path, on `Milan-2` (hp_erp) and `milan1` (g2gv0); never `git add -A`; no new branch; **never push**; agents never commit.

**Decided without asking (reverse any of them):** the model (M1–M12); keep the address `/platform-services/add-process` (module tabs build their links from it) but rename the label to "Process builder"; no message of any kind is ever sent (an in-app notice at most); no AI feature is added; no BPMN engine.

**Deliberately out of scope — "deeper, not bigger":** event- or schedule-triggered starts (the Workflows session owns triggers; I file the request), multi-approver and escalation rules, SLA reminders by mail/SMS, rework loops and executable sub-processes, BPMN import/export, a mobile layout beyond 390 px responsiveness, any change to the CRM task mirror, the Roles & Permissions screen, the sidebar/shell, or any other session's files. Each is listed in the final report as "not done, on purpose".

## 7. Order of work (after you approve this plan)
Each phase ends with a progress-document entry, evidence files, and a safe-stop note; nothing is marked done without its gate in §5. I stop only for a real blocker, then write `HANDOVER-…md` first.

| Phase | Who | Work | Gate |
|---|---|---|---|
| 0 Setup | me | folder `docs/platform-services/process-builder/` with `_original/TASK-AS-PASTED.md` (verbatim), `PROMPT.md` (§3), `00-PROGRESS.md`, `CONTRACT.md`; ownership map from a fresh `git status`; baselines; sentinel organisations; ports. **First read the design critic's review** (a separate Plan agent was challenging M1–M15 while I wrote this; whatever it forces me to change goes into the decision records and is reported to you) | G0 |
| 1 Evidence | me (+ read-only agents if useful) | browser pass of today's screens (HAR, screenshots, timing of a 4-step process); save the primary sources with URL/date; verify PB-09 through the API as the real assignees (school year); `TASK_LINKS_ENABLED` on/off behaviour; first Unslop audit of the current screen | — |
| 2 Back end | me | (a) characterization tests of today's run engine; (b) additive migrations (scope columns, `process_groups`, menu row + rights); (c) extract `App\Domain\Process\` (scope catalogue, graph validator, run engine with AND-join, importer, legacy migrator) with the controllers kept thin; (d) `LinkedTaskService` branches for `process_step` + reconcile sweep; (e) new gates and routes in `routes/platform.php`; (f) `process:migrate-legacy` and templates conversion; tests + mutation proofs + networkx oracle | G1 G3 G4 G5 G6 |
| 3 Mock-ups | me | three static mock-ups (hub, workspace, run view) from the real tokens, checked with Unslop + impeccable | G9 (first pass) |
| 4 Front end | ≤3 agents + me | **T-A** hub, list, scope tree, create sheet, group picker (`app/platform-services/add-process/*`, `components/domain/process-builder/hub/*`); **T-B** workspace: step list editor, step drawer, validation panel, publish, versions, import preview, map tab reuse (`components/domain/process-builder/workspace/*`); **T-C** run start dialog, run view, rail, task chip wording, Department-tab embed and module-tab pin (`components/domain/process-builder/run/*`, `department-management/process-tab.tsx`); **me:** `lib/process/*` client + pure logic + tests, launcher/registry label, wiring, contract and every hunk review. One written contract; disjoint files; agents never commit or start agents | G7 |
| 5 Prove | me | real stack on dev, jobs J1–J9 at three widths, axe, keyboard-only, two-tenant probe, design audits on rendered screens and fixes, cold review | G8 G9 G10 |
| 6 Databases | me | dev rollout per DB-RULES; live with safeguards (`zz_probe_`, one file at a time with `--path`, parity report, rollback rehearsal) — live data move last; DB-CHANGELOG rows | G1 G2 |
| 7 Close | me | clean-up (sentinels, servers, `next-env.d.ts`), commit my own files by explicit path, Gujarati report + decisions + user guide, URLs and steps for your check, list of what was NOT tested | G11 |

**Edge-case decisions I write down in Phase 0 (each with its rejected alternative and a test):** (1) a completed step's task cannot be reopened in Task Management — refused with a sentence, because the run has moved on; (2) reassigning a step is done in the run view and updates the task too — Task Management refuses it with a pointer; (3) a disabled assignee turns the step into "needs a new person" for the process owner; nothing is silently skipped; (4) a task deleted in Task Management turns its step into "needs attention", never into "done"; (5) cancelling a run closes its open tasks with "Cancelled with the process"; (6) a decision/approval step cannot be completed from My Tasks without its outcome — the refusal links to the run; (7) the task-execution review chain does not gate process progress; (8) a process with runs cannot be deleted, only archived; (9) editing a published process changes nothing for running runs — a new version exists only after Publish; (10) the person who started the run is the giver of every step's task.

**Risks and what I do about them.** (1) Shared files I must touch (`LinkedTaskService`, `routes/platform.php`, `registry.ts`): additive hunks only, existing tests run before and after, `registry.ts` staged as a single hunk. (2) The task-links switch is off by default and live's cron may not run: the `process_step` hook works without the switch, the chip needs it, the sweep is only a safety net where the clock runs; all three are tested on and off. (3) School year: pass the request's `syear`; for scheduled activations use the tenant's `academic_year` row — never the calendar year. (4) Sibling sessions keep moving (a sixth one appeared during this planning): `git status` before every edit and every commit, explicit paths only. (5) MariaDB 10.1 on live: no JSON, no FKs, prefix indexes; probe first. (6) Size: phases are independently shippable; the order above puts data, engine and sync first so a stop after Phase 2 still leaves the system better and consistent. (7) Engine regression: characterization tests first, then move code.

## 8. ટૂંકમાં, સરળ ગુજરાતીમાં (the plan in plain Gujarati)
**અત્યારે શું ખોટું છે (ડેટાબેઝ અને કોડ જોઈને ચકાસેલું):**
- Process બે અલગ જગ્યાએ છે અને એકબીજા સાથે જોડાયેલા નથી: (૧) Platform Services → "Add process" (લખાણ પેસ્ટ કરીને task બનાવે છે; live પર ૩ process), (૨) Department → Process ટેબ (ચિત્ર દોરીને process બનાવે અને ચલાવે છે; live પર ૮ process).
- બંનેમાં task બને છે, પણ task પૂરું થાય તો process ને ખબર પડતી નથી, અને process માં step પૂરું કરો તો task પૂરું થતું નથી. live પર એક ચાલુ run નું task ૫ ઑક્ટોબરથી એમ જ PENDING છે.
- Process થી બનેલા task કદાચ My Tasks માં દેખાતા જ નથી: તેમાં school year ૨૦૨૬ લખાય છે, પણ તમારી test સંસ્થા (Scholar Clone) નું year ૨૦૨૫ છે.
- Module યાદીમાં ફક્ત ૮ નામ કોડમાં લખેલાં છે; એપમાં ૧૦ module અને ૬૨ sub-module છે. Group અને "Procedure" ની યાદી પણ કોડમાં લખેલી છે — તમે નવું ઉમેરી શકતા નથી. લખાણમાં નાની ભૂલ ("(HR)." માં છેલ્લે પૂર્ણવિરામ) થાય તો task બનતું જ નથી અને કોઈ ચેતવણી પણ નથી.
- "View" અધિકાર ધરાવનાર કોઈ પણ process બનાવી શકે, publish કરી શકે, delete કરી શકે.

**હું શું બનાવીશ:** એક જ process સિસ્ટમ — સ્કોપ: આખી સંસ્થા / module + sub-module / department. Platform Services માંથી બધું મેનેજ થાય; Department અને Module ની અંદર એ જ screen તેમના પૂરતી દેખાય. Module/sub-module ની યાદી એપના મેનુમાંથી આપમેળે આવે; Group તમે પોતે બનાવી શકો; "Procedure" ના બદલે steps ની યાદી (કોણ કરશે, ક્યારે સુધી, શું કરવું) — જૂનું લખાણ ફક્ત "Import" તરીકે, જ્યાં દરેક ભૂલ ચિહ્નિત દેખાય. Task Management / My Tasks / Calendar માં એ task "Process · step 3 / 7" ચિહ્ન સાથે દેખાય; ત્યાં પૂરું કરો તો process આગળ વધે, process માં પૂરું કરો તો task પૂરું થાય. જૂનો બધો ડેટા (૩+૮ process, ૫ task) સલામતીથી નવા માળખામાં જાય.

**તમારા જવાબ (૧૫ ડિસેમ્બર):** (૧) આખો process એક સાથે બને, પણ દરેક step નું task તેના વ્યક્તિને ત્યારે જ મળે જ્યારે આગળનું step પૂરું થાય. (૨) database ફેરફાર dev + live (db3) પર સલામતી સાથે. (૩) મારી ફાઇલો જ commit, push નહીં.

**ચકાસણી કેવી રીતે:** ડેટાબેઝની સીધી ચકાસણી; જૂના + નવા ટેસ્ટ (ખોટું કરીને ટેસ્ટ નિષ્ફળ થાય છે કે નહીં તે પણ ચકાસીને); અસલી browser માં ૯ કામ (ત્રણ screen-size પર); process ના નિયમોની અલગ સ્વતંત્ર ચકાસણી (networkx); બીજો reviewer; અને છેલ્લે તમે પોતે — URL અને steps હું ગુજરાતીમાં આપીશ.
