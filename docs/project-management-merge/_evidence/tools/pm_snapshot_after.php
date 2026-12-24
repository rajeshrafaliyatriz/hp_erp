<?php
/**
 * READ-ONLY after-snapshot for the NEW schema (no project_kind, no ticket-links table). SELECT/SHOW only, read-only session.
 *   live: DB_CONNECTION=live CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array php pm_snapshot_after.php live
 * Compare its `counts` with `live-snapshot-before-20261222.json` (count_* keys): they must be equal; `gone` must be all true; project 14 must still exist.
 */
$root = 'C:/Users/MILAN/Downloads/hp_erp';
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$db = DB::connection($conn);
$db->statement('SET SESSION TRANSACTION READ ONLY');
$out = ['connection' => $conn, 'host' => config("database.connections.$conn.host"), 'taken_at' => date('c')];
$schema = $db->getSchemaBuilder();
$cols = fn (string $c) => count($db->select("SHOW COLUMNS FROM `task_management_projects` LIKE '$c'")) > 0;
$keys = fn (string $k) => count($db->select("SHOW INDEX FROM `task_management_projects` WHERE Key_name = '$k'")) > 0;

$out['counts'] = [];
foreach (['task_management_projects', 'task_management_project_tasks', 'task', 'task_management_workstreams', 'task_management_dependencies', 'task_management_calendar_events', 'task_links', 'crm_tickets'] as $t) {
    $out['counts'][$t] = (int) $db->table($t)->count();
}
$out['gone'] = [
    'column project_kind' => ! $cols('project_kind'),
    'column parent_project_id' => ! $cols('parent_project_id'),
    'key tm_projects_tenant_kind_idx' => ! $keys('tm_projects_tenant_kind_idx'),
    'key tm_projects_parent_idx' => ! $keys('tm_projects_parent_idx'),
    'table task_management_project_tickets' => ! $schema->hasTable('task_management_project_tickets'),
    'menu row /module/crm/support/projects' => $db->table('tblmenumaster_g2g')->where('access_link', '/module/crm/support/projects')->count() === 0,
];
$out['support_menu_rows'] = $db->select("SELECT id, access_link, status, sub_institute_id FROM tblmenumaster_g2g WHERE access_link LIKE '/module/crm/support%' ORDER BY access_link");
$out['project_14'] = $db->table('task_management_projects')->where('id', 14)->first(['id', 'name', 'status', 'sub_institute_id', 'crm_organization_id', 'manager_id']);
$out['project_14_tasks'] = (int) $db->table('task_management_project_tasks')->where('project_id', 14)->count();
$out['scratch_tables'] = array_map(fn ($r) => $r->t, $db->select("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'zz\\_%'"));
$out['migrations_recent'] = $db->select("SELECT migration, batch FROM migrations WHERE migration > '2027_01_23' ORDER BY migration");
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
