# Platform Services - Field Settings: review, redesign, build and proof

Living log. **Read this file first in any new session, then `_original/TASK-AS-PASTED.md` (the owner's exact words and his three answers) and `PLAN-APPROVED-2026-12-15.md` (the approved plan: the four answers, the rewritten prompt `PROMPT-V2-APPROVED.md` that replaces the task text, the evidence, the architecture, the phases, the findings and the decisions). The owner's 11 execution rules (in `_original/`) still apply unchanged.** After any context compaction, re-read all three before doing anything else. Do not rely on a chat summary. One Platform Services menu at a time: the other menus belong to other sessions.

**Started:** 15 Dec 2026 (plan approved the same day). **Repos:** hp_erp (Laravel back end, branch `Milan-2`) and g2gv0 (Next.js front end, branch `milan1`).
**Approved plan (original):** `C:\Users\MILAN\.claude\plans\pasted-content-id-58bd-i-want-enchanted-snail.md`; repo copy `PLAN-APPROVED-2026-12-15.md`. Where the plan and this log disagree, this log wins.

## 0. Rules for this work

- **Tags on every claim:** `verified` (I ran it and saw it), `read in source`, `inferred`, `unverified`, `web` (a search snippet; primary page still to be read). A sub-agent's report is `agent-read` until I check at least two of its claims (`Docs/agentic-crm/SESSION-RULES.md` step 3).
- **Owner's answers, 15 Dec 2026** (during planning): (1) a platform field is **offered**; each organisation switches it on or off; values stay in the record's organisation. (2) Branches: a **per-field choice** ("this organisation" or "this organisation and its branches"), default this organisation. (3) **Dev and db3 together with safeguards**: each migration to dev first and to db3 once its tests pass; dry run, scratch-table probe `zz_probe_<change>`, before-image, tested undo, one file at a time with `--path=`, SELECT check, one row in `docs/agentic-crm/DB-CHANGELOG.md` per change; no deleting data, no dropping tables; the owner-approved amendment in `CODEX-HANDOVER.md` permits Codex to push/open a PR, but not merge or deploy. db3 holds real people since 14 Dec (Future Varsity): treat it as live.
- **Commits:** small local commits per task, my own files by explicit path (lower-case `docs/...` in `git add`), `git diff --cached --name-only` before every commit; push/PR only under the named amendment in `CODEX-HANDOVER.md`, no merge/deploy, no new branches or worktrees; a line in `Docs/agentic-crm/00-PROGRESS.md` for every CRM file touched (`CLAUDE.local.md`).
- **Other sessions are working in the same repos.** Files they own or froze stay untouched: Workflows' `routes/platform.php`, `config/platform_services.php`, scheduler / workflow controllers; `RequirePlatformRight`, `ReactEvents`, `EventCatalogue`, `AuditLogProjector` (frozen to everyone); the Audit session's uncommitted folder `app/Domain/Audit/**`, `routes/audit.php`, `config/audit*.php`, migrations `2027_01_15_09*`. Shared files edited last, once, as patches: `routes/api.php`, `bootstrap/app.php`, `EmployeeDirectoryController`, `UserImportController`, g2gv0 `packages/platform-services-core/src/registry.ts`, `employee-directory-sheets.tsx`. `docs/agentic-crm/DB-CHANGELOG.md` has another session's edit in the working copy (HEAD has rows 118 and 119, the working copy does not): add my row by patch, never restore theirs.
- **Git snapshot, 15 Dec ~13:50 (re-derive before every commit; this is a hint):** hp_erp `Milan-2` is IN SYNC with origin (HEAD `dc61c3ea`); the Audit Log, Workflows and Communication sessions have committed and pushed their work (Audit Log is live: PRs #650 / #450 merged, db3 migrated with seals and append-only triggers). The shared files named above are now CLEAN in hp_erp (`EmployeeDirectoryController`, `UserImportController`, `routes/api.php`, `bootstrap/app.php`) and in g2gv0 (`packages/platform-services-core/src/registry.ts`, `employee-directory-sheets.tsx`); they are still edited last, once, as small patches. Still dirty from another session (not mine): `LinkedTaskService`, `TaskPublisher`, `TaskManagementReportModules`, `CapabilityGroupSidebarCommand`, `LmsSidebar`, the competency screens in g2gv0, and `docs/agentic-crm/DB-CHANGELOG.md`. The Audit catalogue (`app/Domain/Audit/Catalogue/*.php`) is now committed code and the documented way for a module to join; a NEW file there is additive, but I send the request first (`REQUEST-TO-AUDIT-LOG-SESSION.md`) because that session may still be answering.
- **Ports, ids, names (CHANGED 15 Dec ~14:40 after the Process Builder session, `hp-erp-23`, told me it holds 8050 / 3050 and sentinel organisations 99401 / 99402; I verified both: 3050 and 8050 are listening, and `school_setup` has 99401 and 99402 with 7 and 2 users):** back end **8060**, front end **3060**; sentinel organisations **99501-99504** (A, B, C, and a branch of A), checked free on dev (nothing between 99403 and 99510). Taken by others: 8000 / 3000 (Roles), 8010 / 3010 (Workflows), 8020 / 3020 and 8040 (Communication, Audit), 8050 / 3050 and 99401 / 99402 (Process Builder), sentinels 99001-2, 99201-2, 99301-2, 99351-2. Scratch prefix `fs_`. Findings `FS-nnn`. Migration slot **after `2027_01_15_092000`**: mine are `2027_01_16_09nnnn_*` (Process Builder's `2027_01_16_100000..100300` are already applied on dev and sort after mine; no clash). DB scratch tables `zz_probe_<change>`. **`DB-CHANGELOG.md`: the next free row number is 122** (the Process Builder session added 121 to the working copy; HEAD has 118 and 119 from Communication; stage only my own row). The Process Builder session will add one `require` line to `routes/platform.php` and change one label in g2gv0 `registry.ts`; it does not touch custom fields, the employee screens, the import or `bootstrap/app.php` / `routes/api.php` (its message, 15 Dec ~14:30). Shared trap it reported: g2gv0 dev servers share `.next`; `.next/dev/types/routes.d.ts` is broken right now, so run `tsc` and ignore anything under `.next/`.
- **Test budget (the owner's rule 8 and his 14 Dec message to the Communication session):** each verification round while building is about 4 minutes, targeted at the code touched, never the whole suite; heavy checks run once at their milestone; **never cut** tenant and rights checks, "required" enforced on the server, characterisation of today's screens, database safeguards, the A / B / C isolation run through the real screens. The report says which checks ran and which were skipped (skipped = "not verified").
- **Agents:** at most 3 at once, a written brief in `briefs/` with disjoint files, none starts agents, none commits, none touches servers, tokens or the database (except a brief that says so), PHPUnit only through `D:/g2g-wpa1-work/phpunit-lock.sh`, unique scratch names, no worktrees. I check two claims of every report.
- **No hand-made evidence:** no definition or value is inserted by hand and no source is changed to make a demonstration work; evidence comes from the real screens and the API.
- Evidence lives in `_evidence/`; scripts there are SELECT-only unless their header says otherwise.

## 1. Folder map

| Path | What |
|---|---|
| `_original/TASK-AS-PASTED.md` | the owner's exact words (template, 11 rules, the 14-section task) and his three answers |
| `PROMPT-V2-APPROVED.md` | the approved rewritten prompt (1,551 words) |
| `PLAN-APPROVED-2026-12-15.md` | the approved plan (four answers, prompt, evidence, architecture, UX, phases, verification, 40 findings, Gujarati decisions) |
| `00-PROGRESS.md` | this log |
| `CONTRACT.md` | the architecture contract (Phase 2) |
| `briefs/` | one brief per agent track |
| `_evidence/` | measurements, census, screenshots, mutation records |
| `01-REPORT-GUJARATI.md`, `02-DECISIONS-GUJARATI.md`, `03-USER-GUIDE-GUJARATI.md` | deliverables (simple Gujarati in English letters) |

## 2. The 14 sections of the task: status

| # | Section | Where it is answered | Status |
|---|---|---|---|
| 1 | Understand the existing system | plan Part 3, Part 8; Phase 1 evidence | read-only analysis done in planning; measured evidence in Phase 1 |
| 2 | Research and design skills | plan Part 5 (skills table); Phase 7 | planning done; skills applied in Phase 7 |
| 3 | Human-centred design | plan Part 5; Phase 4 and 7 | open |
| 4 | Dynamic creation across modules | registry + guard; Phase 3 to 5 | open |
| 5 | Tenant / institute / organisation | resolver + truth table; Phase 2 to 3 | open |
| 6 | Public and private fields | offered platform fields; Phase 3 | open |
| 7 | Customisation | dictionary; Phase 3 | open (defaults / show-when / placeholder / custom patterns deferred: D15) |
| 8 | Integration with forms, tables, filters, import, export, reports | adoption; Phase 4 and 5 | open |
| 9 | Visual configuration | editor; Phase 4 | open |
| 10 | Central and decentralised | one editor, one API; Phase 4 | open |
| 11 | Architecture | `CONTRACT.md`; Phase 2 | open |
| 12 | Gaps and checklist | findings register (below), generated checklist | register seeded; checklist in Phase 1 |
| 13 | Parallel sessions | section 0 above; Phase 0 | in progress |
| 14 | End-to-end tests and visual review | plan Part 7; Phase 6 and 7 | open |

## 3. Phases: status

| Phase | Work | Status |
|---|---|---|
| 0 | Setup: this folder, original words, approved prompt and plan, ports / ids, memory, coordination note to other sessions | **DONE 15 Dec** (docs, memory, notes to the two busy sessions, ports and ids moved to 8060 / 3060 and 99501-99504 after the Process Builder session's message, `REQUEST-TO-AUDIT-LOG-SESSION.md`) |
| 1 | Evidence: SELECT-only measurement (dev, db3), generated census, look-only browser pass, primary-source reading, findings register | **in progress:** E1 measurement DONE (dev and db3, `_evidence/dev-measure/SUMMARY.md`); E3 "before" browser pass DONE (`_evidence/browser/BEFORE-PASS.md`); E4 primary sources DONE (`_evidence/web-reports/01-primary-sources.md`, 9 of 11 pages read); E2 census DONE (`_evidence/census/`, 212 entities, 3,003 routes; the agent's report was spot-checked on 3 claims against source and the dev schema: all held) |
| 2 | Contract: truth table R1-R5, registry and RecordPolicy interface, wire shapes, migration list, characterisation tests of today's endpoints, scale check, Gujarati decisions | **DONE 15 Dec** except the 100,000-answer scale check (a Phase 6 milestone item) and `02-DECISIONS-GUJARATI.md` (the decisions D1-D17 are in the approved plan, Part 9; the stand-alone file is written with the report in Phase 8): `CONTRACT.md`, `_evidence/vectors/scope-vectors.json`, 22 characterisation tests (commit `485e399d`) |
| 3 | Back end (tracks A domain, B integration, C front end) | **DONE 15 Dec** (not pushed): A (domain, 389 tests) and C (front end, 650 tests) were spot-checked before use (A: test count re-run and one mutation reproduced, the file restored byte for byte; C: all 650 re-run, "no existing file touched" and the vectors' sha256 checked) and committed; B: 6 migrations on dev AND db3 (DB-CHANGELOG 123), registry, API, guard, backfill command, the older routes fixed in place (FS-004, 005, 008, 020, 021, 022, 027), 500 PHP tests green |
| 4 | Employee as a thin vertical slice (define a field on the screen, Add wizard shows it, saves, Edit, Directory column) | **in progress; the headline works in a real browser (15 Dec):** an administrator adds "Employee Identification" and "Emergency Contact Number" in Field settings; A's HR person sees both in Add Employee (last step, "Additional details"), a bad phone number is refused beside the field, the employee is created and the database holds both answers for that employee; B and C see only their own (`_evidence/browser/fs_after_pass.cjs`, steps 1 to 4). **Still to do:** Edit Employee run, "required" through the wizard, hide, offer and switch on, group scope, Directory column + filter + export, import mapping, the launcher text |
| 5 | Breadth: Stage A (employee full depth, Leave, CRM), then Stage B (census order) | **in progress, about 45%:** DONE and verified: Employee Directory columns / filters / export (58 of 58 browser checks), reports (`ReportFields`), the create-time save, guard entries for the 12 CRM records and Leave (proven on the real Contacts route), the 12 CRM create modals (uncommitted, 77 tests). NOT DONE: Leave end to end and its form, Employee Profile / My Profile, import mapping (decision needed), Stage B and the module-by-module checklist. See `HANDOVER-field-settings-2026-12-15.md` sections 3, 6 and 12. |
| 6 | Verification at the milestones | **in progress, about 65%:** done: route matrix, three mutation harnesses (list filter 12 / 12, server 24 killed + 1 documented equivalent of 25, front end 13 / 13), 100,000-answer scale check on dev and db3, browser passes, PHP batch 560 tests green. Open: dead-controls on the new screens, one consolidated mutation run, the cold review (started, see handover 8.4), the five-person rounds. |
| 7 | Design passes (Unslop, impeccable, Vercel, frontend-design) and the five-person unaided rounds | **started, about 20%:** Unslop audit of the editor, the Add-field panel, the Directory and the Add Employee step at 1440 / 1024 / 390 done; five fixes applied (uncommitted); impeccable is not installed (its detector cannot run); Vercel guidelines review started. Open: the ledger file, second pass, the five outsiders (the owner supplies them). |
| 8 | Gujarati report, decisions, user guide; db3 migration by migration; clean-up; stop | **not started** except: the six migrations are already on dev and db3 (section 6 of the handover); the Gujarati documents, the clean-up (`fs_e2e_cleanup.php`, stop the 8060 server) and the final stop remain. |

## 4. Findings register (seeded from the plan; `FS-nnn`)

Status key: open / fixed (with proof) / reported (not part of this build). Full text of each is in `PLAN-APPROVED-2026-12-15.md` Part 8.

| Id | Sev | Short | Status |
|---|---|---|---|
| FS-001 | High | "Required" never enforced | **fixed on the new path, proven:** the guard enforces "required" on the host's own save (create and edit), also when the request does not mention the field (`FieldGuardTest`); the Add wizard still has to send the answers (FS-002) (was: open) |
| FS-002 | High | Add Employee wizard has no custom fields | open (verified in a real browser 15 Dec: none of the 6 steps shows it, no call asks for it) |
| FS-003 | High | Value endpoints behind Platform Services right (HR) | **fixed on the new routes, proven:** answers follow the record's own rule and never Platform Services; an HR person with no Field settings right saves and reads an employee's fields (`FieldValuesApiTest`) (was: open (db3 measured 15 Dec: **no hr_manager profile holds any Platform Services row**; dev:...) |
| FS-004 | Medium | Definition writes need only `view` | **fixed on the new routes** (one verb per route, asked again per kind of record); the old routes are being patched (see section 6) (was: open) |
| FS-005 | High | Answers not checked against options / date | **fixed on the new routes, proven** (type, choices, dates, limits, formats, `FieldValuesApiTest` + the shared vectors); old route being patched (was: open) |
| FS-006 | Medium | `file` type has no renderer | open |
| FS-007 | Medium | "checkbox" holds one value | open |
| FS-008 | High | Two hand-kept table lists drifted; stale launcher text | open |
| FS-009 | Medium | No way to make a field global; no group / branch scope | open |
| FS-010 | Medium | Talent, LMS, Competency, Task have no entity | open |
| FS-011 | Medium | No list / filter / search / import / export support | open |
| FS-012 | Medium | Pattern run unbounded; fails open; dialect mismatch | open |
| FS-013 | Medium | Screen ignores design system and tokens | open |
| FS-014 | Low | Reorder is N PUTs, no transaction | open |
| FS-015 | Medium | Options deleted and re-inserted on every edit | open |
| FS-016 | Medium | One request per record to read answers | open |
| FS-017 | Medium (other product) | K-12 `ALTER TABLE` path; legacy readers | reported |
| FS-018 | High | No PHPUnit test for the feature | **fixed:** 22 characterisation tests + the new `tests/Feature/Fields` group (80 tests with the migration and 10.1 scans) (was: open) |
| FS-019 | closed | Column differences on db3: **none** on the three tables (M, 15 Dec); db3 key tables are `ROW_FORMAT=COMPACT`, so new tables say `ROW_FORMAT=DYNAMIC` | closed |
| FS-020 | High | "Saved." shown when answers were refused | **fixed on the new route, proven:** every answer refused = 422, never "Saved."; old route being patched (was: open) |
| FS-021 | High | Record ownership check: no record right, ignores deleted | **fixed on the new routes, proven:** a deleted record, a delegate login and another organisation's record are "no such record" (404); old route being patched (was: open) |
| FS-022 | Medium | Module never compared with table | **fixed, proven:** the Field settings right is asked again per kind of record (`FieldRights`); a CRM-only role cannot define an employee field (`FieldDefinitionApiTest`) (was: open) |
| FS-023 | Medium | Empty slug passes; no unique key | **fixed:** the unique `live_key` makes a duplicate name impossible even when two requests race (proven on the real engines in the rehearsal and in `FieldDefinitionApiTest`) (was: open) |
| FS-024 | Medium | Report builder: display-only; saved report throws on deleted field | open |
| FS-025 | Info | Dev: 3 definitions, 0 answers; `crud_table`; merge services re-point answers | noted |
| FS-026 | Medium (legacy) | `userReportController` request string in SELECT; `CustomModuleController` DDL | reported |
| FS-027 | **High** | **Reorder wipes help text and validation** | **fixed on the new routes, proven:** an update changes only the keys it was sent (`test_an_update_changes_only_what_it_was_sent`); old route being patched (was: open) |
| FS-028 | High | No Field Settings right of its own | open |
| FS-029 | Medium | HR passes the employee save, refused on the values | open |
| FS-030 | Medium | 12 CRM create modals have no custom fields | open |
| FS-031 | Medium | Shared section imported across domains; 16 copies of the wiring | open |
| FS-032 | Low | Notice never clears; raw `&rsquo;`; four names | open |
| FS-033 | Medium | `tblfields_data` has no tenant column | open |
| FS-034 | Info | Platform owner may name any organisation | noted |
| FS-035 | High (trap) | `common_to_all = 1` means "on for everyone" in other readers | **fixed by design, proven:** an offered field is `scope=platform`, owner NULL, `common_to_all` stays 0 (`test_offering_is_for_platform_owners_only_and_moves_no_answer`) (was: open) |
| FS-036 | High | Value routes: tenant-less accounts, header, delegates | **fixed, proven:** the organisation is the token owner's; a header and an input naming another organisation are ignored (`test_the_organisation_is_the_token_owners_and_never_a_header_or_an_input`) (was: open) |
| FS-037 | Medium (outside) | Employee show returns private fields to any colleague | reported |
| FS-038 | Medium | db3 now holds 21 answers (20 on employees, 18 of them empty; 1 on a leave request) and 3 definitions, all organisation 6 (M, 15 Dec); dev holds none | open (characterise on db3's rows) |
| FS-039 | Medium | Add wizard has no slot or Review rows; no deep link | open |
| FS-040 | Medium | Accessibility and form defects of today's page (plus, measured in a browser: 22-px Edit / Remove buttons, the list lags "Field added." by seconds, uppercase eyebrow and headers) | open |
| FS-041 | Medium (legacy) | Edit employee shows `Attempt to read property "jobrole" on null` when the employee has no job role | **reported, not part of this build:** legacy `app/Http/Controllers/user/tbluserController.php:1344`; do not change without owner approval |

## 5. Decisions

- **Owner (15 Dec):** D1 offer + on / off, D2 per-field branch choice, D3 dev and db3 together with safeguards (see section 0).
- **Defaults standing until he says otherwise (plan Part 9):** D4 platform owners only make fields global; D5 "Hide from forms", no delete button; D6 required applies to new saves only; D7 one sensitive flag; D8 limits 40 fields per screen and 50 choices; D9 presets, no custom pattern; D10 K-12 report only; D11 right via Role & Permissions; D12 existing 15 records keep working; D13 not-applicable rows get a reason; D14 `file` type hidden; D15 deferred features (default, placeholder, show-when, custom pattern, per-field import / export switches); D16 Stage A then Stage B; D17 five testers from the owner.
- **Mine (recorded when made):** (none yet)

## 6. Files changed

**Committed on `Milan-2` (nothing pushed):** `485e399d` (setup, evidence, 22 characterisation tests), `98d5e803` (five migrations, their tests, the contract, the database evidence, DB-CHANGELOG row 123), and the Track B commit that follows it.

**New, all mine:** `database/migrations/2027_01_16_09{0,1,2,3,4,5}000_*` (6) | `config/fields.php` | `routes/fields.php` | `app/Providers/FieldsServiceProvider.php` | `app/Services/Fields/*` and `Policies/*` | `app/Http/Controllers/Api/Fields/*` | `app/Http/Middleware/CustomFieldsGuard.php` | `app/Console/Commands/FieldsBackfillLiveKey.php` | `tests/Feature/Fields/*` | `tests/Unit/FieldsMariaDb101SafetyTest.php` | everything under `Docs/platform-services/field-settings/` (docs, `_evidence/db/`, `_evidence/census/` from the E2 agent, `_evidence/vectors/scope-vectors.json`).

**Shared files edited (one line, or one row, each):** `bootstrap/providers.php` (the provider) and `docs/agentic-crm/DB-CHANGELOG.md` (row 123, staged against HEAD's blob because the working copy of that file belongs to other sessions' uncommitted edits). `routes/platform.php`, `config/platform_services.php`, `bootstrap/app.php` and every other session's file are untouched.

**Old routes, now an adapter over the new engine (verified in hp_erp `5970ce03`; kept until the new screens ship):** `app/Http/Controllers/Platform/FieldConfigController.php`, `CustomFieldValueController.php`, `app/Services/Platform/CustomFieldValues.php` and the defect-pin tests in `tests/Feature/Platform/FieldSettingsCharacterisationTest.php`.

**Not mine, not touched:** the Audit, Communication, Workflows and Process Builder sessions' uncommitted files. Track A's `app/Domain/Fields/**`, `tests/Unit/Fields/**` and `_evidence/vectors/validation-vectors.json` and Track C's `g2gv0/lib/fields/**`, `components/domain/fields/**` were spot-checked and are committed in the field-settings series; current uncommitted paths belong to other sessions.

## 7. Test log

| When | What | Result |
|---|---|---|
| 15 Dec ~14:40 | `fs_measure.php` on dev (`mysql`) and db3 (`live`), read-only session | both ran; `_evidence/dev-measure/SUMMARY.md` (verified, I read both JSON files) |
| 15 Dec ~14:45 | `fs_e2e_seed.php` on dev (first run failed inside its transaction on a script bug and rolled back to 0 rows, verified; second run seeded) | sentinel organisations 99501-99504, 11 users (840-850), session file in the scratchpad (outside the repo), tokens expire in 3 h; **to remove at the end: `fs_e2e_cleanup.php`** |
| 15 Dec ~14:50 | back end on `127.0.0.1:8060` (my own `php artisan serve`, log in the scratchpad); `GET /api/platform/fields` as sentinel admin A | HTTP 200, the 15 allowlisted records |
| 15 Dec ~14:52 | `fs_before_pass.cjs` (real Chromium, front end `localhost:3050` of the Process Builder session, API calls redirected to 8060) | ran end to end, no fatal; results in `_evidence/browser/BEFORE-PASS.md` |
| 15 Dec ~16:10 | `tests/Feature/Fields/FieldSettingsMigrationsTest.php` (sqlite, the 5 real migration files: guarded, twice-safe, existing rows kept, `down()` removes only what `up()` made, menu row only for administrators and never overwriting a grant) + `tests/Unit/FieldsMariaDb101SafetyTest.php` (static 10.1 scan; the PHP-file checks are SKIPPED, visibly, until `app/Domain/Fields` etc. exist) through `phpunit-lock.sh`. First run: 3 errors (my test world lacked `tbluser`, which the real definition-table migration's foreign keys need) + 1 vacuous scan; fixed in the tests, not the migrations | second run 19 tests, 137 assertions, 1 skipped (as designed) |
| 15 Dec ~16:25 | `_evidence/db/fs_db_rehearse.php mysql` (real code of each migration, table names swapped to `zz_probe_fs_*` copies; first run failed on a bug in my script, a bulk insert with unequal keys; the migrations were fine) | 22 steps ok on dev (MariaDB 10.11.9), scratch tables dropped, none left |
| 15 Dec ~16:30 | the 5 migrations on **dev**, one file at a time with `--path`, `fs_db_check.php mysql after-N` after each | all DONE (693 / 277 / 111 / 78 ms and 5 s); `tblcustom_fields` 4 rows crc 12868602462 (old columns) before = after; `tblfields_data` crc 10751148771 before = after; answers 0 rows; menu row id 516 (status 0, parent 1, sort 27) + 26 grants = the 26 administrator profiles, 0 for any other role; old menu rows (293, crc 607434720431) and old grants (9,802, crc 20967313966384) identical over their old id ranges |
| 15 Dec ~16:40 | db3 (`live`, MariaDB 10.1.48): read-only state, before-image of 5 tables to `D:\dev\fs-db3-backup-20261215\` (outside the repo; manifest with SHA-256), `fs_db_rehearse.php live --go` | state: 3 definitions, 4 choices, 21 answers, 25 administrator profiles; image 3 / 4 / 21 / 291 / 7,366 rows; rehearsal 22 steps ok on the real 10.1 engine (unique index on varchar(191) utf8mb4 under COMPACT, `ROW_FORMAT=DYNAMIC` for the new tables), scratch tables dropped |
| 15 Dec ~16:50 | the first 5 migrations on **db3**, one file at a time with `--database=live --path=`, `fs_db_check.php live after-N` after each | all DONE (749 ms / 322 / 162 / 310 ms and 3 s); `tblcustom_fields` 3 rows crc 9112984864 before = after; `tblfields_data` crc 10751148771 before = after; **answers 21 rows crc 46693938643 before = after**; menu row id 509 + 25 grants = the 25 administrator profiles, 0 for any other role; old menu rows (291, crc 610350780729) and old grants (7,366, crc 15878044016279) identical over their old id ranges |

| 15 Dec ~17:10 | migration 6 (`preset` on `g2g_field_meta`: the editor needs it for the ready-made text formats, which had no column): sqlite test, `fs_db_rehearse.php <host> --only=6` on dev and db3 scratch copies (3 steps ok each), then run alone on dev and on db3, `fs_db_check` after each | dev and db3: `g2g_field_meta` 8 -> 9 columns, every old-column checksum unchanged (db3 answers still 21 rows crc 46693938643) |
| 15 Dec ~17:40 | `tests/Feature/Fields` (definitions 24, answers 13, guard 10, registry 7, backfill 4, migrations 14) + `tests/Unit/FieldsMariaDb101SafetyTest` (now scanning every new PHP file), through the lock | **80 tests, 1,015 assertions, all green.** First runs: definitions 23 of 24 (a client re-sending a choice by name only made a duplicate: fixed in `reconcileChoices`), answers 11 of 13 (two test-side artifacts: numeric JSON keys, and a key that itself contains a dot) |

| 15 Dec ~17:10 to 18:35 | Directory slice, reports, guard entries, create-time save, CRM and Leave contract tests, scale check, mutation harnesses, CRM modals, hook fix, design polish (every row with its numbers is in `HANDOVER-field-settings-2026-12-15.md` section 10) | PHP batch **560 tests, 6,165 assertions OK**; CRM regression 576 tests with 2 failures that are not this work; Directory browser pass **58 / 58**; mutation **12 / 12**, **24 killed + 1 equivalent of 25**, **13 / 13**; CRM modal tests **77 pass**; people-tab **79 pass**; scale: filters 0.2-4.4 ms p95, the 40-field download call 191 ms (dev) and 181 ms (db3). |

**Servers and test data to clean up at the end:** my `php artisan serve` on 8060 (stop it with TaskStop on its background task or the process I started), the sentinel rows (`fs_e2e_cleanup.php`), the scratchpad session file, `D:/dev/fs-browser-2026-12-15/` screenshots (outside the repo, keep or delete), `next-env.d.ts` if a dev run rewrites it.

## 8. Next steps

**The single source of truth for resuming is `HANDOVER-field-settings-2026-12-15.md` (written at the end of 15 Dec 2026): section 11 "Step 0" (verify the state), section 12 (the remaining tasks in dependency order) and the exact resume point in section 12.** In short: verify; read the two reviews and commit the uncommitted g2gv0 work; the Unslop ledger; the owner's pending decisions; Leave end to end; Employee Profile; import (if approved); the module-by-module checklist; leftover verification; the five outsiders; the three Gujarati documents; clean-up; then stop and wait for the owner.

## 9. 16 December 2026: the log of the day (append-only, newest last)

**09:38 to 09:55, Step 0 (all verified).** hp_erp `Milan-2` and g2gv0 `milan1` as the handover says (only other sessions' docs commits above mine; nothing staged, nothing of mine uncommitted). Database, read-only on dev and db3: my five tables have identical columns and indexes on both hosts (61 columns compared), db3's field tables are checksum-identical to the 15 Dec 14:32 snapshot, the sentinels on dev are intact (organisations 99501-99504, users 840-850, fields 4-11, 13 answers all in 99501; `platform_owners` row 3 is my sentinel). Tests: front end `lib/fields` **695 of 695**; PHP batch **560 tests, 6,178 assertions** (yesterday 6,165): the 13 more assertions are explained, not a change of mine: `LeaveFieldsTest` asserts once per route of the whole application inside a loop, and the Support Projects session `require`d `routes/support_projects.php` (13 routes) into `routes/api.php` at 09:39 today.

**The cold review (a fresh read-only agent given only the approved prompt and the committed code), saved unedited at `_evidence/reviews/cold-review-20261216.md`, and my own check of every gap in the same file.** All ten gaps were real. Triage and order of work: security, data loss, usability.

**Fixed today, each with a test that failed first (commits, nothing pushed):**
- g2gv0 `f2bbe5e1` the editor panel: a refused Save keyed to a part with no box (Type, Required, Who gets it, the sensitive tick, the role lists) showed nothing; it now goes to the summary, More opens when the refusal is inside it, focus goes to where the sentence is (3 tests red on the old code).
- g2gv0 `d5f4deaf` the Directory: the CSV neutralises cells that start `= + - @` (shared `lib/export-csv.ts`, `lib/fields/directory-csv.ts`); Suspend / Restore on a searched list kept reloading with the first render's empty filters (pre-existing; reproduced by a test that mounts the real Directory).
- g2gv0 `2ed2022c` Add Employee waits for the organisation's questions before Next / Create (it validated against an empty list); phone and e-mail answers no longer offer the operator's own autofill; the sheet got its first unit tests (8).
- hp_erp `e61b43c9` the editor's tabs are the two forms (it advertised `detail` and `list`, which answered 404: two dead tabs); Up / Down move within the field's own SECTION; a number limit must be a plain number (`.5`, `5.`, `1e2` were saved and limited nothing). Red run: 3 of 37 failed on the old code. The dead-tabs invariant test was written after its fix: it still needs its own mutation proof (listed below).
- hp_erp `c45bf7a9` the census test read `Docs/...` and skipped when absent; it now reads the tracked `docs/...` and fails instead of skipping; a test keeps the older hand-kept table list in step with the registry.

**Written and tested, committed later the same day (g2gv0 `bbd18240`, `85697fbb`, `87404b30`, `919b3fc2`; hp_erp `5970ce03`, `ef9cdfa6`, `ccf086f3`; the final state is in section 10):**
- g2gv0: `saveCustomFieldValues` throws "Budget: Above the maximum of 100. The other answers were saved." when the server kept some answers and refused one (sixteen screens printed "Saved." over it); the "record made but its answers were not stored" notice (`lib/fields/answers-notice.ts`) on Add Employee, the 12 CRM dialogs and Apply Leave; `ManageFieldsLink` (one wording and address for "Add or change custom fields"); **Apply Leave now asks the organisation's questions** (a required Leave question would otherwise have locked everybody out of applying: on db3 the only real Leave definition is optional, so nobody is locked out today), with the hook and service carrying `custom_fields` and the server's per-field sentences; **Edit employee places each question on the part its place maps to** (the Add wizard already did; Edit put everything in one tab and its blurb still said "Fields Configuration"); the editor refuses `.5` / `5.` / `1e2` as limits.
- hp_erp: **the older answers routes are an adapter over the new engine.** Cold-review gap 1: `/api/platform/fields/values/{record}/{id}` knew nothing of a field's roles, a sensitive field, "required" or the record's own rule and took the organisation from a header. The new test class `FieldOlderValueRoutesTest` ran against the OLD controller and **5 of 16 failed, all five security behaviours**: a department head with one unrelated module row could read and overwrite an employee's answer; a role could read another role's limited field; a required answer could be blanked; a platform owner's `X-AI-Institute-Id` reached another organisation's answers; an offered field was unknown there. The routes stay (the front end in production still calls them until the new one ships) in their older reply shape. The pins that lived in `FieldSettingsCharacterisationTest` moved to the new class (one changed on purpose: FS-001 "does not enforce required" is now "cannot be blanked").

**Open after S3 on 16 Dec (read from the prior handover: the audit trail and the checklist are DONE, see section 10; remaining work is carried step by step by `CODEX-HANDOVER.md`):** "sales order from a quote" and "invoice from a sales order" (owner decision); employee import (owner decision); sort by a custom number / date (the prompt asked for filter AND sort; only filter exists); Employee Profile / My Profile block; Apply Leave through the REAL leave controller with a sentinel employee; the module-by-module checklist and Stage B (honest "not reached" rows); the three Gujarati documents; the Unslop ledger; clean-up. The S2 confirming browser pass is verified: 16 of 16 named checks are `ok`, with two HTTP 500 console responses still unverified.

**Codex continuation, verified where run / read from prior evidence:** S0-S1 state and suites are recorded in `_evidence/s0-s1-20261216.md`; S2's 16-of-16 browser result is recorded in `_evidence/browser/s2-browser-output-20261216.md`. Read from prior mutation evidence, front-end mutant A2 is equivalent because Create is on the last step and Next is disabled while questions load; read from prior commit evidence, the S5 mutation was killed by test commit `0f3fd1a3` and its files were restored byte for byte; Codex did not rerun those mutation harnesses in S4.

## 10. 16 December 2026, evening: final state and handover to Codex

**Why:** the owner's Claude usage limit is nearly used, so the rest goes to Codex. Start at `CODEX-HANDOVER.md` (rules, what exists, environment, STEPS S0-S20) with `CODEX-PROMPT.md` and `CODEX-LOG.md`; commits go through `_evidence/tools/fs_commit_private_index.sh`. Nothing is pushed or deployed.

**Committed today.** hp_erp: `e61b43c9`, `c45bf7a9`, `5970ce03` (older answers routes = adapter), `ef9cdfa6` (audit trail), `ccf086f3` (checklist + test), then the docs commit of this section. g2gv0: `f2bbe5e1`, `d5f4deaf`, `2ed2022c`, `bbd18240`, `85697fbb`, `87404b30`, `919b3fc2`, `0f3fd1a3`.

**Verified today by a command (V).** Front end broad regression 1,764 of 1,764. PHP combined run 623 tests / 8,251 assertions with one failure (the audit tier of "field moved": PHP `+` kept the left value), fixed; `FieldAuditTest` + `FieldChecklistTest` re-run OK (12 tests, 837 assertions); the full PHP run was NOT repeated after the fix. Front-end mutation run, 49 mutations: 47 killed; **A2 survived and is equivalent** (Create is on the last step and Next is disabled while the questions load, so the second guard is unreachable); **S5 survived**, a test was added (`0f3fd1a3`), re-run alone: killed; every file restored byte for byte. Real browser: editor tabs 7 of 7; Add Employee by step 4 of 4; Edit employee by part 5 of 5 (only the changed answer travels in the PUT); Directory CSV 3 of 3; Suspend keeps the search 4 of 4. The first browser runs of steps 3-6 failed on three defects of my SCRIPT, not of the product: text checks read the whole page (the Directory behind a sheet shows the same custom columns and filters), fixed sleeps lost a race with this single-threaded dev server's slow legacy feeds, and the typed value equalled the stored one (nothing changed, so nothing was sent). Fixed in `_evidence/browser/fs_review_pass.cjs`.

**New finding FS-041 (not ours, not changed):** the Edit employee sheet shows a red banner "Attempt to read property "jobrole" on null" for an employee with no job role: legacy `tbluserController.php:1344` (`$assignedJobrole->jobrole`). Reported to the owner.

**Not verified (U):** audit events through a real browser on the dev database; the deploy order (back end first) was never rehearsed; the new audit rows on db3; everything in `CODEX-HANDOVER.md` section 1 "NOT done".

**Owner documents written today:** `02-DECISIONS-GUJARATI.md` (6 questions waiting for his haa / na), `03-USER-GUIDE-GUJARATI.md` (not yet followed by the owner), `01-REPORT-GUJARATI.md`. **Servers:** my `artisan serve` on 8060 stopped; sentinel data (organisations 99501-99504, users 840-861, fields, answers, `platform_owners` row 3) deliberately left on dev for the remaining passes: `fs_e2e_cleanup.php` is owed at the very end (S19).

## 11. 16 December 2026: S6 Leave through the real controller

**S6 Status: DONE 2026-12-16.** Verified by the locked PHP feature check: `LeaveFieldsTest`, 5 tests and 3,096 assertions, exit 0. The real browser proof for organisation 99501 used API-created leave setup, opened the canonical Apply Leave route, filled all required custom questions, submitted through the real controller, read the exact new answer through the field-values API, and read the leave row through both the table and request-list API: 12 of 12 checks `ok`. Raw outputs are in `_evidence/s6-php-output-20261216.md`, `_evidence/browser/s6-browser-output-20261216.md`; the safe result is `_evidence/browser/leave-pass-results.json`.

**Runner finding, fixed in the proof script:** previous attempts left required sentinel fields and a pending request behind; the final proof fills every required question and uses a fresh weekday so it exercises creation. No product code or database row was hand-inserted. Sentinel data remains until S19.

**Not verified:** S7 onward; audit events through a real browser, deploy-order rehearsal, and db3 audit-row behaviour remain unverified as recorded above.

## 12. 16 December 2026: S7 Employee Profile / My Profile read-only custom fields

**S7 Status: DONE 2026-12-16.** Added the token-owned `tbluser` detail-surface block to My Profile and Employee Profile. It is read-only, shows no edit controls, renders allowed answers including the non-sensitive saved answer, keeps a sensitive answer hidden from a person without the field's view role, and renders nothing when the organisation has no detail fields. The shared section now seeds read-only detail values for display without changing edit-form seeding.

**Verified:** focused jsdom 2/2; related frontend profile/custom-field suite 36/36; PHP `FieldValuesApiTest` 17 tests and 188 assertions; scoped TypeScript check exit 0; browser 15/15 assertions for employee and HR at 1440px and 390px, the employee access-denied route, and an empty organisation. Screenshots are outside the repository at `D:\dev\fs-profile-shots-20261216-final3\`; raw outputs are `_evidence/s7-jsdom-output-20261216.md`, `_evidence/s7-php-output-20261216.md`, and `_evidence/browser/s7-browser-output-20261216.md`.

**Known unrelated browser noise:** the HR Employee Profile cases also request `/api/competency/gap` and receive HTTP 422; the S7 block still rendered, with no page errors. **Not verified:** S8 onward, full regression, accessibility/dead-controls, mutation consolidation, and the remaining final-review steps.

## 13. 16 December 2026: S8 sort by a custom number or date in lists

**S8 Status: DONE 2026-12-16.** Added the `cf_sort=<field id>:<asc|desc>` list parameter beside custom filters. The server resolves the field for the token's list surface, refuses malformed or cross-organisation keys, binds the organisation/record/field values, casts numbers as `DECIMAL(30,10)`, and orders dates/text by their stored value. The Employee Directory now gives sortable buttons to number/date/text custom columns and toggles ascending/descending order.

**Verified:** red-first PHP and jsdom checks; locked `ListFilterTest`, 13 tests and 179 assertions; frontend directory/list-parameter checks, 10 tests and 10 passes; scoped TypeScript exit 0; read-only dev `EXPLAIN` shows the employee lookup using `tbluser_sub_institute_id_index` and the correlated answer lookup using `g2g_cfv_record_field_unique`, one row estimated. Raw outputs are `_evidence/s8-php-output-20261216.md`, `_evidence/s8-frontend-output-20261216.md`, and `_evidence/db/s8-explain-output-20261216.md`.

**Not verified:** MariaDB 10.1/db3 execution, full regression, browser rendering of the new Directory header, accessibility/dead-controls, mutation proof, and S9 onward.

## 14. 17 December 2026: S10 Unslop ledger and bounded design pass

**S10 Status: DONE 2026-12-17.** Read the Unslop skill and its signs/tokens/visuals/reference guidance. The first local browser attempts found an expired dev sentinel session; after minting fresh dev-only tokens outside both repositories, the required render completed at 1440, 1024, and 390. The evidence harness now captures the editor, Offered by the platform strip, and Add Employee custom step.

**Changed:** Field settings opts into a neutral semantic-token header instead of the shared platform gradient and tracked uppercase eyebrow; its service icon uses the primary token. Add Employee's create action uses the primary token and its spinner opts out under reduced motion. The 19-item ledger, Direction, signs, and before/after screenshot paths are `_evidence/design/UNSLOP-LEDGER.md`.

**Verified:** red-first design invariant 1/1; field tests 742/742; scoped TypeScript exit 0; before and after render each produced 15 screenshots with no horizontal scroll; editor/panel serious and critical axe findings were empty; ESLint has no new error on the changed files compared with the HEAD baseline.

**Not verified:** the shared 16x16 Close target and full S11 dead-controls/axe matrix, full regression, mutation proof, MariaDB 10.1/db3, S9 owner decisions, and S11 onward.

## 15. 17 December 2026: S11 accessibility and dead-control audit

**S11 Status: DONE 2026-12-17 after a resumed audit.** The historical two-attempt stop was recorded, then the owner resumed the goal and the remaining contrast defects received a red-first regression and the smallest token-only fixes. The final dead-control self-test and explicit scan passed; the final real Chromium matrix covered Editor, Add Employee, Edit employee, and Apply Leave at 1440/1024/390 with zero serious or critical axe findings.

**Changed:** shared employee initials and the Leave-list avatar use `text-foreground`; the Edit employee active tab uses `bg-primary/10 text-foreground`; Edit employee has a visually-hidden `SheetTitle` and explicit names for its seven custom-select triggers; Apply Leave has explicit names for its three custom-select triggers. The scoped TypeScript check exited 0 after these changes.

**Verified:** dead-control self-test 6/6 rules and explicit scan total 0; `lib/agent/a11y.test.tsx` 3/3; targeted field tests 21/21; final browser matrix 12/12 with serious/critical axe 0 at every width; the editor still reports two moderate landmark findings only. Raw evidence is `_evidence/a11y/S11-A11Y-EVIDENCE.md`; the full machine-readable result remains outside the repository at `D:\dev\fs-browser-2026-12-17\s11-a11y-results.json`.

## 16. 17 December 2026: S9a phone validation rule

**S9a Status: DONE 2026-12-17.** The owner authorized Codex to decide the pending S9 questions. The phone preset now requires 7 to 15 ASCII digits; the existing leading-plus and formatting characters remain accepted, but punctuation-only input and values with 16 digits are refused. The PHP and TypeScript validators use the same digit-count rule, and both copies of the shared vector table carry the boundary cases.

**Verified:** red-first PHP checks failed in 4 cases, then the locked PHP check passed with 224 tests and 562 assertions; red-first frontend checks failed in 4 cases, then the frontend validation/vector check passed with 302 tests; the shared vector hash check passed; scoped TypeScript check exited 0. Raw output is `_evidence/s9a-phone-output-20261217.md`.

**Not verified:** full regression, mutation proof, MariaDB 10.1/db3, and S10 onward.

**Correction to the historical S11 note:** S9a and S9b are now DONE; only S9c and later work remain unverified. The older sentence saying S9 was waiting for owner decisions is superseded by the decisions recorded on 17 Dec 2026.

## 17. 17 December 2026: S9b conversion guards and dialogs

**S9b Status: DONE 2026-12-17.** The two conversion routes are registered with `CustomFieldsGuard`: Sales Order from Quote and Invoice from Sales Order. Both dialogs ask the required organisation fields through the existing `CustomFieldsSection`/`DynamicField` controls, send the answers in the same conversion request, and the server tests prove a missing required answer prevents the host row from being created.

**Verified:** PHP `FieldCrmGuardTest` passed with 9 tests and 160 assertions; the targeted front-end conversion/modal and sales-order page tests passed 37/37; scoped TypeScript exited 0; the existing project field control path was read in source and covered by the targeted tests; the resumed real-browser proof passed all 9 named checks, including both empty-answer stops and both successful guarded conversions. Raw output is `_evidence/s9b-conversion-output-20261217.md`.

**Not verified:** the earlier harness failures are retained as historical stop evidence; the resumed proof corrected the harness and passed. Full regression, mutation proof, MariaDB 10.1/db3, and S10 onward remain unverified.

**Historical note:** `lib/agent/a11y.ts` itself cannot attach to live Chromium because it is the jsdom-side helper; its 3-test contract is verified separately. Full regression, mutation proof, MariaDB 10.1/db3, S9c, and S12 onward remain unverified. The S9a owner decisions are recorded above; S9a and S9b are DONE.

## 18. 17 December 2026: S9c registry subtitle

**S9c Status: DONE 2026-12-17.** The Field settings registry subtitle no longer claims that only two records are live. It now describes the employee and leave request surfaces plus the guarded sales-order-from-quote and invoice-from-sales-order conversion dialogs. No route, schema, or dropdown component was changed.

**Verified:** red-first registry-copy test failed on the stale `two today` text, then passed 1/1 after the smallest `registry.ts` copy correction; scoped TypeScript exited 0. Raw output is `_evidence/s9c-registry-output-20261217.md`.

**Not verified:** full regression, mutation proof, MariaDB 10.1/db3, and S10 onward.

## 19. 17 December 2026: S12 competency career path

**S12 career-path entity slice Status: DONE 2026-12-17.** Adopted `s_competency_career_paths` in the registry with token-owned organisation scope, role-set policy, create/edit guards, and the existing competency career-path form. The form uses the existing project custom-field section and dropdown/control family; no new dropdown UI was introduced. The generated checklist now marks this row DONE and records Add/Edit as proven while leaving unsupported surfaces explicitly NOT BUILT. S12 continues with the next NOT REACHED entity.

**Verified:** PHP `FieldCompetencyCareerPathTest` 3 tests / 17 assertions; `FieldChecklistTest` 4 tests / 717 assertions; `FieldRegistryTest` 8 tests / 105 assertions; g2gv0 jsdom form test 1/1; scoped TypeScript exit 0; checklist generator 212 rows with 16 DONE and 82 NOT REACHED. Raw evidence is `_evidence/s12-career-path-output-20261217.md`.

**Not verified:** full PHP/frontend regression, mutation proof, S12 browser proof, MariaDB 10.1/db3, deploy rehearsal, and S13 onward. No migration or JSON column was added; test tables are in-memory only.

## 20. 17 December 2026: S12 competency certification requirement

**S12 certification-requirement entity slice Status: DONE 2026-12-17.** Adopted `s_competency_certification_requirements` in the registry with token-owned organisation scope, role-set policy, create/edit guards, and the existing Certification Requirements dialog. The dialog uses the existing project custom-field section and house dropdown controls; no new dropdown UI was introduced. Its generated checklist row is DONE with Add proven and unsupported surfaces explicitly NOT BUILT. S12 remains active for the next census row.

**Verified:** PHP `FieldCompetencyCertificationRequirementTest` 4 tests / 20 assertions; `FieldChecklistTest` 4 tests / 715 assertions; `FieldRegistryTest` 8 tests / 108 assertions; g2gv0 jsdom form test 1/1; scoped TypeScript exit 0; checklist generator 212 rows with 17 DONE and 81 NOT REACHED. Raw evidence is `_evidence/s12-certification-requirement-output-20261217.md`.

**Not verified:** full PHP/frontend regression, mutation proof, S12 browser proof, MariaDB 10.1/db3, deploy rehearsal, and later S12 entities. S13 import remains owner-gated and was not started.

## 21. 17 December 2026: S12 GTM workflow

**S12 workflow entity slice Status: DONE 2026-12-17.** Adopted `gtm_workflows` in the registry with token-owned organisation scope, the existing GTM administrator/executive policy split, POST/PATCH guards, and the existing workflow `BuilderDrawer`. The drawer uses the existing `CustomFieldsSection` / `DynamicField` / native project dropdown control; no new dropdown UI was introduced. The generated checklist row is DONE with Add/Edit proven and unsupported surfaces explicitly NOT BUILT. S12 remains active for the next census row.

**Verified:** PHP `FieldGtmWorkflowTest` 4 tests / 20 assertions; `FieldChecklistTest` + `FieldRegistryTest` included 16 tests / 844 assertions; g2gv0 workflow jsdom test 2/2; changed-path TypeScript check exit 0; checklist generator 212 rows with 18 DONE and 80 NOT REACHED. Raw evidence is `_evidence/s12-workflow-output-20261217.md`.

**Not verified:** unfiltered full-project TypeScript (unrelated pre-existing errors remain outside this slice), full PHP/frontend regression, mutation proof, S12 browser proof, MariaDB 10.1/db3, deploy rehearsal, and later S12 entities. S13 import remains owner-gated and was not started.

## 22. 17 December 2026: S12 no-form census closure

**S12 `s_user_jobrole_task` closure Status: DONE 2026-12-17.** The next census row had no current g2gv0 form and zero frontend callers for all listed write routes. The historical Next route is documented as removed and unused. Per the handover, it is closed as `NOT APPLICABLE (A3)` with the explicit reason that no current user-facing tenant-owned record can be resolved for Field settings. No registry entry, guard, migration, JSON column, or invented UI was added.

**Verified:** red-first checklist closure test; checklist generator 212 rows with 18 DONE, 79 NOT REACHED, 115 NOT APPLICABLE, and 3 A3 rows; `FieldChecklistTest` + `FieldRegistryTest` 13 tests / 828 assertions. Raw evidence is `_evidence/s12-jobrole-task-not-applicable-output-20261217.md`.

**Not verified:** the next S12 census row, full PHP/frontend regression, mutation proof, S12 browser proof, MariaDB 10.1/db3, deploy rehearsal, and S13-S20. No g2 change was needed for this closure.

## 24. 17 December 2026: S12 Leave type

**S12 `hrms_leave_types` entity slice Status: DONE 2026-12-17.** Adopted the existing Leave Types dialog with the registry entry, legacy allowlist entry, token-owned organisation scope, role-set policy, POST/PATCH/PUT guards, tenant-scoped update refusal, LeaveType payload transport and `CustomFieldsSection`. The dialog keeps the existing project custom-field controls and dropdown UI; no new dropdown visual was introduced. The checklist generator now has an explicit Leave type surface matrix, and the generated row is DONE with Add/Edit evidence and unsupported surfaces explicitly NOT BUILT. No schema migration or JSON column was added; db3 was not touched.

**Verified:** red-first PHP check initially failed before registry/guard adoption; final frontend jsdom check 1/1 with exit 0; final PHP `FieldLeaveTypeTest` + `FieldRegistryTest` 12 tests / 148 assertions; checklist generator followed by `FieldLeaveTypeTest` + `FieldChecklistTest` + `FieldRegistryTest` 18 tests / 867 assertions; checklist generator 212 rows with 19 DONE, 77 NOT REACHED, 116 NOT APPLICABLE, and 4 A3 rows. Raw evidence is `_evidence/s12-leave-types-frontend-output-20261217.md`, `_evidence/s12-leave-types-php-output-20261217.md`, and `_evidence/s12-leave-types-checklist-output-20261217.md`. The existing HRMS module browser evidence is read in source at `_evidence/browser/s6-browser-output-20261216.md` (12/12 in its recorded run).

**Not verified:** a fresh real-browser pass of the Leave Types dialog itself, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3 for this slice (no migration was required), deploy rehearsal, later S12 entities, and S13-S20. The Leave type slice is recorded in its private-index commits; unrelated shared-session paths remain untouched.

## 23. 17 December 2026: S12 read-only job-role census closure

**S12 `s_user_jobrole` closure Status: DONE 2026-12-17.** The next census row has no current g2gv0 form or frontend writer; current recruitment, LMS and AI callers only read it as a lookup. Per the handover, it is closed as `NOT APPLICABLE (A3)` with the explicit reason that no current user-facing tenant-owned record can be resolved for Field settings. No registry entry, guard, migration, JSON column, or invented UI was added.

**Verified:** red-first checklist closure test; checklist generator 212 rows with 18 DONE, 78 NOT REACHED, 116 NOT APPLICABLE, and 4 A3 rows; `FieldChecklistTest` + `FieldRegistryTest` 14 tests / 832 assertions. Raw evidence is `_evidence/s12-jobrole-not-applicable-output-20261217.md`.

**Not verified:** the next S12 census row, full PHP/frontend regression, mutation proof, S12 browser proof, MariaDB 10.1/db3, deploy rehearsal, and S13-S20. No g2 change was needed for this closure.

## 25. 17 December 2026: S12 integration credentials

**S12 `g2g_integration_credentials` entity slice Status: DONE 2026-12-17.** Adopted the existing encrypted integration vault with token-owned organisation scope, the existing role-set policy, SMS/WhatsApp delivery POST/status guards, and the central Platform Services integration POST guard. The existing SMS and WhatsApp settings modals and central credential form use `CustomFieldsSection` and the existing project controls; no new dropdown UI was introduced. Sender profiles remain outside this entity because their host record is `smtp_details`. The vault row id is returned without exposing encrypted configuration values, so custom answers attach to the existing row. No migration or JSON column was added; db3 was not touched.

**Verified:** red-first PHP then `FieldIntegrationCredentialTest` + `FieldChecklistTest` + `FieldRegistryTest` `18 tests / 862 assertions`; frontend SMS and central credential jsdom tests `2/2`; scoped TypeScript exit 0; checklist generator `212 rows` with `20 DONE`, `76 NOT REACHED`, `116 NOT APPLICABLE`, and `4 A3` rows. Raw evidence is `_evidence/s12-integration-credentials-output-20261217.md`.

**Not verified:** fresh real-browser delivery/integration settings proof, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3, deploy rehearsal, later S12 entities, and S13-S20. No secret or credential value was printed.

## 26. 17 December 2026: S12 product claims census closure

**S12 `g2g_product_claims` closure Status: DONE 2026-12-17.** The next census row has no current g2gv0 form or frontend writer. Laravel has the backend outreach claims API, while g2gv0 only reads approved claims for the outreach gate; there is no current claim create/approve form or POST/PUT caller. Per the handover, this row is closed as `NOT APPLICABLE (A3)` with the explicit reason that no tenant-owned user-facing record can currently be resolved for Field settings. No registry entry, guard, migration, JSON column, RecordPolicy adapter, hook, or invented UI was added; the existing project dropdown family remains unchanged.

**Verified:** red-first `FieldChecklistTest` failed with 1 failure because the row was `NOT REACHED`; the explicit census closure map was added; generator output is 212 rows with 20 DONE, 75 NOT REACHED, 117 NOT APPLICABLE, and 5 A3 rows; `FieldChecklistTest` + `FieldRegistryTest` passed with 15 tests / 838 assertions. Raw evidence is `_evidence/s12-product-claims-output-20261217.md`.

**Not verified:** full PHP/frontend regression, mutation proof, fresh browser proof for Outreach Claims, MariaDB 10.1/db3, deploy rehearsal, remaining S12 rows, S13-S20, and reviewer/CI outcome.

## 27. 17 December 2026: S12 role administration closure

**S12 `tbluserprofilemaster` closure Status: DONE 2026-12-17.** The next census row points at the organisation setup role-provisioning endpoint and the existing Role & Access administration table. The current g2gv0 controls provision the platform's standard role vocabulary and edit only role settings (`data_scope`, landing page and email notification); they do not author user/business records. Per the handover, this row is closed as `NOT APPLICABLE (A4)` because its values are administration settings. No registry entry, guard, migration, JSON column, RecordPolicy adapter, hook, or new dropdown UI was added.

**Verified:** red-first `FieldChecklistTest` failed with 1 failure because the row was `NOT REACHED`; the explicit `ADMINISTRATION_ONLY` closure was added; generator output is 212 rows with 20 DONE, 74 NOT REACHED, 118 NOT APPLICABLE, 24 A4 and 5 A3 rows; `FieldChecklistTest` + `FieldRegistryTest` passed with 16 tests / 842 assertions. Raw evidence is `_evidence/s12-user-profile-master-output-20261217.md`.

**Not verified:** full PHP/frontend regression, mutation proof, fresh Role & Access browser proof, MariaDB 10.1/db3, deploy rehearsal, remaining S12 rows, S13-S20, and reviewer/CI outcome.

## 28. 17 December 2026: S12 organisation centers

**S12 `org_locations` entity slice Status: DONE 2026-12-17.** Adopted the existing Center Master dialog with a registry entry, the legacy allowlist entry, token-owned organisation scope, the existing administrator/HR role-set policy, POST/PUT guards, and the `CustomFieldsSection` hook. The form preserves the existing project controls, including `SearchableSelect` for Center Manager; no new dropdown UI was introduced. Required answers are refused before the center row is created, valid answers save with create and update, another organisation cannot update the row, role-limited fields stay limited, and sensitive answers are masked.

**Verified:** red-first PHP and frontend tests; final `FieldOrgLocationTest` 5 tests / 35 assertions; Center Master jsdom test 1/1; scoped TypeScript exit 0; checklist generator 212 rows with 21 DONE, 73 NOT REACHED, 118 NOT APPLICABLE, 24 A4 and 5 A3; `FieldOrgLocationTest` + `FieldChecklistTest` + `FieldRegistryTest` 21 tests / 878 assertions. Raw evidence is `_evidence/s12-org-locations-output-20261217.md`.

**Not verified:** a fresh real-browser Centers proof, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3 for this slice (no migration was required), deploy rehearsal, the next S12 entity (`hrms_departments`), and S13-S20. The owner-gated import decision remains not reached.

## 29. 17 December 2026: S12 organisation departments

**S12 `hrms_departments` entity slice Status: DONE 2026-12-17.** Adopted the existing DepartmentCreateWizard and EditDepartmentDialog with a registry entry, the legacy allowlist entry, token-owned organisation scope (`sub_institute_id`, nullable in the host schema), the existing administrator/HR role-set policy, and guards for the department and reporting-line write route families. The wizard and edit dialog use the existing `CustomFieldsSection` / `DynamicField` controls and preserve the project’s existing `SelectInput` dropdown UI; no new dropdown UI was introduced. Required answers are refused before a department is created, valid answers save with create and update, cross-tenant update is refused, role-limited fields stay limited, and sensitive answers are masked.

**Verified:** red-first PHP and frontend tests; final `FieldDepartmentTest` 4 tests / 45 assertions; DepartmentCreateWizard + EditDepartmentDialog jsdom test 2/2; scoped TypeScript exit 0; checklist generator 212 rows with 22 DONE, 72 NOT REACHED, 118 NOT APPLICABLE, 24 A4 and 5 A3; `FieldDepartmentTest` + `FieldChecklistTest` + `FieldRegistryTest` 20 tests / 889 assertions. Raw evidence is `_evidence/s12-hrms-departments-output-20261217.md`.

**Not verified:** a fresh real-browser Department Management proof, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3 for this slice (no migration was required), deploy rehearsal, the next S12 entity, and S13-S20. No schema migration or JSON column was added; test tables are in-memory only.

## 30. 17 December 2026: S12 department policies

**S12 `department_policies` entity slice Status: DONE 2026-12-17.** Adopted the existing PoliciesTab create/edit form with a registry entry, the legacy allowlist entry, token-owned organisation scope, the existing administrator/HR role-set policy, and POST/PUT guards. The form uses the existing `CustomFieldsSection` / `DynamicField` controls and preserves the project’s existing `SelectInput` status dropdown; no new dropdown UI was introduced. Required answers are refused before a policy is created, valid answers save with create and update, cross-tenant access is refused, role-limited fields stay limited, and sensitive answers are masked.

**Verified:** red-first PHP and frontend tests; final `FieldDepartmentPolicyTest` 4 tests / 33 assertions; PoliciesTab jsdom create/edit test 2/2; scoped TypeScript exit 0; checklist generator 212 rows with 23 DONE, 71 NOT REACHED, 118 NOT APPLICABLE, 24 A4 and 5 A3; `FieldDepartmentPolicyTest` + `FieldDepartmentTest` + `FieldChecklistTest` + `FieldRegistryTest` 24 tests / 923 assertions. Raw evidence is `_evidence/s12-department-policies-output-20261217.md`.

**Not verified:** a fresh real-browser Department Management Policies proof, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3 for this slice (no migration was required), deploy rehearsal, the next S12 entity, and S13-S20. No schema migration or JSON column was added; test tables are in-memory only.

## 31. 17 December 2026: S12 department rules

**S12 `department_rules` entity slice Status: DONE 2026-12-17.** Adopted the existing RulesTab create/edit form with a registry entry, the legacy allowlist entry, token-owned organisation scope, the existing administrator/HR role-set policy, and POST/PUT guards. The form uses the existing `CustomFieldsSection` / `DynamicField` controls and preserves the project's existing `SelectInput` Category and Status dropdowns; no new dropdown UI was introduced. Required answers are refused before a rule is created, valid answers save with create and update, cross-tenant access is refused, role-limited fields stay limited, and sensitive answers are masked.

**Verified:** red-first PHP and frontend tests; final `FieldDepartmentRuleTest` 4 tests / 33 assertions; RulesTab jsdom create/edit test 2/2; scoped TypeScript exit 0; checklist generator 212 rows with 24 DONE, 70 NOT REACHED, 118 NOT APPLICABLE, 24 A4 and 5 A3; `FieldDepartmentRuleTest` + `FieldDepartmentPolicyTest` + `FieldDepartmentTest` + `FieldChecklistTest` + `FieldRegistryTest` 28 tests / 957 assertions. Raw evidence is `_evidence/s12-department-rules-output-20261217.md`.

**Not verified:** a fresh real-browser Department Management Rules proof, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3 for this slice (no migration was required), deploy rehearsal, the next S12 entity, and S13-S20. No schema migration or JSON column was added; test tables are in-memory only.

## 32. 17 December 2026: S12 department SOPs

**S12 `department_sops` entity slice Status: DONE 2026-12-17.** Adopted the existing SopsTab upload/edit forms with a registry entry, the legacy allowlist entry, token-owned organisation scope, the existing administrator/HR role-set policy, and POST/PUT guards (including the existing POST update used for multipart uploads). The forms use the existing `CustomFieldsSection` / `DynamicField` controls and preserve the project's existing `SelectInput` Status dropdown; no new dropdown UI was introduced. Required answers are refused before an SOP is created, valid answers save with upload/create and update, cross-tenant access is refused, role-limited fields stay limited, and sensitive answers are masked.

**Verified:** red PHP test; red contract replay after a temporary hook-disable mutation (the test was authored before implementation but its initial red run was omitted); final `FieldDepartmentSopTest` 4 tests / 34 assertions; SopsTab jsdom create/edit test 2/2; scoped TypeScript exit 0; checklist generator 212 rows with 25 DONE, 69 NOT REACHED, 118 NOT APPLICABLE, 24 A4 and 5 A3; `FieldDepartmentSopTest` + `FieldDepartmentRuleTest` + `FieldDepartmentPolicyTest` + `FieldDepartmentTest` + `FieldChecklistTest` + `FieldRegistryTest` 32 tests / 992 assertions. Raw evidence is `_evidence/s12-department-sops-output-20261217.md`.

**Not verified:** a fresh real-browser Department Management SOP proof, actual remote file upload/download against storage, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3 for this slice (no migration was required), deploy rehearsal, the next S12 entity, and S13-S20. No schema migration or JSON column was added; test tables are in-memory only.

## 33. 17 December 2026: S12 document folders

**S12 `document_folders` entity slice Status: DONE 2026-12-17.** Adopted the existing My Department Documents and Department Documents folder-create dialogs with a registry entry, the legacy allowlist entry, token-owned organisation scope (`sub_institute_id`), and a `DocumentFolderPolicy` adapter that delegates record ACL decisions to the existing `DocumentAccess` service. Added guards for the department create, self-service create, duplicate, rename, and move routes. Both folder-create dialogs use the existing `CustomFieldsSection` / `DynamicField` controls and preserve the project's existing `SearchableSelect` move-folder dropdown; no new dropdown UI was introduced. Required answers are refused before a folder is created, valid answers save with create and PATCH rename, cross-tenant access is refused, role-limited fields stay limited, and sensitive answers are masked.

**Verified:** red-first PHP test; red-first frontend source-wiring contract; final `FieldDocumentFolderTest` + `FieldRegistryTest` + `FieldChecklistTest` 20 tests / 884 assertions; frontend source contract 1/1; scoped TypeScript exit 0; checklist generator 212 rows with 26 DONE, 68 NOT REACHED, 118 NOT APPLICABLE, 24 A4 and 5 A3. The full `tests/Feature/Fields` suite returned 197 passed and 2 unrelated pre-existing failures, so it is not claimed green. Raw evidence is `_evidence/s12-document-folders-output-20261217.md`.

**Not verified:** direct document-screen browser rendering (the Node harness cannot parse the existing `folder-icon-3d.css` import), full project/frontend regression, mutation proof, MariaDB 10.1/db3/live schema, remote document storage proof, deploy rehearsal, merge, push/PR, the next S12 row, S13-S20, and reviewer/CI outcome. No schema migration or JSON column was added; test tables are in-memory only.

## 34. 17 December 2026: S12 product master census closure

**S12 `g2g_product_master` closure Status: DONE 2026-12-17.** The first remaining census row was checked against the current g2gv0 Product Portfolio sources. The master-product page reads master records, while current writes are for sub-product/offer records; no current g2gv0 form or frontend writer for a tenant-owned `g2g_product_master` record was found. Per the handover, the row is closed as `NOT APPLICABLE (A3)` with an explicit generator reason. No registry entry, guard, policy, migration, JSON column, frontend form, or dropdown UI was added.

**Verified:** red-first `FieldChecklistTest` failed because the row was `NOT REACHED`; after the explicit `NO_FRONTEND_FORM` entry, the generator produced 212 rows with 26 DONE, 67 NOT REACHED, 119 NOT APPLICABLE, 24 A4 and 6 A3; `FieldChecklistTest` + `FieldRegistryTest` passed with 17 tests / 852 assertions. Raw evidence is `_evidence/s12-product-master-closure-output-20261217.md`.

**Not verified:** full PHP/frontend regression, fresh Product Portfolio browser proof, mutation proof, MariaDB 10.1/db3, deploy rehearsal, merge, push/PR, CI/reviewer outcome, the next S12 row, and S13-S20. No schema migration or JSON column was added.

## 35. 18 December 2026: S12 organisation profile

**S12 `org_details` entity slice Status: DONE 2026-12-18.** Adopted the existing Organization Information edit panel and token-authenticated organization profile upsert. Added the registry and legacy allowlist entries, an organisation-aware guard path for the singleton row, and the existing shared custom-field section and hook. The existing Industry and Organization Type project dropdown controls remain in use; no new dropdown UI was introduced. Missing required answers are refused before the profile row is created, valid answers save with the profile row, another organisation cannot read the row's answers, role-limited fields stay limited, and sensitive answers are masked.

**Verified:** red-first PHP and frontend tests; final `FieldOrgDetailsTest` + `FieldRegistryTest` + `FieldChecklistTest` 22 tests / 895 assertions; Organization Information jsdom test 1/1; scoped TypeScript exit 0; checklist generator 212 rows with 27 DONE, 66 NOT REACHED, 119 NOT APPLICABLE, 24 A4 and 6 A3. Raw evidence is `_evidence/s12-org-details-output-20261218.md`.

**Not verified:** fresh real-browser Organization Profile proof, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3 for this slice (no migration was required), deploy rehearsal, the next S12 entity, S13-S20, and reviewer/CI outcome. No schema migration or JSON column was added; test tables are in-memory only.

## 36. 18 December 2026: S12 Shift Master

**S12 `hrms_shifts` entity slice Status: DONE 2026-12-18.** Adopted the existing Shift Master dialog with a registry entry, legacy allowlist entry, token-owned organisation scope, the existing administrator/HR role-set policy, and guards for create, update, and the Employee Directory assignment route. The Shift Master dialog uses the existing `CustomFieldsSection` / `DynamicField` controls and preserves the project's existing colour buttons, time inputs, and status `Switch`; no new dropdown UI was introduced. Required answers are refused before a shift is created, valid answers save with create, update, and assignment, cross-tenant updates are refused, role-limited fields stay limited, and sensitive answers are masked.

**Verified:** red-first PHP and frontend tests; final `FieldShiftTest` + `FieldOrgDetailsTest` + `FieldRegistryTest` + `FieldChecklistTest` 26 tests / 931 assertions; Shift Master jsdom test 1/1; scoped TypeScript exit 0; checklist generator 212 rows with 28 DONE, 65 NOT REACHED, 119 NOT APPLICABLE, 24 A4 and 6 A3. Raw evidence is `_evidence/s12-hrms-shifts-output-20261218.md`.

**Not verified:** fresh real-browser Shift Master proof, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3 for this slice (no migration was required), deploy rehearsal, the next S12 entity, S13-S20, and reviewer/CI outcome. No schema migration or JSON column was added; test tables are in-memory only.

## 37. 18 December 2026: S12 group delegate census closure

**S12 `group_delegates` closure Status: DONE 2026-12-18.** Source inspection confirmed that `group_delegates` is a technical pointer maintained by `App\\Services\\Group\\GroupDelegates` when a group administrator enters a branch. The Employee Directory form and its listed write routes write `tbluser`, not this pointer table; no current g2gv0 form authors a group-delegate record. The candidate is therefore explicitly closed as `NOT APPLICABLE (A3)`. No registry entry, guard, policy, migration, JSON column, frontend form, or dropdown UI was added.

**Verified:** red-first checklist test failed while the row was `NOT REACHED`; after the explicit generator closure, `FieldChecklistTest` passed 10 tests / 717 assertions and the checklist generator reported 212 rows with 28 DONE, 64 NOT REACHED, 120 NOT APPLICABLE, 24 A4 and 7 A3. Raw evidence is `_evidence/s12-group-delegates-output-20261218.md`.

**Not verified:** fresh real-browser Employee Directory proof, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3 for this classification (no migration was required), deploy rehearsal, merge, push/PR, CI/reviewer outcome, the next S12 row, and S13-S20. No schema migration or JSON column was added.

## 38. 18 December 2026: S12 GTM outreach messages

**S12 `gtm_outreach_messages` entity slice Status: DONE 2026-12-18.** Adopted the existing GTM Messages New message and editable message dialogs with a registry entry, legacy allowlist entry, token-owned `sub_institute_id` scope, the existing administrator/executive role-set policy, and guards for create, edit, and submit. The dialogs use the shared `useCustomFields` / `CustomFieldsSection` controls and preserve the existing Account and Contact native dropdown UI; no new dropdown UI was introduced. Required answers are refused before a message row is created, valid answers save with create and PATCH edit, and the frontend jsdom test proves the answer travels in the same draft request. The sequence bulk-submit route remains a lifecycle action without one record id or a custom-field form and was not given an unsafe record guard.

**Verified:** red-first PHP and frontend tests; final focused `FieldGtmOutreachMessageTest` + `FieldRegistryTest` + `FieldChecklistTest` 21 tests / 877 assertions; GTM outreach jsdom test 1/1; checklist generator 212 rows with 29 DONE, 63 NOT REACHED, 120 NOT APPLICABLE, 24 A4 and 7 A3. Raw evidence is `_evidence/s12-gtm-outreach-messages-output-20261218.md`. Scoped TypeScript found only three pre-existing errors in `lib/signals/outreach-model.ts`; the new files had no reported errors.

**Not verified:** fresh real-browser GTM Outreach proof, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3 for this slice (no migration was required), deploy rehearsal, merge, push/PR, CI/reviewer outcome, remaining S12 rows, and S13-S20. No schema migration or JSON column was added; no email, SMS, or other message was sent.

## 39. 18 December 2026: S12 GTM campaigns

**S12 `gtm_campaigns` entity slice Status: DONE 2026-12-18.** Adopted the existing GTM Campaigns create/edit dialog with a registry entry, legacy allowlist entry, token-owned `sub_institute_id` scope, the existing administrator/executive role-set policy, and guards for campaign create, member add, and campaign PATCH. The dialog uses the shared `useCustomFields` / `CustomFieldsSection` controls and preserves the existing Kind, Owner, Segment, and Industry pack project `Select` controls; no new dropdown UI was introduced. Required answers are refused before a campaign row is created, valid answers save with create and PATCH edit, cross-tenant updates are refused, role-limited fields stay limited, and non-privileged sensitive list values are omitted.

**Verified:** red-first PHP and frontend tests; final focused `FieldGtmCampaignTest` + `FieldGtmOutreachMessageTest` + `FieldRegistryTest` + `FieldChecklistTest` 25 tests / 907 assertions; GTM campaign jsdom test 1/1; checklist generator 212 rows with 30 DONE, 62 NOT REACHED, 120 NOT APPLICABLE, 24 A4 and 7 A3. Scoped TypeScript found only three pre-existing errors in `lib/signals/outreach-model.ts`; no campaign-related error was reported.

**Not verified:** fresh real-browser GTM Campaigns proof, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3 for this slice (no migration was required), deploy rehearsal, merge, push/PR, CI/reviewer outcome, remaining S12 rows, and S13-S20. No schema migration or JSON column was added.

## 40. 18 December 2026: S12 GTM segments

**S12 `gtm_segments` entity slice Status: DONE 2026-12-18.** Adopted the existing GTM Campaigns Segments tab and segment create/edit dialog with a registry entry, legacy allowlist entry, token-owned `sub_institute_id` scope, the existing administrator/executive role-set policy, and guards for segment create and PATCH. The dialog uses the shared `useCustomFields` / `CustomFieldsSection` controls and preserves the existing segment-kind `Select` and filter controls; no new dropdown UI was introduced. Required answers are refused before a segment row is created, valid answers save with create and PATCH edit, cross-tenant updates are refused, role-limited fields stay limited, and non-privileged sensitive list values are omitted.

**Verified:** red-first PHP and frontend tests; final focused `FieldGtmSegmentTest` + `FieldGtmCampaignTest` + `FieldGtmOutreachMessageTest` + `FieldRegistryTest` + `FieldChecklistTest` 29 tests / 937 assertions; GTM segment jsdom test 1/1; checklist generator 212 rows with 31 DONE, 61 NOT REACHED, 120 NOT APPLICABLE, 24 A4 and 7 A3. Scoped TypeScript found only three pre-existing errors in `lib/signals/outreach-model.ts`; no segment product/test error remained.

**Not verified:** fresh real-browser GTM Campaigns/Segments proof, full PHP/frontend regression, mutation proof, MariaDB 10.1/db3 for this slice (no migration was required), deploy rehearsal, merge, push/PR, CI/reviewer outcome, remaining S12 rows, and S13-S20. No schema migration or JSON column was added.

## 41. 21 December 2026: Claude's closing check (S14 regression) and what is left

**Found:** Codex never ran the whole PHP batch while adding Stage B entities, so four tests still pinned the old fifteen records: `FieldCrmGuardTest` (it required every `crm`-module record to be a `crm_*` controller record; the `gtm_*` records have their own focused tests), `FieldDefinitionApiTest` (module list, label by index, crm count, total count), `FieldDefinitionApiTest` "every screen opens a form" (a 429 from the Platform Services rate-limit bucket, 31 records x 2 screens in a minute) and `FieldSettingsCharacterisationTest` (15). Fixed by comparing with the allowlist itself instead of a hand-kept number, and by switching `AiRateLimit` off in the one test that is not about the limit. No assertion about behaviour was weakened.

**Verified by a command on 21 Dec (V):** PHP field batch (`tests/Feature/Fields`, `tests/Unit/Fields`, the characterisation test, the MariaDB 10.1 safety test): **OK, 637 tests, 7,739 assertions** (before the fixes: 4 failures). Front end `lib/fields`, `lib/platform`, `lib/gtm`: **877 of 877**.

**State:** `CODEX-LOG.md` shows S0 to S11 done and S12 under way. `CHECKLIST.md`: 212 rows: 31 DONE, 120 NOT APPLICABLE, **61 NOT REACHED** (Talent 20, Capability 8, Task 10, Sales & Marketing 6, LMS 3, HRIT 3, Support 1, nine others without a menu row). S13 (import, owner decision), S15 (consolidated mutation record), S16 (final cold review), S17 (five-outsiders kit), S18 (final Gujarati documents), S19 (clean-up) and S20 are NOT done. hp_erp `Milan-2` was 38 commits and g2gv0 `milan1` 14 commits ahead of origin at the check (PRs #659 and #456 are the earlier ones); nothing merged or deployed. The sentinel data on dev is still in place (S19).

**Not verified (U):** a fresh real-browser pass after Codex's changes; the mutation harnesses; db3.

## 42. 21 December 2026 (second part): S12 batch by Claude: 11 more records, 18 closures, 32 rows left

**What was done.** A read-only triage read the 61 NOT REACHED rows from source (agent-read; two of its claims re-checked by me: `routes/gtm.php:62` and `routes/api.php:1164`). 18 rows are NOT APPLICABLE (16 x A3, 2 x A4: version snapshots, child rows, link tables, saved views, an edit-only catalogue, a connection setting), each with its evidence in `make_checklist.py`. Three workers then adopted records in disjoint files (`_evidence/s12-batch/BRIEF.md`; red first, one test file per record, no commits by the workers): **11 adopted** - `hrms_holidays`, `hrms_expense_categories`, `lms_virtual_classroom`, `crm_email_templates`, `task_management_backlog_items`, `talent_team_members`, `gtm_renewals`, `s_competency_frameworks`, `s_competency_assessment_cycles`, `s_performance_goals`, `s_performance_appraisals`. `CHECKLIST.md` now: **42 DONE, 138 NOT APPLICABLE, 32 NOT REACHED**.

**Verified by a command (V):** PHP field batch 695 tests, one failure (the module list in `FieldDefinitionApiTest`, now compared without order), the three shared test files re-run OK (47 tests, 1,320 assertions); front end 1,946 of 1,946 (`lib/fields, platform, gtm, crm, leave, hrms, lms, task, talent, competency`). Not verified (U): a real browser on any of the 11 screens; db3; the mutation harnesses on the new code.

**Policy limits worth knowing:** `s_competency_frameworks` and `s_competency_assessment_cycles` use `menu_right`; their hosts use `capgate` (an administrator is always let in), which no policy type expresses, so an administrator with no edit row on that screen can still save the record but the answers of an EDIT are refused with a visible `custom_fields.error` (pinned by a test per record). `task_management_backlog_items` lists all nine roles (the host lets any signed-in person write). `hrms_holidays` uses the leave role set, an approximation of the configurable leave matrix.

**The 32 rows left, and why.**
- *Parked, needs another session's uncommitted file (6):* `talent_interview_schedules` (done by a worker, parked in `_evidence/s12-batch/parked/` because its isolation test needs the tenant check in `talent_interviewschedulescontroller::update`, uncommitted since 19 Dec; at HEAD that host updates another organisation's row: a host bug), `talent_offboarding_cases`, `s_mobility_jobs`, `s_mobility_succession_plans`, `talent_job_applications`, `s_performance_cycles` (their forms or controllers are modified and uncommitted by the Talent session).
- *Registry cannot express it (2):* `task_management_workstreams` and `task_management_workstream_kpis` have no organisation column (the organisation comes through the parent project): needs "organisation via parent" in `RecordLocator`/`Entity`.
- *Simple, not attempted (8):* `g2g_data_connectors`, `g2g_signal_contacts`, `report_schedules`, `s_performance_compensation_revisions`, `s_performance_bonus_awards`, `s_mobility_applications`, `task_management_dependencies`, `task_deadline_extensions`.
- *Medium (7), several write routes or side effects:* `gtm_deals`, `s_competency_certifications`, `s_users_skills`, `s_performance_calibration_sessions`, `talent_job_postings`, `s_mobility_promotions`, `s_mobility_transfers`.
- *Large (7), wizard or nested saves:* `g2g_company_opportunities`, `talent_evaluation_form`, `g2g_simulation`, `hrms_expense_claims`, `task_management_projects`, `task`, `reports`.
- *Owner decision (2):* `g2g_product_offers` (the form writes the product master in one transaction; `g2g_product_master` was closed NOT APPLICABLE on a premise the triage contradicts), `document_master` (metadata is edited after upload and AI processing).

**Found, not changed (not ours):** `services/talent/hiring-team.ts` `add()` spreads the signed-in context after the payload, so the chosen employee's `user_id` is overwritten by the signed-in user's id (HR can only add themselves); `talent_interviewschedulescontroller::update` has no tenant check at HEAD.

## 43. 21 December 2026 (third part): consolidated mutation record, final cold review, and what was fixed from it

**S15 (V):** five harnesses, 108 mutations, 107 killed, files restored byte for byte; the one survivor (A2) is unreachable by construction: `_evidence/mutation/CONSOLIDATED-20261221.md`. Two false alarms (L1, L3: ambiguous one-line anchors after the Holiday work duplicated the lines) were fixed in the harness and re-run: killed.

**S16:** an outside reviewer given only the approved prompt and the code returned a report saved unedited in `_evidence/reviews/cold-review-20261221.md`. Its ten gaps, triaged by me (each claim below that I changed was re-checked in source and pinned by a test that failed first, `FieldColdReviewGapsTest`):
- **Gap 10, FIXED (real, and it bites Gujarati users):** `Str::ascii('ઇમરજન્સી સંપર્ક નંબર')` is empty, so every field named in Gujarati got the key `field` and the second one was refused with a sentence naming somebody else's field. A repeated name is now refused by its own name; the key gets `_2`, `_3`.
- **Gap 7, FIXED:** the Administrator of an organisation created after migration `2027_01_16_094000` got no Field settings right (a 403 on the whole screen). New `App\Services\Fields\FieldsProvisionRights`, called from `TenantProvisioner::seedMenuRights` (same pattern as Master Setup and Help Guide). The one-line hook sits in a file the Talent/Organisation session also has uncommitted; it was committed on its own as a single-hunk commit.
- **Gap 3, half FIXED:** the older DELETE kept the unique `live_key`, so a removed name could never be made again; it now frees it. NOT changed: the older definition routes still take the organisation from the hydrated scope, are not audited and still delete; they must stay until the new front end is deployed (deploy order), then be retired: owner decision.
- **Not changed, written down:** 1 `resolve` shows field definitions (labels, choices) to any signed-in person who opens a form, sensitive ones included (answers stay masked; low); 2 the guard answers 422 naming required custom fields before the host's own 403 (low information leak); 4 employees made by accepting an offer or by CSV import skip "required" (import is an owner decision; the accept route is the Talent session's file); 5 the editor still offers "Required" on `crm_products`, whose host cannot enforce it (small defect: hide the switch for a record with no guard entry); 6 "required" is skipped for a person who cannot edit that field (by design: nobody can be forced to answer what they may not enter); 8 hiding an offered field gives no cross-organisation preview; 9 number and date filters are equality only (sort exists); `lib/platform/fields.ts` keeps unused create/update/delete helpers; marking a field sensitive later leaves earlier audit rows in plain text; a platform field's rename clash check uses organisation 0.

**Also fixed:** `_evidence/tools/phpunit_hold.py` crashed (`stdout` None) on test output with non-Latin characters; it now reads UTF-8.

**Verified (V):** PHP field batch **OK: 700 tests, 8,421 assertions**. Front end 1,946 of 1,946 (earlier run, unchanged since). Not verified (U): a real browser on any screen added today; db3; the S12 records have no mutation harness of their own.

**Left in the g2gv0 working tree on purpose (uncommitted, parked with the interview-schedule entity):** `components/domain/talent/recruitment/recruitment-action-drawer.tsx` (the drawer asks the custom questions and sends them with the interview) and `lib/talent/interview-schedule-custom-fields.test.tsx` (8 tests, green). Do NOT commit them until the registry entry and test in `_evidence/s12-batch/parked/` are put back, which needs the Talent session to commit the tenant check in `talent_interviewschedulescontroller::update` first; committed alone they would be a dead control (a cold-review finding).

**Resume point for whoever continues:** the 32 NOT REACHED rows in `CHECKLIST.md` (list and reasons in section 42), then S13 (import, owner decision), S18 (follow `03-USER-GUIDE-GUJARATI.md` in a real browser and fix it), the five-people test (`_evidence/usertest/USERTEST-KIT.md`), S19 clean-up. A real-browser pass of the 11 records adopted on 21 Dec is also owed (`fs_review_pass.cjs` is the model).
