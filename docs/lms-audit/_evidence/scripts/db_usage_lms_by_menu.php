<?php
// READ-ONLY: page_visit counts per LMS menu_id (the log's access_link is unreliable), live host.
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$ids = [4,74,80,182,209,301,75,81,82,83,475,76,84,85,155,481,125,151,152,153,77,78,79];
$in = implode(',', $ids);
$q = fn($sql) => array_map(fn($r) => (array)$r, DB::connection('live')->select($sql));
$rows = $q("SELECT j.menu_id, m.menu_name, COUNT(*) visits, COUNT(DISTINCT j.user_id) users, MIN(j.`timestamp`) first_at, MAX(j.`timestamp`) last_at FROM tbl_user_journey_logs j LEFT JOIN tblmenumaster_g2g m ON m.id=j.menu_id WHERE j.event_type='page_visit' AND j.menu_id IN ($in) GROUP BY j.menu_id, m.menu_name ORDER BY visits DESC");
foreach ($rows as $r) echo sprintf("[%s] %-32s visits=%-4s users=%-3s %s .. %s\n", $r['menu_id'], $r['menu_name'], $r['visits'], $r['users'], $r['first_at'], $r['last_at']);
$role = $q("SELECT COALESCE(p.role_key,'(NULL)') role_key, COUNT(*) visits, COUNT(DISTINCT j.user_id) users FROM tbl_user_journey_logs j JOIN tbluser u ON u.id=j.user_id LEFT JOIN tbluserprofilemaster p ON p.id=u.user_profile_id WHERE j.event_type='page_visit' AND j.menu_id IN ($in) GROUP BY p.role_key ORDER BY visits DESC");
echo "by role_key: " . json_encode($role) . "\n";
$tot = $q("SELECT COUNT(*) visits, COUNT(DISTINCT user_id) users FROM tbl_user_journey_logs WHERE event_type='page_visit'");
echo "all modules: " . json_encode($tot) . "\n";
file_put_contents(__DIR__ . '/../db-usage-lms-by-menu.json', json_encode(['menus' => $rows, 'by_role' => $role, 'all' => $tot], JSON_PRETTY_PRINT));
