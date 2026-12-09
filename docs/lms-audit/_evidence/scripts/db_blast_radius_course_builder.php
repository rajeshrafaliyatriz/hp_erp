<?php
// READ-ONLY: how many ACTIVE users sit in an Employee profile that holds can_view on Course Builder (menu 84)?
// (tbluser.status is 1/0, never 'active'.) Used to size LMS-006.
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$out = [];
foreach (['live', 'mysql'] as $c) {
    $q = fn($sql) => array_map(fn($r) => (array)$r, DB::connection($c)->select($sql));
    $menuId = DB::connection($c)->table('tblmenumaster_g2g')->where('access_link', '/module/lms/administration/course-builder')->value('id');
    $rows = $q("SELECT p.id AS profile_id, p.sub_institute_id AS tenant, p.role_key,
                 (SELECT COUNT(*) FROM tbluser u WHERE u.user_profile_id = p.id AND u.status = 1) AS active_users
                FROM tbluserprofilemaster p
                JOIN tblgroupwise_rights_g2g r ON r.profile_id = p.id AND r.menu_id = $menuId AND r.can_view = 1
                WHERE p.deleted_at IS NULL AND p.status = 1 AND p.role_key = 'employee'
                ORDER BY active_users DESC");
    $out[$c] = ['menu_id' => $menuId, 'employee_profiles_with_view' => count($rows), 'active_users_total' => array_sum(array_column($rows, 'active_users')), 'by_profile' => $rows];
    echo "$c: menu $menuId, employee profiles with view on Course Builder = " . count($rows) . ", active users in them = " . array_sum(array_column($rows, 'active_users')) . "\n";
    foreach ($rows as $r) echo "   profile {$r['profile_id']} tenant {$r['tenant']} users {$r['active_users']}\n";
}
file_put_contents(__DIR__ . '/../db-blast-radius-course-builder.json', json_encode($out, JSON_PRETTY_PRINT));
