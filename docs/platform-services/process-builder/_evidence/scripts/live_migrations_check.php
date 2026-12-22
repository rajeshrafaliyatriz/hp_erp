<?php
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require_once 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$live = DB::connection('live');
$live->statement('SET SESSION TRANSACTION READ ONLY');
echo "live version: ", $live->selectOne('SELECT VERSION() v')->v, "\n";
foreach ($live->select("SELECT migration, batch FROM migrations WHERE migration LIKE '2027_%' OR migration LIKE '2026_12_1%' ORDER BY migration") as $r) { echo $r->batch, "  ", $r->migration, "\n"; }
echo "--- mine present on live? ";
$mine = $live->select("SELECT migration FROM migrations WHERE migration LIKE '2027_01_16_1000%'");
echo count($mine), " rows\n";
echo "latest batch: ", $live->selectOne('SELECT MAX(batch) b FROM migrations')->b, "\n";
foreach (['department_processes' => 'scope_type', 'department_process_runs' => 'scope_type'] as $t => $c) {
  echo "$t.$c present: ", $live->selectOne("SELECT COUNT(*) n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t' AND COLUMN_NAME = '$c'")->n, "\n";
}
echo "process_groups table present: ", $live->selectOne("SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'process_groups'")->n, "\n";
