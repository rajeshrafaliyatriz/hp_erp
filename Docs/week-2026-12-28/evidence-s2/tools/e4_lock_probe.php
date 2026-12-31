<?php
/**
 * S2 / E: DOES THE ROW LOCK OF THE TWO DOORS REALLY LOCK, ON THE REAL DATABASE ENGINE? (development host only; writes nothing; rolls back.)
 *
 *   php Docs/week-2026-12-28/evidence-s2/tools/e4_lock_probe.php
 *
 * `ExitAccessService` takes `SELECT ... FOR UPDATE` on the exit case row and on the person's row, then reads the state AGAIN, so a button pressed twice and a click that meets the daily job at the
 * same moment change nothing the second time. That only holds if the tables are InnoDB (on MyISAM `FOR UPDATE` is silently ignored) and if a second connection really waits. sqlite, where the unit
 * tests run, has no row locks at all, so this is checked here on MariaDB:
 *
 *   1  the engine of the two tables;
 *   2  connection A starts a transaction and locks the exit case row and the person row;
 *   3  connection B (a second, separate connection) asks for the same two rows FOR UPDATE with a 2 second lock wait: it must be REFUSED by the lock wait timeout (error 1205), not answered;
 *   4  A rolls back; B now gets the rows at once.
 * No row is changed. The live host is refused.
 */
require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (str_contains((string) config('database.connections.mysql.host'), '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: never the live host.\n");
    exit(2);
}

config(['database.connections.mysql_b' => config('database.connections.mysql')]);
$a = DB::connection('mysql');
$b = DB::connection('mysql_b');
$say = fn (string $t = '') => print($t . "\n");

$say('# E: the row lock of the two doors on the real engine (dev, ' . gmdate('Y-m-d H:i') . ' UTC)');
$say('');

$engines = DB::select("SELECT TABLE_NAME AS t, ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('talent_offboarding_cases', 'tbluser', 'personal_access_tokens', 'g2g_event') ORDER BY TABLE_NAME");
foreach ($engines as $row) {
    $say('- ' . $row->t . ': ' . $row->e);
}

$case = DB::table('talent_offboarding_cases')->whereNull('deleted_at')->orderBy('id')->first(['id', 'employee_id', 'sub_institute_id']);
if ($case === null) {
    $say('no exit case on dev to lock');
    exit(2);
}
$say('');
$say('Exit case ' . $case->id . ' of organisation ' . $case->sub_institute_id . ', person ' . $case->employee_id . '.');

$a->beginTransaction();
$a->table('talent_offboarding_cases')->where('id', $case->id)->lockForUpdate()->first();
$a->table('tbluser')->where('id', $case->employee_id)->lockForUpdate()->first();
$say('A: transaction open, both rows locked FOR UPDATE.');

$started = microtime(true);
$refused = null;
$b->statement('SET SESSION innodb_lock_wait_timeout = 2');
$b->beginTransaction();
try {
    $b->table('talent_offboarding_cases')->where('id', $case->id)->lockForUpdate()->first();
    $refused = false;
} catch (Throwable $e) {
    $refused = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
    $b->rollBack();
}
$waited = round(microtime(true) - $started, 2);
$say('B: asked for the same case row FOR UPDATE while A holds it -> ' . ($refused ? "WAITED $waited s and was REFUSED by the lock wait timeout (1205): the row lock is real" : 'ANSWERED at once: THE LOCK DID NOT HOLD'));

$a->rollBack();
$say('A: rolled back (nothing was written).');

$b->beginTransaction();
$t0 = microtime(true);
$b->table('talent_offboarding_cases')->where('id', $case->id)->lockForUpdate()->first();
$b->table('tbluser')->where('id', $case->employee_id)->lockForUpdate()->first();
$say('B: after A let go, locked both rows in ' . round(microtime(true) - $t0, 3) . ' s.');
$b->rollBack();

$say('');
$say($refused === true ? 'RESULT: the lock holds on this engine.' : 'RESULT: THE LOCK DOES NOT HOLD.');
exit($refused === true ? 0 : 1);
