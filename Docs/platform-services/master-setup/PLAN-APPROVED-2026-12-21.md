# Platform Services > Master Setup: the deeper version, then the build

> FINAL DRAFT for approval (21 Dec 2026). Built from six read-only explorers, two cold reviewers who attacked the first draft (their changes are folded in), my own source re-checks, eight web searches, the earlier approved plans of Field Settings / Communication / Audit Log, and your three answers. Nothing outside this file has been changed. No database was queried.

## Context

You pasted (1) your 4-question template ("deeper, not bigger"), (2) your 11 standing execution rules, and (3) a 12-section task: add **Platform Services > Master Setup** (nine-grid launcher, plus a module slice in the down-arrow strip); study the K12 Master Setup; find every organisation-specific policy across all modules of g2gv0 and hp_erp; build one dynamic, tenant-isolated, effective-dated system whose settings **actually change the business process** (your example: leave, with Org A yearly 21 days, Org B monthly 2 days, Org C a paid-leave policy); use real design skills; test end to end through the real frontend; explain everything in simple Gujarati. This plan answers the four questions (Part 1), rewrites the prompt "deeper, not bigger" (Part 2), then gives evidence, architecture, screen, execution and proof. Your 11 rules stay as pasted; the rewritten prompt replaces only the task text.

Tags: **V** read in source by me. **A** agent-read, not re-checked by me. **W** web-search result. **U** unverified. **R** found by a cold reviewer and then confirmed by me.

---

## In one minute

- **The finding that shapes everything:** settings get *stored and shown* but nothing *reads* them. K12 stores a leave `carry_forward` flag, approval-workflow rows and role permissions that no code consumes (A). Ours is the same: `carry_forward` has no behavioural reader (**V**: only the config API, the audit catalogue and an AI data source read it), and the organisation calendar keys (`org.working_days`, `org.financial_year_start_month`, formats) are stored while the settings API itself reports `enforced:false` (A). A Master Setup that only adds forms would repeat that failure. So the design's spine is a **"no setting without a reader" rule, enforced by a test**.
- **K12's "Master Setup" is a navigation category, not a settings system (A):** ten fixed category tabs over per-screen tables, no typed store, no effective dates, no history; some master rows are ignored by the very calculation they describe. Borrowed: navigation as data, server-side visibility, a derived "is it set up?" status, the audit log with old / new values. Not borrowed: its storage.
- **Leave today:** balance is computed on read (allocation number minus used days); no accrual, proration, rollover or encashment exists; `LTY001` / `LTY009` are special-cased by string and entitlement is capped at 180 (**V**); entitlement 0 means unlimited (A). Payroll treats `pending` leave as paid, ignores `deleted_at` (withdrawn leave is paid) and never reads the leave type (**V** `PayrollController.php:4020-4057`). Two legacy endpoints skip every check (A). Leave, attendance and payroll use different working weeks (A).
- **What I will build (additive, strangler-style, existing behaviour pinned first):** a small **registry** in code (every setting names the code that reads it), **one versioned store** (append-only, effective-dated, scope = organisation / department / employee category / employee), **one resolver** ("which policy applies to this person on this date, and why"), **adapters** over stores that already exist (`tenant_setting`, the Holiday and weekly-off tab, Workflows, Field Settings), and a **leave engine that computes accrual on read from the policy versions and stores only decisions** (opening, carry-in, expire, encash, adjust) so history cannot change. Master Setup is a **hub**: Workflows, Field Settings, Roles & Permissions and Communication stay the editors of what they own.
- **What "done" means (answering the "no partial work" rule):** an area is *whole or absent*. It appears in the product only when its reader, screen, flip test and browser pass are all green. "Queued" is never a result; a row ends only as **DONE-and-verified, NOT-APPLICABLE (reason) or BLOCKED (named decision, owner or other session)**. The run is not reported complete while any row is queued; if the session ends first, the handover carries the exact queue and the status line says "IN PROGRESS, n of N areas complete". Only you can stop the queue.
- **Order:** Stage A = spine, **leave year and calendar**, **leave policy end to end** (allocation, apply, balance, approval, attendance overlay, payroll via existing LOP rows, carry-forward, encashment as far as a real payroll path exists), then Stage B = the other areas in ranked order until the queue is empty or the session limit hits. The census finds about 35 areas; Field Settings closed 31 of 212 rows, so I am not promising all in one session, I am promising nothing half-done.
- **Your three answers (21 Dec), built in:** database = **dev and db3 together, with safeguards**; employee category = **a Field Settings "Employee category" dropdown**; payroll leave-counting bug = **fixed for all organisations** (so I add a guard: only from the next payroll month, past months and payslips unchanged, plus an impact report before you deploy).
- **After you approve:** Phases 0-8 (Part 6), at most three agents at once, nothing pushed or deployed, stop at the end for your word.

### What the two cold reviewers changed (both read the first draft cold; I re-checked their strongest claims)

| Change | Why (evidence) |
|---|---|
| Stored accrual ledger replaced by **compute-on-read accrual + stored decisions** | Balance is derived on read by design (`LeaveRequestApiController.php:905-908`); apply allows anything when entitlement is 0 (`:347`), so a not-yet-run accrual job would silently switch enforcement off (R) |
| **Opening balance, turn-on and rollback** specified | Tenant 6 allocated for 2025 and never rolled forward (`MeDashboardService.php:673-682`); turning on without an opening row would double-count or restart enforcement (R) |
| Calendar adapter targets the **existing weekly-off and holiday tab** (`hrms_weekdays`, `hrms_holidays`); attendance and payroll counting are **not** unified in Stage A | Four working-week stores exist; making `org.working_days` the authority changes chargeable days (tenant 6 would get 7) and pay (R) |
| **db3 is live**: no "rehearsal clone" | `DB-RULES.md:71`: "db3 (live) is the only MariaDB 10.1, so there is no separate rehearsal copy" (**V**) |
| "One payroll call site" withdrawn | `getTotalDays` is called by the payslip (`:2195`, which recomputes LOP) and the monthly create (`:2892`); the monthly report counts days separately (**V** for the call lines) |
| One scope-keyed version table instead of policy + version + assignment | Three entities where one meets every stated requirement (R) |
| No `ALTER` on `hrms_emp_leaves`; LOP via existing `approved_lwp` rows; stamps in a side table | Hot table; payroll already understands `approved_lwp` (`:4057-4062`) (R) |
| Concurrency, timezone, id-validation and MariaDB test-lane added | No transaction around apply (`store()` only transacts at `:962,1026,1080`, **V**); app timezone is UTC (A); PHPUnit runs on in-memory SQLite (A) |
| Screen redesigned to **four regions** with an explicit live / not-live state | The first draft had nine regions and a hidden engine switch (R) |
| "21 days" must have **one editor** | Quota and carry-forward also live on Leave Types and the Entitlements grid (A) |
| "Category" scope needs a source | No employee-category column exists on the employee table (**V**: migrations only show job-posting `employment_type`) |

---

## Part 1. The four answers

### 1. What a top professional would do here that you are not asking for

| # | They would | Why here (evidence) |
|---|---|---|
| 1 | **Make "no setting without a reader" a failing test, before the first form.** Every setting names its reader; a generated test flips it and asserts behaviour changes. | K12 and ours both store unread settings (above). `sla_hours` on tasks is "informational for now" (A). |
| 2 | **Pin today's behaviour, then change it.** A golden master of leave balances and payroll day counts for sentinel employees before any edit. | No test covers balance computation, `LeaveDayCounter`, payroll day counting or encashment (A). |
| 3 | **Treat a policy as versioned, effective-dated data**, so a change can never rewrite history; stamp every decision and every leave request with the version that produced it. | Workday: absence components effective-dated, proration options named (W). SAP: accrual rules over time accounts, carry-over limits (W). Odoo: accrual plan levels, frequency, caps, carry-over expiry (W). |
| 4 | **Dry-run and shadow before switching an organisation over**: preview computed by the same function the engine uses; a per-person "old balance vs new balance" report that must show zero unexplained differences before "turn on" enables. | Admin-UX guidance: show what will change and who is affected before apply (W). Our D1 menu-rights shadow mode is the in-house precedent (memory). |
| 5 | **Close the side doors first.** | `leave-authorisation-store` updates by id only, skips permission, scope and chain, returns inside its loop; `leave-apply` writes no chargeable days so legacy leave never reduces a balance (A). |
| 6 | **Test concurrency and the real database engine, not just SQLite.** | `store()` checks overlap and balance then inserts with no lock (A); `applyDecision` has no `status='pending'` predicate (A); live is MariaDB 10.1 non-strict, dev 10.11 strict (**V** DB-RULES). |
| 7 | **Treat law honestly: presets are labelled examples, never hardcoded legal defaults.** | Factories Act s.79 = 1 day per 20 worked, factories only, Maharashtra amends the threshold (W); the leave-encashment tax exemption moved Rs 3 lakh -> 25 lakh on 1 Apr 2023 and may be renumbered under the Income-tax Act 2025 (W, unconfirmed); Shops-and-Establishments rules are state-wise (U). Tax treatment stays in payroll, not Master Setup. |
| 8 | **Operate it.** | Per-organisation turn-on / turn-off that is real (legacy projection kept in step), every save through the Audit Log's real `Audit::event()` (org settings write only a floor row today, A), idempotent decision rows. |
| 9 | **Test the screen on people who did not build it**, and say plainly when a gate has not been run by a person. | Your rule: a first-time non-technical person must finish unaided. Field Settings' human gate was never run. |

### 2. The rawest material they would start from

| Digested | Rawest | What it already showed |
|---|---|---|
| The leave screen's tabs; K12 menu seeds | Rows of `hrms_leave_types`, `hrms_leave_allocation`, `hrms_emp_leaves` (NULL `chargeable_days` = legacy-created), `hrms_weekdays`, `hrms_holidays`, `tenant_setting`, `employee_monthly_salary_data`, `payroll_month_locks` on **dev** (SELECT / SHOW only); db3 read-only per your answer | Not read yet (Phase 1). |
| "Leave is computed correctly" | A frozen-month **golden master** of `getTotalDays` and `balancesForEmployee` for sentinel employees | `PayrollController.php:4020-4057`: pending counted, no `deleted_at` filter (**V**). |
| "Accrual works like Workday / SAP / Odoo" (blogs) | Odoo's open-source `hr.leave.accrual.plan` / `.level` code and docs examples; Workday absence admin guide; SAP accrual-rule and carry-over pages; Oracle "Options to Define Accrual Plans" | W: all agree on plan + level + frequency + proration + cap + carry-over limit + expiry + effective dating. Primary pages still to be read. |
| "What the law says" | indiacode.nic.in text of the Factories Act s.79, the Gujarat Shops and Establishments Act, the Maternity Benefit Act, the Income-tax Act 2025 (encashment) | W: s.79 only; the rest U. |
| "K12 has a Master Setup" | K12 route registry, `fees_menu_categories` seeds, `master_setup_select`, leave controllers, `AUDIT/14_MASTER_ISSUE_REGISTER.md` in both repos | A: navigation layer; 188 of 827 tables have no tenant column, leave tables included. A K12-to-ours **coverage map** is a Phase 1 deliverable. |
| "The design skills are installed" | Each skill's own files; `docs/frontend/design-tokens.md` | Skills listed this session (V); impeccable's detector binary was missing on 15 Dec (re-check). |
| "A person can do it" | A cold Playwright run with goal cards now; five real people later | Nothing yet; the human gate is reported NOT RUN until a person does it. |
| Agents' reports | The source lines they cite | Every explorer claim used in the build is re-checked first. |

### 3. The specific methods and tools

- **Wiring ledger:** registry (area, setting, type, bounds, default, readers). `php artisan master-setup:wiring` writes a CSV (setting, reader `class::method`, test). A data-provider test sets each setting to two values and asserts the reader's output differs; a setting with no reader fails the build. (Fixtures are bespoke per reader; the *rule* is generic.)
- **Golden master + property tests:** invariants over seeded random cases: accrual is a pure function (same input, same output); carry-forward never exceeds its cap; balance never below zero unless the policy allows; a policy change on date D alters nothing before D; decision rows are idempotent.
- **Independent reference calculator:** a short Python script written from the policy text and the vendors' worked examples (Odoo docs, Workday proration table), run on the same ~20 hand-worked cases (monthly, joiner mid-month, leap year, mid-month policy change, carry cap, rehire) as the PHP function.
- **Truth table:** resolver precedence (employee > department > category > organisation > none = old path; as-of date; ended override; parent organisation off by default), run against the resolver and against a plain SQL as-of query.
- **Shadow diff:** per person, legacy balance vs engine balance for sentinel organisations; unexplained differences must be zero.
- **Concurrency:** a two-process script on dev MariaDB (two simultaneous apply, two simultaneous decisions on one request); SQLite results are labelled "not proof of MariaDB behaviour". A private MariaDB lane (XAMPP binaries, verify) for `FIND_IN_SET` and locks; 10.1 specifics proven on db3 `zz_probe_` tables.
- **Security:** an endpoint x (own, other organisation, no right, no token, foreign policy id, foreign scope id) matrix generated from `route:list`; payload validated against the registry schema (key allowlist, size cap); foreign department / employee ids refused (precedent F-101 in the leave controller); preview throttled; `composer audit`.
- **Proof the tests bite:** a mutation script in the style of `mutate_rp_backend.py` (each safeguard broken once, suite must go red, file restored byte for byte); PHPUnit through the repo's lock script (verify it exists).
- **MariaDB 10.1 safety test** modelled on `FieldsMariaDb101SafetyTest` plus the two `DB-RULES` hazards: no unique index over 191 chars without a prefix, and the first `NOT NULL DEFAULT CURRENT_TIMESTAMP` column gets `ON UPDATE` on live.
- **Browser:** Playwright with the Chromium on D: (verify), token + cookie injection from the `g2gv0-browser-test-auth` note, screenshots at 1440 / 1024 / 390 px, axe-core via `lib/agent/a11y.ts`, `scripts/dead-controls.mjs`, a settle detector, network capture to prove central and module slice call the same endpoints.
- **Design:** Unslop direction and wireframe **before** the build (credit CC BY; nine passes after), impeccable `critique` / `audit`, Vercel `web-design-guidelines`, Anthropic `frontend-design`; `docs/frontend/design-tokens.md` locks colour and type, so those Unslop passes are no-ops and spacing, icons, copy, layout and details do the work.
- **Database:** `DB-RULES.md` order; every migration dev first, then db3 after its tests pass with a `zz_probe_` scratch table first; `DB-CHANGELOG.md` rows labelled `MS-n` added by patch; before-image; tested `down()`.

### 4. What, other than you or me, shows the result is right

| Claim | Who or what decides |
|---|---|
| A first-time person can configure leave | Interim: a cold Playwright run by an agent that gets only goal cards ("everyone gets 21 days a year, 5 can carry over, extra days unpaid", "2 days every month, keep adding up to 24", "contract staff follow a different policy"). Final: five real HR / office people, unaided, recorded; reported **NOT RUN** until people actually do it |
| The engine computes the right number | The Python reference calculator and the vendors' worked examples agree with the PHP function on the same cases; hand-worked A / B / C numbers (Part 7) |
| The setting really changes the process | The wiring ledger: every setting has a reader and a green flip test |
| History is not rewritten | Database-computed checksums of decision rows, approved requests and last month's payroll numbers before and after a policy change |
| Organisations are isolated | Generated endpoint matrix, zero leaks; before / after checksums of A, B, C, D when only one is edited; mutation of each guard turns the suite red |
| Central and module slice are the same | Network capture shows the same endpoints; one row set in the database; an edit in one screen is read from the other |
| Nothing existing broke | Characterisation: JSON of adopted endpoints for an organisation not switched on is byte-identical; golden-master payroll days unchanged for months before the new rule applies |
| Concurrency is safe | The two-process script on MariaDB |
| The screens are usable, not AI-looking | Real Chromium at three widths, axe-core, dead-controls, the design skills' own audit lists before and after, a cold reviewer, then you following the Gujarati guide |
| "All modules" is true | The generated checklist; a test fails if an area exists without a row |

---

## Part 2. The rewritten prompt

(Deeper, not bigger. It replaces only the task text; your 11 rules stay as you wrote them. Section numbers of your task are mapped at the end.)

```text
Task: Platform Services > Master Setup. One dynamic, tenant-isolated place where an authorised person sets a business policy on a screen (leave first) and the real modules then obey it, with no developer, no database edit and no redeploy. A first-time, non-technical person must be able to do it from the screen alone and must see, before saving, what the change does, to whom, and from which date.

Standing rules (my 11, unchanged): plan first; progress document docs/platform-services/master-setup/00-PROGRESS.md updated after every step and re-read after any compaction, with PLAN-APPROVED-<date>.md (evidence, findings MS-nnn, defaults); verify, never assume; at most 3 agents at once, written contract, disjoint files, agents never start agents and never commit; targeted tests, no repeats of green ones; no shortcuts, mock data or inert controls. Tag every claim verified / read / inferred / unverified; an agent's report is agent-read until two of its claims are checked.

Definition of done. An area is whole or absent: it appears in the product only when its reader, screen, flip test and browser pass are green. QUEUED is not a result. A row ends only as DONE-and-verified, NOT-APPLICABLE (reason) or BLOCKED (named decision, owner or other session). Do not report the run complete while any row is queued; at a session limit write the exact queue and a resume prompt, and say "IN PROGRESS, n of N". Only I can stop the queue.

Scope. Stage A, full depth: (1) the spine; (2) leave year and calendar (financial-year start, timezone, weekly offs and holidays through the existing tab); (3) Leave policy end to end: allocation, apply, balance, approval, attendance, payroll, carry-forward, encashment as far as a real payroll path exists. Stage B, ranked, each closed on its own proof: probation and onboarding defaults, offboarding notice and clearance, priority and SLA (task + support), hiring pipeline model, performance rating scale and cycle template, capability scale and scoring bands, learning defaults and reminder / expiry windows, document governance, numbering series, CRM stage meaning and commercial approvals, outreach policy, shared lists. Master Setup is a hub: Workflows, Field Settings, Roles & Permissions and Communication keep what they own; link or embed, never copy. Deferred unless I say: payroll statutory rules (PF/PT/ESIC), tax treatment of encashment, unifying attendance and payroll working weeks, the K-12 product, currency rate tables.

1. RAW MATERIAL FIRST (re-runnable scripts in _evidence/; save the six explorer reports verbatim first). (a) Dev rows, SELECT / SHOW only: leave types, allocation, requests, weekdays, holidays, tenant_setting, salary data, payroll_month_locks; db3 read-only. (b) A golden master: today's leave balance and payroll day count, frozen months, sentinel employees. (c) The census: every setting candidate with its current reader ("stored, read by nothing" is a finding) and the complete list of leave readers and writers. (d) Primary sources: Odoo accrual model source and docs, Workday absence guide, SAP and Oracle accrual pages, the Factories Act, Gujarat Shops and Establishments Act, Maternity Benefit Act, Income-tax Act 2025, WCAG 2.2, each design skill's own files. (e) K12 (next_lms_erp, lms_k12) as reference: a coverage map of each K12 master-setup section to our area or N/A with reason. (f) The requirements checklist with the columns: module, sub-module, process, configurable, hardcoded, exists, missing, Master Setup or stays in module, effect on the process.

2. SAY WHAT EXISTS FIRST: one table of every configuration mechanism with who reads it and what breaks if it moves; check my premises and tell me where I am wrong. Decided by me on 21 Dec: dev and db3 move together with safeguards; employee category = a Field Settings dropdown; the payroll leave-counting fix applies to all organisations from the next payroll month. Every other business decision: simple Gujarati (Latin letters), a real example, your recommendation, before the first migration.

3. CONTRACT BEFORE SCREENS.
 - Registry: areas and settings in code (module and sub-module from the menu tree, plain label, unit, bounds, default, one line of help, who may edit, scopes, readers). A test fails if a setting has no reader or no flip test.
 - Store: one append-only, effective-dated version table keyed by area, scope (organisation | department | category | employee) and scope id; a version is never edited; ending an override is a new "inherit" version. Additive, MariaDB 10.1 safe, tenant column everywhere, payload validated against the registry (allowlist, size cap), every referenced id checked against the token's tenant.
 - One resolver: which policy applies to this person on this date, and why. API, preview, engine and reports all call it; no module reads a payload directly.
 - Leave: accrual computed on read from the versions (pure function, integer hundredths, organisation timezone); only decisions are stored (opening, carry-in, expire, encash, adjust) once each with a deterministic key, under a per-employee row lock; each request stamped with the version and its paid / LOP split in a side table; LOP expressed as existing approved_lwp rows; legacy allocation kept in step so every old reader stays correct and turn-off is real; an organisation is on the old path until turned on, and old path stays byte-identical.
 - Rights: a Master Setup menu row of its own (Administrator only), module rows for delegation, tenant from the token, area check on the server, HR through Role & Permissions per profile; every save through Audit::event().
 - Side doors: security-only fixes for everyone (tenant, permission, status guard); behavioural rules only for organisations turned on; mobile response shapes and group delegates keep working.

4. BUILD: findings MS-001 on (cause, fix, proof); repair the ground first (golden master, side doors, status guard, leave-year reader), then the engine, then screens. Design direction and a one-screen wireframe first, then build. Central page and module slice are the same page and API (?module=). A policy is edited in sentences with a live preview, segmented choices for the common rules, "who is affected" by names, effective-from with a safe default, history in words, and an explicit live / not-live state with opening balances shown before "turn on". When an organisation is turned on, the old Leave Types quota / carry-forward fields and the Entitlements grid become read-only and point to Leave policy. Presets and every list come from the API. Apply Unslop, impeccable, web-design-guidelines, frontend-design inside docs/frontend/design-tokens.md, before and after at 1440, 1024 and 390 px. Every control calls a real endpoint.

5. PROVE IT WITH THINGS THAT ARE NOT YOU: sentinel organisations A (yearly), B (monthly, accumulate), C (paid leave with encashment) and D (never turned on), each with sentinel employees and salary structures created by script; create every policy through the screen with real tokens and read the rows back; run my 9-step leave test in a real browser for A, B and C; change a policy and prove history is unchanged; prove A, B, C, D do not affect each other; Python calculator and shadow diff agree; flip-and-observe test per setting; endpoint matrix; two-process concurrency script; mutation proof; byte-identical responses for D; axe and dead-controls; central vs module slice network capture; a cold reviewer; a cold Playwright run with goal cards now and five real people later (report NOT RUN until they have done it).

6. HARD LIMITS. Git: hp_erp Milan-2 and g2gv0 milan1 only, no new branches or worktrees; small local commits by explicit path through a private index (the real index holds staged deletions of other sessions), git diff --cached --name-only checked, blobs compared after; never push or deploy; a line in docs/agentic-crm/00-PROGRESS.md for every CRM file touched; Signals, Ingestion and the CRM frozen list untouched. Other sessions' files stay untouched (Workflows: routes/platform.php, config/platform_services.php; Field Settings: HolidayCalendarTab, use-leave.ts, services/hrms/leave.ts, page-tabs.tsx; the Audit domain; RequirePlatformRight): new behaviour in new files, each shared file one small patch, last. Database: additive, reversible, dev first, db3 only after its tests pass and after a zz_probe_ scratch table there; db3 is LIVE and MariaDB 10.1 non-strict; no deleting data or dropping tables; DB-CHANGELOG rows by patch labelled MS-n; the payroll leave-counting fix starts at the next payroll month, with an impact report before you deploy. Nothing sends email, SMS or any message. Test data only in sentinel organisations created and removed by script; your own ports; stop what you start.

7. DELIVER in docs/platform-services/master-setup/: 00-PROGRESS.md, 01-REPORT-GUJARATI.md, 02-DECISIONS-GUJARATI.md, 03-USER-GUIDE-GUJARATI.md (exact URLs, role to log in as, buttons, example values, expected result: set the three leave policies, apply, approve, watch balance, attendance and payroll), the checklist, the K12 coverage map, _evidence/. Say plainly what is not verified and which human gates have not been run. Then stop and wait for my word.
```

**Where your 12 sections went:** 1 K12 = prompt 1e + coverage map. 2 requirement + leave example = scope (3), prompt 3 (Leave), 5. 3 every module + checklist = scope, prompt 1c / 1f (checklist with your columns). 4 central + decentral = prompt 4 (same page and API). 5 per-organisation, inheritance, effective dates, category / department / exception, history, isolation = prompt 3 (store, resolver). 6 consolidate with existing config = scope (hub), prompt 2, 3. 7 research + design skills = prompt 1d, 4. 8 human-centred design = prompt 4, 5. 9 architecture, layers, Gujarati decisions = prompt 2, 3. 10 gaps and numbered checklist = prompt 4 (MS-nnn). 11 parallel sessions = prompt 6. 12 end-to-end testing = prompt 5 (your 9 steps map to Part 7). Final Gujarati explanation + URLs = prompt 7.

---

## Part 3. What the evidence says

**Re-checked by me (V):** `carry_forward` readers (`LeaveTypeApiController.php:66,121,163,174`; `Adoption.php:142,152`; `HritSources.php:37`; nothing else). `LeaveAnalyticsService.php:24` (180 cap), `:135-136,177,185` (`LTY001` / `LTY009`). `TenantSettings::DEFAULTS` `:56-71` (`org.working_days`, `org.week_start`, `org.financial_year_start_month`, `org.currency`, `org.date_format`, `org.number_format`, `org.timezone`). Launcher visibility switch ends `default: return false` (`gtg-platform-services-launcher.tsx:141` for services; the reviewer corrected my earlier line number). `PayrollController.php:4020-4057` (pending counted, no `deleted_at`, raw SQL, no tenant predicate); `getTotalDays` callers at `:2195` (payslip) and `:2892`. `LeaveRequestApiController.php` transactions only at `:962,1026,1080`, none around `store()`. `DB-RULES.md:5-11,67,71` (db3 = live = 10.1.48 non-strict; menu rows by migration; no rehearsal copy). No category column on the employee table (migrations). Working tree: hp_erp leave / payroll / attendance / organisation files clean (`routes/api.php` and `DB-CHANGELOG.md` dirty; a talent migration is untracked and may claim the next DB-CHANGELOG row); g2gv0 `HolidayCalendarTab.tsx`, `use-leave.ts`, `services/hrms/leave.ts`, `components/shared/scaffolds/page-tabs.tsx` carry other sessions' edits; the real git index holds staged deletions of other sessions' evidence files.

**Agent-read (A), the facts the design leans on (each re-checked before it is built on):**
- *Shell:* nine-grid `gtg-header.tsx:93` -> launcher; entries are TypeScript records in `packages/platform-services-core/src/registry.ts`; `decentralizedModules` gives the down-arrow chip; the strip is not rights-filtered (rights enforced on API and page); registration needs a registry record, an icon in `lib/platform/icons.tsx`, a visibility `case`, and `app/platform-services/master-setup/page.tsx`. Seven module keys exist in `DECENTRALIZED_MODULES` (`lib/platform/access-links.ts:80-103`; the exact list is agent-read, I re-read it in Phase 0); the UX reviewer reports "Support" has no key, in which case a Support slice needs a small cross-service change (the module list is copied in about eight files), so it is a Stage B row, not a Stage A promise. The launcher panel test pins seven rows per column (`platform-launcher-panel.test.tsx:134`).
- *Rights:* each Platform Services item is a hidden `tblmenumaster_g2g` leaf (`status=0`, `parent_id=1`, `level=2`); model migration `2027_01_16_094000_add_field_settings_menu_row.php`; gate `platformright:/platform-services/workflow?module={module}|/platform-services/master-setup,<verb>`; blank module = "any of seven module rows", so each controller re-checks per area.
- *Leave chain:* attendance overlays only `approved` leave at read time and writes no leave rows; `approved_lwp` is a decision-time status payroll already counts (`:4057-4062`); the leave year (April-March) is hardcoded in `ResolvesLeaveContext.php:119-120,140`, `LeaveAnalyticsService.php:32,81-82`, `ApplyLeaveController`, `leaveEncashmentController`; `org.financial_year_start_month` has no reader; allocation is written by `LeaveTypeApiController::syncAllocation`, `LeaveAllocationApiController` and the legacy `HrmsLeaveController`; balance or entitlement is read by `MeDashboardService`, `HritSources`, `leaveEncashmentController`, `LeaveSummaryReportController`, `LeaveReportApiController`; `DepartmentMergeService` and `DepartmentsDedupe` hold hard-coded table lists for department repointing.
- *Other modules:* four hiring-stage taxonomies; `rating_scale_max` ignored; onboarding / offboarding templates hardcoded and India-specific; three priority vocabularies and an unenforced `sla_hours`; capability scale fixed 1-5 with bands in two files; LMS pass mark per course only (83 of 90 live courses have no settings row); documents with no per-tenant limits; CRM stage meaning in about ten literals and a CRM / GTM vocabulary mismatch; random numbers for six CRM document types; no discount approval; CRM / GTM mailers appear to bypass Communication caps (inferred; never send).
- *Conventions:* docs in `docs/platform-services/<slug>/`; migration slot after `2027_01_20_090200` (verify; claim e.g. `2027_01_22_10nnnn`); ports 8080 / 3080 and sentinel organisations 99701+ look free (inferred, verify); `DB-CHANGELOG.md` last row 131.

---

## Part 4. Architecture

**Principle:** a setting exists only if something reads it. Master Setup = *registry + store + resolver + screens*; the modules remain the *enforcers*, each through one small reader call.

### 4.1 Area kinds (three screen archetypes; Stage B areas are entries, not new UIs)

| Kind | Meaning | Examples |
|---|---|---|
| **Single value / small set** (adapter or simple) | Storage exists or one current value; history via Audit Log | Financial-year start, timezone; document limits |
| **Versioned policy** | Effective-dated versions, scope overrides | Leave policy, probation defaults, SLA policy, rating scale |
| **Table of rows** | Ordered list with attributes | Pipeline stages, numbering series, shared lists |
| **Hub link** (not an archetype of its own) | Existing editor stays | Approval chains (Workflows), custom fields and picklists (Field Settings), Roles & Permissions, Communication rules |

### 4.2 Store (additive; MariaDB 10.1 safe: no JSON type, no foreign keys, tenant column everywhere)

- `g2g_ms_policy_version` (`sub_institute_id`, `area_key`, `scope_type` organisation|department|category|employee, `scope_id`, `version_no`, `effective_from` DATE, `state` set|inherit, `payload` LONGTEXT, `schema_version`, `change_note`, `created_by`, `created_at`; UNIQUE tenant + area + scope + version, short varchars). Append-only: no UPDATE or DELETE path (a test greps for one). The version in force on date D for a scope is the highest `version_no` whose `effective_from` is on or before D.
- `hrms_leave_ledger` (tenant, user, leave type, `period_key`, `kind` opening|carry_in|expire|encash|adjust, `hundredths` integer, `policy_version_id`, `ref_key` NOT NULL deterministic, `created_at`; UNIQUE on tenant + user + type + period + kind + ref_key).
- `g2g_ms_leave_stamp` (`leave_id`, `policy_version_id`, `paid_days`, `lop_days`): the stamp of the version and the paid / LOP split; **no ALTER on `hrms_emp_leaves`**.
- Switches in `tenant_setting`: `ms.leave.engine` (legacy | on) + `ms.leave.engine_from`; `payroll.leave_count_from` (first payroll month that uses the corrected counting).
- Data rows (the menu row) by migration per `DB-RULES.md:67`; backfills by artisan (dry run by default, `--apply`).

### 4.3 Resolver

`MasterSetup::for($tenant)->area('leave.policy')->forEmployee($userId)->asOf($date)` returns a typed object plus *why*. Whole-policy override (no field-level merge, so it can be explained in one sentence). Chain: employee > department > category (read from the Field Settings "Employee category" answer) > organisation > none (= old path); parent-organisation fallback exists in the resolver and is off by default (its screen toggle stays QUEUED until built). Server computes everything the screen shows; no TypeScript resolver. A bulk "resolve all employees as of a date" path exists so payroll and reports never call it per employee.

### 4.4 Leave engine (Stage A core)

- **Policy payload per leave type (shipped only as readers land):** paid or unpaid; days arrive (yearly | monthly), amount, when; joiner proration (none | by month | by day); unused days (expire | carry over up to N | keep adding, max N, with optional expiry); when balance runs out (block | extra days unpaid | allow below zero up to N); request rules with readers (min / max days, notice days, half-days allowed, back-dating window); eligibility (months of service); encashment (allowed, max days, days to keep, rate basis and divisor) only with a real payroll path. Cycle = the financial year in Stage A (start month from the organisation setting, default April = today's behaviour); calendar-year and anniversary cycles are queued, not shown.
- **Compute on read:** `LeaveAccrual::compute(versions, employee dates, cycle, asOf)`: pure, integer hundredths, organisation timezone, active employees only, no exit proration, no retroactive effective dates, leap years and rehire covered by tests. Preview and engine call it.
- **Decisions stored once** at period close or on first read in the new period, inside a transaction holding the employee's `tbluser` row `FOR UPDATE` (the mutex for apply, decide and period close). `applyDecision` gains `AND status='pending'` and an affected-rows check (a security / integrity fix for everyone).
- **Opening and turn-on:** turning on writes an `opening` row at the cutover date = legacy remaining (allocation minus used approved and pending days of the cycle); only requests from the cutover date count against the engine, so nothing is double-counted. "Turn on" is part of Save, shown with the opening-balance table, and enabled only when the shadow diff has no unexplained difference. The engine **projects entitlement-to-date back into `hrms_leave_allocation` employee rows** so every legacy reader (dashboards, reports, AI source, encashment) stays correct and turn-off is real; for turned-on organisations the Entitlements grid and the Leave Types quota and carry-forward fields are read-only ("Managed in Leave policy"). Each legacy reader later moves to one balance facade as its own row.
- **Request:** the apply endpoint asks the resolver (min / max, notice, half-day, back-date, balance) and, if the policy says extra days are unpaid, **splits at approval into an `approved` part and an `approved_lwp` part in one transaction** (hand-worked tests), stamping each in `g2g_ms_leave_stamp`. Approval keeps Workflows' chains unchanged. Cancel is unchanged.
- **Attendance and payroll (Stage A):** attendance already overlays approved leave; `approved_lwp` rows already reduce pay in payroll. **Payroll patch (your answer):** `getTotalDays` stops counting `pending` and withdrawn (`deleted_at`) leave for payroll months on or after `payroll.leave_count_from` for every organisation; earlier months, locked months and regenerated old payslips keep today's arithmetic (so history does not move); a golden-master test and an **impact report** (per organisation: pending / withdrawn leave rows in the last three months and the people affected) come before any deploy. LOP deduction rate stays payroll's existing rule (month-length division); Master Setup does not change it in Stage A.
- **Encashment:** Phase 1 looks for an existing way to add a one-off earning in a month. If found: encashment is built end to end (policy, approval, decision row, earning line, statement). If not: it is written BLOCKED with the exact owner decision, and the encashment settings are not shown (whole or absent).
- **Side doors:** `leave-authorisation-store` and `leave-apply`: security-only fixes for everyone (tenant predicate where the approver is a member while the group-delegate path keeps working, permission, status guard; mobile `is_mobile` response shapes identical); new rules only for turned-on organisations.

### 4.5 Leave year and calendar (Stage A, adapter, no pay change)

One reader of `org.financial_year_start_month` replaces the hardcoded April in `leaveYearBounds` and its siblings (default 4, so every organisation is unchanged). The **weekly-off and holiday editor stays the existing Holiday Calendar tab** (`hrms_weekdays`, `hrms_holidays`), shown in Master Setup as a hub row; `org.working_days` is not made an authority. `org.timezone` is the clock for accrual cut-offs. Attendance and payroll working-week unification is **not** in Stage A (it changes pay; MS-006 stays open and is reported).

### 4.6 Rights, audit, tenancy, security

- **Rights:** hidden menu row `/platform-services/master-setup` (migration modelled on `2027_01_16_094000`: found by `access_link`, Administrator only, `information_schema` checks, safe `down()`); the gate string in Part 3; each area declares its module and the controller re-checks per area; HR opt-in through Role & Permissions per profile, never inherited broadly (the 30 Sep lesson); the Leave policy tab inside Leave Configuration is shown only when the API grants the right and reports its dirty state through the host's existing `reportDirty`; launcher visibility flag `masterSetup` modelled on `processBuilder`.
- **Audit:** new catalogue file `app/Domain/Audit/Catalogue/MasterSetup.php`; `policy_saved`, `engine_turned_on`, `engine_turned_off` through `Audit::event()` inside the transaction with before / after. (The Audit domain belongs to another session: new file only; any registration line is a patch with a stated reason.)
- **Security:** tenant from the token, never a header; foreign policy id = 404; foreign department / employee ids refused; payload schema allowlist and size cap; HTML stripped from names and notes; preview endpoint throttled; every write audited.
- **Department merges:** register the new tables in the hard-coded repoint lists of `DepartmentMergeService` and `DepartmentsDedupe` so a merged department's override moves with it.

### 4.7 Files (new first; shared files patched last, once each, in this order)

**New, hp_erp:** `app/Domain/MasterSetup/**` (Registry, Areas, Store, Resolver, Preview), `app/Providers/MasterSetupServiceProvider.php`, `routes/master_setup.php`, `config/master_setup.php`, `app/Domain/Audit/Catalogue/MasterSetup.php`, `app/Services/Leave/Policy/*` (accrual function, decisions, balance facade, stamps), migrations in a claimed slot, `tests/Feature/MasterSetup/**`, `tests/Unit/MasterSetup/**`.
**New, g2gv0:** `app/platform-services/master-setup/page.tsx`, `components/domain/master-setup/*`, `services/platform/master-setup.ts`, `hooks/use-master-setup.ts`, `lib/platform/master-setup-tabs.ts`, `components/domain/master-setup/copy.ts` + a banned-words test (engine, ledger, version, accrual, LOP, resolver, payload, effective-dated).
**Shared, hp_erp (patched last):** `bootstrap/providers.php` (one line), `ResolvesLeaveContext.php` + `LeaveAnalyticsService.php` (leave-year reader), `LeaveRequestApiController.php` (rules, split, status guard, lock), `LeaveAuthorisationController.php` / `ApplyLeaveController.php` (security fixes), `PayrollController.php` (counting fix, one gated change), `DepartmentMergeService.php`, `DepartmentsDedupe.php`, `routes/console.php` only if a command is scheduled with your word, `docs/agentic-crm/DB-CHANGELOG.md` (rows `MS-n`).
**Shared, g2gv0 (patched last, as one small commit rebased on the other sessions' commits):** `packages/platform-services-core/src/registry.ts`, `lib/platform/icons.tsx`, `components/shell/gtg-platform-services-launcher.tsx`, `hooks/use-platform-services-access.ts`, `services/platform/access.ts`, the launcher panel test (eighth row, a deliberate update), leave-configuration `page.tsx` (a "Leave policy" tab mounting the same component).
**Not touched:** `RequirePlatformRight`, `routes/platform.php`, `config/platform_services.php`, `HolidayCalendarTab.tsx`, `use-leave.ts`, `services/hrms/leave.ts`, `page-tabs.tsx` (edit), Signals, Ingestion.

### 4.8 Existing systems: who owns what

| System | Decision |
|---|---|
| Leave Configuration (types, holidays, approvers, roles) | Stays as editor of those; gains a "Leave policy" tab (decentral entry); quota, carry-forward and Entitlements become read-only for turned-on organisations |
| `tenant_setting` / Organisation Settings | Stays the store for organisation facts; Master Setup is a second screen over the **same keys** (no copy); stored-but-unread keys get readers one at a time |
| Workflows (approval chains) | Hub link; CRM discount and similar approval points are Stage B additions through its own registry, not rebuilt here |
| Field Settings | Hub link; picklists and custom fields stay there; supplies the "Employee category" field; "Master Fields" in CRM stays distinct from "Master Setup" in naming |
| `s_competency_settings`, `lms_course_settings`, `crm_*` tables, `NumberSequence`, `ProductMaster`, `Money/Currencies`, CRM SLA and tax tabs | Keep as stores; shown as areas through adapters in Stage B; tenant defaults added only where none exist |
| `general_data` (legacy leave flags) | Read once as defaults for an organisation that turns the engine on; not deleted; flags the engine enforces are enforced, the rest queued |
| `config/*.php`, env | Remain product defaults under the organisation value |

---

## Part 5. What the user sees

**Central page `/platform-services/master-setup`:** one grouped list, no rail. Module chips filter it (HRMS, Talent, Task, Capability, LMS, Sales & Marketing, Organisation-wide). Each row: area name, **the current setting as a sentence** ("21 days a year, 5 carry over, extra days unpaid"), one state chip with a word and an icon (**Not set up / Using defaults / Customised / Live from 1 Apr**), "changed by whom, when". Only built areas show; a quiet link to "What's coming" for the rest. Hub rows (Leave types and holidays, Approvals) open their real editors.
**Module slice `/platform-services/master-setup?module=hrms`** (down-arrow strip, `?module=` pin as Field Settings) and a **Leave policy** tab inside Leave Configuration: the same component, same API, same records.

**Leave policy screen at 1440 px (about 600 px of body, no scroll for the common case):**

```text
Master Setup > HRMS > Leave policy                                  [History]
Leave policy  [Live from 1 Apr 2027]        Applies to: Everyone (124) [Change]
---------------------------------------------------------------------------------
[Casual] [Sick] [Earned] [+ Add]          | What this does   [Priya Shah, Sales v]
                                          |  balance
Days arrive   (o) Once a year ( ) Monthly |  24|          ___/-- keep adding
 Everyone gets [21] days on [1 Apr v]     |  12|    ___/        (max 24)
Joiners       Pro rata by [month v]       |   0|_/ Apr      Oct      Apr
Unused days   ( ) Expire                  | "On 1 Apr 2027 Priya gets 21 days.
              (o) Carry over up to [5]    |  At year end 5 carry over.
              ( ) Keep adding, max [  ]   |  Extra days are unpaid."
Runs out      ( ) Block                   | Now 12  ->  New 21     124 people x 21
              (o) Extra days unpaid       |
              ( ) Allow below zero        |
This leave is paid  [on]                  |
> More rules (notice, half days, back-dating)  2 set
---------------------------------------------------------------------------------
124 people, from [1 Apr 2027 v]. Approved leave is not changed.    [Cancel] [Save]
```

- **Four regions** (header, rules, preview, save bar). The preview *is* the test: it defaults to a typical person and a combobox swaps in a named person (names, with department for disambiguation); there is no separate test box. "Who is affected" is the header chip, opening a drawer (groups, counts, exceptions, names on demand). History is a drawer written in the same sentence grammar; restoring creates a new version. Effective-from sits in the save bar ("Next period / Today / Pick a date"; forward only).
- **Live / not live:** the header always says Not live / Scheduled from <date> / Live. First save for an organisation still on the old path shows "Turn on for 124 people" with the opening-balance table and needs an explicit confirm; the button is disabled while the shadow diff has unexplained differences, with the reason in words.
- **Change vs fork:** when changing, one choice: "Change for all 124" or "Only for [Sales]" (a department override). A department or category override is shown as its own row in "Applies to".
- **One grammar** ("Everyone gets 21 days on 1 April each year") is reused in the list row, preview, save bar and history, so the screen teaches itself. Common rules are segmented choices, rare rules sit under "More rules"; presets are the first segmented choice of a *new* policy, labelled as examples.
- **Mobile 390 px:** two-line header with the state chip; "Everyone (124) · from 1 Apr" opens a sheet (who, when, history); leave types are horizontally scrolling tabs; rules are stacked rows with 40-44 px targets; the preview collapses to one row that expands; a one-line sticky bar with Save, the long sentence in a confirm sheet.
- **Accessibility (WCAG 2.2 AA):** sticky bar does not obscure focus (scroll padding equal to the bar height); preview debounced about 400 ms with abortable requests, `aria-live="polite"` on the sentence only, Save disabled while a preview is in flight; server errors in a summary plus per-field messages, focus moves to the first invalid field; chips use word + icon + border, never colour alone (white on the warning and success tokens fails 4.5:1); the 12-month bar and balance chart have text equivalents; reflow to 320 px.
- **Rules of the house:** compact, one primary action, no raw IDs, no database words, no text walls, no card-in-card, no emoji or gradients, no hardcoded dropdowns; reuse `components/shared/scaffolds`, `PageTabs` (without editing it), `RecordDrawer`, the Workflows row grammar (name, chip, sentence, three muted facts) and Field Settings' `?module=` pin and focus-taking status line; real empty, loading, error and "nothing to show" states.

---

## Part 6. Execution plan

**Phase 0, verify, claim, preserve (me).** Read the other sessions' progress documents; `git status` both repos; claim ports (netstat), sentinel organisations 99701+, migration slot, a DB-CHANGELOG row label; confirm the PHPUnit lock script, Chromium on D:, impeccable binary, Unslop files, a private MariaDB lane; create `docs/platform-services/master-setup/` with `_original/TASK-AS-PASTED.md`, `00-PROGRESS.md`, `CONTRACT.md`, `briefs/`, `_evidence/`; **save the six explorer reports and the two reviews verbatim** (they currently exist only in this session's task output).
**Phase 1, raw evidence (me).** Read-only dev queries (db3 read-only per your answer); golden master; the full leave reader / writer inventory; the settings census; primary-source reads; the requirements checklist with your columns; the K12 coverage map; the encashment payroll-path search; the payroll impact numbers. The checklist and the map are posted to you; Stage A does not wait for them, Stage B order may change on your comments.
**Phase 2, decisions.** Part 9 defaults stand; any new important business decision is asked in Gujarati before the first migration.
**Phase 3, design direction and the spine (me).** Unslop direction + the wireframe first; then registry, store migrations (dev, then db3 after tests with a `zz_probe_` scratch table first), resolver with truth table, API, audit catalogue, rights migration, launcher entry (shared files patched once), page shell, wiring-ledger generator, MariaDB-safety test.
**Phase 4, three parallel tracks, one written contract, disjoint files, agents never start agents and never commit (I review and commit by explicit path through a private index).** Track 1: accrual function + decisions + request rules + split + side doors + status guard + lock + Python oracle + property tests + shadow diff. Track 2: leave-year reader + readers inventory moves + department-merge lists + payroll counting fix with golden master and impact report + encashment path (if it exists). Track 3: front end (shell, area page, Leave policy editor, preview, drawers, module slice, Leave Configuration tab, Unslop passes). Only the golden master, the pure function and the shell run truly in parallel before the API contract exists; the rest follows the spine.
**Phase 5, Stage B waves** (three agents, same contract), in order: probation and onboarding defaults; offboarding notice and clearance; priority and SLA (task + support, business-hours aware); hiring pipeline model; performance rating scale and cycle template; capability scale and scoring bands; learning defaults and expiry windows; document governance; numbering series; CRM stage meaning and commercial approvals (after reading `docs/agentic-crm/00-PROGRESS.md`, logging every CRM file); outreach policy; shared lists. Each row closes on its own reader, flip test and browser pass, or is written BLOCKED with the exact reason.
**Phase 6, proof.** Part 7.
**Phase 7, design and usability review.** The skills' own audits before and after; cold reviewer; cold Playwright run with goal cards; the five real people when available (otherwise reported NOT RUN).
**Phase 8, documents and stop.** The three Gujarati documents, the checklist, the evidence; a handover document and an English resume prompt at every safe stop (write the checkpoint before heavy work; check the session clock first); a one-line percent status on every message; wait for your word.

**Safeguards from earlier sessions (memory):** at most 3 big agents; stage only my own paths; no commit during a mutation run; run the FULL affected PHPUnit batch after every few areas (Codex missed this on Field Settings); no plain `migrate` on db3; `tbluser.status` is 1 / 0; `role_key` can be NULL on the app host (use `RoleKey`); menu-row `sub_institute_id` can be text / CSV / NULL (use `visibleToTenant`); a menu row with status 0 loses rights on the next save if hidden by mistake; browser tests scope to `[role=dialog]`; `artisan serve` is single-threaded (probes sequential); recount on db3 because organisations appear mid-work; db3 holds real Future Varsity people, so treat it as live.

---

## Part 7. Verification (end to end, through the real frontend)

**Your 9 steps, mapped:** 1 and 2 = create A (yearly) and B (monthly) through the screen. 3 = the grant and the balance equal the hand-worked and Python numbers. 4 and 5 = apply and approve through the real screens with the real chain. 6 = balances updated. 7 = attendance overlay and payroll for the month (sentinel salary structures seeded by script from `payroll_types`). 8 = policy change leaves history unchanged. 9 = A, B, C, D isolated. Every scenario runs in a real browser with real tokens and is then read back from the database.

1. **Org A (yearly, 21):** 21 granted on 1 April; apply 3 days, approve: balance 18; attendance overlay shows 3 days; payroll that month: no deduction. Apply 25 days with 18 left and "extra days unpaid": 18 `approved` + 7 `approved_lwp`; payroll deducts the 7 at payroll's existing rule.
2. **Org B (monthly 2, keep adding, max 24):** 2 days on the first of each month; the joiner on 15 March gets the policy's proration; on 1 June the balance is the hand-worked number; the max-24 ceiling holds; at year end the stated carry rule applies.
3. **Org C (paid leave):** the paid flag, the carry rule and, if a payroll path exists, encashment with its earning line; if no path exists, the encashment rows say BLOCKED and the setting is absent.
4. **Policy change:** A's grant 21 to 24 from next period: decision rows, approved requests and last month's payroll are checksum-identical before and after; the new period grants 24.
5. **Isolation:** editing B changes no row of A, C, D; the endpoint matrix has zero leaks; D (never turned on) is byte-identical.
6. **Same records:** edit centrally, open the module slice and the Leave Configuration tab: same values, same row, same network calls; read-only fields appear on the old Leave Types and Entitlements screens.
7. **Rights:** an HR profile without the right gets 403 and no launcher entry; granting through Role & Permissions makes it appear; the Leave policy tab hides for people without the right.
8. **Payroll counting fix:** a month before `payroll.leave_count_from` equals the golden master exactly; a month after excludes pending and withdrawn leave; the impact report matches a hand query.
9. **Concurrency:** two simultaneous applies or decisions on one employee give exactly one correct result (MariaDB two-process script).

**Mechanical gates:** wiring ledger green; property tests; truth table; oracle agreement; shadow diff zero unexplained; characterisation green; MariaDB 10.1 safety test; mutation proof; the full affected PHPUnit batch; g2gv0 tests and `tsc` for touched files; axe and dead-controls clean; three-width screenshots reviewed.
**People gates:** cold reviewer (run); cold Playwright run with goal cards (run); five real people and your own Gujarati walkthrough are reported **NOT RUN** until a person does them.
**Not claimed unless verified:** any row not closed by its own proof; db3 results are reported separately from dev.

**Riskiest three, cheapest proof:** (1) payroll counting change: golden master for sentinel employees over three months before any edit, NULL-stamped leave byte-identical, one stamped case hand-computed; (2) turn-on and balances: ~20 hand-worked table cases, shadow diff, two-process race; (3) calendar and leave-year reader: per-tenant chargeable-day counts before and after for every tenant not turned on, which must be identical.

---

## Part 8. Findings seeded (full register goes in `00-PROGRESS.md`)

| ID | Sev | Finding | Resolved in |
|---|---|---|---|
| MS-001 | H | `carry_forward` flag is decorative (V) | A: engine reads it |
| MS-002 | H | No accrual, proration, rollover or encashment; allocation hand-typed each April (A) | A |
| MS-003 | H | Payroll counts `pending`, ignores `deleted_at`, never reads leave type, raw SQL, no tenant predicate (V) | A: counting fix from next payroll month (your answer); raw-SQL / tenant predicate hardened |
| MS-004 | H | `leave-authorisation-store` bypasses permission, scope, chain; cross-tenant by id; first row only (A) | A: security fixes for all |
| MS-005 | H | `leave-apply` has no chargeable days, overlap or balance check (A) | A: security / validity fixes; new rules for turned-on organisations |
| MS-006 | H | Three working weeks across leave, attendance, payroll; org calendar keys unread (A) | **Open**: reported; unification is a separate, owner-approved change (changes pay) |
| MS-007 | M | `general_data` flags (sandwich, half-days, casual-at-once) enforced nowhere in the new API (A) | A (those with readers) / queued |
| MS-008 | M | Leave year hardcoded April-March in six or more places (A) | A: one reader |
| MS-009 | M | `LTY001` / `LTY009` special-cased; entitlement capped at 180 (V) | A: policy replaces for turned-on organisations |
| MS-010 | M | Entitlement 0 = unlimited leave (A) | A for turned-on organisations; legacy reported |
| MS-011 | M | Encashment is a stub: hardcoded heads, `gross / 31`, `user_id <=` bug (A) | A if a payroll path exists, else BLOCKED |
| MS-012 | M | Payroll month lock does not gate leave decisions; payslip recomputes LOP live (A) | Guarded by the "from next payroll month" rule; lock gating reported |
| MS-013 | M | `hrms_weekdays` migration lacks `sub_institute_id` though code queries it (A) | Reported (fresh-DB hazard) |
| MS-014 | L | Late mark ignores `grace_minutes`; duplicate punches inflate pay days (A) | Reported |
| MS-015 | M | Payroll statutory rules hardcoded (PF 12% under 15,000 capped 1,800; heads by name) (A) | Deferred |
| MS-016 | H | Seven independent timezone sources (A) | A: leave consumers; rest Stage B |
| MS-017 | M | Formats stored, front end hardcodes `'en-IN'` about 83 times (A) | Stage B |
| MS-018 | H | Three priority vocabularies; `sla_hours` unenforced; ticket SLA wall-clock, response only (A) | Stage B |
| MS-019 | H | Four hiring-stage taxonomies (A) | Stage B |
| MS-020 | H | `rating_scale_max` ignored; labels fixed (A) | Stage B |
| MS-021 | H | Onboarding / offboarding templates hardcoded; no default probation length (A) | Stage B |
| MS-022 | H | Capability scale fixed 1-5, bands in two files, three level-word sets (A) | Stage B |
| MS-023 | H | LMS defaults per course only; reminder windows 7 / 30 / 90 disagree (A) | Stage B |
| MS-024 | H | Documents: no per-tenant limits, no retention (A) | Stage B |
| MS-025 | H | CRM stage meaning in about ten literals; CRM vs GTM vocabulary mismatch (A) | Stage B |
| MS-026 | H | CRM / GTM mailers appear to bypass Communication caps and quiet hours (A, inferred; never send) | Report only |
| MS-027 | H | Six CRM document types get random 8-character numbers (A) | Stage B |
| MS-028 | H | No discount or amount approval anywhere in CRM (A) | Stage B |
| MS-029 | M | `crm_picklist_values` has no tenant column (A) | Field Settings owns |
| MS-030 | M | Talent Administration "Configuration" tab is a placeholder (A) | Retired 25 Dec 2026: Administration keeps only Hiring team and Templates; configuration lives in Master Setup |
| MS-031 | M | `comm.*` and `payroll.*` write `tenant_setting` directly, bypassing `DEFAULTS` (A) | Stage B |
| MS-032 | L | Launcher panel test pins seven rows per column (A) | A: deliberate update |
| MS-033 | H | No transaction or lock in apply; `applyDecision` has no `status='pending'` predicate (R) | A |
| MS-034 | M | App timezone is UTC, leave year uses `date('n')` (R) | A: organisation timezone for cut-offs |
| MS-035 | M | New tables must be registered in the department merge lists or overrides orphan (R) | A |
| MS-036 | M | PHPUnit runs on in-memory SQLite: `FIND_IN_SET`, locks, 10.1 limits are not proven by it (R) | A: MariaDB lane + db3 probe |
| MS-037 | M | Payslip PDF and monthly report count leave days separately from `getTotalDays` (R) | Reported; guarded by the effective-month rule |

---

## Part 9. Tamara nirnay (saral Gujarati, English akshar ma)

**Tame aapela traNa jawab (21 Dec), plan ma umerya chhe:**

1. **Database: dev ane db3 saathe, safeguards sathe.** Yaad rakho, db3 e sachi LIVE database chhe (Future Varsity na sacha loko). Etle darek migration pehla dev par, test paas thay pachi db3 par pan pehla `zz_probe_` naam no scratch table banavi joi, pachi j asli. Kai delete ke drop nahi. Push ane deploy tame j karo.
2. **Employee category: Field Settings ma "Employee category" dropdown.** Udaharan: HR Add/Edit Employee ma "Permanent / Contract / Probation" pasand kare; "Contract staff ni alag leave policy" e j dropdown vanchi ne lagu thay. Navo column nahi.
3. **Payroll bug: badha organisation mate sudharo.** Ramesh nu pending 3 divas nu leave haju approve nathi, to have e 3 divas ni pagar nahi kapay evu nahi, ane withdraw karelu leave paid nahi ganay. **Surakshaa:** aa fakt *aavta payroll mahina thi* lagu thase; juna mahina ane juna payslip e j rahe. Deploy karta pehla hu tamne "kai organisation ma ketla loko ni pagar par asar" evo impact report aapish; tame HR sathe vat karine j deploy karo.

**Baaki badhu me default rakhyu chhe; tame badlo tya sudhi e j chalse:**

- **D4. Edit karva no adhikar:** default fakt Administrator. HR ne aapvu hoy to Role & Permissions ma profile mujab tame j opt-in karo.
- **D5. Policy badalo to junu shu thay?** Udaharan: 1 April thi 21 ni jagya e 24 divas. Navi policy aagal thi j lagu thay; pehla na grant, approved leave ane pagar e j rahe (darek par policy version nu stamp chhe). "Pachhal na samay thi" (retro) option aapvanu nathi.
- **D6. Turn on kevi rite?** Organisation junu j chalavshe jyaa sudhi tame Leave policy ma "Turn on" confirm na karo. Turn on karta pehla sahune "juno balance vs navo balance" dekhay; jo koi ek pan farak samjaay nahi to button chalu nahi thay. Opening balance = aajnu bacheli rajaa; baadma ni ganatri tyathi.
- **D7. Presets (Yearly / Monthly / Paid-leave):** "udaharan" tarike; kanooni number default nahi (kanoon state pramane alag; encashment no tax niyam 2023 ma badlayo ane 2026 ma navo Income-tax Act aavyo). Tax ni ganatri payroll ma rahe, Master Setup ma nahi.
- **D8. Menu nu sthan:** nine-grid ma "Setup and configuration" ma 8mi row. Launcher panel ni height ni test (7+7) jaan-bujhi ne update karish.
- **D9. CRM:** Signals ane Ingestion frozen; hu e ne aadhu nahi. CRM no stage-meaning vagere Stage B ma, `docs/agentic-crm/00-PROGRESS.md` vanchi ne ane darek file nondhine.
- **D10. Payroll ni moti file:** refactor nahi. Fakt leave-ganatri nu D3-mujab sudhaaro. LOP ni pagar-kapat no dar payroll no junoj rule (mahina na divas par bhaag); Master Setup aa vakhte badlato nathi. PF/PT/ESIC jevu statutory aa vakhte nahi.
- **D11. Leave cycle:** Stage A ma fakt financial year (shuruaat no mahino organisation setting thi; default April = aaje jevu). Calendar-year ane joining-anniversary cycle pachhi.
- **D12. Junu "side door" endpoints (leave-apply, leave-authorisation-store):** suraksha na sudhaara badha mate (tenant, permission, status guard); navi policy na niyam fakt turn-on thayela organisation mate; mobile app no response e j rahe; group na delegate approver chalta rahe.
- **D13. Accrual na niyam:** fakt active employee; chhodi gayela ne pro-rata nahi (Stage A); bhoot-kaali tarikh nahi; ganatri organisation na timezone ma.
- **D14. Encashment:** payroll ma "ek var no earning" jodvano jooni rit hoy to e j vaprish ane puru karish; na hoy to "BLOCKED" lakhi ne tamne ek spasht prashna puchish; tya sudhi encashment ni setting screen par dekhase nahi (adhurun nahi).
- **D15. Kaam kyare "puru"?** Ek area tyare j "puru" jyare teno reader, screen, flip-test ane browser pass badha green. "Pachhi karishu" ne puru nathi ganatu; chhelle "IN PROGRESS, 14 of 35 areas complete" jevu j lakhaay. Session ni limit aave to exact queue ane resume prompt lakhi ne j ubho rahu.
