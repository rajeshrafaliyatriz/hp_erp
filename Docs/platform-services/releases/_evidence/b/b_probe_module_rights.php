<?php

// Track B probe (read-only, default connection = dev): does a profile that works inside a module also hold `view` on the module's own level-1 menu row?
// The visibility rule of the release notes (CONTRACT section 5) judges a line by the reader's `view` on the LEVEL-1 row of its module. If profiles are normally granted the screens
// inside a module but not the module row itself, readers would see only the platform-wide lines. This counts, per level-1 row, the profiles that hold view on the row and the profiles
// that hold view on at least one screen below it (children, grandchildren, great-grandchildren), and the ones that hold the latter without the former.
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

echo 'connection: ', DB::getDefaultConnection(), "\n";

$menus = DB::table('tblmenumaster_g2g')->whereNull('deleted_at')->get(['id', 'parent_id', 'menu_name', 'access_link', 'status'])->keyBy('id');
$children = [];
foreach ($menus as $m) {
    $children[(int) $m->parent_id][] = (int) $m->id;
}
$below = function (int $id) use (&$below, $children): array {
    $out = [];
    foreach ($children[$id] ?? [] as $child) {
        $out[] = $child;
        $out = array_merge($out, $below($child));
    }

    return $out;
};

$profileWithView = fn (array $menuIds) => DB::table('tblgroupwise_rights_g2g')->whereIn('menu_id', $menuIds)->where('can_view', 1)->pluck('profile_id')->unique()->map(fn ($p) => (int) $p)->all();

printf("%-6s %-34s %-7s %-9s %-14s %-18s %-12s\n", 'id', 'module', 'status', 'screens', 'view on row', 'view on a screen', 'screen, no row');

foreach ($menus->where('parent_id', 0) as $module) {
    $screens = $below((int) $module->id);
    $onRow = $profileWithView([(int) $module->id]);
    $onScreen = $screens === [] ? [] : $profileWithView($screens);
    $without = array_diff($onScreen, $onRow);

    printf("%-6d %-34s %-7d %-9d %-14d %-18d %-12d\n", $module->id, mb_substr((string) $module->menu_name, 0, 33), $module->status, count($screens), count($onRow), count($onScreen), count($without));
}

echo "\nprofiles overall: ", DB::table('tbluserprofilemaster')->whereNull('deleted_at')->count(), "\n";
