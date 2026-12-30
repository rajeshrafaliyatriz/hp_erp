<?php
/*
 * S1 / D: the COLUMNS of org_designation on the live host (names, types, null, default; never a row), so the insert the grade makes can be compared with the real table before this goes live.
 *   python -I w4db.py live -- php live_columns.php
 * Read-only: one SHOW COLUMNS, one SHOW INDEX and one COUNT.
 */
$h = getenv('DB_HOST');
if (strpos((string) $h, '128.199.17.97') === false) { fwrite(STDERR, "WRONG HOST\n"); exit(1); }
$pdo = new PDO('mysql:host=' . $h . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET SESSION TRANSACTION READ ONLY');
echo "org_designation on live:\n";
foreach ($pdo->query('SHOW COLUMNS FROM org_designation')->fetchAll(PDO::FETCH_ASSOC) as $c) {
    echo '  ' . $c['Field'] . ' ' . $c['Type'] . ' ' . ($c['Null'] === 'NO' ? 'NOT NULL' : 'null') . ($c['Default'] !== null ? ' default ' . $c['Default'] : '') . ' ' . $c['Extra'] . "\n";
}
echo "indexes:\n";
foreach ($pdo->query('SHOW INDEX FROM org_designation')->fetchAll(PDO::FETCH_ASSOC) as $i) {
    echo '  ' . $i['Key_name'] . ' (' . $i['Column_name'] . ') ' . ($i['Non_unique'] ? 'not unique' : 'UNIQUE') . "\n";
}
echo 'rows: ' . $pdo->query('SELECT COUNT(*) FROM org_designation')->fetchColumn() . "\n";
