<?php
/*
 * READ-ONLY (S4, 30 Dec 2026): is the text of the failed scheduler rows real output or a stale output file?  python s4_run.py <dev|live> s4_read3.php
 * A command that really ran prints something that changes (timings, counts); a command that never started leaves its old output file in place, so every failed row would carry the SAME text.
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

echo "\n--- last 24 h, per task and status: rows / DISTINCT output texts / shortest and longest duration (ms) ---\n";
foreach (DB::select("select task_key, status, count(*) n, count(distinct output_head) d, min(duration_ms) lo, max(duration_ms) hi
   from g2g_platform_task_runs where started_at >= (utc_timestamp() - interval 24 hour) and task_key in ('automations:tick','communications:dispatch','g2g:graph-drain','signals:connectors:sync-scheduled','social:publish-due','social:agent-tick')
   group by task_key, status order by task_key, status") as $r) {
    echo sprintf("  %-38s %-7s rows %5d  distinct texts %4d  duration %s..%s ms\n", $r->task_key, $r->status ?? 'NULL', $r->n, $r->d, $r->lo, $r->hi);
}

echo "\n--- when did each per-minute task change from ok to failed (first failed row after 29 Dec 05:00 UTC)? ---\n";
foreach (['automations:tick', 'communications:dispatch', 'g2g:graph-drain', 'signals:connectors:sync-scheduled', 'social:publish-due', 'social:agent-tick', 'calendar:fire-reminders', 'gtm:tick'] as $k) {
    $f = DB::selectOne("select min(started_at) a from g2g_platform_task_runs where task_key = ? and status = 'failed' and started_at >= '2026-12-29 05:00:00'", [$k]);
    $o = DB::selectOne("select max(started_at) a from g2g_platform_task_runs where task_key = ? and status = 'ok'", [$k]);
    echo sprintf("  %-38s last ok row %s   first failed row since 29 Dec 05:00: %s\n", $k, $o->a ?? '-', $f->a ?? '-');
}

echo "\n--- the heartbeat versus the ledger ---\n";
$h = DB::selectOne('select max(last_tick_at) t, max(ticks) k from g2g_automation_heartbeat');
$l = DB::selectOne("select max(started_at) t, count(*) n from g2g_platform_task_runs where task_key = 'automations:tick' and started_at > (utc_timestamp() - interval 60 minute)");
echo "  heartbeat last tick {$h->t} (ticks {$h->k}); ledger: newest tick start {$l->t}, {$l->n} rows in the last hour\n";

echo "\n--- anything else that changed at the same time: ledger rows per hour, 29 Dec 03:00 to 08:00 UTC, ok vs failed ---\n";
foreach (DB::select("select date_format(started_at, '%d %H:00') h, sum(status = 'ok') ok, sum(status = 'failed') f, count(*) n from g2g_platform_task_runs
   where started_at >= '2026-12-29 03:00:00' and started_at < '2026-12-29 09:00:00' group by h order by h") as $r) {
    echo "  {$r->h}  ok {$r->ok}  failed {$r->f}  total {$r->n}\n";
}
echo "\n(done; read only)\n";
