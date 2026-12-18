# HANDOVER: Platform Services → Process builder (end of day, 15 Dec 2026; resume 16 Dec 2026)

**16 Dec 2026, ~11:30: Claude's usage limit is almost used up and the owner has handed the rest to Codex. Follow `CODEX-RUNBOOK-2026-12-16.md` step by step (its prompt is `CODEX-PROMPT-2026-12-16.md`); this handover and `00-PROGRESS.md` stay the background.**

Written at the safe stop of the session on 15 Dec 2026 (about 18:50 IST). Everything below was checked against the working trees, the git state and the files of 15 Dec; tags: **verified** (I ran it and saw it today), **read in source**, **inferred**, **unverified**. Only this session's work is described; other sessions' files are named only to say "not mine".

**Read order for a fresh session:** (1) this file, (2) `00-PROGRESS.md` (log, findings register PB-01..PB-42, test log §9, agents §10), (3) `_original/TASK-AS-PASTED.md` (the owner's exact words) and `_original/END-OF-DAY-SAFE-STOP-INSTRUCTION-2026-12-15.md` (his end-of-day rules), (4) `PROMPT.md`, `CONTRACT.md` (the architecture contract, v1.1), (5) `RESUME-PROMPT-2026-12-16.md` (the prompt he will paste), (6) `COMPLETION-REPORT.md` and the three Gujarati documents (still DRAFT), (7) `_evidence/design/FINDINGS-2026-12-15.md` and the cold-review triage in section 7 below.

---

## 0. Where we are, in one paragraph

One process system now exists (the old Department engine, evolved with a place: whole organisation / module + sub-module / department), with one run engine, one API (`/api/platform/process-builder`, 27 routes), tasks kept in step with Task Management both ways, a legacy-data move command, and new screens (hub, workspace, run page) in the front end. Tracks A to E were built by agents and **verified by me** (tests, my own mutants, real-stack end-to-end 100/100 and 101/101, real-browser passes). Late in the day a design audit (25 findings) and a cold review (many findings) found real defects; I fixed the back-end ones (import-create was broken, Notify was a dead step, task and run numbered steps differently, "ask for a note" was not enforced by the server, the data-move command trusted its own plan) and started the front-end ones with an agent (Track G), which stopped with its code in place but its tests NOT updated: **the front-end `lib/process` suite is RED in the working tree right now** (section 13). **Nothing is committed, nothing is pushed, live (db3) is untouched** (read-only SELECTs and one dry-run probe only). Overall about **78%**.

**The exact point to resume from:** read Track G's state (section 5), review and re-verify its front-end hunks, re-run both whole test sets, then run my own mutants for today's fixes, restart the sentinel stack, extend and re-run the end-to-end and the browser passes (including import-create on screen), and only then do the dev rehearsal of the data move and the live steps. The ordered list is section 12.

---

## 1. Purpose and requirements of the session

The owner's task ("Platform Services – Process Builder: Complete Analysis, Redesign, and Improvement"; verbatim in `_original/TASK-AS-PASTED.md`), nine sections, plus eleven standing execution rules and a request to answer four questions first ("a deeper version of this task, not a bigger one"):

1. Research design skills on the web, use them, and use the approved **Unslop** skill (https://github.com/heydamir/unslop).
2. Understand both existing process systems (Platform Services "Add process" = `g2g_process*`; Department Management → Department → Process tab = `department_process*`): purpose, difference, one or two, kinds of process, who creates / manages / assigns / performs / tracks, central versus decentralised.
3. Fix the static module dropdown, the static group list, the static procedure dropdown and its fragile free text; find more problems.
4. One unified process management (central and decentralised), consolidated with the Department tab, with a clear border to Workflows & Schedules.
5. Task Management integration in both directions; no second task system.
6. A front end a first-time, non-technical person understands from the design alone; not AI-demo-looking.
7. Independent analysis; business decisions to the owner in **simple Gujarati** with an example and a recommendation; no temporary fixes; preserve existing data.
8. Parallel sessions: `git status`, no collisions, coordinate with Workflows & Schedules, Audit Log, Communication, Roles & Permissions; a separate progress document.
9. Test through the real screens; final report and a user guide in simple Gujarati with URLs and steps.

The eleven rules: plan first; consistent quality; progress document; context preservation; resume from the documents; no hallucination; parallel agents with a shared document; efficient targeted testing; no shortcuts; continuous execution; final completion report.

## 2. Every instruction and correction the owner gave (chronological)

| When (15 Dec) | What he said | Where it is recorded |
|---|---|---|
| start | the two pasted blocks above | `_original/TASK-AS-PASTED.md` |
| ~12:50 | **Answer 1, task timing:** "task i think ek sathe bani jay to ek process create thay jay pn ek pachi ek assign thava joi ee ek puro thayo task pachi bijo em assign thay": the process is created in one go; each step's task is **assigned only after the previous step is completed**. | CONTRACT, decision D2 |
| ~12:50 | **Answer 2, database:** "dev + live (db3), સલામતી સાથે (Recommended)": dev and live, with safeguards (dry run, `zz_probe_` scratch rehearsal, before-image, one migration file at a time with `--path`, SELECT after each, one DB-CHANGELOG row per change; nothing dropped; the data move is the LAST live step; I do not deploy). | `00-PROGRESS.md` §0 |
| ~12:50 | **Answer 3, git:** "મારી ફાઇલો જ commit, push નહીં (Recommended)": commit only my own files by explicit path on `Milan-2` / `milan1`; never push; no new branch; never `git add -A`; agents never commit. | `00-PROGRESS.md` §0 |
| ~12:55 | Approved the plan (ExitPlanMode); plan file `C:\Users\MILAN\.claude\plans\pasted-content-id-9ff6-i-want-flickering-spindle.md`, copied to `_evidence/PLAN-APPROVED-2026-12-15.md` | |
| ~18:35 | "how many percentage work is done ?" Answered: about 78% (it had been about 86% before the reviews found defects). | this file |
| ~18:40 | **End-of-day safe stop** (this handover): verbatim in `_original/END-OF-DAY-SAFE-STOP-INSTRUCTION-2026-12-15.md`. Key rules: no new features after the stop; no force push, no destructive reset, no unauthorised deployment or database change; commit only verified own files; keep the same working style tomorrow; keep the human-centred design rules; do NOT prepare CRM tasks in this session. | |

Standing preferences (from memory and the session): end each message with a one-line status and a rough percent; business decisions in simple Gujarati with an example and a recommendation; evidence first, "deeper not bigger"; no duplicate screens; at most 3 big agents, agents never start agents, never commit, no worktrees; never send e-mail / SMS / any message (an in-app notice at most).

## 3. Architecture and implementation approach (decided; do not redesign)

- **One model = the Department engine evolved** (`department_processes`, `_steps`, `_edges`, `_versions`, `_runs`, `_run_steps`, `_run_events`) plus columns `scope_type` (organization | module | department), `module_key`, `submodule_key`, labels, `start_policy` (everyone | builders), `is_template`, `legacy_ref`; `department_id = 0` outside a department; new table `process_groups` (custom keys `u_...`). Additive only; live is MariaDB 10.1 (no JSON, non-strict).
- **One engine** `App\Domain\Process\Engine\ProcessRunEngine` (one transaction per action, run row locked, after-commit `RunWork` side effects each fail-open). Notice and task side effects go through `RunWork`.
- **Tasks:** `LinkedTaskService` handles `process_step` links (not in `config/task_link_sources.php`); the hook is keyed on `run_steps.task_id`, works with `TASK_LINKS_ENABLED` off (the chip needs it on); school year is always the organisation's own (`TenantSyear`), never the calendar year; one task per human step, raised only when the step is reached (owner answer 1); the run's starter is the giver.
- **API** `/api/platform/process-builder` (`routes/process.php`, required at the end of `routes/platform.php`): definitions gated one right per verb (`ProcessScopeAuthority::gate`), runs token-only with authority decided inside (`ProcessScopeAuthority`, `ProcessVisibility`). Hidden menu row `/platform-services/add-process` ("Process builder", Administrators only by default; `2027_01_16_100300`).
- **Old doors:** the old Department routes are now rights-gated by `OldDoors` (Track D); old Add process (`ProcessController`) is frozen read-only (writes answer 422); its data moves with `php artisan process:migrate-legacy` (dry run default; `--apply`; `--rollback` guarded; `--database=live`; one transaction per organisation).
- **Front end** (g2gv0): `components/domain/process/{hub,workspace,run,...}`, `lib/process/**` (client, readers, pure logic, tests), three pages under `app/platform-services/add-process/` (hub, `[id]`, `runs/[runId]`), Department tab embed `components/domain/organization/department-management/{department-processes,process-tab}.tsx`, launcher/access flag (`process_builder`).
- **Boundaries:** Workflows & Schedules owns triggers and automation (requests drafted, **unsent**: `REQUEST-TO-WORKFLOWS-SESSION.md`, `REQUEST-TO-AUDIT-LOG-SESSION.md`); Audit Log's coverage floor catches mutating requests that wrote no event; Communication: nothing is sent.
- Decisions with their rejected options: `CONTRACT.md`, `_evidence/PLAN-APPROVED-2026-12-15.md` (M1-M15), `00-PROGRESS.md` §5.

## 4. Work completed today (this session only) and its evidence

| Area | Result | Evidence |
|---|---|---|
| Analysis | Both systems read in source and measured on dev and live (SELECT only); findings PB-01..PB-42; plan and contract | `00-PROGRESS.md` §4, `_evidence/db/`, `_evidence/explorer-reports-2026-12-15/` |
| Dev database | 4 additive migrations applied on **dev** (`2027_01_16_100000`, `100100`, `100200`, `100300`), undo rehearsed, schema dumps before/after; DB-CHANGELOG row **124** (working copy; **live not yet**) | `_evidence/db/dev-after-migrations-check-20261215.txt`, `undo-rehearsal-dev-20261215.txt`, `ProcessBuilderMigrationsTest` |
| Track A (engine) | extraction, AND-join, reconcile, task sync both ways, 3 states of the switch | `_evidence/agent-reports/track-A-report-2026-12-15.md`; my mutants `_evidence/mutation/` |
| Track B (API, rights, catalogue, import, legacy) | 27 routes, gates exactly as CONTRACT §5; two-tenant probes; legacy migrator | track-B report; 20 + more lead mutants |
| Track C (screens) + E (first-time polish) | hub, workspace (Steps/Map/Runs/History), run page, create sheet, import dialog, publish dialog | track-C/E reports; `lib/process` tests |
| Track D (old doors) | old Department routes rights-gated, shape unchanged | track-D report |
| Lead fixes in the browser phase | PB-34 launcher tile, PB-38 event facts, PB-39 rollback guard, PB-40 "Line N" twice, PB-41 focus return | `00-PROGRESS.md` §12 |
| Real stack end-to-end (independent, `pb_e2e_api.py`) | **OFF 100/100, ON 101/101** (17:55-17:59), on the tree BEFORE the review fixes below | `_evidence/e2e/pb-e2e-api-links{OFF,ON}-final-20261215.*` |
| Real browser | pass 1 screens (1440/390), pass 2 journeys, pass 2b assignee (9/9 links ON), pass 2c Department tab, pass 3 keyboard 26/27 and axe (no serious/critical) | `_evidence/browser/` (screenshots in `D:/dev/pb-browser-2026-12-15/`, outside the repo) |
| Design audit (Track F) | 25 findings (0 blocker, 12 major, 13 minor); written by me from its hand-back | `_evidence/design/FINDINGS-2026-12-15.md` + 3 skill files |
| Cold review | requirement audit, 10 unsupported claims, dangers, five owner checks (section 7) | triage in section 7 |
| **Review fixes, back end (after 17:59, verified by tests, NOT yet by E2E/browser/mutants)** | (1) **import-create fixed**: the screen sends `from:{kind:'import', spec:"<text>"}`; the server read only `source_text` or an array; `ProcessStore::fromImport` now accepts the string `spec`; test `ImportTest::test_a_process_is_made_from_a_pasted_list_sent_the_way_the_screen_sends_it`; (2) **Notify is real**: an in-app notice (type `process_notice`, no task) to the person the step names, history event carries `told`; a person who left gets nothing and `process.step.attention` says why; Publish requires a person for Notify (`no_one_told`; a role is refused); (3) **"ask for a short note"** refused by the server with 422 when empty (`asksForNote`); (4) **numbering**: `ProcessGraph::numberedSteps()` (every step between Start and End) is what the task says ("step 4 of 4"), as the run page; (5) finishing a step's task in My Tasks for somebody else writes `for` (the person it was for) into the completed event; (6) the migrator now **reads back** every row it wrote and compares field by field (inside the transaction; any difference rolls the organisation back), and names an insert that was skipped; (7) the server's first-person import messages reworded ("No steps found...", "This line is read as a title..."); (8) the independent oracle's generator names a person for Notify steps and its fixtures were regenerated (same graphs, same verdicts) | `tests/Feature/ProcessBuilder/ReviewFixesTest.php` (new), `GraphValidatorTest`, `ImportTest`, `CharacterizationFixedOnPurposeTest` (+2), `LegacyMigrationTest` (+3, **not yet run**, see section 5), edits to 5 other tests listed in `00-PROGRESS.md` |
| **Whole back-end set after fixes (1)-(5),(7),(8)** | `tests/Feature/ProcessBuilder` + `tests/Unit/Process`: **OK, 483 tests, 10,674 assertions** (18:32); oracle on the full regenerated 5,200 graphs: agrees (2 tests, 30 assertions) | run output this session (`review_fixes_run2`, scratchpad, gone tomorrow: re-run it) |

Not credited to this session: Field Settings, Audit Log, Workflows, Communication, Multi-institute, Support Projects / Gantt, Talent onboarding, CRM, Roles & Permissions work visible in `git status`.

## 5. In progress at the stop

1. **Track G (front-end design fixes), agent `ad019241fe5be21c2`, brief `briefs/G-design-fixes.md`**: F-01..F-12, F-17, F-22 and cheap ones, plus Notify (no role offered, hint `Someone is told in the app`, `nobody to tell` problem), the Approval hint, a role-step hint, and showing the server's note sentence. It was asked to stop at a consistent point and report. **Its hand-back is recorded in section 13: code in place for most findings, no test updated or written, the front-end suite is red.**
2. **`LegacyMigrationTest` with the 3 new read-back tests**: written, **not yet run** (the shared PHPUnit lock was busy with other sessions' runs, and I stopped the queued run at the safe stop). The read-back code itself DID run: it sits inside every `apply()`, and the 24 older tests of that file passed with it in place at ~18:33 (24 tests, 208 assertions), so it finds no false difference on the normal data; only its three new tests (a value the server cut, an insert the server skipped, the counts in the report) are unproven. First thing tomorrow: `bash _evidence/scripts/pu.sh tests/Feature/ProcessBuilder/LegacyMigrationTest.php`.
3. **Mutation proofs for today's fixes**: not yet written. Planned mutants (script `_evidence/mutation/mutate_review_fixes.py`, same harness as `mutate_track_b.py`, one lock hold): drop the string-`spec` branch; drop `($auto && ! $notice)`; drop the refused-person attention; drop the `asksForNote` guard; use `humanSteps()` for numbering; drop the `for` fact; drop the Notify validator rule; make `readBack` return no differences; drop the ignored-insert check; plus Track G's own fixes.

**Track G at the stop:** section 13.

## 6. Not started

- Legacy rehearsal on dev (seed live's 3 + 8 processes and 5 tasks into sentinel organisation 99401, dry run, apply, apply again = 0 new, `process-runs:scan-due`, rollback, apply again; counts-only summary with `_evidence/db/summarise_parity.py`).
- **All live (db3) steps**: `live_probe_migrations.php --confirm-live` (the only live run so far was the dry run), the four migrations one at a time with `--database=live --path`, SHOW CREATE diff against dev, DB-CHANGELOG "applied on live", then `process:migrate-legacy --database=live --tenant=6` dry run, review, apply, apply again, before-image comparison.
- Re-run of the browser journeys with all checks green, plus journeys never driven on screen: import-create, decision / parallel / wait / notify steps, restore, archive / delete, reassign / cancel, the module tab (`?module=hrms`), a non-admin author, an employee starting a run.
- Extending `pb_e2e_api.py` with import-create, Notify notice, note refusal, numbering; re-run OFF and ON.
- Flip `packages/platform-services-core/src/registry.ts` `status: 'in-progress'` → `'live'` (one hunk, last).
- Finalising `COMPLETION-REPORT.md` (placeholders `[[...]]`), the three Gujarati documents (remove DRAFT, fix the unsupported claims in section 7, add decisions D20-D23), `grep -rn "\[\[" docs/platform-services/process-builder` must be empty.
- Follow-up message to the cold reviewer (`aa933ed00f601f88b`) to re-check the finished documents.
- Clean-up and commit (section 9).

## 7. Bugs, gaps and their state (findings of the cold review and the design audit)

PB-01..PB-42 are in `00-PROGRESS.md` §4. New since then:

| Id | Finding | State at the stop |
|---|---|---|
| CR-1 | Import-create broken (screen `spec` string vs server) | **fixed in the server, tested**; needs E2E step + browser step |
| CR-2 | Notify step dead ("Someone is told", nobody was) | **fixed in the engine and validator, tested**; the drawer wording and the "no role" rule are Track G's |
| CR-3 | "Ask for a short note" only enforced by the dialog | **server refusal added, tested**; Track G shows the sentence |
| CR-4 | Task says "step 3 of 3", run says 4 (F-09) | **fixed, tested** |
| CR-5 | D6: finishing in My Tasks asks no reason | **partly**: history now says who it was for; the rule must be stated exactly in D6 (run page: reason required; My Tasks: Task Management's own rules, no reason) |
| CR-6 | "Anyone with a role" steps raise no task and no notice; a holder with no right cannot open the run | **open, owner decision D22**; drawer hint by Track G |
| CR-7 | No screen calls `/startable`; "any member may start" (D3) has no screen | **open, owner decision D21** |
| CR-8 | The migrator took "already there" from `insertOrIgnore` and parity from the plan | **fixed (read-back; it ran inside the 24 existing apply tests, green); its 3 own tests are written, not yet run** |
| CR-9 | Unsupported claims in the documents: "four migrations rehearsed on zz_probe_ tables on live" (only a dry run happened); "65 own mutants" (the launcher's 3 have no result file); "5 times not caught first time"; "39 problems" (register runs to PB-42); D6 and D13 wording ("no name, e-mail or phone in history": only `@` words and digit runs are scrubbed, typed free text can still carry them); "school year never the calendar year" (the old `DepartmentProcessController::publishTasks` still passes none); "task untouched since 5 Oct" and "org 16's 4 tasks ownerless" (the before-image holds run-step stamps and idempotency keys only); vacuous `/Process/` assertion in `pb_pass_2b_assignee.cjs`; counts that predate late edits | **open: correct in the reports tomorrow** |
| CR-10 | `DepartmentProcessController::publishTasks` (l.154-246, `routes/api.php:2080`) still raises every task at once, outside the engine | open, listed; decide with the owner whether to retire the route |
| CR-11 | `02-DECISIONS` header "each decision has example and recommendation" is false for D12, D13, D15, D16, D19; D19 contradicts its last bullet; M16 (the drag-and-draw canvas was removed, Map is read-only) was never put to the owner; M15 "organisation time zone" has no code; M8 "Save as template" has API only | open (docs) / decisions D20 (map) listed |
| CR-12 | Group management UI: only create exists; rename, delete, module-categorise are API-only | open, listed |
| CR-13 | Fail-open drift: a hook fault leaves the task COMPLETED and the step open; only `process-runs:scan-due` repairs it and live may have no clock (D15) | known, documented |
| CR-14 | `process-runs:scan-due` applies its repairs by default to all organisations every 15 minutes (can complete real tasks or put a task back on its step's person) | by design; documented in the runbook; check before enabling on live |
| CR-15 | Deploy order: code before the migrations gives 500s on the process screens (no `hasColumn` guard in the library); a migration's `up()` returns silently (and is recorded) if its table is absent | runbook: migrations first, then code |
| CR-16 | `ScopeCatalog::enabledMenuIds` finds the Administrator profile by `role_key='administrator' OR name='Admin'` (mirrors `ModuleEnablementController`); 30 of 42 live profiles have a NULL `role_key` | inferred risk (an organisation whose admin profile is named differently gets an empty module list); verify on live tenant 6 before the data move |
| F-01..F-25 | design audit | `_evidence/design/FINDINGS-2026-12-15.md` (each `Status:` is still `open` in that file; Track G's code is in place and UNPROVEN for F-01..F-06, F-08, F-10, F-11, F-17, F-18, F-21; PARTLY F-07, F-12, F-14, F-15, F-16, F-20, F-22, F-23, F-24; untouched F-13, F-19, F-25). F-09 is fixed by CR-4 in the back end. F-25 (shell band) and F-13/F-19 are listed for other owners |
| Known earlier | PB-29 (department merge/delete ignore processes: owner decision D18), PB-33 (source panel extras), PB-42 (no skip link in the shell) | listed |

## 8. Decisions

**Approved by the owner:** the three answers (section 2), the plan, "deeper not bigger".

**Decided by me, reversible (in `CONTRACT.md`, `00-PROGRESS.md` §5, `02-DECISIONS-GUJARATI.md`):** one model (M1), no ALTER of existing columns (M2), one engine (M3), Task Management is where "done" lives (M4), step-by-step assignment (M5, the owner's answer), dynamic module picker from `tblmenumaster_g2g` (M6), custom groups (M7), templates as data (M8), the pasted list is an Import, never the authoring surface (M9), one right per verb + the hidden menu row (M10), boundaries (M11), old addresses keep working (M12), engine completeness (M13), who does a step (M14), guardrails (M15). D1-D19 in the Gujarati decisions file.

**Pending owner decisions (to put in simple Gujarati with an example and a recommendation in `02-DECISIONS-GUJARATI.md` tomorrow, then ask him):**
- D7: restamp the 5 tenant-6 tasks' school year (2026 → 2025)? Recommendation: yes, as a separate reversible command; NOT done.
- D8: tenant 16's 4 orphan tasks (4560-4563): close them? NOT touched.
- D14: when to switch `TASK_LINKS_ENABLED` on (chip on tasks).
- D15: does cron run on live? Until the heartbeat advances, say nothing about the clock on live.
- D16: send the two REQUEST files to the Workflows and Audit Log sessions?
- D18: department merge / delete and processes (PB-29).
- **D20 (new): the hand-drawn canvas was removed; the Map is read-only and the step list is the only editor.** Recommendation: keep.
- **D21 (new): an employee-facing "Start a process" screen** (the API `/startable` exists, no screen uses it). Recommendation: a small list in My Tasks or the launcher; needs the owner's choice of place.
- **D22 (new): role steps.** Today nobody is told when a step waits for "anyone with a role"; only people who can open the Process builder see it waiting. Recommendation: notify each holder (bounded) and let a holder open that run.
- **D23 (new): Notify now needs a named person** (templates with a Notify step start with "nobody to tell" until the author names one). Recommendation: keep.
- Whether to retire the old `publishTasks` route (CR-10).

## 9. Git, worktrees, commits

| Repo | Branch | HEAD | Worktrees | Staged | Commits today by this session |
|---|---|---|---|---|---|
| hp_erp `C:\Users\MILAN\Downloads\hp_erp` | `Milan-2` | `c83e7a39` at the final check (the Field Settings session committed its own work at 18:45-18:49; it was `461802e5` at 18:40) | 1 (no extra) | none | **none** |
| g2gv0 `C:\Users\MILAN\Downloads\g2gv0` | `milan1` | `74a14ae7` at the final check (a Field Settings commit at 18:45; it was `6e5a318d` at 18:40) | 1 | none | **none** |

**Everything of this session is uncommitted and unpushed; nothing is deployed.** Why not committed tonight: Track G's front-end edits were still in flight and are mixed into the same files as my verified front-end work; the back-end read-back patch and its tests are unproven; a `Milan-2` / `milan1` commit can be pushed by the owner's VS Code Sync; and the commit set has to be assembled once, from a manifest, with the shared-file hunks. To preserve the work meanwhile: the exact file lists are in `_evidence/MANIFEST-2026-12-15-end-of-day.txt`, a copy of those files plus the shared-file hunks as patches is outside both repositories in `D:\dev\pb-backup-2026-12-15\`.

**How to commit (tomorrow, when verified):** `python -I _evidence/scripts/commit_private.py <repo> <branch> <message file> <paths file> [--blob PATH=BLOB] [--plan]` (a private index; nothing another session staged can ride along; compare-and-swap on the branch tip). Rules: explicit paths only; **`docs/` in lower case** (the Windows tree shows `Docs/`, the index tracks `docs/`: a capital-D path would add a second case variant); the DB-CHANGELOG is committed as a blob = HEAD's file + only my row 124 (re-check the number: another session may have taken it; the working copy also holds that session's rows 111 and 111b); `registry.ts` only my Process builder hunk (other sessions edit it too); never `next-env.d.ts`; commit message ends with `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`; **never push**. Before committing: `grep -rn MUTANT app routes config tests database` must be empty, `git diff --cached --name-only` checked, secrets scan of `_evidence`.

Other facts: a stash `stash@{0}: On main: leftover from interrupted main pull` exists in hp_erp (not mine, do not touch). `routes/api.php` is CRLF.

## 10. Database, migration and deployment status

| Item | State |
|---|---|
| Dev DB (MariaDB 10.11 strict, `202.47.117.220`) | 4 migrations applied (row 124); sentinel organisations **99401 / 99402** with persons 810-818 and departments 2336-2338, and E2E-created processes, runs, tasks and groups (`u_pb_e2e_*`) are still there (cleanup NOT run: the next browser passes need them; `_evidence/e2e/sentinel_cleanup.php`) |
| Live DB `live` (db3, MariaDB 10.1.48 non-strict, `128.199.17.97`) | **untouched**: read-only SELECTs (measurements, the `migrations` table, the tenant-6 before-image written outside the repo), and `live_probe_migrations.php` ran as a **dry run** only (nothing created). `--confirm-live` has NOT been run. Live lacks the four migrations; live has no `process_groups`, no scope columns. |
| Tenant 6 on live | 3 old Add-process processes, 8 Department processes (1 soft-deleted), 5 published versions, 1 running run, 5 process-raised tasks (school year stamped 2026 while the organisation runs 2025: D7) |
| Deployment | none. The owner deploys; migrations first, then code. `TASK_LINKS_ENABLED` is off on dev and live. |
| DB-RULES | `Docs/agentic-crm/DB-RULES.md` binds every database change: additive only, one migration file at a time with `--path`, `zz_probe_` rehearsal on live, data changes in separate dry-run-first commands, one DB-CHANGELOG row per change, never edit a migration that ran on any host. |

## 11. Environment facts for a fresh session

- **Servers of this session (stopped at the safe stop, restart tomorrow):** back end `php artisan serve --host=127.0.0.1 --port=8050` (linked tasks OFF) and `--port=8051` with `TASK_LINKS_ENABLED=true` (ON); front end `node node_modules/next/dist/bin/next dev -p 3050` in g2gv0. Other sessions use 8010/3010, 8060/3060, 8070, 8072, 8000/3000, 8020/3020, 8040 and sentinels 99001/2, 99201/2, 99301/2, 99351/2, 99501-99504: do not touch them.
- **Sentinels and tokens:** `_evidence/e2e/sentinel_seed.php <session file outside the repo>` makes 3-hour Sanctum tokens (never printed, never in the repo); `sentinel_cleanup.php` removes exactly the 99401/99402 rows.
- **Browser:** Playwright (`playwright-core`, managed Chromium on D:), `localhost` not `127.0.0.1`, token in two `localStorage` keys + a cookie (memory `g2gv0-browser-test-auth`); screenshots go to `D:/dev/pb-browser-2026-12-15/` (outside the repo); scripts `_evidence/browser/pb_pass_*.cjs`.
- **Tests:** PHPUnit only through the shared lock (`_evidence/scripts/pu.sh`; filter without slashes); front end `node --import tsx --test "lib/process/**/*.test.ts" "lib/process/**/*.test.tsx"`, eslint `node node_modules/eslint/bin/eslint.js <paths>` (never `npx eslint`), `node node_modules/typescript/bin/tsc --noEmit` (13 foreign errors, none ours). `npm test` does not glob `components/`, so tests live under `lib/process`.
- Helper scripts: `_evidence/scripts/` (README there).
- Windows quirks that cost time today: a Python heredoc collapses `\\` (build backslashes with `chr(92)` or write the script with the Write tool); `git status` shows `Docs/` for new folders; Next dev rewrites `next-env.d.ts` (never commit it).

## 12. Remaining tasks, in dependency order (resume here)

1. `git status` in both repos; `git log --since="2026-12-15"` for other sessions' changes in my shared files (`routes/api.php`, `routes/platform.php`, `LinkedTaskService.php`, `TaskPublisher.php`, `registry.ts`, DB-CHANGELOG); read each other session's newest `00-PROGRESS.md` / handover if my files are touched.
2. Read Track G's hand-back (section 13) and follow its "how tomorrow starts on the front end" list: the front-end suite is RED, so first run `verify_FE.sh`, read the red list, review every front-end hunk against the brief and the findings, finish the PARTLY items (F-07 pages, hub edit), update the old assertions that were changed on purpose, write the new tests, then mutate its fixes myself (one sweep at a time) and update each finding's `Status:` in `_evidence/design/FINDINGS-2026-12-15.md`. Also make the server's `Wording.php` say "The person who starts the process" like the screens.
3. Back end: run `LegacyMigrationTest` (new read-back tests), then the whole set (`verify_all.sh`); write and run `mutate_review_fixes.py` (section 5.3) until every mutant is caught.
4. Restart the stack (8050, 8051, 3050), re-seed sentinels, **extend `pb_e2e_api.py`** (import-create from the screen's body, Notify notice, note refusal, numbering) and run OFF and ON: expect all green.
5. Re-run the browser passes with every check green, plus the journeys never driven (section 6); fix the vacuous `/Process/` assertion; re-run the design skills (Unslop polish, impeccable Operate, web-design-guidelines) on the re-captured screens; keep a note of anything still open.
6. Dev rehearsal of the data move (section 6) with counts-only summaries.
7. Live, last, in this order, each step with its evidence and DB-CHANGELOG line: before-image, `live_probe_migrations.php --confirm-live`, the four migrations one at a time, schema diff, `process:migrate-legacy --database=live --tenant=6` dry run → review → apply → apply again (0 new) → before-image comparison. Do NOT restamp the 5 tasks (D7) or touch tenant 16's orphans (D8) without the owner's yes. Verify CR-16 on tenant 6 first.
8. Documents: fix CR-9 and CR-11, add D20-D23 to `02-DECISIONS-GUJARATI.md` (simple Gujarati, example, recommendation), finish `COMPLETION-REPORT.md` (no `[[`), the Gujarati report and guide (every step run on a real screen; the capture says "Comparing with the last version", the guide says "This will be the first version": check; verify the Roles path text), update `00-PROGRESS.md`; message the cold reviewer to re-check.
9. Flip the registry status; clean up (sentinels, `legacy_rehearsal_seed.php --remove` after a rollback, servers, `next-env.d.ts`); MUTANT grep; secrets scan.
10. Commit by explicit path through the private index (section 9); never push; write the final report and the Gujarati summary for the owner with URLs and steps.

## 13. Track G at the stop

Agent `ad019241fe5be21c2` (brief `briefs/G-design-fixes.md`), finished at ~18:50 after 240 tool calls. **Everything in this section is agent-read: I have not re-run or read any of it yet.**

**Critical for tomorrow: the g2gv0 `lib/process` test suite is RED in the working tree right now.** Track G changed code and wording without updating the tests (the last verified green state was 391 `lib/process` tests + 189 `lib/platform` tests at ~17:40, before Track G; there is no copy of that exact state except the backup in `D:\dev\pb-backup-2026-12-15\`, taken at the stop, i.e. already after Track G).

- **State:** nothing is half-written. The edit that was in flight when it was told to stop (hub toolbar above the places, pass `showWhere`, `NoAccess` + `useNotice` in the hub, drop the repeated sentence in `empty-hub.tsx`) never ran, so `hub/process-hub.tsx`, `hub/empty-hub.tsx`, the three pages under `app/platform-services/add-process/` and `process-tab.tsx` are untouched. `process-table.tsx` already accepts `showWhere` (default true), so the old hub still compiles.
- **Tests and mutants:** no new test was written, no mutant run. Only two test-side lines changed (`screen-kit.ts` and `client.test.ts`: `severity: 'problem'`).
- **What the agent reported running:** eslint on `components/domain/process`, `lib/process`, `app/platform-services/add-process`: exit 0, silent. `tsc`: 13 errors, all the foreign baseline, none in our files. Pure test files (steps, validate, labels, run-state, diff, rail, map-layout, client, catalog, format, hub-query, launcher-tile): 216 run, 203 pass, **13 red**, all asserting the OLD wording or rules the brief changes on purpose (diff x5, map-layout x2, steps x1 because the step label is now `Step 2: "Title"`, validate x2 because the message is now `"Title": nobody to do it` and Notify needs somebody, run-state x2 because Open task shows only on the holder's own current step, labels x1 for the starter phrase). Screen test files: it stopped the full run (a failing bare `assert.ok` makes the 900-line files take minutes); partial **33 red** (run-screen 10, controls 5, hub 2, workspace 2+ unfinished, map-screen 1; create-sheet not reached), caused by removed or renamed controls (Done -> Save step, "A copy of one", the rail in the hub table, the Open-task link, titles and chips, the old problem sentence, the `lineParts` header helper). No real TypeError or logic error seen.
- **Per finding (code in place, read in source, unproven):** DONE in code: F-01 (drawer "Save step" = the page's save, error shown in the drawer, `useUnsavedGuard`, Badge, confirm on Start / Copy / Delete / the in-body back link; the shell's own back link and the department tab's button are not guarded), F-02, F-03, F-04 (messages, folding, card, drawer, `shortTitle`), F-05, F-06, F-08, F-10, F-11, F-17, F-18, F-21, and items A (Notify: no role offered, hint, `nobody to tell`), B (Approval hint, role hint), C (server note sentence shown). PARTLY: F-07 (run view and workspace take `onTitle`, the run view drops its own link and heading, the run title is the subject first; the three PAGES are not changed: title, eyebrow, icon, one back link, the may-open check), F-12 (severity carried, the dialog counts problems only, notes in an info notice), F-14 (table text, sr-only "Upcoming"), F-15 (place line, row click; toolbar-first not done), F-16 (`showWhere` exists, the hub does not pass it; locked place is text), F-20 (`NoAccess` in workspace and run, not in hub / empty-hub), F-22 (`useNotice`: 6 s, next-edit clear, held while re-read; in workspace and run view, not the hub), F-23, F-24. NOT TOUCHED: F-09 (fixed in the back end), F-13, F-19, F-25 (listed).
- **Files changed (g2gv0).** Created: `components/domain/process/use-notice.ts`, `no-access.tsx`. `lib/process`: steps.ts, rail.ts, validate.ts, labels.ts, types.ts, read.ts, errors.ts, run-state.ts, map-layout.ts, screen-kit.ts, client.test.ts. `components/domain/process`: chips.tsx, action-dialog.tsx, run/run-dialogs.tsx, run/process-run-view.tsx, workspace/{process-workspace, use-editor, step-drawer, steps-tab, step-row, add-step-menu, problems-panel, runs-tab, start-run-dialog, assignee-editor, process-map, map-tab}, hub/{import-dialog, new-process-sheet, where-field, process-table}.
- **A back-end request from it (mine to do):** the server's `Wording.php` still says "The person who started it" while the front end now says "The person who starts the process": make both say the same.
- **Its own advice for tomorrow:** do the page files (F-07), the hub edit (F-15, F-16, F-20, F-22), update about 50 old assertions to the new wording (each after checking the change was deliberate), write the tests, run six mutants, and use `says()` instead of a bare `assert.ok` so a red test fails fast.
- **How tomorrow starts on the front end:** (1) run `verify_FE.sh` and read the red list; (2) read `git diff` / the new files of the g2gv0 process folders against the brief and the findings file; (3) finish the PARTLY items; (4) update the old assertions; (5) write the new tests; (6) mutate (one sweep, six or more mutants of its fixes); (7) update `Status:` in `_evidence/design/FINDINGS-2026-12-15.md`; (8) capture the screens again and run the design skills.

## 14. Working style (keep it; the owner asked for exactly this)

- **Investigate:** read the real thing first. Both databases (`SHOW COLUMNS`, `COUNT(*)`, real rows, the tasks they raised, the menu and rights rows) with SELECT-only scripts; the running product as a real user in a real browser; the source and its tests; a migration is not a schema. Tag every claim verified / read in source / inferred / unverified. A sub-agent's report is unverified until I re-run its tests, read its core code, mutate it myself and spot-check two claims.
- **Research:** primary sources, saved with URL and date under `_evidence/web-reports/` (OMG BPMN 2.0.2, Pega case life cycle, ServiceNow Flow Designer vs Playbooks, Process Street templates and runs, WCAG 2.2 incl. 2.5.7 dragging alternative); design skills researched and chosen (below).
- **Find bugs and gaps:** register each as PB-nn with a tag; test from the user's side (a first-time person at 1440 and 390 px, keyboard only, axe); independent proofs (a networkx oracle for the validator, a separate real-stack end-to-end with SELECT assertions, two-tenant probes, my own mutation proofs, a cold reviewer, a design audit).
- **Decide:** write the decision with its rejected options; what is mine to decide I decide and say so; a real business decision goes to the owner in **simple Gujarati**: what it is, a practical example, my recommendation, and what happens if he chooses otherwise (`02-DECISIONS-GUJARATI.md`).
- **Build:** no temporary fixes, no hard-coded lists that belong in data, no mock functionality, no second task system, no duplicate screens (extend the existing screen), additive database changes only, old addresses keep working, old data preserved and proven preserved. One contract written down for agents; disjoint files; at most 3 big agents; agents never commit, never start agents, never use worktrees; I review every hunk.
- **Test:** targeted and efficient: the lock for PHPUnit, one sweep at a time for mutation, the real stack and the real browser for the business flows, SELECTs after every flow, contract checks of front-end readers over REAL payloads (mock payloads are not contracts), tests shown able to fail.
- **Document:** the progress document is updated after every step with a safe-stop note; evidence under `_evidence/`; the final report lists what was NOT tested; end every message to the owner with a one-line status and a rough percent.
- **Coordinate:** `git status` before every edit and every commit; explicit paths; shared files by single hunks; never touch another session's files, ports, sentinels or processes; requests to other sessions are written as files and sent only with the owner's yes.

### Design and development rules (mandatory; from the owner)

- Real people use the screens; they cannot see the back end, the database, the APIs or the business logic. **The visual design must teach what to do**: easy to understand, intuitive, professional, suitable for everyday use. No long explanatory paragraphs to make up for confusing design; no AI-demo look.
- GTG design language only: tokens, no new colours or typography, sentence case, `components/ui/*`, `components/shell/*` never edited. WCAG 2.2 AA (a click alternative to every drag; visible focus; targets; axe).
- **Skills researched and chosen:** **Unslop** (heydamir/unslop, CC BY 4.0) in polish mode bound to the GTG tokens; **impeccable** (installed v4.13.1) in Operate mode; **web-design-guidelines** (Vercel Web Interface Guidelines); axe-core and a keyboard-only pass. Considered and not used: Taste Skill (commercial licence), UI/UX Pro Max (generates its own palettes), frontend-design (pushes bold aesthetics). Sources and reasons: `_evidence/web-reports/01-sources-and-design-skills.md`. They are applied to the RENDERED screens, with before/after screenshots. Today's audit (Track F) ran them single-context without the `detect` scan and without a browser (condensed in `_evidence/design/*`): run them properly again after Track G.
- Production-grade standards: the real business process must work through the screen, the API and the database; vocabulary list (no "procedure", "convert", "canvas", "node", "workflow" in the UI).

## 15. Dependencies, conflicts and risks

- **Other sessions in the same trees:** Field Settings (edits `registry.ts` after me; ports 8060/3060; sentinels 99501-99504; its handover `docs/platform-services/field-settings/HANDOVER-field-settings-2026-12-15.md`), Support Projects / Gantt (edits `app/Services/TaskManagement/*`, `app/Http/Controllers/Api/TaskManagement/*`, `services/task/index.ts`; not mine), Workflows & Schedules and Audit Log (committed; frozen to me: `EventCatalogue`, `ReactEvents`, `AuditLogProjector`, `RequirePlatformRight`), Communication, Roles & Permissions (`EnforceMenuRights` is in shadow mode; my hidden menu row shows in the matrix), Multi-institute (db3 gets new organisations mid-work: re-measure before quoting a count), Talent onboarding, CRM. Read each one's newest progress file before touching a shared file.
- **Risks:** the shared PHPUnit lock (20-minute stale rule; never stop a process that holds it, do a mutation sweep inside one hold); MUTANT markers left in the tree; `Milan-2` being pushed by VS Code Sync (commit only verified work); live MariaDB 10.1 (no JSON, prefix indexes, no FKs); tenant 6's school year; live cron unknown; a hook fault leaving drift (CR-13); `TASK_LINKS_ENABLED` off by default.
- **Blockers:** none hard. Needs from the owner: decisions in section 8, and his yes before anything is sent to another session or run on live beyond the plan above.
