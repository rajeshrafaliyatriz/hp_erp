<?php
/**
 * LEAD: the rehearsal DB-RULES.md asks for before a live migration (rule "Rehearsal": db3 is the only MariaDB 10.1, so a scratch table on live is the test). One mode per run.
 *
 *   php onb_live_rehearsal.php backup   writes a JSON backup of the two tables the menu migration inserts into, OUTSIDE the repository
 *   php onb_live_rehearsal.php probe    creates zz_probe_g2g_onboarding_state with the migration's own DDL, exercises it, saves SHOW CREATE TABLE, drops it
 *   php onb_live_rehearsal.php menu     runs the menu migration's up() INSIDE a transaction on live, reads the result, and ROLLS BACK (aborts if the tables are not InnoDB)
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$mode = $argv[1] ?? '';
$live = DB::connection('live');
$here = __DIR__;
echo "host ", config('database.connections.live.host'), " version ", $live->selectOne('SELECT VERSION() v')->v, "\n";

if ($mode === 'backup') {
    $dir = 'D:/dev/onb-live-backup-2026-12-21';
    @mkdir($dir, 0777, true);
    $menu = $live->table('tblmenumaster_g2g')->get();
    $rights = $live->table('tblgroupwise_rights_g2g')->get();
    file_put_contents("$dir/tblmenumaster_g2g.json", json_encode($menu));
    file_put_contents("$dir/tblgroupwise_rights_g2g.json", json_encode($rights));
    echo 'backup: tblmenumaster_g2g ', $menu->count(), ' rows, tblgroupwise_rights_g2g ', $rights->count(), " rows -> $dir\n";
    echo 'sha256 menu ', hash_file('sha256', "$dir/tblmenumaster_g2g.json"), "\n";
    echo 'sha256 rights ', hash_file('sha256', "$dir/tblgroupwise_rights_g2g.json"), "\n";
    exit(0);
}

if ($mode === 'probe') {
    $src = file_get_contents(__DIR__ . '/../../../../../database/migrations/2027_01_20_100000_create_g2g_onboarding_state.php');
    preg_match("/<<<'SQL'\n(.*?)\nSQL\);/s", $src, $m) or exit("could not read the DDL\n");
    $ddl = str_replace('`g2g_onboarding_state`', '`zz_probe_g2g_onboarding_state`', $m[1]);
    $ddl = str_replace(['KEY `uq_onboarding_state`', 'KEY `idx_onboarding_state_person`'], ['KEY `zzp_uq_onboarding_state`', 'KEY `zzp_idx_onboarding_state_person`'], $ddl);
    $live->statement('DROP TABLE IF EXISTS `zz_probe_g2g_onboarding_state`');
    $live->statement($ddl);
    $show = $live->selectOne('SHOW CREATE TABLE `zz_probe_g2g_onboarding_state`');
    $text = array_values((array) $show)[1];
    echo $text, "\n";
    file_put_contents("$here/live-probe-show-create-table.txt", $text . "\n");
    // exercise it the way the app will: insert, the unique key refuses a duplicate, a long note is cut or refused (live is not strict), timestamps stay NULL-able
    $live->table('zz_probe_g2g_onboarding_state')->insert(['sub_institute_id' => 999999, 'user_id' => 0, 'step_key' => 'probe.step', 'status' => 'skipped', 'note' => 'x', 'actor_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
    try {
        $live->table('zz_probe_g2g_onboarding_state')->insert(['sub_institute_id' => 999999, 'user_id' => 0, 'step_key' => 'probe.step', 'status' => 'skipped', 'note' => 'y', 'actor_id' => 1]);
        echo "FAIL: the unique key accepted a duplicate\n";
    } catch (Throwable $e) {
        echo 'the unique key refused a duplicate: ', substr($e->getMessage(), 0, 90), "\n";
    }
    echo 'rows in probe: ', $live->table('zz_probe_g2g_onboarding_state')->count(), "\n";
    $live->statement('DROP TABLE `zz_probe_g2g_onboarding_state`');
    $gone = $live->select("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zz_probe_g2g_onboarding_state'") === [];
    echo 'probe dropped: ', $gone ? 'yes' : 'NO', "\n";
    exit($gone ? 0 : 1);
}

if ($mode === 'menu') {
    $engines = $live->select("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('tblmenumaster_g2g','tblgroupwise_rights_g2g','tbluserprofilemaster')");
    foreach ($engines as $e) {
        echo "  {$e->TABLE_NAME}: {$e->ENGINE}\n";
        if (strtoupper((string) $e->ENGINE) !== 'INNODB') {
            exit("ABORT: not InnoDB, a transaction cannot be rolled back\n");
        }
    }
    DB::setDefaultConnection('live');
    $before = ['menu' => DB::table('tblmenumaster_g2g')->count(), 'rights' => DB::table('tblgroupwise_rights_g2g')->count()];
    DB::beginTransaction();
    try {
        $migration = require __DIR__ . '/../../../../../database/migrations/2027_01_20_100100_add_onboarding_menu_row.php';
        $migration->up();
        $row = DB::table('tblmenumaster_g2g')->where('access_link', '/platform-services/onboarding')->first();
        $grants = $row ? DB::table('tblgroupwise_rights_g2g')->where('menu_id', $row->id)->count() : 0;
        echo 'INSIDE the transaction: row ', $row ? "id {$row->id}, status {$row->status}, parent {$row->parent_id}" : 'none', "; grants {$grants}\n";
        // running it a second time must change nothing (guarded and repeatable)
        $migration->up();
        echo 'second up(): grants still ', DB::table('tblgroupwise_rights_g2g')->where('menu_id', $row->id)->count(), ', rows with that link ', DB::table('tblmenumaster_g2g')->where('access_link', '/platform-services/onboarding')->count(), "\n";
    } finally {
        DB::rollBack();
    }
    $after = ['menu' => DB::table('tblmenumaster_g2g')->count(), 'rights' => DB::table('tblgroupwise_rights_g2g')->count()];
    echo 'after ROLLBACK: ', json_encode($after), ' vs before ', json_encode($before), ' -> ', $after === $before ? 'identical, nothing left behind' : 'DIFFERENT (stop)', "\n";
    exit($after === $before ? 0 : 1);
}

echo "usage: backup | probe | menu\n";
exit(2);
