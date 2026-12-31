<?php
/*
 * S1 / C: the count each place gives AFTER the switch (the rule's SQL form inside the scope each place keeps), read-only on the dev database.
 *   python -I w4db.py dev -- php overdue_after.php <org> <today>
 */
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';

use App\Services\TaskManagement\TaskOverdue;

$h = getenv('DB_HOST');
if (strpos((string) $h, '202.47.117.220') === false) { fwrite(STDERR, "WRONG HOST\n"); exit(1); }
$org = (int) ($argv[1] ?? 6);
$today = $argv[2] ?? '2026-12-30';
$pdo = new PDO('mysql:host=' . $h . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$base = "FROM task t WHERE t.sub_institute_id = $org AND t.deleted_at IS NULL";
$rule = TaskOverdue::sql('t');
$count = static function (string $where) use ($pdo, $base, $today): int {
    $stmt = $pdo->prepare("SELECT COUNT(*) $base AND ($where)");
    $stmt->execute(substr_count($where, '?') === 1 ? [$today] : []);

    return (int) $stmt->fetchColumn();
};
$cur = $pdo->query("SELECT t.SYEAR FROM task t WHERE t.sub_institute_id = $org AND t.deleted_at IS NULL GROUP BY t.SYEAR ORDER BY COUNT(*) DESC LIMIT 1")->fetchColumn();

$rows = [
    ['A1', 'HR dashboard tile, Group overview: the rule, this academic year', "$rule AND t.SYEAR = '$cur'"],
    ['A3', "My dashboard overdue card: the rule and a status that is not blank, this year", "$rule AND TRIM(COALESCE(t.status,'')) <> '' AND t.SYEAR = '$cur'"],
    ['A3b', 'My dashboard "past due, no status": the rule and a blank status, this year', "$rule AND TRIM(COALESCE(t.status,'')) = '' AND t.SYEAR = '$cur'"],
    ['A5-A7,A9,A12,A13,A15,A16', 'Task reports, workload, filters, Gantt feed, detector, AI sources: the rule', $rule],
    ['A8', 'Task Dashboard "Blocked / Overdue" card: ON HOLD (blocked), or the rule', "UPPER(TRIM(COALESCE(t.status,''))) IN ('ON HOLD','ON-HOLD') OR $rule"],
    ['A10', 'Milestones: the rule', $rule],
    ['A11', 'Workstream rollup (tasks of a workstream): the rule', $rule],
    ['A14', 'Nightly readiness gate: the rule', $rule],
    ['F1-F3', 'Calendar border, "Overdue Nd" chip, Gantt after a drag: the rule', $rule],
];
echo "organisation $org, today $today, SYEAR in use: $cur\n";
foreach ($rows as [$id, $place, $where]) {
    printf("%-26s %5d   %s\n", $id, $count($where), $place);
}
$on = (int) $pdo->query("SELECT COUNT(*) $base AND UPPER(TRIM(COALESCE(t.status,''))) IN ('ON HOLD','ON-HOLD')")->fetchColumn();
echo "tasks ON HOLD: $on\n";
