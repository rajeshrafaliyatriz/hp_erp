# Track B (frontend): progress

Repo: `C:\Users\MILAN\Downloads\g2gv0` (branch `milan1`). Contract: `../02-CONTRACT.md` sections 0, 1, 4, 5.4, 7, 9, 10. Written by the Track B agent, 21 Dec 2026. Tags: [source] read in source, [ran] run or observed, [inferred].

## Status

DONE for Track B's scope, with the lead's round-2 fixes applied (21 Dec 2026): contract section 7 items 1 to 5 are built, tested against fixtures, tsc-clean and lint-clean; the design audit and the skill notes are written. The lead has since seen the screens in a real browser (their report: central screen, reader, phone layout, pill and sheet, Library rail row and the upload section all work). Track B itself has still not run a browser. Round-2 fixes are listed under "Round 2" below.

## Done

1. Read the three spec files and the machinery (registry, launcher, subheader, platform shell, access hook and service, icons, the finished Communication page, DocumentViewer, account service, upload dropzone, detail dialog, folder tree, sheet, empty state, search input, tokens) [source].
2. Invoked the three design skills before designing: `unslop`, `impeccable`, `web-design-guidelines` [ran]. The `impeccable` launcher script is not installed on this machine (`scripts/` folder missing), so its context step was skipped and its `craft-floor.md` and `operate.md` were read directly. Notes: `_evidence/design/unslop-impeccable-notes-B-20261221.md`; audit: `_evidence/design/web-design-guidelines-B-20261221.md`.
3. Built contract section 7 items 1 (registry, icon, launcher case, access boolean), 2 (central screen), 3 (in-module sheet), 4 (Document Library: upload section, detail tab, read-only panel), 5 (insights).
4. Tests written (section 10, track B) and run, including a scoped tsc and eslint.

## Findings that changed how Track B builds

- `$this->success()` in `AiController` answers `{success, message, data, errors}`, not `{status_code, message, data}` as contract section 4 says [source: app/Http/Controllers/Ai/AiController.php:45]. The platform transport `lib/platform/client.ts` (`platformRequest`) parses exactly that envelope and sends the token in the Authorization header. Track B uses it instead of `webClient` + `withLaravelParams` (which would put the token in the URL).
- `registry.ts`, `icons.tsx`, `access-links.ts`, the launcher and `next-env.d.ts` carried another session's uncommitted edits when Track B started [ran: git status, git diff]. Track B edited them surgically (insert only). `next-env.d.ts` was already modified and was not touched.

## Files changed or created

Created (g2gv0):
- `services/help-guides/types.ts`, `index.ts`, `upload-fields.ts` (the typed calls; the PDF through `apiClient.getBlob`)
- `hooks/use-help-guides.ts` (list, insights, authoring probe, PDF blob, once-per-key)
- `components/domain/help-guides/`: `guide-model.ts`, `help-placement.ts`, `guide-list.tsx`, `guide-reader.tsx`, `module-nav.tsx`, `help-guide-screen.tsx`, `help-sheet.tsx` (strip pill + Document Library panel + rail item), `help-placement-fields.tsx`, `help-guide-document-panel.tsx`, `help-insights.tsx`, `use-help-ui.ts`
- tests next to them: `guide-model.test.ts` (25), `help-placement.test.ts` + `help-guide-registry.test.tsx` (22), `help-guide-screen.test.tsx` (15), `help-sheet.test.tsx` (10), `help-placement-screen.test.tsx` (13), `help-upload-dropzone.test.tsx` (5), `help-detail-dialog.test.tsx` (4), and the shared fake server `help-test-kit.tsx` (not a test)
- `app/platform-services/help-guide/page.tsx`

Edited (surgical, insert-only; other sessions' edits in the same files left alone):
- `packages/platform-services-core/src/registry.ts` (one entry, after Documents)
- `lib/platform/icons.tsx` (LifeBuoy, slug `help-guide`)
- `components/shell/gtg-platform-services-launcher.tsx` (`helpGuide` in the access Pick, `case 'help-guide'`)
- `services/platform/access.ts` (`help_guide`), `hooks/use-platform-services-access.ts` (`helpGuide`)
- `components/shell/platform-services-subheader.tsx` (import + 2 lines: Help guide opens the sheet away from its own page)
- `components/domain/documents/document-upload-dropzone.tsx` (Help section, 4th `onUpload` argument), `document-library-view.tsx` (import, `upload` passes `help`, `<HelpGuidesRailItem />`), `document-detail-dialog.tsx` (Help guide tab, version upload for a Help editor), `services/account/index.ts` (`options.help` on `uploadDocument`)

Written (hp_erp): this file, `_evidence/design/web-design-guidelines-B-20261221.md`, `_evidence/design/unslop-impeccable-notes-B-20261221.md`.

## Commands run and results [ran]

All from `C:\Users\MILAN\Downloads\g2gv0`.

| Command | Result |
|---|---|
| `node --import tsx --test lib/documents/*.test.ts lib/page-entities/g2g/documents*.test.ts` BEFORE any edit | 49 tests, 49 pass, 0 fail |
| same command AFTER all edits | 49 tests, 49 pass, 0 fail |
| `node --import tsx --test components/domain/help-guides/*.test.ts components/domain/help-guides/*.test.tsx` | round 1: 94 tests, 94 pass; after round 2: 103; after round 3: 108 tests, 108 pass, 0 fail |
| `node --import tsx --test lib/platform/registry-onboarding.test.tsx lib/platform/registry-field-settings.test.ts lib/process/launcher-tile.test.ts lib/ui-regression/platform-launcher-panel.test.tsx lib/organization/document-folder-custom-fields.test.tsx` (existing tests that read files Track B edited) | 35 tests, 35 pass |
| `node node_modules/typescript/bin/tsc -p <scratchpad>/tsconfig.helpb.json` (extends the project config, `include` = Track B's files and the shared files it edited; noEmit; the config lives in the scratchpad, not the repo) | 0 errors |
| `node node_modules/eslint/bin/eslint.js` over Track B's folders, the dropzone and the subheader | 0 problems |

Existing failures NOT caused by Track B: `lib/platform/audit-strip.test.tsx` has 5 failing tests (another session's untracked, in-progress Audit Log strip test: it wants the Audit entry to carry `decentralizedModules`, which has not been written yet). `document-detail-dialog.tsx` and `document-library-view.tsx` report lint errors in lines Track B did not touch (listed in the audit file).

## Deviations from the contract, and why

1. **Transport.** Section 7 says `webClient` + `withLaravelParams`; section 4 says the envelope is `{status_code, message, data}`. `PlatformController::success()` answers `{success, message, data, errors}` [source]. Used `platformRequest`, which reads that envelope and sends the token in a header; the PDF goes through `apiClient.getBlob` (the call `accountService.fetchDocument` uses). `withLaravelParams` would also have put the token in the address.
2. **`DocumentViewer` is not imported.** It is a Dialog bound to `GET /account/documents/{id}/download`. The fetch-token-blob-iframe steps are repeated in `useGuideFile`, with the same revoke-on-leave. A reader pane and a sheet cannot be a dialog.
3. **"Was this useful?" is in the reader's footer, not its header.** It is asked after reading, and the header keeps its one primary action. Same two buttons, same events.
4. **The in-module door is ONE pill, "Help guide", that opens the sheet.** The contract asks both for `decentralizedModules` (a tab linking to the central page with `?module=`) and for a "Help" pill that opens a sheet. Both together would put two Help doors in one bar. The registry entry carries `decentralizedModules` (so the strip lists it and every launcher and console rule treats it like its siblings); the strip renders that one entry as the sheet pill away from `/platform-services/help-guide`, and as an ordinary tab on it. The central screen also understands `?module=task` (the short key the strip writes for other consoles).
5. **The Document Library's read-only panel is a right-hand sheet opened from a "Help guides" row in the rail**, not a new scope of the 2110-line view. Contract 7.4 allowed a link as the fallback; this costs the view three lines and does more. The frontend cannot tell the master organisation from another, so the row is shown to everyone with the Help guide right (see "Needs the lead", item 5).
6. **(Replaced in round 2.)** Whether the caller may add or edit was first learnt from `GET /insights`. The list answer now carries `can_add`, `can_edit` and `is_master` (Track A), and `useHelpAuthoring` reads them from there. Nothing but the authors' Insights section calls `/insights` any more, and only for a person whose list answer says `can_edit`.
7. **Tests live next to the code** in `components/domain/help-guides/` (the contract's ownership list has no `lib/` entry for Track B). The `npm test` glob (`lib/**`, `packages/**`) does not pick them up; run them with the command above or widen the glob.

## Needs the lead (open problems)

1. **Track A must put `help_guide` in the answer of `displayPlatformServicesRightsG2g`**, or the tile, the pill and the Library row never show. Without it every one of them is hidden by design.
2. **(Done in round 2.)** Authoring flags come from the list answer; the `/insights` probe is gone, so a non-author no longer produces a 403.
3. **`GET /` must list modules with zero guides and the extra modules** (`/platform-services`, `/documents`), or an author cannot place the first guide in an empty module. The placement select also adds every menu module the author can see, so a menu module is never missing; only the two extras come from the server alone.
4. **`match` per entry** (contract 4.2) is used when the server sends it; when it is missing the client works out the same thing from `place_link`, `module_link` and the address, so either works.
5. **(Done in round 2.)** `is_master` hides the Library's "Help guides" row for the master organisation.
6. **`lib/platform/audit-strip.test.tsx`** (another session) fails 5 tests today; not Track B's, and unaffected by Help guide.
7. **Not exposed in the UI:** `required_link` (who may read), `sort_order`, `verified_commit`. The server defaults apply. Say if authors need them.
8. **Browser run to do, in this order:** (a) the nine-grid shows "Help guide" for a user with the right and not without; (b) `/platform-services/help-guide` at 1440 and 390 px: nothing scrolls sideways, rail at 1280 and up, a select below that; on a phone the list, then a guide with Back; (c) the PDF actually appears in the iframe in Chrome (a blob from a header-authenticated fetch, `#view=FitH`); (d) the sheet from a module screen: `path` sent, the three groups, the reader, Escape, focus back to the pill; (e) upload a PDF with the Help section; (f) the detail dialog's Help guide tab: add, edit, remove; (g) a user with the Help right and nothing else: nothing breaks, and no 403 reaches the screen.

## Round 2: the lead's fixes after the browser run (21 Dec 2026) [ran: tests, tsc, eslint; nothing seen in a browser]

1. **Author flags from the list answer.** `HelpListResponse` gained `can_add`, `can_edit`, `is_master`. `useHelpAuthoring` (hooks/use-help-guides.ts) now reads them from `GET /` (same request and cache key as every other list read, `HELP_LIST_ALL`) and returns `{canAdd, canEdit, canAuthor, isMaster, loading}`. The `/insights` probe for authoring is deleted. `/insights` is read only by the Insights section, which only mounts for `can_edit`. Who uses which flag: the upload dialog's Help section and the central screen's "Add a guide" need `can_add`; the detail dialog's Help guide tab needs either; Insights needs `can_edit`; each Edit/Remove button still follows the entry's own `can_edit`; the document tab's "Add to Help guide" button needs `can_add`. `HelpGuidesRailItem` waits for the list answer and renders nothing when `is_master` is true (it also never flashes in for the master organisation). Fake server in `help-test-kit.tsx` now answers the three flags (`world.author`, or `canAdd` / `canEdit` / `master` apart) and 403s `/insights` unless the caller can edit. New tests: no `/insights` call for a reader, an adder or the Library rail; Help add alone offers the upload section, Help edit alone does not; Help edit alone shows Insights and not "Add a guide"; the rail row is hidden for the master organisation.
2. **PDF view.** The iframe fragment is `#view=FitH&navpanes=0` (toolbar kept). Test pins the exact suffix and that `toolbar=0` is not there.
3. **Phone.** The reader header now has one primary action ("Open this screen", full width on a phone) and one quiet link under it, "Open the PDF": an anchor to the blob address, `target="_blank"`, `rel="noopener noreferrer"`, shown at every width once the PDF has loaded. The old `lg:hidden` "Open full size" link in the footer is gone (it was the same thing, hidden on desktop). The search placeholder is "Search guides, for example: leave request…" from 640 px up and "Search guides…" below it (`ROOMY_SEARCH_QUERY` in `use-help-ui.ts`). Tests: header links are exactly [Open this screen, Open the PDF] at both widths, the only header button on a phone is the way back, the blob address carries no token, both placeholders.
4. **(Dropped by the lead.)** The `setItem` page error is thrown by the browser test harness's init script in the sandboxed PDF frame, not by the product. Before that message arrived Track B had grepped every `.setItem(` in the app and found none that Help guide reaches with a nullable receiver, which agrees.
5. **Compact Help section in the upload dialog.** The dialog is not a `@container`, so the dropzone's two columns never apply inside it and the form stacked under a 330 px drop area; the section was five tall rows. Now: `HelpPlacementFields` is a grid, one column on a phone and two from `sm`: Module | Screen, Kind of help | "Publish now · draft if unticked" (a 40 px bordered row on the select's baseline), then the one-line summary across both with its counter on the label line. The kind hint is an sr-only description and the select's tooltip. The section's box is a top rule only. Helper texts: "Shown under the module you choose. The file name is its title." and "draft if unticked". While the section is open the drop area drops its three reminders (format badges, the picker tip, the 50 MB line) and the generic explanation under the Type select, and its padding goes from 32 to 16 px; they return when it is unticked. Every field is still there. Estimated height with the section open, stacked: header about 94 + drop area about 170 + gap + card about 430 + padding, roughly 750 px [inferred from the classes, NOT measured]; the lead's 780 px target needs a browser check at 1440x900. Tests: the field order and rows, five grid cells, `sm:grid-cols-2`, `sm:col-span-2` on the summary, no helper paragraphs, helper texts of 12 words or fewer, the reminders hidden and restored.

### Round 2 commands and results [ran]

| Command | Result |
|---|---|
| `node --import tsx --test components/domain/help-guides/*.test.ts components/domain/help-guides/*.test.tsx` | 103 tests, 103 pass, 0 fail |
| `node --import tsx --test lib/documents/*.test.ts lib/page-entities/g2g/documents*.test.ts` | 49 tests, 49 pass, 0 fail (same as before round 1) |
| scoped `tsc -p <scratchpad>/tsconfig.helpb.json` | 0 errors |
| `node node_modules/eslint/bin/eslint.js` over Track B's folders, the dropzone, the subheader | 0 problems |
| existing tests that read files Track B edited (registry, launcher-tile, launcher-panel, folder custom fields) | 35 tests, 35 pass |

Shared files touched in round 2 (insert-only): `document-upload-dropzone.tsx` (the compact switch and `canAdd`), `document-detail-dialog.tsx` (one constant), the Help folder. No git writes, no `next dev`, no browser.

## Round 3: contrast of the selected rows (axe-core scan, 1440 px) [ran: arithmetic, tests, tsc, eslint; nothing seen in a browser]

The scan measured the primary blue at 4.31:1 and the muted grey at 4.27:1 on the selected tint. Recomputed from the tokens in `app/globals.css` (light theme: `--background` hsl(210 40% 98%) = #f8fafc, `--primary` hsl(221 83% 53%) = #2463eb, `--foreground` hsl(222 47% 11%), `--muted-foreground` hsl(215 20% 45%) = #5c6f8a), the selected row is `bg-primary/10` over the page background = #e3ebfa:

| Text on the selected tint | Ratio |
|---|---|
| primary #2463eb (was: title, module name, count) | 4.32 (fails 4.5) |
| muted-foreground #5c6f8a (was: summary, screen line) | 4.28 (fails 4.5) |
| foreground (now: title, module name) | 14.92 |
| foreground at 70% = #4f5768 (now: summary, screen line, count) | 6.05 |

Kept the 10% tint and the full inset ring (`ring-1 ring-primary/25 ring-inset`). `module-nav.tsx`: a selected module is now `bg-primary/10 font-medium text-foreground ring-1 ring-primary/25 ring-inset` (it had no ring before, so both selections now look the same) and its count is `text-foreground/70`. `guide-list.tsx`: the title is always `text-foreground`; on a selected row the summary and the "where" line are `text-foreground/70`. Unselected rows are unchanged (muted on the page background is 4.90:1, on the hover tint 4.69:1). The in-module sheet, the app shell landmarks and the Library tree's "My Drive" tint were not touched.

New test `selected-contrast.test.ts` (5 tests) redoes the arithmetic from `app/globals.css` and pins the classes: it asserts primary and muted are under 4.5 on the tint (why the first colours failed), foreground and foreground/70 are over it, and that the two files carry the new classes. No existing test pinned the old classes.

Commands: Track B suite 108 tests, 108 pass; scoped tsc 0 errors; eslint over Track B's folders 0 problems.
