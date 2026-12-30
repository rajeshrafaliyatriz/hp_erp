<?php
/*
 * READ-ONLY (S4, 30 Dec 2026): what the "sending" jobs will find waiting when the clock works again. Counts only, no names, no text, no addresses.
 *   python -I s4_run.py <dev|live> s4_read4.php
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
$now = DB::selectOne('select utc_timestamp() u, now() l');
echo "label {$label}, host {$cfg['host']}; UTC now {$now->u}; server NOW() {$now->l}; app timezone " . config('app.timezone') . "\n";

function cols(string $table): array
{
    try {
        return array_map(fn ($c) => $c->Field, DB::select("show columns from `{$table}`"));
    } catch (Throwable $e) {
        return [];
    }
}

/* 1. Social posts */
echo "\n=== g2g_social_posts ===\n";
$c = cols('g2g_social_posts');
echo $c ? 'columns: ' . implode(', ', $c) . "\n" : "table not there\n";
if ($c) {
    foreach (DB::select('select status, count(*) n from g2g_social_posts' . (in_array('deleted_at', $c, true) ? ' where deleted_at is null' : '') . ' group by status order by status') as $r) {
        echo "  status {$r->status}: {$r->n}\n";
    }
    if (in_array('scheduled_for', $c, true)) {
        $w = in_array('deleted_at', $c, true) ? ' and deleted_at is null' : '';
        $a = DB::selectOne("select count(*) n, min(scheduled_for) first_at from g2g_social_posts where status in ('scheduled','publishing') and scheduled_for is not null and scheduled_for <= utc_timestamp(){$w}");
        $b = DB::selectOne("select count(*) n from g2g_social_posts where status in ('scheduled','publishing') and scheduled_for is not null and scheduled_for <= now(){$w}");
        $f = DB::selectOne("select count(*) n from g2g_social_posts where status in ('scheduled','publishing') and scheduled_for is not null and scheduled_for > utc_timestamp(){$w}");
        echo "  scheduled or publishing and due by UTC now: {$a->n} (oldest due time {$a->first_at}); by the server's own NOW(): {$b->n}; scheduled for later: {$f->n}\n";
    }
}
$t = cols('g2g_social_post_targets');
if ($t) {
    echo "targets columns: " . implode(', ', $t) . "\n";
    foreach (DB::select('select status, count(*) n from g2g_social_post_targets group by status order by status') as $r) {
        echo "  target status {$r->status}: {$r->n}\n";
    }
}

/* 2. Communication messages */
echo "\n=== g2g_comm_message ===\n";
$c = cols('g2g_comm_message');
echo $c ? 'columns: ' . implode(', ', $c) . "\n" : "table not there\n";
if ($c && in_array('state', $c, true)) {
    foreach (DB::select('select state, count(*) n from g2g_comm_message group by state order by state') as $r) {
        echo "  state {$r->state}: {$r->n}\n";
    }
    if (in_array('not_before', $c, true)) {
        $r = DB::selectOne("select count(*) n, min(not_before) first_at from g2g_comm_message where state = 'waiting' and (not_before is null or not_before <= utc_timestamp())");
        echo "  waiting and due by UTC now: {$r->n} (oldest not_before {$r->first_at})\n";
    }
    if (in_array('expires_at', $c, true)) {
        $r = DB::selectOne("select count(*) n from g2g_comm_message where state = 'waiting' and expires_at is not null and expires_at <= utc_timestamp()");
        echo "  waiting and already past expires_at (would be swept, not sent): {$r->n}\n";
    }
}

/* 3. Report schedules */
echo "\n=== report_schedules ===\n";
$c = cols('report_schedules');
echo $c ? 'columns: ' . implode(', ', $c) . "\n" : "table not there\n";
if ($c) {
    $where = in_array('is_active', $c, true) ? 'where is_active = 1' : (in_array('active', $c, true) ? 'where active = 1' : '');
    $r = DB::selectOne("select count(*) n from report_schedules {$where}");
    echo "  active schedules: {$r->n}\n";
    if (in_array('frequency', $c, true)) {
        foreach (DB::select("select frequency, count(*) n from report_schedules {$where} group by frequency") as $x) {
            echo "  frequency {$x->frequency}: {$x->n}\n";
        }
    }
}

/* 4. Calendar reminders */
echo "\n=== calendar reminders ===\n";
foreach (['calendar_event_reminders', 'g2g_calendar_reminders', 'calendar_reminders', 'g2g_calendar_event_reminder'] as $table) {
    $c = cols($table);
    if ($c) {
        echo "table {$table}: " . implode(', ', $c) . "\n";
    }
}

/* 5. Approvals past their SLA, tickets past SLA */
echo "\n=== approval steps ===\n";
$c = cols('g2g_platform_approval_steps');
echo $c ? 'columns: ' . implode(', ', $c) . "\n" : "table not there\n";
if ($c && in_array('status', $c, true)) {
    foreach (DB::select('select status, count(*) n from g2g_platform_approval_steps group by status order by status') as $r) {
        echo "  status {$r->status}: {$r->n}\n";
    }
    $r = DB::selectOne('select count(*) n from g2g_platform_approval_steps');
    echo "  rows in total: {$r->n}\n";
    if (in_array('pending_since', $c, true) && in_array('sla_hours', $c, true) && in_array('escalated_at', $c, true)) {
        $r = DB::selectOne("select count(*) n from g2g_platform_approval_steps where status = 'pending'");
        echo "  pending in total: {$r->n}\n";
        $r = DB::selectOne("select count(*) n from g2g_platform_approval_steps where status = 'pending' and escalated_at is null and sla_hours is not null and sla_hours > 0 and pending_since <= (utc_timestamp() - interval sla_hours hour)");
        echo "  pending, never escalated, waiting longer than its own sla_hours (UTC): {$r->n}\n";
    }
}

echo "\n(done; read only)\n";
