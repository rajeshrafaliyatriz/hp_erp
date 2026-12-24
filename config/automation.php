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
     * The clock's own health, in seconds since the last tick (contract section 10).
     */
    'health' => [
        'running_seconds' => 120,
        'late_seconds' => 300,
    ],

    /*
     * Finished runs (and their steps) older than this are deleted a chunk at a time. Versions are never deleted.
     */
    'retention_days' => 365,
    'prune_chunk' => 500,
];
