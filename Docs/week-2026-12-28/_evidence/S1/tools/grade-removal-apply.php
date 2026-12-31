<?php
/*
 * S1 / taking the grade system out, 30-31 Dec 2026: APPLY (or undo) the ONE migration `2027_02_10_090000_remove_the_grade_system_columns` on one shared host, with the safeguards of the interviewer
 * programme's w4_apply.php (whose scratch tree no longer exists, so this one boots the main tree):
 *   python -I w4db.py <dev|live> -- php grade-removal-apply.php <dev|live> up       [--owner-go]
 *   python -I w4db.py <dev|live> -- php grade-removal-apply.php <dev|live> rollback [--owner-go]
 * It proves the host (the address must match the label), refuses `up` when the migration is already in the `migrations` table, prints the before-image of the seven tables, shows what the migration
 * would send (`--pretend`), runs ONLY that file (`migrate --path=<file> --database=<name> --force`, never a plain migrate), prints the after-image and the `migrations` row. `rollback` is the file's
 * down() (the columns come back EMPTY; the values are put back by `grade-removal-data.php restore`). On live both need --owner-go: the owner's word for this exact step, and only AFTER the back end that no
 * longer reads or writes these columns is deployed (the old code would fail on a column that is gone). Nothing here prints a password or a token.
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$label = $argv[1] ?? '';
$mode = $argv[2] ?? '';
$ownerGo = in_array('--owner-go', $argv, true);
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
if (! isset($expect[$label]) || ! in_array($mode, ['up', 'rollback'], true)) {
    fwrite(STDERR, "usage: php grade-removal-apply.php <dev|live> <up|rollback> [--owner-go]\n");
    exit(2);
}
if ($label === 'live' && ! $ownerGo) {
    fwrite(STDERR, "REFUSED: live needs --owner-go (the owner's word for this exact step, after the new back end is deployed)\n");
    exit(3);
}

$file = '2027_02_10_090000_remove_the_grade_system_columns.php';
$path = 'database/migrations/' . $file;
if (! is_file($path)) {
    fwrite(STDERR, "no such migration: $path\n");
    exit(2);
}
$tables = ['talent_job_postings', 's_mobility_jobs', 's_mobility_promotions', 's_performance_appraisals', 'talent_internal_jobs', 'talent_succession_plans', 'org_designation'];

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
echo "=== {$mode} {$name} on {$label} (connection {$connection}) -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
echo 'server: ' . $db->selectOne('select version() as v')->v . '; ' . date('Y-m-d H:i:s') . " (this laptop's clock)\n";

$recorded = $db->table('migrations')->where('migration', $name)->exists();
if ($mode === 'up' && $recorded) {
    echo "ALREADY APPLIED on this host (it is in the migrations table): nothing is run\n";
    exit(0);
}
if ($mode === 'rollback' && ! $recorded) {
    echo "NOT APPLIED on this host (it is not in the migrations table): nothing is run\n";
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

$command = $mode === 'up' ? 'migrate' : 'migrate:rollback';
try {
    $code = Artisan::call($command, ['--path' => $path, '--database' => $connection, '--pretend' => true]);
    echo "--- WOULD DO ({$command} --pretend): exit {$code}\n";
    echo mb_substr(preg_replace('/\x1b\[[0-9;]*m/', '', Artisan::output()), 0, 3000) . "\n";
} catch (Throwable $e) {
    echo '--- WOULD DO (--pretend) could not be shown: ' . get_class($e) . "\n";
}

$started = microtime(true);
try {
    $code = Artisan::call($command, ['--path' => $path, '--database' => $connection, '--force' => true]);
    $text = preg_replace('/\x1b\[[0-9;]*m/', '', Artisan::output());
} catch (Throwable $e) {
    $code = 1;
    $text = 'FAILED: ' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 600);
}
echo '--- APPLY: exit ' . $code . ' in ' . round(microtime(true) - $started, 1) . " s\n" . mb_substr(trim($text), 0, 1500) . "\n";

$image('AFTER');
$row = $db->table('migrations')->where('migration', $name)->first();
echo '--- migrations table: ' . ($row ? "row id {$row->id}, batch {$row->batch}" : 'NO ROW') . "\n";
exit($code === 0 && (($mode === 'up') === (bool) $row) ? 0 : 1);
