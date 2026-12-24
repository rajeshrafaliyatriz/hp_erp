<?php
// Track B probe (read-only, default connection only): the shape of tblmenumaster_g2g, its level-1 rows, the platform owners and their organisations.
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

echo 'connection: ', DB::getDefaultConnection(), ' driver ', DB::getDriverName(), "\n";
echo 'version: ', DB::selectOne('select version() v')->v, "\n";
echo 'sql_mode: ', DB::selectOne('select @@sql_mode m')->m, "\n";
echo "\n== tblmenumaster_g2g columns ==\n";
foreach (DB::select('SHOW COLUMNS FROM `tblmenumaster_g2g`') as $c) {
    echo sprintf("%-24s %-28s null=%s key=%s default=%s\n", $c->Field, $c->Type, $c->Null, $c->Key, var_export($c->Default, true));
}
echo "\n== level-1 rows (parent_id = 0) ==\n";
foreach (DB::table('tblmenumaster_g2g')->where('parent_id', 0)->orderBy('id')->get() as $r) {
    $r = (array) $r;
    echo json_encode(array_intersect_key($r, array_flip(['id', 'menu_name', 'parent_id', 'level', 'access_link', 'status', 'sub_institute_id', 'sort_order', 'deleted_at'])), JSON_UNESCAPED_SLASHES), "\n";
}
echo "\n== platform owners ==\n";
foreach (DB::table('platform_owners')->orderBy('id')->get() as $o) {
    $u = DB::table('tbluser')->where('id', $o->user_id)->first(['id', 'sub_institute_id', 'user_profile_id', 'status', 'deleted_at']);
    echo json_encode(['owner_row' => $o->id, 'user_id' => $o->user_id, 'revoked_at' => $o->revoked_at, 'user' => $u], JSON_UNESCAPED_SLASHES), "\n";
}
echo "\n== migrations: newest 3 ==\n";
foreach (DB::table('migrations')->orderByDesc('id')->limit(3)->get() as $m) { echo $m->id, ' ', $m->batch, ' ', $m->migration, "\n"; }
echo "\n== do the release tables exist? ==\n";
foreach (['g2g_releases', 'g2g_release_items', 'g2g_release_docs'] as $t) {
    echo $t, ': ', DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$t]) === [] ? 'absent' : 'PRESENT', "\n";
}
