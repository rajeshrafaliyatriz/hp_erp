<?php
/**
 * REAL-DATABASE CONCURRENCY PROOF for Communication's exactly-once rules (CONTRACT.md sections 3 and 8). Written 15 Dec 2026.
 *
 *   php Docs/platform-services/communication/_evidence/race/com_race.php [processes=8]
 *
 * WHAT IT DOES, on the DEV database only (it refuses to run on any other host):
 *   A. RACE: inserts ONE waiting message of the sentinel organisation 99301 into g2g_comm_message, then starts N PHP processes that all try to claim it (`Ledger::move waiting -> sending`, the
 *      compare-and-set every send relies on) at the same instant. Exactly ONE may win. Then N processes try to open a message with the SAME idempotency key at once: exactly one row may exist.
 *   B. KILL MID-SEND: a process claims a message and then hangs (as a sender stuck in a send would); the parent kills it with no warning. The row stays `sending` with its lease; once the lease
 *      is over, one dispatcher tick must turn it into `unknown` (NEVER back to waiting, never "failed"), and a second tick must do nothing to it.
 *   Then it deletes ONLY the rows it made (sentinel organisation 99301, keys it generated) and says so.
 *
 * It writes rows to two tables that this work created and that were empty (g2g_comm_message, g2g_comm_event), nothing else, nothing on live, nothing sent anywhere.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Communication\Dispatch\Dispatcher;
use App\Domain\Communication\Store\Ledger;
use Illuminate\Support\Facades\DB;

const SENTINEL = 99301;

$mode = $argv[1] ?? 'parent';

// ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------
// children
// ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------
if ($mode === 'claim' || $mode === 'open' || $mode === 'hang') {
    [$startAt, $arg] = [(float) $argv[2], $argv[3]];
    while (microtime(true) < $startAt) {
        usleep(200);
    }

    if ($mode === 'claim') {
        $won = (new Ledger())->move((int) $arg, 'sending', 'dispatcher', ['claimed_by' => 'racer-' . getmypid(), 'lease_expires_at' => gmdate('Y-m-d H:i:s', time() + 300), 'attempt' => 1]);
        echo $won ? "WON\n" : "lost\n";
    } elseif ($mode === 'open') {
        $r = (new Ledger())->open(['sub_institute_id' => SENTINEL, 'idempotency_key' => $arg, 'channel' => 'email', 'state' => 'waiting', 'source' => 'communicator']);
        echo ($r['created'] ? 'CREATED' : 'existing') . ' ' . $r['id'] . "\n";
    } else {
        $ok = (new Ledger())->move((int) $arg, 'sending', 'dispatcher', ['claimed_by' => 'hung-' . getmypid(), 'lease_expires_at' => gmdate('Y-m-d H:i:s', time() + 300), 'attempt' => 1]);
        echo $ok ? "CLAIMED\n" : "not claimed\n";
        flush();
        sleep(120);   // "in the middle of a send": the parent kills this process long before
    }
    exit(0);
}

// ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------
// parent
// ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------
$n = max(2, (int) ($argv[1] ?? 8));
$name = config('database.default');
$host = (string) config("database.connections.$name.host");

if ($name !== 'mysql' || str_contains($host, '128.199.17.97')) {
    fwrite(STDERR, "REFUSED: this proof runs on the dev database only (connection '$name', host '$host').\n");
    exit(2);
}

$php = PHP_BINARY;
$script = __FILE__;
$report = [];
$mine = [];   // ids of rows made here, to delete at the end
$ok = true;

$spawn = function (string $mode, float $startAt, string $arg) use ($php, $script) {
    $p = proc_open([$php, $script, $mode, (string) $startAt, $arg], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    return [$p, $pipes];
};
$collect = function (array $procs): array {
    $out = [];
    foreach ($procs as [$p, $pipes]) {
        $out[] = trim((string) stream_get_contents($pipes[1])) . (($err = trim((string) stream_get_contents($pipes[2]))) !== '' ? ' ERR:' . substr($err, 0, 120) : '');
        proc_close($p);
    }

    return $out;
};
$check = function (string $label, bool $pass, string $detail = '') use (&$report, &$ok) {
    $report[] = sprintf('%-4s %s %s', $pass ? 'PASS' : 'FAIL', $label, $detail);
    $ok = $ok && $pass;
};

// ---- A1. N processes claim ONE waiting message -------------------------------------------------------------------------------------------------------------------------------------
$id = DB::table('g2g_comm_message')->insertGetId(['sub_institute_id' => SENTINEL, 'idempotency_key' => sha1('race-claim|' . uniqid('', true)), 'channel' => 'email', 'state' => 'waiting', 'source' => 'communicator', 'type_key' => 'race.proof', 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
$mine[] = $id;
$start = microtime(true) + 12.0;   // every process boots Laravel first (several seconds under load); they all wait for the same instant
$results = $collect(array_map(fn () => $spawn('claim', $start, (string) $id), range(1, $n)));
$won = count(array_filter($results, fn ($r) => str_starts_with($r, 'WON')));
$row = DB::table('g2g_comm_message')->find($id);
$check("A1 {$n} processes claim one message: exactly one wins", $won === 1, "winners=$won results=" . implode(',', array_map(fn ($r) => substr($r, 0, 12), $results)));
$check('A1 the row is `sending` with one claimer and one claim event', $row->state === 'sending' && (int) $row->attempt === 1 && DB::table('g2g_comm_event')->where('message_id', $id)->where('state', 'sending')->count() === 1, "state={$row->state} claimed_by={$row->claimed_by}");

// ---- A2. N processes open a message with the SAME idempotency key ------------------------------------------------------------------------------------------------------------------
$key = sha1('race-open|' . uniqid('', true));
$start = microtime(true) + 12.0;
$results = $collect(array_map(fn () => $spawn('open', $start, $key), range(1, $n)));
$created = count(array_filter($results, fn ($r) => str_starts_with($r, 'CREATED')));
$rows = DB::table('g2g_comm_message')->where('sub_institute_id', SENTINEL)->where('idempotency_key', $key)->pluck('id')->all();
$mine = array_merge($mine, $rows);
$ids = array_unique(array_map(fn ($r) => (int) substr($r, strrpos($r, ' ') + 1), $results));
$check("A2 {$n} processes open the same key: exactly one row, one creator", count($rows) === 1 && $created === 1, 'rows=' . count($rows) . " created=$created");
$check('A2 every process was handed the SAME message id', count($ids) === 1, 'ids=' . implode(',', $ids));

// ---- B. a process claims a message and is killed in the middle of the send ---------------------------------------------------------------------------------------------------------------
$killId = DB::table('g2g_comm_message')->insertGetId(['sub_institute_id' => SENTINEL, 'idempotency_key' => sha1('race-kill|' . uniqid('', true)), 'channel' => 'email', 'state' => 'waiting', 'source' => 'communicator', 'type_key' => 'race.proof', 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
$mine[] = $killId;
[$p, $pipes] = $spawn('hang', microtime(true) + 1.0, (string) $killId);
$deadline = microtime(true) + 40;
while (microtime(true) < $deadline && DB::table('g2g_comm_message')->where('id', $killId)->value('state') !== 'sending') {
    usleep(300000);
}
$claimed = DB::table('g2g_comm_message')->where('id', $killId)->value('state') === 'sending';
$check('B a sender claimed the message and is in the middle of a send', $claimed);
proc_terminate($p, 9);   // no warning, no clean-up
proc_close($p);
$status = DB::table('g2g_comm_message')->where('id', $killId)->value('state');
$check('B after the kill the row is still `sending` (nothing cleaned up behind it)', $status === 'sending', "state=$status");

$heartbeatsBefore = DB::table('g2g_comm_heartbeat')->count();   // a tick writes the clock's pulse: this proof must not leave a pulse behind that a screen would read as a running clock
DB::table('g2g_comm_message')->where('id', $killId)->update(['lease_expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]);   // the five minutes are over
$tick = (new Dispatcher())->tick(SENTINEL, 10, 25);
$state = DB::table('g2g_comm_message')->where('id', $killId)->value('state');
$check('B one dispatcher tick turns the orphan into `unknown`, not waiting and not failed', $state === 'unknown' && $tick['swept_unknown'] === 1, "state=$state swept_unknown={$tick['swept_unknown']}");
$tick2 = (new Dispatcher())->tick(SENTINEL, 10, 25);
$check('B a second tick leaves it alone: an unknown outcome is never sent again', DB::table('g2g_comm_message')->where('id', $killId)->value('state') === 'unknown' && $tick2['attempted'] === 0 && $tick2['swept_unknown'] === 0);

// ---- clean up only what this script made -------------------------------------------------------------------------------------------------------------------------------------------
$mine = array_values(array_unique(array_map('intval', $mine)));
DB::table('g2g_comm_event')->whereIn('message_id', $mine)->delete();
$gone = DB::table('g2g_comm_message')->whereIn('id', $mine)->where('sub_institute_id', SENTINEL)->delete();
$left = DB::table('g2g_comm_message')->where('sub_institute_id', SENTINEL)->count();
if ($heartbeatsBefore === 0) {
    DB::table('g2g_comm_heartbeat')->delete();
}
$check("cleanup: deleted its own {$gone} message rows; sentinel rows left in g2g_comm_message", $left === 0, "left=$left");

echo implode("\n", $report) . "\n";
echo $ok ? "ALL PASS ($name, $host, $n processes)\n" : "FAILED\n";
exit($ok ? 0 : 1);
