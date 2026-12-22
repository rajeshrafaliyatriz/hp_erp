<?php
/**
 * READ-ONLY dry run, before-image and read-back for the migration 2027_01_12_150000_add_my_workflows_menu_row (the personal-workflow right), on one host.
 *
 *   php Docs/platform-services/workflows-schedules/_evidence/db/menu_row_check.php <connection> before|after [output-folder]
 *
 * `--pretend` cannot show this migration (its table-existence check answers "no" in pretend mode, so up() returns before it writes), so this computes what up() WOULD
 * do from the same reads: whether the row exists, the sort order it would take, and which Administrator profiles would be granted (found the way the migration finds
 * them, through RoleKey), and which of them already hold a row. `after` reads back what is really there. SELECT only; the session is made read-only first.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

const LINK = '/platform-services/my-workflows';
const ROOT = 1;

$conn = $argv[1] ?? config('database.default');
$phase = $argv[2] ?? 'before';
$outDir = $argv[3] ?? __DIR__;
$db = DB::connection($conn);
$db->statement('SET SESSION TRANSACTION READ ONLY');

$out = ['connection' => $conn, 'host' => config("database.connections.$conn.host"), 'phase' => $phase, 'at_php' => date('c'), 'version' => $db->selectOne('SELECT VERSION() AS v')->v];
$out['migration_recorded'] = $db->table('migrations')->where('migration', '2027_01_12_150000_add_my_workflows_menu_row')->count();
$out['root'] = $db->table('tblmenumaster_g2g')->where('id', ROOT)->first(['id', 'menu_name', 'level', 'status', 'access_link']);
$row = $db->table('tblmenumaster_g2g')->where('access_link', LINK)->first();
$out['row'] = $row;
$out['next_sort_order_if_created'] = (int) $db->table('tblmenumaster_g2g')->where('parent_id', ROOT)->max('sort_order') + 1;

$administrators = [];
foreach ($db->table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name']) as $profile) {
    if (RoleKey::fromProfile($profile) === 'administrator') {
        $administrators[(int) $profile->id] = ['tenant' => $profile->sub_institute_id, 'name' => $profile->name, 'role_key' => $profile->role_key];
    }
}
$out['administrator_profiles'] = count($administrators);
$out['administrator_profiles_with_null_role_key'] = count(array_filter($administrators, fn ($a) => $a['role_key'] === null));

if ($row !== null) {
    $rights = $db->table('tblgroupwise_rights_g2g')->where('menu_id', $row->id)->get(['profile_id', 'sub_institute_id', 'can_view', 'can_add', 'can_edit', 'can_delete']);
    $out['rights_rows'] = $rights->count();
    $out['rights_rows_for_administrators'] = $rights->filter(fn ($r) => isset($administrators[(int) $r->profile_id]))->count();
    $out['rights_rows_for_others'] = $rights->filter(fn ($r) => ! isset($administrators[(int) $r->profile_id]))->count();
    $out['administrators_without_a_grant'] = count(array_diff(array_keys($administrators), $rights->pluck('profile_id')->map(fn ($v) => (int) $v)->all()));
    $out['all_four_actions_granted'] = $rights->filter(fn ($r) => isset($administrators[(int) $r->profile_id]))->every(fn ($r) => $r->can_view && $r->can_add && $r->can_edit && $r->can_delete);
} else {
    $out['would_insert'] = ['menu_name' => 'My workflows', 'parent_id' => ROOT, 'level' => 2, 'access_link' => LINK, 'status' => 0, 'sort_order' => $out['next_sort_order_if_created']];
    $out['would_grant_administrator_profiles'] = count($administrators);
}

file_put_contents($outDir . "/menu-row-$phase-$conn-" . date('Ymd') . '.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
