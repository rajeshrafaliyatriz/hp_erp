# Lead's review notes taken while the three tracks were still running (15 Dec 2026, ~14:20)

Read in source only (tag: **read in source**); nothing here is a test result. They become findings or are closed when each track reports and the lead re-runs its tests, mutates its code and spot-checks two claims.

## Track A - `app/Domain/Process/Engine/*`, `Graph/*` (read: ProcessRunEngine.php 1-1028, RunWork.php, ProcessTasks.php, GraphValidator.php)
- Structure matches CONTRACT 3 and 4: one transaction per action with the run row locked; the bell, the event-store lines and the task moves run after the commit (`RunWork`, `DB::afterCommit`, each item in its own try/catch + `report()`); the task side finds a step by `run_steps.task_id` (works with the switch off); steps are assigned one after the other because a step row exists only once it is reached (M5).
- School year: `work->syear` (validated against `academic_year`) -> `TenantSyear::for($tenant)` -> run's stored `syear`; none of them -> nothing raised and the step flagged `no_school_year`. Never the calendar year (PB-09/PB-25 root cause removed). To verify: E2E J6 asserts SYEAR '2025' for the sentinel organisation.
- `start()` takes `$input['start_key']`, the contract's API says `idempotency_key`: Track B's run controller must map one to the other (to check at review; the Workflows request draft must say `start_key`).
- `followTask` completes the step whoever completes the task in Task Management (no override record): by design Task Management's own rights decide who may complete a task; to be written in the report as a decision, not a defect.
- `closeFromSource` replaces the stamp "Closed from the linked record" with "Cancelled with the process" by an exact-string UPDATE: brittle if that sentence changes in `LinkedTaskService`; covered by a test only if Track A wrote one (check).
- `GraphValidator` was not moved word for word: it is rewritten with first-time-user sentences and stricter rules (decision/milestone need a person, 200 steps, title 191); the old controller keeps its own wording for the old routes. The proof of "nothing changed for old callers" is the characterization tests (check that they run against the OLD controller code path after the thinning).
- `reassignStep` writes through `ProcessTasks::reassign` inside the transaction; verified by reading that `LinkedTaskService::syncFromSource` works on the task row by id, so it also works for tasks raised while the switch was off.
- Events carry ids and `step_node_key` only: asked Track A (message ~14:15) to add `process_id, process_name, run_id, run_name, step_title` to every payload, ids only for people.

## Track B - `routes/process.php`, controllers, `app/Domain/Process/{Authority,Library,Import,Scope}`
- `routes/process.php` matches the contract's API table (one gate per verb, static paths before `{id}`, runs token-only). The `require` in `routes/platform.php` is the lead's step and has not been done yet.
- Authority compares roles through `RoleKey` (never a raw `role_key`) and does not use `tbluser.is_admin` - as COMMON-RULES says.
- **Contract bug found by the lead, not by the agent (PB-31):** the module list used `sub_institute_id IS NULL OR = tenant`; the sidebar's rule is NULL, empty string or FIND_IN_SET. Track B told at ~14:15 to change `ScopeCatalog` and test five column shapes.

## Track C - g2gv0 `lib/process/*`, `components/domain/process/*`, `app/platform-services/add-process/page.tsx`
- Banned UI word seen: `components/domain/process/workspace/step-drawer.tsx:23` label "A written procedure" (CONTRACT 1: the word "procedure" must not appear in the UI). Check at review; the label of the SOP-reference step should say what it does ("Share a written guide").
- The page header comment already describes the hub ("one table, a column of places, a search, and one button"); not yet reviewed as rendered.
