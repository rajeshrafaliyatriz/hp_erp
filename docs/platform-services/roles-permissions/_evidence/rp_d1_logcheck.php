<?php
/**
 * Small DB helper for the real-server probe of D1 (rp_d1_realstack_probe.cjs), 14 Dec 2026. DEV database only, SENTINEL organisations (99001, 99002) only: every write below is
 * scoped to a row that belongs to a sentinel organisation and refuses anything else.
 *
 *   php rp_d1_logcheck.php log                         the menu-rights shadow log rows of the sentinel organisations, as JSON
 *   php rp_d1_logcheck.php user <id>                   the `updated_by` of a sentinel person (proof that a controller did, or did not, run)
 *   php rp_d1_logcheck.php resetuser <id>              set that person's updated_by back to NULL
 *   php rp_d1_logcheck.php grant <profile_id> <link>   give a sentinel role Edit on the menu row with that access_link (view + edit)
 *   php rp_d1_logcheck.php grantview <profile_id> <link>   give it View only
 *   php rp_d1_logcheck.php revoke <profile_id> <link>  take that row away again
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

const SENTINELS = [99001, 99002];

if (config('database.connections.' . config('database.default') . '.host') !== '202.47.117.220') {
    fwrite(STDERR, "refusing: the default connection is not the dev database\n");
    exit(2);
}

$cmd = $argv[1] ?? '';

$sentinelUser = function (int $id) {
    $user = DB::table('tbluser')->where('id', $id)->whereIn('sub_institute_id', SENTINELS)->first(['id', 'updated_by']);
    if (! $user) {
        fwrite(STDERR, "not a sentinel person: $id\n");
        exit(3);
    }

    return $user;
};

$sentinelProfile = function (int $id) {
    if (! DB::table('tbluserprofilemaster')->where('id', $id)->whereIn('sub_institute_id', SENTINELS)->exists()) {
        fwrite(STDERR, "not a sentinel role: $id\n");
        exit(3);
    }
};

switch ($cmd) {
    case 'log':
        echo json_encode(DB::table('menu_right_shadow_log')->whereIn('sub_institute_id', SENTINELS)->orderBy('id')
            ->get(['id', 'sub_institute_id as tenant', 'profile_id', 'rule', 'mode', 'method', 'route', 'action', 'menu_id', 'hits', 'last_status'])->map(fn ($r) => (array) $r)->all()), "\n";
        break;

    case 'user':
        echo json_encode(['updated_by' => $sentinelUser((int) $argv[2])->updated_by]), "\n";
        break;

    case 'resetuser':
        $sentinelUser((int) $argv[2]);
        DB::table('tbluser')->where('id', (int) $argv[2])->update(['updated_by' => null]);
        echo "ok\n";
        break;

    case 'grant':
    case 'grantview':
    case 'revoke':
        $profile = (int) $argv[2];
        $sentinelProfile($profile);
        $menuId = (int) DB::table('tblmenumaster_g2g')->where('access_link', (string) $argv[3])->whereNull('deleted_at')->value('id');
        if (! $menuId) {
            fwrite(STDERR, "no menu row for that link\n");
            exit(3);
        }
        $tenant = (string) DB::table('tbluserprofilemaster')->where('id', $profile)->value('sub_institute_id');
        if ($cmd === 'grant' || $cmd === 'grantview') {
            DB::table('tblgroupwise_rights_g2g')->updateOrInsert(['profile_id' => $profile, 'menu_id' => $menuId], [
                'can_view' => 1, 'can_add' => 0, 'can_edit' => $cmd === 'grant' ? 1 : 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => $tenant, 'created_at' => now(),
            ]);
        } else {
            DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->where('menu_id', $menuId)->delete();
        }
        echo "ok $cmd profile=$profile menu=$menuId\n";
        break;

    default:
        fwrite(STDERR, "usage: log | user <id> | resetuser <id> | grant|grantview|revoke <profile> <link>\n");
        exit(2);
}
