<?php
/**
 * SCALE CHECK of the custom-field list filter, 15 Dec 2026: the plan's "100,000 answers, p95 <= 300 ms on the database server" item (plan Part 7, item 6).
 *
 *   php Docs/platform-services/field-settings/_evidence/db/fs_scale_check.php <connection> [--go]
 *
 * WHAT IT DOES. It builds two SCRATCH tables (`zz_probe_fs_scale_*`), fills them with a realistic worst case, runs the EXACT SQL shapes the Employee Directory sends
 * (the `ListFilter` conditions: one EXISTS over the answers table per condition, and the batch read of a page) against them, and reports the server-side time of every run
 * and the plan the optimiser chose. The answers table is a `CREATE TABLE ... LIKE` copy of the real `g2g_custom_field_values`, so its columns, its unique key and its index
 * are the real ones; the people table is a minimal copy of the columns the Directory's query touches (the real `tbluser` has 99 columns, none of which the filter reads).
 *
 *   WORST CASE FILLED IN: organisation 1 has 2,000 people (the Directory caps a list at 2,000) with 40 answers each (the limit per record, decision D8) = 80,000 answers;
 *   organisation 2 has 500 people with 40 answers = 20,000 more, so the answers table holds 100,000 rows and the filter must not read the other organisation's.
 *
 * WHAT IT NEVER DOES. It never writes to a real table: a real table is only the template of a `CREATE TABLE ... LIKE`. Both scratch tables are dropped at the end, also after a
 * failure, and a scratch table that is already there (a previous run did not clean up) stops the run. The connection `live` (db3, MariaDB 10.1.48) needs `--go`.
 *
 * HOW TIME IS MEASURED. Wall time from this script includes the network (db3 is a remote host), so it is not what the budget is about. The server's own time comes from
 * `SET profiling = 1` and `SHOW PROFILES` (available on MariaDB 10.1 and 10.11), which is the time the database spent on the statement. Both are reported; the budget (300 ms at
 * p95) is judged on the server's time.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
if ($conn === 'live' && ! in_array('--go', $argv, true)) {
    fwrite(STDERR, "The connection `live` is db3. Run again with --go once the dev run is green.\n");
    exit(2);
}
DB::setDefaultConnection($conn);
$db = DB::connection($conn);

const USERS = 'zz_probe_fs_scale_user';
const ANSWERS = 'zz_probe_fs_scale_values';
const BUDGET_MS = 300.0;
const RUNS = 25;
const ORG_BIG = 99001;
const ORG_OTHER = 99002;
const BIG_PEOPLE = 2000;
const OTHER_PEOPLE = 500;
const FIELDS = 40;

$report = [
    'connection' => $conn,
    'host' => config("database.connections.$conn.host"),
    'database' => config("database.connections.$conn.database"),
    'version' => $db->selectOne('SELECT VERSION() v')->v,
    'started' => date('c'),
    'budget_ms_p95' => BUDGET_MS,
    'runs_per_query' => RUNS,
];

$exists = fn (string $t): bool => (int) $db->selectOne('SELECT COUNT(*) n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])->n > 0;
$drop = function () use ($db): void {
    foreach ([ANSWERS, USERS] as $t) {
        if (str_starts_with($t, 'zz_probe_fs_scale_')) {
            $db->statement("DROP TABLE IF EXISTS `$t`");
        }
    }
};

foreach ([USERS, ANSWERS] as $t) {
    if ($exists($t)) {
        fwrite(STDERR, "$t already exists: a previous run did not clean up. Look at it, then drop it by hand.\n");
        exit(3);
    }
}

echo "SCALE CHECK on {$conn} ({$report['host']} / {$report['database']}) {$report['version']}\n";

try {
    // ── the scratch tables ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    $db->statement('CREATE TABLE `' . ANSWERS . '` LIKE `g2g_custom_field_values`');
    $db->statement('CREATE TABLE `' . USERS . '` (id BIGINT UNSIGNED NOT NULL PRIMARY KEY, sub_institute_id BIGINT UNSIGNED NOT NULL, deleted_at TIMESTAMP NULL DEFAULT NULL, '
        . 'first_name VARCHAR(100) NULL, last_name VARCHAR(100) NULL, status TINYINT NOT NULL DEFAULT 1, KEY idx_org (sub_institute_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

    mt_srand(20261215);
    $now = date('Y-m-d H:i:s');
    $id = 0;
    $answers = 0;
    $first = ['Asha', 'Ravi', 'Meera', 'Kiran', 'Dev', 'Isha', 'Nikhil', 'Pooja'];
    $kinds = ['a', 'b', 'o', 'ab'];

    foreach ([[ORG_BIG, BIG_PEOPLE], [ORG_OTHER, OTHER_PEOPLE]] as [$org, $people]) {
        $users = [];
        $rows = [];

        for ($i = 1; $i <= $people; $i++) {
            $id++;
            $users[] = ['id' => $id, 'sub_institute_id' => $org, 'first_name' => $first[$id % 8], 'last_name' => 'Person' . $id, 'status' => 1];

            for ($f = 1; $f <= FIELDS; $f++) {
                $value = match (true) {
                    $f === 1 => sprintf('EMP-%04d', $id),                      // a short text, like the owner's "Employee Identification"
                    $f === 2 => $kinds[mt_rand(0, 3)],                         // a pick-one
                    $f === 3 => (string) (mt_rand(0, 600) / 10),               // a number
                    default => 'answer ' . bin2hex(random_bytes(6)),           // the other thirty-seven: free text
                };
                $rows[] = ['sub_institute_id' => $org, 'record_table' => 'tbluser', 'record_id' => $id, 'field_id' => $f, 'value' => $value, 'created_at' => $now, 'updated_at' => $now];
                $answers++;
            }

            if (count($rows) >= 2000) {
                $db->table(ANSWERS)->insert($rows);
                $rows = [];
            }
            if (count($users) >= 500) {
                $db->table(USERS)->insert($users);
                $users = [];
            }
        }

        if ($rows) {
            $db->table(ANSWERS)->insert($rows);
        }
        if ($users) {
            $db->table(USERS)->insert($users);
        }
    }

    $db->statement('ANALYZE TABLE `' . ANSWERS . '`');
    $db->statement('ANALYZE TABLE `' . USERS . '`');

    $report['answers'] = (int) $db->selectOne('SELECT COUNT(*) n FROM `' . ANSWERS . '`')->n;
    $report['people'] = (int) $db->selectOne('SELECT COUNT(*) n FROM `' . USERS . '`')->n;
    echo "  scratch filled: {$report['people']} people, {$report['answers']} answers\n";

    // ── the SQL the Directory sends, over the scratch names ──────────────────────────────────────────────────────────────────────────────────
    $U = USERS;
    $A = ANSWERS;
    $exist = fn (string $predicate): string => "EXISTS (SELECT 1 FROM `$A` cfv WHERE cfv.record_table = 'tbluser' AND cfv.sub_institute_id = " . ORG_BIG . ' AND cfv.field_id = %d AND cfv.record_id = u.id AND ' . $predicate . ')';
    $list = fn (array $conditions): string => "SELECT u.id, u.first_name, u.last_name FROM `$U` u WHERE u.sub_institute_id = " . ORG_BIG . ' AND u.deleted_at IS NULL'
        . ($conditions ? ' AND ' . implode(' AND ', $conditions) : '') . ' ORDER BY u.first_name, u.last_name';
    $like = "cfv.value LIKE '%%EMP-01%%' ESCAPE '!'";
    $inList = "cfv.value IN ('a', 'o')";
    // A number that somebody really has (the first person's), so the number filter finds somebody and the sanity check below is not about nothing.
    $probe = (string) $db->selectOne("SELECT value v FROM `$A` WHERE record_table = 'tbluser' AND sub_institute_id = " . ORG_BIG . ' AND field_id = 3 ORDER BY record_id LIMIT 1')->v;
    $number = "CAST(cfv.value AS DECIMAL(30, 10)) = CAST('{$probe}' AS DECIMAL(30, 10))";
    $pageIds = implode(', ', range(1, 500));
    $fieldIds = implode(', ', range(1, FIELDS));

    $queries = [
        'list, no custom filter (the baseline: today\'s list)' => $list([]),
        'list, 1 condition: text contains' => $list([sprintf($exist($like), 1)]),
        'list, 1 condition: pick one is any of two' => $list([sprintf($exist($inList), 2)]),
        'list, 1 condition: number equals' => $list([sprintf($exist($number), 3)]),
        'list, 3 conditions together' => $list([sprintf($exist($like), 1), sprintf($exist($inList), 2), sprintf($exist($number), 3)]),
        'list, 5 conditions together (the most one request may carry)' => $list([sprintf($exist($like), 1), sprintf($exist($inList), 2), sprintf($exist($number), 3), sprintf($exist("cfv.value LIKE '%%answer%%' ESCAPE '!'"), 4), sprintf($exist("cfv.value LIKE '%%a%%' ESCAPE '!'"), 5)]),
        'count of a filtered list (the total in the reply)' => 'SELECT COUNT(*) c FROM `' . $U . '` u WHERE u.sub_institute_id = ' . ORG_BIG . ' AND u.deleted_at IS NULL AND ' . sprintf($exist($like), 1),
        'the answers of a page of 500 people, the 3 fields the table shows as columns (every page load)' => "SELECT record_id, field_id, value FROM `$A` WHERE record_table = 'tbluser' AND sub_institute_id = " . ORG_BIG . " AND record_id IN ($pageIds) AND field_id IN (1, 2, 3)",
        'the answers of 500 people, all 40 fields (one of four calls of a download of 2,000 people, on demand)' => "SELECT record_id, field_id, value FROM `$A` WHERE record_table = 'tbluser' AND sub_institute_id = " . ORG_BIG . " AND record_id IN ($pageIds) AND field_id IN ($fieldIds)",
    ];
    // The download is asked for by a click, 500 people at a time, so its budget is the person's patience for one click (one second per call), not the budget of a page load.
    $budgets = ['the answers of 500 people, all 40 fields (one of four calls of a download of 2,000 people, on demand)' => 1000.0];

    // A sanity check the numbers can be trusted: the number filter must find exactly the people a plain text comparison finds (the stored text is the canonical number).
    $byText = (int) $db->selectOne("SELECT COUNT(*) n FROM `$A` WHERE record_table = 'tbluser' AND sub_institute_id = " . ORG_BIG . " AND field_id = 3 AND value = '{$probe}'")->n;
    $byCast = (int) $db->selectOne("SELECT COUNT(*) n FROM `$A` cfv WHERE cfv.record_table = 'tbluser' AND cfv.sub_institute_id = " . ORG_BIG . " AND cfv.field_id = 3 AND CAST(cfv.value AS DECIMAL(30, 10)) = CAST('{$probe}' AS DECIMAL(30, 10))")->n;
    $report['sanity_number_filter'] = ['number' => $probe, 'people_by_text' => $byText, 'people_by_cast' => $byCast, 'agree' => $byText === $byCast && $byText > 0];
    echo "  sanity: the number {$probe} is held by {$byText} people by text and {$byCast} by cast (" . ($byText === $byCast && $byText > 0 ? 'agree' : 'DISAGREE OR NOBODY HOLDS IT') . ")\n";

    $db->statement('SET profiling = 1');
    $db->statement('SET profiling_history_size = 100');
    $report['queries'] = [];
    $worst = 0.0;

    foreach ($queries as $label => $sql) {
        $explain = array_map(fn ($r) => (array) $r, $db->select('EXPLAIN ' . $sql));
        $server = [];
        $wall = [];
        $rowsBack = 0;

        for ($run = 0; $run < RUNS; $run++) {
            $t0 = microtime(true);
            $rowsBack = count($db->select($sql));
            $wall[] = (microtime(true) - $t0) * 1000;
            $last = $db->select('SHOW PROFILES');
            $server[] = (float) end($last)->Duration * 1000;
        }

        sort($server);
        sort($wall);
        $p = fn (array $v, float $q): float => round($v[(int) min(count($v) - 1, ceil($q * count($v)) - 1)], 2);
        $entry = [
            'rows_returned' => $rowsBack,
            'server_ms' => ['p50' => $p($server, 0.5), 'p95' => $p($server, 0.95), 'max' => round(max($server), 2)],
            'wall_ms' => ['p50' => $p($wall, 0.5), 'p95' => $p($wall, 0.95), 'max' => round(max($wall), 2)],
            'plan' => array_map(fn ($r) => ['table' => $r['table'] ?? null, 'type' => $r['type'] ?? null, 'key' => $r['key'] ?? null, 'rows' => $r['rows'] ?? null, 'extra' => $r['Extra'] ?? null, 'select_type' => $r['select_type'] ?? null], $explain),
            'budget_ms' => $budget = $budgets[$label] ?? BUDGET_MS,
            'within_budget' => $entry_ok = $p($server, 0.95) <= $budget,
        ];
        $worst = max($worst, $entry['server_ms']['p95'] - ($budget - BUDGET_MS));
        $report['queries'][$label] = $entry;
        printf("  %-4s server p50 %7.2f  p95 %7.2f  max %7.2f ms | wall p50 %7.2f p95 %7.2f | %5d rows | %s\n", $entry_ok ? 'ok' : 'SLOW', $entry['server_ms']['p50'], $entry['server_ms']['p95'], $entry['server_ms']['max'], $entry['wall_ms']['p50'], $entry['wall_ms']['p95'], $rowsBack, $label);
        foreach ($entry['plan'] as $step) {
            printf("         plan: %-14s %-8s key=%-26s rows=%-7s %s\n", $step['select_type'], (string) $step['type'], (string) $step['key'], (string) $step['rows'], (string) $step['extra']);
        }
    }

    $report['worst_server_p95_ms'] = $worst;
    $report['verdict'] = $worst <= BUDGET_MS ? 'every query is within its budget' : 'AT LEAST ONE QUERY IS OVER ITS BUDGET';
    echo "  verdict: {$report['verdict']} (the interactive budget is " . BUDGET_MS . " ms at p95 on the server; the on-demand download call has 1000 ms)\n";
} catch (Throwable $e) {
    $report['failed'] = get_class($e) . ': ' . substr($e->getMessage(), 0, 400);
    fwrite(STDERR, '  FAILED: ' . $report['failed'] . "\n");
} finally {
    $drop();
    $report['scratch_tables_left'] = array_values(array_filter([USERS, ANSWERS], $exists));
    $report['finished'] = date('c');
    echo '  scratch tables left behind: ' . ($report['scratch_tables_left'] === [] ? 'none' : implode(', ', $report['scratch_tables_left'])) . "\n";
    $out = __DIR__ . "/fs_scale_check-{$conn}-" . date('Ymd') . '.json';
    file_put_contents($out, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    echo "  written: $out\n";
}
