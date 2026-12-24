# web-design-guidelines audit, Track B (frontend), 21 Dec 2026

Skill: `web-design-guidelines` (Vercel Web Interface Guidelines, pinned snapshot `references/command.md`, SHA-256 `d246b026...e0234`), invoked by Track B before building and applied to the finished files after.

Method [ran]: read each file against every rule of `command.md`, plus six greps over the nine rendered files for the mechanical rules (`transition-all`, `outline-none` without a focus ring, `autoFocus`, `div`/`span` with `onClick`, a straight `...`, a straight double quote in JSX text, a decorative icon without `aria-hidden`). Every grep came back empty after the fixes listed under "Fixed during the review". Then `node node_modules/eslint/bin/eslint.js` over the same files: clean (see the note on `document-detail-dialog.tsx` at the end).

**Nothing here was seen in a browser.** This audit reads source. Contrast, target size and the 390 px layout are asserted from the classes, not measured. The lead's browser run decides them.

Files reviewed (g2gv0): `components/domain/help-guides/{guide-list,guide-reader,module-nav,help-guide-screen,help-sheet,help-placement-fields,help-guide-document-panel,help-insights}.tsx`, `app/platform-services/help-guide/page.tsx`, and the edits in `document-upload-dropzone.tsx`, `document-detail-dialog.tsx`, `document-library-view.tsx`, `platform-services-subheader.tsx`.

## Findings that remain (all advisory or a conflict between two rule sets)

```text
## components/domain/help-guides/help-guide-screen.tsx

help-guide-screen.tsx:178 - list is up to 200 rows, rule says virtualize above 50: not done. Rows are plain buttons with no images, so cost is low; add `content-visibility: auto` on the row if the lead sees scroll jank with a real list
help-guide-screen.tsx:178 - `lg:h-[max(30rem,calc(100dvh-19rem))]` is an estimate of the room left under the page header. Unverified: check at 1440x900 and 1280x720 that the three panes neither clip nor leave a band
help-guide-screen.tsx:161 - placeholder "Search guides, for example: leave request…" ends with … and shows an example (web-design-guidelines). unslop prefers a bare "Search". The example wins here because a first-time reader is the audience

## components/domain/help-guides/guide-reader.tsx

guide-reader.tsx:89 - `#view=FitH` on the blob address is a Chrome PDF viewer hint; Firefox and Safari ignore it. Harmless, not verified in any browser
guide-reader.tsx:89 - iframe has `title`; no `width`/`height` attributes (it fills an absolutely positioned box, so there is no layout shift)

## components/domain/help-guides/help-guide-document-panel.tsx, help-placement-fields.tsx

help-placement-fields.tsx - forms inside the upload dialog and detail dialog do not warn on navigation with unsaved changes (rule: "Warn before navigation with unsaved changes"). They are short, in a dialog, and a closed dialog loses nothing the file does not already hold; left as is
help-guide-document-panel.tsx:206 - removal is confirmed inline ("Remove it from the Help guide?", Remove / Keep it), not in a second modal, so a destructive action has a confirmation and no stacked dialogs

## Copy rule conflicts (product wins)

all files - rule says Title Case for headings and buttons (Chicago). The product writes sentence case everywhere (Platform services, Open Role & Permissions, Add to Help guide). Sentence case kept so the screen matches its neighbours; unslop says the same
all files - rule says `&` over "and" where space is tight: used in module names that come from the server ("Sales & Marketing"); nothing of mine abbreviates

## Page frame (not Track B's)

page.tsx - no skip link, no `<main>`: the shell (`GtgPageShell`) owns both. ServiceShell renders a small "Platform service" label above the title; it is the product's frame, shared by every console, and is not removed here
```

## Passed, with where [source]

```text
Accessibility
✓ every control has a visible label or an aria-label: search (help-guide-screen.tsx:157-162, help-sheet.tsx:161-166), module select (module-nav.tsx:79-86, label "Module"), the three selects and the summary input (help-placement-fields.tsx, each with a <label htmlFor>), the two checkboxes (wrapped in <label>, so label and control share one target), Yes/No (guide-reader.tsx, aria-label "Yes, this guide was useful" / "No, this guide was not useful": the visible word is inside the name)
✓ no icon-only button: the only one is the sheet's own close, which has sr-only "Close"
✓ every decorative icon has aria-hidden (grep: none without)
✓ <button> for actions, <Link>/<a> for navigation: rows, rail, Yes/No, Edit/Remove are buttons; Open this screen, See all help, Open in Document Library, Add a guide, Open full size are links
✓ semantic structure: page h1 (ServiceShell), "Guides" sr-only h2, group headings h3, reader title h2, sheet title h2 (SheetTitle); nav aria-label="Modules"; article aria-label=title; iframe title
✓ async updates announce: result count (help-guide-screen.tsx:313, aria-live polite), "Thanks, noted." (guide-reader.tsx:147, role=status), save/remove results (help-guide-document-panel.tsx:69, aria-live polite), empty and error messages (role=status), loading (role=status)
✓ aria-current on the selected row and module

Focus
✓ every interactive element has focus-visible:ring-*; no `outline-none` without a ring (grep: none)
✓ the sheet is Radix Dialog: focus trapped, Escape closes (tested: help-sheet.test.tsx "closes with Escape"), focus returns to the trigger (Radix default; not asserted by a test)

Forms
✓ search input: name="q", autoComplete="off", type=search, placeholder ends with … and shows an example; no autoFocus anywhere
✓ native <select> with explicit bg-background / text-foreground (Windows dark mode rule)
✓ checkbox and label are one hit target
✓ the Upload button is disabled with a reason shown ("Choose a module for the Help guide, or untick it.") while the Help section is ticked and incomplete

Animation
✓ no `transition: all` in any file of mine (grep: none); only transition-colors and one transition-transform (chevron), which is motion-reduce:transition-none
✓ skeletons carry motion-reduce:animate-none; the only other motion is the existing spinner on a load and the sheet's own slide

Typography
✓ … not ... in every string a person reads; curly quotes “ ” in "No guide matches “x”"; tabular-nums on every count; text-balance on the reader title; non-breaking space in sizeText()

Content handling
✓ break-words / truncate / line-clamp-2 on every text that comes from a guide; min-w-0 on flex children; empty, loading, error and "denied" are drawn for the list, the reader, the sheet and the document tab
✓ a very long title wraps (guide-list.tsx:73, guide-reader.tsx:65); a very long module name truncates with the full name in `title` (module-nav.tsx:59)

Navigation and state
✓ the address is the state: ?module=, ?guide=, ?q= (tested: help-guide-screen.test.tsx); search wording uses replace so typing does not fill history
✓ links are real links (Cmd/Ctrl-click works)
✓ destructive action (remove a placement) has a confirmation, and says the document stays

Touch and interaction
✓ touch-manipulation on the rows and rail; overscroll-behavior: contain on the sheet's list
✓ targets: rows min-h-14, buttons h-10, rail rows h-10, selects h-10, links h-10. The Document Library rail entry is h-8 because it must match its neighbours (Recent, Starred, Bin)

Dark mode and theming
✓ tokens only (text-foreground, text-muted-foreground, bg-muted, bg-primary/10, border-border). No hard-coded colour in any of the nine files

Locale
✓ dates by Intl.DateTimeFormat (guide-model.ts updatedText), from the date part only so the day cannot move with the time zone

Hydration
✓ useMediaQuery has a server snapshot of false; nothing renders a date or a count before data has loaded
```

## Fixed during the review

1. Heading outline: the list section had h3 group headings under no h2. Added an sr-only "Guides" h2 (help-guide-screen.tsx:186).
2. Skeletons did not honour reduced motion: added `motion-reduce:animate-none` (three places in help-guide-screen.tsx, one in help-sheet.tsx).
3. The disclosure chevron animated under reduced motion: added `motion-reduce:transition-none` (help-insights.tsx:23).
4. Rows and rail had no `touch-manipulation`: added (guide-list.tsx:68, module-nav.tsx:61).
5. Selects and checkboxes had no `name`: added (`help_module_link`, `help_place_link`, `help_content_type`, `module`, `help_publish_now`, `help_as_guide`).
6. ESLint `@next/next/no-assign-module-variable` on six local variables called `module`: renamed. One unused `eslint-disable` removed.

## Lint note

`node node_modules/eslint/bin/eslint.js` over the nine files above, the dropzone, the subheader and the Help folder: clean [ran].

Two shared files report errors that were there before Track B, in lines Track B did not touch [ran: eslint, then `git diff -U0` for the hunks]:
- `document-detail-dialog.tsx`: three `react-hooks/set-state-in-effect` errors at lines 150, 238 and 427 (the history, related-documents and edit-draft effects). Track B's hunks are at 33, 44, 102-109, 283, 336 and 346.
- `document-library-view.tsx`: `react-hooks/purity` at 550 and four `react/no-unescaped-entities` at 1370, 1386 and 1993. Track B's hunks are at 79-80, 573, 603-604 and 1624-1625.

## Round 2 (after the lead's browser run) [source; nothing re-measured]

- Placeholder: the example ("for example: leave request…") is shown from 640 px up; below it the placeholder is "Search guides…" so it is not cut off on a phone. Both end in "…" (help-guide-screen.tsx, `ROOMY_SEARCH_QUERY`).
- Reader header: "Open the PDF" is an `<a target="_blank" rel="noopener noreferrer">` to the blob, `h-10`, visible at every width; "Open this screen" stays the one primary action (full width on a phone).
- Help section of the upload dialog: the kind-of-help hint is an sr-only description plus the select's `title` instead of a visible paragraph; the field is still labelled and described for a screen reader. The rows are `sm:grid-cols-2`, so there is one column below 640 px. The checkbox row is a single 40 px label (box and text are one target).
- Still advisory and unverified: the dialog height with the section open (about 750 px by estimate), and the Chrome-only `#view=FitH&navpanes=0` hint.
