<?php
/**
 * CONTROLLED TEST RECORDS for the browser pass of the Roles and Permissions review (14 Dec 2026). Writes to the DEV database (the app's own connection, 202.47.117.220).
 *
 *   php Docs/platform-services/roles-permissions/_evidence/rp_e2e_seed.php <session-file.json>
 *
 * Creates TWO throwaway organisations with sentinel ids 99001 ("A") and 99002 ("B"), each with its own roles, a few people and rights, and mints a Sanctum token per person.
 * Nothing that already exists is read for writing or changed: every row written here carries one of the two sentinel organisation ids (or belongs to a row that does), so
 * rp_e2e_cleanup.php removes exactly these rows and nothing else. Existing organisations, people and permissions are untouched.
 *
 * The tokens go to the session file the caller names (keep it OUTSIDE the repository) and are never printed. A manifest of ids (no secrets) is written beside this script.
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

const A = 99001;
const B = 99002;
const SOURCE_ADMIN_PROFILE = 16;   // an existing Administrator profile whose rights rows are COPIED (read only) as the test administrators' rights

$sessionFile = $argv[1] ?? null;
if (!$sessionFile) {
    fwrite(STDERR, "usage: php rp_e2e_seed.php <session-file.json outside the repo>\n");
    exit(2);
}

foreach (['school_setup' => 'id', 'tbluser' => 'sub_institute_id', 'tbluserprofilemaster' => 'sub_institute_id'] as $table => $column) {
    if (DB::table($table)->whereIn($column, [A, B])->exists()) {
        fwrite(STDERR, "refusing to run: rows for the sentinel organisations already exist in $table. Run rp_e2e_cleanup.php first.\n");
        exit(3);
    }
}

/** Insert only the columns this host really has (a migration is not a schema). */
function put(string $table, array $row): int
{
    $columns = array_flip(Schema::getColumnListing($table));

    return (int) DB::table($table)->insertGetId(array_intersect_key($row, $columns));
}

$before = [];
foreach (['school_setup', 'tbluser', 'tbluserprofilemaster', 'tblgroupwise_rights_g2g', 'personal_access_tokens', 'academic_year', 'g2g_event', 'g2g_event_delivery', 'g2g_audit_log', 'tenant_setting', 'menu_right_shadow_log'] as $t) {
    if (Schema::hasTable($t)) {
        $before[$t] = DB::table($t)->count();
    }
}

$manifest = ['organisations' => [A, B], 'profiles' => [], 'users' => [], 'counts_before' => $before, 'created_at' => date('c')];
$session = [];

DB::transaction(function () use (&$manifest, &$session) {
    foreach ([A => 'RP TEST ORG A (delete me)', B => 'RP TEST ORG B (delete me)'] as $id => $name) {
        DB::table('school_setup')->insert(['id' => $id, 'SchoolName' => $name]);
        put('academic_year', ['sub_institute_id' => $id, 'syear' => '2026', 'title' => '2026', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'created_at' => now(), 'updated_at' => now()]);
    }

    $profile = function (int $tenant, string $name, ?string $roleKey, int $system, string $scope) use (&$manifest) {
        $id = put('tbluserprofilemaster', ['parent_id' => null, 'name' => $name, 'description' => 'RP test role', 'sort_order' => 1, 'status' => 1, 'sub_institute_id' => $tenant, 'client_id' => null, 'role_key' => $roleKey, 'is_system' => $system, 'data_scope' => $scope, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['profiles'][] = $id;

        return $id;
    };

    $p = [
        'A_admin' => $profile(A, 'Admin', 'administrator', 1, 'organization'),
        'A_hr' => $profile(A, 'HR', 'hr_manager', 1, 'organization'),
        'A_employee' => $profile(A, 'Employee', 'employee', 1, 'self'),
        'A_custom' => $profile(A, 'RP Custom Role', null, 0, 'self'),
        'A_inuse' => $profile(A, 'RP In Use Role', null, 0, 'self'),
        'B_admin' => $profile(B, 'Admin', 'administrator', 1, 'organization'),
        'B_employee' => $profile(B, 'Employee', 'employee', 1, 'self'),
    ];

    $person = function (string $key, int $tenant, int $profileId, string $first) use (&$manifest, &$session) {
        $plain = bin2hex(random_bytes(12));
        $id = put('tbluser', [
            'user_name' => 'rp_e2e_' . $key, 'email' => 'rp_e2e_' . $key . '@rp-test.invalid', 'password' => Hash::make($plain),
            'first_name' => $first, 'last_name' => 'RPTest', 'sub_institute_id' => $tenant, 'user_profile_id' => $profileId,
            'status' => 1, 'is_admin' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $manifest['users'][$key] = $id;
        $user = tbluserModel::findOrFail($id);
        $token = $user->createToken('rp-e2e');
        DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update(['expires_at' => now()->addHours(3)]);
        $session[$key] = ['user_id' => $id, 'tenant' => $tenant, 'profile_id' => $profileId, 'token' => $token->plainTextToken, 'user_name' => 'rp_e2e_' . $key, 'first_name' => $first];
    };

    $person('a_admin', A, $p['A_admin'], 'AdminA');
    $person('a_hr', A, $p['A_hr'], 'HrA');
    $person('a_employee', A, $p['A_employee'], 'EmployeeA');
    $person('a_inuse', A, $p['A_inuse'], 'InUseA');
    $person('b_admin', B, $p['B_admin'], 'AdminB');
    $person('b_employee', B, $p['B_employee'], 'EmployeeB');

    // The administrators of both organisations get a COPY of an existing Administrator's rights (the source is only read).
    $source = DB::table('tblgroupwise_rights_g2g')->where('profile_id', SOURCE_ADMIN_PROFILE)->get(['menu_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile']);
    foreach ([[$p['A_admin'], A], [$p['B_admin'], B]] as [$profileId, $tenant]) {
        foreach ($source as $row) {
            DB::table('tblgroupwise_rights_g2g')->insert((array) $row + ['profile_id' => $profileId, 'sub_institute_id' => (string) $tenant, 'created_at' => now()]);
        }
    }

    // The employee and HR roles of A: a small menu each, plus one right on a HIDDEN menu (status 0) for the Employee role - the right a save must not wipe.
    $listed = DB::table('tblmenumaster_g2g')->where('status', 1)->whereNull('deleted_at')->orderBy('id')->limit(6)->pluck('id')->all();
    $hidden = (int) DB::table('tblmenumaster_g2g')->where('status', 0)->whereNull('deleted_at')->orderBy('id')->value('id');
    $manifest['hidden_menu_id'] = $hidden;
    foreach ($listed as $menu) {
        foreach ([$p['A_employee'], $p['A_hr'], $p['B_employee']] as $profileId) {
            DB::table('tblgroupwise_rights_g2g')->insert(['profile_id' => $profileId, 'menu_id' => $menu, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => (string) (in_array($profileId, [$p['B_employee']], true) ? B : A), 'created_at' => now()]);
        }
    }
    DB::table('tblgroupwise_rights_g2g')->insert(['profile_id' => $p['A_employee'], 'menu_id' => $hidden, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => (string) A, 'created_at' => now()]);

    $manifest['profile_ids'] = $p;
});

file_put_contents($sessionFile, json_encode($session, JSON_PRETTY_PRINT));
file_put_contents(__DIR__ . '/rp_e2e_manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));

echo json_encode(['status' => 'seeded', 'organisations' => [A, B], 'profiles' => $manifest['profile_ids'], 'users' => $manifest['users'], 'hidden_menu_id' => $manifest['hidden_menu_id'], 'session_file' => $sessionFile], JSON_PRETTY_PRINT), "\n";
