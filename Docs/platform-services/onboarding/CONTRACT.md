# Onboarding: the contract every track builds against

Status: written 21 Dec 2026, before any code. If you change something in here, change it HERE first and tell the owner of the other track (the lead session) in your report. Tags: **[R]** read in source, **[I]** inferred, **[U]** unverified.

## 0. Rules for every track (read first)

1. **You may NOT start other agents of any kind.** No sub-agents, no workflows.
2. Other Claude sessions are editing this repo right now (Talent / HR onboarding controllers, Workflows, Field Settings, `config/platform_services.php`, `routes/api.php`, `components/domain/talent/*`). Touch ONLY the files your track owns (section 8). Never run `git add -A`, `git stash`, `git checkout`, `git reset`, `git commit`, `git push`. **The lead commits.** You only edit files and run tests.
3. Never edit `components/ui/*` primitives, never hide or delete a `tblmenumaster_g2g` row, never write to the `live` / `db3` connection. Dev (`mysql`, the default connection) only, and only through the migration files you own, one file at a time with `--path`.
4. Scratch files: prefix with your track letter (`b_`, `c_`, `f_`) and put them under `Docs/platform-services/onboarding/_evidence/<track>/`. Create the folder first. Never write to `/tmp`.
5. Tag every claim in your report **verified / read in source / inferred / unverified**. A test you did not run is "unverified". Report real command output, not summaries.
6. House rules for anything a person reads (copy): plain words, no jargon. Banned words in UI copy: cron, UTC, payload, endpoint, JSON, slug, enum, scope, trigger, tenant, token, entity. No exclamation marks, no emoji, no "New" badges, no trailing period on short strings, sentence case, one primary action per screen.
7. Traps already measured (do not rediscover them): `tbluser.status` is 1/0 (not `'active'`); filter `deleted_at`; exclude group delegates (`group_home_user_id` not null; guard with `GroupDelegates::markerColumnExists()`); `tblgroupwise_rights_g2g.sub_institute_id` is TEXT/NULL/CSV, so never scope a grant on it; `tblmenumaster_g2g.sub_institute_id` is NULL/''/CSV, so use `scopeVisibleToTenant`, never hand-written SQL; `role_key` can be NULL, so use `App\Support\RoleKey`; resolve menus by `access_link` (`MenuRight::idForAccessLink`, cached 300 s), never by numeric id; live MariaDB is 10.1.48 (no `json()` column); PHPUnit runs on sqlite in-memory.
8. Database rules (`Docs/agentic-crm/DB-RULES.md`): additive only, tenant column `sub_institute_id BIGINT UNSIGNED NOT NULL`, every unique index includes it, no foreign keys, no JSON, state `utf8mb4_unicode_ci`, raw DDL for mysql/mariadb and Blueprint for sqlite, guarded and repeatable migrations.

## 1. Vocabulary

- **Journey**: one per module key. Keys: `organization`, `hrms`, `talent`, `lms`, `competency`, `task`, `crm` (the seven module slugs of the decentralised strip [R registry.ts:54-62]) plus `platform` (central only).
- **Step**: one thing a person can do, with a proof.
  - `kind` = `setup` (configure; usually `scope` org) or `use` (first real action; usually `scope` user).
  - `scope` = `org` (progress shared by the whole organisation, state `user_id = 0`) or `user` (this person only).
- **Gate**: the screen a step points at and the right needed on it.
- **Audience**: which `RoleKey` values the step is *for* (relevance). `['*']` means anyone who passes the gate. The gate is the safety check; audience only avoids showing "approve leave" to people who merely may view the screen.
- **Viewer**: tenant id, user id, profile id, role key of the person asking (always from the token).

## 2. The one visibility rule

A step is returned to a viewer only if ALL are true:

1. Its gate link resolves (`MenuRight::idForAccessLink`) to a `tblmenumaster_g2g` row with `status = 1`, not soft-deleted, visible to the tenant (`scopeVisibleToTenant`). **EXCEPTION (lead decision 21 Dec 2026, after Track C found it; set corrected the same day):** a gate link in the set `/platform-services/*` (prefix), `/platform-services`, `/settings?s=audit`, `/documents` is accepted at `status = 0`. That is exactly the set `RoleRightsService::editableMenus()` already treats as "hidden from the sidebar on purpose but still a rights anchor" (`app/Services/Rbac/RoleRightsService.php:49-62`; its `/ai/%` branch is NOT included because no onboarding step uses AI rows). The sidebar never lists these rows; `platformright:` reads them by link and right only. A `status = 1` rule would hide the whole `platform` journey (4 of its 6 steps are `/platform-services/*`, the other two are `/documents` and `/settings?s=audit`). Keep the set in ONE constant with a comment naming `RoleRightsService`. Everything else in the rule is unchanged: the row must exist, not be soft-deleted and be visible to the tenant, and the viewer must hold the right. No other link gets this exception. **ANCESTOR CHAIN (lead decision 21 Dec 2026, found by the sidebar oracle):** for every link that is NOT in that set, the row must also be REACHABLE the way the sidebar reaches it (`displaySidebarMenu` / `buildMenuTree`): the row and every ancestor up to `parent_id = 0` must be `status = 1`, not soft-deleted, visible to the tenant and viewable by the profile (`MenuRight::allowed(view)`, stamped row over legacy row); a missing parent, a NULL parent id or a circle in the parent ids hides the step; the row itself must be viewable (not only hold the step's verb) and, if it is a container, at least one child of it must be reachable. The hidden anchors above are exempt from the chain. The sidebar oracle in verification cannot cover these steps; they are checked against `GET /user/ajax_platform_services_rights_g2g` instead.
2. The viewer's profile holds the gate's right (`view`, `add` or `edit`) on that row, by the same precedence as `MenuRight::can` (stamped row wins, then individual deny > group deny > individual allow > group allow > deny).
3. The viewer's role key is in the step's audience (or audience is `['*']`).

A journey is returned only if at least one of its steps is returned. Nothing about a hidden step (title, count, existence) may appear in any response. A viewer whose profile or role cannot be resolved gets `journeys: []` and `viewer.notice = 'no_role'` (the screen shows one plain sentence asking them to contact their administrator), never an empty page and never guesses.

## 3. Proofs (how "done" is decided)

All proofs are evaluated at request time from real rows. Nothing is remembered except what data cannot prove (section 5).

```php
Proof::rows(string $table, int $min = 1, string $tenantColumn = 'sub_institute_id', ?string $softDelete = 'deleted_at', array $where = [], ?string $userColumn = null)
//  $where = list of [column, operator, value] triples, e.g. [['status','=',1]]. $userColumn set => counts only the viewer's own rows.
Proof::people(int $min)                    // tbluser of the tenant: status=1, deleted_at null, delegates excluded
Proof::peopleWithManager(int $min = 1)     // as people(), reporting_manager_id > 0
Proof::fields(string $table, array $columns, string $tenantColumn = 'sub_institute_id')  // a row exists AND every listed column is non-blank (beats seeded-row false positives)
Proof::event(string $type, bool $byViewer = false)   // g2g_event of this type exists for the tenant (and actor = viewer if $byViewer)
Proof::manual()                            // only an explicit "acknowledge" completes it
Proof::custom(string $class)               // class implements App\Domain\Onboarding\Proof\CustomProof, for the few odd ones (role count, readiness gates, usable ratings)
```

Result of any proof: `done` (bool), `detail` (nullable plain string such as "3 departments"), `have` / `need` (nullable ints).

Every proof also exposes `describe(): array<string, list<string>>`, a map of table name to every column the proof reads (tenant column, soft-delete column, user column, `where` columns, `fields()` columns). `Proof::event()` describes `g2g_event => [sub_institute_id, type, actor_id]`. `Proof::custom()` forwards to the class's own `describe()`. This is what the integrity test and the `onboarding:verify-catalogue` command (section 8, Track C) check against a database, so a renamed column fails a test instead of silently breaking a step.

Rules that bind every proof:
- Tenant filter on every query. A table with no tenant column is NOT countable (`s_jobrole`, `hrms_weekdays`, `document_type`, `crm_picklist_values` are global). The catalogue integrity test fails if a proof names a table without its tenant column.
- A row that exists only because provisioning seeded it (`org_details`, the nine `tbluserprofilemaster` rows, the admin `tbluser`, `academic_year`) must not count as done: use `fields()`, `people(2)` and similar.
- Per-user proofs never read another person's rows.
- A derived step can NEVER be completed by hand (HTTP 422). `Proof::manual()` steps can be acknowledged. Only steps with `skippable: true` can be skipped; "skipped" is its own status, never merged into "done".

## 4. Step status the engine returns

`done` | `todo` | `waiting` (a prerequisite in `after` is not done; carries `waitingOn`) | `skipped`.

Progress: `done` and `total` count the steps visible to the viewer in that group; `skipped` steps are removed from `total` and reported in `skipped`. The engine never reports a percentage; the screen shows "3 of 8".

## 5. State table (the only new table)

`g2g_onboarding_state`

| column | type | note |
|---|---|---|
| `id` | BIGINT UNSIGNED AUTO_INCREMENT | |
| `sub_institute_id` | BIGINT UNSIGNED NOT NULL | organisation |
| `user_id` | BIGINT UNSIGNED NOT NULL DEFAULT 0 | 0 = the whole organisation (scope `org`) |
| `step_key` | VARCHAR(96) NOT NULL | a catalogue step key, or `journey:<module>` for "seen" |
| `status` | VARCHAR(16) NOT NULL | `skipped` / `acknowledged` / `seen` |
| `note` | VARCHAR(255) NULL | why skipped (org steps) |
| `actor_id` | BIGINT UNSIGNED NOT NULL | who did it |
| `created_at`, `updated_at` | TIMESTAMP NULL | |

UNIQUE `uq_onboarding_state` (`sub_institute_id`, `user_id`, `step_key`). INDEX (`sub_institute_id`, `user_id`). Reopening deletes the row. Only keys the catalogue defines are accepted.

Management menu row: `/platform-services/onboarding`, `status = 0`, `parent_id = 1`, `level = 2`, Administrator profiles get can_view/add/edit/delete = 1 (template: `2027_01_16_110000_add_my_approvals_menu_row.php`). It gates ONLY the People endpoint.

## 6. API

Base path `/api/platform/onboarding`, in `routes/platform.php` inside the existing `api/platform` group (so it inherits AiAuth, rate limit and context hydration). Identity comes from the token, never from the request. Envelope `{success, message, data, errors}` (same as every platform endpoint; controller extends `PlatformController`).

| Method and path | Gate | Purpose |
|---|---|---|
| `GET /overview?module=` | token only | the viewer's journeys with progress. `module` (optional) filters to one |
| `GET /journeys/{module}` | token only | steps of one journey for the viewer. 404 when the module has no visible step (never 403, so existence is not revealed) |
| `POST /steps/{key}` body `{action: 'skip'\|'acknowledge'\|'reopen', note?: string}` | token + the step's own gate | manual states. 422 on derived steps; 404 when the step is not visible to the viewer |
| `POST /seen` body `{modules: string[]}` | token only | marks journeys seen |
| `GET /people?module=&page=` | `platformright:/platform-services/onboarding,view` | each person in the organisation with their progress (management only) |

`GET /overview` data:
```json
{
  "viewer": { "role": "hr_manager", "roleLabel": "HR manager", "canManage": true, "notice": null },
  "journeys": [
    { "module": "hrms", "title": "HRMS", "blurb": "Leave, attendance, payroll", "isNew": true,
      "setup": { "done": 3, "total": 8, "skipped": 0 },
      "mine":  { "done": 1, "total": 3, "skipped": 0 },
      "next":  { "key": "hrms.holidays", "title": "Add your holidays", "scope": "org" } }
  ]
}
```
`GET /journeys/{module}` data:
```json
{
  "module": "hrms", "title": "HRMS", "blurb": "Leave, attendance, payroll",
  "steps": [
    { "key": "hrms.leave_types", "kind": "setup", "scope": "org",
      "title": "Add your leave types", "why": "Employees cannot apply for leave until a type exists.",
      "doneWhen": "At least one leave type exists",
      "status": "done", "detail": "4 leave types", "progress": { "have": 4, "need": 1 },
      "action": { "label": "Open leave types", "link": "/module/hrit-solutions/leave-management/leave-configuration" },
      "waitingOn": null,
      "canSkip": false, "canAcknowledge": false,
      "state": null }
  ]
}
```
`state` (when a manual state exists) = `{ "status": "skipped", "by": "Asha Patel", "at": "2026-12-21T10:00:00Z", "note": "We have no night shift" }`. `waitingOn` = `{ "key": "...", "title": "..." }`. `progress` and `detail` may be null.

`GET /people` data: `{ "people": [ { "id": 12, "name": "Asha Patel", "roleLabel": "Employee", "done": 1, "total": 3, "next": "Apply for your first leave" } ], "page": 1, "pages": 3, "total": 52 }`. Only `status = 1`, not deleted, not delegates. Evaluated per distinct profile; never loads more than 50 people per page.

Errors: 401 no token, 403 on People without the right, 404 unknown or invisible module/step, 422 invalid manual action (derived step, step not skippable, bad action). Every 4xx/5xx body is the standard `{success:false,message,errors}`.

Audit: skip / acknowledge / reopen write one audit event each through the `App\Domain\Audit` writer, in the new audit module key `getting_started` (NOT `onboarding`, which belongs to Talent). The backend track registers the event types in the audit catalogue with the smallest possible hunk and reports the exact lines.

## 7. Existing things this feature absorbs later (Phase 4, lead only)

`App\Services\Onboarding\NextStepsService` (13 steps), `/api/onboarding/next-steps*`, `/api/organization/setup-status`, the dashboard `next-steps-panel.tsx`. Tracks B/C/F do NOT touch these. Track C must carry the 13 existing step keys' *meaning* into the `organization`, `hrms`, `competency`, `talent`, `lms` journeys so nothing is lost (key mapping table in `CATALOGUE.md`).

## 8. File ownership (a track never edits another track's files)

**Track B (backend engine)** — `C:\Users\MILAN\Downloads\hp_erp`
- `app/Domain/Onboarding/` EXCEPT `Catalogue/Journeys/`
- `app/Http/Controllers/Platform/OnboardingController.php`
- additive block in `routes/platform.php` (inside the `api/platform` group; do not reorder or reformat anything else)
- additive public method in `app/Support/MenuRight.php` (a batch `allowed()` generalising `viewable()`; `viewable()` delegates to it; behaviour of existing methods unchanged)
- two migrations named `2027_01_20_10xxxx_...` (list the directory first; must sort after `2027_01_20_090200_...` and be unique)
- audit catalogue entry for module key `getting_started`
- `tests/Feature/Onboarding/*`, `tests/Unit/Onboarding/*` except `CatalogueIntegrityTest.php`
- skeleton FIRST: within your first working hour, land `Journey`, `Step`, `Gate`, `Proof` (factories above), `CatalogueRegistry` with empty journeys, so Track C can compile. Create the marker file `Docs/platform-services/onboarding/_evidence/b/SKELETON-READY` when done.

**Track C (catalogue content)** — `C:\Users\MILAN\Downloads\hp_erp`
- `app/Domain/Onboarding/Catalogue/Journeys/{Organization,Hrms,Talent,Lms,Competency,Task,Crm,Platform}.php` (each `public static function journey(): Journey`)
- `tests/Unit/Onboarding/CatalogueIntegrityTest.php`
- `app/Console/Commands/OnboardingVerifyCatalogue.php` (`php artisan onboarding:verify-catalogue {--connection=}`: read-only; for every step reports whether the gate link resolves to a visible `status = 1` row, and whether every table and column from `describe()` exists on that connection; exit code 1 if anything is missing. Auto-discovered, or registered in the same way as the sibling commands, whichever the repo does)
- `Docs/platform-services/onboarding/CATALOGUE.md` and `_evidence/c/*`

**Track F (frontend)** — `C:\Users\MILAN\Downloads\g2gv0`
- `packages/platform-services-core/src/registry.ts` (ONLY: replace the HR `platform.onboarding` entry with the new one; delete `decentralizedModules` from `integration`. Do NOT delete the integration entry or page; the lead does that in Phase 5)
- `components/shell/gtg-platform-services-launcher.tsx`, `hooks/use-platform-destination.ts`
- `lib/ui-regression/platform-launcher-panel.test.tsx` (stale fixture) and new registry/strip tests
- new: `app/platform-services/onboarding/page.tsx`, `components/domain/onboarding-guide/*`, `services/onboarding-guide/*`, `lib/onboarding-guide/*`
- the return bar: a new component under `components/domain/onboarding-guide/`; its single mount in a shared shell file only if that file is clean in `git status` (otherwise report and stop)
- `Docs/platform-services/onboarding/DESIGN-LEDGER.md` in the hp_erp repo (format: `Docs/platform-services/field-settings/_evidence/design/UNSLOP-LEDGER.md`), and screenshots under `Docs/platform-services/onboarding/_evidence/f/`
- do NOT edit `components/shared/scaffolds/page-tabs.tsx` (another session has uncommitted edits in it); use it as it is

Test commands: PHP only through `bash D:/g2g-wpa1-work/phpunit-lock.sh <args>` (one PHPUnit at a time across sessions). Under Git Bash, `--filter '/(A|B)/'` is mangled and runs NO tests while exiting 0: pass `--filter 'A|B'` and always confirm the output shows a test count above zero. Frontend: `node --import tsx --test <file>` from `C:\Users\MILAN\Downloads\g2gv0`; types and lint through `node node_modules/typescript/bin/tsc --noEmit -p .` and `node node_modules/eslint/bin/eslint.js <files>` (not `npx`, which runs the wrong eslint). Dev database = the default `mysql` connection (202.47.117.220, shared with other sessions: additive changes only).

## 9. Catalogue authoring rules (Track C)

- One file per journey; steps ordered the way a person would do them; 5 to 9 steps per journey; titles verb-first, at most 48 characters; `why` at most 110 characters; `doneWhen` at most 90 characters; no step names a table or a technical term in copy.
- Every `gate.link` must be an `access_link` of an existing `status = 1` row on the dev DB (verify by query; record the query and result in `_evidence/c/`). Never write a link from memory.
- Every proof table and column verified by `information_schema` on dev (record the output). A table with no tenant column cannot be used.
- CRM / GTM / Signals / Product Master journeys: read `Docs/agentic-crm/00-PROGRESS.md` and `DB-RULES.md` first (project rule) and only READ those tables. Send nothing, create nothing.
- Role-based means: a `setup` step is audience administrator-and-HR-like roles, a `use` step is audience everyone with the right. A salesperson is an `employee` who holds CRM rights; do not invent a role.
- The `platform` journey is central only: communication account, workflows, field settings, process builder, document library, audit. Each gated by its own `/platform-services/...` row via the existing `platformright` links.

## 10. Design direction (Track F; unslop, written before components)

- **Product**: a guide inside G2G that shows each person which setup and first-use steps are left for their role and modules, proved from real data, and opens the real screen to do each one.
- **Character**: plain, exact, patient. (Not clean, modern, premium.)
- **World**: the handover checklist an office manager works through when a new branch opens: ruled lines, a checkbox, a short note beside each line.
- **Moments**: (1) the "Found" line on each step, the real number the system found (`Found 3 departments`), set in tabular figures; (2) the single open next step with its one primary button.
- **Signature**: the checkbox. Empty box = to do, box with a tick = the system found the proof, dash = skipped, dotted box = waiting on another step. Nothing else in the product looks like it. Status is also always written as text.
- Tokens: the repo's own (Geist, `--primary hsl(221 83% 53%)` as the only accent, `--radius 0.5rem`, `surface` / `surface-muted` / `border`). Use `PlatformShell` with `quietHeader`. Do not use `.g2g-premium`, gradients, glows, emoji, uppercase tracked labels, pulsing, `transition-all`, `hover:scale`.
- Layout: central page = module list on the left (name, "3 of 8", a thin bar), journey on the right; below 640 px the list becomes a select. With `?module=` the list is hidden and the journey fills the page. The next step is open; others are one line; done steps sit under "Show completed (n)". Touch targets at least 40 px; visible focus ring; keyboard order follows reading order; `aria-live="polite"` on progress changes.

> **23 Dec 2026:** the visual direction in this section is superseded for what the person sees by DESIGN-LEDGER.md, section "23 Dec 2026: direction changed by the owner. The visible screen follows the K12 onboarding screen". The data, API and rules of this contract are unchanged.


## 11. Track B additions after the skeleton (21 Dec 2026; additive only, nothing above changes)

Exact signatures: `Docs/platform-services/onboarding/_evidence/b/SKELETON-READY`.

- `Proof::rows(...)` gets an optional LAST parameter `?string $noun = null` ("department" gives "3 departments"; "person/people" writes both forms). `Proof::fields(...)` gets an optional LAST parameter `?string $softDelete = 'deleted_at'` (same default as `rows()`; pass `null` for a table with no such column).
- `Gate` is `new Gate(string $link, string $right = 'view')` with `Gate::view|add|edit($link)` shortcuts. `right` is `view`, `add` or `edit`.
- `Step` refuses at construction: a bad key shape, kind or scope, an unknown role key in `audience`, an organisation step with a per-user proof, a step that comes after itself. `Journey` and `CatalogueRegistry` refuse a duplicate key, an `after` naming an undefined step and circular prerequisites.
- `after` may name a step in another journey. A prerequisite the viewer cannot see is ignored (it is never named in a response, so nothing leaks); a skipped prerequisite releases the step.
- Track B ships the odd proofs under `app/Domain/Onboarding/Proof/Custom/` (`StandardRolesProof`, `ReadinessGatesProof`, `UsableRatingsProof`, `MyUsableRatingsProof`). Track C uses them through `Proof::custom(...)`; another odd proof is requested through the lead.
- A viewer-facing "Found" sentence is `detail`; it is null when a proof has no noun, and the screen then shows `have` of `need`.
- **Overview grouping is by SCOPE, not by kind (Track B decision, accepted by the lead 21 Dec):** `setup` = the steps whose `scope` is `org` (shared by the organisation; this includes the Talent hiring steps, which are `kind: use`, `scope: org`); `mine` = the steps whose `scope` is `user`. Every step still carries both `kind` and `scope`. The screen's two tabs follow it: "Organisation setup" = `setup`, "My start" = `mine`.
- People shows each listed person's OWN view (the steps that person can see). The manager's gate is the separate hidden right `/platform-services/onboarding` (Administrator only by default). The `next` text of a person is generic catalogue copy, not organisation data.
- `canAcknowledge` is true when the step is manual and its status is todo or skipped. Skip, acknowledge and reopen are idempotent. A hidden step and an unknown step give the same 404 body.
- Hidden rights anchors (`RightsGate::HIDDEN_ANCHORS`, see section 2 rule 1) are accepted at `status = 0`.
