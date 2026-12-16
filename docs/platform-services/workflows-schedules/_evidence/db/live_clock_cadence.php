<?php
// READ ONLY. How often does the live clock really fire? Gaps between the last 40 `automations:tick` ledger rows on db3 (live), and which tasks ran in the last 3 hours.
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require_once 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$db = DB::connection('live');
$db->statement('SET SESSION TRANSACTION READ ONLY');
echo 'db3 now (server clock): ' . $db->selectOne('SELECT NOW() n')->n . "\n";
$rows = $db->table('g2g_platform_task_runs')->where('task_key', 'automations:tick')->orderByDesc('id')->limit(40)->get(['id', 'started_at', 'status'])->all();
echo 'last ' . count($rows) . " automations:tick ledger rows (newest first), minutes since the next-older one:\n";
$prev = null;
$gaps = [];
foreach ($rows as $r) {
    $t = strtotime($r->started_at);
    $gap = $prev === null ? null : round(($prev - $t) / 60, 1);
    if ($gap !== null) { $gaps[] = $gap; }
    echo sprintf("  #%d %s %s %s\n", $r->id, $r->started_at, $r->status ?? 'NULL', $gap === null ? '' : '(+' . $gap . ' min after this one)');
    $prev = $t;
}
if ($gaps) {
    sort($gaps);
    echo 'gap minutes: min ' . $gaps[0] . ', median ' . $gaps[(int) (count($gaps) / 2)] . ', max ' . end($gaps) . "\n";
}
$hb = $db->table('g2g_automation_heartbeat')->get(['host', 'last_tick_at', 'ticks', 'last_error'])->all();
echo 'heartbeat: ' . json_encode($hb) . "\n";
echo "tasks that ran in the last 3 hours (count):\n";
foreach ($db->select("SELECT task_key, COUNT(*) n, MAX(started_at) last_at FROM g2g_platform_task_runs WHERE started_at >= NOW() - INTERVAL 3 HOUR GROUP BY task_key ORDER BY n DESC LIMIT 14") as $r) {
    echo sprintf("  %-34s %3d  last %s\n", $r->task_key, $r->n, $r->last_at);
}
