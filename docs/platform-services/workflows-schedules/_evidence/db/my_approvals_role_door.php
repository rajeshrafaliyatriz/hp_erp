<?php
/**
 * The owner's word of 15 Dec 2026 ("ok" to the recommendation): HR managers, department heads and reporting managers may open "My approvals"
 * (`/platform-services/my-approvals`): View and Edit. The screen lists only the questions put to the person who opens it, so the door is narrow by design.
 *
 *   php my_approvals_role_door.php <mysql|live> dry                      what WOULD be written (nothing is written)                  [default]
 *   php my_approvals_role_door.php <mysql|live> probe                    the same inserts into a scratch copy `zz_probe_door_roles`, then drops the copy
 *   php my_approvals_role_door.php <mysql|live> apply                    writes (one transaction, the inserted ids saved first, counts checked, read back)
 *   php my_approvals_role_door.php <mysql|live> undo <before-image.json> deletes exactly the rows apply() inserted, only where nobody changed them since
 *
 * Rules kept (DB-RULES.md, g2g-rights-table-traps):
 *   - Only INSERTS, and only where the person's role has no row on this menu row yet: nothing that somebody already set is overwritten or removed.
 *   - A profile is a role by RoleKey::fromProfile() (the legacy-name fallback included: 30 of 42 profiles on live have a NULL role_key), never by a raw column.
 *   - Rows are matched on profile_id + menu_id only, never on sub_institute_id (a text column holding ids, NULL and CSV).
 *   - Other sessions' throwaway organisations (id 99000 and up) are left out.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

const ROLES = ['hr_manager', 'department_head', 'reporting_manager'];
const LINK = '/platform-services/my-approvals';
const OTHER_SESSIONS_TEST_ORGS_FROM = 99000;

$conn = $argv[1] ?? '';
$mode = $argv[2] ?? 'dry';
if (! in_array($conn, ['mysql', 'live'], true) || ! in_array($mode, ['dry', 'probe', 'apply', 'undo'], true)) {
    fwrite(STDERR, "usage: php my_approvals_role_door.php <mysql|live> <dry|probe|apply|undo [before-image.json]>\n");
    exit(1);
}
$db = DB::connection($conn);
$host = config("database.connections.$conn.host");
echo "== $conn ($host) mode=$mode " . gmdate('Y-m-d H:i:s') . " UTC\n";

$menuId = (int) $db->table('tblmenumaster_g2g')->where('access_link', LINK)->value('id');
if ($menuId === 0) {
    echo "STOP: the My approvals menu row does not exist on this database\n";
    exit(2);
}

$byRole = [];
$planned = [];
foreach ($db->table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name']) as $p) {
    $role = RoleKey::fromProfile($p);
    if (! in_array($role, ROLES, true)) {
        continue;
    }
    if (is_numeric($p->sub_institute_id) && (int) $p->sub_institute_id >= OTHER_SESSIONS_TEST_ORGS_FROM) {
        continue;
    }
    $byRole[$role] = ($byRole[$role] ?? 0) + 1;
    $planned[] = ['profile_id' => (int) $p->id, 'sub_institute_id' => $p->sub_institute_id, 'role' => $role];
}
$existing = $db->table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->pluck('profile_id')->map(fn ($i) => (int) $i)->all();
$toInsert = array_values(array_filter($planned, fn ($r) => ! in_array($r['profile_id'], $existing, true)));
$skipped = count($planned) - count($toInsert);
$insertByRole = [];
foreach ($toInsert as $r) {
    $insertByRole[$r['role']] = ($insertByRole[$r['role']] ?? 0) + 1;
}
echo 'menu row id: ' . $menuId . "\n";
echo 'profiles that are HR managers, department heads or reporting managers: ' . count($planned) . ' ' . json_encode($byRole) . "\n";
echo "of which already hold a row on My approvals (left alone): $skipped\n";
echo 'rows to insert: ' . count($toInsert) . ' ' . json_encode($insertByRole) . "\n";
$engine = $db->selectOne("SELECT ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblgroupwise_rights_g2g'")->e ?? '?';
echo "table engine: $engine\n";

if ($mode === 'dry') {
    exit(0);
}

$row = fn (array $r) => ['sub_institute_id' => $r['sub_institute_id'], 'menu_id' => $menuId, 'profile_id' => $r['profile_id'], 'can_view' => 1, 'can_add' => 0, 'can_edit' => 1, 'can_delete' => 0,
    'dashboard_right' => 0, 'is_mobile' => 0, 'created_at' => now()];

if ($mode === 'probe') {
    $scratch = 'zz_probe_door_roles';
    $db->statement("DROP TABLE IF EXISTS `$scratch`");
    $db->statement("CREATE TABLE `$scratch` LIKE `tblgroupwise_rights_g2g`");
    $inserted = 0;
    foreach ($toInsert as $r) {
        $inserted += $db->table($scratch)->insert($row($r)) ? 1 : 0;
    }
    $count = (int) $db->table($scratch)->count();
    $db->statement("DROP TABLE `$scratch`");
    $left = $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$scratch])->n;
    echo json_encode(['probe' => 'inserted into a scratch copy', 'inserted' => $inserted, 'expected' => count($toInsert), 'rows_in_copy' => $count, 'scratch_table_left_behind' => (int) $left], JSON_PRETTY_PRINT) . "\n";
    exit($inserted === count($toInsert) && $left == 0 ? 0 : 3);
}

if ($mode === 'apply') {
    if ($toInsert === []) {
        echo "nothing to insert\n";
        exit(0);
    }
    $ids = [];
    $db->beginTransaction();
    try {
        foreach ($toInsert as $r) {
            $ids[] = (int) $db->table('tblgroupwise_rights_g2g')->insertGetId($row($r));
        }
        if (count($ids) !== count($toInsert)) {
            throw new RuntimeException('expected ' . count($toInsert) . ' inserts, got ' . count($ids));
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        echo 'ROLLED BACK: ' . $e->getMessage() . "\n";
        exit(4);
    }
    $file = __DIR__ . "/my_approvals_role_door_before_image_{$conn}_" . gmdate('Ymd_His') . '.json';
    file_put_contents($file, json_encode(['connection' => $conn, 'host' => $host, 'taken_at_utc' => gmdate('c'), 'menu_id' => $menuId, 'inserted_ids' => $ids, 'by_role' => $insertByRole], JSON_PRETTY_PRINT));
    echo 'inserted ' . count($ids) . " rows; ids saved in $file\n";
}

if ($mode === 'undo') {
    $file = $argv[3] ?? '';
    if (! is_file($file)) {
        fwrite(STDERR, "undo needs the before-image file\n");
        exit(1);
    }
    $image = json_decode(file_get_contents($file), true);
    if (($image['connection'] ?? '') !== $conn || (int) ($image['menu_id'] ?? 0) !== $menuId) {
        echo "STOP: this before-image belongs to another connection or another menu row\n";
        exit(5);
    }
    $deleted = 0;
    $skipped = 0;
    $db->beginTransaction();
    foreach ($image['inserted_ids'] as $id) {
        // only the row as apply() wrote it: view and edit, nothing else; a row somebody has since changed is theirs
        $n = $db->table('tblgroupwise_rights_g2g')->where('id', $id)->where('menu_id', $menuId)->where('can_view', 1)->where('can_edit', 1)->where('can_add', 0)->where('can_delete', 0)->delete();
        $n === 1 ? $deleted++ : $skipped++;
    }
    $db->commit();
    echo "deleted: $deleted, left as somebody changed them: $skipped\n";
}

// read back, the way g2g-rights-table-traps asks: per role, and duplicates
$rows = $db->table('tblgroupwise_rights_g2g as r')->join('tbluserprofilemaster as p', 'p.id', '=', 'r.profile_id')->where('r.menu_id', $menuId)->get(['r.profile_id', 'r.can_view', 'r.can_add', 'r.can_edit', 'r.can_delete', 'p.sub_institute_id', 'p.role_key', 'p.name', 'p.id as pid']);
$summary = [];
foreach ($rows as $r) {
    $role = RoleKey::fromProfile((object) ['id' => $r->pid, 'sub_institute_id' => $r->sub_institute_id, 'role_key' => $r->role_key, 'name' => $r->name]) ?? 'other';
    $summary[$role]['rows'] = ($summary[$role]['rows'] ?? 0) + 1;
    foreach (['can_view', 'can_add', 'can_edit', 'can_delete'] as $c) {
        $summary[$role][$c] = ($summary[$role][$c] ?? 0) + ((int) $r->$c === 1 ? 1 : 0);
    }
}
ksort($summary);
foreach ($summary as $role => $v) {
    echo "  $role " . json_encode($v) . "\n";
}
$dupes = $db->table('tblgroupwise_rights_g2g')->where('menu_id', $menuId)->selectRaw('profile_id, COUNT(*) AS n')->groupBy('profile_id')->havingRaw('COUNT(*) > 1')->get()->count();
echo "duplicate profiles on the My approvals row: $dupes\n";
