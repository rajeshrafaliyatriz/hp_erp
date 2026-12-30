<?php
/*
 * READ-ONLY (helper H2, first-workflow run): what the two sentinel organisations hold NOW, table by table, next to what they held before the run (before-counts.json, taken by the
 * preflight). The difference is what this run (and anything else that wrote there meanwhile, such as the scheduler of the dev machine) left behind for the lead's single
 * sentinel_cleanup.php. Prints counts only.
 */
require __DIR__ . '/fw_common.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

fw_guard();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$before = json_decode((string) file_get_contents(fw_dir() . '/before-counts.json'), true)['counts'];
$tables = array_keys($before);
echo sprintf("%-36s %7s %7s %7s\n", 'table (rows of 99201 + 99202)', 'before', 'now', 'diff');
foreach ($tables as $table) {
    if ($table === 'g2g_event_delivery') {
        $ids = DB::table('g2g_event')->whereIn('sub_institute_id', [FW_ORG, FW_ORG_OTHER])->pluck('id')->all();
        $now = $ids === [] ? 0 : DB::table($table)->whereIn('event_id', $ids)->count();
    } else {
        $now = DB::table($table)->whereIn('sub_institute_id', [FW_ORG, FW_ORG_OTHER])->count();
    }
    echo sprintf("%-36s %7d %7d %+7d\n", $table, $before[$table], $now, $now - $before[$table]);
}
echo "\nby kind of event (g2g_event of the two organisations, all of them):\n";
foreach (DB::table('g2g_event')->whereIn('sub_institute_id', [FW_ORG, FW_ORG_OTHER])->selectRaw('type, count(*) n')->groupBy('type')->orderBy('type')->get() as $r) {
    echo sprintf("  %-34s %d\n", $r->type, $r->n);
}
echo "\nthe dispatcher's inbox rows for these events (events:react, run by the scheduler of the dev machine, not by me): ",
    DB::table('g2g_notification')->whereIn('sub_institute_id', [FW_ORG, FW_ORG_OTHER])->where('event_type', 'development_plan.overdue')->count(), "\n";
echo 'S4-SENTINEL plans left: ', DB::table('s_competency_development_plans')->where('title', 'like', 'S4-SENTINEL %')->count(), "\n";
echo 'tables of the dev database with a sub_institute_id column that hold rows of 99201/99202 (names and counts, for the lead\'s cleanup):', "\n";
$found = [];
foreach (DB::select('SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = "sub_institute_id"') as $t) {
    try {
        $n = DB::table($t->TABLE_NAME)->whereIn('sub_institute_id', [FW_ORG, FW_ORG_OTHER])->count();
    } catch (Throwable) {
        continue;
    }
    if ($n > 0) {
        $found[$t->TABLE_NAME] = $n;
    }
}
ksort($found);
foreach ($found as $name => $n) {
    echo sprintf("  %-40s %d\n", $name, $n);
}
