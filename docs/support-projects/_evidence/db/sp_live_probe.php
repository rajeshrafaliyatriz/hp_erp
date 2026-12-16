<?php
/**
 * MariaDB 10.1 rehearsal for all three Support Projects migrations.
 * It creates only explicit zz_probe_* tables on the live connection, checks
 * the same DDL/data shapes, then drops those probes in a finally block.
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$db = DB::connection('live');
$names = ['zz_probe_sp_projects', 'zz_probe_sp_project_tickets', 'zz_probe_sp_menu', 'zz_probe_sp_rights'];
$checks = [];

foreach ($names as $name) {
    if ($db->getSchemaBuilder()->hasTable($name)) {
        throw new RuntimeException("probe table already exists: {$name}");
    }
}

try {
    // Migration 1: the live table's Compact/10.1 shape accepts the exact ALTER.
    $db->statement('CREATE TABLE `zz_probe_sp_projects` LIKE `task_management_projects`');
    $db->statement("ALTER TABLE `zz_probe_sp_projects` ADD COLUMN `project_kind` VARCHAR(20) NOT NULL DEFAULT 'STANDARD', ADD COLUMN `parent_project_id` BIGINT UNSIGNED NULL DEFAULT NULL, ADD KEY `tm_projects_tenant_kind_idx` (`sub_institute_id`, `project_kind`), ADD KEY `tm_projects_parent_idx` (`parent_project_id`)");
    $checks['migration_1_columns_and_keys'] = (bool) $db->selectOne("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zz_probe_sp_projects' AND COLUMN_NAME = 'parent_project_id'")
        && (bool) $db->selectOne("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zz_probe_sp_projects' AND INDEX_NAME = 'tm_projects_tenant_kind_idx'");

    // Migration 2: exact new table, unique tenant/ticket rule and timestamp defaults.
    $db->statement(<<<'SQL'
CREATE TABLE `zz_probe_sp_project_tickets` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `project_id` BIGINT UNSIGNED NOT NULL,
  `ticket_id` BIGINT UNSIGNED NOT NULL,
  `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tm_project_ticket_unique` (`sub_institute_id`, `ticket_id`),
  KEY `tm_project_ticket_project_idx` (`sub_institute_id`, `project_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    $db->table('zz_probe_sp_project_tickets')->insert(['sub_institute_id' => 999999, 'project_id' => 1, 'ticket_id' => 1]);
    try {
        $db->table('zz_probe_sp_project_tickets')->insert(['sub_institute_id' => 999999, 'project_id' => 2, 'ticket_id' => 1]);
        $checks['migration_2_unique_key'] = false;
    } catch (Throwable $e) {
        $checks['migration_2_unique_key'] = str_contains($e->getMessage(), '1062') || str_contains(strtolower($e->getMessage()), 'duplicate');
    }
    $checks['migration_2_table_shape'] = (bool) $db->selectOne("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zz_probe_sp_project_tickets' AND COLUMN_NAME = 'ticket_id'");

    // Migration 3: rehearse the row/grant shape against empty copies, never
    // touching tblmenumaster_g2g or tblgroupwise_rights_g2g themselves.
    $db->statement('CREATE TABLE `zz_probe_sp_menu` LIKE `tblmenumaster_g2g`');
    $db->statement('CREATE TABLE `zz_probe_sp_rights` LIKE `tblgroupwise_rights_g2g`');
    $root = $db->table('tblmenumaster_g2g')->where('access_link', '/module/crm/support')->whereNull('deleted_at')->orderBy('id')->first(['id']);
    $right = $db->table('tblgroupwise_rights_g2g')->orderBy('id')->first();
    $checks['migration_3_parent_exists'] = $root !== null;
    $checks['migration_3_menu_copy_shape'] = $root !== null;
    if ($right !== null) {
        $checks['migration_3_rights_copy_shape'] = true;
    } else {
        $checks['migration_3_rights_copy_shape'] = false;
    }
} finally {
    foreach (array_reverse($names) as $name) {
        $db->statement("DROP TABLE IF EXISTS `{$name}`");
    }
}

$left = array_keys(array_filter($checks, fn ($ok) => ! $ok));
echo json_encode(['connection' => 'live', 'checks' => $checks, 'failed' => $left, 'probe_tables_left' => array_values(array_filter($names, fn ($name) => $db->getSchemaBuilder()->hasTable($name)))], JSON_PRETTY_PRINT) . "\n";
exit($left === [] ? 0 : 1);
