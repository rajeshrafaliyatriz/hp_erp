# Field Settings: the contract (Phase 2, 15 Dec 2026)

What the three build tracks agree on before any screen. Where this file and the approved plan disagree, this file wins; it is changed only with a written reason in `00-PROGRESS.md`. Evidence behind each line is in `PLAN-APPROVED-2026-12-15.md` (Parts 3, 4) and `_evidence/dev-measure/SUMMARY.md`.

## 1. Scope rules (the truth table is `_evidence/vectors/scope-vectors.json`; the PHP resolver runs it; the client NEVER re-implements scope, it renders what the server resolved; validation vectors, `_evidence/vectors/validation-vectors.json`, run in PHP and in TypeScript)

- **R1** One definition has one owner and one scope. `org`: owner is `sub_institute_id`. `group`: owner is the parent organisation (`school_setup.parent_sub_institute_id` of a branch points at it). `platform`: owner NULL (the table's foreign key to `school_setup` forbids 0). Legacy `common_to_all = 1` keeps meaning "on for everyone" and is read-only to every organisation (other readers rely on it: `ReportModuleRegistry`, `userReportController`, `lms_teacherResourceController`); a new field never sets it.
- **R2** `visible(org)` = active definitions of the entity where: scope `org` and owner = org; or scope `group` and owner ∈ {org, parent(org)}; or scope `platform` and `g2g_field_org_state(org, field).enabled = 1` (off by default; the origin organisation gets an "on" row at promotion); or legacy `common_to_all`. **Clash:** if the organisation has its own `org` field with the same key on the entity, any `group`, `platform` or legacy field with that key is not visible to it. Hidden and removed definitions are never visible. Order: `sort_order`, then id.
- **R3** An answer is written only if its field is in `visible(record's organisation)` and the record is proven to belong to that organisation. Identity is the field's **id**, never its key.
- **R4** Who may change a definition: `org` -> the request's organisation equals the owner; `group` -> the request's organisation is the owner (the parent's own context, never a delegate account inside a branch); `platform` -> a platform owner (`RequirePlatformOwner::isOwner`); legacy `common_to_all` -> nobody. All also need the Field Settings right.
- **R5** The organisation of a request is the token owner's. A header or `sub_institute_id` input is ignored on these routes, an account with no organisation sees nothing, and deleted or delegate rows are never records.

## 2. Entity registry (new, `config/fields.php`, served by the catalogue API)

One entry per entity, declared once by a developer. Fields: `key` (the existing 15 keep their table name), `label`, `module`, `sub_module` (names from the menu tree), `table`, `id_column`, `org_column` (`sub_institute_id`), `deleted_column` (nullable), `policy` (a `RecordPolicy`, below), `surfaces` (`create`, `edit`, `detail`, `list`; `import` / `export` only where such a screen exists), `sections` (where a custom field may land; for the employee: the six steps of the Add wizard and the sections of Edit), `guard` (the host routes: method, URI pattern, `id_from` for a create's response, e.g. `data.id`), `built_in_fields` (label, section: only what the editor needs to show neighbours). A test fails for any entry with no policy, no organisation column, an absent table or no surface, and the generated census must list every registered entity. Today's two lists (`config('platform_services.custom_field_tables')` and the `match` in `CustomFieldValueController`) are read as the seed for the existing 15 until the new registry replaces them.

## 3. RecordPolicy (one per entity)

`recordOrg(table, id): ?int` (null when the record is missing, deleted or a delegate); `canView(actor, org, id): bool`; `canEdit(actor, org, id): bool`. `actor` = user id, role key (`RoleKey`, never the raw name), profile id, `isPlatformOwner`, `isDelegate`. Stock adapters: `RoleSetPolicy` (employee: view = administrator, hr_manager, hr_executive or the person themself; edit = administrator, hr_manager, hr_executive, mirroring `profile:admin,hr`), `MenuRightPolicy(accessLink)` (the CRM records), a leave policy (read `ResolvesLeaveAuthority`). The generic value routes authorise with the policy AND the field's own view / edit roles (`g2g_field_meta`); never with Platform Services rights.

## 4. The guard (one middleware instead of about 35 edits)

New file, registered once with `pushMiddlewareToGroup('api', ...)` in a service provider. For a request whose method and URI match a registry `guard` entry and whose body holds `custom_fields` (`{ "<field id>": "<value>" }`): it resolves the token itself (steps aside for anonymous requests), **removes `custom_fields` from the request** so no host can try to insert it, validates the answers with the resolver and the validators (type, options, number bounds, presets, **required per surface**), and returns `422 { status: 0, message, errors: { "custom_fields.<id>": [message] } }` before the host runs, with nothing written. After a 2xx it saves the answers using the record id the entry names (`id_from` on the response, or the route's `{id}`) and adds `custom_fields: { saved, ignored, invalid }` to the response JSON; a failure to save after the host succeeded becomes `custom_fields: { error }` with a retry through the generic route, never a silent loss. Imports and public forms are NOT-APPLICABLE.

## 5. API (new, `routes/fields.php`, prefix `/api/platform/field-settings`, same middleware stack as `/api/platform`, so `platformRequest('/field-settings/...')` works)

| Route | Purpose | Gate |
|---|---|---|
| `GET /catalogue` | modules, records, screens (from the registry and the menu tree), `can_manage`, `can_offer` | Field Settings view |
| `GET /forms/{entity}` | the editor's view: sections, built-in neighbours, this organisation's custom fields (hidden ones flagged), the offered platform fields | Field Settings view |
| `POST /fields`, `PUT /fields/{id}` | create, edit (label, help, required, choices, roles, sensitive, section; never key, type or scope) | Field Settings add / edit |
| `POST /fields/{id}/hide`, `/show`, `/move` (`up` / `down`) | hide, show again, reorder | edit |
| `POST /fields/{id}/offer` | promote an organisation's field to the platform (preview first with `?dry=1`) | platform owner |
| `POST /fields/{id}/org-state` | an organisation switches an offered field on or off | edit |
| `GET /fields/{id}/impact` | the number of saved answers a hide keeps | view |
| `GET /resolve/{entity}/{surface}?record=` | the effective fields (with the record's answers when asked) for a form, a table or a filter | the entity's `RecordPolicy` |
| `GET /values/{entity}?ids=1,2,3`, `GET /values/{entity}/{id}`, `POST /values/{entity}/{id}` | batch read for a list, one record, save (generic route) | the entity's `RecordPolicy` and the field's roles |

The old `/api/platform/fields*` routes keep working for the 16 screens until `lib/platform/fields.ts` and `lib/platform/custom-field-values.ts` are pointed at the new ones; their known defects (FS-027 reorder wipe, FS-020 reply, FS-005 options, FS-021 deleted record) are fixed in the shared services both use. A save reply is `{ saved, ignored, invalid, warnings }` and an HTTP 200 only if at least one answer was kept or nothing was sent; if every answer was refused it is a 422.

## 6. Migrations (additive; guarded by `information_schema`, never `Schema::hasColumn()`; raw DDL for MariaDB, Blueprint for sqlite; `down()` removes only what `up()` made; new tables `ROW_FORMAT=DYNAMIC`; strings at most 191; no JSON; no foreign keys on new tables; one file per change; each to dev first and to db3 when its tests pass, rehearsed on a `zz_probe_` clone)

1. `2027_01_16_090000_add_scope_and_help_to_tblcustom_fields`: `scope varchar(12) NOT NULL DEFAULT 'org'`, `help_text varchar(255) NULL`, `live_key varchar(191) NULL` with a UNIQUE index (NULL when the field is hidden or removed; several NULLs are allowed, so the 3 existing rows are fine before the backfill command fills them).
2. `2027_01_16_091000_create_g2g_field_meta`: `field_id` (primary key), `view_roles` text, `edit_roles` text (role keys, comma separated), `sensitive` tinyint(1) NOT NULL DEFAULT 0, `section_key` varchar(64), `origin_sub_institute_id` bigint unsigned NULL, timestamps.
3. `2027_01_16_092000_create_g2g_field_org_state`: `id`, `field_id`, `sub_institute_id` NOT NULL, `enabled` tinyint(1) NOT NULL DEFAULT 1, `updated_by`, timestamps; UNIQUE (`sub_institute_id`, `field_id`).
4. `2027_01_16_093000_add_active_flag_to_tblfields_data`: `is_active tinyint(1) NOT NULL DEFAULT 1` (a removed choice is hidden, never deleted; options have no tenant and no order column: order is by id).
5. `2027_01_16_094000_add_field_settings_menu_row` (data, its own file): the hidden leaf `/platform-services/fields-configuration` granted to Administrators with view / add / edit / delete, never overwriting an existing grant; menu ids differ per host, so it is found by `access_link`. The same row is the "alternative" next to a module row in the new routes' `platformright` string, the way Communication's is.
6. A command `fields:backfill-live-key` (dry run by default) fills `live_key` for active rows.

Every read tolerates a new column being absent (code can reach db3 before its migration).

## 7. Tracks and files (disjoint)

- **A, domain** (agent): `app/Domain/Fields/**` pure and DB-light (resolver, validators and presets, RecordPolicy adapters, the guard's validate-and-save logic), `tests/Unit/Fields/**`, and `lib/fields/resolve.ts` + `lib/fields/validate.ts` + their node tests running the same vectors. No DB, no shared file.
- **B, integration** (me): migrations, `config/fields.php`, `routes/fields.php`, the controllers and the service provider, the backfill command, the switch of the legacy readers to R2, tests of the routes, db3 rehearsals.
- **C, front end** (agent, after A's types are frozen): `lib/fields/**` (client, hook), `components/domain/fields/**` (input, section, editor, panel), the rewritten Field settings page body. Shared edits last, by me, as patches: `packages/platform-services-core/src/registry.ts`, the launcher, `custom-fields-section.tsx` (becomes a re-export), the Add Employee wizard, the Directory.

## 9. Wire shapes (JSON; every success is the platform envelope `{ success: true, message, data }`; a refusal is `{ success: false, message, errors? }`)

- `GET /catalogue` -> `data: { organisation: { id, name, branch_count }, can_manage, can_offer, modules: [ { key, label, entities: [ { key, label, surfaces: [ { key: "create"|"edit"|"detail"|"list", label: "Add employee" } ], sections: [ { key, label } ] } ] } ] }`.
- `GET /forms/{entity}?surface=create` -> `data: { entity: { key, label }, surface, organisation: { id, name }, sections: [ { key, label, built_in: [ { label } ], fields: [ FieldRow ] } ], offered: [ FieldRow ], hidden: [ FieldRow ] }`. `FieldRow = { id, key, label, type, required, help_text, section, state: "active"|"hidden", scope: "org"|"group"|"platform", owner: "this"|"group"|"platform", sensitive, view_roles: string[], edit_roles: string[], options: [ { value, label, active } ], number_min, number_max, preset, org_on (offered rows only), answers: number, can_edit }`.
- `POST /fields` body `{ entity, label, type, required?, help_text?, section?, scope?: "org"|"group", options?: [ { value?, label } ], number_min?, number_max?, preset?, sensitive?, view_roles?, edit_roles? }` -> 201 `data: { id }`. `PUT /fields/{id}` takes the same editable subset (never entity, key, type, scope). `POST /fields/{id}/hide|show` and `/move` (`{ direction: "up"|"down" }`) -> `data: { id }`. `POST /fields/{id}/offer?dry=1` -> `data: { organisations: n, key_clashes: [ { organisation } ] }`; without `dry` -> `data: { id }`. `POST /fields/{id}/org-state` `{ enabled }` -> `data: { id, enabled }`. `GET /fields/{id}/impact` -> `data: { answers: n }`.
- `GET /resolve/{entity}/{surface}?record=ID` -> `data: { entity, surface, fields: [ { id, key, label, type, required, editable, masked, help_text, section, options: [ { value, label } ], number_min, number_max, preset, reason, value: string|null } ] }` (`value` only when `record` is given).
- `GET /values/{entity}?ids=1,2,3` -> `data: { fields: [ { id, key, label, type } ], values: { "<record id>": { "<field id>": string|null } } }`. `POST /values/{entity}/{id}` body `{ values: { "<field id>": string|null } }` -> `data: { saved, ignored: number[], invalid: { "<field id>": message }, warnings: string[] }`.
- On a host route the answers travel as `custom_fields: { "<field id>": value }` in the request body (section 4); the 422 carries `errors: { "custom_fields.<id>": [ message ] }`; after a 2xx the host's reply gains `custom_fields: { saved, ignored, invalid } | { error }`.
- A stored `pickmany` answer is `|a|b|` (the API sends and accepts the same string; the client splits it); a stored `yesno` is `yes` or `no`.

## 8. Audit

Definition and value changes are written through `Audit::event(type)->tenant()->actor()->subject()->change(before, after)->with()->idempotency()->write()` once the entries in `REQUEST-TO-AUDIT-LOG-SESSION.md` exist; sensitive answers use the masked / changed-only class. Until then nothing is invented: the write is skipped and logged as "audit entry pending" in `00-PROGRESS.md`.
