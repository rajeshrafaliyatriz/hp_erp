# B2a worklog (the reusable Gantt component, g2gv0, branch milan1)

Owner of this file: track B2a. Started 16 Dec 2026 ~10:00 IST. Tags: verified / read in source / inferred / unverified. Final report: `Docs/support-projects/_evidence/frontend/B2a-report.md`.
Scratch (outside both repos): `D:\dev\sp-scratch\b2a\` (files prefixed `b2a_`).

## STATE (update after every part)

- PART 0 (reading) DONE 16 Dec ~10:05: COMMON-RULES, B2-split, B2-screens-and-gantt, CONTRACT (D5-D10, D12, D15, s.4, s.5, A2), research C (Parts 1.2-1.4, 2, 3), B1 report + worklog, all of `lib/gantt/*.ts`, `types/support-projects.ts`, `services/support-projects/*`, `getGanttFeed` in `services/task/index.ts`, the approved mock-up (HTML + mock-f1/f2/f3 renders), the Task Calendar (`task-calendar-view.tsx`, `task-calendar-grid.tsx`), the old Timeline tab of `dependencies-view.tsx`, the repo's test kit (`lib/scaffolds/dom-test-kit.ts`, `lib/ui-regression/dom-env.ts`, `lib/theme-contrast.ts`), skills (unslop SKILL.md + tokens.md, impeccable operate + craft-floor, dataviz marks/interaction/anti-patterns, web-design-guidelines command.md).
- PART 1 (the static layer) DONE 16 Dec: header, treegrid rows, bars, deadline diamonds, milestone flags, summary bars, ticket badges, locks, "Late 4d", Today line, weekend shading, dependency lines in three states, legend, loading / empty / error / read-only, filters popover, scale, the data owner (controller). [verified by 39 static + 40 controller tests]
- PART 2 (interaction) DONE for the code and its tests, 16 Dec ~14:00 (safe stop ordered by the lead): real pointer drags (bar, both resize zones, the diamond's "add a start" zone, tray chip), a drag state machine with every interruption, optimistic move + rollback + the pending guard, the 409 choice, failure banner with Retry, key map, dates popover, Unscheduled tray, "Move dependents" preview + one batch, live region. [verified by 30 drag + 37 interaction + 47 keys-and-dates tests]
- PART 3 (accessibility pass) NOT DONE as a part: names, roles, roving tabindex, 24 px hit areas, reduced-motion classes and scroll-padding are built and partly asserted inside the part 1 and 2 tests, but there is no dedicated a11y test, no contrast-from-tokens test and NO web-design-guidelines review per file was run.
- Safe stop 16 Dec ~14:00: 193 tests in 5 files, all green in the machine zone (Asia/Kolkata, offset -330); targeted tsc exit 0; eslint on components/domain/gantt and lib/gantt-ui exit 0 (both run once, after the last edit except one comment in gantt-shapes.tsx). Nothing committed, pushed or deployed; no server, port, next, npm or npx run. The B1 files, types/support-projects.ts, services/* and components/ui/* were not touched.

## Skill notes (what I applied)

- unslop (CC-BY-4.0, Damir Sokolovsky, https://heydamir.design/unslop: the credit stays wherever its text is copied). The owner approved the mock-up, so its five Direction lines are the Direction here: product = one place where a support team plans, assigns and tracks the set-up of G2G for one customer; character = calm, exact, dependable; world = a planning wall (date strips, pencil marks, a line for today); moment = the timeline; signature = the deadline diamond. Quiet neutral chrome, one accent (primary action, selection, the Today line, in-progress), red only for late, sentence case, weights 400/500, tabular figures, lucide 16px stroke 1.5, no gradients/glows/emoji, one easing curve from the repo, nothing animates width/height/left/top.
- impeccable (Operate mode). The launcher (`scripts/impeccable`) is not installed in the skill folder (verified: the folder holds SKILL.md, LICENSE, NOTICE.md, reference/ only), so `context` and `shot` could not run; there is no PRODUCT.md / DESIGN.md in g2gv0 (read from research C; the glob timed out on a repo-wide search, so not re-verified). I read SKILL.md, `reference/operate.md` and `reference/craft-floor.md` and applied them as a rubric: scanability and the product's own patterns over invention; every control has default / hover / focus-visible / active / disabled / loading / error; skeletons, not spinners; empty states that teach; overlays escape clipping (portal); no modal.
- dataviz: one neutral bar series; state by icon, outline and a word; red only for late; green and amber never the only cue (2.30:1 and 2.14:1 on white); bars at most 24 px thick; hairline solid grid; 2 px surface gap; labels inside a bar only when they fit; every value reachable without hover; refetch keeps the previous frame.
- web-design-guidelines: run on every new file at the end of each part; findings with `file:line` go in the report.

## Decisions taken while reading (each can be revised; say so in the report)

1. One scroll container, one DOM row per task: every `role="row"` holds its left cells (sticky, `left: 0`) and its timeline cell, so the treegrid is a real grid and no scroll sync is needed. Header sticky at the top; `scroll-padding` keeps a focused element from sliding under either.
2. Bars are positioned with `transform: translateX()` (no `left`), no transition on any geometry; a drag shows the snapped target through the same `shown` overlay the pending moves use, so the dragged bar, the optimistic bar and the saved bar are one code path.
3. Milestones are drawn and open a small read-only popover. The frozen interface has no `onOpenMilestone`, so "Enter or a click opens the existing milestone form" cannot be done without changing the interface: REQUEST to the lead (below).
4. Rows that are in the Unscheduled tray (`feed.unscheduled`) are left out of the tree and drawn as tray chips only (A2 s.5: "a client draws it in the tray only"; the mock-up does the same).
5. The date popover uses native `<input type="date">` (typed segments + native picker, value always `yyyy-MM-dd`), ±1 day buttons per field, "Add a start date" on a due-only task. It cannot clear a date (the schedule write has no null); an emptied field is refused with a sentence.
6. Department options for the Filters popover come from `taskService.getProjectOptions` (the Task Calendar does the same); assignee options come from the people on the timeline (remembered across refetches so a filter does not shrink its own list).

## Requests to the lead (not done by me; I work around each)

- R1. `onOpenMilestone?: (milestoneId: string) => void` on `GanttViewProps` (optional, additive) so a milestone flag can open the existing milestone form of the Dependencies screen (A2 / owner decision 6). Until then a milestone opens a read-only popover with its name, date and status.

## Files (g2gv0, C:\Users\MILAN\Downloads\g2gv0)

components/domain/gantt/ (24 files): index.ts (frozen exports, unchanged), gantt-view.tsx, gantt-controller.ts, chart-model.ts, filters.ts, status.ts, text.ts, windowing.ts, scroll-math.ts, drag.ts, use-pointer-drag.ts, status-icon.tsx, gantt-chart.tsx, gantt-header.tsx, gantt-row.tsx, gantt-shapes.tsx, gantt-layers.tsx, gantt-toolbar.tsx, gantt-notices.tsx, gantt-legend.tsx, gantt-states.tsx, gantt-date-popover.tsx, gantt-tray.tsx, gantt-move-dependents.tsx.
lib/gantt-ui/: gantt-test-kit.ts, gantt-fixtures.ts (helpers, not tests); tests gantt-static.test.tsx (39), gantt-drag.test.ts (30), gantt-controller.test.ts (40), gantt-interaction.test.tsx (37), gantt-keys-and-dates.test.tsx (47).
Scratch (outside the repos): D:\dev\sp-scratch\b2a\ (tsconfig.b2a.json, b2a_*.mjs patch scripts, b2a_all_ist.txt = the last full run, b2a_tsc_final.txt, b2a_eslint_final.txt).

## Proved so far (all [verified] by the runs above, jsdom only: no layout, no PointerEvent, no real browser)

- Exact request bodies of DT-01..DT-05 and DT-24, date keys only, `expected`, `via: 'gantt'` (controller + pointer + keyboard + popover + tray paths); DT-06 refused with the server's sentence; no time keys.
- Optimistic move shown before the answer; rollback with the server's sentence in a `role="alert"` banner with Try again / Dismiss; the 409 shows THEIR dates with Use mine / Keep theirs; a list that carries the old dates never undoes a move in flight, nor one requested before the answer, and a stale list is ignored twice then believed (lib/gantt/pending.ts, SP-29).
- Interrupted drags: pointercancel, lostpointercapture, blur, Escape, a second pointer: each clears the preview, sends nothing, announces "Cancelled", and the next drag works; document listeners are removed; a right click / non-primary pointer starts nothing; a click right after a drag does not open the popover.
- Found and fixed by a test: dragging the left zone of a diamond turned it into a bar and REPLACED the element that held the pointer (a browser ends the drag when that happens). One button now stays whatever the shape is drawn as.
- Rows: treegrid roles, levels, rowindex, expanded, roving tabindex, names; tray rows left out of the tree; windowing above 200 rows (aria-rowcount 253, 26 rows in the page); keys of the tree and of a bar; typed dates, +-1 day, Add a start date, refusals; tray chip drag with stubbed rectangles; Move dependents as ONE batch; read-only everywhere; loading / error / empty states; filters with a count and the query they send.

## NOT proved / known gaps (details in the report)

No real browser (sticky, overflow-clip, touch-action, group-* variants, color-mix, scroll-padding, ResizeObserver, pointer capture, native date field, focus rings, how it LOOKS against the mock-up). No contrast numbers by test (only worked out by hand for the bar outline). No web-design-guidelines run. No mutation pass. No auto-scroll while dragging near the edge. windowing.ts, scroll-math.ts, chart-model.ts, text.ts and filters.ts have no direct unit tests (only through the DOM tests). Focus into a windowed-out row (pendingFocus) is untested. "Move dependents": the popover closes while the batch is on its way (the optimistic move clears the broken line, so the strip unmounts); a failure is then shown by the alert. A Today tag can overlap a month name on the week and month scales.

## RESUME POINT (exact; do not start before reading the "NOT proved" list above)

The code of parts 1 and 2 is complete and green; PART 3 and the evidence owed are what is left, in this order:
1. Run web-design-guidelines (references/command.md) on EVERY file listed above, save the findings per file with file:line in the report, fix them (known to look at: gantt-toolbar.tsx `Count` has an unused `inverted` parameter; `autoFocus` on the Start field after "Add a start date" is user-initiated and deliberate; no `inert` on the dragged button because it can end the pointer capture: selection is turned off instead; check every `motion-reduce:` and `transition-*` class).
2. Write lib/gantt-ui/gantt-contrast.test.ts on top of lib/theme-contrast.ts (light and dark): bar outline `border-muted-foreground/80` vs card and vs muted >= 3:1, late `border-destructive`, today line, dependency line `muted-foreground`, focus ring, text on the tints. The comment at the top of gantt-shapes.tsx says it is not written.
3. Write lib/gantt-ui/gantt-a11y.test.tsx: every button has an accessible name, every input a label, every icon aria-hidden, hit areas >= 24 px read from the inline styles (shapes 24 x row, grips 24, step buttons size-7), scroll-padding on the scroller, motion-reduce classes, a source scan of components/domain/gantt for transition-all, backdrop-blur, raw hex, toISOString, emoji, font-black, uppercase tracking.
4. Unit tests for windowing.ts, scroll-math.ts, chart-model.ts (range keeps today, ignores a drag overlay, tray rows hidden until a move gives them a due date), text.ts, filters.ts; a test of focus into a windowed-out row.
5. Mutation pass on the behaviours the tests name (rollback, pending guard, interruptions, request bodies): copy to D:\dev\sp-scratch\b2a\ (a mirror with node_modules junctioned), never mutate the repo files in place (B2b imports components/domain/gantt).
6. Run the five test files in Los Angeles and Auckland from PowerShell ($env:TZ=...; print new Date(2026,11,8).getTimezoneOffset() first), then the whole of lib/gantt-ui, tsc and eslint once more.
7. Ask the lead about R1 (onOpenMilestone) and the "Move dependents" popover closing while the batch is on its way (keep the strip mounted while it is busy, or accept the alert).

Commands (PowerShell, from C:\Users\MILAN\Downloads\g2gv0):
  node --max-old-space-size=2500 --import tsx --test --test-timeout=600000 lib/gantt-ui/gantt-static.test.tsx lib/gantt-ui/gantt-drag.test.ts lib/gantt-ui/gantt-controller.test.ts lib/gantt-ui/gantt-interaction.test.tsx lib/gantt-ui/gantt-keys-and-dates.test.tsx
  node node_modules/typescript/bin/tsc -p D:\dev\sp-scratch\b2a\tsconfig.b2a.json     (typeRoots points at the repo's node_modules/@types; next-env.d.ts is left out because another session's .next/dev/types/routes.d.ts is broken)
  node node_modules/eslint/bin/eslint.js components/domain/gantt lib/gantt-ui
Never assert.equal on a DOM node (OOM): use absent() from gantt-test-kit.ts or assert.ok(a === b).
