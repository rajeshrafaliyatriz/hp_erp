<?php
/*
 * S1 / grade follow-up, 30 Dec 2026: a READ-ONLY look at the live host (db3): which organisations exist, who already has a grade ladder (Master Setup > Designations and grades),
 * who has a grade rule in Probation and notice, and what the grade (`level`) column holds. SELECT and SHOW only; the session is READ ONLY; no person's name or id is printed.
 *   python -I w4db.py live -- php live-grade-look.php
 */
$h = getenv('DB_HOST');
if (strpos((string) $h, '128.199.17.97') === false) { fwrite(STDERR, "WRONG HOST\n"); exit(1); }
$pdo = new PDO('mysql:host=' . $h . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET SESSION TRANSACTION READ ONLY');

function rows(PDO $pdo, string $sql): array { return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); }

echo "== school_setup columns ==\n";
$cols = array_column(rows($pdo, 'SHOW COLUMNS FROM school_setup'), 'Field');
echo implode(', ', array_slice($cols, 0, 40)) . "\n";

$nameCol = null;
foreach (['SchoolName', 'school_name', 'institute_name', 'name', 'SchoolName1'] as $c) { if (in_array($c, $cols, true)) { $nameCol = $c; break; } }
$idCol = in_array('Id', $cols, true) ? 'Id' : (in_array('id', $cols, true) ? 'id' : $cols[0]);
echo "== organisations (id, name, active people) ==\n";
$people = [];
foreach (rows($pdo, 'SELECT sub_institute_id s, COUNT(*) c FROM tbluser WHERE status = 1 AND deleted_at IS NULL GROUP BY sub_institute_id') as $r) { $people[(int) $r['s']] = (int) $r['c']; }
$orgs = rows($pdo, 'SELECT `' . $idCol . '` AS id' . ($nameCol ? ', `' . $nameCol . '` AS name' : '') . ' FROM school_setup ORDER BY `' . $idCol . '`');
foreach ($orgs as $o) {
    echo '  org ' . $o['id'] . ' | ' . ($o['name'] ?? '-') . ' | active people ' . ($people[(int) $o['id']] ?? 0) . "\n";
}

echo "== g2g_ms_policy_version: grade ladder and probation/notice, every version ==\n";
$v = rows($pdo, "SELECT sub_institute_id s, area_key a, scope_type st, scope_id si, version_no n, effective_from ef, state, created_by cb, created_at ca, change_note note, payload FROM g2g_ms_policy_version WHERE area_key IN ('org.grades','people.probation_notice') ORDER BY sub_institute_id, area_key, scope_type, scope_id, version_no");
if ($v === []) { echo "  (none: no organisation has saved a grade ladder or a probation/notice rule on live)\n"; }
foreach ($v as $r) {
    $p = $r['payload'] === null ? 'null' : $r['payload'];
    if ($r['a'] === 'org.grades') {
        $j = json_decode($p, true);
        $p = $j ? 'grades=' . implode(' | ', array_map(fn ($g) => $g['code'] . ':' . $g['grade'] . ($g['designation'] ? '/' . $g['designation'] : ''), $j['grades'] ?? [])) : $p;
    }
    echo '  org ' . $r['s'] . ' ' . $r['a'] . ' ' . $r['st'] . '/' . ($r['si'] === '' ? '(org)' : $r['si']) . ' v' . $r['n'] . ' from ' . $r['ef'] . ' ' . $r['state'] . ' by ' . ($r['cb'] ?? '-') . ' at ' . $r['ca'] . ' note=' . ($r['note'] ?? '-') . ' :: ' . $p . "\n";
}

echo "== org_designation: rows per organisation, and what `level` holds (words only) ==\n";
foreach (rows($pdo, 'SELECT sub_institute_id s, COUNT(*) total, SUM(deleted_at IS NOT NULL) deleted, COUNT(DISTINCT user_id) people FROM org_designation GROUP BY sub_institute_id') as $r) {
    echo '  org ' . $r['s'] . ': rows ' . $r['total'] . ', soft-deleted ' . $r['deleted'] . ', distinct people ' . $r['people'] . "\n";
}
foreach (rows($pdo, 'SELECT sub_institute_id s, level l, COUNT(*) c FROM org_designation WHERE deleted_at IS NULL GROUP BY sub_institute_id, level ORDER BY sub_institute_id, c DESC') as $r) {
    echo '    org ' . $r['s'] . ' level=' . var_export($r['l'], true) . ' x' . $r['c'] . "\n";
}
$multi = rows($pdo, 'SELECT COUNT(*) n FROM (SELECT user_id FROM org_designation GROUP BY sub_institute_id, user_id HAVING COUNT(*) > 1) t');
echo '  people with more than one row (deleted or not): ' . $multi[0]['n'] . "\n";
$multi2 = rows($pdo, 'SELECT COUNT(*) n FROM (SELECT user_id FROM org_designation WHERE deleted_at IS NULL GROUP BY sub_institute_id, user_id HAVING COUNT(*) > 1) t');
echo '  people with more than one LIVE row: ' . $multi2[0]['n'] . "\n";
echo '  people whose lowest-id row is soft-deleted while another row is live: ' . rows($pdo, 'SELECT COUNT(*) n FROM org_designation a WHERE a.deleted_at IS NOT NULL AND EXISTS (SELECT 1 FROM org_designation b WHERE b.user_id = a.user_id AND b.sub_institute_id = a.sub_institute_id AND b.deleted_at IS NULL AND b.id > a.id)')[0]['n'] . "\n";
echo "done (nothing was written)\n";
