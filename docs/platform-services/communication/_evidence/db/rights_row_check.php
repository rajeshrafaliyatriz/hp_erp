<?php
/**
 * READ-ONLY check of one database around the Communication rights row (decision D15, migration 2027_01_14_110000_add_communication_menu_row; written 15 Dec 2026).
 *
 *   php Docs/platform-services/communication/_evidence/db/rights_row_check.php <connection> before|after [output-folder]
 *
 * SELECT and SHOW only (the session is made read-only first). It answers, before the migration: does `tblmenumaster_g2g` have every column the migration writes (a migration is not a
 * schema), is the parent row there, is the row already there, how many Administrator profiles exist (decided the way the migration decides: `RoleKey::fromProfile`, never the raw
 * `role_key`, which is NULL for some profiles on the app host) and how many of them already hold the row; and after: the row, the grants and a count that must equal the number of
 * Administrator profiles. It also reads the sibling row `/platform-services/my-workflows` and the seven module rows so the shapes can be compared.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

const LINK = '/platform-services/communication';
const SIBLING = '/platform-services/my-workflows';
const NEEDED_COLUMNS = ['id', 'menu_name', 'parent_id', 'level', 'page_type', 'access_link', 'icon', 'status', 'sort_order', 'sub_institute_id', 'menu_type', 'created_at', 'updated_at'];
const RIGHTS_COLUMNS = ['sub_institute_id', 'menu_id', 'profile_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile', 'created_at'];

$conn = $argv[1] ?? config('database.default');
$phase = $argv[2] ?? 'before';
$outDir = $argv[3] ?? __DIR__;
$db = DB::connection($conn);
$db->statement('SET SESSION TRANSACTION READ ONLY');

$columnsOf = fn (string $table): array => array_map(fn ($c) => $c->Field, $db->select("SHOW COLUMNS FROM `$table`"));
$menuColumns = $columnsOf('tblmenumaster_g2g');
$rightsColumns = $columnsOf('tblgroupwise_rights_g2g');

$row = $db->table('tblmenumaster_g2g')->where('access_link', LINK)->first();
$sibling = $db->table('tblmenumaster_g2g')->where('access_link', SIBLING)->first();
$root = $db->table('tblmenumaster_g2g')->where('id', 1)->first(['id', 'menu_name', 'parent_id', 'level', 'status']);

$administrators = $db->table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name', 'deleted_at'])
    ->filter(fn ($p) => RoleKey::fromProfile($p) === 'administrator');
$adminIds = $administrators->pluck('id')->all();

$holders = $row === null ? 0 : $db->table('tblgroupwise_rights_g2g')->where('menu_id', $row->id)->whereIn('profile_id', $adminIds ?: [0])->count();
$allGrants = $row === null ? 0 : $db->table('tblgroupwise_rights_g2g')->where('menu_id', $row->id)->count();

$grants = $row === null ? collect() : $db->table('tblgroupwise_rights_g2g')->where('menu_id', $row->id)->get(['profile_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile']);
$notAllFour = $grants->filter(fn ($g) => ! ((int) $g->can_view && (int) $g->can_add && (int) $g->can_edit && (int) $g->can_delete))->count();

$modules = [];
foreach ($db->table('tblmenumaster_g2g')->where('access_link', 'like', '/platform-services/workflow?module=%')->orderBy('id')->get(['id', 'access_link', 'status']) as $m) {
    $modules[$m->access_link] = ['id' => (int) $m->id, 'status' => (int) $m->status, 'grants' => $db->table('tblgroupwise_rights_g2g')->where('menu_id', $m->id)->count()];
}

$out = [
    'connection' => $conn, 'host' => config("database.connections.$conn.host"), 'database' => config("database.connections.$conn.database"), 'checked_at_php' => date('c'), 'phase' => $phase,
    'server' => (array) $db->selectOne('SELECT VERSION() AS version'),
    'menu_table_missing_columns' => array_values(array_diff(NEEDED_COLUMNS, $menuColumns)),
    'rights_table_missing_columns' => array_values(array_diff(RIGHTS_COLUMNS, $rightsColumns)),
    'parent_row' => $root,
    'row' => $row,
    'sibling_row_my_workflows' => $sibling,
    'sibling_grants' => $sibling === null ? null : $db->table('tblgroupwise_rights_g2g')->where('menu_id', $sibling->id)->count(),
    'administrator_profiles' => count($adminIds),
    'administrator_profile_ids' => $adminIds,
    'administrators_holding_the_row' => $holders,
    'all_grants_of_the_row' => $allGrants,
    'grants_that_are_not_all_four_rights' => $notAllFour,
    'module_rows' => $modules,
    'migration_recorded' => $db->table('migrations')->where('migration', '2027_01_14_110000_add_communication_menu_row')->exists(),
    'newest_recorded_migrations' => $db->table('migrations')->orderByDesc('id')->limit(3)->pluck('migration')->all(),
];
$out['verdict'] = $phase === 'before'
    ? (($out['menu_table_missing_columns'] === [] && $out['rights_table_missing_columns'] === [] && $root !== null && $row === null) ? 'READY: columns present, parent present, row absent' : 'NOT READY: see the fields above')
    : (($row !== null && (int) $row->status === 0 && $allGrants === count($adminIds) && $holders === count($adminIds) && $notAllFour === 0) ? 'OK: the row is hidden and every Administrator profile holds it with all four rights, nobody else' : 'CHECK: counts differ');

file_put_contents(rtrim($outDir, '/\\') . "/rights-row-{$phase}-{$conn}-" . date('Ymd') . '.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo json_encode(['connection' => $conn, 'host' => $out['host'], 'phase' => $phase, 'verdict' => $out['verdict'], 'administrator_profiles' => $out['administrator_profiles'], 'holding' => $holders, 'all_grants' => $allGrants, 'missing_menu_columns' => $out['menu_table_missing_columns'], 'missing_rights_columns' => $out['rights_table_missing_columns'], 'row' => $row === null ? null : ['id' => $row->id, 'status' => $row->status]], JSON_PRETTY_PRINT), "\n";
