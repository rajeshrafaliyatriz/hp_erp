<?php
/**
 * READ-ONLY (SELECT and SHOW only), Help Guide Phase 3, 21 Dec 2026: what did the three Help migrations leave on ONE database?
 *
 *   php Docs/platform-services/help-guide/_evidence/p3_verify_schema.php --connection=mysql
 *   php Docs/platform-services/help-guide/_evidence/p3_verify_schema.php --connection=db3
 *
 * Prints SHOW CREATE TABLE of the two tables, the menu row, the rights grouped by flags, how many profiles exist versus how many got a
 * right, and the three migration rows. Counts only: no names, e-mails or phone numbers.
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
$v = $db->selectOne('select version() as v')->v;
echo "connection=$conn host={$hosts[$conn]} server=$v taken=" . gmdate('Y-m-d H:i') . "Z\n";

foreach (['help_guide_entries', 'help_guide_events'] as $t) {
    $exists = $db->selectOne('select count(*) as c from information_schema.tables where table_schema = database() and table_name = ?', [$t])->c;
    echo "\n== $t " . ($exists ? 'exists' : 'MISSING') . "\n";
    if ($exists) {
        $create = (array) $db->selectOne("show create table `$t`");
        echo array_values($create)[1] . "\n";
        echo 'rows=' . $db->selectOne("select count(*) c from `$t`")->c . "\n";
    }
}

$menu = $db->selectOne("select id, parent_id, level, menu_name, access_link, status, sort_order, sub_institute_id from tblmenumaster_g2g where access_link = '/platform-services/help-guide'");
echo "\n== menu row\n" . json_encode($menu) . "\n";
if ($menu) {
    echo "\n== rights on it grouped by flags\n";
    foreach ($db->select('select can_view, can_add, can_edit, can_delete, count(*) as profiles from tblgroupwise_rights_g2g where menu_id = ? group by can_view, can_add, can_edit, can_delete', [$menu->id]) as $r) {
        echo json_encode($r) . "\n";
    }
    $hasDeleted = $db->selectOne("select count(*) as c from information_schema.columns where table_schema = database() and table_name = 'tbluserprofilemaster' and column_name = 'deleted_at'")->c;
    $live = $db->selectOne('select count(*) as c from tbluserprofilemaster' . ($hasDeleted ? ' where deleted_at is null' : ''))->c;
    $granted = $db->selectOne('select count(distinct profile_id) as c from tblgroupwise_rights_g2g where menu_id = ?', [$menu->id])->c;
    echo "profiles (not deleted)=$live, profiles holding a row on the Help menu=$granted\n";
}

echo "\n== migrations recorded\n";
foreach ($db->select("select migration, batch from migrations where migration like '2027_01_21_09%' order by id") as $r) {
    echo json_encode($r) . "\n";
}
