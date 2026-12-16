# Web Interface Guidelines review of the new Field settings screens (15 Dec 2026)

> **Status: agent report, UNVERIFIED by me.** A subagent applied the installed skill `web-design-guidelines` (Vercel, rules bundled in `~/.claude/skills/web-design-guidelines/references/command.md`, pinned SHA-256 in its `SKILL.md`) to the files below, read-only. Line numbers are the g2gv0 working tree at about 18:40 on 15 Dec 2026 (the editor files and `employee-directory.tsx` were committed as `74a14ae7` straight after). **Nothing here has been checked by me yet.** Tomorrow: check at least the items marked PRIORITY against the source, then fix what is real, test it, and record it in the Unslop ledger. The report is kept as received.

**PRIORITY (by me, from reading the list; each still has to be confirmed in the source):**
1. `field-panel.tsx:250-254` server errors keyed `type / required / scope / sensitive / view_roles / edit_roles` have no control that shows them, so a refused Save can look silent; errors for fields inside the collapsed "More" do not open it. (A person is told nothing.)
2. `employee-directory.tsx:376-378` CSV cells that start with `=`, `+`, `-` or `@` are not neutralised; custom columns add free text written by other people, so a download opened in Excel can run a formula. (Security; the fixed columns had the same gap before.)
3. `add-employee-sheet.tsx:138,499-505` `custom.loading` is unused: the custom fields pop in late and "Next" can validate against an empty list. (The server guard still enforces required.)
4. `employee-directory.tsx:500-502` memo deps omit `load` / `changeStatus` (pre-existing, older than custom fields): row Suspend / Restore can reload with the first render's filters.
5. `dynamic-field.tsx:139,142` phone and e-mail custom fields default `autoComplete` to `tel` / `email`: the browser offers the operator's own number for another person's emergency contact; default should be `off`.
6. Error and status text without `role="alert"` / `aria-live` (`dynamic-field.tsx:224-228`, `custom-field-filters.tsx:128`, directory notices), hard-coded English month names in date answers (`lib/fields/display.ts`), checkbox / radio dead zones between control and label, missing `hover:` states, `inputMode="decimal"` with no minus key on iOS, `export` can be started twice.

---

Written for: the developer who will fix these, with the file and line for each.

## components/domain/fields/custom-field-filters.tsx

components/domain/fields/custom-field-filters.tsx:45-48 - every filterable field draws a w-40 box at once; many fields = rows of boxes above the table; cap or collapse behind "More filters"
components/domain/fields/custom-field-filters.tsx:63,73,77 - label htmlFor hits Select's wrapper <div id> (ui/select.tsx:457), not the combobox button: label click does nothing, name rests on aria-label alone
components/domain/fields/custom-field-filters.tsx:82-88,118-127 - inputs lack name; date input lacks autoComplete="off"
components/domain/fields/custom-field-filters.tsx:122 - inputMode="decimal" but NUMBER (:25) accepts "-"; iOS decimal pad has no minus key
components/domain/fields/custom-field-filters.tsx:128 - "Enter a number" has no role="alert"/aria-live="polite" and no aria-describedby link from the input

## components/domain/fields/custom-fields-section.tsx

components/domain/fields/custom-fields-section.tsx:119 - "Loading custom fields" → "Loading custom fields…"
components/domain/fields/custom-fields-section.tsx:124-131 - load error offers no retry/next step (editor's Failure does)
components/domain/fields/custom-fields-section.tsx:147-155 - no autoComplete passthrough to DynamicField (see dynamic-field.tsx:139,142)

## components/domain/fields/dynamic-field.tsx

components/domain/fields/dynamic-field.tsx:75 - date answers go formatAnswer→formatDay (lib/fields/display.ts:14-22), hardcoded English months; picker shows date-fns "PPP" (ui/date-picker.tsx:103): two formats, neither Intl.DateTimeFormat
components/domain/fields/dynamic-field.tsx:79-82,200-211,298 - role="group"+aria-labelledby on div/span/p; use <fieldset><legend> (inputs) or <dl> (read-only pair)
components/domain/fields/dynamic-field.tsx:118-181 - no control has a name (e.g. `custom_${field.id}`)
components/domain/fields/dynamic-field.tsx:125 - inputMode="decimal" hides the minus key on iOS; number_min may be negative
components/domain/fields/dynamic-field.tsx:139,142 - default autoComplete tel/email on custom fields that hold another person's data (emergency contact): browser offers the operator's own; default to "off"
components/domain/fields/dynamic-field.tsx:150 - placeholder "Pick a day" → "Pick a day…"
components/domain/fields/dynamic-field.tsx:160 - NativeSelect is bg-transparent (form-field.tsx:63, input.tsx:6): option list unreadable in Windows dark mode; set explicit background-color/color on select and option
components/domain/fields/dynamic-field.tsx:224-228 - error <p> has no role="alert"/aria-live; same in Field's error (form-field.tsx:52), so no control's error is announced
components/domain/fields/dynamic-field.tsx:265-266 - Radio = input + sibling <label> with gap-2 (ui/radio-group.tsx:112-147): 8px dead zone between dot and word (also field-panel.tsx:418-433)
components/domain/fields/dynamic-field.tsx:269-271 - "Clear" is ambiguous with several Yes/No fields; aria-label={`Clear ${field.label}`}

## components/domain/fields/editor/field-panel.tsx

components/domain/fields/editor/field-panel.tsx:250-254 - server errors keyed type/required/scope/sensitive/view_roles/edit_roles land in byField but no control renders them (:399,402,417,506,517-518): Save fails silently
components/domain/fields/editor/field-panel.tsx:250-254 - errors for help_text/section/preset/options/min/max sit inside collapsed "More" (:459); catch never calls setMoreOpen(true) (client path does, :202); focus() on a hidden node no-ops
components/domain/fields/editor/field-panel.tsx:316 - drawer scroller (record-drawer.tsx:61) lacks overscroll-behavior: contain
components/domain/fields/editor/field-panel.tsx:347-365 - button text is sentence case ("Hide from forms", "Save and show"); rule says Title Case; house copy.ts:4 says sentence case while host forms (add-employee-sheet.tsx) use Title Case: pick one
components/domain/fields/editor/field-panel.tsx:362-364 - "Saving…" has no spinner; Save disabled when pristine (locked && !dirty) with no reason shown
components/domain/fields/editor/field-panel.tsx:388,461,483,486 - inputs lack name
components/domain/fields/editor/field-panel.tsx:401-411,505-515 - checkbox and its label are siblings split by gap-3: 12px dead zone; wrap both in one <label> (role-picker.tsx:36 does)
components/domain/fields/editor/field-panel.tsx:414-417,440-441 - role=radiogroup/group + aria-labelledby on <p>/<div>; use <fieldset><legend> (type-tiles.tsx:32 does)
components/domain/fields/editor/field-panel.tsx:453 - "More" toggle has no hover: state
components/domain/fields/editor/field-panel.tsx:467,494 - NativeSelect bg-transparent, see dynamic-field.tsx:160
components/domain/fields/editor/field-panel.tsx:483,486 - inputMode="decimal" has no minus key on iOS; min/max are often negative

## components/domain/fields/editor/fields-editor.tsx

components/domain/fields/editor/fields-editor.tsx:99,137-138 - record, screen, open panel and "Hidden" expansion live in useState; URL is read once (page.tsx:48-54) and never written back: back/refresh/share lose place
components/domain/fields/editor/fields-editor.tsx:206,215,224,232 - status text from COPY uses straight quotes (copy.ts:76-77,89,94,99-101,103-108,125-126,176,185) → “ ”
components/domain/fields/editor/fields-editor.tsx:284 - "Hidden (n)" toggle has no hover: state
components/domain/fields/editor/fields-editor.tsx:382 - sr-only loading text (copy.ts:56) lacks "…"

## components/domain/fields/editor/section-preview.tsx

✓ pass

## components/domain/fields/editor/field-row.tsx

components/domain/fields/editor/field-row.tsx:50 - row button has no hover: state
components/domain/fields/editor/field-row.tsx:73 - aria-label `Show "X" again` does not contain the visible text "Show again" (label-in-name, WCAG 2.5.3); use `Show again: X`

## components/domain/fields/editor/type-tiles.tsx

components/domain/fields/editor/type-tiles.tsx:40-41 - tiles have no hover: state (cursor-pointer only)

## components/domain/fields/editor/choices-editor.tsx

components/domain/fields/editor/choices-editor.tsx:67-79 - inputs lack name
components/domain/fields/editor/choices-editor.tsx:73,93-97 - every box gets aria-invalid when the list errors (filled ones too); the role=alert message is not linked by aria-describedby

## components/domain/fields/editor/offered-strip.tsx

components/domain/fields/editor/offered-strip.tsx:50 - row button has no hover: state

## components/domain/fields/editor/record-picker.tsx

components/domain/fields/editor/record-picker.tsx:25 - NativeSelect bg-transparent, see dynamic-field.tsx:160

## components/domain/fields/editor/role-picker.tsx

✓ pass

## app/platform-services/fields-configuration/page.tsx

app/platform-services/fields-configuration/page.tsx:38 - <Suspense fallback={null}>: blank until search params resolve; use the editor's skeleton
app/platform-services/fields-configuration/page.tsx:48-54 - ?module/?entity/?surface read once, never updated when the person switches record or screen (see fields-editor.tsx:99)

## components/domain/organization/employee-directory.tsx (custom-field parts only)

components/domain/organization/employee-directory.tsx:47-53,133,163 - column count comes from JS width; snapshot is raw window.innerWidth, so the whole directory re-renders on every resize pixel; return customColumnsThatFit(window.innerWidth) from getSnapshot
components/domain/organization/employee-directory.tsx:130-132,190,211 - custom filter values only in useState, not the URL (same as built-in filters): a filtered list can't be shared or restored
components/domain/organization/employee-directory.tsx:366,370,593-597 - "Preparing the file..." → "…"; notice <div> is mounted only when it has text and has no role="status"/aria-live: export progress and the custom-field failure are not announced
components/domain/organization/employee-directory.tsx:477 - date answers via formatDay: hardcoded English months; use Intl.DateTimeFormat
components/domain/organization/employee-directory.tsx:479 - number-type custom columns need tabular-nums (+ right align)
components/domain/organization/employee-directory.tsx:548,616 - exportCsv awaits a custom-field read (:365-373) with no busy/disabled state or spinner: double click starts two
components/domain/organization/employee-directory.tsx:642 - load error: muted <p>, no role/aria-live, no retry
[outside the rules, read in source, not run] components/domain/organization/employee-directory.tsx:500-502 - memo deps omit load/changeStatus ("stable for a render" is wrong: load changes with every filter) → row Suspend/Restore in list view reloads with the first render's filters; deps were [] before custom fields, so it predates them
[outside the rules] components/domain/organization/employee-directory.tsx:376-378 - CSV cells starting = + - @ are not neutralised; custom columns add free-text answers written by other people → formula injection when opened in Excel

## components/domain/organization/employee-directory-parts/add-employee-sheet.tsx (custom-field parts only)

components/domain/organization/employee-directory-parts/add-employee-sheet.tsx:138,499-505 - custom.loading unused: nothing renders while fields load, then they pop in (layout shift) and Next validates against an empty list
components/domain/organization/employee-directory-parts/add-employee-sheet.tsx:199-219,274-284 - custom errors show inline but focus never moves to the first invalid custom field and nothing is announced; a server 422 changes step (:283) with no focus move
components/domain/organization/employee-directory-parts/add-employee-sheet.tsx:328-333 - link has no hover: state
components/domain/organization/employee-directory-parts/add-employee-sheet.tsx:493-497 - async "could not be loaded" notice has no role="status"/aria-live, no retry
components/domain/organization/employee-directory-parts/add-employee-sheet.tsx:499-512 - custom phone/email fields inherit autoComplete tel/email (dynamic-field.tsx:139,142): the operator's own number/address is offered for the new employee

Judged noise, not flagged: text-balance on 1-3 word headings (custom-fields-section.tsx:142, section-preview.tsx:36, offered-strip.tsx:35).
Line numbers are the working tree; copy.ts, field-panel.tsx, field-row.tsx, section-preview.tsx, type-tiles.tsx and employee-directory.tsx have uncommitted edits.

## NOT JUDGEABLE FROM SOURCE

- Contrast: text-xs text-muted-foreground labels/hints, opacity-40 end-of-list Up/Down, opacity-60 locked tiles, text-destructive on bg-destructive/5, placeholders, dark mode, forced-colors
- Touch target size on a phone: 32px IconButtons (field-row.tsx:80,83; choices-editor.tsx:80), 24px xs Clear (dynamic-field.tsx:269), h-6 link button (field-panel.tsx:393), 24px checkbox/radio/switch, min-h-8 row buttons
- Focus order and focus return in a real browser: drawer open/close (fields-editor.tsx:153-178), 60 ms status focus (:147-151), focus-first-error (field-panel.tsx:158-162), custom Select portal vs Radix focus trap, drawer footer not covering the focused field
- Screen-reader output: live regions, date-picker button name vs chosen value, aria-disabled Up/Down, role=switch input
- Layout at 320-390 px: min-w-48 row buttons, w-40 filters, 2-column type tiles, table with custom columns (max-w-56), drawer safe-area insets
- prefers-reduced-motion actually honoured (motion-reduce:* classes are present in all listed files)
- Root layout and global CSS (not listed): color-scheme, theme-color, touch-action, tap-highlight, overscroll-behavior, skip link, h1 under ServiceShell, native date/select popups in dark mode
- Hover/active/focus prominence versus rest state; first-paint column jump from the 1440 server snapshot (employee-directory.tsx:53); DataTable behaviour at 500 rows (ui, not judged)
