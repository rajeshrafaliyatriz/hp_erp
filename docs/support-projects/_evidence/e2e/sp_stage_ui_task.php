<?php
/**
 * Stage one task for the S9 real-screen proof after the Support Project itself
 * has been created through the UI. DEV sentinel tenants only; this is not a
 * product route and it refuses the live connection.
 *
 *   php sp_stage_ui_task.php <support-project-id>
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$projectId = (int) ($argv[1] ?? 0);
if (config('database.default') === 'live' || $projectId <= 0) {
    fwrite(STDERR, "usage: php sp_stage_ui_task.php <sentinel support project id>; never on live\n");
    exit(2);
}

$project = DB::table('task_management_projects')->where('id', $projectId)->first();
if (! $project || (int) $project->sub_institute_id < 99000 || $project->project_kind !== 'SUPPORT') {
    fwrite(STDERR, "not a sentinel Support Project\n");
    exit(3);
}

$actor = (int) ($project->created_by ?: $project->manager_id);
$assignee = DB::table('tbluser')->where('sub_institute_id', $project->sub_institute_id)->where('status', 1)->where('first_name', 'like', 'Agent%')->orderBy('id')->value('id');
if (! $assignee) {
    fwrite(STDERR, "no sentinel assignee\n");
    exit(4);
}

$title = 'SP UI browser off-team task ' . date('YmdHis');
$anchorTitle = 'SP UI browser dependency anchor ' . date('YmdHis');
$workstream = DB::table('task_management_workstreams')->insertGetId([
    'project_id' => $projectId,
    'name' => 'UI proof workstream',
    'kind' => 'DELIVERY',
    'status' => 'IN PROGRESS',
    'sort_order' => 1,
    'created_by' => $actor,
    'start_date' => '2026-12-20',
    'due_date' => '2027-02-28',
    'created_at' => now(),
    'updated_at' => now(),
]);
$task = DB::table('task')->insertGetId([
    'task_title' => $title,
    'task_description' => 'Sentinel task for the Support Projects real-screen proof.',
    'task_type' => 'Medium',
    'status' => 'PENDING',
    'task_allocated' => $actor,
    'task_allocated_to' => $assignee,
    'SYEAR' => (string) $project->syear,
    'sub_institute_id' => $project->sub_institute_id,
    'created_by' => $actor,
    'planned_start_date' => '2027-01-12',
    'task_date' => '2027-01-16',
    'created_at' => now(),
    'updated_at' => now(),
]);
$anchorTask = DB::table('task')->insertGetId([
    'task_title' => $anchorTitle,
    'task_description' => 'Sentinel predecessor for the Support Projects dependency-screen proof.',
    'task_type' => 'Medium',
    'status' => 'PENDING',
    'task_allocated' => $actor,
    'task_allocated_to' => $assignee,
    'SYEAR' => (string) $project->syear,
    'sub_institute_id' => $project->sub_institute_id,
    'created_by' => $actor,
    'planned_start_date' => '2027-01-08',
    'task_date' => '2027-01-10',
    'created_at' => now(),
    'updated_at' => now(),
]);
DB::table('task_management_project_tasks')->insert([
    'project_id' => $projectId,
    'workstream_id' => $workstream,
    'task_id' => $task,
    'created_by' => $actor,
    'created_at' => now(),
    'updated_at' => now(),
]);
DB::table('task_management_project_tasks')->insert([
    'project_id' => $projectId,
    'workstream_id' => $workstream,
    'task_id' => $anchorTask,
    'created_by' => $actor,
    'created_at' => now(),
    'updated_at' => now(),
]);
$dependency = DB::table('task_management_dependencies')->insertGetId([
    'predecessor_task_id' => $anchorTask,
    'successor_task_id' => $task,
    'project_id' => $projectId,
    'workstream_id' => $workstream,
    'dependency_type' => 'FS',
    'lag_days' => 0,
    'notes' => 'Sentinel dependency for the Support Projects real-screen proof.',
    'sub_institute_id' => $project->sub_institute_id,
    'syear' => (string) $project->syear,
    'created_by' => $actor,
    'created_at' => now(),
    'updated_at' => now(),
]);

echo json_encode(['project' => $projectId, 'task' => $task, 'dependency_task' => $anchorTask, 'dependency' => $dependency, 'workstream' => $workstream, 'title' => $title, 'assignee' => (int) $assignee]) . "\n";
