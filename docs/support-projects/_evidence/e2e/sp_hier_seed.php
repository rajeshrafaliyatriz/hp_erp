<?php
/**
 * C1 - TENANT SHAPE D: a GROUP with two BRANCHES, for the Support Projects verification (CONTRACT section 9, brief C1). Writes to the DEV database only.
 *
 *   php Docs/support-projects/_evidence/e2e/sp_hier_seed.php <session-file.json OUTSIDE the repository> [--no-world] [--no-crm]
 *
 * Three throwaway organisations, linked the way production links them (GroupAccess::attach: a branch carries school_setup.parent_sub_institute_id, depth two):
 *   99604  "GROUP HQ"   the parent. Departments Group Operations and Group Finance.
 *   99605  "BRANCH 1"   a branch. Departments Helpdesk (head d1_lead) and Implementation.
 *   99606  "BRANCH 2"   a branch. Departments Client Care (head d2_lead) and Rollout.        <- the two branches name their departments differently on purpose
 * Authority is a `group_admins` row (d_ga, the parent's group admin). A group admin enters a branch as a DELEGATE user of that branch: the delegates are created by the real
 * GroupDelegates::forEntering / issueToken (what POST /group/switch does), so the session file also carries d_ga_in_b1 and d_ga_in_b2.
 * All three run on school year "2025", like the lead's sentinels and the real tenant 6. Each tenant has its own profiles (rights copied from the real Admin profile 16 and Employee
 * profile 3, never changed), its own people, a small world (one main project, one workstream, three tasks) and, unless --no-crm, CRM organisations and tickets.
 *
 * Cast (key -> role):  parent  d_ga group admin + administrator | d_pa administrator (NOT a group admin) | d_pe employee
 *                      branch1 d1_admin | d1_lead (department head) | d1_agent1, d1_agent2, d1_impl (employees) | d1_plain (no rights)
 *                      branch2 d2_admin | d2_lead (department head) | d2_agent, d2_rollout (employees)          | d2_plain (no rights)
 *                      delegates d_ga_in_b1, d_ga_in_b2 (the group admin inside a branch, as that branch's administrator)
 * CRM: two organisations and two tickets per branch (one open and unassigned, one open and assigned to an agent); one organisation and one ticket in the parent.
 * The purpose: the same code must keep each branch's Support Projects, tickets and tasks invisible to the other branch and to the parent (a branch-A token reading a branch-B id gets 404).
 *
 * Tokens go to the session file the caller names (3 hours; the delegates' 8) and are never printed. A manifest of ids (no secrets) is written beside this script.
 * sp_hier_cleanup.php removes exactly these rows. NOTE: the lead's sp_sentinel_cleanup.php also sweeps 99604 (its ORGS list), so after the lead's sp_reset.sh run sp_hier_reset.sh.
 */

require __DIR__ . '/c2_common.php';
c2_boot();

use App\Models\auth\tbluserModel;
use App\Services\Group\GroupAccess;
use App\Services\Group\GroupDelegates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

const HQ = 99604;
const B1 = 99605;
const B2 = 99606;

$sessionFile = $argv[1] ?? null;
$withWorld = ! in_array('--no-world', $argv, true);
$withCrm = ! in_array('--no-crm', $argv, true);
if (! $sessionFile || str_starts_with($sessionFile, '--')) {
    fwrite(STDERR, "usage: php sp_hier_seed.php <session-file.json outside the repo> [--no-world] [--no-crm]\n");
    exit(2);
}
$repo = str_replace('\\', '/', dirname(__DIR__, 4));
$sessionAbs = str_replace('\\', '/', (string) (realpath(dirname($sessionFile)) ?: dirname($sessionFile))) . '/' . basename($sessionFile);
if (stripos($sessionAbs, $repo . '/') === 0) {
    fwrite(STDERR, "refusing to run: the session file holds tokens and must live OUTSIDE the repository.\n");
    exit(2);
}
$guard = c2_guard('sp_hier_seed');
c2_assert_empty(C2_HIER_TENANTS, 'sp_hier_cleanup.php');
c2_graph_off();

$manifestFile = __DIR__ . '/sp_hier_manifest.json';
$manifest = ['purpose' => 'Track C shape D (group + two branches)', 'database' => $guard['host'] . '/' . $guard['database'], 'tenants' => ['parent' => HQ, 'b1' => B1, 'b2' => B2],
    'profiles' => [], 'users' => [], 'departments' => [], 'delegates' => [], 'world' => [], 'crm' => ['organisations' => [], 'tickets' => []], 'created_at' => date('c')];
$session = [];

DB::transaction(function () use (&$manifest, &$session, $withWorld, $withCrm) {
    $names = [HQ => ['SP TEST GROUP HQ (delete me)', 'SPHQ'], B1 => ['SP TEST BRANCH 1 (delete me)', 'SPB1'], B2 => ['SP TEST BRANCH 2 (delete me)', 'SPB2']];
    foreach ($names as $id => [$name, $code]) {
        DB::table('school_setup')->insert(['id' => $id, 'SchoolName' => $name, 'ShortCode' => $code, 'syear' => '2025', 'created_at' => now(), 'updated_at' => now()]);
        c2_put('academic_year', ['sub_institute_id' => $id, 'syear' => '2025', 'title' => 'Academic Year 2025-2026', 'start_date' => '2025-04-01', 'end_date' => '2027-03-31', 'created_at' => now(), 'updated_at' => now()]);
    }
    // the link, through the production rule (depth two; throws a sentence on a violation)
    GroupAccess::attach(B1, HQ);
    GroupAccess::attach(B2, HQ);

    $profile = function (int $tenant, string $name, string $roleKey, string $scope) use (&$manifest): int {
        $id = c2_put('tbluserprofilemaster', ['parent_id' => null, 'name' => $name, 'description' => 'SP test role', 'sort_order' => 1, 'status' => 1, 'sub_institute_id' => $tenant, 'client_id' => null,
            'role_key' => $roleKey, 'data_scope' => $scope, 'is_system' => null, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['profiles'][$tenant . ':' . $name] = $id;

        return $id;
    };
    $p = [
        'HQ_admin' => $profile(HQ, 'Admin', 'administrator', 'organization'), 'HQ_emp' => $profile(HQ, 'Employee', 'employee', 'self'),
        'B1_admin' => $profile(B1, 'Admin', 'administrator', 'organization'), 'B1_head' => $profile(B1, 'Department head', 'department_head', 'organization'),
        'B1_emp' => $profile(B1, 'Employee', 'employee', 'self'), 'B1_plain' => $profile(B1, 'Employee (no rights)', 'employee', 'self'),
        'B2_admin' => $profile(B2, 'Admin', 'administrator', 'organization'), 'B2_head' => $profile(B2, 'Department head', 'department_head', 'organization'),
        'B2_emp' => $profile(B2, 'Employee', 'employee', 'self'), 'B2_plain' => $profile(B2, 'Employee (no rights)', 'employee', 'self'),
    ];
    $manifest['profile_ids'] = $p;

    $dept = function (int $tenant, string $name) use (&$manifest): int {
        $id = c2_put('hrms_departments', ['department' => $name, 'sub_institute_id' => $tenant, 'status' => 1, 'is_calculated' => 0, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['departments'][$tenant . ':' . $name] = $id;

        return $id;
    };
    $dOps = $dept(HQ, 'Group Operations');
    $dFin = $dept(HQ, 'Group Finance');
    $dHelp = $dept(B1, 'Helpdesk');
    $dImpl = $dept(B1, 'Implementation');
    $dCare = $dept(B2, 'Client Care');
    $dRoll = $dept(B2, 'Rollout');

    $orgName = [HQ => 'SP TEST GROUP HQ', B1 => 'SP TEST BRANCH 1', B2 => 'SP TEST BRANCH 2'];
    $person = function (string $key, int $tenant, int $profileId, string $roleKey, string $first, array $extra = []) use (&$manifest, &$session, $orgName): int {
        $id = c2_put('tbluser', $extra + [
            'user_name' => 'sp_c2_' . $key, 'email' => 'sp_c2_' . $key . '@sp-test.invalid', 'password' => Hash::make(bin2hex(random_bytes(12))), 'first_name' => $first, 'last_name' => 'SPTest',
            'sub_institute_id' => $tenant, 'user_profile_id' => $profileId, 'status' => 1, 'is_admin' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $manifest['users'][$key] = $id;
        $session[$key] = ['user_id' => $id, 'tenant' => $tenant, 'profile_id' => $profileId, 'role_key' => $roleKey, 'kind' => 'user', 'org_name' => $orgName[$tenant],
            'token' => c2_token(tbluserModel::findOrFail($id), 'sp-c2'), 'user_name' => 'sp_c2_' . $key, 'first_name' => $first, 'syear' => '2025'];

        return $id;
    };

    $dGa = $person('d_ga', HQ, $p['HQ_admin'], 'administrator', 'GroupAdminD', ['department_id' => $dOps]);
    $dPa = $person('d_pa', HQ, $p['HQ_admin'], 'administrator', 'ParentAdminD');
    $dPe = $person('d_pe', HQ, $p['HQ_emp'], 'employee', 'ParentEmpD', ['department_id' => $dFin]);

    $d1Admin = $person('d1_admin', B1, $p['B1_admin'], 'administrator', 'AdminD1');
    $d1Lead = $person('d1_lead', B1, $p['B1_head'], 'department_head', 'LeadD1', ['department_id' => $dHelp]);
    $d1Agent1 = $person('d1_agent1', B1, $p['B1_emp'], 'employee', 'Agent1D1', ['department_id' => $dHelp, 'reporting_manager_id' => $d1Lead]);
    $d1Agent2 = $person('d1_agent2', B1, $p['B1_emp'], 'employee', 'Agent2D1', ['department_id' => $dHelp, 'reporting_manager_id' => $d1Lead]);
    $person('d1_impl', B1, $p['B1_emp'], 'employee', 'ImplD1', ['department_id' => $dImpl]);
    $person('d1_plain', B1, $p['B1_plain'], 'employee', 'PlainD1');

    $d2Admin = $person('d2_admin', B2, $p['B2_admin'], 'administrator', 'AdminD2');
    $d2Lead = $person('d2_lead', B2, $p['B2_head'], 'department_head', 'LeadD2', ['department_id' => $dCare]);
    $d2Agent = $person('d2_agent', B2, $p['B2_emp'], 'employee', 'AgentD2', ['department_id' => $dCare, 'reporting_manager_id' => $d2Lead]);
    $person('d2_rollout', B2, $p['B2_emp'], 'employee', 'RolloutD2', ['department_id' => $dRoll]);
    $person('d2_plain', B2, $p['B2_plain'], 'employee', 'PlainD2');

    DB::table('hrms_departments')->where('id', $dOps)->update(['head_user_id' => $dGa]);
    DB::table('hrms_departments')->where('id', $dHelp)->update(['head_user_id' => $d1Lead]);
    DB::table('hrms_departments')->where('id', $dCare)->update(['head_user_id' => $d2Lead]);

    // rights copied from the real Admin (16) and Employee (3) profiles; the "plain" profiles get none on purpose
    foreach (['HQ_admin' => HQ, 'B1_admin' => B1, 'B2_admin' => B2] as $key => $tenant) {
        c2_copy_rights(C2_SOURCE_ADMIN_PROFILE, $p[$key], $tenant);
    }
    foreach (['HQ_emp' => HQ, 'B1_emp' => B1, 'B1_head' => B1, 'B2_emp' => B2, 'B2_head' => B2] as $key => $tenant) {
        c2_copy_rights(C2_SOURCE_EMPLOYEE_PROFILE, $p[$key], $tenant);
    }

    // authority: an explicit group_admins row (as group:demo-seed writes it), then the delegates through the real service (what POST /group/switch does)
    $grant = DB::table('group_admins')->insertGetId(['user_id' => $dGa, 'parent_sub_institute_id' => HQ, 'note' => 'sp_hier_seed (Track C shape D)', 'granted_by' => null, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $manifest['group_admin'] = ['user' => $dGa, 'grant_row' => $grant, 'parent' => HQ];
    $delegates = new GroupDelegates();
    $home = tbluserModel::findOrFail($dGa);
    foreach (['b1' => B1, 'b2' => B2] as $label => $tenant) {
        $child = GroupAccess::childOf(HQ, $tenant);
        if ($child === null) {
            throw new RuntimeException("branch $tenant is not a live branch of " . HQ);
        }
        $delegate = $delegates->forEntering($home, $child);
        [$plain, $tokenId] = $delegates->issueToken($delegate);
        $delegates->audit('enter', $dGa, HQ, $tenant, (int) $delegate->id, $tokenId, null);
        $manifest['delegates'][$label] = (int) $delegate->id;
        $session['d_ga_in_' . $label] = ['user_id' => (int) $delegate->id, 'tenant' => $tenant, 'profile_id' => (int) $delegate->user_profile_id, 'role_key' => 'administrator', 'kind' => 'delegate',
            'home_user_id' => $dGa, 'org_name' => $orgName[$tenant], 'token' => $plain, 'user_name' => (string) $delegate->user_name, 'first_name' => (string) $delegate->first_name, 'syear' => '2025'];
    }

    if ($withCrm) {
        $crm = &$manifest['crm'];
        $org = function (int $tenant, string $key, string $name, int $by) use (&$crm): int {
            $id = c2_put('crm_organizations', ['account_no' => 'SPH-' . $key, 'name' => $name, 'account_type' => 'Customer', 'industry' => 'Education', 'sub_institute_id' => $tenant, 'created_by' => $by,
                'assigned_to' => $by, 'created_at' => now(), 'updated_at' => now()]);
            $crm['organisations'][$key] = $id;

            return $id;
        };
        $ticket = function (int $tenant, string $key, string $title, ?int $org, string $priority, ?int $assignee, int $by) use (&$crm): int {
            $id = c2_put('crm_tickets', ['ticket_no' => 'TKT-SPH-' . $key, 'title' => $title, 'organization_id' => $org, 'status' => 'Open', 'priority' => $priority, 'severity' => 'Minor', 'category' => 'Implementation',
                'description' => 'Sentinel ticket for the Support Projects hierarchy pass.', 'assigned_to' => $assignee, 'sub_institute_id' => $tenant, 'created_by' => $by, 'created_at' => now(), 'updated_at' => now()]);
            $crm['tickets'][$key] = $id;

            return $id;
        };
        $hq1 = $org(HQ, 'HQ1', 'Organisation HQ1', $dPa);
        $ticket(HQ, 'HQ1', 'Group reporting lines are missing after the import', $hq1, 'Medium', null, $dPa);
        $b1a = $org(B1, 'B1A', 'Organisation B1-A', $d1Admin);
        $b1b = $org(B1, 'B1B', 'Organisation B1-B', $d1Admin);
        $ticket(B1, 'B1A', 'Branch switch says the delegate record is inconsistent', $b1a, 'High', null, $d1Admin);
        $ticket(B1, 'B1B', 'Placeholder e-mails need real values', $b1b, 'Medium', $d1Agent1, $d1Admin);
        $b2a = $org(B2, 'B2A', 'Organisation B2-A', $d2Admin);
        $b2b = $org(B2, 'B2B', 'Organisation B2-B', $d2Admin);
        $ticket(B2, 'B2A', 'Employee directory shows the wrong centre', $b2a, 'Low', null, $d2Admin);
        $ticket(B2, 'B2B', 'Welcome mail template needs the new logo', $b2b, 'Medium', $d2Agent, $d2Admin);
        unset($crm);
    }

    if ($withWorld) {
        $window = ['start_date' => '2026-12-01', 'due_date' => '2027-03-31'];
        $world = function (string $label, int $tenant, int $admin, int $giver, int $assignee, int $deptId, array $members) use (&$manifest, $window): void {
            $project = c2_put('task_management_projects', [
                'code' => 'SPH-' . strtoupper($label) . '-0001', 'name' => 'SP HIER ' . strtoupper($label) . ' Main Project', 'description' => 'Stand-in for the main project (sentinel, shape D).', 'department_id' => $deptId,
                'sponsor_id' => $admin, 'manager_id' => $giver, 'priority' => 'Medium', 'status' => 'IN PROGRESS', 'sub_institute_id' => $tenant, 'syear' => '2025', 'created_by' => $admin,
                'created_at' => now(), 'updated_at' => now(),
            ] + $window);
            c2_put('task_management_project_departments', ['project_id' => $project, 'department_id' => $deptId, 'is_primary' => 1, 'created_by' => $admin, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($members as $member) {
                c2_put('task_management_project_members', ['project_id' => $project, 'user_id' => $member, 'role' => 'MEMBER', 'created_by' => $admin, 'created_at' => now(), 'updated_at' => now()]);
            }
            $workstream = c2_put('task_management_workstreams', ['project_id' => $project, 'name' => 'Delivery', 'kind' => 'DELIVERY', 'status' => 'IN PROGRESS', 'sort_order' => 1, 'created_by' => $admin, 'created_at' => now(), 'updated_at' => now()] + $window);
            $w = ['project' => $project, 'workstream' => $workstream, 'tasks' => [], 'persona' => ['creator' => $admin, 'giver' => $giver, 'assignee' => $assignee]];
            $task = function (string $key, string $title, array $dates) use (&$w, $project, $workstream, $tenant, $admin, $giver, $assignee): void {
                $id = c2_put('task', ['task_title' => $title, 'task_description' => 'Sentinel task for the Support Projects hierarchy pass.', 'task_type' => 'Medium', 'status' => 'PENDING', 'task_allocated' => $giver,
                    'task_allocated_to' => $assignee, 'SYEAR' => '2025', 'sub_institute_id' => $tenant, 'created_by' => $admin, 'created_at' => now(), 'updated_at' => now()] + $dates);
                c2_put('task_management_project_tasks', ['project_id' => $project, 'workstream_id' => $workstream, 'task_id' => $id, 'created_by' => $admin, 'created_at' => now(), 'updated_at' => now()]);
                $w['tasks'][$key] = $id;
            };
            $tag = strtoupper($label);
            $task('due_only', "SP HIER $tag due only", ['task_date' => '2026-12-18']);
            $task('start_and_due', "SP HIER $tag start and due", ['planned_start_date' => '2026-12-16', 'task_date' => '2026-12-18']);
            $task('timed', "SP HIER $tag timed", ['task_date' => '2026-12-17', 'time_start' => '10:00:00', 'time_end' => '11:00:00']);
            $manifest['world'][$label] = $w;
        };
        $world('parent', HQ, $dPa, $dGa, $dPe, $dOps, [$dGa, $dPe]);
        $world('b1', B1, $d1Admin, $d1Lead, $d1Agent1, $dHelp, [$d1Lead, $d1Agent1, $d1Agent2]);
        $world('b2', B2, $d2Admin, $d2Lead, $d2Agent, $dCare, [$d2Lead, $d2Agent]);
    }
});

file_put_contents($sessionFile, json_encode($session, JSON_PRETTY_PRINT));
$manifest['session_file'] = str_replace('\\', '/', $sessionFile);
file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

echo json_encode(['status' => 'seeded', 'database' => $manifest['database'], 'tenants' => $manifest['tenants'], 'users' => $manifest['users'], 'delegates' => $manifest['delegates'],
    'departments' => $manifest['departments'], 'world' => array_map(fn ($w) => ['project' => $w['project'], 'tasks' => $w['tasks']], $manifest['world']), 'crm' => $manifest['crm'],
    'session_keys' => array_keys($session)], JSON_UNESCAPED_SLASHES) . "\n";
