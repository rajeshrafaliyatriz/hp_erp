<?php

use App\Services\Platform\SchedulerGuards;
use App\Services\Platform\TaskRunLedger;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * EVERY ENTRY BELOW IS WRAPPED IN TaskRunLedger::track(), WITH ITS CATALOGUE KEY (config/platform_services.php, `tasks`).
 *
 * `g2g_platform_task_runs` is written by ONE writer, the framework listener App\Listeners\RecordScheduledTaskRun: one row per run under the artisan command name, and a
 * background run is closed with its real exit code when `schedule:finish` reports it (it used to be written twice, and never closed). `track()` itself writes nothing; it carries
 * the HOLD and the output file (see its docblock):
 *
 *   - SCHEDULER_HOLD (config `platform_services.scheduler_hold`) names catalogue keys that stay in this file but do not start. Default: `leave.escalate` and
 *     `documents.purge_trash`, the two jobs that act PERMANENTLY on a backlog. A job passed through track() under any catalogue key can be held with no edit here.
 *   - EVERY `withoutOverlapping()` BELOW HAS AN EXPLICIT EXPIRY IN MINUTES (the framework default is 1,440, a day: a lock left behind by a killed job would then block a
 *     one-minute job for a whole day). One-minute jobs 10, five-minute 15, fifteen-minute 30, hourly 60, daily 120; the graph drain, which has run for 6.6 minutes, 30.
 *   - A job whose table can be missing on a host is guarded with SchedulerGuards (information_schema, never Schema::hasTable(), which throws on the live MariaDB 10.1).
 *
 * `tests/Feature/SchedulerHardeningTest.php` pins all of this.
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
        ->withoutOverlapping(120)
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
        ->withoutOverlapping(120)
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
        ->withoutOverlapping(15)
        ->onOneServer()
        ->runInBackground(),
    'calendar.fire_reminders'
);

/*
 * COMPETENCY COURSE AUTOPILOT — every 5 minutes. Does nothing for an organisation whose administrator has not switched it on; 
 * when on, it prepares at most the chosen number of DRAFT courses per pass for competencies that have no course (a new 
 * competency is therefore picked up within a quarter of an hour). It never publishes.
 */
TaskRunLedger::track(
    Schedule::command('ai:competency-course-autopilot')
        ->everyFiveMinutes()
        ->withoutOverlapping(30)
        ->onOneServer()
        ->runInBackground(),
    'competency.course_autopilot'
);

/*
 * TASK TO JOB ROLE MAPPING AGENT: every 5 minutes, only for organisations that switched the agent on, and only tasks added since then.
 */
TaskRunLedger::track(
    Schedule::command('ai:task-role-mapping')
        ->everyFiveMinutes()
        ->withoutOverlapping(10)
        ->onOneServer()
        ->runInBackground(),
    'task.role_mapping'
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
        ->withoutOverlapping(15)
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
        // The outbox table does not exist on the live database yet: without this guard the job would fail every minute there. Skipped (and said so in the ledger) until it does.
        ->when(fn () => SchedulerGuards::graphOutboxReady())
        ->withoutOverlapping(30)
        ->onOneServer()
        ->runInBackground(),
    'g2g.graph-drain'
);

/*
 * OUTBOX HEALTH ALERT — added 2026-12-28 after `LaravelScheduler_hp_erp` sat
 * Disabled for ~67 hours with nothing noticing: every existing health signal
 * (this included, before today) only ever logged. Deliberately no
 * ->runInBackground() here at all — it's a fast read-only check, so there is
 * nothing for the Windows pipe-inheritance freeze (see TaskRunLedger's own
 * docblock) to ever block on, by construction rather than by the Windows-only
 * guard every other entry here needs.
 */
TaskRunLedger::track(
    Schedule::command('g2g:graph-outbox-health-alert')
        ->everyFiveMinutes()
        ->when(fn () => SchedulerGuards::graphOutboxReady())
        ->withoutOverlapping(10)
        ->onOneServer(),
    'g2g.graph-outbox-health-alert'
);

/*
 * POLL ENTERPRISE BRAIN'S hpbrain_* TOUCHPOINTS INTO THE G2G KNOWLEDGE GRAPH.
 *
 * Unlike g2g:graph-drain above, this is NOT an outbox drain: hp_erp does not
 * own hpbrain_* (a separate product's tables, sharing only the physical
 * database), so no trigger can be placed on them and there is no event feed
 * to drain — only a resumable cursor to poll forward from
 * (eb_crossref_sync_state). Hourly, not every minute: there is no SLA on
 * this cross-reference layer being near-real-time the way the outbox drain
 * above is, and a poll cadence finer than hourly would just be more load for
 * no latency anyone asked for.
 *
 * Guarded exactly like g2g:graph-drain is for g2g_graph_outbox: the
 * checkpoint table may not exist on a host yet (fresh environment, or this
 * migration not yet run there), and SchedulerGuards checks information_schema,
 * never Schema::hasTable() (which throws on this estate's live MariaDB 10.1).
 */
TaskRunLedger::track(
    Schedule::command('g2g:eb-crossref-sync --execute')
        ->hourly()
        ->when(fn () => SchedulerGuards::tableIsThere('eb_crossref_sync_state'))
        ->withoutOverlapping(60)
        ->onOneServer()
        ->runInBackground(),
    'g2g.eb_crossref_sync'
);

/*
 * KNOWLEDGE GRAPH ENRICHMENT ENGINE — THE "SEND DATA IN" HALF OF THE BRIDGE.
 *
 * Gap closure (2026-12-25): these 4 commands already existed and their own
 * client (EbEnrichmentIngestClient) was already configured by default
 * (config/cross_product.php's eb_base_url falls back to
 * http://localhost:8000 with no env var needed) — they were simply never
 * scheduled, so this product's own knowledge-graph audit was correct that
 * there was "no live pipe from G2G" even though the code to run one already
 * worked. Now verified end to end against the real hpbrain_backend endpoint
 * (a real g2g_ingestion_sources row, a real s_user_jobrole posting and a
 * real g2g_competency_relationship_candidates row each landed as a genuine
 * entity/recommendation on EB's side, not merely a 200 response). One real
 * bug was found and fixed along the way: kg:ingest-connector-sources was
 * sending source_platform/type ("blog_feed", "file", ...) as `document_type`,
 * which EB's DocumentExtractor reads as the literal GraphVocabulary entity
 * LABEL, not a description — no such label exists, so every row was
 * silently rejected (entities_created=0) until it was changed to send the
 * fixed, valid label "KnowledgeAsset" and fold the real platform/type into
 * `tags` instead (confirmed live, before/after). kg:ingest-jobrole-postings
 * and kg:ingest-hr-activity were already correct as written.
 *
 * Scoped to --tenant=1 only, deliberately, the same first-rollout caution
 * g2g:eb-crossref-sync above and next_lms_erp's equivalent schedule entries
 * use: this pushes real HR/connector/competency data to another service on
 * a recurring, unattended schedule — widening it to every tenant is a
 * deliberate decision for whoever owns that call, not a silent default.
 */
TaskRunLedger::track(
    Schedule::command('kg:ingest-connector-sources --tenant=1')
        ->dailyAt('03:05')->withoutOverlapping(60)->onOneServer()->runInBackground(),
    'kg.ingest_connector_sources'
);

TaskRunLedger::track(
    Schedule::command('kg:ingest-jobrole-postings --tenant=1')
        ->dailyAt('03:15')->withoutOverlapping(60)->onOneServer()->runInBackground(),
    'kg.ingest_jobrole_postings'
);

TaskRunLedger::track(
    Schedule::command('kg:ingest-hr-activity --source=leave --tenant=1')
        ->dailyAt('03:25')->withoutOverlapping(60)->onOneServer()->runInBackground(),
    'kg.ingest_hr_activity_leave'
);

TaskRunLedger::track(
    Schedule::command('kg:ingest-hr-activity --source=payroll --tenant=1')
        ->dailyAt('03:35')->withoutOverlapping(60)->onOneServer()->runInBackground(),
    'kg.ingest_hr_activity_payroll'
);

TaskRunLedger::track(
    Schedule::command('g2g:push-competency-relationships-to-eb --tenant=1')
        ->dailyAt('03:45')->withoutOverlapping(60)->onOneServer()->runInBackground(),
    'g2g.push_competency_relationships_to_eb'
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
 *
 * THE E-MAIL VALVE (S1 / SCH, config/notify.php): `--email=off` makes this line IN-APP ONLY whatever the environment says, so a clock that has just been switched on can
 * never mail a backlog; `--max-age-days=7` records events older than a week as skipped (no notice, no e-mail) instead of announcing them as if they were new. To open e-mail on
 * purpose, change `off` here to `allowlist` or `on` AFTER reading `php artisan events:react --dry-run --email=on` (see Docs/capability-intelligence/tracks/2026-12-05/SCH-scheduler).
 * The mode is written here, in code, so that opening e-mail is a reviewed change and not a stray environment value.
 */
TaskRunLedger::track(
    Schedule::command('events:react --email=off --max-age-days=7')
        ->everyTenMinutes()
        ->withoutOverlapping(15)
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
        // 07:00 where the people are (the server clock is UTC, where 07:00 is half past twelve in India)
        ->timezone('Asia/Kolkata')
        ->withoutOverlapping(120)
        ->onOneServer()
        ->runInBackground(),
    'certifications.scan_expiry'
);

/*
 * The overdue-plan sweep (PL5), which was catalogued but never scheduled. Emits `development_plan.overdue` once per plan and due date; `--within-days=30` means a first run
 * announces the plans that fell due in the last month, not the backlog of months. Same hour and time zone as the credential sweep above. Nothing is sent by it: it records events,
 * which `events:react` delivers in-app (no e-mail template exists for this event type).
 */
TaskRunLedger::track(
    Schedule::command('competency:scan-overdue-plans --within-days=30')
        ->dailyAt('07:00')
        ->timezone('Asia/Kolkata')
        ->withoutOverlapping(120)
        ->onOneServer()
        ->runInBackground(),
    'competency.scan_overdue_plans'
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
        ->withoutOverlapping(120)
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
        ->withoutOverlapping(30)
        ->onOneServer()
        ->runInBackground(),
    'department_process_runs.scan_due'
);

/*
 * `sync:data` was scheduled here nightly at 18:00, carried across from the old Kernel. The command it names does not exist (`php artisan list` knows only `app:sync-data-cron`,
 * dead placeholder code), so it failed every night; the entry and its catalogue row are removed. Nothing needs a nightly sync.
 */

/*
 * F-108. hrms_leave_workflow_settings has always offered "escalate after 24
 * hours", every live tenant has it switched on, and nothing has ever escalated
 * anything — there was no approval chain to escalate and no job to do it.
 *
 * Hourly, not more often: one hour is the finest granularity the configuration
 * screen offers, so a shorter interval is work that cannot change an outcome.
 * escalated_at is one-shot, so a re-run escalates nothing twice.
 *
 * HELD BY DEFAULT (SCHEDULER_HOLD): the escalation is permanent and 37 steps of one organisation had waited since 7 Sep when measured on 7 Dec 2026, so a first clock start would escalate all of them
 * at once. `php artisan scheduler:preflight` shows the number; the owner releases the job by changing the env line.
 */
TaskRunLedger::track(
    Schedule::command('leave:escalate')
        ->hourly()
        ->withoutOverlapping(60)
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
        ->withoutOverlapping(60)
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
        ->withoutOverlapping(60)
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

/*
 * SOCIAL PUBLISHING - posts a person approved and scheduled (see App\Domain\Social\SocialPublisher). Nothing unapproved is ever sent.
 */
TaskRunLedger::track(
    Schedule::command('social:publish-due')
        ->everyMinute()
        ->withoutOverlapping(10)
        ->onOneServer()
        ->runInBackground(),
    'social.publish_due'
);

/*
 * SOCIAL AGENT - the clock of the agent that writes social posts (see App\Domain\Social\Agent\AgentRunner::tick): it starts a stalled picture again, ends a run that never finished,
 * and prepares the post of each daily agent whose time is near. It publishes nothing: a post leaves only through social:publish-due, after it was approved and scheduled.
 */
TaskRunLedger::track(
    Schedule::command('social:agent-tick')
        ->everyMinute()
        ->withoutOverlapping(10)
        ->onOneServer()
        ->runInBackground(),
    'social.agent_tick'
);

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
 * THE DATABASE IS NAMED (S1 / SCH). The command's default is to walk BOTH `mysql` and `live` in turn, so an entry without `--database=` made whichever host ran the
 * clock delete trash on the OTHER host's database too. It now purges only the database this host is configured for, the same pattern as product-master:check below.
 *
 * HELD BY DEFAULT (SCHEDULER_HOLD): it deletes rows and files for good and 48 documents were due on the live database when measured on 7 Dec 2026. Release it on purpose.
 */
TaskRunLedger::track(
    Schedule::command('documents:purge-trash --execute --database=' . config('database.default'))
        ->dailyAt('03:00')
        ->withoutOverlapping(120)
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
        ->withoutOverlapping(120)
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
        ->withoutOverlapping(30)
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
        ->when(fn () => SchedulerGuards::tableIsThere('g2g_forecast_snapshots'))
        ->withoutOverlapping(120)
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
        ->when(fn () => SchedulerGuards::tableIsThere('g2g_product_master'))
        ->withoutOverlapping(120)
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
        ->withoutOverlapping(120)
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
        ->withoutOverlapping(60)
        ->onOneServer(),
    'group.reap'
);

/*
 * WORKFLOWS AND SCHEDULES - THE CLOCK (Docs/platform-services/workflows-schedules/CONTRACT.md section 7).
 *
 * Every minute: start the scheduled workflows whose time has come, react to the events workflows listen for, run what is waiting, and write the heartbeat the Workflows
 * screen shows ("the clock is running / not running"). It needs no queue worker: it does its own work and ends well inside its minute (`--max-seconds` 50).
 *
 * IT IS NOT runInBackground(), ON PURPOSE. A background entry is closed by a second command (`schedule:finish`) that never reports on the Windows development
 * machines: 25 of the 235 ledger rows on dev were left open for ever and their overlap lock held, so the next runs said "the previous run had not finished". The tick is
 * short and bounded, so running it in the foreground costs nothing and cannot leave a row open. `withoutOverlapping(5)`: a lock left by a killed tick must not outlive five
 * minutes (the engine's own leases and claims make a second tick harmless anyway; this only avoids wasted work). Skipped on a host that has not run the migration yet.
 */
TaskRunLedger::track(
    Schedule::command('automations:tick')
        ->everyMinute()
        ->when(fn () => SchedulerGuards::tableIsThere('g2g_automation_run'))
        ->withoutOverlapping(5)
        ->onOneServer(),
    'automations.tick'
);

/*
 * COMMUNICATION - THE DELIVERY CLOCK (Docs/platform-services/communication/CONTRACT.md section 8).
 *
 * Every minute: send the Communication messages whose time has come (quiet hours ended, a retry after a temporary error), sweep what nobody will finish (a message that waited past
 * its seven days, a send whose sender died), and write the heartbeat the Communication screen shows ("the delivery clock is running / has stopped"). No queue worker is proven to
 * run on any host, so this does its own bounded work (`--max-seconds` 50, at most 25 messages) and ends inside its minute. It sends only what Communicator wrote as `waiting`: no
 * existing path writes such a row, and an organisation in the default watch-only mode never has one.
 *
 * NOT runInBackground(), for the reason given at the Workflows clock above. `withoutOverlapping(5)`: a lock left by a killed run must not outlive five minutes (each message is also
 * claimed by a compare-and-set, so two overlapping runs cannot send one twice). Skipped on a host that has not run the migration.
 */
TaskRunLedger::track(
    Schedule::command('communications:dispatch')
        ->everyMinute()
        ->when(fn () => SchedulerGuards::tableIsThere('g2g_comm_message'))
        ->withoutOverlapping(5)
        ->onOneServer(),
    'communications.dispatch'
);

/*
 * EVERY CRM RECORD GIVEN TO A PERSON GIVES THAT PERSON A TASK (Docs/task-integration/CONTRACT.md C3): the safety net.
 *
 * The middleware App\Http\Middleware\MirrorCrmAssignments makes the task the moment a CRM write succeeds. This catches what is not an HTTP request (imports, round-robin, workflows,
 * ICS import, recurrence) and anything the middleware missed. Every ten minutes, `--since="-1 day"`: records changed in the last day only. It is idempotent (a second run writes nothing)
 * and it NEVER runs with --all (the full backfill of everything already assigned is a step the owner asks for). It sends nothing. Skipped while TASK_LINKS_ENABLED is off (the command
 * exits quietly, which is also what it does on a host without the `task_links` table: LinkedTaskService::enabled() is false there).
 */
TaskRunLedger::track(
    Schedule::command('tasks:sync-crm-assignments --apply --since="-1 day"')
        ->everyTenMinutes()
        ->withoutOverlapping(30)
        ->onOneServer()
        ->runInBackground(),
    'tasks.sync_crm_assignments'
);

/*
 * AUDIT LOG (docs/platform-services/audit-log/CONTRACT.md section 7): seal the settled audit events, verify the seals, and put spooled events back.
 *
 * INERT UNTIL IT CAN WORK: the seal and the verify need AUDIT_HMAC_KEY in the environment (the key lives there, never in the database) and the seal table; the spool drain needs the
 * audit columns. On a host without them each entry is skipped (and says so in the ledger), so deploying this file before the migrations or the key changes nothing.
 * Sealing every five minutes keeps "not yet sealed" small on the Audit Log's health strip; the verify runs once a night. None of them sends anything or touches a business table.
 */
TaskRunLedger::track(
    Schedule::command('audit:seal')
        ->everyFiveMinutes()
        ->when(fn () => filled(config('audit.seal.hmac_key')) && SchedulerGuards::tableIsThere('g2g_audit_seal'))
        ->withoutOverlapping(10)
        ->onOneServer(),
    'audit.seal'
);

TaskRunLedger::track(
    Schedule::command('audit:verify')
        ->dailyAt('03:15')
        ->when(fn () => filled(config('audit.seal.hmac_key')) && SchedulerGuards::tableIsThere('g2g_audit_seal'))
        ->withoutOverlapping(30)
        ->onOneServer(),
    'audit.verify'
);

TaskRunLedger::track(
    Schedule::command('audit:spool-drain')
        ->everyFiveMinutes()
        ->when(fn () => \App\Domain\Audit\AuditSchema::hasFacts())
        ->withoutOverlapping(10)
        ->onOneServer(),
    'audit.spool_drain'
);

/*
 * INTERVIEW SCORECARD REMINDERS (Talent interviewer programme, wave 3, 26 Dec 2026, slice S6).
 *
 * Every 15 minutes, for each organisation: the interviewers who still owe a scorecard (App\Services\Talent\InterviewFeedbackState, the one definition of "pending") are reminded when one is due. The first
 * reminder is due 60 minutes after the interview ended, the next ones every 24 hours, at most 7, and only between 08:00 and 20:00 on the ORGANISATION's own clock (config/talent_interviews.php, read through
 * InterviewPolicy). A person with an account gets the event `talent.interview_feedback_due` (events:react writes the in-app notice); an outside guest gets an e-mail, and only while e-mail is open for the
 * organisation. It also clears a guest's old access 30 days after it ended. It SETTLES NO INTERVIEW (in the new path nobody does) and it is idempotent: two runs in one quarter-hour send once.
 * A host that has not run the interview migrations has nothing to do, and the command says so and ends, so there is no table guard here. `--dry-run` writes and sends nothing.
 * The overlap lock expires after 10 minutes, before the next quarter-hour (a lock left behind by a killed run must not block the next one).
 */
TaskRunLedger::track(
    Schedule::command('talent:interview-sweep')
        ->everyFifteenMinutes()
        ->withoutOverlapping(30)
        ->onOneServer()
        ->runInBackground(),
    'talent.interview_sweep'
);

/*
 * THE TWO DOORS OF AN EXIT (S2 / E, 30 Dec 2026): closes the work access, and then the login, of people whose last working day, and grace window, have passed.
 *
 * LEVEL-TRIGGERED: it does not ask "did I run at midnight?" but "what is due now?", so a clock that stopped for a day or ticks every 30 minutes catches up on its next run and a second run does
 * nothing. A quarter-hour cadence is enough (a door closes at most a quarter-hour after the organisation's midnight, and the access gate follows the calendar by itself once the leaving date is
 * written). HELD by default (config `platform_services.scheduler_hold`): the first real run on a server with old exit cases would close all of them at once, so the owner reads
 * `php artisan exit:apply-access-doors --dry-run` first and then releases it with `SCHEDULER_HOLD`. A host without the exit-case columns has nothing to do and the command says so and ends.
 * The overlap lock expires after 30 minutes, before the next-but-one pass (a lock left behind by a killed run must not block the next ones).
 */
TaskRunLedger::track(
    Schedule::command('exit:apply-access-doors')
        ->everyFifteenMinutes()
        ->withoutOverlapping(30)
        ->onOneServer()
        ->runInBackground(),
    'exit.apply_access_doors'
);

/*
 * TIMED TESTS NOBODY HANDED IN (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b).
 *
 * Every 15 minutes: a test a candidate STARTED, whose deadline passed more than 5 minutes ago and that was not handed in (the browser died, the candidate walked away) is handed in and decided exactly as
 * the candidate's own Submit would (App\Services\Talent\AssessmentHandIn): the answers saved before the deadline count, an answer that needs a person still waits for one, what follows a clear pass runs as
 * for any hand-in, and nobody is rejected. It writes nothing else (no flag, no notice, no e-mail). A test that was only INVITED (never started), an untimed test and one that was running before the
 * server timer existed (it has no deadline) are never touched. It is idempotent, one organisation's tests never reach another's, and a failure on one test does not stop the others. A host that has not
 * run the rounds migration has no deadline column, and the command says it has nothing to do and ends, so there is no table guard here. `--dry-run` writes nothing.
 * The overlap lock expires after 30 minutes, the house rule for a fifteen-minute job (a lock left behind by a killed run must not block the runs of the next half hour).
 */
TaskRunLedger::track(
    Schedule::command('talent:assessment-sweep')
        ->everyFifteenMinutes()
        ->withoutOverlapping(30)
        ->onOneServer()
        ->runInBackground(),
    'talent.assessment_sweep'
);

// Agent improvement: test and suggest overnight. Off unless AI_IMPROVEMENT_AUTO is on; it never approves.
Schedule::command('ai:improve')->dailyAt('02:30')->withoutOverlapping()
    ->when(static fn () => (bool) config('ai.improvement.auto'));
