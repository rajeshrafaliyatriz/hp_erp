# Platform Services - Field Settings: review, redesign, build and proof

Living log. **Read this file first in any new session, then `_original/TASK-AS-PASTED.md` (the owner's exact words and his three answers) and `PLAN-APPROVED-2026-12-15.md` (the approved plan: the four answers, the rewritten prompt `PROMPT-V2-APPROVED.md` that replaces the task text, the evidence, the architecture, the phases, the findings and the decisions). The owner's 11 execution rules (in `_original/`) still apply unchanged.** After any context compaction, re-read all three before doing anything else. Do not rely on a chat summary. One Platform Services menu at a time: the other menus belong to other sessions.

**Started:** 15 Dec 2026 (plan approved the same day). **Repos:** hp_erp (Laravel back end, branch `Milan-2`) and g2gv0 (Next.js front end, branch `milan1`).
**Approved plan (original):** `C:\Users\MILAN\.claude\plans\pasted-content-id-58bd-i-want-enchanted-snail.md`; repo copy `PLAN-APPROVED-2026-12-15.md`. Where the plan and this log disagree, this log wins.

## 0. Rules for this work

- **Tags on every claim:** `verified` (I ran it and saw it), `read in source`, `inferred`, `unverified`, `web` (a search snippet; primary page still to be read). A sub-agent's report is `agent-read` until I check at least two of its claims (`Docs/agentic-crm/SESSION-RULES.md` step 3).
- **Owner's answers, 15 Dec 2026** (during planning): (1) a platform field is **offered**; each organisation switches it on or off; values stay in the record's organisation. (2) Branches: a **per-field choice** ("this organisation" or "this organisation and its branches"), default this organisation. (3) **Dev and db3 together with safeguards**: each migration to dev first and to db3 once its tests pass; dry run, scratch-table probe `zz_probe_<change>`, before-image, tested undo, one file at a time with `--path=`, SELECT check, one row in `docs/agentic-crm/DB-CHANGELOG.md` per change; no deleting data, no dropping tables; the owner pushes and deploys. db3 holds real people since 14 Dec (Future Varsity): treat it as live.
- **Commits:** small local commits per task, my own files by explicit path (lower-case `docs/...` in `git add`), `git diff --cached --name-only` before every commit; never push, no new branches or worktrees; a line in `Docs/agentic-crm/00-PROGRESS.md` for every CRM file touched (`CLAUDE.local.md`).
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
| 1 | Evidence: SELECT-only measurement (dev, db3), generated census, look-only browser pass, primary-source reading, findings register | **in progress:** E1 measurement DONE (dev and db3, `_evidence/dev-measure/SUMMARY.md`); E3 "before" browser pass DONE (`_evidence/browser/BEFORE-PASS.md`); E4 primary sources DONE (`_evidence/web-reports/01-primary-sources.md`, 9 of 11 pages read); E2 census: an agent is building it (`_evidence/census/`) |
| 2 | Contract: truth table R1-R5, registry and RecordPolicy interface, wire shapes, migration list, characterisation tests of today's endpoints, scale check, Gujarati decisions | open |
| 3 | Back end (tracks A domain, B integration, C front end) | open |
| 4 | Employee as a thin vertical slice (define a field on the screen, Add wizard shows it, saves, Edit, Directory column) | open |
| 5 | Breadth: Stage A (employee full depth, Leave, CRM), then Stage B (census order) | open |
| 6 | Verification at the milestones | open |
| 7 | Design passes (Unslop, impeccable, Vercel, frontend-design) and the five-person unaided rounds | open |
| 8 | Gujarati report, decisions, user guide; db3 migration by migration; clean-up; stop | open |

## 4. Findings register (seeded from the plan; `FS-nnn`)

Status key: open / fixed (with proof) / reported (not part of this build). Full text of each is in `PLAN-APPROVED-2026-12-15.md` Part 8.

| Id | Sev | Short | Status |
|---|---|---|---|
| FS-001 | High | "Required" never enforced | open |
| FS-002 | High | Add Employee wizard has no custom fields | open (verified in a real browser 15 Dec: none of the 6 steps shows it, no call asks for it) |
| FS-003 | High | Value endpoints behind Platform Services right (HR) | open (db3 measured 15 Dec: **no hr_manager profile holds any Platform Services row**; dev: 2 profiles hold the hrms row) |
| FS-004 | Medium | Definition writes need only `view` | open |
| FS-005 | High | Answers not checked against options / date | open |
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
| FS-018 | High | No PHPUnit test for the feature | open |
| FS-019 | closed | Column differences on db3: **none** on the three tables (M, 15 Dec); db3 key tables are `ROW_FORMAT=COMPACT`, so new tables say `ROW_FORMAT=DYNAMIC` | closed |
| FS-020 | High | "Saved." shown when answers were refused | open |
| FS-021 | High | Record ownership check: no record right, ignores deleted | open |
| FS-022 | Medium | Module never compared with table | open |
| FS-023 | Medium | Empty slug passes; no unique key | open |
| FS-024 | Medium | Report builder: display-only; saved report throws on deleted field | open |
| FS-025 | Info | Dev: 3 definitions, 0 answers; `crud_table`; merge services re-point answers | noted |
| FS-026 | Medium (legacy) | `userReportController` request string in SELECT; `CustomModuleController` DDL | reported |
| FS-027 | **High** | **Reorder wipes help text and validation** | open |
| FS-028 | High | No Field Settings right of its own | open |
| FS-029 | Medium | HR passes the employee save, refused on the values | open |
| FS-030 | Medium | 12 CRM create modals have no custom fields | open |
| FS-031 | Medium | Shared section imported across domains; 16 copies of the wiring | open |
| FS-032 | Low | Notice never clears; raw `&rsquo;`; four names | open |
| FS-033 | Medium | `tblfields_data` has no tenant column | open |
| FS-034 | Info | Platform owner may name any organisation | noted |
| FS-035 | High (trap) | `common_to_all = 1` means "on for everyone" in other readers | open |
| FS-036 | High | Value routes: tenant-less accounts, header, delegates | open |
| FS-037 | Medium (outside) | Employee show returns private fields to any colleague | reported |
| FS-038 | Medium | db3 now holds 21 answers (20 on employees, 18 of them empty; 1 on a leave request) and 3 definitions, all organisation 6 (M, 15 Dec); dev holds none | open (characterise on db3's rows) |
| FS-039 | Medium | Add wizard has no slot or Review rows; no deep link | open |
| FS-040 | Medium | Accessibility and form defects of today's page (plus, measured in a browser: 22-px Edit / Remove buttons, the list lags "Field added." by seconds, uppercase eyebrow and headers) | open |

## 5. Decisions

- **Owner (15 Dec):** D1 offer + on / off, D2 per-field branch choice, D3 dev and db3 together with safeguards (see section 0).
- **Defaults standing until he says otherwise (plan Part 9):** D4 platform owners only make fields global; D5 "Hide from forms", no delete button; D6 required applies to new saves only; D7 one sensitive flag; D8 limits 40 fields per screen and 50 choices; D9 presets, no custom pattern; D10 K-12 report only; D11 right via Role & Permissions; D12 existing 15 records keep working; D13 not-applicable rows get a reason; D14 `file` type hidden; D15 deferred features (default, placeholder, show-when, custom pattern, per-field import / export switches); D16 Stage A then Stage B; D17 five testers from the owner.
- **Mine (recorded when made):** (none yet)

## 6. Files changed

New only (nothing tracked was edited yet): everything under `Docs/platform-services/field-settings/` (docs, briefs, `_evidence/dev-measure/` incl. `fs_measure.php`, `_evidence/e2e/fs_e2e_seed.php` + `fs_e2e_cleanup.php`, `_evidence/browser/` incl. `fs_browser_lib.cjs` + `fs_before_pass.cjs`, `_evidence/web-reports/`, `_evidence/census/` by the E2 agent); the memory note `g2g-field-settings-effort.md`. Nothing committed yet.

## 7. Test log

| When | What | Result |
|---|---|---|
| 15 Dec ~14:40 | `fs_measure.php` on dev (`mysql`) and db3 (`live`), read-only session | both ran; `_evidence/dev-measure/SUMMARY.md` (verified, I read both JSON files) |
| 15 Dec ~14:45 | `fs_e2e_seed.php` on dev (first run failed inside its transaction on a script bug and rolled back to 0 rows, verified; second run seeded) | sentinel organisations 99501-99504, 11 users (840-850), session file in the scratchpad (outside the repo), tokens expire in 3 h; **to remove at the end: `fs_e2e_cleanup.php`** |
| 15 Dec ~14:50 | back end on `127.0.0.1:8060` (my own `php artisan serve`, log in the scratchpad); `GET /api/platform/fields` as sentinel admin A | HTTP 200, the 15 allowlisted records |
| 15 Dec ~14:52 | `fs_before_pass.cjs` (real Chromium, front end `localhost:3050` of the Process Builder session, API calls redirected to 8060) | ran end to end, no fatal; results in `_evidence/browser/BEFORE-PASS.md` |

**Servers and test data to clean up at the end:** my `php artisan serve` on 8060 (stop it with TaskStop on its background task or the process I started), the sentinel rows (`fs_e2e_cleanup.php`), the scratchpad session file, `D:/dev/fs-browser-2026-12-15/` screenshots (outside the repo, keep or delete), `next-env.d.ts` if a dev run rewrites it.

## 8. Next steps

1. Phase 1: wait for the E2 census agent; spot-check two of its claims; generate the checklist; mark E2 done.
2. Phase 2: `CONTRACT.md` (truth table R1-R5, registry and RecordPolicy interface, wire shapes, migration list), the characterisation tests of today's `/fields` and `/fields/values` endpoints (the first tests for this feature), `02-DECISIONS-GUJARATI.md`.
3. Then Phase 3 tracks and the Phase 4 employee vertical slice.
