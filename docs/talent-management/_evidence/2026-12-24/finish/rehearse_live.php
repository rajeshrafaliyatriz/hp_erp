<?php
/*
 * REHEARSAL of ONE additive migration on the live database (DB-RULES.md, "Rehearsal": the same code on a scratch table of the same shape, then dropped; no production table is touched).
 *   php rehearse_live.php <migration-file-name> <real-table> [--create]      (--create: the migration CREATES the table, so there is nothing to copy; <real-table> is the name it creates)
 *
 * It copies the STRUCTURE of <real-table> into `zz_probe_<real-table>` (CREATE TABLE ... LIKE, no rows), runs the migration's own up() against the copy (the migration's table constant is
 * replaced by the copy's name in a temporary copy of the file, so the migrations table is never touched), prints SHOW CREATE TABLE before and after, runs up() a second time (it must
 * change nothing), runs down(), and drops the copy. The real table is only read (for the structure). Run it in a shell WITHOUT the local-clone environment: it prints the host it used.
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$file = $argv[1] ?? '';
$real = $argv[2] ?? '';
if (!preg_match('/^[A-Za-z0-9_]+\.php$/', $file) || !preg_match('/^[A-Za-z0-9_]+$/', $real)) {
    fwrite(STDERR, "usage: php rehearse_live.php <migration-file-name.php> <real-table>\n");
    exit(2);
}
$path = 'database/migrations/' . $file;
if (!is_file($path)) {
    fwrite(STDERR, "no such migration: $path\n");
    exit(2);
}

$cfg = config('database.connections.live');
echo "connection live -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
DB::setDefaultConnection('live');
echo 'server: ' . DB::selectOne('select version() as v')->v . "\n";
echo 'migration: ' . $file . "\nreal table (read only): $real\n";

$probe = 'zz_probe_' . $real;
$source = file_get_contents($path);
$needle = "private const TABLE = '$real';";
if (substr_count($source, $needle) !== 1) {
    fwrite(STDERR, "the migration does not hold exactly one `$needle`: cannot rehearse it safely\n");
    exit(3);
}
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rehearse_' . md5($file . microtime(true)) . '.php';
file_put_contents($tmp, str_replace($needle, "private const TABLE = '$probe';", $source));

$show = function () use ($probe): string {
    $row = (array) DB::selectOne("SHOW CREATE TABLE `$probe`");

    return (string) ($row['Create Table'] ?? end($row));
};

// --create: the migration CREATES its table (nothing to copy): the scratch name is simply the name the migration will create, then up() / up() / down() as below.
$createMode = in_array('--create', $argv, true);

$ok = false;
try {
    DB::statement("DROP TABLE IF EXISTS `$probe`");
    if ($createMode) {
        $before = '(no table yet)';
        echo "\n--- BEFORE\n$before\n";
    } else {
        DB::statement("CREATE TABLE `$probe` LIKE `$real`");
        echo "\n--- scratch table $probe created (structure only)\n";
        $before = $show();
        echo "--- BEFORE\n$before\n";
    }

    $migration = require $tmp;
    $migration->up();
    $after = $show();
    echo "\n--- AFTER up()\n$after\n";
    echo "\nstructure changed by up(): " . ($after !== $before ? 'YES' : 'NO') . "\n";

    $migration->up();
    echo 'second up() changes nothing: ' . ($show() === $after ? 'YES' : 'NO (!)') . "\n";

    $migration->down();
    if ($createMode) {
        $gone = count(DB::select("SHOW TABLES LIKE '" . $probe . "'")) === 0;
        echo "\n--- AFTER down(): the table is " . ($gone ? 'dropped' : 'STILL THERE (!)') . "\n";
        $ok = ($after !== $before) && $gone;
    } else {
        echo "\n--- AFTER down()\n" . $show() . "\n";
        $ok = ($after !== $before) && ($show() !== null);
    }
} catch (Throwable $e) {
    echo "\nFAILED: " . get_class($e) . ': ' . $e->getMessage() . "\n";
} finally {
    DB::statement("DROP TABLE IF EXISTS `$probe`");
    @unlink($tmp);
    $left = DB::select("SHOW TABLES LIKE '" . $probe . "'");
    echo "\nscratch table dropped: " . (count($left) === 0 ? 'YES' : 'NO (!)') . "\n";
}
echo $ok ? "REHEARSAL OK\n" : "REHEARSAL NOT OK\n";
exit($ok ? 0 : 1);
