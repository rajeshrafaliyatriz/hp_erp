<?php
/**
 * The few things the approval end-to-end pass has to do to the DEV database that no API does (give a role the right to open "My approvals", move the clock of ONE
 * question back, wake ONE run), and the reads it checks with. Every write refuses anything that is not in a sentinel organisation (99201 or 99202).
 *
 *   php e2e_approval_db.php grant_door <userkey> [<userkey> ...]   view + edit on /platform-services/my-approvals for the PROFILE of each sentinel user (a_hr, a_head ...)
 *   php e2e_approval_db.php age <approval_id> <hours>              pending_since = now - hours (so the old sweep sees the question as late)
 *   php e2e_approval_db.php wake <run_id>                          wake_at = now (the clock's look, without waiting ten minutes)
 *   php e2e_approval_db.php rows                                   the approval rows of the sentinel organisations (JSON)
 *   php e2e_approval_db.php notices <userkey> <event_type>         the in-app notices of that kind a person holds (JSON)
 *   php e2e_approval_db.php foreign_pending                        pending rows of the approval table that are NOT sentinel rows (must be 0 before the old sweep is run)
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

const SENTINELS = [99201, 99202];
const LINK = '/platform-services/my-approvals';
const TABLE = 'g2g_platform_approval_steps';

$manifest = json_decode(file_get_contents(__DIR__ . '/sentinel_manifest.json'), true);
$cmd = $argv[1] ?? '';

$sentinelUser = function (string $key) use ($manifest): object {
    $id = (int) ($manifest['users'][$key] ?? 0);
    $user = DB::table('tbluser')->where('id', $id)->first(['id', 'sub_institute_id', 'user_profile_id']);
    if ($user === null || ! in_array((int) $user->sub_institute_id, SENTINELS, true)) {
        fwrite(STDERR, "REFUSED: $key is not a sentinel user\n");
        exit(3);
    }

    return $user;
};

switch ($cmd) {
    case 'grant_door':
        $menu = (int) DB::table('tblmenumaster_g2g')->where('access_link', LINK)->value('id');
        if ($menu === 0) {
            fwrite(STDERR, "the My approvals menu row does not exist on this database\n");
            exit(2);
        }
        foreach (array_slice($argv, 2) as $key) {
            $user = $sentinelUser($key);
            DB::table('tblgroupwise_rights_g2g')->where('menu_id', $menu)->where('profile_id', $user->user_profile_id)->delete();
            DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => $user->sub_institute_id, 'menu_id' => $menu, 'profile_id' => $user->user_profile_id,
                'can_view' => 1, 'can_add' => 0, 'can_edit' => 1, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'created_at' => now()]);
            echo "door granted to $key (profile {$user->user_profile_id})\n";
        }
        break;
    case 'age':
        $n = DB::table(TABLE)->where('id', (int) $argv[2])->whereIn('sub_institute_id', SENTINELS)->update(['pending_since' => gmdate('Y-m-d H:i:s', time() - (int) $argv[3] * 3600)]);
        echo "aged $n row(s)\n";
        break;
    case 'wake':
        $n = DB::table('g2g_automation_run')->where('id', (int) $argv[2])->whereIn('sub_institute_id', SENTINELS)->where('status', 'waiting')->update(['wake_at' => gmdate('Y-m-d H:i:s')]);
        echo "woke $n run(s)\n";
        break;
    case 'rows':
        echo json_encode(DB::table(TABLE)->whereIn('sub_institute_id', SENTINELS)->orderBy('id')->get(), JSON_PRETTY_PRINT), "\n";
        break;
    case 'notices':
        $user = $sentinelUser((string) ($argv[2] ?? ''));
        echo json_encode(DB::table('g2g_notification')->where('user_id', $user->id)->where('event_type', (string) ($argv[3] ?? ''))->orderBy('id')->get(['subject', 'body', 'action_url', 'event_type']), JSON_PRETTY_PRINT), "\n";
        break;
    case 'foreign_pending':
        echo DB::table(TABLE)->whereNotIn('sub_institute_id', SENTINELS)->where('status', 'pending')->count(), "\n";
        break;
    default:
        fwrite(STDERR, "unknown command\n");
        exit(1);
}
