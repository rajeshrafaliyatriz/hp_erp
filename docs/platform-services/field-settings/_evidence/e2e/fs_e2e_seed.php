<?php
/**
 * CONTROLLED TEST RECORDS for the Field Settings browser and isolation passes (15 Dec 2026). Writes to the DEV database only (the app's own connection).
 *
 *   php Docs/platform-services/field-settings/_evidence/e2e/fs_e2e_seed.php <session-file.json outside the repo>
 *
 * Creates four throwaway organisations with sentinel ids 99501 ("A"), 99502 ("B"), 99503 ("C") and 99504 (a BRANCH of A: `parent_sub_institute_id` = A), each with its own roles
 * (administrator, HR manager, employee; copies of an existing role's rights, read-only source), a few people, and one platform owner and one group administrator (organisation A).
 * Every row carries a sentinel organisation id or belongs to a row that does, so fs_e2e_cleanup.php removes exactly these and nothing else. Mirrors the owner's example:
 * A gets "Employee Identification", B "Professional Registration Number", C neither, and a branch of A.
 *
 * Tokens go to the session file the caller names (keep it OUTSIDE the repository) and are never printed. A manifest of ids (no secrets) is written beside this script.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

const A = 99501;
const B = 99502;
const C = 99503;
const AB = 99504;
const SENTINELS = [A, B, C, AB];

$sessionFile = $argv[1] ?? null;
if (! $sessionFile) {
    fwrite(STDERR, "usage: php fs_e2e_seed.php <session-file.json outside the repo>\n");
    exit(2);
}
if (config('database.default') !== 'mysql') {
    fwrite(STDERR, "refusing to run: the default connection is " . config('database.default') . ", this script is for the dev connection only.\n");
    exit(2);
}

foreach (['school_setup' => 'id', 'tbluser' => 'sub_institute_id', 'tbluserprofilemaster' => 'sub_institute_id', 'tblcustom_fields' => 'sub_institute_id'] as $table => $column) {
    if (DB::table($table)->whereIn($column, SENTINELS)->exists()) {
        fwrite(STDERR, "refusing to run: rows for the sentinel organisations already exist in $table. Run fs_e2e_cleanup.php first.\n");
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
foreach (['school_setup', 'tbluser', 'tbluserprofilemaster', 'tblgroupwise_rights_g2g', 'personal_access_tokens', 'academic_year', 'platform_owners', 'group_admins', 'group_delegates', 'tblcustom_fields', 'g2g_custom_field_values', 'g2g_event', 'tenant_setting'] as $t) {
    if (Schema::hasTable($t)) {
        $before[$t] = DB::table($t)->count();
    }
}

// Which existing role's rights are COPIED (read only): the administrator and the employee profile that hold the most rights rows on this host.
$pick = function (string $roleKey): ?int {
    $row = DB::table('tblgroupwise_rights_g2g as r')->join('tbluserprofilemaster as p', 'p.id', '=', 'r.profile_id')
        ->where('p.role_key', $roleKey)->whereNotIn('p.sub_institute_id', SENTINELS)
        ->selectRaw('r.profile_id, COUNT(*) AS n')->groupBy('r.profile_id')->orderByDesc('n')->first();

    return $row ? (int) $row->profile_id : null;
};
$sourceAdmin = $pick('administrator');
$sourceEmployee = $pick('employee');
if (! $sourceAdmin || ! $sourceEmployee) {
    fwrite(STDERR, "refusing to run: no administrator or employee profile with rights rows to copy.\n");
    exit(4);
}

$manifest = ['organisations' => SENTINELS, 'profiles' => [], 'users' => [], 'source_admin_profile' => $sourceAdmin, 'source_employee_profile' => $sourceEmployee, 'counts_before' => $before, 'created_at' => date('c')];
$session = [];

$withPlatformOwner = in_array('--with-platform-owner', $argv, true);

DB::transaction(function () use (&$manifest, &$session, $sourceAdmin, $sourceEmployee, $withPlatformOwner) {
    $names = [A => 'FS TEST ORG A (delete me)', B => 'FS TEST ORG B (delete me)', C => 'FS TEST ORG C (delete me)', AB => 'FS TEST BRANCH OF A (delete me)'];
    foreach ($names as $id => $name) {
        put('school_setup', ['id' => $id, 'SchoolName' => $name, 'ShortCode' => 'FS' . ($id - 99500), 'parent_sub_institute_id' => $id === AB ? A : null, 'created_at' => now(), 'updated_at' => now()]);
        put('academic_year', ['sub_institute_id' => $id, 'syear' => '2026', 'title' => '2026', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'created_at' => now(), 'updated_at' => now()]);
    }

    $profile = function (int $tenant, string $name, string $roleKey, string $scope) use (&$manifest) {
        $id = put('tbluserprofilemaster', ['parent_id' => null, 'name' => $name, 'description' => 'FS test role', 'sort_order' => 1, 'status' => 1, 'sub_institute_id' => $tenant, 'client_id' => null, 'role_key' => $roleKey, 'is_system' => 1, 'data_scope' => $scope, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['profiles'][] = $id;

        return $id;
    };

    $p = [];
    foreach ([A, B, C, AB] as $org) {
        $p[$org] = ['admin' => $profile($org, 'Admin', 'administrator', 'organization'), 'employee' => $profile($org, 'Employee', 'employee', 'self')];
    }
    $p[A]['hr'] = $profile(A, 'HR', 'hr_manager', 'organization');

    $person = function (string $key, int $tenant, int $profileId, string $first) use (&$manifest, &$session) {
        $plain = bin2hex(random_bytes(12));
        $id = put('tbluser', [
            'user_name' => 'fs_e2e_' . $key, 'email' => 'fs_e2e_' . $key . '@fs-test.invalid', 'password' => Hash::make($plain),
            'first_name' => $first, 'last_name' => 'FSTest', 'sub_institute_id' => $tenant, 'user_profile_id' => $profileId,
            'status' => 1, 'is_admin' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $manifest['users'][$key] = $id;
        $user = tbluserModel::findOrFail($id);
        $token = $user->createToken('fs-e2e');
        DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update(['expires_at' => now()->addHours(3)]);
        $session[$key] = ['user_id' => $id, 'tenant' => $tenant, 'profile_id' => $profileId, 'token' => $token->plainTextToken, 'user_name' => 'fs_e2e_' . $key, 'first_name' => $first];

        return $id;
    };

    $person('a_admin', A, $p[A]['admin'], 'AdminA');
    $person('a_hr', A, $p[A]['hr'], 'HrA');
    $person('a_emp', A, $p[A]['employee'], 'EmployeeA');
    $person('b_admin', B, $p[B]['admin'], 'AdminB');
    $person('b_emp', B, $p[B]['employee'], 'EmployeeB');
    $person('c_admin', C, $p[C]['admin'], 'AdminC');
    $person('c_emp', C, $p[C]['employee'], 'EmployeeC');
    $person('ab_admin', AB, $p[AB]['admin'], 'AdminBranchA');
    $person('ab_emp', AB, $p[AB]['employee'], 'EmployeeBranchA');
    $poId = $person('a_po', A, $p[A]['admin'], 'PlatformOwnerA');
    $gaId = $person('a_group', A, $p[A]['admin'], 'GroupAdminA');

    // One platform owner and one group administrator (organisation A is the parent of the branch): their rows are removed by the cleanup.
    // The platform-owner row is the one elevated account: it is created ONLY when the caller passes --with-platform-owner (the offer / promote tests), and removed by the cleanup.
    if ($withPlatformOwner) {
        put('platform_owners', ['user_id' => $poId, 'note' => 'fs e2e sentinel (delete me)', 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $manifest['platform_owner_row'] = true;
    }
    put('group_admins', ['user_id' => $gaId, 'parent_sub_institute_id' => A, 'note' => 'fs e2e sentinel (delete me)', 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    // Rights: a COPY of an existing Administrator's rows for every administrator profile; HR gets the same minus every /platform-services/ row (so "HR can fill a value" is tested for real);
    // every employee profile gets a copy of an existing Employee profile's rows.
    $copy = function (int $source, int $to, int $tenant, bool $withoutPlatformServices = false) {
        $rows = DB::table('tblgroupwise_rights_g2g as r')->join('tblmenumaster_g2g as m', 'm.id', '=', 'r.menu_id')->where('r.profile_id', $source)
            ->when($withoutPlatformServices, fn ($q) => $q->where(fn ($w) => $w->whereNull('m.access_link')->orWhere('m.access_link', 'not like', '/platform-services/%')))
            ->get(['r.menu_id', 'r.can_view', 'r.can_add', 'r.can_edit', 'r.can_delete', 'r.dashboard_right', 'r.is_mobile']);
        foreach ($rows as $row) {
            DB::table('tblgroupwise_rights_g2g')->insert((array) $row + ['profile_id' => $to, 'sub_institute_id' => (string) $tenant, 'created_at' => now()]);
        }
    };
    foreach ([A, B, C, AB] as $org) {
        $copy($sourceAdmin, $p[$org]['admin'], $org);
        $copy($sourceEmployee, $p[$org]['employee'], $org);
    }
    $copy($sourceAdmin, $p[A]['hr'], A, true);

    $manifest['profile_ids'] = $p;
});

file_put_contents($sessionFile, json_encode($session, JSON_PRETTY_PRINT));
file_put_contents(__DIR__ . '/fs_e2e_manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));

echo json_encode(['status' => 'seeded', 'organisations' => SENTINELS, 'users' => $manifest['users'], 'source_admin_profile' => $sourceAdmin, 'source_employee_profile' => $sourceEmployee, 'session_file' => $sessionFile], JSON_PRETTY_PRINT), "\n";
