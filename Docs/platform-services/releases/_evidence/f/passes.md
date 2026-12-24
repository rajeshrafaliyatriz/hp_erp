# Releases screen (Track F): what each Unslop pass changed

Direction, as decided in `DESIGN-LEDGER.md` and not reopened: dated, exact, calm; the engineer's release log (ruled lines, the version in the margin, one change per line). Reader mode
(Impeccable Read) for the notes, docs and search; operate mode (Impeccable Operate) for the owners' editor. The one bright element is the current-version strip. The repo's own tokens
(`app/globals.css`: Geist, `--primary` as the only accent, `--radius`) are the palette; nothing was added to them. Credit: Unslop by heydamir, CC BY 4.0.

The passes were applied in order while the files were written. After a first build, the screen was rendered in real Chrome (headless, from the real components with fake data, the
product's own compiled stylesheet) at 1440, 1100, 768 and 390 px in both themes; the pictures are in `shots/`, and what they showed was fixed in a second round (listed last).

## 1. Spacing

- Every gap, padding and fixed height is a step of the 4 px grid: `gap-2/3/4/6`, `p-4/5/6`, `mt-2/3/4/6/8/10`, targets `h-10` on a phone and `sm:h-8` from 640 px up. The only 2 px values are the
  chip of inline code (`py-0.5`) and the arrow keys' nudge in the tools.
- Equal things are equal: every rail row, doc-list row, tab, filter, button and row of the editor shares one height pair; every change in the notes is one ruled row with the same padding (`py-4`).
- Space shows grouping: 8 px inside a rail section, 24 px between sections; a group heading sits 12 px above its list and 32 px under the previous group.
- A change in the editor is one line (type, module, title, then the buttons), a ruled row of one list and not a card each; 4 px above and below its 32 px controls from `sm` up, 8 px on a phone.

## 2. Color

- One neutral ramp (the repo's `background`, `card`, `muted`, `border`), three text roles (`foreground`, `muted-foreground`, and the foreground at a size), one accent (`primary`).
- The accent marks: the current version's number, the chosen rail row and doc, links in docs, the one primary button. Nothing else is coloured. No gradient, glow, colour wash or coloured pill; status is
  always a word ("Current", "Upcoming", "Draft", "Withdrawn").
- Contrast was measured from the tokens (`f_contrast-output.txt`), not assumed: muted text on card 5.14 : 1 (light) and 8.73 : 1 (dark); the primary button 5.20 : 1 and 4.65 : 1; the current
  version's number 5.20 : 1 and, in the dark theme where the blue is 4.13 : 1, mixed 80% with white to 6.2 : 1; links likewise 4.96 : 1 and 6.21 : 1; the product's plain destructive text is 4.24 : 1 on a
  dark card, so error text on this screen is the destructive colour mixed half with the text colour (9.0 : 1 and 8.8 : 1), and the fill of a button that cannot be taken back is the destructive colour
  darkened (white on it 8.3 : 1, 10.5 : 1 hovered).

## 3. Icons

- lucide only, 16 px, stroke 1.5, one spread (`ICON`) used everywhere, hidden from a screen reader because the word is beside it. Icons used: Search, ArrowLeft/Right, ArrowUp/Down, Trash2, ChevronDown/Up, Plus.
  No emoji anywhere. The row tools are the one place an icon stands alone, and each carries its name as an `aria-label` and a tooltip.

## 4. Copy

- Plain words, sentence case, no exclamation mark, no trailing period on a short string, no "New" badge. The kinds are "New feature", "Improvement", "Fix", "Security", "Deprecated", "Removed"; the
  tally reads "6 new features, 9 improvements, 4 fixes"; the strip says "Current version", "Earlier version", "Upcoming version".
- A test renders every part of the screen (reader, search, docs, editor, the questions before a change, the form for a new release) and fails on any of cron, UTC, payload, endpoint, JSON, slug,
  enum, scope, trigger, tenant, token, entity, a bare "owner", an exclamation mark or an emoji.
- Every status change is one sentence that says who will see it.

## 5. Type

- The product's Geist, two weights (400 and 500). 600 only on the version number in the strip. Figures are tabular wherever they are columns of numbers (versions, dates, counts, results).
  No uppercase labels, no tracking on small text, no italic in the interface (the author's own *emphasis* in a doc is drawn as written).
- Sizes from one scale: 12 (meta, counts), 14 (rows, labels), 16 (docs body, 28 px line), 20 (doc sections), 24 (doc title), 30 (the version number).
- A doc is set at a measure of 68 characters.

## 6. Layout

- Rail 240 px and the content, capped at 68 rem; a native select instead of the rail below 1024 px. The strip, the tabs, the filters, then the changes. The docs panel decides its columns from its own
  width, not the window's (app sidebar and rail both take room): a select below 48 rem, list and reader from 48 rem, the contents beside the reader from 64 rem, folded above it in between.
- The owners' editor replaces the content full width. A change is one line with its detail, action and pull requests behind "Details"; a doc is one line with its text behind "Edit".

## 7. Details

- Nested radii follow the product's (strip 14 px around 12 px controls, rows 12 px). Hairlines are the border token. Focus is one 2 px ring from the ring token on every control, including the rows
  of the rail, the docs, the tabs, links in docs and the buttons the dialogs bring. `aria-current` marks the chosen version and doc; `aria-live="polite"` is on the count of changes and on the
  search status; the search dialog holds the keyboard (Radix) and hands it back to its button; its close button is enlarged to 40 px without touching the shared component.
- The keycap beside "Search" is a quiet `kbd`, hidden from a screen reader (the shortcut is in `aria-keyshortcuts`).

## 8. Visuals

- None, as the ledger decided. The strip's number is the one thing with weight and colour. Loading is still grey blocks with the words "Loading releases" for a screen reader, not a pulse.

## 9. Motion

- None beyond a colour change on hover. No `transition-all`, `animate-*`, `hover:scale`; the product's `Input` lifts half a pixel and animates every property on focus, which this screen turns
  off for its own fields (`QUIET_FIELD`). The dialogs keep their own entrance, which belongs to the shared components.

## What the screenshots changed (second round)

- The two filters on a phone were squeezed to "All m" and "All ty": each now keeps a minimum width (`min-w-32`) and the count and the Search button take the line below.
- The editor showed seven fields per change (about 540 px each: 16,000 px for 30 changes). A change is now one line; "Details" holds the detail, the action and the pull requests, a folded row
  says in words what it holds ("Detail, action"), a new row opens, a row with an error in a folded part opens itself and takes the keyboard to the field; docs fold the same way ("Edit" / "Close"),
  and the form for the details puts version, date and title on one line from 1024 px. Measured in Chrome with the product's stylesheet, 30 changes and 3 docs, everything folded: **2,496 px at 1440 wide**
  (6,447 px at 390, where a change is three short lines). Earlier versions of the same editor: about 16,000 px.
- The current version's number was dim in the dark theme (4.13 : 1): lightened to 6.2 : 1.
- The version select on a phone looked as if it showed 1.3.0 under a strip that says 1.2.0. It does not: a chosen option is a property of the select and not an attribute, so a copy of the page's
  markup shows the first option. `f_select-binding.txt` records the page's own answer (select.value 1.2.0, chosen option "1.2.0 · Current · 23 Dec · Releases and docs"), a test pins it, and the
  pictures are now taken with the chosen option marked.
