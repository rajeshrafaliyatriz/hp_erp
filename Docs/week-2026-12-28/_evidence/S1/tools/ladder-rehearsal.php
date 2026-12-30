<?php
/*
 * S1 / grade ladder, 30 Dec 2026: the REHEARSAL on a host (dev or live): the real command, --apply, inside ONE transaction that is ROLLED BACK at the end. It shows that the writer path (the policy version,
 * its audit entry) works on that host's MariaDB (live is 10.1, not strict) and that a rollback leaves nothing behind. Row counts are read before, inside, and after.
 *   CACHE_STORE=array QUEUE_CONNECTION=sync SESSION_DRIVER=array MAIL_MAILER=array php <this file> <mysql|live> <org> [<org>...]    (cache and queue forced off so nothing but the policy and its audit entry is written)
 * The only thing that is ever committed here is nothing: the script always ends with a rollback, and refuses to run if the transaction level is not what it expects.
 */
$connection = $argv[1] ?? '';
$orgs = array_map('intval', array_slice($argv, 2));
if (! in_array($connection, ['mysql', 'live'], true) || $orgs === []) { fwrite(STDERR, "usage: php ladder-rehearsal.php <mysql|live> <org>...\n"); exit(2); }

$root = dirname(__DIR__, 5);
chdir($root);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

DB::setDefaultConnection($connection);
config(['database.default' => $connection]);
$host = (string) config("database.connections.$connection.host");
echo "connection '$connection' (host $host)\n";

$expect = $connection === 'live' ? '128.199.17.97' : '202.47.117.220';
if (strpos($host, $expect) === false) { fwrite(STDERR, "WRONG HOST\n"); exit(1); }

function counts(string $in): array {
    return [
        'policy_versions_all'  => (int) DB::table('g2g_ms_policy_version')->count(),
        'policy_versions_grades' => (int) DB::table('g2g_ms_policy_version')->where('area_key', 'org.grades')->count(),
        'audit_events_policy_saved' => (int) DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count(),
        'audit_events_all' => (int) DB::table('g2g_event')->count(),
    ];
}

$before = counts('before');
echo 'BEFORE        ' . json_encode($before) . "\n";

if (DB::transactionLevel() !== 0) { fwrite(STDERR, "unexpected open transaction\n"); exit(1); }
DB::beginTransaction();
try {
    $args = ['--org' => $orgs, '--connection' => $connection, '--apply' => true];
    if ($connection === 'live') { $args['--confirm-live'] = true; }
    $exit = Artisan::call('master-setup:seed-grade-ladder', $args);
    echo "command exit code: $exit\n" . Artisan::output();
    echo 'INSIDE (tx)   ' . json_encode(counts('inside')) . "\n";
    $steps = [];
    foreach ($orgs as $o) { $steps[$o] = array_column((new App\Services\People\DesignationGrades())->steps($o), 'grade'); }
    echo 'ladder the readers see inside the transaction: ' . json_encode($steps) . "\n";
    $row = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->orderByDesc('id')->first(['id', 'sub_institute_id', 'actor_id', 'entity_type', 'entity_id']);
    echo 'newest audit entry inside: ' . json_encode($row) . "\n";
} finally {
    DB::rollBack();
}
echo 'transaction level after rollback: ' . DB::transactionLevel() . "\n";
$after = counts('after');
echo 'AFTER         ' . json_encode($after) . "\n";
echo $before === $after ? "ROLLED BACK CLEAN: every count is exactly what it was\n" : "!!! COUNTS DIFFER AFTER ROLLBACK\n";
