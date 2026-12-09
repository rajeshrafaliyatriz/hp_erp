<?php
// READ-ONLY: measured LMS page usage from tbl_user_journey_logs (page_visit), by screen and by role_key.
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$out = [];
foreach (['live', 'mysql'] as $c) {
    $q = fn($sql) => array_map(fn($r) => (array)$r, DB::connection($c)->select($sql));
    $o = [];
    $o['overall'] = $q("SELECT event_type, COUNT(*) n, COUNT(DISTINCT user_id) users, MIN(`timestamp`) first_at, MAX(`timestamp`) last_at FROM tbl_user_journey_logs GROUP BY event_type");
    $o['lms_by_screen'] = $q("SELECT access_link, COUNT(*) visits, COUNT(DISTINCT user_id) users, COUNT(DISTINCT sub_institute_id) tenants, MIN(`timestamp`) first_at, MAX(`timestamp`) last_at FROM tbl_user_journey_logs WHERE event_type='page_visit' AND (access_link LIKE '/module/lms%' OR access_link LIKE '/module/reports/lms-report%') GROUP BY access_link ORDER BY visits DESC");
    $o['lms_by_role'] = $q("SELECT COALESCE(p.role_key,'(NULL)') role_key, COUNT(*) visits, COUNT(DISTINCT j.user_id) users FROM tbl_user_journey_logs j JOIN tbluser u ON u.id=j.user_id LEFT JOIN tbluserprofilemaster p ON p.id=u.user_profile_id WHERE j.event_type='page_visit' AND (j.access_link LIKE '/module/lms%' OR j.access_link LIKE '/module/reports/lms-report%') GROUP BY p.role_key ORDER BY visits DESC");
    $o['all_modules_page_visits_top'] = $q("SELECT SUBSTRING_INDEX(SUBSTRING_INDEX(access_link,'/',3),'/',-1) module, COUNT(*) visits FROM tbl_user_journey_logs WHERE event_type='page_visit' GROUP BY module ORDER BY visits DESC LIMIT 12");
    $out[$c] = $o;
}
file_put_contents(__DIR__ . '/../db-usage-lms.json', json_encode($out, JSON_PRETTY_PRINT));
foreach ($out as $c => $o) {
    echo "\n== $c\noverall: " . json_encode($o['overall']) . "\n";
    echo "all modules top: " . json_encode($o['all_modules_page_visits_top']) . "\n";
    echo "by role: " . json_encode($o['lms_by_role']) . "\n";
    foreach ($o['lms_by_screen'] as $r) echo sprintf("  %-72s visits=%-4s users=%-3s tenants=%-2s %s .. %s\n", $r['access_link'], $r['visits'], $r['users'], $r['tenants'], $r['first_at'], $r['last_at']);
}
