<?php
/**
 * db3 REHEARSAL of the two encashment migrations (owner's "go" of 22 Dec 2026): `2027_01_22_100400` (request table) and `2027_01_22_100500` (the "Leave encashment" menu row).
 * Touches ONLY a table named zz_probe_ms_leave_encashment (made and dropped here) and one transaction that is always rolled back. Refuses unless the `live` connection is 128.199.17.97.
 *   php db3_probe_encash.php
 */
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (config('database.connections.live.host') !== '128.199.17.97') {
    fwrite(STDERR, "REFUSED: the live connection is not db3\n");
    exit(2);
}
$c = DB::connection('live');
$dir = 'C:/Users/MILAN/Downloads/hp_erp/database/migrations/';
$failed = 0;

// 1. the table, from the migration file's own DDL
$probe = 'zz_probe_ms_leave_encashment';
echo "== $probe\n";
$text = file_get_contents($dir . '2027_01_22_100400_create_hrms_leave_encashment_table.php');
if (! preg_match("/DB::statement\\('(CREATE TABLE `' \\. self::TABLE \\. '` \\(.*?COLLATE=utf8mb4_unicode_ci)'\\);/s", $text, $m)) {
    echo "could not read the DDL\n";
    exit(1);
}
$sql = str_replace(["`' . self::TABLE . '`", "\\'"], ["`$probe`", "'"], $m[1]);
try {
    $c->statement("DROP TABLE IF EXISTS `$probe`");
    $c->statement($sql);
    $c->statement("insert into `$probe` (sub_institute_id, user_id, leave_type_id, hundredths, status, created_at) values (999999, 1, 1, 800, 'pending', now())");
    $c->statement("insert into `$probe` (sub_institute_id, user_id, leave_type_id, hundredths, status, amount, payroll_month, payroll_year, basic_monthly, month_days, created_at) values (999999, 1, 1, 300, 'approved', 13419, 'Dec', 2026, 52000, 31, now())");
    echo "  created, two rows inserted (a pending one and an approved one with the pay figures)\n";
    foreach ($c->select("select INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME order by SEQ_IN_INDEX) cols from information_schema.STATISTICS where TABLE_SCHEMA = database() and TABLE_NAME = ? group by INDEX_NAME, NON_UNIQUE", [$probe]) as $k) {
        echo '  key ', $k->INDEX_NAME, ($k->NON_UNIQUE ? '' : ' (unique)'), ': ', $k->cols, PHP_EOL;
    }
    $col = $c->selectOne("select DATA_TYPE t, EXTRA e from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = 'created_at'", [$probe]);
    echo '  created_at: ', $col->t, ' EXTRA "', $col->e, '" (an ON UPDATE would show here)', PHP_EOL;
    $col = $c->selectOne("select DATA_TYPE t, EXTRA e from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = 'updated_at'", [$probe]);
    echo '  updated_at: ', $col->t, ' EXTRA "', $col->e, '"', PHP_EOL;
    $sum = $c->selectOne("select sum(amount) a from `$probe` where status = 'approved' for update");
    echo '  the sum the pay row is made of, read with a lock (FOR UPDATE): ', $sum->a, PHP_EOL;
} catch (Throwable $e) {
    echo '  ERROR: ', substr($e->getMessage(), 0, 200), PHP_EOL;
    $failed++;
} finally {
    $c->statement("DROP TABLE IF EXISTS `$probe`");
    echo "  scratch table dropped\n";
}
echo 'leftover probe tables: ', json_encode($c->select("select TABLE_NAME from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME like 'zz\\_probe\\_ms\\_%'")), PHP_EOL;

// 2. the menu row, inside one transaction that is always rolled back
echo "== menu row rehearsal (rolled back)\n";
$beforeMenu = $c->table('tblmenumaster_g2g')->count();
$beforeRights = $c->table('tblgroupwise_rights_g2g')->count();
$c->beginTransaction();
try {
    config(['database.default' => 'live']);
    $migration = require $dir . '2027_01_22_100500_add_leave_encashment_menu_row.php';
    $migration->up();
    $row = $c->table('tblmenumaster_g2g')->where('access_link', '/module/hrit-solutions/leave-management/leave-encashment')->first(['id', 'parent_id', 'level', 'status']);
    $granted = $row ? $c->table('tblgroupwise_rights_g2g')->where('menu_id', $row->id)->count() : 0;
    echo '  inside the transaction: row ', json_encode($row), ', rights rows ', $granted, ' (Leave Requests has ', $c->table('tblgroupwise_rights_g2g')->where('menu_id', 103)->count(), ')', PHP_EOL;
    if (! $row || $granted !== $c->table('tblgroupwise_rights_g2g')->where('menu_id', 103)->count()) {
        $failed++;
        echo "  FAIL: the rights are not a copy of Leave Requests\n";
    }
} catch (Throwable $e) {
    echo '  ERROR: ', substr($e->getMessage(), 0, 240), PHP_EOL;
    $failed++;
} finally {
    $c->rollBack();
}
$afterMenu = $c->table('tblmenumaster_g2g')->count();
$afterRights = $c->table('tblgroupwise_rights_g2g')->count();
echo "  after the rollback: menu rows $beforeMenu -> $afterMenu, rights rows $beforeRights -> $afterRights (", ($beforeMenu === $afterMenu && $beforeRights === $afterRights ? 'identical' : 'DIFFERENT'), ")\n";
if ($beforeMenu !== $afterMenu || $beforeRights !== $afterRights) {
    $failed++;
}
echo $failed === 0 ? "REHEARSAL OK\n" : "REHEARSAL FAILED ($failed)\n";
exit($failed === 0 ? 0 : 1);
