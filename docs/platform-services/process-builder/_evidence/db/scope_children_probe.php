<?php
/**
 * READ-ONLY: the children of one module row, with the menu row's own tenant column and the tenant's Administrator right on each, so that "which sub-modules does this
 * organisation really have" is decided from the rights (how the sidebar decides) and not only from the menu row's `sub_institute_id` text.
 *
 *   php scope_children_probe.php <connection> <tenant> <root menu id>        e.g.  php scope_children_probe.php live 6 456
 *
 * SELECT only; the session is made read-only first.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$tenant = (int) ($argv[2] ?? 0);
$root = (int) ($argv[3] ?? 0);
$db = DB::connection($conn);
$db->statement('SET SESSION TRANSACTION READ ONLY');

$admin = $db->selectOne("SELECT id FROM tbluserprofilemaster WHERE sub_institute_id = ? AND (role_key = 'administrator' OR name = 'Admin') ORDER BY id LIMIT 1", [$tenant]);
$rootRow = $db->selectOne('SELECT id, menu_name, access_link, status, level, sub_institute_id FROM tblmenumaster_g2g WHERE id = ?', [$root]);
$children = $db->select(
    "SELECT m.id, m.menu_name, m.access_link, m.status, m.level, m.deleted_at, m.sub_institute_id,
            (SELECT r.can_view FROM tblgroupwise_rights_g2g r WHERE r.menu_id = m.id AND r.profile_id = ? LIMIT 1) AS admin_can_view
       FROM tblmenumaster_g2g m WHERE m.parent_id = ? ORDER BY m.sort_order, m.id",
    [$admin->id ?? 0, $root]
);

echo json_encode(['connection' => $conn, 'tenant' => $tenant, 'admin_profile_id' => $admin->id ?? null, 'root' => $rootRow, 'children' => $children], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
