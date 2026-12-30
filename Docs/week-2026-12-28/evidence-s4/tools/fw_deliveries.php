<?php
/*
 * READ-ONLY (helper H2, first-workflow run): which consumers wrote ledger rows (g2g_event_delivery) for the events of the two sentinel organisations, for which event types, and when.
 * Used to explain a count that differed from the expectation. Prints ids, consumer names, event types and times only.
 */
require __DIR__ . '/fw_common.php';

use Illuminate\Support\Facades\DB;

fw_guard();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$rows = DB::table('g2g_event_delivery as d')->join('g2g_event as e', 'e.id', '=', 'd.event_id')->whereIn('e.sub_institute_id', [FW_ORG, FW_ORG_OTHER])
    ->orderBy('d.id')->get(['d.id as delivery', 'd.event_id', 'd.consumer', 'd.status', 'd.completed_at', 'e.type', 'e.sub_institute_id as org', 'e.occurred_at']);
echo count($rows), " delivery rows for the sentinel organisations' events\n";
foreach ($rows as $r) {
    echo sprintf("  delivery %-6d event %-6d org %d %-34s %-24s %-8s completed %s (event at %s)\n", $r->delivery, $r->event_id, $r->org, $r->type, $r->consumer, $r->status, $r->completed_at, $r->occurred_at);
}
echo "\nby consumer: ", json_encode($rows->countBy('consumer')->all()), "\n";
echo "by event type and consumer:\n";
foreach ($rows->groupBy('type') as $type => $group) {
    echo '  ', $type, ' -> ', json_encode($group->countBy('consumer')->all()), "\n";
}
