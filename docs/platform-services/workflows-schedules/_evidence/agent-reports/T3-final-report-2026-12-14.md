# T3 final report: defects in the EXISTING Scheduler and Approvals back end (hp_erp, branch Milan-2), 14 Dec 2026, at the safe stop

**Source and status of this file.** This is the text of the final report of the T3 sub-agent (a sub-agent of the lead session), saved so a new session can read it. It is **agent output**, not a first-hand test by the lead, with two exceptions the lead re-checked on 14 Dec 2026 at the safe stop: (1) the raw PHPUnit output file `_evidence/t3/t3_stop_v1.txt` shows `OK (304 tests, 4332 assertions)` with exit 0, written at 18:25:11; (2) in source, `WorkflowController::refusedWrite()` is called from store, update and destroy with the verbs add, edit, delete; `TaskRunLedger::start()` returns `?int` and `finish()` takes `?int $rowId`; `SchedulerController::runNow()` answers a held task and an already-running task with a plain 422 sentence. All nine changed PHP files pass `php -l`. **Nothing of T3's is committed.** The brief it worked to is `../briefs/T3-existing-controllers.md`.

## State of T3's files at the stop

Nothing is half-made. Every edit finished and all 15 files created or changed pass `php -l`. Nothing committed, staged, stashed, deleted, reverted or tidied. Production files last edited 18:08, tests 18:18.

Fresh verification, 18:23 to 18:25 IST: `bash D:/g2g-wpa1-work/phpunit-lock.sh --log-junit <scratch> tests/Feature/Platform <the 25 neighbour paths in _evidence/t3/t3_neighbours.txt>` gave **OK (304 tests, 4332 assertions), 0 failures**:
- new tests: **75 tests, 502 assertions** (WS-011 17/99, WS-012 13/87, WS-021 14/130, WS-022/023 16/95, WS-025 15/91);
- neighbours: **229 tests, 3830 assertions**, per-file counts identical to the baseline taken before any edit (`t3_baseline_counts.txt` vs `t3_after_counts.txt`: empty diff). Neighbours include ScheduleReaderHeldFieldsTest, SchedulerHardeningTest, SchedulerPreflightTest, TaskRunLedgerTest, MariaDb101SafetyTest, SchedulerReliabilityDetectorTest, the five Approval*Test, PlanApprovalTest, WorkspaceApprovalsTest, the GtmWorkflow*/Workflow* tests, TaskWorkflowDetector*, ConnectorOperationsReadinessTest, CustomProductReadinessTest.

## Files (all uncommitted)

Production (9), under `C:\Users\MILAN\Downloads\hp_erp\`:
`app/Http/Controllers/Platform/WorkflowController.php`, `app/Http/Controllers/Platform/SchedulerController.php`, `app/Services/Platform/ApprovalEngine.php`, `app/Services/Platform/WorkflowChainSelector.php`, `app/Services/Platform/TenantTaskSchedule.php`, `app/Services/Platform/ScheduleReader.php`, `app/Services/Platform/SchedulerGuards.php`, `app/Services/Platform/TaskRunLedger.php`, `app/Console/Commands/RecomputeReadinessGates.php`.

New tests (6) under `tests/Feature/Platform/`: `BuildsPlatformFixWorld.php` (helper), `Ws025ChainWriteGateTest.php`, `Ws022Ws023DeadOptionsTest.php`, `Ws021ChainVoidedTest.php`, `Ws012RunNowTest.php`, `Ws011ReadinessOverrideTest.php`.

Not touched: `EscalateOverdueApprovals.php`. (`AutomationController.php` and `app/Services/Platform/Integrations/{Sms,Smtp,Webhook}IntegrationTester.php` also show as modified in `git status`: `AutomationController.php` is the lead's; the three testers belong to another session.)

## What a reader could not guess

- Test helper: builds the REAL platform migrations on sqlite; `person($role, ['hrms' => ['view','edit']])` grants rights per module row; `withHeaders` is sticky on the test client, so a no-token call must come first; it flushes `RoleKey`'s static cache in tearDown.
- WorkflowController: `refusedWrite()` runs for add, edit and delete. **Administrators are not exempt.**
- ApprovalEngine / WorkflowChainSelector: `autoDecisionsEnabled()` is the one switch the sweep and the screen both ask; `chainFor()` takes optional subject arguments only for the audit event; `translateOneStep()` now returns a reason string where it returned null (the decision is unchanged).
- TaskRunLedger: `start()` returns the row id and `finish()` closes that row; manual runs now share the scheduled runs' key (the command name).
- ScheduleReader: `lastRuns($tenant)` hides other organisations' manual rows; reports `retimable`, `retime_note`, `override_time_ignored`.
- TenantTaskSchedule: `canBeRetimed()` judges the gaps between the next six runs (at most one hour = yes); `enabledTenants()` reads the switch and ignores the time.

## DONE AND VERIFIED (root cause / fix / proof)

**WS-025 (High): the approval-chain write gate was `view` on any module.**
- Root cause: a screen-level view gate was the only gate on chain writes (`routes/platform.php:161,197-199`); `store` derives the module from `flow_key` (`WorkflowController.php:258`); the client's `module` is read only by the route gate (`RequirePlatformRight.php:137`); update and destroy checked no right.
- Fix: `refusedWrite()` in store, update and destroy. The `?module=` in the request must be the point's own (blank means the point's own); the caller needs Add, Edit or Delete on that module's Platform Services row through `MenuRight::can`. 403 sentences: "Your role may not add approval chains for HRMS. An administrator can give it the Add right on Platform Services for HRMS." and "You are working in Learning here, but this approval belongs to HRMS. Open it from the HRMS screen." Another organisation's id still reads 404. Reads, preview and history are untouched.
- Proof: `Ws025ChainWriteGateTest` 15 tests. Red before the fix (`t3/t3_ws025_red.txt`, 15 tests, 12 failures): `Expected response status code [403] but received 201` (a view-only person, and an LMS-only person, created chains) and `[403] but received 200` for PUT and DELETE of another module's chain. Two of the 12 reds were T3's own test mistakes, corrected before the fix. Green after.

**WS-012 (Medium): Run now ignored holds, and its runs were invisible to "last run".**
- Root cause: Run now called the command directly with a different ledger key (`readiness.recompute`, dotted) from the scheduled runs (`readiness:recompute`) and a bare response (`SchedulerController.php:211,214,223`; reader joins on the command name `ScheduleReader.php:138-139`). Holds apply only through `skip()` on schedule entries.
- Fix: a held task answers 422 ("This task is on hold, so it was not run. <reason>. Whoever looks after the server has to release the hold; it cannot be released from this screen."); a task whose scheduled run holds the overlap lock answers 422 "already running"; the ledger row uses the command name and is closed by its own id; the response carries `command`, `label`, `sub_institute_id`; another organisation's manual run is not shown as your last run.
- Proof: `Ws012RunNowTest` 13 tests; red 10 failures (e.g. `[422] but received 200`; `Expected 'readiness:recompute', Actual 'readiness.recompute'`); green after, with positive controls.

**WS-022 and WS-023 (decision D6): dead approval options accepted on save.**
- Root cause: nothing defines `platform_services.auto_decisions_enabled` (`ApprovalEngine.php:436` reads it); `on_reject`, `notify_requester`, `allow_delegate` are read by nothing in `app/` (pinned by a scan test).
- Fix: `deadOptionProblem()` refuses `auto_approve`/`auto_reject` while `ApprovalEngine::autoDecisionsEnabled()` is off ("Step N: automatic approval is switched off for this system. Choose to escalate instead."); it follows the same switch the engine reads, so turning it on makes saving work again. It also refuses a NON-default `on_reject`, `notify_requester` or step `allow_delegate`, because the screen posts the defaults on every save (`g2gv0 lib/platform/workflow-approvals.ts:37,51,398-399`). Stored rows still load and run; steps are checked only when the request carries them, so renaming or deactivating an old chain still works.
- Proof: `Ws022Ws023DeadOptionsTest` 16 tests; red 8 failures + 1 error; green after. The hourly sweep's `DATE_SUB(... INTERVAL ... HOUR)` cannot run on sqlite, so `autoDecide` is exercised directly.

**WS-021 (High): analysis, characterisation and one audit event only. Behaviour unchanged.** Proof: `Ws021ChainVoidedTest` 14 tests (eight stored causes + unreadable/empty steps + the leave contrast green before and after; the event tests red before, green after; failure-safe: a down or missing event store changes no outcome).

**WS-004 detail:** the `TaskRunLedger` class comment now lists `ok` / `failed` / `skipped` / NULL and the key. Comment only.

## WS-021 analysis (the brief's explicit ask; lines are at HEAD)

- **Where:** `ApprovalEngine.php:63-78 chainFor` (`:67-69` no chain returns `[]` by design; `:73-75` a selected chain with unreadable or empty steps returns `[]`; `:77` `translateSteps(...) ?? []`); `openFor :100-102` returns `[]` and writes nothing; `WorkflowChainSelector.php:235-259` the first bad step logs `platform_chain.untranslatable` and returns null (`translateOneStep :266-332`, returns null at 291, 305, 315, 331, plus 240-242 for a non-array step).
- **Callers read `[]` as "no chain":** `TalentOfferController.php:182-190` (the offer is e-mailed at once), `MobilityTransferController.php:214-222` (the transfer completes), `OffboardingController.php:601-603`, `TaskStatusWriter.php:197`, `talent_jobpostingcontroller.php:289` (the posting goes live); `AttendanceRegularisationApiController.php:210` and `MappingReviewController.php:139` keep their old single-decision gate. Leave is NOT ungated (`LeaveApprovalWorkflow.php:235-254` falls back to the organisation's leave settings).
- **What is untranslatable:** a non-array step; an `approver_type` outside reporting_manager, department_head, role, user; a role that is blank or not in `RoleKey::ALL`; a user id that is not a positive whole number; a user with no ACTIVE `tbluser` row in this tenant (time-dependent: deactivating the person breaks a chain that was fine when saved); plus chain-level unreadable or empty steps.
- **Can the screen write one?** Yes (read in source): `validateChain` checks the type and that role/user steps name something, but not the role against `RoleKey::ALL` nor the user's existence, status or tenant.
- **Live today** (unverified by T3; from the lead's 14 Dec counts): two active leave chains fall back to leave settings; one draft offer chain governs nothing. No known live chain yields an ungated outcome through `ApprovalEngine`. **The three chains' steps still have to be read, read-only.**
- **Fail-closed design (NOT built):** (1) refuse a bad role or user at save; (2) `chainFor` throws a plain-sentence refusal when a chain governs but cannot be used, all seven callers must surface it, and the requisition `wouldApply` probe must throw before the posting row is written or a posting is stranded as `Requested` with no steps; (3) the console marks such a chain not in force with the reason (`translateStepsWithReason` is ready for it); (4) leave keeps its settings fallback, plus an audit call in `LeaveApprovalWorkflow::platformChainFor` (not T3's file). **Blast radius:** every submission at the seven points, for any organisation with an ACTIVE chain that cannot be honoured, becomes refused. Known count today: zero.
- **Event added:** `platform.approval.chain_voided`, recorded from `chainFor`. Tenant = `sub_institute_id`; entity is the record, or `platform_workflow` and the chain id when there is none; actor null; payload `flow_key`, `workflow_id`, `workflow_name`, `record_type`, `record_id`, `reason`, `effect`. Example reason: `Step 2 ("HR") cannot be used: it names the role "hr_manger", which this system does not have.` One event per voided passage, deliberately without an idempotency key (a busy task-approval chain would write one per completion until fixed).

## PARTIAL

- **WS-011: the OFF switch is honoured, a changed TIME is refused. The one deliberate deviation from the brief.** An automatic `readiness:recompute` pass leaves out organisations that switched it off; `--tenant=N` runs regardless, exactly as `leave:escalate --tenant` does (`LeaveApprovalWorkflow.php:918-932`). `save()` refuses a changed time for any task whose shipped schedule is less often than hourly ("This task runs at a fixed time for the whole installation, so its time cannot be changed for one organisation. You can switch it off or on for yours."). The reader reports `retimable`, `retime_note`, `override_time_ignored` and never shows a stale saved time as the effective one. **Why not "exactly like leave":** `dueTenants` looks back one hour; on a once-a-day 02:00 command it would skip an organisation that moved the time to 04:30 on every pass for ever (proved by `test_leaves_hourly_window_would_have_skipped_that_organisation_on_every_pass_for_ever`: `[]` at 02:00:04 on two consecutive days, `[2]` only at 04:30:04). The brief's "cron not due skips / due runs" tests therefore do not exist for readiness. Red: 6 failures + 4 errors; green after. **Live's one saved override (`readiness.recompute`) is untouched**; it keeps running as today and is no longer displayed as the time it runs.
- **WS-012:** (a)(b)(c) and the scheduled-overlap refusal are done. Not locked: two people pressing Run now at once. The overlap check reads the scheduler's cache lock and is tested only on the array cache (unverified on a real store).
- **WS-021:** only the audit event was asked for and it is done. The fail-closed behaviour is the lead's decision. Leave's own void is not audited. The `EventCatalogue` entry is the lead's.
- **WS-022:** the refusal is permanent until the config key exists; nothing in the repo can turn the switch on.
- **WS-025:** the controller gate is done. Not done: the per-verb route middleware, and the same view-only-write hole on `POST /scheduler/tasks` and `/scheduler/tasks/run` (`routes/platform.php:171-172`), which was outside the brief.
- **WS-004:** the class comment is fixed; the migration's own comment is a lead-only file.

## NOT STARTED

- Implementation of the WS-021 fail-closed design. Gating the Scheduler's `save()` and `runNow()` by verb. Mutation runs beyond the red-before-fix runs. Any front-end change.
- Pre-existing issues found and left alone: `SchedulerController::save()` re-enables a task when `disabled` is omitted (`:175`); `readiness:recompute --tenant=abc` becomes tenant 0 (leave refuses it, F-134); **Run now on readiness advances the sustained-period counter once per press** (`ReadinessGateRecomputer.php:175` adds one to `consecutive_passes`; `:202` opens the gate at `sustained_periods`; three presses in a day look like three days; read in source, not run).

## Needs from the lead

1. **Decide before this ships (WS-025).** The module rows were seeded View-only (`2026_09_29_100000`); only the CRM row gives administrators all four (`2026_11_23_080000`). If live administrators' rows are view-only they get a plain 403 on create, edit and delete of chains until the ticks are given. Read-only check:
   ```sql
   SELECT m.access_link, p.id, p.name, p.role_key, r.sub_institute_id, r.can_view, r.can_add, r.can_edit, r.can_delete
   FROM tblmenumaster_g2g m JOIN tblgroupwise_rights_g2g r ON r.menu_id = m.id JOIN tbluserprofilemaster p ON p.id = r.profile_id
   WHERE m.access_link LIKE '/platform-services/workflow?module=%' ORDER BY m.access_link, p.id;
   ```
2. `config/platform_services.php`: add `'auto_decisions_enabled' => (bool) env('G2G_PLATFORM_AUTO_DECIDE', false),` (name is the lead's choice). Today nothing defines it.
3. `app/Services/Events/EventCatalogue.php`: after `platform.scheduler.task_run_failed` add `'platform.approval.chain_voided' => ['AuditLogProjector' => self::PROJECTOR],`.
4. `routes/platform.php` (optional, since the controller already closes WS-025): `POST /workflow` with `platformright:...?module={module},add`, `PUT` with `edit`, `DELETE` with `delete`; the same for `/scheduler/tasks` and `/scheduler/tasks/run`, with `edit`.
5. The `g2g_platform_task_runs` migration comment: "ok | failed" should also list `skipped`.
6. Tell the screens agent (T2a): new task-line fields `retimable`, `retime_note`, `override_time_ignored`; new Run now result fields `command`, `label`, `sub_institute_id`; `last_run_status` can be `'skipped'` (and `'open'` per the ledger), `scheduler.ts` typed only `'ok'|'failed'`; show the 422/403 sentences verbatim; the Approvals tab still offers `auto_approve`/`auto_reject` and the delegate tick, and will now see the refusals.
7. The WS-021 decisions above.

## Things to know

- Behaviour that changes on deploy (complete, not half-made): WS-025 403s as in Needs 1; the Approvals tab's refusals; Run now refusing held or running tasks; the readiness time refusal.
- Manual runs are now written under the command name, so they count in the reliability detector's per-task health for that organisation; the old dotted-key ghost task disappears from it. On the Windows dev laptops, where `schedule:finish` never reports, a background task's stuck lock makes Run now say "already running" until its expiry (only `leave.escalate` is a background task among the two tenant-scoped ones, and it is held by default).
- Other sessions' changes were in the tree for every run: `EventRecorder` audit enrichment, `MenuRight`, `EnforceMenuRights` (shadow). T3's event passes through the enrichment unchanged.
- The shared phpunit lock was held back-to-back by another track for about 25 minutes.
