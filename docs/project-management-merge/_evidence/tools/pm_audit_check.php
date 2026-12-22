<?php
/** READ-ONLY: who deleted project 14? Looks for the audit rows of type task.project_deleted and for any audit row naming the project route. SELECT only, read-only session. */
$root = 'C:/Users/MILAN/Downloads/hp_erp';
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? 'live';
$db = DB::connection($conn);
$db->statement('SET SESSION TRANSACTION READ ONLY');
$out = ['connection' => $conn];
$tables = array_map(fn ($r) => $r->t, $db->select("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '%audit%'"));
$out['audit_tables'] = $tables;
foreach ($tables as $t) {
    $cols = array_map(fn ($r) => $r->Field, $db->select("SHOW COLUMNS FROM `$t`"));
    $out['cols'][$t] = $cols;
    if (in_array('type', $cols, true) || in_array('event_type', $cols, true)) {
        $tc = in_array('type', $cols, true) ? 'type' : 'event_type';
        $order = in_array('id', $cols, true) ? 'id' : $cols[0];
        $rows = $db->table($t)->where($tc, 'like', '%project_deleted%')->orderByDesc($order)->limit(5)->get();
        $out['project_deleted_rows'][$t] = $rows->map(fn ($r) => array_intersect_key((array) $r, array_flip(array_slice($cols, 0, 14))))->all();
    }
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
