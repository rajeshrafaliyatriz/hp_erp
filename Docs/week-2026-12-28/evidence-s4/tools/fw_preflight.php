<?php
/*
 * READ-ONLY look before the first-workflow run (helper H2): proves the host is dev, that today is the day the expectations were written for, that the sentinel people are the ones the
 * expectations name, what the sentinel organisation holds now (so the leftovers can be counted afterwards) and that the sweep's template exists. Writes nothing.
 *
 *   php Docs/week-2026-12-28/evidence-s4/tools/fw_preflight.php
 */
require __DIR__ . '/fw_common.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

fw_guard();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$expected = fw_expected();
$today = now()->toDateString();
echo 'now ', fw_utc(), "; PHP today (the sweep's today) ", $today, "; expectations are for ", $expected['valid_only_on_date_utc'], "\n";
if ($today !== $expected['valid_only_on_date_utc']) {
    fwrite(STDERR, "REFUSED: today is not the day the expectations were written for\n");
    exit(3);
}

echo "\n== the sentinel people the expectations name ==\n";
$people = DB::table('tbluser as u')->leftJoin('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')->whereIn('u.sub_institute_id', [FW_ORG, FW_ORG_OTHER])->orderBy('u.id')
    ->get(['u.id', 'u.sub_institute_id as org', 'u.first_name', 'u.last_name', 'u.status', 'u.reporting_manager_id as manager', 'p.role_key', 'u.deleted_at']);
foreach ($people as $r) {
    echo sprintf("  %d org %d %-6s %-8s status %d manager %-5s role %s%s\n", $r->id, $r->org, $r->first_name, $r->last_name, $r->status, $r->manager ?? '-', $r->role_key, $r->deleted_at ? ' DELETED' : '');
}
$by = $people->keyBy('id');
$checks = [
    'a_head 1780 manages a_emp1 and a_emp2' => ($by[1783]->manager ?? null) == 1780 && ($by[1784]->manager ?? null) == 1780,
    'a_emp3 1785 has no manager' => isset($by[1785]) && $by[1785]->manager === null,
    'a_off 1786 is switched off' => ($by[1786]->status ?? 1) == 0,
    'a_hr 1782 is hr_manager' => ($by[1782]->role_key ?? '') === 'hr_manager',
    'a_admin 1781 is administrator and active' => ($by[1781]->role_key ?? '') === 'administrator' && ($by[1781]->status ?? 0) == 1,
    'only one active hr_manager in 99201' => $people->where('org', FW_ORG)->where('role_key', 'hr_manager')->where('status', 1)->count() === 1,
    'b_emp 1789 is in 99202' => ($by[1789]->org ?? 0) == FW_ORG_OTHER,
];
foreach ($checks as $name => $ok) {
    echo '  ', $ok ? 'ok  ' : 'NOT ', $name, "\n";
}

echo "\n== what the sentinel organisations hold now ==\n";
$tables = ['s_competency_development_plans', 'g2g_automation', 'g2g_automation_version', 'g2g_automation_schedule', 'g2g_automation_run', 'g2g_automation_run_step', 'g2g_event', 'g2g_event_delivery',
    'g2g_notification', 'task', 'task_management_idempotency_keys', 'g2g_graph_outbox', 'g2g_audit_log'];
$before = [];
foreach ($tables as $table) {
    if (! Schema::hasTable($table)) {
        echo "  $table: (no such table)\n";
        continue;
    }
    if ($table === 'g2g_event_delivery') {
        $ids = DB::table('g2g_event')->whereIn('sub_institute_id', [FW_ORG, FW_ORG_OTHER])->pluck('id')->all();
        $n = $ids === [] ? 0 : DB::table($table)->whereIn('event_id', $ids)->count();
    } elseif (Schema::hasColumn($table, 'sub_institute_id')) {
        $n = DB::table($table)->whereIn('sub_institute_id', [FW_ORG, FW_ORG_OTHER])->count();
    } else {
        continue;
    }
    $before[$table] = $n;
    echo "  $table: $n\n";
}
echo '  S4-SENTINEL plans already there: ', DB::table('s_competency_development_plans')->where('title', 'like', 'S4-SENTINEL %')->count(), "\n";
echo '  the heartbeat table rows (this clock): ', Schema::hasTable('g2g_automation_heartbeat') ? DB::table('g2g_automation_heartbeat')->count() : 'n/a', "\n";

echo "\n== the sweep and the clock ==\n";
echo '  PlanOverdue::templateReady() = ', var_export(App\Support\Competency\PlanOverdue::templateReady(), true), "\n";
echo '  active workflows of 99201: ', json_encode(DB::table('g2g_automation')->where('sub_institute_id', FW_ORG)->whereNull('deleted_at')->get(['id', 'name', 'status', 'template_key', 'trigger_event'])->all()), "\n";
echo '  other active event workflows on this database (the tick is limited to 99201, so they are not touched): ',
    DB::table('g2g_automation')->where('status', 'active')->where('trigger_kind', 'event')->where('sub_institute_id', '<>', FW_ORG)->count(), "\n";

file_put_contents(fw_dir() . '/before-counts.json', json_encode(['at' => fw_utc(), 'counts' => $before], JSON_PRETTY_PRINT) . "\n");
echo "\nwrote before-counts.json (counts only)\n";
