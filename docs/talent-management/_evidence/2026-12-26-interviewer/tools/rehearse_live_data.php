<?php
/*
 * REHEARSAL of a DATA migration (menu rows, rights) on the live database (docs/agentic-crm/DB-RULES.md, "Rehearsal"), 26 Dec 2026.
 * rehearse_live.php / rehearse_live_multi.php copy a table's STRUCTURE; a data migration needs the DATA too, so this copies each named table WITH its rows into `zz_probe_<table>`, runs the
 * migration's up() against the copies (the table names are replaced in a TEMP COPY of the file, so no real table is written and the migrations table is never touched), shows what it added,
 * runs up() a second time (it must add nothing), runs down() (it must leave exactly what was there before: row counts AND a table checksum), and drops every copy.
 *
 *   php rehearse_live_data.php <migration-file.php> <table> [<table> ...]
 *   php rehearse_live_data.php 2027_02_04_080000_add_my_interviews_menu_and_rights.php tblmenumaster_g2g tblgroupwise_rights_g2g
 *
 * A table the migration only READS (tbluserprofilemaster) is not named here and stays real. Run it in a shell WITHOUT the local-clone environment: it prints the host it used.
 * Real tables are only READ (to copy them). Nothing is committed to a real table.
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$usage = "usage: php rehearse_live_data.php <migration-file.php> <table> [<table> ...]\n";
$file = $argv[1] ?? '';
$tables = array_slice($argv, 2);
if (!preg_match('/^[A-Za-z0-9_]+\.php$/', $file) || $tables === []) {
    fwrite(STDERR, $usage);
    exit(2);
}
foreach ($tables as $table) {
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        fwrite(STDERR, $usage);
        exit(2);
    }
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
echo 'migration: ' . $file . "\n";

$source = file_get_contents($path);
$patched = $source;
foreach ($tables as $table) {
    $count = substr_count($source, "'" . $table . "'");
    if ($count < 1) {
        fwrite(STDERR, "the migration never names '$table' in quotes: nothing would be rehearsed on it\n");
        exit(3);
    }
    $patched = str_replace("'" . $table . "'", "'zz_probe_" . $table . "'", $patched);
    echo "  $table: named $count time(s) in the file -> zz_probe_$table\n";
}
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rehearse_data_' . md5($file . microtime(true)) . '.php';
file_put_contents($tmp, $patched);

$count = fn (string $table): int => (int) DB::selectOne("SELECT COUNT(*) AS n FROM `$table`")->n;
$sum = function (string $table): string {
    $row = (array) DB::selectOne("CHECKSUM TABLE `$table`");

    return (string) ($row['Checksum'] ?? end($row));
};
$snapshot = function () use ($tables, $count, $sum): array {
    $out = [];
    foreach ($tables as $table) {
        $out[$table] = ['rows' => $count("zz_probe_$table"), 'checksum' => $sum("zz_probe_$table")];
    }

    return $out;
};
$say = function (string $title, array $image): void {
    echo "\n--- $title\n";
    foreach ($image as $table => $facts) {
        echo "  $table: {$facts['rows']} rows, checksum {$facts['checksum']}\n";
    }
};

$ok = false;
try {
    foreach ($tables as $table) {
        DB::statement("DROP TABLE IF EXISTS `zz_probe_$table`");
    }
    foreach ($tables as $table) {
        DB::statement("CREATE TABLE `zz_probe_$table` LIKE `$table`");
        DB::statement("INSERT INTO `zz_probe_$table` SELECT * FROM `$table`");
    }
    $before = $snapshot();
    $say('BEFORE (the copies)', $before);

    $migration = require $tmp;
    $migration->up();
    $after = $snapshot();
    $say('AFTER up()', $after);
    $added = [];
    foreach ($tables as $table) {
        $added[$table] = $after[$table]['rows'] - $before[$table]['rows'];
    }
    echo "\nrows added by up(): " . json_encode($added) . "\n";
    $changed = $after !== $before;
    echo 'something was written: ' . ($changed ? 'YES' : 'NO (!)') . "\n";

    $migration->up();
    $again = $snapshot();
    $idempotent = $again === $after;
    echo 'second up() changes nothing: ' . ($idempotent ? 'YES' : 'NO (!)') . "\n";

    $migration->down();
    $down = $snapshot();
    $say('AFTER down()', $down);
    $restored = $down === $before;
    echo 'down() returns every copy to its starting rows and checksum: ' . ($restored ? 'YES' : 'NO (!)') . "\n";

    $ok = $changed && $idempotent && $restored;
} catch (Throwable $e) {
    echo "\nFAILED: " . get_class($e) . ': ' . $e->getMessage() . "\n";
} finally {
    foreach ($tables as $table) {
        DB::statement("DROP TABLE IF EXISTS `zz_probe_$table`");
    }
    @unlink($tmp);
    $left = [];
    foreach ($tables as $table) {
        if (count(DB::select("SHOW TABLES LIKE 'zz_probe_" . $table . "'")) > 0) {
            $left[] = "zz_probe_$table";
        }
    }
    echo "\nscratch copies dropped: " . ($left === [] ? 'YES' : 'NO (!) ' . implode(', ', $left)) . "\n";
}
echo $ok ? "REHEARSAL OK\n" : "REHEARSAL NOT OK\n";
exit($ok ? 0 : 1);
