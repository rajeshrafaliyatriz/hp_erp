<?php

use App\Services\Platform\TaskRunLedger;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * EVERY ENTRY BELOW IS WRAPPED IN TaskRunLedger::track().
 *
 * `g2g_platform_task_runs` has existed since Round 1 and `ScheduleReader` has always been
 * able to read it — the Scheduler console has been saying "Last-run times are not recorded
 * yet" because nothing ever wrote to it. `track()` is the writer: a `before()` hook stamps
 * a start row, an `after()` hook closes it with the real exit code and the first 2000
 * characters of whatever the command printed. See `TaskRunLedger`'s class docblock for why
 * the two hooks correlate through the row itself rather than a shared variable.
 */

/*
 * READINESS GATES — RECOMPUTED DAILY.
 *
 * Without this, ReadinessGateRecomputer is never called and every gate keeps
 * answering with whenever it was last computed by hand. That is exactly how
 * "My Capability" reported 0% coverage for a tenant sitting at 78.9%.
 *
 * DAILY, NOT HOURLY, and the reason is the design: gates carry
 * `sustained_periods` — a value must hold across N consecutive computations
 * before the gate opens. One run per day makes "three consecutive passes" mean
 * three days of holding, which is a meaningful claim. Running hourly would make
 * it three hours, which is not.
 *
 * withoutOverlapping() because a slow run must not have a second one start
 * behind it and advance the counter twice for the same period.
 */
TaskRunLedger::track(
    Schedule::command('readiness:recompute --quiet-summary')
        ->dailyAt('02:00')
        ->withoutOverlapping()
        ->onOneServer(),
    'readiness.recompute'
);

/*
 * TASK/EVENT RECURRENCE — ROLLING 90-DAY MATERIALIZATION WINDOW.
 *
 * An open-ended series ("repeat weekly, forever") only has its first 90 days
 * written at the moment it is created — without this, nothing ever advances
 * `materialized_through`, so the series would quietly stop appearing on the
 * calendar after 90 days despite never having been told to end.
 */
TaskRunLedger::track(
    Schedule::command('calendar:materialize-recurrences')
        ->dailyAt('02:15')
        ->withoutOverlapping()
        ->onOneServer(),
    'calendar.materialize_recurrences'
);

/*
 * REMINDERS — fired every 5 minutes, not continuously. A reminder's own
 * precision is "minutes before", so this cadence is within the granularity
 * the feature already promises.
 */
TaskRunLedger::track(
    Schedule::command('calendar:fire-reminders')
        ->everyFiveMinutes()
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground(),
    'calendar.fire_reminders'
);

/*
|--------------------------------------------------------------------------
| MOVED HERE FROM app/Console/Kernel.php ON 2026-08-31, BECAUSE THAT FILE'S
| schedule() HAS NEVER RUN.
|--------------------------------------------------------------------------
|
| This is a Laravel 11 application: bootstrap/app.php configures
| `commands: routes/console.php`, and the framework no longer calls
| ConsoleKernel::schedule() at all. app/Console/Kernel.php is still on disk and
| still looks authoritative, so three schedule entries were written into it and
| silently never registered. `php artisan schedule:list` listed exactly one task
| — the one defined here — which is how it was caught.
|
| The cost was real and had been live since the M6 work: `events:project` was
| believed to be draining the event store every five minutes and was in fact only
| ever running when somebody typed it. Task audit rows and competency evidence
| were accumulating undelivered between manual runs.
|
| ANYTHING SCHEDULED FOR THIS APPLICATION BELONGS IN THIS FILE. A `$schedule->`
| call in app/Console/Kernel.php is dead code that reads like configuration.
*/

/*
 * DRAIN THE EVENT STORE INTO ITS PROJECTIONS.
 *
 * Without this, recorded events are never read. EVERY FIVE MINUTES, not daily:
 * evidence backs a decision somebody has just been told about — an employee whose
 * task was rejected should not wait until tomorrow for the record to exist.
 *
 * withoutOverlapping() because catchUp() is idempotent but not free; two
 * overlapping runs would both scan the backlog against a remote database.
 */
TaskRunLedger::track(
    Schedule::command('events:project')
        ->everyFiveMinutes()
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground(),
    'events.project'
);

/*
 * DRAIN THE G2G KNOWLEDGE GRAPH OUTBOX INTO NEO4J.
 *
 * `g2g_graph_outbox` is fed by 144 live MySQL triggers (g2g_kg_<table>_ai/au/ad)
 * on 48 source tables — that capture side has been working since it was created.
 * Nothing drained it into Neo4j until g2g:graph-drain existed; before that, every
 * real INSERT/UPDATE/DELETE on those 48 tables queued correctly and then sat
 * unread, identical in shape to the events:project gap documented above.
 *
 * EVERY MINUTE, not every five: this is a transactional outbox specifically so
 * sync latency can be tight without risking a lost write (unlike polling the
 * source tables directly). withoutOverlapping()/onOneServer() is the primary
 * concurrency guard — GraphDrainCommand's own claim step additionally uses
 * `SELECT ... FOR UPDATE` (not SKIP LOCKED: this app explicitly supports older
 * MariaDB, see MariaDb101SafetyTest) as defence in depth for a manual run
 * overlapping the scheduled one, not as the sole safety net.
 *
 * NOTE: as of this writing there is no confirmed OS-level `schedule:run` cron /
 * Windows Task Scheduler entry invoking Laravel's scheduler for this
 * application at all (the sibling LMS project's equivalent task exists but is
 * Disabled) — this entry is inert, exactly like events:project was, until that
 * infrastructure is confirmed or created.
 */
TaskRunLedger::track(
    Schedule::command('g2g:graph-drain')
        ->everyMinute()
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground(),
    'g2g.graph-drain'
);

/*
 * REACTORS, ON THEIR OWN SCHEDULE AND THEIR OWN COMMAND.
 *
 * Deliberately NOT folded into events:project. A projector is pure and a rebuild
 * re-runs it harmlessly; a reactor enrols people on courses, issues certificates
 * and sends notifications, so running one twice does it twice. Separate commands
 * mean a future `--consumer` sweep or a replay cannot reach a reactor by accident.
 *
 * Ten minutes rather than five: a notification is worth a little latency to halve
 * the polling, and nothing downstream of a reactor is a live screen waiting on it.
 *
 * onOneServer() matters more here than for the projectors — two hosts running
 * this concurrently would race on the delivery ledger, and the loser's work is a
 * duplicate side effect rather than a duplicate row.
 */
TaskRunLedger::track(
    Schedule::command('events:react')
        ->everyTenMinutes()
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground(),
    'events.react'
);

/*
 * The emitter the certification renewal chain was always missing — nothing in the
 * application emitted `certification.expiring`, so RemediationRecommender and
 * NotificationDispatcher sat waiting on a signal that was never raised.
 *
 * Daily at 07:00: "your certification lapses in 30 days" changes at most once a
 * day, and should land at the start of a working day rather than overnight. The
 * emission is idempotent per (certification, window) via the store's unique
 * idempotency key, so a re-run emits nothing new.
 */
TaskRunLedger::track(
    Schedule::command('certifications:scan-expiry')
        ->dailyAt('07:00')
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground(),
    'certifications.scan_expiry'
);

/*
 * Due-date reminders for lms_assignments (X-16) - the same gap this
 * certification sweep above used to be the only example of. Nothing has ever
 * read `due_date` against today's date before this; CapabilityGapResponder is
 * the first writer to fill it with any regularity. Modelled on
 * certifications:scan-expiry's own idempotency-key shape - see
 * ScanLearningAssignmentsDue's header for why a daily re-sweep is free.
 */
TaskRunLedger::track(
    Schedule::command('learning:scan-due-assignments')
        ->dailyAt('07:30')
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground(),
    'learning.scan_due_assignments'
);

/*
 * Walks every in-flight Department Process run forward past any `wait_delay`
 * step whose due_at has elapsed, and flags task/approval/milestone/decision
 * steps closing in on their own due_at. Every 15 minutes rather than daily
 * (unlike the certification sweep above) - a two-hour wait step in a run
 * should not sit until the next morning's cycle to advance. Idempotent: a
 * wait step is only ever `in_progress` once, and a due-soon flag checks for
 * its own prior emission before writing a second one.
 */
TaskRunLedger::track(
    Schedule::command('process-runs:scan-due')
        ->everyFifteenMinutes()
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground(),
    'department_process_runs.scan_due'
);

/*
 * Pre-existing, carried across from the Kernel with its original timing.
 */
TaskRunLedger::track(
    Schedule::command('sync:data')
        ->dailyAt('18:00')
        ->withoutOverlapping()
        ->onOneServer(),
    'sync.data'
);

/*
 * F-108. hrms_leave_workflow_settings has always offered "escalate after 24
 * hours", every live tenant has it switched on, and nothing has ever escalated
 * anything — there was no approval chain to escalate and no job to do it.
 *
 * Hourly, not more often: one hour is the finest granularity the configuration
 * screen offers, so a shorter interval is work that cannot change an outcome.
 * escalated_at is one-shot, so a re-run escalates nothing twice.
 */
TaskRunLedger::track(
    Schedule::command('leave:escalate')
        ->hourly()
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground(),
    'leave.escalate'
);

/*
 * ROUND 4. The same sweep as leave:escalate, for the other six declared
 * workflow points ApprovalEngine enforces — one command across all of them,
 * not one per domain, since escalateOverdue() already sweeps
 * g2g_platform_approval_steps in a single pass regardless of which point or
 * tenant a step belongs to.
 *
 * Hourly, same reasoning as leave:escalate — an SLA is configured in whole
 * hours, so nothing finer-grained could change an outcome.
 */
TaskRunLedger::track(
    Schedule::command('approvals:escalate')
        ->hourly()
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground(),
    'approvals.escalate'
);

/*
 * Sales & Marketing gap-closure, Wave 6. Same reasoning as leave:escalate
 * immediately above: an SLA is configured in whole hours, so a sweep finer
 * than hourly cannot change an outcome, and `sla_escalated_at` is one-shot
 * (claimed atomically inside TicketSlaEscalator), so a re-run escalates
 * nothing twice.
 */
TaskRunLedger::track(
    Schedule::command('crm:tickets-escalate-sla')
        ->hourly()
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground(),
    'crm.tickets_escalate_sla'
);

/*
 * SCHOLARCLONE SIGNAL RESEARCH — CHECKED EVERY 15 MINUTES, RUNS ONCE PER DAY.
 *
 * The run time is SIGNALS_RESEARCH_TIME (default 10:00 in SIGNALS_TIMEZONE=Asia/Kolkata).
 * Organisations come from SIGNALS_TENANTS (comma-separated sub_institute_ids). The tick itself is cheap: the command
 * runs an organisation only when its time has passed today and no scheduled run exists
 * for today - which also means a machine that was off at 10:00 catches up on its next
 * tick instead of skipping the day.
 *
 * Like every entry here it only fires while `php artisan schedule:work` (or a per-minute
 * cron / Windows Task Scheduler entry) is running.
 */
// OFF unless SIGNALS_SCHEDULED_RESEARCH=true: signal research is started by a person pressing Generate Signals, never by a timer. A server
// that runs the scheduler therefore does not spend search or AI quota on its own.
if ((bool) config('signals.scheduled_research', false)) {
    TaskRunLedger::track(
        Schedule::command('signals:research')
            ->everyFifteenMinutes()
            ->withoutOverlapping(120)
            ->onOneServer()
            ->runInBackground(),
        'signals.research'
    );
}

TaskRunLedger::track(
    Schedule::command('signals:connectors:sync-scheduled')
        ->everyMinute()
        ->withoutOverlapping(2)
        ->onOneServer(),
    'signals.connectors.sync_scheduled'
);

/*
 * DOCUMENT TRASH — PURGED DAILY.
 *
 * `destroy()`/`destroyForEmployee()` only ever soft-delete, so a trash view
 * can offer restore. Without this, nothing ever turns that into a real
 * deletion and trash grows forever. `--execute` is required because the
 * command is dry-run by default (see its own docblock) - omitting it here
 * would schedule a no-op that never actually purges anything.
 *
 * Runs against BOTH mysql and live by default (the command's own
 * --database= loop) - one scheduled entry, not two.
 */
TaskRunLedger::track(
    Schedule::command('documents:purge-trash --execute')
        ->dailyAt('03:00')
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground(),
    'documents.purge_trash'
);

/*
 * IDMS TRASH - PURGED DAILY (30-day retention, config/idms.php). Only runs if
 * the server's `schedule:run` cron is active.
 */
TaskRunLedger::track(
    Schedule::command('idms:purge-trash')
        ->dailyAt('03:30')
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground(),
    'idms.purge_trash'
);

/*
 * GTM - SCHEDULED SENDING, RETRIES, SNAPSHOTS AND ALERT EVENTS.
 *
 * One command, every five minutes (see App\Domain\Gtm\GtmScheduler). Sending only happens when
 * GTM_OUTREACH_SCHEDULER_ENABLED=true AND GTM_OUTREACH_SENDING_ENABLED=true, and only for messages a person
 * already approved with a send time; with both off the tick still recovers stuck sends and writes the daily
 * snapshots. Like every entry here it only fires while `php artisan schedule:work` (or a per-minute
 * cron / Windows Task Scheduler entry) is running - the GTM Monitoring screen reports when it is not.
 */
TaskRunLedger::track(
    Schedule::command('gtm:tick')
        ->everyFiveMinutes()
        ->withoutOverlapping(10)
        ->onOneServer()
        ->runInBackground(),
    'gtm.tick'
);

/*
 * GTM WORKFLOW TRIGGERS: delivery of recorded gtm.* events to the workflow runner is done by the existing
 * `events:react` entry above (GtmWorkflowRunner is one of its reactors), so no second event loop exists.
 */

/*
 * REPORTS - SCHEDULED/EMAILED REPORT RUNS (Docs/reports-engine/PLAN.md, Phase 4).
 *
 * Every 15 minutes, same cadence as `signals:research`'s own per-tenant-scheduled-time pattern this
 * mirrors: each active `report_schedules` row names its own frequency/day/time-of-day, and the command
 * itself decides per-tick which ones are due "right now" (see ReportsSendScheduled::isDue()) rather than
 * this schedule entry trying to express every tenant's distinct send time. `last_sent_at` is the
 * idempotency guard - a schedule only ever fires once per calendar day regardless of how many ticks
 * land inside its 15-minute due window.
 */
TaskRunLedger::track(
    Schedule::command('reports:send-scheduled')
        ->everyFifteenMinutes()
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground(),
    'reports.send_scheduled'
);

/*
 * CRM PIPELINE - THE DAILY RECORD PER OWNER (slice 11 of the agentic CRM, Docs/agentic-crm/slices/S11-pipeline-and-forecast.md).
 *
 * Records today's open / best case / commit / weighted figures per owner and currency in g2g_forecast_snapshots, so a change in the forecast can be explained
 * later. It reads CRM rows and writes only that table (no AI, no search, nothing external), and a second run on the same day leaves the same rows. It is skipped on a
 * host that does not have the table yet. Like every entry here it only fires while the server's `schedule:run` cron is active (on live it is not, today: see
 * Docs/agentic-crm/OPS-SCHEDULER.md); until then `php artisan opportunities:forecast-snapshot --all --apply` does the same by hand.
 */
TaskRunLedger::track(
    Schedule::command('opportunities:forecast-snapshot --all --apply')
        ->dailyAt('00:20')
        ->when(fn () => \Illuminate\Support\Facades\Schema::hasTable('g2g_forecast_snapshots'))
        ->withoutOverlapping()
        ->onOneServer()
        ->runInBackground(),
    'crm.forecast_snapshot'
);

/*
 * PRODUCT MASTER - THE DAILY CHECK (slice 15, audit item G-D1).
 *
 * `product-master:check` proves that every pointer at a product (quote, order and invoice lines, price books, leads, campaigns, ...) still resolves and that the three
 * product stores agree. It is READ ONLY (only SELECT statements; on MySQL / MariaDB the session is made read-only first) and never changes data. It runs daily and when it
 * finds a problem (exit code 1, or 2 when it could not run) a warning with the command's own counts goes to the application log; nothing else happens. The connection is
 * named explicitly: without --database the command reads only the dev host and would refuse any other. It is skipped on a host that has no Product Master table yet.
 * Like every entry here it only fires while the server's `schedule:run` cron is active.
 */
TaskRunLedger::track(
    Schedule::command('product-master:check --database=' . config('database.default'))
        ->dailyAt('01:40')
        ->when(fn () => \Illuminate\Support\Facades\Schema::hasTable('g2g_product_master'))
        ->withoutOverlapping()
        ->onOneServer()
        ->sendOutputTo(storage_path('logs/product-master-check.log'))
        ->onFailure(function (\Illuminate\Support\Stringable $output) {
            \Illuminate\Support\Facades\Log::warning('product-master:check found problems', ['output' => mb_substr((string) $output, -3000)]);
        }),
    'product_master.check'
);

/*
 * Register any menu module added since yesterday with the AI Stack, and re-read the tables of the
 * modules whose data sources are discovered. Registration also happens on first open, so this is the
 * safety net, not the mechanism. `--no-enable`: the schedule never switches a module's AI on by itself.
 */
TaskRunLedger::track(
    Schedule::command('ai:sync-modules --no-enable')
        ->dailyAt('03:00')
        ->withoutOverlapping()
        ->onOneServer(),
    'ai.sync-modules'
);

/*
 * Group of institutes: end the access of delegates whose group admin was demoted, suspended or moved, whose branch was unlinked, or whose token ran out.
 * Revocation is also done at the moment it happens (GroupDelegates::revokeFor from the grant/suspend/sign-out paths); this is the safety net for anything that
 * changed a row directly, and it deletes expired delegate tokens because about 168 call sites resolve a token without checking its expiry. Idempotent.
 */
TaskRunLedger::track(
    Schedule::command('group:reap')
        ->hourly()
        ->withoutOverlapping()
        ->onOneServer(),
    'group.reap'
);
