<?php
/**
 * READ-ONLY schema check (SHOW COLUMNS / SHOW TABLES literal statements only): does the database have every table and column the Roles and Permissions
 * code of 14 Dec 2026 reads or writes, and are the text columns it fills wide enough?
 *
 *   php Docs/platform-services/roles-permissions/_evidence/rp_db_schema_check.php [connection]
 *
 * "A migration is not a schema": dev and db3 have diverged before (db3 is MariaDB 10.1.48, not strict, so a too-narrow column truncates silently).
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$db = DB::connection($conn);

$needs = [
    'tbluserprofilemaster' => ['id', 'name', 'description', 'sort_order', 'status', 'sub_institute_id', 'client_id', 'role_key', 'is_system', 'data_scope', 'deleted_at', 'created_at', 'updated_at'],
    'tblgroupwise_rights_g2g' => ['id', 'menu_id', 'profile_id', 'can_view', 'can_add', 'can_edit', 'can_delete', 'dashboard_right', 'is_mobile', 'sub_institute_id', 'created_at'],
    'tblmenumaster_g2g' => ['id', 'menu_name', 'parent_id', 'level', 'page_type', 'access_link', 'icon', 'status', 'sort_order', 'sub_institute_id', 'deleted_at'],
    'tbluser' => ['id', 'user_name', 'first_name', 'last_name', 'email', 'password', 'sub_institute_id', 'user_profile_id', 'status', 'is_admin', 'deleted_at'],
    'g2g_event' => ['id', 'type', 'sub_institute_id', 'entity_type', 'entity_id', 'actor_id', 'payload', 'occurred_at'],
    'g2g_audit_log' => ['id', 'event_id', 'sub_institute_id', 'type', 'entity_type', 'entity_id', 'actor_id', 'detail', 'occurred_at'],
    'g2g_event_delivery' => ['id', 'event_id', 'consumer', 'status'],
    'tenant_setting' => ['sub_institute_id', 'setting_key', 'setting_value'],
    'platform_owners' => ['user_id'],
    'school_setup' => ['id', 'client_id'],
    'personal_access_tokens' => ['id', 'tokenable_type', 'tokenable_id', 'token', 'expires_at'],
];

$out = ['connection' => $conn, 'host' => config("database.connections.$conn.host"), 'at' => date('c'), 'tables' => []];

foreach ($needs as $table => $columns) {
    try {
        $rows = $db->select('SHOW COLUMNS FROM `' . $table . '`');
    } catch (Throwable $e) {
        $out['tables'][$table] = ['missing_table' => true, 'error' => substr($e->getMessage(), 0, 120)];
        continue;
    }
    $have = [];
    foreach ($rows as $r) {
        $have[$r->Field] = $r->Type;
    }
    $missing = array_values(array_diff($columns, array_keys($have)));
    $entry = ['missing_columns' => $missing];
    // the wide text columns that the new code fills
    foreach (['payload', 'detail', 'setting_value', 'setting_key'] as $wide) {
        if (isset($have[$wide]) && in_array($wide, $columns, true)) {
            $entry['type_of_' . $wide] = $have[$wide];
        }
    }
    $out['tables'][$table] = $entry;
}

// does the live code path find the screen's own menu row, and is a roles list query workable?
try {
    $out['screen_menu_row'] = $db->table('tblmenumaster_g2g')->where('access_link', '/module/organizational-management/user-management/role-and-permissions')->whereNull('deleted_at')->pluck('id')->all();
    $out['settings_audit_menu_row'] = $db->table('tblmenumaster_g2g')->where('access_link', '/settings?s=audit')->pluck('id')->all();
} catch (Throwable $e) {
    $out['menu_rows_error'] = substr($e->getMessage(), 0, 160);
}

echo json_encode($out, JSON_PRETTY_PRINT), "\n";
