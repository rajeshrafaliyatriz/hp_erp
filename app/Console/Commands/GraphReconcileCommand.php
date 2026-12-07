<?php

namespace App\Console\Commands;

use App\Services\Graph\CypherRunner;
use App\Services\Graph\GraphSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only. Compares SQL active-row counts against Neo4j `:G2gNode`
 * node/relationship counts, by `source_table` — never writes to either
 * database. This is the count-only first pass; a full per-entity (missing
 * vs. orphaned `uid`) diff is further work, not attempted here, and this
 * command says so explicitly rather than implying it already checked.
 */
class GraphReconcileCommand extends Command
{
    protected $signature = 'g2g:graph-reconcile
                            {--table= : Limit to one source_table}
                            {--tenant= : Also break node (and from-declared edge) counts down for one sub_institute_id}
                            {--format=table : table|json}';

    protected $description = 'Read-only: compare SQL active-row counts against Neo4j :G2gNode counts, by source_table';

    public function handle(CypherRunner $cypher): int
    {
        $asOf = now()->toIso8601String();
        $tableFilter = $this->option('table');
        $tenant = $this->option('tenant') !== null ? (int) $this->option('tenant') : null;

        $nodeRows = [];
        foreach (GraphSchema::nodes() as $table => $def) {
            if ($tableFilter !== null && $tableFilter !== $table) {
                continue;
            }
            $nodeRows[] = $this->reconcileNode($table, $def, $cypher, $tenant);
        }

        $edgeRows = [];
        foreach (GraphSchema::edges() as $table => $def) {
            if ($tableFilter !== null && $tableFilter !== $table) {
                continue;
            }
            $edgeRows[] = $this->reconcileEdge($table, $cypher, $tenant);
        }

        $fkRows = $tableFilter === null ? $this->reconcileFkRelationshipTypes($cypher) : [];
        $outbox = $this->outboxHealth();
        $missingLabels = $tableFilter === null ? $this->missingLabels($cypher) : [];
        $unmapped = $tableFilter === null ? $this->unmappedRecords($cypher) : [];

        if ($this->option('format') === 'json') {
            $this->line(json_encode([
                'as_of' => $asOf, 'tenant_filter' => $tenant, 'nodes' => $nodeRows, 'edges' => $edgeRows,
                'fk_relationship_types' => $fkRows, 'outbox' => $outbox,
                'missing_labels' => $missingLabels, 'unmapped_records' => $unmapped,
            ], JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->info("G2G Knowledge Graph reconciliation — as of {$asOf} (counts only; verified, not an entity-level diff)" . ($tenant !== null ? " — tenant filter: {$tenant}" : ''));

        $this->line("\nNodes (SQL active rows vs Neo4j :G2gNode count, matched by source_table):");
        $this->table(array_filter(['source_table', 'label', 'sql_count', 'neo4j_count', 'diff', 'coverage', $tenant !== null ? 'tenant' : null, 'note']), array_map(
            fn ($r) => array_filter([$r['table'], $r['label'], $r['sql'] ?? 'n/a', $r['neo4j'] ?? 'n/a', $r['diff'] ?? 'n/a', $r['coverage'] !== null ? "{$r['coverage']}%" : 'n/a', $tenant !== null ? $r['tenant'] : null, $r['note']], fn ($v) => $v !== null),
            $nodeRows
        ));

        $this->line("\nEdges (SQL rows vs Neo4j relationship count, matched by source_table property — exact, since every edge-table write stamps it):");
        $this->table(array_filter(['source_table', 'type', 'sql_count', 'neo4j_count', 'diff', $tenant !== null ? 'tenant' : null, 'note']), array_map(
            fn ($r) => array_filter([$r['table'], $r['type'], $r['sql'], $r['neo4j'], $r['diff'], $tenant !== null ? $r['tenant'] : null, $r['note']], fn ($v) => $v !== null),
            $edgeRows
        ));

        if ($fkRows !== []) {
            $this->line("\nFK-driven relationship types (doc §5.2 — these edges carry NO source_table/source_pk, so the Neo4j count is a GLOBAL aggregate across every contributing table, not independently verifiable per table. Treat as an ESTIMATE, not a verified per-table count.):");
            $this->table(['relationship_type', 'contributing_tables', 'sql_expected_total', 'neo4j_actual_total'], array_map(
                fn ($r) => [$r['type'], implode(', ', $r['tables']), $r['sql_expected'], $r['neo4j_actual']],
                $fkRows
            ));
        }

        $this->line("\nOutbox health (g2g_graph_outbox, SQL-side only):");
        $this->table(['status', 'count'], array_map(fn ($s, $c) => [$s, $c], array_keys($outbox['by_status']), array_values($outbox['by_status'])));
        $this->line("Oldest pending row: " . ($outbox['oldest_pending_age_seconds'] !== null ? "{$outbox['oldest_pending_age_seconds']}s ago" : 'none pending'));

        if ($missingLabels !== []) {
            $this->line("\nMissing labels (declared in GraphSchema, SQL has rows, but ZERO Neo4j nodes of this label exist at all — not even unstamped/legacy ones):");
            $this->table(['label', 'sql_expected_total'], array_map(fn ($r) => [$r['label'], $r['sql_expected']], $missingLabels));
        }

        if ($unmapped !== []) {
            $this->warn("\nUnmapped records: :G2gNode(s) in Neo4j whose source_table is NOT one of the 48 tables GraphSchema knows about:");
            $this->table(['source_table (unrecognized)', 'count'], array_map(fn ($r) => [$r['source_table'], $r['count']], $unmapped));
        }

        $this->renderSummary($nodeRows, $edgeRows);

        return self::SUCCESS;
    }

    private function reconcileNode(string $table, array $def, CypherRunner $cypher, ?int $tenant): array
    {
        if ($def['enriches'] !== null) {
            return [
                'table' => $table, 'label' => $def['label'], 'sql' => null, 'neo4j' => null, 'diff' => null, 'coverage' => null,
                'note' => 'enrichment table — contributes properties to a node OWNED by another table; it has no node identity of its own, so no count applies here',
                'tenant' => null,
            ];
        }

        $hasTenantColumn = Schema::hasColumn($table, 'sub_institute_id');

        $sqlQuery = DB::table($table);
        if (Schema::hasColumn($table, 'deleted_at')) {
            $sqlQuery->whereNull('deleted_at');
        }
        $cypherParams = ['table' => $table];
        if ($tenant !== null && $hasTenantColumn) {
            $sqlQuery->where('sub_institute_id', $tenant);
            $cypherParams['tenant'] = $tenant;
        }
        $sqlCount = $sqlQuery->count();

        $cypherQuery = $tenant !== null && $hasTenantColumn
            ? 'MATCH (n:G2gNode {source_table: $table, sub_institute_id: $tenant}) RETURN count(n) AS c'
            : 'MATCH (n:G2gNode {source_table: $table}) RETURN count(n) AS c';
        $rows = $cypher->query($cypherQuery, $cypherParams);
        $neo4jCount = (int) ($rows[0]['c'] ?? 0);

        $diff = $sqlCount - $neo4jCount;
        $coverage = $sqlCount > 0 ? round(min($neo4jCount, $sqlCount) / $sqlCount * 100, 1) : ($neo4jCount === 0 ? 100.0 : null);

        return [
            'table' => $table, 'label' => $def['label'], 'sql' => $sqlCount, 'neo4j' => $neo4jCount, 'diff' => $diff, 'coverage' => $coverage,
            'tenant' => $tenant !== null ? ($hasTenantColumn ? $tenant : 'n/a — table has no sub_institute_id column') : null,
            'note' => match (true) {
                $diff > 0 => "{$diff} SQL row(s) have no matching :G2gNode — likely missing (never synced, or sync failed)",
                $diff < 0 => (-$diff) . ' more :G2gNode(s) than active SQL rows — likely stale/orphaned (deleted in SQL but not yet drained, or produced by the untracked initial backfill before current SQL state)',
                default => 'counts match',
            },
        ];
    }

    private function reconcileEdge(string $table, CypherRunner $cypher, ?int $tenant): array
    {
        $def = GraphSchema::edges()[$table];
        $hasTenantColumn = Schema::hasColumn($table, 'sub_institute_id');

        $sqlQuery = DB::table($table);
        if ($def['soft_delete'] && Schema::hasColumn($table, 'deleted_at')) {
            $sqlQuery->whereNull('deleted_at');
        }
        if ($tenant !== null && $hasTenantColumn) {
            $sqlQuery->where('sub_institute_id', $tenant);
        }
        $sqlCount = $sqlQuery->count();

        $tenantSupported = $tenant !== null && $def['from'] !== null;
        $cypherQuery = $tenantSupported
            ? 'MATCH (a)-[r {source_table: $table}]->() WHERE a.sub_institute_id = $tenant RETURN count(r) AS c'
            : 'MATCH ()-[r {source_table: $table}]->() RETURN count(r) AS c';
        $rows = $cypher->query($cypherQuery, $tenantSupported ? ['table' => $table, 'tenant' => $tenant] : ['table' => $table]);
        $neo4jCount = (int) ($rows[0]['c'] ?? 0);
        $diff = $sqlCount - $neo4jCount;

        return [
            'table' => $table, 'type' => $def['type'], 'sql' => $sqlCount, 'neo4j' => $neo4jCount, 'diff' => $diff,
            'tenant' => $tenant !== null ? ($tenantSupported ? $tenant : "n/a — {$table} has no fixed 'from' node declared (resolver-based), tenant-wise Neo4j count not safely measurable") : null,
            'note' => match (true) {
                $diff > 0 => "{$diff} SQL row(s) have no matching relationship instance",
                $diff < 0 => (-$diff) . ' more relationship instance(s) than SQL rows — likely stale (not yet drained after a SQL delete)',
                default => 'counts match',
            },
        ];
    }

    /**
     * Doc §4 labels with SQL rows expecting at least one node, but ZERO
     * nodes of that label exist in Neo4j at all — checked by LABEL, not
     * source_table, so this catches a label that's entirely missing even
     * via the legacy unstamped pipeline, not just missing the new
     * G2gNode-era tracking metadata.
     */
    private function missingLabels(CypherRunner $cypher): array
    {
        $sqlByLabel = [];
        foreach (GraphSchema::nodes() as $table => $def) {
            if ($def['enriches'] !== null) {
                continue;
            }
            $query = DB::table($table);
            if (Schema::hasColumn($table, 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
            $sqlByLabel[$def['label']] = ($sqlByLabel[$def['label']] ?? 0) + $query->count();
        }

        $out = [];
        foreach ($sqlByLabel as $label => $sqlExpected) {
            if ($sqlExpected === 0) {
                continue;
            }
            $rows = $cypher->query("MATCH (n:G2gNode:{$label}) RETURN count(n) AS c", ['label' => $label]);
            if ((int) ($rows[0]['c'] ?? 0) === 0) {
                $out[] = ['label' => $label, 'sql_expected' => $sqlExpected];
            }
        }

        return $out;
    }

    /**
     * :G2gNode records whose source_table is not one of the 48 tables
     * GraphSchema declares — either a table removed from the model without
     * cleaning up its nodes, or (more concerning) something writing
     * :G2gNode outside this engine entirely.
     */
    private function unmappedRecords(CypherRunner $cypher): array
    {
        $known = array_keys(array_merge(GraphSchema::nodes(), GraphSchema::edges()));

        $rows = $cypher->query(
            'MATCH (n:G2gNode) WHERE NOT n.source_table IN $known RETURN n.source_table AS source_table, count(n) AS c',
            ['known' => $known]
        );

        // A real Neo4j MATCH with no matches returns zero rows, not a
        // zero-count row — but FakeCypherRunner's default response for an
        // unconfigured query key is [['c' => 0]], which would otherwise
        // show up here as a meaningless "0 unmapped records" entry. Filter
        // defensively either way.
        return array_values(array_filter(array_map(
            fn ($r) => ['source_table' => $r['source_table'] ?? '(null)', 'count' => (int) ($r['c'] ?? 0)],
            $rows
        ), fn ($r) => $r['count'] > 0));
    }

    /**
     * FK-column-driven relationships (doc §5.2) are not individually
     * stamped with source_table/source_pk — only edge-JOIN-table writes are
     * (doc §5.1). So a relationship TYPE like BELONGS_TO_ORG, written by
     * three different node tables (Department/Person/JobRole), can only be
     * counted in Neo4j as one global total; this is reported as an
     * estimate, explicitly not attributed back to any one contributing
     * table, rather than silently implying a precision the data doesn't
     * support.
     */
    private function reconcileFkRelationshipTypes(CypherRunner $cypher): array
    {
        $byType = [];

        foreach (GraphSchema::nodes() as $table => $def) {
            foreach ($def['relationships'] as $rel) {
                $byType[$rel['type']]['tables'][] = $table;
                $byType[$rel['type']]['fk_column'][$table] = $rel['fk_column'];
            }
        }

        $out = [];
        foreach ($byType as $type => $info) {
            $sqlExpected = 0;
            foreach ($info['tables'] as $table) {
                $hasSoftDelete = Schema::hasColumn($table, 'deleted_at');
                $query = DB::table($table)->whereNotNull($info['fk_column'][$table]);
                if ($hasSoftDelete) {
                    $query->whereNull('deleted_at');
                }
                $sqlExpected += $query->count();
            }

            $rows = $cypher->query("MATCH ()-[r:{$type}]->() RETURN count(r) AS c", ['type' => $type]);
            $neo4jActual = (int) ($rows[0]['c'] ?? 0);

            $out[] = ['type' => $type, 'tables' => $info['tables'], 'sql_expected' => $sqlExpected, 'neo4j_actual' => $neo4jActual];
        }

        return $out;
    }

    private function outboxHealth(): array
    {
        $byStatus = DB::table('g2g_graph_outbox')
            ->selectRaw('status, COUNT(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status')
            ->all();

        foreach (['pending', 'processing', 'done', 'failed', 'dead_letter'] as $status) {
            $byStatus[$status] ??= 0;
        }

        $oldestPending = DB::table('g2g_graph_outbox')->where('status', 'pending')->min('created_at');

        return [
            'by_status' => $byStatus,
            // abs(): found via a live read-only check against production —
            // Carbon's diffInSeconds() is signed by direction of comparison
            // in this version, and a naive now()->diffInSeconds($past) came
            // back negative. "How long ago" must always read as positive.
            'oldest_pending_age_seconds' => $oldestPending !== null ? abs(now()->diffInSeconds($oldestPending)) : null,
        ];
    }

    private function renderSummary(array $nodeRows, array $edgeRows): void
    {
        $comparable = array_filter($nodeRows, fn ($r) => $r['sql'] !== null);
        $totalSql = array_sum(array_column($comparable, 'sql'));
        $totalNeo4j = array_sum(array_column($comparable, 'neo4j'));

        $this->line("\nSummary:");
        $this->line("  Node tables compared: " . count($comparable) . ' of ' . count($nodeRows) . ' (the rest are enrichment-only — see note column)');
        $this->line("  Total SQL active rows across compared node tables: {$totalSql}");
        $this->line("  Total Neo4j :G2gNode count across the SAME tables (by source_table): {$totalNeo4j}");
        $this->line('  Overall node coverage: ' . ($totalSql > 0 ? round(min($totalNeo4j, $totalSql) / $totalSql * 100, 1) . '%' : 'n/a'));
        $this->line('  Edge tables compared: ' . count($edgeRows) . ' (exact — every edge write is stamped with source_table/source_pk)');
        $this->warn("  LIMITATION: matching counts do not prove entity-level correctness or freshness. These are aggregate counts, not an entity-level diff — a table showing 'counts match' could still have N wrong rows and N missing rows cancelling out, and a node that exists can still hold stale properties from before its last real SQL change. A full per-uid diff and a per-property freshness check are both further work, not attempted here.");
    }
}
