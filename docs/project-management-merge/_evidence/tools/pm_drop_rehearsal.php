<?php
/**
 * REHEARSAL of the drop migration (DB-RULES "Rehearsal"): the same single ALTER the migration sends, but on a SCRATCH copy of the table, never on the real one.
 *   php pm_drop_rehearsal.php <connection> --yes
 *   live: DB_CONNECTION=live CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array php pm_drop_rehearsal.php live --yes
 * It writes ONLY the two scratch tables zz_probe_pm_projects and zz_probe_pm_tickets (CREATE TABLE ... LIKE, no rows copied), prints SHOW CREATE TABLE before and after,
 * and drops both scratch tables in a finally block. It touches no production table. It refuses to run without --yes.
 */
$root = 'C:/Users/MILAN/Downloads/hp_erp';
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? '';
if ($conn === '' || ! in_array('--yes', $argv, true)) {
    fwrite(STDERR, "usage: php pm_drop_rehearsal.php <connection> --yes\n");
    exit(2);
}
$db = DB::connection($conn);
$out = ['connection' => $conn, 'host' => config("database.connections.$conn.host"), 'version' => $db->selectOne('SELECT VERSION() AS v')->v];
$probeP = 'zz_probe_pm_projects';
$probeT = 'zz_probe_pm_tickets';
$show = fn (string $t) => ((array) $db->selectOne("SHOW CREATE TABLE `$t`"))['Create Table'] ?? null;

try {
    $db->statement("DROP TABLE IF EXISTS `$probeP`");
    $db->statement("DROP TABLE IF EXISTS `$probeT`");
    $db->statement("CREATE TABLE `$probeP` LIKE `task_management_projects`");
    $db->statement("CREATE TABLE `$probeT` LIKE `task_management_project_tickets`");
    $out['before_probe_projects_has_columns'] = [
        'project_kind' => count($db->select("SHOW COLUMNS FROM `$probeP` LIKE 'project_kind'")) > 0,
        'parent_project_id' => count($db->select("SHOW COLUMNS FROM `$probeP` LIKE 'parent_project_id'")) > 0,
    ];
    // The same clauses the migration builds for a host that has both keys and both columns: ONE statement.
    $sql = "ALTER TABLE `$probeP` DROP KEY `tm_projects_tenant_kind_idx`, DROP KEY `tm_projects_parent_idx`, DROP COLUMN `project_kind`, DROP COLUMN `parent_project_id`";
    $out['alter_sent'] = $sql;
    $db->statement($sql);
    $db->statement("DROP TABLE `$probeT`");
    $after = $show($probeP);
    $out['after_probe_create'] = $after;
    $out['after_probe_has_columns'] = [
        'project_kind' => count($db->select("SHOW COLUMNS FROM `$probeP` LIKE 'project_kind'")) > 0,
        'parent_project_id' => count($db->select("SHOW COLUMNS FROM `$probeP` LIKE 'parent_project_id'")) > 0,
    ];
    $out['after_probe_has_keys'] = [
        'tm_projects_tenant_kind_idx' => count($db->select("SHOW INDEX FROM `$probeP` WHERE Key_name = 'tm_projects_tenant_kind_idx'")) > 0,
        'tm_projects_parent_idx' => count($db->select("SHOW INDEX FROM `$probeP` WHERE Key_name = 'tm_projects_parent_idx'")) > 0,
    ];
    $out['other_keys_survive'] = count($db->select("SHOW INDEX FROM `$probeP` WHERE Key_name = 'tm_projects_tenant_code_unique'")) > 0;
    $out['ok'] = $out['after_probe_has_columns'] === ['project_kind' => false, 'parent_project_id' => false]
        && $out['after_probe_has_keys'] === ['tm_projects_tenant_kind_idx' => false, 'tm_projects_parent_idx' => false]
        && $out['other_keys_survive'];
} catch (Throwable $e) {
    $out['ok'] = false;
    $out['error'] = substr($e->getMessage(), 0, 300);
} finally {
    try { $db->statement("DROP TABLE IF EXISTS `$probeP`"); $db->statement("DROP TABLE IF EXISTS `$probeT`"); } catch (Throwable $e) { $out['cleanup_error'] = substr($e->getMessage(), 0, 200); }
    $out['scratch_tables_left'] = array_map(fn ($r) => $r->t, $db->select("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'zz\\_probe\\_pm\\_%'"));
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
exit(($out['ok'] ?? false) ? 0 : 1);
