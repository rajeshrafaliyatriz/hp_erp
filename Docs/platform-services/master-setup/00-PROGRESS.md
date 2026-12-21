# Platform Services > Master Setup: progress file

> Living log. Read this first after any reset, then `_original/TASK-AS-PASTED.md` (the owner's exact words and his 11 rules), then `PLAN-APPROVED-2026-12-21.md` (the approved plan: four answers, rewritten prompt in Part 2, architecture, UX, phases, findings MS-001..037, defaults D4..D15). Tags: **V** read in source by me, **R** ran by me, **A** agent-read, **W** web, **U** unverified.

## 0. Where we are (updated after every step)

| Phase | What | State |
|---|---|---|
| Plan | Six explorers, two cold reviewers, owner's three answers, plan approved 21 Dec 2026 | DONE |
| 0 | Verify, claim, preserve | DONE (section 3) |
| 1 | Raw evidence (dev SELECT-only, golden master, reader inventory, checklist, K12 map, encashment path) | IN PROGRESS: dev probe DONE, golden master DONE (below); 3 evidence agents running (leave readers + encashment path, checklist, Python oracle) |
| 2 | Decisions | answered (see section 2); new ones asked in Gujarati before the first migration |
| 3 | Design direction + the spine (registry, store, resolver, API, audit, rights, shell) | IN PROGRESS: backend spine written + 20 unit tests green + table and menu row on DEV (section 5); API feature tests, front end shell, launcher patch, wireframe still to do |
| 4 | Three parallel tracks (engine, calendar + payroll fix, front end) | Track 1a (pure engine, 71 oracle cases) RUNNING |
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

## 6. Issues and their solutions

| # | Issue | Solution |
|---|---|---|
| I-1 | Sub-agent transcripts: `tasks/<id>.output` files are empty; the real transcripts are `~/.claude/projects/.../subagents/agent-<id>.jsonl` | Extracted the longest assistant message of each with `_evidence/tools/ms_extract_reports.py` (copy of the scratch script) |

## 7. Testing and verification results

None yet. Gates are listed in plan Part 7.

## 8. Next steps (resume here)

1. Write `CONTRACT.md` for the Phase 1 research agents and launch them (at most 3, never agent-starts-agent, they write only to `_evidence/` files they are told).
2. Me, in parallel: read-only dev probes (leave data shape, weekdays / holidays, tenant_setting, salary data, payroll_month_locks), then the golden master of `getTotalDays` and balances for sentinel employees.
3. Requirements checklist (`01-REQUIREMENTS-CHECKLIST.md`) and K12 coverage map (`01b-K12-COVERAGE-MAP.md`) posted to the owner.
4. Then Phase 3: design direction + wireframe, spine migrations (dev, then db3 after tests + `zz_probe_`), resolver, API.
