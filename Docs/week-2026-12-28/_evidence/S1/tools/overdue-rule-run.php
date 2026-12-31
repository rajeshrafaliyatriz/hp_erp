<?php
/*
 * S1 / C5: run the REAL rule class (TaskOverdue::ofRow, the PHP form) and its SQL form over every alive task of one organisation on the dev database, read-only.
 *   python -I w4db.py dev -- php overdue_rule_run.php <org> <today>
 */
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';

use App\Services\TaskManagement\TaskOverdue;

$h = getenv('DB_HOST');
if (strpos((string) $h, '202.47.117.220') === false) { fwrite(STDERR, "WRONG HOST\n"); exit(1); }
$org = (int) ($argv[1] ?? 6);
$today = $argv[2] ?? '2026-12-30';
$pdo = new PDO('mysql:host=' . $h . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$rows = $pdo->query("SELECT id, status, task_date, deleted_at FROM task WHERE sub_institute_id = $org AND deleted_at IS NULL ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$phpIds = [];
foreach ($rows as $row) {
    if (TaskOverdue::ofRow($row, $today)) {
        $phpIds[] = (int) $row['id'];
    }
}

$stmt = $pdo->prepare("SELECT id FROM task t WHERE t.sub_institute_id = $org AND t.deleted_at IS NULL AND " . TaskOverdue::sql('t') . ' ORDER BY id');
$stmt->execute([$today]);
$sqlIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

echo 'alive tasks: ' . count($rows) . "\n";
echo 'PHP form overdue: ' . count($phpIds) . ' | SQL form overdue: ' . count($sqlIds) . ' | the two lists identical: ' . ($phpIds === $sqlIds ? 'YES' : 'NO') . "\n";
echo 'sha256 of the sorted id list: ' . hash('sha256', implode(',', $phpIds)) . "\n";
echo 'ids: ' . implode(',', $phpIds) . "\n";
$by = [];
foreach ($rows as $row) {
    if (in_array((int) $row['id'], $phpIds, true)) {
        $k = $row['status'] === null ? '(NULL)' : "'" . $row['status'] . "'";
        $by[$k] = ($by[$k] ?? 0) + 1;
    }
}
arsort($by);
echo 'overdue by stored status: ' . json_encode($by) . "\n";
