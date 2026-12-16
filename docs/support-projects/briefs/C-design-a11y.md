# Brief C — design skills, the repo's design system, accessibility standards, and the usability test script

Report to write: `Docs/support-projects/_evidence/research/C-design-a11y.md` (at most about 2,400 words plus tables).

## Question

What should the front end of Support Projects and the Gantt follow so that a first-time user understands it by looking, it fits our existing design system, it is not generic "AI-looking" UI, and it passes accessibility checks? You gather rules and components to reuse; you do not design screens.

## Part 1 — the design skills

The owner requires that design skills are actually used. These are installed in this environment: **unslop** (the owner's previously approved skill; upstream https://github.com/heydamir/unslop), **impeccable**, **web-design-guidelines**, **dataviz**, **motion-design**. Find the skill files (look under `C:\Users\MILAN\.claude\` for `skills` and `plugins` folders; also try the Skill tool if you have it) and read each one fully. For a dense enterprise project-management UI with a Gantt, report:
- the rules from each skill that matter most (at most 8 per skill), as short imperative lines;
- where two skills pull in different directions, and which should win for this product;
- **which skill to use at which phase**: mock-up, component build, visual review of real rendered screens, status colours and chart encodings, drag and transition motion.
Also run a short web search for other Claude Code design skills or UI/UX resources aimed at production enterprise software (the owner asked for research); list at most five with one-line verdicts and links, and say whether any is better than the installed five. Do not install anything.

## Part 2 — the repo's own design system (read-only)

In `C:\Users\MILAN\Downloads\g2gv0`: read the design tokens (`app/globals.css` or the Tailwind 4 theme file: colours including `success`, `warning`, `destructive`, `primary`, `muted`, radii, spacing), list the reusable components in `components/ui/` and any shared page shells, and read how the existing Task Management screens are composed: `components/domain/task/projects-list-view.tsx`, `task-calendar-view.tsx` (toolbar, filters, view switch), `dependencies-view.tsx` (tabs, the existing read-only timeline tab), `workstream-schedule.tsx`. Also find how Support screens are routed (search `app/module/crm/support` and `hooks/content-map-crm.ts`). Report component names and file paths to **reuse**, the status-chip and colour conventions already in use for completed / pending / overdue, and any pattern the new screens must follow. Tag `read in source`.

## Part 3 — standards, from the primary text

Fetch the official W3C text for WCAG 2.2 success criteria **2.5.7 Dragging Movements**, **2.1.1 Keyboard**, **2.5.8 Target Size (Minimum)**, **4.1.2 Name, Role, Value**, **1.4.1 Use of Color**, **1.4.11 Non-text Contrast**, and the WAI-ARIA Authoring Practices **Treegrid** pattern (keyboard interaction table). Then give an "applies to a Gantt" checklist: for each criterion, one or two concrete requirements for bars, resize handles, the task tree, dependency lines, overdue colour, and the date edit popover that offers a non-drag way to move and resize. Quote at most 25 words each, with the URL.

## Part 4 — the usability test script (so a non-technical facilitator can run it with three support staff)

Turn the owner's twelve "a first-time user should understand by looking" lines (see `Docs/support-projects/_original/TASK-AS-PASTED.md`, section 8) and the 14-step scenario (section 11) into:
1. a **5-second test**: what to show, the questions to ask afterwards, and the pass criterion for each;
2. a **first-click test**: the tasks to give ("where would you click to move this task to next week?") and the pass criterion (first click right, time);
3. a **think-aloud run sheet** for the 14 steps with a timing column and an "asked for help" column;
4. the standard **SUS** questionnaire (ten items, scoring rule, how to read the score) and what score we should aim for;
5. a one-page **facilitator guide** (what to say, what not to say, how to record) and a results table template.
Keep it short and practical.

## Output structure

Part 1 (rules + phase map + other skills), Part 2 (reuse list), Part 3 (checklist), Part 4 (the script), then what you could not verify.
