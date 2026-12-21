<?php
/**
 * PROOFS THAT THE ATTRIBUTION OF THE ORACLE WORKS AND CAN SAY NO (21 Dec 2026, track O).
 *
 *   php au_module_proofs.php                       (needs the seeded sentinel organisation 99701; session file not needed)
 *   php au_module_proofs.php --child <marker>      (internal: the second process)
 *
 * Question: the shared dev database is written by other sessions all the time. Does the oracle attribute to the action only the transactions of THIS PHP process, and only through
 * the connections it registered? Five writes, each one a harmless UPDATE of the sentinel organisation row (school_setup id 99701, SchoolName), each followed by its own mark/since:
 *
 *   P1  a SECOND Laravel connection in this process, tagged     -> must be attributed (server id tag AND the GTID recorder)
 *   P2  a SECOND Laravel connection in this process, UNtagged   -> must be attributed by the GTID recorder alone (the second, independent mark)
 *   P3  a RAW PDO connection opened by hand (not through Laravel) -> NOT attributed: invisible to both marks. The engine did log it (seen by a watched marker in the SQL text).
 *   P4  a CHILD PROCESS (another PHP, its own connection, like another session) -> NOT attributed. The engine logged it too.
 *   P5  the default connection                                   -> attributed (control)
 * And every slice shows how many groups of OTHER sessions it contained, none of them attributed.
 *
 * P3 is a LIMIT, stated plainly: application code that opens its own PDO outside Laravel's database manager would be invisible to the oracle.
 */

require __DIR__ . '/au_module_common.php';
require __DIR__ . '/au_binlog.php';

use Illuminate\Support\Facades\DB;

const AU_PROOF_ORG = 99701; // the only organisation row these proofs write

if (($argv[1] ?? '') === '--child') {
    au_boot();
    $marker = (string) ($argv[2] ?? '');
    if ($marker === '' || !str_starts_with($marker, 'AU MODULE ORG A proof')) {
        fwrite(STDERR, "child: refusing an unexpected marker\n");
        exit(2);
    }
    $n = DB::table('school_setup')->where('id', AU_PROOF_ORG)->update(['SchoolName' => $marker]);
    $row = DB::selectOne('SELECT CONNECTION_ID() c, @@server_id s');
    echo json_encode(['rows' => $n, 'connection_id' => (int) $row->c, 'server_id' => (int) $row->s]), "\n";
    exit(0);
}

au_boot();
$outFile = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--out=')) {
        $outFile = substr($a, 6);
    }
}
if (!DB::table('school_setup')->where('id', AU_PROOF_ORG)->exists()) {
    fwrite(STDERR, "the sentinel organisation " . AU_PROOF_ORG . " does not exist: run au_module_seed.php first\n");
    exit(3);
}
$original = (string) DB::table('school_setup')->where('id', AU_PROOF_ORG)->value('SchoolName');

$attach = AuBinlog::attach();
$base = config('database.connections.mysql'); // already carries the server_id tag (attach() put it into the options)
config(['database.connections.au_second' => $base]);
$untagged = $base;
unset($untagged['options'][PDO::MYSQL_ATTR_INIT_COMMAND]);
config(['database.connections.au_second_untagged' => $untagged]);

$steps = [];
$run = static function (string $id, string $what, bool $expectAttributed, array $expectBy, \Closure $write) use (&$steps) {
    $marker = 'AU MODULE ORG A proof ' . $id . ' ' . bin2hex(random_bytes(3));
    $mark = AuBinlog::mark();
    $info = $write($marker);
    $slice = AuBinlog::since($mark, ['watch_sql' => [$marker]]);
    $touching = array_values(array_filter($slice['transactions'], static fn ($t) => isset($t['tables']['hp_erp.school_setup'])));
    $watched = $slice['foreign']['watched'];
    $attributed = (bool) $touching;
    $by = $touching ? array_values(array_unique(array_merge(...array_map(static fn ($t) => $t['attributed_by'], $touching)))) : [];
    sort($by);
    $expected = $expectBy;
    sort($expected);
    $pass = $attributed === $expectAttributed && $by === $expected && ($expectAttributed || $watched);
    $steps[] = [
        'id' => $id, 'what' => $what, 'connection' => $info, 'expected' => ['attributed' => $expectAttributed, 'by' => $expectBy],
        'attributed_groups_writing_school_setup' => array_map(static fn ($t) => ['gtid' => $t['gtid'], 'server_id' => $t['server_id'], 'attributed_by' => $t['attributed_by']], $touching),
        'logged_by_the_engine_but_NOT_attributed (found by the marker in the SQL text)' => $watched,
        'groups_of_other_sessions_in_slice' => $slice['foreign']['groups'], 'other_sessions_server_ids' => $slice['foreign']['server_ids'],
        'attributed_groups_total' => count($slice['transactions']), 'warnings' => $slice['warnings'], 'pass' => $pass,
    ];
    au_ledger_append('proofs:' . $id, au_changes_of($slice), ['tenant' => AU_PROOF_ORG]);
};

$connId = static fn ($connection) => (int) $connection->selectOne('SELECT CONNECTION_ID() c')->c;

$run('P1', 'second Laravel connection in this process, tagged', true, ['gtid', 'server_id'], static function (string $marker) use ($connId) {
    $c = DB::connection('au_second');
    $c->table('school_setup')->where('id', AU_PROOF_ORG)->update(['SchoolName' => $marker]);

    return ['kind' => 'laravel connection au_second', 'connection_id' => $connId($c), 'session_server_id' => (int) $c->selectOne('SELECT @@server_id s')->s];
});
$run('P2', 'second Laravel connection in this process, NOT tagged', true, ['gtid'], static function (string $marker) use ($connId) {
    $c = DB::connection('au_second_untagged');
    $c->table('school_setup')->where('id', AU_PROOF_ORG)->update(['SchoolName' => $marker]);

    return ['kind' => 'laravel connection au_second_untagged', 'connection_id' => $connId($c), 'session_server_id' => (int) $c->selectOne('SELECT @@server_id s')->s];
});
$run('P3', 'raw PDO opened by hand, outside Laravel', false, [], static function (string $marker) {
    $cfg = config('database.connections.mysql');
    $pdo = new PDO("mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['database']};charset=utf8mb4", $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $stmt = $pdo->prepare('UPDATE school_setup SET SchoolName = ? WHERE id = ' . AU_PROOF_ORG);
    $stmt->execute([$marker]);

    return ['kind' => 'raw PDO', 'connection_id' => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(), 'session_server_id' => (int) $pdo->query('SELECT @@server_id')->fetchColumn()];
});
$run('P4', 'child process (another PHP, its own connection: like another session)', false, [], static function (string $marker) {
    $php = PHP_BINARY;
    $process = proc_open([$php, __FILE__, '--child', $marker], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, au_root());
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0) {
        throw new RuntimeException('child failed: ' . substr($err, 0, 300));
    }
    $info = json_decode(trim($out), true) ?? [];

    return ['kind' => 'child process'] + $info;
});
$run('P5', 'the default connection (control)', true, ['gtid', 'server_id'], static function (string $marker) {
    DB::table('school_setup')->where('id', AU_PROOF_ORG)->update(['SchoolName' => $marker]);

    return ['kind' => 'default connection', 'connection_id' => (int) DB::selectOne('SELECT CONNECTION_ID() c')->c, 'session_server_id' => (int) DB::selectOne('SELECT @@server_id s')->s];
});

// restore the name (the row is deleted by the cleanup anyway)
DB::table('school_setup')->where('id', AU_PROOF_ORG)->update(['SchoolName' => $original]);

$all = array_sum(array_map(static fn ($s) => $s['pass'] ? 1 : 0, $steps));
echo "\nATTRIBUTION PROOFS  (tag {$attach['tag']}; each step = one UPDATE of school_setup id " . AU_PROOF_ORG . ")\n";
foreach ($steps as $s) {
    $watchedKey = 'logged_by_the_engine_but_NOT_attributed (found by the marker in the SQL text)';
    echo sprintf("  %s %-4s %-72s conn=%s server_id=%s | attributed=%s by=[%s] | engine-logged-but-excluded=%d | other sessions' groups in slice=%d\n",
        $s['pass'] ? 'PASS' : 'FAIL', $s['id'], $s['what'], $s['connection']['connection_id'] ?? '?', $s['connection']['session_server_id'] ?? ($s['connection']['server_id'] ?? '?'),
        $s['attributed_groups_writing_school_setup'] ? 'yes' : 'NO', implode(',', array_unique(array_merge(...array_map(static fn ($g) => $g['attributed_by'], $s['attributed_groups_writing_school_setup']) ?: [[]]))),
        count($s[$watchedKey]), $s['groups_of_other_sessions_in_slice']);
}
echo "\n{$all}/" . count($steps) . " proofs passed\n";
$payload = ['at' => date('c'), 'server' => $attach, 'passed' => $all, 'of' => count($steps), 'steps' => $steps];
au_write_json($outFile ?? (__DIR__ . '/results-proofs-' . date('Ymd-His') . '.json'), $payload);
exit($all === count($steps) ? 0 : 1);
