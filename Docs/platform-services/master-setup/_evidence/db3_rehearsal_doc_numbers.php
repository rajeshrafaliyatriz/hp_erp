<?php
/**
 * db3 REHEARSAL of migration 2027_01_25_100000_make_crm_document_numbers_unique_per_organisation (the owner's "go" of 23 Dec 2026: "Ha, rehearsal pachhi live par chalavo").
 *
 * Touches ONLY three scratch tables, `zz_probe_ms_crm_invoices`, `zz_probe_ms_crm_quotes` and `zz_probe_ms_crm_sales_orders` (each `CREATE TABLE ... LIKE` the real one: the same columns and the
 * same indexes, no rows, no foreign keys), made and dropped here. The real tables are never altered, read for rows or written. It refuses unless the `live` connection is 128.199.17.97.
 *
 * It runs the migration's OWN code on the scratch tables (its `uniqueIndexOn`, `swap` and `duplicateNumber`, called through reflection with the scratch table's name), so what is rehearsed is
 * the real ALTER text on MariaDB 10.1: the single-column unique index found by its columns and swapped for (sub_institute_id, number) in ONE statement; then the new rule (two organisations may
 * hold the same number, one organisation may not); then the way back (`down()`'s refusal while two organisations hold one number, and the single-column index returning once they do not).
 *
 *   php Docs/platform-services/master-setup/_evidence/db3_rehearsal_doc_numbers.php
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (config('database.connections.live.host') !== '128.199.17.97') {
    fwrite(STDERR, "REFUSED: the live connection is not db3\n");
    exit(2);
}
config(['database.default' => 'live']);
DB::purge('live');
$c = DB::connection('live');
echo 'host ', config('database.connections.live.host'), ', version ', $c->selectOne('select version() v')->v, ', database ', $c->getDatabaseName(), PHP_EOL;

$migration = require __DIR__ . '/../../../../database/migrations/2027_01_25_100000_make_crm_document_numbers_unique_per_organisation.php';
$reflection = new ReflectionClass($migration);
$call = function (string $method, ...$args) use ($migration, $reflection) {
    $m = $reflection->getMethod($method);
    $m->setAccessible(true);

    return $m->invoke($migration, ...$args);
};

$tables = ['crm_invoices' => 'invoice_no', 'crm_quotes' => 'quote_no', 'crm_sales_orders' => 'so_no'];
$failed = 0;
$check = function (string $name, $got, $want) use (&$failed): void {
    $ok = $got === $want;
    echo '  ', $ok ? 'PASS ' : 'FAIL ', $name, $ok ? '' : '  got ' . json_encode($got) . '  want ' . json_encode($want), PHP_EOL;
    if (! $ok) {
        $failed++;
    }
};

/** A row for the scratch table: every NOT NULL column that has no default gets a value of its type. */
$row = function (string $scratch, int $tenant, string $column, string $number) use ($c): array {
    $out = [];
    foreach ($c->select('select COLUMN_NAME n, DATA_TYPE t, COLUMN_TYPE ct, IS_NULLABLE nl, COLUMN_DEFAULT d, EXTRA e from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ?', [$scratch]) as $col) {
        if (stripos((string) $col->e, 'auto_increment') !== false || $col->nl === 'YES' || $col->d !== null) {
            continue;
        }
        $out[$col->n] = match (true) {
            in_array($col->t, ['int', 'bigint', 'tinyint', 'smallint', 'mediumint', 'decimal', 'float', 'double'], true) => 0,
            in_array($col->t, ['datetime', 'timestamp'], true) => date('Y-m-d H:i:s'),
            $col->t === 'date' => date('Y-m-d'),
            $col->t === 'enum' => (preg_match("/^enum\\('([^']*)'/", $col->ct, $m) === 1 ? $m[1] : ''),
            default => 'x',
        };
    }
    $out['sub_institute_id'] = $tenant;
    $out[$column] = $number;

    return $out;
};

foreach ($tables as $table => $column) {
    $scratch = 'zz_probe_ms_' . $table;
    echo "== $table -> $scratch ($column)\n";
    try {
        $c->statement("DROP TABLE IF EXISTS `$scratch`");
        $c->statement("CREATE TABLE `$scratch` LIKE `$table`");
        $check('the scratch table has no rows', $c->table($scratch)->count(), 0);

        $global = $call('uniqueIndexOn', $scratch, [$column]);
        $check('the single-column unique index is found by its columns', $global, $table . '_' . $column . '_unique');
        $check('and the per-organisation one is not there yet', $call('uniqueIndexOn', $scratch, ['sub_institute_id', $column]), null);

        $perOrganisation = $table . '_sub_institute_id_' . $column . '_unique';
        $call('swap', $scratch, $global, [$perOrganisation, ['sub_institute_id', $column]]);
        $check('after ONE ALTER the single-column index is gone', $call('uniqueIndexOn', $scratch, [$column]), null);
        $check('and the per-organisation one is there under the migration\'s own name', $call('uniqueIndexOn', $scratch, ['sub_institute_id', $column]), $perOrganisation);
        $key = $c->selectOne('select group_concat(COLUMN_NAME order by SEQ_IN_INDEX) cols from information_schema.STATISTICS where TABLE_SCHEMA = database() and TABLE_NAME = ? and INDEX_NAME = ?', [$scratch, $perOrganisation]);
        echo '  the new key: (', $key->cols, ')', PHP_EOL;

        $number = 'INV/2026-27/00001';
        $c->table($scratch)->insert($row($scratch, 999991, $column, $number));
        $c->table($scratch)->insert($row($scratch, 999992, $column, $number));
        $check('two organisations now hold the SAME number', $c->table($scratch)->where($column, $number)->count(), 2);

        $refused = null;
        try {
            $c->table($scratch)->insert($row($scratch, 999991, $column, $number));
        } catch (Throwable $e) {
            $refused = (int) ($e->errorInfo[1] ?? 0);
        }
        $check('one organisation may NOT hold it twice (MariaDB error 1062)', $refused, 1062);

        $check('down() would refuse: the number two organisations hold is named', $call('duplicateNumber', $scratch, $column), $number);
        $c->table($scratch)->where('sub_institute_id', 999992)->delete();
        $check('and once only one organisation holds it, it would not refuse', $call('duplicateNumber', $scratch, $column), null);
        // down() names the index it puts back after the REAL table: `crm_invoices_invoice_no_unique`
        $call('swap', $scratch, $perOrganisation, [$table . '_' . $column . '_unique', [$column]]);
        $check('the way back: the single-column index is back in ONE ALTER', $call('uniqueIndexOn', $scratch, [$column]), $table . '_' . $column . '_unique');
        $check('and the per-organisation one is gone', $call('uniqueIndexOn', $scratch, ['sub_institute_id', $column]), null);
    } catch (Throwable $e) {
        echo '  ERROR: ', substr($e->getMessage(), 0, 300), PHP_EOL;
        $failed++;
    } finally {
        $c->statement("DROP TABLE IF EXISTS `$scratch`");
        echo "  scratch table dropped\n";
    }
}

echo 'leftover probe tables: ', json_encode($c->select("select TABLE_NAME from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME like 'zz\\_probe\\_ms\\_crm%'")), PHP_EOL;
foreach ($tables as $table => $column) {
    echo "real $table still: ", json_encode($c->select("select INDEX_NAME i, GROUP_CONCAT(COLUMN_NAME order by SEQ_IN_INDEX) cols from information_schema.STATISTICS where TABLE_SCHEMA = database() and TABLE_NAME = ? and NON_UNIQUE = 0 and INDEX_NAME <> 'PRIMARY' group by INDEX_NAME", [$table])), PHP_EOL;
}
echo $failed === 0 ? "ALL PASS\n" : "FAILED: $failed\n";
exit($failed === 0 ? 0 : 1);
