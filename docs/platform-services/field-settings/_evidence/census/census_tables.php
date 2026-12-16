<?php
/**
 * E2 census, part 5: do the candidate RECORD TABLES exist on dev, and which organisation / id / soft-delete columns do they have?
 * DEV database only (the app's default connection `mysql`). SELECT / SHOW / DESCRIBE / EXPLAIN only, through information_schema.
 *
 *   php Docs/platform-services/field-settings/_evidence/census/census_tables.php
 *
 * Tables checked (the union of):
 *   - the 15 allowlisted tables, read from config('platform_services.custom_field_tables') (the app's own config, not a copy);
 *   - controller-tables.csv   primary_table and the first three other_tables of every controller (census_resolve.py);
 *   - entity-overrides.csv    column record_table, when that file exists.
 * Writes table-columns.csv, one row per table: exists, type, approx_rows (an InnoDB estimate from information_schema.tables, NOT a count), column_count, primary_key,
 * has_id / id_type, has_sub_institute_id / its type / nullable, has_deleted_at, other_org_columns (school_id, organization_id, org_id, tenant_id, institute_id, client_id, company_id, parent_sub_institute_id).
 * Only structure and an estimate are read: no row, no person, no credential, no token.
 */

$root = realpath(__DIR__ . '/../../../../..');
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (config('database.default') !== 'mysql') {
    fwrite(STDERR, "refusing to run: the default connection is not `mysql`.\n");
    exit(2);
}

$seen = [];
DB::listen(function ($query) use (&$seen) {
    $seen[] = strtoupper(strtok(ltrim($query->sql), " \t\n\r("));
});
function q(string $sql, array $bindings = []): array
{
    if (!preg_match('/^\s*(SELECT|SHOW|DESCRIBE|EXPLAIN)\b/i', $sql)) {
        throw new RuntimeException('refused: not a read statement');
    }

    return DB::connection('mysql')->select($sql, $bindings);
}
function readCsv(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $fh = fopen($file, 'r');
    $head = fgetcsv($fh, 0, ',', '"', '');
    $rows = [];
    while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        if (count($r) === count($head)) {
            $rows[] = array_combine($head, $r);
        }
    }
    fclose($fh);

    return $rows;
}

echo 'connection : mysql  host=', config('database.connections.mysql.host'), '  database=', DB::connection('mysql')->getDatabaseName(), "\n";

$tables = [];
$source = [];
foreach (array_keys((array) config('platform_services.custom_field_tables', [])) as $t) {
    $tables[$t] = true;
    $source[$t][] = 'allowlist';
}
foreach (readCsv(__DIR__ . '/controller-tables.csv') as $r) {
    if ($r['primary_table'] !== '') {
        $tables[$r['primary_table']] = true;
        $source[$r['primary_table']][] = 'primary';
    }
    foreach (array_slice(explode('|', $r['other_tables']), 0, 3) as $o) {
        $name = trim(explode(':', $o)[0]);
        if ($name !== '' && preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            $tables[$name] = true;
            $source[$name][] = 'other';
        }
    }
}
foreach (readCsv(__DIR__ . '/entity-overrides.csv') as $r) {
    if (!empty($r['record_table']) && preg_match('/^[A-Za-z0-9_]+$/', $r['record_table'])) {
        $tables[$r['record_table']] = true;
        $source[$r['record_table']][] = 'override';
    }
}
$names = array_keys($tables);
sort($names);
$names = array_values(array_filter($names, fn ($t) => preg_match('/^[A-Za-z0-9_]+$/', $t)));

$info = [];
$cols = [];
$pk = [];
foreach (array_chunk($names, 200) as $chunk) {
    $in = implode(',', array_fill(0, count($chunk), '?'));
    foreach (q("SELECT table_name AS t, table_type AS ty, table_rows AS r FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ($in)", $chunk) as $r) {
        $info[strtolower($r->t)] = $r;
    }
    foreach (q("SELECT table_name AS t, column_name AS c, column_type AS ct, is_nullable AS n FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name IN ($in) ORDER BY table_name, ordinal_position", $chunk) as $r) {
        $cols[strtolower($r->t)][$r->c] = $r;
    }
    foreach (q("SELECT table_name AS t, column_name AS c FROM information_schema.statistics WHERE table_schema = DATABASE() AND index_name = 'PRIMARY' AND table_name IN ($in) ORDER BY table_name, seq_in_index", $chunk) as $r) {
        $pk[strtolower($r->t)][] = $r->c;
    }
}

$orgLike = ['school_id', 'organization_id', 'org_id', 'tenant_id', 'institute_id', 'client_id', 'company_id', 'parent_sub_institute_id'];
$head = ['table', 'in_allowlist', 'found_by', 'exists', 'table_type', 'approx_rows', 'column_count', 'primary_key', 'has_id', 'id_type', 'has_sub_institute_id', 'sub_institute_id_type', 'sub_institute_id_nullable', 'has_deleted_at', 'other_org_columns'];
$fh = fopen(__DIR__ . '/table-columns.csv', 'w');
fputcsv($fh, $head, ',', '"', '', "\n");
$exist = 0;
$withOrg = 0;
$allow = array_keys((array) config('platform_services.custom_field_tables', []));
foreach ($names as $t) {
    $k = strtolower($t);
    $e = isset($info[$k]);
    $c = $cols[$k] ?? [];
    if ($e) {
        $exist++;
    }
    if (isset($c['sub_institute_id'])) {
        $withOrg++;
    }
    fputcsv($fh, [
        $t,
        in_array($t, $allow, true) ? 1 : 0,
        implode('+', array_unique($source[$t] ?? [])),
        $e ? 1 : 0,
        $e ? $info[$k]->ty : '',
        $e ? (int) $info[$k]->r : '',
        $e ? count($c) : '',
        $e ? implode(',', $pk[$k] ?? []) : '',
        isset($c['id']) ? 1 : 0,
        $c['id']->ct ?? '',
        isset($c['sub_institute_id']) ? 1 : 0,
        $c['sub_institute_id']->ct ?? '',
        isset($c['sub_institute_id']) ? $c['sub_institute_id']->n : '',
        isset($c['deleted_at']) ? 1 : 0,
        implode('|', array_values(array_intersect($orgLike, array_keys($c)))),
    ], ',', '"', '', "\n");
}
fclose($fh);

$bad = array_diff(array_unique($seen), ['SELECT', 'SHOW', 'DESCRIBE', 'EXPLAIN']);
echo 'statements : ', count($seen), ' (', implode(', ', array_unique($seen)), ')', $bad ? '   NOT ALL READS: ' . implode(',', $bad) : '   all reads', "\n";
echo 'tables     : ', count($names), ' checked, ', $exist, ' exist on dev, ', $withOrg, ' have a sub_institute_id column', "\n";
echo 'wrote      : table-columns.csv in ', __DIR__, "\n";
exit($bad ? 4 : 0);
