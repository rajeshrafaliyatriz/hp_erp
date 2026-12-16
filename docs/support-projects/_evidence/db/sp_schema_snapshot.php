<?php
/**
 * READ-ONLY schema and data snapshot for the three Support Projects migrations (DB-RULES "Order for every change", step 2: compare SHOW CREATE TABLE / SHOW COLUMNS with the expectation and save the
 * output under _evidence/). SELECT / SHOW only, read-only session. Run it BEFORE and AFTER each migration and save both outputs.
 *
 *   dev:   php Docs/support-projects/_evidence/db/sp_schema_snapshot.php > Docs/support-projects/_evidence/db/dev-before-<n>-YYYYMMDD.txt
 *   live:  DB_CONNECTION=live CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php Docs/support-projects/_evidence/db/sp_schema_snapshot.php live > ...
 *
 * Prints, as plain text: the host and server version, `SHOW CREATE TABLE` for task_management_projects and task_management_project_tickets (or "does not exist"), the project_kind /
 * parent_project_id facts, the `migrations` rows of this effort, the Support Projects menu row and its rights, and the Support root. No personal data is printed.
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$db = DB::connection($conn);
$db->statement('SET SESSION TRANSACTION READ ONLY');

$say = function (string $title, $value) {
    echo "\n== $title ==\n";
    echo is_string($value) ? $value . "\n" : json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
};
$try = function (string $title, callable $fn) use ($say) {
    try {
        $say($title, $fn());
    } catch (Throwable $e) {
        $say($title, 'ERROR: ' . substr($e->getMessage(), 0, 200));
    }
};

echo 'connection: ' . $conn . '  host: ' . config("database.connections.$conn.host") . '  at: ' . date('Y-m-d H:i:s') . "\n";
$try('server', fn () => $db->selectOne('SELECT VERSION() AS version, @@sql_mode AS sql_mode, @@explicit_defaults_for_timestamp AS explicit_ts'));

foreach (['task_management_projects', 'task_management_project_tickets'] as $table) {
    $try("SHOW CREATE TABLE $table", function () use ($db, $table) {
        $exists = $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
        if ((int) $exists->n === 0) {
            return 'does not exist';
        }
        $row = (array) $db->selectOne("SHOW CREATE TABLE `$table`");

        return $row['Create Table'] ?? json_encode($row);
    });
}

$try('task_management_projects: project_kind counts and parent pointers', function () use ($db) {
    $has = $db->select("SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_management_projects' AND COLUMN_NAME IN ('project_kind','parent_project_id')");
    if (count($has) < 2) {
        return ['columns_present' => array_map(fn ($r) => $r->c, $has), 'note' => 'not migrated yet'];
    }

    return [
        'by_kind' => $db->select('SELECT project_kind, COUNT(*) AS n FROM task_management_projects GROUP BY project_kind'),
        'with_parent' => (int) $db->selectOne('SELECT COUNT(*) AS n FROM task_management_projects WHERE parent_project_id IS NOT NULL')->n,
        'total' => (int) $db->selectOne('SELECT COUNT(*) AS n FROM task_management_projects')->n,
    ];
});
$try('task_management_project_tickets: row count', function () use ($db) {
    $exists = $db->selectOne("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_management_project_tickets'");

    return (int) $exists->n === 0 ? 'table does not exist' : (int) $db->selectOne('SELECT COUNT(*) AS n FROM task_management_project_tickets')->n;
});
$try('migrations of this effort', fn () => $db->select("SELECT migration, batch FROM migrations WHERE migration LIKE '2027_01_20_09%' ORDER BY migration"));
$try('Support root and the Support Projects leaf', fn () => $db->select("SELECT id, access_link, status, sub_institute_id, level FROM tblmenumaster_g2g WHERE access_link IN ('/module/crm/support', '/module/crm/support/projects') ORDER BY access_link"));
$try('rights on the Support Projects leaf (profile, verbs, tenant)', function () use ($db) {
    $leaf = $db->selectOne("SELECT id FROM tblmenumaster_g2g WHERE access_link = '/module/crm/support/projects' LIMIT 1");
    if (! $leaf) {
        return 'no leaf row yet';
    }

    return $db->select('SELECT profile_id, can_view, can_add, can_edit, can_delete, sub_institute_id FROM tblgroupwise_rights_g2g WHERE menu_id = ? ORDER BY profile_id', [$leaf->id]);
});
