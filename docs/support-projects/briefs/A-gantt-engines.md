# Brief A — Gantt engine candidates (primary-source scorecard)

Report to write: `Docs/support-projects/_evidence/research/A-gantt-engines.md` (at most about 2,000 words plus tables).

## Question

Which Gantt engine, if any, should we adopt for a reusable, interactive Gantt inside a Next 16 / React 19 / Tailwind 4 commercial multi-tenant SaaS, and is "build on our own primitives" or "keep the current read-only tab" better? We need a shortlist of at most three engines (plus the build-your-own option) for a one-day spike on realistic data. You decide nothing; you produce the evidence for the decision.

## Candidates (from the lead's memory, **unverified**: confirm each exists and is current, drop dead ones, add what you find)

SVAR React Gantt; DHTMLX Gantt (Standard vs PRO); Bryntum Gantt; Syncfusion React Gantt (and its community licence terms); Kendo UI for React Gantt; FullCalendar Premium (`@fullcalendar/timeline` / `resource-timeline`; we already use the free FullCalendar 6.1.21 packages for the Task Calendar); Frappe Gantt; gantt-task-react (and active forks); DayPilot. Search for newer 2025–2026 React-compatible Gantt libraries too (npm search, GitHub topics, "react gantt" results by activity), and say which you excluded and why.

## For each remaining candidate, find (primary sources)

1. **Package facts** with `npm view <pkg> name version time.modified license peerDependencies dist.unpackedSize` (and the repo URL). Record the exact version you examined.
2. **Licence, read from the LICENSE file at that version** (raw GitHub URL or the file inside `npm pack --dry-run` output). Quote the operative terms (at most 25 words) and state in one line what they mean for a **closed-source commercial SaaS** (GPL/AGPL obligations, "free for non-commercial", per-developer fee, OEM/SaaS clause). If commercial: the public price per developer per year and what the cheapest tier lacks. If the licence is unclear, say `unverified` and what to ask the vendor.
3. **Compatibility**: do the peer dependencies allow React 19? Any open or closed issues about React 19, Next 15/16 app router, SSR/hydration, `use client`, StrictMode? (Link the issues.) Is it ESM, tree-shakeable, TypeScript-typed?
4. **Features against our list** (yes / no / partly, with a doc link): drag to move; resize to change duration; project → workstream → task tree with expand/collapse; day/week/month zoom; progress bar on the task; custom cells (assignee avatar/name, status chip); overdue styling; milestones; dependency links of all four types FS/SS/FF/SF with lag; critical path; an **Unscheduled / backlog tray** or a way to drag undated work onto the timeline; filtering; opening our own edit dialog from a bar; **a hook that lets the server veto a drag/resize before it is committed so the UI can roll back** (before-update / `onBeforeTaskUpdate` style vs only an after-the-fact event); virtual scrolling for 1,000+ rows; keyboard operation and ARIA roles (documented, not marketing); locale/date-format support; theming with CSS variables so it can match a Tailwind design system; working-days calendar; date-only (no time) mode; undo/redo.
5. **Maintenance signals**: last release date, release cadence over the last 12 months, open vs closed issues, contributors, weekly downloads, how the vendor answers issues.
6. **Weight**: unpacked size; if you can, an estimate of the gzipped size that would reach the browser (cite how you got it).

## Build-your-own option

From the repo's installed packages and the existing hand-drawn timeline in `g2gv0/components/domain/task/dependencies-view.tsx` (search for the `timeline` tab, about line 1178), estimate what we would have to build for drag, resize, dependency lines, virtualised rows, keyboard and ARIA, and zoom. Say what already exists in the repo that helps (`date-fns`, `@xyflow/react`, `@tanstack/react-table`) and what is missing (a virtualiser, a scale helper). Tag as `inferred` and give a rough size (days, with the reasoning), not a promise.

## Output structure

1. A **hard-gate table**: rows = candidates, columns = licence OK for SaaS / React 19 / veto-able drag / virtualised 1,000+ rows / keyboard + ARIA / four dependency types / Unscheduled tray, each `pass`, `fail`, `unknown` with the source tag.
2. One short paragraph per finalist.
3. Your recommended **spike shortlist** (at most 3 plus build-your-own) and why the others were dropped.
4. A **spike protocol** (do not run it): what to build in a scratch folder outside the repos, with a fixture of about 600 tasks across 8 projects and 40 people shaped like real data (most tasks have only a due date), what to measure (drag frame time, commit round-trip hooks, bundle delta, SSR in a Next 16 app, keyboard, rollback after a rejected save), and the pass marks.
5. Open risks and what you could not verify.
