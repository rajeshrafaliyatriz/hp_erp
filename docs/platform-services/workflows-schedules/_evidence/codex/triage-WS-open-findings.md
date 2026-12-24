# Triage of the open findings: first pass by Claude, 16 Dec 2026 (Card 1)

Method: for each open finding the register's claim (`00-PROGRESS.md` section 5), then ONE read-only re-check today, tagged. `verified` = I ran it and saw the output (read-only SELECTs open with `SET SESSION TRANSACTION READ ONLY`); `read in source` = I read the code that runs; `unverified today` = carried from the register, not re-checked. Classes: **A** small, safe, in our files; **B** needs the owner (business meaning, a server person, a shared or other module's logic); **C** another session's area. Outputs saved beside this file or in `_evidence/db/`: `triage_counts_output_20261216.txt`, `live_clock_look_output_20261216.txt`, `clock_cadence_output_20261216.txt`.

**Codex: your Card 1 is to re-check three rows of your own choice (one A, one B, one C), correct what you find, then ask the owner the B questions (end of this file).**

## What changed since the register was written (read this first)

1. **The live clock exists.** db3 shows host `lms.triz.co.in` with 36 heartbeat ticks and 490 task-ledger rows in 24 hours, 474 `ok` and 20 `skipped`, none left open. [verified, read-only, 16 Dec]. The register (14 Dec) and my own report to the owner earlier today said there was no cron on live: **that is out of date.**
2. **But it fires every 30 minutes, not every minute.** The last 36 `automations:tick` rows sit at :00 and :30 exactly, from 15 Dec 14:00 UTC to 16 Dec 06:30 UTC, all `ok` (the 13:34 and 07:29 rows are the earlier manual runs). The engine schedules the tick `everyMinute()` (`routes/console.php:534`) and the runbook says `* * * * *` and about 1,440 ticks a day. New finding **WS-083**.
3. **Events without a delivery: live 0 of 2,810** (the register said 31%); dev 3,308 of 7,812 (42%; dev has no clock).

## The table

| id | claim in the register | re-check today | tag | class | proposed fix or question |
|---|---|---|---|---|---|
| WS-001 (Critical) | No clock proven on any host | Live: heartbeat 36 ticks, ledger rows every 30 min since 15 Dec 14:00 UTC, all ok. Dev (laptops): no scheduled task (unchanged; not re-run today) | verified (live) / unverified today (dev) | B | Close for live; dev needs no clock. The cadence problem is WS-083. The owner confirms. |
| **WS-083 (new, Medium)** | Live clock fires every 30 minutes; the engine and the runbook expect every minute | Gaps between the last 36 `automations:tick` rows: median 30 min (`clock_cadence_output_20261216.txt`); `routes/console.php:534` `everyMinute()`; runbook line 14 `* * * * *`; the materialiser's default `fire_once` fires ONE run for the most recent due slot if it is at most `misfire_grace_min` late, else records `missed` (`ScheduleMaterializer.php:27-28,95`) | verified + read in source | B | A schedule at 09:15 fires at the 09:30 tick (up to 30 min late) or is recorded `missed` if its grace is shorter; an event-started run waits up to 30 min; an approval notice arrives up to 30 min late. Question for the owner: change the server cron to every minute (a server person), unless 30 minutes was chosen on purpose for load. |
| WS-002 (High) | No queue worker; 8 `documents` jobs waiting since 6 Oct, never attempted | dev: 8 jobs, 0 attempted, oldest 2026-10-06 14:12:28; failed_jobs 2. db3: 8 jobs, 0 attempted, oldest 2026-10-06 14:12:28; failed_jobs 0 | verified | B | Either someone runs `queue:work`, or the jobs are obsolete (the Document Library pipeline extracts inline at upload, per the project notes) and are removed. Removing rows is the owner's word. |
| WS-003 (High) | 40% of dev events and 31% of live events have no delivery row | dev 3,308 of 7,812 without delivery; **db3 0 of 2,810**. (`g2g_event_delivery` has no `created_at`; use `SHOW COLUMNS`.) The "GTM run in `retry_wait` since 22 Oct" was not re-checked | verified / unverified today (the GTM run) | B | Close for live; dev has no clock, so no consumers run. The owner confirms. |
| WS-004 (Medium) | Ledger rows never closed (25 of 235 on dev); comment; no pruning | dev: 25 rows with `status` NULL (the Windows background tasks) and 0 `running` for over a day; db3: 0 NULL (474 ok, 20 skipped). The comment was fixed in `2d5cd054` (register) | verified | B | Close for live. Dev's 25 old rows are history; changing them is a data change, not needed. Pruning of the ledger is not built: say so in the closing note. |
| WS-010 (High) | A tenant cannot create a schedule; 2 of 25 tasks retimeable; only `leave.escalate` reads the override | The new engine lets a tenant create a schedule as a workflow trigger (`g2g_automation_schedule`, `ScheduleMaterializer`); the old override table is still read by 6 files (display, reliability detector, listener, registry, controller, reader) | read in source | B | Closed by design for tenants; the residual is the 2 retimeable system jobs. The owner accepts. |
| WS-016 (Medium) | Time zones: `org.timezone` has no reader; about 11 "is it due" implementations | The new engine reads the organisation zone (`RunExecutor.php:471` `TenantSettings::get(..., 'org.timezone'`) and every schedule stores its own IANA zone (`ScheduleMaterializer.php:178`); the 11 older implementations are left by decision | read in source | B | Closed for the engine; the older implementations stay by decision. The owner accepts. |
| WS-030 (Medium) | GTM `handleEvent` treats any `QueryException` as "already handled" | `app/Domain/Gtm/Workflows/WorkflowEngine.php:89` still `catch (QueryException $e)` | read in source | C (B) | A small safe fix exists (treat only a duplicate-key error, SQLSTATE 23000 / 1062, as handled; rethrow the rest), but the file belongs to the agentic CRM effort: `docs/agentic-crm/SESSION-RULES.md` and its log apply, and the owner's word is needed. |
| WS-031 (Medium) | "Workflows never send e-mail" is false (`email_quote`, `start_lead_followup`) | Both names still exist (`WorkflowActions.php`, `WorkflowCatalog.php`, `LeadAutomationPresets.php`) | read in source | C | GTM keeps its two e-mail actions by decision (the GTM executor never moves). A wording correction only. |
| WS-040 (Medium) | Department Process / Add Process: parser tags do nothing, notification steps send nothing, `wait_delay` can hang, no rights gate | `git log -- app/Domain/Process` is empty: the Process Builder session has not committed its engine | read in source (git) | C | The Process Builder session owns it. Nothing to do here. |
| WS-050 (Low) | `POST /events/replay` writes behind a view-only gate and contradicts a comment | `routes/platform.php:114` `Route::post('/events/replay', ...)` still sits beside the comment at `:94-96` "There is deliberately no replay, redrive or publish route" | read in source | **A** | Move the route behind the edit (or admin) gate and correct the comment. Failing test first: a view-only token gets 403; an editor gets the controller's own refusal for a reactor. `routes/platform.php` carries the Process Builder's uncommitted `require` line: commit with the "HEAD plus my hunks" override. |
| WS-060 (Medium) | Three condition grammars; eight workflow-shaped structures; personal/team/department scopes nowhere | The structures stay by decision (adapters; S3 to S5 closed). Whether the engine's scopes are all reachable from the screens was not re-checked today | unverified today | B | Closed by design for the grammars (the owner accepts); Codex verifies the scopes in `Policy/Visibility.php` and `ScopeAuthority.php` and in a browser. |
| WS-078 (Medium) | "Run now" on `readiness:recompute` adds one to the sustained-period counter on every press | `app/Services/Readiness/ReadinessGateRecomputer.php:175` is still `$passes = $value >= $spec['enable'] ? $passes + 1 : 0;`: three presses in a day count as three days | read in source | B | Readiness logic belongs to another module. Options: count one pass per calendar day; or switch off "Run now" for this task; or leave. Recommended: one pass per day (a failing test: three recomputes on one day give one pass). The owner decides. |
| WS-079 (Low) | `SchedulerController::save()` re-enables a task when `disabled` is omitted; `--tenant=abc` becomes tenant 0; two simultaneous Run-now presses are not locked | `SchedulerController.php` (~line 178) still has `'disabled' => $request->boolean('disabled')`: an omitted key means `false`. The other two parts not re-checked | read in source (first part) | **A** (first), B (rest) | 079a: touch `disabled` only when the key is present; failing test: a save without `disabled` keeps a disabled task disabled. 079b (`--tenant=abc`) is the readiness command's: B. 079c (no lock on two presses): A with a cache lock and a test. |
| WS-080 (Low) | The preview and the switch-on accept a course id that does not exist; the run then fails with a clear sentence | `LmsProvider.php`: no existence check at validation time (grep: none); only an API caller can hit it | read in source | **A** | **Fixed 18 Dec 2026, Card 2:** the service validation path now checks the non-deleted course in the caller's organisation; the run-time sentence remains. |
| WS-081 (Low, new 16 Dec) | The Close X of every `Sheet` drawer is 16 x 16 px at 390 px (`components/ui/sheet.tsx`, shared by the whole product) | Measured in the browser pass of 16 Dec (`_evidence/browser/wf_pass_13_*`); Cancel and Escape exist | verified (browser) | B | Card 9c: enlarge the clickable area to 40 px without changing the look. A shared primitive: the owner's word. |

(WS-082, the onboarding race, is FIXED: `695dec63` plus the lease fix `3fd6651e`.)

## Questions for the owner (B items), in the order of weight

1. **WS-083:** the live clock fires every 30 minutes; the engine expects every minute. Change the cron to every minute? (A server person does it; recommended unless 30 minutes was deliberate.)
2. **WS-002:** 8 waiting `documents` jobs since 6 Oct on dev and live: start a queue worker, or confirm they are obsolete and may be removed?
3. **WS-078:** should "Run now" on `readiness:recompute` count as a day? (Recommended: one pass per calendar day.)
4. **WS-081:** enlarge the drawer Close X's clickable area to 40 px (shared file)?
5. **Accept as closed:** WS-001 (live), WS-003 (live), WS-004 (live), WS-010, WS-016, WS-060 (grammars)?
6. **WS-030:** may a small fix go into the GTM engine under the agentic CRM log rules?

Still to do by the A-class (Card 2): none of the A-class findings in this triage list remain; WS-050, WS-079a, WS-079c and WS-080 are resolved below. WS-079b remains a B decision.

## Codex recheck — 18 Dec 2026

The three required Card 1 source/history rechecks are recorded in `card1-recheck-20261218.md`.

- **WS-050 (A):** [verified] `routes/platform.php` still places `POST /events/replay` inside `platformright:/platform-services/event-bus,view`, while the adjacent comment says there is deliberately no replay route. The A classification and smallest fix remain unchanged; no code was changed.
- **WS-083 (B):** [verified in source; prior live evidence] `automations:tick` still uses `everyMinute()` and the runbook still specifies `* * * * *`; the last read-only db3 cadence evidence remains the 30-minute `:00`/`:30` pattern. This still needs the server person/owner decision; no server change was made.
- **WS-040 (C):** [verified] `git log --oneline -3 -- app/Domain/Process` now returns `bf28467d Process Builder: finish verified backend, evidence and Gujarati documents`. The old empty-log claim is stale, but Process Builder remains another session's area. Card 8's commit prerequisite is no longer blocked; its request/contract still must be read before integration.

## WS-050 resolution — 18 Dec 2026

- **Status: fixed** [verified]: the route test now proves a view-only token receives 403 and an editor reaches the controller's 422 reactor refusal. The route comment was corrected at the same time.
- **Mutation: QR-106** [verified]: changing the `edit` gate back to `view` was caught; the harness restored every file byte-for-byte. Full output is in `card2-ws050-20261218.md` and the mutation result files.

## WS-079a resolution — 18 Dec 2026

- **Status: fixed** [verified]: `SchedulerController::save()` now changes `disabled` only when the request contains that key. A save without `disabled` preserves an existing disabled override; a new row uses the database default `false`.
- **Mutation: QR-107** [verified]: forcing the guard to run on every save was caught by the new feature test, and the harness restored every file byte-for-byte. WS-079b and WS-079c remain open and untouched.

## WS-079c resolution — 18 Dec 2026

- **Status: fixed** [verified]: `SchedulerController::runNow()` now takes a cache lock keyed by the selected organisation and catalogue task key for the duration of the manual command. A second caller receives the same readable 422 conflict shape; the lock is released in `finally` after success or failure.
- **Mutation: QR-108** [verified]: disabling the lock guard was caught by `Ws012RunNowTest`, and the harness restored every file byte-for-byte. WS-079b remains open and untouched.

## WS-080 resolution — 18 Dec 2026

- **Status: fixed** [verified in source and tests]: `AutomationService::validateCourseReferences()` is called from create, draft update, activate, and preview. It checks `sub_std_map.id`, the authenticated tenant, and `deleted_at IS NULL`, and places a plain field-level sentence on `steps.<n>.params.course_id`.
- **Red/green** [verified]: the two new `ModuleProvidersTest` tests failed before the change and pass after it (`OK (2 tests, 6 assertions)`). The neighbour suite passes (`OK (49 tests, 423 assertions)`).
- **Mutation: QR-109** [verified]: replacing the new guard with `if (false)` was caught by both tests; the full automation baseline was `OK (629 tests, 2857 assertions)`, with `SURVIVED 0`, `INVALID 0`, and byte-for-byte restore. Evidence: `card2-ws080-20261218.md` and `results-20261218-QR109.txt/.json`.
