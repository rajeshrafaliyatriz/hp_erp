<?php
/**
 * LIVE REHEARSAL of the four Process Builder migrations on `zz_probe_` scratch tables (DB-RULES "Rehearsal": no Docker, use db3).
 *
 *   php live_probe_migrations.php               prints what it would do, touches nothing
 *   php live_probe_migrations.php --confirm-live   creates the scratch tables on LIVE, applies the same DDL, prints SHOW CREATE TABLE, drops them again
 *
 * It touches NO production table: every statement names a `zz_probe_*` table that it creates itself and drops itself (also on failure). The scratch tables copy only the
 * STRUCTURE of the production tables (`CREATE TABLE ... LIKE`), so what is exercised is live's real column types, charset, Compact row format and non-strict mode.
 *
 *   1. zz_probe_department_processes        LIKE department_processes        + the 8 columns and 2 keys of 2027_01_16_100000
 *   2. zz_probe_department_process_runs     LIKE department_process_runs     + the 7 columns and 3 keys of 2027_01_16_100100
 *      zz_probe_department_process_run_steps LIKE department_process_run_steps + KEY dprs_task_idx
 *   3. zz_probe_process_groups              the CREATE TABLE of 2027_01_16_100200, read out of that file and renamed
 *   4. zz_probe_tblmenumaster_g2g / zz_probe_tblgroupwise_rights_g2g  LIKE the two tables; the same two INSERT shapes as 2027_01_16_100300
 * Also READ-ONLY on production: how many Administrator profiles the menu migration would grant on live, and whether the menu row already exists.
 *
 * The statements for 1 and 2 are a MIRROR of the migrations' own (their constants are private); the proof that the real run did the same is the SHOW CREATE TABLE
 * comparison with dev afterwards, which is saved by the real run's own check script. Output: live-probe-<date>.json next to this file.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

$confirm = in_array('--confirm-live', $argv, true);
$db = DB::connection('live');
$host = (string) config('database.connections.live.host');
$dbName = (string) config('database.connections.live.database');
if ($host === '' || $dbName === '') {
    fwrite(STDERR, "the live connection is not configured (DB3_* in .env)\n");
    exit(2);
}
if (config('database.default') === 'live') {
    fwrite(STDERR, "refusing: run this with the normal default connection; it addresses live by name\n");
    exit(2);
}

$migrations = __DIR__ . '/../../../../../database/migrations/';
$out = ['host' => $host, 'database' => $dbName, 'mode' => $confirm ? 'LIVE (scratch tables only)' : 'dry run', 'at' => date('c')];

$scratch = ['zz_probe_department_processes', 'zz_probe_department_process_runs', 'zz_probe_department_process_run_steps', 'zz_probe_process_groups', 'zz_probe_tblmenumaster_g2g', 'zz_probe_tblgroupwise_rights_g2g'];

$version = $db->selectOne('SELECT VERSION() AS v, @@sql_mode AS m')->v ?? '?';
$out['server_version'] = $version;

// READ-ONLY facts about production that the real run depends on
$admins = 0;
foreach ($db->select('SELECT id, sub_institute_id, role_key, name FROM tbluserprofilemaster') as $p) {
    if (RoleKey::fromProfile($p) === 'administrator') {
        $admins++;
    }
}
$out['administrator_profiles_the_menu_migration_would_grant'] = $admins;
$out['menu_row_already_exists'] = $db->selectOne("SELECT id FROM tblmenumaster_g2g WHERE access_link = '/platform-services/add-process'")->id ?? null;
$out['menu_root_1_exists'] = $db->selectOne('SELECT id, menu_name FROM tblmenumaster_g2g WHERE id = 1');
$out['production_tables_present'] = array_map(fn ($t) => (bool) $db->selectOne('SELECT 1 AS x FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]),
    ['department_processes' => 'department_processes', 'department_process_runs' => 'department_process_runs', 'department_process_run_steps' => 'department_process_run_steps', 'process_groups (must be absent)' => 'process_groups']);
$out['already_applied_on_live'] = [
    'scope columns on department_processes' => (bool) $db->selectOne("SELECT 1 AS x FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'department_processes' AND COLUMN_NAME = 'scope_type'"),
];

if (! $confirm) {
    $out['note'] = 'dry run: nothing created. Re-run with --confirm-live to rehearse on zz_probe_ tables.';
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

$drop = function () use ($db, $scratch) {
    foreach ($scratch as $t) {
        $db->statement("DROP TABLE IF EXISTS `$t`");
    }
};
$show = fn (string $t) => ($db->selectOne("SHOW CREATE TABLE `$t`")->{'Create Table'} ?? null);

$results = [];
try {
    $drop();   // leftovers of an earlier failed rehearsal are ours

    // 1. department_processes
    $db->statement('CREATE TABLE `zz_probe_department_processes` LIKE `department_processes`');
    foreach ([
        'scope_type' => "VARCHAR(20) NOT NULL DEFAULT 'department'", 'module_key' => 'VARCHAR(100) NULL DEFAULT NULL', 'submodule_key' => 'VARCHAR(150) NULL DEFAULT NULL',
        'module_label' => 'VARCHAR(100) NULL DEFAULT NULL', 'submodule_label' => 'VARCHAR(100) NULL DEFAULT NULL', 'start_policy' => "VARCHAR(20) NOT NULL DEFAULT 'everyone'",
        'is_template' => 'TINYINT(1) NOT NULL DEFAULT 0', 'legacy_ref' => 'VARCHAR(60) NULL DEFAULT NULL',
    ] as $col => $def) {
        $db->statement("ALTER TABLE `zz_probe_department_processes` ADD COLUMN `$col` $def");
    }
    $db->statement('ALTER TABLE `zz_probe_department_processes` ADD KEY `dp_scope_idx` (`sub_institute_id`, `scope_type`, `module_key`, `deleted_at`)');
    $db->statement('ALTER TABLE `zz_probe_department_processes` ADD UNIQUE KEY `dp_legacy_unique` (`sub_institute_id`, `legacy_ref`)');
    $results['100000_department_processes'] = $show('zz_probe_department_processes');

    // 2. runs and run steps
    $db->statement('CREATE TABLE `zz_probe_department_process_runs` LIKE `department_process_runs`');
    foreach ([
        'scope_type' => "VARCHAR(20) NOT NULL DEFAULT 'department'", 'module_key' => 'VARCHAR(100) NULL DEFAULT NULL', 'submodule_key' => 'VARCHAR(150) NULL DEFAULT NULL',
        'subject_label' => 'VARCHAR(191) NULL DEFAULT NULL', 'syear' => 'VARCHAR(10) NULL DEFAULT NULL', 'start_key' => 'VARCHAR(100) NULL DEFAULT NULL', 'legacy_ref' => 'VARCHAR(60) NULL DEFAULT NULL',
    ] as $col => $def) {
        $db->statement("ALTER TABLE `zz_probe_department_process_runs` ADD COLUMN `$col` $def");
    }
    $db->statement('ALTER TABLE `zz_probe_department_process_runs` ADD KEY `dpr_scope_idx` (`sub_institute_id`, `scope_type`, `status`)');
    $db->statement('ALTER TABLE `zz_probe_department_process_runs` ADD UNIQUE KEY `dpr_legacy_unique` (`sub_institute_id`, `legacy_ref`)');
    $db->statement('ALTER TABLE `zz_probe_department_process_runs` ADD UNIQUE KEY `dpr_start_key_unique` (`sub_institute_id`, `start_key`)');
    $db->statement('CREATE TABLE `zz_probe_department_process_run_steps` LIKE `department_process_run_steps`');
    $db->statement('ALTER TABLE `zz_probe_department_process_run_steps` ADD KEY `dprs_task_idx` (`task_id`)');
    $results['100100_department_process_runs'] = $show('zz_probe_department_process_runs');
    $results['100100_department_process_run_steps'] = $show('zz_probe_department_process_run_steps');

    // 3. process_groups: the migration's own CREATE TABLE, renamed
    $source = file_get_contents($migrations . '2027_01_16_100200_create_process_groups_table.php');
    if (! preg_match("/DB::statement\\('(CREATE TABLE `process_groups` \\(.*?COLLATE=utf8mb4_unicode_ci)'\\);/s", $source, $m)) {
        throw new RuntimeException('could not read the CREATE TABLE out of the process_groups migration');
    }
    $db->statement(str_replace('`process_groups`', '`zz_probe_process_groups`', $m[1]));
    $db->statement("INSERT INTO `zz_probe_process_groups` (sub_institute_id, group_key, label) VALUES (6, 'u_probe', 'Probe')");
    $dup = null;
    try {
        $db->statement("INSERT INTO `zz_probe_process_groups` (sub_institute_id, group_key, label) VALUES (6, 'u_probe', 'Probe again')");
        $dup = 'NOT REFUSED (the unique key is missing!)';
    } catch (Throwable $e) {
        $dup = 'refused as it must be: ' . substr($e->getMessage(), 0, 80);
    }
    $results['100200_process_groups'] = $show('zz_probe_process_groups');
    $results['100200_unique_key_proof'] = $dup;

    // 4. the two INSERT shapes of the menu migration, against the STRUCTURE of live's own menu and rights tables
    $db->statement('CREATE TABLE `zz_probe_tblmenumaster_g2g` LIKE `tblmenumaster_g2g`');
    $db->statement('CREATE TABLE `zz_probe_tblgroupwise_rights_g2g` LIKE `tblgroupwise_rights_g2g`');
    $db->table('zz_probe_tblmenumaster_g2g')->insert([
        'menu_name' => 'Process builder', 'parent_id' => 1, 'level' => 2, 'page_type' => null, 'access_link' => '/platform-services/add-process', 'icon' => '', 'status' => 0,
        'sort_order' => 1, 'sub_institute_id' => null, 'menu_type' => '', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $row = (array) $db->table('zz_probe_tblmenumaster_g2g')->first();
    $db->table('zz_probe_tblgroupwise_rights_g2g')->insert([
        'sub_institute_id' => 6, 'menu_id' => (int) $row['id'], 'profile_id' => 16, 'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1, 'dashboard_right' => 0, 'is_mobile' => 0, 'created_at' => now(),
    ]);
    $results['100300_menu_row_as_stored'] = ['id' => $row['id'], 'menu_name' => $row['menu_name'], 'status' => $row['status'], 'level' => $row['level'], 'sub_institute_id' => $row['sub_institute_id']];
    $results['100300_rights_row_as_stored'] = (array) $db->table('zz_probe_tblgroupwise_rights_g2g')->first();
    $out['result'] = 'all four DDL/INSERT shapes accepted by live';
} catch (Throwable $e) {
    $out['result'] = 'FAILED';
    $out['error'] = substr($e->getMessage(), 0, 600);
} finally {
    $drop();
    $out['scratch_tables_left_behind'] = array_values(array_filter($scratch, fn ($t) => (bool) $db->selectOne('SELECT 1 AS x FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])));
}
$out['show_create_table'] = $results;

$file = __DIR__ . '/live-probe-' . date('Ymd') . '.json';
file_put_contents($file, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo json_encode(['result' => $out['result'], 'error' => $out['error'] ?? null, 'scratch_tables_left_behind' => $out['scratch_tables_left_behind'], 'saved_to' => basename($file)], JSON_PRETTY_PRINT), "\n";
