# Design ledger S4: the Workflows and System jobs pages, K12's structure in G2G blue

Date: 30 December 2026. Pages: `/platform-services/workflow` (all tabs, `?module=`) and `/platform-services/scheduler`. Front end: g2gv0 branch `milan1`, commit `27412b2d`, pull request #521.
K12 reference read from source on 30 Dec: `lms_k12/app/platform-services/scheduler/_components/SchedulerConsole.tsx` (758 lines), `workflow/_components/{WorkflowConsole,StepLadder,WorkflowRunCard}.tsx`, `_components/shell.tsx`. Tags: **read in source** (I read the K12 file), **verified** (I ran it), **pending** (not done yet).

## Direction (written before the code)

- **Product:** the place where a company admin sees what the system does by itself, and switches the first useful thing on.
- **Character:** calm, plain, exact. Nothing that looks like a monitoring wall.
- **World:** the notice board next to the office clock: what is on the board, and whether the clock above it is right.
- **Moments (one per page):** Workflows = the ready-made card that says who a workflow reaches before it is switched on, and the week bar on each row; System jobs = the clock strip with the last hour drawn as sixty marks.
- **Rules from the contract (section 8):** only the repo's tokens (`--primary` #2463eb is the one accent), sentence case, no gradient band, no glow, no emoji, no "New" badge, no capital tracked labels, four states in plain words, 40 px targets on a phone, no new page, tab or sidebar entry.

## K12 to mine (what I took, what I changed, what I left)

| K12 element (source) | In G2G | Why |
|---|---|---|
| Header with title and sentence, then tiles, then cards (`SchedulerConsole.tsx:392-456`) | Same order. Both pages pass `quietHeader` (no gradient band, no capital label, no indigo icon); the two stale registry sentences are rewritten | The five sibling Platform Services pages already do this; it is one prop |
| `StatTiles`: four tiles, label 11 px capitals, tracked; value 2xl (`shell.tsx:113-131`) | `SummaryTiles`: a `<dl>` of tiles, sentence-case labels, tabular figures, tone by a coloured border only. Workflows has three tiles (Switched on, Paused, Drafts), System jobs four (Jobs, Switched on, Held or off, Failed last run). A figure that cannot be read is a dash | The server cannot count "needs attention", so a fourth Workflows tile would be made up. Capital tracked labels are banned |
| Scheduler: one card per module with a header strip (`bg-slate-50/70`, capital label, mono key) (`SchedulerConsole.tsx:469-473`) | One card per module with a header strip: the module name (a 40 px link on a phone when the module has its own screen) and the job count. The mono key is dropped | A key such as `hrms` is a system word |
| Rows with an inline editor of five cron boxes (`SchedulerConsole.tsx:581-695`) | G2G's own row, Details and `ScheduleEditor` stay: the schedule is read back in words, the five boxes stay inside the editor only | The editor is the only way to set an unusual schedule; K12 prints the cron on the row, G2G does not |
| "Switch all on (n)" bulk button (`SchedulerConsole.tsx:412-421`) | **Not ported** | It would start every held job on a clock whose first-start effects are not counted yet. The first-start table comes first |
| `<div style={{ '--primary': '#4F46E5' }}>` and indigo classes throughout (`SchedulerConsole.tsx:391`, `shell.tsx:100`) | **Not ported.** G2G tokens only | G2G is blue |
| Empty state that names `config/platform_services.php` (`SchedulerConsole.tsx:464`) | Plain sentence, no file name | A file name is a system word |
| Run card with raw `run.status`, `flow_key` (`WorkflowRunCard.tsx:47,52`) | Not ported: G2G already writes run states in words | Raw status words |
| `StepLadder` of chips joined by arrows, for approval chains (`StepLadder.tsx`) | Not ported as the memorable element. The Approvals tab keeps what it has | The workflow list rows carry only a sentence, not structured steps; a ladder would need a back-end field. The week bar is the one memorable element of each row |
| The Fees "concession" widget with a purple gradient | Not ported | Banned look |
| No drawer on these K12 pages | G2G's drawers, builder, "Try it", approvals and rights stay | Contract: keep every G2G feature |

New in G2G and not in K12: the ready-made workflows with one-click Switch on (in the empty list), the week bar, and the clock strip with its sixty-mark picture of the last hour.

## Plain words

Real strings on the System jobs details, replaced (tests updated): "Schedule as written" to "Schedule code"; "Shipped as" to "Schedule code the system ships with"; "Name used by the system" to "Job name"; "How it is guarded" to "Safeguards"; "What it printed" to "What it said". The empty Workflows list no longer says only "Nothing here yet": it shows what can be switched on and who each one reaches.
Kept on purpose: "Servers that run it" (clock strip, in Details), the five boxes inside the schedule editor (read back in words under the boxes).
**Pending:** a scan of the rendered text of both pages for system words, and a staff member's five-second look.

## Checks (updated 30 Dec 2026, afternoon)

| Check | Result | Tag |
|---|---|---|
| Front-end tests for `lib/automation`, `lib/workflows`, `lib/platform/workflow*` | 1,311 before; **1,397 now**; 0 failures | verified |
| Guard tests that scan class strings (`contrast`, `mobile-width`, approvals rules) | pass with the restyle | verified |
| ESLint on the changed files; tsc | 0 problems; no error in my files (19 error lines elsewhere in the project) | verified |
| Real Chromium on dev data, sentinel organisations A (has workflows) and B (empty): the two pages in five states (normal, empty, loading, error, no permission) at 1280 and 390, the clock strip in six states, every tab of the Workflows page (central, `?module=crm`, `?module=lms`) | 0 new console, page or request errors; no sideways scroll anywhere; axe: only the two landmark notes of the app shell; no system word on the two pages. Repeated in full at 14:36 to 14:55 after the cold-review fixes, with the same result (the clock "failing" state re-taken with its final sentence), and the new ready-made workflow switched on with one click through the real screen (`first-workflow/screen-switch-on-2026-12-30.txt`, image `after-workflows-switched-on-plan-overdue-1280.jpg`). Images and reports: `evidence-s4/screens/` | verified |
| A real person without the right presses "Switch on" (a plain employee, real server) | the server refuses in its own plain sentence and nothing is made (the workflow count did not change) | verified |
| axe-core | the shared "In progress" chip at 4.31:1: fixed with the normal text colour. On the Sales tabs (not mine): `heading-order` on "Sales runs", and the word "scheduler" on screen in "Sales automations" | verified |
| `web-design-guidelines` review of the new panel files | two real findings, both fixed: keyboard focus lost after "Switch on" (the sentence now takes it), and the clock picture's caption read twice by a screen reader (hidden from assistive technology; the picture's name says it) | verified |
| `impeccable` critique, read-only and **degraded** (single context: the detector launcher was not available here and the review agents were busy; no snapshot saved, no questions asked) | findings, all fixed: (1) an empty Workflows list drew nine controls that could do nothing above the cards and a second blue primary button: now only Refresh and an outline "New workflow" until a workflow or a filter exists; (2) on a phone the clock message was squeezed beside "Details" into six lines: now the whole row; (3) the strip caption's "Now" wrapped away from its end of the picture: now the sentence has its own line on a phone. Left as they are: tile hints "None" under a 0 (redundant but harmless), two intro sentences (header and tab), an always-visible sixty-mark picture on a healthy clock | verified |
| Cold read-only review of the four S4 front-end commits (an agent that knew only the requirements) | no blocker, three majors and five minors, each checked against the code and fixed (g2gv0 `b70e04b2`, PR #523): cards that fit the screen (module and scopes), no second switch-on, an honest clock picture, a dash for an unknown, the "no answer" sentence that stays, calm refusal, proxy 403, focus. 15 of 15 deliberate breakages caught | verified |
| Contrast, targets, focus order on a phone | measured at 390 px inside the page's own region on both pages: **one** control under 40 px tall, the shared back link "Platform services" in the shell header (118 x 16 px), which every Platform Services page has (shared file, not changed, noted for the lead); every control of these two pages is at least 40 px. Focus: a visible ring on every control, and the sentence takes the focus when its button goes | verified |
| Side by side with the live K12 pages | not needed: the K12 source was enough (this ledger's table) | not done on purpose |
| A staff member's five-second look | **pending**: needs a person (asked in the final summary) | pending |
