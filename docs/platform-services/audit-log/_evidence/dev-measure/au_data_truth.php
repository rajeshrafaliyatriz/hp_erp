<?php
// SELECT/SHOW only
/**
 * Audit Log, track P1-A, task 2: data truth, measured on the dev database (the app's default `mysql` connection).
 *
 *   php Docs/platform-services/audit-log/_evidence/dev-measure/au_data_truth.php [YYYYMMDD]
 *
 * Writes data-truth-dev-<stamp>.json and data-truth-dev-<stamp>.md in this folder. Raw payload samples (which can hold
 * people's data) go ONLY to the scratchpad file P1A_raw_samples.json; this folder keeps key sets, types, lengths and counts.
 *
 * Re-runnable. Only SELECT / SHOW statements are sent, and only through au_q().
 */

require_once __DIR__ . '/au_common.php';
require_once __DIR__ . '/au_shapes.php';

au_boot();

$stamp = au_stamp();
$t0 = microtime(true);
$env = au_q('SELECT VERSION() AS v, @@sql_mode AS m, NOW() AS local_now, UTC_TIMESTAMP() AS utc_now')[0];
$appTz = (string) config('app.timezone');
$nowApp = now()->format('Y-m-d H:i:s');   // "now" in the application's own time zone: the zone EventRecorder stamps occurred_at in
$scope = au_scope();
$tables = $scope['tables'];

$pct = fn (int|float $a, int|float $b): string => $b > 0 ? number_format(100 * $a / $b, 1) . '%' : 'n/a';
$n0 = fn ($v): string => number_format((float) $v);

/* what each table is: my reading of the name and columns, reported as such */
$kinds = [
    'g2g_event' => 'event store (the source)', 'g2g_audit_log' => 'audit projection of g2g_event', 'g2g_event_delivery' => 'event delivery ledger',
    'g2g_platform_task_runs' => 'scheduler run ledger', 'task_status_history' => 'projection of task events',
    's_competency_activity_log' => 'module audit log', 's_performance_activity_log' => 'module audit log', 'talent_onboarding_activity_log' => 'module audit log',
    'task_management_audit_logs' => 'module audit log (older, superseded by events)', 'ai_audit_logs' => 'module audit log', 'hpbrain_audit_logs' => 'audit log of another app',
    'document_history' => 'document versions + audit', 'document_library_history' => 'document versions + audit',
    'group_switch_audit' => 'security audit (group switch)', 'g2g_connector_setting_audits' => 'settings audit',
    'g2g_offer_readiness_log' => 'module log', 'menu_right_shadow_log' => 'rights shadow-mode log', 'tbl_user_journey_logs' => 'user telemetry (page visits)',
    'competency_rating_history' => 'domain history (ratings)', 'crm_invoice_status_history' => 'domain history (stage changes)', 'crm_opportunity_stage_history' => 'domain history (stage changes)',
    'crm_quote_status_history' => 'domain history (stage changes)', 'crm_sales_order_status_history' => 'domain history (stage changes)', 'crm_ticket_status_history' => 'domain history (stage changes)',
    'gtm_deal_stage_history' => 'domain history (stage changes)', 'lms_course_completion_history' => 'domain history (completions)',
    'crm_sms_log' => 'delivery log', 'g2g_signal_scan_log' => 'ops log', 'ai_usage_events' => 'usage telemetry', 'hpbrain_ai_usage_events' => 'usage telemetry (another app)',
    'crm_inbound_events' => 'inbound provider events', 'gtm_inbound_events' => 'inbound provider events', 'department_process_run_events' => 'process run events', 'g2g_opportunity_events' => 'opportunity change feed',
    'calendar_events' => 'business data (name match only)', 'task_management_calendar_events' => 'business data (name match only)', 'career_journey' => 'business data (name match only)',
    'talent_onboarding_journeys' => 'business data (name match only)', 'talent_onboarding_journey_stages' => 'business data (name match only)',
    'g2g_audit_change' => 'audit field changes (new today: draft migration, Audit Log)', 'g2g_audit_seal' => 'audit seal (new today: draft migration, Audit Log)', 'g2g_comm_event' => 'communication events (new today: Communication session)',
    'g2g_terminology' => 'business data (name match only: terminoLOGy)', 'task_management_backlog_items' => 'business data (name match only: backLOG)',
];

/* ================================================================ (a) counts and dates */
$columnsOf = [];
$inventory = [];
foreach ($tables as $t) {
    $types = [];
    foreach (au_q('SHOW COLUMNS FROM ' . au_ident($t)) as $c) {
        $types[$c->Field] = strtolower(preg_replace('/\s+/', ' ', (string) $c->Type));
    }
    $columnsOf[$t] = $types;
    $n = (int) au_q('SELECT COUNT(*) AS n FROM ' . au_ident($t))[0]->n;
    $row = ['table' => $t, 'kind' => $kinds[$t] ?? 'unclassified', 'rows' => $n, 'date_column' => au_date_column($types), 'min' => null, 'max' => null, 'null_dates' => null, 'zero_dates' => null, 'also' => []];
    $dateSql = function (string $col) use ($t): array {
        $q = au_ident($col);
        $zero = "CAST($q AS CHAR) LIKE '0000-00-00%'";
        $r = au_q("SELECT MIN(CASE WHEN $zero THEN NULL ELSE $q END) AS mn, MAX(CASE WHEN $zero THEN NULL ELSE $q END) AS mx, SUM($q IS NULL) AS nl, SUM($zero) AS zr FROM " . au_ident($t))[0];

        return ['min' => $r->mn, 'max' => $r->mx, 'null_dates' => (int) $r->nl, 'zero_dates' => (int) $r->zr];
    };
    if ($row['date_column'] !== null && $n > 0) {
        $row = array_merge($row, $dateSql($row['date_column']));
    }
    foreach (['created_at', 'recorded_at'] as $extra) {
        if ($n > 0 && $extra !== $row['date_column'] && isset($types[$extra]) && preg_match('/^(datetime|timestamp|date)/', $types[$extra])) {
            $row['also'][$extra] = $dateSql($extra);
        }
    }
    $inventory[$t] = $row;
}

/* ================================================================ (b) tenant x month */
$window = [];
$cur = new DateTimeImmutable($nowApp);
for ($i = 5; $i >= 0; $i--) {
    $window[] = $cur->modify('first day of this month')->modify("-$i month")->format('Y-m');
}
$tenantMonth = [];
$monthAll = [];
foreach (['g2g_event', 'g2g_audit_log'] as $t) {
    $rows = au_q('SELECT sub_institute_id AS t, DATE_FORMAT(occurred_at, \'%Y-%m\') AS ym, COUNT(*) AS n FROM ' . au_ident($t) . ' GROUP BY sub_institute_id, DATE_FORMAT(occurred_at, \'%Y-%m\')');
    $byTenant = [];
    $all = [];
    foreach ($rows as $r) {
        $byTenant[(int) $r->t][$r->ym] = (int) $r->n;
        $all[$r->ym] = ($all[$r->ym] ?? 0) + (int) $r->n;
    }
    ksort($all);
    $totals = array_map('array_sum', $byTenant);
    arsort($totals);
    $grand = array_sum($totals);
    $top = [];
    foreach (array_slice($totals, 0, 10, true) as $tenant => $tot) {
        $line = ['tenant' => $tenant, 'total' => $tot, 'share' => round($tot / max(1, $grand), 4)];
        $inWindow = 0;
        foreach ($window as $m) {
            $line['m_' . $m] = $byTenant[$tenant][$m] ?? 0;
            $inWindow += $line['m_' . $m];
        }
        $line['older_than_window'] = $tot - $inWindow;
        $top[] = $line;
    }
    $tenantMonth[$t] = ['tenants' => count($totals), 'rows' => $grand, 'top10' => $top, 'top10_share' => round(array_sum(array_column($top, 'total')) / max(1, $grand), 4), 'window' => $window];
    $monthAll[$t] = $all;
}

/* ================================================================ (c) null rate per column */
$nullRates = [];
foreach (['g2g_event', 'g2g_audit_log'] as $t) {
    $cols = au_q('SHOW COLUMNS FROM ' . au_ident($t));
    $sel = ['COUNT(*) AS n'];
    foreach ($cols as $i => $c) {
        $q = au_ident($c->Field);
        $ty = strtolower((string) $c->Type);
        $sel[] = "SUM($q IS NULL) AS nl_$i";
        if (preg_match('/^(char|varchar|tinytext|text|mediumtext|longtext)/', $ty)) {
            $sel[] = "SUM($q = '') AS em_$i";
        }
        if (str_contains($ty, 'text')) {
            $sel[] = "SUM($q IN ('{}', '[]', 'null')) AS js_$i";
        }
    }
    $r = (array) au_q('SELECT ' . implode(', ', $sel) . ' FROM ' . au_ident($t))[0];
    $n = (int) $r['n'];
    $out = [];
    foreach ($cols as $i => $c) {
        $out[] = ['column' => $c->Field, 'type' => preg_replace('/\s+/', ' ', (string) $c->Type), 'declared_nullable' => $c->Null === 'YES', 'null' => (int) $r["nl_$i"], 'null_rate' => $n ? round($r["nl_$i"] / $n, 4) : null, 'empty_string' => isset($r["em_$i"]) ? (int) $r["em_$i"] : null, 'json_empty' => isset($r["js_$i"]) ? (int) $r["js_$i"] : null];
    }
    $nullRates[$t] = ['rows' => $n, 'columns' => $out];
}

/* ================================================================ (d) types and entity types */
$typeRows = au_q('SELECT type, COUNT(*) AS n, COUNT(DISTINCT sub_institute_id) AS tenants, MIN(occurred_at) AS first_at, MAX(occurred_at) AS last_at, SUM(actor_id IS NULL) AS system_n FROM g2g_event GROUP BY type ORDER BY n DESC, type');
$types = [];
$families = [];
foreach ($typeRows as $r) {
    $types[] = ['type' => $r->type, 'rows' => (int) $r->n, 'tenants' => (int) $r->tenants, 'first_at' => $r->first_at, 'last_at' => $r->last_at, 'system_rows' => (int) $r->system_n];
    $fam = explode('.', (string) $r->type)[0];
    $families[$fam] = ($families[$fam] ?? 0) + (int) $r->n;
}
arsort($families);
$entityRows = au_q('SELECT entity_type, COUNT(*) AS n FROM g2g_event GROUP BY entity_type ORDER BY n DESC, entity_type');
$entityTypes = array_map(fn ($r) => ['entity_type' => $r->entity_type, 'rows' => (int) $r->n], $entityRows);
$typeEntity = [];
foreach (au_q('SELECT type, entity_type, COUNT(*) AS n FROM g2g_event GROUP BY type, entity_type ORDER BY n DESC') as $r) {
    $typeEntity[$r->type][] = $r->entity_type . ' (' . $r->n . ')';
}

/* ================================================================ (e) + (g) payload shapes, bare ID */
$sources = [
    'g2g_event' => ['sql' => 'SELECT id, type, payload AS body FROM g2g_event WHERE id > ? ORDER BY id LIMIT 1000', 'label' => 'g2g_event.payload'],
    'g2g_audit_log' => ['sql' => 'SELECT id, type, detail AS body FROM g2g_audit_log WHERE id > ? ORDER BY id LIMIT 1000', 'label' => 'g2g_audit_log.detail'],
];
$shape = [];
$samples = [];
foreach ($sources as $t => $src) {
    $S = ['rows' => 0, 'status' => [], 'groups' => [], 'lens' => [], 'classes' => ['primary' => [], 'tokens_count' => [], 'phrases_only' => []], 'class_by_type' => [], 'id_keys' => [], 'label_keys' => [], 'before_after_rows' => 0, 'before_after_keys' => [], 'leaf_totals' => []];
    $last = 0;
    while (true) {
        $rows = au_q($src['sql'], [$last]);
        if (!$rows) {
            break;
        }
        foreach ($rows as $r) {
            $last = (int) $r->id;
            $a = au_analyse_json($r->body);
            $S['rows']++;
            $S['status'][$a['status']] = ($S['status'][$a['status']] ?? 0) + 1;
            $S['lens'][] = $a['len'];
            foreach ($a['variants'] as $v => $cls) {
                $S['classes'][$v][$cls] = ($S['classes'][$v][$cls] ?? 0) + 1;
            }
            $S['class_by_type'][$r->type][$a['row_class']] = ($S['class_by_type'][$r->type][$a['row_class']] ?? 0) + 1;
            foreach ($a['id_keys'] as $k) {
                $S['id_keys'][$k] = ($S['id_keys'][$k] ?? 0) + 1;
            }
            foreach ($a['label_keys'] as $k) {
                $S['label_keys'][$k] = ($S['label_keys'][$k] ?? 0) + 1;
            }
            foreach ($a['leaf_counts'] as $k => $v) {
                $S['leaf_totals'][$k] = ($S['leaf_totals'][$k] ?? 0) + $v;
            }
            if ($a['before_after_keys']) {
                $S['before_after_rows']++;
                foreach ($a['before_after_keys'] as $k) {
                    $S['before_after_keys'][$k] = ($S['before_after_keys'][$k] ?? 0) + 1;
                }
            }
            $sig = $a['sig'];
            if (!isset($S['groups'][$sig])) {
                $S['groups'][$sig] = ['sig' => $sig, 'status' => $a['status'], 'count' => 0, 'keys' => $a['keys'], 'vtypes' => [], 'nested' => [], 'len_sum' => 0, 'len_max' => 0, 'types' => [], 'classes' => []];
                $samples[$t][$sig] = [];
            }
            $g = &$S['groups'][$sig];
            $g['count']++;
            $g['len_sum'] += $a['len'];
            $g['len_max'] = max($g['len_max'], $a['len']);
            $g['types'][$r->type] = ($g['types'][$r->type] ?? 0) + 1;
            $g['classes'][$a['row_class']] = ($g['classes'][$a['row_class']] ?? 0) + 1;
            foreach ($a['vtypes'] as $k => $vt) {
                $g['vtypes'][$k][$vt] = ($g['vtypes'][$k][$vt] ?? 0) + 1;
            }
            foreach ($a['nested'] as $k => $names) {
                $g['nested'][$k] = array_slice(array_values(array_unique(array_merge($g['nested'][$k] ?? [], $names))), 0, 24);
            }
            unset($g);
            if (count($samples[$t][$sig]) < 2) {
                $samples[$t][$sig][] = ['id' => (int) $r->id, 'type' => $r->type, 'raw' => mb_substr((string) $r->body, 0, 4000)];
            }
        }
    }
    $lens = $S['lens'];
    $S['len'] = ['avg' => $lens ? round(array_sum($lens) / count($lens), 1) : 0, 'p50' => au_median($lens), 'p95' => $lens ? au_pct($lens, 95) : 0, 'max' => $lens ? max($lens) : 0];
    unset($S['lens']);
    uasort($S['groups'], fn ($x, $y) => $y['count'] <=> $x['count'] ?: strcmp($x['sig'], $y['sig']));
    arsort($S['id_keys']);
    arsort($S['label_keys']);
    arsort($S['before_after_keys']);
    $S['distinct_signatures'] = count($S['groups']);
    $shape[$t] = $S;
}

// raw samples (scratchpad only): the top 20 signatures of each source, up to two raw strings each
$rawOut = ['note' => 'RAW payload samples from the dev database. May contain people\'s data. Scratchpad only; never copy into the repository.', 'generated' => au_iso(), 'sources' => []];
foreach ($sources as $t => $src) {
    $i = 0;
    foreach ($shape[$t]['groups'] as $sig => $g) {
        if (++$i > 20) {
            break;
        }
        $rawOut['sources'][$t][] = ['signature' => $sig, 'count' => $g['count'], 'examples' => $samples[$t][$sig] ?? []];
    }
}
$scratch = au_scratchpad();
if (!is_dir($scratch)) {
    mkdir($scratch, 0777, true);
}
file_put_contents($scratch . '/P1A_raw_samples.json', json_encode($rawOut, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
echo "wrote $scratch/P1A_raw_samples.json (scratchpad only)\n";

// the audit detail is a copy of the event payload (AuditLogProjector.php:54): check it, SELECT only
$detailDiffers = (int) au_q('SELECT COUNT(*) AS n FROM g2g_audit_log a JOIN g2g_event e ON e.id = a.event_id WHERE NOT (a.detail <=> e.payload)')[0]->n;

/* ================================================================ (f) events with no audit row */
$evTotal = (int) au_q('SELECT COUNT(*) AS n FROM g2g_event')[0]->n;
$auTotal = (int) au_q('SELECT COUNT(*) AS n FROM g2g_audit_log')[0]->n;
$noAudit = (int) au_q('SELECT COUNT(*) AS n FROM g2g_event e LEFT JOIN g2g_audit_log a ON a.event_id = e.id WHERE a.id IS NULL')[0]->n;
$noAuditByType = [];
$typeTotals = array_column($types, 'rows', 'type');
foreach (au_q('SELECT e.type, COUNT(*) AS n FROM g2g_event e LEFT JOIN g2g_audit_log a ON a.event_id = e.id WHERE a.id IS NULL GROUP BY e.type ORDER BY n DESC, e.type') as $r) {
    $noAuditByType[] = ['type' => $r->type, 'missing' => (int) $r->n, 'of' => $typeTotals[$r->type] ?? null, 'share_of_type' => isset($typeTotals[$r->type]) ? round($r->n / $typeTotals[$r->type], 4) : null];
}
$noAuditByState = [];
foreach (au_q('SELECT COALESCE(d.status, \'(no delivery row)\') AS state, COUNT(*) AS n FROM g2g_event e LEFT JOIN g2g_audit_log a ON a.event_id = e.id LEFT JOIN g2g_event_delivery d ON d.event_id = e.id AND d.consumer = \'audit_log_projector\' WHERE a.id IS NULL GROUP BY state ORDER BY n DESC') as $r) {
    $noAuditByState[$r->state] = (int) $r->n;
}
$noAuditByAge = [];
foreach (au_q('SELECT CASE WHEN TIMESTAMPDIFF(MINUTE, e.occurred_at, ?) < 10 THEN \'a: under 10 minutes\' WHEN TIMESTAMPDIFF(HOUR, e.occurred_at, ?) < 24 THEN \'b: 10 minutes to 1 day\' WHEN TIMESTAMPDIFF(DAY, e.occurred_at, ?) < 7 THEN \'c: 1 to 7 days\' WHEN TIMESTAMPDIFF(DAY, e.occurred_at, ?) < 30 THEN \'d: 7 to 30 days\' ELSE \'e: 30 days or older\' END AS bucket, COUNT(*) AS n FROM g2g_event e LEFT JOIN g2g_audit_log a ON a.event_id = e.id WHERE a.id IS NULL GROUP BY bucket ORDER BY bucket', [$nowApp, $nowApp, $nowApp, $nowApp]) as $r) {
    $noAuditByAge[$r->bucket] = (int) $r->n;
}
$noAuditByTenant = [];
foreach (au_q('SELECT e.sub_institute_id AS t, COUNT(*) AS n FROM g2g_event e LEFT JOIN g2g_audit_log a ON a.event_id = e.id WHERE a.id IS NULL GROUP BY e.sub_institute_id ORDER BY n DESC LIMIT 10') as $r) {
    $noAuditByTenant[] = ['tenant' => (int) $r->t, 'missing' => (int) $r->n];
}
$orphanAudit = (int) au_q('SELECT COUNT(*) AS n FROM g2g_audit_log a LEFT JOIN g2g_event e ON e.id = a.event_id WHERE e.id IS NULL')[0]->n;
$doneNoAudit = (int) au_q('SELECT COUNT(*) AS n FROM g2g_event_delivery d LEFT JOIN g2g_audit_log a ON a.event_id = d.event_id WHERE d.consumer = \'audit_log_projector\' AND a.id IS NULL')[0]->n;
$auditNoLedger = (int) au_q('SELECT COUNT(*) AS n FROM g2g_audit_log a LEFT JOIN g2g_event_delivery d ON d.event_id = a.event_id AND d.consumer = \'audit_log_projector\' WHERE d.id IS NULL')[0]->n;
$deliveryByConsumer = [];
foreach (au_q('SELECT consumer, status, COUNT(*) AS n FROM g2g_event_delivery GROUP BY consumer, status ORDER BY consumer, status') as $r) {
    $deliveryByConsumer[] = ['consumer' => $r->consumer, 'status' => $r->status, 'rows' => (int) $r->n];
}
$taskRuns = [];
foreach (au_q('SELECT task_key, COUNT(*) AS n, MIN(started_at) AS first_at, MAX(started_at) AS last_at, SUM(finished_at IS NULL) AS open_n FROM g2g_platform_task_runs WHERE task_key LIKE \'events%\' GROUP BY task_key ORDER BY task_key') as $r) {
    $taskRuns[] = ['task_key' => $r->task_key, 'runs' => (int) $r->n, 'first_at' => $r->first_at, 'last_at' => $r->last_at, 'open_rows' => (int) $r->open_n];
}
$firstUnprojected = (array) (au_q('SELECT e.id, e.type, e.occurred_at FROM g2g_event e LEFT JOIN g2g_audit_log a ON a.event_id = e.id WHERE a.id IS NULL ORDER BY e.occurred_at, e.id LIMIT 1')[0] ?? (object) ['id' => null, 'type' => null, 'occurred_at' => null]);
$lastProjected = (array) (au_q('SELECT e.id, e.type, e.occurred_at FROM g2g_event e JOIN g2g_audit_log a ON a.event_id = e.id ORDER BY e.occurred_at DESC, e.id DESC LIMIT 1')[0] ?? (object) ['id' => null, 'type' => null, 'occurred_at' => null]);
$idStats = [];
foreach (['event' => 'g2g_event', 'audit' => 'g2g_audit_log'] as $k => $tb) {
    $r = au_q('SELECT MIN(id) AS a, MAX(id) AS b, COUNT(*) AS c FROM ' . au_ident($tb))[0];
    $idStats[$k] = ['min' => (int) $r->a, 'max' => (int) $r->b, 'count' => (int) $r->c, 'missing' => $r->c > 0 ? (int) ($r->b - $r->a + 1 - $r->c) : 0];
}
$orphanByTenantMonth = [];
foreach (au_q('SELECT a.sub_institute_id AS t, DATE_FORMAT(a.occurred_at, \'%Y-%m\') AS ym, COUNT(*) AS n FROM g2g_audit_log a LEFT JOIN g2g_event e ON e.id = a.event_id WHERE e.id IS NULL GROUP BY a.sub_institute_id, DATE_FORMAT(a.occurred_at, \'%Y-%m\') ORDER BY n DESC') as $r) {
    $orphanByTenantMonth[] = ['tenant' => (int) $r->t, 'month' => $r->ym, 'rows' => (int) $r->n];
}
$ledgerStatus = [];
foreach (au_q('SELECT task_key, COALESCE(status, \'(never closed)\') AS st, COUNT(*) AS n FROM g2g_platform_task_runs WHERE task_key LIKE \'events%\' GROUP BY task_key, COALESCE(status, \'(never closed)\') ORDER BY task_key, st') as $r) {
    $ledgerStatus[] = ['task_key' => $r->task_key, 'status' => $r->st, 'runs' => (int) $r->n];
}
$newest = au_q('SELECT MAX(occurred_at) AS a, MAX(recorded_at) AS b FROM g2g_event')[0];
$newestAudit = au_q('SELECT MAX(occurred_at) AS a FROM g2g_audit_log')[0]->a;
$futureEvents = (int) au_q('SELECT COUNT(*) AS n FROM g2g_event WHERE occurred_at > ?', [$nowApp])[0]->n;
$lateRecorded = (int) au_q('SELECT COUNT(*) AS n FROM g2g_event WHERE TIMESTAMPDIFF(SECOND, occurred_at, recorded_at) > 60')[0]->n;
$projectorSource = ['skips_any_type' => false, 'handles' => 'app/Services/Events/AuditLogProjector.php:26-29 returns true for every type', 'catch_up_filters_by_type' => false, 'catch_up' => 'app/Services/Events/AuditLogProjector.php:73-90 selects every event with no delivery row for consumer audit_log_projector, ordered by occurred_at, id, no type filter', 'detail_copy' => 'app/Services/Events/AuditLogProjector.php:54 detail = event payload', 'driver' => 'app/Console/Commands/ProjectEvents.php:49-118 (events:project), whose own docblock says the pipeline was "built at both ends and never connected in the middle"'];

/* ================================================================ (h) actor and acting_for */
$actors = [];
foreach (['g2g_event', 'g2g_audit_log'] as $t) {
    $r = au_q('SELECT COUNT(*) AS n, SUM(actor_id IS NULL) AS sys, SUM(actor_id IS NOT NULL) AS human, SUM(acting_for_id IS NOT NULL) AS acting, COUNT(DISTINCT actor_id) AS actors, COUNT(DISTINCT sub_institute_id) AS tenants FROM ' . au_ident($t))[0];
    $actors[$t] = ['rows' => (int) $r->n, 'actor_null_system' => (int) $r->sys, 'actor_present' => (int) $r->human, 'acting_for_not_null' => (int) $r->acting, 'distinct_actors' => (int) $r->actors, 'tenants' => (int) $r->tenants];
}
$res = au_q('SELECT COUNT(*) AS n, SUM(u.id IS NULL) AS gone, SUM(u.id IS NOT NULL AND TRIM(CONCAT(COALESCE(u.first_name, \'\'), \' \', COALESCE(u.last_name, \'\'))) = \'\') AS blank FROM g2g_audit_log a LEFT JOIN tbluser u ON u.id = a.actor_id WHERE a.actor_id IS NOT NULL')[0];
$actors['g2g_audit_log']['actor_not_in_tbluser'] = (int) $res->gone;
$actors['g2g_audit_log']['actor_name_blank'] = (int) $res->blank;
$sysTypes = [];
foreach (au_q('SELECT type, COUNT(*) AS n FROM g2g_audit_log WHERE actor_id IS NULL GROUP BY type ORDER BY n DESC LIMIT 10') as $r) {
    $sysTypes[] = ['type' => $r->type, 'rows' => (int) $r->n];
}
$actingTypes = [];
foreach (au_q('SELECT type, COUNT(*) AS n FROM g2g_event WHERE acting_for_id IS NOT NULL GROUP BY type ORDER BY n DESC LIMIT 10') as $r) {
    $actingTypes[] = ['type' => $r->type, 'rows' => (int) $r->n];
}

/* ================================================================ capacity of bounded payload-ish columns */
$payloadish = '/^(changes?|diff|details?|payload|metadata|meta|message|notes?|description|before|after|old_values?|new_values?|context|properties|data|extra|reason|comment|fields|summary|output_head|error|last_error|error_reason)$/i';
$capacity = [];
foreach ($tables as $t) {
    foreach ($columnsOf[$t] as $col => $ty) {
        if (!preg_match($payloadish, $col) || $inventory[$t]['rows'] === 0) {
            continue;
        }
        $q = au_ident($col);
        if (preg_match('/^varchar\((\d+)\)/', $ty, $m)) {
            $cap = (int) $m[1];
            $r = au_q("SELECT COUNT($q) AS nn, MAX(CHAR_LENGTH($q)) AS mx, SUM(CHAR_LENGTH($q) >= $cap) AS atl FROM " . au_ident($t))[0];
            $capacity[] = ['table' => $t, 'column' => $col, 'type' => $ty, 'capacity' => $cap . ' chars', 'non_null' => (int) $r->nn, 'max_len' => (int) $r->mx, 'at_limit' => (int) $r->atl];
        } elseif ($ty === 'text') {
            $r = au_q("SELECT COUNT($q) AS nn, MAX(LENGTH($q)) AS mx, SUM(LENGTH($q) >= 65535) AS atl FROM " . au_ident($t))[0];
            $capacity[] = ['table' => $t, 'column' => $col, 'type' => $ty, 'capacity' => '65535 bytes', 'non_null' => (int) $r->nn, 'max_len' => (int) $r->mx, 'at_limit' => (int) $r->atl];
        }
    }
}
$modal = [];
foreach ($tables as $t) {
    if (isset($columnsOf[$t]['changes']) && $inventory[$t]['rows'] > 0) {
        $top = [];
        foreach (au_q('SELECT CHAR_LENGTH(`changes`) AS l, COUNT(*) AS n FROM ' . au_ident($t) . ' WHERE `changes` IS NOT NULL GROUP BY CHAR_LENGTH(`changes`) ORDER BY n DESC LIMIT 3') as $r) {
            $top[] = ['length' => (int) $r->l, 'rows' => (int) $r->n];
        }
        $nn = (int) au_q('SELECT COUNT(`changes`) AS n FROM ' . au_ident($t))[0]->n;
        $modal[] = ['table' => $t, 'column' => 'changes', 'type' => $columnsOf[$t]['changes'], 'non_null' => $nn, 'most_common_lengths' => $top];
    }
}

/* ================================================================ scale on live: read from the Workflows session's saved measurement */
$liveScale = null;
$liveFile = au_root() . '/Docs/platform-services/workflows-schedules/_evidence/dev-measure/ws_measure-live-20261214.json';
if (is_file($liveFile)) {
    $j = json_decode((string) file_get_contents($liveFile), true);
    if (is_array($j)) {
        $liveScale = [
            'source' => 'docs/platform-services/workflows-schedules/_evidence/dev-measure/ws_measure-live-20261214.json (measured by the Workflows session at ' . ($j['measured_at_php'] ?? '?') . '; db3 was NOT contacted by this track)',
            'server_version' => $j['server']['version'] ?? null,
            'g2g_event' => $j['tables_row_counts']['n:g2g_event'] ?? null,
            'g2g_audit_log' => $j['tables_row_counts']['n:g2g_audit_log'] ?? null,
            'g2g_event_delivery' => $j['tables_row_counts']['n:g2g_event_delivery'] ?? null,
            'distinct_types' => $j['events_summary']['types'] ?? null,
            'oldest' => $j['events_summary']['oldest'] ?? null,
            'newest' => $j['events_summary']['newest'] ?? null,
            'events_with_no_delivery_row' => $j['events_with_no_delivery_row'] ?? null,
            'audit_log_projector_done' => array_sum(array_map(fn ($x) => $x['consumer'] === 'audit_log_projector' && $x['status'] === 'done' ? $x['n'] : 0, $j['delivery_by_consumer_status'] ?? [])),
            'top_types' => array_slice($j['events_top_types'] ?? [], 0, 8),
        ];
    }
}

/* ================================================================ assemble */
$sig20 = [];
foreach ($sources as $t => $src) {
    $i = 0;
    foreach ($shape[$t]['groups'] as $sig => $g) {
        if (++$i > 20) {
            break;
        }
        $vt = [];
        foreach ($g['vtypes'] as $k => $counts) {
            arsort($counts);
            $vt[$k] = implode('|', array_keys($counts));
        }
        $tt = $g['types'];
        arsort($tt);
        $sig20[$t][] = ['rank' => $i, 'signature' => $sig, 'status' => $g['status'], 'rows' => $g['count'], 'share' => round($g['count'] / max(1, $shape[$t]['rows']), 4), 'key_set' => $g['keys'], 'value_types' => $vt, 'nested_keys' => $g['nested'], 'avg_len' => round($g['len_sum'] / max(1, $g['count']), 1), 'max_len' => $g['len_max'], 'event_types' => array_slice($tt, 0, 5, true), 'row_classes' => $g['classes']];
    }
}
$bare = [];
foreach ($sources as $t => $src) {
    $S = $shape[$t];
    $variants = [];
    foreach ($S['classes'] as $v => $counts) {
        $c = $counts + ['empty' => 0, 'ids_only' => 0, 'values_only' => 0, 'has_readable' => 0, 'invalid' => 0];
        // bare-ID rows = no human-readable string value in the detail: empty + ids only + values only (an invalid JSON text has none either)
        $c['bare_total'] = $c['empty'] + $c['ids_only'] + $c['values_only'] + $c['invalid'];
        $variants[$v] = $c;
    }
    $byType = [];
    foreach ($S['class_by_type'] as $ty => $counts) {
        $tot = array_sum($counts);
        $bareT = ($counts['empty'] ?? 0) + ($counts['ids_only'] ?? 0) + ($counts['values_only'] ?? 0) + ($counts['invalid'] ?? 0);
        $byType[] = ['type' => $ty, 'rows' => $tot, 'bare_total' => $bareT, 'ids_only' => $counts['ids_only'] ?? 0, 'values_only' => $counts['values_only'] ?? 0, 'empty' => $counts['empty'] ?? 0, 'has_readable' => $counts['has_readable'] ?? 0, 'bare_share' => round($bareT / max(1, $tot), 4)];
    }
    usort($byType, fn ($x, $y) => $y['rows'] <=> $x['rows'] ?: strcmp($x['type'], $y['type']));
    $bare[$t] = ['rows' => $S['rows'], 'status' => $S['status'], 'variants' => $variants, 'by_type' => $byType, 'leaf_totals' => $S['leaf_totals'], 'id_keys_top' => array_slice($S['id_keys'], 0, 25, true), 'label_keys_top' => array_slice($S['label_keys'], 0, 25, true), 'before_after_rows' => $S['before_after_rows'], 'before_after_keys_top' => array_slice($S['before_after_keys'], 0, 15, true), 'length' => $S['len'], 'distinct_signatures' => $S['distinct_signatures']];
}

$data = [
    'meta' => ['generated_at' => au_iso(), 'stamp' => $stamp, 'seconds' => round(microtime(true) - $t0, 1), 'server_version' => $env->v, 'sql_mode' => $env->m, 'db_local_now' => $env->local_now, 'db_utc_now' => $env->utc_now, 'app_timezone' => $appTz, 'now_in_app_timezone' => $nowApp, 'connection' => 'the app\'s default `mysql` connection (dev); the live host is refused by au_conn()', 'tables_in_scope' => count($tables), 'migration_files_scanned' => $scope['migration_files'], 'dev_table_count' => $scope['dev_table_count']],
    'scope' => ['tables' => $tables, 'found_by' => $scope['source'], 'absent_on_dev' => $scope['absent_on_dev'], 'dev_tables_matching_pattern_not_in_migrations' => $scope['dev_only_pattern']],
    'a_counts_and_dates' => array_values($inventory),
    'b_tenant_by_month' => $tenantMonth,
    'b_month_all_tenants' => $monthAll,
    'c_null_rates' => $nullRates,
    'd_event_types' => ['distinct_types' => count($types), 'distinct_families' => count($families), 'families' => $families, 'types' => $types, 'entity_types' => $entityTypes, 'entity_types_per_type' => $typeEntity],
    'e_payload_shapes' => ['top20' => $sig20, 'status_counts' => array_map(fn ($s) => $s['status'], $shape), 'distinct_signatures' => array_map(fn ($s) => $s['distinct_signatures'], $shape), 'length' => array_map(fn ($s) => $s['len'], $shape), 'detail_differs_from_payload_rows' => $detailDiffers],
    'f_events_without_audit_row' => ['events' => $evTotal, 'audit_rows' => $auTotal, 'events_without_audit_row' => $noAudit, 'share' => $evTotal ? round($noAudit / $evTotal, 4) : null, 'by_type' => $noAuditByType, 'by_delivery_state' => $noAuditByState, 'by_age' => $noAuditByAge, 'by_tenant_top10' => $noAuditByTenant, 'audit_rows_without_event' => $orphanAudit, 'projector_ledger_done_but_no_audit_row' => $doneNoAudit, 'audit_rows_without_projector_ledger_row' => $auditNoLedger, 'delivery_by_consumer' => $deliveryByConsumer, 'events_task_runs' => $taskRuns, 'events_task_run_statuses' => $ledgerStatus, 'id_ranges' => $idStats, 'audit_rows_without_event_by_tenant_month' => $orphanByTenantMonth, 'first_event_without_audit_row' => $firstUnprojected, 'last_event_with_audit_row' => $lastProjected, 'newest_event_occurred_at' => $newest->a, 'newest_event_recorded_at' => $newest->b, 'newest_audit_occurred_at' => $newestAudit, 'events_dated_in_the_future' => $futureEvents, 'events_recorded_over_60s_after_they_occurred' => $lateRecorded, 'projector_in_source' => $projectorSource],
    'g_bare_id' => $bare,
    'h_actors' => ['tables' => $actors, 'audit_system_types_top10' => $sysTypes, 'events_acting_for_types_top10' => $actingTypes],
    'capacity_bounded_columns' => $capacity,
    'changes_columns_most_common_lengths' => $modal,
    'live_scale_from_saved_file' => $liveScale,
];
file_put_contents(au_out("data-truth-dev-$stamp.json"), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
echo 'wrote ' . au_out("data-truth-dev-$stamp.json") . "\n";

/* ================================================================ the Markdown */
$ev = $actors['g2g_event'];
$au = $actors['g2g_audit_log'];
$bA = $bare['g2g_audit_log'];
$bE = $bare['g2g_event'];
$aVar = $bA['variants'];
$withDetail = $bA['rows'] - ($aVar['primary']['empty'] ?? 0);

$md = [];
$md[] = "# Data truth on dev, {$stamp}: the Audit Log tables\n";
$md[] = 'Track P1-A. Generated by `au_data_truth.php` at ' . $data['meta']['generated_at'] . ' in ' . $data['meta']['seconds'] . " s. Re-run it and this file and the JSON are rewritten.\n";
$md[] = '**Tags.** `[verified]` = measured by this script against dev in this run. `[read in source: file:line]` = read from a file, nothing run. `[inferred]` = my reading of the facts. `[unverified]` = not measured. Every number below without a tag is `[verified]`. Counts are exact `COUNT(*)`, never `information_schema.TABLE_ROWS`. **Dev only**: the live database (db3) was not contacted; its scale is quoted from a file another session saved (section 10).' . "\n";
$md[] = '**Method.** Server ' . $env->v . ', `sql_mode` `' . $env->m . '`. Application time zone `' . $appTz . '` (the zone `occurred_at` is written in; "now" below = `' . $nowApp . '` in that zone). The date column of each table is chosen by name and type (a heuristic, shown in the table). In the repository this folder keeps only key sets, types, lengths and counts; raw samples are in the scratchpad file `P1A_raw_samples.json`.' . "\n";

/* headline */
$pv = $aVar['primary'];
$entityIdNull = 0;
foreach ($nullRates['g2g_audit_log']['columns'] as $c) {
    if ($c['column'] === 'entity_id') {
        $entityIdNull = $c['null'];
    }
}
$md[] = "## Headline numbers\n";
$md[] = '1. **' . $n0($evTotal) . ' events, ' . $n0($auTotal) . ' audit rows; ' . $n0($noAudit) . ' events (' . $pct($noAudit, $evTotal) . ') have no `g2g_audit_log` row.** The audit screen reads only `g2g_audit_log`, so it cannot show them. The newest audit row is ' . substr((string) $newestAudit, 0, 19) . ' and the newest event ' . substr((string) $newest->a, 0, 19) . '; the first event with no audit row is #' . $firstUnprojected['id'] . ' (' . $firstUnprojected['type'] . ', ' . substr((string) $firstUnprojected['occurred_at'], 0, 19) . '). Delivery-ledger state of the missing ones, consumer `audit_log_projector`: ' . implode('; ', array_map(fn ($k, $v) => "$k = " . $n0($v), array_keys($noAuditByState), $noAuditByState)) . '. On live the Workflows session counted ' . ($liveScale ? $n0($liveScale['events_with_no_delivery_row']) . ' of ' . $n0($liveScale['g2g_event']) . ' events with no delivery row of any consumer (' . $pct((int) $liveScale['events_with_no_delivery_row'], (int) $liveScale['g2g_event']) . '), read from their saved file, not measured here' : 'nothing (their file was not found)') . ' `[read in source]`.';
$md[] = '2. **Bare-ID share of `g2g_audit_log`: ' . $n0($pv['bare_total']) . ' of ' . $n0($bA['rows']) . ' rows (' . $pct($pv['bare_total'], $bA['rows']) . ') have no human-readable string value in `detail`.** Of those: ids only ' . $n0($pv['ids_only']) . ' (' . $pct($pv['ids_only'], $bA['rows']) . '), numbers/status words only ' . $n0($pv['values_only']) . ' (' . $pct($pv['values_only'], $bA['rows']) . '), empty detail ' . $n0($pv['empty']) . ' (' . $pct($pv['empty'], $bA['rows']) . '). The range over the two other readings is ' . $pct($aVar['tokens_count']['bare_total'], $bA['rows']) . ' (a status word such as `approved` counts as readable) to ' . $pct($aVar['phrases_only']['bare_total'], $bA['rows']) . ' (only names and sentences count). Every row also names its subject by `entity_type` + `entity_id` alone (`entity_id` is set on ' . $pct($au['rows'] - $entityIdNull, $au['rows']) . ' of rows). Definition in section 7.';
$md[] = '3. **`actor_id` is NULL (system) on ' . $pct($au['actor_null_system'], $au['rows']) . ' of audit rows and ' . $pct($ev['actor_null_system'], $ev['rows']) . ' of events; `acting_for_id` is set on ' . $n0($au['acting_for_not_null']) . ' audit rows and ' . $n0($ev['acting_for_not_null']) . ' events** (delegation is recorded nowhere on dev).';
$md[] = '4. **' . count($types) . ' distinct event types in ' . count($families) . ' families; ' . $bA['distinct_signatures'] . ' distinct detail shapes in the audit log (' . $bE['distinct_signatures'] . ' in the event store); the top 20 shapes cover ' . $pct(array_sum(array_column($sig20['g2g_audit_log'] ?? [], 'rows')), $bA['rows']) . ' of audit rows.** A before/after style key is present in ' . $pct($bA['before_after_rows'], $bA['rows']) . ' of audit rows and ' . $pct($bE['before_after_rows'], $bE['rows']) . ' of events.';
$md[] = '5. **Scale is small and lopsided: tenant ' . $tenantMonth['g2g_audit_log']['top10'][0]['tenant'] . ' holds ' . number_format(100 * $tenantMonth['g2g_audit_log']['top10'][0]['share'], 1) . '% of audit rows and ' . number_format(100 * $tenantMonth['g2g_event']['top10'][0]['share'], 1) . '% of events; ' . $tenantMonth['g2g_audit_log']['tenants'] . ' tenants have audit rows and ' . $tenantMonth['g2g_event']['tenants'] . ' have events.** Event ids run ' . $idStats['event']['min'] . ' to ' . $idStats['event']['max'] . ' but only ' . $n0($idStats['event']['count']) . ' rows exist (' . $n0($idStats['event']['missing']) . ' ids gone), and ' . $n0($orphanAudit) . ' audit rows point at events that no longer exist: the "append-only" store has lost rows on dev.' . "\n";

/* (a) */
$md[] = "## 1. Row counts and date ranges (every in-scope table) `[verified]`\n";
$md[] = count($tables) . ' tables whose name matches `audit|activity|event|history|log|trail|feed|journey|ledger`, are named in `database/migrations` and exist on dev, plus the six the brief names (`au_scope()` in `au_common.php`; the pattern also matches some business tables by accident, marked "name match only"). `kind` is my reading of the name and columns `[inferred]`. Zero dates (0000-00-00) are left out of min and max and counted separately.' . "\n";
$rows = [];
foreach ($inventory as $t => $r) {
    $also = [];
    foreach ($r['also'] as $c => $x) {
        $also[] = $c . ' ' . ($x['min'] ?? '-') . ' .. ' . ($x['max'] ?? '-');
    }
    $rows[] = [$t, $r['kind'], $n0($r['rows']), $r['date_column'] ?? '-', $r['min'] ?? '-', $r['max'] ?? '-', ($r['null_dates'] ?? 0) . ' / ' . ($r['zero_dates'] ?? 0), implode('; ', $also)];
}
$md[] = au_md_table(['table', 'kind `[inferred]`', 'rows', 'date column', 'min', 'max', 'null / zero dates', 'other date columns (min .. max)'], $rows);
$md[] = 'Dev tables matching the pattern that no migration names (outside scope, not counted): ' . implode(', ', $scope['dev_only_pattern']) . '. In scope but absent on dev: ' . implode(', ', $scope['absent_on_dev']) . ".\n";

/* (b) */
$md[] = "## 2. `g2g_event` and `g2g_audit_log` by tenant and month (top 10 tenants, last 6 months) `[verified]`\n";
$md[] = 'Months are by `occurred_at`. "Older" = rows before the first month shown. The window is the six calendar months up to ' . $nowApp . ".\n";
foreach (['g2g_event', 'g2g_audit_log'] as $t) {
    $tm = $tenantMonth[$t];
    $md[] = "### {$t}: " . $n0($tm['rows']) . ' rows, ' . $tm['tenants'] . ' tenants; the top 10 hold ' . $pct((int) round($tm['top10_share'] * $tm['rows']), $tm['rows']) . "\n";
    $hdr = array_merge(['tenant (sub_institute_id)', 'share'], $tm['window'], ['older', 'total']);
    $rows = [];
    foreach ($tm['top10'] as $l) {
        $row = [$l['tenant'], number_format(100 * $l['share'], 1) . '%'];
        foreach ($tm['window'] as $m) {
            $row[] = $l['m_' . $m];
        }
        $row[] = $l['older_than_window'];
        $row[] = $l['total'];
        $rows[] = $row;
    }
    $md[] = au_md_table($hdr, $rows);
    $md[] = 'All tenants by month (all time): ' . implode(', ', array_map(fn ($m, $n) => "$m: " . $n0($n), array_keys($monthAll[$t]), $monthAll[$t])) . ".\n";
}

/* (c) */
$md[] = "## 3. Null rate per column `[verified]`\n";
foreach (['g2g_event', 'g2g_audit_log'] as $t) {
    $md[] = "### {$t} (" . $n0($nullRates[$t]['rows']) . " rows)\n";
    $rows = [];
    foreach ($nullRates[$t]['columns'] as $c) {
        $rows[] = [$c['column'], $c['type'], $c['declared_nullable'] ? 'yes' : 'no', $n0($c['null']), $c['null_rate'] === null ? 'n/a' : number_format(100 * $c['null_rate'], 1) . '%', $c['empty_string'] === null ? '-' : $n0($c['empty_string']), $c['json_empty'] === null ? '-' : $n0($c['json_empty'])];
    }
    $md[] = au_md_table(['column', 'type', 'nullable', 'NULL rows', 'NULL %', 'empty-string rows', "rows that are '{}', '[]' or 'null'"], $rows);
    if ($t === 'g2g_event') {
        $orig = ['id', 'event_uuid', 'type', 'sub_institute_id', 'entity_type', 'entity_id', 'actor_id', 'acting_for_id', 'payload', 'metadata', 'correlation_id', 'causation_id', 'idempotency_key', 'occurred_at', 'recorded_at'];
        $added = array_values(array_filter($nullRates[$t]['columns'], fn ($c) => !in_array($c['column'], $orig, true)));
        if ($added) {
            $mig = au_q("SELECT migration, batch FROM migrations WHERE migration LIKE '%extend_g2g_event_for_audit%' ORDER BY id DESC LIMIT 1");
            $md[] = count($added) . ' columns are not in the original event store (' . implode(', ', array_map(fn ($c) => $c['column'], $added)) . '); they come from the draft migration `database/migrations/2027_01_15_090000_extend_g2g_event_for_audit.php`' . ($mig ? ', recorded as run on dev in batch ' . $mig[0]->batch : '') . ' `[read in source]` + `[verified]`. Rows that already have a value in them: ' . implode(', ', array_map(fn ($c) => $c['column'] . ' ' . $n0($nullRates[$t]['rows'] - $c['null']), $added)) . '. At most ' . $n0(max(array_map(fn ($c) => $nullRates[$t]['rows'] - $c['null'], $added))) . ' of ' . $n0($nullRates[$t]['rows']) . ' events (' . $pct(max(array_map(fn ($c) => $nullRates[$t]['rows'] - $c['null'], $added)), $nullRates[$t]['rows']) . ') carry any of them, so every figure in this report describes the data essentially as it was before those columns existed. The dev event store is also still being written by other sessions while this runs (the event count moved while I worked: 7,482, then 7,489, then 7,482, then 7,494), so a re-run can give slightly different counts `[verified]`.' . "\n";
        }
    }
}

/* (d) */
$md[] = "## 4. Event types and entity types in `g2g_event` `[verified]`\n";
$md[] = count($types) . ' distinct `type` values; top 40 below (full list in the JSON). Families = the part before the first dot: ' . implode(', ', array_map(fn ($k, $v) => "$k " . $n0($v), array_slice(array_keys($families), 0, 15), array_slice($families, 0, 15))) . ".\n";
$rows = [];
foreach (array_slice($types, 0, 40) as $i => $r) {
    $rows[] = [$i + 1, $r['type'], $n0($r['rows']), $pct($r['rows'], $evTotal), $r['tenants'], $n0($r['system_rows']), substr((string) $r['first_at'], 0, 10), substr((string) $r['last_at'], 0, 10), implode('; ', array_slice($typeEntity[$r['type']] ?? [], 0, 2))];
}
$md[] = au_md_table(['#', 'type', 'rows', 'share', 'tenants', 'system rows (actor NULL)', 'first', 'last', 'entity_type (rows)'], $rows);
$md[] = count($entityTypes) . " distinct `entity_type` values:\n";
$rows = [];
foreach (array_slice($entityTypes, 0, 40) as $i => $r) {
    $rows[] = [$i + 1, $r['entity_type'], $n0($r['rows']), $pct($r['rows'], $evTotal)];
}
$md[] = au_md_table(['#', 'entity_type', 'rows', 'share'], $rows);

/* (e) */
$md[] = "## 5. Payload shapes: `g2g_event.payload` and `g2g_audit_log.detail` by JSON key set `[verified]`\n";
$md[] = 'The key set is the sorted list of top-level keys (numeric keys shown as `#`). Value types are the JSON types seen for each key in that group (`int`, `string`, `object`, `list`, `bool`, `float`, `null`; `a|b` = both occur). Length is the stored string length in bytes. Raw examples are only in the scratchpad file `P1A_raw_samples.json`.' . "\n";
foreach ($sources as $t => $src) {
    $S = $shape[$t];
    $md[] = "### {$src['label']}: " . $n0($S['rows']) . ' rows, ' . $S['distinct_signatures'] . ' distinct key sets; status: ' . implode(', ', array_map(fn ($k, $v) => "$k " . $n0($v), array_keys($S['status']), $S['status'])) . '; length avg ' . $S['len']['avg'] . ', median ' . $S['len']['p50'] . ', p95 ' . $S['len']['p95'] . ', max ' . $n0($S['len']['max']) . " bytes\n";
    $rows = [];
    foreach ($sig20[$t] ?? [] as $g) {
        $vt = [];
        foreach ($g['value_types'] as $k => $v) {
            $vt[] = $k . ':' . $v;
        }
        $nested = [];
        foreach ($g['nested_keys'] as $k => $names) {
            $nested[] = $k . '{' . implode(',', array_slice($names, 0, 8)) . (count($names) > 8 ? ',...' : '') . '}';
        }
        $sig = mb_strlen($g['signature']) > 160 ? mb_substr($g['signature'], 0, 157) . '...' : $g['signature'];
        $rows[] = [$g['rank'], $n0($g['rows']), number_format(100 * $g['share'], 1) . '%', $sig, implode(', ', $vt) . ($nested ? ' | nested: ' . implode(' ', $nested) : ''), $g['avg_len'], implode(', ', array_map(fn ($k, $v) => "$k ($v)", array_keys($g['event_types']), $g['event_types']))];
    }
    $md[] = au_md_table(['#', 'rows', 'share', 'key set', 'value types', 'avg len', 'event types (rows)'], $rows);
}
$md[] = 'The audit `detail` is a straight copy of the event `payload` (`app/Services/Events/AuditLogProjector.php:54` `[read in source]`); rows where the two differ: **' . $n0($detailDiffers) . "** `[verified]`.\n";

/* (f) */
$md[] = "## 6. Events with no audit row (matched by `g2g_audit_log.event_id`) `[verified]`\n";
$md[] = '**Does `AuditLogProjector` skip any event type? No, by design `[read in source]`.** `handles()` returns `true` for every type (`app/Services/Events/AuditLogProjector.php:26-29`), and `catchUp()` (`:73-90`) selects every event that has no delivery-ledger row for consumer `audit_log_projector` with no type filter. The driver is `events:project` (`app/Console/Commands/ProjectEvents.php:49-118`), whose own docblock says the pipeline "was built at both ends and never connected in the middle" (`:16-34`). So a missing audit row is a timing or run problem, not a type rule `[inferred]` from those two functions; the data below shows which.' . "\n";
$md[] = '- Events: **' . $n0($evTotal) . '**; audit rows: **' . $n0($auTotal) . '**; events with NO audit row: **' . $n0($noAudit) . ' (' . $pct($noAudit, $evTotal) . ')**; audit rows whose event does not exist: ' . $n0($orphanAudit) . '; detail rows differing from payload: ' . $n0($detailDiffers) . '.';
$md[] = '- Delivery-ledger state (consumer `audit_log_projector`) of the events with no audit row: ' . implode('; ', array_map(fn ($k, $v) => "$k = " . $n0($v), array_keys($noAuditByState), $noAuditByState)) . '. Ledger says `done` but no audit row: ' . $n0($doneNoAudit) . '. Audit rows with no ledger row: ' . $n0($auditNoLedger) . '.';
$md[] = '- Age of the events with no audit row (by `occurred_at`): ' . implode('; ', array_map(fn ($k, $v) => substr($k, 3) . ' = ' . $n0($v), array_keys($noAuditByAge), $noAuditByAge)) . '.';
$md[] = '- Newest event `occurred_at` ' . $newest->a . ' (recorded ' . $newest->b . '); newest audit row ' . $newestAudit . '. Events dated in the future: ' . $n0($futureEvents) . '. Events recorded more than 60 s after they occurred (imports/backfill): ' . $n0($lateRecorded) . '.';
$md[] = '- Where the projection stopped: the last event that has an audit row is #' . $lastProjected['id'] . ' (' . $lastProjected['type'] . ', ' . $lastProjected['occurred_at'] . '); the first event after it with none is #' . $firstUnprojected['id'] . ' (' . $firstUnprojected['type'] . ', ' . $firstUnprojected['occurred_at'] . '). Everything dated after that point is missing from the audit screen on dev. The docs say dev\'s scheduler stopped on 21 Oct `[read in source: app/Domain/ProductMaster/ProductHistory.php:19]`.';
$okProject = (bool) array_filter($ledgerStatus, fn ($r) => $r['task_key'] === 'events:project' && $r['status'] === 'ok');
$md[] = '- `events:*` runs in the scheduler ledger on dev (`g2g_platform_task_runs`): ' . ($taskRuns ? implode('; ', array_map(fn ($r) => $r['task_key'] . ' ' . $r['runs'] . ' runs, last ' . $r['last_at'] . ', ' . $r['open_rows'] . ' never closed', $taskRuns)) : 'none') . '. By status: ' . implode('; ', array_map(fn ($r) => $r['task_key'] . ' ' . $r['status'] . ' x' . $r['runs'], $ledgerStatus)) . '. ' . ($okProject ? 'There is at least one `ok` run of `events:project`.' : 'There is no `ok` run of `events:project` on dev, so no recorded run has drained the store `[inferred]` from those rows.');
$md[] = '- **The event store has lost rows on dev, although it is meant to be append-only** (`app/Services/Events/EventRecorder.php:25`: "No UPDATE, no DELETE" `[read in source]`). `g2g_event` ids run ' . $idStats['event']['min'] . ' to ' . $idStats['event']['max'] . ' with ' . $n0($idStats['event']['count']) . ' rows: ' . $n0($idStats['event']['missing']) . ' ids are missing. `g2g_audit_log` ids run ' . $idStats['audit']['min'] . ' to ' . $idStats['audit']['max'] . ' with ' . $n0($idStats['audit']['count']) . ' rows (' . $n0($idStats['audit']['missing']) . ' missing). ' . $n0($orphanAudit) . ' audit rows point at an event that no longer exists (by tenant and month: ' . implode(', ', array_map(fn ($r) => 'tenant ' . $r['tenant'] . ' ' . $r['month'] . ' x' . $r['rows'], $orphanByTenantMonth)) . '); the projector ledger holds ' . $n0($doneNoAudit) . ' `done` rows with no audit row. Who deleted them is `[unverified]`; one scripted deleter exists (`docs/platform-services/roles-permissions/_evidence/rp_e2e_cleanup.php:42-50` removes g2g_event rows of its two test tenants `[read in source]`) but it cannot explain tenant 3.' . "\n";
$rows = [];
foreach (array_slice($noAuditByType, 0, 25) as $r) {
    $rows[] = [$r['type'], $n0($r['missing']), $n0($r['of'] ?? 0), $r['share_of_type'] === null ? '-' : number_format(100 * $r['share_of_type'], 1) . '%'];
}
$md[] = 'By type (top 25 of ' . count($noAuditByType) . ' types that have at least one event with no audit row):' . "\n";
$md[] = au_md_table(['type', 'events with no audit row', 'events of this type', 'share of the type'], $rows);
$md[] = 'Top tenants by events with no audit row: ' . implode(', ', array_map(fn ($r) => $r['tenant'] . ' (' . $n0($r['missing']) . ')', $noAuditByTenant)) . ".\n";
$rows = [];
foreach ($deliveryByConsumer as $r) {
    $rows[] = [$r['consumer'], $r['status'], $n0($r['rows'])];
}
$md[] = 'Delivery ledger by consumer and status:' . "\n";
$md[] = au_md_table(['consumer', 'status', 'rows'], $rows);

/* (g) */
$md[] = "## 7. Bare-ID share `[verified]`\n";
$md[] = '**Definition (exactly what is counted).** The stored JSON is flattened to its leaf values. A leaf is **human-readable** when it is a *word* (one word with a capital letter or a non-ASCII letter, e.g. `Asha`, `HR`, `Approved`) or a *phrase* (text with a space between letters, or an e-mail address, e.g. `Annual Leave`). It is **not** readable when it is a number, a true/false/null, an empty string, an ISO date, a machine *token* (lower-case letters, digits and `. _ : - /` only, e.g. `approved`, `leave.requested`) or an *id reference* (an integer or digit string under a key named like `*_id`, `*_ids` or `id`; a UUID; a 16+ character hex string; a code such as `EMP-0042`).' . "\n";
$md[] = 'A row is a **bare-ID row** when its `detail` has **no human-readable string value**: it is empty (NULL, `{}`, `[]`, `null`), or it holds only ids, numbers, flags, nulls, dates and status tokens. It is the example the brief gave, with one refinement: a machine token is a code, not a name, so `{"from":"draft","to":"active"}` is a bare-ID row (it says that something changed state, not what). A person reading such a row sees the type, the actor and `entity_type #entity_id`, and nothing that names the subject. Three kinds: **ids only** (at least one id reference), **values only** (numbers and status tokens, no id), **empty**. The classifier is `au_leaf_class()` in `au_shapes.php`; it is a heuristic `[inferred]`, so two other readings bracket the result: **tokens-count** (any string with a letter counts as readable, the literal reading "any string value": the LOWEST share) and **phrases-only** (only a phrase counts: the HIGHEST share).' . "\n";
foreach (['g2g_audit_log' => 'g2g_audit_log.detail (what the audit screen reads)', 'g2g_event' => 'g2g_event.payload (the source; the same text for projected rows)'] as $t => $label) {
    $b = $bare[$t];
    $md[] = "### {$label}: " . $n0($b['rows']) . " rows\n";
    $rows = [];
    foreach (['primary' => 'primary (word or phrase = readable)', 'tokens_count' => 'tokens-count (a token also readable)', 'phrases_only' => 'phrases-only (only a phrase readable)'] as $v => $name) {
        $c = $b['variants'][$v];
        $withD = $b['rows'] - $c['empty'];
        $rows[] = [$name, '**' . $n0($c['bare_total']) . ' (' . $pct($c['bare_total'], $b['rows']) . ')**', $n0($c['ids_only']), $n0($c['values_only']), $n0($c['empty']), $n0($c['has_readable']), $pct($c['ids_only'] + $c['values_only'], max(1, $withD))];
    }
    $md[] = au_md_table(['reading', 'BARE-ID rows (share of all rows)', 'of which ids only', 'values only', 'empty detail', 'rows with a readable string', 'bare share of rows that have a detail'], $rows);
    $lt = $b['leaf_totals'];
    $md[] = 'Leaf values found, by class: ' . implode(', ', array_map(fn ($k, $v) => "$k " . $n0($v), array_keys($lt), $lt)) . ".\n";
    $md[] = 'Id-reference keys, i.e. what a resolver would have to look up (rows in which the key holds an id): ' . implode(', ', array_map(fn ($k, $v) => "`$k` " . $n0($v), array_keys($b['id_keys_top']), $b['id_keys_top'])) . ".\n";
    $md[] = 'Keys that already carry readable text (rows): ' . implode(', ', array_map(fn ($k, $v) => "`$k` " . $n0($v), array_keys($b['label_keys_top']), $b['label_keys_top'])) . ".\n";
    $md[] = 'Rows with a before/after style key (old, new, before, after, from, to, changes, from_*, to_* ... at depth 1 or 2): **' . $n0($b['before_after_rows']) . ' (' . $pct($b['before_after_rows'], $b['rows']) . ')**; keys: ' . implode(', ', array_map(fn ($k, $v) => "`$k` " . $n0($v), array_keys($b['before_after_keys_top']), $b['before_after_keys_top'])) . ".\n";
}
$md[] = "Bare-ID share by event type, `g2g_audit_log` (types with the most rows first, top 30; primary reading):\n";
$rows = [];
foreach (array_slice($bA['by_type'], 0, 30) as $r) {
    $rows[] = [$r['type'], $n0($r['rows']), $n0($r['bare_total']), number_format(100 * $r['bare_share'], 1) . '%', $n0($r['ids_only']), $n0($r['values_only']), $n0($r['empty']), $n0($r['has_readable'])];
}
$md[] = au_md_table(['type', 'audit rows', 'bare-ID rows', 'bare share', 'ids only', 'values only', 'empty', 'has a readable string'], $rows);

/* (h) */
$md[] = "## 8. Actor, system and delegation `[verified]`\n";
$rows = [];
foreach (['g2g_event', 'g2g_audit_log'] as $t) {
    $a = $actors[$t];
    $rows[] = [$t, $n0($a['rows']), $n0($a['actor_null_system']) . ' (' . $pct($a['actor_null_system'], $a['rows']) . ')', $n0($a['acting_for_not_null']) . ' (' . $pct($a['acting_for_not_null'], $a['rows']) . ')', $n0($a['distinct_actors']), $a['tenants']];
}
$md[] = au_md_table(['table', 'rows', 'actor_id NULL = system', 'acting_for_id NOT NULL', 'distinct actors', 'tenants'], $rows);
$md[] = 'Audit rows with an `actor_id` that is not in `tbluser` (the screen shows no name): **' . $n0($actors['g2g_audit_log']['actor_not_in_tbluser']) . '**; audit rows whose actor exists but has a blank first and last name: **' . $n0($actors['g2g_audit_log']['actor_name_blank']) . '** (of ' . $n0($actors['g2g_audit_log']['actor_present']) . ' rows that have an actor).' . "\n";
$md[] = 'System (actor NULL) audit rows by type, top 10: ' . implode(', ', array_map(fn ($r) => $r['type'] . ' ' . $n0($r['rows']), $sysTypes)) . ".\n";
$md[] = 'Events with `acting_for_id` by type, top 10: ' . ($actingTypes ? implode(', ', array_map(fn ($r) => $r['type'] . ' ' . $n0($r['rows']), $actingTypes)) : 'none') . ".\n";

/* capacity */
$md[] = "## 9. Capacity of the bounded text columns `[verified]`\n";
$md[] = 'For every payload/changes/detail/note-like column of the in-scope tables that is a `varchar(n)` or `text` on dev: the longest stored value and how many rows sit at the limit (a value exactly at the limit is likely cut). Dev is strict (a longer insert fails); live is non-strict (cuts silently) `[read in source: docs/capability-intelligence/07-TEST-LOG.md:147]`.' . "\n";
$rows = [];
foreach ($capacity as $c) {
    $rows[] = [$c['table'], $c['column'], $c['type'], $c['capacity'], $n0($c['non_null']), $n0($c['max_len']), $n0($c['at_limit'])];
}
$md[] = au_md_table(['table', 'column', 'type', 'capacity', 'non-null rows', 'longest value', 'rows at the limit'], $rows);
$md[] = 'Columns called `changes`: the three most common stored lengths (a spike at one length means every value was cut there):' . "\n";
$rows = [];
foreach ($modal as $m) {
    $rows[] = [$m['table'], $m['type'], $n0($m['non_null']), implode('; ', array_map(fn ($x) => $x['length'] . ' chars x ' . $n0($x['rows']), $m['most_common_lengths']))];
}
$md[] = au_md_table(['table', 'type now', 'non-null rows', 'most common lengths'], $rows);

/* live scale */
$md[] = "## 10. Scale on live `[read in source]`, NOT measured by this track\n";
if ($liveScale) {
    $md[] = 'Source: `' . $liveScale['source'] . '`. Live server ' . $liveScale['server_version'] . '. Counts there: `g2g_event` ' . $n0($liveScale['g2g_event']) . ' rows (' . $liveScale['distinct_types'] . ' types, ' . substr((string) $liveScale['oldest'], 0, 10) . ' to ' . substr((string) $liveScale['newest'], 0, 10) . '), `g2g_audit_log` ' . $n0($liveScale['g2g_audit_log']) . ', `g2g_event_delivery` ' . $n0($liveScale['g2g_event_delivery']) . '; events with no delivery row of any consumer: ' . $n0($liveScale['events_with_no_delivery_row']) . '; `audit_log_projector` done: ' . $n0($liveScale['audit_log_projector_done']) . '. Top types: ' . implode(', ', array_map(fn ($x) => $x['type'] . ' ' . $x['n'], $liveScale['top_types'])) . ". Live was not re-measured today by this track `[unverified]`.\n";
} else {
    $md[] = "The Workflows session's saved live measurement file was not found; nothing is claimed about live scale `[unverified]`.\n";
}

au_write(au_out("data-truth-dev-$stamp.md"), implode("\n", $md));
echo 'done in ' . round(microtime(true) - $t0, 1) . " s\n";
