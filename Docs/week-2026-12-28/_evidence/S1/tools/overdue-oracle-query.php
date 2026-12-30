<?php
// Independent check, read-only. Organisation 6, day 2026-12-30, from the plain-words rule only.
// Only SELECT statements are issued.

$h = getenv("DB_HOST");
if (strpos((string)$h, "202.47.117.220") === false) { echo "WRONG HOST\n"; exit(1); }
$pdo = new PDO(
    "mysql:host=" . $h . ";port=" . getenv("DB_PORT") . ";dbname=" . getenv("DB_DATABASE"),
    getenv("DB_USERNAME"),
    getenv("DB_PASSWORD"),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
echo "host ok\n";

function one(PDO $pdo, string $sql) { return $pdo->query($sql)->fetch(PDO::FETCH_NUM)[0]; }

$today = "2026-12-30";

// Normalised status: NULL -> '', trim outer spaces, upper-case. NULL, '' and ' ' all become '' (open).
$norm  = "UPPER(TRIM(COALESCE(status, '')))";
$alive = "sub_institute_id = 6 AND deleted_at IS NULL";
$late  = "task_date IS NOT NULL AND task_date < '$today'";
$notFin = "$norm NOT IN ('COMPLETED','COMPLETE','DONE','CLOSED')";
$notPau = "$norm NOT IN ('ON HOLD','ON-HOLD')";

$condFull = "$alive AND $late AND $notFin AND $notPau";

echo "== (a) SQL condition ==\n$condFull\n\n";

// (b)
$aliveN = (int) one($pdo, "SELECT COUNT(*) FROM task WHERE $alive");
$overN  = (int) one($pdo, "SELECT COUNT(*) FROM task WHERE $condFull");
echo "== (b) ==\nalive tasks of org 6: $aliveN\noverdue under the rule: $overN\n\n";

// (c) breakdown by the status as stored (grouped by raw bytes so case differences stay visible)
echo "== (c) overdue by status as stored ==\n";
$rows = $pdo->query("SELECT HEX(status) hx, MIN(status) s, COUNT(*) c FROM task WHERE $condFull GROUP BY HEX(status) ORDER BY c DESC, hx")->fetchAll(PDO::FETCH_ASSOC);
$sumC = 0;
foreach ($rows as $r) {
    $label = $r['hx'] === null ? "NULL" : ($r['hx'] === '' ? "'' (empty string)" : "'" . $r['s'] . "'");
    echo "  $label x {$r['c']}\n";
    $sumC += (int) $r['c'];
}
echo "  (sum of groups: $sumC)\n";
$nullC   = (int) one($pdo, "SELECT COUNT(*) FROM task WHERE $condFull AND status IS NULL");
$emptyC  = (int) one($pdo, "SELECT COUNT(*) FROM task WHERE $condFull AND status IS NOT NULL AND LENGTH(status) = 0");
$spaceC  = (int) one($pdo, "SELECT COUNT(*) FROM task WHERE $condFull AND status IS NOT NULL AND LENGTH(status) > 0 AND TRIM(status) = ''");
echo "  NULL status: $nullC | empty-string status: $emptyC | spaces-only status: $spaceC\n\n";

// (d)
$ids = array_map('intval', $pdo->query("SELECT id FROM task WHERE $condFull ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
sort($ids, SORT_NUMERIC);
$idStr = implode(",", $ids);
echo "== (d) ==\ncount of ids: " . count($ids) . "\n";
echo "ids:\n$idStr\n";
echo "sha256: " . hash("sha256", $idStr) . "\n\n";

// (e)
$noPaused    = (int) one($pdo, "SELECT COUNT(*) FROM task WHERE $alive AND $late AND $notFin");
$noBlankOpen = (int) one($pdo, "SELECT COUNT(*) FROM task WHERE $condFull AND $norm <> ''");
$noFinished  = (int) one($pdo, "SELECT COUNT(*) FROM task WHERE $alive AND $late AND $notPau");
$noDate      = (int) one($pdo, "SELECT COUNT(*) FROM task WHERE $alive AND $late AND $notFin AND $notPau");
$dueTodayOpen = (int) one($pdo, "SELECT COUNT(*) FROM task WHERE $alive AND task_date = '$today' AND $notFin AND $notPau");
$dueTodayOrBeforeOpen = (int) one($pdo, "SELECT COUNT(*) FROM task WHERE $alive AND task_date IS NOT NULL AND task_date <= '$today' AND $notFin AND $notPau");
echo "== (e) rule effects ==\n";
echo "overdue with all rules:                                   $overN\n";
echo "overdue if the paused rule (4) were NOT applied:          $noPaused  (difference " . ($noPaused - $overN) . ")\n";
echo "overdue if blank/NULL were NOT open (treated as not late): $noBlankOpen  (difference " . ($overN - $noBlankOpen) . ")\n";
echo "overdue if the finished rule (3) were NOT applied:        $noFinished\n";
echo "open tasks due exactly today ($today), excluded by rule 1: $dueTodayOpen  (would make it " . $dueTodayOrBeforeOpen . " if 'due today' counted)\n\n";

// Context counts
$sum = $pdo->query("SELECT
  COUNT(*) alive,
  SUM(task_date IS NULL) no_due,
  SUM(task_date < '$today') due_before,
  SUM(task_date = '$today') due_today,
  SUM(task_date > '$today') due_after,
  SUM(task_date < '$today' AND $norm IN ('COMPLETED','COMPLETE','DONE','CLOSED')) late_finished,
  SUM(task_date < '$today' AND $norm IN ('ON HOLD','ON-HOLD')) late_paused,
  SUM(task_date < '$today' AND $norm NOT IN ('COMPLETED','COMPLETE','DONE','CLOSED','ON HOLD','ON-HOLD')) late_open
FROM task WHERE $alive")->fetch(PDO::FETCH_ASSOC);
echo "== context ==\n" . json_encode($sum) . "\n\n";

// Independent recomputation in PHP (no status logic in SQL)
$all = $pdo->query("SELECT id, task_date, status FROM task WHERE sub_institute_id = 6 AND deleted_at IS NULL")->fetchAll(PDO::FETCH_ASSOC);
$fin = ['COMPLETED','COMPLETE','DONE','CLOSED'];
$pau = ['ON HOLD','ON-HOLD'];
$variants = [
    'trim-spaces-only' => fn($s) => strtoupper(trim($s, " ")),
    'trim-all-ascii-ws' => fn($s) => strtoupper(trim($s)),
    'trim-unicode-ws'   => fn($s) => strtoupper(preg_replace('/^[\s\x{00A0}\x{FEFF}]+|[\s\x{00A0}\x{FEFF}]+$/u', '', $s)),
];
echo "== PHP-side recomputation ==\n";
foreach ($variants as $name => $fn) {
    $phpIds = [];
    foreach ($all as $r) {
        if ($r['task_date'] === null) continue;
        if (strcmp($r['task_date'], $today) >= 0) continue; // strictly before today
        $w = $fn((string) ($r['status'] ?? ''));
        if (in_array($w, $fin, true) || in_array($w, $pau, true)) continue;
        $phpIds[] = (int) $r['id'];
    }
    sort($phpIds, SORT_NUMERIC);
    $same = ($phpIds === $ids);
    echo "$name: count " . count($phpIds) . ", same as SQL list: " . ($same ? "YES" : "NO") . ", sha256 " . hash("sha256", implode(",", $phpIds)) . "\n";
}
echo "alive rows fetched: " . count($all) . "\n";
