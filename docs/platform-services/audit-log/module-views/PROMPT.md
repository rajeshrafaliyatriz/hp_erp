# The prompt for this session (rewritten "deeper, not bigger", approved 21 Dec 2026)

**Goal.** Reach the existing Audit Log from inside every module. In the navigation bar's down-arrow dropdown, add "Audit Log"; it opens the same Audit Log screen already filtered to the module (and sub-module, and record where the history route allows) the person is working in, detected automatically. One store, one API, one set of components; do not create a second audit system, table, service or per-module screen.

**Start from raw material, not summaries.** The MariaDB binary log of a private server during real browser actions; `tblmenumaster_g2g`, the live route table and the actual dropdown item list; real `g2g_event` rows; the NIST SP 800-53 AU controls and OWASP Logging Cheat Sheet text; `git status` per file.

**Method.**
1. Baseline: re-run the route census and run a real action per module through the database-differential oracle; record unexplained changes per module.
2. Mechanism once: group map platform-module -> audit modules/sub-modules; `sub_module` filter; the registry entry + rights filter; the screen reading `?module=` / `?sub_module=`; module detection fixed and tested.
3. Coverage in waves, all modules, through a declarative route registry feeding the existing floor where possible (sentence, subject, declared before/after fields), hand-written `Audit::event` only for business-critical actions; add system-actor events for data-changing scheduled jobs; never duplicate an event.
4. Verify with the independent checks below.
5. Report.

**Exit rule per module.** GREEN = its real actions are explained by audit events in the oracle, the contextual view shows them and not other modules', central shows the same events, the second tenant and a lower role see nothing extra, no sensitive value appears. AMBER = generic floor only. RED = nothing. Say which proof each module got.

**Independent checks (other than me or the owner).** Binlog oracle; `audit:verify` seals; quoted primary standards; cold reviewer agent; the owner's Gujarati checklist run on the exact URLs; a non-developer's 5-task trial. All numbers reproducible by a script.

**Hard rules.** Same people as central, never wider; tenant from the token; module key set by the server, never trusted from the client; passwords/tokens never shown. Other sessions are active: check `git status` per file first, never revert or overwrite, use Edit not overwrite, keep my own patch list. CRM/Support work follows `Docs/agentic-crm/SESSION-RULES.md` (read `00-PROGRESS.md` and the current slice first, log each task, tag claims verified / read in source / inferred / unverified, never send anything). Max 3 build agents at once, none may start agents, no worktrees, write the progress file before heavy work. Keep `00-PROGRESS-MODULE-VIEWS.md` in this folder current after every step. Existing screens that already work are not redesigned. End every message with a one-line status and rough percent. No commit or push unless the owner asks; no deployment; no db3/live writes; no schema migration planned.

**Deliver.** The 8-step end-to-end test per module (real action in the frontend -> event appears -> contextual view shows it -> central shows it -> unrelated excluded -> permissions/tenant). Then explain in simple Gujarati: modules integrated, how it works, how it connects to the central log, which coverage gaps were fixed, what was tested, what remains, plus exact URLs and click-by-click steps.

Decisions given by the owner: who may open it = same people as the central Audit Log; coverage = all modules, shallower proof (state the proof level per module).
