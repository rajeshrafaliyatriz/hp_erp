# S4: Workflow and Scheduler in the K12 look (G2G blue), the first working workflow, the live clock

Read `00-CONTRACT.md` first. Suggested back-end port 8014. You also own the front-end dev server on port 3000 (leave it running for the others). Progress file: `PROGRESS-S4.md`. About 15 hours of work.
Order: A (the design is the biggest part; push the Workflow page first, the Scheduler page second), then C (first workflow), then B (clock), which waits for people and can run in the gaps. Milan's messages in your session beat this file.

## A. Workflow and Scheduler pages: the K12 design, in G2G blue

Milan wants these two pages to look and work like the K12 product's pages, in G2G's own blue, easy for any ordinary person to understand at a glance, with no heavy text.
Reference (read the source; the live pages need a login): `C:\Users\MILAN\Downloads\lms_k12\app\platform-services\`
- `workflow\page.tsx`, `workflow\runs\page.tsx`, `workflow\_components\*`
- `scheduler\page.tsx`, `scheduler\_components\SchedulerConsole.tsx`
- sister screens that carry the visual language: `event-bus\_components\kpi-row.tsx`, `tables.tsx`, `volume-chart.tsx`
Live K12 pages for Milan's eyes: https://k12.scholarclone.com/platform-services/workflow and https://k12.scholarclone.com/platform-services/scheduler. If the source leaves you unsure how something looks, ask him for one screenshot of that spot (not a login).
Precedent to follow: the Onboarding restyle of 23 Dec (memory note `g2g-onboarding-k12-restyle` and its DESIGN-LEDGER "K12-to-mine" table): K12's structure, G2G's blue, every value from `--primary`, no theme override, and look at the real render (K12's right-to-left shapes came out wrong in the port).
G2G today: `g2gv0/app/platform-services/workflow/page.tsx` (shell and six tabs: Workflows, Approvals, Run history, Sales automations, Sales runs, System jobs; `?module=` pins a module), `app/platform-services/scheduler/page.tsx` (it renders the System jobs tab), the engine tabs in `app/platform-services/workflow/engine/`, and `components/domain/automation/**` (panel, builder, approvals).
What to do:
1. Take from K12: the header and summary row, table and card structure, drawer, spacing, status chips, empty and error states, the way a run's history reads. Do not take K12's data layer, its fees or admissions panels, or its colours.
2. Keep from G2G everything that works: every tab, `?module=`, the builder, ScheduleEditor, "Try it", approvals, drawers, rights, the service-registry header. Restyle in place: no second page, no second sidebar entry. Where K12 has a better structure than G2G's, change the structure.
3. Plain words for ordinary people. Replace system words ("tick", "heartbeat", "automation key") with what a person understands ("Last ran 2 minutes ago", "Runs every day at 09:00", "Waiting for you"). Status or number first, at most one sentence of help per area.
4. Use `frontend-design` (plan, review against the brief, build, critique), `impeccable`, and `web-design-guidelines` for the final check. Put your short design plan (tokens, layout, the one memorable element) at the top of `PROGRESS-S4.md` before coding.
5. The Scheduler page gets a clock-health strip at the top (see B): "Running every minute" in green, or "Running every 30 minutes: jobs set for other times will be missed" in amber, with who can fix it.
6. Existing tests in `lib/workflows/*`, `lib/platform/workflow*`, `lib/automation/*` must stay green; add one small test per new behaviour (clock-health states, empty state). Then one real browser look at both pages at 1280 and 390 px; save screenshots under `Docs/week-2026-12-28/evidence-s4/`.
Done when: both pages read like the K12 ones in blue, nothing regressed, screenshots saved, pushed.

## C. The first working workflow: one internal follow-up (week-plan row 11, about 3 h)

Use the existing Workflow builder (the shared `g2g_automation` engine). No new engine; steps stay inside G2G (a normal notification, an internal task), no e-mail, SMS or webhook.
Default idea: "When an onboarding task is overdue, remind the person's manager and open a follow-up task". Look at `lib/workflows/catalog.ts` and the back-end catalogue (`app/Domain/Automation/**`) for the triggers, steps and conditions that really exist and use a closer fit if there is one. S1 is writing ONE G2G overdue-task rule (they will say so in their PR comment): if it has landed, the workflow's condition should read it; if not, do not wait.
What to build:
1. A one-click ready-made workflow in the Workflows tab ("Start from a ready-made workflow"): an admin sees it, reads one sentence on what it does and who is notified, and switches it on for their company. A customer must be able to do this without a developer.
2. Run it for real on dev for organisation 6: create the overdue condition from real or sentinel data and let the engine run it once through the real path (the scheduler-loop pattern in memory `g2g-workflows-schedules-build`: only `automations:tick`, not `schedule:work` or a bare `schedule:run`, which would fire other sessions' jobs). Keep the run-history row as evidence, then remove sentinel rows (`sentinel_cleanup.php` and `sentinel_cleanup_graph_outbox.php`; the memory note has the order).
3. Live: the pilot is Milan's own scholarclone organisation on db3 (his words, 29 Dec). Confirm its id with a read-only look at the organisation list. Prepare the switch-on as a data command with a dry run and wait for his "go".
Done when: one published workflow with a successful run in the run history on dev, and the ready-made workflow can be switched on by any admin.

## B. Live clock and queue worker (week-plan row 3, about 3 h, needs a server person)

You cannot log in to the server. Make the work for the server person tiny, and make the product tell the truth.
1. On dev run `php artisan scheduler:preflight --dns` (`app/Console/Commands/SchedulerPreflightCommand.php`) and save the output. Look at the jobs waiting in the documents queue on dev (the audit saw 30, oldest 6 Oct, 0 attempts): read what they are and why nothing ran them (memory says document extraction runs inline at upload, so they may be stale rows). Show the list in your progress file; clear only dev rows you can explain.
2. Turn `Docs/platform-services/workflows-schedules/04-LIVE-CLOCK-RUNBOOK.md` into a one-page "send this to the server person": the exact cron line (every minute), the queue worker command with its supervisor config for the documents queue, and three checks afterwards (`scheduler:preflight --dns`, the heartbeat advancing every minute in the ledger, no waiting job older than 5 minutes). Plain words, copy-paste commands.
3. The clock-health strip from A reads the real heartbeat, so the day the server person fixes the cron it turns green by itself. That is the proof Milan can show.
Done when: the preflight output is saved, the runbook is a one-pager Milan can forward, and the strip shows the true state on dev.

## Finish line

PR links (g2gv0 and hp_erp), `PROGRESS-S4.md`, screenshots, the runbook, and a Gujarati summary: what Milan sends to the server person, what to look at on the two pages.
