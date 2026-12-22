<?php
/**
 * Rights of the sentinel profiles on the Support Projects menu row (run AFTER the menu-row migration has run on dev and AFTER sp_sentinel_seed.php). DEV only.
 *
 *   php Docs/support-projects/_evidence/e2e/sp_sentinel_grant.php
 *
 * The migration grants only the Administrator profile of the tenants where the Support root is visible, so the sentinel profiles (created by the seed) get nothing by themselves.
 * This sets, explicitly and deterministically, what each sentinel profile may do, so the permission matrix has a known answer for every person:
 *   Administrator (A, B, C)   Support Projects: view, add, edit, delete          Tickets: view, add, edit, delete
 *   Department head (A, B)    Support Projects: view, add, edit                  Tickets: view
 *   Employee (A, B, C)        Support Projects: view                             Tickets: NONE (so a viewer without ticket rights can be tested)
 *   A_plain                   nothing at all
 * Only rows of the sentinel profiles are written (ids read from sp_sentinel_manifest.json); real profiles are never touched.
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (DB::connection()->getName() === 'live' || config('database.default') === 'live') {
    fwrite(STDERR, "refusing to run: dev only.\n");
    exit(2);
}
$manifest = json_decode((string) @file_get_contents(__DIR__ . '/sp_sentinel_manifest.json'), true);
if (! is_array($manifest) || empty($manifest['profile_ids'])) {
    fwrite(STDERR, "run sp_sentinel_seed.php first.\n");
    exit(3);
}
$p = $manifest['profile_ids'];
$row = fn (string $link) => DB::table('tblmenumaster_g2g')->whereNull('deleted_at')->where('access_link', $link)->first(['id']);
$projects = $row('/module/crm/support/projects');
$tickets = $row('/module/crm/support/tickets');
if (! $projects) {
    fwrite(STDERR, "the menu row /module/crm/support/projects does not exist on this database: run the menu-row migration on dev first.\n");
    exit(4);
}
if (! $tickets) {
    fwrite(STDERR, "the menu row /module/crm/support/tickets does not exist: nothing to set for tickets.\n");
}
$tenantOf = [
    'A_admin' => 99601, 'A_head' => 99601, 'A_emp' => 99601, 'A_plain' => 99601,
    'B_admin' => 99602, 'B_head' => 99602, 'B_emp' => 99602, 'C_admin' => 99603, 'C_emp' => 99603,
];
$all = ['view', 'add', 'edit', 'delete'];
$plan = [
    'A_admin' => ['projects' => $all, 'tickets' => $all], 'B_admin' => ['projects' => $all, 'tickets' => $all], 'C_admin' => ['projects' => $all, 'tickets' => $all],
    'A_head' => ['projects' => ['view', 'add', 'edit'], 'tickets' => ['view']], 'B_head' => ['projects' => ['view', 'add', 'edit'], 'tickets' => ['view']],
    'A_emp' => ['projects' => ['view'], 'tickets' => []], 'B_emp' => ['projects' => ['view'], 'tickets' => []], 'C_emp' => ['projects' => ['view'], 'tickets' => []],
    'A_plain' => ['projects' => [], 'tickets' => []],
];
$set = function (int $profileId, int $tenant, int $menuId, array $verbs) {
    $r = ['profile_id' => $profileId, 'menu_id' => $menuId, 'can_view' => 0, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => (string) $tenant, 'created_at' => now()];
    foreach ($verbs as $v) {
        $r["can_$v"] = 1;
    }
    DB::table('tblgroupwise_rights_g2g')->updateOrInsert(['profile_id' => $profileId, 'menu_id' => $menuId], $r);
};
$written = 0;
foreach ($plan as $key => $what) {
    $profileId = (int) $p[$key];
    $set($profileId, $tenantOf[$key], (int) $projects->id, $what['projects']);
    $written++;
    if ($tickets) {
        $set($profileId, $tenantOf[$key], (int) $tickets->id, $what['tickets']);
        $written++;
    }
}
echo json_encode(['status' => 'granted', 'support_projects_menu_id' => (int) $projects->id, 'tickets_menu_id' => $tickets ? (int) $tickets->id : null, 'rights_rows_set' => $written]) . "\n";
