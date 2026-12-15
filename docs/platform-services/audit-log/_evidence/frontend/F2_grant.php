<?php
/**
 * F2: gives two SENTINEL profiles (organisation 99301 only) the view right on Role & Permissions, so the browser can show that the History button is hidden for them.
 * Rows are created inside the sentinel organisation and belong to sentinel profiles, so _evidence/oracle/au_cleanup.php removes them with the profiles.
 *
 *   php F2_grant.php   (dev database only; reads the manifest of au_seed.php for the profile ids)
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

const TENANT = 99301;
$manifest = json_decode(file_get_contents(__DIR__ . '/../oracle/au_manifest.json'), true);
$menu = (int) DB::table('tblmenumaster_g2g')->where('access_link', '/module/organizational-management/user-management/role-and-permissions')->whereNull('deleted_at')->value('id');
if (!$menu) {
    fwrite(STDERR, "menu row not found\n");
    exit(2);
}
$added = [];
foreach (['A_hr', 'A_viewer'] as $key) {
    $profile = (int) $manifest['profile_ids'][$key];
    $owner = DB::table('tbluserprofilemaster')->where('id', $profile)->value('sub_institute_id');
    if ((int) $owner !== TENANT) {
        fwrite(STDERR, "refusing: profile $profile is not in the sentinel organisation\n");
        exit(3);
    }
    if (!DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->where('menu_id', $menu)->exists()) {
        DB::table('tblgroupwise_rights_g2g')->insert(['profile_id' => $profile, 'menu_id' => $menu, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => (string) TENANT, 'created_at' => now()]);
        $added[] = $key;
    }
}
echo json_encode(['menu_id' => $menu, 'granted_to' => $added]), "\n";
