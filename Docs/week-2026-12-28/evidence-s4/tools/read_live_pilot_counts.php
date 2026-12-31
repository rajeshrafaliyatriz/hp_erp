<?php
/*
 * READ-ONLY (S4, 30 Dec 2026): the before and after picture of the live pilot switch-on. Counts only (and the pilot workflow's own row), run BEFORE and AFTER `automations:switch-on-template ... --apply`,
 * so that what the command wrote can be told from what everybody else wrote in between. Prints no name, no e-mail, no payload.
 *   python -I run_readonly_tool.py <dev|live> <absolute path of this file> <tenant>
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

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

$count = function (string $table, ?string $where = null, array $b = []) {
    try {
        return (string) DB::selectOne("select count(*) n from {$table}" . ($where ? " where {$where}" : ''), $b)->n;
    } catch (Throwable $e) {
        return 'n/a';
    }
};

echo "\n--- row counts (everybody's, then this organisation's) ---\n";
$rows = [
    ['g2g_automation', null, 'sub_institute_id = ?'],
    ['g2g_automation_version', null, 'automation_id in (select id from g2g_automation where sub_institute_id = ?)'],
    ['g2g_automation_run', null, 'sub_institute_id = ?'],
    ['g2g_event', null, 'sub_institute_id = ?'],
    ['g2g_event_delivery', null, null],
    ['g2g_audit_log', null, 'sub_institute_id = ?'],
    ['g2g_notification', null, 'sub_institute_id = ?'],
    ['task', null, 'sub_institute_id = ?'],
    ['tbluser', null, 'sub_institute_id = ?'],
    ['tblgroupwise_rights_g2g', null, null],
];
foreach ($rows as [$t, , $w]) {
    $all = $count($t);
    $org = $w ? $count($t, $w, [$tenant]) : '-';
    echo sprintf("  %-28s all %8s   organisation %6s\n", $t, $all, $org);
}

echo "\n--- the organisation's people by profile (a change of rights would show here) ---\n";
foreach (DB::select('select user_profile_id p, count(*) n from tbluser where sub_institute_id = ? and status = 1 and deleted_at is null group by user_profile_id order by user_profile_id', [$tenant]) as $r) {
    echo "  profile {$r->p}: {$r->n} person(s)\n";
}

echo "\n--- the organisation's workflows ---\n";
$list = DB::select('select id, name, status, template_key, module, scope_type, created_at from g2g_automation where sub_institute_id = ? order by id', [$tenant]);
if ($list === []) { echo "  (none)\n"; }
foreach ($list as $r) {
    $v = DB::selectOne('select count(*) n, max(id) newest from g2g_automation_version where automation_id = ?', [$r->id]);
    echo sprintf("  #%d  %s  status %s  template %s  module %s  scope %s  created %s  versions %d\n", $r->id, $r->name, $r->status, $r->template_key ?? '-', $r->module, $r->scope_type, $r->created_at, $v->n);
}

echo "\n--- the newest 6 events and audit rows of the organisation (type or action only) ---\n";
foreach (DB::select('select type, occurred_at from g2g_event where sub_institute_id = ? order by id desc limit 6', [$tenant]) as $r) { echo "  event  {$r->occurred_at}  {$r->type}\n"; }
try {
    foreach (DB::select('select action, created_at from g2g_audit_log where sub_institute_id = ? order by id desc limit 6', [$tenant]) as $r) { echo "  audit  {$r->created_at}  {$r->action}\n"; }
} catch (Throwable $e) { echo "  (audit columns differ: " . substr($e->getMessage(), 0, 80) . ")\n"; }
echo "\n(done; read only)\n";
