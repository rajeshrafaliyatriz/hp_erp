# Releases and Version docs: the contract every track builds against

Status: written 23 Dec 2026 before any code. If something here must change, change it HERE first and tell the lead in your report. Tags on claims: **[V]** verified by running it, **[R]** read in source, **[I]** inferred, **[U]** unverified. Owner answers and the approved plan: `00-PROGRESS.md` and `C:\Users\MILAN\.claude\plans\pasted-content-id-5e45-i-want-staged-spindle.md`.

## 0. Rules for every track (read first)

1. **You may NOT start other agents of any kind.** No sub-agents, no workflows.
2. Four other Claude sessions edit these two repos right now and hold uncommitted hunks in shared files (`packages/platform-services-core/src/registry.ts`, `lib/platform/icons.tsx`, `components/shell/gtg-platform-services-launcher.tsx`, `hooks/use-platform-services-access.ts`, `services/platform/access.ts`, `components/shared/scaffolds/page-tabs.tsx`, `app/Http/Controllers/user/tblmenumasterG2gController.php`, `bootstrap/app.php`, `docs/agentic-crm/DB-CHANGELOG.md`). Touch ONLY the files your track owns (section 9). In a shared file add your lines and nothing else: no reformatting, no reordering, no cleanup of their lines. Never run `git add`, `git commit`, `git push`, `git stash`, `git checkout`, `git reset`. **The lead commits.** You edit files and run your tests.
3. Never write to the `live` / `db3` connection and never run a migration on it. Dev (the default `mysql` connection) only, and only through the migration file you own with `--path`, one file at a time.
4. Scratch files: prefix with your track letter and put them under `Docs/platform-services/releases/_evidence/<track>/` (create the folder first). Never `/tmp`. Never write a Sanctum token, a password or a URL containing `?token=` into any file.
5. Tag every claim in your report **verified / read in source / inferred / unverified**. A test you did not run is "unverified". Report real command output, not summaries.
6. Copy a person reads (UI text, API messages): plain words. Banned in UI copy: cron, UTC, payload, endpoint, JSON, slug, enum, scope, trigger, tenant, token, entity, "owner" as a role name (say "platform owner" only where the screen must name who can publish). No exclamation marks, no emoji, no "New" badge, no trailing period on short strings, sentence case, one primary action per screen.
7. Traps already measured, do not rediscover: `tbluser.status` is 1/0; `tblgroupwise_rights_g2g.sub_institute_id` is TEXT/NULL/CSV (never scope a grant on it); `tblmenumaster_g2g.sub_institute_id` is NULL/''/'6'/CSV (use `tblmenumaster_g2gModel::scopeVisibleToTenant`, never hand-written SQL); `role_key` can be NULL (use `App\Support\RoleKey`); resolve menus by `access_link`, never by numeric id (ids differ per host, the 11 level-1 rows happen to match on dev and live today [V]); live is MariaDB 10.1.48 and non-strict: lengths are not enforced by the database, validate them in code; `Schema::hasTable()/hasColumn()` throw on the 10.1 connection outside a sqlite branch; no JSON, no TIMESTAMP (use DATETIME), no foreign key, indexed varchar at most 191 characters; PHPUnit runs on sqlite in-memory through `bash D:/g2g-wpa1-work/phpunit-lock.sh <args>` (one PHPUnit at a time across sessions; under Git Bash pass `--filter 'A|B'`, never `'/(A|B)/'`, and confirm a test count above zero).
8. Frontend commands from `C:\Users\MILAN\Downloads\g2gv0`: tests `node --import tsx --test <file>` (tests live under `lib/releases/`, because `components/` is not in the test glob); types `node node_modules/typescript/bin/tsc --noEmit -p tsconfig.json` (scoped: use a temporary tsconfig that extends the root with an `include` list of your files, `incremental:false`, and delete it); lint `node node_modules/eslint/bin/eslint.js <files>` (never `npx eslint`). Do not edit anything under `components/ui/*`. Do not add a dependency. No `dangerouslySetInnerHTML` anywhere in the release screens (a test greps for it).
9. Small tests only: one small test file per behaviour, at most about four minutes of test time per round, no whole suite, no mutation matrix. Never skip: the permission and ownership checks, the post-then-read echo test for the editor save, the 10.1 safety scan.

## 1. Vocabulary

- **Release**: one numbered version of the product (`1.0.0`). **Line** (database name `item`): one change inside a release: a kind, an optional module, a title. **Doc**: one markdown page of documentation belonging to one release. **Module**: a level-1 row of `tblmenumaster_g2g` (`parent_id = 0`), identified by its `access_link` (for example `/module/hrit-solutions`), never by id.
- **Platform owner**: a person with a non-revoked row in `platform_owners` (`RequirePlatformOwner::isOwner($userId)`; middleware alias `platform.owner`, answers 404). Today on live: user 28 and user 49. **Reader**: any signed-in person.
- **Platform-wide line or doc**: `module_link` is NULL, is `/platform-services`, or matches no `tblmenumaster_g2g` row at all (a retired module keeps its history visible).

## 2. Versions

- Format `MAJOR.MINOR.PATCH`, digits only, no leading zeros, each part at most 6 digits: `^(0|[1-9][0-9]{0,5})\.(0|[1-9][0-9]{0,5})\.(0|[1-9][0-9]{0,5})$`. No pre-release or build suffix.
- Order: by (major, minor, patch) as numbers, newest first. `1.10.0` is above `1.9.0`. The server stores `ver_major/minor/patch` for sorting and `version` as the unique display text.
- **Current version** = the highest published release (status `published` only). `is_current` is true for that one row. Upcoming and withdrawn releases are never current.
- `App\Domain\Releases\ReleaseVersion`: `parse(string): ?array{major,minor,patch}`, `compare(string $a, string $b): int` (same sign as `version_compare`), `format(int,int,int): string`. The unit test compares it with PHP's `version_compare` over a corpus: 0.9.9, 1.0.0, 1.0.1, 1.9.0, 1.10.0, 1.10.1, 2.0.0, 10.0.0, 999999.999999.999999, and rejects `01.0.0`, `1.0`, `1.0.0.0`, `1.0.0-rc.1`, ` 1.0.0`, `1.0.0\n`, `1.a.0`, the empty string.

## 3. Status and transitions (the server enforces; the screen only offers what is allowed)

`draft`, `upcoming`, `published`, `withdrawn`. Allowed: draft to upcoming (needs a release date) or published; upcoming to draft or published; published to withdrawn (needs a reason, at most 255 characters); withdrawn to published (restore). Everything else is 422 "That change is not possible from here". Effects:

- To `published`: server sets `published_at = now`, `published_by = actor`; `release_date` defaults to today when empty. Restoring a withdrawn release keeps its first `published_at`, clears the `withdrawn_*` columns and sets `revised_at/by`.
- To `withdrawn`: sets `withdrawn_at/by/reason`. A withdrawn release is hidden from readers (404) and cannot be edited until restored.
- Delete: draft only; hard delete of the release, its lines and its docs in one transaction (a draft was never public). Anything else is 422.
- A save (PUT) changes details, lines and docs of a draft, upcoming or published release. On a **published** release it also sets `revised_at/by` and writes the audit event `releases.revised`. Changing `version` is allowed only while draft or upcoming.
- `rev` (integer, starts at 1) is incremented by every write to the release (details, lines, docs, status). A PUT must carry the `rev` it read; a different value answers 409 "Someone else changed this release. Reload it and try again".

## 4. Tables (global: no `sub_institute_id`; no foreign keys; no JSON; DATETIME only; `utf8mb4_unicode_ci`)

The `platform_owners` table is the precedent for a table above the organisations; DB-RULES rule 4 (tenant column) is a recorded, deliberate exception: a release is the same for every organisation. One migration file `database/migrations/2027_01_26_090000_create_release_tables.php`, guarded and repeatable (each table checked through `information_schema`, the form the `platform_owners` migration uses), raw `CREATE TABLE` for `mysql`/`mariadb` and Blueprint for other drivers (sqlite in PHPUnit), `down()` drops exactly these three tables.

```sql
CREATE TABLE `g2g_releases` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `version` VARCHAR(20) NOT NULL,
  `ver_major` INT UNSIGNED NOT NULL, `ver_minor` INT UNSIGNED NOT NULL, `ver_patch` INT UNSIGNED NOT NULL,
  `title` VARCHAR(160) NOT NULL,
  `summary` VARCHAR(500) NULL DEFAULT NULL,
  `status` VARCHAR(12) NOT NULL DEFAULT 'draft',
  `release_date` DATE NULL DEFAULT NULL,
  `published_at` DATETIME NULL DEFAULT NULL, `published_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `revised_at` DATETIME NULL DEFAULT NULL, `revised_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `withdrawn_at` DATETIME NULL DEFAULT NULL, `withdrawn_by` BIGINT UNSIGNED NULL DEFAULT NULL, `withdraw_reason` VARCHAR(255) NULL DEFAULT NULL,
  `rev` INT UNSIGNED NOT NULL DEFAULT 1,
  `source` VARCHAR(12) NOT NULL DEFAULT 'manual',          -- manual | github (imported from merged pull requests)
  `created_by` BIGINT UNSIGNED NULL DEFAULT NULL, `updated_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `created_at` DATETIME NULL DEFAULT NULL, `updated_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_rel_version_uq` (`version`),
  KEY `g2g_rel_status_ver_idx` (`status`, `ver_major`, `ver_minor`, `ver_patch`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `g2g_release_items` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `release_id` BIGINT UNSIGNED NOT NULL,
  `kind` VARCHAR(12) NOT NULL,                             -- new | improved | fixed | security | deprecated | removed
  `module_link` VARCHAR(191) NULL DEFAULT NULL, `module_label` VARCHAR(80) NULL DEFAULT NULL,   -- label is a snapshot: menu names change
  `title` VARCHAR(200) NOT NULL,
  `detail` VARCHAR(600) NULL DEFAULT NULL,
  `admin_action` VARCHAR(255) NULL DEFAULT NULL,           -- "what an administrator must do" (K12's one written requirement)
  `refs` VARCHAR(255) NULL DEFAULT NULL,                   -- "hp_erp#677 g2gv0#472", shown to platform owners only
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NULL DEFAULT NULL, `updated_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `g2g_relitem_rel_idx` (`release_id`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `g2g_release_docs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `release_id` BIGINT UNSIGNED NOT NULL,
  `slug` VARCHAR(120) NOT NULL,
  `title` VARCHAR(200) NOT NULL,
  `module_link` VARCHAR(191) NULL DEFAULT NULL, `module_label` VARCHAR(80) NULL DEFAULT NULL,
  `body` LONGTEXT NOT NULL,                                -- markdown
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_by` BIGINT UNSIGNED NULL DEFAULT NULL, `updated_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `created_at` DATETIME NULL DEFAULT NULL, `updated_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_reldoc_slug_uq` (`release_id`, `slug`),
  KEY `g2g_reldoc_rel_idx` (`release_id`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

Limits the code enforces (non-strict live will not): release title 160, summary 500, withdraw reason 255, line title 200, detail 600, admin action 255, refs 255, doc title 200, doc slug 120, doc body 200,000 characters, lines per release 300, docs per release 80. `refs` is normalised to space-separated tokens, each `^(hp_erp|g2gv0)#[0-9]{1,6}$`; anything else is 422.

## 5. The one visibility rule (decided in the API, never in the browser)

For a reader (not a platform owner):
1. Releases: status `published` or `upcoming` only. A draft or withdrawn release is "not found" (404), the same answer as an unknown version.
2. A line or doc is returned if it is platform-wide, or if its `module_link` resolves to at least one `tblmenumaster_g2g` row with `parent_id = 0`, `status = 1`, `deleted_at IS NULL`, visible to the reader's organisation (`scopeVisibleToTenant`) AND the reader's profile holds `view` on that row (`MenuRight::allowed($profileId, $tenant, [$menuId], 'view')`, which applies the product's one precedence). A link that matches rows but none of them passes is hidden. A reader whose profile cannot be resolved sees platform-wide lines only.
3. `counts`, `admin_actions` and `docs` on every release are computed AFTER that filter, so a hidden line leaves no trace (not in a count, not in the filter options, not in search).
4. A doc whose module the reader cannot open is 404, not 403. `refs` is returned only to platform owners (otherwise `null`).
5. A platform owner sees every release, every line and every doc, and the platform-owner-only fields.
Audit rows are written under the actor's OWN organisation (`tbluser.sub_institute_id`), because an audit event needs an organisation greater than zero and a platform owner may have selected another one in the request.

## 6. API (`/api/platform/releases`, inside the existing `api/platform` group of `routes/platform.php`)

Envelope `{success, message, data, errors}` (controller extends `PlatformController`, answers through an `answer(Closure)` helper like `OnboardingController`; `QueryException` is reported and answered as a generic 500). Dates: `release_date` is `YYYY-MM-DD`; every instant is ISO-8601 UTC (`2026-12-23T05:58:21Z`). Identity is the token's, never the request's.

**Shapes**
```
Release  = { id, version, title, summary|null, status, release_date|null, published_at|null, revised_at|null, is_current,
             counts: {new, improved, fixed, security, deprecated, removed},   // visible lines only
             admin_actions: n,                                                  // visible lines that carry an admin_action
             docs: n }                                                          // visible docs
ReleaseDetail = Release + { rev,                                                // owners only (null for readers)
             withdrawn_at|null, withdraw_reason|null,                           // owners only
             items: [Line], docs: [DocIndex] }
Line     = { id, kind, module_link|null, module_label|null, title, detail|null, admin_action|null, refs|null, sort_order }
DocIndex = { id, slug, title, module_link|null, module_label|null, sort_order }          // + body for owners with ?include=docs
Doc      = DocIndex + { body, version, prev: {slug,title}|null, next: {slug,title}|null }   // prev/next within the visible docs of the release
```

**Readers (token only)**
- `GET /summary` -> `{ viewer: {can_manage}, current: Release|null, upcoming: [Release] (at most 3, soonest first), total_published, modules: [{link,label}] }` (`modules` = the modules that have at least one visible line in a visible release, for the filter).
- `GET /?status=&page=&per_page=` -> `{rows:[Release], total, page, per_page, has_more}`. Readers: published and upcoming (upcoming first, then published by version, newest first). Owners may pass `status=draft|upcoming|published|withdrawn|all` (default `all`). `per_page` default 50, at most 100.
- `GET /{version}` (`[0-9]+\.[0-9]+\.[0-9]+`) -> `ReleaseDetail`. Owners may add `?include=docs` to receive `body` on every doc (the editor).
- `GET /{version}/docs/{slug}` (`[a-z0-9-]+`) -> `Doc`.
- `GET /search?q=&version=` -> `{query, results:[{type:'line'|'doc', version, title, excerpt, module_label|null, kind|null, slug|null}], truncated}`. `q` 2 to 80 characters, escaped `LIKE` (`%`, `_` and `\` in the query are literal), bound parameters, at most 20 results, only visible rows of visible releases, `version` optional.
**Platform owners only (`platform.owner`, answers 404 to anyone else; the service re-checks `isPlatformOwner`)**
- `GET /modules` -> `{modules:[{link,label}]}`: level-1 rows with `status = 1`, `deleted_at IS NULL` and a non-empty `access_link`, de-duplicated by link, in menu order, plus `{link:'/platform-services', label:'Platform services'}`.
- `POST /` `{version, title, summary?, release_date?, copy_docs_from?: version}` -> 201 `ReleaseDetail` (status draft, `source = manual`). `copy_docs_from` copies the docs (not the lines) of that release.
- `PUT /{id}` `{rev, version?, title?, summary?, release_date?, items?: [LineInput], docs?: [DocInput]}` -> `ReleaseDetail` with docs bodies. One transaction. `items` and `docs` are optional: **absent means unchanged, present means the full new list**, in the order sent (`sort_order` = position). A row whose `id` is not in the list is deleted. An `id` that is not this release's is 422. `LineInput = {id?, kind, module_link?, title, detail?, admin_action?, refs?}`; `DocInput = {id?, slug?, title, module_link?, body}` (slug from the title when absent: `a-z0-9-`, de-duplicated with `-2`, `-3`). `module_label` is set by the server from the menu row (kept as it was when the link is unchanged and the row is gone).
- `POST /{id}/status` `{to, reason?, rev?}` -> `ReleaseDetail`. `rev` is optional: when it is sent and is not the release's current `rev` the answer is 409 with the sentence of a stale save and nothing changes, and when it is left out the move is made as before.
- `DELETE /{id}` -> `{deleted:true}`.
Errors: 401 no token; 404 unknown, hidden or not an owner; 409 stale `rev`; 422 `{errors:{field:[message]}}` with plain-language messages. Static paths (`summary`, `search`, `modules`) are declared before the version routes.

**Audit** (`App\Domain\Audit\Catalogue\Releases`, module key `releases` = "Releases" in `config/audit.php`; the writer is `Audit::event('releases.<type>')->tenant(actor org)->actor(userId)->subject('release', id, "Release 1.2.0")->with([...])->idempotency(...)->write()`): `created`, `updated` (draft or upcoming edit), `revised` (published edit), `scheduled` (to upcoming), `unscheduled` (upcoming to draft), `published`, `withdrawn`, `restored`, `deleted`. Written inside the same transaction as the change.

## 7. Seed and import

`php artisan releases:import <file.json> [--connection=mysql] [--apply] [--i-confirm-db3]`. Dry run by default (prints what it would create and why). Writes only with `--apply`; `live` and `db3` additionally need `--i-confirm-db3`. Idempotent by `version`: an existing version is left exactly as it is (never overwritten), reported as "kept". One transaction per release. Prints counts and saves a summary line. Input shape:
```
{ "releases": [ { "version": "1.0.0", "title": "...", "summary": "...", "release_date": "2026-12-23", "status": "published", "source": "github",
    "items": [ {"kind":"new","module_link":"/module/hrit-solutions"|null,"title":"...","detail":"...","admin_action":null,"refs":"hp_erp#666 g2gv0#464"} ],
    "docs":  [ {"slug":"how-releases-work","title":"How releases work","module_link":null,"body":"markdown"} ] } ] }
```
The importer validates with the SAME rules as the editor (it calls the writer), sets `published_at = now`, `published_by` = the owner's user id from `--as=<user id>` (required with `--apply`; must be a platform owner) and writes the audit events.

## 8. The screen (Track F builds; the lead reviews against `DESIGN-LEDGER.md`)

- Route `app/platform-services/releases/page.tsx` under `ServiceShell slug="releases" quietHeader`. URL state: `?v=<version>&tab=notes|docs&doc=<slug>&module=<link>&kind=<kind>`; an unknown `v` falls back to the current release with one plain sentence. Registry entry id `platform.releases`, slug `releases`, name "Releases", section `setup`, icon `ScrollText`, placed before `platform.whats-coming`, no `decentralizedModules`, status `live`.
- Reader layout: left rail 240 px (a native select below 1024 px): "Upcoming" (if any), then published versions newest first, each row = version, date, title; the current one is marked in words ("Current"), never a coloured badge. Content: the current-version strip (version in tabular figures, date, "Updated 24 Dec" when revised, one-line tally "6 new features, 9 improvements, 4 fixes", administrator actions count when above zero), tabs "Release notes" | "Version docs" (reuse `PageTabs` / `useUrlTab`), module select and kind select as filters, a search button (Ctrl+K and "/" also open it; Escape closes; arrow keys and Enter move through results).
- Release notes: lines grouped by kind in the order new, improved, fixed, security, deprecated, removed (only kinds present). A row = module label in a left column, title, detail below in muted text, and, when present, one quiet line "Administrators: <admin_action>". Owners also see `refs`. Plain words for kinds ("New feature", "Improvement", "Fix", "Security", "Deprecated", "Removed"), no coloured pills.
- Version docs: doc list grouped by module label ("General" for none) on the left, the reader in the middle (measure 60 to 75 characters, about 16 px), "On this page" on the right from 1280 px, previous and next at the foot.
- Owner editor (only when `viewer.can_manage`): a single primary button "New release" in the rail header; "Edit" on a release; the editor replaces the content area (full width, not a dialog): Details (version with suggested next patch, minor and major as text buttons, title, summary, date), Changes (rows: kind, module, title, detail, action for administrators, PR numbers), Docs (rows: title, module, markdown box with a Preview toggle, "Copy docs from" at creation). One sticky bar: "Save" (primary), then the allowed status actions as quiet text buttons (Schedule, Publish, Withdraw, Delete draft), each behind a confirmation that says in one sentence who will see it. 409 shows a plain sentence and a "Reload" button, never a silent overwrite.
- States: loading skeleton, empty for readers ("No releases have been published yet"), empty for owners (one sentence and the "New release" button), error (a plain sentence; 404 or a network failure on `/summary` says "Releases are not available right now", which is also what a person sees if the frontend is deployed before the backend). Inline `Notice` for feedback, never a toast. Every control has a visible focus ring; targets at least 40 px on a phone; text on a fill at least 4.5:1.
- Safe markdown (`components/domain/releases/safe-markdown.tsx` + `lib/releases/markdown.ts`): blocks `#` to `####` (read as levels 2 to 5; the renderer takes a `headingOffset`, and the docs reader and the editor's preview set it to 2, because on the page the doc's title is an h3, so a doc's `#` is drawn as an h4 and `####` as an h6; changed on 23 Dec 2026 after the Web Interface Guidelines review, the first version drew h2 to h5 under an h3), paragraphs, `-`/`*` and `1.` lists, `>` quotes, fenced code, `---`, GFM pipe tables (header row, separator, rows); inline `**bold**`, `*italic*`, `` `code` ``, `[text](url)` with only `http:`, `https:`, `mailto:`, a path starting `/`, or `#anchor` allowed (external links get `rel="noopener noreferrer"` and `target="_blank"`); everything else, including `javascript:`, `data:`, `vbscript:`, images and raw HTML, is shown as plain text. It emits React elements only. Headings get stable ids for "On this page". Tests: a corpus of at least 25 hostile strings.
- Tile visibility: `case 'releases': return true` in `isPlatformServiceVisible`. The two pinned tests change: `lib/ui-regression/platform-launcher-panel.test.tsx` (the column cap goes from 8 to 9, as Master Setup raised it from 7 to 8, with the comment updated) and `lib/platform/registry-onboarding.test.tsx` (a person with no rights now sees Onboarding and Releases).

## 9. File ownership (a track never edits another track's files)

**Track B, backend** (`C:\Users\MILAN\Downloads\hp_erp`): `database/migrations/2027_01_26_090000_create_release_tables.php`; `app/Domain/Releases/**`; `app/Http/Controllers/Platform/ReleaseController.php`; one additive block in `routes/platform.php` after the Onboarding block; `app/Domain/Audit/Catalogue/Releases.php` and one line in `config/audit.php` `modules` (`'releases' => 'Releases'`); `app/Console/Commands/ReleasesImport.php`; `tests/Feature/Releases/**`, `tests/Unit/Releases/**`, `tests/Support/BuildsReleasesWorld.php`. Report the exact lines you added in each shared file.
**Track F, frontend** (`C:\Users\MILAN\Downloads\g2gv0`): `app/platform-services/releases/page.tsx`; `components/domain/releases/**`; `services/releases/**`; `hooks/use-releases.ts`; `lib/releases/**` (pure logic and every test); additive lines in `packages/platform-services-core/src/registry.ts`, `lib/platform/icons.tsx`, `components/shell/gtg-platform-services-launcher.tsx`, `lib/ui-regression/platform-launcher-panel.test.tsx`, `lib/platform/registry-onboarding.test.tsx`. Report the exact lines you added in each shared file. Do NOT edit `components/shared/scaffolds/page-tabs.tsx`, `hooks/use-platform-services-access.ts`, `services/platform/access.ts`.
**Track C, content and evidence** (`C:\Users\MILAN\Downloads\hp_erp`): `Docs/platform-services/releases/_evidence/c/**` only: the seed file, its evidence, the docs page, the persona and oracle scripts, the Gujarati report skeleton (section 10).
**Lead:** this folder's other documents, DB-CHANGELOG rows, every commit, every database action on dev and live, the browser pass.

## 10. Track C: what the seed must be

- `seed-1.0.0.json` in the shape of section 7: ONE release, version `1.0.0`, status `published`, source `github`, release date `2026-12-23`, a title and a two-sentence summary that say what it is (the first numbered release; earlier work is not itemised), and 18 to 30 lines drawn from the pull requests merged to `main` of `rajeshrafaliyatriz/hp_erp` and `zeeltank/g2gv0` since 2026-11-23 (the last 30 days: 100 and 97 merged PRs). Take only what a person using the product can see or feel: new or changed screens, changed behaviour, fixes that people met. Leave out CI, refactors, test-only and internal plumbing unless a person can see the effect.
- Every line: written in plain words from the PR's own body and files (`gh pr view <n> --repo <owner/repo> --json title,body,files,mergedAt`), `kind` chosen by what the PR does (not by its prefix), `module_link` one of the 11 real level-1 links or `/platform-services` or null, `refs` with the PR numbers it came from (both repos where both carry it), title at most 200 and detail at most 600 characters, sentence case, no trailing period on titles, no exclamation mark, no hype word (seamless, powerful, robust, revolutionary...), none of the banned words in section 0 rule 6. A line you cannot support from the PR text is dropped, never softened into a guess.
- `seed-1.0.0.evidence.md`: one block per line: the PR numbers, one quote (a sentence copied from the PR body or title) that supports the line, and the files that show the change. This file is what the lead and the owner check the wording against.
- One docs page "How releases work" (slug `how-releases-work`, no module): who can publish, the four states, how versions are numbered, how to read a release, what "Action for administrators" means. Markdown within the subset in section 8, at most 60 lines, true to THIS contract.
- Also: `oracle.php` (read-only; for a list of real people it prints, per person, the module links they may open by a direct SQL join on `tblmenumaster_g2g` and `tblgroupwise_rights_g2g`, with the exact SQL in the output; never prints a token or a password), `personas.md` (which three real dev people to use and why: a platform owner, an HR or manager profile, an ordinary employee with few rights), and `report-skeleton-gujarati.md` (the short Gujarati summary with the placeholders for URLs and two lists; simple words).

## 11. Test list (small)

- B: `ReleaseVersionTest` (corpus vs `version_compare`), `ReleaseLifecycleTest` (every allowed and one refused transition per state, `published_at` set by the server, restore keeps the first date, delete only draft), `ReleaseWriteEchoTest` (post then read: a PUT without `items`/`docs` changes nothing, a PUT with them replaces them exactly and in order, 409 on a stale `rev`, 422 messages), `ReleaseVisibilityTest` (platform-wide, module with right, without right, hidden module, retired module, no profile, owner; counts and search leak nothing), `ReleaseRoutesTest` (token required; non-owner gets 404 on every owner route; owner routes work), `ReleaseImportTest` (dry run writes nothing, apply is idempotent, db3 flag), `ReleasesMariaDb101SafetyTest` (static scan of the migration and the files).
- F: `lib/releases/version.test.ts` (next patch/minor/major, compare), `lib/releases/markdown.test.ts` (rendering plus the hostile corpus), `lib/releases/group.test.ts` (grouping and filters), one DOM smoke test of the screen (loading, empty, error, a release with lines), the two pinned tests updated, a source-reading test that no release file contains `dangerouslySetInnerHTML`, `innerHTML` or `eval`.
