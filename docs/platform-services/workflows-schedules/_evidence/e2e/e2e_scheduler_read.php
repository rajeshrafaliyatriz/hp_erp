<?php
/**
 * READ-ONLY (SELECT only, the session is made read-only first): what the scheduler loop did. DEV.
 *   php e2e_scheduler_read.php <automation_id> <since-UTC "YYYY-MM-DD HH:MM:SS">
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

DB::statement('SET SESSION TRANSACTION READ ONLY');
$id = (int) ($argv[1] ?? 0);
$since = $argv[2] ?? gmdate('Y-m-d H:i:s', time() - 900);
$runs = DB::table('g2g_automation_run')->where('automation_id', $id)->orderBy('id')->get(['id', 'trigger_kind', 'dedupe_key', 'status', 'scheduled_for', 'started_at', 'finished_at', 'created_at'])->map(function ($r) {
    $r->steps = DB::table('g2g_automation_run_step')->where('run_id', $r->id)->orderBy('position')->get(['step_key', 'status', 'result', 'error', 'records_affected']);

    return $r;
});
echo json_encode([
    'now_utc' => gmdate('Y-m-d H:i:s'),
    'runs_of_the_workflow' => $runs,
    'schedule_row' => DB::table('g2g_automation_schedule')->where('automation_id', $id)->first(['next_fire_at', 'last_fire_at', 'fired_count', 'active']),
    'notices_for_the_owner' => DB::table('g2g_notification')->where('subject', 'Scheduler proof reminder')->orderBy('id')->get(['id', 'user_id', 'sub_institute_id', 'subject', 'created_at']),
    'clock_pulse' => DB::table('g2g_automation_heartbeat')->get(),
    'task_ledger_automations_tick_since' => DB::table('g2g_platform_task_runs')->where('task_key', 'like', 'automations%tick')->where('started_at', '>=', $since)->orderBy('id')->get(['id', 'task_key', 'started_at', 'finished_at', 'status', 'exit_code', 'duration_ms', 'host']),
    'server_side_cache_locks_of_scheduler' => DB::table('cache_locks')->where('key', 'like', '%schedule-%')->count(),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
