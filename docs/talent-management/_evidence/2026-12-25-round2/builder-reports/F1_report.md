# F1 report: filters on the Dashboard, Recruitment, Candidate assessments and the interview drawers

Builder F1, Talent round 2, 25 Dec 2026. Stopped early on the lead's SAFE STOP message: ONE screen is converted (the Dashboard); the other three are untouched. Front end only (`C:\Users\MILAN\Downloads\g2gv0`). No git write command was run, no agent started, nothing outside the brief touched.

## 1. Converted screens (done, tests green)

### Talent Dashboard (`components/domain/talent/dashboard/talent-dashboard.tsx`, `hooks/use-talent-dashboard.ts`)
- **Before (pattern):** Department and Center selects (aria-label "Filter by department" / "Filter by center") and a From / To `DatePicker` popover behind a date-range button, in the header beside the title; "Reset filters" only inside a "..." menu ("Dashboard actions"), which also held "Refresh data".
- **After:** the title block (title, description, a new "Period: 1 Dec - 31 Dec 2026" line `data-testid="talent-period"`, the `talent-center-note`) and, below it, ONE kit row `DashboardFilters` (`talent-dashboard.tsx:382`, `ariaLabel="Talent dashboard filters"`):
  - `fields` (`:385`, `:394`): **Department** (`selectField`, `empty: 'all'`, disabled while the options load) and **Center** (`selectField`, `empty: 'all'`; still disabled when the organisation has no centers, first option "None set up" via `allLabel`, the reason in `title`, so `trigger.closest('[title]')` still finds it; the control stays mounted and focused while `keepPreviousData` refetches; the `talent-center-note` is unchanged). Their accessible names are now "Department" and "Center".
  - `more` (`:408`, `:412`): **Period from** and **Period to** (`moreDate`). See decision 1 below: they are EMPTY while the page shows this month.
  - `canReset={filtered}`, `onReset={resetFilters}` (`:416`): "Clear filters" is drawn only while a department, a center or another period is chosen. The "..." menu is gone.
  - `trailing`: a **Refresh** button (the menu would have held only "Refresh data" once the reset left it).
  - The "a range cannot run backwards" rule is kept: `changeFrom` / `changeTo` (`:350`, `:354`) carry the other end along, exactly as the DatePicker handlers did; an emptied date goes back to this month's own start or end.
  - `departmentOptions` and `centerOptions` no longer carry an "All" entry (the kit adds it); `TARGET` map and the `TALENT_ONBOARDING_ACCESS_LINK` import are untouched (`lib/platform/registry-onboarding.test.tsx:89-92` green).
- **Hook (`hooks/use-talent-dashboard.ts`, only because the default period was private to it):** `DEFAULT_RANGE` (`:63`); the hook now also returns `filtered` (`:138`: department, center or period differs from the way the page opens) and `defaultRange` (`:143`). Request params, query key and `resetFilters` are unchanged.
- **Imports removed** (no longer used): `Select`, `DatePicker`, `Popover*`, `DropdownMenu*`, `MoreHorizontal`, `Calendar`, `RotateCcw`, `toDateParam`.

### Decisions and things I want the lead to know (Dashboard)
1. **The period fields sit empty until somebody changes them.** The dashboard always has a period (this month), and the kit counts every filled date as "on", so real dates would have put a permanent "More filters, 2 applied" on a pristine page while "Clear filters" is (correctly) not drawn. So an empty date means this month's own start / end (hover text on each field says so), the count and "Clear filters" agree, and the period actually in force is always said in words under the title ("Period: ..."), so it is never hidden. Wart: choosing exactly the default date blanks the field again (the value is the default). **If you prefer real dates in the popover**, the smallest kit change is an optional `defaultValue` on the date / number `MoreFilterField` that `moreFilterActive` ignores; then I would pass real dates.
2. Header layout changed from "title left, filters right (xl)" to "title block, then the row", because the kit row is a full-width row (as on the Capability dashboard).
3. Refresh is a plain button in `trailing`, not a menu item.

### Tests for the Dashboard
- `lib/talent/finish-ui-t1-dashboard.test.tsx` (CRLF, 0 bare LF): "Filter by center" -> "Center" (11 places) and the negative check "Filter by location" -> "Location" (1 place). Nothing else changed; every behaviour test (request params, kept mounted while refetching, "None set up" with the reason, the note) is as it was and passes.
- NEW `lib/talent/finish-r2-filters-f1.test.tsx` (LF, 6 tests, Dashboard only): the row is one labelled group with Department and Center named by their label and Refresh at its right end; no Clear filters and "More filters" without a count while nothing is changed; the period in words and the two empty "Period from / Period to" dates in the popover; a chosen date is sent, counts ("More filters, 1 applied"), shows Clear filters, and Clear filters brings this month back; a From after To carries To along; a department is sent as `department_id`, shows Clear filters and Clear takes it off; no "Filter by", "Reset filters", "Dashboard actions" or "Refresh data" left in the page.

## 2. Not converted / left exactly as it was
Every file below is byte-identical to what it was when I started (none was edited; `git status` shows `recruitment-center.tsx` clean).
- **Recruitment** `components/domain/talent/recruitment/recruitment-center.tsx` (all tabs: Requisitions, Job openings, Interviews, Offers, Candidates): NOT converted, NOT touched.
- **Candidate assessments** `components/domain/competency/cm-candidate-assessments.tsx`: NOT touched by me (its "M" in git status is builder B's uncommitted work).
- **Interview panel / feedback drawers** `components/domain/talent/recruitment/interview-tools-drawer.tsx`: NOT touched by me (its "M" is H-B1's work).
- Helper `lib/talent/recruitment-bulk-kit.ts` and these tests, all untouched: `finish-fe3a-consent`, `recruitment-bulk-screen`, `recruitment-hiring-stages-board`, `closure-fe1-recruitment-screen`, `finish-fe3a-interview-cancel`, `finish-ui-t1-recruitment-default`, `closure-fe1-interview-tools`, `lib/competency/cmB-candidate-assessments-home.test.tsx`, `lib/talent-recruitment-screen.test.tsx`, B's `finish-r2-assessment-screen.test.tsx`. They still pin the old markup of screens that still HAVE the old markup, so they stay green together.

### What is prepared for whoever finishes F1 (nothing of it is applied)
In `...\scratchpad\r2\F1\`: `F1_edit.py` (exact-string edits that keep CRLF), `F1_range.py` (replaces a line range after checking its first and last line), `F1_spec_rc_ranges.txt` (the two big `recruitment-center.tsx` blocks as they are TODAY: the old top search block, lines 801-826, removed; the Candidates filter bar, lines 860-1015, replaced by one `DashboardFilters` with search "Search candidates..." / aria-label "Search candidates", fields Job, Stage, Source, Recruiter, more Location, Tag, Consent (only when `consent.known`), `trailing` = `SegmentedControl` Kanban / Table / Calendar, Clear = the old clear handler). It is valid only while `recruitment-center.tsx` is unchanged: run `python F1_range.py F1_spec_rc_ranges.txt` BEFORE the small hunks, because the line numbers are the original ones.
The small hunks still to write (from my reading, all designed): imports (add `DashboardFilters`, `SegmentedControl`, `choicesOf`, `countActive`, `moreSelect`, `selectField`; drop `Filter`, `Search`, `LayoutGrid`, `List`, `CalendarDays`, `Input`, `Select`); module constants `JOB_STATUSES`, `INTERVIEW_STATUSES`, `OFFER_STATUSES`, `CANDIDATE_VIEWS`; `activeFilterCount = countActive([...])`; `clearCandidateFilters()`; a `tableFilters(statuses?)` helper after `tabs` that draws `DashboardFilters` with the shared `searchQuery` (placeholders and aria-labels exactly as today: "Search requisitions on this page…", "Search interviews…", ...) and a Status `selectField` (empty `''`) for Job openings / Interviews / Offers; one `{activeTab === 'x' && tableFilters(...)}` line above each tab's table (Requisitions: first child of its fragment).
Tests that will need the matching update when it is done (found by grep, not changed): `finish-fe3a-consent` (the Consent box moves into the "More filters" popover as a native select; "Clear N filters" / "No filters" -> "Clear filters" / not drawn), `recruitment-bulk-screen` ("Filter by tag" -> More filters; "Filter by recruiter" -> "Recruiter", options start with "All"; "Clear 1 filter"), `recruitment-hiring-stages-board` (lines 100 and 147: "Filter by stage" -> "Stage", first option "All"), `closure-fe1-recruitment-screen:63` and `finish-fe3a-interview-cancel:277-278` ("Filter by status" -> "Status", "All statuses" -> "All"), `closure-fe1-interview-tools:75,90` (names), `finish-r2-assessment-screen.test.tsx:353-356` (B's: after the assessments search moves onto the kit's 300 ms `ListSearch`, the screen's own 250 ms debounce effect adds to it, so the wait after typing must grow from 400 ms to about 800 ms), and `recruitment-bulk-kit.ts` (`choose` / `optionsOf` keep working for the dropdowns in the row; add a `chooseMore` for the native selects inside the popover, as `lib/dashboard-kit/filter-row.test.tsx:88-117` drives it).

## 3. Seen and not fixed
- The plan line says "Requisitions = search + Status", but Requisitions has no status filter today and its list is a server page of open / awaiting-approval requisitions only; a client-side status filter on one page of 10 would mislead. I would convert it as search only (the brief's own wording points the same way).
- Kit edge, `isAll` in `lib/talent/filter-state.ts`: a data-derived option whose value is literally "all" / "All" (a tag, job or location with that exact name) reads as "no filter". Unlikely; not touched (lead's file).
- `cm-candidate-assessments.tsx` keeps `bg-destructive/10` on its error strip (outside `components/domain/talent`, so `closure-fe2-red-tint` does not scan it); not mine to change in this round.

## 4. Files
**g2gv0 changed**
- `components/domain/talent/dashboard/talent-dashboard.tsx` (CRLF kept, 630 CRLF / 0 bare LF)
- `hooks/use-talent-dashboard.ts` (CRLF kept, 155 / 0)
- `lib/talent/finish-ui-t1-dashboard.test.tsx` (CRLF kept, 501 / 0)

**g2gv0 created**
- `lib/talent/finish-r2-filters-f1.test.tsx` (LF)

**hp_erp:** nothing changed or created.

**Scratch only** (`...\scratchpad\r2\F1\`): `F1_edit.py`, `F1_range.py`, `F1_spec_hook.txt`, `F1_spec_dashboard.txt` (both applied), `F1_spec_rc_ranges.txt` (NOT applied), `F1_tsc.txt`.

## 5. Commands and counts (all from `C:/Users/MILAN/Downloads/g2gv0`, one test process at a time)
1. `node --import tsx --test --test-concurrency=1 lib/talent/finish-r2-filters-f1.test.tsx lib/talent/finish-ui-t1-dashboard.test.tsx`: first run 38 pass / 1 fail (my own new assertion expected a year on the first date of the period label; the label is "5 May - 31 Dec 2026"; the test was wrong, not the screen, fixed).
2. `node --import tsx --test --test-concurrency=1 lib/talent/finish-r2-filters-f1.test.tsx`: **6 / 6 pass** after the fix; `finish-ui-t1-dashboard.test.tsx`: **33 / 33 pass** (the 38 above).
3. `node --import tsx --test --test-concurrency=1 lib/platform/registry-onboarding.test.tsx lib/talent/closure-fe2-red-tint.test.ts lib/talent/my-talent-dashboard.test.tsx lib/talent/finish-ui-t1-recruitment-default.test.tsx lib/talent/closure-fe1-recruitment-logic.test.ts lib/fields/unslop-design.test.ts`: **67 / 67 pass**.
4. `node node_modules/eslint/bin/eslint.js components/domain/talent/dashboard/talent-dashboard.tsx hooks/use-talent-dashboard.ts lib/talent/finish-ui-t1-dashboard.test.tsx lib/talent/finish-r2-filters-f1.test.tsx`: exit 0, no output.
5. Not run (screens not converted, files not changed): `recruitment-bulk-recruiter`, `cmB-assessment-workspace`, the Recruitment / assessment / drawer tests above.
6. Type check: see the last line of this file.

**Type check:** `node node_modules/typescript/bin/tsc --noEmit -p tsconfig.json` (run once, in the background, under a 170 s limit, output in `F1\F1_tsc.txt`): 21 errors in the whole repo, **none in a file of mine** (`talent-dashboard.tsx`, `use-talent-dashboard.ts`, `finish-ui-t1-dashboard.test.tsx`, `finish-r2-filters-f1.test.tsx`); the ones I saw are in `.next/types/validator.ts` and in other sessions' files, under the plan's baseline of 23.
