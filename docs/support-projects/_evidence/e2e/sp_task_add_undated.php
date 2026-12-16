<?php
/**
 * Adds ONE task with no dates to a SENTINEL project (for the Unscheduled tray, S6 of CODEX-HANDOVER.md), or, when it is already there, clears its dates again so the proof can be repeated.
 * DEV only; refuses the live connection and any project of a non-sentinel tenant. The row copies the people and the school year of the project's first task and is linked to the same workstream, the way
 * sp_hier_support_world.php writes its tasks. sp_hier_cleanup.php sweeps it with the rest of the tenant.
 *
 *   php sp_task_add_undated.php <project id> [title]      prints {"task": <id>, "created": true|false}
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$projectId = (int) ($argv[1] ?? 0);
$title = $argv[2] ?? 'SP HIER B1 support no dates';
if (config('database.default') === 'live' || $projectId <= 0) {
    fwrite(STDERR, "usage: php sp_task_add_undated.php <project id> [title]; never on live\n");
    exit(2);
}
$project = DB::table('task_management_projects')->where('id', $projectId)->first(['id', 'sub_institute_id', 'created_by']);
if (! $project || (int) $project->sub_institute_id < 99000) {
    fwrite(STDERR, "not a sentinel project\n");
    exit(3);
}

$existing = DB::table('task as t')
    ->join('task_management_project_tasks as pt', 'pt.task_id', '=', 't.id')
    ->where('pt.project_id', $projectId)->where('t.task_title', $title)->whereNull('t.deleted_at')
    ->first(['t.id']);
if ($existing) {
    DB::table('task')->where('id', $existing->id)->update(['task_date' => null, 'planned_start_date' => null, 'status' => 'PENDING', 'updated_at' => now()]);
    echo json_encode(['task' => (int) $existing->id, 'created' => false]) . "\n";
    exit(0);
}

$like = DB::table('task as t')
    ->join('task_management_project_tasks as pt', 'pt.task_id', '=', 't.id')
    ->where('pt.project_id', $projectId)->orderBy('t.id')
    ->first(['t.task_allocated', 't.task_allocated_to', 't.SYEAR', 'pt.workstream_id']);
if (! $like) {
    fwrite(STDERR, "the project has no task to copy the people from\n");
    exit(4);
}
$id = DB::table('task')->insertGetId([
    'task_title' => $title, 'task_description' => 'Sentinel task with no dates (Unscheduled tray proof).', 'task_type' => 'Medium', 'status' => 'PENDING',
    'task_allocated' => $like->task_allocated, 'task_allocated_to' => $like->task_allocated_to, 'SYEAR' => $like->SYEAR, 'sub_institute_id' => $project->sub_institute_id,
    'created_by' => $project->created_by, 'created_at' => now(), 'updated_at' => now(),
]);
DB::table('task_management_project_tasks')->insert([
    'project_id' => $projectId, 'workstream_id' => $like->workstream_id, 'task_id' => $id, 'created_by' => $project->created_by, 'created_at' => now(), 'updated_at' => now(),
]);
echo json_encode(['task' => (int) $id, 'created' => true]) . "\n";
