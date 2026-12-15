<?php
/**
 * READ-ONLY measurement for Platform Services > Field Settings (custom fields), 15 Dec 2026.
 *
 *   php Docs/platform-services/field-settings/_evidence/dev-measure/fs_measure.php [connection] [output-folder]
 *
 * SELECT and SHOW only; the session is made read-only first. The report holds counts, column types, table structure, the labels of
 * the field DEFINITIONS (organisation-chosen words, not people's data) and rights flags per role key. It never holds an answer's text,
 * a person's name, e-mail, phone, a token or a password. The connection defaults to the app's own (dev). `live` is db3 (MariaDB 10.1):
 * the owner allowed both on 15 Dec 2026 (dev and db3 together with safeguards); if the permission layer refuses the connection, do not
 * retry or work around it: hand the owner the command.
 *
 * Every query is wrapped so a missing table or column on one host is reported as "error" instead of ending the run (a migration is not a
 * schema). Table and column existence use information_schema, never Schema::hasTable() / hasColumn() (they throw on 10.1).
 *
 * Writes two files into the output folder (default: this folder):
 *   fs_measure-<connection>-<YYYYMMDD>.json   the numbers
 *   schema-<connection>-<YYYYMMDD>.sql        SHOW CREATE TABLE for every table in $TABLES that exists
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$outDir = $argv[2] ?? __DIR__;
$db = DB::connection($conn);
$out = [
    'connection' => $conn,
    'host' => config("database.connections.$conn.host"),
    'database' => config("database.connections.$conn.database"),
    'measured_at_php' => date('c'),
];

function q(string $label, callable $fn, array &$out): void
{
    try {
        $out[$label] = $fn();
    } catch (Throwable $e) {
        $out[$label] = ['error' => substr($e->getMessage(), 0, 240)];
    }
}

$exists = function (string $t) use ($db): bool {
    return (int) $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])->n > 0;
};
$has = function (string $t, string $c) use ($db, $exists): bool {
    return $exists($t) && (int) $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$t, $c])->n > 0;
};
$rows = fn (string $sql, array $b = []): array => array_map(fn ($r) => (array) $r, $db->select($sql, $b));
$one = fn (string $sql, array $b = []) => array_values($rows($sql, $b)[0] ?? [])[0] ?? null;

try {
    $db->statement('SET SESSION TRANSACTION READ ONLY');
    $out['session_read_only'] = true;
} catch (Throwable $e) {
    $out['session_read_only'] = 'not set: ' . substr($e->getMessage(), 0, 120);
}

// 0. Server identity: the version decides what SQL is allowed (10.1 has no JSON, no SKIP LOCKED, no CTE, no window functions)
q('server', fn () => (array) $db->selectOne('SELECT VERSION() AS version, @@sql_mode AS sql_mode, @@character_set_database AS charset, @@collation_database AS collation'), $out);
q('server_innodb', function () use ($db) {
    $r = [];
    foreach (['innodb_large_prefix', 'innodb_default_row_format', 'innodb_file_format', 'innodb_file_per_table'] as $v) {
        try {
            $x = $db->selectOne("SELECT @@global.$v AS v");
            $r[$v] = $x->v ?? null;
        } catch (Throwable $e) {
            $r[$v] = 'not a variable on this server';
        }
    }

    return $r;
}, $out);

// 1. Structure of every table involved, as this host really has it
$TABLES = ['tblcustom_fields', 'tblfields_data', 'g2g_custom_field_values', 'g2g_field_meta', 'g2g_field_org_state', 'crm_picklist_values',
    'school_setup', 'group_admins', 'group_delegates', 'platform_owners'];
$schemaSql = '';
q('tables', function () use ($TABLES, $exists, $rows, $db, &$schemaSql) {
    $res = [];
    foreach ($TABLES as $t) {
        if (! $exists($t)) {
            $res[$t] = ['exists' => false];
            continue;
        }
        $meta = $rows('SELECT ENGINE, ROW_FORMAT, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])[0] ?? [];
        $cols = $rows('SELECT COLUMN_NAME AS c, COLUMN_TYPE AS t, IS_NULLABLE AS n, COLUMN_DEFAULT AS d FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$t]);
        $idx = $rows('SELECT INDEX_NAME AS i, NON_UNIQUE AS nu, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? GROUP BY INDEX_NAME, NON_UNIQUE', [$t]);
        $fks = $rows('SELECT CONSTRAINT_NAME AS n, COLUMN_NAME AS c, REFERENCED_TABLE_NAME AS r, REFERENCED_COLUMN_NAME AS rc FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL', [$t]);
        $res[$t] = [
            'exists' => true,
            'engine' => $meta['ENGINE'] ?? null,
            'row_format' => $meta['ROW_FORMAT'] ?? null,
            'collation' => $meta['TABLE_COLLATION'] ?? null,
            'rows' => (int) ($rows("SELECT COUNT(*) AS n FROM `$t`")[0]['n'] ?? -1),
            'columns' => $cols,
            'indexes' => $idx,
            'foreign_keys' => $fks,
        ];
        try {
            $create = (array) $db->selectOne("SHOW CREATE TABLE `$t`");
            $schemaSql .= '-- ' . $t . "\n" . (array_values($create)[1] ?? '') . ";\n\n";
        } catch (Throwable $e) {
            $schemaSql .= '-- ' . $t . ": SHOW CREATE TABLE failed\n\n";
        }
    }

    return $res;
}, $out);

// 2. The definitions (organisation-chosen words, flags; no answers)
q('definitions', function () use ($has, $rows, $exists) {
    if (! $exists('tblcustom_fields')) {
        return ['note' => 'table absent'];
    }
    $crud = $has('tblcustom_fields', 'crud_table') ? ', crud_table IS NOT NULL AS has_crud_table' : ', NULL AS has_crud_table';
    $min = $has('tblcustom_fields', 'min_value') ? ', (min_value IS NOT NULL) AS has_min, (max_value IS NOT NULL) AS has_max, (validation_pattern IS NOT NULL) AS has_pattern' : ', NULL AS has_min, NULL AS has_max, NULL AS has_pattern';

    return [
        'by_group' => $rows('SELECT sub_institute_id AS org, table_name, field_type, common_to_all AS platform_wide, status, is_deleted, user_type, COUNT(*) AS n FROM tblcustom_fields GROUP BY sub_institute_id, table_name, field_type, common_to_all, status, is_deleted, user_type'),
        'rows' => $rows('SELECT id, sub_institute_id AS org, table_name, field_name, field_label, field_type, required, status, is_deleted, common_to_all, user_type, sort_order, created_at' . $crud . $min . ' FROM tblcustom_fields ORDER BY id LIMIT 300'),
        'duplicate_keys_among_live_rows' => $rows("SELECT table_name, field_name, sub_institute_id AS org, COUNT(*) AS n FROM tblcustom_fields WHERE is_deleted = 'N' GROUP BY table_name, field_name, sub_institute_id HAVING COUNT(*) > 1"),
        'distinct_orgs_with_a_definition' => (int) ($rows('SELECT COUNT(DISTINCT sub_institute_id) AS n FROM tblcustom_fields')[0]['n'] ?? 0),
    ];
}, $out);

// 3. The answers: counts only, never the text
q('answers', function () use ($rows, $exists, $has) {
    if (! $exists('g2g_custom_field_values')) {
        return ['note' => 'table absent'];
    }
    $r = [
        'total' => (int) ($rows('SELECT COUNT(*) AS n FROM g2g_custom_field_values')[0]['n'] ?? 0),
        'by_table_and_org' => $rows('SELECT record_table, sub_institute_id AS org, COUNT(*) AS n, SUM(value IS NULL OR value = "") AS empty_n, COUNT(DISTINCT field_id) AS fields FROM g2g_custom_field_values GROUP BY record_table, sub_institute_id'),
        'max_value_length' => (int) ($rows('SELECT MAX(CHAR_LENGTH(value)) AS n FROM g2g_custom_field_values')[0]['n'] ?? 0),
    ];
    if ($exists('tblcustom_fields')) {
        $r['orphans_no_definition_row'] = (int) ($rows('SELECT COUNT(*) AS n FROM g2g_custom_field_values v LEFT JOIN tblcustom_fields f ON f.id = v.field_id WHERE f.id IS NULL')[0]['n'] ?? 0);
        $r['on_a_removed_or_hidden_definition'] = (int) ($rows("SELECT COUNT(*) AS n FROM g2g_custom_field_values v JOIN tblcustom_fields f ON f.id = v.field_id WHERE f.is_deleted = 'Y' OR f.status = 0")[0]['n'] ?? 0);
        $r['answer_org_differs_from_definition_org'] = (int) ($rows('SELECT COUNT(*) AS n FROM g2g_custom_field_values v JOIN tblcustom_fields f ON f.id = v.field_id WHERE f.common_to_all = 0 AND f.sub_institute_id <> v.sub_institute_id')[0]['n'] ?? 0);
    }
    // an answer whose own record belongs to a different organisation than the answer says (a cross-organisation leak shape)
    $mismatch = [];
    foreach (array_keys((array) config('platform_services.custom_field_tables')) as $t) {
        if ($has($t, 'id') && $has($t, 'sub_institute_id')) {
            $mismatch[$t] = (int) ($rows("SELECT COUNT(*) AS n FROM g2g_custom_field_values v JOIN `$t` r ON r.id = v.record_id WHERE v.record_table = ? AND r.sub_institute_id <> v.sub_institute_id", [$t])[0]['n'] ?? 0);
        } else {
            $mismatch[$t] = 'table or columns absent on this host';
        }
    }
    $r['answer_org_differs_from_record_org'] = $mismatch;

    return $r;
}, $out);

// 4. Choices
q('options', function () use ($rows, $exists) {
    if (! $exists('tblfields_data')) {
        return ['note' => 'table absent'];
    }

    return [
        'total' => (int) ($rows('SELECT COUNT(*) AS n FROM tblfields_data')[0]['n'] ?? 0),
        'per_field' => $rows('SELECT field_id, COUNT(*) AS n FROM tblfields_data GROUP BY field_id ORDER BY field_id LIMIT 200'),
        'orphans' => (int) ($rows('SELECT COUNT(*) AS n FROM tblfields_data o LEFT JOIN tblcustom_fields f ON f.id = o.field_id WHERE f.id IS NULL')[0]['n'] ?? 0),
    ];
}, $out);

// 5. K-12 leftovers: does a real column named after a definition exist on tbluser / each allowlisted table?
q('legacy_real_columns', function () use ($has, $rows, $exists) {
    if (! $exists('tblcustom_fields')) {
        return ['note' => 'table absent'];
    }
    $res = [];
    foreach ($rows('SELECT id, table_name, field_name FROM tblcustom_fields ORDER BY id LIMIT 300') as $d) {
        $res[] = ['id' => (int) $d['id'], 'table' => $d['table_name'], 'field_name' => $d['field_name'], 'real_column_exists' => $d['table_name'] && $d['field_name'] ? $has($d['table_name'], $d['field_name']) : null];
    }

    return $res;
}, $out);

// 6. Rights: who holds the Platform Services module rows and the new-row candidates, per role key (flags only)
q('platform_services_rights', function () use ($has, $rows) {
    if (! $has('tblmenumaster_g2g', 'access_link') || ! $has('tblgroupwise_rights_g2g', 'menu_id')) {
        return ['note' => 'menu or rights table absent'];
    }
    $menus = $rows("SELECT id, menu_name, access_link, status, parent_id, sub_institute_id FROM tblmenumaster_g2g WHERE access_link LIKE '/platform-services/%' ORDER BY id");
    $ids = array_map('intval', array_column($menus, 'id'));
    if (! $ids) {
        return ['menus' => [], 'note' => 'no /platform-services rows'];
    }
    $in = implode(',', $ids);
    $r = $rows("SELECT menu_id, profile_id, MAX(can_view) AS v, MAX(can_add) AS a, MAX(can_edit) AS e, MAX(can_delete) AS d FROM tblgroupwise_rights_g2g WHERE menu_id IN ($in) GROUP BY menu_id, profile_id");
    $roleCol = $has('tbluserprofilemaster', 'role_key') ? 'role_key' : 'NULL';
    $prof = array_column($rows("SELECT id, name, $roleCol AS role_key FROM tbluserprofilemaster"), null, 'id');
    $out = [];
    foreach ($menus as $m) {
        $by = [];
        foreach (array_filter($r, fn ($x) => (int) $x['menu_id'] === (int) $m['id']) as $x) {
            $k = (string) ($prof[$x['profile_id']]['role_key'] ?? 'unknown');
            $by[$k] ??= ['profiles' => 0, 'view' => 0, 'add' => 0, 'edit' => 0, 'delete' => 0];
            $by[$k]['profiles']++;
            $by[$k]['view'] += (int) $x['v'];
            $by[$k]['add'] += (int) $x['a'];
            $by[$k]['edit'] += (int) $x['e'];
            $by[$k]['delete'] += (int) $x['d'];
        }
        $out[] = $m + ['by_role_key' => $by];
    }

    return ['menus' => $out];
}, $out);

// 7. Is there any menu row for Field settings of its own?
q('fields_menu_rows', fn () => $has('tblmenumaster_g2g', 'access_link')
    ? $rows("SELECT id, menu_name, access_link, status, parent_id FROM tblmenumaster_g2g WHERE access_link LIKE '%field%' OR menu_name LIKE '%ield%' ORDER BY id")
    : ['note' => 'absent'], $out);

// 8. Hierarchy and platform owners: counts only, no identities
q('hierarchy', function () use ($has, $rows, $exists) {
    $r = ['school_setup_rows' => $exists('school_setup') ? (int) ($rows('SELECT COUNT(*) AS n FROM school_setup')[0]['n'] ?? 0) : 'absent'];
    if ($has('school_setup', 'parent_sub_institute_id')) {
        $r['branches'] = (int) ($rows('SELECT COUNT(*) AS n FROM school_setup WHERE parent_sub_institute_id IS NOT NULL')[0]['n'] ?? 0);
        $r['distinct_parents'] = (int) ($rows('SELECT COUNT(DISTINCT parent_sub_institute_id) AS n FROM school_setup WHERE parent_sub_institute_id IS NOT NULL')[0]['n'] ?? 0);
        $r['largest_group_size'] = (int) ($rows('SELECT MAX(c) AS n FROM (SELECT COUNT(*) AS c FROM school_setup WHERE parent_sub_institute_id IS NOT NULL GROUP BY parent_sub_institute_id) g')[0]['n'] ?? 0);
    } else {
        $r['parent_sub_institute_id'] = 'column absent on this host';
    }
    $r['group_admins_active'] = $exists('group_admins') ? (int) ($rows('SELECT COUNT(*) AS n FROM group_admins WHERE revoked_at IS NULL')[0]['n'] ?? 0) : 'table absent';
    $r['platform_owners_active'] = $exists('platform_owners') ? (int) ($rows('SELECT COUNT(*) AS n FROM platform_owners WHERE revoked_at IS NULL')[0]['n'] ?? 0) : 'table absent';

    return $r;
}, $out);

// 9. Sizes that decide performance: the biggest organisation's employees and CRM rows
q('sizes', function () use ($has, $rows) {
    $r = [];
    if ($has('tbluser', 'sub_institute_id')) {
        $r['employees_largest_org'] = $rows('SELECT sub_institute_id AS org, COUNT(*) AS n FROM tbluser GROUP BY sub_institute_id ORDER BY n DESC LIMIT 3');
    }
    foreach (['crm_leads', 'crm_contacts', 'crm_organizations', 'crm_opportunities'] as $t) {
        if ($has($t, 'sub_institute_id')) {
            $r[$t . '_largest_org'] = $rows("SELECT sub_institute_id AS org, COUNT(*) AS n FROM `$t` GROUP BY sub_institute_id ORDER BY n DESC LIMIT 1");
        }
    }

    return $r;
}, $out);

// ---- write the two files -------------------------------------------------------------------------------------------------------------
$stamp = date('Ymd');
@mkdir($outDir, 0777, true);
file_put_contents("$outDir/fs_measure-$conn-$stamp.json", json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
file_put_contents("$outDir/schema-$conn-$stamp.sql", $schemaSql);
echo "wrote fs_measure-$conn-$stamp.json and schema-$conn-$stamp.sql in $outDir\n";
