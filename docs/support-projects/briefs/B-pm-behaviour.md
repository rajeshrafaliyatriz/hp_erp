# Brief B — how professional project and support tools behave (primary sources)

Report to write: `Docs/support-projects/_evidence/research/B-pm-behaviour.md` (at most about 2,200 words plus a matrix).

## Question

How do mature project-management and customer-support platforms handle the exact situations our Support Projects feature will meet? We use the answers to choose a data model and interaction rules; we do **not** copy another product's interface. Every answer needs a primary-source link (help centre, official docs, or an open-source repository), not a review site.

## Tools to cover (pick the ones you can read documentation for; say which you could not)

Jira (Plans / Advanced Roadmaps timeline, issue links, Jira Service Management), Asana (Timeline, dependencies, Portfolios), ClickUp (Gantt, dependencies), monday.com (Gantt), Smartsheet or Wrike (Gantt, parent/child), Linear (project timeline), **Microsoft Project** (master project with inserted sub-projects, manual vs automatic scheduling, lag definitions), **OpenProject** (open source: read its docs and, where useful, its repository for scheduling behaviour), and one customer-onboarding / implementation-project pattern from a support or customer-success product (for example a ticket linked to a project task, or a project template instantiated per customer; ServiceNow customer projects, Zendesk or Freshdesk integrations, whichever has real documentation).

## Questions (answer each for each tool you can verify; leave a cell `unknown` rather than guess)

1. **Undated work.** Where does work with no dates live, and how is it put on the timeline? (An unscheduled tray or panel? A backlog? A default duration?)
2. **Dragging something that has dependents.** Does it auto-shift dependents, warn, block, or offer a choice? What is the setting called? What exactly do FS / SS / FF / SF and **lag** mean, and is lag in calendar days or working days? What happens at weekends and holidays?
3. **Conflicts and failures.** Two people edit the same bar: last write wins, optimistic lock, live collaboration? What does the user see when a save is refused (revert, toast, message)?
4. **Parent / child / programme projects.** How is a "customer implementation under a product project" modelled (sub-project, linked project, programme, portfolio, issue hierarchy, a project type)? How does child progress **roll up**: is it added to the parent, shown beside it, or kept separate? Is work double-counted when a task sits in two projects?
5. **Tickets next to tasks.** How does a support ticket or issue appear on a project timeline: a bar, a marker, a separate lane, a link only? How are SLA deadlines shown?
6. **Bar anatomy and status encoding.** Progress fill, overdue treatment, milestone shape, critical path highlight, colour plus a second cue; default zoom; grouping and tree; filters and saved views; row density.
7. **Keyboard and accessibility.** What do the docs actually claim, if anything, about keyboard moves of a bar, screen-reader support, and a non-drag way to reschedule?
8. **Real complaints.** Five to eight short, verifiable user complaints about Gantt/timeline behaviour (for example "moving one task shifts everything", "undated tasks vanish"), each with a link to a community thread, issue tracker or review.

## Output structure

1. A matrix: rows = questions 1–7, columns = tools, each cell a short answer with a source tag and a link. Keep cells short; put quotes (at most 25 words) in a notes list.
2. **What to borrow / what to avoid** for our design, each tied to a row of the matrix. Mark `inferred` where it is your judgement.
3. **Implications for our data model** in plain words: which of "child project", "linked project", "project type" the evidence favours for "many customer implementations under one main project", and how roll-up is usually decided. Present the options and the evidence; do not decide.
4. What you could not verify, and which source would settle it.

Context that helps you read the evidence: our existing system already links one task to several projects (many-to-many), already has FS/SS/FF/SF dependencies with lag but moves nothing automatically on purpose, computes progress per request weighted by item count, and links a ticket to at most one task. Read `Docs/support-projects/PROMPT.md` for the full picture.
