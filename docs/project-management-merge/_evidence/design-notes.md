# Project Management merge: design notes

(Track B1 writes its own section here; Track B2's section follows. Created by B2 because the file did not exist yet when B2 reached the design pass: B1 should add its section below, not replace the file.)

## B2: project screens

Tags: read in source / inferred / unverified. Nothing here was looked at in a browser (no dev server may be started in this job), so every finding is from the source and the design tokens, not from pixels.

### Method and what could not run

- Impeccable `critique` then `polish`: the skill's launcher (`scripts/impeccable`) is not installed in `C:\Users\MILAN\.claude\skills\impeccable` (the folder holds only SKILL.md and `reference/`), so context loading, `detect` and `shot` did not run [verified: directory listing]. The critique ran as a single-context design review from the source (a degraded run: no sub-agent may be started in this job, no detector, no screenshots). The rubric (Nielsen heuristics, cognitive load, personas) was read and applied from `reference/critique-rubric.md`. There is no PRODUCT.md or DESIGN.md in g2gv0; `docs/frontend/design-tokens.md` and the neighbouring screens were the system.
- `unslop`: invoked; the four surfaces are light-slop-free by its audit (tokens only, sentence case, no emoji, no uppercase tracking, one accent, 16 px 1.5-stroke icons, 4 px-grid spacing). Two drifts were found and fixed below.
- `web-design-guidelines`: invoked; the bundled rules were applied to six files. Title Case for headings and buttons (rule "Content & Copy") was deliberately not applied: this product and the design gate (`lib/task/project-design-rules.test.ts`) use sentence case.
- Gate: `lib/task/project-design-rules.test.ts` holds the 17 new files to every rule with no exception and the four legacy screens to their pre-merge ceilings.

### Findings and what was done

| # | Surface | Finding | Severity | Done |
|---|---|---|---|---|
| 1 | Create form, Customer picker | The Customer box was 32 px tall with a small radius beside the "Part of" select and every other input of the dialog at 44 px and the large radius: two control heights in one row | P1 | `CustomerPicker` takes a `triggerClassName`; the form passes `h-11 rounded-xl bg-background/50 px-4` (merged over the defaults by `cn`). The side-panel default is unchanged |
| 2 | Create form, section | The section was a bordered, tinted box inside the dialog: one more container where the form's other groups are plain | P2 | Now a hairline above the section and no box |
| 3 | Create form, "Part of" | The select's `id` lands on its container, not its button, so a `<label for>` named nothing and the trigger (`role=combobox`) had no accessible name (axe `button-name`, found by the test) | P1 | The visible words are a span, and the select carries `aria-label="Part of (main project)"` |
| 4 | Header, Customer / Part of | The customer and the main project were buttons that called `router.push`: no middle click, no Ctrl or Cmd click, no copyable address (guidelines: inline `onClick` navigation without a link) | P1 | Both are `<Link>`s. The main project takes a plain click for itself (opens in the same screen) and leaves every other click to the browser (`isPlainClick`); the address is `?project=<id>` |
| 5 | Customer implementations block | Same as 4 for each implementation's name | P1 | Same fix |
| 6 | List header | The title and the new Projects / Timeline switch plus "New Project" would squeeze on a narrow window: the outer row did not wrap | P2 | `flex-wrap gap-3` on the header row |
| 7 | Projects / Timeline switch | A quiet two-choice radio group (tint for the chosen one, arrow keys, `?view=timeline` in the address). Nothing to change; 32 px high like the product's other small controls | none | kept |
| 8 | Tickets tab | One header row (title and count, then Link ticket and New ticket), empty state that teaches the next step with the customer's name, disabled controls say why in their `title` and for a screen reader, an unavailable state that is a status line and not an error | none | kept |

### Heuristics (inferred, scores out of 4, ten heuristics, single reviewer)

Visibility of status 3 (loading, empty, error and unavailable are all drawn; a save in the project form shows one line after it); Match with the real world 3 ("Customer implementation" is one name everywhere, and the stored word is never shown); User control 3; Consistency 3 (the project form's other controls and the tabs of the detail page are matched); Error prevention 3 (the customer is required before the next step, the dates may not run backwards, and "Part of" never offers the project itself); Recognition 3; Flexibility 2 (no keyboard shortcut was added); Aesthetic and minimalism 3 (no new card, one quiet line in the header); Error recovery 3 (the server's own sentence, Retry); Help 2 (one line says what a customer implementation is, next to the switch). Total 28 of 40, which is "good, a few things to fix": the P1 items above are fixed, the remaining points are outside this job (shortcuts, a help page).

### Personas (red flags looked for)

- Alex (power user): the main project and every implementation open on one click; a modified click opens a new tab. No red flag left.
- Jordan (first-timer): the switch says in one sentence what it is. "Part of (main project)" says both words on purpose, so the old and the new name meet in one place.
- Sam (keyboard and screen reader): the switch, the picker and the select are named; the radio group answers the arrow keys; every state change is in a `role="status"` or `role="alert"` region. An axe pass over the form section, the Customer implementations block and the Tickets tab is part of the tests.
- Riley (stress): a main project that the choices no longer list stays named in the select; a customer not in the first 50 is found by the server search; 404 on any new route is a quiet "not available" line, never an error page.

### Not verified

No browser: spacing, wrapping at 390 px, the focus ring on the Customer box, the Select popover inside the dialog and the dark theme were not seen. `unslop`'s own render check and `impeccable shot` did not run for the same reason.

## B1: Gantt filters

Surfaces: the Gantt toolbar, the Filters popover, the filter chips, the person's group row, the locked event bar and its popover, the legend, and the "too many tasks" state (`components/domain/gantt/`). Tags: read in source / inferred / unverified. Nothing here was looked at in a browser (no dev server may be started in this job), so every finding is from the source, the design tokens and the jsdom tests, not from pixels.

### Method and what could not run

- Impeccable `critique` then `polish`: the skill's launcher (`scripts/impeccable`) is not installed in `C:\Users\MILAN\.claude\skills\impeccable` (the folder holds only SKILL.md and `reference/`), so context loading, `detect` and `shot` did not run [verified: the launcher was called and the path does not exist; the listing shows no `scripts` folder]. The critique ran as one single-context design review from the source (a degraded run: no sub-agent may be started in this job, so Assessment A and B were not isolated and there was no detector or screenshot). The Nielsen heuristics, the cognitive-load checklist and the personas of `reference/critique-rubric.md` were applied. There is no PRODUCT.md or DESIGN.md in g2gv0; `docs/frontend/design-tokens.md`, the toolbar the Gantt already had and the Task Calendar's toolbar were the system. Impeccable's own surface rules (operate mode: scanability and consistency before expression) were kept.
- Deterministic substitute for the detector: `lib/gantt-ui/design-gate.test.ts` is new and holds every file of `components/domain/gantt/` to the rules of `lib/support-projects-ui/design-rules.test.ts` (tokens only, no gradient, glow, blur or `transition-all`, sentence case, no emoji, days as three numbers, 1.5-stroke icons hidden from a screen reader, a name on every icon-only button, a replacement for every `outline-none`). Five files of the Gantt predate the gate and are listed with their reason in the test (the clock in the controller and the view, the click on the row and the group-variant focus ring of the row and the shapes, the two stepper icons of the date popover); every other file, including all the new ones, passes with no exception [verified: run].
- `unslop`: invoked (a surface in an existing design system with no slop to remove is its "polish" case). Audit against `references/signs.md`: no gradient, glow, colour wash, emoji, uppercase label, italic, `animate-*`, `transition-all`, bold heading or hype word in any of the surfaces. Three drifts found and fixed (see the table). Its "one bright element" and "moment" rules were not applied: this is a toolbar in an operate screen, and the one thing that carries character is the locked event bar (an outline with no fill, a calendar mark and a lock, three things that are not a colour).
- `web-design-guidelines`: invoked; the bundled rules were applied to the six files. Two rules were deliberately not applied because the repo's own rules say the opposite: Title Case for headings and buttons (the product and its gate are sentence case) and `Intl.DateTimeFormat` for dates (the Gantt spells a day with `lib/gantt/dates`, the same in every zone and in the server's render, and the gate forbids `toLocale*String`).

### Findings and what was done

Single reviewer, severities P0 (blocks) to P3 (polish). F1 to F5 are the critique's; U1 to U3 are unslop's; W1 to W7 are the guidelines'.

| # | Surface | Finding | Severity | Done |
|---|---|---|---|---|
| F1 | Chips | Removing a chip deletes the button that had keyboard focus: focus fell to the page, and a keyboard user lost their place in the toolbar | P1 | The toolbar gives focus back to the Filters button (the one control that always stays) on a chip's removal and on Clear. Test: "shows chips only for what is set" |
| F2 | Filters popover | Seven fields (Type, Status, Date range, Project, Workstream, Person, Department) were separated by white space only; one long list to scan, 8 or more decisions at one point | P2 | A hairline above every field but the first, 12 px above and below it, and a hairline above the closing "Clear filters". Short lists first, the two long searchable ones last |
| F3 | Filters popover | The Workstream hint was an orphan line and the 100-project cap line was nudged up with `-mt-2` | P2 | A `hint` line inside the field it belongs to; the Workstream field exists, with its legend, and says what to do first |
| F4 | Date presets | The preset that is on was told by a tint and `aria-pressed` only (the repo's rule: state is an icon, an outline and a word, never a colour alone) | P2 | A check mark in front of the word when it is on |
| F5 | Chips | Chips were loose spans in the toolbar row | P2 | One `role="group"` named "Active filters" holding the chips and "Clear"; the toolbar stays one row that wraps |
| F6 | Filters popover | A 320 px popover on a 320 px phone overflows | P3 | `w-[min(20rem,calc(100vw-2rem))]`, and `overscroll-contain` on it and on the nested list so a touch scroll does not chain to the page |
| F7 | Chips | Chips are 28 px beside 32 px buttons | P3 | Kept on purpose: they are the quieter, subordinate group, and the 24 px remove target keeps WCAG 2.5.8 |
| U1 | Count pill | `h-[18px]` and `text-[11px]` were off the 4 px grid and the 12 px helper size | P3 | `h-5 min-w-5 px-1.5 text-xs`; the two copies (Filters, Unscheduled) are one `CountPill` |
| U2 | Icons | The chip's remove, the preset check and the legend's calendar were 14 px beside 16 px icons everywhere else in the toolbar | P3 | All 16 px at a 1.5 stroke. The 12 px icons inside bars are the Gantt's own (the ticket and lock marks of a task bar) and match them |
| U3 | Legend | Two entries were added (Event, Tasks of no project): 16 marks in all, past what one line holds | P3 | Kept, because the legend is where the new kinds must be said; they use the words the accessible names use. Shortening the legend is a product decision (see Questions) |
| W1 | Search boxes | No `name`, no `autocomplete="off"`, placeholder without an ellipsis | P3 | `name="search-project"` and so on, `autoComplete="off"`, `spellCheck={false}`, "Search…" |
| W2 | Date fields | No `name` or `autocomplete` | P3 | `name="from"` and `name="to"`, `autoComplete="off"` |
| W3 | Popover | The dialog had no name | P2 | `aria-label="Filters"` |
| W4 | Long names | A project or person name cut by `truncate` could not be read | P3 | `title` on the name |
| W5 | Touch | No `touch-action` on the small controls | P3 | `touch-manipulation` on the option rows and the chips' remove buttons |
| W6 | Helper text | Widows in the one-line hints | P3 | `text-pretty` on the hints, the empty lines and the "too many" sentence |
| W7 | Async update | A filter change re-reads the chart and nobody is told | P2 | The view says "1 filter applied", "3 filters applied" or "Filters cleared" in its polite live region when the count changes, and nothing for the filters a link opened with. Test: "tells a screen reader how many filters are on" |

### Heuristics (inferred, 0 to 4, ten heuristics, single reviewer, before the fixes above)

Visibility of status 3 (the count, the chips, the window the server drew; the change of filters was not announced: W7); Match with the real world 3 ("Personal tasks", "Assigned tasks", "Tickets", "Events", "Milestones"); User control 3 (Clear, a chip's remove, a preset that toggles off; focus loss: F1); Consistency 3 (the same popover pattern, native check boxes, the same toolbar buttons as before); Error prevention 3 (the two ends of a date range cannot cross; a list that is cut says so); Recognition 3 (a chip names its values, a name not yet known is "Project 12", never blank); Flexibility 3 (everything in the address, presets, a search box); Aesthetic and minimalism 2 (seven fields in one popover: F2, F3); Error recovery 3 (the server's sentence for "too many", no Try again for a refusal that would repeat); Help 2 (an empty Type list shows everything and does not say so). Total 28 of 40 before the fixes ("good, a few things to fix"); F1, F2, F3 and W7 move Control, Minimalism and Visibility up by a point each, which is 31 of 40. That re-score is inferred, not re-measured.

### Personas

- Alex (power user): the whole timeline view is in the address (`?projects=3,9&types=ticket&from=2026-12-01`), so a view is a link; presets are one click; the project list is searchable and the server is asked when it is cut. No keyboard shortcut was added (outside this job).
- Sam (keyboard and screen reader): every control is a native check box, input or button with a name; the popover has a name; chips are a named group; focus returns to Filters on removal; a locked event says why on focus, on Enter and on an arrow key (the key is never silent); a change of filters is announced.
- Casey (phone): the popover fits 320 px, the nested list does not chain its scroll to the page, the controls are 24 px or more.
- Riley (stress): an address with a range that ends before it starts is read as no range (the server would refuse it); an id that is not digits is dropped; a project in the address that the list has not named is "Project 99", not nothing; the server's cap over 3000 tasks is a sentence with no retry button, and an old back end's "Choose a project, a person or a department" is an error with Try again.

### Not verified

No browser: nothing was looked at in pixels, so the hairlines, the 28 px chips beside the 32 px buttons, the wrap of the toolbar at 360 px and the popover's height at 72vh are all unlooked. The contrast of the event bar's outline (`foreground` at 70 % on `card`) and of the chip's remove icon was judged from the tokens and not measured (no contrast was computed). The impeccable detector and its screenshot tool did not exist.

## F3: layout and delete

Surfaces: the project page's Timeline tab (the band above the Gantt, the Gantt's height), the list's Timeline view, the Expand toggle and its cover, and the "Delete permanently" menu item and its confirmation dialog. Files: `components/domain/task/project-detail-view.tsx`, `project-command-bar.tsx`, `projects-list-view.tsx`, `delete-project-dialog.tsx`; `components/domain/gantt/content-area.ts`, `expand-frame.tsx`, `timeline-frame.tsx`, `gantt-chart.tsx`, `gantt-view.tsx`, `gantt-tray.tsx`, `gantt-legend.tsx`. Tags: read in source / inferred / unverified. Nothing here was looked at in a browser (no dev server may be started in this job), so every finding is from the source and the jsdom tests, not from pixels.

### Method and what could not run

- Impeccable `critique`, then `polish`: the skill's launcher (`scripts/impeccable`) is not installed in `C:\Users\MILAN\.claude\skills\impeccable` (the folder holds SKILL.md and `reference/` only) [verified: directory listing], so `context`, `detect` and `shot` did not run. The skill was invoked and its critique, polish and craft-floor references were read; Assessment A ran as one single-context review from the source (a degraded run: this job may not start sub-agents, so A and B were not isolated and there was no detector or screenshot). There is no PRODUCT.md or DESIGN.md in g2gv0; the neighbouring screens and `docs/frontend/design-tokens.md` were the system. The Timeline tab is an Operate surface: scanability and consistency before expression.
- `unslop`: invoked; light-slop audit of the new surfaces against its signs list. Tokens only, sentence case, no emoji, no uppercase or tracked label, one accent (the destructive red, only on the delete item and button), icons at a 1.5 stroke and hidden from a screen reader in the new Gantt files, no gradient, glow, blur, loop or `transition-all`. Nothing to remove; the product's own quiet chrome was kept. Its "one bright element" and "moment" rules were not applied: this is a working screen, and the one thing that carries colour is the chart.
- `web-design-guidelines`: invoked; the bundled rules were applied to the four new or changed files. Title Case for buttons and headings was deliberately not applied: the product and its gates (`lib/task/project-design-rules.test.ts`, `lib/gantt-ui/design-gate.test.ts`) are sentence case.
- Gate: every new Gantt file is held by `design-gate.test.ts` (it reads the whole folder) and passes with no exception [verified: run]. The command bar stays under its legacy ceilings: nothing in the old style was added [verified: run].

### Findings and what was done

Single reviewer, P0 (blocks) to P3 (polish).

| # | Surface | Finding | Severity | Done |
|---|---|---|---|---|
| F1 | Timeline tab | Half the screen went to text above the chart: two breadcrumb lines, the title, a bordered strip of four figures and a Customer implementations card, then the tab row, so the chart had about four rows | P0 | The chart takes all the height the page has left, with its own scroll and its held header. The band keeps the title row and the tab row; the strip becomes one line of words (percent with a thin bar, "93 of 104 tasks done", "4 workstreams", "5 open risks"); the page's second breadcrumb line is left out here when the shell already draws one; the block of customer implementations is gone with the feature. The other tabs are unchanged |
| F2 | Height | A fixed `calc(100vh - 6rem)` assumes no banner and no shell breadcrumb, and the shell has both (a breadcrumb above every page, and up to three banners): the page scrolled under it, and no number fits every account | P1 | The Timeline tab and the list's Timeline view measure the shell's own scroller (`main[data-page-context-root]`: its visible height, where the block starts inside it, the padding under it) and follow it when the window or a banner changes size. The CSS fallback is written in rem from the shell's own sizes (`calc(100dvh - 8.25rem)`: header 3 rem, page padding 3 rem, breadcrumb 2.25 rem), used until the first measure and wherever there is no shell |
| F3 | Expand | A fixed box inside the page is laid out against the page's container-query box, not the screen (a container is the containing block of its fixed children), and drawing the chart a second time in a cover would start a second controller and lose a move that is being saved and a conflict that is waiting for "Use mine / Keep theirs" | P1 | The chart is drawn once into a box that is carried between the page and a cover in the body (same node, same React state), and the cover is placed on the measured box of the shell's scroller, so it covers exactly the content area whatever the header and the sidebar are. Focus goes back to the button after each move, the chart's scroll offsets are put back, the page behind is `inert`, the body does not scroll, and the cover is under the popovers and the task panel (z-40 against z-50) |
| F4 | Expand | The word stays "Expand" when it is on; a user could not tell what pressing it does | P2 | `aria-pressed` carries the state, the icon turns to a minimise mark and the button takes the tint, and the title says what pressing does now ("Give the page back. Escape does the same.") |
| F5 | Expand | Escape is also the key of a popover, a dialog and a drag in progress | P1 | Escape is taken only when nothing else has taken it (`defaultPrevented`) and no drag is under way |
| F6 | Delete dialog | A long project name made the title one line with `leading-none`: lines would sit on each other | P2 | `break-words leading-snug` on the title |
| F7 | Delete dialog | The pressed button goes disabled during the request and takes focus with it; after a refusal the person is nowhere | P2 | After a refusal focus goes back to the name box; the server's sentence is a `role="alert"` inside the dialog, and the dialog stays |
| F8 | Delete dialog | Enter, a second click or a held key could send the request twice | P1 | One request per attempt (a guard that the button's state does not replace: the form submits on Enter even when the button is disabled); Cancel and Escape do nothing while it runs |
| F9 | Legend on a phone | Sixteen marks wrap to about six lines at 390 px and would take the chart's height | P2 | One line that scrolls sideways under `sm`, focusable so a keyboard can scroll it; unchanged from `sm` up |
| F10 | Unscheduled tray | A long list of unscheduled tasks could take half the chart's height | P2 | In the filled timeline the tray is capped at 22 % of the window height and scrolls inside itself |
| F11 | Actions menu | The band had no actions menu before Support Projects (Edit was only ever passed by that feature); Delete needs a place | P2 | The "Project actions" menu appears only when the page passes something to put in it; "Delete permanently…" has the destructive colour and a trash mark; the menu stays non-modal (a modal menu and a modal dialog at once froze the page: see the note in `projects-list-view.tsx`) |

### Heuristics (inferred, 0 to 4, single reviewer, after the fixes above)

Visibility of status 3 (the dialog says it is working and says why it failed; the move to the cover shows in the button's state); Match with the real world 3 ("Delete permanently", "tasks stay in My Tasks without a project"); User control 3 (Cancel, Escape, the same button back; no undo after a delete, which the dialog says first); Consistency 3 (the Gantt's own toolbar buttons, the product's alert dialog, the existing menu); Error prevention 4 (the name must be typed, trimmed and case-sensitive; one request; nothing closes during it); Recognition 3; Flexibility 3 (Escape; the keys of the Gantt are unchanged); Aesthetic and minimalism 3 (the band is two rows and a line on this tab; no new card); Error recovery 3 (the server's sentence, the box keeps what was typed, a retry is the same button); Help 2 (the dialog is the only help). Total 30 of 40, "good, address the weak areas": the weak areas are outside this job (a help page, an undo for a delete).

### Personas (inferred)

- Alex (power user): the Timeline tab opens straight on the chart; Escape and the same button leave Expand; the Gantt's keys are unchanged. No red flag left.
- Sam (keyboard and screen reader): the button has a name, a state and a title; the cover is a labelled region and the page behind is `inert`; focus lands on the button after each move; the dialog is a Radix alert dialog (Cancel is focused on open, Escape closes, focus returns to the menu's button); the sentence of a refusal is announced. One open point: the legend's sideways scroll is reachable by keyboard on a phone only because it has `tabindex="0"`; how a screen reader reads that region was not tried.
- Casey (phone): the band is shorter (title, one summary line, tabs), the toolbar wraps to two or three rows, the legend is one line, the chart keeps about four or five rows at 390 x 844 (names first, as before), and Expand gives it the whole content area. The actions menu button and the Back button are 28 and 32 px high, below 44: both are the product's existing sizes, not changed here.
- Riley (stress): a window too short for the page (under 28 rem) falls back to page scroll instead of crushing the chart; a very long project name wraps in the dialog title; a project with no task or no workstream gets a dialog with no "stay" sentence; a project that is already gone answers 404 and the sentence is shown; two tabs deleting the same project: the second gets 404 and says so.

### Not verified

No browser: nothing was looked at in pixels. The shell's breadcrumb height (36 px), the heights of the band (about 90 px on this tab), the tab row (about 34 px), the toolbar (32 px a row) and the legend (two lines at a wide window) are read from the classes and are estimates. The number of rows seen at 1440 x 900 (about 12 without unscheduled tasks, about 10 with a one-line tray) and at 390 x 844 (about 4 to 5) is arithmetic on the row height of 36 px and the header of 56 px (`GANTT_ROW_HEIGHT`, `GANTT_HEADER_HEIGHT`), not a measurement. Not seen: the focus ring on the Expand button and in the cover, how a browser treats a node that is moved while it has focus, scroll restoration after the move in a real browser, `inert` on the shell's scroller in Safari, the dark theme, `dvh` on a phone with a collapsing address bar, the Radix alert dialog over the cover. The impeccable detector and `shot` did not exist.

## F4: organization-project link

Surfaces: the Projects tab of a CRM organization (the header row, the "Link project" popover, the "Unlink" question and the rows), and the "Organization (optional)" field on the first step of the project form (create and edit). The opportunity page uses the same tab and is unchanged for the person: no header row, no actions.

### Method and what could not run

- Impeccable `critique`, then `polish`: the launcher (`scripts/impeccable`) is not installed (same as F3), so no `context`, no detector, no `shot`. Method: DEGRADED, single-context (no launcher, and this track may not start a sub-agent): Assessment A (design review) was done from the source against the skill's rubric, Assessment B (detector, overlay) did not exist [verified: `impeccable context` failed on a missing file]. No PRODUCT.md or DESIGN.md exists in the repo; the design system was read from the neighbouring screens (`SearchableSelect`, the removed customer picker in git history, the organization page's own notices, the F3 notes above).
- `unslop`: invoked; audit against its signs list. Result: no slop to remove (no gradient, glow, blur, emoji, uppercase or tracked label, exclamation mark, hype word, looping motion; tokens only; one icon set, 16 px at 1.5 stroke, hidden from a screen reader; one accent). Nothing was restyled. The two things that read as exceptions are kept on purpose: `py-1.5` (6 px, the product's own control padding) and the sentences that end in a full stop ("Project linked.", "No projects are connected yet." are the server's and the owner's own sentences). One change: the project count takes `tabular-nums`.
- `web-design-guidelines`: invoked; the bundled rules were applied to the three new files. Applied: a row is a real link (`next/link`, `prefetch={false}`) so a new tab and a copied link work; the popover search placeholder ends in "…"; fallback errors say what to do next ("Try again."); `aria-live` status lines; `aria-activedescendant` in the form's list; `overscroll-contain` on both scrolling lists; `min-w-0` and `truncate` on every name. Not applied: Title Case for buttons and headings (the owner's sentence-case rule and `lib/task/project-design-rules.test.ts` govern; the project form's own neighbours are Title Case, so "Organization (optional)" sits beside "Domain / Category" in a different case: kept, see O1).
- Gate: the four new files (`crm-projects-tab.tsx`, `crm-project-link-picker.tsx`, `project-organization-field.tsx`, `lib/task/project-organization.ts`) were added to the NEW list of `lib/task/project-design-rules.test.ts` (every rule, no ceiling) and pass; `create-project-modal.tsx` stays inside its legacy ceilings [verified: run].

### Findings and what was done

Single reviewer, code read, P0 (blocks) to P3 (polish).

| # | Surface | Finding | Severity | Done |
|---|---|---|---|---|
| F1 | Organization field | Escape inside the open list closes the whole project form (Radix listens for Escape on the document in the capture phase, before any React handler can stop it), throwing away the other steps | P1 | A window-capture listener closes only the list; a test drives the real dialog, and a mutation (a bubble-phase listener) makes it fail [verified: run] |
| F2 | Tab | A link or an unlink changed the list with nothing said to a screen reader, and focus was lost with the button that held it | P1 | An always-present polite status line says "Project linked." or "Project unlinked."; the same words show in the header; focus goes to the linked row, to the button that asked after Cancel, and to the Link project button after an unlink |
| F3 | Rows | A row was a button that navigates: no new tab, no copied link | P2 | A real link to `?project=<id>` on the Projects screen's own route from the menu |
| F4 | Popover rows | The keyboard focus mark was a background step (low contrast against the panel) | P2 | An inset ring in the product's ring token on the options and on the row link |
| F5 | Lists | The highlighted organization was not exposed to a screen reader, and neither list said how many matched | P2 | Option ids with `aria-activedescendant`; a polite "N projects found." or "N organizations found." |
| F6 | Phone | Link project, Unlink, the question's buttons and Remove organization were 28 px high | P2 | 40 px (36 px for Remove) under `sm`; the form's field is 44 px as before |
| F7 | Popover | At 390 px the 26 rem panel, right-aligned to the button, could pass the left edge by about 8 px | P2 | Width is the smaller of 26 rem and the viewport less 4 rem |
| F8 | Errors | The fallback sentences gave no next step | P2 | "Try again." added where the server gave no sentence of its own |
| F9 | Popover | A project another organization holds could look like a dead row | P2 | It is shown, dimmed, with "Linked to <name>" and `aria-disabled` (still focusable and read), and cannot be chosen |
| F10 | Header | The count was set without tabular figures | P3 | `tabular-nums` |

Open, not changed (inferred, P3 unless said): O1 the label is sentence case where its neighbours are Title Case (the owner's rule wins; one string to change); O2 the unlink question replaces the row's content, so the row grows by a line (an inline question is the lighter choice than a dialog for a reversible action); O3 an option's inner radius is `rounded-md` inside a `rounded-lg` panel with 4 px of padding (the nested rule asks for 4; `SearchableSelect` does the same); O4 (P2) the organization page's own Edit and Transfer Ownership buttons are shown whatever the person's rights are; only the new actions follow the menu right (`can_edit` on the Organizations rows), because the page had no rights check to reuse.

### Layout decisions (from code; no browser was run)

- Tab: with projects and the right to edit, one compact row on top: "N projects" on the left (with the notice after it), the Link project button on the right (outline, small, icon and word); under it the list as before (a divided list in a bordered box, no new card). With no projects the existing empty state carries the sentence "No projects are connected yet." and, for an editor, the button inside it. A person who may not edit sees the list as it was, with a link on each row.
- Popover: opens under the button, right-aligned (centred when the button is in the empty state), 26 rem at most; a search box on top, a list at most 18 rem high that scrolls, a note when the server's 50 are all shown, the server's refusal sentence at the foot. Name and status badge on the first line, the code and who holds it on the second.
- Form: the first step's Category becomes a two-column row with Organization (one column under `sm`); the list opens under the field, inside the dialog (not through a portal); a remove mark sits inside the field at the right.

### Heuristics (inferred, 0 to 4, single reviewer, after the fixes above)

Visibility of status 3; Match with the real world 3 ("Link project", "Linked to Sunrise Academy", "The project stays; only the connection is removed"); User control 3 (Escape, Cancel, remove); Consistency 3 (the product's own Button, StatusBadge, EmptyState and SearchInput; the old customer picker's keys); Error prevention 3 (a project another organization holds cannot be chosen; the unlink is asked once; the form sends nothing it cannot be sure of); Recognition 3; Flexibility 3 (arrow keys, Enter, Escape; no bulk link); Aesthetic and minimalism 3 (no new card, one row of header); Error recovery 3 (the server's sentence next to the action, the popover and the question stay open); Help 2 (no inline help beyond the hint on an unavailable field). Total 29 of 40, "good, address the weak areas".

### Personas (inferred)

- Alex (power user): types and Enter in the list; Down from the search box moves into it; Escape closes only the list. No bulk link: one project at a time.
- Sam (keyboard and screen reader): every control has a name; the list state is a status line; the highlighted option is announced; the dimmed rows are read with their reason. Not heard in a real screen reader.
- Casey (phone): the actions are 40 px; the popover stays inside the screen; the form field is 44 px. The popover opens under the button, not in the thumb zone.
- Riley (stress): a very long project or organization name is truncated, never wraps the row; a server that refuses a link shows its sentence and keeps the list; a refused organizations list leaves the project's connection exactly as it was; a project that vanishes between the list and the click answers 404 and the sentence is shown.

### Not verified

No browser: nothing was looked at in pixels. The popover's placement near the right edge and the bottom of the page, its stacking over the tabs below the card, the focus rings, the dark theme, the phone widths, the hover states and how a real screen reader reads the status lines and the dimmed rows were not seen. The Escape rule was proved in the repo's fake browser against the real Radix dialog, not in Chrome. A route change through `next/link` was not run (the fake browser does not follow it); the link's address is asserted. The impeccable detector and `shot` did not exist.
