<?php
/**
 * LEAD: controlled test records for the independent verification of Platform Services > Onboarding (21 Dec 2026). Writes to the DEV database only (the app's own
 * connection, host 202.47.117.220). Nothing here touches `live` / `db3`.
 *
 *   php Docs/platform-services/onboarding/_evidence/lead/onb_sentinel_seed.php <session-file.json OUTSIDE the repository>
 *
 * Two throwaway organisations:
 *   A  id AUTO   a MATURE organisation built by hand: administrator, HR manager, a salesperson, an ordinary employee, a person with no rights, a person with NO
 *                profile, a switched-off person. Rights are COPIED from real profiles (read-only source) so the cast sees what real people see.
 *   B  id from the REAL TenantProvisioner (the path "Create organisation" takes): nine standard roles, the default sidebar, an administrator, a blank organisation
 *                profile. This is what a brand-new customer starts with. Plus a new HR manager and a new employee added afterwards.
 * Both ids are ASSIGNED BY THE DATABASE (auto-increment), never chosen by me: a fixed id (99701) was taken over by another session within a minute of my first run and my
 * rows in it were deleted (21 Dec 2026). Ids 99501-99504, 99601-99610 and 99701-99702 belong to other sessions and are never touched.
 *
 * Every row carries one of the two organisation ids (or belongs to a row that does), so onb_sentinel_cleanup.php removes exactly these rows. Tokens go only to the session
 * file the caller names (3 hours) and are never printed. A manifest of ids (no secrets) is written beside this script.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\auth\tbluserModel;
use App\Services\Organization\TenantProvisioner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

const SRC_ADMIN = 19;      // administrator, 248 view rights (read only)
const SRC_HR = 2;          // hr_manager, 194 view rights (read only)
const SRC_EMPLOYEE_MENU = 300;
const SRC_EMPLOYEE = 6;     // employee, 158 view rights: what an ordinary employee of a mature organisation really holds (read only)

$sessionFile = $argv[1] ?? null;
if (! $sessionFile) {
    fwrite(STDERR, "usage: php onb_sentinel_seed.php <session-file.json outside the repo>\n");
    exit(2);
}
$manifestFile = __DIR__ . '/onb_sentinel_manifest.json';
if (is_file($manifestFile)) {
    fwrite(STDERR, "refusing to run: a manifest already exists. Run onb_sentinel_cleanup.php first.\n");
    exit(3);
}

/** Insert only the columns this host really has (a migration is not a schema). */
function put(string $table, array $row): int
{
    $columns = array_flip(Schema::getColumnListing($table));

    return (int) DB::table($table)->insertGetId(array_intersect_key($row, $columns));
}

function grant(int $profileId, int $tenant, int $menuId, array $actions): void
{
    $row = ['profile_id' => $profileId, 'menu_id' => $menuId, 'can_view' => 0, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => (string) $tenant, 'created_at' => now()];
    foreach ($actions as $a) {
        $row["can_$a"] = 1;
    }
    DB::table('tblgroupwise_rights_g2g')->updateOrInsert(['profile_id' => $profileId, 'menu_id' => $menuId], $row);
}

/** Grant `$actions` on a screen and `view` on every ancestor up to the module root, as the Role & Permissions screen does when a screen is ticked. */
function grantChain(int $profileId, int $tenant, int $menuId, array $actions): void
{
    grant($profileId, $tenant, $menuId, $actions);
    $parent = (int) DB::table('tblmenumaster_g2g')->where('id', $menuId)->value('parent_id');
    $guard = 0;
    while ($parent > 0 && $guard++ < 10) {
        $held = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profileId)->where('menu_id', $parent)->where('can_view', 1)->exists();
        if (! $held) {
            grant($profileId, $tenant, $parent, ['view']);
        }
        $parent = (int) DB::table('tblmenumaster_g2g')->where('id', $parent)->value('parent_id');
    }
}

/** Copy every right of a (read-only) source profile onto a sentinel profile, stamped with the sentinel tenant. */
function copyRights(int $sourceProfile, int $targetProfile, int $tenant): int
{
    $n = 0;
    foreach (DB::table('tblgroupwise_rights_g2g')->where('profile_id', $sourceProfile)->get(['menu_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile']) as $row) {
        DB::table('tblgroupwise_rights_g2g')->insert((array) $row + ['profile_id' => $targetProfile, 'sub_institute_id' => (string) $tenant, 'created_at' => now()]);
        $n++;
    }

    return $n;
}

$manifest = ['organisations' => [], 'profiles' => [], 'users' => [], 'tokens_for' => [], 'created_at' => date('c'), 'notes' => 'ids only, no secrets'];
$session = [];

// Organisation A: the id comes from the database. Written to the manifest immediately, so even a failed run can be cleaned by onb_sentinel_cleanup.php.
define('A', (int) DB::table('school_setup')->insertGetId(['SchoolName' => 'ONB TEST ORG A (delete me)', 'expire_date' => now()->addYear()->toDateString()]));
$manifest['organisations'][] = A;
file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT));

$person = function (string $key, int $tenant, int $profileId, string $first, array $extra = []) use (&$manifest, &$session) {
    $plain = bin2hex(random_bytes(12));
    $id = put('tbluser', $extra + [
        'user_name' => 'onb_e2e_' . $key, 'email' => 'onb_e2e_' . $key . '@onb-test.invalid', 'password' => Hash::make($plain), 'first_name' => $first, 'last_name' => 'OnbTest',
        'sub_institute_id' => $tenant, 'user_profile_id' => $profileId, 'status' => 1, 'is_admin' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $manifest['users'][$key] = $id;
    $user = tbluserModel::findOrFail($id);
    $token = $user->createToken('onb-e2e');
    DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update(['expires_at' => now()->addHours(3)]);
    $session[$key] = ['user_id' => $id, 'tenant' => $tenant, 'profile_id' => $profileId, 'token' => $token->plainTextToken, 'user_name' => 'onb_e2e_' . $key, 'first_name' => $first];

    return $id;
};

DB::transaction(function () use (&$manifest, $person) {
    // ── ORGANISATION A: mature, built by hand ────────────────────────────────
    put('academic_year', ['sub_institute_id' => A, 'syear' => '2026', 'title' => '2026', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'created_at' => now(), 'updated_at' => now()]);
    // A deliberately thin organisation profile: the name only, everything else blank, so "fill in the organisation profile" is genuinely open.
    put('org_details', ['sub_institute_id' => A, 'legal_name' => 'ONB TEST ORG A', 'created_at' => now(), 'updated_at' => now()]);

    $profile = function (string $name, string $roleKey, string $scope) use (&$manifest) {
        $id = put('tbluserprofilemaster', ['parent_id' => null, 'name' => $name, 'description' => 'ONB test role', 'sort_order' => 1, 'status' => 1, 'sub_institute_id' => A, 'client_id' => null, 'role_key' => $roleKey, 'is_system' => 1, 'data_scope' => $scope, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['profiles'][] = $id;

        return $id;
    };
    $p = [
        'admin' => $profile('Admin', 'administrator', 'organization'),
        'hr' => $profile('HR', 'hr_manager', 'organization'),
        'sales' => $profile('Sales employee', 'employee', 'self'),
        'emp' => $profile('Employee', 'employee', 'self'),
        'plain' => $profile('Employee (no rights)', 'employee', 'self'),
    ];
    $manifest['profile_ids_A'] = $p;

    $manifest['rights_copied'] = [
        'A_admin' => copyRights(SRC_ADMIN, $p['admin'], A),
        'A_hr' => copyRights(SRC_HR, $p['hr'], A),
    ];
    // The ordinary employee of a MATURE organisation: a COPY of a real employee profile's rights (self-service screens, no configuration). B's employee, from the real
    // provisioner, keeps the default dashboard-only sidebar: the two together cover "rich" and "narrow".
    $manifest['rights_copied']['A_emp'] = copyRights(SRC_EMPLOYEE, $p['emp'], A);
    // The salesperson: the same dashboard plus the CRM screens a salesperson works in (Leads, Contacts, Organizations, Opportunities), and nothing in HR or admin.
    grant($p['sales'], A, SRC_EMPLOYEE_MENU, ['view']);
    $crm = DB::table('tblmenumaster_g2g')->where('status', 1)->whereIn('access_link', ['/module/crm/marketing', '/module/crm/marketing/leads', '/module/crm/marketing/contacts', '/module/crm/marketing/organizations', '/module/crm/sales', '/module/crm/sales/opportunities'])->pluck('id', 'access_link')->all();
    foreach ($crm as $link => $menuId) {
        grantChain($p['sales'], A, (int) $menuId, ['view', 'add', 'edit']);   // the CRM module root and every container above each screen too, as a real save does
    }
    $manifest['crm_menu_ids_for_sales'] = $crm;
    // $p['plain'] gets no rights rows at all.

    $dept = function (string $name) use (&$manifest) {
        $id = put('hrms_departments', ['department' => $name, 'sub_institute_id' => A, 'status' => 1, 'is_calculated' => 0, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['departments'][$name] = $id;

        return $id;
    };
    $d1 = $dept('ONB Dept A1');
    $dept('ONB Dept A2');

    $person('a_admin', A, $p['admin'], 'AdminA', ['is_admin' => 1]);
    $person('a_hr', A, $p['hr'], 'HrA', ['department_id' => $d1]);
    $person('a_sales', A, $p['sales'], 'SalesA', ['department_id' => $d1]);
    $person('a_emp', A, $p['emp'], 'EmpA', ['department_id' => $d1]);
    $person('a_plain', A, $p['plain'], 'PlainA');
    $person('a_off', A, $p['emp'], 'OffA', ['department_id' => $d1, 'status' => 0]);
    // A person nobody assigned a role: an imported user. `tbluser.user_profile_id` is NOT NULL on dev (verified by the first trial run), so "no role" is profile id 0.
    // Must see the "no role" notice, never a guess and never an empty page.
    $person('a_norole', A, 0, 'NoRoleA');
});

// ── ORGANISATION B: through the REAL provisioner ─────────────────────────────
$adminPassword = bin2hex(random_bytes(12));
$result = app(TenantProvisioner::class)->provision([
    'name' => 'ONB TEST ORG B (delete me)', 'short_code' => 'ONBB', 'contact_person' => null, 'mobile' => null, 'email' => 'onb_b@onb-test.invalid', 'industry' => 'Services',
    'syear' => '2026', 'parent_sub_institute_id' => null, 'admin_first_name' => 'AdminB', 'admin_last_name' => 'OnbTest', 'admin_email' => 'onb_b_admin@onb-test.invalid',
    'admin_password' => $adminPassword, 'admin_mobile' => null,
], null);
$B = (int) $result['tenant_id'];
$manifest['organisations'][] = $B;
$manifest['B'] = ['tenant_id' => $B, 'client_id' => $result['client_id'], 'profiles' => $result['profiles'], 'admin_user_id' => $result['admin_user_id'], 'rights' => $result['rights']];

DB::transaction(function () use (&$manifest, &$session, $B, $result, $person) {
    // The provisioner made the administrator; give it a token the same way the others get one.
    $admin = tbluserModel::findOrFail($result['admin_user_id']);
    $token = $admin->createToken('onb-e2e');
    DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update(['expires_at' => now()->addHours(3)]);
    $manifest['users']['b_admin'] = $result['admin_user_id'];
    $session['b_admin'] = ['user_id' => $result['admin_user_id'], 'tenant' => $B, 'profile_id' => $result['profiles']['administrator'], 'token' => $token->plainTextToken, 'user_name' => 'onb_b_admin@onb-test.invalid', 'first_name' => 'AdminB'];
    // A new HR manager and a new employee, added to a brand-new organisation after the fact (the "new employee" case).
    $person('b_hr', $B, $result['profiles']['hr_manager'], 'HrB');
    $person('b_emp', $B, $result['profiles']['employee'], 'EmpB');
});

file_put_contents($sessionFile, json_encode($session, JSON_PRETTY_PRINT));
file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT));

echo json_encode(['status' => 'seeded', 'organisations' => $manifest['organisations'], 'users' => $manifest['users'], 'rights_copied' => $manifest['rights_copied'], 'B_roles' => count($result['profiles']), 'B_default_rights_rows' => $result['rights'], 'session_file' => $sessionFile], JSON_PRETTY_PRINT), "\n";
