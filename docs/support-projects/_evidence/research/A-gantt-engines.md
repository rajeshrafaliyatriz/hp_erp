# Brief A: Gantt engine candidates, primary-source scorecard

Author: research agent A. Evidence date for everything below: **2026-12-15**. Status: `agent-read` until the lead re-checks two claims (suggested: the DHTMLX licence in section 1, and the SVAR "Developer = No SaaS" tier in section 2). I decide nothing; this is evidence for the decision.

Raw outputs (npm metadata, tarball licence texts, bundle logs) are in `D:/dev/sp-scratch/A/` (`scan.json`, `scan2.json`, `bundle/results.txt`). Nothing was installed in hp_erp or g2gv0; no `.env` read; no database, server or message touched. Node 22.14.0.

Tags: **[V]** verified (I read or ran the named primary source); **[S]** read in source (package code or typings at the pinned version); **[I]** inferred; **[U]** unverified (vendor claim, page summary, memory). Gate cells: pass / partly / fail / unknown.

## 0. Bottom line

- The licence landscape changed since the lead's memory. Three credible engines now have an **MIT free tier** a closed-source SaaS can ship: SVAR React Gantt, DHTMLX Gantt Community, Bryntum Gantt Community (new Oct 2026). What sits behind the paid tiers is mostly what we did not ask for (auto-scheduling, critical path, baselines, calendars).
- Suggested spike shortlist: **SVAR, DHTMLX Community, Bryntum Community, plus build-your-own**. "Keep the current tab" is the control and cannot meet the requirement.
- The two gates most likely to decide it: a veto hook that can wait for the server (SVAR and Bryntum: async; DHTMLX: synchronous only) and weight (gzip-9 of a minimal import: SVAR 88 KB, DHTMLX 272 KB, Bryntum 544 KB).
- No engine documents keyboard move/resize of a bar except DHTMLX's own VPAT (vendor claim). We will need our own non-drag path regardless [I].
- A paid licence does not "clearly win" on this evidence, so no cost question for the owner yet.

## 1. What the lead's memory had wrong (all [V] unless noted)

| Memory (unverified) | Verified today |
|---|---|
| DHTMLX free edition is GPL | `dhtmlx-gantt@10.1.1` is **MIT**: `LICENSE.md` (c) 2026 XB Software, the file header of `codebase/dhtmlxgantt.es.js` says "MIT edition", npm description says "Community edition". |
| SVAR is free | `@svar-ui/react-gantt@2.8.5` is MIT; PRO is a separate perpetual commercial licence. Both SVAR and DHTMLX LICENSE files name XB Software as copyright holder (one vendor behind two candidates). |
| Bryntum is paid only | Bryntum 8.0 ships three tiers: Community (MIT, `@bryntum/gantt-community@8.0.3`, first published 2026-10-23), Core and Enterprise (commercial). |
| FullCalendar Premium has a GPL escape | v7.1.5 (2026-11-12): Premium's open-source option is **AGPLv3**; the licence page says closed-source projects need the commercial licence. The repo is on 6.1.x. |
| gantt-task-react is the OSS React option | Last release 0.3.9 on 2022-07-10, peer `react ^18` only. Forks are tiny (at most 2.8k downloads per week). |

Note [I, not legal advice]: shipping a GPL/AGPL library inside a browser bundle is a form of distribution, so a closed-source SaaS front end cannot take it. All three shortlisted engines are MIT, so the question does not arise for them.

## 2. Licences and prices

| Engine | Free-tier licence (read at pinned version) | Meaning for closed-source SaaS | Paid tier, public price | What the cheapest paid tier lacks |
|---|---|---|---|---|
| SVAR | MIT, `license.txt` (c) 2025 XB Software Sp. z o.o. Standard text; 29 installed packages all MIT [V] | "Permission is hereby granted, free of charge, to any person obtaining a copy of this software": commercial closed use OK; keep the notice | PRO, perpetual, 1 year of updates: **Developer $749 per dev (1 dev, 1 project, "No SaaS")**; Application $1,899 (5 devs, 1 project, SaaS); Team $3,399 (5 devs, unlimited projects, SaaS); Enterprise $6,799 (20 devs). Page text: "SaaS use is not permitted under the Developer license". `https://svar.dev/react/gantt/pricing/` [V]. A 30% promo (27 Nov to 3 Dec) has ended | Developer tier cannot be used in SaaS at all. PRO adds auto-scheduling (all link types), critical path, calendars, baselines, constraints, deadlines, split tasks, rollups (docs: `https://docs.svar.dev/react/gantt/guides/scheduling/` says "PRO") [V] |
| DHTMLX | MIT, `LICENSE.md`; header "MIT edition"; 1 package, MIT [V] | Same MIT; vendor FAQ says Community may be used in commercial and SaaS projects [V page, `https://dhtmlx.com/docs/products/dhtmlxGantt/`] | PRO, perpetual: $799 / $1,599 / $2,999 / $5,999 (page lists Individual 1 dev, Commercial 5, Enterprise 20, Ultimate; tier names and counts are from a page summary [U], prices are in the raw HTML [V]). Every tier lists "Use in SaaS (unlimited end-users)"; per-tier ticks not readable [U] | Community lacks, per the vendor's edition table parsed from raw HTML [V]: undo/redo, multi-select and drag, grouping, split tasks, unscheduled tasks, WBS, auto-scheduling, constraints, inactive tasks, what-if, resource assignments/workload/calendars, effort-driven, critical path, baselines, deadlines; the official React wrapper is PRO |
| Bryntum | MIT, `LICENSE` (c) 2009-2026 Bryntum AB; 12 installed packages all MIT [V] | MIT. Paid tiers need an End User or OEM licence; store text: OEM covers "SaaS and commercial products that you sell or license to third parties" [V `https://bryntum.com/store/`] | Gantt "From $516 per developer / year" (price falls with team size; which tier "From" refers to is not stated) [V]. Complete bundle $1,450 per dev per year for 3 devs [V] | README table [V]. Enterprise only: CriticalPaths, Baselines, Summary, Rollups, PdfExport, Print, MSP import, ProjectEdit, TaskSegmentDrag/Resize, TimePhased, TimelineChart. Core and up: ProgressLine, TaskEdit (dialog), TaskCopyPaste, ScrollButtons, TaskNonWorkingTime, TreeGroup, Indicators, Labels, ProjectLines |
| FullCalendar Premium | `LICENSE.md` 6.1.22: "tri-licensed": commercial, CC BY-NC-ND, GPLv3 [V] | "FullCalendar Premium is tri-licensed, meaning you must choose one of three licenses to use." Closed source means the commercial licence | "Starting at $480", 1 to 10 developers, renewal at 50%, OEM custom [V `https://fullcalendar.io/pricing`]; per-developer basis not stated | Email support only; no dependency arrows in any tier (see section 4) |
| Syncfusion | "SEE LICENSE IN license": Community or commercial [V] | Community only if gross revenue under $1M a year and fewer than five developers (file); page says 5 or fewer developers, 10 or fewer employees, no more than $3M outside capital [V]. SaaS terms of the paid licence not read [U] | Gantt SDK $959 per dev per year; UI Component Suite $1,199 [V `https://www.syncfusion.com/sales/pricing`] | n/a |
| KendoReact | `LICENSE.md`: "This is commercial software", EULA, trial otherwise [V] | Paid per developer | $649 / $749 / $1,199 per dev per year (Lite / Priority / Ultimate support) [V `https://www.telerik.com/kendo-react-ui/pricing`]; Gantt is labelled "Premium" in its docs [V] | n/a |
| GSTC 3.43.16 | "NEURONET Free / Trial License Terms" [V] | Free only for non-profits or apps whose whole source is public MIT/ISC; otherwise a 2-month trial, then buy: **not usable** for a closed SaaS without a purchase | not found [U] | n/a |
| DayPilot | Lite Apache-2.0; Pro commercial [V] | Gantt belongs to Pro [U] | Pro "SaaS" edition from $1,199, OEM from $1,699 [V `https://www.daypilot.org/buy/`]; npm `daypilot-pro-react@0.0.0` is a stub [V] | n/a |

## 3. Package facts and maintenance (npm registry and downloads API, tarball `package.json`; [V])

| Package @ version examined | Last release | Stable releases, 12 months | Downloads / week | Unpacked | ESM, types, sideEffects | React peer |
|---|---|---|---|---|---|---|
| `@svar-ui/react-gantt@2.8.5` | 2026-12-04 | 16 (name first published 2025-10-22) | 169,124 (shared deps inflate it: `react-core` 200,892) | 1.2 MB | yes, yes, `false` | `>=18`; 16 `@svar-ui/*` deps plus `date-fns` pinned **3.6.0** (repo has ^4.4.0) |
| `dhtmlx-gantt@10.1.1` | 2026-12-02 | 11 (99 versions since 2016) | 48,830 | 10.0 MB | yes, yes, undeclared (global singleton) | none (framework-agnostic) |
| `@bryntum/gantt-community@8.0.3` and `-react-community` | 2026-12-11 | 4 (new name); trial line 17 | 4,193 and 3,412 | 8.9 MB and 0.7 MB | yes, yes (one `gantt.d.ts`), undeclared | none declared |
| `@fullcalendar/resource-timeline@6.1.22` and `timeline` | 2026-10-16 | 3 (v7 line `fullcalendar-scheduler@7.1.5`: 12) | 352,034 and 418,665 | 0.2 MB each | yes, yes, `false` | via `@fullcalendar/react@7.1.5`: react 17, 18 or 19 |
| `@syncfusion/ej2-react-gantt@35.2.15` and `ej2-gantt` | 2026-12-01 | 38 | 37,471 and 62,881 | 0.3 MB and 35.5 MB | yes, yes, `false` | none declared |
| `@progress/kendo-react-gantt@18.1.0` | 2026-12-11 | 22 | 14,262 | 0.6 MB | yes, yes, `false` | react 18 or 19, plus 17 Kendo peers |
| `frappe-gantt@1.4.0` | 2026-12-14 | 6 | 369,855 | 0.7 MB | yes, **no** (`@types/frappe-gantt@0.9.0`, 2025-03), css only | none (vanilla) |
| `gantt-task-react@0.3.9` | **2022-07-10** | 0 | 68,034 | 0.6 MB | yes, no, undeclared | `react ^18` only |
| `@visactor/vtable-gantt@1.26.9` | 2026-11-20 | 22 | 6,212 | 10.0 MB | yes, yes, `true` | none; `@visactor/react-vtable` peers react 18 or 19 (whether it wraps the Gantt: not checked) |

GitHub (REST API, unauthenticated, [V]):

| Repo | Stars / contributors | Issues open / closed | How the vendor answers (sample of the newest 5 to 20) |
|---|---|---|---|
| `svar-widgets/react-gantt` | 222 / 5 | 17 / 18 | 7 of 17 newest closed, median 5.8 days; replies on #10, #33, #36 within 1 to 2 days; no GitHub releases (npm only) |
| `DHTMLX/gantt` (release mirror) | 1,874 / 5 | 5 / 129 | median 28 days to close in 7 newest; real support is the forum (not examined); 11 releases since 2025-12-15 |
| `bryntum/support` (all products) | 90 / 6 | 3,386 open items | the search API refused queries on this repo (HTTP 422), so no keyword evidence; newest 300 updated issues contain no title about React 19, Next.js, SSR or hydration (inconclusive) |
| `fullcalendar/fullcalendar` | 20,840 / 166 | 1,028 / 6,442 | 12 releases since 2025-12-15; latest v7.1.5 |
| `telerik/kendo-react` (issues only) | 240 / 38 | 463 / 1,969 | 15 of the 18 newest issues have zero comments (answers may go through support tickets [U]) |
| `frappe/gantt` | 6,171 / 47 | 19 / 341 | median 118 days in a 5-issue sample (weak) |

## 4. Hard-gate table, examined in depth

| Gate | SVAR React Gantt (MIT core) `@svar-ui/react-gantt@2.8.5` | DHTMLX Gantt Community `dhtmlx-gantt@10.1.1` | Bryntum Gantt Community `@bryntum/gantt-community@8.0.3` |
|---|---|---|---|
| Licence OK for closed SaaS | **pass** [V] MIT; deps MIT | **pass** [V] MIT | **pass** [V] MIT |
| React 19 and Next 16 | **partly**. Peer `>=18` [V]; imports and `renderToString`s a Gantt in Node 22 with React 19 [V, ran]. Open: #36 drag lost under React 19 when mouseup precedes the React commit (vendor reproduced a similar case with 4x CPU slowdown); #10 Next 15.3 + React 19 scroll freeze with 7 tasks (vendor could not reproduce). Closed: #33 React 19 grid-row jump, #5 Next 16 Turbopack `:global` CSS error (fixed 2.5.2) [V, `https://github.com/svar-widgets/react-gantt/issues/36`] | **pass with own wrapper**. No React dependency; official React wrapper is PRO [V]. Import works in Node, `init` needs a DOM, so a client component [V ran, I]. Vendor's Next.js guide covers the PRO wrapper (`"use client"`) [V `https://docs.dhtmlx.com/gantt/integrations/react/nextjs/`]. No relevant GitHub issues; forum not searched | **unknown**. Wrapper declares no peers [V]; import **throws** in plain Node (`globalThis.matchMedia is not a function`), so client-only [V ran]; no React 19 or Next 16 statement found; docs are JS-rendered and were not fetched |
| Veto-able drag | **pass** [S]. `intercept(name, handler)` where handler returns `void, boolean or Promise<boolean>` (`@svar-ui/lib-state@1.10.1` typings). Async-capable. Docs page for it not found | **pass, synchronous only** [V]. `onBeforeTaskChanged`: "Return false to cancel the drag operation"; `onBeforeTaskDrag` likewise (`https://docs.dhtmlx.com/gantt/api/event/onbeforetaskchanged/`). A server veto therefore means optimistic update plus our own revert | **pass, async-capable** [S]. JSDoc in `gantt.d.ts`: `beforeTaskDrag` and `beforeTaskResize` "Return false to prevent"; `beforeTaskResizeFinalize` and `beforeTaskDropFinalize` allow `context.async = true` to defer finalising |
| Virtualised 1,000+ rows | **unknown** [U]. Docs: "optimized for performance with large datasets", 10,000-task demo (`https://docs.svar.dev/react/gantt/overview/`) [V claim]; no `virtual*` token in the code [S] | **pass** [V]. "Smart rendering" is the vendor's rendering virtualization, on by default since v6.2, in the core file (`https://docs.dhtmlx.com/gantt/guides/performance/`) | **unknown** [U]. Vendor page: 10,000-task demo caption; only tokens in code |
| Keyboard and ARIA, documented | **partly**. ARIA grid roles (`row`, `gridcell`, `columnheader`, `aria-level`, `aria-expanded`) and hotkeys exist in code [S]; no keyboard or accessibility guide in the docs index [V] | **pass, vendor-asserted**. Guides: `.../guides/keyboard-navigation/`, `.../guides/accessibility/` (target WCAG 2.2 AA). VPAT for v10.1.0 (July 2026) claims 2.1.1, **2.5.7 (move/resize via keyboard shortcuts)** and 2.5.8 supported, tested with NVDA, JAWS, VoiceOver [V document, U conformance] | **unknown**. Some `aria-*` and keyboard tokens [S]; documentation not reachable |
| Four dependency types | **pass for types** [S] `e2s s2s e2e s2e`, `lag` in MIT packages; auto-scheduling of all four is PRO [V docs] | **pass** [S] `finish_to_start`, `start_to_start`, `finish_to_finish`, `start_to_finish` in code; link has `type` and `lag` [V `.../guides/link-properties/`] | **pass as a feature** [V] "Dependencies" is ticked in Community; individual types and lag not read [U] |
| Unscheduled tray | **partly**. `unscheduledTasks` property documented ("Allows displaying and handling unscheduled tasks") [V]; edition not stated; tray UI would be ours | **partly**. Guide and `show_unscheduled` exist [V]; vendor table leaves Community unticked and the drag-to-schedule extension (`click_drag`) page mentions PRO [V]. `dateFromPos(x)` is documented, so our own tray can turn a drop into a date [V `.../api/method/datefrompos/`] | **pass** [V, S]. `TaskDragCreate` is in Community; JSDoc: schedules unscheduled tasks by dragging in the empty part of the row |

## 5. Hard-gate table, screened out

| Candidate | Licence | React 19 | Veto | Virtual | Kbd and ARIA | 4 types | Unscheduled | Reason out |
|---|---|---|---|---|---|---|---|---|
| FullCalendar Premium timeline 6.1.22 (v7.1.5) | paid from $480 [V] | pass [V peers; repo already runs FC 6 on React 19, read in source] | pass [V docs `eventDrop`; repo's revert-on-failure pattern, read in source] | partly: `virtualization` is in current v7 docs [V]; 6.1.22 premium code has **no** `virtual` token [S] | partly: `eventInteractive` focusable events [V `https://fullcalendar.io/docs/accessibility`] | **fail** [S none] | pass [V docs `eventReceive`] | no dependency links (hard gate); virtualisation needs a v7 upgrade |
| Syncfusion React Gantt 35.2.15 | conditional or $959 [V] | unknown (no peer, no statement) | pass [S `actionBegin`, `taskbarEditing`] | pass [S `enableVirtualization`, `enableTimelineVirtualization`] | pass by tokens [S 567 aria, 502 keyboard]; docs not read | pass by tokens [S `lag`] | pass [S 361 `unscheduled` tokens] | most complete on paper but 543 KB gz, EJ2 not React-native, licence limits. **Reserve** if the MIT three fail |
| KendoReact Gantt 18.1.0 | paid [V] | pass [V peer 18 or 19] | fail [S no hook tokens] | unknown [S 12 tokens] | partly [S `treegrid` role] | unknown [S] | unknown | **no drag code found** (0 matches for pointer or drag events in 81 implementation files) [S]; docs index lists editing by form only [V]; a `Draggable` helper from `kendo-react-common` was not checked |
| Frappe Gantt 1.4.0 | pass MIT | n/a (vanilla); Node import OK [V ran] | fail [S no before-hook tokens] | fail [S] | partly [S aria tokens] | fail [S]; option `move_dependencies` moves dates automatically [V README] | fail | no virtualisation, no veto, no link types (tree support not verified) |
| gantt-task-react 0.3.9 and forks | pass MIT | fail original (peer ^18); forks tiny | partly [S `onDateChange`] | fail | fail [S 0 aria] | fail (finish-to-start arrows) | fail | dead since 2022; forks 150 to 2,800 downloads per week |
| VTable-Gantt 1.26.9 | pass MIT [V] | unknown | unknown | pass [S canvas virtual layers] | fail [S canvas; 2 aria tokens] | pass [S 4 type names] | unknown | canvas rendering (ARIA, Tailwind theming); 578 KB gz minified bundle file [V] |
| GSTC 3.43.16 | **fail** [V] | n/a | n/a | n/a | n/a | n/a | n/a | licence |
| DevExtreme / DevExpress Gantt 4.1.73 | commercial, price not collected | pass [V peers 16 to 19] | pass [S `TaskUpdatingArguments`] | fail [S 4 tokens, all keyboard] | fail [S 0 aria, 0 role] | unknown | unknown | no ARIA or virtualisation found |
| DayPilot Pro, Highcharts Gantt | commercial [V] | not examined | not examined | not examined | not examined | not examined | not examined | not examined; Gantt in paid editions only |

Newer React Gantt packages found by npm search (created or active 2025-2026; all [V] npm). Excluded by one rule: under 5,000 downloads per week **and** (under 12 months old, or 0.x, or non-OSS licence, or tied to one UI kit). Revisit next quarter.

| Package | First published | Downloads / week | Licence | Note |
|---|---|---|---|---|
| `gantt-lib@0.200.14` | 2026-02-19 | 1,966 | MIT | 247 versions in 10 months |
| `react-modern-gantt@0.9.0` | 2025-03-02 | 3,652 | MIT | 0.x |
| `@planview/pv-gantt@1.0.3` | 2024-11-26 | 2,245 | BSD-3-Clause | Planview design system |
| `mantine-gantt@0.9.0` | 2026-02-03 | 4,383 | MIT | Mantine only |
| `@salmonui/gantt@0.7.0` | 2026-11-27 | 1,139 | MIT | 18 days old, React 19 only |
| `@bimetal/gantt-react-components@0.46.0` | 2026-07-15 | 437 | Apache-2.0 | individual copyright holder |
| `@ganttloom/gantt-react@0.6.4` | 2026-09-16 | 326 | MIT | |
| `@fragiola/gantt-react@0.1.1` | 2026-12-05 | 248 | MIT | 10 days old; headless, accessibility-first design |
| `@arktikum/gantt-react@0.0.4` | 2026-11-28 | 81 | MIT | virtualised, 17 days old |
| `@oge-ui/react-gantt@1.1.11` | 2026-10-01 | 256 | proprietary "OGE UI Commercial License" | |
| `@libxai/board@1.9.73` | 2025-11-12 | 947 | BUSL-1.1 (not open source) | |
| `@simplix-react/gantt@0.3.16` | 2026-11-26 | 290 | custom SCL-1.0 | |

Also seen and dropped on the same rule: `hanaro-gantt`, `@quartzio/gantt-react`, `@vmscloud/moz-ui-gantt-react`, `@xpyjs/gantt-react`, `@jaeungkim/gantt-chart`, `rc-gantt` (stale since 2025-03), `@wamra/gantt-task-react` (stale since 2024-11), `gantt-task-react-v`, `@obeonetwork/gantt-task-react`, `@thepocman/gantt-task-react`. None exceeds about 5k downloads per week; SVAR is 169k, DHTMLX 49k.

## 6. Features against our list (finalists, free tier only)

yes / partly / no / unk, with the source. "unk" means I could not verify it.

| Feature | SVAR (MIT) | DHTMLX Community | Bryntum Community |
|---|---|---|---|
| Drag to move, resize | yes [U: product page "drag-and-drop editing"] | yes [V events list modes `move`, `resize`, `progress`] | yes [V README: TaskDrag, TaskResize ticked] |
| Tree with expand/collapse | yes [V `.../guides/tasks/`: summary tasks] | yes [V: `type: project`, `open` in guide JSON] | yes [U] |
| Day/week/month zoom | yes [V `.../guides/timeline/zooming/` exists] | yes [S zoom API tokens] | yes [S 177 zoom tokens] |
| Progress on the bar | yes [S]; summary auto-progress is PRO [V] | yes [V mode `progress`] | unk |
| Custom cells (avatar, chip) | unk | unk [U: column templates] | unk [U: renderers] |
| Overdue styling | unk | unk [U: task class template] | unk |
| Milestones | yes [V `.../guides/tasks/`] | yes [S] | yes [S] |
| Dependencies FS/SS/FF/SF and lag | types yes [S]; lag effect unk; auto-scheduling PRO [V] | yes [S, V] | feature yes [V]; types and lag unk |
| Critical path | PRO [V] | PRO [V] | Enterprise [V] |
| Unscheduled tray or drag undated work onto the timeline | partly | partly (own tray via `dateFromPos`) | yes (`TaskDragCreate`) |
| Filtering | yes [U: product page] | unk | unk |
| Open our own dialog from a bar | unk (actions list exists [V]) | unk | unk (own `TaskEdit` is Core+) |
| Server veto before commit | yes, async [S] | yes, sync [V] | yes, async [S] |
| Virtual scrolling 1,000+ rows | unk | yes [V] | unk |
| Keyboard and ARIA, documented | partly | yes, vendor-asserted [V] | unk |
| Locale and date format | yes [V `@svar-ui/gantt-locales`, `.../guides/appearance/localization/`] | yes [S locale bundle] | yes [V `locales/bryntum.locale.*.js` files ship in the package] |
| Theming with CSS variables | unk (`.../guides/appearance/styling/` exists) | unk | unk |
| Working-days calendar | PRO [V] | partly (basic `work_time` [S]); calendars PRO [V] | unk (`TaskNonWorkingTime` is Core+) |
| Date-only mode | unk; an "inclusive end dates" guide exists [V link] | unk | unk |
| Undo/redo | partly (`undo` property and guide, edition not stated) [V] | **conflict**: guide has no PRO mark, vendor table leaves Community unticked [V] | unk |

## 7. Weight (measured, [V])

Method: each package installed with `--ignore-scripts` into its own folder under `D:/dev/sp-scratch/A/bundle/`; esbuild `--bundle --minify --format=esm --platform=browser --target=es2020`, react and react-dom external, a one-line import of the Gantt component only; gzip level 9 and brotli of the output. It is an upper bound for a minimal import, not what Next/Turbopack will ship after route splitting.

| Candidate | JS min | JS gzip-9 | JS brotli | CSS (min / gzip-9) | Plain-Node import (SSR-safety at import time) |
|---|---|---|---|---|---|
| SVAR 2.8.5 | 258.5 KB | **88.2 KB** | 77.2 KB | 160 KB / 21.8 KB (`all.css`) | OK; `renderToString` OK (3.5 KB of HTML) |
| DHTMLX 10.1.1 | 1,204 KB | 271.9 KB | 221.2 KB | 204 KB / 62.5 KB | OK (needs a DOM only at `init`) |
| Bryntum Community 8.0.3 | 1,751 KB | **544.3 KB** | 438.5 KB | not measured (CSS exports not found) | **fails** (`matchMedia`) |
| FullCalendar free baseline (react, daygrid, timegrid, interaction 6.1.22) | 255 KB | 74.2 KB | 63.5 KB | none | OK |
| plus Premium resource-timeline | 336 KB | 96.7 KB (**+22.5 KB**) | 79.6 KB | none | OK |
| Kendo Gantt 18.1.0 | 331 KB | 102.0 KB | 86.5 KB | theme not measured | OK |
| Syncfusion Gantt 35.2.15 | 2,418 KB | 542.5 KB | 419.9 KB | not measured | OK |
| Frappe 1.4.0 | 47.7 KB | 13.9 KB | 12.6 KB | CSS path did not resolve | OK |

## 8. The finalists

**SVAR React Gantt (MIT core).** React-native, MIT, the lightest of the three and the only one I rendered server-side. Its `intercept` handlers may return a promise, the closest fit to "ask the server, roll back on refusal". Risks: young (npm name since 2025-10, five contributors); open React 19 drag-loss bug #36 and scroll-freeze report #10, which matter because drag reliability is our core use; virtualisation, keyboard and ARIA are unverified; its pinned `date-fns@3.6.0` sits beside the repo's ^4.4 (two copies in the bundle [I]). The paid step is not cheap for SaaS: the $749 Developer tier forbids SaaS, so PRO means $1,899 for five developers.

**DHTMLX Gantt Community.** The mature option (since 2016) and the best documented against our gates: cancelable `onBeforeTaskChanged` and `onBeforeTaskDrag`, virtual rendering on by default, keyboard and ARIA guides, and a VPAT that maps to WCAG 2.2 criteria 2.1.1, 2.5.7 and 2.5.8. Costs: a monolithic global singleton (272 KB gz plus 62 KB gz CSS, not tree-shakeable), no official React wrapper in Community (we write a client-only one around imperative `gantt.init`), and a synchronous veto only. The MIT file still contains PRO-feature code (`auto_scheduling` config and `this.license = "mit"` in the source [S]); the vendor table says those features are PRO, so we must test and never rely on or enable them. Docs and vendor table disagree on unscheduled tasks and undo/redo in Community.

**Bryntum Gantt Community.** The deepest engine. The MIT tier already has move, resize, dependencies, drag-to-schedule for unscheduled tasks and async `before*Finalize` hooks. Critical path and baselines are Enterprise; the built-in task editor is Core (we use our own dialog anyway). It is the heaviest (544 KB gz JS before CSS), must be client-only, has no React 19 or Next 16 statement I could find, and its tiering is two months old and may move [I]. Paid from $516 per developer per year.

## 9. Build on our own primitives, and keep the current tab

What exists, [S] unless noted. The `timeline` tab (`g2gv0/components/domain/task/dependencies-view.tsx` lines 1178 to 1302) is about 125 lines: percentage layout from min and max dates, six fixed ticks, every row rendered, due-only tasks drawn as diamonds; no zoom, drag, dependency lines or virtualisation. Its own comment says most tasks have no planned start, which supports H1. `package.json`: `date-fns ^4.4.0`, `@tanstack/react-table ^9.3.1`, `@xyflow/react ^12.11.1`, `d3-zoom`, `d3-selection`, `d3-force`, FullCalendar free packages. `package-lock.json`: `d3-scale`, `d3-time`, `d3-drag` exist only transitively; **no** `@tanstack/react-virtual`, `react-window` or `@dnd-kit`. Drag today is hand-written per component (kanban, backlog board, image cropper); there is no shared drag primitive.

Missing: a row/column virtualiser, a date-to-pixel scale helper (`date-fns` does day maths, not pixels; `d3-scale` would have to become a direct dependency), pointer-capture drag with snapping and edge auto-scroll, link routing, a treegrid keyboard model, a test browser.

Estimate [I] in working days for one experienced front-end developer, production quality with tests, from the scope list; not a promise:

| Item | Days |
|---|---|
| Time scale, day/week/month zoom, date-only maths, today line | 2 |
| Tree grid on TanStack Table (expand, columns, avatar and status cells), synced scroll | 2 |
| Row and column virtualisation (own windowing) | 2 |
| Bars: due-only default duration, progress, overdue, milestones; pointer move and resize, snapping, auto-scroll, touch | 3 |
| Optimistic save, rollback, 409 and 422 states | 1 |
| Dependency lines for four types with lag, violation highlight, link drag (xyflow's path helpers may help [U]) | 3 |
| Unscheduled tray with drop-to-date and a keyboard alternative | 1.5 |
| Keyboard operation, ARIA treegrid, live announcements, non-drag move/resize (WCAG 2.5.7, 2.1.1, 2.5.8) | 3 |
| Filters, multi-project grouping | 1 |
| Theming, dark mode, 390 px | 1 |
| Unit tests, browser harness, axe and perf checks | 3 |
| **Total** | **about 22 (range 15 to 28)**; an MVP without links and virtualisation is about 8 |

Adopting an engine: about 1 day to spike, then 4 to 8 days to integrate (adapter to the schedule route, theming, tray, our non-drag move path, tests) [I]. Keeping the current tab costs nothing and fails the requirement (read-only, no scale, no drag).

## 10. Spike shortlist, and why the others were dropped

Shortlist: **SVAR React Gantt (MIT core)**, **DHTMLX Gantt Community**, **Bryntum Gantt Community**, plus **build-your-own** (control: the current tab). Each has an in-place paid upgrade path (SVAR PRO, DHTMLX PRO, Bryntum Core or Enterprise) if the spike shows a missing feature matters.

Dropped: FullCalendar Premium (no dependency links; paid; virtualisation needs the v7 upgrade; keep only as the "timeline without dependencies" fallback), Syncfusion (reserve: complete on paper, 543 KB gz, conditional licence), KendoReact (no drag code found), Frappe and the gantt-task-react family (fail veto, virtualisation and link gates), VTable-Gantt (canvas), GSTC (licence), DevExtreme (no ARIA found), DayPilot and Highcharts (paid, not examined), and the 2026 newcomers (immature).

## 11. Spike protocol (not run)

Where: a scratch Next 16.2.6 + React 19 + Tailwind 4 app in `D:/dev/sp-scratch/spike/` (never in the repos), Playwright installed there only, one route per engine behind a common `GanttEngine` adapter so swap cost is measurable.

Fixture (seeded, deterministic JSON, same shape through every adapter): 600 tasks, 8 projects (about 5 workstreams each), 40 people. **70% due date only**, 15% start and due, 10% undated, 5% milestones; 12% overdue against a fixed "today"; progress on 40%; 120 dependencies, 30 per type, lags of -2, 0, +2, +5 days, acyclic, about 15 violating; 3 tasks in two projects; 30 tasks with read-only dates (ticket-linked); tasks across 2026-12-28 to 2027-01-05; all dates `YYYY-MM-DD`. Also a 2,000-row variant.

Mock server route: accepts, refuses with a 422 sentence, returns 409 stale, delays 800 ms, goes offline; logs every call.

| Measure | How | Pass mark (proposed) |
|---|---|---|
| Drag frame time | Playwright and Chrome trace, 60 pointer moves | p95 frame at most 25 ms at 600 tasks, none over 50 ms; at 2,000 rows p95 at most 33 ms |
| Commit hooks | pointer-up to veto hook, then to request | hook receives old and new date-only strings within 50 ms; one request per drag |
| Rollback | force 422, 409, offline, slow | bar back at the old position within 100 ms, server sentence shown, no stale DOM, no second request |
| Bundle delta | `next build`, route JS from the build output | at most 350 KB gz for the lazy route chunk (preferred 150 KB); report CSS separately |
| SSR and hydration | build with Turbopack and with `--webpack`; dev with StrictMode | build passes, no hydration warning, 20 mount/unmount cycles leave DOM node and listener counts flat |
| Keyboard and ARIA | axe-core, keyboard-only run, accessibility-tree dump (NVDA if available) | 0 serious or critical axe issues; move a bar one day and change its duration with the keyboard, and the veto still fires; targets at least 24 by 24 px |
| Virtualisation | 600, 1,000, 2,000 rows | at most 1,500 DOM nodes; scroll p95 at most 25 ms |
| Unscheduled tray | drag an undated item onto a row | the saved day equals the day under the pointer in both time zones; refused save returns the item |
| Date-only | run with `TZ=Asia/Kolkata` and `TZ=America/Los_Angeles`, including 2027-03-14 and 2026-12-31 to 2027-01-02 | no saved string ever shifts by a day |
| Dependencies | four types with lag | drawn and editable; nothing else moves unless the user asks; violations flagged |
| Theming | Tailwind tokens, dark mode | no CSS leakage onto neighbouring shadcn components |
| Adapter cost | lines of adapter, number of engine-specific workarounds | report only |

Time-box: 0.5 to 1 day for the shared harness, then at most 4 hours per engine.

## 12. Open risks, and what I could not verify

- **MIT builds that contain PRO code.** DHTMLX's MIT file carries `auto_scheduling`, critical-path and baselines strings and config. Whether those paths work in the MIT build, and whether using them would breach the vendor's edition split, is unknown; treat the vendor table as the boundary. Same question for SVAR's `unscheduledTasks`.
- **Docs I could not read.** Bryntum docs are JS-rendered (keyboard, ARIA, virtualisation, link types, lag, Next 16 support unverified); SVAR's `intercept` docs page was not located (typings used instead); the SVAR docs 404 for `https://docs.svar.dev/api/`; Syncfusion, Kendo and DevExtreme features rest on code tokens only.
- **SVAR virtualisation and drag reliability** are unmeasured; #36 and #10 are open.
- **Conformance claims** (DHTMLX VPAT, Syncfusion and Kendo accessibility) are vendor assertions.
- **Commercial terms**: full EULAs and SaaS or OEM clauses were not read, except SVAR's pricing page text; DHTMLX per-tier SaaS ticks and tier names are from a page summary; Bryntum's "from $516" does not say which tier.
- **No Next 16 build was run**; SSR evidence is a Node import and a `renderToString`, not Turbopack output. No browser was used, so no frame-time, hydration or keyboard measurement exists yet.
- **Bundle numbers** use a minimal import with react external; real route chunks will differ.
- **GitHub keyword searches** on `bryntum/support` were refused (HTTP 422); the DHTMLX forum and vendor support channels were not searched.
- **Downloads per week** can include CI and shared dependencies (SVAR's are inflated by sibling packages); use as a rough signal.
- **Not legal advice**: the GPL/AGPL reading in section 1 and every MIT-notice obligation (reproduce the copyright and permission notice in the shipped product) should be confirmed by whoever owns licensing.
- The landscape moves weekly (Bryntum's Community tier is only about 7 weeks old); repeat the `npm view` and licence read on the spike day.
