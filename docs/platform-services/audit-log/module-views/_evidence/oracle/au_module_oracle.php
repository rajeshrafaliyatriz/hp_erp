<?php
/**
 * THE DATABASE-DIFFERENTIAL ORACLE of the module-wise Audit Log (21 Dec 2026, track O).
 *
 *   php au_module_oracle.php <spec.json> <session.json> [--out=<results.json>]
 *
 * For each action of the spec the oracle makes a REAL HTTP request through the real routes, middleware and controllers (in-process: `$kernel->handle`, then `terminate`, so the
 * after-response coverage floor runs too), under the real token of a sentinel person (au_module_seed.php). Around the request it takes a binary-log MARK, and afterwards it asks the
 * DATABASE ENGINE (the binlog, read with mysqlbinlog, attributed to THIS process: see au_binlog.php) which rows were really inserted, updated and deleted, in which transactions.
 * That is compared with the audit rows (g2g_event, g2g_audit_change) the application wrote for the action, seen both in the binlog and re-read from the tables.
 * No application code is trusted to say what it changed.
 *
 * VERDICTS (one per action)
 *   EXPLAINED     business tables changed and exactly one g2g_event of the actor's organisation, with the expected module, a domain event (not the floor's `http.change`)
 *   FLOOR-ONLY    ... but the only event is the coverage floor's generic `http.change` (it names the area and the route, not the values): the module records nothing of its own
 *   UNEXPLAINED   business tables changed and NO g2g_event for the organisation was written
 *   NO-WRITE      no business table changed (a refused or read-only request); audit rows, if any, are listed
 *   WRONG-MODULE  one event, but its module is not the expected one
 *   DUPLICATE     more than one event for the one action (which: domain event + floor, or two domain events), listed
 *   ORACLE-ERROR  the oracle itself cannot vouch for the answer: the g2g_event table shows an event of the organisation, newer than the action began, that the binlog slice did not
 *                 attribute to this process (a mark taken too late, an attribution gap, an event written by something that is not this process). Never reported as EXPLAINED.
 * `ok` = the verdict is the one the spec expects (default EXPLAINED) and the optional types/tables checks pass.
 *
 * Every row the action's own transactions INSERTED is appended to au_module_ledger.json right after the action (table + primary key), so au_module_cleanup.php can remove it.
 * Nothing is sent: an action that queues a job is reported loudly (`queued_work`), and an action that could send email/SMS must not be put in a spec.
 */

require __DIR__ . '/au_module_common.php';
require __DIR__ . '/au_binlog.php';

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Technical tables: written by the framework or by the audit machinery itself on EVERY authenticated request, not "the business changing". A table not listed here counts as business. */
const AU_TECHNICAL_TABLES = [
    'personal_access_tokens' => 'Sanctum stamps last_used_at on the token of every authenticated API request',
    'cache' => 'CACHE_STORE=database: rate-limit counters and cached lookups the request touched',
    'cache_locks' => 'CACHE_STORE=database: locks taken around cache writes',
    'sessions' => 'SESSION_DRIVER=database: a session row (web guard); the API is stateless but a middleware may start one',
    'g2g_event_delivery' => 'the delivery queue of the event store: one row per consumer of each event, written by the audit writer itself',
    'g2g_audit_seal' => 'the hash-chain seal over a run of events, written by the audit writer itself',
    'g2g_graph_outbox' => 'knowledge-graph sync outbox, written by the g2g_kg_* database TRIGGERS on tracked tables (not by application code)',
    'menu_right_shadow_log' => 'D1 menu-rights shadow mode: logs what the global rights middleware WOULD have decided',
    'failed_jobs' => 'queue bookkeeping',
    'job_batches' => 'queue bookkeeping',
];
/** The audit tables themselves: read as evidence, never counted as the business change. */
const AU_AUDIT_TABLES = [
    'g2g_event' => 'the event store (the audit record)',
    'g2g_audit_change' => 'per-field before/after rows of an event',
    'g2g_audit_log' => 'the legacy projection of an event, one row per event_id',
];
/** Queue tables: a row here is work that a worker may run LATER (could send something): flagged loudly as `queued_work`. */
const AU_QUEUE_TABLES = ['jobs' => 'database queue (QUEUE_CONNECTION=database)'];

function au_fail(string $message, int $code = 2): never
{
    fwrite(STDERR, "AU-ORACLE FAILED: $message\n");
    exit($code);
}

/** Dot path into a decoded JSON response. */
function au_dig($data, string $path)
{
    foreach (explode('.', $path) as $part) {
        if (is_array($data) && array_key_exists($part, $data)) {
            $data = $data[$part];
        } else {
            return null;
        }
    }

    return $data;
}

function au_subst($value, array $vars)
{
    if (is_string($value)) {
        return preg_replace_callback('/\{\{(\w+)\}\}/', static fn ($m) => (string) ($vars[$m[1]] ?? $m[0]), $value);
    }
    if (is_array($value)) {
        return array_map(static fn ($v) => au_subst($v, $vars), $value);
    }

    return $value;
}

/** One real request through the real stack. Returns status, decoded JSON and the application's own message (never the whole body). */
function au_call(object $stack, string $method, string $uri, string $token, ?array $body, ?array $query, bool $withToken = false): array
{
    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    $isRead = strtoupper($method) === 'GET';

    // Some older controllers read the caller from request INPUT (`token` + `type=API`), not from the Authorization header: a spec action with "with_token": true sends both.
    // The token is added to the request only; it is never put into the results file (the body is not recorded) and the leak check still runs over the results.
    if ($withToken) {
        $extra = ['token' => $token, 'type' => 'API'];

        if ($isRead) {
            $query = ($query ?? []) + $extra;
        } else {
            $body = ($body ?? []) + $extra;
        }
    }

    $request = Request::create($uri, $method, $isRead ? ($query ?? []) : [], [], [], $server, $isRead || $body === null ? null : json_encode($body));
    $stack->app['auth']->forgetGuards();
    $response = $stack->kernel->handle($request);
    $content = (string) $response->getContent();
    $json = json_decode($content, true);
    $out = ['status' => $response->getStatusCode(), 'json' => is_array($json) ? $json : null, 'message' => is_array($json) ? (string) ($json['message'] ?? '') : '', 'bytes' => strlen($content)];

    return [$out, $request, $response];
}

function au_pos_after(array $a, array $b): bool
{
    return strcmp($a['file'], $b['file']) > 0 || ($a['file'] === $b['file'] && $a['pos'] > $b['pos']);
}

/** Classify one action's slice. */
function au_analyse(array $slice, array $action, int $tenant, int $maxEventBefore, ?array $afterResponseMark, array $request): array
{
    $business = [];
    $technical = [];
    $audit = ['events' => [], 'changes' => 0, 'legacy_log_rows' => 0, 'updates_or_deletes_of_audit_rows' => 0];
    $queued = [];
    $txnInfo = [];
    $eventTxn = [];
    foreach ($slice['transactions'] as $t) {
        $hasBusiness = false;
        $hasAudit = false;
        foreach ($t['rows'] as $r) {
            $table = $r['table'];
            if (isset(AU_AUDIT_TABLES[$table])) {
                $hasAudit = true;
                if ($table === 'g2g_event' && $r['op'] === 'INSERT') {
                    $v = $r['values'];
                    $audit['events'][] = ['id' => (int) ($r['pk']['id'] ?? 0), 'type' => $v['type'] ?? null, 'module' => $v['module'] ?? null, 'sub_module' => $v['sub_module'] ?? null, 'summary' => $v['summary'] ?? null,
                        'data_quality' => $v['data_quality'] ?? null, 'tenant' => isset($v['sub_institute_id']) ? (int) $v['sub_institute_id'] : null, 'actor_id' => $v['actor_id'] ?? null, 'outcome' => $v['outcome'] ?? null, 'txn' => $t['index']];
                    $eventTxn[(int) ($r['pk']['id'] ?? 0)] = $t['index'];
                } elseif ($table === 'g2g_audit_change' && $r['op'] === 'INSERT') {
                    $audit['changes']++;
                } elseif ($table === 'g2g_audit_log' && $r['op'] === 'INSERT') {
                    $audit['legacy_log_rows']++;
                } else {
                    $audit['updates_or_deletes_of_audit_rows']++;
                }
                continue;
            }
            if (isset(AU_QUEUE_TABLES[$table]) && $r['op'] === 'INSERT') {
                $queued[] = ['table' => $table, 'pk' => $r['pk'], 'why' => 'a job row: work a worker may run later'];
            }
            if (isset(AU_TECHNICAL_TABLES[$table])) {
                $technical[$table][$r['op']] = ($technical[$table][$r['op']] ?? 0) + 1;
                continue;
            }
            $hasBusiness = true;
            $b = &$business[$table . ' ' . $r['op']];
            $b ??= ['table' => $table, 'op' => $r['op'], 'rows' => 0, 'pks' => [], 'changed' => []];
            $b['rows']++;
            if (count($b['pks']) < 8) {
                $b['pks'][] = count($r['pk']) === 1 ? reset($r['pk']) : $r['pk'];
            }
            $b['changed'] = array_values(array_unique(array_merge($b['changed'], $r['changed'] ?? [])));
            unset($b);
        }
        $phase = 'unknown';
        if ($afterResponseMark !== null) {
            $phase = au_pos_after(['file' => $slice['end']['file'], 'pos' => $t['end_pos']], $afterResponseMark) ? 'after-response' : 'during-request';
        }
        $txnInfo[$t['index']] = ['index' => $t['index'], 'gtid' => $t['gtid'], 'attributed_by' => $t['attributed_by'], 'business' => $hasBusiness, 'audit' => $hasAudit, 'phase' => $phase, 'end_pos' => $t['end_pos'],
            'tables' => array_keys($t['tables'])];
    }
    ksort($business);

    return ['business' => array_values($business), 'technical' => $technical, 'audit' => $audit, 'queued' => $queued, 'txns' => array_values($txnInfo), 'event_txn' => $eventTxn];
}

// ---------------------------------------------------------------------------------------------------------------------------------------------------- main
$positional = array_values(array_filter(array_slice($argv, 1), static fn ($a) => !str_starts_with($a, '--')));
$outFile = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--out=')) {
        $outFile = substr($a, 6);
    }
}
if (count($positional) < 2) {
    au_fail('usage: php au_module_oracle.php <spec.json> <session.json> [--out=<results.json>]');
}
$spec = au_read_json($positional[0]) ?? au_fail('cannot read the spec ' . $positional[0]);
$session = au_read_json($positional[1]) ?? au_fail('cannot read the session file ' . $positional[1]);
$specName = $spec['name'] ?? pathinfo($positional[0], PATHINFO_FILENAME);

$stack = au_boot(true);

try {
    $attach = AuBinlog::attach();
} catch (Throwable $e) {
    au_fail('the binary log is not usable: ' . $e->getMessage());
}

// safety: every actor must be a sentinel person
foreach ($session as $key => $person) {
    $tenant = DB::table('tbluser')->where('id', $person['user_id'])->value('sub_institute_id');
    if (!in_array((int) $tenant, AU_SENTINELS, true) || (int) $person['tenant'] !== (int) $tenant) {
        au_fail("actor $key belongs to organisation " . var_export($tenant, true) . ', which is not a sentinel organisation: refusing to run');
    }
}

$vars = ['run' => substr(bin2hex(random_bytes(4)), 0, 6)];

// The sentinel people's ids, so a spec can name them: {{a_admin_id}}, {{a_employee_id}}, {{a_auditor_id}}, {{b_admin_id}} and the organisation ids {{a_admin_tenant}} ... (ids only, never tokens).
foreach ($session as $personKey => $personRow) {
    $vars[$personKey . '_id'] = (string) ($personRow['user_id'] ?? '');
    $vars[$personKey . '_tenant'] = (string) ($personRow['tenant'] ?? '');
}
$results = [];
$gaps = 0;
$errors = 0;
$defaultConnection = config('database.default');

foreach ($spec['actions'] as $action) {
    $actor = $action['actor'] ?? au_fail("action {$action['id']} has no actor");
    $person = $session[$actor] ?? au_fail("action {$action['id']}: actor '$actor' is not in the session file");
    $tenant = (int) $person['tenant'];
    $uri = au_subst($action['uri'], $vars);
    $body = isset($action['body']) ? au_subst($action['body'], $vars) : null;
    $query = isset($action['query']) ? au_subst($action['query'], $vars) : null;
    $debug = $action['debug'] ?? [];
    $expect = $action['expect'] ?? [];

    $maxBefore = (int) (DB::table('g2g_event')->where('sub_institute_id', $tenant)->max('id') ?? 0);
    $record = ['id' => $action['id'], 'module' => $action['module'] ?? null, 'section' => $action['section'] ?? null, 'actor' => $actor, 'tenant' => $tenant,
        'method' => $action['method'], 'uri' => $uri, 'expect' => $expect, 'debug' => $debug ?: null];
    $afterResponseMark = null;
    $mark = null;
    $http = null;

    try {
        if (empty($debug['mark_after'])) {
            $mark = AuBinlog::mark();
        }
        [$http, $request, $response] = au_call($stack, $action['method'], $uri, $person['token'], $body, $query, !empty($action['with_token']));
        $afterResponseMark = AuBinlog::mark(); // between the response and the after-response work (the coverage floor runs in terminate)
        $stack->kernel->terminate($request, $response);
        if (!empty($debug['mark_after'])) {
            $mark = AuBinlog::mark(); // DELIBERATELY WRONG (proof): the request and its after-response work are over, so none of their writes is after the mark
            $afterResponseMark = $mark;
        }
        $slice = AuBinlog::since($mark);
    } catch (Throwable $e) {
        $record += ['verdict' => 'ORACLE-ERROR', 'reason' => 'the oracle could not read the binary log: ' . $e->getMessage(), 'http_status' => $http['status'] ?? null, 'ok' => false];
        $results[] = $record;
        $errors++;
        fwrite(STDERR, "!! {$action['id']}: ORACLE-ERROR (binlog): " . $e->getMessage() . "\n");
        continue;
    }

    foreach (($action['capture'] ?? []) as $name => $path) {
        $vars[$name] = au_dig($http['json'], $path);
        if ($vars[$name] === null) {
            $record['capture_missing'][] = $name;
        }
    }

    $a = au_analyse($slice, $action, $tenant, $maxBefore, $afterResponseMark, []);
    $changes = au_changes_of($slice);
    au_ledger_append('oracle:' . $specName . ':' . $action['id'], $changes, ['tenant' => $tenant, 'binlog' => $slice['mark'] + ['end' => $slice['end']]]);

    // ---- audit rows: as the binlog says, and re-read from the table
    $eventsBinlog = array_values(array_filter($a['audit']['events'], static fn ($e) => $e['tenant'] === $tenant));
    $otherTenantEvents = array_values(array_filter($a['audit']['events'], static fn ($e) => $e['tenant'] !== $tenant));
    $ids = array_column($a['audit']['events'], 'id');
    $reread = $ids ? DB::table('g2g_event')->whereIn('id', $ids)->get(['id', 'type', 'module', 'sub_module', 'summary', 'data_quality', 'sub_institute_id'])->keyBy('id') : collect();
    $changeCounts = $ids ? DB::table('g2g_audit_change')->whereIn('event_id', $ids)->selectRaw('event_id, COUNT(*) n')->groupBy('event_id')->pluck('n', 'event_id') : collect();
    $consistent = true;
    foreach ($eventsBinlog as &$e) {
        $row = $reread->get($e['id']);
        $e['in_table'] = $row !== null;
        $e['field_changes_in_table'] = (int) ($changeCounts[$e['id']] ?? 0);
        $e['table_matches_binlog'] = $row && $row->type === $e['type'] && $row->module === $e['module'] && (string) $row->data_quality === (string) $e['data_quality'];
        $e['origin'] = $e['type'] === 'http.change' ? 'floor' : 'domain';
        $consistent = $consistent && $e['table_matches_binlog'];
    }
    unset($e);
    $tableSince = DB::table('g2g_event')->where('sub_institute_id', $tenant)->where('id', '>', $maxBefore)->orderBy('id')->get(['id', 'type', 'module', 'summary', 'data_quality']);
    $inBinlogIds = array_column($eventsBinlog, 'id');
    $unattributed = $tableSince->filter(static fn ($r) => !in_array((int) $r->id, $inBinlogIds, true))->map(static fn ($r) => ['id' => (int) $r->id, 'type' => $r->type, 'module' => $r->module])->values()->all();

    // ---- timing: same transaction as the business write, or afterwards
    $businessTxns = array_values(array_filter($a['txns'], static fn ($t) => $t['business']));
    $timing = $unattributed ? 'UNATTRIBUTED event(s) in g2g_event: the slice does not contain the writes of this action' : ($businessTxns ? 'no audit row written' : 'nothing written');
    if ($eventsBinlog && $businessTxns) {
        $sameTxn = 0;
        $after = 0;
        $before = 0;
        foreach ($eventsBinlog as $e) {
            $t = array_values(array_filter($a['txns'], static fn ($x) => $x['index'] === $e['txn']))[0];
            if ($t['business']) {
                $sameTxn++;
            } elseif ($t['end_pos'] > max(array_column($businessTxns, 'end_pos'))) {
                $after++;
            } else {
                $before++;
            }
        }
        $phases = array_unique(array_map(static fn ($e) => array_values(array_filter($a['txns'], static fn ($x) => $x['index'] === $e['txn']))[0]['phase'], $eventsBinlog));
        $timing = ($sameTxn ? "in the SAME transaction as the business write ($sameTxn)" : '') . ($after ? ($sameTxn ? '; ' : '') . "in a SEPARATE transaction AFTER the business write ($after)" : '') . ($before ? "; before it ($before)" : '')
            . ' [' . implode('/', $phases) . ']';
    } elseif ($eventsBinlog) {
        $timing = 'event written, no business table changed';
    }

    // ---- verdict
    $expectedModule = $expect['audit_module'] ?? null;
    $floorEvents = array_filter($eventsBinlog, static fn ($e) => $e['origin'] === 'floor');
    $domainEvents = array_filter($eventsBinlog, static fn ($e) => $e['origin'] === 'domain');
    $hasBusiness = (bool) $a['business'];
    if ($unattributed) {
        $verdict = 'ORACLE-ERROR';
        $reason = count($unattributed) . ' event(s) of organisation ' . $tenant . ' newer than the action appear in g2g_event (ids ' . implode(',', array_column($unattributed, 'id')) . ') but the binlog slice does not attribute them to this process';
    } elseif (!$hasBusiness && !$eventsBinlog) {
        $verdict = 'NO-WRITE';
        $reason = 'the engine saw no business table change' . ($a['technical'] ? ' (technical tables only: ' . implode(', ', array_keys($a['technical'])) . ')' : ' and no audit row') . '; HTTP ' . ($http['status'] ?? '?');
    } elseif (!$eventsBinlog) {
        $verdict = 'UNEXPLAINED';
        $reason = 'business tables changed (' . implode(', ', array_unique(array_column($a['business'], 'table'))) . ') and no g2g_event of organisation ' . $tenant . ' was written' . ($otherTenantEvents ? ' (events of another organisation were: ' . count($otherTenantEvents) . ')' : '');
    } elseif (count($eventsBinlog) > 1) {
        $verdict = 'DUPLICATE';
        $reason = count($eventsBinlog) . ' events for one action: ' . implode(' + ', array_map(static fn ($e) => $e['type'] . ' [' . $e['origin'] . ', module ' . $e['module'] . ']', $eventsBinlog));
    } else {
        $e = $eventsBinlog[0];
        if ($expectedModule !== null && $e['module'] !== $expectedModule) {
            $verdict = 'WRONG-MODULE';
            $reason = "one event (" . $e['type'] . ") but its module is '" . $e['module'] . "', expected '$expectedModule'";
        } elseif ($e['origin'] === 'floor') {
            $verdict = 'FLOOR-ONLY';
            $reason = 'the only record is the coverage floor\'s generic http.change (module ' . $e['module'] . ', data_quality ' . $e['data_quality'] . '): the module writes no event of its own';
        } else {
            $verdict = 'EXPLAINED';
            $reason = 'one domain event ' . $e['type'] . ' (module ' . $e['module'] . ', data_quality ' . $e['data_quality'] . ', ' . $e['field_changes_in_table'] . ' field change rows)' . ($hasBusiness ? '' : ' (no business table changed)');
        }
    }

    $typesOk = isset($expect['types_any']) ? (bool) array_intersect($expect['types_any'], array_column($eventsBinlog, 'type')) : null;
    $writtenTables = array_unique(array_column($a['business'], 'table'));
    $tablesOk = isset($expect['tables_written_any']) ? (bool) array_intersect($expect['tables_written_any'], $writtenTables) : null;
    $expectedVerdict = $expect['verdict'] ?? 'EXPLAINED';
    $ok = $verdict === $expectedVerdict && $typesOk !== false && $tablesOk !== false;
    $gaps += $ok ? 0 : 1;
    $errors += $verdict === 'ORACLE-ERROR' ? 1 : 0; // the oracle cannot vouch for this answer: the run exits non-zero

    $opened = array_keys(DB::getConnections());
    $record += [
        'http_status' => $http['status'], 'response_message' => substr($http['message'], 0, 160),
        'verdict' => $verdict, 'reason' => $reason, 'expected_verdict' => $expectedVerdict, 'types_ok' => $typesOk, 'tables_ok' => $tablesOk, 'ok' => $ok,
        'business_changes' => $a['business'], 'technical_changes' => array_map(static fn ($ops, $t) => ['table' => $t, 'ops' => $ops, 'reason' => AU_TECHNICAL_TABLES[$t]], $a['technical'], array_keys($a['technical'])),
        'audit' => ['events_of_this_organisation' => $eventsBinlog, 'events_of_other_organisations' => $otherTenantEvents, 'field_change_rows_in_binlog' => $a['audit']['changes'], 'legacy_log_rows' => $a['audit']['legacy_log_rows'],
            'updates_or_deletes_of_audit_rows' => $a['audit']['updates_or_deletes_of_audit_rows'], 'table_matches_binlog' => $consistent, 'events_in_table_not_attributed' => $unattributed, 'timing' => $timing],
        'queued_work' => $a['queued'],
        'transactions' => $a['txns'],
        'attribution' => ['groups_attributed' => count($slice['transactions']), 'by' => array_count_values(array_merge(...array_map(static fn ($t) => $t['attributed_by'], $slice['transactions']) ?: [[]])),
            'other_sessions_groups_in_slice' => $slice['foreign']['groups'], 'tag' => $slice['attribution']['server_id_tag'], 'connection_ids' => $slice['attribution']['connection_ids'], 'warnings' => $slice['warnings']],
        'binlog' => ['from' => $slice['mark'], 'to' => $slice['end'], 'complete' => $slice['complete'], 'events_parsed' => $slice['events_parsed']],
        'connections_opened_by_the_application' => $opened, 'other_connection_warning' => array_values(array_diff($opened, [$defaultConnection])),
        'statements' => array_map(static fn ($t) => array_map(static fn ($s) => $s['sql'], $t['statements']), $slice['transactions']),
    ];
    $results[] = $record;
}

// ---------------------------------------------------------------------------------------------------------------------------------------------------- report
$summary = ['spec' => $specName, 'run_id' => $vars['run'], 'at' => date('c'), 'server' => $attach, 'actions' => count($results), 'gaps' => $gaps, 'oracle_errors' => $errors,
    'verdicts' => array_count_values(array_column($results, 'verdict'))];
$payload = ['summary' => $summary, 'results' => $results];

// no secret may reach the file: every token of the session file and every password hash
$text = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
foreach ($session as $key => $person) {
    $secret = explode('|', (string) $person['token'], 2);
    foreach ($secret as $piece) {
        if (strlen($piece) >= 20 && str_contains($text, $piece)) {
            au_fail("LEAK CHECK: a token of $key appears in the results; nothing written", 6);
        }
    }
}
if (preg_match('/\$2y\$\d\d\$[.\/A-Za-z0-9]{20}/', $text)) {
    au_fail('LEAK CHECK: a password hash appears in the results; nothing written', 6);
}
$outFile ??= __DIR__ . '/results-' . preg_replace('/\W+/', '-', $specName) . '-' . date('Ymd-His') . '.json';
file_put_contents($outFile, $text . "\n");

$pad = static fn (string $s, int $n) => str_pad(mb_substr($s, 0, $n), $n);
echo "\nORACLE  spec={$specName}  run={$vars['run']}  server_id_tag={$attach['tag']}  binlog={$attach['binlog_format']}/{$attach['row_image']}\n";
echo $pad('action', 28), $pad('http', 5), $pad('verdict', 13), $pad('ok', 4), $pad('business tables changed (engine)', 56), "audit rows (module / type / quality)  |  timing\n";
echo str_repeat('-', 190), "\n";
foreach ($results as $r) {
    $biz = $r['business_changes'] ?? [];
    $bizText = $biz ? implode(', ', array_map(static fn ($b) => $b['table'] . ' ' . $b['op'][0] . 'x' . $b['rows'], $biz)) : '-';
    $ev = $r['audit']['events_of_this_organisation'] ?? [];
    $evText = $ev ? implode(', ', array_map(static fn ($e) => $e['module'] . ' / ' . $e['type'] . ' / ' . $e['data_quality'], $ev)) : '-';
    echo $pad((string) $r['id'], 28), $pad((string) ($r['http_status'] ?? '?'), 5), $pad($r['verdict'], 13), $pad($r['ok'] ? 'ok' : 'GAP', 4), $pad($bizText, 56), $evText, '  |  ', $r['audit']['timing'] ?? '', "\n";
}
echo "\nREASONS\n";
foreach ($results as $r) {
    echo '  ', $r['id'], ' => ', $r['verdict'], ': ', $r['reason'], "\n";
    foreach (['queued_work' => 'QUEUED WORK', 'other_connection_warning' => 'OTHER CONNECTION USED'] as $key => $label) {
        if (!empty($r[$key])) {
            echo "     !! $label: ", json_encode($r[$key]), "\n";
        }
    }
    foreach ($r['attribution']['warnings'] ?? [] as $w) {
        echo "     !! attribution: $w\n";
    }
}
echo "\nSUMMARY ", json_encode($summary['verdicts']), "  actions={$summary['actions']}  gaps(verdict not the expected one)={$gaps}  oracle_errors={$errors}\n";
echo "results file: $outFile\n";
exit($errors ? 7 : 0);
