<?php
/**
 * READ-ONLY measurement of everything that stores or runs a workflow, approval, schedule or recurrence
 * (Platform Services > Workflows and Schedules, started 14 Dec 2026).
 *
 *   php Docs/platform-services/workflows-schedules/_evidence/dev-measure/ws_measure.php [connection] [output-folder]
 *
 * SELECT and SHOW only. The session is made read-only first. Counts, ids, status words and host names of the machines that ran the
 * clock; never names, e-mail addresses or other personal data. The connection defaults to the app's own (dev, 202.47.117.220).
 * `live` / `db3` is the production host (MariaDB 10.1): it is a read, and the owner allowed live work with safeguards on 14 Dec 2026,
 * but the permission layer may still refuse the connection: if so, do not retry or work around it, hand the owner the commands instead.
 *
 * Every query is wrapped so one missing table or column on one host is reported as "error" instead of ending the run (a migration is
 * not a schema: the two hosts have diverged before). Table existence uses information_schema, never Schema::hasTable() (throws on 10.1).
 *
 * Writes two files into the output folder (default: this folder):
 *   ws_measure-<connection>-<YYYYMMDD>.json   the numbers
 *   schema-<connection>-<YYYYMMDD>.sql        SHOW CREATE TABLE for every table in $TABLES that exists (the schema as the host really has it)
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$outDir = $argv[2] ?? __DIR__;
$db = DB::connection($conn);
$out = [
    'connection' => $conn,
    'host' => config("database.connections.$conn.host"),
    'database' => config("database.connections.$conn.database"),
    'measured_at_php' => date('c'),
    'app_timezone' => config('app.timezone'),
    'queue_default' => config('queue.default'),
];

function q(string $label, callable $fn, array &$out): void
{
    try {
        $out[$label] = $fn();
    } catch (Throwable $e) {
        $out[$label] = ['error' => substr($e->getMessage(), 0, 240)];
    }
}

$exists = function (string $t) use ($db): bool {
    return (int) $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])->n > 0;
};

try {
    $db->statement('SET SESSION TRANSACTION READ ONLY');
    $out['session_read_only'] = true;
} catch (Throwable $e) {
    $out['session_read_only'] = 'not set: ' . substr($e->getMessage(), 0, 120);
}

// 0. Server identity: version decides what SQL is allowed (10.1 has no JSON, no SKIP LOCKED, no CTE)
q('server', fn () => (array) $db->selectOne('SELECT VERSION() AS version, NOW() AS db_now, UTC_TIMESTAMP() AS db_utc_now, @@session.time_zone AS session_tz, @@global.time_zone AS global_tz, @@system_time_zone AS system_tz, @@sql_mode AS sql_mode'), $out);

// 1. Tables that store or run a workflow, an approval, a schedule or a recurrence
$TABLES = [
    'g2g_platform_workflows', 'g2g_platform_workflow_versions', 'g2g_platform_approval_steps', 'g2g_platform_scheduled_tasks', 'g2g_platform_task_runs',
    'gtm_workflows', 'gtm_workflow_runs', 'gtm_workflow_run_steps', 'gtm_system_state',
    'g2g_event', 'g2g_event_delivery', 'g2g_audit_log', 'g2g_notification',
    'jobs', 'failed_jobs', 'job_batches', 'cache_locks',
    'g2g_process', 'g2g_process_task', 'g2g_process_version',
    'department_processes', 'department_process_steps', 'department_process_edges', 'department_process_versions', 'department_process_runs', 'department_process_run_steps', 'department_process_run_events',
    'agentic_workflows', 'agentic_workflow_steps', 'agentic_workflow_runs', 'agentic_workflow_step_runs',
    'talent_workflows', 'talent_workflow_stages', 'talent_workflow_approvers',
    'hrms_leave_approval_steps', 'hrms_leave_workflow_settings', 's_competency_approvals',
    'report_schedules', 'task_management_recurrences', 'task_management_calendar_recurrences', 'task_management_calendar_reminders', 'task_management_calendar_reminder_deliveries',
    'crm_automation_rules', 'tenant_setting',
    // what this work will add: must be absent before the first migration and present (identical) after
    'g2g_automation', 'g2g_automation_version', 'g2g_automation_schedule', 'g2g_automation_run', 'g2g_automation_run_step', 'g2g_automation_heartbeat',
];
$present = [];
foreach ($TABLES as $t) {
    $present[$t] = $exists($t);
}
$out['tables_present'] = $present;
$out['tables_row_counts'] = [];
foreach ($TABLES as $t) {
    if ($present[$t]) {
        q("n:$t", fn () => (int) $db->table($t)->count(), $out['tables_row_counts']);
    }
}
$out['columns'] = [];
foreach (array_keys(array_filter($present)) as $t) {
    q($t, fn () => collect($db->select("SHOW COLUMNS FROM `$t`"))->map(fn ($c) => $c->Field . ' ' . $c->Type . ($c->Null === 'YES' ? ' NULL' : ''))->all(), $out['columns']);
}

// 2. The clock's own record
if ($present['g2g_platform_task_runs']) {
    $T = 'g2g_platform_task_runs';
    q('ledger_summary', fn () => (array) $db->selectOne("SELECT COUNT(*) n, MIN(started_at) first_at, MAX(started_at) last_at, SUM(finished_at IS NULL) open_rows, SUM(status IS NULL) status_null FROM `$T`"), $out);
    q('ledger_by_status', fn () => $db->select("SELECT status, COUNT(*) n FROM `$T` GROUP BY status"), $out);
    q('ledger_by_host', fn () => $db->select("SELECT host, COUNT(*) n, MIN(started_at) first_at, MAX(started_at) last_at FROM `$T` GROUP BY host ORDER BY n DESC LIMIT 12"), $out);
    q('ledger_last_run_per_task', fn () => $db->select("SELECT task_key, COUNT(*) n, MAX(started_at) last_at, SUM(finished_at IS NULL) open_rows FROM `$T` GROUP BY task_key ORDER BY last_at DESC LIMIT 60"), $out);
    q('ledger_runs_last_24h_utc', fn () => (int) $db->selectOne("SELECT COUNT(*) n FROM `$T` WHERE started_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY")->n, $out);
}
if ($present['g2g_platform_scheduled_tasks']) {
    q('overrides_by_task', fn () => $db->select('SELECT task_key, disabled, COUNT(*) n FROM g2g_platform_scheduled_tasks GROUP BY task_key, disabled'), $out);
}
if ($present['gtm_system_state']) {
    q('gtm_system_state_keys', fn () => $db->select('SELECT state_key, updated_at FROM gtm_system_state ORDER BY updated_at DESC LIMIT 20'), $out);
}

// 3. Queue
if ($present['jobs']) {
    q('jobs_by_queue', fn () => $db->select('SELECT queue, COUNT(*) n, MIN(FROM_UNIXTIME(created_at)) oldest, SUM(attempts > 0) attempted, SUM(reserved_at IS NOT NULL) reserved FROM jobs GROUP BY queue'), $out);
}
if ($present['failed_jobs']) {
    q('failed_jobs_by_queue', fn () => $db->select('SELECT queue, COUNT(*) n, MIN(failed_at) oldest, MAX(failed_at) newest FROM failed_jobs GROUP BY queue'), $out);
}

// 4. Event bus: are triggers reaching a consumer at all?
if ($present['g2g_event']) {
    q('events_summary', fn () => (array) $db->selectOne('SELECT COUNT(*) n, COUNT(DISTINCT type) types, MIN(occurred_at) oldest, MAX(occurred_at) newest FROM g2g_event'), $out);
    q('events_top_types', fn () => $db->select('SELECT type, COUNT(*) n FROM g2g_event GROUP BY type ORDER BY n DESC LIMIT 15'), $out);
}
if ($present['g2g_event'] && $present['g2g_event_delivery']) {
    q('delivery_by_status', fn () => $db->select('SELECT status, COUNT(*) n, MAX(completed_at) last_done FROM g2g_event_delivery GROUP BY status'), $out);
    q('delivery_by_consumer_status', fn () => $db->select('SELECT consumer, status, COUNT(*) n FROM g2g_event_delivery GROUP BY consumer, status ORDER BY consumer LIMIT 80'), $out);
    q('events_with_no_delivery_row', fn () => (int) $db->selectOne('SELECT COUNT(*) n FROM g2g_event e WHERE NOT EXISTS (SELECT 1 FROM g2g_event_delivery d WHERE d.event_id = e.id)')->n, $out);
    q('delivery_indexes', fn () => collect($db->select('SHOW INDEX FROM g2g_event_delivery'))->map(fn ($i) => $i->Key_name . ($i->Non_unique ? '' : ' UNIQUE') . ' ' . $i->Column_name)->all(), $out);
}

// 5. Approvals (platform chains, leave twin) and GTM automations
if ($present['g2g_platform_workflows']) {
    q('platform_chains_by_flow_status', fn () => $db->select('SELECT flow_key, status, COUNT(*) n FROM g2g_platform_workflows GROUP BY flow_key, status'), $out);
}
if ($present['g2g_platform_approval_steps']) {
    q('platform_approval_steps_by_status', fn () => $db->select('SELECT status, COUNT(*) n, MIN(pending_since) oldest_pending FROM g2g_platform_approval_steps GROUP BY status'), $out);
}
if ($present['hrms_leave_approval_steps']) {
    q('leave_steps_by_status', fn () => $db->select('SELECT status, COUNT(*) n, MIN(pending_since) oldest_pending FROM hrms_leave_approval_steps GROUP BY status'), $out);
}
if ($present['gtm_workflows']) {
    q('gtm_workflows_by_status_trigger', fn () => $db->select('SELECT status, trigger_event, COUNT(*) n FROM gtm_workflows GROUP BY status, trigger_event ORDER BY n DESC LIMIT 40'), $out);
}
if ($present['gtm_workflow_runs']) {
    q('gtm_runs_by_status', fn () => $db->select('SELECT status, COUNT(*) n, MIN(created_at) first_at, MAX(created_at) last_at, MAX(attempts) max_attempts FROM gtm_workflow_runs GROUP BY status'), $out);
    q('gtm_runs_waiting_for_a_clock', fn () => $db->select("SELECT status, MIN(next_attempt_at) oldest_due, COUNT(*) n FROM gtm_workflow_runs WHERE status IN ('queued','retry_wait','running') GROUP BY status"), $out);
}

// 6. Other "is it due" stores
foreach (['report_schedules', 'task_management_recurrences', 'task_management_calendar_recurrences', 'task_management_calendar_reminders'] as $t) {
    if ($present[$t]) {
        q("shape:$t", fn () => (array) $db->selectOne("SELECT COUNT(*) n, MIN(created_at) first_at, MAX(created_at) last_at FROM `$t`"), $out);
    }
}

// 7. Time zone of each organisation (decides the default zone of a schedule)
if ($present['tenant_setting']) {
    q('tenant_setting_org_timezone', function () use ($db) {
        $cols = collect($db->select('SHOW COLUMNS FROM tenant_setting'))->pluck('Field')->all();
        $keyCol = in_array('key', $cols, true) ? '`key`' : (in_array('setting_key', $cols, true) ? 'setting_key' : null);
        $valCol = in_array('value', $cols, true) ? 'value' : (in_array('setting_value', $cols, true) ? 'setting_value' : null);
        if ($keyCol === null || $valCol === null) {
            return ['error' => 'unknown columns: ' . implode(',', $cols)];
        }

        return $db->select("SELECT $valCol AS tz, COUNT(*) n FROM tenant_setting WHERE $keyCol = 'org.timezone' GROUP BY $valCol ORDER BY n DESC LIMIT 12");
    }, $out);
}

// 8. Migration state (the two hosts have different recorded migrations)
q('migrations', fn () => [
    'count' => (int) $db->table('migrations')->count(),
    'last_8' => $db->table('migrations')->orderByDesc('id')->limit(8)->pluck('migration')->all(),
], $out);

// 9. The six module rows that gate Platform Services (resolved by access_link, ids differ per host)
q('platform_services_menu_rows', fn () => $db->select("SELECT id, menu_name, access_link, status, parent_id FROM tblmenumaster_g2g WHERE access_link LIKE '/platform-services/%' AND deleted_at IS NULL ORDER BY access_link"), $out);

// ---- write the two files
$stamp = date('Ymd');
@mkdir($outDir, 0777, true);
file_put_contents("$outDir/ws_measure-$conn-$stamp.json", json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

$schema = "-- SHOW CREATE TABLE as host $conn really has it, " . date('c') . "\n-- tables absent on this host are listed as comments\n\n";
foreach ($TABLES as $t) {
    if (! $present[$t]) {
        $schema .= "-- ABSENT: $t\n";
        continue;
    }
    try {
        $row = (array) $db->selectOne("SHOW CREATE TABLE `$t`");
        $schema .= ($row['Create Table'] ?? json_encode($row)) . ";\n\n";
    } catch (Throwable $e) {
        $schema .= "-- ERROR on $t: " . substr($e->getMessage(), 0, 160) . "\n";
    }
}
file_put_contents("$outDir/schema-$conn-$stamp.sql", $schema);

echo "wrote $outDir/ws_measure-$conn-$stamp.json and schema-$conn-$stamp.sql\n";
echo 'host=' . $out['host'] . ' db=' . $out['database'] . ' version=' . ($out['server']['version'] ?? '?') . "\n";
