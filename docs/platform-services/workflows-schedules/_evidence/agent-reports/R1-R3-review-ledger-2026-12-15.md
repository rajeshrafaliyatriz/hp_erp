# Front-end review ledger, 15 Dec 2026 (R1, R2, R3 reports, condensed, with the lead's decision per finding)

Three read-only reviewers read the whole front end that two agents wrote on 14 Dec (never rendered in a browser). R1: screens, typed client, old scheduler page (22 panel files, 3 engine pages, `lib/platform/automations.ts`, the page diff). R2: pure logic and its tests in `lib/automation/` (19 files, 23 test files). R3: the builder (20 components, 31 `lib` files). None of them changed anything. They are agent output; the lead verified, in source, R1-01, R1-02, R1-03, R1-04, R1-07 (all true) and checked the file coverage numbers against the disk. Everything else below is **agent-reported** until the fix that addresses it has a test that was red first.

**What the reviewers confirmed was right (the contract, read against the PHP):** all 16 client calls match `routes/platform.php` (verb, path, body keys); the envelope and the 401/403/404/409/422 shapes; every field of the row, the detail, the run, the step, the clock and the scheduler task; the six request bodies the builder makes (once-only, weekly Mon/Wed, monthly last Friday, yearly 29 Feb, event with a condition, department with wait and task) are accepted by the real validator (`ScheduleRule::fromArray` run in PHP); every key of a 422 map is mapped to a control; no browser-zone time anywhere; no `dangerouslySetInnerHTML`; no fetch loop; the 13 old `tsc` errors are not in these files. **No blocker against the real server except R3-01.**

Legend for "Decision": **S** = fixed on the server by the lead (done, test first, mutation-proved); **F1 / F2 / F3** = assigned to a front-end fix track (see `briefs/F-front-end-fixes.md`); **OWNER** = a decision for the owner; **LATER** = recorded, not done now.

## Server-side findings (the lead, done today, each red first, each mutation-proved QR-1..QR-12)
| Id | Finding | Decision |
|---|---|---|
| R1-03 | A waiting step printed "Waiting until 2026-12-18 10:30 UTC." (raw UTC) | **S** `RunPresenter` now says "Waiting until {label in the organisation's zone}." |
| R1-04 | `can_cancel` / `can_retry` ignored the person's right and the workflow's state, so the buttons were refused (403 / 409) | **S** `AutomationService::runAbilities` + `AutomationQuery`: both flags now also need the right, and retry needs the workflow switched on |
| R1-07, R2-13 | "It will start at the next clock tick." ("tick" is banned) | **S** "It will start within a minute." |
| R1-02, R2-05 | The clock strip showed the server's host name and raw exception text (can name tables and queries) to every person who may open Workflows, including ordinary employees | **S** `health`: a non-administrator gets "Server N" and "It reported a problem."; an administrator still reads the real text |
| R3-01 (server half), R3-?, T2b item 1 | No `scope_ref` in a row or the detail | **S** both send `scope_ref` (department or role id, manager or person id, 0 for the whole organisation) |
| T2a item 2 | No `module` filter on runs | **S** `GET /runs?module=` (the workflow's own module) |
| T2a item 4 | History fetched the whole catalogue only for the zone | **S** the page of runs carries `zone` |
| R2-06, R2-07, R2-08 | "How long ago" and "was due and did not start" were measured against the visitor's computer clock | **S (half)** list, runs and health carry `now` (the server's clock). The front end must use it: F1, F2 with `lib/automation/server-clock.ts` |
| R3-03 | The preview said "Nothing is missing. It is ready to be switched on" for a once-only reminder whose time had passed; switching on then refused with 422 `trigger.rule` | **S** the preview now reports `problems['trigger.rule']` with the same sentence as the switch-on |
| WS-025 side | live rights read-only query run (see handover) | **OWNER**, below |

## R1 (screens and client)
| Id | Sev | Finding (location) | Decision |
|---|---|---|---|
| R1-01 | medium | "Edit schedule" is offered for a job whose time the (uncommitted, WS-011) server now refuses to change (`JobRow.tsx:52,105-107`, `ScheduleEditor.tsx`, `lib/platform/scheduler.ts` lacks `retimable`, `retime_note`, `override_time_ignored`); a test (`system-jobs.test.tsx:220-229`) certifies the contradiction. Verified by grep: nothing in g2gv0 uses the three fields | **F1** |
| R1-05 | medium | After any action the list reloads from page 1 only (`use-workflow-list.ts:92,99-102`): after "Show more" twice the list collapses and the open drawer and notice vanish; with the "On" chip active, pausing from the drawer removes the row and the drawer | **F2** |
| R1-06 | medium | The System jobs writes (`POST /scheduler/tasks`, `/tasks/run`) are gated by View, not administrator, against CONTRACT and the tab's own text "Only administrators see this" (`routes/platform.php:170-172`) | **OWNER** (with WS-025 and the Scheduler write gates) |
| R1-08 | low | A refused action (404/409) leaves a stale row until Refresh (`use-workflow-actions.ts:97,117,133,154`) | **F2** reload on 404 and 409 |
| R1-09 | low | The clock strip appends "Scheduled workflows may not be starting." to every failure including a 403; polling continues after a 401 (`ClockStrip.tsx:38`, `use-clock-health.ts`) | **F1** |
| R1-10 | low | History fetches the whole registry only for the zone (`use-org-zone.ts:21`); the quick range `from` is fixed when chosen (`HistoryView.tsx:56`) so "Today" is yesterday after midnight | **F2** use the runs page `zone`; recompute the range on refresh |
| R1-11 | low | Targets 32 px from 640 px up; dangling `aria-labelledby` in the module-narrowed System jobs (`SystemJobsView.tsx:233`); heading h2 to h4 (`JobRow.tsx:58`); accessible name "Run now: X" while visible text is "Working…"; "Save schedule" disabled with no reason (`ScheduleEditor.tsx:94`); `border-amber-500` hard-coded in `lib/workflows/tones.ts:49` (not a slice file) | **F1** (SystemJobsView, JobRow, ScheduleEditor), **F2** (WorkflowRow); targets and tones: **LATER** (product convention; browser pass decides) |
| R1-12 | low | System jobs details print the raw 5-field expression and command name (behind a disclosure) (`JobRow.tsx:156-165`, `jobs.ts:17-19`) | **LATER** (administrator-leaning, behind a disclosure) |
| R1-13 | low | A kept Run-now key can swallow a later deliberate run (`use-workflow-actions.ts`) | **F2** drop the kept key after a bounded time or after any answer |
| Q1 | open | The row menu opens a confirm Dialog from `DropdownMenuItem onSelect` (Radix pointer-events / focus pattern) | **browser pass** |

## R2 (pure logic and its tests)
| Id | Sev | Finding (location) | Decision |
|---|---|---|---|
| R2-01 | high if T3 ships | Same as R1-01 | **F1** |
| R2-02 | medium | A job that started and never reported finishing reads "Last run: Ran" (`jobs.ts:68-69`): the server never sends status `open`; the real row is `last_run_status: null` with `available.last_run: true`; tests use a shape no server sends | **F1** |
| R2-03 | medium | `errorInfo` shows the short field error ("On hold.", "Already running.", "Not configurable per organisation.") instead of the server's explanation for system-job refusals (`errors.ts:35-36`); the test passes because the fake defaults `errors` to `{}` | **F1** |
| R2-04 | medium | A held job's jargon sentence (environment-file instructions) is printed twice (`JobRow.tsx:59` and `:77-80`); the headline says "until an administrator releases it" but the server says it cannot be released from this screen | **F1** |
| R2-05 | medium | Same as R1-02 | **S** (server) + **F1** (the front end must not assume the text) |
| R2-06 | medium | Clock Details lines use the browser's clock and a hard-coded UTC day (`clock-words.ts:20,25,33`) | **F1** use `now` and the organisation's zone |
| R2-07 | medium | A PC clock more than 5 minutes fast shows "Was due … and has not started" for a healthy workflow (`rows.ts:44`) | **F2** use the server's `now` |
| R2-08 | low | The poller can stall for an hour if the clock steps back (`use-clock-health.ts:49`, `poller.ts`) | **F1** `performance.now()` |
| R2-09 | low | A finished schedule says "No upcoming time could be worked out" (`rows.ts:82`, `WorkflowDrawer.tsx:152`); the server sends `schedule.finished` | **F2** |
| R2-10 | low | The archive question says "Any run that has not started is cancelled"; the server also cancels runs waiting on a later step (`questions.ts:39`) | **F2** |
| R2-11 | low | `jobScheduleWords` falls back to the server sentence for shapes the front end refused ("Daily at 25:00", "Every 7 minutes" for `*/7`) (`jobs.ts:30-35`) | **F1** |
| R2-12 | low | `relativePast`: a time a week in the future reads "just now"; on a 25-hour day "yesterday" is wrong (`time.ts:225,231-232`) | **F2** |
| R2-14 | low | "this week" is a rolling 7×24 h (`words.ts:46`) | **F2** "in the last 7 days" |
| R2-15 | low | `mergeRunSources` keeps the first-seen copy of a duplicate run, not the freshest (`merge-runs.ts:46-49`) | **F2** |
| R2-16 | low | The module-narrowed summary has no `held` count (server omits it) | **F1** count on the client |
| R2-?(links) | info | `links.test.ts:33` is a tautology: `lib/platform/workflow-tabs.ts` has no `history` tab yet | **wiring** (the lead) |

## R3 (the builder)
| Id | Sev | Finding (location) | Decision |
|---|---|---|---|
| R3-01 | **blocker (narrow)** | A department or role workflow can be neither saved nor tried once it exists: the server sent no `scope_ref`, `draft.ts:192` sets it null, `localProblems` (`draft.ts:386-388`) files "Choose the department.", `AutomationBuilder.tsx:290-295` returns before sending, and `who-section.tsx:74` draws no picker when editing. Verified by a scratch test: 0 PUTs | **S** (server sends `scope_ref` now) + **F3** read it, and skip the rule when editing (update ignores the scope) |
| R3-02 | medium | After the first save the scope can still be changed, but the server ignores it (`AutomationBuilder.tsx:183`: `scopeLocked` lacks `savedId !== null`) | **F3** |
| R3-03 | medium | The preview did not predict the "no time left in the future" refusal | **S** server now reports it; **F3** make sure the panel shows it and "Save and switch on" is held |
| R3-04 | medium | "Save as draft" is blocked by problems the server accepts in a draft (`AutomationBuilder.tsx:290-295`, `draft.ts:381-398`): an empty Wait amount, an end date left empty, 30 February, catch-up with skip. Verified: 0 POSTs | **F3** for mode `draft` block only `name`, `description`, `scope_ref` |
| R3-05 | low-medium | A read-only viewer still POSTs a preview (`AutomationBuilder.tsx:188`) and sees a 403 sentence | **F3** |
| R3-06 | low | A workflow filed under one module cannot gain a step of another: "…has to be filed under Several modules" with no control to change it (`AutomationService.php:487-492`; `errors.ts:124-125`) | **OWNER/LATER** (server could widen the module on update; changes which module screen lists it) |
| R3-07 | low | Lost-response double-create (no idempotency key on create) | **LATER** |
| R3-08 | low | Escape does not return focus to the picker button (`choice-picker.tsx:263-267`) | **F3** |
| R3-09 | low | `beforeunload` guard sets `preventDefault()` only (Safari wants `returnValue = ''`) (`AutomationBuilder.tsx:258`) | **F3** |
| R3-10 | low | `{{today}}` braces visible in help text and boxes (`param-field.tsx:58`, `facts.ts:80`) | **OWNER/LATER** (it is the server's own syntax) |
| R3-11 | low | The sentence under an event says "once for each person it happens to" for personal/team/department/role workflows, where the engine matches only people inside the scope (`when-section.tsx:60`) | **F3** |
| R3-12 | low | Targets under 40 px from 640 px up | **LATER** (convention; browser pass) |
| R3-13 | low | A yes/no condition left on "Choose yes or no…" is sent as `false` (`conditions.ts:84`) | **F3** |
| R3-14 | low | The range hint is hidden when a parameter has help text (`param-field.tsx:117`) | **F3** |
| R3-15 | low | Two problems with no control to land on (`settings.misfire_grace_min`, an unknown kept parameter) | **F3** |
| R3-16 | low | A 401 shows the raw "Unauthenticated." | **F3** |
| Q2 | info | `PUT /{id}` has no version check: two editors overwrite each other silently | **OWNER/LATER** |
| Q3 | info | `registry.scopes` is the same for every caller; the builder relies on each host passing `allowedScopes` | **wiring** (check each host) |

## Weakest tests (the fix tracks must replace these with real ones; the mutation pass then checks)
R1: `lib/platform/automations.test.ts` covers only `fieldErrorsOf` (no call's verb/path/body is asserted); `system-jobs.test.tsx:220-229` certifies the retime contradiction; clock tests never use the real `last_error` shape; the fake server in `screen-kit.ts:112-135` ties `can_cancel`/`can_retry` to nothing and always answers `created: true`; `panel.test.tsx:52-61,110-116` test scaffolds, not the panel.
R2: `system-jobs.test.tsx:321` (the fake defaults `errors` to `{}`); `jobs.test.ts:88-96` and `system-jobs.test.tsx:124` use a ledger row no server sends; `links.test.ts:33` tautology; `clock-strip.test.tsx:67` checks its own constant; `builder-handoff.test.tsx` tests a stub; `grouping.test.ts:19` and the `time.test.ts` "same wherever the machine is" set `TZ` which the code never reads; banned-word tests use fixtures that never contain "UTC" or "tick".
R3: `builder-save.test.tsx:154` (double press: proves the button is disabled, not that a second POST cannot happen), `:59` (`>=` always true), `builder-parts.test.tsx:455` (invented templates), `builder-start.test.tsx:148` / `draft.test.ts:128` (fixture had `scope_ref`, which hid R3-01), the "40 pixels" tests (they match the class string). **The builder's fake registry was invented**: fixed by `lib/automation/builder/real-registry.fixture.json`, captured from the real engine on 15 Dec.
One flaky test seen on the lead's loaded run: `builder-schedule.test.tsx:299` ("asks once, after a pause…", real 500 ms debounce; passes alone 3 of 3): **F3** must make it deterministic.
