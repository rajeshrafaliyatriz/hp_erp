<?php
/**
 * SCRATCH PROBE of the workflow-engine DDL on one host (DB-RULES.md, "Rehearsal"): the exact CREATE TABLE statements the migration runs (taken from the dry-run
 * output the migration itself printed with --pretend), created under the names zz_probe_g2g_automation*, read back, exercised for the few idioms the engine
 * relies on, and dropped again. It touches no production table, and it drops only the tables this script created itself.
 *
 *   php Docs/platform-services/workflows-schedules/_evidence/db/probe_ddl.php <connection> [output-folder]
 *
 * The idioms: INSERT IGNORE on the UNIQUE keys reports 1 then 0 changed rows; the compare-and-set claim UPDATE reports 1 then 0 (the whole exactly-once story
 * rests on these two numbers being right on the host's MariaDB); a TIMESTAMP NULL DEFAULT NULL column is not rewritten by an unrelated UPDATE; DATETIME(3) keeps
 * milliseconds; a 120-character utf8mb4 key fits the unique index; and, as an observation only, what a too-long value does in the host's sql_mode.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$outDir = $argv[2] ?? __DIR__;
$db = DB::connection($conn);

$dry = file_get_contents(__DIR__ . '/dry-run-dev-20261214.txt');
$dry = preg_replace('/\x1b\[[0-9;]*m/', '', $dry);
preg_match_all('/CREATE TABLE `(g2g_automation[a-z_]*)` \(.*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci/s', $dry, $m, PREG_SET_ORDER);
if (count($m) !== 6) {
    fwrite(STDERR, 'expected 6 CREATE TABLE statements in the dry run, found ' . count($m) . "\n");
    exit(2);
}

$report = [
    'connection' => $conn, 'host' => config("database.connections.$conn.host"), 'version' => $db->selectOne('SELECT VERSION() AS v')->v,
    'sql_mode' => $db->selectOne('SELECT @@sql_mode AS m')->m, 'at_php' => date('c'), 'tables' => [], 'checks' => [], 'verdicts' => [],
];
$created = [];
$probe = fn (string $t) => 'zz_probe_' . $t;
$exists = fn (string $t): bool => (int) $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])->n > 0;

try {
    foreach ($m as $statement) {
        if ($exists($probe($statement[1]))) {
            throw new RuntimeException('a probe table already exists: ' . $probe($statement[1]) . ' (not created by this run, so not dropped: stopping)');
        }
    }
    foreach ($m as $statement) {
        $ddl = str_replace('`' . $statement[1] . '`', '`' . $probe($statement[1]) . '`', $statement[0]);
        $db->statement($ddl);
        $created[] = $probe($statement[1]);
        $create = (array) $db->selectOne('SHOW CREATE TABLE `' . $probe($statement[1]) . '`');
        $report['tables'][$probe($statement[1])] = ['created' => true, 'show_create' => $create['Create Table'] ?? null];
    }

    $run = $probe('g2g_automation_run');
    $step = $probe('g2g_automation_run_step');
    $row = ['sub_institute_id' => 99201, 'automation_id' => 1, 'version_id' => 1, 'trigger_kind' => 'schedule', 'dedupe_key' => 's:20261214100000', 'run_as_user_id' => 1, 'status' => 'queued'];

    $first = $db->table($run)->insertOrIgnore($row);
    $second = $db->table($run)->insertOrIgnore($row);
    $report['checks']['insert_ignore_same_key_first_then_second'] = [$first, $second];
    $report['checks']['insert_ignore_other_tenant_same_key'] = $db->table($run)->insertOrIgnore(['sub_institute_id' => 99202] + $row);
    $id = (int) $db->table($run)->where('sub_institute_id', 99201)->value('id');

    $claim = fn () => $db->table($run)->where('id', $id)->where('status', 'queued')->update(['status' => 'running', 'claimed_by' => 'probe', 'lease_expires_at' => '2026-12-14 10:05:00']);
    $report['checks']['claim_compare_and_set_first_then_second'] = [$claim(), $claim()];

    $db->table($run)->where('id', $id)->update(['reason' => 'unrelated change']);
    $report['checks']['timestamp_null_default_null_not_rewritten_by_an_update'] = $db->table($run)->where('id', $id)->value('updated_at') === null;

    $db->table($run)->where('id', $id)->update(['started_at' => '2026-12-14 10:00:00.123']);
    $report['checks']['datetime3_keeps_milliseconds'] = $db->table($run)->where('id', $id)->value('started_at');

    $long = str_repeat('é', 120);
    $report['checks']['120_char_utf8mb4_key_fits_the_unique_index'] = $db->table($run)->insertOrIgnore(['dedupe_key' => $long] + $row) === 1
        && mb_strlen((string) $db->table($run)->where('dedupe_key', $long)->value('dedupe_key')) === 120;

    $stepRow = ['sub_institute_id' => 99201, 'run_id' => $id, 'step_key' => 's1', 'step_type' => 'notify', 'idempotency_key' => 'k'];
    $report['checks']['step_unique_run_step_first_then_second'] = [$db->table($step)->insertOrIgnore($stepRow), $db->table($step)->insertOrIgnore($stepRow)];

    $heartbeat = $probe('g2g_automation_heartbeat');
    $beat = ['host' => 'probe-host', 'last_tick_at' => '2026-12-14 10:00:00.000'];
    $report['checks']['heartbeat_unique_host_first_then_second'] = [$db->table($heartbeat)->insertOrIgnore($beat), $db->table($heartbeat)->insertOrIgnore($beat)];

    // Observation only (not a pass or a fail): what this host does with a value longer than the column. A strict server refuses it, a lax one cuts it.
    try {
        $db->table($run)->insertOrIgnore(['dedupe_key' => str_repeat('x', 130)] + $row);
        $report['checks']['observation_130_chars_into_varchar_120'] = 'stored, cut to ' . strlen((string) $db->table($run)->where('dedupe_key', 'like', 'xxxxxxxx%')->value('dedupe_key')) . ' characters';
    } catch (Throwable $e) {
        $report['checks']['observation_130_chars_into_varchar_120'] = 'refused: ' . substr($e->getMessage(), 0, 90);
    }

    $expect = [
        'insert_ignore_same_key_first_then_second' => [1, 0],
        'insert_ignore_other_tenant_same_key' => 1,
        'claim_compare_and_set_first_then_second' => [1, 0],
        'timestamp_null_default_null_not_rewritten_by_an_update' => true,
        'datetime3_keeps_milliseconds' => '2026-12-14 10:00:00.123',
        '120_char_utf8mb4_key_fits_the_unique_index' => true,
        'step_unique_run_step_first_then_second' => [1, 0],
        'heartbeat_unique_host_first_then_second' => [1, 0],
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
        if (str_starts_with($table, 'zz_probe_g2g_automation')) {
            $db->statement('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }
    $left = array_map(fn ($r) => array_values((array) $r)[0], $db->select("SHOW TABLES LIKE 'zz\\_probe\\_g2g\\_automation%'"));
    $report['probe_tables_left_after_drop'] = $left;
}

file_put_contents($outDir . "/probe-$conn-" . date('Ymd') . '.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
echo json_encode([
    'all_pass' => $report['all_pass'], 'verdicts' => $report['verdicts'], 'observation' => $report['checks']['observation_130_chars_into_varchar_120'] ?? null,
    'error' => $report['error'] ?? null, 'probe_tables_left_after_drop' => $report['probe_tables_left_after_drop'],
], JSON_PRETTY_PRINT), "\n";
exit($report['all_pass'] ? 0 : 1);
