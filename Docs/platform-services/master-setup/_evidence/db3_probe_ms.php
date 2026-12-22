<?php
/**
 * db3 REHEARSAL of the four Master Setup migrations (owner's "go", 22 Dec 2026). Touches ONLY tables named zz_probe_ms_* (created and dropped here) and one rolled-back transaction.
 *   php db3_probe_ms.php            -> checks, then the three table probes, then the menu-row rehearsal
 * Refuses to run unless the `live` connection is 128.199.17.97. The DDL is taken from the real migration files (same text, only the table name changed).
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

echo "engines: ";
foreach (['tblmenumaster_g2g', 'tblgroupwise_rights_g2g', 'tbluserprofilemaster'] as $t) {
    echo $t, '=', $c->selectOne('select ENGINE e from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME = ?', [$t])->e, '  ';
}
echo PHP_EOL, 'leftover probe tables before: ', json_encode($c->select("select TABLE_NAME from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME like 'zz\\_probe\\_ms\\_%'")), PHP_EOL;

$tables = [
    'zz_probe_ms_policy_version' => ['2027_01_22_100000_create_g2g_ms_policy_version_table.php', 'insert into `%s` (sub_institute_id, area_key, scope_type, scope_id, version_no, effective_from, state, payload, schema_version, created_at) values (999999, "probe", "organisation", "", 1, "2026-12-22", "set", "{}", 1, now())'],
    'zz_probe_ms_leave_ledger' => ['2027_01_22_100200_create_hrms_leave_ledger_table.php', 'insert into `%s` (sub_institute_id, user_id, leave_type_id, kind, effective_on, hundredths, ref_key, created_at) values (999999, 1, 1, "opening", "2026-12-22", 2100, "probe", now())'],
    'zz_probe_ms_leave_stamp' => ['2027_01_22_100300_create_g2g_ms_leave_stamp_table.php', 'insert into `%s` (sub_institute_id, leave_id, paid_hundredths, lop_hundredths, created_at) values (999999, 1, 500, 0, now())'],
];

$failed = 0;
foreach ($tables as $probe => [$file, $insert]) {
    $text = file_get_contents($dir . $file);
    if (! preg_match("/DB::statement\\('(CREATE TABLE `' \\. self::TABLE \\. '` \\(.*?COLLATE=utf8mb4_unicode_ci)'\\);/s", $text, $m)) {
        echo "$probe: could not read the DDL from $file\n";
        $failed++;
        continue;
    }
    $sql = str_replace(["`' . self::TABLE . '`", "\\'"], ["`$probe`", "'"], $m[1]);
    if (! str_contains($sql, "`$probe`")) {
        echo "$probe: table name not replaced\n";
        $failed++;
        continue;
    }
    echo "== $probe\n";
    try {
        $c->statement("DROP TABLE IF EXISTS `$probe`"); // only ever a zz_probe_ms_ name that this script itself made
        $c->statement($sql);
        $c->statement(sprintf($insert, $probe));
        echo "  created, one row inserted\n";
        try {
            $c->statement(sprintf($insert, $probe));
            echo "  FAIL: the duplicate was accepted\n";
            $failed++;
        } catch (Throwable $e) {
            echo '  duplicate refused: ', (str_contains($e->getMessage(), '1062') ? '1062 Duplicate entry (the unique key works)' : substr($e->getMessage(), 0, 120)), PHP_EOL;
        }
        $keys = $c->select("select INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME order by SEQ_IN_INDEX) cols from information_schema.STATISTICS where TABLE_SCHEMA = database() and TABLE_NAME = ? group by INDEX_NAME, NON_UNIQUE", [$probe]);
        foreach ($keys as $k) {
            echo '  key ', $k->INDEX_NAME, ($k->NON_UNIQUE ? '' : ' (unique)'), ': ', $k->cols, PHP_EOL;
        }
        $created = $c->selectOne("select count(*) n, max(created_at) at from `$probe`");
        echo '  rows: ', $created->n, '   created_at is a DATETIME: ', $c->selectOne("select DATA_TYPE t from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = 'created_at'", [$probe])->t, PHP_EOL;
        $extra = $c->selectOne("select EXTRA e from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME = 'created_at'", [$probe])->e;
        echo '  created_at EXTRA: "', $extra, '" (an ON UPDATE would show here)', PHP_EOL;
    } catch (Throwable $e) {
        echo '  ERROR: ', substr($e->getMessage(), 0, 200), PHP_EOL;
        $failed++;
    } finally {
        $c->statement("DROP TABLE IF EXISTS `$probe`");
        echo "  scratch table dropped\n";
    }
}
echo 'leftover probe tables after: ', json_encode($c->select("select TABLE_NAME from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME like 'zz\\_probe\\_ms\\_%'")), PHP_EOL;

// the menu-row migration, rehearsed inside ONE transaction on db3 that is always rolled back
echo "== menu row rehearsal (rolled back)\n";
$beforeMenu = $c->table('tblmenumaster_g2g')->count();
$beforeRights = $c->table('tblgroupwise_rights_g2g')->count();
$c->beginTransaction();
try {
    config(['database.default' => 'live']);
    DB::purge('mysql');
    $migration = require $dir . '2027_01_22_100100_add_master_setup_menu_row.php';
    $migration->up();
    $row = $c->table('tblmenumaster_g2g')->where('access_link', '/platform-services/master-setup')->first(['id', 'status', 'parent_id', 'level']);
    $granted = $row ? $c->table('tblgroupwise_rights_g2g')->where('menu_id', $row->id)->count() : 0;
    echo '  inside the transaction: row ', json_encode($row), ', rights rows ', $granted, PHP_EOL;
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
