<?php
/*
 * S1 / grade follow-up, 30 Dec 2026: READ-ONLY. What grade WORDS are already typed in the other modules of organisations 2 and 6 (Mobility jobs, promotions, performance appraisals,
 * recruitment postings), and which people hold how many org_designation rows. No person is named. The session is READ ONLY. Works on dev and on live (the label is the first argument).
 *   python -I w4db.py dev  -- php typed-grades-look.php dev
 *   python -I w4db.py live -- php typed-grades-look.php live
 */
$label = $argv[1] ?? '';
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
$h = (string) getenv('DB_HOST');
if (! isset($expect[$label]) || strpos($h, $expect[$label]) === false) { fwrite(STDERR, "WRONG HOST for label '$label'\n"); exit(1); }
$pdo = new PDO('mysql:host=' . $h . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET SESSION TRANSACTION READ ONLY');
echo "host: $label\n";

function has(PDO $pdo, string $t, ?string $c = null): bool {
    $sql = 'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?' . ($c ? ' AND COLUMN_NAME = ?' : '') . ' LIMIT 1';
    $st = $pdo->prepare($sql); $st->execute($c ? [$t, $c] : [$t]);
    return (bool) $st->fetchColumn();
}
function show(PDO $pdo, string $title, string $sql): void {
    echo "-- $title\n";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    if (! $rows) { echo "   (none)\n"; return; }
    foreach ($rows as $r) { echo '   ' . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n"; }
}

foreach ([[2, 'Finance'], [6, 'Scholar Clone']] as [$org, $name]) {
    echo "=== organisation $org ($name) ===\n";
    if (has($pdo, 's_mobility_jobs', 'grade')) {
        show($pdo, 'Mobility jobs: grade typed', "SELECT grade, COUNT(*) n FROM s_mobility_jobs WHERE sub_institute_id = $org" . (has($pdo, 's_mobility_jobs', 'deleted_at') ? ' AND deleted_at IS NULL' : '') . ' GROUP BY grade ORDER BY n DESC LIMIT 15');
    } else { echo "-- Mobility jobs: no table/column here\n"; }
    if (has($pdo, 's_mobility_promotions', 'proposed_grade')) {
        show($pdo, 'Mobility promotions: current_grade -> proposed_grade, by status', "SELECT status, current_grade, proposed_grade, COUNT(*) n FROM s_mobility_promotions WHERE sub_institute_id = $org" . (has($pdo, 's_mobility_promotions', 'deleted_at') ? ' AND deleted_at IS NULL' : '') . ' GROUP BY status, current_grade, proposed_grade ORDER BY n DESC LIMIT 15');
    } else { echo "-- Mobility promotions: no table/column here\n"; }
    foreach (['s_performance_appraisals', 'performance_appraisals', 's_performance_appraisal'] as $t) {
        if (has($pdo, $t, 'proposed_grade')) {
            show($pdo, "$t: proposed_grade", "SELECT current_grade, proposed_grade, COUNT(*) n FROM $t WHERE sub_institute_id = $org GROUP BY current_grade, proposed_grade ORDER BY n DESC LIMIT 10");
        }
    }
    if (has($pdo, 'talent_job_postings', 'grade_id')) {
        show($pdo, 'Recruitment postings: grade_id (a ladder CODE)', "SELECT grade_id, COUNT(*) n FROM talent_job_postings WHERE sub_institute_id = $org GROUP BY grade_id ORDER BY n DESC LIMIT 10");
    } else { echo "-- Recruitment postings: no grade_id column here\n"; }
    show($pdo, 'org_designation: rows / live rows / people / people with 2+ live rows / people whose lowest row is deleted while a later one is live',
        "SELECT COUNT(*) total, SUM(deleted_at IS NULL) live_rows, COUNT(DISTINCT user_id) people, "
        . "(SELECT COUNT(*) FROM (SELECT user_id FROM org_designation WHERE sub_institute_id = $org AND deleted_at IS NULL GROUP BY user_id HAVING COUNT(*) > 1) t) multi_live, "
        . "(SELECT COUNT(*) FROM org_designation a WHERE a.sub_institute_id = $org AND a.deleted_at IS NOT NULL AND EXISTS (SELECT 1 FROM org_designation b WHERE b.sub_institute_id = a.sub_institute_id AND b.user_id = a.user_id AND b.deleted_at IS NULL AND b.id > a.id)) first_deleted "
        . "FROM org_designation WHERE sub_institute_id = $org");
    show($pdo, 'org_designation: level words held (live rows)', "SELECT level, COUNT(*) n FROM org_designation WHERE sub_institute_id = $org AND deleted_at IS NULL GROUP BY level ORDER BY n DESC LIMIT 12");
    show($pdo, 'active people with NO live org_designation row', "SELECT COUNT(*) n FROM tbluser u WHERE u.sub_institute_id = $org AND u.status = 1 AND u.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM org_designation d WHERE d.sub_institute_id = u.sub_institute_id AND d.user_id = u.id AND d.deleted_at IS NULL)");
}
echo "done (nothing was written)\n";
