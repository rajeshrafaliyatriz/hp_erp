<?php
/**
 * READ-ONLY look at what the end-to-end pass did, for the two sentinel organisations only (DEV). Prints JSON. SELECT only; the session is made read-only first.
 *
 *   php e2e_read.php notices <user_id>          the in-app notices a person holds (subject, body, link, event)
 *   php e2e_read.php tasks <tenant>             the tasks created in an organisation (title, who, due)
 *   php e2e_read.php runs <automation_id>       the runs of one workflow with their steps (status, result, error)
 *   php e2e_read.php schedule <automation_id>   the schedule row of one workflow
 *   php e2e_read.php counts                     row counts of the engine's tables for the sentinel organisations
 *   php e2e_read.php heartbeat                  the clock's pulse rows
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

const SENTINELS = [99201, 99202];
DB::statement('SET SESSION TRANSACTION READ ONLY');
[$cmd, $arg] = [$argv[1] ?? '', (int) ($argv[2] ?? 0)];

$out = match ($cmd) {
    'notices' => DB::table('g2g_notification')->where('user_id', $arg)->whereIn('sub_institute_id', SENTINELS)->orderBy('id')->get(['subject', 'body', 'action_url', 'event_type', 'channel', 'event_id', 'sub_institute_id', 'created_at']),
    'tasks' => DB::table('task')->where('sub_institute_id', $arg)->orderBy('id')->get(['id', 'task_title', 'task_description', 'task_date', 'task_type', 'status', 'task_allocated_to', 'task_allocated']),
    'runs' => DB::table('g2g_automation_run')->where('automation_id', $arg)->whereIn('sub_institute_id', SENTINELS)->orderBy('id')->get(['id', 'trigger_kind', 'dedupe_key', 'status', 'reason', 'summary', 'records_affected', 'attempt', 'reaped', 'scheduled_for', 'subject_user_id', 'started_at', 'finished_at'])
        ->map(function ($r) {
            $r->steps = DB::table('g2g_automation_run_step')->where('run_id', $r->id)->orderBy('position')->get(['step_key', 'status', 'attempt', 'result', 'error', 'records_affected']);

            return $r;
        }),
    'schedule' => DB::table('g2g_automation_schedule')->where('automation_id', $arg)->whereIn('sub_institute_id', SENTINELS)->first(),
    'counts' => collect(['g2g_automation', 'g2g_automation_version', 'g2g_automation_schedule', 'g2g_automation_run', 'g2g_automation_run_step', 'g2g_notification', 'task'])
        ->mapWithKeys(fn ($t) => [$t => DB::table($t)->whereIn('sub_institute_id', SENTINELS)->count()]),
    'heartbeat' => DB::table('g2g_automation_heartbeat')->get(),
    default => ['error' => 'unknown command'],
};

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
