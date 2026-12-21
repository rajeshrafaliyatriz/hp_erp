# Platform Services > Master Setup: progress file

> Living log. Read this first after any reset, then `_original/TASK-AS-PASTED.md` (the owner's exact words and his 11 rules), then `PLAN-APPROVED-2026-12-21.md` (the approved plan: four answers, rewritten prompt in Part 2, architecture, UX, phases, findings MS-001..037, defaults D4..D15). Tags: **V** read in source by me, **R** ran by me, **A** agent-read, **W** web, **U** unverified.

## 0. Where we are (updated after every step)

| Phase | What | State |
|---|---|---|
| Plan | Six explorers, two cold reviewers, owner's three answers, plan approved 21 Dec 2026 | DONE |
| 0 | Verify, claim, preserve | DONE (section 3) |
| 1 | Raw evidence (dev SELECT-only, golden master, reader inventory, checklist, K12 map, encashment path) | DONE except the K12 coverage map (small, from explorer 01; to write): dev probe, golden master, `p1-leave-readers-writers.md`, `p1-encashment-payroll-path.md`, `01-REQUIREMENTS-CHECKLIST.md` (132 rows), oracle (71 cases) |
| 2 | Decisions | answered (see section 2); new ones asked in Gujarati before the first migration |
| 3 | Design direction + the spine (registry, store, resolver, API, audit, rights, shell) | IN PROGRESS: backend spine written + 20 unit tests green + table and menu row on DEV (section 5); API feature tests, front end shell, launcher patch, wireframe still to do |
| 4 | Parallel tracks | RUNNING: 1a pure engine (+ timeline + opening-start, sent as a follow-up), 2 payroll counting + side doors, 3 front end. WRITTEN, NOT LAUNCHED (waiting for a slot): 1b engine core, 1c integration into the real leave screens. See section 9 |
| 5 | Stage B waves (ranked) | not started |
| 6-8 | Proof, design and usability review, Gujarati documents, stop | not started |

Status line to end every message with: **one line + rough percent** (owner's standing request).

## 1. Original requirements

Verbatim in `_original/TASK-AS-PASTED.md` (12 sections + the template + 11 rules + the three owner answers of 21 Dec). The rewritten prompt that replaces the task text is Part 2 of the plan; "where your 12 sections went" is at the end of that part. **Definition of done (plan, "In one minute"):** an area is whole or absent (reader, screen, flip test and browser pass all green); QUEUED is never a result; rows end only as DONE-and-verified, NOT-APPLICABLE (reason) or BLOCKED (named decision, owner or other session); the run is not "complete" while a row is queued.

## 2. Decisions taken (owner, 21 Dec 2026) and standing defaults

1. Database: **dev and db3 together, with safeguards.** db3 (128.199.17.97, the `live` connection) is LIVE, MariaDB 10.1.48, non-strict, holds real Future Varsity people (`DB-RULES.md:5-11,71`). Every migration: dev first; db3 only after its tests pass and after a `zz_probe_` scratch table there; no deleting or dropping; he pushes and deploys.
2. Employee category = a **Field Settings "Employee category" dropdown** (no new column on the employee table; verified none exists).
3. Payroll leave-counting bug (pending and withdrawn leave counted as paid) = **fix for all organisations**, guarded: only for payroll months on or after `payroll.leave_count_from`; earlier and locked months and old payslips keep today's arithmetic; golden master first; per-organisation impact report before he deploys.
4. Defaults D4-D15 of the plan stand until he says otherwise.


## 2b. Design decisions taken during the build (with reasons)

| # | Decision | Reason |
|---|---|---|
| B1 | **Leave year start (`cycle_start_month`) lives in the leave policy document**, org-wide, and a non-turned-on organisation keeps today's hardcoded April. `org.financial_year_start_month` stays unread in Stage A | Making that tenant_setting key authoritative for every organisation would change leave years for any organisation that ever set it (db3 not yet measured) and break "old path byte-identical" (reviewer finding 1). MS-006 stays open and reported |
| B2 | **Accepted the oracle's A1-A11** (`_evidence/oracle/README.md`): as-of = close of business; first-period grant dated the join date so eligibility > 0 skips it; carry expiry = end of the Nth month counting the start month as 1; clamped service months; `by_month` invalid on a monthly policy; exit stops grants only; debt carried forward in every mode; `max_balance` clips the grant against the whole balance; carried days used first; `paid = false` makes every day loss-of-pay; `block` / `allow_negative` refuse the WHOLE request when over the room | Fixed by an independent calculator; 71 hand-worked cases; 12 deliberately wrong variants were each caught |
| B3 | **Payload keys follow the oracle** (`arrives, amount, joiner_proration, eligibility_after_months, unused, carry_cap, max_balance, carry_expiry_months, runs_out, negative_limit, paid`) plus request rules (`min_days, max_days, notice_days, half_day, backdate_days`). Stored and sent in DAYS (2 decimals); the engine converts to exact hundredths | No translation layer; PHP and Python read the same case JSON |
| B4 | **An area is hidden until its readers exist AND the engine is wired in**: `LeavePolicyArea::requiredClasses()` includes `LeaveEngineSwitch`, which is created only when the engine is integrated into the real apply / approve / balance code | Enforces "whole or absent" in code: the screen cannot save a policy nothing obeys |
| B5 | **Actor from the token owner only** (no header). Field settings' `ActorFactory::forUser` reads `X-AI-Institute-Id` although its docblock says it never reads a header: reported, not copied | Rule R5; a platform owner or tenant-less account must not name another organisation |
| B6 | One version table, no named policies, no assignment table (reviewer 7). "Only for Sales" = a department-scope version; "Contract staff policy" = a category-scope version | Meets every stated requirement with one concept |
| B7 | The category scope is offered by the screen only when the organisation has an `employee_category` field (Field Settings); otherwise it is absent, not disabled | Whole or absent; owner answer 2 |

## 3. Phase 0: claims and coordination (21 Dec 2026)

| Item | Result |
|---|---|
| Branches | hp_erp `Milan-2`, g2gv0 `milan1` (no new branches, no worktrees) [R: git branch] |
| Working tree at start | hp_erp 98 changed paths, g2gv0 39 (other sessions: Talent, Field Settings, Workflows, Onboarding, Help Guide). **Untouchable.** Leave / payroll / attendance / organisation PHP files are clean; `routes/api.php` and `docs/agentic-crm/DB-CHANGELOG.md` are dirty [R] |
| Active sibling sessions seen | Field Settings (Codex), Workflows and Schedules, Onboarding (ports 8070/3070, sentinels 99701 + next id after 99610, migrations `2027_01_20_10*`), Help Guide (backend :8010, migrations `2027_01_21_*`, will patch registry/icons/launcher), Talent (uncommitted controller edits) [R: their progress docs] |
| **Claimed by me** | Backend port **8080**, frontend port **3080** (netstat: free) [R]. Sentinel organisations **99801-99804** (A yearly, B monthly, C paid-leave, D never turned on); `99701` is Onboarding's. Migration slot **`2027_01_22_1xxxxx`** (newest on disk `2027_01_20_090200`; others hold `_01_20_10*` and `_01_21_*`). Scratch prefix **`ms_`** (files) and **`zz_probe_ms_`** (db3 probe tables). DB-CHANGELOG rows labelled **MS-n** (last numbered row on disk is 133; take the next free number when patching) |
| Shared nine-grid files | `registry.ts`, `icons.tsx`, `access-links.ts`, `gtg-platform-services-launcher.tsx`, `platform-launcher-panel.test.tsx` are **dirty with the Onboarding session's edits right now** (Help Guide will also patch them). Mine is the **last, smallest patch**, rebased on their commits; I will build a blob from HEAD + my hunk through a private index, never reset or reformat their lines [R: git status] |
| Tools | PHPUnit lock script `D:/g2g-wpa1-work/phpunit-lock.sh` exists [R]; Chromium in `D:\dev\.cache\playwright` (`chromium-1248/1255/1259`) [R]; Unslop skill files at `~/.claude/skills/unslop` (SKILL.md, references, scripts) [R]; impeccable skill present, its detector binary `~/.impeccable` **absent** (design audits by critique only) [R]; XAMPP MariaDB binaries at `C:\xampp\mysql\bin` (private MariaDB lane for FIND_IN_SET and lock tests) [R]; the shell is Git Bash with the PowerShell tool also available [R] |
| Saved verbatim | The six explorer reports and the two cold reviews are in `_evidence/explorers/01..08-*.md` [R] |
| Plan corrections already found | Reviewer + my checks: db3 is live (no rehearsal copy); `getTotalDays` has several callers (payslip `:2195`, monthly create `:2892`); no employee-category column; launcher service line is `:141` not `:162` [V] |

## 3b. Phase 1 results so far (21 Dec 2026, dev only, SELECT-only [R])

Scripts (re-runnable): `_evidence/ms_probe_dev.php` -> `_evidence/p1-dev-probe-20261221.md`; `_evidence/ms_golden_master.php` -> `_evidence/golden/gm-dev-20261221.json`.

- **Dev is MariaDB 10.11.9, strict** (db3 is 10.1.48 non-strict). App timezone is UTC. `tenant_setting` has **0 rows** on dev: nothing to migrate, no `org.*` / `ms.*` / `payroll.*` key in use. `payroll_month_locks` has 0 rows. None of `g2g_ms_policy_version`, `hrms_leave_ledger`, `g2g_ms_leave_stamp` exists (good: no clash).
- **Leave data on dev is thin:** leave types in 4 organisations (3: 10 types, 7: 3, 6: 2, plus sentinel 99501: 14); allocation exists only for 2026 in organisations 3 (15 employee-level rows), 7 (282 employee-level rows), the sentinel 99501 (14 rows) and for 2025 in organisation 6 (12) and 3 (1). Leave requests exist in organisation 3 (40, all pending), 6 (3, two with NULL `chargeable_days`) and the sentinel (2). Two requests have a NULL status. **The payroll-counting impact on dev is 2 pending rows in one sentinel organisation; the real impact is on db3 (read-only measurement still to run).**
- **Schema facts:** `hrms_emp_leaves` has `deleted_at`, FKs to `tbluser`, `hrms_leave_types`, `hrms_departments`, `school_setup`; status enum (`approved, pending, rejected, cancelled, approved_lwp, sent_back`), nullable. `hrms_leave_allocation.year` is `year(4)`, `value decimal(6,2)`. `hrms_weekdays` HAS `sub_institute_id` on dev (MS-013 is about the migration file, not dev). `tenant_setting` unique key is (tenant, key). Existing FKs on those tables mean new tables avoid FKs (DB-RULES) but must not break these.
- **No "Employee category" field exists yet** in `tblcustom_fields` on dev: the category scope needs the Field Settings field created first (Stage A treats category as present-but-empty until an organisation defines it).
- **Golden master recorded: 232 rows (174 payroll-day rows for tenants 3, 6, 7 over Jul-Dec 2026, 58 balance rows for 2025 and 2026), 0 error rows, re-run compares IDENTICAL, 46 non-zero payroll-day rows.** Git HEAD at recording: `cb4376e15`. A richer golden master over sentinel organisations is recorded after they are seeded (Phase 3).
- `getTotalDays` and `balancesForEmployee` are read-only functions callable without a server (`new Request([...])` + tenant id; the same way `monthlyPayrollCreate` calls it, `PayrollController.php:2886-2892`).

## 4. Findings register

Seeded from the plan (Part 8): MS-001 .. MS-037. Statuses are kept here as they change. Format: ID | severity | finding | status | proof.

| ID | Sev | Finding | Status |
|---|---|---|---|
| MS-001..037 | see plan Part 8 | seeded | OPEN (none resolved yet) |

## 5. Modified files and components

None yet. (Only new files under `docs/platform-services/master-setup/`.)

## 5. Modified and created files (21 Dec 2026, nothing committed yet)

**New, hp_erp (mine):** `database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php` (run on DEV [R], shape saved in `_evidence/p3-show-create-g2g_ms_policy_version-dev.txt`); `2027_01_22_100100_add_master_setup_menu_row.php` (run on DEV [R]: menu id 523, status 0, 33 administrator grants with all four rights); `app/Domain/MasterSetup/{Scope,Version,PolicyException,PolicyStore,Resolver,Resolution,SubjectFacts,DbSubjectFacts,Impact,ScopeLabels,TenantClock,MasterSetupAudit}.php`, `Registry/{Area,SettingDef,AreaRegistry}.php`, `Areas/LeavePolicyArea.php`, `Access/{MasterSetupActor,MasterSetupActors,MasterSetupRights}.php`; `app/Domain/Audit/Catalogue/MasterSetup.php` (auto-loaded by glob); `app/Http/Controllers/Api/MasterSetup/MasterSetupController.php`; `app/Providers/MasterSetupServiceProvider.php`; `routes/master_setup.php` (8 routes under `/api/platform/master-setup`, verified with `route:list` [R]); `config/master_setup.php`; `tests/Unit/MasterSetup/{PolicyStoreTest,ResolverTest}.php` (20 tests, 71 assertions, green [R]).
**Shared file patched (mine, one line):** `bootstrap/providers.php` (+ `MasterSetupServiceProvider`). It was clean before [R].
**Evidence (mine):** `_evidence/ms_probe_dev.php`, `p1-dev-probe-20261221.md`, `ms_golden_master.php`, `golden/gm-dev-20261221.json`, `tools/ms_extract_reports.py`, `explorers/01..08`.
**Written by agents (agent-read until I check):** `_evidence/oracle/*` (71 cases pass in Python).
**Not touched:** every file of another session. Patches still owed to shared files, last and small: g2gv0 `registry.ts`, `icons.tsx`, launcher, `use-platform-services-access.ts`, `services/platform/access.ts`, launcher panel test (all currently dirty with the Onboarding session's edits); hp_erp `DB-CHANGELOG.md` rows.

## 5b. Verified facts found while building
- `AiController::handle()` turns ANY `RuntimeException` into HTTP 422 with its message; `PolicyException` overrides `handle` in my controller to keep its own status (401/403/404/422) and its per-field messages.
- `MenuRight::can()` prefers the correctly stamped row, falls back to a legacy NULL-stamped one (read `app/Support/MenuRight.php:43-54`).
- The dev app database is `mysql` @ 202.47.117.220 / `hp_erp` (MariaDB 10.11.9, strict) [R: tinker]; db3 is never touched without the gate in section 2.

## 9. Build tracks (briefs are in `briefs/`; at most 3 agents at once; agents never start agents and never commit)

| Track | Brief | Owns (files) | State |
|---|---|---|---|
| Spine (me) | n/a | `app/Domain/MasterSetup/**`, routes, controller, migrations 100000 / 100100, tests/*/MasterSetup | built, committed `720eb5d8b`; later additions (timeline, turn-on endpoints) uncommitted |
| 1a pure engine | `briefs/track-1a-engine-pure.md` | `app/Services/Leave/Policy/{AccrualPolicy,LeaveAccrual,LeaveRules,LeaveCycle,LeavePreview}.php` + tests | **DONE, committed `cf1888367`** (313 tests / 316,227 assertions green, I re-ran them; 71 oracle cases + 17 engine-start cases + timeline; 1,500 random 15-year cases agree with the Python oracle; 12 of 13 mutants caught, the 13th is equivalent). Joining date column = `tbluser.joined_date` |
| 1b engine core | `briefs/track-1b-engine-core.md` | migrations 100200 (ledger) / 100300 (stamps); `LeaveLedger, LeaveStamps, LeaveEngineSwitch, LeaveBalance` | **DONE, committed `fab091941`**; migrations run on DEV (shapes in `_evidence/p3-show-create-ledger-and-stamp-dev.txt`); 65 tests |
| 1c integration | `briefs/track-1c-integration.md` | patches to `LeaveRequestApiController`, `LeaveAnalyticsService`, `ResolvesLeaveContext`, `MyHrController`, allocation writers, attendance overlays, `MeDashboardService`, `LeaveSummaryReportController` | **DONE, committed `4134a5a28`**: 548 tests green in the combined run (I re-ran), golden master IDENTICAL, 20 mutations caught; creates `LeaveEngineWiring` which makes the Leave policy screen appear. Left alone and written in `LeaveEngineWiring::LEFT_ALONE`: `HritSources`, `leaveEncashmentController`, `Journeys/Hrms.php`, the fixed-30-day dashboards, cascade-cancel of half a split request, `HrmsController` 1176/2342/2583 |
| 2 payroll + side doors | `briefs/track-2-payroll-and-side-doors.md` | `PayrollController` (guarded), `LeaveAuthorisationController`, `ApplyLeaveController`, `LeaveCountingPolicy`, `PayrollLeaveCountFrom` command | **DONE, committed `4ac8cfb7e`**: 55 tests green; golden master IDENTICAL (re-run by me after my last edit). I reviewed the diff of `getTotalDays`: the unconfigured path is today's code (guard always true); the leave query now uses bound values and checks the employee belongs to the organisation |
| 3 front end | `briefs/track-3-frontend.md` | g2gv0 `app/platform-services/master-setup`, `components/domain/master-setup`, `services/platform/master-setup.ts`, `hooks/use-master-setup.ts`, `lib/master-setup`, `types/master-setup.ts` | **BUILT, NOT COMMITTED** (g2gv0 is commit-last: shared registry hunks go with it, see section 8). 154 tests green (re-run by me), eslint clean, 7 of 7 mutations caught; first real-browser look at 1440 and 390 px done, no console errors |

**Engine design as built (decided 21 Dec after the cold review and the oracle):** recompute on read; nothing about grants is stored. A balance is `LeaveAccrual::compute(timeline, join, exit, usage, asOf, fyStartMonth, start)`; `timeline` = `Resolver::timeline` (the policy in force on each date for THIS person; a change saved for another department never splits it); stored (append-only `hrms_leave_ledger`): `opening` (written once at turn-on = today's legacy remaining), `adjust`, `encash` (writers only); each decision is stamped in `g2g_ms_leave_stamp` (version + paid / unpaid split). **Turn-on is TODAY only**; no projection into `hrms_leave_allocation` while on; at TURN-OFF the engine writes employee-level allocation rows so the old code shows the same remaining. The split of a request into paid and unpaid happens at APPROVAL, by dates, into an `approved` row and an `approved_lwp` row (payroll already reads `approved_lwp` by date).

**LIM-1 (honest limit):** a person's department / category is read as it is now for every date asked, so a person who MOVES department between two reads has the earlier days re-resolved under the new department's policy. Policy edits never rewrite history (versions are append-only and timeline-resolved); assignment moves can. Fix when needed: freeze each closed leave year (a `close` ledger row). Reported to the owner in the final report.

**Resolver additions (mine, tested, 22 tests):** `PolicyStore::startDates`, `Resolver::timeline`.
**Controller additions (mine, tested, 24 feature tests):** `GET /areas/{key}/live-preview`, `POST /areas/{key}/turn-on`, `POST /areas/{key}/turn-off` (generic: any area with an on / off implements `turnOnPreview / turnOn / turnOff`; the test area proves the path).
**Shared g2gv0 patches (mine, in the working tree now, NOT yet committed because the files also hold the Onboarding session's uncommitted edits):** `packages/platform-services-core/src/registry.ts` (+ entry `platform.master-setup`), `lib/platform/icons.tsx` (+ `BookOpenCheck`), `components/shell/gtg-platform-services-launcher.tsx` (+ `case 'master-setup'` with `fields-configuration`), `lib/ui-regression/platform-launcher-panel.test.tsx` (the Setup column may hold 8 rows: decision D8). 31 launcher / registry tests pass. At commit time: build each blob from HEAD + my hunk only, through the private index.

## 9b. Findings added since the plan (agent-read unless marked)

MS-038..045 are in `01-REQUIREMENTS-CHECKLIST.md` section 11.2 (scheduler hold on `leave.escalate`; two document config stacks; orphaned GTM forecast code; role literals `['admin','hr']`; PF base; Intelligence thresholds env-global; education stop words in account dedupe). Added by `p1-leave-readers-writers.md` and my own checks:

| ID | Sev | Finding |
|---|---|---|
| MS-046 | **H (security; not Master Setup's to fix; REPORT TO THE OWNER)** | g2gv0 `app/api/mcp/queryBusinessData/route.ts` accepts a POST with no authentication of its own (**V**: read in full) and runs 14 leave-analytics SQL queries (`lib/mcp/server/sql/*`, six files, **V**: zero `sub_institute_id` predicates) across every organisation: per-employee leave frequency, days consumed, department burden. The Next proxy's cookie check is described in its own comment as "mock auth" (**V**). Whether the MCP server behind it (`MCP_SERVER_URL`, default `localhost:3400`) is deployed and reachable is **U**. Its CTE (`WITH`) cannot run on db3's MariaDB 10.1 (A) |
| MS-047 | M | A fourth leave-balance implementation exists outside Laravel (the MCP SQL above) and dashboards assume 30 days for everyone (`AttendanceDashboardApiController.php:335`, A) |
| MS-048 | M | A rejected or sent-back leave overlapping a holiday or Sunday still cuts the paid-holiday count in payroll (`PayrollController.php:4066-4073`, not status-gated; A) |
| MS-049 | M | `HrmsLeaveController::store` "All" branch uses allocation row ids as department ids; `update` / `destroy` have no tenant predicate (A) |
| MS-050 | L | `LeaveImport` class is missing, so legacy leave import 500s (A) |
| MS-051 | L | `Traits/Helpers.php:82-99` year pickers end at 2025: legacy leave summary, apply and payroll-deduction cannot select 2026 (A) |
| MS-052 | M | `hrms-general-setting/store` (the only writer of `sandwich_leave`, `half_days_allowed`, `sat_late_day`) is reachable by `executive` and `auditor` roles (`routes/hrms.php:158,197-198`, A) |
| MS-053 | M | `LeaveAuthorisationController`, `LeaveReportController`, `leaveEncashmentController` take the tenant from request input when `type=API` (A) |
| MS-054 | M | The platform's `AiController::handle()` returns the message of any `RuntimeException` to the caller, and a `QueryException` IS one: any platform controller that does not override it can show SQL and table names (**V** in a Master Setup test; mine overrides) |
| MS-055 | L | Field settings' `ActorFactory::forUser` reads `X-AI-Institute-Id` although its docblock says it never reads a header (**V**) |
| MS-056 | L | A payroll one-off earning path exists (`hrms_emp_payroll_deduction` folded into `total_payment`, `PayrollController.php:2959-2995, 3007-3073`) with traps: the head must already be in the employee's structure, `day_count = '1'`, zero paid days zero it out, Jan-Mar needs year + 1, its year picker ends at 2025, the write ignores the month lock (A). Encashment can use it (see `p1-encashment-payroll-path.md`) |

**Owner decisions still to ask (checklist section 14), asked just before the area starts:** invoice numbering series (B7); hiring stages (B8); performance rating scale (B5); probation and notice defaults (B1, B6); response / resolution clocks (B2, B9); discount approval (B11).

## 9c. Decisions and findings from reviewing Track 2 and building the provisioning hook (21 Dec)

- **Pending leave is INERT in a corrected payroll month** (my decision while reviewing the diff): Track 2 first left `pending` in the list of statuses that still cut a holiday or Sunday, which would have made a leave nobody had approved cost a paid day. Removed; the test that pinned the old behaviour now pins the new one. Today (no setting) a pending leave on a holiday is net zero, unchanged.
- Track 2 deviations I accept: the organisation predicate is "the employee belongs to the organisation" (not the leave row's own stamp: live has a row stamped with another organisation, F-136, and a row-stamp predicate would silently drop it from pay); `payroll.leave_count_from` is read and written directly in `tenant_setting` (TenantSettings ignores keys outside its allowlist); `--apply` refuses a month before the current one. Left undone on purpose (would lock out delegates and mobile approvers): approver permission, scope, self-approval and chain on the legacy approve endpoint.
- **One existing test fails and is not mine**: `AuditChangeFloorTest::test_a_create_names_the_record...` (HolidayApiController); it touches none of my files; the audit floor files are being edited by another session.
- **MS-057 (M, new-organisation gap, found by me):** `TenantProvisioner::seedMenuRights` seeds a new organisation only from `SchoolSetupController::DEFAULT_MENU_RIGHTS` and only for ACTIVE menu rows, and `MenuRight` has no role default (no row = no right). So the Administrator of any organisation created after a hidden Platform Services row was added has no right to it. Master Setup is fixed by `ProvisionRights` (administrator only) and a hook in `seedMenuRights` (**uncommitted: the file also carries the Help Guide session's own hook right beside mine; commit only my hunk when the file can be committed cleanly**). Field settings, Communication, Workflows etc. have the same gap: reported, not mine.
- **Registry entry restricted to HRMS** (`decentralizedModules: ['hrms']`): a chip that opens an empty page is a placeholder; a module is added when its first area is whole.

## 9d. 21 Dec afternoon-evening: what the first real runs showed (all fixed or recorded)

- **Sentinel organisations are seeded on dev** (`_evidence/e2e/`, session file with tokens OUTSIDE the repo at `D:/dev/ms-sessions/session.json`, 3 hours): A 99801, B 99802, C 99803, D 99804 (hand-built, rights copied read-only from real profiles), **E 99805 from the REAL `TenantProvisioner`**. Verified by SELECT: the Administrator of every one of the five holds all four rights on the Master Setup row, stamped with its own organisation id (E proves the provisioning hook works against the real database); HR holds none. The real payroll code returns exactly the hand-derived numbers (26 payroll days for Priya / Ravi / Meera, 0 for Karan, prorated BASIC 45,067 = 52,000 x 26/30).
- **Bug found by reading the front end against the server (fixed, tested):** the screen addresses the whole organisation as `scope_id: 0`; the server accepted only an empty string, so every organisation-wide save from the screen would have been refused. `Scope::normaliseId` now treats '', null, 0 and '0' as the whole organisation; anything else is refused.
- **Found while reading the engine against the owner's Org A example (Track 1d launched):** turn-on opened everyone at today's OLD remaining balance, which for an organisation that never configured leave allocation is 0, so "21 days a year" would show 0 until April. The administrator now chooses at turn-on: "the days people have left now" or "the new rules, as if they had applied since the leave year began" (default = the second when the organisation has no old allocation).
- **Wording problem found in the real page (to fix after 1d):** the page shell shows a "Live" chip (the service is built) beside our own state chips "Not live" / "Live from 1 Apr". Two different "Live" on one screen. Rename ours to "Not turned on" / "On from 1 Apr".
- **Turn-on date picker removed:** the dialog offered "today or a later day" but the engine refuses anything but today (the opening balance is today's); the dialog now says it starts today.
- **The sentinel seed gap (agent-flagged, confirmed):** nobody can approve leave until `GET /api/leave/roles` has run once for the organisation (it creates the role table with its defaults). A real administrator does this by opening Leave Configuration > Roles & Access; the scenario script does the same call. Recorded as MS-058 (L): the approve permission depends on a table that is created lazily by a read.
- **Browser set-up facts (so they are not rediscovered):** use the shared dev server `http://localhost:3000` (never 127.0.0.1) and redirect the page's API calls from `http://127.0.0.1:8000` to MY back end `:8080` (the shared :8000 rejects a sentinel token); `_evidence/browser/ms_browser_lib.cjs` does it. The first visit to a new route compiled for over 120 s.
- **Provisioner:** my hook is committed `fd0599ea0` as a hunk-only commit with `_evidence/tools/ms_commit_hunks.py` (builds the blob from the committed text + my replacement, so the Help Guide session's uncommitted line in the same file is untouched). Field settings had already committed the same pattern (`FieldsProvisionRights`). The same tool is for the g2gv0 shared files.
- **Commits so far (Milan-2, none pushed):** `720eb5d8b` spine, `cf1888367` engine + docs, `4ac8cfb7e` payroll + side doors + ProvisionRights, `fab091941` engine core + sentinel scripts, `fd0599ea0` provisioner hunk, `4134a5a28` integration.

## 6. Issues and their solutions

| # | Issue | Solution |
|---|---|---|
| I-1 | Sub-agent transcripts: `tasks/<id>.output` files are empty; the real transcripts are `~/.claude/projects/.../subagents/agent-<id>.jsonl` | Extracted the longest assistant message of each with `_evidence/tools/ms_extract_reports.py` (copy of the scratch script) |

## 7. Testing and verification results

None yet. Gates are listed in plan Part 7.

## 8. Next steps (RESUME HERE; updated 21 Dec 2026 ~14:10)

**State (older text, see 9d for the latest):** 4 commits on Milan-2 (`720eb5d8b` spine, `cf1888367` engine + docs, `4ac8cfb7e` payroll + side doors; nothing pushed). Running agents (check `ListAgents` / their reports): **1b** engine core (ledger, stamps, `LeaveEngineSwitch`, `LeaveBalance`, turn-on / off), **3** front end (g2gv0 new files), **4** sentinel seed + cleanup scripts. Briefs: `briefs/track-*.md`. Uncommitted of mine: the g2gv0 registry / icons / launcher / launcher-test patches (shared with the Onboarding session's uncommitted edits), the `TenantProvisioner` hook (shared with the Help Guide session's hook), this progress file.

**Order from here (each step: review the agent's files and re-run its tests MYSELF before trusting it):**
1. When 1b reports: read its files; run `bash /d/g2g-wpa1-work/phpunit-lock.sh tests/Unit/MasterSetup tests/Feature/MasterSetup`; run migrations `2027_01_22_100200_*` and `100300_*` on DEV only (`php artisan migrate --path=<file> --force`, one at a time; save `SHOW CREATE TABLE` to `_evidence/`); then launch **1c** (`briefs/track-1c-integration.md`). Once `LeaveEngineSwitch` exists the Leave area becomes visible: that must only happen when 1c's patches are in (the engine obeyed by the real screens). If 1b lands first, keep the area hidden by NOT committing `LeaveEngineSwitch` until 1c is green, or accept a short window on dev only.
2. When 4 reports: `php -l`, run the seed on DEV with a session file OUTSIDE the repo (`D:/dev/ms-sessions/session.json`), check the manifest, run the cleanup dry-run, then keep the organisations for the browser proof (remove at the end).
3. When 3 reports: run its node tests + `tsc` on its files; start the backend on **8080** (`php artisan serve --port=8080`, single-threaded: probes sequential) and the front end on **3080**; open the screens in Chromium (`D:\dev\.cache\playwright`, token + cookie injection per the `g2gv0-browser-test-auth` note; `127.0.0.1` vs `localhost` matters); look at them at 1440 / 1024 / 390 px; apply Unslop / impeccable (critique) / web-design-guidelines; fix.
4. The leave end-to-end through the real browser for A, B, C, D, E (plan Part 7, scenarios 1-9), reading rows back from the database; golden master compare; isolation checksums; endpoint matrix; mutation proofs; two-process concurrency script; MariaDB private lane for `FIND_IN_SET`.
5. Patch the existing Leave Configuration tabs (Leave Types quota / carry-forward, Entitlements grid) to show "Managed in Leave policy" and go read-only when the API says `engine.on`; add the "Leave policy" tab to `leave-configuration/page.tsx` mounting the same component (new files + one small edit; `HolidayCalendarTab.tsx`, `use-leave.ts`, `services/hrms/leave.ts` are another session's).
6. Encashment (a real payroll path exists, see `_evidence/p1-encashment-payroll-path.md`): policy fields + request + approval + `encash` ledger row + an earning through `hrms_emp_payroll_deduction` (mind the traps). Whole or absent: do not show its settings until all of it works.
7. Commit the shared g2gv0 hunks ONLY (build each blob from HEAD + my hunk; helper to write: `_evidence/tools/ms_commit_hunks.py`), the `TenantProvisioner` hunk likewise; DB-CHANGELOG rows (next free number after 133, label `MS-n`) by patch.
8. db3 (owner answer: dev and db3 together with safeguards; db3 is LIVE): for each of the four migrations in order, `zz_probe_ms_*` scratch table first, then the real file with `--database=live --path=...` one at a time, SELECT-check, record in DB-CHANGELOG. The engine stays OFF for every organisation (no `ms.leave.engine` row is written anywhere on db3). `payroll:leave-count-from` is NOT applied; produce its dry-run impact report from db3 READ-ONLY for the owner. Never push or deploy.
9. Stage B (ranked order in `01-REQUIREMENTS-CHECKLIST.md` section 13) as time allows, each preceded by its owner question (section 14); each area closes on reader + screen + flip test + browser pass or is written BLOCKED.
10. Final: `01-REPORT-GUJARATI.md`, `02-DECISIONS-GUJARATI.md`, `03-USER-GUIDE-GUJARATI.md` (exact URLs, role to log in as, buttons, expected results), the K12 map, the checklist, `_evidence/`; say plainly which human gates (five unaided people, the owner's walkthrough) have NOT been run; tell the owner about MS-046 (unauthenticated tenant-blind MCP leave route in g2gv0), MS-057, LIM-1; one-line percent status in every message.
