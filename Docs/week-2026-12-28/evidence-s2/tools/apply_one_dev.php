<?php
/*

 * (S2 copy of w4_apply.php, 30 Dec 2026: the same safeguards, run from the main tree, DEV ONLY by habit: the host label is checked against the address)
 * APPLY ONE additive migration of the interviewer programme on one shared host, with the safeguards (Talent interviewer programme, wave 4, 28 Dec 2026; the owner's word: "haa db3 ane dev bane per
 * live kr database changes", 28 Dec 2026):
 *   python w4db.py <dev|live> -- php w4_apply.php <dev|live> <migration-file.php> <table> [<table> ...]
 * It proves the host (the address must match the label), refuses a migration that is already in the `migrations` table, prints the before-image of the tables the migration touches, shows what the
 * migration WOULD do (`--pretend`, best effort), runs ONLY that file (`migrate --path=<file> --database=<name> --force`, never a plain migrate), prints the after-image and the `migrations` row.
 * A metadata-lock wait longer than 20 seconds is an error, not a hang. The undo is the migration's down() (`migrate:rollback --path=<file> --database=<name> --force`).
 */
chdir(dirname(__DIR__, 4));   // S2: this copy runs from the main tree (the original runs from a scratch clone)
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$label = $argv[1] ?? '';
$file = $argv[2] ?? '';
$tables = array_slice($argv, 3);
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
if (! isset($expect[$label]) || ! preg_match('/^[A-Za-z0-9_]+\.php$/', $file)) {
    fwrite(STDERR, "usage: php w4_apply.php <dev|live> <migration-file.php> <table> [...]\n");
    exit(2);
}
foreach ($tables as $table) {
    if (! preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        fwrite(STDERR, "bad table name: $table\n");
        exit(2);
    }
}
$path = 'database/migrations/' . $file;
if (! is_file($path)) {
    fwrite(STDERR, "no such migration: $path\n");
    exit(2);
}

$connection = $label === 'live' ? 'live' : 'mysql';
$cfg = config('database.connections.' . $connection);
if (! str_contains((string) $cfg['host'], $expect[$label])) {
    fwrite(STDERR, "REFUSED: the host is not {$expect[$label]}\n");
    exit(2);
}
DB::setDefaultConnection($connection);
$db = DB::connection($connection);
$db->statement('SET SESSION lock_wait_timeout = 20');

$name = substr($file, 0, -4);
echo "=== {$name} on {$label} (connection {$connection}) -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
echo 'server: ' . $db->selectOne('select version() as v')->v . '; ' . date('Y-m-d H:i:s') . " (this laptop's clock)\n";

if ($db->table('migrations')->where('migration', $name)->exists()) {
    echo "ALREADY APPLIED on this host (it is in the migrations table): nothing is run\n";
    exit(0);
}

$image = function (string $title) use ($db, $tables): void {
    foreach ($tables as $table) {
        echo "--- {$title}: {$table}\n";
        if (count($db->select("SHOW TABLES LIKE '" . $table . "'")) === 0) {
            echo "(no table)\n";
            continue;
        }
        $row = (array) $db->selectOne("SHOW CREATE TABLE `$table`");
        echo preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) ($row['Create Table'] ?? end($row))) . "\n";
        echo 'rows: ' . $db->selectOne("SELECT COUNT(*) AS n FROM `$table`")->n . "\n";
    }
};

$image('BEFORE');

try {
    $code = Artisan::call('migrate', ['--path' => $path, '--database' => $connection, '--pretend' => true]);
    echo "--- WOULD DO (--pretend, best effort; the scratch-table rehearsal is the real check): exit {$code}\n";
    echo mb_substr(preg_replace('/\x1b\[[0-9;]*m/', '', Artisan::output()), 0, 2500) . "\n";
} catch (Throwable $e) {
    echo "--- WOULD DO (--pretend) could not be shown: " . get_class($e) . "\n";
}

$started = microtime(true);
try {
    $code = Artisan::call('migrate', ['--path' => $path, '--database' => $connection, '--force' => true]);
    $text = preg_replace('/\x1b\[[0-9;]*m/', '', Artisan::output());
} catch (Throwable $e) {
    $code = 1;
    $text = 'FAILED: ' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 600);
}
echo '--- APPLY: exit ' . $code . ' in ' . round(microtime(true) - $started, 1) . " s\n" . mb_substr(trim($text), 0, 1500) . "\n";

$image('AFTER');
$row = $db->table('migrations')->where('migration', $name)->first();
echo '--- migrations table: ' . ($row ? "row id {$row->id}, batch {$row->batch}" : 'NO ROW (the migration did not complete)') . "\n";
exit($code === 0 && $row ? 0 : 1);
