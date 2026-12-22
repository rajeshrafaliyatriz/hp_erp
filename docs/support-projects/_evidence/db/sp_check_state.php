<?php
/**
 * READ-ONLY state check for the Support Projects effort (SELECT only, read-only session). Written 15 Dec 2026 at the safe stop.
 *
 *   dev:   php Docs/support-projects/_evidence/db/sp_check_state.php
 *   live:  DB_CONNECTION=live CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php Docs/support-projects/_evidence/db/sp_check_state.php live
 *
 * Prints JSON: (1) has any Support Projects migration run (`migrations` rows 2027_01_2x / *support_project*), do its objects exist (`project_kind`, `parent_project_id`,
 * `task_management_project_tickets`, the menu row `/module/crm/support/projects`) and what are the newest migrations; (2) which sentinel tenants of this effort exist on this host and
 * what they hold (99601-99603 the lead's, 99604-99606 and 99610 Track C's); (3) `zz_` tables. At the safe stop: no migration, no column, no table, no menu row on dev or live;
 * sentinels on dev only.
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$db = DB::connection($conn);
$db->statement('SET SESSION TRANSACTION READ ONLY');

$out = ['connection' => $conn, 'host' => config("database.connections.$conn.host")];
$q = function (string $key, callable $fn) use (&$out) {
    try {
        $out[$key] = $fn();
    } catch (Throwable $e) {
        $out[$key] = ['error' => substr($e->getMessage(), 0, 160)];
    }
};

$q('support_migrations_run', fn () => $db->select("SELECT migration, batch FROM migrations WHERE migration LIKE '2027_01_2%' OR migration LIKE '%support_project%' ORDER BY migration"));
$q('newest_migrations', fn () => $db->select('SELECT migration, batch FROM migrations ORDER BY migration DESC LIMIT 4'));
$q('project_columns_present', fn () => array_map(fn ($r) => $r->c, $db->select("SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_management_projects' AND COLUMN_NAME IN ('project_kind','parent_project_id')")));
$q('tickets_table_present', fn () => array_map(fn ($r) => $r->t, $db->select("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_management_project_tickets'")));
$q('support_menu_rows', fn () => $db->select("SELECT id, access_link, status, sub_institute_id FROM tblmenumaster_g2g WHERE access_link IN ('/module/crm/support', '/module/crm/support/projects')"));

$out['sentinels'] = [];
foreach ([99601, 99602, 99603, 99604, 99605, 99606, 99610] as $id) {
    $row = ['school_setup' => (int) $db->table('school_setup')->where('id', $id)->count()];
    foreach (['tbluser', 'task', 'task_management_projects', 'crm_tickets', 'task_management_dependencies'] as $table) {
        try {
            $row[$table] = (int) $db->table($table)->where('sub_institute_id', $id)->count();
        } catch (Throwable $e) {
            $row[$table] = 'n/a';
        }
    }
    $out['sentinels'][$id] = $row;
}
$q('zz_tables', fn () => array_map(fn ($r) => $r->t, $db->select("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'zz\\_%'")));

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
