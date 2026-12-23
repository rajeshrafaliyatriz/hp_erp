# Build contract: Help Guide / Support

Written 21 Dec 2026 by the lead (session hp-erp-0b). Every track builds to this file. If a track finds the contract wrong, it stops, writes the problem at the end of its own report and does NOT change the contract; the lead decides.

Evidence for the choices below: `_evidence/p0-measure-*-20261221.txt` (document tables on both hosts), `_evidence/p1-menu-tree-*-20261221.txt` (the live menu tree), `00-PROGRESS.md` (decisions D1 to D4).

## 0. Rules for every track

- You may NOT start other agents of any kind.
- Do not run `git add`, `git commit`, `git push`, `git stash`, `git checkout`, `git reset` or `git clean`. The lead commits. Other sessions share these working trees: read `git status` before editing a shared file, and never touch a file you do not own (section 9).
- Database writes: only through PHPUnit (in-memory sqlite) unless this contract names a command. You never write to db3 and never run `php artisan migrate` against any real connection. The lead applies migrations.
- Local database is `mysql` (202.47.117.220, MariaDB 10.11). db3 is `live` (128.199.17.97, MariaDB 10.1.48: no JSON column type, no `SHOW ... ?` prepared statements, no CTE or window functions). Write every migration and query so it also works on 10.1.
- Web is the shared `next dev` on `http://localhost:3000` (another session runs it; NEVER start a second `next dev`, Next locks the project). Never use `127.0.0.1:3000`. Backend for browser runs is the lead's server on `127.0.0.1:8010`.
- **Tenant numbers are not the same on both hosts.** Tenants 18 to 21 are synthetic G2G Demo organisations on dev but REAL organisations on db3. Never use a tenant number from one host as if it meant the same on the other, and take screenshots only from dev.
- Do not log a URL that carries `?token=`. Strip with `.split('?')[0]`. Never print a token.
- Write a checkpoint into your own progress file (section 9) after every significant step. If you stop early, say exactly what is done and what is not.
- Report every claim with a tag: **[source]** read in source, **[ran]** run or observed, **[inferred]**.
- Mutation honesty: if you mutate code to prove a test, restore it before you stop and say so.

## 0b. Corrections made while building (21 Dec 2026, lead)

- **API envelope.** The real envelope of `$this->success()` is `{ success, message, data, errors }` (`AiController`), not `{status_code, message, data}`. Track B parses it with `lib/platform/client.ts` (`platformRequest`, token in the Authorization header). Wherever this file says `{status_code, message, data}` for the Help API, read `{success, message, data, errors}`.
- **Menu-rights enforcement.** No rule is registered in `config/menu_rights_enforcement.php` (its rules judge `/module/` routes); instead every Help write route carries its own per-verb `platformright` gate and a test pins that.
- **Dev server.** The shared `next dev` on :3000 died during the run and the lead restarted it. Track C was told to wait; do not start your own.

## 1. Words

- **Guide**: one PDF document, a normal row in `document_library` with `document_type = 'help_guide'`.
- **Entry**: one row in `help_guide_entries`: a placement of a guide (module, optional screen, content type, who may read it). One guide may have several entries.
- **Master organisation**: the organisation that holds the platform guides. `config('help_guides.master_sub_institute_id')`, default 6 (Scholar Clone, the owner's own company), overridable by env `HELP_GUIDES_MASTER_SUB_INSTITUTE_ID`. The lead confirms the choice with the owner before the first db3 write.
- **Platform scope**: entry whose document lives in the master organisation and is read by every organisation. **Tenant scope**: entry whose document lives in the reader's own organisation.
- **module_link**: the access_link of a level-1 menu row (`/module/task-management`, `/module/crm/support`, ...) or a pseudo-module from config (`/platform-services`, `/documents`). **place_link**: the access_link of a deeper menu row or a Platform Services route, or NULL meaning "the whole module". Links, not menu ids: menu ids differ between hosts (Communication is 513 on dev and 508 on db3), links match.

## 2. Database (Track A)

Migration names must sort after `2027_01_20_090200_add_support_projects_menu_row`: use `2027_01_21_...`. Each migration is reversible, idempotent (`Schema::hasTable` guards), and the first lines of its docblock say which hosts it was checked on. Mirror the style of `2026_10_05_120000_create_document_library_table.php` for engine, charset and collation.

### 2.1 `help_guide_entries`

| column | type | notes |
|---|---|---|
| id | bigint unsigned PK | |
| document_id | bigint unsigned NOT NULL | `document_library.id`; index; no DB foreign key (soft deletes) |
| scope | varchar(10) NOT NULL | `platform` or `tenant` |
| sub_institute_id | bigint unsigned NOT NULL | organisation that owns the document |
| module_link | varchar(191) NOT NULL | |
| place_link | varchar(191) NULL | |
| content_type | varchar(20) NOT NULL | `start_here`, `task`, `reference` |
| required_link | varchar(191) NULL | reader must hold can_view on this menu link; NULL = any signed-in user |
| sort_order | int unsigned NOT NULL default 0 | |
| status | varchar(10) NOT NULL default `draft` | `draft` or `published` |
| summary | varchar(255) NULL | one line: what the reader will be able to do |
| verified_commit | varchar(40) NULL | `hp_erp@abcdef0 g2gv0@1234567` the guide was checked against |
| verified_at | timestamp NULL | |
| created_by, updated_by | bigint unsigned NULL | |
| created_at, updated_at | timestamp NULL | |
| deleted_at | timestamp NULL | soft delete |

Indexes: `(status, scope, module_link)`, `(document_id)`, `(sub_institute_id)`, unique `(document_id, module_link, place_link)`.
No JSON columns. A guide's title is the document title (the filename without `.pdf`); an entry never stores its own title.

### 2.2 `help_guide_events`

`id`, `entry_id` NULL, `kind` varchar(20) (`open`, `helpful_yes`, `helpful_no`, `search_zero`), `query` varchar(191) NULL, `module_link` varchar(191) NULL, `sub_institute_id`, `user_id`, `created_at`. Indexes `(kind, created_at)`, `(entry_id)`. Search text is stored as typed, trimmed to 191 characters. Nothing else about the person is stored.

### 2.3 Menu row and rights (reversible migration, both connections)

A hidden leaf (status 0, level 2, parent 1) named "Help Guide", `access_link = '/platform-services/help-guide'`, copied from `2027_01_14_110000_add_communication_menu_row.php`.
Rights: **view for every profile that exists** (precedent `2026_10_21_120000_grant_document_library_menu_right_to_all_profiles.php`); **add, edit and delete for administrator profiles only**. Other roles opt in later through Role & Permissions. The migration snapshots what it wrote so `down()` removes exactly that.

## 3. Config `config/help_guides.php` (Track A)

```
master_sub_institute_id  env HELP_GUIDES_MASTER_SUB_INSTITUTE_ID, default 6
document_type            'help_guide'
extra_modules            [['link' => '/platform-services', 'label' => 'Platform Services', 'sort' => 900],
                          ['link' => '/documents',         'label' => 'Document Library',   'sort' => 910]]
content_types            ['start_here' => 'Start here', 'task' => 'How to', 'reference' => 'Reference']
max_upload_kb            from documents.max_upload_kb
```

## 4. HTTP API (Track A builds, Track B consumes)

New file `routes/help_guides.php`, registered bare in `bootstrap/app.php` exactly like `routes/communication.php`, prefix `api/platform/help-guides`. Middleware stack identical to `routes/platform.php`: `AiAuth`, `platformright:/platform-services/help-guide,<action>`, `AiRateLimit:platform`, `AiContextHydrator`. Controller `App\Http\Controllers\Platform\HelpGuideController extends PlatformController`; responses use `$this->success($message, $data)` (envelope `{status_code, message, data}`). The tenant and user come from the scope, never from request input.

| Method and path | Right | Purpose |
|---|---|---|
| GET `/` | view | List and search. Query: `module_link`, `path` (current screen path, see 4.2), `q`, `content_type`, `limit` (default 100). Returns `{ modules: Module[], entries: Entry[] }` |
| GET `/{entry}` | view | One Entry |
| GET `/{entry}/file` | view | The PDF, inline, `Content-Type: application/pdf`; 404 when the reader may not see it |
| POST `/events` | view | `{ kind, entry_id?, query?, module_link? }`; kinds `open`, `helpful_yes`, `helpful_no`, `search_zero` |
| GET `/insights` | edit | `{ zero_result_queries: [{query, count}], not_helpful: [{entry_id, title, count}], most_opened: [...] }`, last 90 days, own organisation's events |
| POST `/entries` | add | Create a placement for an existing document: `{ document_id, module_link, place_link?, content_type, required_link?, summary?, sort_order?, status? }` |
| PUT `/entries/{entry}` | edit | Change the same fields (not `document_id`) |
| DELETE `/entries/{entry}` | delete | Remove the placement. The document stays in the Document Library |

### 4.1 Shapes

```
Module  { link, name, count }                 name from the menu row (tblmenumaster_g2gModel::visibleToTenant) or config extra_modules
Entry   { id, document_id, title, summary, module_link, module_name, place_link, place_name, content_type, content_type_label,
          scope, status, sort_order, required_link, version, size, updated_at, verified_commit, can_edit }
```
`title` is the document title. `place_name` is the menu row name for `place_link` (or null). `can_edit` is true when the caller holds Help edit and the entry's document belongs to the caller's organisation.

### 4.2 `path` matching (contextual help)

When `path` is given, the response also carries, per entry, `match` = `screen` (entry `place_link` equals `path` or is a path-segment prefix of it, longest wins), `module` (entry has no `place_link` and its `module_link` is a path-segment prefix of `path`) or `other`. Entries are sorted `screen`, then `module`, then `other`, then by `content_type` (`start_here` first), `sort_order`, title. A path-segment prefix means `/module/task-management/my-tasks` matches `/module/task-management` but `/module/task` does not.

### 4.3 Who may read an entry (every rule must be tested)

1. `status = 'published'`. A caller who holds Help edit also sees `draft` entries of their own organisation, marked by `status`.
2. `scope = 'platform'` AND the document's `sub_institute_id` equals the master organisation; OR `scope = 'tenant'` AND the document's `sub_institute_id` equals the caller's organisation.
3. The document exists, is not deleted and has `processing_status = 'done'`.
4. For tenant scope only: `DocumentAccess::canView` for the caller (a private document stays private). Platform scope has no per-document ACL: published means readable.
5. `required_link` is NULL, or `MenuRight::can(profile, MenuRight::idForAccessLink(required_link), tenant, 'view')`.
6. The module row is visible to the caller's organisation (`tblmenumaster_g2gModel::visibleToTenant`) for menu modules, so Support does not appear for an organisation that does not have it.
7. `/{entry}/file` applies exactly the same rules and returns 404 (not 403) when any fails. It resolves the document through the entry only; there is no endpoint that takes a document id. Mutation tests must break rules 2, 4 and 5 separately and watch the tests fail.

### 4.4 Who may write

`platformright` on the route, plus: the document must belong to the caller's organisation; `scope` is set by the server (`platform` when the caller's organisation is the master organisation, else `tenant`), never by the client; a PDF only (`mime_type = application/pdf`); `module_link` must be a visible menu root or a config extra module; `place_link` must be a visible menu row under that module or begin with the module link.

## 5. Document Library changes (Track A backend, Track B screens)

1. **Upload with placement** (`POST /api/account/documents`, `DocumentLibraryController::fileDocument`): optional fields `help_module_link`, `help_place_link`, `help_content_type`, `help_summary`, `help_required_link`, `help_status`. When `help_module_link` is present: the caller needs Help add (403 otherwise); the file must be a PDF (422 otherwise); `document_type` is forced to `help_guide`; the library row and the entry are written in ONE transaction; a document with no `folder_id` goes into the organisation's "Help Guides" folder (create it if missing). Keep the controller diff small: the logic lives in a new `App\Services\Help\HelpGuidePlacement` class and the controller makes one call.
2. **New version of a help guide**: `uploadVersion` is owner-only today. Add one branch: the caller holds Help edit and the document belongs to their organisation and has a live entry. Nothing else about versioning changes. The title is reset to the filename by `writeNewVersion`, so the filename IS the guide title: keep it stable (do not rename on update).
3. **Delete of a help guide** (soft delete in the library): its entries stop resolving (rule 3). No cascade code needed; add a test.
4. **Document Library list for other organisations** shows a read-only "Help Guides" panel fed by `GET /api/platform/help-guides` (Track B). No platform document is ever returned by a Document Library endpoint to a non-master organisation.
5. **Search** inside Help reuses `DocumentSearchService` on the already-filtered document ids. The Document Library's own search code is not changed.
6. Do not add `help_guide` to the generic suggested document types in `config/documents.php`: guides are created through the Help section so that every guide has an entry.

## 6. Seed command (Track A)

`php artisan help:seed-guides {--connection=mysql} {--manifest=} {--apply} {--rollback=}`

- Dry run by default: prints what it would create, change or leave. `--apply` writes inside one transaction per guide and writes an undo file to `storage/app/help-guides/undo-<connection>-<timestamp>.json`. `--rollback=<file>` restores.
- Refuses to run on a connection other than `mysql` or `live`/`db3`; refuses `--apply` on `live`/`db3` unless `--i-confirm-db3` is also passed (the lead passes it only after the owner agrees).
- Reads a manifest (section 8). For each guide: key `source_system='help_guide'`, `source_table='manifest'`, `source_id` = a stable numeric id derived from the slug (crc32), so a second run finds the same document. Same checksum = no change. Different checksum = a new version through the same services the controller uses. A guide no longer in the manifest is reported, never deleted.
- Documents are created in the master organisation, `visibility = 'organization'`, `owner_id` NULL (the Sales Kit precedent, `app/Domain/ProductMaster/Kit/KitFolders.php`), filed under "Help Guides" > module name. Title = the manifest `title` + `.pdf` as the stored filename.
- Entries are upserted by `(document_id, module_link, place_link)`; `status`, `summary`, `content_type`, `required_link`, `sort_order`, `verified_commit` come from the manifest.

## 7. Frontend (Track B)

Folder `components/domain/help-guides/`, service `services/help-guides/index.ts`, hook `hooks/use-help-guides.ts`, page `app/platform-services/help-guide/page.tsx`. Types mirror 4.1. Use the existing `webClient` and `withLaravelParams` pattern from `services/platform/access.ts`.

1. **Registry and launcher.** Add `help-guide` to `packages/platform-services-core/src/registry.ts` (own-route `/platform-services/help-guide`, `decentralizedModules` set so it appears in the in-module bar), an icon in `lib/platform/icons.tsx`, a `case 'help-guide'` in `isServiceVisible` (`components/shell/gtg-platform-services-launcher.tsx`; a slug with no case is hidden), a `help_guide` boolean in `services/platform/access.ts` and `hooks/use-platform-services-access.ts`, and the same boolean in the backend answer (Track A: `tblmenumasterG2gController::displayPlatformServicesRightsG2g`, link `/platform-services/help-guide`).
2. **Central screen.** Modules rail on the left with counts, search box on top, one compact list of guides on the left-centre, reader on the right (the PDF in the existing `components/shared/business/document-viewer.tsx` pieces, no new viewer). Each guide row: title, one-line summary, content-type label. The reader header has "Open this screen" (link to the guide's `place_link` or `module_link`), "Was this useful? Yes / No", and "Open in Document Library" for authors. URL state `?module=&guide=&q=`. Empty search shows the nearest modules and says what to try; a search with no results logs `search_zero`. No card grids, no long text blocks, one primary action per row.
3. **In-module sheet.** A "Help" pill in `components/shell/platform-services-subheader.tsx` opens a right-hand `Sheet` that lists "This screen", "This module", then "All help", using `path` from `usePathname()`. Opening a guide shows the reader inside the sheet. "See all help" goes to the central screen with the module preselected. Only the smallest edit to the subheader.
4. **Document Library.** The upload dialog (`document-upload-dropzone.tsx` and where it is used) and the detail dialog (`document-detail-dialog.tsx`) get a "Help guide" section, visible only when the caller holds Help add/edit (use the access hook). Fields: module (select from the `modules` list), screen (optional, select of menu rows under the module), content type, one-line summary, "Publish now". Shared fields component `help-placement-fields.tsx`. For an organisation other than the master, the Library folder tree shows a read-only "Help Guides" entry that opens the same list (`help-guides-folder-panel.tsx`). If this last part cannot be done safely in the 2110-line `document-library-view.tsx`, a pinned link to the central screen is the fallback and the track says so plainly.
5. **Insights** (authors only, central screen): a collapsed section listing zero-result searches and not-helpful guides from `/insights`. Lowest priority.
6. Design: read and apply `unslop` and `impeccable` before and after building; `web-design-guidelines` audit on the finished files; tokens from `app/globals.css`; reuse `PlatformShell`, `console-ui`, `empty-state`, `search-input`, `sheet`. At 1440 and 390 px nothing scrolls sideways, targets are at least 40 px, every control has an accessible name, the focus order is sensible, a keyboard user can search, open, and close the sheet with Escape.
7. Do NOT edit: `components/shared/scaffolds/page-tabs.tsx` (another session's), `next-env.d.ts`, files under `components/shell` other than the two named above. Check `git status` before each edit of a shared file.

## 8. Guide source and manifest (Track C builds, Track A consumes)

Source folder `Docs/platform-services/help-guide/guides/<module-folder>/<slug>.md`. Front matter:

```
slug, title, module_link, place_link (or empty), content_type (start_here|task|reference), required_link,
summary (one line, 140 characters at most), status (published|draft|unfinished-feature), roles (plain words),
flow (list of 3 to 8 short step names, drives the diagram), verified (date), verified_commit
```
Body: numbered steps (one action each; the button or field name exactly as on screen, in bold), "Before you start", "What you will see", "Example values", a final line "Next". A guide for a feature that is not built says so in the first line and its `status` is `unfinished-feature`; it is still published, so users are told the truth.

Build output folder `Docs/platform-services/help-guide/output/`: `pdf/<slug>.pdf` and `manifest.json`:

```
{ "generated": "2026-12-21T..Z", "commit": "hp_erp@... g2gv0@...",
  "guides": [ { "slug", "title", "file": "pdf/<slug>.pdf", "sha256", "module_link", "place_link", "content_type", "required_link",
                "summary", "sort_order", "status", "verified_commit" } ] }
```
The file name stored in the Document Library is `<title>.pdf`. Screenshots and walkthrough logs live under `Docs/platform-services/help-guide/_evidence/walkthroughs/` (screenshots as PNG, tokens never in any file).

## 9. File ownership

| Track | Owns (may create and edit) | Progress file |
|---|---|---|
| A backend | hp_erp: `app/Http/Controllers/Platform/HelpGuideController.php`, `app/Services/Help/**`, `app/Models/Help/**`, `app/Console/Commands/HelpSeedGuides.php`, `config/help_guides.php`, `routes/help_guides.php`, `database/migrations/2027_01_21_*`, `tests/Feature/Help/**`, `tests/Unit/Help/**`, plus the small edits named in 5.1, 5.2, `bootstrap/app.php` (one registration line), `tblmenumasterG2gController.php` (the one rights boolean), `config/menu_rights_enforcement.php` (register the new routes if the rules file requires it, with a test) | `Docs/platform-services/help-guide/tracks/A-backend.md` |
| B frontend | g2gv0: `components/domain/help-guides/**`, `services/help-guides/**`, `hooks/use-help-guides.ts`, `app/platform-services/help-guide/**`, the registry/icons/launcher/access/subheader/document-dialog edits in section 7, tests next to the code | `Docs/platform-services/help-guide/tracks/B-frontend.md` |
| C content | `Docs/platform-services/help-guide/guides/**`, `build/**`, `output/**`, `_evidence/walkthroughs/**` | `Docs/platform-services/help-guide/tracks/C-content.md` |
| Lead | this contract, `00-PROGRESS.md`, migrations applied, commits, all browser verification | `00-PROGRESS.md` |

The three track files under `tracks/` are created by the track. The lead reads them.

## 10. Tests each track must leave behind

- **A:** PHPUnit feature tests in `tests/Feature/Help/` that run on in-memory sqlite: the access matrix of 4.3 and 4.4 (HR admin, manager, employee, other-organisation admin, user without the module right, user with no Help right), the file endpoint, the Document Library hook (upload with placement, PDF-only, transaction rolls back when the entry fails, version upload by an author), the seed command in dry-run and apply (use a throwaway manifest), `path` matching order, events and insights, the menu-rights enforcement list. Write the expected allow/deny table as a comment at the top of the test file BEFORE the assertions. Run the Document Library tests that already exist before and after (`SalesKitApiTest`, `SalesKitFoldersTest`, `SalesKitShareApiTest`, `FieldDocumentFolderTest`, `MenuRightsEnforcementRulesTest`) and report both results.
- **B:** `node --test`-style source tests next to the components (pattern: `lib/documents/*.test.ts`, `lib/organization/document-folder-custom-fields.test.tsx`) for: path-to-screen matching helper, the list ordering, the access-hook boolean, the launcher case, the placement fields' visibility rule. A scoped `tsc` run on your files only (memory: whole-project `tsc` is noisy). The existing `lib/documents/*.test.ts` before and after.
- **C:** a replay script per guide that opens each named screen as the stated role and asserts every bold button and field name exists in the page; its output is `_evidence/walkthroughs/replay-<date>.json`.
