<?php
/**
 * Q1 seed: the throw-away organisation on the DEV database (tenant 99502, "FS TEST ORG B (delete me)": profile 277 "Admin" and its one administrator user already exist).
 * Adds ONLY:
 *   - a profile "E2E Writer" (role_key employee) + rights rows (Sales & Marketing view, Marketing view, Social Media Publishing view/add/edit/delete) + one user + one token;
 *   - one Sanctum token for the existing administrator user;
 *   - four connectors (E2E Facebook Page, E2E Instagram, E2E LinkedIn, E2E Facebook (not enabled)) with FAKE tokens (encrypted with the throw-away APP_KEY);
 *   - for the "another organisation" check ONLY: one user + one token under the never-used tenant id 99512 (it borrows the Admin profile id 277; no profile or rights row is created there).
 * Every id it makes goes to seed-manifest.json (ids only); the tokens go to *.secret files (git-ignored, deleted by cleanup) and are never printed.
 * Refuses to run on top of an earlier seed (run cleanup.php first) or when the tenant is not clean.
 */

use App\Domain\Signals\Ingestion\DataConnector;
use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

require __DIR__ . '/lib.php';
q1_boot();
$facts = q1_guard('seed');
q1_graph_off();

$manifestFile = q1_dir() . '/seed-manifest.json';
if (is_file($manifestFile)) {
    fwrite(STDERR, "refusing: seed-manifest.json exists, so an earlier seed was never cleaned up. Run cleanup first.\n");
    exit(3);
}

// ---- preconditions (read only)
$menu = q1_menu_ids();
foreach ($menu as $k => $id) {
    if ($id <= 0) {
        fwrite(STDERR, "refusing: the menu row for `$k` was not found by its access_link\n");
        exit(3);
    }
}
$adminProfiles = DB::table('tbluserprofilemaster')->where('sub_institute_id', Q1_TENANT)->where('role_key', 'administrator')->pluck('id')->map(fn ($v) => (int) $v)->all();
$admins = $adminProfiles === [] ? [] : DB::table('tbluser')->where('sub_institute_id', Q1_TENANT)->whereIn('user_profile_id', $adminProfiles)->where('status', 1)->get(['id', 'user_profile_id'])->all();
if (count($adminProfiles) !== 1 || count($admins) !== 1) {
    fwrite(STDERR, 'refusing: tenant ' . Q1_TENANT . ' should hold exactly one administrator profile with exactly one active user; found ' . count($adminProfiles) . ' profile(s) and ' . count($admins) . " user(s)\n");
    exit(3);
}
$adminId = (int) $admins[0]->id;
$adminProfile = (int) $admins[0]->user_profile_id;
if (! DB::table('tblgroupwise_rights_g2g')->where('profile_id', $adminProfile)->where('menu_id', $menu['social'])->where('can_view', 1)->where('can_add', 1)->where('can_edit', 1)->where('can_delete', 1)->exists()) {
    fwrite(STDERR, "refusing: the Admin profile $adminProfile has no full rights on the Social Media Publishing row\n");
    exit(3);
}
foreach (['g2g_data_connectors', 'g2g_social_posts', 'g2g_social_post_targets', 'g2g_social_post_events'] as $t) {
    if (DB::table($t)->where('sub_institute_id', Q1_TENANT)->exists() || DB::table($t)->where('sub_institute_id', Q1_OUTSIDER)->exists()) {
        fwrite(STDERR, "refusing: $t already holds rows of the throw-away tenants\n");
        exit(3);
    }
}
if (DB::table('tbluser')->where('sub_institute_id', Q1_OUTSIDER)->exists() || DB::table('tbluserprofilemaster')->where('sub_institute_id', Q1_OUTSIDER)->exists()) {
    fwrite(STDERR, 'refusing: tenant ' . Q1_OUTSIDER . " is not empty\n");
    exit(3);
}
foreach (['q1_e2e_writer' => 'q1.e2e.writer@example.invalid', 'q1_e2e_outsider' => 'q1.e2e.outsider@example.invalid'] as $name => $email) {
    if (DB::table('tbluser')->where('user_name', $name)->orWhere('email', $email)->exists()) {
        fwrite(STDERR, "refusing: a user $name / $email already exists\n");
        exit(3);
    }
}

// ---- the "before" picture, taken before the first write
$before = q1_snapshot();
file_put_contents(q1_dir() . '/snapshot-before.json', json_encode($before, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
$startedAt = now();
$manifest = ['seeded_at' => $startedAt->toDateTimeString() . ' UTC', 'tenant' => Q1_TENANT, 'outsider_tenant' => Q1_OUTSIDER, 'menu_ids' => $menu, 'admin_user_id' => $adminId, 'admin_profile_id' => $adminProfile,
    'rights_ids' => [], 'connector_ids' => [], 'token_ids' => [], 'created_users' => [], 'created_profiles' => []];
$save = function () use (&$manifest, $manifestFile) {   // by reference: an arrow function would copy the manifest as it is NOW and keep writing that copy
    file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
};
$save();   // a crash half way still leaves the list of what was made

$secrets = [];
$mint = function (int $userId, string $label) use (&$manifest, &$secrets, $save) {
    $new = tbluserModel::findOrFail($userId)->createToken('q1-e2e-' . $label, ['*'], now()->addHours(8));
    $manifest['token_ids'][] = (int) $new->accessToken->id;
    $secrets[$label] = $new->plainTextToken;
    $save();
};

// ---- the writer: profile, rights, user
$now = now();
$writerProfile = DB::table('tbluserprofilemaster')->insertGetId([
    'name' => 'E2E Writer', 'description' => 'Q1 rehearsal: may write posts, may not decide (throw-away)', 'sort_order' => 99, 'status' => 1,
    'sub_institute_id' => Q1_TENANT, 'role_key' => 'employee', 'created_at' => $now, 'updated_at' => $now,
]);
$manifest['created_profiles'][] = (int) $writerProfile;
$save();
foreach ([[$menu['sales'], 1, 0, 0, 0], [$menu['marketing'], 1, 0, 0, 0], [$menu['social'], 1, 1, 1, 1]] as [$menuId, $v, $a, $e, $d]) {
    $manifest['rights_ids'][] = (int) DB::table('tblgroupwise_rights_g2g')->insertGetId([
        'menu_id' => $menuId, 'profile_id' => $writerProfile, 'can_view' => $v, 'can_add' => $a, 'can_edit' => $e, 'can_delete' => $d, 'dashboard_right' => 0, 'is_mobile' => 0,
        'sub_institute_id' => (string) Q1_TENANT, 'created_at' => $now,
    ]);
}
$save();
$writerId = (int) DB::table('tbluser')->insertGetId([
    'user_name' => 'q1_e2e_writer', 'password' => Hash::make(Str::random(48)), 'first_name' => 'E2E', 'last_name' => 'Writer', 'email' => 'q1.e2e.writer@example.invalid',
    'user_profile_id' => $writerProfile, 'sub_institute_id' => Q1_TENANT, 'is_admin' => 0, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
]);
$manifest['created_users'][] = $writerId;
$save();

// ---- the outsider (another organisation's administrator): one user, no profile of its own
$outsiderId = (int) DB::table('tbluser')->insertGetId([
    'user_name' => 'q1_e2e_outsider', 'password' => Hash::make(Str::random(48)), 'first_name' => 'E2E', 'last_name' => 'Outsider', 'email' => 'q1.e2e.outsider@example.invalid',
    'user_profile_id' => $adminProfile, 'sub_institute_id' => Q1_OUTSIDER, 'is_admin' => 0, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
]);
$manifest['created_users'][] = $outsiderId;
$save();

// ---- tokens
$mint($adminId, 'admin');
$mint($writerId, 'writer');
$mint($outsiderId, 'outsider');

// ---- connectors (fake tokens; the read token and the publish token differ so a test can tell which one was sent)
$fake = [];
$tok = fn (string $what) => 'q1fake-' . $what . '-' . bin2hex(random_bytes(14));
$specs = [
    'facebook' => ['type' => 'facebook_page', 'name' => 'E2E Facebook Page', 'account' => '9990000000001', 'enabled' => true],
    'instagram' => ['type' => 'instagram_business', 'name' => 'E2E Instagram', 'account' => '9990000000002', 'enabled' => true],
    'linkedin' => ['type' => 'linkedin', 'name' => 'E2E LinkedIn', 'account' => '9990000000003', 'enabled' => true],
    'facebook_off' => ['type' => 'facebook_page', 'name' => 'E2E Facebook (not enabled)', 'account' => '9990000000004', 'enabled' => false],
];
foreach ($specs as $key => $s) {
    $read = $tok($key . '-read');
    $publish = $s['enabled'] ? $tok($key . '-publish') : null;
    $row = [
        'sub_institute_id' => Q1_TENANT, 'type' => $s['type'], 'name' => $s['name'], 'product_key' => 'social', 'external_account_id' => $s['account'], 'account_name' => $s['name'],
        'connection_status' => 'connected', 'connected_at' => $now, 'created_by' => $adminId, 'credentials' => ['access_token' => $read],
    ];
    if ($s['enabled']) {
        $row += [
            'publish_status' => 'granted', 'publish_account_id' => $s['account'], 'publish_credentials' => ['access_token' => $publish],
            'publish_connected_at' => $now, 'publish_connected_by' => $adminId,
        ];
        if ($s['type'] === 'linkedin') {
            $row['publish_expires_at'] = now()->addDays(5)->toDateTimeString();
            $row['publish_credentials'] += ['expires_at' => now()->addDays(5)->toIso8601String(), 'scope' => 'r_organization_social w_organization_social'];
        }
    }
    $connector = DataConnector::create($row);
    $manifest['connector_ids'][$key] = (int) $connector->id;
    $fake[(string) $connector->id] = ['key' => $key, 'type' => $s['type'], 'name' => $s['name'], 'account' => $s['account'], 'read' => $read, 'publish' => $publish];
    $save();
}

// ---- the secrets (never printed)
file_put_contents(q1_dir() . '/token-admin.secret', $secrets['admin'] . "\n");
file_put_contents(q1_dir() . '/token-writer.secret', $secrets['writer'] . "\n");
file_put_contents(q1_dir() . '/token-outsider.secret', $secrets['outsider'] . "\n");
file_put_contents(q1_dir() . '/fake-platform-tokens.secret', json_encode($fake, JSON_PRETTY_PRINT) . "\n");

$manifest['finished'] = true;
$save();

q1_out([
    'seeded' => true, 'database' => $facts, 'tenant' => Q1_TENANT,
    'admin_user_id' => $adminId, 'admin_profile_id' => $adminProfile, 'writer_profile_id' => (int) $writerProfile, 'writer_user_id' => $writerId, 'outsider_user_id' => $outsiderId,
    'outsider_tenant' => Q1_OUTSIDER, 'rights_ids' => $manifest['rights_ids'], 'connector_ids' => $manifest['connector_ids'], 'token_row_ids' => $manifest['token_ids'],
    'files_written_but_not_shown' => ['token-admin.secret', 'token-writer.secret', 'token-outsider.secret', 'fake-platform-tokens.secret'],
    'before_snapshot' => 'snapshot-before.json',
]);
