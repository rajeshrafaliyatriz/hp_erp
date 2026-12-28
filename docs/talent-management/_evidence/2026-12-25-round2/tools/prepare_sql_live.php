<?php
// Parse-only check of explicit statements on the live server (PREPARE + DEALLOCATE: nothing is executed). usage: php prepare_sql_live.php "<sql>" ["<sql>" ...]
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$pdo = Illuminate\Support\Facades\DB::connection('live')->getPdo();
echo 'live ' . $pdo->query('select version()')->fetchColumn() . "\n";
foreach (array_slice($argv, 1) as $sql) {
    try {
        $pdo->exec('PREPARE s FROM ' . $pdo->quote($sql));
        $pdo->exec('DEALLOCATE PREPARE s');
        echo "ACCEPTED: $sql\n";
    } catch (Throwable $e) {
        echo "REFUSED:  $sql\n   " . substr(preg_replace('~\s+~', ' ', $e->getMessage()), 0, 200) . "\n";
    }
}
