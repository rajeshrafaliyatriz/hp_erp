<?php
/*
 * READ ONLY. What stands between the owner and ONE real test e-mail to his own address through the Recruitment screen, on dev or on live?   23 Dec 2026
 *
 *   php mail_readiness_report.php <mysql|live>      (NO e2e env: this uses the repository's own .env, so `mysql` is DEV and `live` is the live host)
 *
 * A READ ONLY transaction and counts/ids only: never a password, never an address other than the owner's own (and that one only as a count).
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

const OWNER = 'milanbaldaniya29@gmail.com';
$name = $argv[1] ?? '';
if (!in_array($name, ['mysql', 'live'], true)) {
    fwrite(STDERR, "usage: php mail_readiness_report.php <mysql|live>\n");
    exit(2);
}
$cfg = config("database.connections.$name");
if ($name === 'mysql' && in_array($cfg['host'], ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSED: 'mysql' is the local clone in this shell; run it without e2e_env.sh so it reads dev\n");
    exit(2);
}
$db = DB::connection($name);
$db->statement('SET SESSION max_statement_time = 30');
$db->unprepared('START TRANSACTION READ ONLY');
echo "host {$cfg['host']}, server ", $db->selectOne('select version() as v')->v, "\n";

echo 'organisation 6, outbound e-mail switch (school_setup.outbound_email_enabled): ', var_export($db->table('school_setup')->where('id', 6)->value('outbound_email_enabled'), true), "\n";
$profiles = $db->table('smtp_details')->where('sub_institute_id', 6)->whereNull('deleted_at')->get(['id', 'module_key', 'server_address', 'port', 'gmail', 'password']);
foreach ($profiles as $p) {
    echo '  mail profile ', $p->id, ': module ', var_export($p->module_key, true), ', server ', $p->server_address, ':', $p->port, ', sender set: ', $p->gmail ? 'yes' : 'no', ', password set: ', $p->password ? 'yes' : 'no', "\n";
}
echo '  mail profiles of organisation 6: ', count($profiles), "\n";
$apps = $db->table('talent_job_applications')->where('sub_institute_id', 6)->where('email', OWNER)->whereNull('deleted_at')->get(['id', 'status', 'job_id']);
echo 'applications of organisation 6 that hold the owner\'s address: ', count($apps), ' (ids ', implode(',', $apps->pluck('id')->all()), ')', "\n";
echo 'bulk e-mail tables present: ', ($db->selectOne("SHOW TABLES LIKE 'talent_candidate_messages'") ? 'yes' : 'NO'), "\n";
echo 'messages logged by the bulk e-mail so far in organisation 6: ', $db->selectOne("SHOW TABLES LIKE 'talent_candidate_messages'") ? $db->table('talent_candidate_messages')->where('sub_institute_id', 6)->count() : 'n/a', "\n";
$db->unprepared('ROLLBACK');
