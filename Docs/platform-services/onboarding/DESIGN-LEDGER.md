# Unslop ledger: Onboarding

Date: 21 December 2026

Scope: the new Platform Services > Onboarding screen (`/platform-services/onboarding`, also `?module=<module>` from each module's strip), its module list, journey view, People tab and the return bar that shows on the real screen a step opens. The screens are new, so the audit below is of the surfaces they sit on and the nearest existing patterns they must not copy.

Credit: Unslop by heydamir, CC BY 4.0. Impeccable `onboard.md` was read for the onboarding rules (Operate mode: get a person to the next real action, make it optional, never block). The Web Interface Guidelines review is recorded near the end.

Status: direction written BEFORE any component (copy of CONTRACT section 10). Audit, passes and checklist filled in as built on 21 Dec 2026. **Browser pass done by the lead on 21 Dec 2026** (real Chromium, real login, real API; evidence in `_evidence/lead/browser-*.txt`, screenshots in `D:\dev\onb-browser-2026-12-21\`, outside the repo): the PENDING checks below are now closed with what was measured, and the lead's own findings are in section "Lead's browser pass" at the end.

## Direction (copied from CONTRACT section 10, written before components)

- **Product**: a guide inside G2G that shows each person which setup and first-use steps are left for their role and modules, proved from real data, and opens the real screen to do each one.
- **Character**: plain, exact, patient. (Not clean, modern, premium.)
- **World**: the handover checklist an office manager works through when a new branch opens: ruled lines, a checkbox, a short note beside each line.
- **Moments**: (1) the "Found" line on each step, the real number the system found (`Found 3 departments`), set in tabular figures; (2) the single open next step with its one primary button.
- **Signature**: the checkbox. Empty box = to do, box with a tick = the system found the proof, dash = skipped, dotted box = waiting on another step. Nothing else in the product looks like it. Status is also always written as text.
- Tokens: the repo's own (Geist, `--primary hsl(221 83% 53%)` as the only accent, `--radius 0.5rem`, `surface` / `surface-muted` / `border`). Use `PlatformShell` with `quietHeader`. Do not use `.g2g-premium`, gradients, glows, emoji, uppercase tracked labels, pulsing, `transition-all`, `hover:scale`.
- Layout: central page = module list on the left (name, "3 of 8", a thin bar), journey on the right; below 640 px the list becomes a select. With `?module=` the list is hidden and the journey fills the page. The next step is open; others are one line; done steps sit under "Show completed (n)". Touch targets at least 40 px; visible focus ring; keyboard order follows reading order; `aria-live="polite"` on progress changes.

Template check (swap the product name for another product's: would the screen still fit?). No: the screen's own nouns are "Found 3 departments", "Done when at least one department exists", "Show completed (4)" and a checkbox that is a proof, not a tick the person makes. The signature (the proof checkbox) only means something in a product whose steps are proved from its own records.

## Signs found (audit)

Each line is a sign from `C:\Users\MILAN\.claude\skills\unslop\references\signs.md`, where it lives, and what this screen does about it. Locations are `g2gv0` paths read on 21 Dec 2026.

1. Hue gradient banner: `components/shell/platform-shell.tsx:110`, the default Platform Services header (indigo to slate). Avoided: the page opts into `quietHeader` (neutral `bg-background`), as Field settings does. Shared file not edited.
2. Uppercase, widely tracked eyebrow at an arbitrary 11px: `platform-shell.tsx:125` (default header only). Avoided by `quietHeader` (sentence case, `text-sm`).
3. Raw indigo service icon: `app/platform-services/_components/ServiceShell.tsx:71`. Avoided by `quietHeader` (`text-primary`).
4. Hue gradient strip behind the module pills, bold uppercase tracked label, `transition-all` on three pill classes: `components/shell/platform-services-subheader.tsx:148,150,180,203,218`. The new Onboarding pill appears in this strip. Shared file, not part of this track. Recorded for the lead; not changed.
5. `transition-all` on the progress fill and a bold percent label: `components/ui/progress-bar.tsx:7,64`. Not used: the thin bar is drawn here as a plain two-element track with a static fill (a width that animates is also banned by pass 9).
6. `animate-pulse` on the skeleton primitive: `components/ui/skeleton.tsx:11`. Not used: loading rows are static muted blocks with a text status.
7. The partial onboarding that exists today, `components/domain/onboarding/next-steps-panel.tsx` (dashboard, 13 steps): a `rounded-xl` card, a check icon beside the title, items as bordered cards, a local optimistic removal of a dismissed step (line ~100). Not a visual sign of slop, but its pattern (progress that can be dismissed locally) is the opposite of this screen's rule: derived state is never changed by hand, so there is no optimistic update here.
8. `.g2g-premium` (`app/globals.css:703`): blue-tinted gradient ground, hover lift, 220ms enter animation. Not used.
9. The empty-state primitive: `components/ui/empty-state.tsx` draws a 2px dashed box with `py-16`. Not used: empty and finished states here are one plain sentence in the flow of the page.

Not found on the new surfaces (they did not exist yet): emoji, gradient text, glows, blobs, hype claims, greeting headlines, exclamation marks, fake data, a generated-image slot. A "New" badge is excluded by the house rules: a journey the person has not opened is a plain sentence ("Not opened yet") and a plain count, never a badge or a sparkle.

## Nine passes (as built)

All values are from the repo's own tokens and Tailwind classes; files are in `g2gv0/components/domain/onboarding-guide/`.

1. Spacing. Step rows share one height (`min-h-10`, 40) and one gap (`gap-1`, 4); an open step's panel is indented 32 (40 from `sm`) with a 16 left padding and 8 between its lines; module rows are `min-h-12` (48) with a 4 gap; list and journey are 24 apart (`gap-6`); the journey header is 16 above its list. Two values are 2px nudges inside small controls and are not on the 4px scale: `gap-1.5` between a module's name line and its bar, and `py-2.5` in the People table cells (keeps a row at 40). No `[Npx]` arbitrary values (a test scans the rendered classes for `text-[Npx]`).
2. Colour. Only repo tokens: `bg-background`, `bg-muted`, `border-border`, `text-foreground`, `text-muted-foreground`. One accent (`primary`) on exactly four things: the tick of a found step, the filled part of the thin bars, the one primary button, and the focus ring. `destructive` appears only on an error sentence and its border, always with words. No gradient, glow, blob or colored shadow (a test scans the rendered classes).
3. Icons. Two lucide chevrons (`size-4`, stroke 1.5, `text-muted-foreground`, `aria-hidden`) and nothing else. The checkbox is drawn (`step-mark.tsx`), not taken from a set: it is the signature.
4. Copy. Plain words; sentence case; no exclamation marks, emoji, "New" badge or trailing period on a short string; no word from the banned list. A test reads everything the screen draws (open and closed rows, the completed list, the skip question) against the banned list, `!`, emoji and the word "New". Examples: "Found 3 departments", "Done when at least one leave type exists", "Show completed (4)", "Not opened yet", "This step is no longer available to you".
5. Type. Geist (the repo font, no change). Sizes `text-xs` 12 / `text-sm` 14 / `text-lg` 18; weights 400 and `font-medium` only (a test finds no `font-bold` or `font-semibold`); `tabular-nums` on every figure (progress sentence, "n of m", the Found line, People progress, page counts); no uppercase, no tracking, no italic.
6. Layout. Central page: list 16rem left, journey right from 640px (`sm:grid-cols-[16rem_minmax(0,1fr)]`), a native select below; the list is not drawn when there is only one journey to choose from, and not when `?module=` pins the page. The next step is open, the others one line, done steps under "Show completed (n)". The journey column is `max-w-3xl`. People: a three-column table (person with role underneath, progress, next step), inside a focusable scroll region so the page itself never scrolls sideways.
7. Details. Row and button radius 8 (`rounded-md`); selects use the repo input radius (`rounded-lg`); the checkbox corner is 3 on a 20 box; thin bars are 4 tall and fully round; hairline borders only; a row's hover and selected state is one surface step (`bg-muted`). Visible `focus-visible:ring-2 ring-ring` on every control (a test asserts the class on every button, link, select and textarea).
8. Visuals. None. App screen: the moments are the Found line and the open step. No generated image, no illustration, no empty-state box.
9. Motion. Nothing loops or moves. Hover and focus are `transition-colors` only. No width or height animation (the bars are static widths), no `animate-pulse` (loading is static blocks plus the words "Loading your steps…"), no `hover:scale`. The one dialog uses the repo's `AlertDialog` primitive unchanged.

## 19-item checklist

| # | Checklist item | Result | Evidence / note |
|---:|---|---|---|
| 1 | Direction is written and every pass follows it | PASS (read) | Direction above, written before the first component |
| 2 | Spacing uses the 4px scale and equal things match | PARTIAL | Rows are equal by construction (`StepRow`); two 2px nudges named in pass 1 |
| 3 | Icons, labels and numbers align | PASS (looked at, 1440 and 390) | Checkbox, title, status word and chevron sit in four aligned columns; the figures ("2 of 5") are right-aligned in one column in the module list |
| 4 | One tinted neutral ramp, three text roles, one accent with enough contrast | PASS | Tokens only; axe's `color-contrast` rule ran on every state in the browser pass (desktop and 390 px) and reported no violation. No separate ratio table was made |
| 5 | No hue gradients, gradient text, glows or blobs | PASS (verified) | `onboarding-screen.test.tsx`, "draws none of the things the design direction rules out" |
| 6 | No emoji left in the interface | PASS (verified) | Same file, copy scan |
| 7 | One icon set at one size and stroke | PASS (read) | Two lucide chevrons, `size-4`, stroke 1.5 |
| 8 | Type chosen for the character, weights 400 to 600, no uppercase tracked labels, no italic | PASS (verified) | Test finds no `font-bold`, `font-semibold`, `uppercase`, `tracking-*`, `italic` |
| 9 | RTL | NOT APPLICABLE | English screens in this run |
| 10 | No exclamation marks, no trailing periods on short strings, no greeting headline, no unverified claims | PASS (verified) | Scan test for `!`; full sentences keep their period, labels and buttons have none |
| 11 | Numbers in one format with tabular figures | PASS (verified) | `tabular-nums` test; counts are plain integers, page totals use `Intl.NumberFormat('en-IN')` |
| 12 | Nested radii add up | PASS (read) | No card inside a card; a 3px checkbox corner in a 40px row; 8px rows |
| 13 | Table row states read apart (People tab) | PASS (read) | Header cells on `bg-muted/50`, rows hairline-separated, the table region shows a focus ring; rows are not selectable, so there is no selected state to tell apart |
| 14 | Buttons share the control radius | PASS (read) | The `Button` primitive for the dialog, the pager and the primary link; list rows are `rounded-md` |
| 15 | A hero has a real visual | NOT APPLICABLE | App screen, no hero |
| 16 | First screen composed as a whole, no dead band | PASS (looked at) | Header, role line, tabs, module list and the open next step are all in the first screen at 1440 x 900; the area right of the list is plain white space by design (a list, not a dashboard) |
| 17 | No looping or bouncy motion, one easing curve, no animated layout properties | PASS (verified) | Test finds no `animate-*`, `transition-all`, `hover:scale`; nothing sets an easing |
| 18 | Template check | PASS (inferred) | See "Template check" above |
| 19 | Touch targets at least 40px, visible focus ring | PASS at 390 px; one note at desktop | MEASURED in the browser: at 390 px every control inside the guide is at least 40 px tall (a_admin and a_emp). At 1440 px the three TAB buttons are 38 px tall: they belong to the shared `PageTabs` scaffold (another session has uncommitted edits in it, so it was not touched); the 40 px house rule is for a phone and holds there. Focus ring: Tab reached every step row and the primary button and each showed a computed ring/outline |

## Web Interface Guidelines review (`web-design-guidelines`, rules read from the skill's `references/command.md`)

Reviewed by reading every file in `components/domain/onboarding-guide/` and `app/platform-services/onboarding/page.tsx` against each rule group. Findings and what was done:

- `step-row.tsx`, `module-list.tsx`, `journey-view.tsx`: controls had no `touch-action: manipulation`. Added `touch-manipulation`.
- `journey-view.tsx` heading: could leave a widow. `text-balance` added.
- `people-tab.tsx`: Previous and Next had no names that say what they page. `aria-label="Previous page"` and `"Next page"` (both contain the visible word). The total was a bare integer: now `Intl.NumberFormat('en-IN')`.
- `people-tab.tsx`: the scrollable table region was not reachable from the keyboard. `tabIndex={0}` with `role="region"` and a label.
- Rule "Title Case for headings and buttons": NOT followed on purpose. The house rule (CONTRACT section 0 item 6) and unslop both say sentence case; the owner's rule wins over the generic guideline.
- Passed with no change: icon-only buttons (none), form labels (select and textarea have `<label htmlFor>`), `<button>` for actions and `<Link>` for navigation, decorative icons `aria-hidden`, `aria-live="polite"` on progress and on the announcement region, visible `focus-visible` rings and no bare `outline-none`, no `transition: all`, no blocked paste, errors inline with `role="alert"`, a confirmation before skip and mark as done, URL state for tab and journey, `Loading…` with the ellipsis character, an empty state for every list, `min-w-0`, `break-words` and `truncate` on long names, native select with explicit colours, dates through `Intl.DateTimeFormat`.
- Not applicable: images, safe areas, preconnect, virtualisation (a People page is at most 50 rows).

## Build log

- 21 Dec 2026: ledger and direction written first; registry, launcher, services, helpers, screen, return bar and tests built after. Test counts are in `_evidence/f/PROGRESS-F.md`.
- Mutation checks on the screen tests (focus refetch removed, checkbox shown to assistive technology, People tab shown to everyone, no re-read after a change, a skipped step edited before the server answers, a banned word in copy, return marker dropped, no "seen" call): each is caught by at least one test. The optimistic-update mutation first SURVIVED, which led to the test "while the request is out the step still reads To do".
- 21 Dec 2026, after the lead's note: the two tabs group by scope, not by kind (CONTRACT section 11). A use step the organisation shares sits on Organisation setup; a personal setup step sits on My start.
- Not done and not claimed: any rendering in a real browser, axe, contrast measurement, and the 390px / 1024px / 1440px screenshots. Those are the lead's browser pass.


## Lead's browser pass (21 Dec 2026)

Real Chromium, signed in as seeded people (administrator, HR manager, salesperson, ordinary employee, a person with no role, a brand-new organisation's administrator), against my own API server on port 8070 and the real dev database. Scripts: `_evidence/lead/onb_pass_2_journeys.cjs` (+ `onb_browser_lib.cjs`). Results: `_evidence/lead/browser-run2-full-log.txt`, `browser-rerun-S1/S4/S5.txt`.

What was measured, not assumed:
- **The two doors.** Nine-grid: an Onboarding tile pointing at `/platform-services/onboarding` for the administrator, an ordinary employee and a person with nothing to do; no Integrations tile; the old HR hiring tile is gone. Down-arrow strip inside a module screen: an Onboarding pill carrying `?module=<module>`, no Integrations pill. The pinned page (from the strip) and the central page list the same HRMS steps with the same statuses.
- **The default tab.** The administrator lands on Organisation setup. The first draft opened on My start for everyone; changed after the first look (the tab order is now Organisation setup, My start, People; the first tab is left out of the address).
- **Doing it for real.** The next step's button opens the real screen of the product with `?ob=<step>`; the return bar there says "Onboarding: <step title>" and "Back to checklist"; the way back lands on the checklist. A department created elsewhere flips the step to Done when the person returns to the window (no reload) and back to To do when it is deleted.
- **Skip.** A plain confirmation with an optional reason; the step reads Skipped, survives a reload, shows who and why, and Reopen brings it back.
- **Quiet states.** No role: one plain sentence. Nothing to do: one plain sentence. No empty page. (For a person with no role the PRODUCT's own menu calls fail with 400/403; the guide's own calls do not. That is the product's behaviour for such accounts, not the guide's.)
- **Phone, 390 px.** No horizontal scroll; the module list is a native select; every control inside the guide at least 40 px; axe: no violation (administrator and employee).
- **Keyboard only.** Tab reaches the step rows and then the primary button; Enter opens and closes a row; every step row and the primary button show a focus ring; Escape closes the confirmation and nothing is skipped by leaving it.
- **axe-core** on the guide at desktop and 390 px: no violation.

Found and fixed during the pass: (1) the default tab; (2) `Found 0 of 1` under steps that prove "fields are filled": the screen now prints no line at zero, a count only before a counted detail ("Found 4 leave types"), and a whole sentence as it is ("Still blank: registered address, industry"); (3) a step that turns Done moves under "Show completed (n)", which the test had to account for.

Not done by a person: no first-time non-technical person has used the screen yet; the Gujarati task script in the handover is ready for that.


---

# 23 Dec 2026: direction changed by the owner. The visible screen follows the K12 onboarding screen

**Why.** After the first release the owner asked that the design of Onboarding be like his K12 project (`lms_k12/app/general/onboarding`), with everything else unchanged and onboarding still working properly. This section SUPERSEDES the "quiet handover checklist" direction above for what the person sees (the world, the signature checkbox, the single blue accent, weights 400/500, no gradients, no uppercase labels). It does not change the engine, the API, the visibility rule or any word of the contract.

**Raw material read (not a summary of it):** `OnboardingPage.tsx` / `_components/onboarding-ui.tsx` (status vocabulary, `ProgressMeter`, `OnboardingPanel`), `page.tsx` (module cards), `ModuleJourney.tsx`, `JourneyRibbon.tsx` (the serpentine geometry), `StepDrawer.tsx`, `JourneyEndLaunch.tsx` + `journey-launch.css`, and the K-12 ERP Design System readme and tokens.

## What was taken, what was changed, and why

| K12 element | In Onboarding now | Why it differs |
|---|---|---|
| Module cards grid (home) | `module-cards.tsx`: a card per journey (name, one line, "3 of 8", bar, "Next up", "Not opened yet"), the chosen one with the blue border | A card is a button that chooses the journey on this same page (K12's is a link to another page), so the two doors and `?journey=` keep working. Below 640px a native select (eight cards would push the journey off the screen) |
| Progress panel and legend | `onboarding-ui.tsx`: panel, `ProgressMeter` ("3 of 7 done, 1 skipped"), legend of five colours | No percentage: the contract gives counts, and a percentage of a count that leaves skipped steps out would say more than the server does |
| Serpentine ribbon of chevrons, hairpin turns | `journey-ribbon.tsx`, K12's geometry kept (interlocking notches, flat edges at turns, row direction by parity, SVG turns) | The marker above a segment is its NUMBER (K12 repeats the viewer's initials on every segment); a title may take two lines; ONE layout at a time so each step has one id; the two right-to-left polygons are the other way round from K12's (found in the first browser look); the focus ring is a shadow of the cell because a clip-path would cut an outline off |
| Step drawer on the right | `step-drawer.tsx`, a Radix Sheet: "Step n of m", status badge, why, "What the system looks for", what was found, the one primary button, quiet Skip / Mark as done / Reopen | Everything the old accordion row said, in K12's place for it. K12's free notes box and its Mark complete / Start / Blocked are not here: a step's status is the server's, and the only manual acts are the three the server allows, each with its confirmation and optional note |
| "Go Live" pill | `journey-finish.tsx`: "4 left" (locked), "Next: <journey>" (a button), "All done" (plain text) | K12's opens a dashboard through an overlay with confetti. Here it only ever leads to another journey the guide itself has, and nothing is a button that leads nowhere |
| Owner markers (TRIZ / SCHOOL) | dropped, replaced by step numbers | There is no owner concept in this product |
| Brand violet | NOT taken. The screen uses the product's own blue (`--primary`, #2463eb) through the normal tokens; the ribbon turns are the primary taken toward navy (`color-mix`), so the blue "Next" step does not melt into the turn it runs into | Owner, 23 Dec 2026: "the g2g project's colours, not purple". The brand colour belongs to the product, not to K12; light and dark keep the product's tokens |

## Statuses

The server knows four (`done`, `todo`, `waiting`, `skipped`); the screen draws five. The first step still to do is drawn `next` (the primary blue), but its status stays `todo`: `next` is only a way of drawing, worked out from the list on screen. K12's `in_progress`, `blocked` and `misconfigured` have no equivalent here and are not invented. Every state has its own icon AND its words (ribbon tooltip and screen-reader text, stacked list, badge, legend): never colour alone.

## Rules that stay, and rules that go

Stay: no word from the banned list, no exclamation mark, no emoji, no "New" badge, figures in tabular numbers, targets of at least 40px, every control shows its focus, text on every fill at least 4.5:1 (white on the 700/800 greens, blues and slates, dark ink on the light slate and the amber; the locked pill is 6.6:1 where K12's is lighter).
Go (by the owner's direction): the ban on gradients, the 400/500 weight rule, the ban on uppercase micro-labels and arbitrary pixel sizes.

## Found in the real browser and fixed

1. Right-to-left rows showed a flat joint and a V cut at the turn (the two polygons for those rows were swapped).
2. axe `aria-dialog-name` (serious): the drawer had no accessible name, because giving the title an `id` overrides the one Radix labels the dialog with. The screen now focuses the title through a ref.
3. A `.css` import made every component test fail to load (the tests load components through `tsx`): the stylesheet was replaced by Tailwind classes and inline styles.

## Evidence

29 checks in real Chromium (`ob_preview_behaviour.cjs`, outside the repository): card switch and address, step order, exactly one Next, the pill, cursor on the drawer title, Escape returns the cursor to the step, a waiting step has no screen button, Go to that step, a note typed into the nested dialog, exactly one request with the action and the note, Skipped by whom, a screen reader is told, reopen, finished journey and its Next button, tab order, no positive tabindex, axe clean with the drawer closed and open, 390px: no horizontal scroll, every control at least 40px, the drawer a full-width sheet, no console or page errors. Screenshots at 1440, 1024 and 390 in `D:\dev\onb-k12-2026-12-23`. That pass used a fake server. See the next paragraph for the real backend.

**Seen on the real backend (23 Dec 2026, after the colour change).** A real login through the login page as the administrator account and as an Employee account of the owner's own organisation, against the dev database through a `php -S` of this code on port 8070 and a private copy of the front end. Administrator: the real overview and journey answer without a failure; cards from real data (Organisation 5 of 6, HRMS 4 of 5, Talent 6 of 8, Capability 5 of 6, Tasks 2 of 3, Platform 1 of 4, LMS 4 of 4, Sales and marketing 2 of 2); the real next step "Add your centers" with its drawer; the real Centers screen opened with the return bar ("Onboarding: Add your centers", "Back to the steps") and the way back lands on the journey; the module-strip door draws no cards; People lists 11 people. Employee: only "My start" and the seven modules that person may open (no Organisation setup, no People, no Organisation card). **All eight journeys at 1280 and 1024 pixels with the real sidebar open: no title cut, no sideways scroll** (the ribbon gets 838 px at 1024), so the ribbon follows the screen width, as K12's does, and the container does not need measuring. No console or page errors. axe on the real shell with the drawer open: one moderate finding, `landmark-main-is-top-level`, on the app shell's own `<main>`, not on these components. These runs only read: the "I opened this journey" write was answered locally (the very first pass, before that guard, recorded one such marker, for Organisation, on the administrator account). **Not done on the real backend:** pressing Skip, Mark as done or Reopen (a real write on the owner's organisation); that is proved against the fake server and by the backend's own tests.
