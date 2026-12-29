<?php
/**
 * QA-STACK seed: the throw-away data on the DEV database for the social agent rehearsal (tenant 99502 "FS TEST ORG B (delete me)": profile 277 "Admin" + user 843, profile 278 "Employee" + user 844
 * already exist and are NOT changed). Adds ONLY:
 *   - a profile "QAS Writer" (role_key employee) + rights rows (Sales & Marketing view, Marketing view, Social Media Publishing view/add/edit/delete) + one user (qas_writer);
 *   - one Sanctum token each for the administrator 843, the writer and the outsider;
 *   - connectors with FAKE tokens: facebook (publishing granted), instagram (granted), facebook_off (publishing not switched on); and ONE connector in tenant 99512 (the "foreign account");
 *   - three custom products in the organisation's Product Portfolio (g2g_signal_products + g2g_product_offers): one Live, one in development, one planned;
 *   - for the "another organisation" check ONLY: one user + one token under the never-used tenant 99512 (it borrows the Admin profile id 277).
 * Every id goes to seed-manifest.json (ids only); the tokens go to *.secret files in the scratchpad (never in the repo, never printed).
 * Refuses to run on top of an earlier seed or when the tenant already holds social / agent rows.
 */

use App\Domain\Signals\Ingestion\DataConnector;
use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

require __DIR__ . '/qas_lib.php';
qas_boot();
$facts = qas_guard('seed');
qas_graph_off();

$work = getenv('QAS_WORK') ?: 'C:\\Users\\MILAN\\AppData\\Local\\Temp\\claude\\c--Users-MILAN-Downloads-hp-erp\\8d09326b-a769-4256-9619-a4b42a033709\\scratchpad\\qas-work';
$manifestFile = qas_dir() . '/seed-manifest.json';
if (is_file($manifestFile)) {
    fwrite(STDERR, "refusing: seed-manifest.json exists, so an earlier seed was never cleaned up. Run cleanup first.\n");
    exit(3);
}
$menu = qas_menu_ids();
foreach ($menu as $k => $id) {
    if ($id <= 0) {
        fwrite(STDERR, "refusing: the menu row for `$k` was not found by its access_link\n");
        exit(3);
    }
}
$adminProfiles = DB::table('tbluserprofilemaster')->where('sub_institute_id', QAS_TENANT)->where('role_key', 'administrator')->pluck('id')->map(fn ($v) => (int) $v)->all();
$admins = $adminProfiles === [] ? [] : DB::table('tbluser')->where('sub_institute_id', QAS_TENANT)->whereIn('user_profile_id', $adminProfiles)->where('status', 1)->get(['id', 'user_profile_id'])->all();
if (count($adminProfiles) !== 1 || count($admins) !== 1) {
    fwrite(STDERR, 'refusing: tenant ' . QAS_TENANT . ' should hold exactly one administrator profile with exactly one active user; found ' . count($adminProfiles) . ' / ' . count($admins) . "\n");
    exit(3);
}
$adminId = (int) $admins[0]->id;
$adminProfile = (int) $admins[0]->user_profile_id;
if (! DB::table('tblgroupwise_rights_g2g')->where('profile_id', $adminProfile)->where('menu_id', $menu['social'])->where('can_view', 1)->where('can_add', 1)->where('can_edit', 1)->where('can_delete', 1)->exists()) {
    fwrite(STDERR, "refusing: the Admin profile $adminProfile has no full rights on the Social Media Publishing row\n");
    exit(3);
}
foreach (['g2g_data_connectors', 'g2g_social_posts', 'g2g_social_post_targets', 'g2g_social_post_events', 'g2g_social_agents', 'g2g_social_agent_runs', 'g2g_signal_products', 'g2g_product_offers'] as $t) {
    foreach ([QAS_TENANT, QAS_OUTSIDER] as $tenant) {
        if (DB::table($t)->where('sub_institute_id', $tenant)->exists()) {
            fwrite(STDERR, "refusing: $t already holds rows of tenant $tenant\n");
            exit(3);
        }
    }
}
if (DB::table('tbluser')->where('sub_institute_id', QAS_OUTSIDER)->exists() || DB::table('tbluserprofilemaster')->where('sub_institute_id', QAS_OUTSIDER)->exists()) {
    fwrite(STDERR, 'refusing: tenant ' . QAS_OUTSIDER . " is not empty\n");
    exit(3);
}
foreach (['qas_writer' => 'qas.writer@example.invalid', 'qas_outsider' => 'qas.outsider@example.invalid'] as $name => $email) {
    if (DB::table('tbluser')->where('user_name', $name)->orWhere('email', $email)->exists()) {
        fwrite(STDERR, "refusing: a user $name / $email already exists\n");
        exit(3);
    }
}

// ---- the "before" picture, taken before the first write
$before = qas_snapshot();
file_put_contents(qas_dir() . '/snapshot-before.json', json_encode($before, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
$now = now();
$manifest = ['seeded_at' => $now->toDateTimeString() . ' UTC', 'tenant' => QAS_TENANT, 'outsider_tenant' => QAS_OUTSIDER, 'menu_ids' => $menu, 'admin_user_id' => $adminId, 'admin_profile_id' => $adminProfile,
    'employee_user_id_preexisting' => 844, 'rights_ids' => [], 'connector_ids' => [], 'token_ids' => [], 'created_users' => [], 'created_profiles' => [], 'product_ids' => [], 'offer_ids' => []];
$save = function () use (&$manifest, $manifestFile) {
    file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
};
$save();

$secrets = [];
$mint = function (int $userId, string $label) use (&$manifest, &$secrets, $save) {
    $new = tbluserModel::findOrFail($userId)->createToken('qas-' . $label, ['*'], now()->addHours(6));
    $manifest['token_ids'][] = (int) $new->accessToken->id;
    $secrets[$label] = $new->plainTextToken;
    $save();
};

// ---- the writer: profile, rights, user
$writerProfile = DB::table('tbluserprofilemaster')->insertGetId([
    'name' => 'QAS Writer', 'description' => 'QA-STACK rehearsal: an employee who may write posts (throw-away)', 'sort_order' => 99, 'status' => 1,
    'sub_institute_id' => QAS_TENANT, 'role_key' => 'employee', 'created_at' => $now, 'updated_at' => $now,
]);
$manifest['created_profiles'][] = (int) $writerProfile;
$save();
foreach ([[$menu['sales'], 1, 0, 0, 0], [$menu['marketing'], 1, 0, 0, 0], [$menu['social'], 1, 1, 1, 1]] as [$menuId, $v, $a, $e, $d]) {
    $manifest['rights_ids'][] = (int) DB::table('tblgroupwise_rights_g2g')->insertGetId([
        'menu_id' => $menuId, 'profile_id' => $writerProfile, 'can_view' => $v, 'can_add' => $a, 'can_edit' => $e, 'can_delete' => $d, 'dashboard_right' => 0, 'is_mobile' => 0,
        'sub_institute_id' => (string) QAS_TENANT, 'created_at' => $now,
    ]);
}
$save();
$writerId = (int) DB::table('tbluser')->insertGetId([
    'user_name' => 'qas_writer', 'password' => Hash::make(Str::random(48)), 'first_name' => 'QAS', 'last_name' => 'Writer', 'email' => 'qas.writer@example.invalid',
    'user_profile_id' => $writerProfile, 'sub_institute_id' => QAS_TENANT, 'is_admin' => 0, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
]);
$manifest['created_users'][] = $writerId;
$save();
$outsiderId = (int) DB::table('tbluser')->insertGetId([
    'user_name' => 'qas_outsider', 'password' => Hash::make(Str::random(48)), 'first_name' => 'QAS', 'last_name' => 'Outsider', 'email' => 'qas.outsider@example.invalid',
    'user_profile_id' => $adminProfile, 'sub_institute_id' => QAS_OUTSIDER, 'is_admin' => 0, 'status' => 1, 'created_at' => $now, 'updated_at' => $now,
]);
$manifest['created_users'][] = $outsiderId;
$save();

$mint($adminId, 'admin');
$mint($writerId, 'writer');
$mint($outsiderId, 'outsider');

// ---- connectors (fake tokens)
$fake = [];
$tok = fn (string $what) => 'qasfake-' . $what . '-' . bin2hex(random_bytes(14));
$specs = [
    'facebook' => ['tenant' => QAS_TENANT, 'type' => 'facebook_page', 'name' => 'QAS Facebook Page', 'account' => '9990000000101', 'enabled' => true],
    'instagram' => ['tenant' => QAS_TENANT, 'type' => 'instagram_business', 'name' => 'QAS Instagram', 'account' => '9990000000102', 'enabled' => true],
    'facebook_off' => ['tenant' => QAS_TENANT, 'type' => 'facebook_page', 'name' => 'QAS Facebook (publishing not switched on)', 'account' => '9990000000104', 'enabled' => false],
    'foreign' => ['tenant' => QAS_OUTSIDER, 'type' => 'facebook_page', 'name' => 'QAS Foreign Page', 'account' => '9990000000201', 'enabled' => true],
];
foreach ($specs as $key => $s) {
    $read = $tok($key . '-read');
    $publish = $s['enabled'] ? $tok($key . '-publish') : null;
    $row = [
        'sub_institute_id' => $s['tenant'], 'type' => $s['type'], 'name' => $s['name'], 'product_key' => 'social', 'external_account_id' => $s['account'], 'account_name' => $s['name'],
        'connection_status' => 'connected', 'connected_at' => $now, 'created_by' => $adminId, 'credentials' => ['access_token' => $read],
    ];
    if ($s['enabled']) {
        $row += ['publish_status' => 'granted', 'publish_account_id' => $s['account'], 'publish_credentials' => ['access_token' => $publish], 'publish_connected_at' => $now, 'publish_connected_by' => $adminId];
    }
    $connector = DataConnector::create($row);
    $manifest['connector_ids'][$key] = (int) $connector->id;
    $fake[(string) $connector->id] = ['key' => $key, 'type' => $s['type'], 'account' => $s['account'], 'read' => $read, 'publish' => $publish];
    $save();
}

// ---- the Product Portfolio: three custom products with their offers (direct rows: no product-master side effects)
$products = [
    ['key' => 'qasfeedesk', 'label' => 'QAS Fee Desk', 'offer' => 'QAS Fee Desk Core', 'readiness' => 'Live', 'does' => 'Tracks unpaid fee invoices and sends reminders to parents before the due date.', 'needs' => ['fee dues follow-up'], 'segments' => ['private schools']],
    ['key' => 'qastimetable', 'label' => 'QAS Timetable', 'offer' => 'QAS Timetable Planner', 'readiness' => 'In development', 'does' => 'Builds the weekly class timetable and shows clashes between teachers.', 'needs' => ['timetable planning'], 'segments' => ['private schools']],
    ['key' => 'qasreports', 'label' => 'QAS Report Cards', 'offer' => 'QAS Report Card Maker', 'readiness' => 'Planned', 'does' => 'Prepares term report cards from the marks the teachers enter.', 'needs' => ['report cards'], 'segments' => ['private schools']],
];
foreach ($products as $p) {
    $portfolio = [$p['label'], '__meta__' => ['description' => $p['does'], 'category' => null, 'logo' => null]];
    $manifest['product_ids'][] = (int) DB::table('g2g_signal_products')->insertGetId([
        'sub_institute_id' => QAS_TENANT, 'key' => $p['key'], 'label' => $p['label'], 'business_fit' => $p['key'], 'icp_product_line' => $p['key'], 'portfolio_names' => json_encode($portfolio),
        'status' => 'active', 'created_by' => $adminId, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $manifest['offer_ids'][] = (int) DB::table('g2g_product_offers')->insertGetId([
        'sub_institute_id' => QAS_TENANT, 'offer_id' => 'QAS-' . strtoupper($p['key']), 'name' => $p['offer'], 'parent_product' => $p['label'], 'what_it_does' => $p['does'],
        'needs_solved' => json_encode($p['needs']), 'primary_segments' => json_encode($p['segments']), 'readiness_status' => $p['readiness'], 'created_by' => $adminId, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $save();
}

// ---- the secrets (never printed)
@mkdir($work, 0777, true);
file_put_contents($work . '/token-admin.secret', $secrets['admin'] . "\n");
file_put_contents($work . '/token-writer.secret', $secrets['writer'] . "\n");
file_put_contents($work . '/token-outsider.secret', $secrets['outsider'] . "\n");
file_put_contents($work . '/fake-platform-tokens.secret', json_encode($fake, JSON_PRETTY_PRINT) . "\n");

$manifest['finished'] = true;
$save();

qas_out([
    'seeded' => true, 'database' => $facts, 'tenant' => QAS_TENANT, 'admin_user_id' => $adminId, 'admin_profile_id' => $adminProfile, 'writer_profile_id' => (int) $writerProfile, 'writer_user_id' => $writerId,
    'outsider_user_id' => $outsiderId, 'connector_ids' => $manifest['connector_ids'], 'product_ids' => $manifest['product_ids'], 'offer_ids' => $manifest['offer_ids'], 'rights_ids' => $manifest['rights_ids'],
    'token_row_ids' => $manifest['token_ids'], 'files_written_but_not_shown' => ['token-admin.secret', 'token-writer.secret', 'token-outsider.secret', 'fake-platform-tokens.secret'], 'before_snapshot' => 'snapshot-before.json',
]);
