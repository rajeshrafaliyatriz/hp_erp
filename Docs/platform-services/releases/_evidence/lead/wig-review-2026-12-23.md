# Web Interface Guidelines review of the Releases screen, 23 Dec 2026

Who: a fresh read-only agent (no browser, no edits) that applied the bundled Web Interface Guidelines (`web-design-guidelines` skill, pinned upstream commit 434b7f91) to the 15 files of the screen. Contrast and widths were computed from `app/globals.css` and the shell classes. This is the agent's own report, reproduced as it came back; it is model output, and the lead had not re-run any of its measurements when this file was written (see the disposition at the end for what was checked and what was changed).

Reviewed files, all under `g2gv0/components/domain/releases/`: `releases-screen.tsx`, `release-notes.tsx`, `release-docs.tsx`, `release-editor.tsx`, `editor-changes.tsx`, `editor-docs.tsx`, `editor-parts.tsx`, `search-dialog.tsx`, `release-rail.tsx`, `release-strip.tsx`, `safe-markdown.tsx`, `styles.ts`, `use-release-params.ts`, and `app/platform-services/releases/page.tsx`, with `lib/releases/markdown.ts` and `lib/releases/group.ts` where a finding points into them.

Format: location - issue -> fix [severity].

## release-editor.tsx

- release-editor.tsx:109 - `dirty` never reaches `useUnsavedGuard` (hooks/use-unsaved-guard.ts); reload or tab close drops unsaved docs -> call it [high]
- release-editor.tsx:344 - sticky Save bar covers focused fields (also the first-error focus); no scroll-padding anywhere -> `scroll-pb-40` [medium]
- release-editor.tsx:346 - Notice (`role=status`) mounts already filled, so "Saved" often goes unannounced -> write feedback into the always-mounted `#releases-bar-hint` [medium]
- release-editor.tsx:368 - a status change replaces the pressed button (`allowedActions`); `useReturnFocus` skips a gone opener (use-return-focus.ts:24), so focus falls to body. Same when the editor opens or closes (releases-screen.tsx:125-163) -> fall back to Save; focus the editor `h2` on mount [medium]
- release-editor.tsx:258,261,289,356,161,225 - Version/Title lack `required`; Version lacks `spellCheck={false}`; inputs lack `name`/`autoComplete="off"`; "Saving"/"Creating" lack the ellipsis (also editor-parts.tsx:123, release-rail.tsx:39,55, search-dialog.tsx:76); error copy has no next step [low]

## editor-changes.tsx, editor-docs.tsx, editor-parts.tsx

- editor-changes.tsx:64 - Move focuses the same-direction button, disabled when the row hits top/bottom (editor-parts.tsx:34,37), so focus is lost (same editor-docs.tsx:63) -> focus the other button [medium]
- editor-changes.tsx:138 - viewport `sm:`/`lg:` columns need 494px fixed; with the 260px sidebar (components/shell/gtg-page-shell.tsx:201) Title is 0-120px at 768-920px (editor-docs.tsx:138 about 100px) -> container queries, as release-docs.tsx does [medium]
- editor-changes.tsx:67 - Remove is immediate with no undo; a doc's whole markdown vanishes (editor-docs.tsx:66) -> undo notice, or confirm when text exists [medium]
- editor-parts.tsx:70 - AlertDialog (and search-dialog.tsx:42) fades, zooms, slides (components/ui/dialog.tsx:35, alert-dialog.tsx:33) and ignores reduced motion (globals.css:776 covers `.g2g-premium` only) -> `motion-reduce:animate-none` in the shared dialog files (overlay unreachable from className); `duration-0` for the no-motion decision [medium]
- editor-changes.tsx:178,187,87 - placeholders lack the ellipsis or an example (also editor-docs.tsx:144, search-dialog.tsx:102); "Details"/"Edit" toggles lack the row name (editor-docs.tsx:167) and docs "Close" duplicates the bar's "Close" (release-editor.tsx:375); up to 300 un-memoized rows plus `isDirty` stringifying every doc per keystroke (release-editor.tsx:109) [low]
- editor-docs.tsx:184, editor-parts.tsx:122 - `aria-pressed` on a button whose label flips; confirm disabled until a reason is typed, no hint [low]

## search-dialog.tsx

- search-dialog.tsx:137 - active option is `bg-muted` only (1.09:1 light, 1.07:1 dark); a keyboard user cannot see what Enter opens -> `ring-2 ring-ring ring-inset` [medium]
- search-dialog.tsx:127 - arrow keys never scroll the active option into view -> `scrollIntoView({block:'nearest'})` [medium]
- search-dialog.tsx:65,86 - results not gated on `long`; `placeholderData` (hooks/use-releases.ts:156) keeps old hits after the box is emptied, and Enter opens stale hits while "Searching" -> use results only when `settled` [medium]
- search-dialog.tsx:76,78,127 - "Searching" lacks the ellipsis; long query echo overflows; list lacks `overscroll-contain` [low]

## release-docs.tsx

- release-docs.tsx:152 - doc title is `h3` but content renders h2-h5 (lib/releases/markdown.ts:13,645; safe-markdown.tsx:21) -> outline breaks; offset content headings below the title [medium]
- release-docs.tsx:55 - ArrowDown on the closed Doc select changes the doc, then the effect at :121 moves focus to the title, so the list cannot be stepped -> skip the focus move while the select has focus [medium]
- release-docs.tsx:71,152,162 - sticky docs nav has no max-height (up to 80 docs); `outline-none` on the focused heading; `flex` on `summary` drops the marker, no chevron or hover [low]

## release-rail.tsx

- release-rail.tsx:55 - failed-list Notice and retry live in the `hidden lg:block` nav; on phones a failed list is a one-option select with no message -> render in both [medium]
- release-rail.tsx:124,60,61,38 - selected look is tint 1.15:1 plus ring 1.42:1 and small muted text on it 4.28:1 (:130,:132) -> `text-foreground`, `border-s-2`; a lone section shows no status word; lists need `role="list"` (also release-notes.tsx:98); `disabled` on the pressed button drops focus (release-editor.tsx:355) -> `aria-disabled` [low]

## Other files

- styles.ts:20 - editor Input/NativeSelect focus is border primary/50 (2.11:1 light, 1.87:1 dark) plus a 10% ring (1.15:1), weaker than the resting border (2.42:1, 2.95:1); Button ring/50 is 2.11:1 -> add `focus-visible:ring-2 ring-ring border-ring` to QUIET_FIELD and FOCUS to Buttons [medium]
- releases-screen.tsx:199 - no skip link anywhere in the app; sidebar and rail precede content -> add one [medium]
- release-strip.tsx:35,44,45,55,69 - dates hardcoded (lib/releases/group.ts:203-211; 'en-GB' at editor.ts:233) -> `Intl`; `font-semibold` is a third weight; title, summary, withdraw reason lack `break-words` and `.g2g-page-scroll` clips overflow (also release-docs.tsx:92,152) [low]
- releases-screen.tsx:30,46,62,83,193 - three dots instead of the ellipsis character; editor mode lives in `useState`, not the URL; `?v=` shows "Version  was not found"; Ctrl+K on `event.key` fails on non-Latin layouts (add `event.code`); "Ctrl K" on Mac, no nbsp [low]
- safe-markdown.tsx:34,87,95 - `pre`/table scrollers not keyboard-focusable; no `translate="no"` on code, versions, PR refs (release-notes.tsx:122); no `touch-manipulation`; headings lack `text-balance` [low]
- use-release-params.ts, page.tsx - no findings

## Decisions and categories

Delivered: native selects, inline notices (no toast), `aria-current` rows, status words (exception above). Not delivered: two weights (release-strip.tsx:44), no motion (dialogs). Docs list and Prev/Next are buttons like the rail, left alone. Sentence case is product-wide; left alone. Images: no findings. Hydration safety: no findings. Dark mode and theming in scope: no findings (`color-scheme` set in theme-provider.tsx:84; reader selects set bg and colour).

## Shared files this screen inherits (not in the 15)

- components/shell/gtg-page-shell.tsx:188 - `role="application"` over the whole app: JAWS drops browse mode [high]
- components/shell/gtg-page-shell.tsx:188,200 - `h-screen` shell: iOS toolbar can cover the sticky Save bar -> `h-dvh` [medium]
- components/shared/scaffolds/page-tabs.tsx:86 - tabpanel `tabIndex=0` + `outline-none`: invisible tab stop; app/layout.tsx:24 has no `theme-color` [low]

## Count (15 files)

high 1, medium 15, low 34. Shared: high 1, medium 1, low 2.

## Disposition (written by the lead after the fixes)

Written by the lead after the fix round. The fixes are the front end commit `1f6c81d6` (17 files of the screen, +852 -98, no shared file). Before accepting it the lead read every diff and ran the tests, a scoped `tsc` and ESLint in a clean checkout of that commit (`clean-tree-frontend-fix-2026-12-23.txt`: 251 of 251 screen tests, 30 of 30 pinned, 240 of 240 in `lib/platform`, 0 type errors, no ESLint finding). The reviewer's measurements were not repeated by the lead, except that two of its observations about shared files were confirmed in source (`role="application"` and `h-screen` in `gtg-page-shell.tsx`; no `motion-reduce` in `alert-dialog.tsx`).

| Finding | Severity | Disposition |
|---|---|---|
| release-editor.tsx:109 `dirty` never reaches `useUnsavedGuard` | high | Fixed. After a save whose re-read fails the form is compared with what was sent. |
| release-editor.tsx:344 sticky Save bar covers a focused field | medium | Fixed: `scroll-mb-40` on the editor's fields and text areas (the scroll container is not the screen's). |
| release-editor.tsx:346 "Saved" mounts already filled | medium | Fixed: an always-mounted `role="status"` region holds the plain notice. `#releases-bar-hint` was not reused, because the notice can hold a Reload button. |
| release-editor.tsx:368 focus falls to the body after a status change | medium | Fixed: Save takes it; the editor opens on its own heading; closing it returns the keyboard to the version's heading. |
| editor-changes.tsx:64, editor-docs.tsx:63 Move focuses a disabled button | medium | Fixed: `buttonAfterMove` (pure, unit-tested). |
| editor-changes.tsx:138 title column 0 to 120 px at 768 to 920 px | medium | Fixed with container queries; title 26 to 474 px at 800 wide. Costs height at 800 to 1024 px (see the ledger). |
| editor-changes.tsx:67 Remove is immediate, a doc's markdown vanishes | medium | Fixed for a doc that has text (asks first, "Keep" or "Remove"). A change row stays immediate: nothing is saved until Save. |
| editor-parts.tsx:70 dialogs animate and ignore reduced motion | medium | NOT changed: the dialog files are shared. |
| search-dialog.tsx:137 active option is `bg-muted` only | medium | Fixed: `ring-2 ring-inset ring-ring`. |
| search-dialog.tsx:127 arrow keys do not scroll the active option into view | medium | Fixed: `scrollIntoView({block:'nearest'})`. |
| search-dialog.tsx:65,86 stale hits, Enter opens them | medium | Fixed: hits are shown only for the settled query. |
| release-docs.tsx:152 outline breaks (h3 title over h2 to h5) | medium | Fixed: `headingOffset` 2 in the reader and the preview; CONTRACT.md updated. |
| release-docs.tsx:55 ArrowDown on the closed Doc select cannot step | medium | Fixed: no focus move while the select has the keyboard. |
| release-rail.tsx:55 failed list has no message on a phone | medium | Fixed: the notice and the retry are in the narrow layout too. |
| styles.ts:20 editor focus fainter than the resting border | medium | Fixed: solid ring (4.96:1 and 4.30:1); also on invalid fields, beyond the reviewer's list. |
| releases-screen.tsx:199 no skip link | medium | NOT changed: there is none anywhere in the app; it belongs in the shell. |
| 34 findings of low severity | low | NOT changed (listed in the ledger). |
| gtg-page-shell.tsx:188 `role="application"`; :188,:200 `h-screen`; page-tabs.tsx:86; app/layout.tsx:24 | shared | NOT changed: shared files, for the owner. |
