<?php
/*
 * Owner decision D5 (21 Dec 2026), revised the same day: an Employee must not hold the HR screens (Recruitment 47, Administration 178: the data calls behind them are admin/HR only, an Employee
 * opened them and read "data could not be loaded"), BUT must have proper screens of their own: Talent Dashboard (46), Onboarding (48), Offboarding (171) and Mobility & Succession (52) open as
 * "my own" views for the Employee role (g2gv0 lib/talent/employee-mode.ts; the server serves them from the self-scoped /api/me/talent/* and own-scoped Mobility/Performance endpoints).
 *
 *   php employee_talent_rights.php --tenant=6                       DRY RUN: prints what would be removed and granted
 *   php employee_talent_rights.php --tenant=6 --apply               writes a before-image, then does it in ONE transaction
 *   php employee_talent_rights.php --undo=<before-image.json>       puts everything back exactly as it was
 *   options: --connection=<name> (default: the default connection; 'live' / 'db3' read DB3_* from .env), --profile=<id> (instead of --tenant), --image=<file>
 *
 * Scoped by profile_id (a profile belongs to ONE organisation), never by sub_institute_id: that column is text / NULL / CSV in this table.
 * --tenant resolves the tenant's single active Employee profile by role_key; it refuses when there is not exactly one.
 * Grant = view only (can_add/edit/delete stay 0). A missing row is inserted; a row with can_view = 0 is set to 1; a row that already allows view is left alone.
 */
chdir(dirname(__DIR__, 4));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$args = [];
foreach (array_slice($argv, 1) as $a) { if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $args[$m[1]] = $m[2] ?? true; }
$connName = is_string($args['connection'] ?? null) ? $args['connection'] : config('database.default');
$db = DB::connection($connName);
echo 'database: ', config("database.connections.$connName.host"), ':', config("database.connections.$connName.port"), ' / ', $db->getDatabaseName(), "\n";
$rights = fn () => $db->table('tblgroupwise_rights_g2g');

if (isset($args['undo'])) {
    $img = json_decode(file_get_contents($args['undo']), true);
    // older images were a plain list of removed rows
    $removed = isset($img['removed']) ? $img['removed'] : $img;
    $addedIds = $img['added_ids'] ?? [];
    $updated = $img['updated'] ?? [];
    $db->transaction(function () use ($rights, $removed, $addedIds, $updated) {
        if ($addedIds) $rights()->whereIn('id', $addedIds)->delete();
        foreach ($updated as $u) $rights()->where('id', $u['id'])->update(['can_view' => $u['can_view']]);
        foreach ($removed as $r) { if (!$rights()->where('id', $r['id'])->exists()) $rights()->insert($r); }
    });
    echo 'restored: ', count($removed), ' row(s) re-inserted, ', count($addedIds), ' added row(s) deleted, ', count($updated), " row(s) put back\n";
    exit(0);
}

$remove = [47, 178];
$grant = [46, 48, 171, 52];
$profileQuery = $db->table('tbluserprofilemaster')->where('role_key', 'employee')->whereNull('deleted_at');
if (isset($args['profile'])) $profileQuery->where('id', (int) $args['profile']);
elseif (isset($args['tenant'])) $profileQuery->where('sub_institute_id', (int) $args['tenant'])->where('status', 1);
else { fwrite(STDERR, "--tenant=<id> or --profile=<id> is required\n"); exit(2); }
$profiles = $profileQuery->get(['id', 'name', 'role_key', 'sub_institute_id', 'status']);
echo 'profile(s): ', json_encode($profiles), "\n";
if ($profiles->count() !== 1) { fwrite(STDERR, "refusing: expected exactly one Employee profile, found {$profiles->count()}\n"); exit(3); }
$profile = (int) $profiles[0]->id;
$tenant = (string) $profiles[0]->sub_institute_id;

$menus = $db->table('tblmenumaster_g2g')->whereIn('id', array_merge($remove, $grant))->get(['id', 'menu_name', 'status'])->keyBy('id');
$existing = $rights()->where('profile_id', $profile)->whereIn('menu_id', array_merge($remove, $grant))->get()->map(fn ($r) => (array) $r)->keyBy('menu_id');

$toRemove = []; $toInsert = []; $toUpdate = [];
foreach ($remove as $id) { if (isset($existing[$id])) $toRemove[] = $existing[$id]; }
foreach ($grant as $id) {
    if (!isset($menus[$id])) { echo "  menu $id does not exist here - skipped\n"; continue; }
    if (!isset($existing[$id])) $toInsert[] = $id;
    elseif ((int) $existing[$id]['can_view'] !== 1) $toUpdate[] = $existing[$id];
}
$label = fn ($id) => $id . ' ' . ($menus[$id]->menu_name ?? '?') . ' (status ' . ($menus[$id]->status ?? '?') . ')';
echo 'REMOVE ', count($toRemove), ' row(s): ', json_encode(array_map(fn ($r) => $label($r['menu_id']), $toRemove)), "\n";
echo 'GRANT (insert) ', count($toInsert), ': ', json_encode(array_map($label, $toInsert)), "\n";
echo 'GRANT (set can_view=1) ', count($toUpdate), ': ', json_encode(array_map(fn ($r) => $label($r['menu_id']), $toUpdate)), "\n";
echo 'unchanged: ', json_encode(array_values(array_map($label, array_filter($grant, fn ($id) => isset($existing[$id]) && (int) $existing[$id]['can_view'] === 1)))), "\n";

if (!isset($args['apply'])) { echo "DRY RUN - nothing changed. Add --apply to do it.\n"; exit(0); }
if (!$toRemove && !$toInsert && !$toUpdate) { echo "nothing to do\n"; exit(0); }

$image = is_string($args['image'] ?? null) ? $args['image'] : (__DIR__ . '/employee_talent_rights.before-' . preg_replace('/[^A-Za-z0-9]+/', '-', config("database.connections.$connName.host") . '-' . $db->getDatabaseName()) . '-' . $profile . '.json');   // host in the name: the local clone and dev share the connection name "mysql"
$addedIds = [];
$db->transaction(function () use ($rights, $toRemove, $toInsert, $toUpdate, $profile, $tenant, &$addedIds, $image) {
    // the before-image is written FIRST: if the transaction fails nothing changed, and the image only lists what we meant to change
    file_put_contents($image, json_encode(['removed' => $toRemove, 'added_ids' => [], 'updated' => array_map(fn ($r) => ['id' => $r['id'], 'can_view' => $r['can_view']], $toUpdate)], JSON_PRETTY_PRINT));
    if ($toRemove) $rights()->where('profile_id', $profile)->whereIn('menu_id', array_column($toRemove, 'menu_id'))->delete();
    foreach ($toUpdate as $r) $rights()->where('id', $r['id'])->update(['can_view' => 1]);
    foreach ($toInsert as $menuId) {
        $addedIds[] = $rights()->insertGetId(['menu_id' => $menuId, 'profile_id' => $profile, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => $tenant, 'created_at' => now()]);
    }
});
$img = json_decode(file_get_contents($image), true);
$img['added_ids'] = $addedIds;
file_put_contents($image, json_encode($img, JSON_PRETTY_PRINT));
echo 'done. before-image: ', $image, "\n", 'UNDO: php ', basename(__FILE__), ' --connection=', $connName, ' --undo=', $image, "\n";
