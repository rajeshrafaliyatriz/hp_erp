<!-- verbatim final report of a read-only sub-agent, saved 2026-12-21 by the Master Setup session; agent-read until re-checked -->

Master Setup fits the existing pattern with no new infrastructure. The launcher and the down-arrow strip both read one TypeScript registry, and rights come from one hidden menu row per item. Findings below, by question.

## 1. Nine-grid launcher

- **What renders it.** The `Grid3x3` button is in `components/shell/gtg-header.tsx:93`, and the same button is in `gtg-header-base.tsx` for `GtgPageShell`. It opens `components/shell/gtg-platform-services-launcher.tsx`, which is laid out by `platform-launcher-panel.tsx`. Both shells (`gtg-app-shell.tsx:1318`, `gtg-page-shell.tsx:227`) mount it. [verified in source]
- **Static config, not DB rows.** Entries are TypeScript records in `g2gv0/packages/platform-services-core/src/registry.ts` (`PLATFORM_SERVICES`, lines 64-363). `sections.ts:50-59` turns them into two columns: `services` and "Setup and configuration". DB menu rows only decide who may see an entry and what the API allows. [verified in source]
- **Entries today.** Services column: rbac, workflow, scheduler, integration, communication, ai-stack, audit, document-library. Setup column: onboarding, add-process, fields-configuration, decentralized-knowledge-graph, mobile-app-rights, platform-administration, whats-coming. event-bus is `listed:false`, and integration has no visibility case in the launcher, so it is hidden. [verified in source: registry.ts, launcher:112-144]
- **Entry shape** (`types.ts:63-111`): `id` ('platform.master-setup'), `slug`, `name`, `section`, `icon` (a lucide name string), `purpose`, `whyCentral`, `todayInG2g`, `toBuild[]`, `status`, `destination` (`{kind:'own-route', href:'/platform-services/master-setup'}`), `decentralizedModules` and `phase`. [verified in source]
- **Frontend registration points.**
  1. Append the record to `registry.ts`. Set `decentralizedModules: DECENTRALIZED_MODULES` to get the down-arrow slice for free.
  2. Add the slug to the `PLATFORM_ICONS` map in `lib/platform/icons.tsx:40-57`. Without it the strip chip and the page header render no icon.
  3. Add a case to `isServiceVisible()` in the launcher (lines 112-144). **Trap:** the default is `return false`, so a new slug is invisible until you add it. Copy the `fields-configuration` case (`access.anyModule`), or add a flag like `processBuilder` (`hooks/use-platform-services-access.ts`, `services/platform/access.ts`). [verified in source]
  4. Create `app/platform-services/master-setup/page.tsx`. A static route beats `[service]/page.tsx`, so no edit is needed there. The console index and What's Coming are derived from the registry. [verified in source]
- **Panel height.** Both columns hold exactly seven visible rows for an administrator, which `lib/ui-regression/platform-launcher-panel.test.tsx:134` asserts as `[7,7]` on fabricated arrays. An eighth row makes the panel taller than the AI list. Decide this deliberately, or update the test. [verified in source]
- **Backend.**
  - `config/platform_services.php` needs nothing for launcher visibility.
  - **API routes:**
    - **Own provider file.** The Field Settings precedent is `routes/fields.php`, registered by `FieldsServiceProvider`, which leaves the shared route files alone.
    - **Edit `routes/platform.php`.** It is shared; per the field-settings progress doc (`00-PROGRESS.md` §0) other sessions own it, so it is edited last, as a small patch.
  - **Menu row:** a hidden leaf migration (section 3). [verified in source]

## 2. Down-arrow dropdown ("decentralised")

- **The component.** The `ChevronDown` in `gtg-header.tsx:66` (labelled "Toggle platform services") opens `components/shell/platform-services-subheader.tsx`. It is a full-width strip, not a dropdown menu. [verified in source]
- **How items are built.** `OWN_ROUTE_SERVICES` (`platform-shell.tsx:63`) is every registry entry with `destination.kind === 'own-route'`. The strip keeps those with `decentralizedModules` set (subheader:85), and filters to the current module (subheader:133). Each link is `${destination.href}?module=${moduleKey}`. The module comes from `useCurrentPlatformModule() ?? useActiveModule().platformKey`. Chip order is registry order. [verified in source]
- **What appears there.** Chips come from `decentralizedModules` only: Workflows, Schedules, Integrations, Communication, AI Stack, Process builder, Field settings and Knowledge Graph.
  - **Audit Log is not in the strip.** `platform.audit` has no `decentralizedModules`, so your premise is wrong on that one. [verified in source]
  - **The strip is not rights-filtered.** The subheader never calls `usePlatformServicesAccess`, so the chips show for everyone. Rights are enforced on the API and on the destination page. [verified in source: absence of the hook]
  - **AI Stack is special-cased.** It goes to `/module/{id}/ai-stack` (subheader:164).
- **Pattern for a module's own slice.**
  1. Registry `decentralizedModules`.
  2. The page reads `?module=` through `isDecentralizedModule()` and renders inside `ServiceShell`, which sets the eyebrow and the "back to module" link (`MODULE_LANDING_HREF`).
  3. A pure tab-rules file keyed by module. The precedents are `lib/platform/fields-tabs.ts` and `workflow-tabs.ts`, with `useUrlTab`, `PageTabs` and `TabPanel`.
  4. One API serves the central and module views. The FieldsEditor and Communication console are the precedents. [verified in source]
- **Shared host components.** `ServiceShell` (`app/platform-services/_components`), `PlatformShell`, `components/domain/fields/editor/*`, `components/domain/automation/panel/*`, and `ManageFieldsLink`, which deep-links from a form with `?entity=&surface=`.
  - **Panel embedded in module screens:** per the git log subject, commit `2aeb7e3c` embeds the workflow panel inside the LMS, HR, Capability and Performance screens.
  - **Hosting Master Setup inside a module screen:** the same panel-embed route would also work. [inferred]
- **Seven-module list copies.** The list is duplicated in `registry.ts`, `access-links.ts`, `module-scope.ts`, `use-platform-services-access.ts` and `services/platform/access.ts`. On the backend it is in `RequirePlatformRight.php:74`, `FieldRights::MODULES` and `tblmenumasterG2gController.php:460`. A new module touches all of them. [verified in source]

## 3. Rights

- **Menu rows.** Each item is a hidden `tblmenumaster_g2g` leaf (`status=0`, `parent_id=1`, `level=2`, `sub_institute_id=NULL`). The six non-CRM per-module rows (Platform Services rows) are `/platform-services/workflow?module=X` (renamed "Platform Services" by migration `2026_09_29_170000`); the CRM row was added by `2026_11_23_080000`. [verified in source]
- **Copy this migration.** Use `2027_01_16_094000_add_field_settings_menu_row.php` (`communication` and `my_workflows` are the same shape). It does the following:
  - It finds the row by `access_link`, never by numeric id, because ids differ per host.
  - It grants view/add/edit/delete to Administrator profiles only, resolved with `RoleKey::fromProfile`.
  - It never overwrites an existing grant, and its `down()` is safe.
  - It uses `information_schema` instead of `Schema::hasTable`, because that throws on live's MariaDB 10.1. [verified in source]
- **Middleware.** `platformright:<template>,<verb>` resolves the row through `MenuRight::idForAccessLink()` (cached 300 s, no status filter) and then `MenuRight::can()`. Precedence is individual deny, then group deny, then individual allow, then group allow, then default deny. `|` means OR. `{module}` is read from the request's `module` input. [verified in source: RequirePlatformRight.php:101-151, MenuRight.php:43-93]
- **Gate string for Master Setup** (copy `routes/fields.php:31-32`): `platformright:/platform-services/workflow?module={module}|/platform-services/master-setup,<verb>`. **Trap:** a blank or unknown `module` falls back to "any of the seven module rows". That is only a door, so each controller must re-check per record kind (the `FieldRights` / FS-022 pattern). [verified in source]
- **Per-verb rights.** The module rows seed add/edit/delete as 0, which is why every newer item has its own row. Measured 15 Dec: 0 of 14 admin profiles on live held those flags. [verified in source: migration docblock]
- **Role & Permissions screen.** `RoleRightsService::editableMenus` lists any `/platform-services/%` row even at `status=0`, but only if its parent chain is placed in the tree. That is why the root must be id 1. [verified in source: RoleRightsService.php:49-62]
- **Other traps.**
  - **`sub_institute_id` on menu rows.** It is a CSV list in a text column, read with `FIND_IN_SET` (`tblmenumaster_g2gModel::scopeVisibleToTenant`). NULL or '' means global.
  - **Grant rows.** A grant row with a stamped tenant wins over a legacy NULL-stamped one (`MenuRight.php:43-54`).
  - **Shell guard.** `displayScreenAccessG2g` only judges `status=1` `/module/%` rows, so the hidden `/platform-services/*` rows are never blocked by it.
  - **Launcher gating.** The launcher uses `anyModule` for most items. A holder of only the Master Setup row will not see the tile unless you add a flag like `process_builder` (`tblmenumasterG2gController.php:474`).

## 4. Existing config systems and overlap

Everything below is tenant-scoped by `sub_institute_id` unless noted.

| System | Storage | UI | Consumers / notes |
|---|---|---|---|
| Field settings | `tblcustom_fields`, `g2g_field_meta`, `g2g_field_org_state`, `tblfields_data` | `/platform-services/fields-configuration` | Scope is org, group or platform. The legacy `/api/platform/fields` is still routed (platform.php:219-242) beside the new `/api/platform/field-settings`. Two entity lists exist: `config/platform_services.php` `custom_field_tables` and `config/fields.php`. |
| Org settings | `tenant_setting` (key/value, UNIQUE tenant+key) | `/settings`, `GET/PUT /api/organization/settings` (`profile:admin`) | `TenantSettings::DEFAULTS` is a 12-key allowlist. Read by password, 2FA, automation timezone, currencies, `FlatCapRule` and `ReportingLineValidator`. |
| Role settings | `tenant_setting` keys `role.<key>.*` | `/api/organization/roles` | Landing page and notify flag per role. |
| Communication | `g2g_comm_template`, `g2g_comm_account`, `tenant_setting` `comm.*` | `/platform-services/communication` | `Communication\Store\Settings` writes its own keys into `tenant_setting`, bypassing `DEFAULTS`. |
| Leave configuration | `hrms_leave_types`, `hrms_leave_allocation`, `hrms_leave_workflow_settings` (one row per tenant), `hrms_leave_role_permissions`, `hrms_holidays` | `/module/hrit-solutions/leave-management/leave-configuration` (5 tabs) | Already audited (`leave.workflow_changed`, `leave.roles_changed`). **This is the "leave policy" Master Setup would hold.** |
| Platform workflows | `g2g_platform_workflows` | Workflows page | Takes precedence over `hrms_leave_workflow_settings`. |
| Other HR master data | `hrms_expense_categories`, `hrms_shifts`, `department_policies/rules/sops`, `org_locations`, `org_details` | module screens (`/settings/organization_data` for org details) | These are also field-settings entities. |
| CRM master data | `crm_picklist_values`, `crm_tax_rates`, lead routing, `crm_lead_capture_settings`, `crm_sla_policies` | tabs of Field settings `?module=crm` | The retired Master Fields screen redirects there (`app/module/crm/master-fields/page.tsx`). |
| Module enablement | `ModuleEnablementController` | `/settings/module-configuration` | Per-org module toggles. |
| Integrations | `g2g_integration_credentials`, `g2g_connector_provider_settings` | `/platform-services/integration` | Encrypted vault. |
| Schedules | `g2g_platform_scheduled_tasks` | Schedules page | Per-org on/off and cron for two tasks. |
| `config/*.php` / env | `leave`, `payroll`, `crm`, `notify`, `competency`, `menu_rights_enforcement` | none | Global defaults, not per tenant. |

[all verified in source]

- **Overlap risk: Master Setup would duplicate Leave Configuration.** The tables above are the real business policy. Build Master Setup as a facade or hub over them, not a second leave-policy store. [inferred]
- **Overlap risk: two sources for one rule.** `FlatCapRule` reads `tenant_setting.payroll.flat_cap_behaviour` first, then `config('payroll.excess_over_flat_amount_tenants')`, a hard-coded tenant list (`FlatCapRule.php:31-32,81`). [verified in source]
- **Overlap risk: CRM master data already sits in Field settings.** Naming "Master Setup" next to CRM "Master Fields" invites confusion. [inferred]

## 5. Building blocks for a typed, tenant-scoped, effective-dated store

- **Typed per-org store: `TenantSettings`.** It uses `DEFAULTS` as allowlist, type map and fallback in one array, with `updateOrInsert` preserving `created_at`. It reads like `UserPreferences`. It is flat string key/value only, with no effective dates and no history. [verified in source]
- **Resolver: `app/Domain/Fields/FieldResolver` and `Scope`.** Pure, with no DB. It has `org`, `group` and `platform` scopes, a parent organisation from `school_setup.parent_sub_institute_id`, and a clash rule where the org's own value beats the group's. This is the closest thing to a resolver, and it is field-specific. [verified in source]
- **Effective dating.** There is no generic `effective_from` resolver. `department_policies/rules/sops` carry `effective_date` and `version` columns, and mobility transfers and compensation revisions have dated rows. Nothing reads "as of date X" generically. [verified in source]
- **History.** `g2g_platform_workflow_versions` is a snapshot-per-save table with no foreign key. `g2g_comm_template.version` is a counter. Audit before/after is the other history source. [verified in source]
- **How the Audit Log records changes.**
  - **Event call.** `Audit::event('type')->tenant()->actor()->subject()->change($before,$after)->idempotency()->write()` runs inside the business transaction (`app/Domain/Audit/Audit.php`).
  - **Event store.** The write goes through `EventRecorder` into `g2g_event`, with field-level before/after in `g2g_audit_change`.
  - **Catalogue.** A module adds an entry in `app/Domain/Audit/Catalogue/<Module>.php`. Example: `FieldSettings.php`, with `module`, `sub_module`, `tier`, `summary` and `fields`. Types are unique, and a duplicate throws.
  - **Floor.** `OrganizationSettingsController::update` calls no `Audit::event`, so org settings changes only get the generic `http.change` row from `ChangeFloor` (partial, no values). Master Setup must write real events. [verified in source]
- **Workflows triggered by events.**
  - A module provider class listed in `config/automation.php` `providers` declares `TriggerDef` and `ActionDef`. Example: `TalentProvider`.
  - `EventIntake` (consumer `automation_runner`) reads `g2g_event` rows during `automations:tick`, which runs about once a minute. It does no back-fill and only matches event types an active workflow listens for.
  - So a `master_setup.policy_changed` audit event plus a provider `TriggerDef` makes setup changes workflow-triggerable. [verified in source]

## 6. Docs conventions the owner expects

- **Folders.** `docs/platform-services/<slug>/` holds audit-log, communication, field-settings, process-builder, roles-permissions and workflows-schedules. The git index tracks lower-case `docs/` (the audit-log progress doc says so), although `Docs/` also exists on the Windows file system and shows as staged deletions in git status. [verified in source]
- **Standard files.**
  - `00-PROGRESS.md` is the living log. Read it first.
  - `_original/TASK-AS-PASTED.md` holds the owner's exact words and his 11 execution rules.
  - `CONTRACT.md` is written before any build. `briefs/` holds one brief per agent track.
  - `_evidence/` holds scripts, screenshots and mutation records. Scripts there are SELECT-only unless their header says otherwise.
  - `01-REPORT`, `02-DECISIONS` and `03-USER-GUIDE` are written in simple Gujarati in Latin script.
- **Progress doc rules.**
  - Every claim is tagged: verified, read in source, inferred, unverified, and `agent-read` for sub-agent reports.
  - Each finding gets a prefix (`FS-`, `WS-`, `AU-`, `COM-`, `RP-`).
  - Agents never commit. At most 3 agents run at once, on disjoint files.
  - Commits are by explicit path, with no `git add -A`. Nothing sends email or SMS. Test rounds are budgeted at about 4 minutes.
- **DB rules** (`docs/agentic-crm/DB-RULES.md`; headings: Always, Checking whether a table or column exists, Changing and creating, Order for every change, The two hosts are not copies of each other, Menu and rights, Rehearsal):
  - Additive only, one file per change, run with `--path=`, and never `--database=live` unscoped.
  - New tables use `sub_institute_id BIGINT UNSIGNED NOT NULL`, with 0 for shared rows. They have no foreign keys and no JSON column type, and live is MariaDB 10.1 and non-strict.
  - A `zz_probe_<change>` scratch table is tested on db3 before the real file runs.
  - **Data backfills** go in an artisan command, never in a schema migration. The command is dry-run by default, with `--apply` to write.
  - **Live (db3) rollout:** only after an explicit owner "go".
  - **Menu rows:** found by `access_link`, with the Administrator granted only.
- **Changelog.** `docs/agentic-crm/DB-CHANGELOG.md` takes one row per change. The working copy's last row is 131, so the next free row is 132 unless another session adds one first. The file has uncommitted edits, so add your row by patch. [verified in source]
- **Migration slot.** The newest file on disk is `2027_01_20_090200_add_support_projects_menu_row`, so a new file must sort after it. Each session claims its own hour block, for example `2027_01_16_09nnnn` for Field Settings.
- **Ports and sentinel orgs.**
  - **Taken:**
    - **Backend ports:** 8000, 8010, 8020, 8040, 8050/8051, 8060 and 8070.
    - **Frontend ports:** 3000, 3010, 3020, 3050 and 3060.
    - **Sentinel orgs:** 99001-2, 99201-2, 99301-2, 99351-2, 99401-2, 99501-4 and 99601-6/99610.
  - **Free for Master Setup:** 8080 / 3080 and 99701+. [inferred, from the docs lists]
- **Working-tree state.** Other sessions have uncommitted edits in `config/platform_services.php` and `config/fields.php`, and in `routes/api.php` and `docs/agentic-crm/DB-CHANGELOG.md`. In g2gv0, `registry.ts`, the launcher and `lib/platform` are clean. [verified via git status]

**Files to treat as shared and edit last, as patches** (field-settings progress doc §0):
- `g2gv0/packages/platform-services-core/src/registry.ts`
- `g2gv0/components/shell/gtg-platform-services-launcher.tsx`
- `hp_erp/routes/platform.php`
- `hp_erp/config/platform_services.php`

`hp_erp/app/Http/Middleware/RequirePlatformRight.php` is frozen to everyone.
