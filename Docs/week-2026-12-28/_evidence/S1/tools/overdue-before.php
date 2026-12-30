<?php
/*
 * S1 / C1: how many tasks of ONE organisation each existing "overdue" definition calls overdue, read-only on the dev database.
 * Each line is the CONDITION a place of the code uses (file:line in the comment), written as SQL and counted for the organisation; nothing is written.
 *   php overdue_baseline.php <org> <today YYYY-MM-DD>     (run through w4db.py dev -- so the credentials reach only this process)
 */
$h = getenv('DB_HOST');
if (strpos((string) $h, '202.47.117.220') === false) { fwrite(STDERR, "WRONG HOST\n"); exit(1); }
$org = (int) ($argv[1] ?? 6);
$today = $argv[2] ?? date('Y-m-d');
$pdo = new PDO('mysql:host=' . $h . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$base = "FROM task t WHERE t.sub_institute_id = $org AND t.deleted_at IS NULL";
$count = static function (string $where) use ($pdo, $base): int {
    return (int) $pdo->query("SELECT COUNT(*) $base AND ($where)")->fetchColumn();
};
$q = $pdo->quote($today);
$open = "UPPER(COALESCE(t.status,'PENDING')) <> 'COMPLETED'";
$past = "t.task_date < $q";
$years = $pdo->query("SELECT t.SYEAR y, COUNT(*) n $base GROUP BY t.SYEAR ORDER BY n DESC")->fetchAll(PDO::FETCH_ASSOC);
$cur = $years[0]['y'] ?? '2026';

$rows = [];
$add = static function (string $id, string $place, string $where) use (&$rows, $count): void { $rows[] = [$id, $place, $count($where)]; };

$add('A1', 'HR dashboard tile, Group overview (WorkforceMetricsService:247-254): past due and open, this academic year', "$past AND $open AND t.SYEAR = '$cur'");
$add('A1b', 'the same, every year', "$past AND $open");
$add('A3', "My dashboard overdue card (MeDashboardService:145-148): past due and status in the open list (PENDING, IN-PROGRESS, IN PROGRESS, ON HOLD), this year", "$past AND UPPER(t.status) IN ('PENDING','IN-PROGRESS','IN PROGRESS','ON HOLD') AND t.SYEAR = '$cur'");
$add('A3b', 'My dashboard "past due, no status" (MeDashboardService:150-153): past due and a blank status', "$past AND (t.status IS NULL OR t.status = '')");
$add('A5-A7,A9,A12,A13,A15,A16', 'Task reports, workload, filters, Gantt, detector, AI sources: past due and not COMPLETED (blank counts, ON HOLD counts)', "$past AND $open");
$add('A8', 'Task Dashboard "Blocked / Overdue" card (WorkspaceController:1283): ON HOLD, or past due and open', "UPPER(COALESCE(t.status,'')) = 'ON HOLD' OR ($past AND $open)");
$add('A10', 'Milestones "at risk" (DependencyController:253): past due and status <> COMPLETED', "$past AND UPPER(COALESCE(t.status,'')) <> 'COMPLETED'");
$add('A14', 'Nightly readiness gate (ReadinessGateRecomputer:88-107): past due and status not in COMPLETED, COMPLETE, DONE, CLOSED (a NULL status is never counted)', "$past AND UPPER(TRIM(t.status)) NOT IN ('COMPLETED','COMPLETE','DONE','CLOSED')");
$add('F1', 'Calendar border (calendar-event-mapping.ts:99-106): not COMPLETED, not ON HOLD, the later of due date and planned start before today', "UPPER(COALESCE(t.status,'PENDING')) NOT IN ('COMPLETED','ON HOLD') AND GREATEST(t.task_date, COALESCE(t.planned_start_date, t.task_date)) < $q");
$add('F2', '"Overdue Nd" chip (date-utils.ts:38-61): not COMPLETED, due date before today (ON HOLD is not exempt)', "$past AND UPPER(COALESCE(t.status,'')) <> 'COMPLETED'");
$add('RULE', 'THE RULE (S1): past due in the organisation\'s own day, not COMPLETED / DONE, not ON HOLD, blank = open', "$past AND UPPER(TRIM(COALESCE(t.status,''))) NOT IN ('COMPLETED','DONE','ON HOLD')");

echo "organisation $org, today $today (the server's day), SYEAR in use: " . json_encode($years) . "\n";
echo "total live tasks: " . $pdo->query("SELECT COUNT(*) $base")->fetchColumn() . "\n";
foreach ($rows as [$id, $place, $n]) {
    printf("%-26s %5d   %s\n", $id, $n, $place);
}
