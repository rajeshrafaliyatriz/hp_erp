<?php
/*
 * S2 / E: THE REHEARSAL on live's own server before the owner's migration (DB-RULES "Rehearsal": a scratch table named `zz_probe_<change>` with the same shape, the SAME statement on it,
 * SHOW CREATE TABLE, drop it, only then the real file). The owner's "go" for the migration was given on 31 Dec 2026.
 *
 *   python w4db.py live -- C:/xampp/php/php.exe <this file> live
 *
 * The ALTER is NOT retyped here: the migration file is loaded and its own private `addStatement()` is asked for the statement with all six columns; only the table name is swapped for the
 * scratch table. `CREATE TABLE ... LIKE` copies the real table's structure, engine and row format (Compact on live). No production table is touched. The scratch table is dropped in a `finally`.
 */
chdir('D:/dev/w1-scratch/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$label = $argv[1] ?? '';
$cfg = config('database.connections.mysql');
if ($label !== 'live' || ! str_contains((string) $cfg['host'], '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: this runs only against 128.199.17.97 (live)\n");
    exit(2);
}
$db = DB::connection('mysql');
$db->statement('SET SESSION lock_wait_timeout = 20');
echo "host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}; " . $db->selectOne('select version() as v')->v . '; ' . date('Y-m-d H:i:s') . " (this laptop's clock)\n";

$probe = 'zz_probe_access_doors';
$real = 'talent_offboarding_cases';
if (count($db->select("SHOW TABLES LIKE '" . $probe . "'")) > 0) {
    fwrite(STDERR, "REFUSED: $probe already exists (somebody else's probe?): nothing was run\n");
    exit(2);
}

$migration = require 'database/migrations/2027_02_09_090000_add_access_doors_to_talent_offboarding_cases.php';
$method = new ReflectionMethod($migration, 'addStatement');
$method->setAccessible(true);
$columns = ['access_closed_at', 'access_closed_by', 'login_closed_at', 'login_closed_by', 'access_restored_at', 'access_before'];
$statement = $method->invoke($migration, $columns);
if (! str_starts_with($statement, 'ALTER TABLE `' . $real . '` ')) {
    fwrite(STDERR, "REFUSED: the statement does not start as expected\n");
    exit(2);
}
$onProbe = 'ALTER TABLE `' . $probe . '` ' . substr($statement, strlen('ALTER TABLE `' . $real . '` '));
echo "statement on the scratch table:\n  $onProbe\n";

$ok = false;
try {
    $db->statement("CREATE TABLE `$probe` LIKE `$real`");
    echo "\n--- scratch table made (same structure as $real)\n";
    $db->statement($onProbe);
    echo "--- the ALTER ran on the scratch table\n";
    $row = (array) $db->selectOne("SHOW CREATE TABLE `$probe`");
    echo preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) ($row['Create Table'] ?? end($row))) . "\n";
    $have = array_map(fn ($c) => ((array) $c)['Field'], $db->select("SHOW COLUMNS FROM `$probe`"));
    $missing = array_diff($columns, $have);
    echo $missing === [] ? "--- all six columns are on the scratch table\n" : '--- MISSING: ' . implode(',', $missing) . "\n";
    $ok = $missing === [];
} catch (Throwable $e) {
    echo '--- FAILED: ' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 500) . "\n";
} finally {
    $db->statement("DROP TABLE IF EXISTS `$probe`");
    $gone = count($db->select("SHOW TABLES LIKE '" . $probe . "'")) === 0;
    echo '--- scratch table dropped: ' . ($gone ? 'yes' : 'NO (drop it by hand!)') . "\n";
}
echo $ok ? "REHEARSAL OK\n" : "REHEARSAL FAILED: do not run the real file\n";
exit($ok ? 0 : 1);
