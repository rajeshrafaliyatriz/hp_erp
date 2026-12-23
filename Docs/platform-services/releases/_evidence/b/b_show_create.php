<?php
// Track B evidence (default connection only = dev, read-only): SHOW CREATE TABLE of the three release tables, their engine, collation and row format, and the migrations row.
// Usage: php b_show_create.php > b_show_create_dev.txt
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

echo 'connection: ', DB::getDefaultConnection(), ' (driver ', DB::getDriverName(), ')', "\n";
echo 'server: ', DB::selectOne('select version() v')->v, "\n\n";

foreach (['g2g_releases', 'g2g_release_items', 'g2g_release_docs'] as $table) {
    echo "=== SHOW CREATE TABLE {$table} ===\n";
    $row = (array) DB::selectOne("SHOW CREATE TABLE `{$table}`");
    echo $row['Create Table'] ?? json_encode($row), "\n\n";
}

echo "=== information_schema.TABLES ===\n";
foreach (DB::select("SELECT TABLE_NAME, ENGINE, ROW_FORMAT, TABLE_COLLATION, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('g2g_releases','g2g_release_items','g2g_release_docs') ORDER BY TABLE_NAME") as $r) {
    echo json_encode($r), "\n";
}

echo "\n=== information_schema.STATISTICS (the keys, with the columns they cover) ===\n";
foreach (DB::select("SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('g2g_releases','g2g_release_items','g2g_release_docs') ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX") as $r) {
    echo json_encode($r), "\n";
}

echo "\n=== any TIMESTAMP, JSON or foreign-key column? (expect none) ===\n";
foreach (DB::select("SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('g2g_releases','g2g_release_items','g2g_release_docs') AND DATA_TYPE IN ('timestamp','json')") as $r) {
    echo json_encode($r), "\n";
}
echo 'foreign keys: ', DB::selectOne("SELECT COUNT(*) c FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN ('g2g_releases','g2g_release_items','g2g_release_docs') AND CONSTRAINT_TYPE = 'FOREIGN KEY'")->c, "\n";
echo 'sub_institute_id columns: ', DB::selectOne("SELECT COUNT(*) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('g2g_releases','g2g_release_items','g2g_release_docs') AND COLUMN_NAME = 'sub_institute_id'")->c, " (the recorded exception to DB-RULES rule 4)\n";

echo "\n=== migrations row ===\n";
foreach (DB::table('migrations')->where('migration', 'like', '%create_release_tables%')->get() as $m) {
    echo json_encode($m), "\n";
}
