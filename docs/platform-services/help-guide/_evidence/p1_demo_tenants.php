<?php
/**
 * READ-ONLY (SELECT only), Help Guide Phase 1, 21 Dec 2026.
 * Which organisations can supply screenshots without showing a real person: counts of active people per organisation and per role
 * for the G2G demo organisations and the organisation that will hold the master guides. Counts only: no names, e-mails or phone numbers.
 *
 *   php Docs/platform-services/help-guide/_evidence/p1_demo_tenants.php --connection=mysql
 *   php Docs/platform-services/help-guide/_evidence/p1_demo_tenants.php --connection=db3
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--connection=')) {
        $conn = substr($arg, strlen('--connection='));
    }
}
$hosts = ['db3' => '128.199.17.97', 'mysql' => '202.47.117.220'];
if (!isset($hosts[$conn ?? ''])) {
    fwrite(STDERR, "usage: --connection=db3|mysql\n");
    exit(2);
}
if (config('database.connections.' . $conn . '.host') !== $hosts[$conn]) {
    fwrite(STDERR, "refusing: connection $conn does not point at {$hosts[$conn]}\n");
    exit(2);
}
$db = DB::connection($conn);
echo "connection=$conn host={$hosts[$conn]} taken=" . gmdate('Y-m-d H:i') . "Z\n";

// tbluser.status is 1/0 (memory g2g-tbluser-status-trap); deleted_at may exist; last_login may show dormant placeholders
$userCols = array_map(fn($c) => $c->Field, $db->select('show columns from tbluser'));
echo 'tbluser has deleted_at=' . (in_array('deleted_at', $userCols, true) ? 'yes' : 'no') . ' last_login=' . (in_array('last_login', $userCols, true) ? 'yes' : 'no') . "\n";
$softDelete = in_array('deleted_at', $userCols, true) ? ' and u.deleted_at is null' : '';

$rows = $db->select(
    "select u.sub_institute_id as tenant, p.name as role, count(*) as people
       from tbluser u left join tbluserprofilemaster p on p.id = u.user_profile_id
      where u.status = 1 $softDelete and u.sub_institute_id in (6, 7, 18, 19, 20, 21, 22)
      group by u.sub_institute_id, p.name order by u.sub_institute_id, people desc"
);
echo "\n== active people per organisation and role (tenants 6,7,18-22)\n";
foreach ($rows as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}

echo "\n== organisation names\n";
foreach ($db->select('select id, SchoolName, parent_sub_institute_id, institute_type from school_setup where id in (6, 7, 18, 19, 20, 21, 22) order by id') as $r) {
    echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
}

echo "\n== sample of whether demo people look synthetic (first 3 per demo org: user_name pattern only, no e-mail or phone)\n";
foreach ([18, 19, 20, 21] as $t) {
    $s = $db->select("select u.id, u.user_name from tbluser u where u.status = 1 $softDelete and u.sub_institute_id = ? order by u.id limit 3", [$t]);
    echo "tenant $t: " . json_encode($s, JSON_UNESCAPED_UNICODE) . "\n";
}
