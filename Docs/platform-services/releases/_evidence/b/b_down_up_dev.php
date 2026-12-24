<?php
// Track B evidence (default connection only = dev): the migration's down() and up() exercised by requiring the file and calling them (NOT migrate:rollback, so the migrations table is
// not touched). A neighbour table is created first to show down() removes exactly the three tables; the DDL after up() is compared with the DDL before down().
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$tables = ['g2g_releases', 'g2g_release_items', 'g2g_release_docs'];
$exists = fn (string $t): bool => DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$t]) !== [];
$ddl = function () use ($tables): array {
    $out = [];
    foreach ($tables as $t) { $out[$t] = ((array) DB::selectOne("SHOW CREATE TABLE `{$t}`"))['Create Table'] ?? null; }
    return $out;
};
$line = function (string $text, bool $ok) { echo ($ok ? 'PASS  ' : 'FAIL  '), $text, "\n"; if (!$ok) { $GLOBALS['failed'] = true; } };
$failed = false;

echo 'connection: ', DB::getDefaultConnection(), ' | server ', DB::selectOne('select version() v')->v, "\n";

$migration = require __DIR__ . '/../../../../../database/migrations/2027_01_26_090000_create_release_tables.php';

$before = $ddl();
foreach ($tables as $t) { $line("before: {$t} exists", $exists($t)); }
$rows = [];
foreach ($tables as $t) { $rows[$t] = (int) DB::table($t)->count(); }
echo 'rows before: ', json_encode($rows), "\n";
$line('before: the three tables are empty (nothing to lose on dev)', array_sum($rows) === 0);

DB::statement('CREATE TABLE `zz_probe_b_sentinel` (`id` INT NOT NULL) ENGINE=InnoDB');
DB::statement('INSERT INTO `zz_probe_b_sentinel` (`id`) VALUES (1)');
DB::statement('CREATE TABLE `g2g_releases_archive_probe` (`id` INT NOT NULL) ENGINE=InnoDB');   // a neighbour whose name starts like ours

echo "\n-- down() --\n";
$migration->down();
foreach ($tables as $t) { $line("after down(): {$t} is gone", !$exists($t)); }
$line('after down(): the sentinel table is untouched', $exists('zz_probe_b_sentinel') && (int) DB::table('zz_probe_b_sentinel')->count() === 1);
$line('after down(): the neighbour with a similar name is untouched', $exists('g2g_releases_archive_probe'));

echo "\n-- down() again (nothing left to drop) --\n";
$migration->down();
$line('a second down() is not an error', true);

echo "\n-- up() --\n";
$migration->up();
foreach ($tables as $t) { $line("after up(): {$t} exists", $exists($t)); }
$after = $ddl();
foreach ($tables as $t) { $line("after up(): SHOW CREATE TABLE {$t} is identical to the one before down()", $after[$t] === $before[$t]); }

echo "\n-- up() again (guarded, repeatable) --\n";
DB::table('g2g_releases')->insert(['version' => '0.0.1', 'ver_major' => 0, 'ver_minor' => 0, 'ver_patch' => 1, 'title' => 'probe']);
$migration->up();
$line('a second up() keeps a row that is there', (int) DB::table('g2g_releases')->where('version', '0.0.1')->count() === 1);
DB::table('g2g_releases')->where('version', '0.0.1')->delete();
$line('the probe row is removed again', (int) DB::table('g2g_releases')->count() === 0);

DB::statement('DROP TABLE `zz_probe_b_sentinel`');
DB::statement('DROP TABLE `g2g_releases_archive_probe`');
$line('the two probe tables are dropped again', !$exists('zz_probe_b_sentinel') && !$exists('g2g_releases_archive_probe'));

$recorded = DB::table('migrations')->where('migration', '2027_01_26_090000_create_release_tables')->count();
$line('the migrations table was not touched (1 row for this file)', $recorded === 1);

echo "\n", $failed ? "RESULT: FAILED\n" : "RESULT: all checks passed\n";
exit($failed ? 1 : 0);
