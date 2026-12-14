# Platform Services - Workflows and Schedules: review, redesign, build and proof

Living log. **Read this file first in any new session, then `_original/TASK-AS-PASTED.md` (the owner's exact words) and the plan.** After any context compaction, re-read all three before doing anything else. Do not rely on a chat summary. One Platform Services menu at a time: the other menus belong to another session; do not start the next menu until the owner confirms this one.

**Started:** 14 Dec 2026. **Repos:** hp_erp (Laravel back end, branch `Milan-2`) and g2gv0 (Next.js front end, branch `milan1`).
**Approved plan:** `C:\Users\MILAN\.claude\plans\pasted-content-id-0bbd-i-want-enchanted-lagoon.md` (also summarised in section 3). The rewritten prompt it contains replaces the task text; the owner's 11 execution rules (`_original/TASK-AS-PASTED.md`, block 2) still apply unchanged.

## 0. Rules for this work

- **Tags on every claim:** `verified` (I ran it and saw it), `read in source`, `inferred`, `unverified`. A sub-agent's report is `agent-read` until I check at least two of its claims (`Docs/agentic-crm/SESSION-RULES.md` step 3).
- **Owner's answers, 14 Dec 2026 (to my two questions):**
  1. **Database scope = dev AND live (db3) WITH SAFEGUARDS:** dry run, scratch-table probe (`zz_probe_<change>`), before-image, tested undo, one migration file at a time (`--path=`), verify by SELECT, one row in `Docs/agentic-crm/DB-CHANGELOG.md` per change. **Not** covered: deleting data, dropping tables, deploying code, pushing. Live (`128.199.17.97`, MariaDB 10.1.48) has no JSON, no SKIP LOCKED, no CTE or window functions, non-strict mode. `db3` and `live` are one connection.
  2. **Commits = my own files by explicit path on `Milan-2` / `milan1`, never push, no new branches.** Never `git add -A`. Run `git status` before every commit. Agents never commit.
- **Nothing sends e-mail, SMS or any message.** A "notify" step writes an in-app notice only.
- **Other sessions are working in the same two repos right now.** Files showing as modified or untracked at the start (14 Dec, ~16:00 IST) and therefore NOT mine to touch:
  - hp_erp: `app/Http/Controllers/Api/Organization/{OrganizationSettingsController,RoleSettingsController}.php`, `app/Http/Controllers/Api/UserImportController.php`, `app/Http/Controllers/HRMS/EmployeeDirectoryController.php`, `app/Http/Controllers/user/{tblmenumasterG2gController,tbluserController}.php`, `app/Services/Group/GroupDelegates.php`, `app/Services/Lms/LmsSidebar.php`, `routes/api.php`, `routes/user-api.php`, `routes/user.php`, `tests/Feature/GroupSwitchTest.php`, `tests/Security/DirectCallers/GroupYSitesTest.php`, `docs/capability-intelligence/17-*.md`; untracked: `Docs/platform-services/roles-permissions/`, `app/Services/Rbac/`, `app/Support/{RightsChangeText,RolePolicy}.php`, `app/Console/Commands/CapabilityGroupSidebarCommand.php`, their tests.
  - g2gv0: `components/domain/organization/role-permissions*`, `hooks/use-role-permissions.ts`, `hooks/content-map-m2.ts`, `lib/role-permissions*`, `services/navigation/menu-rights.ts`, `next-env.d.ts`, `lib/competency/capability-module-routes.test.ts`.
  - **My tracked-file edits are limited to** (hp_erp) `routes/platform.php`, `routes/console.php`, `config/platform_services.php`, `app/Http/Controllers/Platform/{SchedulerController,WorkflowController}.php`, `tests/Unit/MariaDb101SafetyTest.php`; (g2gv0) `packages/platform-services-core/src/registry.ts`, the launcher visibility switch in `components/shell/gtg-platform-services-launcher.tsx`, `lib/platform/workflow-tabs.ts`. Everything else I add is a NEW file. Re-check `git status` before each commit.
- **Ports and sentinel ids:** this PC already listens on 8000 and 3000 (another session's servers), so I use **8010** (back end) and **3010** (front end). The other session used sentinel organisations 99001 / 99002; I use **99201 / 99202**. Finding ids are `WS-nnn` (the other session uses `RP-nnn`, older audits `F-nnn`, `CRA-nnn`).
- **GTM files:** before editing any GTM file, the top of `Docs/agentic-crm/00-PROGRESS.md` and `SESSION-RULES.md` were re-read (14 Dec); any change that touches GTM also gets a log entry there (`CLAUDE.local.md`).
- Evidence lives in `_evidence/`. Scripts there are SELECT-only unless their header says otherwise.

## 1. Folder map

| Path | What |
|---|---|
| `_original/TASK-AS-PASTED.md` | the owner's exact words (instruction, 11 rules, the 13-section task) |
| `00-PROGRESS.md` | this log |
| `01-REPORT-GUJARATI.md`, `02-DECISIONS-GUJARATI.md`, `03-USER-GUIDE-GUJARATI.md` | deliverables (written in Phase 2 and Phase 8) |
| `CONTRACT.md` | the architecture contract (Phase 2) |
| `briefs/` | one brief per agent track (Phase 3 on) |
| `_evidence/explorer-reports-2026-12-14/` | the three explorer reports, agent-read, with my spot-checks |
| `_evidence/dev-measure/` | `ws_measure.php` (SELECT-only) and its outputs for dev and live, plus `SHOW CREATE TABLE` dumps |
| `_evidence/screens/` | browser screenshots, before and after |

## 2. The 13 requirement sections: status

| # | Requirement (short) | Status |
|---|---|---|
| 1 | Are Schedules part of Workflows? Research, simple Gujarati with examples | evidence gathered; web research of platform docs pending; Gujarati write-up pending |
| 2 | Architecture review and redesign across all layers, explained before the change | plan approved; `CONTRACT.md` pending |
| 3 | Custom workflows and schedules, nine scopes | pending |
| 4 | Central and decentralised management on one architecture | pending |
| 5 | Reusable across modules; new module needs no redesign | pending |
| 6 | Research the best Claude Code design skills; use Unslop; actually apply them | pending |
| 7 | Frontend and UX redesign for a non-technical user | pending |
| 8 | Execution really works (triggers, times, zones, retries, tenant, no open browser) | pending; clock facts measured (section 4) |
| 9 | History and monitoring screens | pending |
| 10 | Numbered findings checklist, each with root cause, fix, proof | register started (section 4) |
| 11 | Parallel sessions: git status, no overwriting, avoid conflicting migrations | ownership map done (section 0) |
| 12 | End-to-end testing on real front end, back end and database | pending |
| 13 | Final report and user guide in simple Gujarati | pending |

## 3. Plan and phase status

| Phase | Work | Status |
|---|---|---|
| 0 | Progress doc, ownership map, ports and sentinel ids, rules re-read | **done 14 Dec** |
| 1 | Evidence and findings: raw measurements (dev, live), explorer claims re-checked, current screens in a real browser, platform docs and design skills read | **in progress**: measurements done (dev, live); claims re-checks and browser pass of the current screens next |
| 2 | `CONTRACT.md`, Gujarati architecture memo and decisions | pending |
| 3 | Spine back end, tests first (T1 agent: pure time calculator and Python oracle) | pending |
| 4 | In-scope defects in the existing engines, each with a failing test first (T3 agent) | pending |
| 5 | Front end and design passes (T2 agent) | pending |
| 6 | Module integrations (four templates) | pending |
| 7 | Verification: oracle, concurrency, mutation, OS clock, matrix, browser, a11y, cold reviewer, regression | pending |
| 8 | Live rollout per DB-RULES with safeguards; clock runbook; Gujarati report and guide; check against the 13 sections; stop and wait | pending |

## 4. What was measured (raw material, Phase 1)

Script `_evidence/dev-measure/ws_measure.php` (SELECT only, session set read-only). Outputs: `ws_measure-mysql-20261214.json` + `schema-mysql-20261214.sql` (dev), `ws_measure-live-20261214.json` + `schema-live-20261214.sql` (live). Measured 14 Dec 2026 ~10:20 UTC. **All numbers below: verified.**

| Measure | Dev (202.47.117.220, MariaDB 10.11.9, strict) | Live (128.199.17.97, MariaDB 10.1.48, not strict) |
|---|---|---|
| Platform approval chains `g2g_platform_workflows` | 0 | **3** (hrms.leave.approval 2 active, talent.recruitment.offer 1 draft) + 3 versions |
| Platform approval steps `g2g_platform_approval_steps` | 0 | 0 |
| Tenant schedule overrides `g2g_platform_scheduled_tasks` | 0 | **1** (`readiness.recompute`, enabled): a saved control that nothing acts on |
| GTM workflows / runs | 23 (7 active, 15 draft, 1 archived) / 31 (30 succeeded 22-24 Oct, **1 `retry_wait` since 22 Oct**) | 1 draft / 0 |
| `crm_automation_rules` (retired screen's table) | 0 | 1 |
| Department Process: processes / steps / runs | 2 / 13 / 0 | 8 / 43 / 1 |
| `g2g_process` (Add Process) | 0 | 3 (+4 tasks) |
| Talent workflows / Agentic workflows | 8 / 1 | 8 / 1 |
| Leave approval steps | 41 (38 pending since 7 Sep) | 41 (same) |
| `report_schedules`, task and calendar recurrences, reminders | 0 | 0 |
| `tenant_setting` rows (so no organisation has saved `org.timezone`) | 0 | 0 |
| **Clock ledger** `g2g_platform_task_runs` | 235 rows, 24 Sep to **9 Dec 11:19**, hosts `IdeaPad-315` 233 and `LAPTOP-M6T4LHH9` (this PC) 2; **25 rows never closed**; status ok 105 / skipped 93 / failed 12 / open 25; **0 runs in the last 24 h** | 4 rows: 2 from this PC (28 Sep), 2 from host `lms.triz.co.in` (9 Dec 11:32, a hand-run `schedule:run -v`); **0 runs in the last 24 h** |
| Queue `jobs` / `failed_jobs` | 8 `documents` jobs since 6 Oct, never attempted / 2 failed `signals` (10 Oct) | the same 8 `documents` jobs since 6 Oct / 0 |
| `QUEUE_CONNECTION` / app time zone / DB system zone | database / UTC / IST | database / UTC / IST |
| Events / distinct types | 7,482 / 137 (11 Aug to 10 Dec) | 2,567 / 74 (11 Aug to **14 Dec 10:15**) |
| Event deliveries (done / skipped) and last completed | 4,345 / 1,403, last **24 Oct** | 1,772 / 9, last **11 Dec 12:36** |
| Events with no delivery row at all | **2,978 (40%)** | **803 (31%)** |
| Migrations recorded | 711 | 708 |
| Platform Services module rows (`/platform-services/workflow?module=<key>`, status 0) | ids 332, 441, 317, 327, 312, 322, 337 (+ Event Bus 402, What's Coming 406) | identical ids |

**Reading of the clock evidence (be careful, do not overclaim):** the ledger shows the clock was not run on live in the last 24 hours and the only server rows are one hand-run on 9 Dec. Live deliveries completed as late as 11 Dec 12:36, after the last ledger row, so **someone ran the event commands by hand or some path that does not write the ledger**; this is consistent with "no clock", but it does not prove no cron exists (the ledger records only runs of `schedule:run` on code that has the listener). The 9 Dec runbook (`Docs/lms-audit/07-SCHEDULER-RUNBOOK.md:41-42`, owner-pasted server output) says root's crontab has no `schedule:run` line for hp_erp. **Status: no clock proven on any host; the live clock needs the owner's server access (open item O2).**

**Why rows stay open (dev, verified):** all 12 `failed` rows carry the text "This run never reported that it finished (closed when the next run of the task started)", and the `skipped` rows say "Skipped: the previous run had not finished". The tasks are registered with `runInBackground()`; on the Windows dev laptops the follow-up `schedule:finish` call never reports (also stated in `AC-scheduler/SCHEDULER-EMAIL-AUDIT.md`), so the row stays open and the overlap mutex holds until its expiry. The task keys are also written in two forms for the same task (`events:react` and `events.react`, `gtm:tick` and `gtm.tick`, `g2g:graph-drain` and `g2g.graph-drain`). **Design consequence: the new tick must run in the foreground, bounded in time, and must not depend on `schedule:finish`.**

## 5. Findings register (WS-nnn)

Severity: Critical / High / Medium / Low / Decision. Tag = how sure I am today. Status: open / fixed / needs decision. `A` means agent-read: re-check in source before building on it.

| Id | Sev | Finding | Tag | Status |
|---|---|---|---|---|
| WS-001 | Critical | No clock proven on any host. Ledger: 0 runs in 24 h on both; live crontab had no `schedule:run` line on 9 Dec; this PC has no scheduled task; dev ticks come only from laptops | verified (ledgers, this PC); live crontab from docs | open |
| WS-002 | High | No queue worker anywhere except a signals runbook: 8 `documents` jobs waiting since 6 Oct on dev AND live, never attempted | verified | open |
| WS-003 | High | Triggers do not reach consumers: 40% of dev events and 31% of live events have no delivery row; dev's last delivery 24 Oct; 1 GTM run in `retry_wait` since 22 Oct | verified | open |
| WS-004 | Medium | Ledger rows never closed (25 of 235 on dev) because background tasks do not report on Windows; two key formats for one task; no pruning; migration comment lists only ok/failed while `skipped` is written | verified (rows); A (pruning, comment) | open |
| WS-010 | High | A tenant cannot create a schedule; 2 of 25 tasks retimeable; only `leave.escalate` reads the override (held by default) | read in source (grep: one caller) | open |
| WS-011 | High | The Schedules screen offers an override for `readiness.recompute` that nothing acts on; **live holds a saved one**; registry says `status: 'live'` | read in source (grep of `app/`) + verified (live row) | open |
| WS-012 | Medium | "Run now" runs inside the web request and ignores holds and overlap locks; manual runs are recorded under the dotted key | read in source (run-now path); A (last-run join) | open |
| WS-016 | Medium | Time zones: app UTC; `org.timezone` has no rows anywhere and no reader; user zone exists, no reader; about 11 separate "is it due" implementations with four zone conventions | A (and verified: 0 `tenant_setting` rows) | open |
| WS-020 | High | No test touches `/api/platform/*`, `ApprovalEngine`, `WorkflowChainSelector` or `SchedulerController` | verified (grep of `tests/`: none) | open |
| WS-021 | High | An untranslatable approval step voids the whole chain and the record proceeds ungated | read in source (`chainFor` fall-through); A (cause in `translateSteps`) | open |
| WS-022 | High | `auto_approve` / `auto_reject` can never run: `platform_services.auto_decisions_enabled` is read and never defined | verified (grep) | open |
| WS-023 | Medium | `on_reject`, `notify_requester`, `allow_delegate` stored and never read; remind and escalate notify nobody | A | open |
| WS-025 | High | Write gate is `view` on ANY module row; `module` comes from client input; `store()` never compares it with `flow_key`: a viewer of one module can define another module's approval chain (live has 3 chains) | read in source (both files read) | open |
| WS-030 | Medium | GTM `handleEvent` treats any `QueryException` as "already handled"; a real DB error drops a run | A | open |
| WS-031 | Medium | "Workflows never send email" is false (`email_quote`, `start_lead_followup`) | A | open |
| WS-040 | Medium | Department Process and Add Process: parser tags do nothing, notification steps send nothing, `wait_delay` can hang, no rights gate | A | open |
| WS-050 | Low | `POST /events/replay` writes behind a view-only gate and contradicts a comment saying no replay route exists; the controller refuses every reactor, so only projectors replay | read in source | open |
| WS-060 | Medium | Three condition grammars, at least eight workflow-shaped structures; personal, team and department scopes exist nowhere | A (structures verified by table counts) | open |

## 6. Decisions (full Gujarati text goes to `02-DECISIONS-GUJARATI.md`)

Defaults I proceed on unless the owner says otherwise (all reversible): D1 Stage B (move Talent, Agentic, Leave, Competency, Department Process and the GTM executor onto the spine) is out of this build, adapters only; D2 who starts the clock on live: runbook plus heartbeat (needs server access); D3 one launcher entry "Workflows" with Schedules folded in; D4 personal workflows for ordinary employees off until an administrator grants them per role; D5 missed run: fire once if less than 1 hour late, else record "missed"; D6 dead approval options (`auto_approve`, `auto_reject`, `allow_delegate`, `on_reject`) are refused on save and said so on screen, old rows still read safely; D7 time-zone default is `org.timezone` (code default Asia/Kolkata) changeable per workflow.

## 7. Code changes

None yet (14 Dec, end of Phase 0 and first half of Phase 1). Files added so far are all under `Docs/platform-services/workflows-schedules/`.

## 8. Database changes

None. Measured read-only on dev and live (section 4). Tables this work will add (absent on both hosts, verified): `g2g_automation`, `g2g_automation_version`, `g2g_automation_schedule`, `g2g_automation_run`, `g2g_automation_run_step`, `g2g_automation_heartbeat`.

## 9. Test log

None yet.

## 10. Next

Phase 1: re-check in source the agent-read claims I will build on (WorkflowChainSelector translation, which fields `ApprovalEngine` reads, `RecordScheduledTaskRun` key join, GTM `handleEvent`); browser pass of the current Workflows and Schedules screens; read the primary docs (Laravel scheduler, RFC 5545 3.3.5, Temporal, Quartz, Kubernetes, EventBridge) and the design skills' repositories; classification table. Then Phase 2 (contract and Gujarati memo).
