# Track T2a: the Workflows screens (list, run history, system jobs, clock strip, embeddable panel)

Repository: `C:\Users\MILAN\Downloads\g2gv0`, branch `milan1`. Back end: `C:\Users\MILAN\Downloads\hp_erp` (read only for you). **Read `AGENT-RULES.md` in this folder first**; it binds you.

## Read, in this order

1. `Docs/platform-services/workflows-schedules/00-PROGRESS.md` (hp_erp), sections 0, 2, 3 and the findings WS-010 to WS-016: why this exists.
2. `Docs/platform-services/workflows-schedules/CONTRACT.md` sections 0 to 2, 8, 10, 11: the idea, vocabulary, who sees what, the API, the screens.
3. **`lib/platform/automations.ts` (g2gv0): THE INTERFACE.** Every type and call you need is there with comments on the traps (run times are `{utc, local, label}` and you show `label`; a 422 carries one sentence per field; what a person cannot see is 404). Do not edit it. If a type is wrong or a field is missing, say so under "Needs from the lead".
4. `Docs/platform-services/workflows-schedules/_evidence/explorer-reports-2026-12-14/C-frontend.md`: a map of the screens, primitives and conventions that already exist (the explorer's claims are agent-read; two were re-checked by the lead and held).
5. The existing screens you take patterns from, **read only**: `app/platform-services/workflow/automations/` and `runs-tab.tsx` / `run-drawer.tsx` (the Sales engine's list and runs: day-grouped timeline, URL-kept filters, `RunDrawer`), `lib/workflows/{runs,status,screen-kit}.ts`, `app/platform-services/scheduler/page.tsx` and `lib/platform/scheduler.ts` (the old Schedules page you move). Their data types belong to a different engine: copy the idea, never import them.
6. The design skills named in `AGENT-RULES.md` section 3.

## What the person is doing (build for her, not for the data)

She is a department head, an HR officer or an administrator who has never seen this page. She wants to know: *what do I have switched on, did it run, did anything go wrong, and how do I make one.* She does not know what a "tick", a "cron" or a "UTC" is, and must never need to.

## What you build (you own these paths; all are new unless stated)

```
lib/automation/**                                   pure logic and its tests (no React, no fetch)
components/domain/automation/panel/**               WorkflowsTab body, list, row, detail drawer, history, run drawer, clock strip, panel
app/platform-services/workflow/engine/**            the three tab bodies the page will mount (thin files that compose the above)
app/platform-services/scheduler/page.tsx            you may MOVE its body into a component (SystemJobsTab) and leave the route rendering that component; do NOT redirect it
lib/platform/scheduler.ts                           you may extend its TYPES to carry fields the server already sends (timezone, durations, counts)
```

### 1. `WorkflowsTab` (props: `{ moduleKey: DecentralizedModuleKey | null }`; `null` is the central view)

- **Clock strip** on top (below), then a one-line explanation of the page in plain words, then the filters, then the list.
- **"New workflow"**: the one primary button. It opens `AutomationBuilder` (the other track's component, fixed interface in `components/domain/automation/builder/AutomationBuilder.tsx`; today a placeholder that renders nothing; the lead replaces nothing: the other agent fills it). With no `template` the builder itself shows the starting choices; you only pass `defaults` (`module` from `moduleKey` when it is not null) and `onSaved`.
- **Filters**, kept in the URL (search params, same convention as the GTM runs tab): a search box (`q`), status chips *All / On / Paused / Drafts / Needs attention*, "Who it is for" (`scope`), "When it starts" (`trigger`). On a module screen the module filter is fixed and hidden. `mine=1` as a "Only mine" switch. Paging with `has_more` ("Show more", never page numbers).
- **Each row** reads like a sentence a colleague could repeat: the workflow's `name`, the server's `sentence` as the main line (it is already plain English), then small facts: `scope_label`, `owner.name`, a status badge (colour never alone: the word is always there), last run ("Done, 2 hours ago" / "Failed, yesterday"), next run (`next_run_at` written with the row's `zone` through a helper that formats an ISO UTC instant in a named IANA zone with `Intl.DateTimeFormat` and shows the zone name: put the helper in `lib/automation/time.ts` with tests, including a daylight-saving date), `runs_7d` as "5 done, 1 failed this week", and `needs_attention` with its reason (`paused_reason`, or "The last run failed").
- **Row actions, drawn only when `can.*` is true**: Edit (opens the builder with `automationId`), Run now, Pause / Start again, Archive. Run now: a new `crypto.randomUUID()` idempotency key per click (so a double click makes one run), then an inline confirmation "Started. It runs within a minute." with a link to Run history; the button is disabled while the call is in flight. Pause asks first (confirm dialog); Archive asks first and says what it does ("It stops for good and leaves the list. Its history stays.").
- **Detail drawer** (click the row): the sentence, "When" (the next five times: `next_runs`), "Recent runs" (`listAutomationRuns({automation_id})`, last 5 with "See all in Run history"), "Versions" (who and when), settings in words (overlap, missed runs, retries), a draft's `problems` as a "Still to do" list. Actions as above.
- **States**: skeleton while loading; an empty state that teaches ("Nothing here yet. Start from a ready-made workflow." with the button); a "no matches" state with "Clear filters"; an error state with the server's sentence and "Try again"; an expired session (401) says "Sign in again".

### 2. `HistoryTab` (same props)

A list of runs across the workflows this person may see (`listAutomationRuns`). Filter chips *All / Needs attention (failed and missed) / Running and waiting / Done / Skipped* (map to `status`; "Needs attention" is two statuses: make two calls or filter the loaded page, and say which you did and why), a workflow picker, and quick ranges *Today, 7 days, 30 days* (`from`). Rows are grouped by day (in the organisation's zone, using the `local` field the server gives, not the browser's zone) and each says: the workflow, what happened in a word, **`why`** (it already reads "It was due at Mon 21 Dec 2026, 10:00 AM (Asia/Kolkata)."), when it finished, and the `summary` or `reason`. A run row opens the **run drawer**: why it ran, the steps as a vertical list with a status word, the step's `result` or its `error` (one plain sentence, never anything technical), `records_affected` ("Reached 12 people"), what happens next (`next`), and the buttons *Cancel* (`can_cancel`, confirm) and *Try again* (`can_retry`, says "You can do this up to five times by hand."). A run that is `waiting` or `queued` shows `next`.

### 3. `SystemJobsTab` (no props; administrators only: the page decides who sees the tab, you decide nothing about rights)

The body of today's Schedules page, honest. Put a heading "System jobs" and one sentence: "Jobs the server runs by itself, such as clearing old files. Only administrators see this." Keep what works (the list, on/off, Run now, the schedule editor for the two tasks an organisation may retime). Show what the server already sends and the old page hid: the time zone, how long the last run took, the counts. Say plainly when a job is **held** ("Held: it will not start by itself until an administrator releases it") and why. The raw five-box cron editor stays for this audience but gets a sentence under it saying what the boxes mean and a check of the result in words ("Runs at 02:30 every day"; write that helper in `lib/automation/cron-words.ts` with tests, standard 5-field cron only; anything it cannot say plainly it shows as "Custom schedule"). **The server is being changed in parallel (run now will respect holds; a saved change for `readiness.recompute` will be honoured or refused with a reason): render whatever the payload says and do not assume. Never show a control whose server answer you cannot explain.**

### 4. `ClockStrip` (no props; also used inside the panel)

Calls `getClockHealth()` and polls every 60 seconds while the tab is visible (stop when hidden; never poll faster). Running: one quiet line "The clock is running." Late: a warning with the server's `message`. Stopped or never: a prominent warning with the server's `message` (it already says who to ask). A "Details" disclosure shows the hosts, their last tick, `due_now` and `stuck_runs` in words. Never show a "running" state you did not just read from the server; while loading show a skeleton, not "running".

### 5. `AutomationsPanel` (embeddable in other screens)

`export function AutomationsPanel(props: { module: string; allowedScopes?: AutomationScopeType[]; title?: string; initialView?: 'workflows' | 'history' })`: the workflows list and the run history for one module with the module fixed, a two-button switch between them, the clock strip, the New button. This is how Capability Intelligence, LMS, HR and Performance screens will embed the SAME component. No page chrome of its own (no `ServiceShell`); fits in a card or a tab at 390 px.

## Logic you extract and test (`lib/automation/`)

`time.ts` (format an instant in a named zone; day key in a zone; "2 hours ago" that never says "in the future"), `filters.ts` (filters ⇄ URL search params, defaults, "is this a filtered view"), `status.ts` (run and workflow status → word, tone (`neutral|good|warning|bad`), icon name; the **word is always shown**), `grouping.ts` (runs by day), `cron-words.ts`. Every one gets a node:test file beside it with real expected strings written by hand (including a zone that is not the browser's, and a day boundary that differs between India and New York).

## Component tests (jsdom, under `lib/automation/`)

At least: the list renders rows from a faked `listAutomations` and draws only the buttons `can` allows; Run now sends one call with one key for a double click; the empty, error and no-match states; the history tab groups by the organisation's day; the clock strip never says "running" before its first answer and shows the server's message when stopped; the run drawer shows a failed step's plain sentence and the Cancel / Try again buttons by `can_*`. Fake only the client module (`lib/platform/automations`), never the components under test.

## Done means

`tsc` shows **no error in your files**; `eslint` clean on your files; `dead-controls` clean on your component files; all your tests pass; the Unslop audit of your files is written in your report; **no `AutomationBuilder` import is used for anything but opening it**. What you cannot verify without a browser, say so: the lead will render the screens at 1440, 1024 and 390 px.
