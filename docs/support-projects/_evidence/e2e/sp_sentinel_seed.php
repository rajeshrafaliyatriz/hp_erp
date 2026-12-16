<?php
/**
 * CONTROLLED TEST RECORDS for the Support Projects end-to-end passes (15 Dec 2026). Writes to the DEV database only (the app's own connection).
 *
 *   php Docs/support-projects/_evidence/e2e/sp_sentinel_seed.php <session-file.json OUTSIDE the repository> [--no-world]
 *
 * Three throwaway organisations with sentinel ids, each shaped differently on purpose (the point is that no code may care how a tenant names its departments):
 *   99601 "A"  a department literally called Customer Support (head: a_lead), plus Sales and Development
 *   99602 "B"  no department called Support at all: Customer Success (head: b_lead) and Engineering
 *   99603 "C"  a flat company: NO departments, every person has department_id NULL
 * All three run on school year "2025", the way tenant 6 really does (a task written with the calendar year "2026" is invisible in My Tasks, so a bug of that kind fails visibly).
 * Every row written here carries a sentinel id (or belongs to a row that does), so sp_sentinel_cleanup.php removes exactly these rows and nothing else. The other sessions' sentinels
 * (99001/2, 99201/2, 99301/2, 99351/2, 99401/2, 99501-99504) are not touched. Existing organisations, people and rights are only READ: the rights of Administrator profile 16 and
 * of Employee profile 3 are copied, never changed.
 *
 * Cast: A: a_admin, a_lead (heads Customer Support), a_agent1, a_agent2 (Customer Support, report to a_lead), a_sales, a_dev, a_plain (no rights at all).
 *       B: b_admin, b_lead (heads Customer Success), b_agent, b_eng.   C: c_admin, c_emp1, c_emp2.
 * World (unless --no-world): in A, one "main" project with one workstream, three tasks for a_agent1 (due only / start and due / timed), all filed in it.
 * The tokens go to the session file the caller names (3 hours) and are never printed. A manifest of ids (no secrets) is written beside this script.
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

const A = 99601;
const B = 99602;
const C = 99603;
const SOURCE_ADMIN_PROFILE = 16;
const SOURCE_EMPLOYEE_PROFILE = 3;

$sessionFile = $argv[1] ?? null;
$withWorld = ! in_array('--no-world', $argv, true);
if (! $sessionFile) {
    fwrite(STDERR, "usage: php sp_sentinel_seed.php <session-file.json outside the repo> [--no-world]\n");
    exit(2);
}
if (DB::connection()->getName() === 'live' || config('database.default') === 'live') {
    fwrite(STDERR, "refusing to run: this writes test organisations and belongs on dev only.\n");
    exit(2);
}
foreach (['school_setup' => 'id', 'tbluser' => 'sub_institute_id', 'tbluserprofilemaster' => 'sub_institute_id', 'task_management_projects' => 'sub_institute_id'] as $table => $column) {
    if (Schema::hasTable($table) && DB::table($table)->whereIn($column, [A, B, C])->exists()) {
        fwrite(STDERR, "refusing to run: rows for the sentinel organisations already exist in $table. Run sp_sentinel_cleanup.php first.\n");
        exit(3);
    }
}

/** Insert only the columns this host really has (a migration is not a schema). */
function put(string $table, array $row): int
{
    $columns = array_flip(Schema::getColumnListing($table));

    return (int) DB::table($table)->insertGetId(array_intersect_key($row, $columns));
}

$manifest = ['organisations' => [A, B, C], 'profiles' => [], 'users' => [], 'departments' => [], 'world' => [], 'created_at' => date('c')];
$session = [];

DB::transaction(function () use (&$manifest, &$session, $withWorld) {
    foreach ([A => 'SP TEST ORG A (delete me)', B => 'SP TEST ORG B (delete me)', C => 'SP TEST ORG C (delete me)'] as $id => $name) {
        DB::table('school_setup')->insert(['id' => $id, 'SchoolName' => $name, 'syear' => '2025']);
        put('academic_year', ['sub_institute_id' => $id, 'syear' => '2025', 'title' => 'Academic Year 2025-2026', 'start_date' => '2025-04-01', 'end_date' => '2027-03-31', 'created_at' => now(), 'updated_at' => now()]);
    }

    $profile = function (int $tenant, string $name, string $roleKey, string $scope) use (&$manifest) {
        $id = put('tbluserprofilemaster', ['parent_id' => null, 'name' => $name, 'description' => 'SP test role', 'sort_order' => 1, 'status' => 1, 'sub_institute_id' => $tenant, 'client_id' => null, 'role_key' => $roleKey, 'data_scope' => $scope, 'is_system' => null, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['profiles'][] = $id;

        return $id;
    };
    $p = [
        'A_admin' => $profile(A, 'Admin', 'administrator', 'organization'),
        'A_head' => $profile(A, 'Department head', 'department_head', 'organization'),
        'A_emp' => $profile(A, 'Employee', 'employee', 'self'),
        'A_plain' => $profile(A, 'Employee (no rights)', 'employee', 'self'),
        'B_admin' => $profile(B, 'Admin', 'administrator', 'organization'),
        'B_head' => $profile(B, 'Department head', 'department_head', 'organization'),
        'B_emp' => $profile(B, 'Employee', 'employee', 'self'),
        'C_admin' => $profile(C, 'Admin', 'administrator', 'organization'),
        'C_emp' => $profile(C, 'Employee', 'employee', 'self'),
    ];

    $dept = function (int $tenant, string $name) use (&$manifest) {
        $id = put('hrms_departments', ['department' => $name, 'sub_institute_id' => $tenant, 'status' => 1, 'is_calculated' => 0, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['departments'][$tenant . ':' . $name] = $id;

        return $id;
    };
    $dSupport = $dept(A, 'Customer Support');
    $dSales = $dept(A, 'Sales');
    $dDev = $dept(A, 'Development');
    $dSuccess = $dept(B, 'Customer Success');
    $dEng = $dept(B, 'Engineering');

    $person = function (string $key, int $tenant, int $profileId, string $first, array $extra = []) use (&$manifest, &$session) {
        $plain = bin2hex(random_bytes(12));
        $id = put('tbluser', $extra + [
            'user_name' => 'sp_e2e_' . $key, 'email' => 'sp_e2e_' . $key . '@sp-test.invalid', 'password' => Hash::make($plain), 'first_name' => $first, 'last_name' => 'SPTest',
            'sub_institute_id' => $tenant, 'user_profile_id' => $profileId, 'status' => 1, 'is_admin' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $manifest['users'][$key] = $id;
        $user = tbluserModel::findOrFail($id);
        $token = $user->createToken('sp-e2e');
        DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update(['expires_at' => now()->addHours(3)]);
        $session[$key] = ['user_id' => $id, 'tenant' => $tenant, 'profile_id' => $profileId, 'token' => $token->plainTextToken, 'user_name' => 'sp_e2e_' . $key, 'first_name' => $first, 'syear' => '2025'];

        return $id;
    };

    $aAdmin = $person('a_admin', A, $p['A_admin'], 'AdminA');
    $aLead = $person('a_lead', A, $p['A_head'], 'LeadA', ['department_id' => $dSupport]);
    $aAgent1 = $person('a_agent1', A, $p['A_emp'], 'Agent1A', ['department_id' => $dSupport, 'reporting_manager_id' => $aLead]);
    $aAgent2 = $person('a_agent2', A, $p['A_emp'], 'Agent2A', ['department_id' => $dSupport, 'reporting_manager_id' => $aLead]);
    $person('a_sales', A, $p['A_emp'], 'SalesA', ['department_id' => $dSales]);
    $person('a_dev', A, $p['A_emp'], 'DevA', ['department_id' => $dDev]);
    $person('a_plain', A, $p['A_plain'], 'PlainA');
    $person('b_admin', B, $p['B_admin'], 'AdminB');
    $bLead = $person('b_lead', B, $p['B_head'], 'LeadB', ['department_id' => $dSuccess]);
    $person('b_agent', B, $p['B_emp'], 'AgentB', ['department_id' => $dSuccess, 'reporting_manager_id' => $bLead]);
    $person('b_eng', B, $p['B_emp'], 'EngB', ['department_id' => $dEng]);
    $person('c_admin', C, $p['C_admin'], 'AdminC');
    $person('c_emp1', C, $p['C_emp'], 'Emp1C');
    $person('c_emp2', C, $p['C_emp'], 'Emp2C');
    if (Schema::hasColumn('hrms_departments', 'head_user_id')) {
        DB::table('hrms_departments')->where('id', $dSupport)->update(['head_user_id' => $aLead]);
        DB::table('hrms_departments')->where('id', $dSuccess)->update(['head_user_id' => $bLead]);
    }

    $copyRights = function (int $sourceProfile, int $targetProfile, int $tenant) {
        $rows = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $sourceProfile)->get(['menu_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile']);
        foreach ($rows as $row) {
            DB::table('tblgroupwise_rights_g2g')->insert((array) $row + ['profile_id' => $targetProfile, 'sub_institute_id' => (string) $tenant, 'created_at' => now()]);
        }
    };
    foreach ([[$p['A_admin'], A], [$p['B_admin'], B], [$p['C_admin'], C]] as [$profileId, $tenant]) {
        $copyRights(SOURCE_ADMIN_PROFILE, $profileId, $tenant);
    }
    foreach ([[$p['A_emp'], A], [$p['A_head'], A], [$p['B_emp'], B], [$p['B_head'], B], [$p['C_emp'], C]] as [$profileId, $tenant]) {
        $copyRights(SOURCE_EMPLOYEE_PROFILE, $profileId, $tenant);
    }
    // a_plain (profile A_plain) is given NO rights on purpose.

    if ($withWorld) {
        $window = ['start_date' => '2026-12-01', 'due_date' => '2027-03-31'];
        $project = put('task_management_projects', [
            'code' => 'SPT-A-0001', 'name' => 'SP TEST Main Project', 'description' => 'Stand-in for the G2G main project (sentinel).', 'department_id' => $dSupport, 'sponsor_id' => $aAdmin,
            'manager_id' => $aLead, 'priority' => 'Medium', 'status' => 'IN PROGRESS', 'sub_institute_id' => A, 'syear' => '2025', 'created_by' => $aAdmin, 'created_at' => now(), 'updated_at' => now(),
        ] + $window);
        put('task_management_project_departments', ['project_id' => $project, 'department_id' => $dSupport, 'is_primary' => 1, 'created_by' => $aAdmin, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$aLead, $aAgent1, $aAgent2] as $member) {
            put('task_management_project_members', ['project_id' => $project, 'user_id' => $member, 'role' => 'MEMBER', 'created_by' => $aAdmin, 'created_at' => now(), 'updated_at' => now()]);
        }
        $workstream = put('task_management_workstreams', ['project_id' => $project, 'name' => 'Delivery', 'kind' => 'DELIVERY', 'status' => 'IN PROGRESS', 'sort_order' => 1, 'created_by' => $aAdmin, 'created_at' => now(), 'updated_at' => now()] + $window);
        $manifest['world'] = ['project' => $project, 'workstream' => $workstream, 'tasks' => []];

        $task = function (string $key, string $title, array $dates) use (&$manifest, $project, $workstream, $aLead, $aAgent1, $aAdmin) {
            $id = put('task', [
                'task_title' => $title, 'task_description' => 'Sentinel task for the Support Projects pass.', 'task_type' => 'Medium', 'status' => 'PENDING', 'task_allocated' => $aLead, 'task_allocated_to' => $aAgent1,
                'SYEAR' => '2025', 'sub_institute_id' => A, 'created_by' => $aAdmin, 'created_at' => now(), 'updated_at' => now(),
            ] + $dates);
            put('task_management_project_tasks', ['project_id' => $project, 'workstream_id' => $workstream, 'task_id' => $id, 'created_by' => $aAdmin, 'created_at' => now(), 'updated_at' => now()]);
            $manifest['world']['tasks'][$key] = $id;
        };
        $task('due_only', 'SP CHAR due only', ['task_date' => '2026-12-18']);
        $task('start_and_due', 'SP CHAR start and due', ['planned_start_date' => '2026-12-16', 'task_date' => '2026-12-18']);
        $task('timed', 'SP CHAR timed', ['task_date' => '2026-12-17', 'time_start' => '10:00:00', 'time_end' => '11:00:00']);
    }

    $manifest['profile_ids'] = $p;
});

file_put_contents($sessionFile, json_encode($session, JSON_PRETTY_PRINT));
file_put_contents(__DIR__ . '/sp_sentinel_manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));

echo json_encode(['status' => 'seeded', 'organisations' => [A, B, C], 'profiles' => $manifest['profile_ids'], 'users' => $manifest['users'], 'departments' => $manifest['departments'], 'world' => $manifest['world']]) . "\n";
