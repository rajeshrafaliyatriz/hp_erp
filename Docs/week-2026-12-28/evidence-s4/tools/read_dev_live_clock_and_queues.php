<?php
/*
 * READ-ONLY look for session S4 (30 Dec 2026): the clock's real cadence, what the scheduler has run, what waits in the queues, the organisation list and the first-run counts.
 *   python w4db.py <dev|live> -- php s4_read.php <dev|live> [section ...]
 * Sections (default: all): clock, tasks, queues, orgs, plans.  Proves the host before reading; the session is made READ ONLY; prints no credential, no payload, no personal data
 * (queue rows are shown by class name and time only; ledger text is cut to 100 characters).
 */
chdir('C:/Users/MILAN/Downloads/hp_erp'); // the main tree has no cached config, so the child's environment (host, user, password) is what the framework uses
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$label = $argv[1] ?? '';
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
if (! isset($expect[$label])) {
    fwrite(STDERR, "usage: php s4_read.php <dev|live> [clock|tasks|queues|orgs|plans ...]\n");
    exit(2);
}
$cfg = config('database.connections.' . config('database.default'));
echo "label {$label} -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
if (! str_contains((string) $cfg['host'], $expect[$label])) {
    fwrite(STDERR, "REFUSED: the host is not {$expect[$label]}\n");
    exit(2);
}
DB::statement('SET SESSION TRANSACTION READ ONLY');
$want = array_slice($argv, 2);
$on = fn (string $s) => $want === [] || in_array($s, $want, true);
$has = fn (string $t) => count(DB::select("SHOW TABLES LIKE '" . $t . "'")) > 0;
$cols = function (string $t) use ($has): array {
    return $has($t) ? array_map(fn ($r) => $r->Field, DB::select("SHOW COLUMNS FROM `$t`")) : [];
};
$one = fn (string $sql, array $b = []) => DB::selectOne($sql, $b);

$v = $one('select version() v, utc_timestamp() u, now() n, @@time_zone tz, @@global.time_zone gtz');
echo "server {$v->v}; UTC now {$v->u}; server NOW() {$v->n}; session tz {$v->tz}; global tz {$v->gtz}\n";

if ($on('clock')) {
    echo "\n=== CLOCK: automations:tick in g2g_platform_task_runs (started_at is UTC) ===\n";
    if (! $has('g2g_platform_task_runs')) { echo "(no table g2g_platform_task_runs)\n"; } else {
        $c = $cols('g2g_platform_task_runs');
        echo 'columns: ' . implode(', ', $c) . "\n";
        $tot = $one("select count(*) n, min(started_at) a, max(started_at) b from g2g_platform_task_runs where task_key = 'automations:tick'");
        echo "automations:tick rows ever: {$tot->n}; first {$tot->a}; last {$tot->b}\n";
        foreach ([60 => '1 hour', 180 => '3 hours', 1440 => '24 hours', 2880 => '48 hours'] as $min => $name) {
            $r = $one("select count(*) n from g2g_platform_task_runs where task_key = 'automations:tick' and started_at >= (utc_timestamp() - interval $min minute)");
            echo "  rows in the last $name: {$r->n}\n";
        }
        $rows = DB::select("select id, started_at, status, host from g2g_platform_task_runs where task_key = 'automations:tick' order by id desc limit 80");
        echo 'last ' . count($rows) . " rows, newest first (minutes after the next-older row):\n";
        $prev = null; $gaps = []; $mins = [];
        foreach ($rows as $i => $r) {
            $t = strtotime($r->started_at . ' UTC');
            $gap = $prev === null ? null : round(($prev - $t) / 60, 2);
            if ($gap !== null) { $gaps[] = $gap; }
            $mins[(int) date('i', $t)] = true;
            if ($i < 14) { echo sprintf("  #%d %s %s %s%s\n", $r->id, $r->started_at, $r->status ?? 'NULL', $r->host ?? '', $gap === null ? '' : " (older by {$gap} min)"); }
            $prev = $t;
        }
        if ($gaps) {
            sort($gaps);
            $n = count($gaps);
            echo "gap minutes over the last $n gaps: min {$gaps[0]}, median {$gaps[(int) ($n / 2)]}, p90 {$gaps[(int) floor($n * 0.9)]}, max " . end($gaps) . "\n";
            echo 'distinct minutes-of-the-hour seen: ' . count($mins) . ' (' . implode(',', array_keys($mins)) . ")\n";
        }
        if ($has('g2g_automation_heartbeat')) {
            echo "\nheartbeat rows (last_error shown as a length only):\n";
            foreach (DB::select('select host, last_tick_at, last_ok_at, ticks, last_duration_ms, length(last_error) le from g2g_automation_heartbeat order by last_tick_at desc limit 5') as $h) {
                echo "  host {$h->host}; last tick {$h->last_tick_at}; last ok {$h->last_ok_at}; ticks {$h->ticks}; last duration {$h->last_duration_ms} ms; error length " . ($h->le ?? 0) . "\n";
            }
        } else { echo "(no table g2g_automation_heartbeat)\n"; }
    }
}

if ($on('tasks') && $has('g2g_platform_task_runs')) {
    echo "\n=== TASKS: what the scheduler has recorded (UTC) ===\n";
    echo "per task, last 24 hours: runs / ok / failed / skipped / open(NULL) / first run ever / last run\n";
    $rows = DB::select("select task_key, count(*) n, sum(status='ok') ok, sum(status='failed') f, sum(status='skipped') s, sum(status is null) o, max(started_at) last_at
        from g2g_platform_task_runs where started_at >= (utc_timestamp() - interval 24 hour) group by task_key order by n desc limit 60");
    $first = [];
    foreach (DB::select('select task_key, min(started_at) a, count(*) n from g2g_platform_task_runs group by task_key') as $r) { $first[$r->task_key] = $r; }
    foreach ($rows as $r) {
        echo sprintf("  %-46s %5d %5d %4d %5d %4d  first %s  last %s\n", $r->task_key, $r->n, $r->ok, $r->f, $r->s, $r->o, $first[$r->task_key]->a ?? '?', $r->last_at);
    }
    echo "\njobs that first ran in the last 5 days (ledger first row), newest first:\n";
    $recent = array_filter($first, fn ($r) => strtotime($r->a . ' UTC') >= time() - 5 * 86400);
    usort($recent, fn ($a, $b) => strcmp($b->a, $a->a));
    foreach ($recent as $k => $r) { echo "  {$r->a}  runs so far {$r->n}\n"; }
    echo "\nmost frequent ledger messages (status | first 100 characters | count):\n";
    foreach (DB::select("select status, left(replace(replace(output_head, char(10), ' '), char(13), ' '), 100) m, count(*) n from g2g_platform_task_runs group by status, left(replace(replace(output_head, char(10), ' '), char(13), ' '), 100) order by n desc limit 25") as $r) {
        echo '  ' . str_pad((string) ($r->status ?? 'NULL'), 8) . '| ' . $r->m . ' | ' . $r->n . "\n";
    }
}

if ($on('queues')) {
    echo "\n=== QUEUES ===\n";
    foreach (['jobs', 'failed_jobs', 'job_batches'] as $t) {
        echo "$t: " . ($has($t) ? $one("select count(*) n from `$t`")->n . ' rows' : '(no table)') . "\n";
    }
    if ($has('jobs')) {
        echo "jobs by queue: rows / oldest created / newest created / with attempts>0 / reserved:\n";
        foreach (DB::select('select queue, count(*) n, from_unixtime(min(created_at)) a, from_unixtime(max(created_at)) b, sum(attempts>0) att, sum(reserved_at is not null) res from jobs group by queue') as $r) {
            echo "  {$r->queue}: {$r->n} / {$r->a} / {$r->b} / {$r->att} / {$r->res}\n";
        }
        echo "jobs by queue and class (display name only):\n";
        $count = [];
        foreach (DB::select('select queue, payload from jobs order by id limit 3000') as $r) {
            $p = json_decode($r->payload, true);
            $name = is_array($p) ? ($p['displayName'] ?? ($p['job'] ?? '?')) : '?';
            $count[$r->queue][$name] = ($count[$r->queue][$name] ?? 0) + 1;
        }
        foreach ($count as $q => $names) { foreach ($names as $n => $k) { echo "  $q  $n  x$k\n"; } }
    }
    if ($has('failed_jobs')) {
        echo "failed_jobs by queue: ";
        foreach (DB::select('select queue, count(*) n, min(failed_at) a, max(failed_at) b from failed_jobs group by queue') as $r) { echo "[{$r->queue}: {$r->n}, {$r->a} to {$r->b}] "; }
        echo "\n";
        foreach (DB::select("select left(replace(exception, char(10), ' '), 90) e, count(*) n from failed_jobs group by left(replace(exception, char(10), ' '), 90) order by n desc limit 5") as $r) { echo "  {$r->n} x {$r->e}\n"; }
    }
}

if ($on('orgs') && $has('school_setup')) {
    echo "\n=== ORGANISATIONS (school_setup: id, name) ===\n";
    foreach (DB::select('select id, SchoolName from school_setup order by id limit 80') as $r) { echo "  {$r->id}  {$r->SchoolName}\n"; }
}

if ($on('plans')) {
    echo "\n=== FIRST-RUN COUNTS: open development plans past their due date ===\n";
    $t = 's_competency_development_plans';
    if (! $has($t)) { echo "(no table $t)\n"; } else {
        $c = $cols($t);
        echo 'columns: ' . implode(', ', $c) . "\n";
        $tenant = in_array('sub_institute_id', $c, true) ? 'sub_institute_id' : null;
        $approval = in_array('approval_status', $c, true) ? " and (approval_status is null or lower(approval_status) <> 'rejected')" : '';
        $done = in_array('completed_at', $c, true) ? ' and (completed_at is null)' : '';
        $base = "from `$t` where lower(status) in ('active','overdue') and due_date is not null and due_date < curdate()" . $done . $approval;
        if ($tenant) {
            echo "per tenant: all overdue / due within the last 30 days / within the last 7 days / within the last 1 day:\n";
            foreach (DB::select("select $tenant t, count(*) n, sum(due_date >= curdate() - interval 30 day) d30, sum(due_date >= curdate() - interval 7 day) d7, sum(due_date >= curdate() - interval 1 day) d1 $base group by $tenant order by n desc limit 40") as $r) {
                echo "  tenant {$r->t}: {$r->n} / {$r->d30} / {$r->d7} / {$r->d1}\n";
            }
        } else {
            $r = $one("select count(*) n $base");
            echo "overdue open plans (no tenant column): {$r->n}\n";
        }
        if ($has('g2g_event')) {
            $ec = $cols('g2g_event');
            echo "g2g_event columns: " . implode(', ', $ec) . "\n";
            $typeCol = in_array('event_type', $ec, true) ? 'event_type' : (in_array('type', $ec, true) ? 'type' : null);
            $timeCol = in_array('recorded_at', $ec, true) ? 'recorded_at' : (in_array('occurred_at', $ec, true) ? 'occurred_at' : null);
            if ($typeCol && $timeCol) {
                $r = $one("select count(*) n, min(`$timeCol`) a, max(`$timeCol`) b from g2g_event where `$typeCol` = 'development_plan.overdue'");
                echo "development_plan.overdue events recorded so far: {$r->n} ({$r->a} to {$r->b})\n";
                foreach (DB::select("select sub_institute_id t, count(*) n from g2g_event where `$typeCol` = 'development_plan.overdue' group by sub_institute_id order by n desc limit 10") as $e) { echo "  tenant {$e->t}: {$e->n} events\n"; }
            }
        }
    }
}
echo "\n(done; read only)\n";
