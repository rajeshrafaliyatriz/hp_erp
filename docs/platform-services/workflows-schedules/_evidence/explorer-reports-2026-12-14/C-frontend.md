# Explorer C: the front end (g2gv0, branch milan1) (14 Dec 2026)

**Status: AGENT-READ**, with the spot-checks at the end. [read] = read in source, [inferred] = inference. The explorer opened none of the other session's files (role-permissions*, use-role-permissions, lib/role-permissions*, menu-rights.ts, next-env.d.ts). Git showed no pending edits in `app/platform-services`, `components/shell`, `lib/platform`, `lib/workflows` at that time.

## Two corrections to my own earlier assumptions

- The nine-grid is not in `gtg-user-menu.tsx`; its docblock says both sections moved out (`:43-51`). [read]
- The "CRM Workflows page" is Platform Services > Workflows opened with `?module=crm` (commit 6e88fb6d, 2026-11-26). `/gtm/workflows` only redirects (`app/gtm/workflows/page.tsx:9-11`). [read]

## (1) Launcher

- Trigger: a `Grid3x3` button, aria-label "Platform services and AI" (`components/shell/gtg-header-base.tsx:69-82`; twin at `gtg-header.tsx:85-93`). It opens `gtg-platform-services-launcher.tsx` (411 lines), mounted at `gtg-page-shell.tsx:227` and `gtg-app-shell.tsx:1304`. `platform-launcher-panel.tsx` (400 lines) lays it out with 7 rows per column (`:79`). A second door, the chevron strip, lists the eight own-route services that declare `decentralizedModules` (`platform-services-subheader.tsx:85-87`). [read]
- Items come from `packages/platform-services-core/src/registry.ts` via `sections.ts:49-58`. Services column: Roles and permissions, Workflows, Schedules, Integrations, Communication, AI Stack, Audit log, Documents, Activity feed. Setup column: Onboarding, Add process, Field settings, Knowledge Graph, Mobile app rights, Platform administration, What's coming. Then "AI and insights" (an Agent Management dropdown plus 11 capability entries) and "Signal engine" (3 rows). [read]
- Visibility is `isServiceVisible` (launcher `:112-140`): Workflows, Schedules, Integrations, Add process, Field settings and Knowledge Graph need `access.anyModule`; Roles, Mobile app rights and Onboarding follow their menu rows; any other slug returns false, so Communication and AI Stack never show in the grid. Flags come from `usePlatformServicesAccess` (hook `:57-85`), which calls `/user/ajax_platform_services_rights_g2g` (`services/platform/access.ts:42-47`; hp_erp `routes/user-api.php:58-60`). [read] (**I verified the `isServiceVisible` cases.**)
- Targets: "Workflows" opens `/platform-services/workflow` with a WIP badge (`registry.ts:98-99`). "Schedules" opens `/platform-services/scheduler` with no badge (`:115-116`). The grid adds no `?module=` (`use-platform-destination.ts:57-59`). [read] (**I verified the registry entries.**)

## (2) Workflow and Scheduler screens (under `app/platform-services/`)

| Area | Files (lines) | API and hp_erp route | Real? |
|---|---|---|---|
| Shell | `workflow/page.tsx` (52), `WorkflowTabs.tsx` (37) | none; `?module=`, `?tab=` | real |
| Approvals | `approvals/*` (1,111), `StepEditor.tsx` (235) | GET `/api/platform/registry`, `workflow/points`; POST, PUT, DELETE `workflow`; GET `workflow/{id}/history`; POST `workflow/simulate` (`platform.php:139,153-158`) | real |
| Automations | `automations/*` excluding Runs (1,650) | `/api/gtm/workflows*`: catalog, recipes, health, status, test (`gtm.php:89-106`) | real |
| Runs | `runs-tab.tsx` (249), `run-drawer.tsx` (188) | `/api/gtm/workflow-runs*`, approve, reject, retry, cancel (`gtm.php:95-110`) | real |
| Scheduler | `scheduler/page.tsx` (685), `lib/platform/scheduler.ts` (141) | GET and POST `/api/platform/scheduler/tasks`, POST `tasks/run` (`platform.php:128-130`), plus GET `registry` | real |

Neither screen calls `/api/platform/process*` or `/events*` (Add Process and Activity feed own those). [read]

- Tabs: `crm` and the central view get Automations, Approvals and Runs. `crm` opens on Automations; the central view opens on Approvals. The other six modules get Approvals only, with no tab bar (`lib/platform/workflow-tabs.ts:33-59`). The Scheduler has no tabs. [read]
- Approvals lists every declared approval, with or without a flow. The drawer has steps, SLA, conditions, history, delete-confirm and a "which flow applies" check. Gaps the code admits: approvers typed as a role key or user id (`registry.ts:94`); conditions numbers-only and AND-only (`ConditionEditor.tsx:6-9`). [read]
- Automations and Runs run on the GTM engine, tenant-wide with no module split (`status-strip.tsx:9`). Writes need `user.role === 'administrator'` (`gtm-shared.tsx:38-41`). They use a different transport and envelope from the platform tabs (`lib/platform/client.ts:16-22`). [read]
- Scheduler controls: Switch on/off, Run now, Edit schedule (five raw text inputs, `page.tsx:596-677`), Refresh. Only 2 of 6 tasks are tenant-editable (`registry.ts:113`). `timezone`, run duration and most summary counts are in the payload (`scheduler.ts:59,67,75,83-90`) but never rendered. [read] (**I verified: the page is 685 lines and has five raw cron inputs at lines 597-601.**)
- Loading, error-with-retry, stale and empty states exist in every tab. Feedback is inline; no toasts. [read]
- Real versus dead: `node scripts/dead-controls.mjs` over these 24 files printed "No dead controls." Its default sweep is only talent and competency (`dead-controls.mjs:47-51`). Neither folder has mock, TODO or coming-soon strings; every button read calls a service. [read]

## (3) Reuse for a unified builder

- `builder-drawer.tsx` (333 lines): sentence summary, When/And/Then/Settings/Try-it sections, dirty guard, server-error mapping. [read] Trigger and step pickers are `GroupedPicker` over `triggerOptions` and `actionOptions` (`lib/workflows/catalog.ts:157,176`). Server `param_fields` types: string, text, number, bool, enum, user, json (`services/gtm/workflows.ts:31-48`). `ParamField` draws them (`param-field.tsx:44-82`), with a `guessParamDef` fallback (`catalog.ts:39-89`). The `user` type has a people picker (`builder-drawer.tsx:32-43`), which the Approvals steps lack.
- Pure, tested logic: `lib/workflows/draft.ts`, `sentence.ts`, `status.ts`, `runs.ts`. Run UI has a day-grouped timeline, a "Waiting for you" section, URL-kept filters, and `RunDrawer` with Approve, Reject, Retry, Cancel. Try-it and the recipe gallery cover dry runs and templates. Test harness: `lib/workflows/screen-kit.ts`. [read]
- Approvals keeps parallel logic in `lib/platform/workflow-approvals.ts` (446 lines). Unifying must bridge two APIs and two rights gates. [inferred]

## (4) Schedule and recurrence UI elsewhere

- `RecurrenceRulePicker` (`components/domain/task/recurrence-rule-picker.tsx`, 79 lines): a Repeats switch, "Every N day/week/month" (1-52), an Until date. Used at `create-event-modal.tsx:239`, `event-details-drawer.tsx:485`, `task-detail/properties-list.tsx:173`, with `recurrence-scope-dialog.tsx` for this-or-all. The only shared recurrence component. [read]
- Report schedules (`reports/schedule-dialog.tsx`, 223 lines) and connector schedules (`signals/connector-schedule-dialog.tsx`, 158 lines, free-text timezone at `:135`) are each bespoke. [read]
- The only zone list is `TIMEZONES` (11 entries, `lib/format-labels.ts:46-58`), used in Settings. No cron input or schedule time-zone picker is shared beyond the Scheduler's local `CronEditor`. [read]
- Automatic settings: Competency engine switches with preview and confirm (`hooks/use-engine-settings.ts`); LMS remediation due-date default (`lms-governance.tsx:95-158`); HR office hours, with save and apply split by a preview (`hooks/use-department-schedules.ts:25-46`). [read]

## (5) Design system and tooling

- Tokens: `app/globals.css` (788 lines), Tailwind v4 CSS-first (`@theme inline` at `:7`, no tailwind config). `:root` at `:61` holds `--primary` hsl(221 83% 53%), `--success`, `--warning`, `--destructive`, `--surface-muted`, `--radius` 0.5rem; `.dark` at `:155`. [read]
- Primitives in `components/ui`: table, data-table, dialog, sheet (Radix), confirm-dialog, badge, status-badge, empty-state, error-state, skeleton, spinner, select, searchable-select, date-picker, time-picker, switch, dropdown-menu. Toast is per-screen with no provider. There is no `ui/tabs`. Use scaffolds `PageTabs`, `TabPanel`, `useUrlTab`, `RecordDrawer`, `Field`, `FormLayout`, `useConfirm`, `useListQuery`. Steppers are in `shared/workflow/workflow-stepper.tsx` and `shared/wizard/*`. [read]
- Page shell: `platform-services/layout.tsx:37-51`, then `ServiceShell`, then `PlatformShell` (gradient band, `PlatformGrid`, `platform-shell.tsx:150-174`). Local parts in `_components/console-parts.tsx`. [read]
- Tests: `npm test` is `node --import tsx --test "lib/**/*.test.ts" "lib/**/*.test.tsx" "packages/**/*.test.ts"` (`package.json:14-16`): node:test with hand-wired jsdom 26 (`lib/location-picker.test.tsx:3-10`). No Playwright, vitest or jest installed. Tests outside `lib/` and `packages/` would not match the glob. [inferred]
- Run `node node_modules/typescript/bin/tsc --noEmit -p tsconfig.json` and `node node_modules/eslint/bin/eslint.js <files>`. Docs say "Do not use npx" (`docs/client-presentation/09-scene-build-contract.md:29`); both binaries exist locally. Why npx misresolves is unverified. [inferred]

## (6) Routing and rights

- Platform Services pages are real routes outside the module tree, with no content-map entry (`layout.tsx:6-22`). A new slug needs a registry entry, an icon in `lib/platform/icons.tsx`, a case in `isServiceVisible` (otherwise hidden), a page in `ServiceShell` and a route in `routes/platform.php`. [read]
- Rights: `platform.php:119` applies `platformright:/platform-services/workflow?module={module},view`. It resolves to hidden per-module `tblmenumaster_g2g` rows whose access_link is `/platform-services/workflow?module=<key>` (migration `2026_11_23_080000_add_crm_platform_services_menu_row.php:7-21`). A blank module or an id-based write needs view on any one of them. Workflow, scheduler, fields, process and integrations share that gate. Events use `/platform-services/event-bus` (`:104`). The GTM tabs use `ModuleGate::gtm('/gtm/workflows', ...)` (`gtm.php:89-110`). [read] Keeping these URLs needs no new rows. [inferred]
- Module-tree alternative: `hooks/use-content-map.ts:6-23` maps a menu module id to a file (CRM "199"). Entries are `{accessLink, component, title}` (`use-content-map-utils.ts:28-36`) and must render with no props (`:26`). `resolveAccessLink` returns '/dashboard' when the profile lacks the row (`use-sidebar-navigation.ts:127-128,304`). Retired screens stay as redirects (`content-map-crm.ts:99-121`). The explorer did not read `menu-rights.ts`. [read]
- Gotcha: changing `?module=` on one pathname forces a full page load, because `router.push` silently no-oped (`gtg-page-shell.tsx:154-181`). [read]

## My spot-checks of this report

| Claim | Result |
|---|---|
| Registry entries: Workflows `/platform-services/workflow` status in-progress; Schedules `/platform-services/scheduler` status live; the registry's own `toBuild` for Workflows lists migrating the four per-module approval paths and a role/person picker | **VERIFIED** (read `registry.ts:86-119`) |
| `isServiceVisible`: workflow and scheduler need `access.anyModule` | **VERIFIED** (read launcher lines 108-142) |
| Scheduler page 685 lines, five raw cron inputs | **VERIFIED** (`wc -l`, grep lines 597-601) |

## Second pass: final hand-back received 14 Dec 2026 (afternoon), two more claims checked by me

- `lib/platform/workflow-tabs.ts` (g2gv0, milan1): `CRM_TAB_IDS = [automations, approvals, runs]`, `CENTRAL_TAB_IDS = [approvals, automations, runs]`, every other module `APPROVALS_ONLY_TAB_IDS` with `showTabBar: false`. Held. **read in source (me)**
- `packages/platform-services-core/src/registry.ts`: slug `workflow` -> `own-route /platform-services/workflow` (line 99); slug `scheduler` -> `own-route /platform-services/scheduler` (line 116). Held. **read in source (me)**
- New fact worth keeping: the registry text for `workflow` says the engine "checks for events about every 10 minutes, and the page says when the scheduler is not running". Nothing I have read makes the page say that on its own (the heartbeat that would is new work in this build): treat that sentence as a claim to remove or make true. **inferred**, to confirm in Phase 5.
