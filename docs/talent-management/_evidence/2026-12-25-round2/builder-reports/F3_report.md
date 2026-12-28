# F3 report: filters on Performance (Reviews, five tabs, 9-Box) and the Hiring team panel

Track F3, Talent round 2, wave 2, 25 Dec 2026. Front end only (`C:\Users\MILAN\Downloads\g2gv0`).

## Headline

**Nothing was converted. No file in either repo was changed.** The lead's SAFE STOP arrived while I was still reading the sources and designing the hunks, before my first edit. So every file in my brief is exactly as it was (checked at the stop, read-only):

- `git diff --stat -- components/domain/talent/performance` is empty.
- Python byte check, unchanged from the start of the session: `performance-center.tsx` CRLF=3283 bareLF=0, `performance-tabs.tsx` CRLF=2972 bareLF=0, `nine-box-grid.tsx` CRLF=261 bareLF=0.
- `hiring-team-panel.tsx` (CRLF=827, bareLF=0), `lib/talent/hiring-team-custom-fields.test.tsx` and `lib/talent/finish-r2-hiring-team-panel.test.tsx` show in `git status` as modified / untracked. That is H-B1's finished work, not mine; I did not open them for edit.
- No test file was created, so `lib/talent/finish-r2-filters-f3.test.tsx` does not exist.

## 1. Converted screens (done, tests green)

None.

## 2. Not converted / left as it was

| Screen | State | Why |
|---|---|---|
| Reviews tab (`performance-center.tsx` :1004-1140, `MoreFiltersSheet` :2754-2861) | untouched | safe stop before the first edit; the file is 3,283 lines and the lead said to leave it exactly as it is if not yet converted |
| The five tabs (`TabFilters`, `performance-tabs.tsx` :141-172) | untouched | same |
| 9-Box toggle (`nine-box-grid.tsx` :170-206) | untouched | same ("do not start a new screen") |
| Hiring team panel (`hiring-team-panel.tsx` :261-317) | untouched | same; H-B1 finished, so the panel is free for the next session |
| New test `lib/talent/finish-r2-filters-f3.test.tsx` | not written | nothing to test yet |

The wave-2 gate for these four screens is therefore still open: Reviews still has the "More Filters" Sheet with draft / apply, the five tabs still have unlabelled 170 px selects, the 9-Box toggle is still outside the row, the panel still has its own search + "Filter by role".

## 3. Files created / changed / deleted

Repo `g2gv0`: none. Repo `hp_erp`: none.
Scratch only: the empty folder `...\scratchpad\r2\F3\` and this report.

## 4. Commands run

Only read-only commands (Read, Grep, `wc -l`, `git status --short`, `git diff --stat`, a Python byte count). No test, no eslint, no tsc, no git write command, no agent started. One repo-wide `grep -rn` that I started by mistake over `.` (it walked `node_modules`) ran in the background, read nothing but file text, finished with exit 0 and changed nothing; I used the Grep tool on `lib` and `components` instead.

Because nothing changed, there is no new pass count to report. (Not run, so unverified: the current pass count of the tests that touch these files. They should be as green as they were at the start of the session, since no file moved.)

## 5. Ready-to-apply design (read in source; NOT built), so the next session can finish fast

Facts below were read in source on 25 Dec; line numbers are the current HEAD of the three Performance files (nobody else has edited them: `git status` is clean for them).

### 5.1 Reviews tab, `performance-center.tsx`

Today (read in source): Department / Manager / Status selects 170 px wide, a search `Input` that sets state on every keystroke (:1032-1040), "More Filters (n)" button opening `MoreFiltersSheet` (Stage, Job role, Min / Max rating, "Overdue reviews only", Reset all / Apply Filters, draft state), a hand-made "Saved Views" popover (:1050-1102), then a second line with the three-button view toggle, "N selected / Clear Selection" and `BulkActionsBar` (:1105-1154).

Planned hunks, in file order (each a small exact-bytes replacement; all CRLF, so use a Python script with `\r\n`):
1. :6-12 header comment: say "one filter row" instead of "More-Filters sheet".
2. :18-45 lucide import: drop `Filter`, `History`, `KanbanSquare`, `LayoutList`, `Search` (each used only by the old row or `VIEW_MODES`; checked with grep). Keep `Bookmark`, `ChevronDown` (the Saved views button keeps its icon).
3. :59 drop `SheetFooter` from the sheet import (only `MoreFiltersSheet` used it; `TeamDetailsSheet` still uses the rest).
4. After :64 add `import { DashboardFilters, SegmentedControl } from '@/components/shared/dashboard'` and `import { countActive, moreNumber, moreSelect, moreToggle, selectField } from '@/lib/talent/filter-state'`.
5. :161-165 `VIEW_MODES`: drop the `icon` fields, sentence case: "Employee list", "Review board", "Cycle timeline" (the kit `SegmentedControl` has no icons; the only test that names the old words is `my-performance-screen.test.tsx:269`, a negative check on the employee view).
6. :233-235 delete `withAll` (its only users are the old row and the Sheet).
7. :431 delete `moreFiltersOpen` state.
8. :723-734 replace `activeFilterCount` by `reviewFilterCount = countActive([search, department_id, manager_id, status, stage, jobrole, rating_min, rating_max, overdue_only === '1'])` and `clearReviewFilters = () => patchShared({ search: '', department_id: ALL, manager_id: ALL, status: ALL, stage: ALL, jobrole: ALL, rating_min: '', rating_max: '', overdue_only: '', page: 1 })`.
9. :1006-1103 replace with one `DashboardFilters` (ariaLabel "Review filters"): `search` `{ value: shared.search, onSearch: (q) => patchShared({ search: q, page: 1 }), placeholder/label 'Search employee' }`; `fields` = three `selectField(..., empty: ALL)` for Department, Manager, Status with the same `patchShared({ x: value, page: 1 })`; `more` = `moreSelect` Stage, `moreSelect` Job role, `moreNumber` "Rating from" / "Rating to", `moreToggle` "Overdue only" (stores `'1'` / `''` exactly as the old checkbox did); `canReset={reviewFilterCount > 0}`, `onReset={clearReviewFilters}`; `trailing` = the existing Saved views `<div className="relative">` block moved verbatim (only: button `className="h-9 gap-2"`, text "Saved views"; `SavedViewRow`, `SaveCurrentView`, `applySavedView`, `savedViewsOpen` untouched) followed by `<SegmentedControl<ViewModeId> ariaLabel="Reviews view" value={viewMode} onChange={setViewMode} options={...} />`.
10. :1105-1140 the second line keeps only "N selected / Clear Selection" (row selection, not a filter: it stays) on the left and `BulkActionsBar` on the right; the view toggle leaves it. Bulk selection stays shared across the three views (nothing about `selectedIds` changes).
11. :1521-1534 delete the `<MoreFiltersSheet ...>` render; :2754-2861 delete the function (no other user: grep shows one call site).

Request params stay as today: `usePerformanceReviews` keys on `JSON.stringify(filters)` and `activeFilters` strips `'all'` and `''`, so the same choices give the same query (`department_id`, `manager_id`, `status`, `stage`, `jobrole`, `rating_min`, `rating_max`, `overdue_only=1`, `search`, plus `cycle_id`, `page`, `per_page`, `sort_by`, `sort_dir`). A change that stores the same value does not refetch.

Decisions that differ from the brief (lead to confirm):
- **Rating from / to limits: keep what the code has, `min 0`, `max POINTS_MAX`, `step 0.1`.** The brief says "0 to 5, step 0.5", but `POINTS_MAX` is 10 (the scale is 3 to 10 points, `lib/master-setup/rating-scale.ts:29-30`) and the old inputs were step 0.1, so 0 to 5 would be wrong for a 10-point cycle and step 0.5 would flag a rating like 3.7. CONTRACT-F rule 6 (behaviour stays) points the same way.
- **"Clear filters" keeps sort and page size** (only filters and the page reset). The old Sheet's "Reset all" reset the whole `shared` object, sort included; sort is not a filter.
- **Numbers in "More filters" apply per keystroke** (the brief and rule 5 say "applied immediately"), so typing 3.5 can send 2 to 3 requests; the old Sheet applied once. `usePerformanceReviews.load` has no guard against a slow earlier answer arriving last. If this matters, the smallest fix is a short pause on number fields in the kit (the lead owns the kit), or a local pause in this screen.
- "Clear Selection" is the row selection, not a filter, so it is not replaced by "Clear filters".

Keep byte for byte (source pins): `:73` of `lib/automation/module-panels.test.tsx` (`activeTab === 'nine-box' ? 'reviews' : activeTab`), the `onLock={ ... }` ... `onDelete=` wiring read by `closure-fe1-lifecycle.test.tsx:195-202`, the `SavedViewRow` snippet `border-b bg-destructive/5 p-2 last:border-b-0` (`closure-fe2-red-tint.test.ts:39`, which also fails if it disappears), and the counts of `closure-fe2-performance-dates.test.tsx:85-98` (`<DatePicker` 3, `<LabelledDate` 6 in the center; `type="month"` once and `<DatePicker` 6 in the tabs; no `type="date"` anywhere in either file).

### 5.2 The five tabs, `performance-tabs.tsx`

Today (read in source): `TabFilters` (:141-172) draws the selects (each in a 170 px box, no visible label, the label only as aria-label), a `Search` icon + `Input` (placeholder "Search employee", sets state per keystroke) and the tab's Add button. Used at :235 (Goals), :748 (Appraisals), :1263 (Compensation), :1749 (Bonus), :2231 (Calibration). Each call passes options built with `withAll(..., 'All Departments')` or a constant that already starts with an `all` entry (`GOAL_STATUS_OPTIONS`, `BONUS_STATUS_OPTIONS`, `CALIBRATION_STATUS_OPTIONS`; those three are also reused by the dialogs with `.filter((option) => option.value !== ALL)`).

Plan: rebuild `TabFilters` on `DashboardFilters`; **keep its name and props** `search`, `onSearchChange`, `selects`, `action`.
- `fields = selects.map((s) => selectField({ key: s.label, label: s.label, value: s.value, options: s.options.filter((o) => o.value !== ALL), onChange: s.onChange, empty: ALL }))`. The filter strips any `all` entry because the kit draws its own first option "All"; this leaves all five call sites and the three status constants untouched (smallest diff). `withAll` can stay for now (or be dropped together with its call-site uses later).
- `search={{ value: search, onSearch: onSearchChange, placeholder: searchLabel, label: searchLabel }}`; new optional prop `searchLabel` default "Search employee". **Calibration passes "Search sessions"**: the server searches `s.name` and the department of the session (`PerformanceCalibrationController.php:788-793`), not employees. This is a wording fix only.
- `canReset={countActive([search, ...selects.map((s) => s.value)]) > 0}`; `onReset` calls `onSearchChange('')` only when a search is set and `select.onChange(ALL)` only for dropdowns that are not "all". Every call goes through `onFilterChange({ ..., page: 1 })`, so state patches merge, the page resets and one request is sent.
- `trailing={action}` (the tab's Add button; Calibration's is `disabled={!cycleId}`, unchanged).
- Remove `Search` from the lucide import (:13); add `DashboardFilters` and `countActive` / `selectField` imports. `Input` and `Select` imports stay (dialogs use them).
- Labels already match the brief: Goals = Department, Category, Goal status; Appraisals = Department, Recommendation, Status; Compensation = Department, Revision type, Status; Bonus = Bonus type, Payout month, Status; Calibration = Department, Status. The first option becomes "All".
- **Placement rule (CONTRACT-F rule 1: below the KPI cards):** in each tab the `SummaryStrip` (:271-282, :784-795, :1299-, :1785-1796, :2262-2272) is below the filter row today. To put the row directly above the list, move each `<TabFilters .../>` block to just after its `SummaryStrip` block (the Appraisals / Compensation / Bonus `BulkBar` then sits between the row and the table, which is still "above the list"). The brief did not ask for this move; it is optional and cheap with a Python swap, and I would do it only after the first test run is green.

### 5.3 9-Box, `nine-box-grid.tsx` :170-206

Today: `DashboardFilters` (Department, Center, Role) next to a `div` holding the "Rating from" label and the `SegmentedControl`, both in a wrapper `div.flex.flex-wrap.items-end.justify-between`.
Plan: pass the existing `div` (label + `SegmentedControl`, only when `cycleId`) as `trailing` to `DashboardFilters` and delete the wrapper. `finish-ui-t3a-nine-box-view.test.tsx` (it reads "Clear filters", "Latest rating" / "Selected cycle" `aria-pressed`, and the text `Rating from: FY2026 Mid-Year Review`) and `closure-fe2-nine-box.test.tsx` should stay green because text, labels and order inside the group do not change.

### 5.4 Hiring team panel, `hiring-team-panel.tsx` (H-B1 finished; read fresh)

Today: inside the Card header (:261-317) the title block sits beside a column holding the search `Input` (aria-label "Search the hiring team", placeholder "Search name, department or ID"), `Select` "Filter by role" (first option "All roles", then one option per role name, plus any role a member still holds), the "Manage roles" button (only when `permissions.can_manage && data.rolesEditable`, opens `HiringRolesDialog` with `rolesFocus`) and the "Add member" button (only when `permissions.can_add`, `addFocus`). Filtering is client-side in `visible` (:168-179): role label equality plus a text match on name, department and employee number.

Plan: keep title, KPI role cards, refusal state, all dialogs and handlers. Put a `DashboardFilters` row under the title block (inside the Card header, directly above the table): `search` (value `search`, `onSearch: setSearch`, label "Search the hiring team"; reword the placeholder to "Search name, department or employee number", the "ID" H-B1 also flagged); `fields` = `selectField` **Role** (options = the same `roleNames.map((name) => ({ label: name, value: name }))`, `empty: 'all'`) and **Status** (Active / Inactive, new state `statusFilter`, filter on `member.active`); `canReset={countActive([search, roleFilter, statusFilter]) > 0}` with `onReset` clearing all three; `trailing` = the two existing buttons unchanged (Manage roles, then Add member) only when at least one is allowed (else `undefined`, so the kit draws no empty right-hand box). Add the `statusFilter` test inside `visible`. The "No one matches that filter" state stays and now has "Clear filters" in the row above it.
Tests to update (only these two lines pin the old markup; read in source): `lib/talent/finish-r2-hiring-team-panel.test.tsx:140` and `:333`, `s.combo('Filter by role')` -> `s.combo('Role')` and the first option `'All roles'` -> `'All'`. `hiring-team-custom-fields.test.tsx` has no filter pin (it uses `Add member` / `Add the first member`, which stay).

### 5.5 Tests

Read in source (grep, tests not run): none of `performance-appraisal-custom-fields`, `performance-goal-custom-fields`, `closure-fe2-calibration-dialog`, `performance-rating-scale`, `closure-fe2-performance-dates`, `finish-ui-t3a-center`, `closure-fe1-lifecycle`, `my-self-review`, `my-performance-screen` looks at the old filter markup: they mount a tab with `filters` + `onFilterChange`, or the whole screen, and look at rows, dialogs, rating controls and combobox labels such as "Review cycle", "Bulk action", "Time". They are expected to stay green, but the first run after the edit decides.
New file to write: `lib/talent/finish-r2-filters-f3.test.tsx`, in the style of `finish-ui-t3a-center.test.tsx:62-121` (`screenKit` with a responder that answers `/performance/filters` with departments / managers / statuses / stages / jobroles, `/performance/reviews` with the `REVIEW` row and records `call.query`): Reviews row (labelled dropdowns, "More filters" applies at once and the button says "More filters, N applied", Clear filters clears all nine values and the request loses the params, same params for the same choices, no "More Filters" Sheet / "Apply Filters" / "Reset all", the Saved views menu still opens and lists a view), one tab through `TabFilters` (for example Calibration with "Search sessions"), the 9-Box toggle inside the row's `[role="group"]`, and the panel row (Role, Status, Clear filters, "Add member" in the row). Idioms to reuse: `typeInto` for the search box (wait the 300 ms pause with `k.tick`), the popover `[role="dialog"][aria-label="More filters"]` and the native-field setter from `lib/dashboard-kit/filter-row.test.tsx:106-116`, the product `Select` choose helper from `finish-ui-t3a-nine-box-view.test.tsx:77-86`.
Run list from the brief, for the next session: every test file changed, `lib/talent/finish-ui-t3a-center.test.tsx`, `lib/talent/closure-fe1-lifecycle.test.tsx`, `lib/talent/closure-fe2-red-tint.test.ts`, `lib/talent/closure-fe2-performance-dates.test.tsx`, `lib/automation/module-panels.test.tsx`, `lib/fields/unslop-design.test.ts`, eslint (`node node_modules/eslint/bin/eslint.js <files>`) on every changed file.

## 6. Anything I saw and did not fix

1. Calibration's search box says "Search employee" but the server searches session name and department (see 5.2).
2. `SavedViewRow` and `SaveCurrentView` in `performance-center.tsx` still use `text-[10px]` / `text-[11px]` (old code; the brief says to move the menu, not restyle it, so a later clean-up).
3. `usePerformanceReviews.load` (and the sibling hooks) have no guard against an older, slower answer overwriting a newer one; it matters more once number fields apply per keystroke.
4. The brief's "0 to 5, step 0.5" rating limits do not fit the 3 to 10 point scales (see 5.1).
5. The kit and helpers are enough for all four screens; no change to `dashboard-filters.tsx`, `list-search.tsx` or `filter-state.ts` is needed. The only kit wish is the optional number-field pause above.
