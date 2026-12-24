<?php
/**
 * db3 REHEARSAL of migration 2027_01_28_100000_add_resolution_hours_to_crm_sla_policies (the owner's word of 24 Dec 2026: "run on the dev and db3 both", for this ONE file; DB-RULES "Rehearsal": scratch table first).
 *
 * Touches ONLY one scratch table, `zz_probe_ms_crm_sla_policies` (made `CREATE TABLE ... LIKE crm_sla_policies`: the same columns, the same indexes, the same row format; one probe row; no foreign keys), made and dropped
 * here. The real table is only READ (SHOW COLUMNS, a row count) and is never altered or written. It refuses unless the `live` connection is 128.199.17.97.
 *
 * It runs the migration's OWN code: the file is read, the table name `crm_sla_policies` is replaced by the scratch table's name in a copy kept in the system temp folder, and that copy's up() and down() run on db3
 * (the `live` connection made the default one, as `migrate --database=live` does). So what is rehearsed is the real statements on MariaDB 10.1.48, only on another table:
 *   up() adds `resolution_hours DECIMAL(8,2) NULL DEFAULT NULL` right after `response_hours`; the probe row keeps NULL; up() again changes nothing; a value can be saved and read back;
 *   down() drops only that column and keeps the row; up() once more adds it again; the scratch table is dropped.
 *
 *   php Docs/platform-services/master-setup/_evidence/db3_rehearsal_resolution_hours.php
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

$real = 'crm_sla_policies';
$scratch = 'zz_probe_ms_crm_sla_policies';
$file = __DIR__ . '/../../../../database/migrations/2027_01_28_100000_add_resolution_hours_to_crm_sla_policies.php';
$failed = 0;
$check = function (string $name, $got, $want) use (&$failed): void {
    $ok = $got === $want;
    echo '  ', $ok ? 'PASS ' : 'FAIL ', $name, $ok ? '' : '  got ' . json_encode($got) . '  want ' . json_encode($want), PHP_EOL;
    if (! $ok) {
        $failed++;
    }
};
$columns = fn () => array_map(fn ($r) => $r->n, $c->select('select COLUMN_NAME n from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? order by ORDINAL_POSITION', [$scratch]));

$realRowsBefore = $c->table($real)->count();
$realHasBefore = ! empty($c->select("SHOW COLUMNS FROM `$real` LIKE 'resolution_hours'"));
echo "the real $real before: rows $realRowsBefore, has resolution_hours: ", json_encode($realHasBefore), PHP_EOL;

$source = file_get_contents($file);
$copy = str_replace($real, $scratch, $source);
$check('the copy names the scratch table and never the real one', [str_contains($copy, $scratch), str_contains(str_replace($scratch, '', $copy), $real)], [true, false]);
$path = tempnam(sys_get_temp_dir(), 'msmig');
file_put_contents($path, $copy);

try {
    $c->statement("DROP TABLE IF EXISTS `$scratch`");   // only ever this script's own zz_probe name
    $c->statement("CREATE TABLE `$scratch` LIKE `$real`");
    $meta = $c->selectOne('select ENGINE e, ROW_FORMAT r, TABLE_COLLATION co from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME = ?', [$scratch]);
    echo '  scratch table made like the real one: engine ', $meta->e, ', row format ', $meta->r, ', collation ', $meta->co, PHP_EOL;
    $c->table($scratch)->insert(['priority' => 'High', 'response_hours' => 8, 'sub_institute_id' => 999991]);
    $check('one probe row, no finish hours column yet', [$c->table($scratch)->count(), in_array('resolution_hours', $columns(), true)], [1, false]);

    $migration = require $path;
    $t0 = microtime(true);
    $migration->up();
    $ms = (int) round((microtime(true) - $t0) * 1000);
    echo "  up() ran in $ms ms\n";
    $cols = $columns();
    $check('the column is there, right after response_hours', array_slice($cols, array_search('response_hours', $cols), 2), ['response_hours', 'resolution_hours']);
    $col = $c->selectOne('select COLUMN_TYPE ct, IS_NULLABLE nl, COLUMN_DEFAULT d from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = ?', [$scratch, 'resolution_hours']);
    $check('type decimal(8,2), nullable, default NULL', [$col->ct, $col->nl, $col->d], ['decimal(8,2)', 'YES', null]);
    $check('the probe row kept NULL (nothing changes for a priority that saves no finish hours)', $c->table($scratch)->value('resolution_hours'), null);
    $check('the other columns of the row are untouched', [$c->table($scratch)->value('priority'), (float) $c->table($scratch)->value('response_hours')], ['High', 8.0]);

    $migration->up();
    $check('up() a second time changes nothing (the column is found by its literal SHOW COLUMNS)', count($columns()), count($cols));

    $c->table($scratch)->update(['resolution_hours' => 48]);
    $check('48 is saved and read back as 48.00', $c->table($scratch)->value('resolution_hours'), '48.00');
    $c->table($scratch)->update(['resolution_hours' => 0.25]);
    $check('0.25 (the smallest the screen accepts) is kept', $c->table($scratch)->value('resolution_hours'), '0.25');
    $c->table($scratch)->update(['resolution_hours' => 8760]);
    $check('8760 (the largest the screen accepts) is kept', $c->table($scratch)->value('resolution_hours'), '8760.00');
    $c->table($scratch)->update(['resolution_hours' => null]);
    $check('null is kept (the way "no finish time" is saved)', $c->table($scratch)->value('resolution_hours'), null);

    $migration->down();
    $check('down() drops only that column and keeps the row', [in_array('resolution_hours', $columns(), true), $c->table($scratch)->count(), $c->table($scratch)->value('priority')], [false, 1, 'High']);
    $migration->up();
    $check('up() after down() adds it again, in the same place', array_slice($columns(), array_search('response_hours', $columns()), 2), ['response_hours', 'resolution_hours']);
    echo '  the scratch table now: ', str_replace("\n", ' ', $c->selectOne("SHOW CREATE TABLE `$scratch`")->{'Create Table'}), PHP_EOL;
} catch (Throwable $e) {
    echo '  ERROR: ', substr($e->getMessage(), 0, 300), PHP_EOL;
    $failed++;
} finally {
    @unlink($path);
    $c->statement("DROP TABLE IF EXISTS `$scratch`");
    echo "  scratch table dropped\n";
}

echo 'leftover probe tables: ', json_encode($c->select("select TABLE_NAME from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME like 'zz\\_probe\\_ms\\_%'")), PHP_EOL;
$check("the real $real is untouched: same rows, still no resolution_hours", [$c->table($real)->count(), ! empty($c->select("SHOW COLUMNS FROM `$real` LIKE 'resolution_hours'"))], [$realRowsBefore, $realHasBefore]);
echo $failed === 0 ? "REHEARSAL OK\n" : "REHEARSAL FAILED ($failed)\n";
exit($failed === 0 ? 0 : 1);
