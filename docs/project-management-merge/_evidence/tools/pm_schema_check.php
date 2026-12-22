<?php
/** READ-ONLY: SHOW CREATE TABLE of the two Support objects and the keys the drop migration names. SELECT/SHOW only, read-only session.
 *  live: DB_CONNECTION=live CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array php pm_schema_check.php live      dev: php pm_schema_check.php mysql */
$root = 'C:/Users/MILAN/Downloads/hp_erp';
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$db = DB::connection($conn);
$db->statement('SET SESSION TRANSACTION READ ONLY');
$out = ['connection' => $conn, 'host' => config("database.connections.$conn.host"), 'version' => $db->selectOne('SELECT VERSION() AS v')->v];
foreach (['task_management_projects', 'task_management_project_tickets'] as $t) {
    try {
        $row = (array) $db->selectOne("SHOW CREATE TABLE `$t`");
        $out['create_' . $t] = $row['Create Table'] ?? array_values($row)[1] ?? null;
    } catch (Throwable $e) {
        $out['create_' . $t] = 'MISSING: ' . substr($e->getMessage(), 0, 120);
    }
}
$out['keys_wanted'] = [
    'tm_projects_tenant_kind_idx' => count($db->select("SHOW INDEX FROM `task_management_projects` WHERE Key_name = 'tm_projects_tenant_kind_idx'")) > 0,
    'tm_projects_parent_idx' => count($db->select("SHOW INDEX FROM `task_management_projects` WHERE Key_name = 'tm_projects_parent_idx'")) > 0,
];
$out['columns_wanted'] = [
    'project_kind' => count($db->select("SHOW COLUMNS FROM `task_management_projects` LIKE 'project_kind'")) > 0,
    'parent_project_id' => count($db->select("SHOW COLUMNS FROM `task_management_projects` LIKE 'parent_project_id'")) > 0,
];
$out['rows'] = [
    'projects' => (int) $db->table('task_management_projects')->count(),
    'tickets_links' => $db->getSchemaBuilder()->hasTable('task_management_project_tickets') ? (int) $db->table('task_management_project_tickets')->count() : null,
];
$out['migrations'] = $db->select("SELECT migration, batch FROM migrations WHERE migration > '2027_01_23' ORDER BY migration");
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
