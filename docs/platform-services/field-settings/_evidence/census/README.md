# E2 census: the denominator of every "all modules" claim

Built 15 Dec 2026 (final run 14:29 local) for the Field Settings work. It answers one question with numbers: for every module and sub-module, which screens have a form, a list table, a filter, a search, an import, an export, a detail view, and which record table and organisation column stand behind each record. Everything here is **generated**; re-run it instead of editing a file by hand.

Snapshot of the run these numbers come from: hp_erp `98d5e803` on `Milan-2`, g2gv0 `2e1c6407` on `milan1` (working copies, so other sessions' uncommitted files are counted: see blind spot 5), dev database `hp_erp` on the app's default connection `mysql` (never `live`, never `db3`). The front end, the back end and the dev menu move while other sessions work: during this very job the menu went from 293 to 294 rows, and the entity count read 212, 211 and 212 on three runs a few minutes apart. Expect a re-run to differ by one or two; quote a count together with its date.

## Re-run

Needs Python 3.13, Node 22, the PHP 8.2 that runs the app (`C:/xampp/php/php.exe`) and the dev `.env`. From the repo root:

```
python -I Docs/platform-services/field-settings/_evidence/census/run_all.py        # all six steps, about 45 seconds
```

or one step at a time, in this order (each reads what the earlier ones wrote, all in this folder):

| # | Command | Reads | Writes | Needs the database |
|---|---|---|---|---|
| 1 | `python -I .../census_routes.py` | `php artisan route:list --json` on in-memory SQLite (`DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync LOG_CHANNEL=stderr APP_ENV=testing`) | `routes-write.csv`, `routes-summary.csv`, `routes-io.csv` | no |
| 2 | `node .../census_ui.mjs [--g2g C:/path/to/g2gv0]` | g2gv0 `components/domain`, `app`, `hooks`, `services`, `lib`; read-only git for file states | `ui-forms-tables.csv`, `ui-summary.csv`, `ui-scope.csv`, `ui-screens.csv`, `ui-screens-files.csv`, `ui-api-calls.csv` | no |
| 3 | `php .../menu_tree.php` | dev `tblmenumaster_g2g`, SELECT and SHOW only | `menu-tree.csv`, `menu-summary.csv` | yes (dev) |
| 4 | `python -I .../census_resolve.py` | the PHP controllers, models and services | `controller-tables.csv` | no |
| 5 | `php .../census_tables.php` | dev `information_schema`, SELECT only | `table-columns.csv` | yes (dev) |
| 6 | `python -I .../census_entities.py` | everything above, `entity-overrides.csv`, `config/platform_services.php` | `entities.csv`, `routes-coverage.csv`, `CHECKLIST.md`, `CHECKLIST-legacy.md` | no |

Steps 3 and 5 refuse to run unless the default connection is `mysql`, send every statement through a guard that throws on anything but SELECT / SHOW / DESCRIBE / EXPLAIN, and print the statement kinds they issued (last run: `SHOW, SELECT` and `SELECT`, "all reads"). No server is started, no migration, no PHPUnit, nothing is sent, nothing is written outside this folder.

## What every file is

| File | One row per | Key columns |
|---|---|---|
| `routes-write.csv` | write route (POST, PUT, PATCH, DELETE) | method, uri, controller_action, middleware (names only), module, submodule, controller_group, five 0/1 gate columns |
| `routes-summary.csv` | module | write_routes, with_token_mw (token_required + session_or_token), platformright, menuright, profile, other_gate, any_rights_gate, no_guard_mw |
| `routes-io.csv` | route of any method whose URI or action names import, export, download, csv, xlsx or template | method, uri, matched word |
| `routes-coverage.csv` | module | `/api` write routes the new front end calls, and those nobody calls |
| `ui-forms-tables.csv` | `.tsx` file | module_folder, file, kinds, lines, then 0/1 per kind, `custom_field_table`, `custom_field_allow_new`, `inputs`, `git_state` |
| `ui-summary.csv` | module folder | counts per kind, `not_committed` (files other sessions have not committed) |
| `ui-scope.csv` | folder | how many `.tsx` exist and whether this census scanned them (the size of blind spot 4) |
| `ui-screens.csv` | screen: a `hooks/content-map-*.ts` entry (menu access_link to component) or an `app/**/page.tsx` | access_link, root_file, union of the kinds in its import closure |
| `ui-screens-files.csv` | screen and file | the files that make up each screen, with the hop distance |
| `ui-api-calls.csv` | UI file and `apiClient` call | verb, normalised path (`api/...`, parameters as `{}`), how the file reaches the call |
| `menu-tree.csv` | `tblmenumaster_g2g` row | id, parent_id, level, menu_name, access_link, status, root_module, path, listing, depth, is_leaf, ancestors_active; **the 201 active rows come first, the hidden rows after them** |
| `menu-summary.csv` | root module | rows, active, hidden, leaves, visible_leaves |
| `controller-tables.csv` | controller with a write route | route counts by kind, the likely record table and how it was found |
| `table-columns.csv` | candidate record table | exists on dev, id / sub_institute_id / deleted_at, other organisation-like columns, approximate rows |
| `entity-overrides.csv` | correction | entity_key, field, value, reason (a correction is data, not a code edit) |
| `entities.csv` | candidate entity | the columns the brief asks for, plus `confidence`, `surface`, `doubts`, `confidence_notes`, `other_writers`, evidence columns |
| `CHECKLIST.md` | entity, then seven surface lines | form, table, filter, search, import, export, report, each with "seen today" and a status column holding `not started` |
| `CHECKLIST-legacy.md` | the same for entities whose routes are not under `/api` (the old Blade application) | |

`entities.csv` columns, in the brief's order: entity_key, label, module, sub_module (the menu path, or `no menu row`), record_table, id_column, organisation_column (verified on dev, with `(NULL allowed)` when the column is nullable), create_screen, edit_screen, detail_screen, list_screen, has_import, has_export, custom_fields_today, write_routes_create, write_routes_update, status (`not started`), confidence (`known (allowlisted)` for the 15 tables in `config/platform_services.php` lines 643-676, `candidate (to confirm)` for everything else).

## Method

**Routes.** `route:list --json` prints middleware as class names; they are mapped back to the aliases in `bootstrap/app.php:136-184` and the parameters dropped. `module` is the URI segment after `api/`; a route not under `api/` gets `web:<first segment>`. Token middleware: `api.token`, `AiAuth`, `IntelligenceIdentity` need a token; `auth` accepts a session or a token. `platformright`, `menuright` and `profile` read the bearer token themselves (RequirePlatformRight.php:84-91, RequireMenuRight.php:71-78, RequireProfile.php:87-110), so a route that has only one of them is still authenticated; `no_guard_mw` counts routes with none of the token or rights middleware.

**Screens.** Per file: `form` = `<form` or the `FormLayout` scaffold (it renders a form); `modal-form` = an input control inside a Dialog, Sheet, Drawer, RecordDrawer or `role="dialog"` element (found by matching the opening tag to its closing tag, not by both appearing in the file); `table` = DataTable, DataList, ListPage, Table parts or `<table`; `detail` = file name with detail or profile, or a path with `[id]`; `import` and `export` = a name containing import or export (not the language keyword), a spreadsheet-only `accept=`, or a CSV helper; `filter` and `search` = the named controls; `custom-fields` = imports `custom-fields-section`. Comments are removed first.

**Menu to screen to files.** `hooks/content-map-*.ts` is the table the shell uses to turn a menu `access_link` into a component (127 entries, all resolved); `app/**/page.tsx` adds 163 URLs. For each, the import closure of the root file is walked (4 hops, a barrel `index.ts` is passed through, same module folder, 80 files at most).

**Route to screen.** The front end calls the API through `apiClient.<verb>('<path>')` (base `/api`), mostly inside a `services/**` function. Every call is read (1,656 call sites), constants such as `const BASE = '/competency/approvals'` are resolved, and a UI file is linked to a call when it calls the function, imports it by name, reaches it as a member or destructures it.

**Table.** `census_resolve.py` reads each controller (and its parent, its `use`d Domain / Services / Support classes and fully-qualified references, one level), finds the tables it inserts into or updates in create-like and update-like methods, scores them (a table written by both a create and an update method, and a table whose name shares words with the controller, score higher; log, audit, history and event tables are demoted) and names the best one. `census_tables.php` then checks every candidate table on dev.

**Entity.** A table whose controllers have at least one create-like and one update-like write route (or a controller with both and no resolved table, keyed `ctrl:<Controller>`), plus the 15 allowlisted tables whatever the routes say. Screens, menu path, import, export and custom fields come from the links above. For the 15 known entities `entity-overrides.csv` names the URI prefix of their own controller, so a table that other controllers also write (the employee record is written by an LMS user import, a sign-up form and a document controller) is placed by its own screens; the other writers are listed in `other_writers`. "Custom fields today" is exact: the files that pass `recordTable="<table>"` to the shared section, and `allowNew` is the only thing that lets that section show on an unsaved record.

**Doubt.** `doubts` counts reasons a candidate row may be wrong (no table, table not on dev, table named by a Laravel default, found only inside a service class, more than two controllers write it, no front-end caller). `confidence_notes` says which.

## Counts at the final run (15 Dec 2026, 14:29)

| What | Count |
|---|---|
| Routes (all) / write routes / write routes under `/api` / other write routes | 3,003 / 1,486 / 1,135 / 351 |
| Module keys in `routes-summary.csv` | 178 |
| Write routes with a token or session middleware / `platformright` / `menuright` / `profile` / any rights gate / no guard middleware | 694 / 221 / 19 / 315 / 833 / 275 |
| Import or export routes (any method) | 114 |
| `/api` write routes the new front end calls / does not call | 651 / 484 |
| `.tsx` files scanned (components/domain 887, app 227; 1 test skipped) / module folders | 1,114 / 57 |
| Form files: `<form` or `FormLayout` / modal-form / either | 64 / 137 / 178 |
| Table files / detail / import / export / filter / search / custom-fields | 163 / 73 / 34 / 76 / 129 / 139 / 16 |
| Files with inputs but no form or dialog form (see blind spot 1) | 299 |
| Screens: content-map entries / app pages | 127 / 163 |
| Menu rows (active / hidden) / roots / leaves / visible leaves / orphan rows | 294 (201 / 93) / 11 / 243 / 123 / 6 |
| Visible leaf rows whose access_link has a screen | 121 of 123 |
| Candidate record tables checked on dev / exist / have `sub_institute_id` | 349 / 333 / 293 |
| The 15 allowlisted tables | all exist; all have `id`, `sub_institute_id`, `deleted_at`; `crm_leads`, `hrms_emp_leaves`, `tbluser` allow NULL in `sub_institute_id` |
| Entities | 212: 141 under `/api` (15 known, 126 candidates, 3 with no table resolved; 138 distinct record tables) and 71 legacy |
| `/api` entities with a menu row / import / export | 105 of 141 / 33 / 51 |
| Entities with custom fields today / of which on a create screen | 15 / 1 (`crm_contacts`) |

## Blind spots

1. **Per file, not per form.** A form body that lives in a different file from the dialog or page that mounts it shows only as `inputs` (299 files, many of them filter bars and pickers).
2. **Tables** are DataTable, Table parts and `<table`. A wrapper named `*Table` or a grid built from divs is missed (`role="table"` appears in one file).
3. **Kinds are text heuristics.** `import` and `export` mean a mention in a name; `filter`, `search` and `detail` are name rules. Known false-positive shapes are filtered (a document picker listing `.xls`, a field labelled "Import batch"); others may remain.
4. **Scope.** Only `.tsx` under `components/domain` and `app`. 196 other `.tsx` files (`components/ui` 46, `shared` 41, `shell` 35, `settings` 27, `ai-stack` 22, `auth` 10, and a few more; `lib` 1) are not scanned for kinds (`ui-scope.csv`; `components/settings` is still read for API calls); `.ts` helpers are only walked through.
5. **Moving target.** 48 scanned files are not committed (untracked or modified), including a whole new `components/domain/process/` folder another session is building; they are counted and marked in `git_state`. Leave them out by filtering that column.
6. **API calls.** Only `apiClient` calls with a literal or constant path are linked. `platformRequest`, `aiRequest`, a plain `fetch(` and computed URLs are invisible, which is why `ai` (0 of 43) and `platform` (2 of 43) look unreached; a service function named `create` or `list` counts only as `service.create(`. 484 of 1,135 `/api` write routes have no caller found: that is "not found", not "unused".
7. **Routes.** `route:list --json` gives a source file only for closures (6 of 3,003), so the 351 non-`/api` write routes are grouped by first URI segment (`web:lms` 152, `web:user` 36, `web:hrms` 14 ...). Middleware is shown by name; the other gates (`hrit.role`, `subject`, `anyaccess`, `capgate`, `platform.owner`, `group.admin`, `task.permission`) were not read for how they authenticate.
8. **Entity discovery** needs both a create-like and an update-like route. 64 controllers that only create (or only update) are not candidates; a record created and edited through different tables, or by a service the resolver does not reach, is missed or split. Every candidate is a guess to confirm; the hand corrections are the 24 rows of `entity-overrides.csv`.
9. **One database.** Dev only. Whether db3 or live differ in these tables (the plan's FS-019) is not measured here. `approx_rows` is an InnoDB estimate, not a count.
10. **Menu.** The dev rows are what the dev shell reads; ids differ per host. Six rows point at a parent that does not exist (listed as orphans); `level` is printed as stored, `depth` is computed.
11. **Legacy Blade routes** are listed as entities (record table and write routes) but their screens are not scanned: `CHECKLIST-legacy.md` carries no "seen today" evidence for them, and five of their tables are not on dev (`counselling_*`, `lb_master`, `tblprofilewise_menu`).
12. **Report surface** is only "the table name appears in a file under `app/Domain/Reports`".

## Using the checklist

The main session changes only the **Status** column (and `status` in `entities.csv`) as work lands. Change `entity-overrides.csv` (not the generated files) to correct an entity, then re-run step 6. `known` entities are exact; for the rest, `confidence_notes` says why a row may be wrong.
