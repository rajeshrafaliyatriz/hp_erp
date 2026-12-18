<?php
/**
 * CR-16 of the cold review (16 Dec 2026): `ScopeCatalog::enabledMenuIds` finds an organisation's Administrator profile as `role_key = 'administrator' OR name = 'Admin'` (the same two reads
 * as `ModuleEnablementController`). On live 30 of 42 profiles have a NULL `role_key`, so an organisation whose administrator profile is NOT named exactly "Admin" would get an empty module
 * list in the Process builder. This measures it. READ ONLY (the session is opened `READ ONLY`; SELECT only); prints counts and profile NAMES (no person).
 *
 *   php live_admin_profile_check.php [connection]        (default: live)         optional: --tenant=6
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$connection = 'live';
$tenant = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--tenant=')) {
        $tenant = (int) substr($arg, 9);
    } else {
        $connection = $arg;
    }
}
$db = DB::connection($connection);
$db->statement('SET SESSION TRANSACTION READ ONLY');
echo "connection: {$connection}, version ", $db->selectOne('SELECT VERSION() v')->v, "\n";

$where = fn (string $alias) => "({$alias}.role_key = 'administrator' OR {$alias}.name = 'Admin')";
$all = $db->selectOne('SELECT COUNT(*) n FROM school_setup')->n;
$without = $db->select("SELECT s.Id AS id, s.SchoolName AS name FROM school_setup s WHERE NOT EXISTS (SELECT 1 FROM tbluserprofilemaster p WHERE p.sub_institute_id = s.Id AND " . $where('p') . ') ORDER BY s.Id');
echo "organisations (school_setup rows): {$all}\n";
echo "organisations WITHOUT a profile the catalogue would take as the administrator: " . count($without) . "\n";
foreach (array_slice($without, 0, 40) as $row) {
    $names = $db->select('SELECT id, name, role_key FROM tbluserprofilemaster WHERE sub_institute_id = ? ORDER BY id', [$row->id]);
    echo '  - organisation ', $row->id, ' (', mb_substr((string) $row->name, 0, 40), '): profiles ', json_encode(array_map(fn ($p) => [$p->id, $p->name, $p->role_key], array_slice($names, 0, 8)), JSON_UNESCAPED_UNICODE), "\n";
}

if ($tenant !== null) {
    echo "--- organisation {$tenant}\n";
    foreach ($db->select('SELECT id, name, role_key FROM tbluserprofilemaster WHERE sub_institute_id = ? ORDER BY id', [$tenant]) as $p) {
        $found = ($p->role_key === 'administrator' || $p->name === 'Admin') ? '  <-- found as the administrator' : '';
        echo '  ', $p->id, ' | ', $p->name, ' | ', var_export($p->role_key, true), $found, "\n";
    }
}
