<?php
/**
 * REHEARSAL of a menu-row migration on a host WITHOUT keeping anything (generic version of my_workflows_row_probe.php, 15 Dec 2026): the migration's own up() runs
 * inside a transaction that is rolled back, and the script reports what up() wrote (the row and the Administrators' rights) before the roll-back, and that nothing
 * is left after it.
 *
 *   php menu_row_probe.php <mysql|live> <migration file name without .php> </access/link>
 *
 * Needs both tables to be InnoDB (checked first; the script stops if not). Auto-increment counters move on (a roll-back does not hand ids back): harmless, recorded.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? '';
$file = $argv[2] ?? '';
$link = $argv[3] ?? '';
if (! in_array($conn, ['mysql', 'live'], true) || ! preg_match('/^[0-9a-z_]+$/', $file) || ! str_starts_with($link, '/')) {
    fwrite(STDERR, "usage: php menu_row_probe.php <mysql|live> <migration file name without .php> </access/link>\n");
    exit(1);
}
DB::setDefaultConnection($conn);   // the migration uses the facade, which follows the default connection, exactly as `migrate --database=` makes it
$db = DB::connection($conn);
echo "== $conn (" . config("database.connections.$conn.host") . ') ' . gmdate('Y-m-d H:i:s') . " UTC\n";

foreach (['tblmenumaster_g2g', 'tblgroupwise_rights_g2g'] as $t) {
    $engine = $db->selectOne('SELECT ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])->e ?? '?';
    echo "engine of $t: $engine\n";
    if ($engine !== 'InnoDB') {
        echo "STOP: a roll-back would not undo the rehearsal\n";
        exit(2);
    }
}
$before = ['menu' => $db->table('tblmenumaster_g2g')->where('access_link', $link)->count(), 'rights' => $db->table('tblgroupwise_rights_g2g')->count(), 'menu_rows_total' => $db->table('tblmenumaster_g2g')->count()];
echo 'before: ' . json_encode($before) . "\n";
$root = $db->table('tblmenumaster_g2g')->where('id', 1)->first(['id', 'menu_name', 'access_link', 'status']);
echo 'the parent row (id 1): ' . json_encode($root) . "\n";
echo 'highest sort_order under it: ' . $db->table('tblmenumaster_g2g')->where('parent_id', 1)->max('sort_order') . "\n";

$migration = require __DIR__ . '/../../../../../database/migrations/' . $file . '.php';
$db->beginTransaction();
try {
    $migration->up();
    $row = $db->table('tblmenumaster_g2g')->where('access_link', $link)->first();
    $grants = $row ? $db->table('tblgroupwise_rights_g2g')->where('menu_id', $row->id)->get() : collect();
    echo 'up() wrote: ' . json_encode([
        'menu_row' => $row ? ['name' => $row->menu_name, 'parent_id' => $row->parent_id, 'level' => $row->level, 'status' => $row->status, 'sort_order' => $row->sort_order] : null,
        'rights_rows' => $grants->count(),
        'every_grant_is_all_four_ticks' => $grants->every(fn ($g) => (int) $g->can_view === 1 && (int) $g->can_add === 1 && (int) $g->can_edit === 1 && (int) $g->can_delete === 1),
        'distinct_profiles' => $grants->pluck('profile_id')->unique()->count(),
    ]) . "\n";
} finally {
    $db->rollBack();
}
$after = ['menu' => $db->table('tblmenumaster_g2g')->where('access_link', $link)->count(), 'rights' => $db->table('tblgroupwise_rights_g2g')->count(), 'menu_rows_total' => $db->table('tblmenumaster_g2g')->count()];
echo 'after the roll-back: ' . json_encode($after) . "\n";
echo $after === $before ? "nothing left behind\n" : "DIFFERENCE: investigate before doing anything else\n";
exit($after === $before ? 0 : 3);
