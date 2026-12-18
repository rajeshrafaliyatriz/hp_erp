# The sharpened prompt for this task (approved with the plan, 15 Dec 2026)

Same task, same scope, nothing dropped from the owner's nine sections. What is added is *method*: evidence first, decisions on the evidence, proof that is not the author. Replaces the pasted task text as the working spec; the owner's exact words stay in `_original/TASK-AS-PASTED.md`.

```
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
```
