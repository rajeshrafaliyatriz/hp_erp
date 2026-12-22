<?php
/**
 * Sentinel organisations A-D: give each organisation's EMPLOYEE profile the rights a real employee has on the leave screens (the module root 5, Leave management 94, Leave Requests 103 and Leave dashboard 102: view and add),
 * so a sentinel employee can open the Leave Requests screen in the browser and apply. Idempotent; rows belong to the sentinel profiles, so ms_sentinel_cleanup.php removes them.
 *   php ms_sentinel_grant_leave_menus.php
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) { fwrite(STDERR, "REFUSED\n"); exit(2); }
$manifest = json_decode(file_get_contents(__DIR__ . '/ms_sentinel_manifest.json'), true);
$menus = DB::table('tblmenumaster_g2g')->whereIn('access_link', [
    '/module/hrit-solutions', // the module root (menu 5): the shell shows no screen of a module whose root the profile may not see
    '/module/hrit-solutions/leave-management', '/module/hrit-solutions/leave-management/leave-requests', '/module/hrit-solutions/leave-management/leave-dashboard',
    '/module/hrit-solutions/leave-management/leave-encashment', // the page where a person asks to cash in days (Track 5C)
])->pluck('id')->all();
$n = 0;
foreach (['A', 'B', 'C', 'D'] as $letter) {
    $o = $manifest['orgs'][$letter];
    $profile = $o['profiles']['employee'];
    foreach ($menus as $menuId) {
        DB::table('tblgroupwise_rights_g2g')->updateOrInsert(
            ['profile_id' => $profile, 'menu_id' => $menuId],
            ['sub_institute_id' => (string) $o['tenant'], 'can_view' => 1, 'can_add' => 1, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'created_at' => now()]
        );
        $n++;
    }
}
echo "granted $n employee rights rows (menus: " . implode(',', $menus) . ")\n";
