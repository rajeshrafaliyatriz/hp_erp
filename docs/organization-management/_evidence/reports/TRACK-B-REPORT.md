# TRACK-B-REPORT: the drawer shell and the people sections

Track B (front end, `d:\Vivek Work\next\g2gv0`, branch `milan1`), 23 Dec 2026. Format: CONTRACT 0.9.
Nothing was staged, committed, pushed, checked out, stashed or reset. No screenshot was taken. No password, token or real address is in any file, test or this report (fixtures use invented people, `example.test` addresses and a made-up tenant).

## 1. Result in one paragraph

The Employee drawer is now a full-size `RecordDrawer` (`size="full"`, `header` slot) with the employee header (photo, name, role · department · center, one schedule line, HR-only Transfer button), a `PageTabs` bar of exactly seven tabs in the CONTRACT 7 order, and a notice line. Profile (six parts), Attendance, Documents, Certificates and History are built to the brief. Job role and Skills and competencies are the integrator's two stubs, imported lazily with the CONTRACT 7 props and nothing else. Every tab is lazy, drawn only while open, and scrolls inside the drawer's one body. 177 node tests of mine pass; `tsc` equals the 14-error baseline; ESLint on my files is clean; `dead-controls` is at its baseline of 2 (neither mine) and finds none in my 16 screens. The gaps and departures are in sections 5 and 6.

## 2. Files changed (path, one line)

All paths are in `g2gv0`. `E/` is `components/domain/organization/edit-employee/`, `P/` is `E/profile/`.

### Shell and shared scaffold
- `components/domain/organization/employee-directory-sheets.tsx`: rewritten. `EmployeeDirectorySheets` keeps its props; the person sheet is the full drawer with the header, `PageTabs`, seven lazy `TabPanel`s, the Transfer dialog, one memoised `employee`, one read of the person (legacy payload + directory record), the unsaved-changes guard and focus return. The old per-tab handlers (KASBA, level, competency, skills) are gone; Track D copies from `git show 73efeaef:…`.
- `components/shared/scaffolds/record-drawer.tsx`: additive `size?: 'full'` (about 1200 px, full width below 640 px), `header?: ReactNode` (replaces the title row; the title stays for a screen reader), `onCloseAutoFocus`. One class added for every caller: `overscroll-contain` on the body.
- `lib/scaffolds/record-drawer.test.ts`: three added tests (size, header slot with title kept for screen readers, guard still works with a header).
- `services/account/index.ts`: the one allowed additive edit, `employeeDocuments(context, id, kind?: 'files' | 'certificates' | 'all')`.
- `components/domain/organization/employee-transfer-dialog.tsx`: product `DatePicker` for the date (today or earlier), plain title (no icon), sentence-case labels, error sentences linked to their boxes (`aria-invalid`, `aria-describedby`, `role="alert"`), optional `onCloseAutoFocus`, exported `FUTURE_DATE` and `transferProblems`. Same endpoint, same payload (see 6.9).

### Tabs
- `E/attendance-tab.tsx` (new): purpose line, `ScheduleSummary` with Change schedule (HR, through `AssignScheduleDialog`), then the lazy read-only `EmployeeAttendanceInline`. Honest sentences for 403 and 404.
- `E/documents-tab.tsx` (new, replaces `upload-doc-tab.tsx`): Library list with `kind=files`; columns Type, Title, Added, Size and View, Download, Remove by right; inline Add document form; "Open in Document Library" when the menu grants it; real loading, empty and error states.
- `E/certificates-tab.tsx` (rewritten): `employeeRecordService.certificates`; state chips with the 60-day legend; counts line; Download through `download.path` with the bearer header; View (in-drawer viewer) and "Open in Library" (`/documents?open=<id>`) for a Library-backed certificate; HR-only Add certificate (one Library upload of type `certificate`).
- `E/history-tab.tsx` (new, replaces the Transfer History tab): group chips, register with a figure gutter, change lines, hidden changes as "changed", transfer reason, cursor paging (30), "Recorded since …".

### Profile (`P/`, all new)
- `profile-tab.tsx`: the left rail of six parts, the open part, "needs attention" marks, focus to the first refused box after a refused Save.
- `use-profile-draft.ts`: the one draft the shell calls (baseline, dirty, Save sends only changed fields, "Nothing to save", refusals, custom answers, reset on loaded content and not on object identity).
- `profile-model.ts`: form shape, `formOf`, `changedKeys`, `payloadOf`, `problemsOf` (PIN, names, e-mail, pair check), `SECTIONS`, `sectionOfPlace` (the old `PART_OF_PLACE` mapping).
- `personal-section.tsx`, `work-section.tsx`, `address-section.tsx`, `reporting-section.tsx`, `more-section.tsx`: the five form parts, each ending in the same Save row ("3 unsaved changes" beside the button). `emergency-contacts-section.tsx` and `emergency-contact-dialog.tsx` (list, add, edit, remove with confirm, limit sentence; each change saves by itself through its own route) with `emergency-model.ts` (CONTRACT 4.2 rules).
- `employee-model.ts` (builds the one `employee` from list row + legacy payload + directory record), `lists-model.ts` (centers, departments, job roles with their department, profile roles, managers), `schedule-model.ts` (one schedule view for the header line and the Attendance card, OM-019), `history-model.ts`, `certificate-model.ts`, `shared.ts` (dates "23 Dec 2026", 24-hour times, sizes, error sentences, 404 sentence), `use-loaded.ts` (small load-once hook), `parts.tsx` (Purpose, SectionHead, PlainState, Loading skeleton, SaveRow, Questions).

### Deleted (nothing else referenced them; checked by search first)
- `E/personal-info-tab.tsx`, `E/upload-doc-tab.tsx`, `components/domain/organization/employee-transfer-history.tsx`.

### Tests
- New, in `lib/organization/`: `employee-profile-draft.test.ts` (11), `employee-drawer-shared.test.ts` (12), `employee-emergency-model.test.ts` (19), `employee-history-model.test.ts` (7), `employee-certificate-model.test.ts` (6), `employee-profile-model.test.ts` (29), `employee-drawer-tabs.test.ts` (24: History, Certificates, Attendance, Emergency contacts, Reporting), `employee-drawer-shell.test.ts` (13), `employee-drawer-forms.test.ts` (14: Documents, Transfer); `employee-drawer-kit.ts` (shared fixtures, not a test file).
- Updated on purpose: `lib/fields/edit-employee-tab.test.tsx` (8; was keyed to the old sub-section buttons, now pins where the organisation's own questions sit in the six parts and the changed-answers-only save), `lib/fields/unslop-design.test.ts` (4; no longer pins the old tab strip classes, now pins `PageTabs` and scans my files for raw colours, gradients, shadows, `transition-all`, exclamation marks and three-dot ellipses), `lib/hrms/shift-schedule-screens.test.tsx` (18; the Attendance block retargeted: Save sends neither `schedule` nor `shift_id`, the card shows the week and one Change schedule, none for non-HR, "not set" is never claimed while the details are unread).

## 3. Commands run and outcomes (g2gv0, final state)

| Command | Outcome |
|---|---|
| `npx tsc --noEmit` | 14 errors, identical by file and code to `_evidence/baseline-tsc-2026-12-23.txt` (the integrator's own normalised comparison): 1 in `LeaveTypesTab.tsx`, 2 in `lib/intelligence-center/*`, 11 in `lib/signals/*`. None in my files. |
| `npx eslint <every file of section 2>` | exit 0, no finding. (A directory-wide lint of `E/` also lints Track D's orphans and reports 1 error in the committed `E/jobrole-skill-tab.tsx:112`, `react-hooks/set-state-in-effect`; not mine, see 7.) |
| node tests of mine, `node --import tsx --test` on the 13 files of section 2 | 177 tests, 177 pass, 0 fail. |
| the integrator's other pinned tests (list in `verify_frontend.sh`: competency ×3, `page-tabs`, `geo-place-picker`, `screen-access` ×3, `employee-directory`, `add-employee-schedule`, `add-employee-sheet`, `portfolio/scans`, `workflows/mobile-width`) | all pass. One pinned file fails and it is not mine: `lib/organization/organization-information-custom-fields.test.tsx` ("Save Draft is drawn"); Track C's edit of `organization-information-edit-panel.tsx` removed that button (one Save now), so the test needs Track C's update. |
| `node scripts/dead-controls.mjs` | 2 dead controls in 139 files = the baseline (`cm-assessment-workspace.tsx:622`, `cm-candidate-assessments.tsx:512`); none added. |
| `node scripts/dead-controls.mjs <my 16 screen files>` | "No dead controls. 16 files scanned." (the default scan covers only `talent` and `competency`, so this explicit run is the one that covers my screens). |
| the integrator's banned-words scan (`Jobrole|KASBA|KABA|Lvl |Loading live API|Direct Deposit|Upload Document`) over my changed `.tsx` files | 0 hits. |
| mutation proof, this session | disabling the "manager the person has is always listed" fix made its test fail; restored, 24/24 pass. (Earlier mutation-style proof: the job role/department pair test caught a real bug of mine, see 6.8.) |
| not run (told not to) | the whole test suite, `next build`, screenshots. |

## 4. What I could not verify

- **No real browser.** Layout, the sticky header and tab bar, the 1200 px and below-640 px widths, scroll behaviour, focus rings, colours and the figure gutter are checked by class names and a fake DOM only. The integrator's one render is the first real look.
- **No real server.** Every `/employee-record/*` answer is a fake in the shape of CONTRACT 4 and `services/organization/employee-record.ts`. Real payloads (`recorded_since`, `download.path`, `manager_receives`, `days_to_expiry`, `is_listed`) are unproven, and so is whether the `api.token` middleware accepts the bearer header on those routes (see OM-025).
- **Uploads and downloads.** The fake `fetch` cannot carry a `FormData` body or a file, so Add document, Add certificate, Download and the in-drawer viewer are proved for their refusals, their payload rules and their buttons, not for a real file going through.
- **The calendar and pickers in a real browser.** `DatePicker` (transfer date, birth date, joined date), Radix select popovers and `GeoPlacePicker` against the real geography service are driven only as far as the fake DOM allows; the "today or earlier" rule of the transfer date is proved in code (`transferProblems`), not by clicking the calendar.
- **The month calendar.** `EmployeeAttendanceInline` (FullCalendar) is not drawn in any test; only the 403 and 404 paths, which stop before it, and the schedule card above it.
- **The Library deep link.** `/documents?open=<id>` is read from the Library's own code (`document-library-view.tsx` consumes `open`) and from the platform search test (`lib/page-entities/g2g/documents.test.ts:182`); it was not clicked. Whether the sidebar grants the Library depends on live menu rows (`resolveAccessLink`).
- **Other tracks' tabs.** `JobRoleTab` and `SkillsCompetenciesTab` are the integrator's stubs; their real bodies are Track D's.

## 5. Findings (OM numbers continue from OM-024; if another track also starts at OM-025 the integrator renumbers)

### 5.1 Findings assigned to B, and what closes each

| ID | Closed by |
|---|---|
| OM-002 typing lost on re-render | `employee-profile-draft.test.ts`: "keeps a typed phone number when the directory hands over a new object for the same person (OM-002)" and "keeps what was typed when another part … is opened"; `employee-drawer-shell.test.ts`: "keeps what was typed in the Profile while another tab is open". The shell builds `employee` once with `useMemo`; the form follows loaded VALUES (content key), never object identity. |
| OM-003 every save sends every field | `employee-profile-draft.test.ts`: "sends nothing, and says so, when nothing was changed", "sends only the mobile number when only the mobile number was changed", "treats what was saved as the new starting point, so a second save sends nothing", "does not check or send a stored value that was never touched". |
| OM-005 Direct Deposit | Removed (D7). No control remains; banned-words scan 0. |
| OM-007 manager picker offers the person and inactive people | The person is never offered (test "does not offer the person as their own manager"). Inactive people cannot be filtered on the front end: see OM-026. Half closed. |
| OM-013 (B part) Certificates | New tab reads `employeeRecordService.certificates`, no token in an address for downloads (`apiClient.getBlob`, bearer header). Tests: chips for the six states, files only where there is one, 403 sentence. Server part is Track A's. |
| OM-018 tabs clip | One scroll region (the drawer body) and no `overflow-hidden` tab bodies. `record-drawer.test.ts`: "shows its own header …, and scrolls only the body". Not seen in a browser. |
| OM-019 header and Attendance show different hours | One `scheduleOf` feeds the header line and the `ScheduleSummary` card. `shift-schedule-screens.test.tsx`, "Edit Employee, Attendance" (6 tests). |
| OM-022 gender defaults to Male | `genderCode`, Male / Female / Other, none recorded stays none: `employee-profile-model.test.ts` "leaves a gender and a country empty when none is recorded, instead of choosing one". |
| OM-024 two Attendance implementations | The Profile's Attendance sub-section is gone; one Attendance tab. `employee-drawer-shell.test.ts` "lists exactly seven tabs …", "does not bring the old tabs back". |

### 5.2 New findings

- **OM-025 (integrator's file).** `services/organization/employee-record.ts` `baseParams` (lines 20-25) puts `sub_institute_id`, `type: 'api'` and the sign-in `token` into the address query of every call, reads and writes, including the ones that return an address, an emergency contact or a person's history. `apiClient` already sends `Authorization: Bearer` (`services/core/api-client.ts:25`). CONTRACT 9 says personal data is "not in URLs" and downloads carry the bearer header only; my downloads do, the typed client's calls do not. Fix: send the header only and drop `type`/`token` from `baseParams`, after confirming `api.token` accepts the header. Not verified against the server.
- **OM-026 (Track A shared patch, `EmployeeDirectoryController`).** `ReferenceData.managers` is `{id, first_name, last_name, employee_no}`: no department and no status. So the brief's picker label "name · employee number · department" cannot be built (the picker shows the name with the employee number beside it; the read-only reporting line below does show the department, from `employeeRecordService.reporting`), and inactive people cannot be left out on the front end (OM-007). Adding `department_name` and `status` to `managers` is a one-line change in `lists-model.ts` afterwards.
- **OM-027.** Links inside the drawer leave the page without the unsaved-changes question: "Open in Document Library" (Documents), "Open in Library" (Certificates), and whatever Track D's tabs link to. Only closing the drawer is guarded, and there is no `beforeunload` guard. Not in the brief, so not built; a click guard in the shell (dirty draft + internal link → ask) would cover every tab.
- **OM-028 (shared components I may not edit).** `components/ui/date-picker.tsx` shows its value as "December 23rd, 2026" and has no format prop, so the transfer date, date of birth and joined date show a style next to the "23 Dec 2026" the rest of the drawer uses. `ScheduleSummary` prints "Since 2026-12-23" (ISO). Both need an edit outside my list.
- **OM-029.** `EmployeeAttendanceMonth` prints the server's own sentence on failure ("You may only view your own attendance", "Employee not found"). To say the brief's sentences the Attendance tab asks the same month endpoint once first, so each open of the tab makes one extra request. An `onError`/status prop on the month component would remove it.
- **OM-030.** `useCustomFields` has no way to mark answers as saved. After a save that sent answers the draft switches the hook off and on (`flushSync`, `use-profile-draft.ts`) so it re-reads the saved answers. Works, proved, but it is a workaround; a `markSaved()` in the hook would be cleaner.
- **OM-031.** `DirectoryEmployeeDetail` (`services/organization/employee-directory.ts`) has no `country_code`; the draft reads it through a local `DirectoryRecord` type in `employee-model.ts`. A stored State or City word that matches no master name cannot be mapped to master ids, so it appears under "Other / not in the list" (shown as stored and never blanked, as the brief wants).
- **OM-032.** Track D's old tabs are still in `E/` and no longer imported: `competency-assessment-tab.tsx`, `competency-rating-tab.tsx`, `expected-competency-tab.tsx`, `jobrole-skill-tab.tsx` (committed lint error at line 112, `react-hooks/set-state-in-effect`), `jobrole-tasks-tab.tsx`, `lor-tab.tsx`, `custom-fields-section.tsx`. Track D deletes them after its replacements pass.
- **OM-033.** Pinned test `lib/organization/organization-information-custom-fields.test.tsx` fails ("Save Draft is drawn") since Track C's edit panel has one Save. Track C's file and test.

## 6. Departures from the contract and the brief, and why

1. **`lib/hrms/shift-schedule-screens.test.tsx` is edited** though it is not on the CONTRACT 1 row B list. TRACK-B.md orders it (its Attendance block clicked the old sub-section button). Brief over contract.
2. **`lib/organization/employee-drawer-kit.ts`** is a new helper (fixtures shared by the new tests), not a test file. It sits under "tests for what it adds".
3. **Helpers outside the profile folder's subject.** `P/shared.ts`, `use-loaded.ts`, `parts.tsx` and the `*-model.ts` files are used by the Attendance, Documents, Certificates and History tabs too. They live under `profile/**` because that is the only new folder the contract gives me.
4. **CONTRACT 7, "the profile form resets only when `employee.id` changes or after a save".** Refined: the form also follows newly loaded values for fields the person has NOT touched (the directory's detail arrives after the list row, and the form has to fill in when it does). A field the person typed in keeps what they typed. Proved in `employee-profile-draft.test.ts`.
5. **Reporting manager label.** Name with employee number, not "name · employee number · department" (OM-026).
6. **Attendance.** The brief's sentence "Working days are not set yet" is not used. For a person with no week the card says "Schedule not set" with the Change schedule button (the shared `ScheduleSummary`, the same words as the Schedules screen and the test that already pinned them), and the shared month component adds its own plain paragraph that days read "No roster". A third sentence would repeat both. The brief's "one-line legend for the day marks" is the month component's own legend (`employee-attendance-month.tsx:374`, one line of the status words present in the month, taken from `attendance-day-status.ts`), so I added none. The 403 and 404 sentences are as the brief says (403: "Only HR and the person themselves can see attendance."; the brief's "the person can see" was made "the person themselves can see").
7. **Certificates.** Added an in-drawer "View" (the viewer the Documents tab uses) beside the brief's Download and "Open in Library"; the old tab's "Verify certificate" action is dropped because the new list carries no verification code. "Open in Library" shows only when the menu grants the Library, as for Documents.
8. **Job role / department check is stricter than the server.** A department-only change while the person holds a job role of another department is refused before sending ("Choose a job role from the selected department, or change the department."); the server checks the pair only when both are sent. I wrote the check first with a helper that ignores unchanged fields, my own test showed a department-only change slipped through, and I fixed it.
9. **Transfer dialog "no behaviour change".** Endpoint and payload are unchanged. The one addition: an empty reason or a date after today is now refused beside its box before the round trip, with the server's own sentences.
10. **`RecordDrawer` body** gets `overscroll-contain` for every caller (no visible change except that scrolling past the end no longer scrolls the page behind).
11. **Emergency contact dialog buttons** are "Save" and "Cancel" (the brief's one-word rule for a form's save button); "Add contact" opens it.
12. **Not touched, as ordered:** `job-role-tab.tsx`, `skills-competencies-tab.tsx`, everything under `job-role/**` and `competencies/**`, `skills-tab.tsx`, `employee-profile-service.ts`, `employee-record.ts`, `organization-information.tsx`, `components/ui/*`, and the Employee Directory `access_link`. Nothing was missing in a file I may not edit except the items in OM-025, OM-026, OM-028, OM-029, OM-030 and OM-031.

## 7. Design review: Unslop checklist and Vercel Web Interface Guidelines (my files only)

Fixed:
- Loading is a skeleton with one plain line ("Loading certificates…"), through one `Loading` part (ledger item 16); no technical word anywhere (banned-words scan 0).
- Empty and error states are one plain sentence with one action (`PlainState`); no icon tile, gradient, glow, shadow, raw colour, hex, `transition-all`, exclamation mark or three-dot ellipsis (all pinned by `unslop-design.test.ts`).
- One active state: the `PageTabs` underline for tabs, a muted step for rail rows and chips; one accent (`--primary`); weights 400 and 500; the figure gutter (date, time, size, counts in `tabular-nums`) on History, Documents, Certificates.
- 4 px grid (half-step spacing replaced), sentence-case labels, placeholders without a full stop ("For example Jr"), curly apostrophes and a single `…` in prose, dates "23 Dec 2026", 24-hour times.
- Forms: every refused box has `aria-invalid` and `aria-describedby`; server and generic errors are `role="alert"`; focus goes to the first refused box, even when it is in another part; `spellCheck={false}` and `autoComplete="off"` on e-mail, mobile, employee number, experience, PIN and phone boxes; the notice line is `aria-live="polite"`; skeletons carry an `sr-only` sentence; focus returns to the opener after a dialog or the drawer closes; `overscroll-contain` on the drawer body; every `outline-none` has a `focus-visible` ring.
- Label review (point 12): "Personal Information" is "Profile"; "Upload Document" is "Documents"; "Transfer History" is "History"; "Jobrole …" is "Job role"; "Pincode" is "PIN code"; "Date of birth"; "Joined date"; "Center" where the product says it; "Save" for a form's one save button; "Loading live API data" and "Direct Deposit" are gone.

Left, and why:
- `gap-1.5` in the gender group, as the house `Field` does.
- Inputs carry no `name` attribute: they are controlled, never natively submitted.
- No `beforeunload` guard and the tab is not in the URL (OM-027).
- Dates are written by the repository's locale-free `dateText`, not `Intl`; file sizes use ordinary spaces, not no-break spaces.
- History is paged (30 rows) but not virtualised.
- `DatePicker`, `Input`, `Select` and `Checkbox` (`components/ui`) contain their own `transition-all` and `DatePicker` has no format or min/max prop; I override the transition class and limit the year range, and enforce "today or earlier" in code (OM-028).
- `PageTabs` cannot show an unsaved dot, so unsaved work is said beside the Save button ("3 unsaved changes") and guarded by the drawer's "Discard your changes?" question; the rail rows carry a dot only for a part with a refused field ("needs attention" for a screen reader).
- Local `PlainState` instead of `EmptyState`/`ErrorState` so the sentence, tone and action sit in the one line the ledger asks for.
- "Main contact" is the wording for `is_primary`.
- The Transfer button and every Save are HR-only (`isHrAdmin`), with the sentence "Only HR can change it" for everybody else.
- A first load of the Work part with no lists says "The lists for this part could not be loaded. Close this and open the person again."

## 8. For the integrator

- Render check: open the drawer for a person with a full record, for one with nothing recorded (no gender, no country, no manager), and for a non-HR viewer; check the tab bar stays while the body scrolls at 1200 px and below 640 px.
- `organization-information-custom-fields.test.tsx` must be updated by Track C (OM-033); OM-025 and OM-026 are edits to your file and to Track A's shared patch.
- The nine new test files and the kit are all under `lib/organization/`; the three updated pinned tests are `lib/fields/edit-employee-tab.test.tsx`, `lib/fields/unslop-design.test.ts` and `lib/hrms/shift-schedule-screens.test.tsx`.
