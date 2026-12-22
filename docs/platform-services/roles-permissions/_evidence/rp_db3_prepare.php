<?php
/**
 * READ-ONLY (SELECT only): what exactly would a db3 change for the Roles and Permissions work touch? Ids and counts only, no names or e-mails.
 *
 *   php Docs/platform-services/roles-permissions/_evidence/rp_db3_prepare.php [connection]
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? 'db3';
$db = DB::connection($conn);
$out = ['connection' => $conn, 'host' => config("database.connections.$conn.host"), 'at' => date('c')];

const SCREEN = 23;     // Role & Permissions
const PARENT = 8;      // User Management
const MODULE = 1;      // Organizational Management

$chain = [SCREEN, PARENT, MODULE];
$out['menu_chain'] = $db->table('tblmenumaster_g2g')->whereIn('id', $chain)->get(['id', 'menu_name', 'parent_id', 'status', 'sub_institute_id'])->map(fn ($r) => (array) $r)->all();

// the two administrator profiles that cannot open the screen
foreach ([37, 40] as $pid) {
    $p = $db->table('tbluserprofilemaster')->where('id', $pid)->first(['id', 'sub_institute_id', 'role_key', 'is_system', 'status', 'deleted_at']);
    $rows = $db->table('tblgroupwise_rights_g2g')->where('profile_id', $pid)->whereIn('menu_id', $chain)->get(['id', 'menu_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'sub_institute_id'])->map(fn ($r) => (array) $r)->all();
    $out['profile_' . $pid] = [
        'profile' => $p ? (array) $p : null,
        'rights_rows_total' => $db->table('tblgroupwise_rights_g2g')->where('profile_id', $pid)->count(),
        'rights_on_the_chain' => $rows,
        'active_people_on_it' => $db->table('tbluser')->where('user_profile_id', $pid)->whereNull('deleted_at')->where('status', 1)->count(),
    ];
}

// what the OTHER administrator profiles hold on the same three menus (the pattern to follow)
foreach ($chain as $menu) {
    $dist = $db->table('tblgroupwise_rights_g2g as r')
        ->join('tbluserprofilemaster as p', 'p.id', '=', 'r.profile_id')
        ->where('p.role_key', 'administrator')->whereNull('p.deleted_at')->where('r.menu_id', $menu)
        ->selectRaw('r.can_view v, r.can_add a, r.can_edit e, r.can_delete d, COUNT(*) n')->groupBy('r.can_view', 'r.can_add', 'r.can_edit', 'r.can_delete')->get()->map(fn ($r) => (array) $r)->all();
    $out['administrator_profiles_hold_on_menu_' . $menu] = $dist;
}
$out['administrator_profiles_total'] = $db->table('tbluserprofilemaster')->where('role_key', 'administrator')->whereNull('deleted_at')->count();

// the stamp that the other administrator rows carry on these menus (a value, a NULL or a CSV)
$out['stamp_shape_on_the_chain_for_administrators'] = $db->table('tblgroupwise_rights_g2g as r')->join('tbluserprofilemaster as p', 'p.id', '=', 'r.profile_id')
    ->where('p.role_key', 'administrator')->whereIn('r.menu_id', $chain)
    ->selectRaw("CASE WHEN r.sub_institute_id IS NULL THEN 'null' WHEN r.sub_institute_id LIKE '%,%' THEN 'csv' WHEN r.sub_institute_id = CAST(p.sub_institute_id AS CHAR) THEN 'own tenant id' ELSE 'other' END s, COUNT(*) n")
    ->groupBy('s')->get()->map(fn ($r) => (array) $r)->all();

// tenant 9 and the cross-tenant case (ids and counts only)
$out['tenant_9'] = [
    'administrator_profiles' => $db->table('tbluserprofilemaster')->where('sub_institute_id', 9)->where('role_key', 'administrator')->pluck('id')->all(),
    'rights_rows_of_those' => $db->table('tblgroupwise_rights_g2g')->whereIn('profile_id', $db->table('tbluserprofilemaster')->where('sub_institute_id', 9)->where('role_key', 'administrator')->pluck('id')->all())->count(),
    'user_55' => (array) $db->table('tbluser')->where('id', 55)->first(['id', 'sub_institute_id', 'user_profile_id', 'status', 'is_admin']),
    'rights_rows_of_profile_19' => $db->table('tblgroupwise_rights_g2g')->where('profile_id', 19)->count(),
    'people_on_profile_19_by_tenant' => $db->table('tbluser')->where('user_profile_id', 19)->whereNull('deleted_at')->selectRaw('sub_institute_id t, status s, COUNT(*) n')->groupBy('sub_institute_id', 'status')->get()->map(fn ($r) => (array) $r)->all(),
];

// is the audit projector alive on this host? (the new rights.changed events become audit rows only when it runs)
$out['events'] = [
    'g2g_event_latest' => $db->table('g2g_event')->max('occurred_at'),
    'g2g_audit_log_latest' => $db->table('g2g_audit_log')->max('occurred_at'),
    'events_total' => $db->table('g2g_event')->count(),
    'audit_rows_total' => $db->table('g2g_audit_log')->count(),
    'events_without_an_audit_row' => $db->table('g2g_event as e')->leftJoin('g2g_audit_log as a', 'a.event_id', '=', 'e.id')->whereNull('a.id')->count(),
    'platform_owners_rows' => $db->table('platform_owners')->count(),
];

echo json_encode($out, JSON_PRETTY_PRINT), "\n";
