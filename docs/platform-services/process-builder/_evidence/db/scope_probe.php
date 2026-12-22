<?php
/**
 * READ-ONLY: why does the module list of the new Process builder show the modules it shows? (Process Builder, 15 Dec 2026)
 *
 *   php scope_probe.php <connection> <tenant>      e.g.  php scope_probe.php live 6
 *
 * Lists every level-1 menu row visible to the tenant, whether the tenant's Administrator profile holds View on it (the rule ModuleEnablementController uses, and the new
 * ScopeCatalog follows), and how many level-2 rows it has, next to what `ScopeCatalog::for($tenant)` returns on that connection. SELECT only; session made read-only.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$tenant = (int) ($argv[2] ?? 0);
$db = DB::connection($conn);
$db->statement('SET SESSION TRANSACTION READ ONLY');

$admin = $db->selectOne("SELECT id, name, role_key FROM tbluserprofilemaster WHERE sub_institute_id = ? AND (role_key = 'administrator' OR name = 'Admin') ORDER BY id LIMIT 1", [$tenant]);
$rows = $db->select(
    "SELECT m.id, m.menu_name, m.access_link, m.status, m.sub_institute_id AS menu_tenant,
            (SELECT COUNT(*) FROM tblmenumaster_g2g c WHERE c.parent_id = m.id AND c.status = 1 AND c.deleted_at IS NULL AND c.access_link NOT LIKE '/platform-services%' AND (c.sub_institute_id IS NULL OR c.sub_institute_id = ?)) AS visible_children,
            (SELECT COUNT(*) FROM tblmenumaster_g2g c WHERE c.parent_id = m.id AND c.status = 1 AND c.deleted_at IS NULL AND c.access_link NOT LIKE '/platform-services%') AS children_any_tenant,
            (SELECT r.can_view FROM tblgroupwise_rights_g2g r WHERE r.menu_id = m.id AND r.profile_id = ? LIMIT 1) AS admin_can_view
       FROM tblmenumaster_g2g m
      WHERE m.parent_id = 0 AND m.deleted_at IS NULL AND (m.sub_institute_id IS NULL OR m.sub_institute_id = ?)
      ORDER BY m.sort_order, m.id",
    [$tenant, $admin->id ?? 0, $tenant]
);

$out = ['connection' => $conn, 'tenant' => $tenant, 'admin_profile_id' => $admin->id ?? null, 'level1_rows' => $rows];

// what the new catalogue says on the same connection (it reads the default connection, so this only agrees when $conn is the default)
if ($conn === config('database.default')) {
    $cat = App\Domain\Process\Scope\ScopeCatalog::for($tenant);
    $out['catalogue_modules'] = array_map(fn ($m) => ['key' => $m['key'], 'label' => $m['label'], 'submodules' => count($m['submodules'])], $cat['modules']);
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
