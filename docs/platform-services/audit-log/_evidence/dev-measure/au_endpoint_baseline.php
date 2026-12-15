<?php
// SELECT/SHOW only
/**
 * Audit Log, track P1-A, task 3: the baseline of today's audit endpoint, measured on the dev database.
 *
 *   php Docs/platform-services/audit-log/_evidence/dev-measure/au_endpoint_baseline.php [YYYYMMDD]
 *
 * The three queries are the ones OrganizationSettingsController::audit sends (app/Http/Controllers/Api/Organization/
 * OrganizationSettingsController.php, the audit() method): the page of 50, the COUNT before the page is taken, and the
 * DISTINCT type list. They are built with the same query-builder calls as the controller (so the SQL text is the controller's
 * own) and sent through au_q() (SELECT / SHOW / EXPLAIN only) for the tenant that has the most g2g_audit_log rows.
 *
 * Timing: every query is run 20 times with microtime(true) around the call, in 20 rounds that interleave all queries so that a
 * slow minute of the network hits all of them alike. The connection is opened before the first timed call. `SELECT 1` is timed
 * the same way: it is the floor every query pays (a round trip to the database host; the brief expected a remote database, so
 * network time was expected to dominate, and the numbers show how much of each query it is). Percentile = nearest rank.
 *
 * Four extra variants (a type filter, its count, a date window, page 2) are measured the same way and marked EXTRA: they are
 * the paths the screen's filters take. Re-runnable.
 */

require_once __DIR__ . '/au_common.php';

au_boot();

use Illuminate\Support\Facades\DB;

$stamp = au_stamp();
$t0 = microtime(true);
$ROUNDS = 20;

$env = au_q('SELECT VERSION() AS v, @@sql_mode AS m')[0];
au_conn()->getPdo(); // open the connection before anything is timed
$dbName = (string) au_conn()->getDatabaseName(); // only used to keep the schema name out of the saved EXPLAIN text

/* ---------------------------------------------------------------- the tenant and its data */
$top = au_q('SELECT sub_institute_id AS t, COUNT(*) AS n FROM g2g_audit_log GROUP BY sub_institute_id ORDER BY n DESC, sub_institute_id LIMIT 3');
$tenantId = (int) $top[0]->t;
$tenantRows = (int) $top[0]->n;
$totalRows = (int) au_q('SELECT COUNT(*) AS n FROM g2g_audit_log')[0]->n;
$typeTop = au_q('SELECT type, COUNT(*) AS n FROM g2g_audit_log WHERE sub_institute_id = ? GROUP BY type ORDER BY n DESC, type LIMIT 1', [$tenantId])[0];
$range = au_q('SELECT MIN(occurred_at) AS a, MAX(occurred_at) AS b FROM g2g_audit_log WHERE sub_institute_id = ?', [$tenantId])[0];
$to = substr((string) $range->b, 0, 10);
$from = date('Y-m-d', strtotime($to . ' -30 days'));

/* ---------------------------------------------------------------- the controller's builders, verbatim */
$conn = DB::connection('mysql');
$base = fn () => $conn->table('g2g_audit_log as a')
    ->leftJoin('tbluser as u', 'u.id', '=', 'a.actor_id')
    ->where('a.sub_institute_id', $tenantId);

$listCols = [
    'a.id', 'a.type', 'a.entity_type', 'a.entity_id',
    'a.actor_id', 'a.detail', 'a.occurred_at',
    DB::raw("TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) as actor_name"),
];

// 1. the page of 50: no filter, no cursor (the default page load)
$q1 = $base()->orderByDesc('a.occurred_at')->orderByDesc('a.id')->limit(50)->select($listCols);
// 2. the COUNT, taken before the page: (clone $query)->count() sends an aggregate over the same joined query
$q2 = $base()->selectRaw('count(*) as aggregate');
// 3. the DISTINCT type list for the filter drop-down
$q3 = $conn->table('g2g_audit_log')->where('sub_institute_id', $tenantId)->distinct()->orderBy('type')->select('type');

// extras: the filter paths the screen can take
$firstPage = au_q($q1->toSql(), $q1->getBindings());
$cursor = $firstPage ? (int) end($firstPage)->id : 0;
$qx1 = $base()->where('a.type', $typeTop->type)->orderByDesc('a.occurred_at')->orderByDesc('a.id')->limit(50)->select($listCols);
$qx2 = $base()->where('a.type', $typeTop->type)->selectRaw('count(*) as aggregate');
$qx3 = $base()->where('a.occurred_at', '>=', $from)->where('a.occurred_at', '<=', $to . ' 23:59:59')->orderByDesc('a.occurred_at')->orderByDesc('a.id')->limit(50)->select($listCols);
$qx4 = $base()->orderByDesc('a.occurred_at')->orderByDesc('a.id')->where('a.id', '<', $cursor)->limit(50)->select($listCols);

$queries = [
    'select1' => ['label' => 'SELECT 1 (the network floor)', 'sql' => 'SELECT 1 AS one', 'bindings' => [], 'extra' => false],
    'list' => ['label' => 'Q1 the page of 50 (default load: no filter, no cursor)', 'sql' => $q1->toSql(), 'bindings' => $q1->getBindings(), 'extra' => false],
    'count' => ['label' => 'Q2 the COUNT before the page', 'sql' => $q2->toSql(), 'bindings' => $q2->getBindings(), 'extra' => false],
    'types' => ['label' => 'Q3 the DISTINCT type list', 'sql' => $q3->toSql(), 'bindings' => $q3->getBindings(), 'extra' => false],
    'x_type_list' => ['label' => 'EXTRA the page of 50 with the event_type filter (the tenant\'s most common type)', 'sql' => $qx1->toSql(), 'bindings' => $qx1->getBindings(), 'extra' => true],
    'x_type_count' => ['label' => 'EXTRA the COUNT with the event_type filter', 'sql' => $qx2->toSql(), 'bindings' => $qx2->getBindings(), 'extra' => true],
    'x_range_list' => ['label' => 'EXTRA the page of 50 with a from/to window (the last 30 days of this tenant\'s data)', 'sql' => $qx3->toSql(), 'bindings' => $qx3->getBindings(), 'extra' => true],
    'x_page2' => ['label' => 'EXTRA page 2 by cursor (id < last id of page 1)', 'sql' => $qx4->toSql(), 'bindings' => $qx4->getBindings(), 'extra' => true],
];

/* ---------------------------------------------------------------- what each query returns, and its EXPLAIN */
$meta = [];
foreach ($queries as $k => $q) {
    $rows = au_q($q['sql'], $q['bindings']);
    $bytes = 0;
    foreach ($rows as $r) {
        foreach ((array) $r as $v) {
            $bytes += is_string($v) ? strlen($v) : 8;
        }
    }
    $explain = [];
    foreach (au_q('EXPLAIN ' . $q['sql'], $q['bindings']) as $e) {
        $explain[] = array_map(fn ($v) => $v === null ? null : str_replace($dbName, '<db>', (string) $v), (array) $e);
    }
    $meta[$k] = ['rows_returned' => count($rows), 'approx_bytes_returned' => $bytes, 'first_value' => $k === 'count' || $k === 'x_type_count' ? (int) $rows[0]->aggregate : null, 'explain' => $explain];
}

/* ---------------------------------------------------------------- the timed runs */
$samples = array_fill_keys(array_keys($queries), []);
for ($round = 1; $round <= $ROUNDS; $round++) {
    foreach ($queries as $k => $q) {
        $a = microtime(true);
        au_q($q['sql'], $q['bindings']);
        $samples[$k][] = (microtime(true) - $a) * 1000;
    }
}
$floor = au_median($samples['select1']);
$stats = [];
foreach ($samples as $k => $vals) {
    $stats[$k] = [
        'runs' => count($vals),
        'min_ms' => round(min($vals), 2),
        'median_ms' => round(au_median($vals), 2),
        'p95_ms' => round(au_pct($vals, 95), 2),
        'max_ms' => round(max($vals), 2),
        'mean_ms' => round(array_sum($vals) / count($vals), 2),
        'first_run_ms' => round($vals[0], 2),
        'median_minus_floor_ms' => $k === 'select1' ? 0.0 : round(au_median($vals) - $floor, 2),
        'min_minus_floor_min_ms' => $k === 'select1' ? 0.0 : round(min($vals) - min($samples['select1']), 2),
        'all_ms' => array_map(fn ($v) => round($v, 2), $vals),
    ];
}

/* ---------------------------------------------------------------- output */
$data = [
    'meta' => ['generated_at' => au_iso(), 'stamp' => $stamp, 'server_version' => $env->v, 'sql_mode' => $env->m, 'connection' => 'the app\'s default `mysql` connection (dev); the live host is refused by au_conn()', 'rounds' => $ROUNDS, 'percentile_method' => 'nearest rank (p95 of 20 runs = the 19th smallest)', 'seconds' => round(microtime(true) - $t0, 1)],
    'dataset' => ['tenant_with_most_audit_rows' => $tenantId, 'tenant_rows' => $tenantRows, 'all_rows' => $totalRows, 'top_tenants' => array_map(fn ($r) => ['tenant' => (int) $r->t, 'rows' => (int) $r->n], $top), 'tenant_first_row' => $range->a, 'tenant_last_row' => $range->b, 'filter_type_used' => $typeTop->type, 'filter_type_rows' => (int) $typeTop->n, 'window_used' => [$from, $to]],
    'queries' => array_map(fn ($k, $q) => ['key' => $k, 'label' => $q['label'], 'extra' => $q['extra'], 'sql' => $q['sql'], 'bindings' => array_map(fn ($b) => is_string($b) && strlen($b) > 40 ? substr($b, 0, 40) . '...' : $b, $q['bindings'])] + $meta[$k] + ['stats' => $stats[$k]], array_keys($queries), $queries),
];
au_write(au_out("endpoint-baseline-dev-$stamp.json"), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

$f = fn (float $v): string => number_format($v, 1);
$md = [];
$md[] = "# Baseline of today's audit endpoint on dev, {$stamp}\n";
$md[] = 'Track P1-A. Generated by `au_endpoint_baseline.php` at ' . $data['meta']['generated_at'] . ' in ' . $data['meta']['seconds'] . " s. Re-run it and this file and the JSON are rewritten.\n";
$md[] = '**Tags.** `[verified]` = measured by this script against dev in this run. `[read in source: file:line]` = read from a file. `[inferred]` = my reading. Nothing here touches the live database (db3); the connection guard in `au_common.php` aborts if the default connection points there.' . "\n";
$md[] = "## What was measured\n";
$md[] = '- **Engine `[verified]`:** `SELECT VERSION()` = **' . $env->v . '**, `sql_mode` `' . $env->m . '`. The live database (db3) runs MariaDB 10.1.48 `[read in source: docs/capability-intelligence/07-TEST-LOG.md:147]`, an older optimiser, so its plans and times can differ; these timings are dev\'s and say nothing measured about live `[unverified]`.';
$md[] = '- **Source `[read in source]`:** `GET /api/organization/audit`, method `audit()` at `app/Http/Controllers/Api/Organization/OrganizationSettingsController.php:301`: the joined query is built at `:341-346` (`leftJoin(\'tbluser\')`, the tenant `where`, the optional filters), the `(clone $query)->count()` is `:350`, the page is `:352-362` (`orderByDesc(occurred_at)`, `orderByDesc(id)`, `limit(50)`), the DISTINCT type list is `:384-388`. The SQL below is generated by the same builder calls, so it is the controller\'s own text.';
$md[] = '- **Data `[verified]`:** the tenant with the most `g2g_audit_log` rows is **tenant ' . $tenantId . '** with ' . number_format($tenantRows) . ' of ' . number_format($totalRows) . ' rows (next: ' . implode(', ', array_map(fn ($r) => 'tenant ' . $r->t . ' ' . number_format($r->n), array_slice($top, 1))) . '), rows dated ' . $range->a . ' to ' . $range->b . '. Extra variants use the type `' . $typeTop->type . '` (' . number_format($typeTop->n) . ' rows) and the window ' . $from . ' to ' . $to . '.';
$md[] = '- **Method `[verified]`:** the connection is opened first; then ' . $ROUNDS . ' rounds, each running every query once in a fixed order (so slow moments of the network hit all queries alike). Time = `microtime(true)` around the whole call: network round trip + server work + fetching the rows to PHP. Percentile = nearest rank (p95 of 20 runs = the 19th smallest value). "Net" = the query minus `SELECT 1`, once by medians and once by minimums (the minimum is the least jittery), an estimate of the server-side share `[inferred]`.' . "\n";

$md[] = "## Timings (milliseconds, 20 runs each) `[verified]`\n";
$rows = [];
foreach ($data['queries'] as $q) {
    $s = $q['stats'];
    $rows[] = [$q['label'], $q['rows_returned'], number_format($q['approx_bytes_returned']), $f($s['min_ms']), $f($s['median_ms']), $f($s['p95_ms']), $f($s['max_ms']), $f($s['first_run_ms']), $f($s['median_minus_floor_ms']), $f($s['min_minus_floor_min_ms'])];
}
$md[] = au_md_table(['query', 'rows back', 'approx bytes back', 'min', 'median', 'p95', 'max', 'first run', 'net by medians (query - SELECT 1)', 'net by minimums (query - SELECT 1)'], $rows);
$sel = $stats['select1'];
$md[] = '**The floor.** `SELECT 1` takes min ' . $f($sel['min_ms']) . ' / median ' . $f($sel['median_ms']) . ' / p95 ' . $f($sel['p95_ms']) . ' ms: a round trip to the database host is what every query pays before the server does any work `[verified]`. The default page load needs three round trips (Q1 + Q2 + Q3): median ' . $f($stats['list']['median_ms'] + $stats['count']['median_ms'] + $stats['types']['median_ms']) . ' ms in database time against ' . $f(3 * $floor) . ' ms for three bare round trips; the queries\' own work is ' . $f($stats['list']['median_minus_floor_ms'] + $stats['count']['median_minus_floor_ms'] + $stats['types']['median_minus_floor_ms']) . ' ms by medians and ' . $f($stats['list']['min_minus_floor_min_ms'] + $stats['count']['min_minus_floor_min_ms'] + $stats['types']['min_minus_floor_min_ms']) . ' ms by minimums, i.e. a few milliseconds at most `[inferred]`. **Read the "net" columns with care:** `SELECT 1` itself ranges from ' . $f($sel['min_ms']) . ' to ' . $f($sel['max_ms']) . ' ms across the 20 runs (jitter ' . $f($sel['max_ms'] - $sel['min_ms']) . ' ms), so a net under about 2 ms, or a negative one (a query that beat the median `SELECT 1`), is noise: at this table size the server work cannot be told apart from the network, and the page load is three round trips plus small reads `[inferred]`. The endpoint\'s JSON build, the `RightsChangeText` call and PHP time are not in these numbers.' . "\n";

$md[] = "## The SQL, and what EXPLAIN says `[verified]`\n";
foreach ($data['queries'] as $q) {
    $md[] = '### ' . $q['label'] . "\n";
    $md[] = '```sql' . "\n" . $q['sql'] . "\n```\n";
    $md[] = 'Bindings: ' . ($q['bindings'] ? implode(', ', array_map(fn ($b) => '`' . $b . '`', $q['bindings'])) : 'none') . '. Rows returned: ' . $q['rows_returned'] . (isset($q['first_value']) ? ' (the value: ' . number_format($q['first_value']) . ')' : '') . "\n";
    $hdr = ['id', 'select_type', 'table', 'type', 'possible_keys', 'key', 'key_len', 'ref', 'rows', 'Extra'];
    $ex = [];
    foreach ($q['explain'] as $e) {
        $ex[] = array_map(fn ($h) => $e[$h] ?? '', $hdr);
    }
    $md[] = au_md_table($hdr, $ex);
}

$md[] = "## Reading the result `[inferred]`\n";
$describe = function (string $k) use ($meta): string {
    $parts = [];
    foreach ($meta[$k]['explain'] as $e) {
        if (($e['table'] ?? '') === '') {
            continue;
        }
        $parts[] = 'table `' . $e['table'] . '`: access `' . ($e['type'] ?? '?') . '`, key `' . (($e['key'] ?? '') === '' ? 'none' : $e['key']) . '`, estimated rows ' . ($e['rows'] ?? '?') . ', Extra `' . ($e['Extra'] ?? '') . '`';
    }

    return implode('; ', $parts);
};
$md[] = '- **Q1, the page, EXPLAIN `[verified]`:** ' . $describe('list') . '. The index runs in the order the query sorts by, so there is no filesort, and the LIMIT 50 stops the read early: its cost does not grow with the tenant\'s history `[inferred]`.';
$md[] = '- **Q2, the COUNT, EXPLAIN `[verified]`:** ' . $describe('count') . '. With a tenant that holds most of the table the optimiser reads the whole table; with any plan the count visits every row of the tenant on every page load, so it grows with history `[inferred]`.';
$md[] = '- **Q3, the type list, EXPLAIN `[verified]`:** ' . $describe('types') . '. A DISTINCT over every row of the tenant, with a temporary table and a sort, on every page load `[inferred]`.';
$md[] = '- **Type filter, EXTRA, EXPLAIN `[verified]`:** ' . $describe('x_type_list') . '; its COUNT: ' . $describe('x_type_count') . '. No index holds `(sub_institute_id, type, occurred_at)` `[read in source: the g2g_audit_log keys in schema-dev-' . $stamp . '.sql]`, so a filter on a rare type reads the tenant\'s rows newest-first until it has 50 matches `[inferred]`.';
$md[] = '- The default page load sends three statements (Q1, Q2, Q3) and so pays the round trip three times; the filters add no further statements.';
$md[] = '- On dev the table is small (' . number_format($totalRows) . ' rows in all), so these timings are a floor, not a forecast: live is MariaDB 10.1.48 with its own plans, and a tenant with a long history would examine far more rows. This track cannot measure live `[unverified]`.' . "\n";

au_write(au_out("endpoint-baseline-dev-$stamp.md"), implode("\n", $md));
echo 'done in ' . round(microtime(true) - $t0, 1) . " s\n";
