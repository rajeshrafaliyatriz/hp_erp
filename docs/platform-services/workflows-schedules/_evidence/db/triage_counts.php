<?php
// READ ONLY. Card 1 triage of 16 Dec 2026: re-measure WS-002 (jobs), WS-003 (events without a delivery) and WS-004 (ledger rows left open) on dev (mysql) and db3 (live).
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require_once 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

function q($db, $label, $sql) {
    try {
        $rows = $db->select($sql);
        echo '  ' . $label . ': ' . json_encode($rows, JSON_UNESCAPED_SLASHES) . "\n";
    } catch (Throwable $e) {
        echo '  ' . $label . ': ERROR ' . substr($e->getMessage(), 0, 160) . "\n";
    }
}

foreach (['mysql' => 'dev', 'live' => 'db3'] as $conn => $name) {
    $db = DB::connection($conn);
    $db->statement('SET SESSION TRANSACTION READ ONLY');
    echo "== $name ($conn) " . $db->selectOne('SELECT VERSION() v')->v . ' | now ' . $db->selectOne('SELECT NOW() n')->n . "\n";
    q($db, 'WS-002 jobs', 'SELECT COUNT(*) total, SUM(attempts > 0) attempted, FROM_UNIXTIME(MIN(created_at)) oldest FROM jobs');
    q($db, 'WS-002 failed_jobs', 'SELECT COUNT(*) total FROM failed_jobs');
    q($db, 'WS-003 events', 'SELECT COUNT(*) total, SUM(NOT EXISTS (SELECT 1 FROM g2g_event_delivery d WHERE d.event_id = e.id)) without_delivery FROM g2g_event e');
    q($db, 'WS-003 last delivery', 'SELECT MAX(created_at) last_row FROM g2g_event_delivery');
    q($db, 'WS-004 ledger by status', 'SELECT status, COUNT(*) n, MAX(started_at) last_start FROM g2g_platform_task_runs GROUP BY status');
    q($db, 'WS-004 left open > 1 day', "SELECT COUNT(*) n FROM g2g_platform_task_runs WHERE status = 'running' AND started_at < NOW() - INTERVAL 1 DAY");
}
