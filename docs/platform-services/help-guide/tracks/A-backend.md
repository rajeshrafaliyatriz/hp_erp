# Track A (backend): Help Guide / Support

Owner: Track A agent (21 Dec 2026). Spec: `../02-CONTRACT.md` sections 0 to 6, 9, 10. Tags: **[source]** read in source, **[ran]** run or observed, **[inferred]**.
No `git add/commit/push/stash/checkout/reset` was run. No `php artisan migrate`, and no query against `mysql` or `live`/`db3`: everything was run by PHPUnit on in-memory sqlite.

## Status

| Step | State |
|---|---|
| 0. Read the three documents, the precedents, git status | done |
| 0b. Baseline of the Document Library related tests BEFORE any change | done, see "Test results" |
| 1. Migrations (entries, events, menu row + rights) | done [ran: HelpGuideMigrationsTest, 12 tests] |
| 2. config, models, services, controller, routes, bootstrap line | done [ran: matrix, list, write, routes tests] |
| 3. Document Library hooks (fileDocument, uploadVersion) | done [ran: HelpGuideLibraryHookTest, 15 tests] |
| 4. `help_guide` boolean in displayPlatformServicesRightsG2g | done [ran: HelpGuideRoutesTest::test_the_launcher_is_told...] |
| 5. menu-rights enforcement registration decision | decided: not required, pinned by a test, see "Findings" |
| 6. `help:seed-guides` command | done [ran: HelpGuideSeedCommandTest, 14 tests] |
| 7. Tests | done; the before/after run of the five existing files and the mutation proofs are in "Test results" |

## Files created or changed

hp_erp, created:
- `config/help_guides.php`
- `routes/help_guides.php`
- `app/Http/Controllers/Platform/HelpGuideController.php`
- `app/Models/Help/HelpGuideEntry.php`, `app/Models/Help/HelpGuideEvent.php`
- `app/Services/Help/`: `HelpGuides` (config facts, path-segment match, PDF test), `HelpGuideRefusal`, `HelpGuideCaller`, `HelpGuideCatalog` (modules, places, names), **`HelpGuideAccess` (the one place of rules 4.3)**, `HelpGuideReader` (list, one guide, shape, search, path order), `HelpGuideEntries` (place, change, take off: rules 4.4), `HelpGuidePlacement` (the Document Library hooks), `HelpGuideFolders`, `HelpGuideEvents` (events and insights), `HelpGuideManifest`, `HelpGuideSeeder`
- `app/Console/Commands/HelpSeedGuides.php`
- `database/migrations/2027_01_21_090000_create_help_guide_entries_table.php`, `..._090100_create_help_guide_events_table.php`, `..._090200_add_help_guide_menu_row.php`
- `tests/Feature/Help/`: `BuildsHelpGuideWorld`, `FakeDocumentSearch`, `HelpGuideAccessMatrixTest`, `HelpGuideListTest`, `HelpGuideWriteTest`, `HelpGuideLibraryHookTest`, `HelpGuideSeedCommandTest`, `HelpGuideMigrationsTest`, `HelpGuideRoutesTest`; `tests/Unit/Help/HelpGuidesTest`

hp_erp, edited (shared files, each re-checked with `git status` first; none was modified by anyone else at that moment):
- `bootstrap/app.php` (+3 lines: the registration of `routes/help_guides.php`)
- `app/Http/Controllers/user/tblmenumasterG2gController.php` (+2 lines: `'help_guide' => $this->linkGranted('/platform-services/help-guide', ...)`)
- `app/Http/Controllers/Documents/DocumentLibraryController.php`: `use` line; `uploadVersion` (+2 statements); `fileDocument` (+1 refusal call, +4 lines for the field defaults, and a `try/catch` with a transaction around the row, history and view_principals writes, which is why `git diff` shows about 50 re-indented lines: `git diff -w` shows the real change, +44 lines)

## The endpoints (all under `/api/platform/help-guides`, envelope `{success, message, data, errors}`)

| | right | data |
|---|---|---|
| GET `/` `?module_link&path&q&content_type&limit` | view | `{ modules: [{link,name,count}], entries: Entry[], can: {view,add,edit,delete} }` (+ `match` on each entry when `path` is given) |
| GET `/{entry}` | view | `Entry` |
| GET `/{entry}/file` | view | the PDF, `Content-Type: application/pdf`, `Content-Disposition: inline; filename="<title>.pdf"`, `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-cache`; 404 JSON when not readable or the file is gone |
| POST `/events` `{kind, entry_id?, query?, module_link?}` | view | 201 `{id}`; `open`, `helpful_yes`, `helpful_no` need a guide the person may read (404 otherwise); `search_zero` needs `query` |
| GET `/insights` | edit | `{ zero_result_queries: [{query,count}], not_helpful: [{entry_id,title,count}], most_opened: [...] }` |
| POST `/entries` | add | 201 `Entry` |
| PUT `/entries/{entry}` | edit | `Entry` |
| DELETE `/entries/{entry}` | delete | `null` |

`Entry` is exactly the contract's 4.1 list of keys (checked by tests). Document Library upload with a placement answers the usual `{status:1, message, data:{id, help_entry_id}}`.

## Findings and deviations from the contract (the contract is NOT changed by this track)

1. **Envelope.** The contract says `{status_code, message, data}`. `PlatformController` extends `AiController`, whose `success()` returns `{success: true, message, data, errors: null}` and `failure()` returns `{success: false, message, data: null, errors}` [source: `app/Http/Controllers/AI/AiController.php` lines 51-66]. I use `$this->success()` / `$this->failure()` as the contract tells me to, so the real envelope is `{success, message, data, errors}`. Track B must read `body.data` and `body.success`.
2. **D1 menu-rights enforcement.** `config/menu_rights_enforcement.php` judges write routes that carry no per-verb gate of their own; every rule's `menu` must start with `/module/` (asserted by `MenuRightsEnforcementRulesTest::test_the_rules_are_well_formed`). The Help routes already carry `platformright:/platform-services/help-guide,<verb>` per verb, exactly like `routes/communication.php`, which is not in the rules either [source]. So nothing is registered there; `HelpGuideRoutesTest` pins that no rule judges a Help write route and that each has its own gate.
3. **List answer, per the lead's amendment of the contract** (message of 21 Dec): `data` also carries the booleans `can_add`, `can_edit` (MenuRight on the Help row) and `is_master` (the caller's organisation is `config help_guides.master_sub_institute_id`), so the screen never probes `/insights` (a 403 for every non-author). I kept the earlier `can: {view, add, edit, delete}` object too; the screen may ignore it. Tested: `HelpGuideListTest::test_the_list_tells_the_screen_what_the_person_may_do...` and the matrix test.
4. **`modules` lists EVERY module the organisation can see** (menu roots by `visibleToTenant` with status 1, plus `/platform-services` and `/documents`), each with `count` = readable PUBLISHED guides (a draft is in `entries` for its author and in no count), 0 where there is none. When `q` or `content_type` is sent, `count` is the number among those that match (the `module_link` filter is never applied to the counts), so a search rail shows where the answers are; without them it is the plain number of readable published guides. Tested: `HelpGuideListTest::test_the_modules_are_every_module...` and `test_the_modules_are_the_organisations_own...`.
4b. **`help_guide` in `displayPlatformServicesRightsG2g`** (lead's item 3) was already in place from step 4 and is tested (`HelpGuideRoutesTest::test_the_launcher_is_told_whether_the_person_holds_the_help_screen`: true for view, false for add/edit/delete without view, false for nothing, key always present).
5. **Master organisation upload forces `visibility = organization` and `category = organization`**, whatever the form sent, and any other organisation gets `organization` as the default but keeps what the person chose. Reason: a platform guide that its own library hid would be a contradiction, and the library search (`DocumentSearchService`, scoped to one organisation by `visibleTo`) would never find a private platform guide.
6. **A guide's new version must be a PDF** (422 `This document is a help guide, so a new version must also be a PDF.`), for the owner too. The file endpoint and the reader can only show a PDF, so rule 3 also requires `mime_type = application/pdf`. Not in the contract text; it is the PDF-only rule of 4.4 applied to versions.
7. **Rule 1 and rule 2 are judged on the DOCUMENT's organisation** (not the entry's `sub_institute_id`), so an entry that disagrees with its document is not shown (tests M1 and M2 of the matrix).
8. **`--rollback` is a dry run until `--apply` is given**, and the db3 guard applies to it as to any write. The contract says `--rollback=<file>` restores; I made it follow the command's own rule (nothing writes without `--apply`). The lead's run line is `--rollback=<file> --apply`.
9. **`config('help_guides.seed_connections')`** (default `mysql, live, db3`) is the list of connections the command works on; the PHPUnit tests add `sqlite` to it. A name that is the same host and database as `live`/`db3` is also treated as db3.
10. **`rule 3` and the upload pipeline.** `ProcessDocumentPipelineJob::handle` sets `processing_status = 'processing'` for the seconds it runs and back to `done` at the end, also after an upload of a NEW VERSION (`writeNewVersion` sets `done`, then dispatches the job) [source: `app/Jobs/ProcessDocumentPipelineJob.php` lines 72, 96, 119]. With a real queue worker a guide therefore drops out of every list for those seconds. That is rule 3 as the contract states it; flagged for the lead, no code change.
11. **Platform guide authors cannot see other organisations' feedback.** `insights` reads the caller's OWN organisation's events (contract), and a reader of a platform guide records the event under the READER's organisation. So the master organisation's insights show only master-organisation readers. If the owner wants platform-wide numbers that is a contract change.
12. **`help_guide_entries.verified_commit` is `varchar(40)`** (contract) and `hp_erp@abcdef0 g2gv0@1234567` is 28 characters; a manifest value of more than 40 characters is refused by the seed (live is non-strict and would truncate silently).
13. **POST `/entries` does not change the document's `document_type`.** Only the upload path forces `help_guide`; placing an existing library document leaves its type as it was.
14. **Unique key and NULL place.** `UNIQUE (document_id, module_link, place_link)` cannot stop two "whole module" placements (two NULLs), so `HelpGuideEntries` checks it (409), and a soft-deleted placement is restored instead of duplicated (the key spans deleted rows).
15. `MenuRight::idForAccessLink` is cached for 5 minutes, per link, not per connection. The seed command therefore does not use it (it checks `required_link` with a direct query on the chosen connection).
16. Another session added `MenuRight::allowed()` to `app/Support/MenuRight.php` while I worked; I do not use it.

## Test results

### Document Library related tests, BEFORE any change of mine (21 Dec 2026) [ran]

`php vendor/phpunit/phpunit/phpunit tests/Feature/SalesKitApiTest.php tests/Feature/SalesKitFoldersTest.php tests/Feature/SalesKitShareApiTest.php tests/Feature/Fields/FieldDocumentFolderTest.php tests/Feature/MenuRightsEnforcementRulesTest.php`

Result: **OK (139 tests, 1933 assertions)**, 2 min 0 s.

### Document Library related tests, AFTER my changes (same command) [ran]

**OK (139 tests, 1933 assertions)**, the same as before (5 min 6 s on a loaded machine). The `DocumentLibraryController` edit changed none of them.

### The Help tests [ran]

`php vendor/phpunit/phpunit/phpunit tests/Feature/Help tests/Unit/Help` -> **OK (107 tests, 1381 assertions)**, run again at the very end, after every mutation had been restored.

| file | tests | what it pins |
|---|---|---|
| `HelpGuideAccessMatrixTest` | 15 | the allow/deny table (comment at the top, written first): 9 people x 17 guides, each for the list, the guide and its PDF (bytes compared); 403 without a right on the Help row, 401 without a token; the organisation is the token's; a deleted or updated document; headers of the file; the `can` flags |
| `HelpGuideListTest` | 15 | modules and counts (published only), entry shape, order, search (title, summary, document text through DocumentSearchService; never adds a hidden document), kind filter, limit, path order (screen, module, other; longest place first; whole segments), events, insights, `can_add` / `can_edit` / `is_master` |
| `HelpGuideWriteTest` | 12 | rules 4.4: scope set by the server, the 404 / 422 / 409 cases, a taken-off placement comes back as the same row, PUT, DELETE leaves the document, per-verb rights, the service's own right check |
| `HelpGuideLibraryHookTest` | 15 | upload with a placement (row, history, folder, entry in one write), no Help add 403, PDF-only (4 disguises), wrong placement 422, rollback when the entry cannot be written (document, history, folder and file all back, no open transaction), master vs tenant, no `help_*` field = the old upload, new version by an author and the four refusals, a guide stays a PDF, a host with no Help tables, deleting the library document |
| `HelpGuideSeedCommandTest` | 14 | dry run writes nothing, apply, second run "same", new version / entry update / rename, orphan reported, bad guides on their own, deleted document blocked, rollback (dry, apply, changed since, other connection), the db3 guards, a second name for db3, unreadable manifest |
| `HelpGuideMigrationsTest` | 12 | columns, indexes, no foreign key, repeatable up, down; the raw DDL read from the text (engine, charset, no JSON, keys within 191); menu row, rights, snapshot, exact down |
| `HelpGuideRoutesTest` | 4 | exactly 8 routes with their per-verb gate and the whole stack, no document id anywhere, no D1 rule judges a Help write route, the launcher's `help_guide` boolean |
| `tests/Unit/Help/HelpGuidesTest` | 20 | path-segment matching, PDF test, kind order, config, slug key |

### Mutation proof [ran]

Driver `mutate.py` (scratchpad): each mutation is applied to ONE source file, the test file is run, the file is restored and compared byte for byte; the whole suite was run green afterwards.

| mutation | test file | result |
|---|---|---|
| 4.3 #2 whose document: the check removed (both branches) | AccessMatrix | **RED, 10 failing** |
| 4.3 #2 platform branch only (document need not be the master's) | AccessMatrix | **RED, 10 failing** (M1: a platform entry on an org A document) |
| 4.3 #2 tenant branch only (document need not be the reader's) | AccessMatrix | **GREEN, 15 tests: an equivalent mutant**, see below |
| tenant filter, both layers: #2 tenant branch AND the organisation test inside `DocumentAccess::canView` (fed the reader's own organisation), the private-document ACL left intact | AccessMatrix | **RED, 10 failing** (M2 and T4 reach the wrong readers) |
| 4.3 #4 `DocumentAccess::canView` skipped | AccessMatrix | **RED, 4 failing** (T2, a private document, reaches employees and managers) |
| 4.3 #5 `required_link` skipped | AccessMatrix | **RED, 10 failing** (P2 and X7 reach everybody) |
| file endpoint resolves the entry without the rules | AccessMatrix | **RED, 10 failing**, at the `$file->assertNotFound()` line |
| show endpoint resolves the entry without the rules | AccessMatrix | **RED, 10 failing**, at the `$show->assertNotFound()` line |
| 4.3 #1 drafts visible to everybody | AccessMatrix | **RED, 9 failing** |
| 4.3 #3 document `processing_status` not checked | AccessMatrix | **RED, 10 failing** (X2) |
| 4.3 #6 module visibility not checked | AccessMatrix | **RED, 9 failing** (X5, X6, and P4 for organisation 1) |
| the SQL candidate narrowing of the list (`whereIn('e.sub_institute_id', ...)`) removed | AccessMatrix | **GREEN: not a rule**, see below |
| upload hook: the Help add check in `HelpGuidePlacement::refusal` only | LibraryHook | **RED, 1 failing**: the second layer (`HelpGuideEntries::create`) throws a `HelpGuideRefusal`, which is a `RuntimeException`, after the row was written; the controller does not catch it, so the answer is 500 not 403 (the rollback still took everything back) |
| upload hook: the add check in BOTH layers | LibraryHook | **RED, 1 failing** (a view-only person's upload goes through) |
| upload hook: the PDF test in `refusal` | LibraryHook | **RED, 1 failing** |
| new version: Help EDIT not required of a non-owner | LibraryHook | **RED, 1 failing** (`test_the_owner_still_may_and_the_others_still_may_not`) |

Two results are not "red", and what they mean:
- **#2 tenant branch alone is an equivalent mutant.** For a tenant-scope entry `DocumentAccess::canView` (rule 4) also refuses a document whose `sub_institute_id` is not the reader's (its first line), so the tenant filter has TWO layers that say the same thing; remove either and the other still holds, remove both and the matrix goes red (row 4 of the table). Kept on purpose: the contract states rule 2 and rule 4 separately. No input exists on which the two differ, so no test can tell them apart.
- **The SQL narrowing** (`HelpGuideAccess::candidates()`, entry organisation in {master, reader's}) is an optimisation of the list only; `permits()` decides. The guide and file endpoints (`byId`) do not use it, so the file endpoint is covered by `permits()` alone (the "file endpoint without the rules" mutation is red).

## Follow-up 21 Dec: new organisations get Help rights [ran]

Gap: `TenantProvisioner::seedMenuRights` seeds only active menu rows (`status = 1`) plus Master Setup's `ProvisionRights`; the Help row is hidden, so every organisation created after the migration saw no Help.

Done:
- NEW `app/Services/Help/HelpGuideProvisionRights::rows($tenantId, $profiles)` (sibling of `MasterSetup\Access\ProvisionRights`): `$profiles` is role_key => profile id; VIEW for every profile id, ADD/EDIT/DELETE for `$profiles['administrator']` only; rows stamped with the new organisation; `[]` quietly when the row `/platform-services/help-guide` is absent on the host, the tenant is 0, or there is no profile; a profile id given twice gets one row; with no administrator key nobody gets more than view. Found by link, never id.
- `app/Services/Organization/TenantProvisioner.php` (+3 lines in `seedMenuRights`, right after the Master Setup merge). That file had 4 uncommitted lines of another session (the Master Setup merge); I added mine below them and touched nothing else.
- `app/Http/Controllers/Api/signup_api/SchoolSetupController.php` (+3 lines in `seedDefaultMenuRights`).

Which other places were checked [source]:
| place | creates a new organisation's first rights? | action |
|---|---|---|
| `TenantProvisioner::seedMenuRights` (used by `POST /api/platform/organizations` and `GroupDemoSeedCommand`) | yes | line added |
| `SchoolSetupController::seedDefaultMenuRights` (`POST /school-setup`, `api.token` + `platform.owner`, legacy: its own comment says no caller in g2gv0; creates Admin, Employee, HR) | yes | line added (its answer has only 3 profiles, so only those get Help) |
| `ModuleEnablementController::save` | no: rewrites the Administrator's rights per MODULE, but `moduleMenus()` reads only `status = 1` rows, so the hidden Help row is never deleted or re-granted by a Modules save | nothing needed |
| `OrganizationSetupController::ensureRoles` -> `StandardRoles::ensureFor` | no: creates missing roles in an EXISTING organisation, "no permissions were granted" (its own answer) | not changed; a role created this way has no Help view until an administrator grants it in Roles and Permissions (the same gap as Document Library) |
| `RoleSettingsController` | no: reads rights counts and updates a profile's scope; creates no profile and no right | nothing |
| `tblmenumasterG2gController` (Roles and Permissions: new role, save matrix) | not a new organisation; a new role gets no Help view until granted; the matrix save keeps `/platform-services/%` rows (RoleRightsService::editableMenuIds) | not changed |

Tests: `tests/Feature/Help/HelpGuideProvisionRightsTest` (6 tests, 77 assertions): the rows; no rows for a host without the row / no tenant / no profile; a provisioned organisation of nine roles holds view in every role and add/edit/delete only as administrator (checked with the real `MenuRight::can`); everything else `seedMenuRights` writes is identical to before, with and without the Help row (the default menu rows are the same, Master Setup is still one administrator-only row, the only addition is the nine Help rows); a host without the Help row seeds exactly as before; the older signup endpoint seeds the same for its three roles.
Mutation: removing the TenantProvisioner line (RED 2), removing the SchoolSetupController line (RED 1), giving everybody edit/delete (RED 4), giving view to the administrator only (RED 4); all restored.
Existing provisioning tests, before: `TenantProvisionerAcademicTermTest`, `MasterSetup/ProvisionRightsTest`, `LoginResponseCharacterizationTest` OK (14 tests, 780 assertions); after, with the new test file: OK (20 tests, 857 assertions).
Not done by me: the organisations that already exist on db3 or dev are covered by the migration only if they existed when it ran; a profile created in an existing organisation after that has no Help view (same as Document Library). `up()` of the migration is repeatable (it adds view for profiles that have no row and never changes an existing row), but `artisan migrate` will not run it a second time on a host that recorded it.

## Follow-up 21 Dec: a new version no longer retitles a guide [ran]

Problem (found by the lead on dev): `DocumentLibraryController::writeNewVersion` resets `title` to the file name without its extension (and `title_source` to `filename`) on every new version, so replacing a platform guide with `final_v2.pdf` retitled it for every organisation.

Done:
- NEW `HelpGuidePlacement::keepsTitle(int $documentId): bool` = the document has a live entry (`isGuide`: false on a host with no Help tables, false when the placement was taken off).
- `writeNewVersion` (shared by `uploadVersion` and `restoreVersion`): the two keys `title` and `title_source` of the `update([...])` now come from `...(HelpGuidePlacement::keepsTitle((int) $row->id) ? [] : [ 'title' => ..., 'title_source' => 'filename' ])`. `original_file_name`, the stored file, the version number, the history row (with the real file name) and the audit row are written exactly as before. `git diff -w` of the whole controller (all my edits): +47 -1.
- Same for a Help EDIT author who does not own the guide, and for the restore path (restoring version 2 of a guide puts version 2's file name in `original_file_name` and its history row, and leaves the title).

Tests (`tests/Feature/Help/HelpGuideVersionTitleTest`, 7 tests; with the 15 hook tests 22 tests, 161 assertions, OK): a guide keeps title AND title_source on a differently named version and the new name is stored in the document and the history row; a platform guide stays "Start here" for organisation B after `final_v2.pdf`; a Help editor who is not the owner cannot retitle either; a normal document still gets the new name (title_source back to `filename`); a document whose placement was taken off is normal again; a host with no Help tables retitles as before; restore of an older version: the guide keeps its title, a normal document gets the restored file's name in its title exactly as before.
Mutation: `keepsTitle` always false (RED 4), always true (RED 4), the controller no longer asking it (RED 4); restored.
Document Library regression (SalesKitApiTest, SalesKitFoldersTest, SalesKitShareApiTest, FieldDocumentFolderTest, MenuRightsEnforcementRulesTest): BEFORE this change OK (139 tests, 1933 assertions); AFTER OK (139 tests, 1933 assertions). Not run again after this change: the other Help test files (they were green at the end of the earlier step; this change touches only the version-title lines, and the hook tests, 15, were re-run with it: OK).

## Open problems

None that block. Decisions the lead may want: finding 6 (a guide's new version must be a PDF), 10 (a guide drops out of the list for the seconds the pipeline job runs), 11 (platform-guide authors see only their own organisation's feedback). Not done by me, by design: nothing was applied to dev or db3 (migrations, `help:seed-guides`), no browser run.
