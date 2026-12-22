<?php
/**
 * The Support Projects part of shape D: one Support Project in each branch, written by SQL (NOT through the endpoint under test, so a broken create route cannot hide behind its own
 * fixture). Run AFTER the three Support Projects migrations have run on dev and AFTER sp_hier_seed.php. DEV only.
 *
 *   php Docs/support-projects/_evidence/e2e/sp_hier_support_world.php
 *
 * For each branch (99605, 99606), shaped the way CONTRACT D1-D3 defines a Support Project:
 *   - a task_management_projects row with project_kind = 'SUPPORT', parent_project_id = that branch's main project (STANDARD, same tenant and year), crm_organization_id = the branch's first customer;
 *   - departments: the support-like department as primary (Helpdesk / Client Care: whatever the branch calls it) and the other one as a second department; manager = the branch's head, sponsor = its administrator;
 *   - members: the head and the agents; one workstream; two tasks filed ONLY in this project (one home): a due-only task and a start+due task, assigned to an agent;
 *   - one ticket linked to the project (task_management_project_tickets): the branch's first ticket, whose organisation is the project's customer.
 * Exit 4 = the columns / table of the migrations are not on this database yet: NOTHING is written (all or nothing). The ids go to sp_hier_manifest.json ("support_world").
 * Cleanup is the normal sp_hier_cleanup.php (every row carries the branch's tenant id, or belongs to a project that does).
 */

require __DIR__ . '/c2_common.php';
c2_boot();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

c2_guard('sp_hier_support_world');
c2_graph_off();
$manifestFile = __DIR__ . '/sp_hier_manifest.json';
$manifest = c2_manifest_read($manifestFile);
if (empty($manifest['world']['b1']) || empty($manifest['crm']['tickets']['B1A'])) {
    fwrite(STDERR, "run sp_hier_seed.php first (with the world and the CRM records).\n");
    exit(3);
}
$missing = [];
foreach (['project_kind', 'parent_project_id'] as $c) {
    if (! Schema::hasColumn('task_management_projects', $c)) {
        $missing[] = "task_management_projects.$c";
    }
}
if (! Schema::hasTable('task_management_project_tickets')) {
    $missing[] = 'task_management_project_tickets';
}
if ($missing !== []) {
    fwrite(STDERR, 'the Support Projects migrations are not on this database yet (' . implode(', ', $missing) . "): nothing was written.\n");
    exit(4);
}
if (DB::table('task_management_projects')->whereIn('sub_institute_id', [99605, 99606])->where('project_kind', 'SUPPORT')->exists()) {
    fwrite(STDERR, "a Support Project already exists in a branch: run sp_hier_cleanup.php and the seed again.\n");
    exit(3);
}

$u = $manifest['users'];
$d = $manifest['departments'];
$out = [];
DB::transaction(function () use ($manifest, $u, $d, &$out) {
    $branches = [
        'b1' => ['tenant' => 99605, 'tag' => 'B1', 'admin' => $u['d1_admin'], 'lead' => $u['d1_lead'], 'agents' => [$u['d1_agent1'], $u['d1_agent2']], 'dept' => $d['99605:Helpdesk'], 'dept2' => $d['99605:Implementation'], 'org' => 'B1A', 'ticket' => 'B1A'],
        'b2' => ['tenant' => 99606, 'tag' => 'B2', 'admin' => $u['d2_admin'], 'lead' => $u['d2_lead'], 'agents' => [$u['d2_agent']], 'dept' => $d['99606:Client Care'], 'dept2' => $d['99606:Rollout'], 'org' => 'B2A', 'ticket' => 'B2A'],
    ];
    foreach ($branches as $label => $b) {
        $main = (int) $manifest['world'][$label]['project'];
        $project = c2_put('task_management_projects', [
            'code' => 'SPH-' . $b['tag'] . '-0002', 'name' => 'SP HIER ' . $b['tag'] . ' Support Project', 'description' => 'Implementation for a customer of branch ' . $b['tag'] . ' (sentinel, shape D).',
            'department_id' => $b['dept'], 'sponsor_id' => $b['admin'], 'manager_id' => $b['lead'], 'priority' => 'Medium', 'status' => 'IN PROGRESS', 'start_date' => '2026-12-14', 'due_date' => '2027-03-31',
            'crm_organization_id' => $manifest['crm']['organisations'][$b['org']], 'sub_institute_id' => $b['tenant'], 'syear' => '2025', 'created_by' => $b['admin'], 'created_at' => now(), 'updated_at' => now(),
            'project_kind' => 'SUPPORT', 'parent_project_id' => $main,
        ]);
        c2_put('task_management_project_departments', ['project_id' => $project, 'department_id' => $b['dept'], 'is_primary' => 1, 'created_by' => $b['admin'], 'created_at' => now(), 'updated_at' => now()]);
        c2_put('task_management_project_departments', ['project_id' => $project, 'department_id' => $b['dept2'], 'is_primary' => 0, 'created_by' => $b['admin'], 'created_at' => now(), 'updated_at' => now()]);
        foreach (array_merge([$b['lead']], $b['agents']) as $member) {
            c2_put('task_management_project_members', ['project_id' => $project, 'user_id' => $member, 'role' => 'MEMBER', 'created_by' => $b['admin'], 'created_at' => now(), 'updated_at' => now()]);
        }
        $ws = c2_put('task_management_workstreams', ['project_id' => $project, 'name' => 'Implementation', 'kind' => 'DELIVERY', 'status' => 'IN PROGRESS', 'sort_order' => 1, 'created_by' => $b['admin'],
            'start_date' => '2026-12-14', 'due_date' => '2027-03-31', 'created_at' => now(), 'updated_at' => now()]);
        $tasks = [];
        foreach (['due_only' => ['task_date' => '2026-12-21'], 'start_and_due' => ['planned_start_date' => '2026-12-22', 'task_date' => '2026-12-24']] as $key => $dates) {
            $id = c2_put('task', ['task_title' => 'SP HIER ' . $b['tag'] . ' support ' . $key, 'task_description' => 'Sentinel task of the support project.', 'task_type' => 'Medium', 'status' => 'PENDING',
                'task_allocated' => $b['lead'], 'task_allocated_to' => $b['agents'][0], 'SYEAR' => '2025', 'sub_institute_id' => $b['tenant'], 'created_by' => $b['admin'], 'created_at' => now(), 'updated_at' => now()] + $dates);
            c2_put('task_management_project_tasks', ['project_id' => $project, 'workstream_id' => $ws, 'task_id' => $id, 'created_by' => $b['admin'], 'created_at' => now(), 'updated_at' => now()]);
            $tasks[$key] = $id;
        }
        $link = c2_put('task_management_project_tickets', ['sub_institute_id' => $b['tenant'], 'project_id' => $project, 'ticket_id' => $manifest['crm']['tickets'][$b['ticket']], 'created_by' => $b['admin'], 'created_at' => now(), 'updated_at' => now()]);
        $out[$label] = ['project' => $project, 'parent_project' => $main, 'workstream' => $ws, 'tasks' => $tasks, 'ticket_link' => $link, 'ticket' => $manifest['crm']['tickets'][$b['ticket']], 'customer' => $manifest['crm']['organisations'][$b['org']]];
    }
});

c2_manifest_write($manifestFile, ['support_world' => $out + ['at' => date('c')]]);
echo json_encode(['status' => 'support world written', 'support_world' => $out], JSON_UNESCAPED_SLASHES) . "\n";
