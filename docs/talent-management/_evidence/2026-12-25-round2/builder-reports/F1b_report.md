# F1b report: filters on Recruitment (every tab), Candidate assessments and the interview drawers

Builder F1b, Talent round 2, 26 Dec 2026. Front end only (`C:\Users\MILAN\Downloads\g2gv0`, branch milan1). No git write command was run, no agent was started, nothing of another session was opened for edit, the four forbidden files (`dashboard-filters.tsx`, `list-search.tsx`, `filter-state.ts`, `lib/platform/registry-onboarding.test.tsx`) were not touched. hp_erp: nothing changed (no `routes/api.php` hunks).

## 1. Converted screens (done, tests green)

All of them draw the kit's `DashboardFilters` (one row, labelled dropdowns, "Clear filters" only while something is on); the search is the kit's debounced `ListSearch` (300 ms).

1. **Recruitment > Requisitions** (`recruitment-center.tsx`, `tableFilters()` ~:498 and its call at the first child of the Requisitions fragment): `search` only, directly above the table, below the tabs and the figures. No Status dropdown (it has no status filter today and is a server page, so a status filter on 10 rows would mislead). Client-side filtering of the loaded page is unchanged; there is no "Showing N of M" today, so none was added. Placeholder "Search requisitions on this page…", aria-label "Search requisitions" kept.
2. **Recruitment > Job openings** (`tableFilters(JOB_STATUSES)`): search + Status (All, Open, Closed), placeholder "Search job openings…".
3. **Recruitment > Interviews** (`tableFilters(INTERVIEW_STATUSES)`): search + Status (All, Scheduled, Completed, Cancelled), placeholder "Search interviews…".
4. **Recruitment > Offers** (`tableFilters(OFFER_STATUSES)`): search + Status (All, Draft, Sent, Accepted, Declined, Expired), placeholder "Search offers…".
   - For 2-4: the old search above the KPI cards and the "Filter by status" select are deleted (range 801-826 of the original file). The search state is still ONE shared `searchQuery`; each tab draws its own row (a different slot of the tab panel, so a fresh `ListSearch` shows the shared value when a tab opens); the Status stays per tab (`tableStatusByTab`), so Cancelled chosen on Interviews never reaches Offers.
5. **Recruitment > Candidates** (`recruitment-center.tsx` ~:872-935, the old 155-line bar replaced): ONE `DashboardFilters` (`ariaLabel="Candidate filters"`): `search` placeholder "Search candidates..." and aria-label "Search candidates" exactly; `fields` = Job, Stage (stages + Rejected, with the organisation's own stage words), Source, Recruiter (with "No recruiter" = the unchanged `NO_RECRUITER` sentinel); `more` = Location, Tag and, only while `consent.known`, Consent (Not recorded, Recorded; read only, nothing sent); `trailing` = `SegmentedControl` Kanban / Table / Calendar (`CANDIDATE_VIEWS`, ariaLabel "Candidate view"). `canReset` / `clearCandidateFilters()` clear the search and every dropdown and More field, go to page 1 and drop the ticked rows; each change still goes through `afterFilterChange` (page 1, ticks dropped). Client-side filtering and the options derived from the loaded rows are unchanged. The old "Clear N filters" / "No filters" button and the hand-made view toggle are gone.
6. **Candidate assessments** (`components/domain/competency/cm-candidate-assessments.tsx` ~:410): search "Search candidate, email or position" (placeholder and aria-label as before) + Stage, Outcome, Position as `fields` (Position stays a dropdown), `ariaLabel="Candidate assessment filters"`; the old "Clear" button is gone; the server still filters (same params `search`, `status`, `outcome`, `job_id`, page reset by `filterKey`). `OUTCOMES` lost its "Any outcome" entry (the kit adds "All").
7. **Interview panel drawer, View Panels** (`interview-tools-drawer.tsx` ~:306): search "Search panels" + Status (All, Available, Active, Assigned, Inactive); **Feedback drawer, View Feedback** (~:432): search "Search feedback" + Status (All, Submitted, Approved, Draft, Rejected, Hired, with the old comment about 'Hired' kept). `search` + `fields` only, no `more` (Radix popover inside a Sheet fights the focus trap).

## 2. Not converted

- Nothing of the brief is left. Left on purpose (not filter rows): the search box inside the "Send assessment" dialog of `cm-candidate-assessments.tsx` (~:938) and the job-role search in `AssessmentRolePicker`.
- Requisitions has no Status (see 1.1); that is the brief's own instruction, not a gap.

## 3. Behaviour changes and decisions the lead should know

1. **The search is now sent after a 300 ms pause** on the four table tabs, Candidates, Candidate assessments and both drawers (it filtered on every keystroke before; the assessments report additionally keeps its own 250 ms debounce, so a server round trip comes about 550 ms after the last key). The kit sends the TRIMMED text, so "Kavya " now searches "Kavya".
2. **`countActive` is not used for the search text.** `countActive` reads the word "all" as "no filter", so a search for exactly "all" would have hidden the Clear button although the list was narrowed. The search is counted as `(searchQuery ? 1 : 0) + countActive([...dropdowns])` everywhere. (Same kit edge as in F1's report: a Job / Tag / Location literally named "All" reads as no filter; lead's file, not touched.)
3. **First option of every dropdown is now "All"** (was "All Jobs", "Stage", "Source", "Recruiter", "Any consent", "All statuses", "Any stage", "Any outcome", "Any position", "All panels"). Dropdown accessible names are now their labels: "Job", "Stage", "Source", "Recruiter", "Status", "Outcome", "Position"; Location, Tag and Consent are native selects inside the More filters popover.
4. **Two controls are now named "Recruiter"** on the Candidates tab when the bulk "Assign recruiter" dialog is open (the filter and the dialog's own select). In the real page that is harmless (the dialog is modal, the row behind it is inert). The test helper `choose` / `optionsOf` in `lib/talent/recruitment-bulk-kit.ts` now prefers the control inside an open dialog.
5. **Test-harness fact worth knowing:** the fake page flushes a React update only when a `k.tick()` wait ends. A debounce that is followed by a state change and then a second debounce (kit search 300 ms, then the assessments screen's own 250 ms) therefore needs TWO waits, not one longer one: B's pager test now waits `tick(400)` twice (800 ms in one `tick` fails: the second timer is only armed after the first wait ends). Real browsers are not affected.
6. The Escape-closes-the-whole-drawer trap of a product Select inside a Sheet (memory note `g2gv0-select-in-radix-dialog-escape-closes-it`) applies to the new Status dropdown exactly as it already did to the drawer's other selects: not changed, not made worse.

## 4. Files

**g2gv0 changed (CRLF files kept CRLF with 0 bare LF, LF files kept LF; checked with Python bytes)**
- `components/domain/talent/recruitment/recruitment-center.tsx` (CRLF, 1744 / 0)
- `components/domain/competency/cm-candidate-assessments.tsx` (CRLF, 1313 / 0)
- `components/domain/talent/recruitment/interview-tools-drawer.tsx` (CRLF, 524 / 0)
- `lib/talent/recruitment-bulk-kit.ts` (CRLF, 424 / 0): `selectorNamed` (dialog first), new `chooseMore`, `optionsOfMore`, `moreValue`, `moreFieldNames`, `closeMore` for the native selects of "More filters"
- `lib/talent/finish-fe3a-consent.test.tsx` (CRLF): the Consent field is driven in More filters ("All" first), "Clear 1 filter" / "No filters" -> "Clear filters", the search wait is 400 ms
- `lib/talent/recruitment-bulk-screen.test.tsx` (LF): "Filter by tag" -> More filters "Tag"; "Filter by recruiter" -> "Recruiter" (options start with "All"); "Clear 1 filter" -> "Clear filters"
- `lib/talent/recruitment-hiring-stages-board.test.tsx` (LF): "Filter by stage" -> "Stage", first option "All" (2 places)
- `lib/talent/closure-fe1-recruitment-screen.test.tsx` (LF): "Filter by status" / "All statuses" -> "Status" / "All"
- `lib/talent/finish-fe3a-interview-cancel.test.tsx` (CRLF): same, 2 places
- `lib/talent/closure-fe1-interview-tools.test.tsx` (LF): "Filter panels by status" / "Filter feedback by status" -> "Status" (the test still proves every filter and search box has an accessible name)
- `lib/talent/finish-r2-assessment-screen.test.tsx` (LF, B's file): the pager test waits twice 400 ms after typing in the search (see 3.5)

**g2gv0 created**
- `lib/talent/finish-r2-filters-f1b.test.tsx` (LF, 20 tests): Requisitions row (search only, placement below tabs / figures and above the table, debounce, Clear), Interviews / Job openings / Offers Status rows (options, narrowing, search + Status together, Clear), the shared search and per-tab Status, no old words on any of the five tabs (text and aria-labels), Candidates (fields where the brief puts them incl. Consent only when known, view switch, debounce and no request, ticked rows dropped by the search / a dropdown / More filters / Clear, Clear clears every control, "No recruiter" sentinel and Rejected stage), Candidate assessments (labelled dropdowns, options, server params for outcome and position, Clear filters), both drawers (search + Status only, no More filters, narrowing, Clear filters)

**Unchanged on purpose** (grep showed they still pass as they are): `finish-ui-t1-recruitment-default.test.tsx` (its probe is the Candidates placeholder, kept), `lib/competency/cmB-candidate-assessments-home.test.tsx`, `lib/talent-recruitment-screen.test.tsx`.

**hp_erp:** nothing.

**Scratch** (`...\scratchpad\r2\F1b\`): `F1b_range.py`, `F1b_edit.py`, `F1b_spec_rc_ranges.txt` (the prepared range spec, applied first), `F1b_spec_small.txt`, `F1b_spec_kit.txt`, `F1b_spec_kit2.txt`, `F1b_spec_consent.txt`, `F1b_spec_assess.txt`, `F1b_spec_drawer.txt` (all applied), `F1b_orig_recruitment-center.tsx` (the file as it was before my first edit), `F1b_run1..6.txt` (test logs), `F1b_tsc.txt`.

## 5. Commands and counts (all from `C:/Users/MILAN/Downloads/g2gv0`, one test process at a time)

1. Before any test was updated (expected failures, only to find what pinned the old markup): the 8 files `finish-fe3a-consent recruitment-bulk-screen recruitment-hiring-stages-board closure-fe1-recruitment-screen finish-fe3a-interview-cancel finish-ui-t1-recruitment-default cmB-candidate-assessments-home talent-recruitment-screen`: 79 tests, 58 pass / 21 fail (all 21 = the old labels).
2. `node --import tsx --test --test-concurrency=1 lib/talent/finish-fe3a-consent.test.tsx lib/talent/recruitment-bulk-screen.test.tsx lib/talent/recruitment-hiring-stages-board.test.tsx lib/talent/closure-fe1-recruitment-screen.test.tsx lib/talent/finish-fe3a-interview-cancel.test.tsx lib/talent/finish-ui-t1-recruitment-default.test.tsx`: **65 / 65 pass**.
3. `node --import tsx --test --test-concurrency=1 lib/talent/finish-r2-filters-f1b.test.tsx`: **20 / 20 pass** (first run).
4. `node --import tsx --test --test-concurrency=1 lib/competency/cmB-candidate-assessments-home.test.tsx lib/talent-recruitment-screen.test.tsx lib/talent/finish-fe3a-candidate-link.test.tsx lib/talent/closure-fe1-interview-tools.test.tsx lib/talent/finish-r2-assessment-screen.test.tsx lib/competency/cmB-assessment-workspace.test.tsx lib/talent/closure-fe1-recruitment-logic.test.ts`: 64 / 65 (the one failure was B's pager test, see 3.5); after the fix `--test-name-pattern="pages 50 rows" lib/talent/finish-r2-assessment-screen.test.tsx` 1 / 1, and the whole file is inside run 6.
5. `node --import tsx --test --test-concurrency=1 lib/talent/recruitment-bulk-recruiter.test.tsx lib/talent/recruitment-bulk-tags.test.tsx lib/talent/recruitment-bulk-email.test.tsx lib/talent/focus-return.test.tsx lib/talent/recruitment-a11y.test.tsx lib/talent/phone-layout.test.tsx lib/talent/recruitment-hiring-stages.test.tsx` (every other test that mounts the screen or the bulk kit): **128 / 128 pass**.
6. `node --import tsx --test --test-concurrency=1 lib/talent/finish-r2-assessment-screen.test.tsx lib/platform/registry-onboarding.test.tsx lib/talent/closure-fe2-red-tint.test.ts lib/fields/unslop-design.test.ts lib/talent/finish-r2-filters-f1.test.tsx lib/talent/finish-ui-t1-dashboard.test.tsx lib/talent/finish-r2-filters-f1b.test.tsx`: **101 / 101 pass** (`registry-onboarding.test.tsx` read only).
7. `node node_modules/eslint/bin/eslint.js` on the 3 components, `recruitment-bulk-kit.ts`, the new test and the 7 changed test files: exit 0, no output.
8. `timeout 175 node node_modules/typescript/bin/tsc --noEmit -p tsconfig.json` (finished inside the limit, exit 2 = errors somewhere): 27 lines of output, **none in a file of mine**; they are in `.next/types/validator.ts`, `lib/signals/outreach-*`, `help-guide-registry.test.tsx`, `LeaveTypesTab.tsx` (other sessions' files).

## 6. Seen and not fixed
- `recruitment-center.tsx` ~:392 keeps an old source comment that mentions the "All statuses" placeholder (history of a bug fix, not visible text).
- `lib/talent/finish-r2-hiring-team-panel.test.tsx` shows as modified in `git status`: another builder's file, not mine.
- `cm-candidate-assessments.tsx` still has `bg-destructive/10` on its error strip (outside `components/domain/talent`, as F1 already noted).
