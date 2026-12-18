# Brief B2 — split into B2a (the Gantt component) and B2b (the screens): one frozen interface

Written by the lead on 16 Dec 2026. **Read `briefs/B2-screens-and-gantt.md` first: it is the specification of what is built and how it must look and behave (the owner approved the design on 15 Dec 2026).** This file only changes WHO builds WHICH part, fixes the one interface between them, and records what changed since that brief was written.

## What changed since `B2-screens-and-gantt.md` was written

- **B1 is finished and re-run green by the lead** (403 tests in IST, Los Angeles and Auckland; its dependency rule equals the server's PHP class over 114,688 cases). Its modules are your building blocks: `lib/gantt/*` (model, layout, scale, deps, intents, pending, keyboard, dates, feed-query), `services/support-projects/{index,schedule}.ts`, `types/support-projects.ts`. Read `briefs/B1-worklog.md` ("API map for B2") and `_evidence/frontend/B1-report.md` first.
- **The back end is live on the dev database**: the three migrations ran (16 Dec), the routes are required from `routes/api.php`, and the contract is corrected by **CONTRACT amendment A2** (read it: the feed's real field names, the batch answer, the corrected D6 rule, what is decided about milestones and the other open questions). Where A2 and `B2-screens-and-gantt.md` disagree, A2 wins.
- **Milestones are drawn but not dragged in v1** (A2 / owner decision 6, default): a milestone flag shows its date and name; Enter or a click opens the existing milestone form of the Dependencies screen; `can.move` for a milestone is whatever the feed says (privileged only today). `planMilestoneMove` in B1 stays unused.
- You may NOT run `next dev`, `next build`, `npm install` or `npx`, and you do not start any server. The lead runs the real app in a real browser afterwards (front end on port 3070, back end on 8070) and finds what the tests cannot. Your proof is `node --import tsx --test`, `node node_modules/typescript/bin/tsc` and `node node_modules/eslint/bin/eslint.js` on your own files.

## The frozen interface (B2a implements it, B2b consumes it; do not change it without telling the lead in your worklog and stopping)

```ts
// components/domain/gantt/index.ts  (B2a owns every file in components/domain/gantt/; the lead has put a placeholder there so that B2b compiles)
import type { ReactNode } from 'react'
import type { GanttFeedParams } from '@/types/support-projects'
import type { GanttScale } from '@/lib/gantt/scale'

export interface GanttFilters {
  assigneeIds: string[]       // the server's ids as text; [] = everybody
  statuses: string[]          // the server's words (e.g. 'PENDING'); [] = all
  departmentId: string | null // one department's tasks; null = all
}
export const NO_GANTT_FILTERS: GanttFilters

export interface GanttViewProps {
  params: GanttFeedParams                      // what to draw: project(s), includeChildren, from / to, include (lib/gantt/feed-query.ts); a change refetches
  scale: GanttScale                            // 'day' | 'week' | 'month' (controlled, so a host can keep it in the URL)
  onScaleChange: (scale: GanttScale) => void
  filters: GanttFilters                        // controlled for the same reason
  onFiltersChange: (filters: GanttFilters) => void
  onOpenTask: (taskId: string) => void         // the host opens its own task editor; the Gantt never edits a task's text itself
  actions?: ReactNode                          // host buttons for the toolbar's right end ("+ Task", "Link ticket")
  empty?: ReactNode                            // shown instead of the chart when the feed has no rows
  readOnlyReason?: string                      // when set, every move is refused with this sentence (the bars are shown disabled with the reason)
  className?: string
}
export function GanttView(props: GanttViewProps): JSX.Element
export type { GanttScale, GanttFeedParams }
```

`GanttView` is **data-owning**: it fetches the feed (`taskService.getGanttFeed` then `normalizeFeed`), keeps the pending moves (`lib/gantt/pending.ts`), writes through `scheduleTask` / `scheduleBatch`, refetches by B1's policy, and announces outcomes. A host passes a query and a few callbacks and nothing else. Hosts (all B2b): the Support Project detail's Timeline tab (`params={{ projectId }}`), a main project's Timeline with its Support Projects (`params={{ projectId, includeChildren: true }}`), and the Dependencies screen's Timeline tab (`params={{ projectIds }}`).

## Who owns which files (disjoint; nobody edits the other's)

**B2a (the Gantt component)** owns `components/domain/gantt/**` (new) and its tests under `lib/gantt-ui/**` (`*.test.tsx`, node:test + jsdom, the style of `lib/ui-regression/platform-launcher-panel.test.tsx`). Parts, in this order: (1) the static layer rendered from `layoutFeed`/`layoutEdges`: header, treegrid rows, bars, deadline diamonds, milestone flags, summary bars, ticket badges, locks, "Late 3d", today line, weekend shading, dependency lines in their three states, legend, empty / loading / error / read-only states; (2) interaction: real pointer events (drag the bar, resize both ends, the Unscheduled tray chip onto a day), keyboard map, the date popover (typed dates, ±1 day, "Add a start date"), optimistic move with rollback and the pending-moves guard, the 409 choice, "Move dependents" preview and the notice strip, the live region; (3) accessibility pass (names, roles, focus, target sizes, reduced motion) and the web-design-guidelines review of every file.

**B2b (the screens)** owns `components/domain/support-projects/**`, `app/module/crm/support/projects/page.tsx` and `app/module/crm/support/projects/[id]/page.tsx` (stubs exactly like the sibling Support pages), its tests under `lib/support-projects-ui/**`, and these **edits** to existing files, each the smallest possible hunk with its own lines only (run `git status` first; if another session has touched the file, stop and say so): `hooks/content-map-crm.ts` (the entries for the two new addresses), `components/domain/task/project-detail-view.tsx` (the "Customer implementations" section and the Timeline with its Support Projects), `components/domain/task/dependencies-view.tsx` (replace the read-only Timeline tab, about line 1178, with `GanttView`; its other tabs untouched). Parts, in this order: list (+ filters in the URL) → the "New Support Project" side panel → detail header and tabs → Tasks tab → Tickets tab → main-project section → the Dependencies tab swap → wiring. Start with the placeholder `GanttView`; B2a replaces it underneath you.

Both: no new dependency; `components/ui/*` read-only; other sessions' dirty files are off limits (`packages/platform-services-core/src/registry.ts`, `lib/intelligence-center/coverage-registry.ts`, `components/domain/organization/department-management/process-tab.tsx`, `components/domain/process/`, `lib/process/`, `app/platform-services/add-process/`, `next-env.d.ts`, `services/platform/access.ts`, `components/shell/gtg-platform-services-launcher.tsx`, `hooks/use-platform-services-access.ts`, `lib/ui-regression/platform-launcher-panel.test.tsx`). Do not edit `services/task/index.ts`, `types/support-projects.ts`, `services/support-projects/*` or `lib/gantt/*` (B1's files, stable and proved): if you need a change, write it in your worklog as a request to the lead and work around it meanwhile.

## Working rules (the owner's, binding)

At most three agents run at once and none starts another. Scratch files carry your prefix (`b2a_`, `b2b_`) and live outside both repos (`D:\dev\sp-scratch\<prefix>\`) or in the session scratchpad. Write a worklog (`briefs/B2a-worklog.md`, `briefs/B2b-worklog.md`) after every part: state, files, what is proved, the exact resume point; update it before you stop. A safe stop leaves every file valid and every test green. Report at the end: `_evidence/frontend/B2a-report.md` / `B2b-report.md` in the shape asked in `B2-screens-and-gantt.md` ("Report"), every claim tagged verified / read in source / inferred / unverified, and what you could NOT verify (a real browser, a real server). Real people use these screens and cannot see the code: the design must teach what to do without explanatory paragraphs; no raw ids, no technical words, no placeholders; nothing sends email, SMS or any message. Use the unslop skill first (credit line kept), then impeccable (operate mode), dataviz for the status encoding, and run web-design-guidelines on every new file; save the findings per file in your report.
