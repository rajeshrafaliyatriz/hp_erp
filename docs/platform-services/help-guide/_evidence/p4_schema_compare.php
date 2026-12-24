<?php
// READ-ONLY: SHOW TABLES / SHOW COLUMNS on dev (mysql) and db3 (live) for the tables the Help code reads or writes. Counts and column names only.
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$cols = function (string $conn, string $table) {
    try {
        $rows = DB::connection($conn)->select("SHOW COLUMNS FROM `$table`");
    } catch (Throwable $e) { return null; }
    $out = [];
    foreach ($rows as $r) { $out[$r->Field] = $r->Type . ($r->Null === 'YES' ? ' NULL' : ' NOT NULL'); }
    return $out;
};
$tables = [];
foreach (['mysql', 'live'] as $c) {
    foreach (DB::connection($c)->select("SHOW TABLES") as $r) { $n = array_values((array) $r)[0]; if (preg_match('/^(document_|help_guide|tblmenumaster_g2g$|tblgroupwise_rights_g2g$|tbluserprofilemaster$|migrations$)/', $n)) $tables[$n] = true; }
}
ksort($tables);
foreach (array_keys($tables) as $t) {
    $a = $cols('mysql', $t); $b = $cols('live', $t);
    if ($a === null || $b === null) { echo str_pad($t, 40), ' dev:', $a === null ? 'MISSING' : count($a) . ' cols', '  db3:', $b === null ? 'MISSING' : count($b) . ' cols', "\n"; continue; }
    $onlyDev = array_diff_key($a, $b); $onlyDb3 = array_diff_key($b, $a);
    $diffType = [];
    foreach (array_intersect_key($a, $b) as $k => $v) { if ($v !== $b[$k]) $diffType[] = "$k dev[$v] db3[{$b[$k]}]"; }
    echo str_pad($t, 40), ' dev ', count($a), ' cols, db3 ', count($b), ' cols', (!$onlyDev && !$onlyDb3 && !$diffType) ? '  SAME' : '  DIFFERENT', "\n";
    if ($onlyDev) echo '    only on dev: ', implode(', ', array_keys($onlyDev)), "\n";
    if ($onlyDb3) echo '    only on db3: ', implode(', ', array_keys($onlyDb3)), "\n";
    foreach ($diffType as $d) echo '    type differs: ', $d, "\n";
}
