# F2 report: one filter row on Mobility, Onboarding and Offboarding (25 Dec 2026)

Front end only (`C:\Users\MILAN\Downloads\g2gv0`). No git write command was run. No back-end file, no `routes/api.php`, no kit file (`dashboard-filters.tsx`, `list-search.tsx`, `filter-state.ts`) was touched. Safe stop respected: every file below is either fully converted or untouched; nothing is half done.

## 1. Converted screens (done, tests green)

| Screen | Before (pattern) | After (the kit's `DashboardFilters`) | File:line (new code) |
|---|---|---|---|
| Mobility, Overview + Internal jobs tabs | borderless "Department: All" selects, a disabled Business Unit, a second row with a hand-made search + a hand-made table/board/timeline toggle + the sort, "Clear N Filters" / "No Filters" always drawn, a permanently disabled "Save View", Grade with its own "i" popover | ONE row: `search` (Search jobs, server side, sent once typing pauses), `fields` = Department, Center, Status, `more` = Grade, Job type, `trailing` = `SegmentedControl` (Table / Board / Timeline) + the "Sort by" menu. Business Unit and Save View deleted. Center keeps value = center NAME, the "(not a configured center)" marker, and the disabled-with-reason state (allLabel "None set up", reason in the title). Every change (and the search) now sends `page=1` | `mobility-center.tsx:142-187` (switch options, status choices, `WithCenters`, `centerFilterChoices`), `:1151-1160` (Grade choices, count, `clearJobFilters`), `:1368` (the row); the list header (`h2` + count) is just below it |
| Mobility, "Internal jobs" for an employee (`my-internal-jobs.tsx`) | a visible-label search box + a Department select + a "Clear the search and department" button in the empty state | `search` (client side, filters after a 300 ms pause) + `fields` = Department (first option "All"); the empty-state Clear button is gone, the kit draws "Clear filters" | `my-internal-jobs.tsx:167` |
| Onboarding, Preboarding task table | Category + Owner selects named "Filter by ...", a "More filters (n)" button opening a Sheet (Owner, Status, Due from/to, Overdue tasks only, Reset all / Apply filters, draft state), a "Clear filters" button, a second "Clear filters" in the table's empty state | `fields` = Category, Owner; `more` = Status (native select), Due from, Due to (`moreDate`), Overdue only (`moreToggle`), each applied at once and resetting the task page; one Clear. The Sheet component `TaskFiltersSheet` and its `TaskMoreFilters` draft type are deleted (the state type is now a small local interface) | `onboarding-center.tsx:140-152` (state type), `:440-455` (clear, count, `changeMore`), `:694` (the row) |
| Onboarding, journey list sheet (opened by the header search + Enter and by the key figures) | hand-made search (a request per keystroke) + two unlabelled selects | `search` + `fields` = Stage, Status; NO `more` (rule 7, it is inside a Sheet); Clear resets search, Stage, Status | `onboarding-sheets.tsx:972` |
| Onboarding, Probation tab | search (per keystroke) + "Filter by decision" + "Filter by due date" selects | `search` (Search hires) + `fields` = Decision; `more` = Due date (first option "Any due date"); the count strip (`GlanceStrip`) is kept and sets the same Decision | `onboarding-tabs.tsx:71` (due-date choices), `:307` (the row) |
| Onboarding, Timeline tab | the kit `SegmentedControl` at the left of the panel | the same `SegmentedControl` in `trailing` of a row with no filters (right end, like every other view switch) | `onboarding-tabs.tsx:496` |
| Offboarding, Exit Cases (and the other three tabs) | search (per keystroke) + a "Filters (n)" button opening the "Refine Exit Cases" Sheet (Department, Exit reason, Exit type; Reset / Apply), a permanently disabled "Saved views", a hand-made "Clear Filters", eight status pills, the view switch; Export CSV in the page header | ONE row under the tabs: `search` (debounced), `fields` = Department, Exit reason, Exit type, Status (the eight pills are its choices, same values the server gets, "Withdrawn" included); `trailing` = the existing List / Board / History `SegmentedControl` (Exit Cases tab only) + the Export CSV button. The key figures still toggle the Status (and Exit type) value and the dropdown shows it. The Refine sheet, `filtersOpen`, "Saved views", the pills and the old Clear are deleted. List, Board, History and the export still share `currentCaseFilters`; "Showing N of M" is kept | `offboarding-center.tsx:124` (status choices), `:274-284` (count, clear), `:1002` (the row) |

Words that changed on the screens (so the sweep reads the same everywhere): first option of every dropdown is "All" (was "Department: All", "All departments", "All Reasons", "All Types", "All tasks", "All owners", "All Stages", "All Statuses", "All decisions"); Mobility "Location" is now "Center"; "Filter by X" aria-names are now the field's own name ("Category", "Owner", "Decision"); the Mobility view buttons read "Table / Board / Timeline" (were lowercase "table / board / timeline"). Kept on purpose: "Any due date" (Probation) and "None set up" / "None recorded yet" for an empty Center / Grade / Job type.

Behaviour kept (proved by tests): the request parameters for the same choices (Mobility: `department` id, `location` = center name, `grade`, `job_type`, `status`, `search`, "All" for what is not chosen; Offboarding: `search`, `department_id`, `exit_reason`, `exit_type`, `status` incl. `Withdrawn`; Onboarding tasks: `category`, `owner_id`, `status`, `due_from`, `due_to`, `overdue_only=1`; journeys: `search`, `stage`, `status`; probation: `search`, `confirmation_status`, `due_in_days`), the page reset, `?action=create-job` / `?action=create-case` / `?action=new-journey`, the transfer drawer, the job panel, the board and timeline views, the CSV export.

## 2. Not converted / left as it was (and why)

1. **The five other Mobility tabs (Applications, Transfers, Promotions, Succession Plans, Talent Pools): left exactly as they were.** The brief says they have "a labelled Search + Department with Clear only in the empty state". They do not: in `mobility-center.tsx` (lines ~2208-2650) these tabs have NO filter control at all (read in source; also no `Search`, `Department` select or `Clear` anywhere in them), and their service calls send only `page` (`mobilityService.getApplications({ page })`, etc.). What the explorer described is `my-internal-jobs.tsx`, which IS converted. Adding Search + Department there would be a new feature (server parameters on five endpoints, or a filter over one server page that would mislead), not a conversion, so I did not invent it. If the owner wants those filters: back end first (`search`, `department_id` on `/mobility/applications|transfers|promotions|successions|pools`), then one more row in the same shape (`search` + `fields` = Department).
2. **The header search "Search hires" of Onboarding** (`onboarding-center.tsx`, the Input with `onKeyDown` Enter): left as it is. It is a launcher (Enter opens the journey sheet with the text), not a list filter, and not a hand-made copy of the sheet's row: the sheet now has the real search, seeded from it.
3. **Preboarding has no search box** (the tab never had one; `taskSearch` state is vestigial: nothing sets it, only the old Clear emptied it). I did not add a box and left the state alone.
4. **`mobility-fields.tsx`** (not in my list): `locationFilterOptions` and `gradeFilterOptions` are unchanged and still used (the screen takes their options minus the "All" entry and the "Location: " / "Grade: " prefix, so the "G2 - Executive" and "(not a configured center)" texts have one source).

## 3. Decisions and things the lead should know

- **Grade explanation (Mobility).** The "What is Grade?" popover that sat beside the Grade filter cannot live inside the kit's "More filters" field. Its sentence (`GRADE_HELP`) is now the Grade field's `title` (hover); the "What is Grade?" button in the table's column header stays (one click). When the list is empty (the empty state replaces the table) only the title remains. Say if the owner wants it somewhere more visible.
- **Page reset on Mobility.** Before, only a tab change and the old Clear button reset the page; a dropdown or the search did not. Now every change sends page 1 (for page 1 the request is identical to before).
- **Onboarding Owner.** The old Sheet had a second "Owner" select that was combined with the row's (`taskOwner === ALL ? moreFilters.owner_id : taskOwner`). There is one Owner dropdown now (the row's); the request is the same (`owner_id`).
- **Journey sheet Clear** resets what its row shows (search, Stage, Status). A key-figure drill that also sets joining dates, `probation_due`, `department_id` or `confirmation_status` keeps those (the sheet title names the figure); the old sheet had no Clear at all.
- **Offboarding row on all four tabs.** As before, the search and filters apply on Clearance Tracker, Exit Interviews and Reports too (they read the same filtered `cases`); the view switch is Exit Cases only. The Status dropdown is now visible there, so a status set by a key figure is never hidden. Department and Exit reason lists show only "All" until the server's filter options arrive (they were hidden until then).
- **Export CSV** moved from the page header into the row (as the brief says); "Create exit case" stays in the header.
- **Kit asks:** none. `fields={[]}` with only `trailing` works for the Timeline row.
- **Not run:** a browser, `next dev`, the whole suite. `lib/platform/registry-onboarding.test.tsx` and `lib/automation/module-panels.test.tsx` do not read any of my files and were not run (not mine to edit either).
- Seen, not fixed: `mobility-center.tsx` and `offboarding-center.tsx` still carry old `text-[10px]` sizes and `font-bold` weights outside the filter row (not part of this sweep); a blank line is left at the end of `offboarding-center.tsx` where the sheet was; `loadingFilters` / `filtersOptions` in Offboarding are unchanged.

## 4. Tests

Changed only where they pinned the old filter markup (what each still proves is unchanged: the request params, the page reset, the rows shown):

| Test file | What changed and why |
|---|---|
| `lib/talent/finish-ui-t2-mobility-screen.test.tsx` | the "filters" block: Location -> Center (options without the "Location: " prefix), Grade is read from "More filters" (native select, "G2 - Executive" kept, the explanation is on the field, one "What is Grade?" button), "Clear N Filters" / "No Filters" -> "Clear filters" drawn only while filtered, `board` / `timeline` buttons -> `Board` / `Timeline`; the disabled-with-reason Center now also says "None set up" |
| `lib/talent/finish-ui-t2-helpers.test.ts` | source regexes: the count pin is now `countActive([search, filterDept, ...])`; one new test that the file has the kit row and no Business Unit / Save View / "No Filters" / old search box |
| `lib/talent/my-mobility-screen.test.tsx` (mixed line endings, only CRLF lines edited) | search waits for the 300 ms pause; the box is named by `aria-label` (no visible label); Clear is "Clear filters" from the row, not the empty state; Department's first option is "All"; "back on the jobs" checks the search box |
| `lib/talent/my-mobility-design.test.ts` | the screen is now made with `DashboardFilters` (its Select and search box) instead of `<Select` / `<Input` |
| `lib/talent/finish-ui-t4-screen.test.tsx` | aria-names `Category`, `Owner` replace `Filter by category`, `Filter by owner` |
| `lib/talent/finish-ui-t1-offboarding-screen.test.tsx` | the status pills ("Clearance", "Closed") are chosen in the Status dropdown (helper `choose`); header note |
| `lib/talent/finish-fe3b-offboarding-withdrawn.test.tsx` | the "Withdrawn" pill is now the "Withdrawn" option of Status (still asserts `status=Withdrawn` is sent); the view buttons are found by the switch's label, not by `div.ml-2` |
| NEW `lib/talent/finish-r2-filters-f2.test.tsx` (9 tests) | Mobility overview, Offboarding exit cases, Onboarding Preboarding / journey sheet / Probation: the row's labelled dropdowns and search, Clear only after a filter is set and clearing search + dropdowns + More filters, a More filters field applying at once and counting ("More filters, 2 applied"), no request per keystroke, the same request params, no "Save View" / "Saved views" / "No Filters" / "Business Unit" / "Refine Exit Cases" / "Apply filters" / "Reset all" / "Filters" button, a key figure still toggling Status and showing it |

Not edited (still green): `closure-fe1-lifecycle.test.tsx`, `closure-fe2-journey-employee.test.tsx` (its regexes on `onboarding-center.tsx`, lines 326-340, pass), `lifecycle-screens.test.ts`, `closure-fe2-red-tint.test.ts`.

### Commands run (all from `C:\Users\MILAN\Downloads\g2gv0`)

1. `node --import tsx --test lib/talent/finish-r2-filters-f2.test.tsx lib/talent/finish-ui-t2-mobility-screen.test.tsx lib/talent/finish-ui-t2-helpers.test.ts lib/talent/my-mobility-screen.test.tsx lib/talent/my-mobility-design.test.ts lib/talent/finish-ui-t4-screen.test.tsx lib/talent/finish-ui-t1-offboarding-screen.test.tsx lib/talent/finish-fe3b-offboarding-withdrawn.test.tsx lib/talent/closure-fe1-lifecycle.test.tsx lib/talent/closure-fe2-journey-employee.test.tsx lib/talent/lifecycle-screens.test.ts lib/talent/closure-fe2-red-tint.test.ts lib/fields/unslop-design.test.ts` -> **227 tests, 55 suites, 227 pass, 0 fail** (59 s).
2. Other tests that mount these screens plus the lead's kit tests: `node --import tsx --test lib/talent/offboarding-notice-screen.test.tsx lib/talent/finish-fe3b-mobility-critical.test.tsx lib/talent/mobility-grade-ladder.test.tsx lib/talent/closure-fe2-successor.test.tsx lib/talent/finish-fe3b-onboarding-owner.test.tsx lib/talent/finish-fe3b-onboarding-policies.test.tsx lib/talent/closure-fe2-journey-employee-screen.test.tsx lib/talent/finish-lead-journey-location-text.test.tsx lib/talent/lifecycle-dialogs.test.tsx lib/talent/my-talent-dashboard.test.tsx lib/talent/finish-ui-t4-words.test.ts lib/talent/filter-state.test.ts lib/dashboard-kit/filter-row.test.tsx` -> **158 tests, 32 suites, 158 pass, 0 fail** (45 s).
3. `node node_modules/eslint/bin/eslint.js` on the 14 files listed in section 5 -> no output (0 errors, 0 warnings).
4. `node --max-old-space-size=4096 node_modules/typescript/bin/tsc --noEmit -p tsconfig.json` (full, 1 min 41 s) -> 21 `error TS` lines, **none in a file of F2**: `.next/types/validator.ts` (6) and `.next/dev/types/validator.ts` (2), `components/domain/help-guides/help-guide-registry.test.tsx` (1), `components/domain/hrms/hrit/leave-management/leave-configuration/components/LeaveTypesTab.tsx` (1), `lib/signals/outreach-filters-companies.test.tsx` (2), `outreach-filters-model.test.ts` (3), `outreach-filters-people.test.tsx` (2), `outreach-model.ts` (3), `signal-parts.test.tsx` (1).
5. Line endings checked with Python bytes after every edit and again at the end: every CRLF source and test file has 0 bare LF; `my-mobility-screen.test.tsx` still has its original 31 bare-LF lines (lines 482-505, 518-524, untouched); the LF files stayed LF; the new test is LF.

(The first runs of single files during the work: `finish-ui-t2-mobility-screen` 30/30, `finish-ui-t1-offboarding-screen` + `finish-fe3b-offboarding-withdrawn` 40/40, the Onboarding group 90/90, the new test 9/9, all before the two final runs above.)

## 5. Files

Front end `C:\Users\MILAN\Downloads\g2gv0`, changed:
- `components/domain/talent/mobility-succession/mobility-center.tsx`
- `components/domain/talent/mobility-succession/my-internal-jobs.tsx`
- `components/domain/talent/onboarding/onboarding-center.tsx`
- `components/domain/talent/onboarding/onboarding-sheets.tsx`
- `components/domain/talent/onboarding/onboarding-tabs.tsx`
- `components/domain/talent/offboarding/offboarding-center.tsx`
- `lib/talent/finish-ui-t2-mobility-screen.test.tsx`
- `lib/talent/finish-ui-t2-helpers.test.ts`
- `lib/talent/my-mobility-screen.test.tsx`
- `lib/talent/my-mobility-design.test.ts`
- `lib/talent/finish-ui-t4-screen.test.tsx`
- `lib/talent/finish-ui-t1-offboarding-screen.test.tsx`
- `lib/talent/finish-fe3b-offboarding-withdrawn.test.tsx`

Front end, created:
- `lib/talent/finish-r2-filters-f2.test.tsx`

Deleted files: none (inside the changed files these pieces are gone: `TaskFiltersSheet` and `TaskMoreFilters` in `onboarding-sheets.tsx`; `LocationFilter`, `CenterLocationFilter`, `LocationSelect`, `optionsFor` in `mobility-center.tsx`; the "Refine Exit Cases" sheet, `filtersOpen`, "Saved views", the status pills in `offboarding-center.tsx`).

Back end `C:\Users\MILAN\Downloads\hp_erp`: none. `routes/api.php` hunks: none.

Scratch (outside the repos), `...\scratchpad\r2\F2\`: `F2_edit.py` (the CRLF-safe edit helper), `F2_*_edit*.py` (the one-off edit scripts), `F2_tsc.txt` (the tsc output).
