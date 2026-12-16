<?php
// READ ONLY. Which migration files that are in origin/main are NOT recorded on db3 (live)?
// That is exactly what a production `php artisan migrate` would run after a deploy of main.
// Usage: php main_vs_live.php <file with one migration file name per line>
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
$app = require_once 'C:/Users/MILAN/Downloads/hp_erp/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$files = [];
foreach (file($argv[1]) as $line) {
    $line = trim($line);
    if ($line !== '') { $files[] = basename($line, '.php'); }
}
sort($files);

$recorded = [];
foreach (['mysql', 'live'] as $c) {
    $db = DB::connection($c);
    $db->statement('SET SESSION TRANSACTION READ ONLY');
    $recorded[$c] = array_flip($db->table('migrations')->pluck('migration')->all());
    echo "$c: " . count($recorded[$c]) . " migrations recorded; " . $db->selectOne('SELECT VERSION() v')->v . "\n";
}
echo "migration files in origin/main: " . count($files) . "\n";

$notOnLive = [];
$notOnDev = [];
foreach ($files as $m) {
    if (!isset($recorded['live'][$m])) { $notOnLive[] = $m; }
    if (!isset($recorded['mysql'][$m])) { $notOnDev[] = $m; }
}
echo "\nIN main, NOT recorded on db3 (a production migrate would RUN these) (" . count($notOnLive) . "):\n";
foreach ($notOnLive as $m) { echo "  " . $m . (isset($recorded['mysql'][$m]) ? "   [recorded on dev]" : "   [NOT on dev either]") . "\n"; }
echo "\nIN main, NOT recorded on dev (" . count($notOnDev) . "):\n";
foreach ($notOnDev as $m) { echo "  " . $m . "\n"; }
