<?php
/**
 * E2 census, part 3: the MENU TREE, from the DEV database. SELECT / SHOW / DESCRIBE / EXPLAIN ONLY.
 *
 *   php Docs/platform-services/field-settings/_evidence/census/menu_tree.php
 *
 * Reads `tblmenumaster_g2g` on the app's DEFAULT connection (`mysql`, the dev database named in .env; never `live`, never `db3`) and writes, next to this script:
 *   menu-tree.csv      one row per menu row: id, parent_id, level, menu_name, access_link, status, root_module, path ("Module > Sub-module > Screen"),
 *                      then listing (active / hidden), depth, is_leaf, ancestors_active, page_type, sort_order, sub_institute_id.
 *                      ACTIVE rows (status = 1) come first in tree order, HIDDEN rows (status = 0) after them, in tree order.
 *   menu-summary.csv   root module -> number of rows, active, hidden, leaves
 * No rights rows are read, no people, no tokens, no credentials are printed.
 *
 * Safety: every statement goes through q(), which refuses anything that is not SELECT / SHOW / DESCRIBE / EXPLAIN, and a DB::listen log is checked at the end.
 * The app is bootstrapped the way Docs/platform-services/roles-permissions/_evidence/rp_e2e_seed.php does it (its only provider, AppServiceProvider, does no DB work at boot, read in source).
 *
 * `level` is printed as stored. `depth` is computed from the parent chain (1 = root); the two can differ, and a row whose parent row does not exist is an ORPHAN:
 * its root_module is "(orphan: parent N missing)".
 */

$root = realpath(__DIR__ . '/../../../../..');   // census -> _evidence -> field-settings -> platform-services -> Docs -> repo root
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (config('database.default') !== 'mysql') {
    fwrite(STDERR, "refusing to run: the default connection is not `mysql` (it is `" . config('database.default') . "`).\n");
    exit(2);
}

$seen = [];
DB::listen(function ($query) use (&$seen) {
    $seen[] = strtoupper(strtok(ltrim($query->sql), " \t\n\r("));
});

function q(string $sql, array $bindings = []): array
{
    if (!preg_match('/^\s*(SELECT|SHOW|DESCRIBE|EXPLAIN)\b/i', $sql)) {
        throw new RuntimeException('refused: not a read statement');
    }

    return DB::connection('mysql')->select($sql, $bindings);
}

$conn = DB::connection('mysql');
echo 'connection : mysql  host=', config('database.connections.mysql.host'), '  database=', $conn->getDatabaseName(), "\n";

// the columns this host really has ("a migration is not a schema")
$have = [];
foreach (q('SHOW COLUMNS FROM tblmenumaster_g2g') as $c) {
    $have[$c->Field] = true;
}
foreach (['id', 'menu_name', 'parent_id', 'access_link', 'status'] as $must) {
    if (!isset($have[$must])) {
        fwrite(STDERR, "tblmenumaster_g2g has no column `$must` on this host\n");
        exit(3);
    }
}
$optional = ['level', 'sort_order', 'page_type', 'sub_institute_id', 'deleted_at'];
$select = array_merge(['id', 'menu_name', 'parent_id', 'access_link', 'status'], array_values(array_filter($optional, fn ($c) => isset($have[$c]))));
$sql = 'SELECT `' . implode('`, `', $select) . '` FROM tblmenumaster_g2g' . (isset($have['deleted_at']) ? ' WHERE deleted_at IS NULL' : '') . ' ORDER BY id';
$rows = [];
foreach (q($sql) as $r) {
    $rows[(int) $r->id] = (array) $r;
}

$children = [];
foreach ($rows as $id => $r) {
    $p = (int) ($r['parent_id'] ?? 0);
    $children[$p][] = $id;
}
$cmp = function (int $a, int $b) use ($rows): int {
    return [(int) ($rows[$a]['sort_order'] ?? 0), $a] <=> [(int) ($rows[$b]['sort_order'] ?? 0), $b];
};
foreach ($children as &$list) {
    usort($list, $cmp);
}
unset($list);

// roots = parent 0 / NULL; orphans = a parent id that is not a row
$rootIds = $children[0] ?? [];
$orphanRoots = [];
foreach ($rows as $id => $r) {
    $p = (int) ($r['parent_id'] ?? 0);
    if ($p !== 0 && !isset($rows[$p])) {
        $orphanRoots[] = $id;
    }
}
usort($orphanRoots, $cmp);

$out = [];
$walk = function (int $id, array $trail, string $rootName, bool $ancestorsActive, int $depth) use (&$walk, &$out, $rows, $children): void {
    $r = $rows[$id];
    $names = array_merge($trail, [(string) $r['menu_name']]);
    $kids = $children[$id] ?? [];
    $out[] = [
        'id' => $id,
        'parent_id' => (int) ($r['parent_id'] ?? 0),
        'level' => $r['level'] ?? '',
        'menu_name' => (string) $r['menu_name'],
        'access_link' => (string) ($r['access_link'] ?? ''),
        'status' => (int) $r['status'],
        'root_module' => $rootName,
        'path' => implode(' > ', $names),
        'listing' => ((int) $r['status'] === 1) ? 'active' : 'hidden',
        'depth' => $depth,
        'is_leaf' => count($kids) === 0 ? 1 : 0,
        'ancestors_active' => $ancestorsActive ? 1 : 0,
        'page_type' => $r['page_type'] ?? '',
        'sort_order' => $r['sort_order'] ?? '',
        'sub_institute_id' => $r['sub_institute_id'] ?? '',
    ];
    foreach ($kids as $k) {
        if (count($names) > 12) {   // a cycle guard: the real tree is at most four deep
            continue;
        }
        $walk($k, $names, $rootName, $ancestorsActive && (int) $r['status'] === 1, $depth + 1);
    }
};
foreach ($rootIds as $id) {
    $walk($id, [], (string) $rows[$id]['menu_name'], true, 1);
}
foreach ($orphanRoots as $id) {
    $p = (int) $rows[$id]['parent_id'];
    $walk($id, ['(missing parent #' . $p . ')'], '(orphan: parent ' . $p . ' missing)', false, 2);
}
$emitted = array_flip(array_column($out, 'id'));
$unreached = array_diff_key($rows, $emitted);   // rows in a parent cycle (none expected)
foreach ($unreached as $id => $r) {
    $walk($id, ['(unreachable)'], '(unreachable)', false, 2);
}

// active rows first, hidden rows after, each in tree order
$active = array_values(array_filter($out, fn ($r) => $r['listing'] === 'active'));
$hidden = array_values(array_filter($out, fn ($r) => $r['listing'] === 'hidden'));
$ordered = array_merge($active, $hidden);

$cols = ['id', 'parent_id', 'level', 'menu_name', 'access_link', 'status', 'root_module', 'path', 'listing', 'depth', 'is_leaf', 'ancestors_active', 'page_type', 'sort_order', 'sub_institute_id'];
$fh = fopen(__DIR__ . '/menu-tree.csv', 'w');
fputcsv($fh, $cols, ',', '"', '', "\n");
foreach ($ordered as $r) {
    fputcsv($fh, array_map(fn ($c) => $r[$c], $cols), ',', '"', '', "\n");
}
fclose($fh);

$sum = [];
foreach ($out as $r) {
    $m = $r['root_module'];
    $sum[$m] ??= ['rows' => 0, 'active' => 0, 'hidden' => 0, 'leaves' => 0, 'active_leaves' => 0, 'visible_leaves' => 0];
    $sum[$m]['rows']++;
    $sum[$m][$r['listing']]++;
    $sum[$m]['leaves'] += $r['is_leaf'];
    $sum[$m]['active_leaves'] += ($r['is_leaf'] && $r['listing'] === 'active') ? 1 : 0;
    $sum[$m]['visible_leaves'] += ($r['is_leaf'] && $r['listing'] === 'active' && $r['ancestors_active']) ? 1 : 0;
}
$fh = fopen(__DIR__ . '/menu-summary.csv', 'w');
fputcsv($fh, ['root_module', 'rows', 'active', 'hidden', 'leaves', 'active_leaves', 'visible_leaves'], ',', '"', '', "\n");
$tot = ['rows' => 0, 'active' => 0, 'hidden' => 0, 'leaves' => 0, 'active_leaves' => 0, 'visible_leaves' => 0];
foreach ($sum as $m => $s) {
    fputcsv($fh, array_merge([$m], array_values($s)), ',', '"', '', "\n");
    foreach ($tot as $k => $_) {
        $tot[$k] += $s[$k];
    }
}
fputcsv($fh, array_merge(['TOTAL'], array_values($tot)), ',', '"', '', "\n");
fclose($fh);

$bad = array_diff(array_unique($seen), ['SELECT', 'SHOW', 'DESCRIBE', 'EXPLAIN']);
echo 'statements : ', count($seen), ' (', implode(', ', array_unique($seen)), ')', $bad ? '   NOT ALL READS: ' . implode(',', $bad) : '   all reads', "\n";
echo 'menu rows  : ', count($rows), ' (active ', count($active), ', hidden ', count($hidden), ')', "\n";
echo 'roots      : ', count($rootIds), ' | orphans: ', count($orphanRoots), ' | unreachable: ', count($unreached), "\n";
echo 'wrote      : menu-tree.csv, menu-summary.csv in ', __DIR__, "\n";
exit($bad ? 4 : 0);
