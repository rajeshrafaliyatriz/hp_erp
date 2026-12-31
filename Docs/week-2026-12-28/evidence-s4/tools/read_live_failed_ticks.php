<?php
/*
 * READ-ONLY (S4, 30 Dec 2026): why do the per-minute scheduler rows say "failed" while the work printed its summary? Focused look at g2g_platform_task_runs.
 *   python s4_run.py <dev|live> s4_read2.php
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$label = $argv[1] ?? '';
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
if (! isset($expect[$label])) { fwrite(STDERR, "usage\n"); exit(2); }
$cfg = config('database.connections.' . config('database.default'));
if (! str_contains((string) $cfg['host'], $expect[$label])) { fwrite(STDERR, "REFUSED: the host is not {$expect[$label]}\n"); exit(2); }
DB::statement('SET SESSION TRANSACTION READ ONLY');
echo "label {$label}, host {$cfg['host']}\n";

echo "\n--- automations:tick, last 24 h: status and exit code by minute-of-the-hour group ---\n";
foreach (DB::select("select status, exit_code, (minute(started_at) in (0,30)) on_half, count(*) n, min(started_at) a, max(started_at) b, round(avg(duration_ms)) avg_ms
   from g2g_platform_task_runs where task_key = 'automations:tick' and started_at >= (utc_timestamp() - interval 24 hour) group by status, exit_code, on_half order by n desc") as $r) {
    echo sprintf("  status %-7s exit %-4s on :00/:30 %s  n %5d  %s .. %s  avg %s ms\n", $r->status ?? 'NULL', $r->exit_code ?? 'NULL', $r->on_half, $r->n, $r->a, $r->b, $r->avg_ms);
}
echo "\n--- the 10 newest ok ticks (when do they happen?) ---\n";
foreach (DB::select("select id, started_at, exit_code, duration_ms from g2g_platform_task_runs where task_key = 'automations:tick' and status = 'ok' order by id desc limit 10") as $r) { echo "  #{$r->id} {$r->started_at} exit {$r->exit_code} {$r->duration_ms} ms\n"; }
echo "\n--- ticks around the newest ok tick that is NOT on :00/:30 ---\n";
$lastOk = DB::selectOne("select max(id) i from g2g_platform_task_runs where task_key = 'automations:tick' and status = 'ok' and minute(started_at) not in (0,30)");
echo '  ' . json_encode($lastOk) . "\n";
if ($lastOk && $lastOk->i) {
    foreach (DB::select('select id, started_at, status, exit_code from g2g_platform_task_runs where task_key = ? and id between ? and ? order by id', ['automations:tick', $lastOk->i - 3, $lastOk->i + 6]) as $r) { echo "  #{$r->id} {$r->started_at} {$r->status} exit {$r->exit_code}\n"; }
}

foreach (['automations:tick', 'signals:connectors:sync-scheduled', 'g2g:graph-drain', 'communications:dispatch', 'social:publish-due'] as $key) {
    echo "\n--- newest FAILED row of $key: exit code, duration, the output (first 1200 characters) ---\n";
    $r = DB::selectOne("select id, started_at, exit_code, duration_ms, left(output_head, 1200) o from g2g_platform_task_runs where task_key = ? and status = 'failed' order by id desc limit 1", [$key]);
    if (! $r) { echo "  (none)\n"; continue; }
    echo "  #{$r->id} {$r->started_at} exit {$r->exit_code} {$r->duration_ms} ms\n";
    echo '  ' . str_replace(["\r", "\n"], ['', "\n  "], (string) $r->o) . "\n";
}

echo "\n--- tasks that are not per-minute: at which minutes of the hour did they run, with status? ---\n";
foreach (['calendar:fire-reminders', 'events:project', 'gtm:tick'] as $key) {
    $m = DB::select("select minute(started_at) mi, status, count(*) n from g2g_platform_task_runs where task_key = ? and started_at >= (utc_timestamp() - interval 24 hour) group by mi, status order by mi, status limit 40", [$key]);
    echo "  $key: " . implode(' ', array_map(fn ($x) => ":{$x->mi}/{$x->status}x{$x->n}", $m)) . "\n";
}
echo "\n(done; read only)\n";
