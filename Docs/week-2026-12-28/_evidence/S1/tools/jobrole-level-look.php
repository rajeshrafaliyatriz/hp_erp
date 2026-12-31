<?php
/*
 * Read-only: does a job role already carry a LEVEL of its own? `s_user_jobrole.job_level`, `sequence_order`, `progression_type`, `has_vertical_progression`, for organisations 6 and 2 (names are business labels; no person is named).
 */
$label = $argv[1] ?? '';
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
$h = (string) getenv('DB_HOST');
if (! isset($expect[$label]) || strpos($h, $expect[$label]) === false) { fwrite(STDERR, "WRONG HOST\n"); exit(1); }
$pdo = new PDO('mysql:host=' . $h . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET SESSION TRANSACTION READ ONLY');
echo "host: $label\n";
foreach ([6, 2] as $org) {
    echo "=== organisation $org ===\n";
    $total = (int) $pdo->query("SELECT COUNT(*) FROM s_user_jobrole WHERE sub_institute_id = $org AND deleted_at IS NULL")->fetchColumn();
    echo "job roles: $total\n";
    foreach (['job_level', 'progression_type', 'has_vertical_progression', 'jobrole_category'] as $col) {
        $rows = $pdo->query("SELECT COALESCE(NULLIF(TRIM($col), ''), '(empty)') v, COUNT(*) n FROM s_user_jobrole WHERE sub_institute_id = $org AND deleted_at IS NULL GROUP BY v ORDER BY n DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
        echo "$col: " . json_encode(array_column($rows, 'n', 'v'), JSON_UNESCAPED_UNICODE) . "\n";
    }
    $seq = $pdo->query("SELECT MIN(sequence_order) a, MAX(sequence_order) b, SUM(sequence_order IS NOT NULL AND sequence_order > 0) filled FROM s_user_jobrole WHERE sub_institute_id = $org AND deleted_at IS NULL")->fetch(PDO::FETCH_ASSOC);
    echo 'sequence_order: ' . json_encode($seq) . "\n";
    echo "a few roles with their level:\n";
    foreach ($pdo->query("SELECT jobrole, job_level, sequence_order, progression_type FROM s_user_jobrole WHERE sub_institute_id = $org AND deleted_at IS NULL ORDER BY id LIMIT 14")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        echo '  ' . $r['jobrole'] . ' | level=' . var_export($r['job_level'], true) . ' | seq=' . var_export($r['sequence_order'], true) . ' | ' . var_export($r['progression_type'], true) . "\n";
    }
}
echo "done (nothing was written)\n";
