<?php
// READ ONLY: which migration files of this branch are recorded on dev (mysql) and on db3 (live)?
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require_once 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$files = [];
foreach (glob('C:/Users/MILAN/Downloads/hp_erp/database/migrations/*.php') as $f) { $files[] = basename($f, '.php'); }
sort($files);
$recorded = [];
foreach (['mysql', 'live'] as $c) {
    $db = DB::connection($c);
    $db->statement('SET SESSION TRANSACTION READ ONLY');
    $recorded[$c] = array_flip($db->table('migrations')->pluck('migration')->all());
    echo "$c: " . count($recorded[$c]) . " migrations recorded; " . $db->selectOne('SELECT VERSION() v')->v . "\n";
}
$onlyDev = $onlyLive = $neither = [];
foreach ($files as $m) {
    $d = isset($recorded['mysql'][$m]); $l = isset($recorded['live'][$m]);
    if ($d && !$l) $onlyDev[] = $m; elseif (!$d && $l) $onlyLive[] = $m; elseif (!$d && !$l) $neither[] = $m;
}
echo "\nfiles on this branch: " . count($files) . "\n";
echo "\nrecorded on DEV but NOT on db3 (" . count($onlyDev) . "):\n  " . implode("\n  ", $onlyDev) . "\n";
echo "\nrecorded on db3 but NOT on dev (" . count($onlyLive) . "):\n  " . implode("\n  ", $onlyLive) . "\n";
echo "\nrecorded on NEITHER (" . count($neither) . "):\n  " . implode("\n  ", array_slice($neither, -40)) . "\n";
