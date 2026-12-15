# Brief C: design skills, the repo's design system, accessibility standards, usability script

Accessed 2026-12-15. Status: `agent-read` (lead to re-check two claims). Tags: `verified` = I read or ran the primary source; `read in source` = repo code I read; `inferred` = my reasoning from stated facts; `unverified` = secondary or remembered. Downloads and scripts live only in `D:/dev/sp-scratch/C/`. No repo file was changed.

## Five things to act on

1. `impeccable` is installed without its launcher: the folder holds `SKILL.md`, `LICENSE`, `NOTICE.md` and `reference/` only, so its `context`, `shot`, `detect` and `motion-capture` commands cannot run. g2gv0 has no `PRODUCT.md` or `DESIGN.md` (glob found none). Use it as a rulebook; screenshots, axe and Lighthouse must come from the lead's own browser harness. `verified`
2. `dataviz` is not under `~/.claude/skills`. It is bundled with the harness and loads only through the Skill tool. `verified`
3. The repo disagrees with itself on status colour. "Pending" is amber on the Task Calendar, grey in `StatusBadge`, and blue ("Upcoming") in the schedule chart. "Overdue" is computed in three places that differ on ON HOLD. The Gantt should adopt the Calendar's three states and one shared overdue helper. `read in source`
4. On the light theme the success and warning tokens measure 2.30:1 and 2.14:1 against a white row. A green or amber bar cannot carry state by fill alone (WCAG 1.4.11 asks 3:1). `verified` (computed from the tokens; `globals.css` reports the same two numbers)
5. WCAG 2.5.7 needs a pointer way to do everything dragging does. Keyboard support alone does not satisfy it. A date popover with typed dates and step buttons answers both. `verified`

---

# Part 1. The design skills

## 1.1 What is installed and what I read

| Skill | Where | Read | Upstream (GitHub API, 2026-12-15) |
|---|---|---|---|
| unslop | `~/.claude/skills/unslop` | `SKILL.md`, `references/tokens.md` in full. Not read: signs, visuals, effects, rtl, refs | `heydamir/unslop`, CC-BY-4.0, last push 2026-12-11. Matches the local front-matter. `verified` |
| impeccable v4.13.1 | `~/.claude/skills/impeccable` | `SKILL.md`, `operate`, `craft-floor`, `audit`, `harden`, `animate` (6 of about 50 reference files) | `pbakaus/impeccable`, Apache-2.0, last push 2026-12-15. Local `LICENSE` is Apache 2.0. `verified` |
| web-design-guidelines | `~/.claude/skills/web-design-guidelines` | `SKILL.md`, `references/command.md` in full | Pinned to `vercel-labs/web-interface-guidelines` commit 434b7f91. Upstream MIT, last push 2026-10-05. I did not diff the snapshot. |
| dataviz | Harness bundle (Skill tool only) | `SKILL.md` plus `choosing-a-form`, `color-formula`, `marks-and-anatomy`, `interaction`, `anti-patterns`. Not read: `components.md`, `palette.md`. Did not run `validate_palette.js` | None given |
| motion-design | `~/.claude/skills/motion-design` | `SKILL.md`, `director/context-adaptation.md`. 15 other files not read | MIT, author LottieFiles (front-matter) |

All five names appear in this session's skill list, so the lead can invoke each by name. unslop is CC-BY-4.0: keep its credit line in any saved note that copies its text. `verified`

## 1.2 The rules that matter most for a dense enterprise Gantt (the selection is `inferred`; the text is `verified`)

**unslop**
1. Write the five-line Direction (product, character, world, moments, signature) first and wait for the owner's answer.
2. Put everything on a 4px grid. All rows share one height (32 compact, 36 default). Space inside a group is smaller than space between groups.
3. Keep chrome neutral with one accent for the primary action and selection. Semantic colours carry meaning only. No hue-to-hue gradients, glows or gradient text.
4. Use sentence case, weights 400 and 500 (600 at most), `tabular-nums` for dates and counts, no uppercase tracked labels.
5. One icon set (lucide, 16 or 18px, stroke 1.5). No emoji. Categories get a status dot.
6. Keep labels short. A change says what it compares to. Show plausible, real-looking data.
7. Row states must read apart: header, value in use, selection, keyboard focus. Show a visible focus ring. One accent per chart, muted grid.
8. Motion: no looping, no `transition-all`, one easing curve, never animate width or height, at most one entrance on load.

**impeccable (Operate mode)**
1. Operate means scanability, consistency and native expectations outrank expression. Accent is for primary action, selection and state only.
2. The product slop test: a category-fluent user trusts it at once. Do not reinvent standard affordances.
3. Every interactive part has default, hover, focus, active, disabled, loading and error states. Use skeletons, and empty states that teach.
4. Modal is rarely right. Prefer inline or a side panel. Overlays must escape clipping containers (portal or popover), which a scrolling Gantt will otherwise clip.
5. Refuse same-size icon, heading and text cards as page structure, eyebrow labels above headings, and gradient text.
6. Harden with 1,000+ rows, very long names, empty data, API errors 400 to 500, concurrent actions, optimistic update with rollback, and a read-only state with a reason.
7. Interrupted gestures: `pointercancel`, lost capture, blur or a second pointer must clear the drag state, and the next drag must work.
8. Targets of at least 24px (SC 2.5.8), `touch-action` on the drag surface, 150 to 250 ms transitions, and a reduced-motion path that keeps state change.

**web-design-guidelines**
1. Icon-only buttons need `aria-label`. Use `<button>` for actions and `<a>` for navigation, never `<div onClick>`.
2. Keep visible focus. Never `outline-none` without a replacement. Sticky headers must not cover the focused element (a sticky Gantt header and left column will).
3. Drag gestures need tap, click and keyboard alternatives. During a drag disable text selection and set `inert` on the dragged element.
4. Animate only `transform` and `opacity`, never `transition: all`, honour `prefers-reduced-motion`, keep animations interruptible.
5. Virtualise lists over 50 items. No layout reads in render.
6. URL reflects state: filters, tabs, scale and expanded panels in the query string.
7. Destructive actions need confirmation or an undo window.
8. Async results use `aria-live="polite"`. Errors give a fix. Dates and numbers use `Intl.*`. Guard date rendering against hydration mismatch.

**dataviz**
1. Pick the form before colour. A Gantt is not in its table: treat bars as one series and carry state with marker, icon and label, not eight hues.
2. Status colours are reserved and always ship with icon and label. Never colour alone.
3. Colour follows the entity, not rank. Filtering must not repaint survivors.
4. Thin marks: bar at most 24px thick, 4px rounded data end, 2px surface gap between touching marks, markers at least 8px with a 2px ring, solid hairline grid, never dashed.
5. Text never wears the data colour. Put a label inside a bar only if it fits. Otherwise place it outside or in the tooltip. Never crop with `overflow: hidden`.
6. Add hover and focus tooltips by default, with a hit area of at least 24px. A tooltip enhances and never gates: every value is also reachable elsewhere.
7. One filter row above the chart scopes everything. A refetch keeps the previous frame at reduced opacity.
8. Give every chart a table-view twin. Select dark mode, do not flip it. Run `scripts/validate_palette.js` if more than one categorical hue is used, then render and look.

**motion-design** (take its numbers, not its mood)
1. Choose the Corporate archetype for the whole product: 200 to 400 ms, one signature easing, three durations.
2. Hover under 100 ms, press under 150 ms, release 200 to 300 ms, panel or card 200 to 350 ms, modal 300 to 400 ms.
3. Entrances decelerate, exits accelerate and run shorter than entrances.
4. Never linear for spatial movement. Never opacity-only for an important state change.
5. Prefer opacity and transform. Box-shadow, border-radius and filter animation on only 1 to 3 elements.
6. Reduced motion removes spatial movement, drops springs, halves duration, keeps opacity and state. Never convey critical information through motion alone.
7. One third rule: nothing travels over a third of the screen without a keyframe, and at most a third of elements move at once. Stagger total under 500 ms.
8. Mobile durations about 0.8x and one or two properties. Dark mode motion about 10 to 20 percent gentler.

## 1.3 Where the skills pull apart, and who wins

| Conflict | Winner for this product and why |
|---|---|
| unslop: sentence case, weight 400 to 500. web-design-guidelines: Title Case headings and buttons. Repo: page titles `text-3xl font-bold tracking-tight`, buttons "New Project", "Add Task". | The repo for page titles and button labels (impeccable: one vocabulary on every screen). unslop for new labels, column heads and chips. Do not copy the repo's own `uppercase tracking-wider` micro-labels, which unslop flags. |
| motion-design: three layers including ambient. unslop and impeccable Operate: no ambient, no load choreography. | unslop and impeccable. Use motion-design for numbers only. |
| Easing: unslop `(0.22,1,0.36,1)`, motion-design `(0.2,0,0,1)`, impeccable `(0.16,1,0.3,1)`. | unslop's curve: `.sidebar-transition` in `globals.css:380-382` already uses it. `read in source` |
| unslop: "a screen only this product could have". impeccable Operate: familiarity is a feature. | Familiar chrome. The Gantt is the one rich moment. One small signature only, such as the labelled Today line the repo's schedule chart already draws. |
| unslop: tone semantic colours down. dataviz: status colours are reserved, always with icon and label. | dataviz for bars and status, unslop for everything around them. |
| impeccable: cards are the lazy container. Repo: `ProjectCard` grid. Owner: avoid excess cards. | Reuse the repo's card grid on the list. No cards inside the project page. |
| dataviz: hover tooltip by default. web-design-guidelines and touch: no hover. | Tooltip only enhances. A click or tap opens the panel with the same facts. |

## 1.4 Which skill at which phase

| Phase | Use | Save |
|---|---|---|
| Mock-up (light mode, three screens) | unslop (Direction, then tokens), impeccable shape and Operate mode, dataviz for the status encoding. Build the mock from the repo's real tokens. | The five Direction lines, the audit list, the chosen status encoding |
| Component build | impeccable operate and craft-floor (states, empty, harden), dataviz mark specs. Run web-design-guidelines on every new file before commit. | The `file:line` findings per file |
| Status colours and chart encodings | dataviz, plus the contrast table in 2.2 | Validator output only if more than one categorical hue is used |
| Drag and transition motion | web-design-guidelines Animation and Touch rules, then motion-design numbers, filtered through impeccable `animate` (Operate) | Normal and reduced-motion captures from the lead's harness |
| Visual review of real rendered screens (1440 and 390, both themes) | unslop checklist (render at most three times), impeccable critique and audit read as a manual rubric, web-design-guidelines on final files | Screenshots and a P0 to P3 findings list |
| Last pass | impeccable `polish` | none |

## 1.5 Other skills and resources (searched 2026-12-15; none installed)

| Item | Verdict |
|---|---|
| Anthropic `frontend-design`, https://github.com/anthropics/skills/tree/main/skills/frontend-design (read the head; 71 lines) | About distinctive identity, hero and typography. Mentions dense, keyboard and dashboard once each. Overlaps unslop. Not better. Licence is "see LICENSE.txt"; I did not read it. |
| UI UX Pro Max, https://github.com/nextlevelbuilder/ui-ux-pro-max-skill (MIT; README head only) | A catalogue of styles and palettes (README badges: 194 rules, 80 styles). It invites the trend-chasing unslop warns against. Not better. |
| `wcag-audit-patterns`, https://github.com/wshobson/agents/tree/main/plugins/accessibility-compliance/skills/wcag-audit-patterns (MIT; 90 lines) | A generic WCAG 2.2 audit checklist. No drag, Gantt or 2.5.7 text. Part 3 below is more specific. Optional second reviewer. |
| `frontend-ui-engineering`, https://github.com/addyosmani/agent-skills/tree/main/skills/frontend-ui-engineering (MIT; 346 lines) | Sound build hygiene that says to verify with the project's own tools and not install. Overlaps impeccable and web-design-guidelines. Marginal. |
| IBM Carbon status indicator pattern, https://carbondesignsystem.com/patterns/status-indicator-pattern/ | Official doc, as summarised by the fetch tool (not read raw): use at least two of colour, shape and symbol; pair shapes with a label; 3:1 contrast. Corroborates dataviz and SC 1.4.1 and 1.4.11. Useful as a citation. |

**Verdict:** none beats the installed five for this product. They already cover direction, system critique, rule lint, chart and status encoding, and motion. The gap no skill fills is keyboard and non-drag interaction for a Gantt. That comes from the standards in Part 3. Search results were aggregator pages (Snyk, skills.sh, claudemarketplaces). I used them only to find repos, then checked the repos. `inferred` for the verdict.

---

# Part 2. The repo's own design system (`C:\Users\MILAN\Downloads\g2gv0`, all `read in source`)

## 2.1 Tokens (`app/globals.css`, first 420 lines read)

- Font: Geist Sans and Geist Mono (`--font-sans`, `--font-mono`).
- Light: background `hsl(210 40% 98%)`, card white, muted row `hsl(210 20% 96%)`, primary `hsl(221 83% 53%)`, success `hsl(142 71% 45%)`, warning `hsl(38 92% 50%)`, destructive `hsl(0 84% 50%)`. Success and warning take dark foregrounds, destructive and primary take white. `--border` `hsl(214 32% 78%)`, `--input` `hsl(214 32% 66%)`, ring is primary.
- Dark: `.dark` redefines all of these (success 50%, warning 58%, border `hsl(215 28% 28%)`).
- Radius: `--radius: 0.5rem`; `rounded-lg` is 12px, `xl` 14px, `2xl` 16px. Chart tokens `--chart-*`, `--chart-track`. Shadows `--shadow-card*`.
- No custom spacing token; Tailwind's default scale applies.
- `--accent-gradient` is a blue to green gradient made for the LMS assistant. Do not use it on Support Projects (unslop treats hue-to-hue gradients as slop).
- `globals.css` says `components/ui/*` is read-only, and `projects-list-view.tsx:153-156` repeats it. New Gantt code goes in new files outside `components/ui`.

## 2.2 Contrast of the status colours as bar fills (computed by me with the WCAG luminance formula from the tokens above) `verified`

| Fill | Light, vs white card | Light, vs muted row | Dark, vs card | Label on the fill, light / dark |
|---|---|---|---|---|
| primary | 5.20 | 4.75 | 4.13 | white 5.20 / 4.65 |
| success | **2.30** | **2.10** | 10.35 | dark text 8.07 / 9.45 |
| warning | **2.14** | **1.95** | 10.11 | dark text 8.78 / 9.36 |
| destructive | 4.53 | 4.14 | 4.24 | white 4.53 / 4.53 |
| muted-foreground | 5.14 | 4.69 | 8.73 | n/a |
| `--border` hairline | 1.76 | 1.61 | 1.94 | n/a |

Reading: in light mode green and amber fail 3:1 as the only cue. The `--border` hairline is a divider, not a dependency line: draw lines in `muted-foreground`. The focus ring (primary) is 5.20 light and 4.13 dark.

## 2.3 Status and colour conventions already in use

| Where | Completed | Pending or upcoming | Overdue | Notes |
|---|---|---|---|---|
| Task Calendar chip ring, `task-calendar-grid.tsx:176-179`; legend `task-calendar-view.tsx:731-738` | green ring | amber ring | red ring | 2px ring. Fill is the assignee's feed colour. Overdue means not completed, not ON HOLD, end day before today (`calendar-event-mapping.ts:104-106`). |
| `DueChip`, `task-detail/properties-list.tsx:18-35`, `date-utils.ts:53-61` | "Done" green | "Due in 3d" amber if within 3 days, else muted | "Overdue 3d" red | Words carry meaning, colour backs them up. "Ongoing" badge for responsibilities, never overdue. No ON HOLD exception. |
| `StatusBadge`, `components/ui/status-badge.tsx` | Completed green | **Pending is grey**, Draft amber, In Progress blue | Blocked, At risk, Cancelled red | Text is a 50 percent mix of status colour and foreground for readable contrast. `projectStatusVariant` is in `workstream-health.tsx:29-38`. |
| Schedule chart, `workstream-schedule.tsx:396-403, 461-465` | green | due today amber, **upcoming blue** | red | "Nothing is encoded in colour alone" (comment). |
| Old Timeline tab, `dependencies-view.tsx:1262-1296` | green | in progress blue, at risk amber | blocked `bg-rose-500` | A diamond marker on the due date when there is no start. Raw `rose-500` and `amber-500` are not tokens. |
| `PriorityBadge` | n/a | low green, medium amber, high red, critical purple | n/a | Collides with status hues. Do not colour bars by priority. |
| `TicketSlaBadge`, `components/domain/crm/ticket-sla-badge.tsx` | SLA Met green | On Track green | SLA Breached red, "Escalated" suffix | Reuse for ticket deadline markers. |

## 2.4 Components and files to reuse

| What | Path | Use |
|---|---|---|
| Project list (cards, search, status Select, pagination, swap to detail by early return) | `components/domain/task/projects-list-view.tsx` | The Support Projects list. Its comment says "a page, not a drawer". |
| Project detail, tabs Workstreams, Team, Tasks, Timeline, Backlog (`:59-65`; Timeline tab renders `WorkstreamSchedule` at `:761`) | `project-detail-view.tsx` | The detail page. The Gantt replaces or extends the Timeline tab. |
| Old read-only Gantt, in the Dependencies screen | `dependencies-view.tsx:1178-1302` | What the new Gantt replaces. Do not copy its glass chrome (`backdrop-blur`, `shadow-2xl`, `font-black`). |
| Why the earlier Gantt was removed | `workstream-schedule.tsx:3-36` | Evidence for the Unscheduled tray: 4 identical bars, 19 deliverables with no date. |
| Toolbar pattern | `task-calendar-view.tsx:509-653` | Copy: title and subtitle left; scope Select; Filters popover button with active-count badge; **segmented switch** (`role="group"`, `aria-pressed`, `:573-588`) for Day, Week, Month; previous, Today, next; separator; create buttons; overflow menu. |
| Banners | `task-calendar-view.tsx:658-659` | `role="alert"` red for failures, `role="status"` green for success. |
| Drag contract | `task-calendar-grid.tsx:112-141` | Optimistic move, `arg.revert()` on failure, date-only strings. `Lock` icon on non-editable chips (`:213`). |
| Task panel pieces | `my-task-details-drawer.tsx`, `create-task-modal.tsx`, `member-picker.tsx`, `task-source-chip.tsx`, `ongoing-badge.tsx`, `priority-badge.tsx`, `extensions/` (deadline requests), `support-queue-panel.tsx` | Open and edit a task from a bar; show "From support ticket - Open"; ticket claim. |
| Tabs | `components/shared/scaffolds/page-tabs.tsx` (WAI-ARIA tabs, arrows, Home, End) and `use-url-tab.ts` | Three tab styles exist (bespoke tablist, ghost buttons, `PageTabs`). Use `PageTabs`. |
| List frame | `components/shared/scaffolds/list-page.tsx`, `ui/empty-state.tsx`, `ui/error-state.tsx` | One wording and look for loading, error, empty. |
| Primitives in `components/ui/` | `button`, `icon-button`, `select`, `searchable-select`, `popover`, `sheet`, `dialog`, `confirm-dialog`, `dropdown-menu`, `tooltip`, `date-picker` (parses `YYYY-MM-DD` as local, `:29-40`), `calendar`, `progress-bar` (`role="progressbar"`), `status-badge`, `skeleton`, `spinner`, `toast`, `filter-bar` | The date edit popover is `Popover` plus `DatePicker`, with a typed field. |
| Shells | `components/shell/gtg-app-shell.tsx`, `gtg-page-shell.tsx` | Route stubs render `GtgAppShell`. |

## 2.5 How Support screens are routed

- Each Support address is a ten-line stub, for example `app/module/crm/support/tickets/page.tsx`: `<ProtectedLayout><GtgAppShell /></ProtectedLayout>`. Existing slugs: assets, contacts, email-templates, faq, organizations, reports, service-contracts, sms-notifier, tickets (most with `[id]`).
- `hooks/content-map-crm.ts:126-132` maps `{ accessLink: '/module/crm/support/tickets', component: TicketListView }` and its siblings. A moved address stays as a redirect stub, per the comments in that file.
- So one new Support screen needs three things: a stub page, one content-map entry, and a menu row in the database (outside this brief).
- Detail pages in Task Management swap in memory and lose the URL on refresh. For Support Projects, put project, scale and filters in the URL (web-design-guidelines rule).

## 2.6 Patterns the new screens must follow

1. Page title `text-3xl font-bold tracking-tight` with a `text-sm text-muted-foreground` subtitle and the primary action at the right, as on Projects and Task Calendar.
2. Load through `taskService` and `getLaravelContext()`, and defer first `setState` with `queueMicrotask` as `projects-list-view.tsx:51-54` does.
3. Failed save: revert, show the server's sentence in a `role="alert"` banner. Success: `role="status"`.
4. Date-only strings in the user's calendar day. Never `toISOString()`.
5. Status vocabulary: Completed, Pending, Overdue (words, token colour, icon), and one shared overdue helper.
6. A non-editable bar shows the `Lock` icon and a reason.
7. Do not edit `components/ui/*`. Do not use `--accent-gradient`, `bg-rose-500` or `uppercase tracking-wider` labels.

---

# Part 3. Standards from the primary text

Sources: WCAG 2.2 W3C Recommendation, 12 December 2024, https://www.w3.org/TR/WCAG22/ (downloaded 2026-12-15; text extracted from the HTML). Understanding 2.5.7: https://www.w3.org/WAI/WCAG22/Understanding/dragging-movements.html. APG Treegrid: https://www.w3.org/WAI/ARIA/apg/patterns/treegrid/. All `verified`.

| SC | Level | Quote (from the Recommendation) |
|---|---|---|
| 2.5.7 Dragging Movements, `#dragging-movements` | AA | "All functionality that uses a dragging movement for operation can be achieved by a single pointer without dragging, unless dragging is essential" |
| 2.1.1 Keyboard, `#keyboard` | A | "All functionality of the content is operable through a keyboard interface without requiring specific timings for individual keystrokes" |
| 2.5.8 Target Size (Minimum), `#target-size-minimum` | AA | "The size of the target for pointer inputs is at least 24 by 24 CSS pixels" (exceptions: Spacing, Equivalent, Inline, User Agent, Essential) |
| 4.1.2 Name, Role, Value, `#name-role-value` | A | "the name and role can be programmatically determined; states, properties, and values that can be set by the user can be programmatically set" |
| 1.4.1 Use of Color, `#use-of-color` | A | "Color is not used as the only visual means of conveying information, indicating an action, prompting a response, or distinguishing a visual element." |
| 1.4.11 Non-text Contrast, `#non-text-contrast` | AA | "The visual presentation of the following have a contrast ratio of at least 3:1 against adjacent color(s)" (UI components and states; graphics needed to understand content) |

Understanding 2.5.7 adds two points: "providing a text input can be an acceptable single-pointer alternative to dragging", and keyboard equivalence alone does not meet 2.5.7 unless there are also controls that can be clicked or tapped. A custom drag-to-pan that suppresses native scrolling falls under the criterion.

**APG Treegrid keys (paraphrased).** Right Arrow on a collapsed row expands it; on an expanded or leaf row it moves to the first cell, then cell by cell. Left Arrow collapses an expanded row, otherwise moves left. Up and Down move row or cell. Home and End go to the first and last row (or cell). Ctrl+Home and Ctrl+End go to the first and last row in the same column. Page Up and Page Down move by an author-set number of rows. Enter performs the default action (or toggles children when only cells take focus). Tab moves through focusable items in the row, then leaves the grid. Selection uses Shift+Space and Ctrl+Space. Arrow keys are not available inside a cell for editing, so editing needs its own mode. Roles: `treegrid`, `row`, `gridcell` or `columnheader` or `rowheader`; `aria-expanded` on parent rows only; `aria-selected` and `aria-multiselectable`; `aria-readonly` where editing is off; `aria-rowcount` and `aria-rowindex` when rows are virtualised. Selection and focus must look different. The page does not mention `aria-level`, `aria-setsize` or `aria-posinset` (I searched it); confirm those against the ARIA spec, which I did not fetch.

## Applies-to-a-Gantt checklist (each line is `inferred` from the text above)

| Criterion | Requirement |
|---|---|
| 2.5.7 | **Bars and handles:** a single click, tap or Enter on a bar opens the date popover (Start, End, Duration, typed or picked), with "earlier or later by 1 day or 1 week" and "shorter or longer" buttons. No press-and-hold needed. **Tray:** each Unscheduled item has a "Schedule" button opening the same popover. **Dependency lines:** if made by dragging, offer "Add dependency" with a task picker. **Scrolling:** use native scroll. |
| 2.1.1 | **Tree:** treegrid keys above. **Bars:** reachable by Tab or arrows; Enter opens the popover. Optional pick-up mode (Space, arrows move one day, Enter commits, Esc cancels) must not steal treegrid arrows. **Popover:** focus moves in, Esc closes and returns focus to the bar. **Handles:** may be pointer-only if the popover does the same job. |
| 2.5.8 | **Handles and milestones:** hit area at least 24 by 24 CSS px even when painted smaller. **Short bars** (one day at Month scale is a few px) are undersized: rely on the Equivalent exception (popover control of 24px does the same) and say so in the test notes. **Chevrons, tray items, popover buttons, filter chips:** 24px or more. |
| 4.1.2 | **Bar:** a real control named, for example, "Employee training, 12 to 16 Jan, 60 percent, overdue 3 days, assigned to Ravi". **Handles:** named "Resize start of ..." and "Resize end of ...". **Tree:** APG roles above. **Progress:** `role="progressbar"` with `aria-valuenow`. **Read-only:** exposed as disabled, with the reason. **Results:** saved, failed, rolled back and stale (409) announced in an `aria-live="polite"` region; failures use `role="alert"`. |
| 1.4.1 | **Overdue and done:** colour plus a word or icon on the row ("Overdue 3d", check mark, alert glyph) and a legend row. **Dependency lines:** direction by arrowhead and type by attachment point, never by hue. **Violation:** icon plus sentence. **Critical path:** outline weight and label. **Today line:** labelled "Today". **Ticket deadline:** glyph plus text. |
| 1.4.11 | **Bars:** if fill carries state, 3:1 against the row. Green and amber fail in light mode (2.30, 2.14), so add a darker 2px outline or icon and label, plus the 2px surface gap. **Lines, handles, Today line, focus ring:** 3:1. Use `muted-foreground`, not `--border` (1.76). **Overdue red:** 4.53 light, 4.24 dark, passes. |

---

# Part 4. Usability test script (three support staff who did not commission this)

Setup: seeded realistic project "G2G - HRMS & Task Management Implementation for Org A" with about 12 tasks (2 done, 3 overdue, 3 unscheduled), 2 tickets, three people. Desktop, 1440px, light theme, reset to the start URL before each task. Run order: 5-second tests, first-click, full scenario, SUS. Do one dry run with a colleague first.

## 4.0 Owner's twelve lines and where each is tested

| # | Owner line | Test |
|---|---|---|
| 1 | How to create a Support Project | A2, FC1 |
| 2 | Which main project it is connected to | B1 |
| 3 | Which organisation it is for | B2 |
| 4 | Who is responsible | B3 |
| 5 | How to create and assign tasks | FC2 |
| 6 | How to create and link tickets | FC3 |
| 7 | What is completed | B4, FC9 |
| 8 | What is pending | B4 |
| 9 | Which tasks are overdue | B5, C2, FC8 |
| 10 | How to view and manage the timeline | C1, FC4 |
| 11 | How to move or reschedule in the Gantt | C3, C4, FC5, FC6, FC7 |
| 12 | What needs to happen next | B6 |

## 4.1 Five-second test

Show each screen for exactly five seconds, then hide it. Ask only open questions. Write the answer word for word. Do not confirm or correct. Screen A: the Support Projects list. Screen B: one project's top section and task list. Screen C: its Gantt.

| Q | Question | Pass |
|---|---|---|
| A1 | What is this screen for? | Mentions customer implementation projects |
| A2 | Where would you click to start a new one? | Points at the create button |
| B1 | Which main project is this part of? | Names it |
| B2 | Which customer is it for? | Names it |
| B3 | Who is in charge? | Names the person or department |
| B4 | How much is finished, how much is left? | Roughly right, within about a fifth of the tasks |
| B5 | Is anything late? | Right yes or no and the right count |
| B6 | What would you do next? | Names the action the screen highlights |
| C1 | What are you looking at? | Says plan or schedule over time |
| C2 | Which work is late? | Points at the overdue items |
| C3 | How would you change a date? | Says drag the bar or click it |
| C4 | Is anything not yet scheduled? | Names the Unscheduled tray |

Pass per question: at least 2 of 3 right. Zero or one of 3 means that element fails and goes back to design. Practitioners often use about 80 percent as the bar and five to ten people; with three people two of three is the least that means anything. `unverified` (vendor guides: https://maze.co/guides/ux-research/five-second-test/, https://www.lyssna.com/guides/five-second-testing/; I did not find Perfetti's original).

## 4.2 First-click test

Read the scenario aloud. The participant clicks where they would start. Record the target and the seconds from "go" to the first click. Then let them continue or reset.

| ID | Scenario | Correct first click | Line |
|---|---|---|---|
| FC1 | "Your manager asks you to set up the HRMS rollout for Org A. Start." | New Support Project button | 1 |
| FC2 | "Add the task 'Employee data migration' and give it to a colleague." | Add task in the project | 5 |
| FC3 | "A customer ticket came in during the rollout. Attach it to this project." | Link ticket control | 6 |
| FC4 | "Show this project on a timeline." | Timeline tab or view switch | 10 |
| FC5 | "Move 'Roles and permissions' to next week." | That task's bar or its date control | 11 |
| FC6 | "Make 'Employee training' two days longer." | Bar end handle or date control | 11 |
| FC7 | "'User account setup' has no date. Put it on the plan." | The tray item or its Schedule button | 11 |
| FC8 | "Show only the late work." | Overdue filter or marker | 9 |
| FC9 | "'Org configuration' is done. Mark it." | Status or complete control on that row | 7 |

Pass: first click on an accepted target for at least 2 of 3 people per task; time to first click at most 10 seconds (slower but right still counts, but flag it); overall at least 22 of 27 first clicks right. Why: sources report about 87 percent task success after a right first click against 46 percent after a wrong one. `unverified` (secondary pages such as https://www.lyssna.com/guides/first-click-testing-guide/; original study not seen).

## 4.3 Think-aloud run sheet (the 14 steps)

Targets are `inferred`; recalibrate after the dry run. Total about 21 minutes. "Help" codes: N none, H hint given, S facilitator showed.

| # | Say | Done when | Target | Actual | Help (N/H/S) | Notes |
|---|---|---|---|---|---|---|
| 1 | "Create a Support Project for the HRMS and Task Management rollout for Org A." | Appears in list | 2:00 | | | |
| 2 | "Connect it to the existing G2G project." | Main project visible | 0:45 | | | |
| 3 | "Choose the customer: Org A." | Customer visible | 0:45 | | | |
| 4 | "Set who is responsible and add two people." | Department and people shown | 1:30 | | | |
| 5 | "Create three tasks and give each to someone." | 3 tasks with owner | 3:00 | | | |
| 6 | "Create two tickets and link them to this project." | 2 linked | 2:30 | | | |
| 7 | "Check the work shows in My Tasks, Task Calendar and Task Management." | Found in all three | 3:00 | | | |
| 8 | "Open the project timeline." | Gantt visible | 0:30 | | | |
| 9 | "Move 'Roles and permissions' to next week." | Bar moved, saved message | 1:00 | | | |
| 10 | "Make 'Employee training' two days longer." | Bar longer, saved | 1:00 | | | |
| 11 | "Reload. Did the dates stay?" | Says yes or no correctly | 0:30 | | | |
| 12 | "Check Task Calendar and My Tasks. Same dates?" | Compares correctly | 1:30 | | | |
| 13 | "Complete two tasks and resolve one ticket." | Done | 2:00 | | | |
| 14 | "How far along is the project now?" | Reads progress correctly | 0:45 | | | |

Pass per step: done without help in at most twice the target. Per person: at least 12 of 14 steps. Any step needing an S is a serious issue.

## 4.4 SUS

Source: Brooke's original paper, a copy hosted by AHRQ (https://digital.ahrq.gov/sites/default/files/docs/survey/systemusabilityscale%2528sus%2529_comp%255B1%255D.pdf). I extracted its text. Give it straight after step 14, before any discussion. Scale: 1 Strongly disagree to 5 Strongly agree. You may replace "system" with "Support Projects" and change nothing else (`inferred`). `verified`

1. I think that I would like to use this system frequently.
2. I found the system unnecessarily complex.
3. I thought the system was easy to use.
4. I think that I would need the support of a technical person to be able to use this system.
5. I found the various functions in this system were well integrated.
6. I thought there was too much inconsistency in this system.
7. I would imagine that most people would learn to use this system very quickly.
8. I found the system very cumbersome to use.
9. I felt very confident using the system.
10. I needed to learn a lot of things before I could get going with this system.

**Scoring (Brooke, verified).** Items 1, 3, 5, 7, 9: score minus 1. Items 2, 4, 6, 8, 10: 5 minus score. Add the ten results (0 to 40) and multiply by 2.5. Range 0 to 100. It is not a percentage. Brooke notes "scores for individual items are not meaningful on their own". His worked example: a total of 22 gives 55.

**Reading it.** Commonly quoted benchmarks: about 68 is average, 80 or more is good. `unverified`: usability.gov now redirects away, the Bangor/Kortum/Miller paper URL returned 404, and measuringu.com returned 403.

**Aim.** Mean of the three at 80 or more and no single score below 68 (`inferred`). With three people the range is wide, so treat it as a smoke alarm, not a statistic. Also list every item where two people disagree on the positive items (3, 5, 7, 9) or agree on the negative ones (2, 4, 6, 8, 10).

## 4.5 Facilitator guide (one page)

**Before.** Seed the project. Have the nine start URLs ready. Phone stopwatch. Screen and voice recording with the person's consent. The owner sits out of view and says nothing.

**Say.** "Thank you. We are testing the screens, not you, so there are no wrong answers. Please think aloud: say what you are looking for, what you expect and what confuses you. I cannot answer questions about how it works during the tasks. If you are stuck, tell me what you would do next and carry on. You can stop at any time." After each task: "Thank you. Next." If silent for 10 seconds: "What are you thinking now?" If asked for help: "What would you do if I were not here?" (note H). If stuck for 2 minutes, show it (note S).

**Do not say.** Names of buttons or where to click. "Easy" or "simple". Leading questions such as "was that clear?". Explanations of the design. Do not defend it. Do not react to mistakes. Do not test anyone who built it.

**Record.** Per task: start and stop time, first-click target, help code, one verbatim quote, severity. Severity: S1 could not do it or needed to be shown; S2 needed a hint or took over twice the target; S3 hesitated; S4 comment.

**After SUS, three questions.** What was hardest? What one thing would you change? Would you use this instead of what you use now?

**Results table (one row per measure).**

| Test | Measure | Pass criterion | P1 | P2 | P3 | Pass? |
|---|---|---|---|---|---|---|
| 5-second | Questions answered right (of 12) | 2 of 3 people right on each question | | | | |
| First click | First clicks right (of 9) | 22 of 27 overall, 10 s or less | | | | |
| Run sheet | Steps done without help (of 14) | At least 12 each | | | | |
| Run sheet | Total time | At most 2x about 21 min | | | | |
| SUS | Score | Mean 80 or more, none under 68 | | | | |

**Issue log:** number, screen and step, what happened, severity, people affected, fix owner.

---

# What I could not verify

- `impeccable`: its CLI is not installed, so nothing it runs was tried. I read 6 of about 50 reference files. unslop's signs, visuals, effects, rtl and refs, dataviz `components.md` and `palette.md`, and 15 motion-design files were not read. I did not run `validate_palette.js`.
- The web-design-guidelines snapshot was not compared with upstream. Other skills' licences and the first lines were checked via GitHub's API and raw files, not their full text. The Anthropic `LICENSE.txt` was not read.
- Repo: `globals.css` beyond line 420, `project-detail-view.tsx` apart from its tab list, `PageTabs` beyond its head, `TicketListView` beyond a grep, and `calendar.tsx` were not read. Menu rows are in the database and were not checked.
- My contrast numbers use the WCAG luminance formula on the HSL tokens; I did not cross-check the repo's `check-contrast.py` or `status-badge-contrast.test.ts`.
- Carbon's page was summarised by the fetch tool, not read raw. The APG page's `aria-level` question is open.
- SUS benchmarks (68, 80), the 87 versus 46 first-click figures and the five-second method come from secondary pages or memory.
- All run-sheet target times are my estimates.
