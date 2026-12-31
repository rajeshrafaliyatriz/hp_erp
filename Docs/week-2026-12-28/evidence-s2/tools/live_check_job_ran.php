<?php
/*
 * S2 / E: READ-ONLY look at the LIVE database: has anything closed an exit case's doors on its own? (31 Dec 2026, after a dev run showed doors closed by a job nobody scheduled in the working tree.)
 * Run through the host-proof wrapper, which gives the child ONLY the live credentials and never prints them:
 *
 *   python w4db.py live -- C:/xampp/php/php.exe <this file> live
 *
 * It proves the host (128.199.17.97), opens a READ ONLY session, and prints COUNTS and TIMESTAMPS only (no names, no e-mail addresses): the exit cases whose last working day has passed and whether
 * each door is closed, and the audit entries of kind `offboarding.access_closed` / `offboarding.login_closed` (actor, time). SELECT / SHOW only.
 */
chdir('D:/dev/w1-scratch/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (($argv[1] ?? '') !== 'live') {
    fwrite(STDERR, "usage: php live_check_job_ran.php live\n");
    exit(2);
}
$cfg = config('database.connections.mysql');
if (! str_contains((string) $cfg['host'], '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: the host is not 128.199.17.97\n");
    exit(2);
}
$db = DB::connection('mysql');
$db->statement('SET SESSION TRANSACTION READ ONLY');
echo "host {$cfg['host']}:{$cfg['port']}; server clock " . $db->selectOne('select now() as n')->n . '; this laptop ' . date('Y-m-d H:i:s') . " (UTC)\n";

echo "\n--- exit cases whose last working day has passed (not deleted)\n";
foreach ($db->select("select id, sub_institute_id as org, status, last_working_day, access_closed_at, login_closed_at, updated_at from talent_offboarding_cases where deleted_at is null and last_working_day is not null and last_working_day < curdate() order by id") as $r) {
    echo '  ' . json_encode($r) . "\n";
}

echo "\n--- audit: doors closed (newest 15; type, actor, time only)\n";
foreach ($db->select("select id, type, entity_id, actor_id, occurred_at from g2g_audit_log where type in ('offboarding.access_closed','offboarding.login_closed','offboarding.access_restored') order by id desc limit 15") as $r) {
    echo '  ' . json_encode($r) . "\n";
}
echo "\nreads only; nothing was written.\n";
