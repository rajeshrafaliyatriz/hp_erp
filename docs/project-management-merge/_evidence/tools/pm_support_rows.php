<?php
/** READ-ONLY: the SUPPORT project rows, their parents, ticket links, task counts. */
$root = 'C:/Users/MILAN/Downloads/hp_erp';
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? 'live';
$db = DB::connection($conn);
$db->statement('SET SESSION TRANSACTION READ ONLY');
$out = ['connection' => $conn];
$sup = $db->table('task_management_projects')->where('project_kind', 'SUPPORT')->get();
$out['support_projects'] = $sup->map(fn ($r) => [
    'id' => $r->id, 'tenant' => $r->sub_institute_id, 'name' => $r->name ?? null, 'status' => $r->status ?? null,
    'parent' => $r->parent_project_id, 'customer' => $r->crm_organization_id, 'manager' => $r->manager_id ?? null,
    'start' => $r->start_date ?? null, 'due' => $r->due_date ?? ($r->end_date ?? null), 'syear' => $r->syear ?? null,
    'created_at' => $r->created_at ?? null, 'created_by' => $r->created_by ?? null,
])->all();
$ids = $sup->pluck('id')->all();
$out['tasks_in_support_projects'] = $ids ? (int) $db->table('task_management_project_tasks')->whereIn('project_id', $ids)->count() : 0;
$out['workstreams_in_support_projects'] = $ids ? (int) $db->table('task_management_workstreams')->whereIn('project_id', $ids)->count() : 0;
$out['ticket_links'] = $db->table('task_management_project_tickets')->get()->map(fn ($r) => (array) $r)->all();
$out['children_of_support'] = $ids ? (int) $db->table('task_management_projects')->whereIn('parent_project_id', $ids)->count() : 0;
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
