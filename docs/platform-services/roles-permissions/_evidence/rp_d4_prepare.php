<?php
/**
 * READ-ONLY (SELECT only): what the remaining D4 data corrections would touch, on one database. Ids and counts only - no names, e-mails or phone numbers.
 *
 *   php Docs/platform-services/roles-permissions/_evidence/rp_d4_prepare.php [connection]      (db3 | mysql)
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? 'db3';
$db = DB::connection($conn);
$out = ['connection' => $conn, 'host' => config("database.connections.$conn.host"), 'at' => date('c')];

// --- user 23: an INACTIVE person of one organisation on another organisation's Administrator profile -------------------------------------------------------------------
$u23 = $db->table('tbluser')->where('id', 23)->first(['id', 'sub_institute_id', 'user_profile_id', 'status', 'is_admin', 'deleted_at']);
$out['user_23'] = $u23 ? (array) $u23 : null;
if ($u23) {
    $ownAdmin = $db->table('tbluserprofilemaster')->where('sub_institute_id', $u23->sub_institute_id)->where('role_key', 'administrator')->whereNull('deleted_at')->pluck('id')->all();
    $out['user_23_organisation_own_administrator_profiles'] = $ownAdmin;
    $out['user_23_current_profile'] = (array) $db->table('tbluserprofilemaster')->where('id', $u23->user_profile_id)->first(['id', 'sub_institute_id', 'role_key']);
    $out['user_23_other_people_in_the_organisation_by_profile_and_status'] = $db->table('tbluser')->where('sub_institute_id', $u23->sub_institute_id)->whereNull('deleted_at')->selectRaw('user_profile_id p, status s, COUNT(*) n')->groupBy('user_profile_id', 'status')->get()->map(fn ($r) => (array) $r)->all();
}

// --- user 3: flagged admin, Employee profile ------------------------------------------------------------------------------------------------------------------------------
$u3 = $db->table('tbluser')->where('id', 3)->first(['id', 'sub_institute_id', 'user_profile_id', 'status', 'is_admin']);
$out['user_3'] = $u3 ? (array) $u3 : null;
$out['is_admin_flag_distribution_by_profile_role_key'] = $db->table('tbluser as u')->join('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')->whereNull('u.deleted_at')->where('u.status', 1)
    ->selectRaw('p.role_key rk, u.is_admin f, COUNT(*) n')->groupBy('p.role_key', 'u.is_admin')->orderBy('p.role_key')->get()->map(fn ($r) => (array) $r)->all();

// --- active people on a profile that grants no screen at all ------------------------------------------------------------------------------------------------------------
$emptyProfiles = $db->table('tbluserprofilemaster as p')->where('p.status', 1)->whereNull('p.deleted_at')
    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('tblgroupwise_rights_g2g as r')->whereColumn('r.profile_id', 'p.id')->where('r.can_view', 1))
    ->get(['p.id', 'p.sub_institute_id', 'p.role_key', 'p.is_system']);
$out['profiles_with_no_view_at_all'] = ['count' => $emptyProfiles->count(), 'by_role_key' => $emptyProfiles->groupBy(fn ($p) => $p->role_key ?? 'NULL')->map->count()->all()];
$people = $db->table('tbluser')->whereIn('user_profile_id', $emptyProfiles->pluck('id')->all())->whereNull('deleted_at')->where('status', 1)->get(['id', 'sub_institute_id', 'user_profile_id']);
$out['active_people_on_them'] = $people->map(function ($u) use ($emptyProfiles, $db) {
    $p = $emptyProfiles->firstWhere('id', $u->user_profile_id);

    return ['user' => (int) $u->id, 'tenant' => (int) $u->sub_institute_id, 'profile' => (int) $u->user_profile_id, 'role_key' => $p->role_key ?? null, 'profile_tenant' => (int) ($p->sub_institute_id ?? 0),
        'profile_rights_rows_any' => $db->table('tblgroupwise_rights_g2g')->where('profile_id', $u->user_profile_id)->count()];
})->all();

// --- what does the SAME role_key hold in other organisations (is there one obvious standard set?) ------------------------------------------------------------------------
foreach (collect($out['active_people_on_them'])->pluck('role_key')->unique()->filter() as $rk) {
    $sizes = $db->table('tblgroupwise_rights_g2g as r')->join('tbluserprofilemaster as p', 'p.id', '=', 'r.profile_id')->where('p.role_key', $rk)->whereNull('p.deleted_at')->where('r.can_view', 1)
        ->selectRaw('p.id pid, COUNT(*) n')->groupBy('p.id')->get();
    $out['same_role_key_' . $rk . '_screens_held_per_profile'] = ['profiles_with_rights' => $sizes->count(), 'distribution' => $sizes->groupBy('n')->map->count()->sortKeys()->all()];
}

echo json_encode($out, JSON_PRETTY_PRINT), "\n";
