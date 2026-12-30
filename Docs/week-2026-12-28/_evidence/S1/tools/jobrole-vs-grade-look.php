<?php
/*
 * Read-only: how many job roles an organisation has, how many people hold one, how many hold more than one, and the biggest role. Organisations 2 and 6, dev or live (label = first argument).
 * No person is named. The session is READ ONLY.
 */
$label = $argv[1] ?? '';
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
$h = (string) getenv('DB_HOST');
if (! isset($expect[$label]) || strpos($h, $expect[$label]) === false) { fwrite(STDERR, "WRONG HOST\n"); exit(1); }
$pdo = new PDO('mysql:host=' . $h . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET SESSION TRANSACTION READ ONLY');
echo "host: $label\n";
foreach ([2, 6] as $org) {
    $roles = (int) $pdo->query("SELECT COUNT(*) FROM s_user_jobrole WHERE sub_institute_id = $org AND deleted_at IS NULL")->fetchColumn();
    $people = (int) $pdo->query("SELECT COUNT(*) FROM tbluser WHERE sub_institute_id = $org AND status = 1 AND deleted_at IS NULL")->fetchColumn();
    $withRole = (int) $pdo->query("SELECT COUNT(*) FROM tbluser WHERE sub_institute_id = $org AND status = 1 AND deleted_at IS NULL AND (COALESCE(jobtitle_id, 0) > 0 OR COALESCE(allocated_standards, '') <> '')")->fetchColumn();
    $multi = (int) $pdo->query("SELECT COUNT(*) FROM tbluser WHERE sub_institute_id = $org AND status = 1 AND deleted_at IS NULL AND allocated_standards LIKE '%,%'")->fetchColumn();
    $biggest = $pdo->query("SELECT MAX(c) FROM (SELECT COUNT(*) c FROM tbluser WHERE sub_institute_id = $org AND status = 1 AND deleted_at IS NULL AND COALESCE(NULLIF(jobtitle_id, 0), NULLIF(SUBSTRING_INDEX(allocated_standards, ',', 1), '') + 0) IS NOT NULL GROUP BY COALESCE(NULLIF(jobtitle_id, 0), NULLIF(SUBSTRING_INDEX(allocated_standards, ',', 1), '') + 0)) t")->fetchColumn();
    $distinct = (int) $pdo->query("SELECT COUNT(DISTINCT COALESCE(NULLIF(jobtitle_id, 0), NULLIF(SUBSTRING_INDEX(allocated_standards, ',', 1), '') + 0)) FROM tbluser WHERE sub_institute_id = $org AND status = 1 AND deleted_at IS NULL")->fetchColumn();
    echo "org $org: job roles $roles; active people $people; with a job role $withRole; with MORE than one job role $multi; different roles actually held $distinct; most people on one role " . var_export($biggest, true) . "\n";
}
