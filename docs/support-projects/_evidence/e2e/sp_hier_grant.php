<?php
/**
 * Rights of the shape-D sentinel profiles on the Support Projects menu row (run AFTER the menu-row migration has run on dev and AFTER sp_hier_seed.php). DEV only.
 *
 *   php Docs/support-projects/_evidence/e2e/sp_hier_grant.php
 *
 * The same deterministic table the lead's sp_sentinel_grant.php sets for tenants A, B and C, so the permission matrix has a known answer for every person of the group too
 * (/module/crm/support/projects and /module/crm/support/tickets, matched by access_link, never by id):
 *   Administrator (parent, branch 1, branch 2)   Support Projects: view, add, edit, delete     Tickets: view, add, edit, delete
 *   Department head (branch 1, branch 2)          Support Projects: view, add, edit             Tickets: view
 *   Employee (parent, branch 1, branch 2)         Support Projects: view                        Tickets: NONE
 *   the two "no rights" profiles                  nothing at all
 * Only rows of the sentinel profiles (ids read from sp_hier_manifest.json) are written; a real profile is never touched. The delegates of the group admin sit on each branch's Administrator
 * profile, so they hold that profile's rights without a row of their own. Exit 4 = the menu row does not exist yet (the migration has not run on dev): nothing is written.
 */

require __DIR__ . '/c2_common.php';
c2_boot();

use Illuminate\Support\Facades\DB;

c2_guard('sp_hier_grant');
$manifest = c2_manifest_read(__DIR__ . '/sp_hier_manifest.json');
if (empty($manifest['profile_ids'])) {
    fwrite(STDERR, "run sp_hier_seed.php first (no manifest).\n");
    exit(3);
}
$p = $manifest['profile_ids'];
$row = fn (string $link) => DB::table('tblmenumaster_g2g')->whereNull('deleted_at')->where('access_link', $link)->first(['id']);
$projects = $row('/module/crm/support/projects');
$tickets = $row('/module/crm/support/tickets');
if (! $projects) {
    fwrite(STDERR, "the menu row /module/crm/support/projects does not exist on this database: run the menu-row migration on dev first (nothing was written).\n");
    exit(4);
}
if (! $tickets) {
    fwrite(STDERR, "the menu row /module/crm/support/tickets does not exist: nothing is set for tickets.\n");
}
$tenantOf = ['HQ_admin' => 99604, 'HQ_emp' => 99604, 'B1_admin' => 99605, 'B1_head' => 99605, 'B1_emp' => 99605, 'B1_plain' => 99605, 'B2_admin' => 99606, 'B2_head' => 99606, 'B2_emp' => 99606, 'B2_plain' => 99606];
$all = ['view', 'add', 'edit', 'delete'];
$plan = [
    'HQ_admin' => ['projects' => $all, 'tickets' => $all], 'B1_admin' => ['projects' => $all, 'tickets' => $all], 'B2_admin' => ['projects' => $all, 'tickets' => $all],
    'B1_head' => ['projects' => ['view', 'add', 'edit'], 'tickets' => ['view']], 'B2_head' => ['projects' => ['view', 'add', 'edit'], 'tickets' => ['view']],
    'HQ_emp' => ['projects' => ['view'], 'tickets' => []], 'B1_emp' => ['projects' => ['view'], 'tickets' => []], 'B2_emp' => ['projects' => ['view'], 'tickets' => []],
    'B1_plain' => ['projects' => [], 'tickets' => []], 'B2_plain' => ['projects' => [], 'tickets' => []],
];
$set = function (int $profileId, int $tenant, int $menuId, array $verbs): void {
    $r = ['profile_id' => $profileId, 'menu_id' => $menuId, 'can_view' => 0, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => (string) $tenant, 'created_at' => now()];
    foreach ($verbs as $v) {
        $r["can_$v"] = 1;
    }
    DB::table('tblgroupwise_rights_g2g')->updateOrInsert(['profile_id' => $profileId, 'menu_id' => $menuId], $r);
};
$written = 0;
foreach ($plan as $key => $what) {
    $set((int) $p[$key], $tenantOf[$key], (int) $projects->id, $what['projects']);
    $written++;
    if ($tickets) {
        $set((int) $p[$key], $tenantOf[$key], (int) $tickets->id, $what['tickets']);
        $written++;
    }
}
c2_manifest_write(__DIR__ . '/sp_hier_manifest.json', ['grant' => ['support_projects_menu_id' => (int) $projects->id, 'tickets_menu_id' => $tickets ? (int) $tickets->id : null, 'rows_set' => $written, 'at' => date('c')]]);
echo json_encode(['status' => 'granted', 'support_projects_menu_id' => (int) $projects->id, 'tickets_menu_id' => $tickets ? (int) $tickets->id : null, 'rights_rows_set' => $written]) . "\n";
