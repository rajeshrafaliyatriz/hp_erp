<?php
/**
 * READ-ONLY probe: the stored state of tasks, so a UI action can be compared with what the database really holds (PROMPT.md Step 4, "the database says so").
 *
 *   php Docs/support-projects/_evidence/e2e/sp_task_rows.php <task ids, comma separated> [connection]
 *
 * Prints JSON: each task's schedule columns, its project links, and the newest events recorded for it (g2g_event) so the audit row of a move can be seen.
 * SELECT and SHOW only; the session is read-only.
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$ids = array_values(array_filter(array_map('intval', explode(',', $argv[1] ?? ''))));
$db = DB::connection($argv[2] ?? config('database.default'));
$db->statement('SET SESSION TRANSACTION READ ONLY');

$out = ['connection' => $db->getName(), 'tasks' => [], 'links' => [], 'events' => []];
foreach ($db->table('task')->whereIn('id', $ids)->orderBy('id')->get(['id', 'task_title', 'task_date', 'planned_start_date', 'time_start', 'time_end', 'status', 'task_allocated_to', 'sub_institute_id', 'SYEAR', 'updated_at', 'updated_by', 'deleted_at']) as $row) {
    $out['tasks'][(string) $row->id] = (array) $row;
}
foreach ($db->table('task_management_project_tasks')->whereIn('task_id', $ids)->orderBy('task_id')->get(['task_id', 'project_id', 'workstream_id']) as $row) {
    $out['links'][] = (array) $row;
}
try {
    $cols = array_column($db->select('SHOW COLUMNS FROM g2g_event'), 'Field');
    $out['event_columns'] = $cols;
    $entityCol = in_array('entity_id', $cols, true) ? 'entity_id' : (in_array('subject_id', $cols, true) ? 'subject_id' : null);
    if ($entityCol !== null) {
        $q = $db->table('g2g_event')->whereIn($entityCol, $ids)->orderByDesc('id')->limit(12);
        $pick = array_values(array_intersect(['id', 'event_type', 'type', 'entity_type', 'entity_id', 'actor_id', 'occurred_at', 'created_at', 'payload'], $cols));
        foreach ($q->get($pick) as $e) {
            $e = (array) $e;
            if (isset($e['payload']) && is_string($e['payload']) && strlen($e['payload']) > 600) {
                $e['payload'] = substr($e['payload'], 0, 600) . '...';
            }
            $out['events'][] = $e;
        }
    }
} catch (Throwable $e) {
    $out['events_error'] = substr($e->getMessage(), 0, 200);
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
