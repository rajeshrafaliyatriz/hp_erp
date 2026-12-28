<?php
/*
 * READ-ONLY image of tables on one shared host: SHOW CREATE TABLE (or "(no table)") and the row count of each (Talent interviewer programme, 28 Dec 2026).
 *   python w4db.py <dev|live> -- php w4_images.php <dev|live> <table> [<table> ...]
 * Proves the host first (the address must match the label). No row data, no credential.
 */
chdir('D:/dev/w1-scratch/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$label = $argv[1] ?? '';
$tables = array_slice($argv, 2);
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
if (! isset($expect[$label]) || $tables === []) {
    fwrite(STDERR, "usage: php w4_images.php <dev|live> <table> [<table> ...]\n");
    exit(2);
}
$cfg = config('database.connections.' . config('database.default'));
if (! str_contains((string) $cfg['host'], $expect[$label])) {
    fwrite(STDERR, "REFUSED: the host is not {$expect[$label]}\n");
    exit(2);
}
echo "label {$label} -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
echo 'server: ' . DB::selectOne('select version() as v')->v . "\n";
echo 'taken: ' . date('Y-m-d H:i:s') . " (this laptop's clock)\n";

foreach ($tables as $table) {
    if (! preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        fwrite(STDERR, "bad table name: $table\n");
        exit(2);
    }
    echo "\n=== $table\n";
    if (count(DB::select("SHOW TABLES LIKE '" . $table . "'")) === 0) {
        echo "(no table)\n";
        continue;
    }
    $row = (array) DB::selectOne("SHOW CREATE TABLE `$table`");
    echo preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) ($row['Create Table'] ?? end($row))) . "\n";
    echo 'rows: ' . DB::selectOne("SELECT COUNT(*) AS n FROM `$table`")->n . "\n";
}
