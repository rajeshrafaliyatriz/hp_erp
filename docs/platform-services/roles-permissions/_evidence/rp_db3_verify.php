<?php
/**
 * READ-ONLY verification, on db3, of the change made by rp_db3_apply.php - with the REAL back-end code of the review pointed at db3 (the default connection is switched to db3
 * in this process only; nothing here writes).
 *
 *   php Docs/platform-services/roles-permissions/_evidence/rp_db3_verify.php
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Rbac\RoleRightsService;
use Illuminate\Support\Facades\DB;

DB::setDefaultConnection('db3');
$out = ['connection' => DB::getDefaultConnection(), 'host' => config('database.connections.db3.host'), 'at' => date('c')];

$service = app(RoleRightsService::class);

// 1. the rows the change added are there, exactly as planned
$out['inserted_rows'] = DB::table('tblgroupwise_rights_g2g')->whereIn('id', [14361, 14362, 14363, 14364])->get(['id', 'profile_id', 'menu_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'sub_institute_id'])->map(fn ($r) => (array) $r)->all();
$out['person_55'] = (array) DB::table('tbluser')->where('id', 55)->first(['id', 'sub_institute_id', 'user_profile_id', 'status']);

// 2. the new lock-out rule, run by the real code on db3's real rights: it must now accept the Administrator profiles as they are (it refused 37 and 40 before)
foreach ([37, 40] as $pid) {
    $profile = DB::table('tbluserprofilemaster')->where('id', $pid)->first();
    $tenant = (int) $profile->sub_institute_id;
    $placed = $service->editableMenuIds($tenant);
    $held = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $pid)->whereIn('menu_id', $placed->all())->where('can_view', 1)->get(['menu_id', 'can_view', 'can_add', 'can_edit', 'can_delete'])
        ->map(fn ($r) => ['menu_id' => (int) $r->menu_id, 'can_view' => 1, 'can_add' => (int) $r->can_add, 'can_edit' => (int) $r->can_edit, 'can_delete' => (int) $r->can_delete])->all();
    $out['administrator_profile_' . $pid] = [
        'tenant' => $tenant,
        'screens_it_holds_that_the_matrix_lists' => count($held),
        'matrix_lists_the_screen_row' => $placed->contains(23),
        'lock_out_rule_refuses_it_as_it_is_now' => $service->refusalToStripAdministrator($profile, $held),
    ];
}

// 3. the measures that were wrong
$out['measures'] = [
    'administrator_profiles_without_view_on_the_screen' => DB::table('tbluserprofilemaster as p')->where('p.role_key', 'administrator')->whereNull('p.deleted_at')->where('p.status', 1)
        ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('tblgroupwise_rights_g2g as r')->whereColumn('r.profile_id', 'p.id')->where('r.menu_id', 23)->where('r.can_view', 1))->pluck('p.id')->all(),
    'active_people_whose_profile_belongs_to_another_organisation' => DB::table('tbluser as u')->join('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')->whereNull('u.deleted_at')->where('u.status', 1)
        ->whereColumn('u.sub_institute_id', '<>', 'p.sub_institute_id')->pluck('u.id')->all(),
    'organisations_whose_only_administrator_profile_has_no_active_person' => DB::table('tbluserprofilemaster as p')->where('p.role_key', 'administrator')->whereNull('p.deleted_at')
        ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('tbluser as u')->whereColumn('u.user_profile_id', 'p.id')->whereNull('u.deleted_at')->where('u.status', 1))->pluck('p.sub_institute_id')->unique()->values()->all(),
    'rights_rows_total' => DB::table('tblgroupwise_rights_g2g')->count(),
];

echo json_encode($out, JSON_PRETTY_PRINT), "\n";
