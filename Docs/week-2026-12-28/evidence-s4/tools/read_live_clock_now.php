<?php
/*
 * READ-ONLY (S4, 30 Dec 2026, ~15:10 IST): is the live clock working NOW? Asked after the server person's first command (the listing of storage/logs/schedule-*.log) showed apache-owned files written
 * at 15:00 and 15:03 today. Reads the run ledger (g2g_platform_task_runs) and the clock's heartbeat; prints no payload, no credential, no personal data (a failed row's text is cut to 160 characters).
 *   python -I run_readonly_tool.py <dev|live> <absolute path of this file>
 * The host is proved before reading and the session is made READ ONLY. No window function (live is MariaDB 10.1).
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
$now = DB::selectOne('select utc_timestamp() u');
echo "label {$label}, host {$cfg['host']}; the database says it is {$now->u} UTC (India time is 5 h 30 min later)\n";

echo "\n--- the clock's heartbeat rows ---\n";
foreach (DB::select('select * from g2g_automation_heartbeat') as $r) {
    $a = (array) $r;
    unset($a['pid']);
    echo '  ' . json_encode($a) . "\n";
}

echo "\n--- automations:tick, every 10 minutes (UTC, day and hour:minute), newest first: ok / failed / other ---\n";
foreach (DB::select("select concat(date_format(started_at, '%d %H:'), lpad(floor(minute(started_at) / 10) * 10, 2, '0')) bucket,
        sum(status = 'ok') ok, sum(status = 'failed') failed, sum(status not in ('ok','failed')) other, count(*) n, max(started_at) newest
    from g2g_platform_task_runs where task_key = 'automations:tick' and started_at >= (utc_timestamp() - interval 4 hour)
    group by bucket order by newest desc limit 30") as $r) {
    echo sprintf("  %s  ok %3d  failed %3d  other %3d  (of %3d)  newest %s\n", $r->bucket, $r->ok, $r->failed, $r->other, $r->n, $r->newest);
}

echo "\n--- the outage as the ledger tells it for automations:tick ---\n";
$one = fn (string $sql, array $b = []) => DB::selectOne($sql, $b)->t ?? null;
$lastFailed = $one("select max(started_at) t from g2g_platform_task_runs where task_key = 'automations:tick' and status = 'failed'");
$firstOkAfter = $lastFailed ? $one("select min(started_at) t from g2g_platform_task_runs where task_key = 'automations:tick' and status = 'ok' and started_at > ?", [$lastFailed]) : null;
$lastOk = $one("select max(started_at) t from g2g_platform_task_runs where task_key = 'automations:tick' and status = 'ok'");
$firstFailed = $one("select min(started_at) t from g2g_platform_task_runs where task_key = 'automations:tick' and status = 'failed' and started_at >= '2026-12-29 06:00:00'");
echo "  first failed start since 29 Dec 06:00 UTC : {$firstFailed}\n";
echo "  newest failed start                       : {$lastFailed}\n";
echo "  first ok start AFTER the newest failed one: " . ($firstOkAfter ?? '(none yet)') . "\n";
echo "  newest ok start                           : {$lastOk}\n";
$n60 = DB::selectOne("select sum(status = 'ok') ok, sum(status = 'failed') failed, count(*) n from g2g_platform_task_runs where task_key = 'automations:tick' and started_at >= (utc_timestamp() - interval 60 minute)");
$n10 = DB::selectOne("select sum(status = 'ok') ok, sum(status = 'failed') failed, count(*) n from g2g_platform_task_runs where task_key = 'automations:tick' and started_at >= (utc_timestamp() - interval 10 minute)");
echo "  last 60 minutes: ok {$n60->ok}, failed {$n60->failed}, of {$n60->n};  last 10 minutes: ok {$n10->ok}, failed {$n10->failed}, of {$n10->n}\n";

echo "\n--- every task that started in the last 3 days ---\n";
$rows = DB::select("select t.task_key,
        (select count(*) from g2g_platform_task_runs x where x.task_key = t.task_key and x.started_at >= (utc_timestamp() - interval 90 minute) and x.status = 'ok') ok90,
        (select count(*) from g2g_platform_task_runs x where x.task_key = t.task_key and x.started_at >= (utc_timestamp() - interval 90 minute) and x.status = 'failed') failed90,
        (select max(x.started_at) from g2g_platform_task_runs x where x.task_key = t.task_key and x.status = 'ok') last_ok,
        (select max(x.started_at) from g2g_platform_task_runs x where x.task_key = t.task_key and x.status = 'failed') last_failed
    from (select distinct task_key from g2g_platform_task_runs where started_at >= (utc_timestamp() - interval 3 day)) t order by t.task_key");
echo sprintf("  %-40s %5s %7s  %-19s  %-19s\n", 'task', 'ok90m', 'fail90m', 'newest ok (UTC)', 'newest failed (UTC)');
foreach ($rows as $r) {
    echo sprintf("  %-40s %5d %7d  %-19s  %-19s\n", $r->task_key, $r->ok90, $r->failed90, substr((string) $r->last_ok, 0, 19), substr((string) $r->last_failed, 0, 19));
}

echo "\n--- the 3 newest failed rows of any task (text cut to 160 characters) ---\n";
foreach (DB::select("select task_key, started_at, exit_code, duration_ms, left(output_head, 160) o from g2g_platform_task_runs where status = 'failed' order by id desc limit 3") as $r) {
    echo "  {$r->started_at} {$r->task_key} exit {$r->exit_code} {$r->duration_ms} ms: " . str_replace(["\r", "\n"], ' ', (string) $r->o) . "\n";
}
echo "\n(done; read only)\n";
