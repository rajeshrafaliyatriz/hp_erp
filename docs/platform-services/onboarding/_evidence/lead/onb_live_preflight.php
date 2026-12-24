<?php
/**
 * LEAD: READ-ONLY preflight of the live database (128.199.17.97, connections `live` = `db3`) before the two Onboarding migrations. Nothing here writes.
 *
 *   php Docs/platform-services/onboarding/_evidence/lead/onb_live_preflight.php [connection=live]
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? 'live';
$db = DB::connection($conn);
$cfg = fn (string $c) => config("database.connections.$c");
echo "connection: $conn  host: {$cfg($conn)['host']}  database: {$cfg($conn)['database']}\n";
foreach (['live', 'db3'] as $c) {
    echo "  config $c -> host {$cfg($c)['host']} database {$cfg($c)['database']}\n";
}
echo 'live and db3 are the same database: ', ($cfg('live')['host'] === $cfg('db3')['host'] && $cfg('live')['database'] === $cfg('db3')['database']) ? 'YES' : 'NO', "\n";

$v = $db->selectOne('SELECT VERSION() v, @@sql_mode m, @@explicit_defaults_for_timestamp e, DATABASE() d');
echo "version {$v->v}  database {$v->d}\n  sql_mode {$v->m}\n  explicit_defaults_for_timestamp {$v->e}\n";

$names = ['2027_01_20_100000_create_g2g_onboarding_state', '2027_01_20_100100_add_onboarding_menu_row'];
echo "\n-- migrations table --\n";
$total = $db->table('migrations')->count();
echo "recorded: $total; my two recorded? ", json_encode($db->table('migrations')->whereIn('migration', $names)->pluck('migration')->all()), "\n";
echo 'newest 4 recorded: ', json_encode($db->table('migrations')->orderByDesc('id')->limit(4)->pluck('migration')->all()), "\n";

$exists = fn (string $t) => $db->select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$t]) !== [];
echo "\n-- objects --\n";
echo 'g2g_onboarding_state exists: ', $exists('g2g_onboarding_state') ? 'YES' : 'no', "\n";
echo 'zz_probe_g2g_onboarding_state exists (a leftover probe): ', $exists('zz_probe_g2g_onboarding_state') ? 'YES' : 'no', "\n";
echo 'menu row /platform-services/onboarding exists: ', $db->table('tblmenumaster_g2g')->where('access_link', '/platform-services/onboarding')->exists() ? 'YES' : 'no', "\n";
echo 'menu root id 1: ', json_encode($db->table('tblmenumaster_g2g')->where('id', 1)->first(['id', 'menu_name', 'parent_id', 'status'])), "\n";
echo 'sibling hidden rows on live: ', json_encode($db->table('tblmenumaster_g2g')->where('access_link', 'like', '/platform-services/%')->get(['id', 'access_link', 'parent_id', 'status'])->map(fn ($r) => "{$r->id} {$r->access_link} parent={$r->parent_id} status={$r->status}")->all()), "\n";

echo "\n-- columns the menu migration inserts into --\n";
$need = [
    'tblmenumaster_g2g' => ['menu_name', 'parent_id', 'level', 'page_type', 'access_link', 'icon', 'status', 'sort_order', 'sub_institute_id', 'menu_type', 'created_at', 'updated_at'],
    'tblgroupwise_rights_g2g' => ['sub_institute_id', 'menu_id', 'profile_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile', 'created_at'],
];
foreach ($need as $table => $cols) {
    $have = array_map(fn ($r) => $r->COLUMN_NAME, $db->select('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]));
    $missing = array_values(array_diff($cols, $have));
    echo "$table: " . count($have) . ' columns; missing for the migration: ' . json_encode($missing) . "\n";
}

echo "\n-- who would be granted --\n";
$admins = $db->table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name'])->filter(fn ($p) => RoleKey::fromProfile($p) === 'administrator');
echo 'Administrator profiles: ', $admins->count(), ' (of ', $db->table('tbluserprofilemaster')->count(), ' profiles); tenants: ', json_encode($admins->pluck('sub_institute_id')->unique()->values()->all()), "\n";
echo 'tblmenumaster_g2g rows: ', $db->table('tblmenumaster_g2g')->count(), '; tblgroupwise_rights_g2g rows: ', $db->table('tblgroupwise_rights_g2g')->count(), "\n";
echo "\n-- the catalogue's other dependencies on this host (read-only) --\n";
foreach (['g2g_integration_credentials', 'org_locations', 'g2g_automation', 'hrms_shifts', 'g2g_product_master', 'g2g_simulation_progress', 'tenant_readiness_gate', 'user_onboarding_status', 'g2g_event', 'org_details'] as $t) {
    echo str_pad($t, 30), $exists($t) ? 'exists' : 'MISSING', "\n";
}
