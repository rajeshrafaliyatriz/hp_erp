# T2a final report: Workflows screens (front-end repo g2gv0, branch milan1), 14 Dec 2026, at the safe stop

**Source and status of this file.** This is the text of the final report of the T2a sub-agent (a sub-agent of the lead session), saved so a new session can read it. It is **agent output**. The lead had NOT re-run its commands when this was saved (the lead's own re-run started at 18:28 and was still running; see the handover document for what the lead verified). **Nothing of T2a's is committed, staged or pushed.** The brief it worked to is `../briefs/T2a-front-end-screens.md`. The interface it builds against is `lib/platform/automations.ts` (g2gv0), written by the lead.

## The three groups

**DONE AND VERIFIED** (by the agent: it ran each command and read the output)
- **Screens built:** all five from the brief exist: `WorkflowsTab` (list, filters, rows, row actions, detail drawer), `HistoryTab` (run history and run drawer), `SystemJobsTab` (the moved Schedules body and the schedule editor), `ClockStrip`, `AutomationsPanel`.
- **Pure modules built:** time, filters, status, grouping and cron-words, plus 12 more small ones.
- **Tests:** `node --import tsx --test lib/automation/*.test.ts lib/automation/*.test.tsx` gives **358 tests, 74 suites, 358 pass, 0 fail** (three consecutive full runs, about 25 s each). The glob does not reach `lib/automation/builder/**` (T2b's). Split: 218 logic tests in 17 files and 140 screen tests (workflows-tab 38, history-tab 35, system-jobs 34, clock-strip 14, builder-handoff 10, panel 9).
- **tsc:** 0 errors in its files (scratch tsconfig extending the repo's, including only its paths). That check reported 1 error in T2b's `lib/automation/builder/builder-parts.test.tsx(163,28)`; an earlier run reported another in `builder-steps.test.tsx(419,18)`. One whole-project tsc ran earlier (3 min 28 s) before the tests existed: 19 lines, all in `lib/signals/*` and `lib/intelligence-center/*`.
- **eslint:** exit 0 on `lib/automation/*.ts(x)`, `components/domain/automation/panel`, `app/platform-services/workflow/engine`, `app/platform-services/scheduler/page.tsx`, `lib/platform/scheduler.ts`.
- **dead-controls:** "No dead controls. 18 files scanned." exit 0 (all 18 are T2a's); `--self-test` passes.
- **Bugs its tests caught, all fixed:** an off-by-one in "Needs attention" paging that skipped a page of workflows; a flaky clock-test fixture (two clock reads in different milliseconds); a test that disagreed with a late `sr-only` heading edit.

**PARTIAL**
- **Unslop audit:** a grep pass over `components/domain/automation/panel` and `lib/automation` (non-test) plus reading the code. NOT the full nine-pass audit or the direction write-up.
- **Run history for a module's screen:** works and is tested, but filters on the client because the server has no module filter (item 2 below).
- **`AutomationsPanel`:** complete, but placed in no host screen (the lead's job).
- **History tab link:** uses the tab id `history`, which the lead's tab list must register.

**NOT STARTED**
- **Mutation proofs:** none run (about 30 planned). The tests are **not mutation-proven**; many passed first time and only the three bugs above show that they can fail.
- **Browser rendering** at 1440, 1024 and 390 px, axe and contrast runs.
- **Full contrast re-run:** it reuses the page's existing chip and notice class strings, which `lib/workflows/contrast.test.ts` measures; that test was not run and scans only `_components/automations`.

## Files (all under `C:\Users\MILAN\Downloads\g2gv0\`; all new except the last two)

- **Logic and its tests,** `lib/automation/`: `time`, `words`, `status`, `filters`, `grouping`, `merge-runs`, `cron-words`, `rows`, `questions`, `settings-words`, `poller`, `jobs`, `errors`, `keys`, `clock-words`, `runs`, `links` (each `x.ts` with `x.test.ts`); test support `fixtures.ts`, `screen-kit.ts`; screen tests `workflows-tab.test.tsx`, `history-tab.test.tsx`, `system-jobs.test.tsx`, `clock-strip.test.tsx`, `panel.test.tsx`, `builder-handoff.test.tsx`.
- **Components,** `components/domain/automation/panel/`: `AutomationsPanel.tsx`, `ClockStrip.tsx`, `HistoryAnchor.tsx`, `HistoryView.tsx`, `JobRow.tsx`, `Notice.tsx`, `RunDrawer.tsx`, `ScheduleEditor.tsx`, `StatusChip.tsx`, `SystemJobsView.tsx`, `WorkflowDrawer.tsx`, `WorkflowRow.tsx`, `WorkflowsToolbar.tsx`, `WorkflowsView.tsx`, `look.ts`, `use-clock-health.ts`, `use-filters.ts`, `use-org-zone.ts`, `use-run-history.ts`, `use-workflow-actions.ts`, `use-workflow-list.ts`, `use-workflow-options.ts`.
- **Tab bodies,** `app/platform-services/workflow/engine/`: `WorkflowsTab.tsx`, `HistoryTab.tsx`, `SystemJobsTab.tsx`.
- **Changed existing files:** `app/platform-services/scheduler/page.tsx` now renders `SystemJobsTab` inside `ServiceShell` (NOT a redirect; `?module=` still works); `lib/platform/scheduler.ts` has type-only changes (`held?`, `held_reason?`, `summary.held?`; `last_run_status` widened to `'ok'|'failed'|'skipped'|'open'|null`; doc comments that `last_run_at` is a zoneless Universal-time string).
- `lib/platform/automations.ts` was NOT touched by T2a. T2b's `lib/automation/builder/**` and `components/domain/automation/builder/**` were not touched.

## What a reader could not guess

- `time.ts`: builds label text by hand from `Intl` numbers (newer ICU puts a narrow no-break space before "PM"); a time with no zone is read as Universal time (a test sets the machine zone to Pacific/Kiritimati to prove it); `startOfDayUtc` reads the zone's offset twice for daylight-saving nights and walks forward over a missing midnight (expected values cross-checked with Python zoneinfo: New York 8 Mar and 1 Nov, Lord Howe, Havana); Universal time is written "Universal time", never "UTC".
- `filters.ts`: "Needs attention" is not a server status: the list reads pages of 100 without a status and keeps rows with `needs_attention`, up to 10 pages, and says "None of the workflows read so far match. Show more…" while workflows are unread. The in-list module box is the URL param `area`, not `module` (`?module=` pins the whole page).
- `merge-runs.ts`: the run list takes one status, so "Needs attention" is two calls and "Running and waiting" is three; a loaded run is shown only if it is at least as new as the oldest run of every source that still has more pages.
- `use-workflow-actions.ts`: Run now sends a fresh key per click; a ref guard makes two clicks at the same instant send one call; if the call gets no answer (dropped connection or 502 and above) the key is kept so a retry is the same click to the server.
- `poller.ts`: looks are timed start to start, never overlap; no timer while the tab is hidden; hiding and showing cannot make it poll faster.
- `cron-words.ts`: anything it cannot say plainly is "Custom schedule"; it also refuses numbers no clock has (hour 25) and disables Save, because the server stores any digits.
- `jobs.ts`: splits the server's `held_reason` into the reason and the release sentence; Run now is not drawn for a held job; handles the ledger's `skipped` and `open` endings.
- `HistoryView.tsx`: reads the organisation's zone from `GET /automations/registry` for "Today"/"Yesterday" and the quick ranges; the opened run is kept in state so trying a failed run again does not close the drawer.
- `ClockStrip`/`use-clock-health.ts`: a failed look replaces the last good answer; the strip never says "running" unless the server just said so.
- `SystemJobsView`/`JobRow`: switching a job off and running a job both confirm; the clock strip is also above System jobs (inferred: the same OS clock drives the system jobs).
- `screen-kit.ts`: the fake server behind `fetch` filters by status, scope, trigger, search, mine, module and `from`, and pages with `has_more`.
- `builder-handoff.test.tsx`: replaces the builder module through `require.cache` before the screens load, so T2b's file is never read.

## Choices it made

- **Test fake:** the brief said to fake only the client module; it faked `fetch` instead (ES exports cannot be reassigned; a fetch fake also exercises the real client's query building and error mapping; the existing Approvals screen test fakes at that layer).
- **Module screens:** `listAutomationRuns` has no module filter (read in source: `AutomationRunController::index` passes only `automation_id, status, from, to, page, limit`), so it filters on the client.
- **Styles:** imports class strings only (`CHIP_BASE`, `chipClass`, `NOTE_TONE`) from `lib/workflows/tones`; no data types from the older engine.
- **List vs menu:** "Run now" is the one button on a row; Edit, Pause/Start again and Archive are in a menu and all are in the drawer.
- **Confirmations:** pause, archive, cancel, try again each ask first.
- **Extras beyond the brief, kept small:** "Go back to the shipped schedule" (server's existing `reset`); a screen-reader-only `h2` on the Workflows and History views; a "More filters" disclosure on phones.
- **Files location:** tab bodies are in `engine/` as the brief says. CONTRACT section 13 names `_automations/`.

## Needs from the lead

1. **Tabs:** register a History tab with id `history` in `lib/platform/workflow-tabs.ts` (the constant is `HISTORY_TAB_ID` in `lib/automation/links.ts`; change that one line for another id). Mount `WorkflowsTab` and `HistoryTab` with `{ moduleKey }` and `SystemJobsTab` with no props, from `app/platform-services/workflow/engine/`. They read the address, so they need the Suspense the page already has. The System jobs tab id is the lead's; the links keep whatever `tab` is in the address.
2. **Run list module filter:** add `module?: string` to `AutomationRunFilters` in `lib/platform/automations.ts`; make `AutomationQuery::runs` filter `a.module` and `AutomationRunController::index` accept `module`; then remove the `keep` filter and the extra-page loop in `use-run-history.ts`.
3. **No "may create" flag** in the list payload, so New workflow is always drawn; a view-only person finds out on save. Add something like `can_create` if it should be hidden.
4. **Organisation zone:** History reads the whole catalogue (`GET /automations/registry`) only for `timezone`; a lighter source (a `zone` on the runs page) would be cheaper.
5. **Server details (T3's files):** `SchedulerController::index` rebuilds `summary` when `?module=` is set and leaves out `held` (the types treat it as optional); `can_retry` is true for a failed run of a workflow that is switched off and the server then answers 409 (its sentence is shown); `held_reason` contains environment-file instructions (`SCHEDULER_HOLD`, the configuration cache, `php artisan`) which are shown to administrators as written in a muted paragraph.
6. **Paths:** CONTRACT section 11 names `components/domain/automation/AutomationsPanel.tsx`; the real one is `components/domain/automation/panel/AutomationsPanel.tsx` (hosts import from there, or add a one-line re-export). AGENT-RULES section 1 lists `app/platform-services/workflow/WorkflowTabs.tsx`; the file is actually `app/platform-services/workflow/_components/WorkflowTabs.tsx`.
7. **Browser pass (nothing was rendered):** check at 1440, 1024 and 390 px: toolbar and "More filters" on a phone and row wrapping; real Radix drawer, menu and confirm nesting (jsdom only so far); 40 px targets (class-level only, and the shared drawer's close X is not 40 px); dark mode; the `[content-visibility:auto]` rows in lists over 50; the "Details" panels (they rely on the `hidden` attribute); real keyboard use; `?module=` on the Schedules route; the search box has an `aria-label` but no visible label text (it uses the existing `ListSearch`).

## Not done, and surprises

Not done: the mutation pass, browser checks, a full manual Unslop audit, the whole-project tsc after the tests were written. Surprises: `last_run_at` on system jobs is a zoneless database string, not ISO; the system jobs' "zone" is the application's, not the organisation's; pausing sets `paused_reason` to "Paused by hand."; `crypto.randomUUID` does not exist on plain-http pages, so `keys.ts` falls back to random bytes; the explorer's report places the existing screens under `_components/`, which the brief omitted.

## Unslop tells (grep over the panel and logic folders; the rest read in source)

Gradients, glows, coloured tints, hex colours, status colour as text: clean (the shared `ErrorState`, `EmptyState` and `Skeleton` primitives use tints, dashed borders and a pulse; kept as shared primitives with `motion-reduce:animate-none` on skeletons). Type: weights only 400 and 500; no uppercase, tracking or italic; small text 12 px with `tabular-nums` on fact lines. Icons: one set (lucide), 16 px, stroke 1.5, all `aria-hidden`, no emoji. Spacing: only the 4 px scale plus `mt-0.5` nudges. Copy: no exclamation marks or hype words, sentence case, and the rendered text of the tab, history and System jobs screens is tested against the banned-word list (the one exception is the server's own release sentence for a hold). Components: chips stay pills because that is the page's existing chip look; status is always a word plus an icon. Motion: no `transition-all`, scale or bounce; `animate-spin` only on busy icons with `motion-reduce:animate-none`. Not checked: the "template check" and a rendered review. Rules applied from impeccable (Operate mode and craft floor) and web-design-guidelines are listed in the agent's own report; Title Case was deliberately not applied (the product and Unslop use sentence case).
