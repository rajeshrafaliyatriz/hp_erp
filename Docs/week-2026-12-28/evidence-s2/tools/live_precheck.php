<?php
/*
 * S2 / E: READ-ONLY look at the LIVE database BEFORE the owner's two "go" items of 31 Dec 2026 (the migration `2027_02_09_090000_add_access_doors_to_talent_offboarding_cases` and
 * `tbluser:clean-leaving-dates --apply`). Run through the host-proof wrapper, which gives the child ONLY the live credentials and never prints them:
 *
 *   python w4db.py live -- C:/xampp/php/php.exe <this file> live
 *
 * It proves the host (the address must be 128.199.17.97), opens a READ ONLY session, and prints: the server, the structure of `talent_offboarding_cases` (columns, engine, row format), whether
 * any of the six new columns or the migration's `migrations` row is already there, any leftover `zz_probe_` table, and COUNTS (never names, e-mails or ids) of the people who hold a zero
 * leaving date, per organisation and status. SELECT / SHOW only.
 */
chdir('D:/dev/w1-scratch/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$label = $argv[1] ?? '';
if ($label !== 'live') {
    fwrite(STDERR, "usage: php live_precheck.php live\n");
    exit(2);
}
$cfg = config('database.connections.mysql');
if (! str_contains((string) $cfg['host'], '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: the host is not 128.199.17.97\n");
    exit(2);
}
$db = DB::connection('mysql');
$db->statement('SET SESSION TRANSACTION READ ONLY');
echo "host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
echo 'server: ' . $db->selectOne('select version() as v')->v . '; sql_mode: ' . $db->selectOne('select @@sql_mode as m')->m . '; ' . date('Y-m-d H:i:s') . " (this laptop's clock)\n";

echo "\n--- talent_offboarding_cases: columns\n";
$six = ['access_closed_at', 'access_closed_by', 'login_closed_at', 'login_closed_by', 'access_restored_at', 'access_before'];
$names = [];
foreach ($db->select('SHOW COLUMNS FROM `talent_offboarding_cases`') as $column) {
    $column = (array) $column;
    $names[] = $column['Field'];
    echo '  ' . $column['Field'] . '  ' . $column['Type'] . '  null=' . $column['Null'] . '  default=' . var_export($column['Default'], true) . "\n";
}
echo 'any of the six already there: ' . (implode(',', array_intersect($six, $names)) ?: 'none') . "\n";

$status = (array) $db->selectOne("SHOW TABLE STATUS WHERE Name = 'talent_offboarding_cases'");
echo 'engine ' . ($status['Engine'] ?? '?') . ', row format ' . ($status['Row_format'] ?? '?') . ', rows ' . ($status['Rows'] ?? '?') . ', collation ' . ($status['Collation'] ?? '?') . "\n";
echo 'exit cases (all rows): ' . $db->table('talent_offboarding_cases')->count() . "\n";

echo "\n--- migrations table\n";
$name = '2027_02_09_090000_add_access_doors_to_talent_offboarding_cases';
echo 'row for ' . $name . ': ' . ($db->table('migrations')->where('migration', $name)->exists() ? 'YES (already applied)' : 'no (pending)') . "\n";
$last = $db->table('migrations')->orderByDesc('id')->first(['id', 'migration', 'batch']);
echo 'newest recorded: id ' . $last->id . ', batch ' . $last->batch . ', ' . $last->migration . "\n";

echo "\n--- leftover probe tables\n";
$probes = $db->select("SHOW TABLES LIKE 'zz\\_probe\\_%'");
echo count($probes) === 0 ? "none\n" : count($probes) . " found\n";

echo "\n--- tbluser.terminated_date: zero dates (counts only)\n";
$rows = $db->select("SELECT sub_institute_id AS org, status, (deleted_at IS NOT NULL) AS soft_deleted, COUNT(*) AS n FROM tbluser WHERE terminated_date IS NOT NULL AND terminated_date < '1000-01-01' GROUP BY sub_institute_id, status, (deleted_at IS NOT NULL) ORDER BY sub_institute_id, status");
if ($rows === []) {
    echo "none\n";
}
foreach ($rows as $r) {
    echo "  org {$r->org}, status {$r->status}, " . ($r->soft_deleted ? 'soft-deleted' : 'not deleted') . ": {$r->n}\n";
}
echo 'total rows with a zero leaving date: ' . array_sum(array_map(fn ($r) => (int) $r->n, $rows)) . "\n";
$real = $db->selectOne("SELECT COUNT(*) AS n FROM tbluser WHERE terminated_date IS NOT NULL AND terminated_date >= '1000-01-01'");
echo 'rows with a REAL leaving date (untouched by the command): ' . $real->n . "\n";
