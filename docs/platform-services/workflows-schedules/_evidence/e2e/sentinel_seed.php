<?php
/**
 * CONTROLLED TEST RECORDS for the end-to-end pass of Workflows and Schedules (14 Dec 2026). Writes to the DEV database only (the app's own connection).
 *
 *   php Docs/platform-services/workflows-schedules/_evidence/e2e/sentinel_seed.php <session-file.json OUTSIDE the repository>
 *
 * Two throwaway organisations with sentinel ids 99201 ("A") and 99202 ("B"), each with its own roles, people, departments and rights, and one Sanctum token per
 * person (3 hours). Every row written here carries one of the two sentinel organisation ids, or belongs to a row that does, so sentinel_cleanup.php removes exactly
 * these rows and nothing else. The other session's sentinels (99001, 99002) are not touched. Existing organisations, people and rights are only ever READ (the
 * Administrator rights of profile 16 are copied, never changed).
 *
 * The cast (A): admin, hr, head (heads department D1), emp1 and emp2 (D1, report to head), emp3 (D2, no manager), off (D1, switched off), plain (no rights at all).
 * (B): admin, emp. The tokens go to the session file the caller names and are never printed. A manifest of ids (no secrets) is written beside this script.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

const A = 99201;
const B = 99202;
const SOURCE_ADMIN_PROFILE = 16;

$sessionFile = $argv[1] ?? null;
if (! $sessionFile) {
    fwrite(STDERR, "usage: php sentinel_seed.php <session-file.json outside the repo>\n");
    exit(2);
}
foreach (['school_setup' => 'id', 'tbluser' => 'sub_institute_id', 'tbluserprofilemaster' => 'sub_institute_id', 'g2g_automation' => 'sub_institute_id'] as $table => $column) {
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

$tables = ['school_setup', 'tbluser', 'tbluserprofilemaster', 'tblgroupwise_rights_g2g', 'personal_access_tokens', 'academic_year', 'hrms_departments', 'tenant_setting', 'g2g_event', 'g2g_event_delivery', 'g2g_notification', 'task', 'task_management_idempotency_keys', 'g2g_automation', 'g2g_automation_version', 'g2g_automation_schedule', 'g2g_automation_run', 'g2g_automation_run_step', 'g2g_automation_heartbeat', 'lms_course_enroll', 'sub_std_map'];
$before = [];
foreach ($tables as $t) {
    if (Schema::hasTable($t)) {
        $before[$t] = DB::table($t)->count();
    }
}

$manifest = ['organisations' => [A, B], 'profiles' => [], 'users' => [], 'departments' => [], 'counts_before' => $before, 'created_at' => date('c')];
$session = [];

DB::transaction(function () use (&$manifest, &$session) {
    foreach ([A => 'WF TEST ORG A (delete me)', B => 'WF TEST ORG B (delete me)'] as $id => $name) {
        DB::table('school_setup')->insert(['id' => $id, 'SchoolName' => $name]);
        put('academic_year', ['sub_institute_id' => $id, 'syear' => '2026', 'title' => '2026', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'created_at' => now(), 'updated_at' => now()]);
    }

    $profile = function (int $tenant, string $name, ?string $roleKey, int $system, string $scope) use (&$manifest) {
        $id = put('tbluserprofilemaster', ['parent_id' => null, 'name' => $name, 'description' => 'WF test role', 'sort_order' => 1, 'status' => 1, 'sub_institute_id' => $tenant, 'client_id' => null, 'role_key' => $roleKey, 'is_system' => $system, 'data_scope' => $scope, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['profiles'][] = $id;

        return $id;
    };
    $p = [
        'A_admin' => $profile(A, 'Admin', 'administrator', 1, 'organization'),
        'A_hr' => $profile(A, 'HR', 'hr_manager', 1, 'organization'),
        'A_head' => $profile(A, 'Department head', 'department_head', 1, 'organization'),
        'A_emp' => $profile(A, 'Employee', 'employee', 1, 'self'),
        'A_plain' => $profile(A, 'Employee (no rights)', 'employee', 0, 'self'),
        'B_admin' => $profile(B, 'Admin', 'administrator', 1, 'organization'),
        'B_emp' => $profile(B, 'Employee', 'employee', 1, 'self'),
    ];

    $dept = function (int $tenant, string $name) use (&$manifest) {
        $id = put('hrms_departments', ['department' => $name, 'sub_institute_id' => $tenant, 'status' => 1, 'is_calculated' => 0, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['departments'][$name] = $id;

        return $id;
    };
    $d1 = $dept(A, 'WF Dept A1');
    $d2 = $dept(A, 'WF Dept A2');
    $dB = $dept(B, 'WF Dept B1');

    $person = function (string $key, int $tenant, int $profileId, string $first, array $extra = []) use (&$manifest, &$session) {
        $plain = bin2hex(random_bytes(12));
        $id = put('tbluser', $extra + [
            'user_name' => 'wf_e2e_' . $key, 'email' => 'wf_e2e_' . $key . '@wf-test.invalid', 'password' => Hash::make($plain), 'first_name' => $first, 'last_name' => 'WFTest',
            'sub_institute_id' => $tenant, 'user_profile_id' => $profileId, 'status' => 1, 'is_admin' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $manifest['users'][$key] = $id;
        $user = tbluserModel::findOrFail($id);
        $token = $user->createToken('wf-e2e');
        DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update(['expires_at' => now()->addHours(3)]);
        $session[$key] = ['user_id' => $id, 'tenant' => $tenant, 'profile_id' => $profileId, 'token' => $token->plainTextToken, 'user_name' => 'wf_e2e_' . $key, 'first_name' => $first];

        return $id;
    };

    $head = $person('a_head', A, $p['A_head'], 'HeadA', ['department_id' => $d1]);
    $person('a_admin', A, $p['A_admin'], 'AdminA');
    $person('a_hr', A, $p['A_hr'], 'HrA');
    $person('a_emp1', A, $p['A_emp'], 'Emp1A', ['department_id' => $d1, 'reporting_manager_id' => $head]);
    $person('a_emp2', A, $p['A_emp'], 'Emp2A', ['department_id' => $d1, 'reporting_manager_id' => $head]);
    $person('a_emp3', A, $p['A_emp'], 'Emp3A', ['department_id' => $d2]);
    $person('a_off', A, $p['A_emp'], 'OffA', ['department_id' => $d1, 'reporting_manager_id' => $head, 'status' => 0]);
    $person('a_plain', A, $p['A_plain'], 'PlainA');
    $person('b_admin', B, $p['B_admin'], 'AdminB');
    $person('b_emp', B, $p['B_emp'], 'EmpB', ['department_id' => $dB]);
    if (Schema::hasColumn('hrms_departments', 'head_user_id')) {
        DB::table('hrms_departments')->where('id', $d1)->update(['head_user_id' => $head]);
    }

    // The administrators get a COPY of an existing Administrator's rights (the source is only read) and every Platform Services row explicitly, so the pass does not
    // depend on what profile 16 happens to hold.
    $source = DB::table('tblgroupwise_rights_g2g')->where('profile_id', SOURCE_ADMIN_PROFILE)->get(['menu_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile']);
    foreach ([[$p['A_admin'], A], [$p['B_admin'], B]] as [$profileId, $tenant]) {
        foreach ($source as $row) {
            DB::table('tblgroupwise_rights_g2g')->insert((array) $row + ['profile_id' => $profileId, 'sub_institute_id' => (string) $tenant, 'created_at' => now()]);
        }
    }
    $platformRows = DB::table('tblmenumaster_g2g')->where('access_link', 'like', '/platform-services/workflow?module=%')->pluck('id', 'access_link')->all();
    $mine = (int) DB::table('tblmenumaster_g2g')->where('access_link', '/platform-services/my-workflows')->value('id');
    $manifest['my_workflows_menu_id'] = $mine;
    $grant = function (int $profileId, int $tenant, int $menuId, array $actions) {
        $row = ['profile_id' => $profileId, 'menu_id' => $menuId, 'can_view' => 0, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => (string) $tenant, 'created_at' => now()];
        foreach ($actions as $a) {
            $row["can_$a"] = 1;
        }
        DB::table('tblgroupwise_rights_g2g')->updateOrInsert(['profile_id' => $profileId, 'menu_id' => $menuId], $row);
    };
    foreach ([[$p['A_admin'], A], [$p['B_admin'], B]] as [$profileId, $tenant]) {
        foreach ($platformRows as $menuId) {
            $grant($profileId, $tenant, (int) $menuId, ['view', 'add', 'edit', 'delete']);
        }
        if ($mine) {
            $grant($profileId, $tenant, $mine, ['view', 'add', 'edit', 'delete']);
        }
    }
    // HR: view, add, edit on the Learning, HR and Capability module rows (no delete). The department head and the ordinary employees: the personal right only.
    foreach (['hrms', 'lms', 'competency'] as $module) {
        if (isset($platformRows['/platform-services/workflow?module=' . $module])) {
            $grant($p['A_hr'], A, (int) $platformRows['/platform-services/workflow?module=' . $module], ['view', 'add', 'edit']);
        }
    }
    if ($mine) {
        foreach ([[$p['A_head'], A], [$p['A_emp'], A], [$p['B_emp'], B]] as [$profileId, $tenant]) {
            $grant($profileId, $tenant, $mine, ['view', 'add', 'edit', 'delete']);
        }
    }

    $manifest['profile_ids'] = $p;
});

file_put_contents($sessionFile, json_encode($session, JSON_PRETTY_PRINT));
file_put_contents(__DIR__ . '/sentinel_manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));

echo json_encode(['status' => 'seeded', 'organisations' => [A, B], 'profiles' => $manifest['profile_ids'], 'users' => $manifest['users'], 'departments' => $manifest['departments'], 'my_workflows_menu_id' => $manifest['my_workflows_menu_id'], 'session_file' => $sessionFile], JSON_PRETTY_PRINT), "\n";
