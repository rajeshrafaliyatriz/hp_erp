<?php
/*
 * Does the live MariaDB 10.1 ACCEPT the raw DDL of a migration? (25 Dec 2026, Talent round 2)
 *   php ddl_prepare_check.php <migration-file> [<migration-file> ...]
 *
 * Step 1 captures the statements the migration WOULD run: DB::pretend() on the default connection logs every statement and sends nothing to any server (the probes answer "nothing
 *   there", so up() takes its create path).
 * Step 2 asks the live server ("live" connection) to PREPARE each captured CREATE / ALTER: the server parses it and says yes or gives a syntax error (1064), and nothing is executed:
 *   no table is created, no column is added (DEALLOCATE PREPARE follows at once). It prints the statements, the server version and the verdict. No row, no credential.
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$files = array_slice($argv, 1);
if (!$files) {
    fwrite(STDERR, "usage: php ddl_prepare_check.php <migration-file> [...]\n");
    exit(2);
}

$cfg = config('database.connections.live');
$live = DB::connection('live');
echo "live host {$cfg['host']}:{$cfg['port']}, server " . $live->selectOne('select version() as v')->v . "\n";

foreach ($files as $file) {
    echo "\n=== " . basename($file) . "\n";
    $migration = require $file;
    $captured = DB::connection()->pretend(function () use ($migration) {
        $migration->up();
    });
    $ddl = array_values(array_filter($captured, fn ($q) => preg_match('~^\s*(create|alter)\s+table~i', $q['query'])));
    echo count($ddl) . " DDL statement(s) captured (" . count($captured) . " statements in all, nothing sent)\n";
    foreach ($ddl as $i => $q) {
        $sql = $q['query'];
        echo "\n-- statement " . ($i + 1) . " (" . strlen($sql) . " chars)\n" . preg_replace('~\s+~', ' ', $sql) . "\n";
        $pdo = $live->getPdo();
        try {
            $pdo->exec('PREPARE ddl_check FROM ' . $pdo->quote($sql));
            $pdo->exec('DEALLOCATE PREPARE ddl_check');
            echo "   -> ACCEPTED by the server (parsed, not executed)\n";
        } catch (Throwable $e) {
            echo '   -> REFUSED: ' . preg_replace('~\s+~', ' ', substr($e->getMessage(), 0, 220)) . "\n";
        }
    }
}
echo "\n(done: nothing was created or changed)\n";
