<?php
/**
 * CONTROLLED TEST RECORDS for the end-to-end pass of the Process Builder (15 Dec 2026). Writes to the DEV database only (the app's own connection).
 *
 *   php docs/platform-services/process-builder/_evidence/e2e/sentinel_seed.php <session-file.json OUTSIDE the repository>
 *
 * Two throwaway organisations with sentinel ids 99401 ("A") and 99402 ("B"), each with its own roles, people, departments and rights and ONE Sanctum token per person
 * (3 hours). Both run on school year "2025", the way tenant 6 really does, so a task written with the calendar year ("2026") is invisible in My Tasks and a bug of that kind
 * fails visibly. Every row written here carries one of the two sentinel ids (or belongs to a row that does), so sentinel_cleanup.php removes exactly these rows and nothing
 * else. The other sessions' sentinels (99001/2, 99201/2, 99301/2, 99351/2) are not touched. Existing organisations, people and rights are only READ: the rights of Administrator
 * profile 16 and of Employee profile 3 are copied, never changed.
 *
 * Cast (A): admin; hr (view/add/edit on the HRMS module row); head (heads department D1, Department Management row); emp1, emp2 (D1, report to head; Employee rights);
 * viewer (Employee rights + VIEW ONLY on the Process builder row); plain (no rights at all). Cast (B): admin, emp.
 * The tokens go to the session file the caller names and are never printed. A manifest of ids (no secrets) is written beside this script.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

const A = 99401;
const B = 99402;
const SOURCE_ADMIN_PROFILE = 16;
const SOURCE_EMPLOYEE_PROFILE = 3;

$sessionFile = $argv[1] ?? null;
if (! $sessionFile) {
    fwrite(STDERR, "usage: php sentinel_seed.php <session-file.json outside the repo>\n");
    exit(2);
}
if (DB::connection()->getName() === 'live' || config('database.default') === 'live') {
    fwrite(STDERR, "refusing to run: this writes test organisations and belongs on dev only.\n");
    exit(2);
}
foreach (['school_setup' => 'id', 'tbluser' => 'sub_institute_id', 'tbluserprofilemaster' => 'sub_institute_id', 'department_processes' => 'sub_institute_id'] as $table => $column) {
    if (Schema::hasTable($table) && DB::table($table)->whereIn($column, [A, B])->exists()) {
        fwrite(STDERR, "refusing to run: rows for the sentinel organisations already exist in $table. Run sentinel_cleanup.php first.\n");
        exit(3);
    }
}

/** Insert only the columns this host really has (a migration is not a schema). */
function put(string $table, array $row): int
{
    $columns = array_flip(Schema::getColumnListing($table));

    return (int) DB::table($table)->insertGetId(array_intersect_key($row, $columns));
}

$manifest = ['organisations' => [A, B], 'profiles' => [], 'users' => [], 'departments' => [], 'created_at' => date('c')];
$session = [];

DB::transaction(function () use (&$manifest, &$session) {
    foreach ([A => 'PB TEST ORG A (delete me)', B => 'PB TEST ORG B (delete me)'] as $id => $name) {
        DB::table('school_setup')->insert(['id' => $id, 'SchoolName' => $name, 'syear' => '2025']);
        put('academic_year', ['sub_institute_id' => $id, 'syear' => '2025', 'title' => 'Academic Year 2025-2026', 'start_date' => '2025-04-01', 'end_date' => '2027-03-31', 'created_at' => now(), 'updated_at' => now()]);
    }

    $profile = function (int $tenant, string $name, ?string $roleKey, int $system, string $scope) use (&$manifest) {
        $id = put('tbluserprofilemaster', ['parent_id' => null, 'name' => $name, 'description' => 'PB test role', 'sort_order' => 1, 'status' => 1, 'sub_institute_id' => $tenant, 'client_id' => null, 'role_key' => $roleKey, 'is_system' => $system, 'scope' => $scope, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['profiles'][] = $id;

        return $id;
    };
    $p = [
        'A_admin' => $profile(A, 'Admin', 'administrator', 1, 'organization'),
        'A_hr' => $profile(A, 'HR', 'hr_manager', 1, 'organization'),
        'A_head' => $profile(A, 'Department head', 'department_head', 1, 'organization'),
        'A_emp' => $profile(A, 'Employee', 'employee', 1, 'self'),
        'A_viewer' => $profile(A, 'Employee (Process builder view only)', 'employee', 0, 'self'),
        'A_plain' => $profile(A, 'Employee (no rights)', 'employee', 0, 'self'),
        'B_admin' => $profile(B, 'Admin', 'administrator', 1, 'organization'),
        'B_emp' => $profile(B, 'Employee', 'employee', 1, 'self'),
    ];

    $dept = function (int $tenant, string $name) use (&$manifest) {
        $id = put('hrms_departments', ['department' => $name, 'sub_institute_id' => $tenant, 'status' => 1, 'is_calculated' => 0, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['departments'][$name] = $id;

        return $id;
    };
    $d1 = $dept(A, 'PB Dept A1');
    $d2 = $dept(A, 'PB Dept A2');
    $dB = $dept(B, 'PB Dept B1');

    $person = function (string $key, int $tenant, int $profileId, string $first, array $extra = []) use (&$manifest, &$session) {
        $plain = bin2hex(random_bytes(12));
        $id = put('tbluser', $extra + [
            'user_name' => 'pb_e2e_' . $key, 'email' => 'pb_e2e_' . $key . '@pb-test.invalid', 'password' => Hash::make($plain), 'first_name' => $first, 'last_name' => 'PBTest',
            'sub_institute_id' => $tenant, 'user_profile_id' => $profileId, 'status' => 1, 'is_admin' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $manifest['users'][$key] = $id;
        $user = tbluserModel::findOrFail($id);
        $token = $user->createToken('pb-e2e');
        DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update(['expires_at' => now()->addHours(3)]);
        $session[$key] = ['user_id' => $id, 'tenant' => $tenant, 'profile_id' => $profileId, 'token' => $token->plainTextToken, 'user_name' => 'pb_e2e_' . $key, 'first_name' => $first, 'syear' => '2025'];

        return $id;
    };

    $head = $person('a_head', A, $p['A_head'], 'HeadA', ['department_id' => $d1]);
    $person('a_admin', A, $p['A_admin'], 'AdminA');
    $person('a_hr', A, $p['A_hr'], 'HrA');
    $person('a_emp1', A, $p['A_emp'], 'Emp1A', ['department_id' => $d1, 'reporting_manager_id' => $head, 'employee_id' => $head]);
    $person('a_emp2', A, $p['A_emp'], 'Emp2A', ['department_id' => $d1, 'reporting_manager_id' => $head, 'employee_id' => $head]);
    $person('a_viewer', A, $p['A_viewer'], 'ViewerA', ['department_id' => $d2]);
    $person('a_plain', A, $p['A_plain'], 'PlainA');
    $person('b_admin', B, $p['B_admin'], 'AdminB');
    $person('b_emp', B, $p['B_emp'], 'EmpB', ['department_id' => $dB]);
    if (Schema::hasColumn('hrms_departments', 'head_user_id')) {
        DB::table('hrms_departments')->where('id', $d1)->update(['head_user_id' => $head]);
    }

    $copyRights = function (int $sourceProfile, int $targetProfile, int $tenant) {
        $rows = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $sourceProfile)->get(['menu_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile']);
        foreach ($rows as $row) {
            DB::table('tblgroupwise_rights_g2g')->insert((array) $row + ['profile_id' => $targetProfile, 'sub_institute_id' => (string) $tenant, 'created_at' => now()]);
        }
    };
    $grant = function (int $profileId, int $tenant, int $menuId, array $actions) {
        $row = ['profile_id' => $profileId, 'menu_id' => $menuId, 'can_view' => 0, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => (string) $tenant, 'created_at' => now()];
        foreach ($actions as $a) {
            $row["can_$a"] = 1;
        }
        DB::table('tblgroupwise_rights_g2g')->updateOrInsert(['profile_id' => $profileId, 'menu_id' => $menuId], $row);
    };

    foreach ([[$p['A_admin'], A], [$p['B_admin'], B]] as [$profileId, $tenant]) {
        $copyRights(SOURCE_ADMIN_PROFILE, $profileId, $tenant);
    }
    foreach ([[$p['A_emp'], A], [$p['A_head'], A], [$p['A_hr'], A], [$p['A_viewer'], A], [$p['B_emp'], B]] as [$profileId, $tenant]) {
        $copyRights(SOURCE_EMPLOYEE_PROFILE, $profileId, $tenant);
    }

    $platformRows = DB::table('tblmenumaster_g2g')->where('access_link', 'like', '/platform-services/workflow?module=%')->pluck('id', 'access_link')->all();
    $pbRow = (int) DB::table('tblmenumaster_g2g')->where('access_link', '/platform-services/add-process')->value('id');
    $deptRow = (int) DB::table('tblmenumaster_g2g')->where('access_link', 'like', '%/department-management')->value('id');
    $manifest['process_builder_menu_id'] = $pbRow;
    $manifest['department_management_menu_id'] = $deptRow;

    foreach ([[$p['A_admin'], A], [$p['B_admin'], B]] as [$profileId, $tenant]) {
        foreach ($platformRows as $menuId) {
            $grant($profileId, $tenant, (int) $menuId, ['view', 'add', 'edit', 'delete']);
        }
        if ($pbRow) {
            $grant($profileId, $tenant, $pbRow, ['view', 'add', 'edit', 'delete']);
        }
        if ($deptRow) {
            $grant($profileId, $tenant, $deptRow, ['view', 'add', 'edit', 'delete']);
        }
    }
    // HR: the HRMS module row (view, add, edit; no delete). The head: Department Management (view, add, edit). The viewer: the Process builder row, VIEW ONLY.
    if (isset($platformRows['/platform-services/workflow?module=hrms'])) {
        $grant($p['A_hr'], A, (int) $platformRows['/platform-services/workflow?module=hrms'], ['view', 'add', 'edit']);
    }
    if ($deptRow) {
        $grant($p['A_head'], A, $deptRow, ['view', 'add', 'edit']);
    }
    if ($pbRow) {
        $grant($p['A_viewer'], A, $pbRow, ['view']);
    }

    $manifest['profile_ids'] = $p;
});

file_put_contents($sessionFile, json_encode($session, JSON_PRETTY_PRINT));
file_put_contents(__DIR__ . '/sentinel_manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));

echo json_encode(['status' => 'seeded', 'organisations' => [A, B], 'profiles' => $manifest['profile_ids'], 'users' => $manifest['users'], 'departments' => $manifest['departments'],
    'process_builder_menu_id' => $manifest['process_builder_menu_id'], 'department_management_menu_id' => $manifest['department_management_menu_id']]) . "\n";
