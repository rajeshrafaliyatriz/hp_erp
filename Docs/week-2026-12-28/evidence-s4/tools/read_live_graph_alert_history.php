<?php
/*
 * READ-ONLY (S4, 30 Dec 2026): the one task that fails every 5 minutes while the clock is healthy, g2g:graph-outbox-health-alert: is it new, or older than the clock's outage?
 *   python -I run_readonly_tool.py <dev|live> <absolute path of this file>
 * Per day, for the last 10 days: runs / ok / failed, and the dead-letter figure its own message prints (the message is cut to 160 characters; no payload, no personal data).
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$label = $argv[1] ?? '';
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
if (! isset($expect[$label])) { fwrite(STDERR, "usage: <dev|live>\n"); exit(2); }
$cfg = config('database.connections.' . config('database.default'));
if (! str_contains((string) $cfg['host'], $expect[$label])) { fwrite(STDERR, "REFUSED: the host is not {$expect[$label]}\n"); exit(2); }
DB::statement('SET SESSION TRANSACTION READ ONLY');
echo "label {$label}, host {$cfg['host']}\n";

echo "\n--- g2g:graph-outbox-health-alert per day (UTC) ---\n";
foreach (DB::select("select date(started_at) d, count(*) n, sum(status = 'ok') ok, sum(status = 'failed') failed, min(started_at) a, max(started_at) b
    from g2g_platform_task_runs where task_key = 'g2g:graph-outbox-health-alert' and started_at >= (utc_timestamp() - interval 10 day) group by d order by d") as $r) {
    echo sprintf("  %s  runs %4d  ok %4d  failed %4d  %s .. %s\n", $r->d, $r->n, $r->ok, $r->failed, substr($r->a, 11, 8), substr($r->b, 11, 8));
}
echo "\n--- the figure in its own message, first and newest failed row in the window ---\n";
foreach (['asc', 'desc'] as $dir) {
    $r = DB::selectOne("select started_at, left(output_head, 160) o from g2g_platform_task_runs where task_key = 'g2g:graph-outbox-health-alert' and status = 'failed' and started_at >= (utc_timestamp() - interval 10 day) order by id {$dir} limit 1");
    echo '  ' . ($r ? "{$r->started_at}: " . str_replace(["\r", "\n"], ' ', (string) $r->o) : '(none)') . "\n";
}
echo "\n(done; read only)\n";
