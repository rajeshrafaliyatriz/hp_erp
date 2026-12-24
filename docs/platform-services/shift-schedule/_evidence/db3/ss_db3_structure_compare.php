<?php
/**
 * READ-ONLY. Compares the four objects of the shift/schedule merge between dev and db3: columns, types, nullability,
 * indexes, and the seeded rows of hrms_shift_days / category of hrms_shifts for the shifts that exist on BOTH hosts.
 * Credentials from hp_erp/.env at run time; never printed.
 */
if (PHP_SAPI !== 'cli') exit(2);
$env = [];
foreach (file(realpath(__DIR__ . '/../../../../../.env'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
    if ($l[0] === '#' || !str_contains($l, '=')) continue;
    [$k, $v] = explode('=', $l, 2);
    $env[trim($k)] = trim($v, " \t\"'");
}
function conn(array $env, string $p): PDO {
    $pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $env[$p.'HOST'], $env[$p.'PORT'], $env[$p.'DATABASE']), $env[$p.'USERNAME'], $env[$p.'PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    return $pdo;
}
$hosts = ['dev' => conn($env, 'DB_'), 'db3' => conn($env, 'DB3_')];

$shape = function (PDO $pdo): array {
    $out = [];
    foreach (['hrms_shift_days', 'hrms_shift_assignments', 'hrms_department_shift_defaults'] as $t) {
        $cols = $pdo->query("SELECT COLUMN_NAME c, COLUMN_TYPE t, IS_NULLABLE n, COLUMN_KEY k FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t' ORDER BY ORDINAL_POSITION")->fetchAll();
        $idx  = $pdo->query("SELECT INDEX_NAME i, NON_UNIQUE u, SEQ_IN_INDEX s, COLUMN_NAME c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t' ORDER BY INDEX_NAME, SEQ_IN_INDEX")->fetchAll();
        $out[$t] = ['columns' => $cols, 'indexes' => $idx];
    }
    $out['hrms_shifts.category'] = $pdo->query("SELECT COLUMN_TYPE t, IS_NULLABLE n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hrms_shifts' AND COLUMN_NAME = 'category'")->fetchAll();
    $fk = $pdo->query("SELECT COUNT(*) n FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL AND TABLE_NAME IN ('hrms_shift_days','hrms_shift_assignments','hrms_department_shift_defaults')")->fetch();
    $out['foreign_keys_on_new_tables'] = (int) $fk['n'];
    return $out;
};
$a = $shape($hosts['dev']);
$b = $shape($hosts['db3']);
echo 'structure of the 3 new tables + category column: ' . ($a === $b ? 'IDENTICAL on dev and db3' : 'DIFFERENT') . "\n";
if ($a !== $b) {
    foreach ($a as $k => $v) if ($v !== $b[$k]) echo " differs: $k\n  dev=" . json_encode($v) . "\n  db3=" . json_encode($b[$k]) . "\n";
}
echo 'foreign keys on the new tables: dev=' . $a['foreign_keys_on_new_tables'] . ' db3=' . $b['foreign_keys_on_new_tables'] . " (expected 0)\n";

$rows = function (PDO $pdo): array {
    $q = $pdo->query("SELECT s.id, s.name, s.category, d.weekday, d.is_working, d.start_time, d.end_time FROM hrms_shifts s LEFT JOIN hrms_shift_days d ON d.shift_id = s.id WHERE s.sub_institute_id = 6 AND s.id <= 8 ORDER BY s.id, FIELD(d.weekday,'monday','tuesday','wednesday','thursday','friday','saturday','sunday')");
    return $q->fetchAll();
};
$ra = $rows($hosts['dev']);
$rb = $rows($hosts['db3']);
echo 'the 8 tenant-6 shifts: category + 7 seeded days each: ' . ($ra === $rb ? 'IDENTICAL on dev and db3 (' . count($rb) . ' rows)' : 'DIFFERENT') . "\n";
if ($ra !== $rb) { echo json_encode(array_slice($ra, 0, 3)) . "\n" . json_encode(array_slice($rb, 0, 3)) . "\n"; }
$cnt = $hosts['db3']->query("SELECT (SELECT COUNT(*) FROM hrms_shift_assignments) a, (SELECT COUNT(*) FROM hrms_department_shift_defaults) d")->fetch();
echo 'db3 rows now: hrms_shift_assignments=' . $cnt['a'] . ' hrms_department_shift_defaults=' . $cnt['d'] . " (nothing is created by the migrations: people get a row only when HR changes them)\n";
exit($a === $b && $ra === $rb && $a['foreign_keys_on_new_tables'] === 0 ? 0 : 1);
