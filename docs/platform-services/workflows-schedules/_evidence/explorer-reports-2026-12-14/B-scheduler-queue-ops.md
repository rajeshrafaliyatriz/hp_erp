# Explorer B: scheduler, queue, ops evidence, other "is it due" logic, time zones, tests (14 Dec 2026)

**Status: AGENT-READ**, with the spot-checks listed at the end. Tags: [S] read in source (repo, vendor or a named Docs file), [I] inferred. Line numbers from the working tree on Milan-2.

## Bottom lines (agent)

- The schedule is code, not data. `routes/console.php` registers 25 tasks. A tenant can retime only 2 of them, and only 1 of those is ever read when a task runs. [S]
- No document shows a clock ticking on any host. The latest dated check (9 Dec) found no `schedule:run` cron on live. [S]
- The queue defaults to `database`, and nothing in the repo starts a standing worker. [S]
- About 11 separate "is it due" implementations; they share no engine and no time zone convention. [S]
- No test touches the scheduler save/run API, the per-tenant override, or the platform workflow engine. [S]

## 1. Scheduler side

**Routes and gate.** `routes/platform.php:128-130`: GET and POST `/scheduler/tasks`, POST `/scheduler/tasks/run`, inside the group gated by `platformright:/platform-services/workflow?module={module},view` (:119). A `view` right is enough to write and to run. The tenant comes from the token scope, not from input. [S]

**save** (`SchedulerController.php:87-153`) [S]
- `task_key` must be in the catalogue (:94) and `tenant_scoped` (:100), otherwise 422.
- `reset` deletes the row (:118-125). Otherwise `cronFields()` (:265-299) merges the five cron fields and checks them with a regex only (:291); the row is upserted into `g2g_platform_scheduled_tasks` (:133-144).
- `disabled` is not merged, so omitting it re-enables the task (:139). `created_at` is rewritten on every save (:142).
- No audit event is written. Only `runNow` emits one, and only on failure (:225-239).
- No range check: `99 * * * *` passes the regex. The cron library throws on invalid values (vendor `CronExpression.php:244`), and the reader then treats the tenant as never due (`TenantTaskSchedule.php:143-145`). That the library rejects 99 specifically is [I].

**runNow** (:178-253) [S] (**I read this one myself: confirmed**)
- Same two guards (known task, tenant scoped). Calls `Artisan::call($cmd, ['--tenant' => id])` synchronously inside the web request (:214).
- The ledger row goes under the dotted catalogue key (:211, :223). Scheduled rows use the command name (`RecordScheduledTaskRun.php:210-219`), so the screen's "last run" never shows manual runs (join not yet re-read).
- It never checks `SCHEDULER_HOLD` or the overlap locks.
- Each press of `readiness.recompute` probably counts as one more pass for the sustained-period counter [I, from `RecomputeReadinessGates.php:32-36`].

**Can a tenant create a schedule? No.** [S]
- Writable keys are the 11 catalogue entries (`config/platform_services.php:430-559`). Only `leave.escalate` (:440) and `readiness.recompute` (:449) are `tenant_scoped`.
- 14 of the 25 live tasks are undeclared (`task_key` and `module` null, `ScheduleReader.php:150-168`): cannot be overridden and hidden from every `?module=` tab (`SchedulerController.php:50-55`).
- The catalogue is stale: its header says only two commands accept a tenant (:417), but `certifications:scan-expiry`, `competency:scan-overdue-plans` and `crm:tickets-escalate-sla` all take `--tenant`; the first two are marked estate-wide (:479, :488).

**Does anything read the saved row?** [S]
- `ScheduleReader::overridesFor` (:66-77) uses it for display only.
- `TenantTaskSchedule::dueTenants` has one caller, `LeaveApprovalWorkflow.php:923-927` (**I verified: one caller**). That path runs only when `leave:escalate` runs without `--tenant`, and `leave.escalate` is held by default (`config/platform_services.php:44`). It evaluates in UTC with a 1-hour look-back (`TenantTaskSchedule.php:140-142`), so resolution is hourly. It calls `Schema::hasTable` (:60, :156), which the repo says throws on live MariaDB 10.1 (`SchedulerGuards.php:13-14`).
- `isDisabledFor` (:154) has no caller. `readiness:recompute` never reads the table (`RecomputeReadinessGates.php:76-78`; nothing under `app/Services/Readiness`): its saved override and disable are shown but ignored (**I verified by grep of `app/`: readers of the table are `SchedulerReliabilityDetector`, `TenantTaskSchedule`, `ScheduleReader`, `SchedulerController` only**). The controller docblock (:75-85) promises not to ship exactly that.
- `SchedulerReliabilityDetector.php:156-157` reads `disabled` for an info line.

**Supporting classes** [S]
- `ScheduleReader` boots the console kernel inside the web request (:117-122) and joins the live `Schedule::events()` to the catalogue by command name.
- `TaskRunLedger::track()` (:44-57) writes nothing; it adds the `skip()` hold and an output file.
- `RecordScheduledTaskRun` is the only ledger writer, registered at `AppServiceProvider.php:108-113`. A background run closes only when `schedule:finish` reports. A dead open row is closed `failed` at the next start (:68-75). Holds and overlaps are written as `skipped` (:111-141).
- `scheduler:preflight` is read-only, exits 1 on FAIL, and cannot see cron (`SchedulerPreflightCommand.php:137-138`).

**`routes/console.php`** [S]
- 25 `track()` entries: 24 always, plus `signals:research` only when `SIGNALS_SCHEDULED_RESEARCH` is set (:359) (**I counted 25 myself**).
- Cadences: every minute x2, 5-minute x3, 10-minute x2, 15-minute x3, hourly x5, daily x10. All have `withoutOverlapping(n)` and `onOneServer()`. 19 run in the background.
- The schedule time zone is `app.timezone` = UTC (vendor `Foundation/Console/Kernel.php:299-304`). Only two entries use `->timezone('Asia/Kolkata')` (:227, :242).
- `app/Console/kernel.php` is dead code (**I read it: "DELIBERATELY EMPTY, NEVER CALLED"**). `bootstrap/app.php:11` points `commands:` at `routes/console.php`, no `withSchedule()`.

**Tables** [S]
- `g2g_platform_task_runs` (`2026_09_25_100100`): id, task_key varchar(191), sub_institute_id NULL, started_at and finished_at datetime(3), status varchar(16) NULL, exit_code, duration_ms, output_head text, host. Indexes: (task_key, started_at), (status, started_at). No unique key. Migration comment says status is ok|failed but the listener also writes `skipped` (:136). No pruning code found. (**Column list VERIFIED by SHOW COLUMNS on dev.**)
- `g2g_platform_scheduled_tasks` (`2026_09_26_120000`): sub_institute_id NOT NULL, task_key, minute/hour/day/month/day_of_week varchar(64), disabled, updated_by, timestamps. UNIQUE (sub_institute_id, task_key), index (task_key, disabled). No timezone column. (**Column list VERIFIED on dev.**)

## 2. Queue

- Default is `database` (`config/queue.php:16`, `.env.example:68`, this PC's `.env:74`); `retry_after` 960 (:45). One migration creates `jobs`, `job_batches`, `failed_jobs` (`0001_01_01_000002`); nothing uses batches. (**QUEUE_CONNECTION=database VERIFIED on this PC.**)
- 9 `ShouldQueue` classes, all in `app/Jobs`. `app/` has 14 dispatch statements (13 `Job::dispatch(` plus one inside `EnrichSignalContactsJob::dispatchFor`); no `dispatchSync`, `Bus::`, `dispatch()` helper or `Mail::queue`. Top: `SyncDataConnectorJob` x3, `EnrichSignalContactsJob` (4 callers), `ProcessDocumentPipelineJob` x2, `ProcessIdmsDocumentJob` x2, `AnalyzeIngestionSourceJob` x2. Only `SendScheduledReportJob` (`ReportsSendScheduled.php:62`) and `SendNewsletterJob` (`NewsletterController.php:40`, with `->delay`) are time-based. Queues: `signals` 6 jobs, `documents` 1, `default` 3.
- Worker documented only for `signals`: `OPS-SCHEDULER.md:28,43` (`queue:work --queue=signals --tries=4 --timeout=900`, supervised), `signals-deployment.md:155`, `signals-connectors-go-live.md:34`. Nothing in the repo starts one: no Procfile, supervisor file, deploy script or `.github`. `composer.json:68` runs `queue:listen` on the default queue and no `schedule:work`. Web requests spawn short-lived `queue:work --stop-when-empty` for Signals only (`QueueWorkerLauncher.php:30-33`). The `documents` queue has "no worker ever" (`signals-automation-dev.md:12`, 14 Oct); live held 8 stale jobs (`SCH-scheduler/HANDOFF.md:21`). (**8 stale `documents` jobs VERIFIED on dev, created 6 Oct, attempts 0.**)

## 3. What makes the clock tick, per host

- **Local Windows dev:** "Nothing runs it. No `schedule:work` process, no Windows scheduled task for `artisan`." (`Docs/signals-automation-dev.md:9`, verified 14 Oct 2026). On 7 Dec: "Someone runs `schedule:run` on the dev laptop at irregular minutes"; `schedule:finish` "evidently did not complete" on Windows (`AC-scheduler/SCHEDULER-EMAIL-AUDIT.md`). On 9 Dec the dev ledger "comes only from two Windows laptops" (`lms-audit/07-SCHEDULER-RUNBOOK.md:6`). The agent also queried this PC: no Windows scheduled task mentions artisan, schedule:run, queue:work or hp_erp; only `php artisan serve` running. (**I confirmed the same on this PC.**)
- **Dev DB 202.47.117.220** (connection `mysql`, MariaDB 10.11.9): ledger 112 to 123 rows (24 Sep to 7 Dec) per the docs, 19 never closed, 24-hour overlap locks stuck, all written by laptops. No server clock documented. (**My own count on 14 Dec: 235 rows, last 9 Dec 11:19 UTC.**)
- **Live 128.199.17.97** (`/var/www/html/hp_erp`): 3 Nov: ledger "holds 2 rows in total, both from 28 Sep 2026... nothing runs on a clock on the live server" (`OPS-SCHEDULER.md:21-23`). 9 Dec, latest check, owner-pasted server output: a hand-run `schedule:run -v` wrote the first two server rows; "root's crontab (16 lines)... no `schedule:run` line for hp_erp. Cron is the missing piece" (`07-SCHEDULER-RUNBOOK.md:41-42`) (**I re-read lines 41-42: confirmed**). Nothing after 9 Dec says a cron was added. `PROGRESS.md:177` says the server crontab is "BLOCKED: no server access". The code says the same (`routes/console.php:140-144`).

## 4. Other modules with their own "is it due" logic [S]

| Engine | File | Cadence | Time zone | Due / idempotency | Tenants |
|---|---|---|---|---|---|
| Per-tenant override | `TenantTaskSchedule.php` | hourly host pass | UTC | cron fired in last 1 h | `leave.escalate` only |
| Reports | `ReportsSendScheduled.php:38-89` | 15 min | UTC; `time_of_day` has no tz column | inside [time, +15 min); atomic claim `last_sent_at < today` before dispatch; a missed window loses the day | all |
| Calendar recurrence | `CalendarRecurrenceService.php` | daily 02:15 UTC | UTC, naive dates | custom daily/weekly/monthly + `interval_count` + `until`; **no RRULE** (ICS export omits it, `CalendarIcsService.php:13-16`); real rows to 90 days; `materialized_through` cursor | all |
| Calendar reminders | `CalendarReminderDispatcher.php:29-67` | 5 min | `fire_at <= now()` UTC | claim `pending->fired` first; catches up by itself | all |
| Legacy task repeat | `front_desk/taskController.php:1163` | at creation | app tz | every N days, skips Sundays, to `repeat_until`; all rows inserted at once, never topped up | request tenant |
| `signals:research` | `RunOpportunityResearch.php:123-141` | 15 min, off by default | Asia/Kolkata (`signals.timezone`) | local time >= one global 10:00 and no scheduled run today; `ProductProfileService::isDue` (:117) has no caller | env list, else target-account tenants |
| `gtm:tick` | `GtmScheduler.php` | 5 min | UTC | `scheduled_for <= now()`; daily pass guarded by `last_daily_date` (:152-154) | all; `crm:automation-tick` (per tenant) unscheduled |
| Expiry / due scans | `ScanCertificationExpiry.php:207`, `ScanLearningAssignmentsDue.php:187` | daily 07:00 IST / 07:30 UTC | fire time IST, `now()` UTC inside | idempotency key per (tenant, row, window) | all |
| Approval SLA | `ApprovalEngine.php:325-335` | hourly | UTC | SQL `pending_since <= now - sla_hours`; one-shot `escalated_at` / `reminded_at` | all |
| Data connectors | `ScheduleDataConnectorSyncs.php:34-48` | 1 min | per-row `schedule_timezone` (default UTC) | stored `next_sync_at`, `lockForUpdate`, no queued sync; interval >= 15 min (`SyncDataConnectorJob.php:585`) | per connector |
| CRM follow-ups / process runs | `FollowUpSchedule.php:45`, `ScanDepartmentProcessDueSteps.php:52` | on demand / 15 min | row tz converted to UTC (`LeadFollowUp.php:82`) / UTC | next-slot calc / `due_at <= now()` | per row |

**Naming trap.** In HR and LMS, "schedule" means a work-shift timetable: `hrms_shifts` (`2026_11_18_100000`), `hrms_department_schedules` (`2026_10_07_120000`), `hrms_employee_schedule_requests` (`2026_10_09_100000`), `talent_interview_schedules`, LMS `timetable`. None connects to the scheduler. [S]

## 5. Time zones

- `config/app.php:86` is `'timezone' => 'UTC'`, hard-coded, no env override, no `schedule_timezone`. The DB server clock runs IST while PHP and the ledger run UTC (audit line 3: "database clock 15:10 India time = 09:40 UTC"). (**My read on 14 Dec: `NOW(db)` 15:14 with app tz and php tz UTC.**)
- `tenant_setting` key `org.timezone` defaults to Asia/Kolkata (`TenantSettings.php:71`), validated and saved at `OrganizationSettingsController.php:143,182`. `UserPreferences.php:66` holds a per-user timezone. **No reader of either in any command, schedule or report found.**
- Stored per-row zones: connectors `schedule_timezone` (`2026_11_04_140000:44`); CRM follow-ups `crm_lead_followups.timezone` (`2026_12_02_090000:46`). Config-level zones: `signals.timezone` (`config/signals.php:30`), `crm.meeting.timezone` (`config/crm.php:34`), GTM action param (`WorkflowActions.php:263`).
- Report date presets read `reports.timezone` or `app.user_timezone` (`ReportQueryExecutionService.php:266`); neither key is defined in `config/`, so the literal IST fallback applies. Report schedules fire in UTC.
- Local-to-UTC conversion is ad hoc, no shared helper: `LeadFollowUp.php:82,233`, `LeadMeeting.php:62-63`, `OpportunityController.php:926`.
- Likely bugs [I]: Eloquent would store `now($tz)->addMinutes()` in `next_sync_at` (`SyncDataConnectorJob.php:585`) in the Carbon's own zone, compared with UTC `now()` (`ScheduleDataConnectorSyncs.php:38`), hidden while every connector is UTC; a report set to 07:00 fires at 12:30 IST and `dailyAt('02:00')` is 07:30 IST.

## 6. Existing tests

- `SchedulerHardeningTest` (10): reads the registered schedule and runs nothing: no duplicate or unknown commands; explicit overlap expiry; the default holds; 07:00 IST sweeps; `events:react` carrying `--email=off --max-age-days=7`; graph-drain table guard; the purge naming its own database.
- `TaskRunLedgerTest` (10): the listener is the only writer; one row per run; background rows closing on `schedule:finish`; dead open rows closed at next start; hold/overlap skip rows; the run-now row.
- `SchedulerPreflightTest` (6), `ScheduleReaderHeldFieldsTest` (2), `ProductMasterCheckScheduleTest` (2), `SchedulerReliabilityDetectorTest` (11), `FollowUpScheduleTest` (11), `CertificationReminderWindowsTest` (4).
- `MariaDb101SafetyTest` (6, in `tests/Unit/`): migrations from `2026_12_09` and the listed domains must have no JSON, `->change()`, SKIP LOCKED, CTE, window functions or expression defaults. Any new scheduler table must pass this.
- Approval tests (`ApprovalGateTest` 5, `ApprovalGateFollowUpsTest` 3, `ApprovalExistingTest` 4, `ApprovalReopenTest` 5, `ApprovalDecisionTest` 3) pin the competency approval gate, not platform approvals. `PlanApprovalTest` (24), `WorkspaceApprovalsTest` (23). `GtmWorkflow*` and `Unit/Gtm/Workflow*` pin the GTM engine; `GtmWorkflowHealthTest` pins the clock as `unknown` unless the ledger proves it.
- **Gaps.** A grep of `tests/` finds nothing exercising: any `/api/platform/*` route; `SchedulerController` save or run; `TenantTaskSchedule`; `ApprovalEngine`, `WorkflowChainSelector` or `g2g_platform_workflows`; `ReportsSendScheduled::isDue`; `CalendarRecurrenceService`; `CalendarReminderDispatcher`; `LeaveApprovalWorkflow::escalateOverdue`. (**Platform and scheduler API gap VERIFIED by my grep.**)
