<?php
/**
 * READ-ONLY check of one database around the two Communication migrations (Platform Services > Communication, written 15 Dec 2026).
 *
 *   php Docs/platform-services/communication/_evidence/db/rollout_check.php <connection> before|after [output-folder]
 *
 * SELECT and SHOW only (the session is made read-only first). `before`: server identity, which of the two migration files are already recorded, which of the six tables already
 * exist, any leftover zz_probe_ tables. `after`: SHOW CREATE TABLE of the six tables saved as text, and a structured copy (columns and indexes) saved as JSON so dev and live can be
 * compared without the version-specific wording of SHOW CREATE TABLE getting in the way.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

const MIGRATIONS = ['2027_01_14_100000_create_g2g_comm_ledger_tables', '2027_01_14_100100_create_g2g_comm_config_tables'];
const TABLES = ['g2g_comm_message', 'g2g_comm_event', 'g2g_comm_heartbeat', 'g2g_comm_template', 'g2g_comm_account', 'g2g_comm_account_health'];

$conn = $argv[1] ?? config('database.default');
$phase = $argv[2] ?? 'before';
$outDir = $argv[3] ?? __DIR__;
$db = DB::connection($conn);
$db->statement('SET SESSION TRANSACTION READ ONLY');

$server = (array) $db->selectOne('SELECT VERSION() AS version, @@sql_mode AS sql_mode, @@session.time_zone AS session_tz, @@system_time_zone AS system_tz');
$out = [
    'connection' => $conn, 'host' => config("database.connections.$conn.host"), 'database' => config("database.connections.$conn.database"),
    'checked_at_php' => date('c'), 'phase' => $phase, 'server' => $server,
];

$exists = fn (string $t): bool => (int) $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])->n > 0;

$out['migrations_recorded'] = $db->table('migrations')->whereIn('migration', MIGRATIONS)->pluck('migration')->all();
$out['newest_recorded_migrations'] = $db->table('migrations')->orderByDesc('id')->limit(3)->pluck('migration')->all();
$out['tables_present'] = array_values(array_filter(TABLES, $exists));
$out['row_counts'] = [];
foreach ($out['tables_present'] as $t) {
    $out['row_counts'][$t] = (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$t`")->n;
}
$out['probe_tables_left'] = array_map(fn ($r) => array_values((array) $r)[0], $db->select("SHOW TABLES LIKE 'zz\\_probe\\_%'"));
$out['tenant_setting_comm_rows'] = $exists('tenant_setting') ? (int) $db->selectOne("SELECT COUNT(*) AS n FROM tenant_setting WHERE setting_key LIKE 'comm.%'")->n : 'table absent';

if ($phase === 'after') {
    $text = '';
    $structure = [];
    foreach (TABLES as $table) {
        if (! $exists($table)) {
            $structure[$table] = null;
            $text .= "-- $table: MISSING\n\n";
            continue;
        }
        $create = (array) $db->selectOne("SHOW CREATE TABLE `$table`");
        $text .= '-- ' . $table . ' (' . $conn . ', ' . $server['version'] . ")\n" . ($create['Create Table'] ?? '') . ";\n\n";
        $structure[$table] = [
            'columns' => array_map(fn ($c) => [$c->Field, strtolower($c->Type), $c->Null, $c->Default, strtolower((string) $c->Extra)], $db->select("SHOW COLUMNS FROM `$table`")),
            'indexes' => array_map(fn ($i) => [$i->Key_name, (int) $i->Non_unique, (int) $i->Seq_in_index, $i->Column_name], $db->select("SHOW INDEX FROM `$table`")),
            'rows' => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$table`")->n,
            'collation' => (string) $db->selectOne('SELECT TABLE_COLLATION AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->c,
            'engine' => (string) $db->selectOne('SELECT ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])->e,
        ];
    }
    file_put_contents($outDir . "/show-create-$conn-" . date('Ymd') . '.sql', $text);
    file_put_contents($outDir . "/structure-$conn-" . date('Ymd') . '.json', json_encode($structure, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $out['saved'] = ["show-create-$conn-" . date('Ymd') . '.sql', "structure-$conn-" . date('Ymd') . '.json'];
}

file_put_contents($outDir . "/rollout-$phase-$conn-" . date('Ymd') . '.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
