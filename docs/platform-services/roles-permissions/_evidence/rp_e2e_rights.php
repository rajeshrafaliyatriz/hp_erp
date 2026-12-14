<?php
/**
 * READ-ONLY: the rights rows one role holds on the menu rows named, and the live (not deleted) roles of organisation A. Prints JSON only.
 * Used by the browser pass to check, in the database, what the screen reported.
 *
 *   php Docs/platform-services/roles-permissions/_evidence/rp_e2e_rights.php <profile_id> <menu_id> [<menu_id> ...]
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$profile = (int) ($argv[1] ?? 0);
$menus = array_map('intval', array_slice($argv, 2));

// only the sentinel organisations' roles may be asked about: this script is for the test records, nothing else
$tenant = DB::table('tbluserprofilemaster')->where('id', $profile)->value('sub_institute_id');
if (! in_array((int) $tenant, [99001, 99002], true)) {
    echo json_encode(['error' => 'profile is not one of the test records']), "\n";
    exit(2);
}

$rows = [];
foreach ($menus as $menu) {
    $rows[$menu] = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->where('menu_id', $menu)
        ->get(['can_view', 'can_add', 'can_edit', 'can_delete'])->map(fn ($r) => (array) $r)->all();
}

// the screens the role holds View on, with their names and whether the menu is listed (status 1) or hidden (status 0)
$held = DB::table('tblgroupwise_rights_g2g as r')->join('tblmenumaster_g2g as m', 'm.id', '=', 'r.menu_id')
    ->where('r.profile_id', $profile)->orderBy('m.id')
    ->get(['m.id as menu_id', 'm.menu_name', 'm.status', 'r.can_view', 'r.can_add'])->map(fn ($r) => (array) $r)->all();

echo json_encode([
    'profile' => $profile,
    'held' => $held,
    'rows_total' => DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->count(),
    'on_menus' => $rows,
    'roles_of_A' => DB::table('tbluserprofilemaster')->where('sub_institute_id', 99001)->orderBy('id')
        ->get(['id', 'name', 'description', 'status', 'deleted_at'])->map(fn ($r) => (array) $r)->all(),
]), "\n";
