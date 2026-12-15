<?php
/**
 * READ-ONLY (session made read-only first): who holds which tick on the six Platform Services > Workflow module rows, per connection.
 * Run from the hp_erp root:  php <this file> live|mysql
 */
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require_once 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? 'live';
$db = DB::connection($conn);
$db->statement('SET SESSION TRANSACTION READ ONLY');

echo "== $conn " . config("database.connections.$conn.host") . "\n";

$rows = $db->select("SELECT id, access_link, status, sub_institute_id FROM tblmenumaster_g2g WHERE access_link LIKE '/platform-services/workflow?module=%' ORDER BY access_link");
echo "module rows: " . count($rows) . "\n";
foreach ($rows as $r) {
    echo "  menu {$r->id}  {$r->access_link}  status={$r->status}  sub_institute_id=" . var_export($r->sub_institute_id, true) . "\n";
}

$ids = array_map(fn ($r) => (int) $r->id, $rows);
if ($ids === []) {
    exit(0);
}
$in = implode(',', $ids);

$grants = $db->select("SELECT m.access_link, p.id AS profile_id, p.name, p.role_key, r.sub_institute_id AS r_sub, r.can_view, r.can_add, r.can_edit, r.can_delete
    FROM tblmenumaster_g2g m JOIN tblgroupwise_rights_g2g r ON r.menu_id = m.id JOIN tbluserprofilemaster p ON p.id = r.profile_id
    WHERE m.id IN ($in) ORDER BY m.access_link, p.id");
echo "rights rows on those menu rows: " . count($grants) . "\n";

$byModule = [];
foreach ($grants as $g) {
    $m = $g->access_link;
    $byModule[$m]['rows'] = ($byModule[$m]['rows'] ?? 0) + 1;
    foreach (['can_view', 'can_add', 'can_edit', 'can_delete'] as $c) {
        if ((int) $g->$c === 1) {
            $byModule[$m][$c] = ($byModule[$m][$c] ?? 0) + 1;
        }
    }
}
foreach ($byModule as $m => $v) {
    echo '  ' . $m . '  ' . json_encode($v) . "\n";
}

echo "-- rows that hold ANY of add/edit/delete (these people can write chains today):\n";
$writers = array_filter($grants, fn ($g) => (int) $g->can_add === 1 || (int) $g->can_edit === 1 || (int) $g->can_delete === 1);
foreach (array_slice($writers, 0, 40) as $g) {
    echo "  {$g->access_link} profile {$g->profile_id} '{$g->name}' role_key=" . var_export($g->role_key, true) . " org={$g->r_sub} V{$g->can_view} A{$g->can_add} E{$g->can_edit} D{$g->can_delete}\n";
}
echo "writers total: " . count($writers) . "\n";

echo "-- the central row's (module blank) administrator picture: profiles named like admin that hold a view tick on any module row:\n";
$adm = $db->select("SELECT DISTINCT p.id, p.name, p.role_key FROM tbluserprofilemaster p JOIN tblgroupwise_rights_g2g r ON r.profile_id = p.id WHERE r.menu_id IN ($in) AND (LOWER(p.name) LIKE '%admin%' OR LOWER(COALESCE(p.role_key,'')) LIKE '%admin%') ORDER BY p.id");
echo "  admin-like profiles with a row on a module row: " . count($adm) . "\n";
$admIds = array_map(fn ($a) => (int) $a->id, $adm);
$admWithoutWrite = 0;
foreach ($adm as $a) {
    $any = false;
    foreach ($grants as $g) {
        if ((int) $g->profile_id === (int) $a->id && ((int) $g->can_add === 1 || (int) $g->can_edit === 1 || (int) $g->can_delete === 1)) { $any = true; break; }
    }
    if (! $any) { $admWithoutWrite++; }
}
echo "  of which hold NO add/edit/delete tick on any module row: $admWithoutWrite\n";
echo "-- total administrator-like profiles on the server (any rights): " . $db->selectOne("SELECT COUNT(*) AS n FROM tbluserprofilemaster WHERE LOWER(name) LIKE '%admin%' OR LOWER(COALESCE(role_key,'')) LIKE '%admin%'")->n . "\n";
echo "-- live chains (g2g_platform_workflows): " . $db->selectOne('SELECT COUNT(*) AS n FROM g2g_platform_workflows')->n . "\n";
foreach ($db->select('SELECT id, sub_institute_id, flow_key, status, name FROM g2g_platform_workflows ORDER BY id') as $w) {
    echo "  chain {$w->id} org={$w->sub_institute_id} {$w->flow_key} [{$w->status}] {$w->name}\n";
}
