<?php
/**
 * READ-ONLY state check for the Field Settings migrations (2027_01_16_09*), 15 Dec 2026. Run it BEFORE and AFTER every migration, on dev and on db3.
 *
 *   php Docs/platform-services/field-settings/_evidence/db/fs_db_check.php [connection] [label]
 *
 * SELECT and SHOW only; the session is made read-only first. It writes `fs_db_check-<connection>-<label>.json` next to itself and prints a one-screen summary.
 * It holds counts, structure, and a CHECKSUM of every row over its OLD columns only (so that "an additive migration changed nothing that existed" is a number
 * that is the same before and after). It never holds an answer's text, a person's name, e-mail, phone, a token or a password.
 *
 * Table / column / index existence come from information_schema, never Schema::hasTable() / hasColumn() (they throw on live's MariaDB 10.1).
 * `live` is db3. Its connection is the one the owner allowed on 15 Dec 2026 (dev and db3 together with safeguards).
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$label = $argv[2] ?? 'state';
$db = DB::connection($conn);
$out = [
    'connection' => $conn,
    'host' => config("database.connections.$conn.host"),
    'database' => config("database.connections.$conn.database"),
    'label' => $label,
    'measured_at_php' => date('c'),
];

try {
    $db->statement('SET SESSION TRANSACTION READ ONLY');
    $out['session_read_only'] = true;
} catch (Throwable $e) {
    $out['session_read_only'] = 'not set: ' . substr($e->getMessage(), 0, 120);
}

$rows = fn (string $sql, array $b = []): array => array_map(fn ($r) => (array) $r, $db->select($sql, $b));
$one = fn (string $sql, array $b = []) => array_values($rows($sql, $b)[0] ?? [])[0] ?? null;
$exists = fn (string $t): bool => (int) $one('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]) > 0;

$out['server'] = [
    'version' => $one('SELECT VERSION()'),
    'sql_mode' => $one('SELECT @@sql_mode'),
    'default_charset' => $one('SELECT @@character_set_database'),
    'default_collation' => $one('SELECT @@collation_database'),
];

// The columns the migrations add: left OUT of the "old columns" checksum, so before and after compare like with like.
$added = [
    'tblcustom_fields' => ['scope', 'help_text', 'live_key'],
    'tblfields_data' => ['is_active'],
    'g2g_field_meta' => ['preset'],
];
$watched = ['tblcustom_fields', 'tblfields_data', 'g2g_custom_field_values', 'g2g_field_meta', 'g2g_field_org_state', 'tblmenumaster_g2g', 'tblgroupwise_rights_g2g'];

$tables = [];
foreach ($watched as $t) {
    if (! $exists($t)) {
        $tables[$t] = ['exists' => false];
        continue;
    }
    $info = $rows('SELECT ENGINE, ROW_FORMAT, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])[0] ?? [];
    $columns = $rows('SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS dflt, CHARACTER_SET_NAME AS charset FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$t]);
    $indexRows = $rows('SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique, SEQ_IN_INDEX AS seq, COLUMN_NAME AS col FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$t]);
    $indexes = [];
    foreach ($indexRows as $r) {
        $indexes[$r['name']]['unique'] = ((int) $r['non_unique']) === 0;
        $indexes[$r['name']]['columns'][] = $r['col'];
    }
    $count = (int) $one("SELECT COUNT(*) FROM `$t`");

    // CHECKSUM over the old columns only (CRC32 of every row, summed): equal before and after an additive migration.
    $oldColumns = array_values(array_filter(array_column($columns, 'name'), fn ($c) => ! in_array($c, $added[$t] ?? [], true)));
    $parts = array_map(fn ($c) => "IFNULL(CAST(`$c` AS CHAR), '<NULL>')", $oldColumns);
    $crc = $count === 0 ? 0 : (string) $one("SELECT SUM(CRC32(CONCAT_WS('|', " . implode(', ', $parts) . "))) FROM `$t`");

    $tables[$t] = [
        'exists' => true,
        'engine' => $info['ENGINE'] ?? null,
        'row_format' => $info['ROW_FORMAT'] ?? null,
        'collation' => $info['TABLE_COLLATION'] ?? null,
        'rows' => $count,
        'old_columns_checksum' => $crc,
        'columns' => $columns,
        'indexes' => $indexes,
    ];
}
$out['tables'] = $tables;

// The menu row of Field settings and the administrators' grants on it (what migration 5 touches).
$menu = ['access_link' => '/platform-services/fields-configuration'];
if ($exists('tblmenumaster_g2g')) {
    $row = $rows('SELECT id, menu_name, parent_id, level, status, sort_order FROM tblmenumaster_g2g WHERE access_link = ?', [$menu['access_link']]);
    $menu['rows'] = $row;
    $menu['menu_rows_total'] = (int) $one('SELECT COUNT(*) FROM tblmenumaster_g2g');
    $menu['menu_max_id'] = (int) $one('SELECT MAX(id) FROM tblmenumaster_g2g');
    if ($exists('tblgroupwise_rights_g2g')) {
        $menu['grants_total'] = (int) $one('SELECT COUNT(*) FROM tblgroupwise_rights_g2g');
        $menu['grants_max_id'] = (int) $one('SELECT MAX(id) FROM tblgroupwise_rights_g2g');
        $menuId = $row[0]['id'] ?? null;
        $menu['grants_on_this_row'] = $menuId === null ? 0 : (int) $one('SELECT COUNT(*) FROM tblgroupwise_rights_g2g WHERE menu_id = ?', [$menuId]);
    }
    if ($exists('tbluserprofilemaster')) {
        $profiles = $db->table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name']);
        $byRole = [];
        $adminIds = [];
        foreach ($profiles as $p) {
            $key = RoleKey::fromProfile($p) ?? '(none)';
            $byRole[$key] = ($byRole[$key] ?? 0) + 1;
            if ($key === 'administrator') {
                $adminIds[] = (int) $p->id;
            }
        }
        arsort($byRole);
        $menu['administrator_profiles'] = count($adminIds);
        $menu['profiles_by_role_key'] = $byRole;
        if (isset($menuId) && $menuId !== null && $adminIds !== []) {
            $granted = $db->table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->pluck('profile_id')->map(fn ($v) => (int) $v)->all();
            $menu['administrators_with_a_grant'] = count(array_intersect($adminIds, $granted));
            $menu['non_administrators_with_a_grant'] = count(array_diff($granted, $adminIds));
        }
    }
}
$out['menu_row'] = $menu;

// Which of the five files the `migrations` table says have run on this host.
$names = [
    '2027_01_16_090000_add_scope_and_help_to_tblcustom_fields', '2027_01_16_091000_create_g2g_field_meta', '2027_01_16_092000_create_g2g_field_org_state',
    '2027_01_16_093000_add_active_flag_to_tblfields_data', '2027_01_16_094000_add_field_settings_menu_row', '2027_01_16_095000_add_preset_to_g2g_field_meta',
];
$out['migrations_recorded'] = $exists('migrations') ? $db->table('migrations')->whereIn('migration', $names)->orderBy('id')->pluck('migration')->all() : 'no migrations table';

$file = __DIR__ . "/fs_db_check-{$conn}-{$label}.json";
file_put_contents($file, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

echo "{$conn} ({$out['host']} / {$out['database']}) {$out['server']['version']}  [{$label}]\n";
foreach ($tables as $t => $info) {
    if (! $info['exists']) {
        echo sprintf("  %-26s MISSING\n", $t);
        continue;
    }
    echo sprintf("  %-26s rows %-6d crc(old cols) %-12s cols %-3d %s/%s\n", $t, $info['rows'], $info['old_columns_checksum'], count($info['columns']), $info['engine'], $info['row_format']);
}
echo '  menu row: ' . json_encode($menu['rows'] ?? 'n/a') . '  grants on it: ' . ($menu['grants_on_this_row'] ?? 'n/a') . '  administrator profiles: ' . ($menu['administrator_profiles'] ?? 'n/a') . "\n";
echo '  migrations recorded: ' . json_encode($out['migrations_recorded']) . "\n";
echo "  written: {$file}\n";
