<?php
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require_once 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection('mysql');
$db->statement('SET SESSION TRANSACTION READ ONLY');
echo "school_setup rows with the sentinel ids: " . json_encode($db->table('school_setup')->whereIn('id', [99201, 99202])->get(['id', 'SchoolName'])->all()) . "\n";
try {
    foreach ($db->select("SELECT trx_id, trx_state, trx_started, trx_mysql_thread_id, SUBSTRING(trx_query,1,90) q, trx_rows_locked FROM information_schema.innodb_trx ORDER BY trx_started LIMIT 8") as $r) { echo json_encode($r) . "\n"; }
} catch (Throwable $e) { echo 'innodb_trx not readable: ' . substr($e->getMessage(), 0, 100) . "\n"; }
try {
    foreach ($db->select("SELECT id, user, host, time, state, SUBSTRING(info,1,70) info FROM information_schema.processlist WHERE command <> 'Sleep' OR time > 600 ORDER BY time DESC LIMIT 8") as $r) { echo json_encode($r) . "\n"; }
} catch (Throwable $e) { echo 'processlist not readable: ' . substr($e->getMessage(), 0, 100) . "\n"; }
