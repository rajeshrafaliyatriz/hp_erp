<?php
/*
 * READ-ONLY (S4, 30 Dec 2026, ~15:40 IST): what the owner's "yes" (start the queue worker; make the live changes that are needed) can and cannot rest on. Prints no name, no e-mail, no payload.
 *   python -I run_readonly_tool.py <dev|live> <absolute path of this file> <tenant>
 * 1. the queues: rows per queue (oldest, tried, held by a worker), the class of each job (never its payload), failed jobs
 * 2. who holds which role in the pilot organisation: profile name and role key per person (ids only), and which profiles of that organisation (or global ones) are HR-manager profiles
 * 3. the tables and columns the switch-on command writes: do they exist on this host?
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

$label = $argv[1] ?? '';
$tenant = (int) ($argv[2] ?? 0);
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
if (! isset($expect[$label]) || $tenant <= 0) { fwrite(STDERR, "usage: <dev|live> <tenant>\n"); exit(2); }
$cfg = config('database.connections.' . config('database.default'));
if (! str_contains((string) $cfg['host'], $expect[$label])) { fwrite(STDERR, "REFUSED: the host is not {$expect[$label]}\n"); exit(2); }
DB::statement('SET SESSION TRANSACTION READ ONLY');
$now = DB::selectOne('select utc_timestamp() u');
echo "label {$label}, host {$cfg['host']}, organisation {$tenant}; the database says it is {$now->u} UTC\n";

echo "\n===== 1. the queues =====\n";
foreach (DB::select('select queue, count(*) n, min(created_at) oldest, max(attempts) max_attempts, sum(reserved_at is not null) held from jobs group by queue order by queue') as $r) {
    echo sprintf("  queue %-10s %4d row(s); oldest %s UTC; most tries %d; held by a worker %d\n", $r->queue, $r->n, date('Y-m-d H:i', (int) $r->oldest), $r->max_attempts, $r->held);
}
$total = DB::selectOne('select count(*) n from jobs')->n;
echo "  total rows in jobs: {$total}\n";
foreach (DB::select('select queue, payload from jobs order by id limit 50') as $r) {
    $p = json_decode((string) $r->payload, true);
    $classes[(string) $r->queue][(string) ($p['displayName'] ?? '?')] = ($classes[(string) $r->queue][(string) ($p['displayName'] ?? '?')] ?? 0) + 1;
}
foreach (($classes ?? []) as $queue => $list) {
    foreach ($list as $class => $n) { echo "  {$queue}: {$class} x {$n}\n"; }
}
$failed = DB::selectOne('select count(*) n, max(failed_at) newest from failed_jobs');
echo "  failed_jobs: {$failed->n} row(s); newest {$failed->newest}\n";

echo "\n===== 2. the roles in the pilot organisation (ids and role keys only) =====\n";
$profiles = DB::table('tbluserprofilemaster')->where(function ($q) use ($tenant) { $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'); })->get(['id', 'name', 'sub_institute_id']);
$hrProfiles = [];
foreach ($profiles as $p) {
    $key = RoleKey::forProfileId((int) $p->id);
    if ($key === 'hr_manager') { $hrProfiles[(int) $p->id] = $p->name . ($p->sub_institute_id === null ? ' (global)' : ' (this organisation)'); }
}
echo '  HR-manager profiles visible to the organisation: ' . ($hrProfiles === [] ? '(none)' : json_encode($hrProfiles)) . "\n";
$by = [];
foreach (DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->get(['id', 'user_profile_id']) as $u) {
    $pname = optional($profiles->firstWhere('id', $u->user_profile_id))->name ?? ('profile ' . $u->user_profile_id);
    $key = RoleKey::forProfileId((int) $u->user_profile_id) ?? '(no role key)';
    $by[$pname . ' => ' . $key][] = (int) $u->id;
}
ksort($by);
foreach ($by as $k => $ids) { echo sprintf("  %-46s %2d person(s): ids %s\n", $k, count($ids), implode(',', $ids)); }
echo '  all profiles of the organisation (and the global ones): ' . $profiles->count() . "\n";

echo "\n===== 3. the tables and columns the switch-on command writes =====\n";
foreach (['g2g_automation', 'g2g_automation_version', 'g2g_audit_log', 'g2g_event', 'g2g_event_delivery', 'g2g_automation_run', 'g2g_automation_heartbeat'] as $t) {
    $cols = DB::select('select column_name c, column_type t from information_schema.columns where table_schema = database() and table_name = ? order by ordinal_position', [$t]);
    echo "  {$t}: " . ($cols === [] ? 'MISSING' : count($cols) . ' columns') . "\n";
}
foreach (['g2g_automation' => ['template_key', 'status', 'definition_json', 'sub_institute_id', 'module', 'scope_type'], 'g2g_automation_version' => ['definition', 'definition_json', 'automation_id', 'version']] as $t => $want) {
    $have = array_map(fn ($r) => $r->c, DB::select('select column_name c from information_schema.columns where table_schema = database() and table_name = ?', [$t]));
    echo "  {$t}: " . implode(', ', array_map(fn ($c) => $c . (in_array($c, $have, true) ? ' yes' : ' no'), $want)) . "\n";
}
$v = DB::selectOne('select version() v');
echo "  database version: {$v->v}\n";
echo "\n(done; read only)\n";
