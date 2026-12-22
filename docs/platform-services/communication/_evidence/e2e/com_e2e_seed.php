<?php
/**
 * CONTROLLED TEST RECORDS for the browser pass of Platform Services > Communication (15 Dec 2026). Writes to the DEV database only (it refuses any other host).
 *
 *   php Docs/platform-services/communication/_evidence/e2e/com_e2e_seed.php <session-file.json>
 *
 * Creates TWO throwaway organisations with sentinel ids 99351 ("A") and 99352 ("B"): A has an administrator, an employee and a fake mailbox; B has an administrator; each person
 * gets a Sanctum token (3 hours) written to the session file (keep it OUTSIDE the repository; the tokens are never printed). Then it makes THREE messages through the real
 * Communicator in A (watch-only mode, the default, so nothing can be sent): one e-mail that is recorded and not sent, and the in-app notices, so the Activity tab has real rows.
 * Nothing that already exists is changed: every row carries a sentinel organisation id (or belongs to a row that does), so com_e2e_cleanup.php removes exactly these.
 *
 * Safety: organisation A's `outbound_email_enabled` is 0 (the existing e-mail valve is shut), the mailbox is a made-up host that does not resolve, and the mode is watch-only.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Communication\Send\Communicator;
use App\Domain\Communication\Send\MessageRequest;
use App\Domain\Communication\Send\Recipient;
use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

const A = 99351;
const B = 99352;
const SOURCE_ADMIN_PROFILE = 16;   // an existing Administrator profile whose rights rows are COPIED (read only) as the test administrators' rights

$sessionFile = $argv[1] ?? null;
$name = config('database.default');

if (! $sessionFile) {
    fwrite(STDERR, "usage: php com_e2e_seed.php <session-file.json outside the repo>\n");
    exit(2);
}
if ($name !== 'mysql' || str_contains((string) config("database.connections.$name.host"), '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: the browser pass seeds the dev database only.\n");
    exit(2);
}
foreach (['school_setup' => 'id', 'tbluser' => 'sub_institute_id', 'tbluserprofilemaster' => 'sub_institute_id'] as $table => $column) {
    if (DB::table($table)->whereIn($column, [A, B])->exists()) {
        fwrite(STDERR, "refusing to run: rows for the sentinel organisations already exist in $table. Run com_e2e_cleanup.php first.\n");
        exit(3);
    }
}

/** Insert only the columns this host really has (a migration is not a schema). */
function put(string $table, array $row): int
{
    return (int) DB::table($table)->insertGetId(array_intersect_key($row, array_flip(Schema::getColumnListing($table))));
}

$tracked = ['school_setup', 'tbluser', 'tbluserprofilemaster', 'tblgroupwise_rights_g2g', 'personal_access_tokens', 'academic_year', 'tenant_setting', 'smtp_details', 'g2g_notification',
    'g2g_comm_message', 'g2g_comm_event', 'g2g_comm_account_health', 'g2g_comm_heartbeat', 'user_preferences', 'g2g_event', 'g2g_audit_log'];
$before = [];
foreach ($tracked as $t) {
    if (Schema::hasTable($t)) {
        $before[$t] = DB::table($t)->count();
    }
}

$manifest = ['organisations' => [A, B], 'profiles' => [], 'users' => [], 'counts_before' => $before, 'created_at' => date('c')];
$session = [];

DB::transaction(function () use (&$manifest, &$session) {
    foreach ([A => 'COMM TEST ORG A (delete me)', B => 'COMM TEST ORG B (delete me)'] as $id => $orgName) {
        DB::table('school_setup')->insert(['id' => $id, 'SchoolName' => $orgName] + (Schema::hasColumn('school_setup', 'outbound_email_enabled') ? ['outbound_email_enabled' => 0] : []));
        put('academic_year', ['sub_institute_id' => $id, 'syear' => '2026', 'title' => '2026', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31', 'created_at' => now(), 'updated_at' => now()]);
    }

    $profile = function (int $tenant, string $profileName, ?string $roleKey, string $scope) use (&$manifest) {
        $id = put('tbluserprofilemaster', ['parent_id' => null, 'name' => $profileName, 'description' => 'Communication test role', 'sort_order' => 1, 'status' => 1, 'sub_institute_id' => $tenant, 'client_id' => null, 'role_key' => $roleKey, 'is_system' => 1, 'scope' => $scope, 'created_at' => now(), 'updated_at' => now()]);
        $manifest['profiles'][] = $id;

        return $id;
    };
    $p = ['A_admin' => $profile(A, 'Admin', 'administrator', 'organization'), 'A_employee' => $profile(A, 'Employee', 'employee', 'self'), 'B_admin' => $profile(B, 'Admin', 'administrator', 'organization')];

    $person = function (string $key, int $tenant, int $profileId, string $first, string $roleKey) use (&$manifest, &$session) {
        $plain = bin2hex(random_bytes(12));
        $id = put('tbluser', [
            'user_name' => 'com_e2e_' . $key, 'email' => 'com_e2e_' . $key . '@comm-test.invalid', 'password' => Hash::make($plain), 'mobile' => '',
            'first_name' => $first, 'last_name' => 'CommTest', 'sub_institute_id' => $tenant, 'user_profile_id' => $profileId,
            'status' => 1, 'is_admin' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $manifest['users'][$key] = $id;
        $token = tbluserModel::findOrFail($id)->createToken('com-e2e');
        DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update(['expires_at' => now()->addHours(3)]);
        $session[$key] = ['user_id' => $id, 'tenant' => $tenant, 'profile_id' => $profileId, 'token' => $token->plainTextToken, 'user_name' => 'com_e2e_' . $key, 'first_name' => $first, 'role_key' => $roleKey];
    };
    $person('a_admin', A, $p['A_admin'], 'AdminA', 'administrator');
    $person('a_employee', A, $p['A_employee'], 'EmployeeA', 'employee');
    $person('b_admin', B, $p['B_admin'], 'AdminB', 'administrator');

    // the administrators get a COPY of an existing Administrator's rights (the source is only read), plus all four rights on the Platform Services module rows the Communication API asks for
    $source = DB::table('tblgroupwise_rights_g2g')->where('profile_id', SOURCE_ADMIN_PROFILE)->get(['menu_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile']);
    foreach ([[$p['A_admin'], A], [$p['B_admin'], B]] as [$profileId, $tenant]) {
        foreach ($source as $row) {
            DB::table('tblgroupwise_rights_g2g')->insert((array) $row + ['profile_id' => $profileId, 'sub_institute_id' => (string) $tenant, 'created_at' => now()]);
        }
        $modules = DB::table('tblmenumaster_g2g')->where('access_link', 'like', '/platform-services/workflow?module=%')->whereNull('deleted_at')->pluck('id')->all();
        $manifest['module_menu_ids'] = $modules;
        foreach ($modules as $menu) {
            DB::table('tblgroupwise_rights_g2g')->updateOrInsert(
                ['profile_id' => $profileId, 'menu_id' => $menu],
                ['can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => (string) $tenant, 'created_at' => now()],
            );
        }
    }

    // the employee: view only on a few ordinary menus, and NO right on the Communication rows
    foreach (DB::table('tblmenumaster_g2g')->where('status', 1)->whereNull('deleted_at')->orderBy('id')->limit(6)->pluck('id')->all() as $menu) {
        DB::table('tblgroupwise_rights_g2g')->insert(['profile_id' => $p['A_employee'], 'menu_id' => $menu, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => (string) A, 'created_at' => now()]);
    }

    // organisation A's fake mailbox (a host that does not exist) so the Accounts tab has a row
    DB::table('smtp_details')->insert(array_intersect_key([
        'sub_institute_id' => A, 'label' => 'School mail', 'module_key' => 'default', 'gmail' => 'office@comm-test.invalid', 'from_name' => 'Comm test school',
        'server_address' => 'mail.comm-test.invalid', 'port' => 587, 'password' => Crypt::encryptString('FAKE-NOT-A-PASSWORD'), 'created_at' => now(), 'updated_at' => now(),
    ], array_flip(Schema::getColumnListing('smtp_details'))));

    $manifest['profile_ids'] = $p;
});

file_put_contents($sessionFile, json_encode($session, JSON_PRETTY_PRINT));

// real messages through the real Communicator, in watch-only mode (the default): the e-mail is recorded and NOT sent, the in-app notices are written
$communicator = new Communicator();
$out = [];
foreach ([['hr.employee_message', 'e2e-1', ['person_name' => 'EmployeeA CommTest', 'headline' => 'Welcome', 'message' => 'Your laptop is ready for collection.', 'sender_name' => 'AdminA']],
    ['performance.review_reminder', 'e2e-2', ['person_name' => 'EmployeeA CommTest', 'review_name' => 'Annual review 2026', 'due_date' => '20 Dec 2026']]] as [$type, $key, $vars]) {
    foreach ($communicator->send(new MessageRequest(A, $type, 'hrms', [new Recipient(userId: $manifest['users']['a_employee'])], $vars, $key, $manifest['users']['a_admin'])) as $o) {
        $out[] = $type . ' ' . $o->channel . ' -> ' . $o->state;
    }
}

file_put_contents(__DIR__ . '/com_e2e_manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));

echo json_encode(['status' => 'seeded', 'organisations' => [A, B], 'users' => $manifest['users'], 'module_menu_ids' => $manifest['module_menu_ids'] ?? [], 'messages' => $out, 'session_file' => $sessionFile], JSON_PRETTY_PRINT), "\n";
