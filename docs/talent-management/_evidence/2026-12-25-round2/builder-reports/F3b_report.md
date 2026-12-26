# F3b report: the five tabs' TabFilters, the 9-Box switch and the Hiring team panel row on the one filter row

Builder F3b, Talent round 2, 26 Dec 2026. Front end only (`C:\Users\MILAN\Downloads\g2gv0`, branch milan1). No git write command, no agent started, no browser, no `next dev`. Files that are not mine were not opened for edit (F3a's `performance-center.tsx`, F1b's Recruitment files, the CRM / GTM files, the kit files).

## 1. Converted (done, tests green)

| Screen | Before -> after | File:line |
|---|---|---|
| The five tabs (Goals, Appraisals, Compensation, Bonus, Calibration), shared `TabFilters` | unlabelled 170 px selects + hand-made search + Add button -> `DashboardFilters`: `search` (`ListSearch`, sent after a 300 ms pause), `fields` = each tab's own selects as `selectField(..., empty: 'all')` (label above, first option "All"), `canReset` + `onReset` ("Clear filters"), `trailing` = the tab's Add button. Name and props `search / onSearchChange / selects / action` kept (tests that mount the tabs directly are untouched); new optional prop `searchLabel`, default "Search employee". Calibration passes "Search sessions". Any `all` entry a select already carries (the three status constants) is filtered out because the kit draws its own "All"; the constants and the dialogs that reuse them are untouched. | `performance-tabs.tsx:147` (function), call sites `:263` Goals, `:776` Appraisals, `:1291` Compensation, `:1777` Bonus, `:2258` Calibration (`searchLabel` at `:2261`) |
| Placement (optional step, done after the first green run) | each `<TabFilters/>` block moved to just after its `SummaryStrip` block, so the row is directly above the list and below the counters (Appraisals / Compensation / Bonus: the bulk bar now sits between the row and the table). Byte count unchanged (pure block swap). | `performance-tabs.tsx` same five spots; summary at `:251 :764 :1279 :1765 :2247` |
| 9-Box "Rating from" switch | the label + `SegmentedControl` sat beside the `DashboardFilters` in a wrapper `div` -> passed as `trailing` of the one `DashboardFilters` (only when `cycleId`; `undefined` otherwise so no empty right-hand box), wrapper deleted. Text, labels, `aria-pressed` and order unchanged. | `nine-box-grid.tsx:171-208` (`filterBar`, `trailing=` at `:193`) |
| Hiring team panel row | title block + a column holding an `Input` (placeholder "Search name, department or ID"), a "Filter by role" `Select` (first option "All roles") and the two buttons -> title, then ONE `DashboardFilters` row: `search` (label "Search the hiring team", placeholder "Search name, department or employee number"), `fields` = **Role** (options from the server's role list plus any role a member still holds, same `roleNames`) and **Status** (Active / Inactive, new `statusFilter`, tested against `member.active` in `visible`), "Clear filters" resets search + Role + Status, `trailing` = Manage roles (only `can_manage && rolesEditable`) then Add member (only `can_add`), `undefined` when neither is allowed. Filtering stays client-side (no second roster read). Kept: KPI role cards, refusal state, all dialogs and handlers, "No one matches that filter" state. | `hiring-team-panel.tsx:111` (state), `:170-185` (`visible`), `:243-244`, `:277-325` (row) |

Decisions applied as given: Calibration says "Search sessions"; "Clear filters" resets filters and the page, never sort or page size (proved by the test: sort `name desc`, page size 50 and page 3 at the start; after Clear the sort and size are the same and the page is 1); first option of every dropdown is "All"; the kit's search sends after 300 ms.

How Clear filters reaches the tab: `onSearchChange('')` only if a search is set and `select.onChange('all')` only for dropdowns that are not "all"; each call is the tab's own `onFilterChange({ x, page: 1 })`, which the centre merges with `setState((state) => ({ ...state, ...patch }))`, so one render and one list read.

Tests changed because they pinned old markup: `lib/talent/finish-r2-hiring-team-panel.test.tsx` lines 140 and 333, `s.combo('Filter by role')` -> `s.combo('Role')` and `'All roles'` -> `'All'` (what they prove, the role names offered, is unchanged). No other test needed a change (the tab tests mount the tabs with `filters` / `onFilterChange` and never read the old markup; the 9-Box tests passed unchanged).

## 2. Not converted

Nothing in my scope is left. Not touched on purpose (not mine): `performance-center.tsx` (F3a: Reviews tab, filter Sheet), Recruitment (F1b). `withAll` stays in `performance-tabs.tsx` (still builds the department / category / type option lists with their old "All ..." entry, which `TabFilters` strips; dropping it would touch 11 call sites for no visible change).

## 3. Files created / changed (g2gv0)

Changed (all byte-checked with Python, 0 bare LF):
- `components/domain/talent/performance/performance-tabs.tsx` (CRLF 2972 -> 2988, bare LF 0)
- `components/domain/talent/performance/nine-box-grid.tsx` (CRLF 261 -> 262, bare LF 0)
- `components/domain/talent/administration/hiring-team-panel.tsx` (CRLF 827 -> 841, bare LF 0)
- `lib/talent/finish-r2-hiring-team-panel.test.tsx` (LF file, 2 lines)

Created:
- `lib/talent/finish-r2-filters-f3b.test.tsx` (LF, 10 tests)

hp_erp: none. Scratch (this folder `...\scratchpad\r2\F3b\`): `F3b_edit_tabs.py`, `F3b_edit_ninebox.py`, `F3b_edit_panel.py`, `F3b_move_filters.py` (the byte-exact CRLF edit scripts, re-runnable only on the original bytes), `F3b_tsc.txt`.

## 4. The new test, `lib/talent/finish-r2-filters-f3b.test.tsx`

- Calibration through `TabFilters` (4): search first with "Search sessions", labelled Department and Status, options `['All','Accounts','Sales']` and `['All','Scheduled','In Progress','Completed','Locked']` (one "All"), no Clear at rest, "New Session" last in the row (`ml-auto`); order counters -> row -> table; search sent once after the pause with `page: 1`, dropdown patches `{department_id:'3',page:1}` / `{status:'locked',page:1}`, Clear sends one patch per thing that was on (`[{search:'',page:1},{department_id:'all',page:1},{status:'all',page:1}]`), sort / page size kept, search box emptied; choosing "All" sends `'all'` and removes Clear; Clear touches only what is on.
- Goals (1): default "Search employee", labels Department / Category / Goal status, options start with one "All", "Add Goal" at the right end.
- 9-Box (2): the "Rating from" group is inside `[role=group][aria-label="9-Box filters"]`, is its last child (`ml-auto`), text `Rating from Latest rating Selected cycle`, clicking "Selected cycle" asks for cycle 3 (`[null,'3']`) and the label gains `: FY2026 Mid-Year Review`; Clear filters appears before it and the switch stays last; no cycle -> no right-hand box.
- Hiring team (3): search label / placeholder words, `Role` / `Status` dropdowns (old "Filter by role" gone), Role options = the server's roles, Status `['All','Active','Inactive']`, trailing = `['Manage roles','Add member']`; Status / Role / search filter on the page (no second roster read) and Clear filters puts all three back; no right-hand box for a person with no rights; Add member opens the dialog from the row.

## 5. Commands run (all from `C:/Users/MILAN/Downloads/g2gv0`, one process at a time, `--test-concurrency=1`)

First run, after edits (a), (b), (c), before the placement move:
- `node --import tsx --test --test-concurrency=1 lib/talent/finish-r2-hiring-team-panel.test.tsx lib/talent/hiring-team-custom-fields.test.tsx lib/talent/finish-r2-hiring-roles-dialog.test.tsx` -> 31 pass, 0 fail
- `... lib/talent/performance-appraisal-custom-fields.test.tsx lib/talent/performance-goal-custom-fields.test.tsx lib/talent/closure-fe2-calibration-dialog.test.tsx lib/talent/closure-fe2-performance-dates.test.tsx lib/talent/performance-rating-scale.test.tsx` -> 44 pass, 0 fail
- `... lib/talent/finish-ui-t3a-nine-box-view.test.tsx lib/talent/closure-fe2-nine-box.test.tsx lib/talent/closure-fe2-red-tint.test.ts lib/fields/unslop-design.test.ts` -> 44 pass, 0 fail
- `... lib/talent/finish-r2-filters-f3b.test.tsx` (new) -> 10 pass, 0 fail (first try)

After the placement move (final state of the files):
- `... lib/talent/finish-r2-filters-f3b.test.tsx lib/talent/performance-appraisal-custom-fields.test.tsx lib/talent/performance-goal-custom-fields.test.tsx lib/talent/closure-fe2-calibration-dialog.test.tsx lib/talent/closure-fe2-performance-dates.test.tsx lib/talent/performance-rating-scale.test.tsx` -> 54 pass, 0 fail
- `... lib/talent/closure-fe2-red-tint.test.ts lib/fields/unslop-design.test.ts lib/talent/finish-ui-t3a-center.test.tsx` -> 40 pass, 0 fail (the last one is an extra: it mounts the whole centre with the tabs; it ran while F3a was editing `performance-center.tsx`, and it was green)
- `node node_modules/eslint/bin/eslint.js components/domain/talent/performance/performance-tabs.tsx components/domain/talent/performance/nine-box-grid.tsx components/domain/talent/administration/hiring-team-panel.tsx lib/talent/finish-r2-filters-f3b.test.tsx lib/talent/finish-r2-hiring-team-panel.test.tsx` -> no output (clean)
- `node node_modules/typescript/bin/tsc --noEmit -p tsconfig.json` (57 s) -> 21 errors, none in any of my five files; they are in `.next/types/validator.ts`, `lib/signals/outreach-*`, `lib/signals/signal-parts.test.tsx`, `LeaveTypesTab.tsx`, `help-guide-registry.test.tsx` (other sessions' work); full list in `F3b_tsc.txt`.

Unique tests passed in the final state: 31 + 54 + 40 + 44 (9-Box pair + red-tint + unslop, run before the move; the move does not touch what they read) = every file in the brief's run list is green. `closure-fe1-lifecycle.test.tsx` and `lib/automation/module-panels.test.tsx` were not in this run list (they pin `performance-center.tsx`, which I did not touch).

## 6. Seen and not fixed

1. `GOAL_STATUS_OPTIONS`, `BONUS_STATUS_OPTIONS` and `CALIBRATION_STATUS_OPTIONS` still start with an "All ..." entry (the dialogs filter it out, the row now strips it): a later clean-up could drop the entries and the two `.filter` calls together.
2. Search in the five tabs is now debounced (300 ms) where it used to filter per keystroke; this is the kit's rule and a request-saver, not a behaviour change of the values sent.
3. A role literally named "All" in the Hiring team Role dropdown would read as "no filter" (the kit treats `all` case-insensitively); the old code had the same collision for lower-case "all". Not worth a change.
4. Not run in a browser (contract): the row's wrap on a phone width is the kit's own behaviour (fields full width), only seen in tests as markup.
