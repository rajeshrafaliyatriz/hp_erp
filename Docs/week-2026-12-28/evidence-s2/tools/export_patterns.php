<?php
/**
 * S2 / F: export every person's weekly pattern (Monday..Sunday working flags, ids only) from the dev database, READ ONLY, for payroll_diff.py.
 *   php Docs/week-2026-12-28/evidence-s2/tools/export_patterns.php <out.csv>
 * Uses plain PDO with a READ ONLY session and SELECT only; the password is read from .env inside this process and never printed. Refuses the live host.
 */
$root = dirname(__DIR__, 4);
$env = file_get_contents($root . '/.env');
preg_match_all('/^([A-Z0-9_]+)=(.*)$/m', $env, $m, PREG_SET_ORDER);
$c = [];
foreach ($m as $x) {
    $c[$x[1]] = trim($x[2], " \"\r\n'");
}
if (str_contains($c['DB_HOST'] ?? '', '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: never the live host\n");
    exit(2);
}
$pdo = new PDO('mysql:host=' . $c['DB_HOST'] . ';port=' . ($c['DB_PORT'] ?? 3306) . ';dbname=' . $c['DB_DATABASE'], $c['DB_USERNAME'], $c['DB_PASSWORD'], [PDO::ATTR_TIMEOUT => 20, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET SESSION TRANSACTION READ ONLY');
$out = fopen($argv[1], 'w');
fputcsv($out, ['user_id', 'tenant', 'department_id', 'pattern']);
$rows = $pdo->query('select id, sub_institute_id, department_id, monday, tuesday, wednesday, thursday, friday, saturday, sunday from tbluser order by id');
$n = 0;
foreach ($rows as $r) {
    $pattern = '';
    foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $d) {
        $pattern .= ((int) $r[$d] === 1) ? '1' : '0';
    }
    fputcsv($out, [$r['id'], $r['sub_institute_id'], $r['department_id'], $pattern]);
    $n++;
}
fclose($out);
echo "wrote $n rows to {$argv[1]}\n";
