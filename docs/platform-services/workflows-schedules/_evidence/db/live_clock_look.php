<?php
/** READ-ONLY look at whether anything ticks on a host: php live_clock_look.php <mysql|live> */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$c = $argv[1] ?? 'live';
$db = DB::connection($c);
$db->statement('SET SESSION TRANSACTION READ ONLY');
echo "== $c " . gmdate('Y-m-d H:i:s') . " UTC (now)\n";
echo 'engine heartbeat rows: ' . json_encode($db->table('g2g_automation_heartbeat')->get(['host', 'last_tick_at', 'ticks', 'last_error'])->all()) . "\n";
$since = gmdate('Y-m-d H:i:s', time() - 86400);
echo 'task-ledger rows in the last 24 h: ' . $db->table('g2g_platform_task_runs')->where('started_at', '>=', $since)->count() . "\n";
foreach ($db->table('g2g_platform_task_runs')->where('started_at', '>=', $since)->selectRaw('host, COUNT(*) AS n, MIN(started_at) AS first_at, MAX(started_at) AS last_at')->groupBy('host')->get() as $r) {
    echo "   host {$r->host}: {$r->n} rows, {$r->first_at} to {$r->last_at}\n";
}
echo 'the 6 newest ledger rows: ' . "\n";
foreach ($db->table('g2g_platform_task_runs')->orderByDesc('id')->limit(6)->get(['id', 'task_key', 'started_at', 'finished_at', 'status', 'host']) as $r) {
    echo "   #{$r->id} {$r->task_key} {$r->started_at} {$r->status} {$r->host}\n";
}
$last = $db->table('g2g_platform_task_runs')->max('started_at');
echo "newest ledger start: $last (" . round((time() - strtotime($last . ' UTC')) / 3600, 1) . " hours ago)\n";
