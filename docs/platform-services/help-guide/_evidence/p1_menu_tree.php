<?php
/**
 * READ-ONLY (SELECT only), Help Guide Phase 1, 21 Dec 2026.
 * The real menu tree (status 1) of ONE database, with each row's tenant column shape, so the guide inventory comes from the live
 * menu table and not from a 3-week-old snapshot. Output: one line per row, indented by depth.
 *
 *   php Docs/platform-services/help-guide/_evidence/p1_menu_tree.php --connection=mysql
 *   php Docs/platform-services/help-guide/_evidence/p1_menu_tree.php --connection=db3
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--connection=')) {
        $conn = substr($arg, strlen('--connection='));
    }
}
$hosts = ['db3' => '128.199.17.97', 'mysql' => '202.47.117.220'];
if (!isset($hosts[$conn ?? ''])) {
    fwrite(STDERR, "usage: --connection=db3|mysql\n");
    exit(2);
}
if (config('database.connections.' . $conn . '.host') !== $hosts[$conn]) {
    fwrite(STDERR, "refusing: connection $conn does not point at {$hosts[$conn]}\n");
    exit(2);
}
$db = DB::connection($conn);

$rows = $db->select('select id, parent_id, level, menu_name, access_link, status, sub_institute_id, sort_order from tblmenumaster_g2g where status = 1 order by parent_id, sort_order, id');
$byParent = [];
foreach ($rows as $r) {
    $byParent[$r->parent_id][] = $r;
}

$shape = function ($v): string {
    if ($v === null) {
        return 'NULL';
    }
    if ($v === '') {
        return "''";
    }
    return (string) $v;
};

$count = 0;
$walk = function (int $parent, int $depth) use (&$walk, &$byParent, &$count, $shape): void {
    foreach ($byParent[$parent] ?? [] as $r) {
        $count++;
        echo str_repeat('  ', $depth) . "[{$r->id}] {$r->menu_name}  =>  {$r->access_link}  (lvl {$r->level}, tenants " . $shape($r->sub_institute_id) . ")\n";
        $walk((int) $r->id, $depth + 1);
    }
};

echo "connection=$conn host={$hosts[$conn]} taken=" . gmdate('Y-m-d H:i') . "Z, active rows=" . count($rows) . "\n\n";
$walk(0, 0);
echo "\nprinted=$count\n";
