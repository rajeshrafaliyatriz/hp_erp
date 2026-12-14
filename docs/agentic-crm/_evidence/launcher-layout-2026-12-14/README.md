# Launcher panel: one row, no scroll, Agent Management dropdown (14 Dec 2026)

UI only. No database change, nothing sent. Code: g2gv0 branch `milan1`, commit 65137dd5, PR zeeltank/g2gv0#444. This folder and the log entry: PR rajeshrafaliyatriz/hp_erp#643. Both open (pushed 14 Dec on the owner's word); the owner merges; nothing is deployed.

**Owner's ask (14 Dec, in Gujarati):** the panel behind the navbar's last (9-grid) button had to be scrolled. Make it wider with Platform services, AI and insights and Signal engine on one line, no scroll. In AI and insights, put one "Agent management" button that opens a dropdown holding Agent Dashboard, Agentic Library, Create Agent, Run Log, Analytics, Multi-Agent, Reflection.

## What changed (read in source)

| File | Change |
|---|---|
| `components/shell/platform-launcher-panel.tsx` (new) | The layout: three sibling sections in one wrapping row; `splitIntoColumns` (columns of at most 7 rows); the Agent Management dropdown row. |
| `components/shell/gtg-platform-services-launcher.tsx` (edited) | Still decides who sees what (unchanged rules). Now builds three sections: Platform services, AI and insights (Agent Management row first, then the capabilities), Signal engine (was a third column inside AI and insights). Panel height follows the screen below the button instead of `85vh`. Esc leaves the panel open when the dropdown already took it (`defaultPrevented`). |
| `lib/ui-regression/platform-launcher-panel.test.tsx` (new) | 17 tests. |

The Signals screen design is frozen (SESSION-RULES). Not touched: `lib/signals-nav.ts` is imported, not edited; only the navbar launcher that links to those screens changed.

## Decisions

- The old panel scrolled because its sections stacked (Platform services, then AI and insights with the seven agent screens as a column of their own, then Signal engine wrapped under that) and the whole was taller than the box, which was capped at 85vh (the scrollbar is in the owner's screenshot; his window is about 741 px high, 125% scaling, inferred from it).
- AI and insights is 13 rows for an administrator (Agent Management + 12). Kept as one column it would be about 629 px tall (arithmetic, not measured): barely inside that window and scrolling on any shorter one, e.g. a 768 px laptop. So it is cut into columns of at most 7 rows (7 + 6), the height of the Platform services columns. Panel height 394 px (measured), which fits any window taller than about 470 px.
- Agent Management is the first row of AI and insights, so its list lands on the rows beneath it and stays inside the panel.
- From `sm` (640 px) up the list is `position: fixed`, placed from the button's rectangle: an absolute list would be clipped by, or lengthen, the panel's scroll box. Below `sm` it opens in the flow (a floating list was squeezed to 10 px under a button near the bottom of a phone). Closes on outside click, Esc, resize, keyboard focus leaving the row, and (floating only) a scroll that moved the button.
- Columns are 228 px: at 220 "Recommendation Engine" was cut by 4 px (measured).
- Rule the dropdown depends on: no `transform`, `filter`, `backdrop-filter`, `contain` or `will-change` on an ancestor of the panel.

## Checks

| Check | Result | Tag |
|---|---|---|
| Unit test `lib/ui-regression/platform-launcher-panel.test.tsx` | 17 of 17 pass | verified |
| Mutation proofs (`mutate_launcher.py`): Esc not marked handled; list absolute not fixed; 13-row columns; row no longer wraps; phone gets the floating list; any scroll closes; columns back to 220 px; leaving the row by keyboard leaves the list open | 8 of 8 caught, file restored byte for byte each time | verified |
| Neighbouring suites (lib/platform, signals-nav, ai registry, ui-regression) | 198 of 198 pass (run before the last, keyboard-focus, test was added) | verified |
| eslint on the three files | clean | verified |
| tsc, whole project, first run and again after the last edits | the same 13 errors both times, all pre-existing in `lib/signals/*` and `lib/intelligence-center/*` (test files and `outreach-model.ts`), none in the three files | verified |
| tsc scoped to the three finished files and what they import | clean; a deliberate type error in a control file is reported, so the check does look | verified |
| Real browser (Chromium via Playwright), fixture page, `launcher-check.json` and `screens/` | see below | verified |

### Real browser, numbers from `launcher-check.json` (CSS px)

| Window | Panel | Headings on one line | Scroll box (scrollHeight / clientHeight) | Cut labels | Dropdown |
|---|---|---|---|---|---|
| 1536 x 741 at 125% (inferred from the owner's screenshot) | 1238 x 394 | yes, y = 71 for all three | 392 / 392, no scroll | none | fixed, 228 x 274, 21 px above the panel's bottom, all 7 items reachable |
| 1366 x 650 | same | yes | 392 / 392 | none | same |
| 1280 x 600 | same, x = 26 to 1264 | yes | 392 / 392 | none | same |
| 1920 x 950 | same | yes | 392 / 392 | none | same |
| 1100 x 700 | wraps: Signal engine on a second row | two rows (y = 71 and 459) | 581 / 581, no scroll | none | same |
| 390 x 844 at 200% (phone) | one stacked column, 288 wide | stacked | 1530 / 771, scrolls (as before) | none | in the flow (position static), 274 tall, all 7 reachable |

Every window: Esc closes the dropdown first and leaves the panel open, a second Esc closes the panel; choosing Run Log goes to `/agentic/run-log` and closes the panel; a click inside the panel but outside the list closes only the list; no console errors.

## Not verified

- **The signed-in app.** The fixture renders the real `PlatformLauncherPanel` with the real registries' labels, icons and badges and the launcher's own wrapper classes. It does not run `useMenuSections` (who sees which row) or the real navbar and trigger button. The wiring in `gtg-platform-services-launcher.tsx` is checked by typecheck and reading only. The owner has not yet looked at it.
- Dark mode, Firefox, Safari, a real touch device, a screen reader. Keyboard behaviour is checked at unit level only.
- What a given tenant's administrator actually sees (the row count depends on their rights; fewer rows only make the panel shorter).
- The whole front-end suite (`npm test`).

## Files here

- `launcher-check.json`, `screens/`: the measurements and five screenshots (the other seven were taken and are not kept).
- `launcher_check.cjs`: the Playwright script. `launcher-preview-tmp.page.tsx.txt`: the temporary fixture page it ran against, deleted from the repo afterwards. How to re-run is at the top of that file. `next dev` rewrites the tracked `next-env.d.ts` (`git checkout -- next-env.d.ts` afterwards) and writes the fixture route into the git-ignored `.next/dev/types/routes.d.ts` and `validator.ts`; once the page is deleted, tsc reports a dangling import from `validator.ts` until that route is removed from both files (done by hand this time; Next rewrites them on the next dev start).
- `mutate_launcher.py`: the mutation proof. Run `python mutate_launcher.py` (all) or `python mutate_launcher.py M8`.

## Next

The owner looks at it in the real app and merges the two PRs (they do not depend on each other). Deploying is a separate step.
