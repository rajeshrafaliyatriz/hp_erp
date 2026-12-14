<?php
/**
 * READ-ONLY database audit for the Roles and Permissions review (14 Dec 2026).
 *
 *   php Docs/platform-services/roles-permissions/_evidence/rp_db_audit.php [connection]
 *
 * SELECT only. Counts and ids, never names, e-mails or other personal data. The connection defaults to the app's own (dev, 202.47.117.220);
 * pass `live` or `db3` only with the owner's word (it is a read, but it is the production database).
 *
 * Every query is wrapped, so one missing column on one host is reported as "error" instead of ending the run (a migration is not a schema:
 * the two hosts have diverged before).
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$db = DB::connection($conn);
$out = ['connection' => $conn, 'host' => config("database.connections.$conn.host"), 'database' => config("database.connections.$conn.database"), 'at' => date('c')];

function q(string $label, callable $fn, array &$out): void
{
    try {
        $out[$label] = $fn();
    } catch (Throwable $e) {
        $out[$label] = ['error' => substr($e->getMessage(), 0, 240)];
    }
}

$R = 'tblgroupwise_rights_g2g';
$P = 'tbluserprofilemaster';
$M = 'tblmenumaster_g2g';
$U = 'tbluser';
$RP_LINK = '/module/organizational-management/user-management/role-and-permissions';

// 0. The schema as this host really has it
foreach ([$R, $P, $M] as $t) {
    q("columns:$t", fn () => collect($db->select("SHOW COLUMNS FROM `$t`"))->map(fn ($c) => $c->Field . ' ' . $c->Type . ($c->Null === 'YES' ? ' NULL' : '') . ($c->Key ? ' ' . $c->Key : ''))->all(), $out);
}

// 1. Sizes
q('counts', fn () => [
    'rights_rows' => $db->table($R)->count(),
    'profiles_all' => $db->table($P)->count(),
    'profiles_active_not_deleted' => $db->table($P)->where('status', 1)->whereNull('deleted_at')->count(),
    'profiles_soft_deleted' => $db->table($P)->whereNotNull('deleted_at')->count(),
    'menus_all' => $db->table($M)->count(),
    'menus_status1' => $db->table($M)->where('status', 1)->whereNull('deleted_at')->count(),
    'menus_status0' => $db->table($M)->where('status', 0)->whereNull('deleted_at')->count(),
    'menus_soft_deleted' => $db->table($M)->whereNotNull('deleted_at')->count(),
], $out);

// 2. Shape of the tenant stamp on rights rows
q('rights_tenant_stamp_shape', fn () => [
    'null' => $db->table($R)->whereNull('sub_institute_id')->count(),
    'empty' => $db->table($R)->where('sub_institute_id', '')->count(),
    'csv' => $db->table($R)->where('sub_institute_id', 'like', '%,%')->count(),
    'single_id' => $db->table($R)->whereRaw("sub_institute_id REGEXP '^[0-9]+$'")->count(),
], $out);

// 3. Duplicate (profile, menu) pairs: which row wins is arbitrary
q('rights_duplicate_profile_menu_pairs', fn () => (int) $db->selectOne("SELECT COUNT(*) AS n FROM (SELECT profile_id, menu_id FROM `$R` GROUP BY profile_id, menu_id HAVING COUNT(*) > 1) d")->n, $out);

// 4. Orphans
q('rights_orphan_profile', fn () => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$R` r LEFT JOIN `$P` p ON p.id = r.profile_id WHERE p.id IS NULL")->n, $out);
q('rights_profile_soft_deleted', fn () => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$R` r JOIN `$P` p ON p.id = r.profile_id WHERE p.deleted_at IS NOT NULL")->n, $out);
q('rights_orphan_menu', fn () => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$R` r LEFT JOIN `$M` m ON m.id = r.menu_id WHERE m.id IS NULL")->n, $out);
q('rights_on_soft_deleted_menu', fn () => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$R` r JOIN `$M` m ON m.id = r.menu_id WHERE m.deleted_at IS NOT NULL")->n, $out);

// 5. Rights rows whose single-id tenant stamp disagrees with the profile's organisation
q('rights_stamp_disagrees_with_profile_tenant', fn () => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$R` r JOIN `$P` p ON p.id = r.profile_id WHERE r.sub_institute_id REGEXP '^[0-9]+$' AND CAST(r.sub_institute_id AS UNSIGNED) <> p.sub_institute_id")->n, $out);

// 6. Profiles
q('profiles_per_tenant', fn () => $db->table($P)->whereNull('deleted_at')->groupBy('sub_institute_id')->selectRaw('sub_institute_id, COUNT(*) AS n, SUM(role_key IS NULL OR role_key = "") AS no_role_key')->orderBy('sub_institute_id')->get()->map(fn ($r) => (array) $r)->all(), $out);
q('profiles_duplicate_names_in_a_tenant', fn () => $db->select("SELECT sub_institute_id, LOWER(TRIM(name)) AS name_key, COUNT(*) AS n FROM `$P` WHERE deleted_at IS NULL GROUP BY sub_institute_id, LOWER(TRIM(name)) HAVING COUNT(*) > 1 ORDER BY n DESC LIMIT 30"), $out);
q('profiles_named_like_legacy_admin_without_role_key', fn () => $db->select("SELECT id, sub_institute_id, name FROM `$P` WHERE deleted_at IS NULL AND (role_key IS NULL OR role_key = '') AND LOWER(TRIM(name)) IN ('admin','administrator','organization administrator','hr') ORDER BY sub_institute_id, id LIMIT 60"), $out);
q('profiles_is_system_distribution', fn () => $db->table($P)->whereNull('deleted_at')->groupBy('is_system')->selectRaw('is_system, COUNT(*) AS n')->get()->map(fn ($r) => (array) $r)->all(), $out);
q('active_profiles_with_zero_rights_rows', fn () => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$P` p WHERE p.deleted_at IS NULL AND p.status = 1 AND NOT EXISTS (SELECT 1 FROM `$R` r WHERE r.profile_id = p.id)")->n, $out);
q('active_profiles_with_zero_view_rights', fn () => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$P` p WHERE p.deleted_at IS NULL AND p.status = 1 AND NOT EXISTS (SELECT 1 FROM `$R` r WHERE r.profile_id = p.id AND r.can_view = 1)")->n, $out);

// 7. Users and their roles
q('users_counts', fn () => [
    'users_not_deleted' => $db->table($U)->whereNull('deleted_at')->count(),
    'users_active' => $db->table($U)->whereNull('deleted_at')->where('status', 1)->count(),
    'users_without_profile' => $db->table($U)->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('user_profile_id')->orWhere('user_profile_id', 0))->count(),
], $out);
q('users_pointing_at_a_missing_profile', fn () => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$U` u LEFT JOIN `$P` p ON p.id = u.user_profile_id WHERE u.deleted_at IS NULL AND u.user_profile_id > 0 AND p.id IS NULL")->n, $out);
q('users_pointing_at_a_soft_deleted_profile', fn () => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$U` u JOIN `$P` p ON p.id = u.user_profile_id WHERE u.deleted_at IS NULL AND p.deleted_at IS NOT NULL")->n, $out);
q('users_whose_profile_belongs_to_another_tenant', fn () => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$U` u JOIN `$P` p ON p.id = u.user_profile_id WHERE u.deleted_at IS NULL AND u.sub_institute_id <> p.sub_institute_id")->n, $out);
q('users_is_admin_flag_vs_admin_role', fn () => $db->select("SELECT SUM(u.is_admin = 1) AS flagged_admin, SUM(u.is_admin = 1 AND (p.role_key IS NULL OR p.role_key <> 'administrator')) AS flagged_but_profile_not_administrator, SUM(u.is_admin = 0 AND p.role_key = 'administrator') AS administrator_profile_but_not_flagged FROM `$U` u LEFT JOIN `$P` p ON p.id = u.user_profile_id WHERE u.deleted_at IS NULL AND u.status = 1")[0], $out);
q('tenants_without_an_active_administrator_by_role_key', fn () => $db->select("SELECT p.sub_institute_id, COUNT(DISTINCT p.id) AS admin_profiles, SUM(u.id IS NOT NULL) AS active_admin_users FROM `$P` p LEFT JOIN `$U` u ON u.user_profile_id = p.id AND u.deleted_at IS NULL AND u.status = 1 WHERE p.deleted_at IS NULL AND p.role_key = 'administrator' GROUP BY p.sub_institute_id HAVING active_admin_users = 0 OR active_admin_users IS NULL"), $out);

// 8. Rights consistency: actions without view, children without the parent's view
q('rights_action_without_view', fn () => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$R` WHERE can_view = 0 AND (can_add = 1 OR can_edit = 1 OR can_delete = 1)")->n, $out);
q('rights_child_view_without_parent_view', fn () => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$R` c JOIN `$M` m ON m.id = c.menu_id AND m.parent_id > 0 WHERE c.can_view = 1 AND NOT EXISTS (SELECT 1 FROM `$R` pr WHERE pr.profile_id = c.profile_id AND pr.menu_id = m.parent_id AND pr.can_view = 1)")->n, $out);

// 9. What a matrix save would wipe today: rights the editor cannot show (hidden menu rows), per profile owner organisation
q('rights_on_menus_the_matrix_does_not_list', function () use ($db, $R, $P, $M) {
    $editable = "(m.status = 1 OR m.access_link LIKE '/platform-services/%' OR m.access_link = '/platform-services' OR m.access_link = '/settings?s=audit' OR m.access_link = '/documents' OR m.access_link LIKE '/ai/%')";

    return [
        'rows_total' => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$R` r JOIN `$M` m ON m.id = r.menu_id WHERE m.deleted_at IS NULL AND NOT $editable AND (r.can_view=1 OR r.can_add=1 OR r.can_edit=1 OR r.can_delete=1)")->n,
        'profiles_affected' => (int) $db->selectOne("SELECT COUNT(DISTINCT r.profile_id) AS n FROM `$R` r JOIN `$M` m ON m.id = r.menu_id WHERE m.deleted_at IS NULL AND NOT $editable AND (r.can_view=1 OR r.can_add=1 OR r.can_edit=1 OR r.can_delete=1)")->n,
        'hidden_menus_that_hold_rights' => $db->select("SELECT m.id, m.menu_name, m.status, COUNT(*) AS rows_with_rights FROM `$R` r JOIN `$M` m ON m.id = r.menu_id WHERE m.deleted_at IS NULL AND NOT $editable AND (r.can_view=1 OR r.can_add=1 OR r.can_edit=1 OR r.can_delete=1) GROUP BY m.id, m.menu_name, m.status ORDER BY rows_with_rights DESC LIMIT 25"),
    ];
}, $out);

// 10. Is the individual (per person) override ever used?
q('rights_tristate_columns_in_use', fn () => $db->selectOne("SELECT SUM(right_view IS NOT NULL) AS view_set, SUM(right_add IS NOT NULL) AS add_set, SUM(right_edit IS NOT NULL) AS edit_set, SUM(right_delete IS NOT NULL) AS delete_set FROM `$R`"), $out);

// 11. Lock-out check: does each organisation's administrator profile still hold view on Role and Permissions?
q('administrator_profiles_without_view_on_role_and_permissions', function () use ($db, $R, $P, $M, $RP_LINK) {
    $menuId = $db->table($M)->where('access_link', $RP_LINK)->whereNull('deleted_at')->value('id');
    if (!$menuId) {
        return ['menu_id' => null];
    }

    return [
        'menu_id' => (int) $menuId,
        'rows' => $db->select("SELECT p.id AS profile_id, p.sub_institute_id FROM `$P` p WHERE p.deleted_at IS NULL AND p.role_key = 'administrator' AND NOT EXISTS (SELECT 1 FROM `$R` r WHERE r.profile_id = p.id AND r.menu_id = ? AND r.can_view = 1) ORDER BY p.sub_institute_id", [$menuId]),
    ];
}, $out);
q('non_administrator_profiles_with_view_on_role_and_permissions', function () use ($db, $R, $P, $M, $RP_LINK) {
    $menuId = $db->table($M)->where('access_link', $RP_LINK)->whereNull('deleted_at')->value('id');

    return $menuId ? $db->select("SELECT p.id AS profile_id, p.sub_institute_id, COALESCE(NULLIF(p.role_key,''),'(none)') AS role_key FROM `$R` r JOIN `$P` p ON p.id = r.profile_id WHERE r.menu_id = ? AND r.can_view = 1 AND p.deleted_at IS NULL AND (p.role_key IS NULL OR p.role_key <> 'administrator') ORDER BY p.sub_institute_id", [$menuId]) : [];
}, $out);

// 11b. Follow-ups (second pass): who is affected, as ids only
q('users_on_a_profile_with_zero_view_rights', fn () => (int) $db->selectOne("SELECT COUNT(*) AS n FROM `$U` u JOIN `$P` p ON p.id = u.user_profile_id WHERE u.deleted_at IS NULL AND u.status = 1 AND p.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM `$R` r WHERE r.profile_id = p.id AND r.can_view = 1)")->n, $out);
q('users_whose_profile_belongs_to_another_tenant_ids', fn () => $db->select("SELECT u.id AS user_id, u.sub_institute_id AS user_tenant, u.user_profile_id, p.sub_institute_id AS profile_tenant, COALESCE(NULLIF(p.role_key,''),'(none)') AS role_key, u.status FROM `$U` u JOIN `$P` p ON p.id = u.user_profile_id WHERE u.deleted_at IS NULL AND u.sub_institute_id <> p.sub_institute_id"), $out);
q('users_flagged_admin_but_profile_not_administrator_ids', fn () => $db->select("SELECT u.id AS user_id, u.sub_institute_id AS tenant, u.user_profile_id, COALESCE(NULLIF(p.role_key,''),'(none)') AS role_key, LOWER(TRIM(p.name)) IN ('admin','administrator','organization administrator','hr') AS legacy_name_match FROM `$U` u LEFT JOIN `$P` p ON p.id = u.user_profile_id WHERE u.deleted_at IS NULL AND u.status = 1 AND u.is_admin = 1 AND (p.role_key IS NULL OR p.role_key <> 'administrator')"), $out);
q('rights_child_view_without_parent_view_breakdown', fn () => $db->select("SELECT CASE WHEN pm.status = 0 THEN 'parent menu is hidden (status 0)' WHEN pm.id IS NULL THEN 'parent row missing' ELSE 'parent menu is listed' END AS why, COUNT(*) AS n, COUNT(DISTINCT c.profile_id) AS profiles FROM `$R` c JOIN `$M` m ON m.id = c.menu_id AND m.parent_id > 0 LEFT JOIN `$M` pm ON pm.id = m.parent_id WHERE c.can_view = 1 AND NOT EXISTS (SELECT 1 FROM `$R` pr WHERE pr.profile_id = c.profile_id AND pr.menu_id = m.parent_id AND pr.can_view = 1) GROUP BY why"), $out);
q('role_creation_names_that_collide_with_the_legacy_admin_names', fn () => $db->select("SELECT sub_institute_id, COUNT(*) AS n FROM `$P` WHERE deleted_at IS NULL AND is_system IS NULL AND LOWER(TRIM(name)) IN ('admin','administrator','organization administrator','hr') GROUP BY sub_institute_id"), $out);

// 12. Audit trail
q('audit_rights_changed_events', fn () => [
    'g2g_event' => (int) $db->table('g2g_event')->where('type', 'rights.changed')->count(),
    'g2g_audit_log' => (int) $db->table('g2g_audit_log')->where('type', 'rights.changed')->count(),
], $out);

$file = __DIR__ . '/db-audit-' . $conn . '-' . date('Ymd') . '.json';
file_put_contents($file, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
fwrite(STDERR, "\nsaved: $file\n");
