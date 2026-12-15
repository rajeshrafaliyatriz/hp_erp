<?php
// Track C scratch tamper helper, copied here so the negative controls can be re-run from the repo. Touches ONLY tenants 99604-99606 (c2_guard refuses live; the rows it edits belong to these tenants).
// One-off negative control for sp_hier_verify.php (scratch, not a deliverable): tamper with MY sentinel rows (99604-99606 only), then restore.
require 'C:/Users/MILAN/Downloads/hp_erp/Docs/support-projects/_evidence/e2e/c2_common.php';
c2_boot();
use Illuminate\Support\Facades\DB;
c2_guard('c1_tamper');
c2_graph_off();
[$mode, $act] = [$argv[1] ?? '', $argv[2] ?? ''];
switch ($mode) {
  case 'unlink_branch2':
    if ($act === 'apply') DB::table('school_setup')->where('id', 99606)->update(['parent_sub_institute_id' => null]);
    else DB::table('school_setup')->where('id', 99606)->update(['parent_sub_institute_id' => 99604]);
    break;
  case 'revoke_grant':
    if ($act === 'apply') DB::table('group_admins')->where('parent_sub_institute_id', 99604)->update(['revoked_at' => now()]);
    else DB::table('group_admins')->where('parent_sub_institute_id', 99604)->update(['revoked_at' => null]);
    break;
  case 'same_department_names':
    $id = (int) json_decode(file_get_contents('C:/Users/MILAN/Downloads/hp_erp/Docs/support-projects/_evidence/e2e/sp_hier_manifest.json'), true)['departments']['99606:Client Care'];
    if ($act === 'apply') DB::table('hrms_departments')->where('id', $id)->where('sub_institute_id', 99606)->update(['department' => 'Helpdesk']);
    else DB::table('hrms_departments')->where('id', $id)->where('sub_institute_id', 99606)->update(['department' => 'Client Care']);
    break;
  case 'cross_tenant_filing':
    // file a branch-2 task under the branch-1 project (the invariant I8-style leak)
    $w = json_decode(file_get_contents('C:/Users/MILAN/Downloads/hp_erp/Docs/support-projects/_evidence/e2e/sp_hier_manifest.json'), true)['world'];
    if ($act === 'apply') DB::table('task_management_project_tasks')->insert(['project_id' => $w['b1']['project'], 'workstream_id' => null, 'task_id' => $w['b2']['tasks']['due_only'], 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
    else DB::table('task_management_project_tasks')->where('project_id', $w['b1']['project'])->where('task_id', $w['b2']['tasks']['due_only'])->delete();
    break;
  default: fwrite(STDERR, "unknown mode\n"); exit(2);
}
echo "$mode $act ok\n";
