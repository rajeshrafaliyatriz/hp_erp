<?php
/*
 * Clone the DEV schema (+ tenant 3/6 data, + small config tables) into the LOCAL MariaDB on 127.0.0.1:3307 (db hp_erp_e2e).
 * READ-ONLY against the dev host (mysqldump --single-transaction). Credentials come from Laravel config at run time and reach mysqldump
 * through the MYSQL_PWD environment variable only: never printed, never on a command line.
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$dump = 'D:/dev/talent-e2e-db/dump';
$log = "$dump/clone.log";
$bin = 'C:/xampp/mysql/bin';
$c = config('database.connections.mysql');
$db = $c['database'];
$LOCAL = ['-h', '127.0.0.1', '-P', '3307', '-u', 'root'];

function logln(string $m): void { global $log; file_put_contents($log, date('H:i:s') . " $m\n", FILE_APPEND); }
function run(array $cmd, array $env, ?string $stdoutFile, ?string $stdinFile = null): int {
    global $log;
    $desc = [
        0 => $stdinFile ? ['file', $stdinFile, 'r'] : ['pipe', 'r'],
        1 => $stdoutFile ? ['file', $stdoutFile, 'w'] : ['file', $log, 'a'],
        2 => ['file', $log, 'a'],
    ];
    $p = proc_open($cmd, $desc, $pipes, null, array_merge(getenv(), $env));
    if (!is_resource($p)) return -1;
    if (isset($pipes[0]) && is_resource($pipes[0])) fclose($pipes[0]);
    return proc_close($p);
}

file_put_contents($log, '');
$remoteEnv = ['MYSQL_PWD' => (string) $c['password']];
$remote = ['-h', $c['host'], '-P', (string) ($c['port'] ?? 3306), '-u', $c['username']];

// ---- table groups
$structOnly = ['hpbrain_operational_records', 'hpbrain_evidence', 'hpbrain_event_store', 's_skill_map_k_a', 's_user_jobrole_task', 's_skill_knowledge_ability',
    's_user_skill_jobrole', 's_jobrole_task', 'legacy_skill_map', 'personal_access_tokens', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];
$tables = array_map(fn($r) => $r->n, DB::select("select table_name n from information_schema.tables where table_schema=? and table_type='BASE TABLE' order by 1", [$db]));
$intTenant = array_map(fn($r) => $r->n, DB::select("select table_name n from information_schema.columns where table_schema=? and column_name='sub_institute_id' and data_type in ('int','bigint','smallint','tinyint','mediumint')", [$db]));
$A = array_values(array_diff(array_intersect($tables, $intTenant), $structOnly));
$B = array_values(array_diff($tables, $intTenant, $structOnly));
logln('tables=' . count($tables) . " groupA(tenant-filtered)=" . count($A) . " groupB(full)=" . count($B) . " structure-only=" . count($structOnly));

$common = ['--default-character-set=utf8mb4', '--single-transaction', '--quick', '--skip-lock-tables', '--skip-comments', '--hex-blob'];

// ---- 1 structure of everything (no triggers)
logln('dump structure');
$rc = run(array_merge([$bin . '/mysqldump.exe'], $remote, $common, ['--no-data', '--skip-triggers', $db]), $remoteEnv, "$dump/01_structure.sql");
logln("structure rc=$rc size=" . filesize("$dump/01_structure.sql"));

// ---- 2 tenant-filtered data
logln('dump tenant data');
$rc = run(array_merge([$bin . '/mysqldump.exe'], $remote, $common, ['--no-create-info', '--skip-triggers', '--extended-insert', '--where=(sub_institute_id IN (3,6) OR sub_institute_id IS NULL OR sub_institute_id = 0)', $db], $A), $remoteEnv, "$dump/02_data_tenant.sql");
logln("tenant data rc=$rc size=" . filesize("$dump/02_data_tenant.sql"));

// ---- 3 full small tables
logln('dump full data');
$rc = run(array_merge([$bin . '/mysqldump.exe'], $remote, $common, ['--no-create-info', '--skip-triggers', '--extended-insert', $db], $B), $remoteEnv, "$dump/03_data_full.sql");
logln("full data rc=$rc size=" . filesize("$dump/03_data_full.sql"));

// ---- 4 triggers only
logln('dump triggers');
$rc = run(array_merge([$bin . '/mysqldump.exe'], $remote, $common, ['--no-data', '--no-create-info', '--triggers', $db]), $remoteEnv, "$dump/04_triggers.sql");
logln("triggers rc=$rc size=" . filesize("$dump/04_triggers.sql"));

// ---- import locally
$init = '--init-command=SET FOREIGN_KEY_CHECKS=0, UNIQUE_CHECKS=0, SQL_MODE=\'NO_AUTO_VALUE_ON_ZERO\'';
foreach (['01_structure.sql', '02_data_tenant.sql', '03_data_full.sql', '04_triggers.sql'] as $f) {
    logln("import $f");
    $rc = run(array_merge([$bin . '/mysql.exe'], $LOCAL, ['--default-character-set=utf8mb4', '--force', $init, 'hp_erp_e2e']), [], null, "$dump/$f");
    logln("import $f rc=$rc");
}
logln('DONE');
