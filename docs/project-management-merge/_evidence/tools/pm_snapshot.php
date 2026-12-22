<?php
/**
 * READ-ONLY before/after snapshot for the Support Projects -> Project Management merge. SELECT only, read-only session.
 *   dev : php pm_snapshot.php mysql
 *   live: DB_CONNECTION=live CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php pm_snapshot.php live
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
$q = function (string $key, callable $fn) use (&$out) {
    try {
        $out[$key] = $fn();
    } catch (Throwable $e) {
        $out[$key] = ['error' => substr($e->getMessage(), 0, 200)];
    }
};
$count = fn (string $t) => (int) $db->table($t)->count();

$q('projects_by_tenant_kind', fn () => $db->select('SELECT sub_institute_id, project_kind, COUNT(*) AS c FROM task_management_projects GROUP BY sub_institute_id, project_kind ORDER BY sub_institute_id'));
$q('projects_with_parent', fn () => (int) $db->table('task_management_projects')->whereNotNull('parent_project_id')->count());
$q('projects_with_customer', fn () => (int) $db->table('task_management_projects')->whereNotNull('crm_organization_id')->count());
foreach (['task_management_projects', 'task_management_project_tickets', 'task_management_project_tasks', 'task', 'task_management_workstreams', 'task_management_dependencies', 'task_management_calendar_events', 'task_links', 'crm_tickets'] as $t) {
    $q("count_$t", fn () => $count($t));
}
$q('task_links_by_source', fn () => $db->select('SELECT source_type, COUNT(*) AS c FROM task_links GROUP BY source_type'));
$q('menu_rows', fn () => $db->select("SELECT id, access_link, status, sub_institute_id, parent_id FROM tblmenumaster_g2g WHERE access_link LIKE '/module/crm/support%' OR access_link LIKE '/module/task-management%' ORDER BY access_link"));
$leaf = $db->table('tblmenumaster_g2g')->where('access_link', '/module/crm/support/projects')->value('id');
$out['leaf_id'] = $leaf;
$q('leaf_rights_rows', fn () => $leaf ? $db->table('tblgroupwise_rights_g2g')->where('menu_id', $leaf)->get()->map(fn ($r) => (array) $r)->all() : []);
$q('migrations_support', fn () => $db->select("SELECT migration, batch FROM migrations WHERE migration LIKE '2027_01_20%' ORDER BY migration"));

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
