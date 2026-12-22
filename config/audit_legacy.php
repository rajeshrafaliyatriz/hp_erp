<?php

/**
 * THE OLD AUDIT TRAILS IN THE CENTRAL LOG (Audit Log, track B2).
 *
 * Settings of `audit:backfill` (app/Console/Commands/AuditBackfill.php) and of the read side that lists its rows next to the event store (app/Domain/Audit/Legacy/*).
 * A separate file on purpose: config/audit.php belongs to the main Audit Log work. Plain arrays only (no closures), so `php artisan config:cache` works.
 *
 * The old trails are COPIED into `g2g_audit_legacy`, never into `g2g_event`: the Automation engine and other consumers REACT to new events, so an imported old row in the event store
 * would trigger reactions to something that happened months ago. The source tables are only ever read.
 */
return [
    /**
     * An entry of the central list that comes from the old trails has the id `id_offset + g2g_audit_legacy.id`, so it can never collide with an event id (g2g_event.id is an
     * auto-increment: dev is below 12,000, and a trillion rows is not a number this table reaches). `GET /audit/events/{id}` sends an id at or above this number to the legacy table.
     * Changing this number after the front end has stored links to old entries breaks those links.
     */
    'id_offset' => 1_000_000_000_000,

    /** Rows read and inserted per step. */
    'chunk' => 500,

    /** Prefix of a batch id: `bf-YYYYMMDD-HHMMSS` (UTC). `audit:backfill --rollback=<batch>` deletes exactly the rows of one batch. */
    'batch_prefix' => 'bf-',

    /** The old competency `changes` column was varchar(50) once: a value of exactly this many characters that is not valid JSON was cut by the database. */
    'cut_length' => 50,

    /**
     * The old trails and how each maps to the module of the central log (keys of config('audit.modules')).
     * `extra` are columns of the old table that exist only there (kept in `detail`, never invented elsewhere).
     */
    'sources' => [
        's_competency_activity_log' => ['module' => 'competency', 'alias' => 'competency'],
        's_performance_activity_log' => ['module' => 'performance', 'alias' => 'performance'],
        'talent_onboarding_activity_log' => ['module' => 'onboarding', 'alias' => 'onboarding'],
    ],

    /** An action that starts with one of these words is ordinary activity (a comment, a reminder, an export, a saved view), not a business change. Everything else is business. */
    'activity_actions' => ['exported', 'downloaded', 'commented', 'added_note', 'sent_reminder', 'reminded', 'created_saved_view', 'updated_saved_view', 'viewed', 'checked'],

    /** Verbs that do not end in "ed": a description that starts with one reads naturally after a name ("Asha set ...", "Asha took back ..."). */
    'verb_exceptions' => ['set', 'took', 'paid', 'sent', 'made', 'put', 'ran', 'got', 'left', 'built', 'held', 'won'],

    /** The longest note the detail drawer shows for an old entry. */
    'note_max_chars' => 4000,
];
