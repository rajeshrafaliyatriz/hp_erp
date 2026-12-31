<?php
/*
 * Read-only: what the job roles of one organisation look like (names are business labels, no person is named): the columns of s_user_jobrole, a count of roles that carry a seniority word,
 * a sample, and the roles people actually hold. Organisation = argument 2 (default 6), host label = argument 1 (dev or live). The session is READ ONLY.
 */
$label = $argv[1] ?? '';
$org = (int) ($argv[2] ?? 6);
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
$h = (string) getenv('DB_HOST');
if (! isset($expect[$label]) || strpos($h, $expect[$label]) === false) { fwrite(STDERR, "WRONG HOST\n"); exit(1); }
$pdo = new PDO('mysql:host=' . $h . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET SESSION TRANSACTION READ ONLY');
echo "host: $label, organisation $org\n";

echo "== columns of s_user_jobrole ==\n";
foreach ($pdo->query('SHOW COLUMNS FROM s_user_jobrole')->fetchAll(PDO::FETCH_ASSOC) as $c) { echo '  ' . $c['Field'] . ' ' . $c['Type'] . "\n"; }

$roles = $pdo->query("SELECT id, jobrole, jobrole_category, department_id FROM s_user_jobrole WHERE sub_institute_id = $org AND deleted_at IS NULL ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
echo "== " . count($roles) . " job roles ==\n";

$words = ['junior', 'jr', 'senior', 'sr', 'lead', 'principal', 'head', 'chief', 'director', 'manager', 'associate', 'assistant', 'intern', 'trainee', 'executive', 'officer', 'vp', 'vice', 'president', 'specialist', 'architect', 'supervisor', 'coordinator', 'consultant', 'staff', 'fellow'];
$hit = array_fill_keys($words, 0);
$withAny = 0;
$withNumber = 0;
foreach ($roles as $r) {
    $name = strtolower($r['jobrole']);
    $any = false;
    foreach ($words as $w) {
        if (preg_match('/\b' . preg_quote($w, '/') . '\b/', $name)) { $hit[$w]++; $any = true; }
    }
    $withAny += $any ? 1 : 0;
    $withNumber += preg_match('/\b(i{1,3}|iv|v|[1-9])\b/', $name) ? 1 : 0;
}
arsort($hit);
echo 'roles whose NAME carries a seniority word: ' . $withAny . ' of ' . count($roles) . "\n";
echo 'roles whose name ends or carries a level number (I, II, III, 1, 2, 3): ' . $withNumber . "\n";
echo 'seniority words used: ' . json_encode(array_filter($hit)) . "\n";

echo "== the first 60 role names ==\n";
echo implode(' | ', array_map(fn ($r) => $r['jobrole'], array_slice($roles, 0, 60))) . "\n";
echo "== categories of roles ==\n";
$cats = [];
foreach ($roles as $r) { $k = (string) ($r['jobrole_category'] ?? ''); $cats[$k] = ($cats[$k] ?? 0) + 1; }
arsort($cats);
echo json_encode(array_slice($cats, 0, 15), JSON_UNESCAPED_UNICODE) . "\n";

echo "== the roles people of this organisation actually hold (active people) ==\n";
$held = $pdo->query("SELECT j.jobrole, COUNT(*) n FROM tbluser u JOIN s_user_jobrole j ON j.id = COALESCE(NULLIF(u.jobtitle_id, 0), NULLIF(SUBSTRING_INDEX(u.allocated_standards, ',', 1), '') + 0) AND j.sub_institute_id = u.sub_institute_id WHERE u.sub_institute_id = $org AND u.status = 1 AND u.deleted_at IS NULL GROUP BY j.id, j.jobrole ORDER BY n DESC, j.jobrole")->fetchAll(PDO::FETCH_ASSOC);
foreach ($held as $r) { echo '  ' . $r['n'] . ' x ' . $r['jobrole'] . "\n"; }

echo "== designation texts on the people's own record (org_designation.designation) ==\n";
foreach ($pdo->query("SELECT designation, COUNT(*) n FROM org_designation WHERE sub_institute_id = $org AND deleted_at IS NULL GROUP BY designation ORDER BY n DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC) as $r) { echo '  ' . $r['n'] . ' x ' . var_export($r['designation'], true) . "\n"; }
echo "done (nothing was written)\n";
