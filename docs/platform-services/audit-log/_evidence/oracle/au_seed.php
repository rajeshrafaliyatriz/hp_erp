<?php
/**
 * CONTROLLED TEST RECORDS for the Audit Log work (14 Dec 2026). Writes to the DEV database only (the app's own connection).
 *
 *   php docs/platform-services/audit-log/_evidence/oracle/au_seed.php <session-file.json>
 *
 * Creates TWO throwaway organisations with sentinel ids 99301 ("A") and 99302 ("B"), each with roles, people and rights, and mints a Sanctum token per person.
 * (99001/99002 belong to the Roles session and 99201/99202 to the Workflows session: never reuse them.)
 * Every row written here carries one of the two sentinel organisation ids (or belongs to a row that does), so au_cleanup.php removes exactly these rows and nothing else.
 * Existing organisations, people and permissions are untouched: the rights of an existing Administrator profile are only READ, and copied.
 *
 * The tokens go to the session file the caller names (keep it OUTSIDE the repository) and are never printed. A manifest of ids (no secrets) is written beside this script.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

const A = 99301;
const B = 99302;
const SOURCE_ADMIN_PROFILE = 16;   // an existing Administrator profile whose rights rows are COPIED (read only) as the test administrators' rights
const AUDIT_LINK = '/settings?s=audit';

$sessionFile = $argv[1] ?? null;
if (!$sessionFile) {
    fwrite(STDERR, "usage: php au_seed.php <session-file.json outside the repo>\n");
    exit(2);
}

foreach (['school_setup' => 'id', 'tbluser' => 'sub_institute_id', 'tbluserprofilemaster' => 'sub_institute_id'] as $table => $column) {
    if (DB::table($table)->whereIn($column, [A, B])->exists()) {
        fwrite(STDERR, "refusing to run: rows for the sentinel organisations already exist in $table. Run au_cleanup.php first.\n");
        exit(3);
    }
}

/** Insert only the columns this host really has (a migration is not a schema). */
function put(string $table, array $row): int
{
    $columns = array_flip(Schema::getColumnListing($table));

    return (int) DB::table($table)->insertGetId(array_intersect_key($row, $columns));
}

$tables = ['school_setup', 'tbluser', 'tbluserprofilemaster', 'tblgroupwise_rights_g2g', 'personal_access_tokens', 'academic_year', 'g2g_event', 'g2g_event_delivery', 'g2g_audit_log', 'g2g_audit_change', 'tenant_setting', 'menu_right_shadow_log'];
$before = [];
foreach ($tables as $t) {
    if (Schema::hasTable($t)) {
        $before[$t] = DB::table($t)->count();
    }
}

$manifest = ['organisations' => [A, B], 'profiles' => [], 'users' => [], 'counts_before' => $before, 'created_at' => date('c')];
$session = [];

DB::transaction(function () use (&$manifest, &$session) {
    foreach ([A => 'AU TEST ORG A (delete me)', B => 'AU TEST ORG B (delete me)'] as $id => $name) {
        DB::table('school_setup')->insert(['id' => $id, 'SchoolName' => $name]);
        put('academic_year', ['sub_institute_id' => $id, 'syear' => '2026', 'title' => '2026', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'created_at' => now(), 'updated_at' => now()]);
    }

    $profile = function (int $tenant, string $name, ?string $roleKey, int $system, string $scope) use (&$manifest) {
        $id = put('tbluserprofilemaster', ['parent_id' => null, 'name' => $name, 'description' => 'AU test role', 'sort_order' => 1, 'status' => 1, 'sub_institute_id' => $tenant, 'client_id' => null, 'role_key' => $roleKey, 'is_system' => $system, 'data_scope' => $scope, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['profiles'][] = $id;

        return $id;
    };

    $p = [
        'A_admin'    => $profile(A, 'Admin', 'administrator', 1, 'organization'),
        'A_hr'       => $profile(A, 'HR', 'hr_manager', 1, 'organization'),
        'A_auditor'  => $profile(A, 'Auditor', 'auditor', 1, 'organization'),
        'A_employee' => $profile(A, 'Employee', 'employee', 1, 'self'),
        'A_depthead' => $profile(A, 'Department Head', 'department_head', 1, 'department'),
        // role_key NULL on purpose: most live profiles are like this. Holds ONLY the Audit view right, so it reproduces "the launcher shows Audit Log, the Settings shell does not".
        'A_viewer'   => $profile(A, 'AU Audit Viewer', null, 0, 'self'),
        'B_admin'    => $profile(B, 'Admin', 'administrator', 1, 'organization'),
        'B_auditor'  => $profile(B, 'Auditor', 'auditor', 1, 'organization'),
        'B_employee' => $profile(B, 'Employee', 'employee', 1, 'self'),
    ];

    $person = function (string $key, int $tenant, int $profileId, string $first, string $last = 'AUTest') use (&$manifest, &$session) {
        $plain = bin2hex(random_bytes(12));
        $id = put('tbluser', [
            'user_name' => 'au_e2e_' . $key, 'email' => 'au_e2e_' . $key . '@au-test.invalid', 'password' => Hash::make($plain),
            'first_name' => $first, 'last_name' => $last, 'sub_institute_id' => $tenant, 'user_profile_id' => $profileId,
            'status' => 1, 'is_admin' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $manifest['users'][$key] = $id;
        $user = tbluserModel::findOrFail($id);
        $token = $user->createToken('au-e2e');
        DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update(['expires_at' => now()->addHours(8)]);
        $session[$key] = ['user_id' => $id, 'tenant' => $tenant, 'profile_id' => $profileId, 'token' => $token->plainTextToken, 'user_name' => 'au_e2e_' . $key, 'first_name' => $first, 'last_name' => $last];
    };

    $person('a_admin', A, $p['A_admin'], 'Asha');
    $person('a_hr', A, $p['A_hr'], 'Hari');
    $person('a_auditor', A, $p['A_auditor'], 'Anil');
    $person('a_employee', A, $p['A_employee'], 'Esha');
    $person('a_employee2', A, $p['A_employee'], 'Ekta');
    $person('a_depthead', A, $p['A_depthead'], 'Dev');
    $person('a_viewer', A, $p['A_viewer'], 'Vimal');
    $person('b_admin', B, $p['B_admin'], 'Bela');
    $person('b_auditor', B, $p['B_auditor'], 'Bhavin');
    $person('b_employee', B, $p['B_employee'], 'Bina');

    // The administrators of both organisations get a COPY of an existing Administrator's rights (the source is only read).
    $source = DB::table('tblgroupwise_rights_g2g')->where('profile_id', SOURCE_ADMIN_PROFILE)->get(['menu_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile']);
    foreach ([[$p['A_admin'], A], [$p['B_admin'], B]] as [$profileId, $tenant]) {
        $batch = [];
        foreach ($source as $row) {
            $batch[] = (array) $row + ['profile_id' => $profileId, 'sub_institute_id' => (string) $tenant, 'created_at' => now()];
        }
        foreach (array_chunk($batch, 150) as $chunk) {
            DB::table('tblgroupwise_rights_g2g')->insert($chunk); // a few statements, not hundreds: the dev database is remote
        }
    }

    $right = function (int $profileId, int $menuId, int $tenant) {
        $exists = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profileId)->where('menu_id', $menuId)->exists();
        if (!$exists) {
            DB::table('tblgroupwise_rights_g2g')->insert(['profile_id' => $profileId, 'menu_id' => $menuId, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => (string) $tenant, 'created_at' => now()]);
        }
    };

    // A small menu (the first six listed rows) for the ordinary roles, plus the Audit view right for the auditors and for the role_key-less viewer.
    $listed = DB::table('tblmenumaster_g2g')->where('status', 1)->whereNull('deleted_at')->orderBy('id')->limit(6)->pluck('id')->all();
    foreach ($listed as $menu) {
        foreach ([[$p['A_hr'], A], [$p['A_employee'], A], [$p['A_depthead'], A], [$p['B_employee'], B], [$p['A_viewer'], A]] as [$profileId, $tenant]) {
            $right($profileId, (int) $menu, $tenant);
        }
    }
    $auditMenu = (int) DB::table('tblmenumaster_g2g')->where('access_link', AUDIT_LINK)->whereNull('deleted_at')->value('id');
    $manifest['audit_menu_id'] = $auditMenu;
    if ($auditMenu) {
        foreach ([[$p['A_auditor'], A], [$p['B_auditor'], B], [$p['A_viewer'], A]] as [$profileId, $tenant]) {
            $right($profileId, $auditMenu, $tenant);
        }
    }

    $manifest['profile_ids'] = $p;
});

file_put_contents($sessionFile, json_encode($session, JSON_PRETTY_PRINT));
file_put_contents(__DIR__ . '/au_manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));

echo json_encode(['status' => 'seeded', 'organisations' => [A, B], 'profiles' => $manifest['profile_ids'], 'users' => $manifest['users'], 'audit_menu_id' => $manifest['audit_menu_id'], 'session_file' => $sessionFile], JSON_PRETTY_PRINT), "\n";
