<?php
/*
 * REHEARSAL of ONE additive migration that touches SEVERAL tables, on a shared host (dev or live, the first argument) (docs/agentic-crm/DB-RULES.md, "Rehearsal"), 26 Dec 2026.
 * rehearse_live.php (2026-12-24/finish) handles a migration with exactly one `private const TABLE`; the two round-2 migrations name their tables with other constants and touch two
 * tables each, so this is the same idea with a list of constants:
 *
 *   php rehearse_live_multi.php <migration-file.php> <CONST=table:create|copy> [<CONST=table:create|copy> ...]
 *   php rehearse_live_multi.php 2027_02_03_100000_create_talent_team_roles_and_member_role_id.php ROLES=talent_team_roles:create TEAM=talent_team_members:copy
 *   php rehearse_live_multi.php 2027_02_03_110000_add_candidate_assessment_competency_scores.php SCORES=talent_candidate_competency_scores:create SITTINGS=talent_candidate_assessments:copy
 *
 * For every CONST it replaces `private const CONST = 'table';` in a TEMP COPY of the migration (the migrations table is never touched) by `zz_probe_<table>`:
 *   copy    the scratch table is made with CREATE TABLE ... LIKE <table> (structure only, no rows): the migration ALTERs the copy
 *   create  the migration creates the scratch table itself
 * It prints every scratch table before and after up(), runs up() a second time (it must change nothing), runs down() (a copy must return to its starting structure, a created table must
 * be gone) and drops every scratch table. A real table is only READ (for its structure). Run it in a shell WITHOUT the local-clone environment: it prints the host it used.
 */
chdir('D:/dev/w1-scratch/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$usage = "usage: php rehearse_live_multi.php <migration-file.php> <CONST=table:create|copy> [...]\n";
$label = $argv[1] ?? '';
$expect = ['dev' => '202.47.117.220', 'live' => '128.199.17.97'];
if (! isset($expect[$label])) {
    fwrite(STDERR, "the first argument must be dev or live\n");
    exit(2);
}
$argv = array_merge([$argv[0]], array_slice($argv, 2));
$file = $argv[1] ?? '';
$specs = array_slice($argv, 2);
if (!preg_match('/^[A-Za-z0-9_]+\.php$/', $file) || $specs === []) {
    fwrite(STDERR, $usage);
    exit(2);
}
$path = 'database/migrations/' . $file;
if (!is_file($path)) {
    fwrite(STDERR, "no such migration: $path\n");
    exit(2);
}

$connection = $label === 'live' ? 'live' : 'mysql';
$cfg = config('database.connections.' . $connection);
echo "label {$label}, connection {$connection} -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
if (! str_contains((string) $cfg['host'], $expect[$label])) {
    fwrite(STDERR, "REFUSED: the host is not {$expect[$label]}\n");
    exit(2);
}
DB::setDefaultConnection($connection);
DB::statement('SET SESSION lock_wait_timeout = 20');
echo 'server: ' . DB::selectOne('select version() as v')->v . "\n";
echo 'migration: ' . $file . "\n";

$source = file_get_contents($path);
$consts = [];
foreach ($specs as $spec) {
    if (!preg_match('/^([A-Z_]+)=([A-Za-z0-9_]+):(create|copy)$/', $spec, $m)) {
        fwrite(STDERR, $usage);
        exit(2);
    }
    [, $const, $real, $mode] = $m;
    $needle = "private const $const = '$real';";
    if (substr_count($source, $needle) !== 1) {
        fwrite(STDERR, "the migration does not hold exactly one `$needle`: cannot rehearse it safely\n");
        exit(3);
    }
    $consts[$const] = ['real' => $real, 'probe' => 'zz_probe_' . $real, 'mode' => $mode, 'needle' => $needle];
}

$patched = $source;
foreach ($consts as $const => $c) {
    $patched = str_replace($c['needle'], "private const $const = '{$c['probe']}';", $patched);
    echo "  $const: " . $c['real'] . ($c['mode'] === 'copy' ? ' (read for its structure)' : ' (created by the migration)') . ' -> ' . $c['probe'] . "\n";
}
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rehearse_' . md5($file . microtime(true)) . '.php';
file_put_contents($tmp, $patched);

$show = function (string $table): string {
    if (count(DB::select("SHOW TABLES LIKE '" . $table . "'")) === 0) {
        return '(no table)';
    }
    $row = (array) DB::selectOne("SHOW CREATE TABLE `$table`");

    return preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) ($row['Create Table'] ?? end($row)));
};
$snapshot = function () use ($consts, $show): array {
    $out = [];
    foreach ($consts as $c) {
        $out[$c['probe']] = $show($c['probe']);
    }

    return $out;
};
$print = function (string $title, array $images): void {
    echo "\n--- $title\n";
    foreach ($images as $table => $sql) {
        echo "[$table]\n$sql\n";
    }
};

$ok = false;
try {
    foreach ($consts as $c) {
        DB::statement("DROP TABLE IF EXISTS `{$c['probe']}`");
    }
    foreach ($consts as $c) {
        if ($c['mode'] === 'copy') {
            DB::statement("CREATE TABLE `{$c['probe']}` LIKE `{$c['real']}`");
        }
    }
    $before = $snapshot();
    $print('BEFORE (scratch)', $before);

    $migration = require $tmp;
    $migration->up();
    $after = $snapshot();
    $print('AFTER up()', $after);
    $changed = $after !== $before;
    echo "\nstructure changed by up(): " . ($changed ? 'YES' : 'NO (!)') . "\n";

    $migration->up();
    $idempotent = $snapshot() === $after;
    echo 'second up() changes nothing: ' . ($idempotent ? 'YES' : 'NO (!)') . "\n";

    $migration->down();
    $down = $snapshot();
    $print('AFTER down()', $down);
    $restored = true;
    foreach ($consts as $c) {
        $t = $c['probe'];
        $restored = $restored && ($c['mode'] === 'create' ? $down[$t] === '(no table)' : $down[$t] === $before[$t]);
    }
    echo "\ndown() returns every scratch table to its starting state: " . ($restored ? 'YES' : 'NO (!)') . "\n";

    $ok = $changed && $idempotent && $restored;
} catch (Throwable $e) {
    echo "\nFAILED: " . get_class($e) . ': ' . $e->getMessage() . "\n";
} finally {
    foreach ($consts as $c) {
        DB::statement("DROP TABLE IF EXISTS `{$c['probe']}`");
    }
    @unlink($tmp);
    $left = [];
    foreach ($consts as $c) {
        if (count(DB::select("SHOW TABLES LIKE '" . $c['probe'] . "'")) > 0) {
            $left[] = $c['probe'];
        }
    }
    echo "\nscratch tables dropped: " . ($left === [] ? 'YES' : 'NO (!) ' . implode(', ', $left)) . "\n";
}
echo $ok ? "REHEARSAL OK\n" : "REHEARSAL NOT OK\n";
exit($ok ? 0 : 1);
