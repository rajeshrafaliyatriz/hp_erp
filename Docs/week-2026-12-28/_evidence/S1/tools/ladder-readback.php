<?php
/*
 * S1 / grade ladder, 30 Dec 2026: the READ-BACK after the starter ladder was saved, with plain SELECTs that share no code with the command that saved it. Read-only session; no person is named.
 *   python -I w4db.py live -- php ladder-readback.php live
 *   python -I w4db.py dev  -- php ladder-readback.php dev
 */
$label = $argv[1] ?? '';
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
$h = (string) getenv('DB_HOST');
if (! isset($expect[$label]) || strpos($h, $expect[$label]) === false) { fwrite(STDERR, "WRONG HOST for label '$label'\n"); exit(1); }
$pdo = new PDO('mysql:host=' . $h . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET SESSION TRANSACTION READ ONLY');
function rows(PDO $pdo, string $sql): array { return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); }

echo "host: $label ({$expect[$label]})\n";
echo "== every row of g2g_ms_policy_version (all areas) ==\n";
foreach (rows($pdo, 'SELECT id, sub_institute_id org, area_key, scope_type, scope_id, version_no v, effective_from, state, created_by, change_note, payload FROM g2g_ms_policy_version ORDER BY id') as $r) {
    $j = json_decode((string) $r['payload'], true);
    $g = isset($j['grades']) ? implode(' | ', array_map(fn ($x) => $x['code'] . ':' . $x['grade'] . '/' . ($x['designation'] ?? '-'), $j['grades'])) : (string) $r['payload'];
    echo '  #' . $r['id'] . ' org ' . $r['org'] . ' ' . $r['area_key'] . ' ' . $r['scope_type'] . '/' . ($r['scope_id'] === '' ? '(org)' : $r['scope_id']) . ' v' . $r['v'] . ' from ' . substr($r['effective_from'], 0, 10) . ' ' . $r['state'] . ' created_by=' . var_export($r['created_by'], true) . ' note="' . $r['change_note'] . "\"\n      grades: $g\n";
}
echo "== the audit entries of those saves (g2g_event, type master_setup.policy_saved) ==\n";
foreach (rows($pdo, "SELECT id, sub_institute_id org, actor_id, entity_type, entity_id, occurred_at FROM g2g_event WHERE type = 'master_setup.policy_saved' ORDER BY id") as $r) {
    echo '  event #' . $r['id'] . ' org ' . $r['org'] . ' actor=' . var_export($r['actor_id'], true) . ' about ' . $r['entity_type'] . ' #' . $r['entity_id'] . ' at ' . $r['occurred_at'] . "\n";
}
$changes = rows($pdo, "SELECT c.event_id, c.field_key, c.new_display FROM g2g_audit_change c JOIN g2g_event e ON e.id = c.event_id WHERE e.type = 'master_setup.policy_saved' ORDER BY c.event_id, c.id");
foreach ($changes as $c) { echo '    change of event #' . $c['event_id'] . ' [' . $c['field_key'] . '] now = ' . substr((string) $c['new_display'], 0, 160) . "\n"; }
echo "== nobody's grade moved: org_designation rows holding a grade word of the ladder (G1..G5 / g1..g5) ==\n";
foreach (rows($pdo, "SELECT sub_institute_id org, COUNT(*) n FROM org_designation WHERE deleted_at IS NULL AND LOWER(TRIM(level)) IN ('g1','g2','g3','g4','g5') GROUP BY sub_institute_id") as $r) { echo '  org ' . $r['org'] . ': ' . $r['n'] . "\n"; }
echo "  (no line above = nobody)\n";
echo "== other organisations: do any have a ladder? ==\n";
foreach (rows($pdo, "SELECT sub_institute_id org, COUNT(*) n FROM g2g_ms_policy_version WHERE area_key = 'org.grades' GROUP BY sub_institute_id ORDER BY sub_institute_id") as $r) { echo '  org ' . $r['org'] . ': ' . $r['n'] . " saved version(s)\n"; }
echo "done (nothing was written)\n";
