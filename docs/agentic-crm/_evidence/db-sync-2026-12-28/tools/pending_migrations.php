<?php
/*
 * READ-ONLY: which migration FILES of the clean back-end tree are NOT in the `migrations` table of one shared host (28 Dec 2026).
 *   python w4db.py <dev|live> -- php pending_migrations.php <dev|live> <migrations-dir>
 * Proves the host (the address must match the label, else nothing is read), reads the migrations table (names and batches, nothing else) and lists the files that are not in it, with a plain
 * classification of what each file DOES by reading its source (create / alter / drop / data), so a person can see at a glance whether anything pending removes something. No row data, no credential.
 */
chdir('D:/dev/w1-scratch/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$label = $argv[1] ?? '';
$dir = $argv[2] ?? 'database/migrations';
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
if (! isset($expect[$label])) {
    fwrite(STDERR, "usage: php pending_migrations.php <dev|live> [dir]\n");
    exit(2);
}
$cfg = config('database.connections.' . config('database.default'));
echo "label {$label} -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
if (! str_contains((string) $cfg['host'], $expect[$label])) {
    fwrite(STDERR, "REFUSED: the host is not {$expect[$label]}\n");
    exit(2);
}
echo 'server: ' . DB::selectOne('select version() as v')->v . "\n";
echo 'taken: ' . date('Y-m-d H:i:s') . " (this laptop's clock)\n";

$applied = DB::table('migrations')->pluck('batch', 'migration')->all();
echo 'migrations table: ' . count($applied) . ' rows; last batch ' . max($applied ?: [0]) . "\n";

$files = glob($dir . '/*.php') ?: [];
sort($files);
$pending = [];
foreach ($files as $file) {
    $name = basename($file, '.php');
    if (! isset($applied[$name])) {
        $pending[] = [$name, $file];
    }
}
echo 'migration files in the tree: ' . count($files) . '; applied here: ' . count($files) - count($pending) . '; PENDING here: ' . count($pending) . "\n";
// names recorded in the table that have NO file in this tree (a host ahead of the tree)
$known = array_map(fn ($f) => basename($f, '.php'), $files);
$orphans = array_values(array_diff(array_keys($applied), $known));
echo 'recorded here but with no file in the tree: ' . count($orphans) . ($orphans ? ' (e.g. ' . implode(', ', array_slice($orphans, 0, 4)) . ')' : '') . "\n\n";

function kind(string $src): string
{
    $flags = [];
    if (preg_match('/dropIfExists|Schema::drop|DROP\s+TABLE|DROP\s+COLUMN|->dropColumn|->dropIndex|->dropUnique|->drop\(|TRUNCATE/i', $src)) {
        $flags[] = 'DROPS-or-REMOVES';
    }
    if (preg_match('/Schema::create|CREATE\s+TABLE/i', $src)) {
        $flags[] = 'creates a table';
    }
    if (preg_match('/Schema::table|ALTER\s+TABLE|->change\(\)|MODIFY/i', $src)) {
        $flags[] = 'alters a table';
    }
    if (preg_match('/DB::table\([^)]*\)->(insert|updateOrInsert|upsert|update|delete)\b|DB::(insert|update|delete)\(|INSERT\s+INTO|UPDATE\s+`?\w+`?\s+SET|DELETE\s+FROM/i', $src)) {
        $flags[] = 'writes DATA';
    }

    return $flags ? implode(' + ', $flags) : '(no schema or data call found)';
}

$byMonth = [];
foreach ($pending as [$name]) {
    $byMonth[substr($name, 0, 7)] = ($byMonth[substr($name, 0, 7)] ?? 0) + 1;
}
ksort($byMonth);
echo "pending by month: " . json_encode($byMonth) . "\n\n";
foreach ($pending as [$name, $file]) {
    echo str_pad($name, 98) . ' ' . kind((string) file_get_contents($file)) . "\n";
}
