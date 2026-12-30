<?php
/*
 * READ-ONLY (helper H2, first-workflow run): what the scheduler's own ledger (g2g_platform_task_runs) shows for the last 90 minutes on dev, by task and host, so a row written by "another
 * process" can be traced to a scheduler that really ran. Prints task names, hosts, counts and times only.
 */
require __DIR__ . '/fw_common.php';

use Illuminate\Support\Facades\DB;

fw_guard();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$since = gmdate('Y-m-d H:i:s', time() - 90 * 60);
echo "since $since UTC (the ledger's started_at is UTC)\n";
$rows = DB::table('g2g_platform_task_runs')->where('started_at', '>=', $since)->orderBy('started_at')->get(['task_key', 'host', 'status', 'started_at']);
echo count($rows), " ledger rows\n";
foreach ($rows->groupBy('task_key') as $task => $group) {
    echo sprintf("  %-46s %4d rows, hosts %s, statuses %s, first %s, last %s\n", $task, $group->count(), json_encode($group->pluck('host')->unique()->values()->all()), json_encode($group->countBy('status')->all()), $group->first()->started_at, $group->last()->started_at);
}
