<?php
/*
 * READ ONLY. The columns of one table on one database host.
 *   php columns_state.php <mysql|live> <table> [column ...]       (mysql = dev 202.47.117.220, live = 128.199.17.97)
 * With column names it answers PRESENT / ABSENT for each; without, it lists every column. Only SHOW. Prints no row data and never a password.
 * Run it in a shell WITHOUT the local-clone environment (read the printed host line).
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$name = $argv[1] ?? '';
$table = $argv[2] ?? '';
if (!in_array($name, ['mysql', 'live'], true) || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
    fwrite(STDERR, "usage: php columns_state.php <mysql|live> <table> [column ...]\n");
    exit(2);
}

$cfg = config("database.connections.$name");
echo "connection $name -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
$db = DB::connection($name);
echo 'server: ' . $db->selectOne('select version() as v')->v . "\n";

$columns = $db->select("SHOW COLUMNS FROM `$table`");
$have = [];
foreach ($columns as $column) {
    $have[$column->Field] = $column;
}

$wanted = array_slice($argv, 3);
if ($wanted === []) {
    foreach ($columns as $column) {
        echo '  ' . $column->Field . ' | ' . $column->Type . ' | null=' . $column->Null . "\n";
    }
} else {
    foreach ($wanted as $field) {
        echo isset($have[$field]) ? "  $table.$field: PRESENT (" . $have[$field]->Type . ")\n" : "  $table.$field: ABSENT\n";
    }
}
