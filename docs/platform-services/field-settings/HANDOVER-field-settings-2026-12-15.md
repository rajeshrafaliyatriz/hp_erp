# Platform Services > Field Settings: progress and handover, end of 15 December 2026

> Written for: the next Claude Code session (16 December 2026) and the owner (Milan). A fresh session must be able to continue from this file alone. Every statement is tagged: **verified** (I ran it or read the row / file today), **read** (read in source), **inferred**, **unverified**. Where something belongs to another session, it says so and is not claimed.

**Stopped at:** 15 Dec 2026, about 18:40 local. **Overall progress: about 62%** (an estimate: foundations 100%, breadth about 45%, verification about 65%, design about 20%, Gujarati documents and clean-up about 3%).
**Branches:** hp_erp `Milan-2` (my work is committed; the last commit of the stop adds these documents), g2gv0 `milan1` (HEAD `74a14ae7`). One worktree each, no new branches, **nothing pushed, nothing deployed**.

---

## 0. Where to start tomorrow, in one paragraph

Read this file, then `00-PROGRESS.md`, then `CONTRACT.md`. Run section 11 "Step 0" (verify the state: other sessions may have changed shared files). The work in flight at the stop was (a) a broad front-end regression run, (b) two read-only reviews (a cold review against the owner's prompt, and a Vercel web-design-guidelines review of the new screens), (c) the Unslop design polish of the editor and the Directory. Their results are in section 8.4 if they finished before the stop; otherwise run them again (prompts are in section 8.4). Then continue with the remaining tasks in section 12, in order: finish the design ledger, Leave end to end, Employee Profile, the import decision, the module-by-module checklist (Stage B honesty), the final verification round, the five-person test, then the three Gujarati documents and the clean-up. **Do not restart, re-research, or redesign anything listed as done.**

---

## 1. Purpose and the owner's requirements (what this effort is)

The owner asked (15 Dec 2026) for **Platform Services > Field Settings** to become a dynamic, multi-tenant, human-friendly custom-field system that works through the real screens, with no developer and no redeploy:

- Example 1: an administrator adds "Emergency Contact Number" to Add Employee through the UI; it appears, validates, saves, shows on Edit, in the Directory (column, filter, export) and in reports.
- Example 2 (isolation): organisation A defines "Employee Identification", B defines "Professional Registration Number", C defines neither; each sees only its own.
- Private vs global: an organisation's field can be made global without exposing anybody's values; hierarchy (tenant / institute / branch / group) investigated; customisation; integration with forms, tables, filters, import / export, reports; a visual configuration with a live preview; central and decentralised use on the same API; proper architecture; a module-by-module checklist; coordination with parallel sessions; real-browser end-to-end tests and a visual / usability review with the design skills (Unslop first); a first-time non-technical person must succeed; **nothing may be demonstrated by hand-editing source or the database**; business decisions explained in simple Gujarati (what it is, an example, my recommendation) before implementing; and a final Gujarati explanation with exact screen URLs and step-by-step instructions.

The owner's words are verbatim in `_original/TASK-AS-PASTED.md` (his 4-question template, his 11 execution rules, the 14-section task) and in `_original/END-OF-DAY-2026-12-15-AS-PASTED.md` (this stop instruction). The approved plan is `PLAN-APPROVED-2026-12-15.md`; the rewritten prompt that replaces the task text is `PROMPT-V2-APPROVED.md`. All under `Docs/platform-services/field-settings/` (git tracks it as lowercase `docs/...`).

### 1.1 Everything the owner has instructed (consolidated)

1. The 4 questions: what a top professional would do that I am not asking for; the rawest material; the specific methods and tools; what other than me or him shows the result is right; then write his prompt and use it for the complete task ("deeper, not bigger").
2. His 11 execution rules (gist: plan first; consistent quality; progress document after every step; preserve context; no hallucination, verify; parallel agents only with coordination; efficient targeted testing; no shortcuts; continuous execution; final verification report; the exact words are in `_original/TASK-AS-PASTED.md`).
3. His three answers (15 Dec): **global = OFFER + ON/OFF per organisation**; **branches = a per-field choice, default "this organisation only"**; **database = dev and db3 together with safeguards** (dry run, `zz_probe_` scratch probe, before-image, tested undo, one file at a time, SELECT-checked; no deleting data, no dropping tables; he pushes and deploys; treat db3 as live).
4. He approved the plan; defaults D4-D17 of the plan stand until he says otherwise (section 7).
5. Standing rules from earlier sessions that apply here (memory files): never push or deploy; stage by explicit path and read `git diff --cached --name-only`; hp_erp `Milan-2` and g2gv0 `milan1` only, no new branches or worktrees; never send any message; at most 3 big agents, agents never start agents, never pass `isolation: "worktree"`; end every message with a one-line status and a rough percent; evidence first, not lazy ("deeper, not bigger", raw-evidence checks, answer his 4-question template); no duplicate screens (extend the existing screen); update `Docs/agentic-crm/00-PROGRESS.md` for every CRM file touched; the user wants decisions that are his explained in simple Gujarati (Latin letters) with an example and a recommendation, and everything else decided by me with the recommended default.
6. **This stop message (15 Dec evening):** stop safely, verify actual state, write this handover, keep the same working style, keep the mandatory design and development rules, provide a ready-to-copy resume prompt and a short Gujarati confirmation, **do not prepare CRM tasks** (a separate fresh session will investigate both projects and write a consolidated CRM report), do not continue implementing after the safe stop.

### 1.2 The mandatory design and development rules (the owner's, to be kept verbatim in spirit)

- Real humans use the screens. They cannot see the backend, database, APIs or business logic. **The visual design itself must tell them what to do**: easy to understand, intuitive, professional, fit for everyday use. **No long explanatory paragraphs to make up for a confusing screen.**
- Use the researched design skills, **Unslop (https://github.com/heydamir/unslop, CC BY 4.0: keep the credit)** first, then impeccable (not installed here: see 8.3), Vercel web-design-guidelines, Anthropic frontend-design for structure; all inside the product's own tokens (`docs/frontend/design-tokens.md`: no redesign, no new colours, no new typography; `globals.css` is the truth where it differs).
- Production-grade only: **no temporary fixes, no unnecessary hardcoded configuration, no mock functionality, no duplicate implementations, no shortcuts**. The real business process must work through the frontend, the backend and the database.

---

## 2. How we work (the style to keep tomorrow)

1. **Understand the system from raw evidence, not from summaries.** Read the source (tag it "read"), run SELECT-only scripts on dev and read-only on db3 (`SHOW CREATE TABLE`, `SHOW COLUMNS` on both hosts: a migration is not a schema), open the screen in a real browser first as a first-time user (look-only pass), and generate a census (routes, screens, tables) before any "all modules" claim. Never trust an earlier document or an agent's report until two of its claims are re-checked by me; agent output is "agent-read" until then.
2. **Research from primary sources.** Web search for how products do it (Salesforce multitenant paper and field-level security, Frappe Custom Field / Property Setter, Odoo `ir.model.fields`, HubSpot properties, OWASP IDOR / ASVS, WCAG 2.2, the DPDP Act and Rules, each design skill's own files). The reports are in `_evidence/web-reports/01-primary-sources.md`. Do not repeat this research.
3. **Find bugs, feature gaps and process gaps** by reading and by running: a findings register `FS-001..` in `00-PROGRESS.md` (cause, fix, proof), each pinned by a characterisation test before it is changed. New gaps found along the way are added the same day.
4. **Decide with a written contract first.** One registry, one dictionary, one resolver, one guard, one client hook (`CONTRACT.md`). Additive migrations only, no DDL at runtime, no JSON columns (db3 is MariaDB 10.1), tenant from the token, never from input (rule R5). Reversible decisions go ahead on my recommended default; **the owner's business decisions are explained first in simple Gujarati in Latin letters: "shu chhe" (what it is), "udaharan" (a real example), "mari salah" (my recommendation), "tamare shu karvanu" (what you must do)**, and wait for him only when the answer is his.
5. **Design with the skills, for real.** Render the real screen at 1440 / 1024 / 390, audit it against Unslop's `references/signs.md`, write the five-line Direction, fix in the skill's order (spacing, colour, icons, copy, type, layout, details, visuals, motion), re-render (at most three renders), run its 19-item checklist, record before / after. Use the repo's own scaffolds (`components/shared/scaffolds`: PageTabs, Field, FormErrorSummary, RecordDrawer, useConfirm), never edit `components/ui/*`.
6. **No workarounds.** A cause is fixed where it is, with a test that fails without the fix. Shared files other sessions edit are patched last, by hunk, and re-read before editing.
7. **Test the actual thing.** PHPUnit on in-memory sqlite through the shared lock (one process at a time), targeted at what changed; the heavy checks once per milestone; a real Chromium pass with sentinel organisations (nothing hand-inserted); database-computed checksums before and after; a 100,000-answer scale check on dev and a db3 clone; **a mutation harness that breaks each safeguard once and expects red, with every file restored byte for byte**; axe and a settle detector; a cold reviewer; five outsiders. A green test that passed first time is suspect: prove it can fail.
8. **Progress documentation after every step** (`00-PROGRESS.md`: phases, findings, decisions, files, test log, next steps), evidence in `_evidence/`, a `DB-CHANGELOG.md` row per database change, and a line in `Docs/agentic-crm/00-PROGRESS.md` for every CRM file touched.
9. **Coordinate.** Other sessions share this git identity (never attribute commits by author), the same dev database and the same PHPUnit lock. Stage only my own paths; never edit their uncommitted files; new behaviour goes in new files; shared hunks are minimal and last; peers are told by message only when needed. Agents: written brief, disjoint files, no commits, no servers, unique scratch prefix, I verify two claims of each report, and I read their diffs.
10. **Say plainly what is not verified.** Every report ends with a one-line status and a rough percent.

---

## 3. What exists now (verified architecture, built and proven)

**Scope rules (CONTRACT.md R1-R5).** Tenant = `school_setup.id` (= `sub_institute_id`). A field has a scope: `org` (this organisation), `group` (this organisation and its branches, through `school_setup.parent_sub_institute_id`), `platform` (offered to every organisation; each switches it on or off in `g2g_field_org_state`; its owner is NULL, never 0; `common_to_all` stays 0 because other readers treat 1 as "on for everyone"). Own active field with the same key wins a clash. Hidden = `status 0`, removed = `is_deleted 'Y'`; `live_key` is unique so names cannot duplicate even under races. The organisation is always the token owner's.

**Back end (hp_erp):** migrations `2027_01_16_09{0,1,2,3,4,5}000_*` (scope / help / live_key; `g2g_field_meta`; `g2g_field_org_state`; `tblfields_data.is_active`; hidden menu row + administrator grants; `preset`), `config/fields.php` (registry: 15 records, 12 CRM + products, employee, leave), `routes/fields.php` (15 routes under `api/platform/field-settings`), `app/Services/Fields/*` (FieldService, ValueStore, FieldRepository, EntityRegistry, ActorFactory, RecordLocator, ListFilter, ReportFields, policies), `app/Domain/Fields/*` (pure resolver, validators, presets, guard validation, record policies), `app/Http/Middleware/CustomFieldsGuard.php` (validates `custom_fields` before a registered host route runs, 422 per field, saves after a 2xx with the host's id), `app/Console/Commands/FieldsBackfillLiveKey.php`. The older routes (`FieldConfigController`, `CustomFieldValueController`, `CustomFieldValues`) were fixed in place and are pinned by `FieldSettingsCharacterisationTest`.

**Front end (g2gv0):** `lib/fields/*` (typed client, hooks `useCustomFields` and `useListFields`, validation shared with PHP through `validation-vectors.json`), `components/domain/fields/*` (`DynamicField`, `CustomFieldsSection`, `CustomFieldFilters`, the editor under `editor/*`), the editor mounted on `app/platform-services/fields-configuration/page.tsx`, the Add Employee wizard (custom step sections, per-step validation, review block), Edit Employee, and the older sixteen screens moved onto the same engine through the shim `components/domain/organization/edit-employee/custom-fields-section.tsx`.

**Done and proven today (all verified):**
1. The owner's examples end to end in real Chromium (field made in the editor, shows in Add Employee, bad phone refused beside the field, employee created, answers in the database; Edit saves; required enforced; hide / show keeps answers; platform owner offers a field, B switches it on, C does not; a group field reaches its branch; A / B / C isolation).
2. **Employee Directory (new today):** up to 3 custom fields as columns (count by window width: 3 at >=1600 px, 2 at >=1280, 1 at >=1100, none below), filters (`cf[<field id>]=<value>`, only for a person who may see every record; bound values; refused with one sentence otherwise), all custom fields in the CSV export (read when Export is clicked; no file is made if they cannot be read). **58 of 58 real-browser checks.**
3. **Reports (new today):** the report builder asks `ReportFields` (the same rules as screens; role-limited and sensitive fields are left out because a report cannot ask who is reading).
4. **Create-time save (new today):** the person who just made a record (Leave applicant, a CRM user with `add` but not `edit`) saves its fields without the right to edit (`ValueStore::persistForRecord(..., created: true)`: the record must be in the organisation and have no answers yet).
5. **Guard entries (new today):** 12 CRM records (`POST api/crm/<x>` with `data.id`, `PUT api/crm/<x>/{id}`) and Leave (`POST api/leave/requests`). Proven on the real Contacts route; contract-checked for all.
6. **CRM create modals (new today, committed as g2gv0 `74a14ae7`):** the 12 modals (lead, organisation, opportunity, campaign, quote, sales order, invoice, ticket, asset, FAQ, service contract, contact) now use `useCustomFields` + `CustomFieldsSection`, send `custom_fields` in the same request, and the contact modal's old second request is gone. Done by three agents, verified by me (two claims each re-checked; test files re-run).
7. **Hook fixes (new today, committed as g2gv0 `74a14ae7`):** `useCustomFields` forgets answers and sentences when a form closes, and typing clears only that field's sentence.
8. **Design polish (new today, committed as g2gv0 `74a14ae7`):** panel button says Cancel until a field is saved, then Done; type tiles equal height; built-in rows solid with a "Built in" line and the same height as field rows (the dashed outline is now only for "Add field"); Directory custom columns follow the window width.
9. **Proofs:** 100,000-answer scale check (dev 10.11 and db3 10.1.48: interactive queries well under the 300 ms budget; the page-load answer read asks for the 3 shown fields only; the all-fields download call 191 ms and 181 ms), a generated route matrix, three mutation harnesses (section 10).

---

## 4. Database and deployment status (verified)

| Item | State |
|---|---|
| Migrations 1-6 on **dev** (`mysql`, MariaDB 10.11.9) | **Applied** one file at a time, rows' checksums unchanged (DB-CHANGELOG row 123; `_evidence/db/fs_db_check-mysql-*.json`). |
| Migrations 1-6 on **db3** (`live`, MariaDB 10.1.48) | **Applied** one file at a time after a before-image (`D:\dev\fs-db3-backup-20261215\`, manifest with SHA-256) and a `zz_probe_` rehearsal (`_evidence/db/fs_db_rehearse-live-*.json`); answers table 21 rows, checksum unchanged. |
| Scratch tables | `zz_probe_fs_*` (rehearsals) and `zz_probe_fs_scale_*` (scale check, dev and db3) were created and dropped by their scripts; each script printed "scratch tables left behind: none". |
| Sentinel test data on **dev** | Organisations 99501-99504 (A, B, C, branch of A), users 840-850 (`fs_e2e_*`), fields ids 4-11 (including the platform-offered "Blood group" id 8, switched on by B), answers, one platform-owner row only if seeded with `--with-platform-owner`. **Must be removed at the very end** with `_evidence/e2e/fs_e2e_cleanup.php`. Tokens last 3 hours: re-mint with `fs_e2e_tokens.php` (section 11). |
| Code deployed anywhere | **No.** Nothing is pushed. The owner pushes and deploys (back end first; the db3 schema is already additive and ahead of the code, which is safe). |
| Other databases touched | None. |

---

## 5. Git state at the stop (verified with `git status` and `git log`)

**hp_erp, branch `Milan-2`, one worktree (my last code commit is `461802e5`; the documents of this stop are committed after it).** My commits today (oldest first): `485e399d` setup and evidence; `98d5e803` five migrations + tests + contract; `c9f0e560` back end + migration 6; `b15a937e` domain core; `2cfc2e34` older routes fixed, filter rule, editor catalogue; `565e5887` `can_manage`, browser passes; `169b85f5` Directory / reports / guard / CRM / Leave + proofs; `461802e5` scale-check figures. **All my hp_erp work is committed.** Uncommitted and mine: nothing except what section 9 lists at the end. Uncommitted and **not mine** (do not touch): `app/Domain/Automation/*`, `app/Http/Controllers/Api/TaskManagement/*`, `app/Services/TaskManagement/*`, `app/Services/Tasks/TaskPublisher.php`, `app/Http/Controllers/HRMS/DepartmentProcess*Controller.php`, `app/Http/Controllers/Platform/ProcessController.php`, `app/Http/Controllers/user/tblmenumasterG2gController.php`, `app/Console/Commands/ScanDepartmentProcessDueSteps.php`, `ProcessMigrateLegacy.php`, `routes/api.php`, `routes/platform.php`, `docs/agentic-crm/DB-CHANGELOG.md`, `docs/multi-institute-hierarchy/*`, `Docs/platform-services/{audit-log,process-builder,workflows-schedules}`, `Docs/support-projects`.

**g2gv0, branch `milan1`, HEAD `74a14ae7`, one worktree.** My commits: `edb01b11` front end of the editor; `0e64962a` editor on the page, Add Employee, older screens moved; `0dab0f46` `can_manage`, Edit Employee save fixed; `6e5a318d` Directory columns / filters / export; `74a14ae7` the twelve CRM create dialogs, the hook fix, the design fixes and the width rule (committed at the stop; the list is section 9). Nothing of mine is left uncommitted in g2gv0. Uncommitted and not mine: `app/platform-services/add-process/*`, `components/domain/organization/department-management/*`, `components/shell/gtg-platform-services-launcher.tsx`, `hooks/use-platform-services-access.ts`, `lib/intelligence-center/coverage-registry.ts`, `lib/ui-regression/platform-launcher-panel.test.tsx`, `packages/platform-services-core/src/registry.ts`, `services/platform/access.ts`, `services/task/index.ts`, `next-env.d.ts`, `components/domain/process/`, `lib/gantt/`, `lib/process/`, `services/support-projects/`, `types/support-projects.ts`.

---

## 6. Bugs, gaps and process gaps

**Fixed (register in `00-PROGRESS.md` section 4, FS-001..040):** required never enforced (FS-001), Add Employee without custom fields (FS-002), HR could not save values (FS-003), definition writes needed only `view` (FS-004), no answer checks (FS-005), reorder wiped help / limits (FS-027), two drifting allow-lists (FS-008), tenant-less / delegate / deleted record handling (FS-021, FS-036), `common_to_all` trap (FS-035), Edit Employee sent the word "Active" so every Directory save was refused 422 (found today in the browser; fixed in `personal-info-tab.tsx`).

**Found today and fixed today:** the Directory table overflowed at 1024 px with three extra columns (now width-based); the closing button said "Done" on an unsaved new field; type tiles of unequal height; dashed outline used for two different meanings; stale sentences in `useCustomFields` after a dialog closed and after typing (reported by all three agents); `person-form` and `person-panel` tests still faking the old route (updated to the new one); the survivors of mutation S2 (answers read without the organisation predicate) and S6 (equivalent, second layer) turned into real tests.

**Known and open (nothing hidden):**
1. **Make-from-another-record creates carry no custom fields:** "Sales order from a quote" and "Invoice from a sales order" (`POST api/crm/sales-orders/from-quote/{id}`, `.../invoices/from-sales-order/{id}`) are not in the guard, so a required custom field is not asked there. Decision needed (section 7).
2. **Silent partial failure:** the CRM modals do not read the reply's `custom_fields: { error }` (a record made but its answers not stored; the guard says so in the reply). The services (`services/crm/index.ts`) return only `data`. Add a notice (small, needs the service to pass the key through).
3. **Leave:** guard entry and the policy / create-time rule are proven in tests, but **not through the real leave controller**, and the Apply for leave form has no custom-field section yet.
4. **Employee import (CSV):** no custom-field columns; the import is a bulk insert with no per-row id (shared, security-sensitive `UserImportController`).
5. **Employee Profile page and My Profile** show no custom fields; the Edit tab does.
6. **Module-by-module checklist** not written; Stage B (Talent, LMS, Competency, Task and every other module) not reached (the census is the denominator: `_evidence/census/`).
7. **Detail pages** of the CRM records still carry their own "Custom Fields" tab (shim, second request): a record's fields are editable in two places.
8. Pressing Create before the custom fields have loaded sends none; the server's 422 sentence then cannot be placed beside an undrawn field (rare).
9. Phone rule accepts a string with no digit (tighten to 7-15 digits in PHP `Presets::isPhone`, TS `validate.ts` and the shared vectors together).
10. The editor panel is a modal at every width (no docked panel at 1440); audit entries for definition / value changes wait for the Audit Log session (`REQUEST-TO-AUDIT-LOG-SESSION.md`).
11. The page subtitle in the launcher registry is stale ("Add the fields this organisation needs to records the product ships..."): it lives in `packages/platform-services-core/src/registry.ts`, a shared file another session has uncommitted edits in: patch last.
12. Pre-existing and **not mine**: axe finds `button-name`, `color-contrast` on avatar initials and a checkbox `label` in the Directory's `DataTable`; CRM regression has 2 failures (`CrmPriceBookController.php` and `CrmVendorController.php` still exist on this branch, which two "routes gone" tests forbid); `lib/signal-review-address-gone.test.ts` fails on other sessions' `lib/intelligence-center/*` lines; the house `Select` puts its `id` on a wrapper div (so a label cannot name it: pass `aria-label`); K-12 `CustomFieldApiController` does `ALTER TABLE` from HTTP (report only).

---

## 7. Decisions

**Approved by the owner (15 Dec):** D1 offer + ON/OFF; D2 per-field branch scope (default this organisation); D3 dev and db3 together with safeguards; the plan itself; the lean first cut; Stage A before Stage B.

**Defaults standing until he says otherwise (plan Part 9):** D4 only platform owners make a field global; D5 no delete button, "Hide from forms" keeps answers; D6 "required" applies to new records and to changes, never retroactively (an unchanged answer is never refused); D7 one "sensitive" flag (masked in lists, filters, exports and reports); D8 limits 40 fields per record, 50 choices; D9 ready-made formats (phone, e-mail, pincode, PAN), no custom regex for new fields; D10 the K-12 `ALTER TABLE` controller is only reported; D11 the right to use Field settings is granted in Role & Permissions (hidden menu row, administrators get it); D12 the existing 15 records keep working; D13 not-applicable modules get a written reason; D14 the `file` type is not offered; D15 deferred: default value, placeholder, show-when, custom pattern, per-field import / export switches; D16 Stage A then Stage B with honest "not reached" rows; D17 five outsiders test it (he supplies them).

**Made today by me (reversible; tell the owner in the Gujarati report):** Directory custom columns by window width (3 / 2 / 1 / 0) with all fields in the export; list filters only for a person who may see every record; a person who just made a record may fill its fields without the right to edit it (record must have no answers yet); reports leave out role-limited and sensitive fields.

**Pending: the owner must decide** (explain each in Gujarati with an example and a recommendation, section 2 item 4):
1. Should "make a sales order from a quote" / "make an invoice from a sales order" ask for custom fields? Recommendation: yes for required ones, by adding the two routes to the guard and showing the section in those dialogs.
2. Employee import with custom-field columns now, or later? Recommendation: later, as its own slice (needs a per-row result report).
3. A "Columns" chooser in the Directory, or keep the width rule? Recommendation: keep the width rule for now.
4. Approve patching the stale page subtitle in `packages/platform-services-core/src/registry.ts` last.
5. Tighten the phone rule to 7-15 digits. Recommendation: yes.
6. He must supply five outsiders (and one platform-owner login person) for the unaided test; I prepare goal cards, an observer script and a result table.

---

## 8. Research, design skills and reviews

### 8.1 Research done (do not repeat)
Primary sources read (`_evidence/web-reports/01-primary-sources.md`: 9 of 11 pages read; the DPDP employment ground not read), the census (`_evidence/census/`), the before browser pass (`_evidence/browser/BEFORE-PASS.md`), the measurements on dev and db3 (`_evidence/dev-measure/SUMMARY.md`).

### 8.2 Design skills: used and not used
- **Unslop** (installed at `~/.claude/skills/unslop`, read in full today: `SKILL.md`, `references/signs.md`): audit run on the editor, the Add-field panel, the Directory (filter row and columns) and the Add Employee "Additional details" step at 1440 / 1024 / 390. Direction written (product: HR administrators add their own questions to forms; character: plain, exact, patient; world: paper forms and the front-desk register; moments: the live preview of the exact input and the plain-word type tiles; signature: the dashed slot where a field will go, used only for "Add field"). Polish mode (light slop; inside the product's tokens). Fixes applied are the five in section 3 item 8. Screenshots: `D:\dev\fs-browser-2026-12-15\design-before\` and `design-after\` (outside the repo; `_evidence/browser/fs_design_shots.cjs` makes them). **Not yet written:** `_evidence/design/UNSLOP-LEDGER.md` (the signs list, per-pass notes and the 19-item checklist with honest ticks) and the second round on the Add Employee step and the offered strip.
- **impeccable:** installed here without its launcher or binary (no `scripts/`, no `~/.impeccable/bin`): its deterministic detector was **not run**; only its method can be applied.
- **Vercel web-design-guidelines:** installed (`~/.claude/skills/web-design-guidelines`, rules bundled in `references/command.md`, pinned SHA-256 in `SKILL.md`). A review agent was started at the stop (8.4).
- **frontend-design:** used for the editor's structure in the plan; not re-run.
- ui-ux-pro-max: evaluated, not used (it generates a design system; ours exists).
- Known remaining slop **not in our files** (report, do not edit): uppercase tracked table headers in the Directory, the shell's uppercase eyebrow, native date input in `FilterBar`.

### 8.3 What I could not run
impeccable's detector; the unaided five-person rounds; the leave controller end to end; a browser check of the CRM modals.

### 8.4 Reviews started at the stop
(a) **Web-design-guidelines review: finished and saved** at `_evidence/reviews/web-design-guidelines-2026-12-15.md` (agent report, **not yet verified by me**; it starts with six PRIORITY items I picked from it: server errors of the editor panel that no control shows, CSV formula injection in the Directory export, `custom.loading` unused in Add Employee, stale memo deps in the Directory (older than this work), `autoComplete tel/email` defaults on custom fields that hold another person's data, and announcements / dead zones / hover states). Tomorrow: confirm each PRIORITY item in the source, fix what is real with a test that fails without the fix, then work through the rest.
(b) **Cold review against `PROMPT-V2-APPROVED.md`:** a fresh agent that was told not to read the progress files. **Outcome: it was stopped at about 18:50 without a report** (its PHPUnit job had waited about 16 minutes in the shared lock queue behind other sessions' runs; I removed that queued job, so no process of mine is left). **Re-run it tomorrow** (a saved report would go to `_evidence/reviews/cold-review-<date>.md`, unedited, into the final Gujarati report as "what an outsider found"); tell it to run tests only if the lock is free, or to read code only: "read only PROMPT-V2-APPROVED.md, then judge the code in the listed paths since hp_erp `9b8394a0` and g2gv0 `2e1c6407`; MET / PARTLY / NOT MET / CANNOT TELL per requirement with file:line; at most 90 lines; verify ten claims yourself; the paths are the Fields folders of both repos, `config/fields.php`, `routes/fields.php`, the guard, the migrations `2027_01_16_09*`, `tests/Feature/Fields`, `tests/Unit/Fields`, and in g2gv0 `lib/fields`, `components/domain/fields`, the CRM create dialogs, the Directory and Add Employee files".

---

## 9. Uncommitted work of this session at the stop (g2gv0, mine)

Edited: `components/domain/crm/create-{asset,campaign,contact,faq,invoice,lead,opportunity,organization,quote,sales-order,service-contract,ticket}-modal.tsx` (12); `components/domain/fields/editor/{copy.ts,field-panel.tsx,field-row.tsx,section-preview.tsx,type-tiles.tsx}`; `components/domain/organization/employee-directory.tsx` (width-based columns); `lib/fields/use-custom-fields.ts` (+ its test); `lib/fields/{copy.test.ts,field-panel.test.tsx,fields-editor.test.tsx}`; `lib/people-tab/{kit.ts,person-form.test.tsx}`.
New: `lib/crm/custom-fields-in-modals-{1,2,3}.test.tsx`, `lib/fields/columns-that-fit.ts`, `lib/fields/columns-that-fit.test.ts`.
hp_erp new and mine: `Docs/platform-services/field-settings/{HANDOVER-field-settings-2026-12-15.md, _original/END-OF-DAY-2026-12-15-AS-PASTED.md, _evidence/tools/phpunit_hold.py, _evidence/browser/fs_design_shots.cjs}` and the updated `00-PROGRESS.md`.
**Update at the end of the stop:** the g2gv0 files above were committed as `74a14ae7` after the broad regression went green (1,619 of 1,619). The hp_erp files above are committed in the last commit of this stop (section 13).

**CRM note (per `CLAUDE.local.md`):** the 12 CRM modals are CRM files touched by this session; a line is in `Docs/agentic-crm/00-PROGRESS.md`. The owner will use a **separate** fresh session for the consolidated CRM report: do not start CRM planning here.

---

## 10. Testing performed and actual results

| What | Result (verified) |
|---|---|
| PHP: `tests/Feature/Fields`, `tests/Unit/Fields`, `FieldSettingsCharacterisationTest`, `FieldsMariaDb101SafetyTest`, `CrmContactReportModuleTest`, `OngoingReportFieldsTest`, `EmployeeDirectoryExperienceTest`, `EmployeeRoleAssignmentTest` | **560 tests, 6,165 assertions, OK** (about 17:37; no PHP change after it). |
| PHP: all `tests/Feature/Crm*Test.php` + `CampaignOldSchemaTest` (regression of the new guard entries) | 576 tests, **2 failures, both not mine** (section 6 item 12). |
| Front end `lib/fields/**` | 687 pass before the CRM and design edits; afterwards: editor suites 148 pass, hook 29 pass, client / list / filters pass. |
| CRM modals (three new files, after the hook fix) | **77 pass, 0 fail, 0 todo.** `person-form` 11, `people-tab` family 79, `people-screen` 40 pass. |
| Scoped `tsc` of my files | exit 0. ESLint on my new / changed files: clean (the Directory's one `set-state-in-effect` error is in HEAD, not mine). |
| Front-end broad regression (`lib/crm`, `leads`, `opportunities`, `people-tab`, `fields`, `product-picker`: 69 test files) | **1,619 tests, 1,619 pass, 0 fail, 0 todo** (about 628 s, finished 18:45). Scoped `tsc` over every file I changed: exit 0. |
| Real browser, Directory | **58 / 58** (steps 1-3: 27, export 10, phone width 6, who is not offered it and what the server refuses 15). Earlier passes (Add / Edit Employee, required, hide / show, offer, group, A / B / C) in `_evidence/browser/after-pass*-results*.json`. |
| Mutation | List filter **12 / 12**; server safeguards 25 (**24 killed, 1 documented equivalent**: S6, a second layer behind S24 / S25); front end **13 / 13**. Files restored byte for byte each time. |
| Scale (100,000 answers, 2,500 people) | dev and db3: filters 0.2-4.4 ms at p95 on the server; page-load answers (3 fields x 500 people) about 1-4 ms; the download call (40 fields x 500 people) 191 ms (dev) and 181 ms (db3), budget 1,000 ms. `_evidence/db/fs_scale_check-{mysql,live}-20261215.json`. |
| Design shots | `design-before` / `design-after` at three widths, axe: no serious or critical issue in the editor or the panel. |

---

## 11. How to resume (commands) and Step 0 (verify first)

**Step 0, before any change:**
1. `git status`, `git log --oneline -15` in both repos; compare with section 5. Other sessions may have edited shared files: `routes/api.php`, `routes/platform.php`, `packages/platform-services-core/src/registry.ts`, `components/shell/*`, `docs/agentic-crm/DB-CHANGELOG.md`, `EmployeeDirectoryController`, `UserImportController`. Re-read before touching any.
2. Read `Docs/agentic-crm/00-PROGRESS.md` and `SESSION-RULES.md` only if a CRM file is touched.
3. Database: `php Docs/platform-services/field-settings/_evidence/db/fs_db_check.php mysql after-6-preset` style read-only checks (see the scripts' headers); never alter without the safeguards; db3 is live.
4. Run the PHP Field settings batch (section 10 first row) through the shared lock: `python -u Docs/platform-services/field-settings/_evidence/tools/phpunit_hold.py <out.txt> tests/Feature/Fields tests/Unit/Fields tests/Feature/Platform/FieldSettingsCharacterisationTest.php tests/Unit/FieldsMariaDb101SafetyTest.php` (it polls the lock every second; `D:/g2g-wpa1-work/phpunit-lock.sh` polls every 5 s and can starve while other sessions queue).
5. Front end: `node --import tsx --test "lib/fields/**/*.test.ts" "lib/fields/**/*.test.tsx"` from `C:\Users\MILAN\Downloads\g2gv0` (use `node node_modules/<tool>/bin/...` for tsc and ESLint; `npx` runs the wrong binary).

**To run the browser passes:** my back end: `C:\xampp\php\php.exe artisan serve --host=127.0.0.1 --port=8060` from hp_erp (single-threaded: one probe at a time). The front end: a `next dev` of the Process Builder session usually listens on `localhost:3050` (never `127.0.0.1`: blank page); if it is not running, start your own on 3060 and set `FS_WEB`. Tokens: `C:\xampp\php\php.exe Docs/platform-services/field-settings/_evidence/e2e/fs_e2e_tokens.php <session.json outside the repo>` (set `FS_SESSION` to that path; the browser lib's default points into the old scratchpad). Passes: `_evidence/browser/fs_after_pass.cjs`, `fs_after_pass2.cjs`, `fs_directory_pass.cjs` (STEPS=1,2,3 etc.), `fs_design_shots.cjs <tag>`. Mutation: `_evidence/mutation/mutate_fields_{server,listfilter,list_frontend}.py` (the two PHP ones take the PHPUnit lock themselves; do not edit the mutated files while they run; the front-end one rewrites g2gv0 files for seconds: not while a browser pass is running).

**Traps learnt (read before writing scripts):** on Windows, `git add Docs/...` of a tracked **modified** file does not update the index (it tracks `docs/...`): use the lowercase path; new files take either. A shell heredoc with backslashes or mixed quotes corrupts Python / PHP source: write script files with the Write tool. `assert.equal` on DOM nodes can run Node out of memory when it fails: use `assert.ok(a === b)` and `--max-old-space-size`. A test request keeps the headers it was last given: `flushHeaders()` before an "anonymous" call. `SHOW COLUMNS` on both hosts before trusting a migration. `Schema::hasColumn` throws on 10.1: use `ColumnExists` or `information_schema`. `getLaravelContext()` unmemoized in an effect dependency loops forever. The house `Select` portals its list and takes the choice on `pointerdown`.

---

## 12. Remaining tasks in dependency order

1. **Step 0** (section 11), then the two reviews (section 8.4): confirm the six PRIORITY items of the design review in the source and fix the real ones (the editor panel's silent server errors and the CSV formula injection first), each with a test that fails without the fix.
2. ~~Commit the uncommitted g2gv0 work~~ **done at the stop** (g2gv0 `74a14ae7`, after the broad regression went green). Keep `Docs/agentic-crm/00-PROGRESS.md` current for any further CRM file.
3. **Design:** write `_evidence/design/UNSLOP-LEDGER.md`; apply the justified findings of the Vercel review; second pass on the Add Employee "Additional details" step and the "Offered by the platform" strip; before / after at 1440 / 1024 / 390.
4. Owner decisions (section 7 pending 1-6) in simple Gujarati; implement what he approves.
5. **Leave end to end:** the Apply for leave form gets the section; prove through the real leave controller (sentinel employee in organisation A: leave type and allocation made through the real API); keep the policy tests.
6. **Employee Profile / My Profile:** a read-only "Additional details" block using the `detail` surface.
7. **Import** (only if approved): per-row ids and a per-row report; otherwise record as not reached with the reason.
8. **Stage B and the checklist:** generate `CHECKLIST.md` from the census; every row DONE-and-verified, NOT-APPLICABLE with a reason, or NOT REACHED with a reason; a test that fails when an entity has no row.
9. Phase 6 leftovers: dead-controls script on the new screens; one consolidated run of the three mutation harnesses for the record; the final cold review summarised unedited in the report.
10. Phase 7: five outsiders (owner supplies): goal cards, observer script, result table; repeat after fixes.
11. **Phase 8:** `01-REPORT-GUJARATI.md` (problems, decisions, skills used and what each changed, improvements, how it works, tests), `02-DECISIONS-GUJARATI.md`, `03-USER-GUIDE-GUJARATI.md` (exact URLs: editor `/platform-services/fields-configuration` with `?module=` / `?entity=` / `?surface=`; Directory `/module/organizational-management/user-management/employee-directory`; role to log in as; buttons; example values; expected result: create a field, check it in two modules and two organisations). Update `00-PROGRESS.md` and the memory file. **Clean-up:** `fs_e2e_cleanup.php`, stop my 8060 server, delete the session file and scratch data, reset `next-env.d.ts` only if a run of mine dirtied it. Then **stop and wait for the owner's word.**

**The exact resume point:** after Step 0, item 1 (the two reviews and the g2gv0 commit), then item 3 (the design ledger). Nothing before this point should be redone.

---

## 13. Final state recorded at the stop

- g2gv0 `milan1`: `74a14ae7` (verified: broad regression 1,619 of 1,619, scoped tsc exit 0, ESLint clean on my files except the Directory's one `set-state-in-effect` error that is in HEAD). Not pushed.
- hp_erp `Milan-2`: code `461802e5` (verified: PHP batch 560 tests green); the stop's documents (this file, `00-PROGRESS.md`, `RESUME-PROMPT-2026-12-16.md`, `_original/END-OF-DAY-2026-12-15-AS-PASTED.md`, `_evidence/tools/phpunit_hold.py`, `_evidence/browser/fs_design_shots.cjs`, and the CRM log entry in `docs/agentic-crm/00-PROGRESS.md`) are in the commit that follows it. Not pushed.
- **My processes at the stop:** my back end on port 8060 was stopped (restart command in section 11). No migration, deployment or test of mine was running. The two review agents were finished or stopped (8.4); no process of mine or of my agents is left (checked with `ps` and `netstat` at 18:50).
- **Reviews:** the web-design-guidelines report is saved in `_evidence/reviews/`; the cold review was stopped without a report and must be re-run (section 8.4).
- **Not mine, left exactly as found:** every other session's uncommitted file (section 5) and their servers (ports 8050, 8051, 8070, 8072 and the Next dev on 3050).

