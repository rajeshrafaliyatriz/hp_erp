<?php
/*
 * READ ONLY image of tables on the live database: SHOW CREATE TABLE (or "(no table)") and the row count of each. Used for the before / after images of a live apply.
 *   php live_images.php <table> [<table> ...]
 * Prints the host first. No row data, no credential. Run it in a shell WITHOUT the local-clone environment.
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$tables = array_slice($argv, 1);
if ($tables === []) {
    fwrite(STDERR, "usage: php live_images.php <table> [<table> ...]\n");
    exit(2);
}

$cfg = config('database.connections.live');
echo "connection live -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
$db = DB::connection('live');
echo 'server: ' . $db->selectOne('select version() as v')->v . "\n";
echo 'taken: ' . date('Y-m-d H:i:s') . " (server clock of this laptop)\n";

foreach ($tables as $table) {
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        fwrite(STDERR, "bad table name: $table\n");
        exit(2);
    }
    echo "\n=== $table\n";
    if (count($db->select("SHOW TABLES LIKE '" . $table . "'")) === 0) {
        echo "(no table)\n";
        continue;
    }
    $row = (array) $db->selectOne("SHOW CREATE TABLE `$table`");
    echo preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) ($row['Create Table'] ?? end($row))) . "\n";
    echo 'rows: ' . $db->selectOne("SELECT COUNT(*) AS n FROM `$table`")->n . "\n";
}
