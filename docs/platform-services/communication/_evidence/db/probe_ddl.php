<?php
/**
 * SCRATCH PROBE of the Communication DDL on one host (DB-RULES.md, "Rehearsal"; written 15 Dec 2026): the exact CREATE TABLE statements of the two migration files (read out of the files
 * themselves), created under the names zz_probe_g2g_comm_*, read back, exercised for the idioms Communication relies on, and dropped again. It touches no production table and it drops
 * ONLY the tables this script created itself.
 *
 *   php Docs/platform-services/communication/_evidence/db/probe_ddl.php <connection> [output-folder]
 *
 * The idioms (each is a thing the code depends on being true on the host's MariaDB, especially 10.1):
 *  - a duplicate (organisation, idempotency key) is REFUSED with error 1062 (the code catches that error; it never uses INSERT IGNORE), and the same key for another organisation is accepted;
 *  - a duplicate (message, event key) is refused with 1062;
 *  - the compare-and-set claim `UPDATE ... WHERE state = 'waiting'` reports 1 changed row, then 0 (the whole exactly-once story rests on these two numbers);
 *  - a TIMESTAMP NULL DEFAULT NULL column is not rewritten by an unrelated UPDATE (no implicit ON UPDATE on this host);
 *  - DATETIME(3) keeps milliseconds; a 191-character utf8mb4 event key fits its unique index; a Gujarati text round-trips through LONGTEXT unchanged;
 *  - the heartbeat's UNIQUE host refuses a second row; and, as an observation only, what a value longer than its column does under the host's sql_mode.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$outDir = $argv[2] ?? __DIR__;
$db = DB::connection($conn);

// the DDL, straight from the two migration files (the heredocs between <<<'SQL' and SQL)
$source = '';
foreach (['2027_01_14_100000_create_g2g_comm_ledger_tables', '2027_01_14_100100_create_g2g_comm_config_tables'] as $file) {
    $source .= file_get_contents(__DIR__ . '/../../../../../database/migrations/' . $file . '.php');
}
preg_match_all('/CREATE TABLE `(g2g_comm_[a-z_]+)` \(.*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci/s', $source, $m, PREG_SET_ORDER);
if (count($m) !== 6) {
    fwrite(STDERR, 'expected 6 CREATE TABLE statements in the two migrations, found ' . count($m) . "\n");
    exit(2);
}

$report = [
    'connection' => $conn, 'host' => config("database.connections.$conn.host"), 'version' => $db->selectOne('SELECT VERSION() AS v')->v,
    'sql_mode' => $db->selectOne('SELECT @@sql_mode AS m')->m, 'at_php' => date('c'), 'tables' => [], 'checks' => [], 'verdicts' => [],
];
$created = [];
$probe = fn (string $t) => 'zz_probe_' . $t;
$exists = fn (string $t): bool => (int) $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])->n > 0;
$errno = function (callable $f): ?int {
    try {
        $f();

        return null;
    } catch (Throwable $e) {
        return (int) ($e->errorInfo[1] ?? $e->getCode());
    }
};

try {
    foreach ($m as $statement) {
        if ($exists($probe($statement[1]))) {
            throw new RuntimeException('a probe table already exists: ' . $probe($statement[1]) . ' (not created by this run, so not dropped: stopping)');
        }
    }
    foreach ($m as $statement) {
        $ddl = str_replace('`' . $statement[1] . '`', '`' . $probe($statement[1]) . '`', $statement[0]);
        // the index NAMES are global per table only, so they need no change
        $db->statement($ddl);
        $created[] = $probe($statement[1]);
        $create = (array) $db->selectOne('SHOW CREATE TABLE `' . $probe($statement[1]) . '`');
        $report['tables'][$probe($statement[1])] = ['created' => true, 'show_create' => $create['Create Table'] ?? null];
    }

    $msg = $probe('g2g_comm_message');
    $evt = $probe('g2g_comm_event');
    $hb = $probe('g2g_comm_heartbeat');
    $row = ['sub_institute_id' => 99301, 'idempotency_key' => sha1('probe-1'), 'channel' => 'email', 'state' => 'waiting', 'source' => 'communicator', 'type_key' => 'probe'];

    $report['checks']['first_insert'] = $errno(fn () => $db->table($msg)->insert($row));
    $report['checks']['same_org_same_key_error_code'] = $errno(fn () => $db->table($msg)->insert($row));
    $report['checks']['other_org_same_key_error_code'] = $errno(fn () => $db->table($msg)->insert(['sub_institute_id' => 99302] + $row));
    $id = (int) $db->table($msg)->where('sub_institute_id', 99301)->value('id');

    $claim = fn () => $db->table($msg)->where('id', $id)->where('state', 'waiting')->update(['state' => 'sending', 'claimed_by' => 'probe', 'lease_expires_at' => '2026-12-15 10:05:00']);
    $report['checks']['claim_compare_and_set_first_then_second'] = [$claim(), $claim()];

    $db->table($msg)->where('id', $id)->update(['reason' => 'unrelated change']);
    $report['checks']['timestamp_null_default_null_not_rewritten_by_an_update'] = $db->table($msg)->where('id', $id)->value('updated_at') === null;

    $db->table($evt)->insert(['sub_institute_id' => 99301, 'message_id' => $id, 'event_key' => 'wamid.X:delivered', 'state' => 'delivered', 'source' => 'webhook', 'at' => '2026-12-15 10:00:00.123']);
    $report['checks']['event_duplicate_error_code'] = $errno(fn () => $db->table($evt)->insert(['sub_institute_id' => 99301, 'message_id' => $id, 'event_key' => 'wamid.X:delivered', 'state' => 'delivered', 'source' => 'webhook', 'at' => '2026-12-15 10:00:01.000']));
    $report['checks']['datetime3_keeps_milliseconds'] = $db->table($evt)->where('message_id', $id)->value('at');

    $long = str_repeat('é', 191);
    $report['checks']['191_char_utf8mb4_event_key_fits_the_unique_index'] = $errno(fn () => $db->table($evt)->insert(['sub_institute_id' => 99301, 'message_id' => $id, 'event_key' => $long, 'state' => 'read', 'source' => 'webhook', 'at' => '2026-12-15 10:00:02.000'])) === null
        && mb_strlen((string) $db->table($evt)->where('event_key', $long)->value('event_key')) === 191;

    $gujarati = 'નમસ્તે, તમારી રજા મંજૂર થઈ છે.';
    $db->table($msg)->where('id', $id)->update(['body' => $gujarati, 'subject' => 'રજા']);
    $report['checks']['gujarati_longtext_round_trip'] = $db->table($msg)->where('id', $id)->value('body') === $gujarati && $db->table($msg)->where('id', $id)->value('subject') === 'રજા';

    $report['checks']['provider_id_prefix_index_lookup'] = (function () use ($db, $msg, $id) {
        $db->table($msg)->where('id', $id)->update(['provider_message_id' => str_repeat('w', 100) . '.id1']);

        return (int) $db->table($msg)->where('provider_message_id', str_repeat('w', 100) . '.id1')->count();
    })();

    $beat = ['host' => 'probe-host', 'last_tick_at' => '2026-12-15 10:00:00.000'];
    $report['checks']['heartbeat_first_insert'] = $errno(fn () => $db->table($hb)->insert($beat));
    $report['checks']['heartbeat_second_insert_error_code'] = $errno(fn () => $db->table($hb)->insert($beat));

    // Observation only (not a pass or a fail): what this host does with a value longer than the column. A strict server refuses it, a lax one cuts it.
    $obs = $errno(fn () => $db->table($msg)->where('id', $id)->update(['state' => str_repeat('x', 30)]));
    $report['checks']['observation_30_chars_into_varchar_12'] = $obs === null ? 'stored (cut to ' . strlen((string) $db->table($msg)->where('id', $id)->value('state')) . ' characters)' : 'refused, error ' . $obs;

    $expect = [
        'first_insert' => null,
        'same_org_same_key_error_code' => 1062,
        'other_org_same_key_error_code' => null,
        'claim_compare_and_set_first_then_second' => [1, 0],
        'timestamp_null_default_null_not_rewritten_by_an_update' => true,
        'event_duplicate_error_code' => 1062,
        'datetime3_keeps_milliseconds' => '2026-12-15 10:00:00.123',
        '191_char_utf8mb4_event_key_fits_the_unique_index' => true,
        'gujarati_longtext_round_trip' => true,
        'provider_id_prefix_index_lookup' => 1,
        'heartbeat_first_insert' => null,
        'heartbeat_second_insert_error_code' => 1062,
    ];
    $report['expected'] = $expect;
    $report['all_pass'] = true;
    foreach ($expect as $name => $want) {
        $report['verdicts'][$name] = $report['checks'][$name] === $want ? 'pass' : 'FAIL';
        $report['all_pass'] = $report['all_pass'] && $report['checks'][$name] === $want;
    }
} catch (Throwable $e) {
    $report['error'] = substr($e->getMessage(), 0, 300);
    $report['all_pass'] = false;
} finally {
    foreach (array_reverse($created) as $table) {
        if (str_starts_with($table, 'zz_probe_g2g_comm_')) {
            $db->statement('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }
    $report['probe_tables_left_after_drop'] = array_map(fn ($r) => array_values((array) $r)[0], $db->select("SHOW TABLES LIKE 'zz\\_probe\\_g2g\\_comm%'"));
}

file_put_contents($outDir . '/probe-' . $conn . '-' . date('Ymd') . '.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
echo json_encode(['all_pass' => $report['all_pass'], 'version' => $report['version'], 'verdicts' => $report['verdicts'], 'observation' => $report['checks']['observation_30_chars_into_varchar_12'] ?? null, 'error' => $report['error'] ?? null, 'probe_tables_left_after_drop' => $report['probe_tables_left_after_drop']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
exit($report['all_pass'] ? 0 : 1);
