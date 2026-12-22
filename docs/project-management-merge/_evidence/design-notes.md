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
