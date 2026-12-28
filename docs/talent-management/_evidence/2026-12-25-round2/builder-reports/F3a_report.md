# F3a report: the Reviews tab of the Performance & Rewards Center on the one filter row

Track F3a, Talent round 2, wave 2, 26 Dec 2026. Front end only (`C:\Users\MILAN\Downloads\g2gv0`, branch milan1). Scope: the Reviews tab of `components/domain/talent/performance/performance-center.tsx` and its tests. F3b owns `performance-tabs.tsx`, `nine-box-grid.tsx` and the Hiring team panel row; I did not open them for edit. No git write command, no agent started, no browser, no dev server, no mutants.

## 1. Converted (done, tests green)

**Reviews tab filter row**: before, three unlabelled 170 px dropdowns, a search that set state (and asked the server) on every keystroke, a "More Filters (n)" button opening a Sheet (Stage, Job role, Min / Max rating, Overdue reviews only, draft state, "Reset all" / "Apply Filters"), a "Saved Views" menu and three icon buttons for the views; no "Clear filters" outside the Sheet. After, ONE `DashboardFilters` row (`ariaLabel` "Review filters"):

| Part | What it is now | file:line (performance-center.tsx, current) |
|---|---|---|
| `search` | "Search employee" (aria-label and placeholder), sent once typing pauses (300 ms, the kit's `ListSearch`), trimmed, `page: 1` | :1048-1055 |
| `fields` | Department, Manager, Status: `selectField(..., empty: ALL)`, labelled, first option "All"; same `patchShared({ x: value, page: 1 })` | :1056-1081 |
| `more` | Stage, Job role (`moreSelect`), Rating from, Rating to (`moreNumber`, min 0, max `POINTS_MAX`, step 0.1), Overdue only (`moreToggle`, stores `'1'` / `''` exactly as the old checkbox did); all applied at once | :1082-1102 |
| clear | `canReset={reviewFilterCount > 0}`, `onReset={clearReviewFilters}` (defined :754-775) | :1103-1104 |
| `trailing` | the REAL "Saved views" menu (moved verbatim, only re-indented; button `h-9`, text "Saved views"), then the kit `SegmentedControl` "Reviews view" (Employee list / Review board / Cycle timeline) | :1105-1163 |

Other hunks, all in place, CRLF kept (0 bare LF before and after; CRLF count 3283 -> 3199):
- Header comment (:6-12) says "one filter row", "Saved views".
- lucide import: dropped `Filter`, `History`, `KanbanSquare`, `LayoutList`, `Search` (only the old row used them). `SheetFooter` dropped from the sheet import. New imports: `DashboardFilters`, `SegmentedControl` from `@/components/shared/dashboard`; `countActive`, `moreNumber`, `moreSelect`, `moreToggle`, `selectField` from `@/lib/talent/filter-state`.
- `VIEW_MODES` lost its icons and is sentence case; new `VIEW_OPTIONS` (the kit switch's options).
- `withAll` deleted (only the old row and the Sheet used it). `moreFiltersOpen` state, the `<MoreFiltersSheet>` render and the `MoreFiltersSheet` function (108 lines) deleted. `activeFilterCount` replaced by `reviewFilterCount`.
- The second line keeps only "N selected / Clear Selection" (row selection, unchanged) and `BulkActionsBar`; the view toggle left it. `selectedIds` is untouched, so the ticked rows stay shared by the three views.

Decisions applied exactly as given:
- Rating limits kept `min 0`, `max POINTS_MAX` (10), `step 0.1` (not the brief's 0 to 5 / 0.5).
- "Clear filters" resets the nine values and the page; it keeps the sort and the page size and the ticked rows.
- "Clear Selection" stays as it is.
- Saved views menu kept exactly (`SavedViewRow`, `SaveCurrentView`, `applySavedView`, `savedViewsOpen`, the POST body untouched).
- Source pins kept: `module-panels.test.tsx:70-76`, the `onLock=` ... `onDelete=` wiring, `SavedViewRow`'s `border-b bg-destructive/5 p-2 last:border-b-0`, the `<DatePicker` / `<LabelledDate` counts (3 and 6), no `type="date"`.

**The pause on the two rating boxes (local, kit untouched):** new `useSettledText(committed, commit, delay = 400)` at :234-264 (used at :754-755), the same idea as `ListSearch`. The box shows every keystroke at once and the button counts it at once; `shared.rating_min` / `rating_max` (and so the request) change only after 400 ms of quiet. A value changed from outside (a saved view) shows at once; `reset()` (used by "Clear filters") empties the box and drops a pending commit. Typing 3.5 is ONE request, and the half-typed 3 is never sent (pinned).

## 2. Not converted

Nothing of my part is left. Not mine, left to F3b / the lead: the five tabs' `TabFilters` (`performance-tabs.tsx`), the 9-Box toggle, the Hiring team panel row.

## 3. Files

Changed (g2gv0):
- `components/domain/talent/performance/performance-center.tsx` (CRLF, in-place hunks; whitespace-insensitive diff +135 / -219)

Created (g2gv0, LF):
- `lib/talent/finish-r2-filters-f3a.test.tsx` (19 tests)

Created (scratch, not in a repo): `...\scratchpad\r2\F3a\F3a_apply.py` (the byte-edit script), `F3a_run2.txt`, `F3a_run3.txt`, `F3a_run4.txt`, `F3a_tsc.txt`, `F3a_tsc2.txt`, and this report. hp_erp: nothing. No existing test file was changed (none pinned the old Reviews filter markup; `finish-ui-t3a-center.test.tsx` and the others stayed green untouched).

## 4. Commands run and pass counts (all from `C:/Users/MILAN/Downloads/g2gv0`, one process at a time)

- `node --import tsx --test lib/talent/finish-r2-filters-f3a.test.tsx`: first run 16 pass / 3 fail (my test's own selectors: Escape did not close a product Select in the fake DOM; the row checkbox is a native `input[type=checkbox]`, not a Radix button); after fixing the test: **19 tests, 19 pass, 0 fail** (about 54 s).
- `node --import tsx --test --test-concurrency=1 lib/talent/finish-ui-t3a-center.test.tsx lib/talent/closure-fe1-lifecycle.test.tsx lib/talent/closure-fe2-red-tint.test.ts lib/talent/closure-fe2-performance-dates.test.tsx lib/automation/module-panels.test.tsx lib/fields/unslop-design.test.ts`: **72 tests, 19 suites, 72 pass, 0 fail** (112 s).
- `node --import tsx --test --test-concurrency=1 lib/talent/my-self-review.test.tsx lib/talent/my-performance-screen.test.tsx` (the two other tests that import the center): **151 tests, 151 pass, 0 fail** (71 s).
- `node node_modules/eslint/bin/eslint.js components/domain/talent/performance/performance-center.tsx lib/talent/finish-r2-filters-f3a.test.tsx`: exit 0, no output.
- `node node_modules/typescript/bin/tsc --noEmit -p tsconfig.json` (full project, 73 s and 154 s, run before and after the test file existed): 21 errors, **none in `performance-center.tsx`, `filter-state.ts`, `dashboard-filters.tsx` or my test**. All 21 are in other sessions' files or stale generated types: `.next/types/validator.ts` and `.next/dev/types/validator.ts` (8), `components/domain/help-guides/help-guide-registry.test.tsx` (1), `components/domain/hrms/hrit/leave-management/leave-configuration/components/LeaveTypesTab.tsx` (1), `lib/signals/outreach-*.ts(x)` and `lib/signals/signal-parts.test.tsx` (11; the Outreach region filters of the CRM session).
- Python byte check of `performance-center.tsx` after the edit: CRLF 3199, bare LF 0, no BOM. No `text-[..px]`, `bg-destructive/NN`, `type="date"`, `<DatePicker`, `<LabelledDate` in the added lines.

## 5. What the new test pins (`lib/talent/finish-r2-filters-f3a.test.tsx`)

- The row: one group "Review filters"; order search, Department, Manager, Status, "More filters"; each dropdown named by its label and written above; first option "All"; no "All Departments / All Managers / All Status"; no "Clear filters" and no count on a quiet page; the initial request is exactly the base params.
- No Sheet: nothing open on the first look, only the popover after the click, no button inside it, no "More Filters" / "Apply Filters" / "Reset all" / "Min rating" / "Overdue reviews only" on the page, none of `MoreFiltersSheet`, `Apply Filters`, `Reset all`, `moreFiltersOpen` in the source.
- "More filters": labels Stage, Job role, Rating from, Rating to, Overdue only; options; the rating limits (0, `POINTS_MAX`, 0.1); each choice reaches the request at once with no Apply; the button's name says "More filters, N applied" (1, 2, 3, back to 2); choosing "All" again takes the param away; "Clear filters" appears when a row dropdown is on and the popover count ignores row dropdowns.
- Pauses: 3 then 3.5 = one request with `rating_min=3.5`, the count updates at once; the search typed as "a", "as", " asha " = one request `search=asha`.
- Clear filters: all nine values on gives exactly `cycle_id, search, department_id, manager_id, status, stage, jobrole, rating_min, rating_max, overdue_only=1, sort_by, sort_dir, page, per_page` (the same names and values as before); one click gives one request with only the base params, empties the search box, shows "All" in the three dropdowns, resets the popover's fields, drops the count and the button; it keeps the sort (`employee`) and the page size (50), goes from page 2 to page 1; it drops a rating still being typed (no request ever carries it); it keeps the ticked rows.
- Saved views: "Saved views" (not "Saved Views") is in the row; it opens, lists the server's view and the save form; applying a view sets the row, the numbers too (the rating box shows 3, the count says 2 applied), with ONE request carrying exactly its filters; saving posts `{ name, tab: 'reviews', is_shared: false, filters: { department_id, overdue_only, rating_min } }`.
- View switch: inside the row, three buttons with `aria-pressed`, no Title Case icon buttons; the board is asked with the same params as the list plus `column_limit=50`; the ticked row survives the switch both ways.

## 6. Anything I saw and did not fix

1. `SavedViewRow` and `SaveCurrentView` still use `text-[10px]` / `text-[11px]`, and the KPI card subtitle uses `text-[10px]` (old code; the brief says move the menu, not restyle it). A later clean-up, but `SavedViewRow`'s red tint is source-pinned by `closure-fe2-red-tint.test.ts`.
2. `usePerformanceReviews.load` (and the sibling hooks) has no guard against an older, slower answer arriving last. The pause removes it for typed numbers and the search; fast dropdown changes can still race.
3. `useSettledText` is local to `performance-center.tsx`. If other Talent screens want a paused number box, it belongs in the kit (the lead owns it); no kit change is needed for this track.
4. The Saved views panel is still a hand-made popover (a fixed backdrop and an absolute panel, not Radix). It works inside the row (`relative` wrapper), and the brief said keep it exactly.
5. In the fake browser, Escape did not close the product `Select`'s list (my test closes it by choosing "All"). I did not look into whether that is the fake DOM or the component.
6. Words that changed on this tab, for the lead's release note: "Saved Views" -> "Saved views"; "Employee List / Review Board / Cycle Timeline" -> "Employee list / Review board / Cycle timeline"; "Min rating / Max rating" -> "Rating from / Rating to"; "Overdue reviews only" -> "Overdue only"; "All Departments / All Managers / All Status" -> "All".
