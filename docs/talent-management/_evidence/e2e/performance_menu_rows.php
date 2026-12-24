<?php
/*
 * Build order item 4 (22 Dec 2026): show "Performance Reviews & Appraisals" (menu 49) and "Compensation" (menu 50) to ONE organisation (the owner's company, tenant 6), with view rights for its profiles.
 *
 * WHY THE TENANT LIST, NOT A PLAIN "UNHIDE" [verified read-only on dev AND live, 22 Dec]: both rows are status 0 and have an empty `sub_institute_id` (= every organisation), and 112 rights rows
 * on dev (54 on live) already point at them for OTHER organisations' profiles, all with can_view = 1. Setting status = 1 on the global row would put both items into the sidebar of every
 * one of those organisations the moment it is saved. Writing the tenant into the row's `sub_institute_id` (a comma list; empty = all) keeps them visible to tenant 6 only; another
 * organisation is added later by adding its id to that list, as a decision of its own.
 *
 *   php performance_menu_rows.php --tenant=6                        DRY RUN: prints exactly what would change
 *   php performance_menu_rows.php --tenant=6 --apply                writes a before-image, then does it in ONE transaction
 *   php performance_menu_rows.php --undo=<before-image.json>        puts every row back exactly as it was
 *   options: --connection=<name> (default: the default connection; 'live' reads DB3_* from .env), --image=<file>
 *
 * What it does for the tenant's profiles (by role_key, never by name; a role the tenant does not have is skipped):
 *   menus 49 and 50 : status 0 -> 1, sub_institute_id '' / NULL -> '<tenant>' (an existing list gets the tenant appended once)
 *   rights          : can_view = 1 (add / edit / delete 0, like every other organisation's rows on these menus) for administrator, hr_manager, hr_executive, employee, executive, auditor. NOT for recruiter,
 *                     reporting_manager or department_head (see the note at $roles). The screens decide what each person may DO by role on the server; the right only puts the item in the sidebar.
 *   A profile that already has a row on a menu keeps it (set to can_view = 1 only when it was 0); nothing is ever deleted.
 *
 * Scoped by profile_id (a profile belongs to ONE organisation); the rights table's own sub_institute_id is text / CSV and is only WRITTEN (as the tenant), never used to find rows.
 */
$callerDir = getcwd();   // the script moves to the repository root; a relative --undo / --image path means relative to where it was started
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
$menus = fn () => $db->table('tblmenumaster_g2g');

if (isset($args['undo'])) {
    $undoFile = preg_match('~^([A-Za-z]:)?[\\/]~', $args['undo']) ? $args['undo'] : $callerDir . DIRECTORY_SEPARATOR . $args['undo'];
    $img = json_decode(file_get_contents($undoFile), true);
    $db->transaction(function () use ($rights, $menus, $img) {
        foreach ($img['menus'] ?? [] as $m) $menus()->where('id', $m['id'])->update(['status' => $m['status'], 'sub_institute_id' => $m['sub_institute_id']]);
        if (!empty($img['added_ids'])) $rights()->whereIn('id', $img['added_ids'])->delete();
        foreach ($img['updated'] ?? [] as $u) $rights()->where('id', $u['id'])->update(['can_view' => $u['can_view']]);
    });
    echo 'restored: ', count($img['menus'] ?? []), ' menu row(s), ', count($img['added_ids'] ?? []), ' added right(s) deleted, ', count($img['updated'] ?? []), " right(s) put back\n";
    exit(0);
}

$tenant = (int) ($args['tenant'] ?? 0);
if ($tenant <= 0) { fwrite(STDERR, "--tenant=<id> is required\n"); exit(2); }
$menuIds = [49, 50];
// Not reporting_manager / department_head: the Performance center lists only a person's OWN rows unless the role reads the whole organisation (HR_ELEVATED), and the employee-mode screens
// are for the 'employee' role, so a manager would get a screen that shows them almost nothing. What a manager should see is a product decision of its own (open question, 22 Dec).
$roles = ['administrator', 'hr_manager', 'hr_executive', 'employee', 'executive', 'auditor'];

$menuRows = $menus()->whereIn('id', $menuIds)->get(['id', 'menu_name', 'status', 'sub_institute_id'])->keyBy('id');
if ($menuRows->count() !== 2) { fwrite(STDERR, "refusing: menu rows 49 and 50 are not both here\n"); exit(3); }

$profiles = $db->table('tbluserprofilemaster')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('status')->orWhere('status', 1))->whereIn('role_key', $roles)->get(['id', 'name', 'role_key']);
$byRole = $profiles->groupBy('role_key');
foreach ($byRole as $role => $list) { if ($list->count() > 1) { fwrite(STDERR, "refusing: tenant $tenant has {$list->count()} active '$role' profiles, expected one\n"); exit(4); } }
echo 'tenant ', $tenant, ' profiles: ', json_encode($profiles->map(fn ($p) => $p->id . ':' . $p->role_key)->all()), "\n";
if ($profiles->isEmpty()) { fwrite(STDERR, "refusing: no matching profile in tenant $tenant\n"); exit(5); }

$menuPlan = [];
foreach ($menuRows as $id => $m) {
    $list = array_values(array_filter(array_map('trim', explode(',', (string) $m->sub_institute_id)), 'strlen'));
    if (!in_array((string) $tenant, $list, true)) $list[] = (string) $tenant;
    $newTenants = implode(',', $list);
    if ((int) $m->status !== 1 || (string) $m->sub_institute_id !== $newTenants) $menuPlan[] = ['id' => (int) $id, 'name' => $m->menu_name, 'from' => ['status' => (int) $m->status, 'sub_institute_id' => $m->sub_institute_id], 'to' => ['status' => 1, 'sub_institute_id' => $newTenants]];
}
echo 'MENU rows to change: ', json_encode($menuPlan), "\n";

$existing = $rights()->whereIn('profile_id', $profiles->pluck('id'))->whereIn('menu_id', $menuIds)->get()->map(fn ($r) => (array) $r)->groupBy(fn ($r) => $r['profile_id'] . ':' . $r['menu_id']);
$toInsert = []; $toUpdate = [];
foreach ($profiles as $p) {
    foreach ($menuIds as $menuId) {
        $key = $p->id . ':' . $menuId;
        if (!isset($existing[$key])) { $toInsert[] = ['profile' => (int) $p->id, 'role' => $p->role_key, 'menu' => $menuId]; continue; }
        $row = $existing[$key]->first();
        if ((int) $row['can_view'] !== 1) $toUpdate[] = ['id' => (int) $row['id'], 'profile' => (int) $p->id, 'menu' => $menuId, 'can_view' => (int) $row['can_view']];
    }
}
echo 'RIGHTS to insert (view only): ', count($toInsert), ' ', json_encode(array_map(fn ($r) => $r['profile'] . '/' . $r['role'] . '@' . $r['menu'], $toInsert)), "\n";
echo 'RIGHTS to set can_view=1: ', count($toUpdate), ' ', json_encode($toUpdate), "\n";
echo 'RIGHTS already fine: ', ($profiles->count() * count($menuIds)) - count($toInsert) - count($toUpdate), "\n";

if (!isset($args['apply'])) { echo "DRY RUN - nothing changed. Add --apply to do it.\n"; exit(0); }
if (!$menuPlan && !$toInsert && !$toUpdate) { echo "nothing to do\n"; exit(0); }

$image = is_string($args['image'] ?? null) ? $args['image'] : (__DIR__ . '/performance_menu_rows.before-' . preg_replace('/[^A-Za-z0-9]+/', '-', config("database.connections.$connName.host") . '-' . $db->getDatabaseName()) . '-t' . $tenant . '.json');
$addedIds = [];
$db->transaction(function () use ($menus, $rights, $menuPlan, $toInsert, $toUpdate, $tenant, $image, &$addedIds) {
    file_put_contents($image, json_encode(['menus' => array_map(fn ($m) => ['id' => $m['id']] + $m['from'], $menuPlan), 'added_ids' => [], 'updated' => array_map(fn ($u) => ['id' => $u['id'], 'can_view' => $u['can_view']], $toUpdate)], JSON_PRETTY_PRINT));
    foreach ($menuPlan as $m) $menus()->where('id', $m['id'])->update($m['to']);
    foreach ($toUpdate as $u) $rights()->where('id', $u['id'])->update(['can_view' => 1]);
    foreach ($toInsert as $r) {
        $addedIds[] = $rights()->insertGetId(['menu_id' => $r['menu'], 'profile_id' => $r['profile'], 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0, 'dashboard_right' => 0, 'is_mobile' => 0, 'sub_institute_id' => (string) $tenant, 'created_at' => now()]);
    }
});
$img = json_decode(file_get_contents($image), true);
$img['added_ids'] = $addedIds;
file_put_contents($image, json_encode($img, JSON_PRETTY_PRINT));
echo 'done. before-image: ', $image, "\n", 'UNDO: php ', basename(__FILE__), ' --connection=', $connName, ' --undo=', $image, "\n";
