<?php
/**
 * WS-025, the owner's word of 15 Dec 2026: "strict write gate, and Administrators get the Add, Edit and Delete ticks on the six module rows".
 *
 * The strict gate (WorkflowController::refusedWrite) asks for the verb's tick on `/platform-services/workflow?module=<module>` of the approval point's own module.
 * The six rows below were seeded with View only for every Administrator, so without these ticks every Administrator would be refused. This script gives them.
 *
 *   php ws025_admin_write_ticks.php <mysql|live> dry                      what WOULD change (nothing is written)           [default]
 *   php ws025_admin_write_ticks.php <mysql|live> probe                    the same UPDATE on a scratch copy `zz_probe_ws025_ticks`, then drops the copy
 *   php ws025_admin_write_ticks.php <mysql|live> apply                    writes (one transaction, before-image first, counts checked, read back)
 *   php ws025_admin_write_ticks.php <mysql|live> undo <before-image.json> puts back exactly what the before-image holds, only where nobody changed it since
 *
 * Rules kept (DB-RULES.md, g2g-rights-table-traps):
 *   - Only rows that ALREADY exist are updated; nothing is inserted; a tick is only ever set to 1, never taken away.
 *   - Rows are matched on profile_id + menu_id ONLY, never on sub_institute_id (a text column holding ids, NULL and CSV).
 *   - Only profiles that RoleKey::fromProfile() calls `administrator` (the rule the My workflows migration uses), and only the rows where they hold View.
 *   - A (profile, menu) pair with more than one row is reported and skipped, never guessed at.
 *   - Nothing else in the table is touched; the other connection is never opened.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

const MODULES = ['competency', 'hrms', 'lms', 'organization', 'talent', 'task'];
const TICKS = ['can_add', 'can_edit', 'can_delete'];

$conn = $argv[1] ?? '';
$mode = $argv[2] ?? 'dry';
if (! in_array($conn, ['mysql', 'live'], true) || ! in_array($mode, ['dry', 'probe', 'apply', 'undo'], true)) {
    fwrite(STDERR, "usage: php ws025_admin_write_ticks.php <mysql|live> <dry|probe|apply|undo [before-image.json]>\n");
    exit(1);
}
$db = DB::connection($conn);
$host = config("database.connections.$conn.host");
echo "== $conn ($host) mode=$mode " . gmdate('Y-m-d H:i:s') . " UTC\n";

$links = array_map(fn ($m) => '/platform-services/workflow?module=' . $m, MODULES);
$menus = $db->table('tblmenumaster_g2g')->whereIn('access_link', $links)->get(['id', 'access_link']);
if ($menus->count() !== count(MODULES)) {
    echo 'STOP: expected ' . count(MODULES) . ' module rows, found ' . $menus->count() . "\n";
    exit(2);
}
$menuIds = $menus->pluck('id')->map(fn ($i) => (int) $i)->all();
$menuName = $menus->pluck('access_link', 'id')->all();

// Other sessions' throwaway organisations (99001/99002, 99401 to 99404, 99501 to 99504 and the like) are never ours to change.
const OTHER_SESSIONS_TEST_ORGS_FROM = 99000;
$everyAdministrator = $db->table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name'])
    ->filter(fn ($p) => RoleKey::fromProfile($p) === 'administrator');
$administrators = $everyAdministrator->filter(fn ($p) => ! (is_numeric($p->sub_institute_id) && (int) $p->sub_institute_id >= OTHER_SESSIONS_TEST_ORGS_FROM))->pluck('id')->map(fn ($i) => (int) $i)->all();
echo 'administrator profiles: ' . count($administrators) . ' (left out as other sessions\' test organisations: ' . ($everyAdministrator->count() - count($administrators)) . ")\n";

$rows = $db->table('tblgroupwise_rights_g2g')->whereIn('menu_id', $menuIds)->whereIn('profile_id', $administrators)->orderBy('menu_id')->orderBy('profile_id')->orderBy('id')->get();
$byPair = $rows->groupBy(fn ($r) => $r->profile_id . ':' . $r->menu_id);
$duplicates = $byPair->filter(fn ($g) => $g->count() > 1)->keys()->all();
$targets = $rows->filter(function ($r) use ($duplicates) {
    $pair = $r->profile_id . ':' . $r->menu_id;

    return ! in_array($pair, $duplicates, true) && (int) $r->can_view === 1 && ((int) $r->can_add !== 1 || (int) $r->can_edit !== 1 || (int) $r->can_delete !== 1);
})->values();
$already = $rows->filter(fn ($r) => (int) $r->can_view === 1 && (int) $r->can_add === 1 && (int) $r->can_edit === 1 && (int) $r->can_delete === 1)->count();
$noView = $rows->filter(fn ($r) => (int) $r->can_view !== 1)->count();

$perModule = [];
foreach ($targets as $t) {
    $perModule[$menuName[$t->menu_id]] = ($perModule[$menuName[$t->menu_id]] ?? 0) + 1;
}
echo 'administrator rights rows on the six module rows: ' . $rows->count() . " (already hold all three: $already; hold no View, left alone: $noView; duplicate pairs skipped: " . count($duplicates) . ")\n";
echo 'rows to change: ' . $targets->count() . ' ' . json_encode($perModule, JSON_UNESCAPED_SLASHES) . "\n";
$missing = [];
foreach ($administrators as $pid) {
    foreach ($menuIds as $mid) {
        if (! $rows->contains(fn ($r) => (int) $r->profile_id === $pid && (int) $r->menu_id === $mid)) {
            $missing[] = "$pid:$mid";
        }
    }
}
echo 'administrator profiles with NO row on a module row (nothing is inserted for them): ' . count($missing) . "\n";

$engine = $db->selectOne("SELECT ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblgroupwise_rights_g2g'")->e ?? '?';
echo "table engine: $engine\n";

if ($mode === 'dry') {
    exit(0);
}

$here = __DIR__;
if ($mode === 'probe') {
    $scratch = 'zz_probe_ws025_ticks';
    $db->statement("DROP TABLE IF EXISTS `$scratch`");
    $db->statement("CREATE TABLE `$scratch` LIKE `tblgroupwise_rights_g2g`");
    $db->statement("INSERT INTO `$scratch` SELECT * FROM `tblgroupwise_rights_g2g` WHERE menu_id IN (" . implode(',', $menuIds) . ')');
    $copied = (int) $db->table($scratch)->count();
    $changed = 0;
    foreach ($targets as $t) {
        $changed += $db->table($scratch)->where('profile_id', $t->profile_id)->where('menu_id', $t->menu_id)->update(['can_add' => 1, 'can_edit' => 1, 'can_delete' => 1]);
    }
    $still = (int) $db->table($scratch)->whereIn('profile_id', $targets->pluck('profile_id')->all())->where('can_view', 1)->where(function ($q) {
        $q->where('can_add', '!=', 1)->orWhere('can_edit', '!=', 1)->orWhere('can_delete', '!=', 1);
    })->count();
    $db->statement("DROP TABLE `$scratch`");
    $left = $db->selectOne("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?", [$scratch])->n;
    echo json_encode(['probe' => 'scratch copy of ' . $copied . ' rows', 'updates_reported' => $changed, 'expected' => $targets->count(), 'rows_still_short_of_a_tick_on_the_copy' => $still, 'scratch_table_left_behind' => (int) $left], JSON_PRETTY_PRINT) . "\n";
    exit($changed === $targets->count() && $left == 0 ? 0 : 3);
}

if ($mode === 'apply') {
    if ($targets->isEmpty()) {
        echo "nothing to change\n";
        exit(0);
    }
    $stamp = gmdate('Ymd_His');
    $file = "$here/ws025_ticks_before_image_{$conn}_$stamp.json";
    file_put_contents($file, json_encode(['connection' => $conn, 'host' => $host, 'taken_at_utc' => gmdate('c'), 'rows' => $targets->map(fn ($r) => (array) $r)->all()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    echo "before-image: $file (" . $targets->count() . " rows)\n";
    $changed = 0;
    $db->beginTransaction();
    try {
        foreach ($targets as $t) {
            $changed += $db->table('tblgroupwise_rights_g2g')->where('id', $t->id)->where('profile_id', $t->profile_id)->where('menu_id', $t->menu_id)->update(['can_add' => 1, 'can_edit' => 1, 'can_delete' => 1]);
        }
        if ($changed !== $targets->count()) {
            throw new RuntimeException("expected {$targets->count()} rows to change, the database says $changed: rolled back");
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        echo 'ROLLED BACK: ' . $e->getMessage() . "\n";
        exit(4);
    }
    echo "changed rows: $changed\n";
}

if ($mode === 'undo') {
    $file = $argv[3] ?? '';
    if (! is_file($file)) {
        fwrite(STDERR, "undo needs the before-image file\n");
        exit(1);
    }
    $image = json_decode(file_get_contents($file), true);
    if (($image['connection'] ?? '') !== $conn) {
        echo "STOP: this before-image was taken on {$image['connection']}, not on $conn\n";
        exit(5);
    }
    $restored = 0;
    $skipped = 0;
    $db->beginTransaction();
    foreach ($image['rows'] as $r) {
        // only where the row still holds what apply() wrote: a later change by somebody else is theirs
        $n = $db->table('tblgroupwise_rights_g2g')->where('id', $r['id'])->where('profile_id', $r['profile_id'])->where('menu_id', $r['menu_id'])
            ->where('can_add', 1)->where('can_edit', 1)->where('can_delete', 1)
            ->update(['can_add' => (int) $r['can_add'], 'can_edit' => (int) $r['can_edit'], 'can_delete' => (int) $r['can_delete']]);
        $n === 1 ? $restored++ : $skipped++;
    }
    $db->commit();
    echo "restored: $restored, left as somebody else set them: $skipped\n";
}

// read back, per module, the way g2g-rights-table-traps asks
$after = $db->table('tblgroupwise_rights_g2g')->whereIn('menu_id', $menuIds)->whereIn('profile_id', $administrators)->get();
$summary = [];
foreach ($after as $r) {
    $m = $menuName[$r->menu_id];
    $summary[$m]['rows'] = ($summary[$m]['rows'] ?? 0) + 1;
    foreach (['can_view', 'can_add', 'can_edit', 'can_delete'] as $c) {
        $summary[$m][$c] = ($summary[$m][$c] ?? 0) + ((int) $r->$c === 1 ? 1 : 0);
    }
}
ksort($summary);
foreach ($summary as $m => $v) {
    echo "  $m " . json_encode($v) . "\n";
}
$dupes = $db->table('tblgroupwise_rights_g2g')->whereIn('menu_id', $menuIds)->selectRaw('profile_id, menu_id, COUNT(*) AS n')->groupBy('profile_id', 'menu_id')->havingRaw('COUNT(*) > 1')->get()->count();
echo "duplicate (profile, menu) pairs on the six rows: $dupes\n";
