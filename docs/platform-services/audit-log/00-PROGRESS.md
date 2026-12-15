# Platform Services - Audit Log: one audit system, built from evidence

Living log. **Read this file first in any new session, then `_original/TASK-AS-PASTED.md` (the owner's exact words) and `_original/PROMPT-V2-APPROVED.md` (the approved rewrite, the working prompt).** After any context compaction re-read all three before doing anything else. Do not rely on a chat summary. One Platform Services menu at a time: do not start another menu until the owner confirms this one.

**Started:** 14 Dec 2026, about 17:30 IST. **Repos:** hp_erp (Laravel, branch `Milan-2`) and g2gv0 (Next.js, branch `milan1`). **Owner's go:** "yes start the work and complete" (14 Dec 2026), given after the rewritten prompt was approved in plan mode.

**STATE ON 15 Dec 2026 (evening, the completion pass): read `audit-log-progress-handover-2026-12-14.md`, its UPDATE 2 section first.** The owner delegated every open decision to me; all are taken (section 0) and the work is built and proven as far as a shared dev database, a private MariaDB 10.4.32 and a headless browser can prove it: AU-012 and AU-016 fixed, a real administrator is now in the full tier (AU-017), a coverage floor records every successful change request that wrote no event of its own, adoption wave 1 (20 routes) writes real before/after events, 2,721 old trail rows are copied into the central log, workflow and schedule events read as words, the History timeline sits in two screens, 91 unit and regression tests, three real-stack scripts, a 27-check MariaDB proof and 11 mutation checks all pass. **Nothing is committed, pushed or deployed; db3/live was never contacted.** What is left is the owner's: the answers in `02-DECISIONS-GUJARATI.md`, permission to commit and deploy, and the server-side items of section 8.

**Safe stop of 14 Dec 2026, about 18:25 IST (older):** `audit-log-progress-handover-2026-12-14.md`. Back end written and proven on dev (26 of 26 real-stack checks, 7 unit tests); front end written but NEVER rendered; nothing committed, pushed or deployed; db3/live never contacted. Sections 2 to 9 below were refreshed at that stop; section 0 (rules, defaults taken) is unchanged.

## 0. Rules for this work

- **Tags on every claim:** `verified` (I ran it and saw the output), `read in source`, `inferred`, `unverified`. A sub-agent report is `agent-read` until I have checked at least two of its claims against source rows.
- **Scope of the owner's go (what I will and will not do):**
  - DONE freely: local dev work, the dev database (additive migrations with `--path=`, dev rows only in my own sentinel organisations), new files, tests, browser checks on my own ports.
  - NOT done without a separate go from the owner: any write to db3/live (`128.199.17.97`), any push or deploy, any `git commit` (the prompt says commit and push only when asked), dropping or renaming any table, deleting a live menu row, sending any message (no mail, no SMS).
  - db3/live may be READ only after the owner says go. Until then live facts come from the Workflows session's saved measurements (`docs/platform-services/workflows-schedules/_evidence/dev-measure/`).
- **Decisions the prompt reserved for the owner: DEFAULTS TAKEN (all reversible; the owner may overturn any of them). Details in `02-DECISIONS-GUJARATI.md`. On 15 Dec the owner said "take the best decision by yourself": D1 to D7 below stand as written, and also decided by me: AU-012 (role change fails closed: done), AU-016 (gate both readers: done), a coverage floor under every module (done), old trails copied into a separate table and never into `g2g_event` (done), my own work committed only when the owner says so (not done by design).**

  | # | Decision | Default taken |
  |---|---|---|
  | D1 | Fate of "Activity feed" | The event-store console keeps working and keeps its route this session. Its functions are classified keep / move / drop with evidence. Nothing is removed until the new audit read path cannot lag. |
  | D2 | Which events fail closed | Rights, role and user-account changes: fail closed (no audit row, no action). Everything else: fail open, loudly logged and counted. Configurable per event type in `config/audit.php`. |
  | D3 | Retention per tier | Security and business-change events are never deleted by this release. A dry-run `audit:retention` command only reports. No deletion code ships. |
  | D4 | Changed-only fields | Never store: passwords, tokens, OTPs, keys, secrets. Changed-only (value hidden): salary and pay, bank details, government ID numbers. Everything else stored in full. Decided in one map file. |
  | D5 | Owner-only server steps | Listed as `OWNER-ACTION` in section 8 (a running scheduler clock, a restricted runtime DB user, db3 reads, the HMAC key and its anchor). Dev uses a local key and a local anchor file. |
  | D6 | Performance budgets | p95 query time at most 300 ms; added write latency at most 25 ms p95 (my proposals, measured on the database server, engine labelled). |
  | D7 | Branch rule | `Milan-2` / `milan1` only. No new branches, no worktrees. |

- **Files modified by OTHER sessions when I started (not mine; never edit, revert or stage):**
  - hp_erp modified: `.env.example`, `app/Console/Commands/CapabilityGroupSidebarCommand.php`, `app/Domain/Automation/Engine/RunExecutor.php`, `app/Http/Controllers/user/tblmenumasterG2gController.php`, `app/Services/Lms/LmsSidebar.php`, `app/Support/MenuRight.php`, `bootstrap/app.php`, `docs/agentic-crm/DB-CHANGELOG.md`, `docs/platform-services/roles-permissions/*`, `docs/platform-services/workflows-schedules/00-PROGRESS.md`, `routes/user-api.php`, `tests/Feature/Automation/EventIntakeTest.php`, `tests/Feature/CapabilityGroupSidebarCommandTest.php`, `tests/Support/BuildsRolePermissionsWorld.php`, `tests/Unit/MariaDb101SafetyTest.php`.
  - hp_erp untracked: `docs/platform-services/communication/`, roles and workflows `_evidence/` and `briefs/`, `app/Console/Commands/MenuRightsShadowReport.php`, `app/Http/Middleware/EnforceMenuRights.php`, `app/Support/MenuRightsEnforcement.php`, `config/menu_rights_enforcement.php`, migrations `2027_01_12_150000_*` and `2027_01_13_090000_*`, tests `MenuRightsEnforcement*`, `ScreenAccessApiTest`.
  - g2gv0 modified: `components/domain/competency/{cm-capability-progress,cm-employee-profiles}.tsx`, `components/domain/talent/development/capability-progress-record.tsx`, `components/shell/gtg-app-shell.tsx`, `hooks/use-role-permissions.ts`, `hooks/use-sidebar-navigation.ts`, `lib/competency/employee-profile-screen.test.tsx`. Untracked: `components/domain/automation/`, `components/shell/{content-gate,no-access-screen}.tsx`, `hooks/use-screen-access.ts`, `lib/automation/`, `lib/platform/automations*`, `lib/screen-access*`, `services/navigation/screen-access.ts`.
  - **Frozen by the Workflows contract (`docs/platform-services/workflows-schedules/CONTRACT.md:218`):** `app/Services/Events/{AuditLogProjector,EventCatalogue,ReactEvents}.php`, `app/Http/Middleware/RequirePlatformRight.php`. That session also edits `registry.ts` and the launcher last. My changes to those are patches in `_evidence/patches/` plus a request, never edits.
- **Ports and sentinel ids:** other sessions use 8000/3000 and 8010/3010 and sentinel organisations 99001/99002 and 99201/99202. **Mine: back end 8020, front end 3020, sentinel organisations 99301 and 99302.** Run probes one at a time (`artisan serve` is single-threaded).
- **Migration slot:** the newest migrations on disk are `2027_01_13_090000_*`. Mine start at `2027_01_15_090000`.
- **Evidence:** `_evidence/`. Scripts there are SELECT/SHOW-only unless their header says otherwise. Raw payload samples never go in the repo.
- **Finding ids:** `AU-nnn` (others use `RP-`, `WS-`, `F-`, `CRA-`).
- **Docs folder case:** git tracks `docs/` in lower case. Use `docs/platform-services/audit-log/`.

## 1. Folder map

| Path | What |
|---|---|
| `_original/TASK-AS-PASTED.md` | the owner's exact words (request, 11 rules, the 20-section task) |
| `_original/PROMPT-V2-APPROVED.md` | the approved working prompt (3,155 words) |
| `00-PROGRESS.md` | this log |
| `01-REPORT-GUJARATI.md`, `02-DECISIONS-GUJARATI.md`, `03-USER-GUIDE-GUJARATI.md` | deliverables, in simple Gujarati in Latin script |
| `CONTRACT.md` | the architecture and API contract the build tracks work from (Phase 2) |
| `briefs/` | `AGENT-RULES.md` and one brief per agent track |
| `_evidence/dev-measure/` | P1-A: schema and data truth, baselines |
| `_evidence/code-census/` | P1-B: writers, readers, swallowed failures, delegation |
| `_evidence/coverage/` | P1-C: route universe, coverage matrix, out-of-band writers |
| `_evidence/screens/` | browser screenshots, before and after |

## 2. The 20 asks: status at the safe stop (detail and tags: the handover, sections 3 to 8)

| # | Ask (short) | Status |
|---|---|---|
| 1 | Audit Log opens its own screen; redirect gone or explained | built and SEEN in a browser 15 Dec (own route, launcher entry, Settings "Audit" is a pointer card, role-less viewer reaches it); the old cause was read in source only |
| 2 | Existing audit system inventoried from raw sources | done for the pipeline, writers, readers and routes (`_evidence/`); some parts agent-read |
| 3 | Activity feed: functions kept or moved, menu removed | classified; tile gone from the hub (seen 15 Dec), console kept as the Pipeline tab (tabs render), route and menu row kept |
| 4 | Decisions cite primary sources; design skills applied | standards crosswalk written (`_evidence/standards-crosswalk.md`; control texts from memory, **not re-fetched**); design skills applied by F2 by reading (unslop credited in `components/domain/audit/README.md`; impeccable's detector not run); no web research |
| 5 | One architecture; a module joins with one catalogue entry | built and proven: `Audit::event` + catalogue, 3 flows + 20 wave-1 routes, the floor, and the dummy-module test (`AuditDummyModuleTest`) |
| 6 | Central screen answers who, what, when, which record, what changed, outcome | API and screen verified 15 Dec (list, drawer, filter, My activity, 390 px) |
| 7 | Module and record history reuse the same records, API, rights, component | `AuditTimeline` placed in the employee drawer (History tab) and in Roles and Permissions (History drawer, full tier only), seen in a browser; recipe for the other modules in `components/domain/audit/README.md`; the others (Capability, LMS, Development Plans, Workflows, Schedules, Communication, Process Builder) are **not placed** |
| 8 | Per-module coverage generated by script | regenerated 15 Dec (`_evidence/coverage/`): of 1,486 mutating routes 498 (33.5%) write their own event, 609 (41.0%) are covered by the floor (no values; 625 before the read-word fix), 287 web pages are covered only with a token; static heuristic, the real proof is the oracle |
| 9 | Human-readable; survives rename and delete | built and proven for events written from now on; old events read generically |
| 10 | Before and after; sensitive values masked | verified for the role data scope and the employee edit (mobile masked, secrets never stored) |
| 11 | Search, filters, export | export verified (CSV, itself audited); module filter verified in the browser; other filters and search not exercised |
| 12 | Production-grade UI | looks right at 1440 and 390 px, no console errors; axe, keyboard-only and the skills review **not done** |
| 13 | Rights; append-only; retention and exports audited | rights verified (tenant, tiers, role-less viewer); append-only: code only, not installed; retention report-only; export audited |
| 14 | Reliable generation | rollback leaves no row, duplicate key = one event, fail closed vs open (now incl. role change): unit-tested and mutation-checked; imports and 19 other wave-1 routes written; the floor covers most others; changes with no HTTP request (artisan, queue, scheduler) are NOT covered |
| 15 | Roles, Process Builder, Workflows, Schedules, Communication emit events | Roles: yes (3 flows + rights events). Workflows and Schedules: their events already read as words and name their own record (`Catalogue/Platform.php`, no edit to their files). Communication: only a log line today, request written (`REQUEST-TO-COMMUNICATION-SESSION.md`). Process Builder: not looked at. The contract was not agreed in writing with the other sessions |
| 16 | Old data migrated without loss; backup and rollback | done on dev for the three structured trails: 2,721 of 2,721 rows copied (batch `bf-20261215-055529`, idempotent, `--rollback=BATCH`), sources untouched, nothing in `g2g_event`; document, journey and CRM history tables and the Activity feed's own data were not copied; db3/live not done |
| 17 | Numbered gap list | AU-001 to AU-026 (handover sections 3 and UPDATE 2) |
| 18 | Other sessions respected | rules followed; overlaps documented (handover section 11) |
| 19 | End-to-end tests through the real UI | browser runs by F1 and F2 (auditor, administrator, employee, role-less viewer; 1440 and 390 px; keyboard; axe) plus three real-stack API scripts; no Playwright test file is kept in the repository |
| 20 | Gujarati report and guide | WRITTEN 15 Dec evening (`01-REPORT-GUJARATI.md`, `02-DECISIONS-GUJARATI.md`, `03-USER-GUIDE-GUJARATI.md`); the guide marks which steps were done in a browser; the owner has not read or answered them; the final live walk-through can only happen after the owner deploys |

## 3. Plan and phase status

| Phase | Work | Status |
|---|---|---|
| 0 | Folder, originals, rules, ids | done |
| 1 | Evidence pack | P1-A, P1-B, P1-C done and saved in `_evidence/`. **Not done:** browser pass of today's screens, the navigation symptom in a browser, the write oracle, the five real questions |
| 2 | Contract, decisions | `CONTRACT.md` written. `02-DECISIONS-GUJARATI.md` drafted 15 Dec (the owner's answers are pending); defaults taken (section 0) |
| 3 | Build | back end core, API, integrity, floor, wave 1, backfill, platform catalogue, front end rounds 1 and 2, timeline in 2 screens: done and proven on dev. Waves 2 and up, the other timeline placements: not done |
| 4 | Proof | 91 unit and regression tests, 3 real-stack scripts, MariaDB 10.4.32 proof 27/27, 11 mutation checks, browser and axe runs; not run: MariaDB 10.1, load and p95, the whole suite |
| 5 | Gujarati report and guide | written 15 Dec evening; stop and wait for the owner (nothing else in Platform Services is started) |

## 4. Findings register

AU-001 to AU-016 with evidence and tags: handover section 3. New today beyond the planning leads: AU-008 role data scope unaudited (fixed), AU-009 employee edits unaudited (fixed), AU-010 sign-in unaudited (fixed; success path unverified), AU-011 junk spool from another session's sqlite tests (fixed), AU-012 `employee.role_changed` fails open (open), AU-013 dev events deleted (not append-only), AU-014 coverage 782 of 1,473 unrecorded (heuristic), AU-015 only 13 of 288 call sites are in the business transaction (agent-read), AU-016 payload exposure in two readers (verified, then FIXED 15 Dec evening). New 15 Dec evening: AU-017 a real administrator was not in the full tier (fixed), AU-018 import-users 500 on a ragged CSV (FIXED 15 Dec night), AU-019 bulk leave decision sends no notice (decided: not fixed, it would message employees), AU-020 user-signup DELETE also deletes the organisation's academic years (re-read: written on purpose, platform-owner only; not changed), AU-021 floor limits, AU-022 Communication rule changes are a log line, AU-023 "no screens yet" for a person whose only grant is the Audit right (EXPLAINED: the shell shows it for an empty sidebar; not an Audit Log defect), AU-024 host drawer accessibility, AU-025 the legacy copy needs a re-run for new rows, AU-026 F2 loaded pages from the owner's dev server on 3000. AU-012 is FIXED. Details: handover UPDATE 2.

## 5. Decisions and technical notes

The design and the reasons: `CONTRACT.md`. Defaults taken and pending owner decisions: section 0 and the handover section 7.

## 6. Files changed by this work

Exact list, generated from git: `MANIFEST-2026-12-15.txt` (the 14 Dec manifest is older). Backups of the edits to tracked files: `_evidence/patches/` (regenerated 15 Dec). **Nothing is committed.** `authController.php` also holds another session's hunks: stage only mine. New today in hp_erp: `app/Domain/Audit/{Floor,Legacy}/`, `Catalogue/{Adoption,Platform}.php`, `app/Http/Middleware/AuditChangeFloor.php`, `app/Console/Commands/AuditBackfill.php`, migration `2027_01_15_092000_*`, `config/audit_legacy.php`, and edits in 16 controllers (11 by A1, 5 by me: `AdminWorkflowController`, `PerformanceActivityController`, plus the three 14 Dec ones) and `bootstrap/app.php` (one registered middleware). In g2gv0: the edits to `employee-directory-sheets.tsx` and `role-permissions-view.tsx` (the two timeline placements).

## 7a. Test and verification log, 15 Dec 2026 evening (all re-run after the last code edit)

`tests/Unit/Audit` plus `EmployeeDirectoryExperienceTest`, `EmployeeRoleAssignmentTest`, `RolePermissionsApiTest`, `EmployeeFactoryEmployeeNumberTest`: **91 tests, 1,269 assertions OK**. `au_smoke.php` 26 of 26. `au_oracle.php` 18 of 18 (floor + AU-016, real stack). `au_oracle_wave1.php` 11 of 11. `au_mariadb_proof.php` **27 of 27** on a private MariaDB 10.4.32 (`oracle/mariadb-proof-20261215-b.txt`; the server was stopped afterwards). Mutation checks: `mutation/au_mutate_15dec.py` 8 of 8 killed; `mutation/au_mutate_au016.py` 3 of 3 killed on the real stack; every file restored byte for byte. Front end: `lib/audit/format.test.ts` 35 of 35; eslint clean on the audit files (6 old errors in a host file); scoped `tsc` 0 (F2); axe-core 0 violations in the audit parts. Test organisations 99301 and 99302 removed after every run (0 rows left, verified by SELECT); the token file deleted. **Not run:** MariaDB 10.1.48, load and p95, the whole PHPUnit suite, the whole-project `tsc`, any db3/live check.

## 7. Test and verification log (14 Dec 2026; older)

`tests/Unit/Audit/AuditCoreTest.php` OK (7 tests, 45 assertions). `_evidence/oracle/au_smoke.php` 26 of 26 PASS (before the last edits: re-run). Regression of other sessions' tests: CapabilityEventDispatchTest, Automation/EventIntakeTest, ApprovalDecisionTest, CrmFullLifecycleGoldenPathTest, LmsEnrolmentSecurityTest, ProductWriterV2Test, EmployeeRoleAssignmentTest, EmployeeDirectoryExperienceTest: all OK. Front end: `lib/audit/format.test.ts` 32 of 32; eslint and scoped tsc clean (agent-run); whole-project tsc timed out. Not run: browser, MariaDB 10.1, triggers, seal on MariaDB, load, mutation, whole suite.

## 8. OWNER-ACTION list (only the owner's access or word can do these)

1. A running scheduler clock (`schedule:run` every minute) on every host: none is confirmed anywhere (`routes/console.php:140-145`).
2. A restricted runtime database user for append-only, or accept triggers only (and TRUNCATE and the migration user bypass them).
3. A go to run the two migrations on db3, and to read db3 (read-only measurements).
4. `AUDIT_HMAC_KEY` in the environment, and a place where the newest seal is kept that the application cannot write.
5. Answer `02-DECISIONS-GUJARATI.md` (D1 to D7, AU-012 and AU-016 are decided by me; the owner may overturn any).
6. Permission to commit, push and deploy.
7. Five real "who changed X?" questions from the owner or an HR user.
8. AU-023 is explained (an empty sidebar shows "no screens yet"); only confirm it once with a real person who holds the Audit right.
9. Tell the Leave owner about AU-019 (bulk decision sends no notice) and the owner about AU-020 (signup delete also removes the academic years); AU-018 is fixed.
10. Tell the Communication session about `REQUEST-TO-COMMUNICATION-SESSION.md`.
11. Decide whether `audit:backfill --apply` should run on a schedule (AU-025).

## 9. Next

Handover UPDATE 2, resume point: wait for the owner's answers; then commit by explicit path, push, deploy back end first, migrations on db3 one at a time with the owner's go. No other Platform Services menu until the owner confirms this one.
