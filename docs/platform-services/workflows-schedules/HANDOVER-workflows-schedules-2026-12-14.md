# HANDOVER: Platform Services > Workflows and Schedules, end of day 14 December 2026

**Written at the safe stop, between about 18:40 and 18:55 IST, by the session `hp-erp-f3` (a Claude Code session in `C:\Users\MILAN\Downloads\hp_erp`, branch `Milan-2`).** Everything below was checked against the real files, git, the databases or raw test output on 14 Dec 2026, not recalled from conversation. Where something could not be checked it is marked **UNVERIFIED**. Where a claim comes from a sub-agent and the lead did not re-run it, it is marked **agent-reported**.

If you are a new session: read this file top to bottom, then `00-PROGRESS.md` (the living log: requirements table, the findings register (29 findings, ids WS-001 to WS-079 with gaps), decisions D1 to D16, test log), then `CONTRACT.md` (the architecture). Do not rely on any conversation history.

---

## 0. Where everything is

| What | Path |
|---|---|
| This handover | `hp_erp/Docs/platform-services/workflows-schedules/HANDOVER-workflows-schedules-2026-12-14.md` |
| Living progress log | `.../workflows-schedules/00-PROGRESS.md` |
| Architecture contract | `.../workflows-schedules/CONTRACT.md` |
| The owner's task, verbatim | `.../workflows-schedules/_original/TASK-AS-PASTED.md` |
| Approved plan (outside the repo) | `C:\Users\MILAN\.claude\plans\pasted-content-id-0bbd-i-want-enchanted-lagoon.md` |
| Briefs for the three agent tracks and their rules | `.../workflows-schedules/briefs/{AGENT-RULES,T1-time-calculator,T2a-front-end-screens,T2b-front-end-builder,T3-existing-controllers}.md` |
| Agent final reports (saved copies, agent output) | `.../workflows-schedules/_evidence/agent-reports/{T2a,T2b,T3}-final-report-2026-12-14.md` |
| Gujarati: decisions (done), report (section 1 only), live-clock runbook (done), user guide (**not started**) | `.../02-DECISIONS-GUJARATI.md`, `.../01-REPORT-GUJARATI.md`, `.../04-LIVE-CLOCK-RUNBOOK.md`; `03-USER-GUIDE-GUJARATI.md` does not exist yet |
| Evidence | `.../workflows-schedules/_evidence/{db,e2e,mutation,oracle,t3,dev-measure,explorer-reports-2026-12-14,web-reports,agent-reports}/` |
| Database rules and changelog | `hp_erp/Docs/agentic-crm/DB-RULES.md`, `hp_erp/docs/agentic-crm/DB-CHANGELOG.md` (rows 112 and 116 are mine; the tracked folder is spelled lower-case `docs/`) |
| Copy-paste resume prompt for 15 Dec 2026 | `.../workflows-schedules/RESUME-PROMPT-2026-12-15.md` |
| The day's two CRM task entries | `.../workflows-schedules/CRM-TASKS-2026-12-14.md` |
| Raw outputs of the last test runs of the day (PHPUnit, front-end tests, tsc, eslint, dead-controls) and the backup script | `.../workflows-schedules/_evidence/safe-stop-2026-12-14/` |
| Backup of the uncommitted files (outside both repositories) | `D:\dev\wf-safe-stop-2026-12-14\` (section 11.4) |
| Full conversation transcript | `C:\Users\MILAN\.claude\projects\c--Users-MILAN-Downloads-hp-erp\60f32e57-53eb-46c1-bda1-4f061667104b.jsonl` |
| Memory entry | `C:\Users\MILAN\.claude\projects\c--Users-MILAN-Downloads-hp-erp\memory\g2g-workflows-schedules-build.md` |

Repositories: **hp_erp** (back end) `C:\Users\MILAN\Downloads\hp_erp`, branch `Milan-2`. **g2gv0** (front end) `C:\Users\MILAN\Downloads\g2gv0`, branch `milan1`. Both are plain checkouts (`git worktree list` shows one worktree each; no extra worktrees).

---

## 1. Safe-stop status at the moment of writing

| Item | State |
|---|---|
| Servers I started | The PHP server on port 8010 was stopped (two processes, identified by their command line). Nothing of mine listens on 8010 or 3010. |
| Database migration or deployment in progress | **None.** No migration was running. Nothing was deployed. Nothing was pushed (both repos). |
| Sub-agents | **All three have stopped and delivered a final report** (saved in `_evidence/agent-reports/`): T3 (existing scheduler and approval fixes), T2a (screens), T2b (builder; state in section 6.4). T2b was asked to stop at 18:39 and delivered its report at about 18:50; its last file change was 18:44:38 and no front-end file changed after that. None is running. |
| PHPUnit lock folder `D:\g2g-wpa1-work\phpunit.lock` | At 18:23 it was **stale and empty**, left by my own backend agent when it killed its duplicate waiters (its last run had finished at 18:19:35, exit 0; for four minutes nobody could take the lock and no PHP was running). I removed that one empty folder; another session's waiter took the lock within seconds. Other sessions' waiters were not touched. |
| Throwaway test data on the **dev** database | **Still present** (see section 10.3). Not cleaned up, because the safe-stop instruction said not to make unnecessary database changes. Its login tokens expire three hours after they were made (about 21:10 IST on 14 Dec); the local file that held them (scratch folder, outside the repository) was deleted at the stop and my server is stopped, so nobody holds a usable token. Cleanup command is in section 19. |
| My uncommitted work | In the working trees, **not** committed on purpose (reasons and the exact list in section 11). A file backup was made (section 11.4). |
| Cannot be safely stopped / still running | Nothing of mine. Other sessions are active in both repos (see section 16). |

---

## 2. What the owner asked for (original objectives)

The owner's single task (saved verbatim in `_original/TASK-AS-PASTED.md`), with his 11 standing execution rules (plan first and keep a progress document updated after every step; do not assume; at most three parallel agents with a written contract and separate files; targeted tests; no shortcuts; continuous execution; a final report; do not mark anything done unless implemented and verified):

**"Platform Services > Workflows and Schedules: Complete Review, Redesign, and Implementation"** for the two nine-grid menus **Workflows** and **Schedules**. Thirteen sections:
1. Decide from evidence whether Schedules are part of Workflows, and explain it in **simple Gujarati** with real-life examples.
2. If they are related, redesign the **whole architecture** (front end, back end, database, APIs, engine, scheduler, jobs, events, permissions, integrations, history, error handling), not only merge screens.
3. Custom workflows and schedules in many scopes (personal, own profile, department, team, organisation, module, cross-module, role, tenant), with **server-enforced** authority.
4. **Centralised** (Platform Services) **and decentralised** (module screens: Capability Intelligence, LMS, HR, Performance) management on **one** engine.
5. Reusable across modules; a new module must not need a redesign.
6. Research the best Claude Code design skills, review and **actually use Unslop** (https://github.com/heydamir/unslop).
7. A clean front end for a non-technical person (progressive disclosure, no mock data, no dead buttons).
8. Execution that really works (triggers, times, time zones, retries without duplicates, tenant isolation, live background jobs), **independent of a browser being open**. Do not claim scheduling works if it needs a manual script each time.
9. Execution history and monitoring screens.
10. A numbered findings checklist with root cause, fix and proof.
11. Parallel-session safety (another session works on other Platform Services menus: check git status, do not touch or commit their files, avoid conflicting migrations, no force pushes, separate progress document).
12. Comprehensive end-to-end testing on the real front end, back end and database, with controlled test records.
13. A final report and a step-by-step **Gujarati user guide** (exact URLs, buttons, fields, example values, expected results); then **stop and wait for the owner's confirmation before any other Platform Services menu**.

Before building, the owner asked me to rewrite his task "deeper, not bigger" by answering four questions (what a top professional would do that he is not asking for; the rawest material to start from; the specific methods and tools; what other than me or him would show the result is right) and then to run the work from the rewritten prompt. That was done in plan mode; the plan file above holds the four answers and the 999-word prompt; the owner approved it.

---

## 3. Problems identified during the investigation (all measured, 14 Dec 2026)

Full register: `00-PROGRESS.md` section 5 (29 findings, ids WS-001 to WS-079 with gaps). The ones that shaped the design:
- **No clock was proven on any host.** The run ledger showed 0 runs in 24 h on both databases; on 9 Dec the live crontab had no `schedule:run` line (read in docs; the live server has not been re-read); this PC has no scheduled task (WS-001). No queue worker anywhere (8 stale jobs since 6 Oct) (WS-002). 40% of dev events and 31% of live events never reached a consumer (WS-003).
- **The old "Schedules" menu was the operator's list of 25 system jobs**, not something a person can create a schedule in. Only 2 of 25 can be retimed; a saved override for `readiness.recompute` (it exists on live) was read by nothing (WS-010, WS-011). "Run now" ignored holds and recorded manual runs under a different key (WS-012).
- **At least eight workflow-shaped structures and about eleven separate "is it due" implementations** (WS-016, WS-060); personal, team and department scopes existed nowhere.
- **Approval-chain defects** (WS-021 to WS-025): a view-only person could write another module's chain (WS-025); dead options accepted on save (WS-022, WS-023); an untranslatable step lets the record through ungated (WS-021).
- **Time-zone data on this PC's PHP is 2023.3** (Python 2026.6): a few zones fire an hour wrong (WS-070).
- Defects found in my own new code by its tests and fixed: WS-072 to WS-077 (a notice link could leave the product; a task title longer than its column; a missing-field crash; a weakened route gate undetected; an `id` parameter with no hint of what it picks).

---

## 4. The architecture that was chosen (decision made, not yet fully surfaced in screens)

**A schedule is one way a workflow starts**, so there is one object. An *automation* has immutable *versions*, is started **by hand, by an event, or by a schedule**, and its runs and steps are one ledger. Exactly-once is enforced by database UNIQUE keys (`UNIQUE(sub_institute_id, automation_id, dedupe_key)` on runs, `UNIQUE(run_id, step_key)` on steps), not by code. Scopes: personal, team, department, role, tenant (organisation), with the module as an attribute (`platform` means several). The clock is `php artisan automations:tick`, every minute, **foreground**, `withoutOverlapping`, needs **no queue worker**, and writes a heartbeat per host. Modules join with **one provider class** each. Full text: `CONTRACT.md`.

---

## 5. Work completed today (verified by me unless marked)

**5.1 Back end, committed on `Milan-2` (hp_erp, not pushed).** Domain `app/Domain/Automation/` (50 files: definition validator, provider registry, run engine with lease and reaper, schedule materialiser, event intake on the existing delivery ledger, scope authority and visibility, the pure time calculator), 16 API routes under `/api/platform/automations` (one right per verb, personal right as an alternative), the clock command and its entry in `routes/console.php`, `config/automation.php`, three module providers (HR, Competency, LMS) with the step `lms.enrol`, six templates. Five commits today (section 11.1).

**5.2 Database.** Six new empty tables on **dev AND live (db3)**, applied with the owner's safeguards (dry run, scratch-table probe of the exact DDL, tested undo on dev, one file with `--path=`, read-back); live matches dev field by field (0 differences). Section 10.

**5.3 The time calculator and its independent proof.** Two runs of an independent oracle (Python `dateutil.rrule` with `zoneinfo`) agreed with the PHP calculator with **0 disagreements**: T1's run 6,546 rules / 601,410 occurrences / 130,920 `next()` queries; my re-run with another seed and a different PHP default zone 2,646 rules / 229,991 occurrences / 52,920 queries / 30,000 `localToUtc`. Evidence: `_evidence/oracle/`.

**5.4 Mutation proof of the engine.** 58 deliberate breaks of safeguards, one at a time under the shared PHPUnit lock, each file restored byte for byte (SHA-256 and git): first run 54 caught, 1 caught by the whole suite, **3 survived and each exposed a missing test**; I wrote the tests; second run caught all three, so **58 of 58 caught**. Evidence: `_evidence/mutation/results-20261214-run1-all-58.txt`, `...-run2-the-three-survivors.txt`.

**5.5 Real-stack pass on the dev database** (real HTTP server on port 8010, real tokens, real MariaDB 10.11, the clock command as a separate process), sentinel organisations 99201 and 99202:
- `e2e_api.py build`: **46 of 46 checks pass** (gate matrix 401/403/200; organisation isolation 404s; who sees which workflow; a double click on Run now makes one run; a real `employee.hired` event becomes a run through the clock; tasks reach exactly the right people; pause/resume). Evidence `_evidence/e2e/e2e_results_build_20261214.json`.
- A once-only reminder fired on the real clock at its minute: run id 7, scheduled for 12:45:00 UTC, started 12:45:05, finished 12:45:06 (read from the database at the safe stop).
- **Kill mid-step** (`taskkill /F` after the side effect was written): the next clock beats' reaper found the dead run, it finished, claimed twice, and **the side effect exists exactly once**. 9 of 9 checks. `_evidence/e2e/e2e_crash_results.json`.
- **Eight clock processes started at once over 40 queued runs:** every run succeeded and was claimed exactly once (attempt 1, never reaped), 40 step rows, 160 notices = 40 x 4 people, no person told twice, no process died or deadlocked, the processes' claimed counts add up to 40 and were shared across processes. 8 of 8 checks. `_evidence/e2e/e2e_concurrency_results.json`.
- **Not run:** the `later` phase of `e2e_api.py` (it checks the reminder's notice reached the person, that a once-only schedule is marked finished, and archiving).

**5.6 Existing-code defects (T3 agent).** See section 6.2.

**5.7 Documents.** Contract; progress log; decisions in Gujarati (D1 to D16); report section 1 in Gujarati (are Schedules part of Workflows); the live-clock runbook; briefs; saved agent reports; evidence.

---

## 6. Work partially completed

### 6.1 Front-end screens (T2a, agent-reported; I re-ran part of it, see 13)
Built and **uncommitted** in g2gv0: the Workflows list, run history, System jobs tab, clock strip and an embeddable panel, with 358 logic and screen tests. Not wired into the page, not rendered in a browser, not mutation-proven. Details and its "Needs from the lead": `_evidence/agent-reports/T2a-final-report-2026-12-14.md`.

### 6.2 Existing scheduler and approval defects (T3, agent-reported; I verified its test output and three claims in source)
Done, tested and **uncommitted** (nine production files, six test files, listed in `_evidence/agent-reports/T3-final-report-2026-12-14.md`): WS-025 (a person may write an approval chain only with the right for that chain's own module), WS-012 (Run now refuses held or already-running tasks and records itself under the right key), WS-022/023 (dead approval options refused on save), WS-021 (audit event only; behaviour deliberately unchanged), WS-004 (comment), and WS-011 **partly** (the off switch is honoured; a changed time is refused for a once-a-day job). Evidence: raw output `_evidence/t3/t3_stop_v1.txt` = `OK (304 tests, 4332 assertions)`; failing-first output `_evidence/t3/t3_red_all_b.txt`, `t3_ws025_red.txt`.

### 6.3 Gujarati deliverables
`01-REPORT-GUJARATI.md`: only section 1 written (sections 2 to 11 are a list of headings). `03-USER-GUIDE-GUJARATI.md`: not started. The Gujarati text has not been read by a native reader; I wrote it.

### 6.4 Builder (T2b, agent)
Built and **uncommitted** in g2gv0: `components/domain/automation/builder/` (20 files, 2,846 lines) and `lib/automation/builder/` (31 files, 6,501 lines, of which 17 are test files). The lead counted these on disk and they equal the agent's own file list. It replaces the placeholder `AutomationBuilder.tsx`, keeps its props and adds one optional prop, `previewDelayMs` (so tests need not wait 500 ms). The agent's saved report is `_evidence/agent-reports/T2b-final-report-2026-12-14.md`.

**What it does (agent-reported; seen only in jsdom against a fake server):** six template cards plus "Start from scratch"; one form with four parts (who, when, if, then) in plain words; the schedule fields that belong to the chosen frequency (weekday buttons, a month-day grid with "Last day", first Monday, yearly, an end by date or count, a time-zone list); "This will run at:" shows the server's five labels from the preview call (half-second pause, the newest answer wins); events grouped by module; conditions in words; a grouped step picker; parameters by type; department, role, person and course pickers; a "Try it" panel; "Save and switch on" (create, then activate; a refused switch-on never makes a second draft); the server's problems shown beside the fields; a "Leave without saving?" guard.

**Checked by the lead:** its 17 test files give **415 tests, 415 pass, 0 fail** (lead's own run at 18:48, `_evidence/safe-stop-2026-12-14/frontend-FINAL-builder-only-415-18-48.txt`, identical to the agent's number); the final whole front-end run, `tsc` (no error in any automation file), eslint and dead-controls are in section 13. Two of its "needs from the lead" were checked in the back-end source: (1) `AutomationQuery.php` uses `scope_ref` only to build the scope label (lines 232 to 293) and does not return it, so a department or role workflow being edited cannot be "tried" in the builder; (4) `RunExecutor.php:412` puts the raw `$run->scheduled_for` into the facts, so `{{scheduled_for}}` shows a UTC-looking time.

**Not proven:** it has **never been rendered in a browser**; its own Unslop, impeccable and web-design-guidelines checks were a read-through of the code, not an audit of a render; the agent says its tests passed first time more often than it likes, so a **mutation pass on the front-end tests is owed** (the 415 green is not proof that the assertions have teeth).

**Its list for the lead (all nine in the saved report):** return `scope_ref` in `AutomationQuery::rows()` and add `scope_ref?: number` to `AutomationRow` in `lib/platform/automations.ts`; an optional abort `signal` on the typed client; the preview's per-step `sentence` carries a manual-trigger prefix (not shown); `{{scheduled_for}}` shows raw UTC; no way to offer "team of another manager" to an administrator; `wait.amount` max (43,200) is in minutes whatever the unit; the shared sheet's close button is 16 px (not this track's file); two small errors in the brief; only `lms.course` is a known `pick`.

---

## 7. Not started

- Wiring the new tabs into the page; changing the launcher and registry entries; redirecting the old Schedules address; placing the panel in a module screen.
- A real-browser pass at 1440, 1024 and 390 px; the accessibility scan; my own Unslop, impeccable and web-design-guidelines audits on rendered screens; before and after screenshots.
- The cold-review agent; the Gujarati user guide; report sections 2 to 11.
- Creating the "My workflows" menu row on **live**; the live clock (needs the server's cron).
- A CRM read-only catalogue provider.
- Stage B (moving the other engines onto the new one). Out of scope without the owner's word.
- Mutation proof of the **front end**.

---

## 8. Decisions

**8.1 Approved by the owner (genuine messages in this session).**
1. Database scope: **dev and live (db3) with safeguards** (dry run, scratch-table probe `zz_probe_<change>`, before-image, tested undo, one migration file at a time with `--path=`, verify by SELECT, one `DB-CHANGELOG.md` row per change). **Not covered, still needing his explicit word:** deleting data, dropping tables, deploying code, pushing.
2. Commits: **by explicit path on `Milan-2` / `milan1`, never push**, no new branches, never `git add -A`, agents never commit.
3. The plan and the rewritten prompt (via plan approval).
4. Test with throwaway sentinel records and remove them afterwards (part of the approved prompt).
5. Today's safe-stop instruction (do not start features; do not make unnecessary Git or database changes; do not push or deploy).

**8.2 Decisions I made on a reversible default** (all explained in plain Gujarati in `02-DECISIONS-GUJARATI.md`; list in `00-PROGRESS.md` sections 6 and 10): D1 Stage B out of scope; D2 the live clock is a runbook plus heartbeat; D3 one launcher entry "Workflows" with Schedules inside; D4 personal workflows off for ordinary employees; D5 a missed run fires once if under 60 minutes late; D6 dead approval options refused on save; D7 organisation time zone default; D8 the approval step type is designed in, not built; D9 history pruned after 365 days; D10 a clock-skipped local time is shifted, not dropped; D11 safer-than-industry defaults; D12 personal workflows use only core steps; D13 pause after 5 failures in a row; D14 nothing leaves the product; D15 the tab list; D16 the personal-right row.

**8.3 Pending decisions that need the owner (or the lead after reading live read-only).**
1. **WS-025 strictness.** The module rows were seeded view-only; only the CRM row gives administrators all four rights. If live administrators' rows are view-only they would get a plain 403 on creating, editing or deleting approval chains until the ticks are given. Read-only query to run on live first is in the T3 report. Alternative: let an administrator bypass (one extra condition).
2. **`platform_services.auto_decisions_enabled`** config key (today nothing defines it, so automatic approval can never be switched on). Name and default.
3. **`EventCatalogue`** entry for `platform.approval.chain_voided`.
4. **Per-verb route middleware** in `routes/platform.php` for `/workflow` writes and `/scheduler/tasks`, `/scheduler/tasks/run` (the Scheduler writes have the same view-only write hole; not fixed).
5. **WS-021 fail-closed design** (what to do when an approval chain cannot be honoured): proposal and blast radius in the T3 report. The three live chains' step contents still have to be read, read-only.
6. **Stage B** (moving Talent, Agentic, Leave, Competency, Department Process and the Sales engine onto the new one).
7. Running the **menu-row migration on live**, and the server person's cron plus `timezone_version_get()` output.

---

## 9. Files and paths

**hp_erp, committed by me today:** `app/Domain/Automation/**` (50 files; the lead re-counted on disk and in git at the stop), `app/Http/Controllers/Platform/{AutomationController,AutomationRunController}.php`, `app/Console/Commands/AutomationsTick.php`, `config/automation.php`, `config/platform_services.php` (clock entry), `routes/{platform,console}.php` (my hunks), `database/migrations/2027_01_12_140000_create_g2g_automation_core_tables.php`, `database/migrations/2027_01_12_150000_add_my_workflows_menu_row.php`, `tests/Unit/Automation/**`, `tests/Feature/Automation/**`, `tests/Support/{AutomationFakeProvider,BuildsAutomationWorld}.php`, `tests/Unit/MariaDb101SafetyTest.php` and `tests/Feature/SchedulerHardeningTest.php` (my hunks), the docs folder.

**hp_erp, uncommitted, mine (T3 agent):** nine production files and `tests/Feature/Platform/` (section 6.2).

**g2gv0, uncommitted, mine:** `lib/platform/automations.ts` and `.test.ts` (the typed client, written by the lead, 4 tests), `components/domain/automation/**` (panel by T2a, builder by T2b), `lib/automation/**`, `app/platform-services/workflow/engine/**`, and two changed existing files: `app/platform-services/scheduler/page.tsx` (now renders the System jobs tab) and `lib/platform/scheduler.ts` (type-only additions).

**Evidence and scripts (committed or about to be, docs commit):** `_evidence/db/` (`rollout_check.php`, `probe_ddl.php`, `menu_row_check.php`, dry runs, migrate and undo transcripts, `SHOW CREATE TABLE` and structure JSON for both hosts), `_evidence/e2e/` (`sentinel_seed.php`, `sentinel_cleanup.php`, `e2e_api.py`, `e2e_concurrency.py`, `e2e_crash.py`, `e2e_crash_probe.php`, `e2e_emit_event.php`, `e2e_read.php`, results), `_evidence/mutation/mutate_automation_backend.py` and its results, `_evidence/oracle/`.

---

## 10. Database

### 10.1 Migrations and their execution status
| Migration | dev (202.47.117.220, MariaDB 10.11.9, strict) | live (db3, 128.199.17.97, MariaDB 10.1.48, not strict) |
|---|---|---|
| `2027_01_12_140000_create_g2g_automation_core_tables` (six empty tables: `g2g_automation`, `_version`, `_schedule`, `_run`, `_run_step`, `_heartbeat`) | **applied** 14 Dec; undo tested (rolled back and applied again; identical structure); row 112 in `DB-CHANGELOG.md` | **applied** 14 Dec after dry run and scratch probe (8 idiom checks pass on 10.1.48); structure equals dev (0 differences); **all six tables still hold 0 rows** (re-read at the safe stop) |
| `2027_01_12_150000_add_my_workflows_menu_row` (one hidden menu row `/platform-services/my-workflows` under root 1, Administrators only) | **applied** 14 Dec (row id 511, 22 Administrator grants; the three extra grants on the row belong to the sentinel test roles); undo tested (row id was 510 before the undo); row 116 in the changelog | **NOT applied** (read-only check at the safe stop: no row, migration not recorded) |

### 10.2 Other database facts
- On dev the engine tables contain the sentinel test data below. On live nothing was written to any existing table and no test row was left.
- The clock's heartbeat row for host `LAPTOP-M6T4LHH9` exists on dev (44+ ticks); it is a test artefact of running the clock on this PC.

### 10.3 Test data still on the **dev** database (sentinel organisations 99201 "A" and 99202 "B")
Counts read at the safe stop: 7 workflows, 7 versions, 2 schedules, 114 runs, 116 run steps, 443 notices, 4 tasks, plus 10 people, 7 roles, 3 departments, rights rows for those roles, 2 academic-year rows, 2 `school_setup` rows, their tokens (expire about 21:10 IST) and the heartbeat row. `sentinel_cleanup.php` removes exactly these (and nothing else) and prints any difference in row counts; at its last run it reported 6 extra `tblgroupwise_rights_g2g` rows that belong to another session, which it reports and never "fixes". The `_evidence/e2e/e2e_state.json` file holds the workflow ids used by the unrun `later` phase.

---

## 11. Git

### 11.1 Today's commits by this session (hp_erp, `Milan-2`, **not pushed**)
`323aee0b` engine, clock, API, tests, migration (72 files) · `fc3f8633` docs and evidence · `b6f21023` live rollout evidence and changelog row · `ec8d5f0a` HR, Competency and Learning providers and templates · `d6821add` gaps found by the mutation proof, the menu-row migration, empty problems as `{}` · plus the docs commit `e5ecc91e` (18:52; handover, resume prompt, CRM entries, evidence, changelog row 116) and one small correction commit after it (this file as last edited). Find both with `git log -- docs/platform-services/workflows-schedules/HANDOVER-workflows-schedules-2026-12-14.md`. Nothing is pushed: `Milan-2` is ahead of `origin/Milan-2` by my commits (the five above and the several small docs-only commits of the safe stop that follow `e5ecc91e`) plus three of the Communication session's (`9c9155b6`, `6078702c`, `15f6a3f6`), and behind by none. Run `git rev-list --left-right --count origin/Milan-2...HEAD` for the live numbers. **g2gv0: no commits by this session today** (all front-end work is uncommitted).

### 11.2 Not mine (so not claimed here)
Other commits today in hp_erp belong to other sessions (Capability, Group hierarchy, Roles and Permissions, launcher, Communication). In g2gv0 the commits `65137dd5`, `3c728541`, `27329839`, `78cb4bfe` and `05cf264b` (18:29, the Communication session's send-switch routes; it is the one commit by which `milan1` is ahead of `origin/milan1`) are other sessions'. In both working trees many modified and untracked files belong to other sessions (Capability, Communication, Audit log, Roles and Permissions and rights enforcement, multi-institute). **Attribution method:** I used my own record of what I created, the agents' reported file lists, and `git diff` of each shared file; I did not attribute by author, because sessions share one git identity.

### 11.3 Uncommitted changes of mine and why they were not committed
- **T3's production code and tests (hp_erp):** complete and verified, but it changes behaviour (for example a stricter write gate on approval chains that could return a 403 to administrators whose rights rows are view-only). Because commits on `Milan-2` flow into the owner's merge, I kept this uncommitted until the owner or the next session has made the WS-025 decision (section 8.3) and run the read-only query on live.
- **All g2gv0 front-end files:** not reviewed hunk by hunk by me, not wired, not rendered in a browser, and one changed file (`app/platform-services/scheduler/page.tsx`) alters an existing page. Per a memory note, the owner's VS Code Sync can push the checked-out branch, so I did not commit unreviewed UI to `milan1`.
- `docs/agentic-crm/DB-CHANGELOG.md`: my rows are 112 (the six tables) and 116 (the menu row). Both are committed now; row 116 went in with the docs commit of the safe stop, staged alone (a blob made from HEAD plus my one row, so the other sessions' working-tree rows were not touched). At the final check (18:52) the rows still uncommitted in that working-tree file were 111, 111b, 113, 114, 115 and 117, all other sessions'; never commit them. (At 18:40 one of them was numbered 112 as well; its session renumbered it 111b since. Look at the file before you add a row.)

### 11.4 Backup of the uncommitted work
Because the uncommitted work exists only in the working trees, a copy was made **outside both repositories** in `D:\dev\wf-safe-stop-2026-12-14\` (made at the safe stop and made again after the last agent stopped; the manifest says how many files it holds):
- `g2gv0-frontend-new-files.zip`: every new front-end file of this work (`components/domain/automation`, `lib/automation`, `app/platform-services/workflow/engine`, `lib/platform/automations.ts` and `lib/platform/automations.test.ts`), stored with its path relative to the g2gv0 root.
- `g2gv0-frontend-tracked-changes.patch`: the changes to the two tracked front-end files (`app/platform-services/scheduler/page.tsx`, `lib/platform/scheduler.ts`).
- `hp_erp-T3-new-tests.zip`: the new back-end test files (`tests/Feature/Platform`), path relative to the hp_erp root.
- `hp_erp-T3-tracked-changes.patch`: T3's changes to the nine tracked back-end files.
- `MANIFEST-sha256.txt`: the SHA-256 and path of every file inside the two zips.

How to restore after a loss: unzip each zip over the root of its repository; in the right repository run `git apply --check <patch>` and then `git apply <patch>` (the files must still be at their committed state). How the copy was made (re-runnable, read-only on the repositories): `_evidence/safe-stop-2026-12-14/make_safe_stop_backup.py`. The copy is **not** a substitute for committing; it is the safety net until the owner or the next session decides to commit.

---

## 12. Design skills

Surveyed in `_evidence/web-reports/02-design-skills-survey.md` (agent-read). Installed on this PC and read by the front-end agents: **Unslop** `C:\Users\MILAN\.claude\skills\unslop\` (credit: Damir Sokolovsky, CC BY 4.0), **impeccable** `...\impeccable\`, **web-design-guidelines** `...\web-design-guidelines\`. The agents were told to run Unslop's audit on their own files and to apply the other two. T2a reports a grep pass of Unslop's tells (clean) plus rules applied from the other two, **not** the full nine-pass audit; T2b: see section 6.4. **Nobody has yet audited the rendered screens**; that is a required step (section 18). Not used: ui-ux-pro-max.

---

## 13. Testing performed, with actual results (all 14 Dec 2026)

| What | Command or place | Result | Run by |
|---|---|---|---|
| Whole automation suite + backend-fix tests + scheduler regression set | `bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Unit/Automation tests/Feature/Automation tests/Feature/Platform` + the six scheduler files | **OK, 638 tests, 2,783 assertions** (18:27 IST) = 517 automation + 75 platform-fix + 46 regression | lead, raw output `_evidence/safe-stop-2026-12-14/phpunit-638-tests-18-27.txt` |
| T3's stop-time run | same wrapper, 25 neighbour files + `tests/Feature/Platform` | **OK, 304 tests, 4,332 assertions** (18:25) | T3, raw output re-read by lead (`_evidence/t3/t3_stop_v1.txt`) |
| Calculator unit tests | `tests/Unit/Automation/Time` | 307 tests, 732 assertions OK | T1; lead re-ran |
| Oracle | `_evidence/oracle/` | 0 disagreements, two runs | T1; lead re-ran with another seed |
| Mutation proof | `_evidence/mutation/` | 58 of 58 caught after two runs | lead |
| Real-stack HTTP pass | `e2e_api.py build` | 46 of 46 | lead |
| Kill mid-step | `e2e_crash.py` | 9 of 9 | lead |
| 8 parallel clocks, 40 runs | `e2e_concurrency.py` | 8 of 8 | lead |
| Front end, T2a's part | agent-reported | 358 tests pass; tsc 0 errors in its files; eslint exit 0; dead-controls "No dead controls. 18 files" | **agent-reported** (the lead's final run below includes these tests: 777 = 358 + 415 + 4) |
| Front end, T2b's part | agent-reported, then re-run by the lead | agent: 415 tests in 17 files, 0 fail, tsc 0 errors in its 51 files, eslint clean. Lead's own run of those 17 files at 18:48: **415 tests, 415 pass, 0 fail** | agent-reported + **lead re-run** |
| Front end, lead's FIRST re-run (18:31 to 18:35; superseded by the next row, kept as the record of what the builder agent had left open) | node tests over `lib/automation/**` (builder included) + the client test | **770 tests: 768 pass, 2 FAIL**. Both failures were in the builder agent's `lib/automation/builder/builder-parts.test.tsx` (a module-group order expectation: it expected 'People and HR' last, the code returned it first); that agent was still editing. Whole-project `tsc`: 14 errors = the 13 old ones plus 1 in the builder's `builder-parts.test.tsx(163,28)`. eslint: exit 0, 1 warning (`lib/automation/builder/builder-kit.ts:26`). dead-controls over 35 `.tsx` files: none. Raw: `_evidence/safe-stop-2026-12-14/frontend-*-18-31.txt`, `frontend-*-18-35.txt` | lead |
| Front end, lead's FINAL re-run (18:45 to 18:46, after the builder agent's last edit at 18:44:38; no front-end file changed after it) | `node --import tsx --test "lib/automation/**/*.test.ts" "lib/automation/**/*.test.tsx" lib/platform/automations.test.ts`; `node node_modules/typescript/bin/tsc --noEmit -p tsconfig.json`; `node node_modules/eslint/bin/eslint.js` over `components/domain/automation lib/automation app/platform-services/workflow/engine lib/platform/automations*.ts app/platform-services/scheduler/page.tsx lib/platform/scheduler.ts`; `node scripts/dead-controls.mjs <file>` per file | **777 tests, 777 pass, 0 fail** (exit 0). `tsc`: 13 errors, all of them the 13 old ones (11 in `lib/signals/*`, 2 in `lib/intelligence-center/*`), **none in the automation files**. eslint: exit 0, 0 errors, 0 warnings. dead-controls: 35 `.tsx` files, none. Raw: `_evidence/safe-stop-2026-12-14/frontend-FINAL-*`. This shows the code compiles and its own tests pass; it does **not** show that any screen works in a browser | lead |
| Typed client helper | `node --import tsx --test lib/platform/automations.test.ts` | 4 tests pass | lead |
| Whole-project `tsc` baseline before my files | | 13 errors, all in `lib/signals/*` and `lib/intelligence-center/*` (not mine) | lead |

**Not tested:** anything in a real browser; the front end under mutation; live database behaviour other than the scratch probe (8 idiom checks) and the structure comparison; the `later` phase; the clock started by the operating system with no server (a runbook exists, not an OS-level proof); a second real database host under load.

---

## 14. Deployment status

**Nothing deployed. Nothing pushed.** Live (db3) has the six new empty tables (applied with the safeguards above); no code runs there. The live clock is **not** running (no cron line proven; WS-001). Dev has the tables, the menu row, and sentinel test data.

---

## 15. Known bugs and limitations

- **Time zones:** this PC's PHP carries tz data 2023.3; Asia/Almaty, Asia/Qostanay, America/Scoresbysund, Antarctica/Vostok (every run) and America/Asuncion (from 22 Mar 2026) would fire an hour off; America/Coyhaique is refused. Kolkata, Kathmandu, New York, London, Lord Howe and UTC are exact. Live's PHP version is **UNVERIFIED**.
- `INSERT IGNORE` cuts an over-long value even on strict MariaDB (WS-075); the engine's keys are short by construction.
- The "Run now" of the readiness job advances its sustained-period counter once per press (pre-existing, read in source by T3, not run).
- The runs API has **no module filter** (the History tab filters on the client); the workflow list has **no "may create" flag**; History reads the whole registry only for the organisation's zone (T2a's list, section 18).
- `can_retry` is true for a failed run of a workflow that is switched off; the server then answers 409 (the screen shows its sentence).
- An employee who is given the personal right cannot yet see a launcher entry (the rights endpoint is in another session's files).
- `DB-CHANGELOG.md` is edited by several sessions at once; row numbers can collide (see section 11.3).
- The front end is untested in a browser; the Gujarati text is unreviewed by a native reader.

---

## 16. Dependencies on other sessions, conflicts and risks

- **Roles and Permissions session** (uncommitted menu-rights enforcement: `app/Support/MenuRight.php`, `EnforceMenuRights`, `bootstrap/app.php`, `routes/api.php`, `routes/user-api.php`, `tblmenumasterG2gController`; g2gv0 `components/shell/gtg-app-shell.tsx`, `hooks/use-sidebar-navigation.ts`, `hooks/use-role-permissions.ts`, screen-access files). It is in shadow mode now; **if it becomes enforcing, re-test every `/api/platform/automations*` route and the new menu row.** Never edit these files.
- **Audit-log session** (`2027_01_15_090000_extend_g2g_event_for_audit` and `EventRecorder` enrichment): my engine reads `g2g_event` and writes events through `EventRecorder`. **Re-run the whole automation suite and the real-stack pass after that migration is applied.**
- **Communication session** (notification composer, new tables): my `notify` step writes `g2g_notification` directly; watch for schema changes.
- **g2gv0 shared files** modified by other sessions: `packages/platform-services-core/src/{registry,sections,types,index}.ts`, `app/platform-services/page.tsx`, `event-bus/page.tsx`, `whats-coming/page.tsx`. My launcher and registry changes (remove the "Schedules" entry, add the new tab ids) **must be merged onto their versions, not over them**.
- The shared PHPUnit lock `D:\g2g-wpa1-work\phpunit.lock` is heavily contended. The mutation script holds it while it mutates files: **do not edit `app/Domain/Automation/**` or start the real-stack server while it runs.**
- Risks if T3's work is merged without reading the WS-025 note; if the live cron is added without reading `04-LIVE-CLOCK-RUNBOOK.md` (it starts all 25 scheduled tasks, not only mine).

---

## 17. Exact point from which to resume

After orientation (section 18, step 0): **re-run the front-end checks (step 1), then review every hunk of the front-end code (step 2), then wire the page (step 5)**. At the stop nothing fails any more in the front end (777 of 777 tests, section 13), so step 2 is a reading task, not a repair task. The back end, database and proofs are complete enough that no back-end work is needed first, except the small additions the screens asked for (step 4: `module` filter, `can_create` flag, optional `zone`, and `scope_ref` on the detail row).

---

## 18. Next steps in dependency order

0. **Orient (read-only).** Read this file, `00-PROGRESS.md`, the three agent reports. `git status` in both repos; `git log --since=2026-12-14` in both (see what other sessions committed). Re-read the database state: `php Docs/platform-services/workflows-schedules/_evidence/db/rollout_check.php live after <folder>` and `... mysql after <folder>`, and `menu_row_check.php`. Check no server of mine is running. Decide whether the sentinel data should be cleaned (section 19) and re-seeded (tokens will have expired).
1. **Re-verify T2a and T2b** with your own commands: `node --import tsx --test "lib/automation/**/*.test.ts" "lib/automation/**/*.test.tsx" lib/platform/automations.test.ts`; `node node_modules/typescript/bin/tsc --noEmit -p tsconfig.json` (expect exactly the 13 old unrelated errors in `lib/signals/*` and `lib/intelligence-center/*`, none in the automation files); `node node_modules/eslint/bin/eslint.js components/domain/automation lib/automation app/platform-services/workflow/engine` (expect no output); `node scripts/dead-controls.mjs <each component file>`. Expected at the stop: 777 tests, 777 pass (raw output in `_evidence/safe-stop-2026-12-14/frontend-FINAL-*`). Never `npx`.
2. **Review every hunk** of both agents' front-end work; read `app/platform-services/scheduler/page.tsx` and `lib/platform/scheduler.ts` diffs first (they change an existing page). Then a **mutation pass on the front-end tests** (T2b says its tests passed first time more often than it likes; neither agent mutation-proved its suite).
3. **Owner decisions** (section 8.3): run the read-only live rights query for WS-025; decide items 1 to 7.
4. **Small back-end additions the screens need:** `module` filter on the runs list (`AutomationQuery::runs`, `AutomationRunController::index`, the TypeScript `AutomationRunFilters`); a `can_create` flag on the list; a `zone` on the runs page (optional); and (T2b's item 1) return `scope_ref` from `AutomationQuery::rows()` and add `scope_ref?: number` to `AutomationRow` in `lib/platform/automations.ts`, so that a department or role workflow can be "tried" while it is edited. Add tests; re-run the mutation script for any file touched.
5. **Wire the page** (lead-only files, merging with other sessions' edits): `lib/platform/workflow-tabs.ts` (new ids `workflows`, `history`, `system`; old ids `automations`, `approvals`, `runs` kept and relabelled "Sales automations" / "Sales runs"; default tab rules per `00-PROGRESS.md` D15), `app/platform-services/workflow/_components/WorkflowTabs.tsx`, `.../workflow/page.tsx`, `packages/platform-services-core/src/registry.ts` (remove the Schedules entry, text), the launcher visibility switch, `lib/platform/icons.tsx` if needed; update the tests that pin the old rules (`lib/platform/workflow-tabs.test.ts`, `workflow-tabs-screen.test.tsx`, `workflow-redirects.test.ts`, `merged-screens-redirects.test.ts`). Make `/platform-services/scheduler` land on the System jobs tab. Place `AutomationsPanel` in at least one module screen to prove reuse.
6. **Commit** (explicit paths, no push): T3's work after step 3; the front end on `milan1` after steps 1, 2 and 5. Stage only my hunk of `docs/agentic-crm/DB-CHANGELOG.md` (row 116).
7. **Real browser pass** with the sentinel organisations (ports 8010 and 3010; Chromium `D:/dev/.cache/playwright/chromium-*/chrome-win64/chrome.exe`; sign-in by token plus cookie injection as in `Docs/platform-services/roles-permissions/_evidence/rp_browser_lib.cjs`, use `localhost` not `127.0.0.1`): every user task at 1440, 1024 and 390 px, screenshots before and after, axe, `dead-controls`, then **my own audits** with Unslop, impeccable and web-design-guidelines on the rendered screens, and fix findings.
8. **Finish the real-stack pass:** run the `later` phase (re-seed first), and a browser version of the main journeys.
9. **Live:** apply the menu-row migration on db3 with the safeguards (use `menu_row_check.php before` as the before-image, run with `--database=live --path=`, read back, update changelog row 116); hand `04-LIVE-CLOCK-RUNBOOK.md` to whoever looks after the server and get `crontab -l`, `schedule:list` and `timezone_version_get()` back; **do not say live scheduling works until the live heartbeat advances by itself for 24 hours.**
10. **Gujarati:** complete `01-REPORT-GUJARATI.md` (sections 2 to 11) and write `03-USER-GUIDE-GUJARATI.md` (exact URLs, buttons, fields, example values, expected results). Check every claim in the Gujarati files against the final product (list at the end of `00-PROGRESS.md` section 10).
11. **Cold review:** a fresh agent given only the owner's task text and the diff.
12. **Clean up** the sentinel data and any scratch tables; remove tokens; stop servers; record the clean-up in `00-PROGRESS.md`. **Then report and STOP, and wait for the owner's word before any other Platform Services menu.**

---

## 19. Commands you will need

```
# the real-stack server (port 8010) and a sentinel session file OUTSIDE the repo
cd C:\Users\MILAN\Downloads\hp_erp
php Docs/platform-services/workflows-schedules/_evidence/e2e/sentinel_cleanup.php          # removes the sentinel rows (dev only)
php Docs/platform-services/workflows-schedules/_evidence/e2e/sentinel_seed.php <session.json outside the repo>
php artisan serve --host=127.0.0.1 --port=8010
python Docs/platform-services/workflows-schedules/_evidence/e2e/e2e_api.py <session.json> build   # then later
python Docs/platform-services/workflows-schedules/_evidence/e2e/e2e_concurrency.py <session.json> 40 8
python Docs/platform-services/workflows-schedules/_evidence/e2e/e2e_crash.py
php Docs/platform-services/workflows-schedules/_evidence/e2e/e2e_read.php counts|runs <id>|notices <user>|tasks <tenant>|heartbeat
# the mutation proof (holds the PHPUnit lock; edit nothing under app/Domain/Automation meanwhile)
python Docs/platform-services/workflows-schedules/_evidence/mutation/mutate_automation_backend.py [IDs]
# tests, always through the lock
bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Unit/Automation tests/Feature/Automation tests/Feature/Platform
# the clock by hand
php artisan automations:tick --status
```

**Traps:** a double backslash inside a bash heredoc is collapsed to one (use the editor tools for text with backslashes); `php artisan serve` is single-threaded (probe sequentially); `git diff` warnings about LF/CRLF are normal in g2gv0; Python on Windows cannot open `/c/...` paths.
