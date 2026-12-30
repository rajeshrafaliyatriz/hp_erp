<?php

/*
 * Workflows and Schedules (Docs/platform-services/workflows-schedules/CONTRACT.md).
 *
 * Every number here is a safety limit or a default the contract names; none of them is read from the environment on purpose: a limit that changes
 * with a stray .env line is a limit nobody reviewed. Change one here, in code, in a reviewed commit.
 */
return [
    /*
     * Who may offer triggers and actions. A new module joins by adding ONE class here; the engine is never edited for it.
     */
    'providers' => [
        \App\Domain\Automation\Registry\Providers\CoreProvider::class,
        \App\Domain\Automation\Registry\Providers\HrmsProvider::class,
        \App\Domain\Automation\Registry\Providers\CompetencyProvider::class,
        \App\Domain\Automation\Registry\Providers\LmsProvider::class,
        \App\Domain\Automation\Registry\Providers\TalentProvider::class,
        \App\Domain\Automation\Registry\Providers\ProcessProvider::class,
        // A module joins by adding ONE class here, with its own tests: a class is listed only once it exists (CRM's catalogue is the next).
    ],

    /*
     * The consumer name this engine writes on the event delivery ledger (g2g_event_delivery, UNIQUE(event_id, consumer)).
     */
    'consumer' => 'automation_runner',

    'tick' => [
        // One tick must end well inside the minute it was started in: the clock job is foreground and `withoutOverlapping`.
        'max_seconds' => 50,
        // Runs started per tick, and schedule slots materialised per tick.
        'batch' => 25,
        // How long a claimed run is protected from the reaper; refreshed after every step.
        'lease_seconds' => 300,
        // A run whose lease expired is put back this many times, then failed.
        'max_claims' => 3,
    ],

    /*
     * The blast radius of one workflow.
     */
    'limits' => [
        'max_steps' => 12,
        'max_people_per_step' => 500,
        'max_runs_per_day_per_automation' => 100,
        'max_runs_per_day_per_tenant' => 2000,
        'max_context_bytes' => 16384,
        'max_manual_retries' => 5,
        'max_name_length' => 160,
        'max_text_length' => 2000,
    ],

    /*
     * The `approval` step: the run sleeps while a person decides. A decision wakes it at once; this is how often it looks again on its own (to send a reminder
     * the old `approvals:escalate` sweep has stamped, and to notice a question somebody withdrew).
     */
    'approval' => [
        'poll_minutes' => 10,
    ],

    /*
     * A failed step is tried again after these many minutes (attempt 1 failed: wait the first number, and so on). Four attempts in all.
     */
    'retry_backoff_minutes' => [2, 10, 60],

    /*
     * Misfire defaults (contract section 5). `grace` is how late a scheduled slot may still be fired.
     */
    'schedule' => [
        'misfire' => 'fire_once',
        'misfire_grace_min' => 60,
        'overlap' => 'skip',
        'catch_up_max_per_tick' => 5,
        'catch_up_max_slots' => 24,
        // The organisation's zone comes from tenant_setting `org.timezone` (code default Asia/Kolkata); this is only the last resort.
        'fallback_timezone' => 'Asia/Kolkata',
    ],

    /*
     * The clock's own health (contract section 10, and Docs/week-2026-12-28/S4-CLOCK-CONTRACT.md). The rule that reads these is App\Domain\Automation\Engine\ClockHealth.
     *
     * `running_seconds` / `late_seconds`: how old the newest heartbeat may be for the clock to read "running" / "late" (older: "stopped"), while the clock starts about every minute.
     * `slow_cadence_over_seconds`: a clock whose starts are further apart than this is a SLOW clock. For it the two ages above are replaced by "one gap plus `grace_seconds`" and "two gaps
     * plus `grace_seconds`", so a clock that ticks every 30 minutes reads "running" for as long as it keeps its rhythm.
     * `slow_cadence_max_seconds`: starts further apart than this are not a rhythm but a clock that was off (three manual runs in a day), so none is claimed and the old rule judges the
     * heartbeat; without it such a clock would read "running" for hours after it died.
     * `failing_window_minutes`: the ledger shows starts in this long, none of them ok, and the heartbeat is no longer fresh: the clock starts but nothing gets done ("failing").
     * `minimum_starts` / `max_gaps`: the rhythm is the median of the newest `max_gaps` gaps between ledger starts, and is not claimed with fewer than `minimum_starts` starts.
     * `ticks_window_minutes`: how far back the one-hour picture of ledger starts goes.
     */
    'health' => [
        'running_seconds' => 120,
        'late_seconds' => 300,
        'slow_cadence_over_seconds' => 90,
        'slow_cadence_max_seconds' => 3600,
        'grace_seconds' => 120,
        'failing_window_minutes' => 10,
        'minimum_starts' => 3,
        'max_gaps' => 20,
        'ticks_window_minutes' => 60,
    ],

    /*
     * Finished runs (and their steps) older than this are deleted a chunk at a time. Versions are never deleted.
     */
    'retention_days' => 365,
    'prune_chunk' => 500,
];
