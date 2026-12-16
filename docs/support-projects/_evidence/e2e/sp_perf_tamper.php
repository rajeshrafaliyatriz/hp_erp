<?php
// Track C scratch tamper helper for the performance fixture (tenant 99610 only), copied here so the negative controls can be re-run from the repo.
// One-off negative control for sp_perf_counts.php (scratch): tamper with tenant 99610 rows, then restore.
require 'C:/Users/MILAN/Downloads/hp_erp/Docs/support-projects/_evidence/e2e/c2_common.php';
c2_boot();
use Illuminate\Support\Facades\DB;
c2_guard('c2_tamper'); c2_graph_off();
[$mode, $act] = [$argv[1] ?? '', $argv[2] ?? ''];
$m = json_decode(file_get_contents('C:/Users/MILAN/Downloads/hp_erp/Docs/support-projects/_evidence/e2e/sp_perf_manifest.json'), true);
$t = $m['samples']['multi_day'][0];
switch ($mode) {
  case 'start_after_due':
    $row = DB::table('task')->where('id', $t)->where('sub_institute_id', 99610)->first(['task_date','planned_start_date']);
    if ($act === 'apply') { DB::table('task')->where('id', $t)->update(['planned_start_date' => date('Y-m-d', strtotime($row->task_date . ' +3 days')), 'updated_at' => '2000-01-01 00:00:00']); file_put_contents('D:/dev/sp-scratch/C2/c2_tamper_saved.json', json_encode($row)); }
    else { $s = json_decode(file_get_contents('D:/dev/sp-scratch/C2/c2_tamper_saved.json'), true); DB::table('task')->where('id', $t)->update(['planned_start_date' => $s['planned_start_date']]); }
    break;
  case 'reverse_edge':
    $d = DB::table('task_management_dependencies')->where('sub_institute_id', 99610)->orderBy('id')->first();
    if ($act === 'apply') DB::table('task_management_dependencies')->insert(['predecessor_task_id' => $d->successor_task_id, 'successor_task_id' => $d->predecessor_task_id, 'project_id' => $d->project_id, 'dependency_type' => 'FS', 'lag_days' => 0, 'sub_institute_id' => 99610, 'syear' => '2025', 'created_by' => $d->created_by, 'created_at' => now(), 'updated_at' => now()]);
    else DB::table('task_management_dependencies')->where('sub_institute_id', 99610)->where('predecessor_task_id', $d->successor_task_id)->where('successor_task_id', $d->predecessor_task_id)->delete();
    break;
  case 'second_home':
    $pid = $m['projects']['s4']['id']; $tid = $m['samples']['due_only'][0];
    if ($act === 'apply') DB::table('task_management_project_tasks')->insert(['project_id' => $pid, 'workstream_id' => null, 'task_id' => $tid, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
    else DB::table('task_management_project_tasks')->where('project_id', $pid)->where('task_id', $tid)->delete();
    break;
  case 'extra_overdue':
    $tid = $m['samples']['due_only'][1];
    if ($act === 'apply') { file_put_contents('D:/dev/sp-scratch/C2/c2_tamper_saved2.json', json_encode(DB::table('task')->where('id', $tid)->value('task_date'))); DB::table('task')->where('id', $tid)->update(['task_date' => '2026-12-01']); }
    else DB::table('task')->where('id', $tid)->update(['task_date' => json_decode(file_get_contents('D:/dev/sp-scratch/C2/c2_tamper_saved2.json'))]);
    break;
  default: fwrite(STDERR, "unknown\n"); exit(2);
}
echo "$mode $act ok\n";
