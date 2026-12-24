<?php
// Track C scratch probe (read-only SELECTs). php c-menu-probe.php [connection] "keyword1,keyword2"
$connection = $argv[1] ?? 'mysql';
$keywords = array_filter(array_map('trim', explode(',', $argv[2] ?? '')));
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection($connection);

$rows = $db->select('SELECT id, parent_id, menu_name, access_link, status, level, sub_institute_id, deleted_at FROM tblmenumaster_g2g');
$byId = [];
foreach ($rows as $r) { $byId[$r->id] = $r; }
$root = function ($r) use ($byId) { $g = 0; while ($r && (int) $r->parent_id !== 0 && $g++ < 12) { $r = $byId[$r->parent_id] ?? null; } return $r; };

echo "== level-1 rows ==\n";
foreach ($rows as $r) {
    if ((int) $r->parent_id === 0) {
        printf("#%d %-40s link=%s status=%s tenant=%s deleted=%s\n", $r->id, $r->menu_name, var_export($r->access_link, true), $r->status, var_export($r->sub_institute_id, true), var_export($r->deleted_at, true));
    }
}
foreach ($keywords as $kw) {
    echo "\n== rows matching '$kw' (name or link) ==\n";
    foreach ($rows as $r) {
        if (stripos((string) $r->menu_name, $kw) !== false || stripos((string) $r->access_link, $kw) !== false) {
            $rt = $root($r);
            printf("#%d %-38s link=%-50s status=%s parent=%d root=#%s %s\n", $r->id, mb_substr((string) $r->menu_name, 0, 38), (string) $r->access_link, $r->status, $r->parent_id, $rt ? $rt->id : '?', $rt ? '(' . $rt->access_link . ')' : '');
        }
    }
}
