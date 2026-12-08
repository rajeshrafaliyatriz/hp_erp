<?php

namespace App\Console\Commands;

use App\Services\Graph\CypherRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reverses the Enterprise Brain cross-reference sync — ONLY what it wrote,
 * identified by a compound, multi-signal ownership match on the data
 * itself, never by inferring ownership from proximity to an `eb:` node or
 * from a single property that could in principle be wrong.
 *
 * SAFE BY DEFAULT: without `--execute`, this ONLY previews — it runs
 * read-only `MATCH...RETURN count(...)` queries and writes nothing to
 * Neo4j or MySQL. `--execute` additionally requires `--confirm` (two
 * separate flags, not one) before any `DELETE`/`DETACH DELETE` runs — a
 * speed bump against an accidental invocation, not a substitute for the
 * human approval this command should only ever be run under.
 *
 * ── THE OWNERSHIP MATCH, AND WHY FOUR CONDITIONS, NOT ONE ──────────────────
 *
 * A node/relationship is only ever treated as "ours" when ALL of these hold:
 *   1. `:G2gNode` label (nodes only — scopes to the canonical tagged
 *      universe at all, never a legacy untagged node).
 *   2. `source_product = 'enterprise_brain'`.
 *   3. `source_table` is exactly one of the 4 known touchpoints.
 *   4. `source_schema_version = 'hpbrain-v1'` (nodes) — the adapter's own
 *      declared version; a future schema version would need its own,
 *      explicitly reviewed rollback, not an accidental match here.
 *   5. (nodes only) `uid` starts with `eb:` — the product-scoped uid
 *      prefix, independent of the 4 properties above.
 * No pre-existing G2G node/relationship has ever had any of these
 * properties set (confirmed: `source_product`/`source_schema_version` are
 * written ONLY by `G2gGraphProjector::upsertCrossReferenceNode()`/
 * `upsertCrossReferenceEdge()` — grepped the whole codebase for any other
 * writer, found none) — so this cannot match anything this integration did
 * not itself create.
 *
 * ── KNOWN LIMITATIONS (documented, not solved here) ────────────────────────
 *   - Rolls back EVERYTHING this integration has EVER synced, not just the
 *     most recent `--execute` run — there is no per-run marker. Running
 *     `--execute` again afterward resyncs from scratch (every write is
 *     idempotent `MERGE`), it does not "redo" a specific prior run.
 *   - Relationship deletion runs BEFORE node deletion, deliberately: a
 *     relationship this integration owns but whose OTHER endpoint is a
 *     pre-existing `g2g:` node must be removed without ever touching that
 *     node — `DELETE r` (not `DETACH DELETE`) guarantees that. Node
 *     deletion then uses `DETACH DELETE` only because, by that point, the
 *     only relationships left touching an `eb:` node are other `eb:`-to-
 *     `eb:` ones this same filter already owns.
 *   - Does not touch `eb_crossref_sync_state` (MySQL) — run
 *     `g2g:eb-crossref-sync` --reconcile or truncate that table separately
 *     if a full reset (not just a Neo4j rollback) is wanted.
 */
class EbCrossRefRollbackCommand extends Command
{
    private const TOUCHPOINTS = ['hpbrain_signals', 'hpbrain_evidence', 'hpbrain_reasoning_steps', 'hpbrain_entity_mappings'];

    private const SCHEMA_VERSION = 'hpbrain-v1';

    protected $signature = 'g2g:eb-crossref-rollback
                            {--execute : Actually delete. Without this, only previews what would be deleted.}
                            {--confirm : Required together with --execute — a second, explicit flag, not implied by the first.}';

    protected $description = 'Reverses the Enterprise Brain cross-reference sync (preview by default; --execute --confirm both required to actually delete).';

    public function handle(CypherRunner $cypher): int
    {
        $execute = (bool) $this->option('execute');
        $confirm = (bool) $this->option('confirm');

        $this->preview($cypher);

        if (! $execute) {
            $this->warn('Preview only — nothing was deleted. Pass --execute --confirm (both) to actually roll back.');

            return self::SUCCESS;
        }

        if (! $confirm) {
            $this->error('--execute alone is not enough — pass --confirm too. This is deliberate: there is no accidental path to deletion.');

            return self::FAILURE;
        }

        return $this->rollback($cypher);
    }

    private function nodeFilter(): string
    {
        return 'n.source_product = $product AND n.source_table IN $tables AND n.source_schema_version = $version AND n.uid STARTS WITH $prefix';
    }

    private function edgeFilter(): string
    {
        return 'r.source_product = $product AND r.source_table IN $tables';
    }

    private function params(): array
    {
        return ['product' => 'enterprise_brain', 'tables' => self::TOUCHPOINTS, 'version' => self::SCHEMA_VERSION, 'prefix' => 'eb:'];
    }

    private function preview(CypherRunner $cypher): void
    {
        $this->info('=== PREVIEW: nodes matching the full ownership filter, by label ===');

        $nodeRows = $cypher->query(
            'MATCH (n:G2gNode) WHERE ' . $this->nodeFilter() . ' RETURN labels(n) AS l, count(n) AS c',
            $this->params()
        );

        $totalNodes = 0;

        foreach ($nodeRows as $row) {
            $labels = array_values(array_diff((array) ($row['l'] ?? []), ['G2gNode']));
            $count = (int) ($row['c'] ?? 0);
            $totalNodes += $count;
            $this->line('  ' . ($labels === [] ? '(none)' : implode(':', $labels)) . ' = ' . $count);
        }

        $this->line('  TOTAL nodes = ' . $totalNodes);

        $this->info('=== PREVIEW: relationships matching the ownership filter, by type ===');

        $edgeRows = $cypher->query(
            'MATCH ()-[r]->() WHERE ' . $this->edgeFilter() . ' RETURN type(r) AS t, count(r) AS c',
            $this->params()
        );

        $totalEdges = 0;

        foreach ($edgeRows as $row) {
            $count = (int) ($row['c'] ?? 0);
            $totalEdges += $count;
            $this->line('  ' . ($row['t'] ?? '(unknown)') . ' = ' . $count);
        }

        $this->line('  TOTAL relationships = ' . $totalEdges);
    }

    private function rollback(CypherRunner $cypher): int
    {
        $this->info('Deleting owned relationships first (never touches a node) ...');
        $cypher->run('MATCH ()-[r]->() WHERE ' . $this->edgeFilter() . ' DELETE r', $this->params());

        $this->info('Deleting owned nodes (DETACH, but only eb:-to-eb: edges remain by this point) ...');
        $cypher->run('MATCH (n:G2gNode) WHERE ' . $this->nodeFilter() . ' DETACH DELETE n', $this->params());

        $this->info('Rollback complete. eb_crossref_sync_state was NOT touched — see this command\'s own docblock.');
        $this->warn('Verify with: php artisan g2g:eb-crossref-rollback (no flags) — should now show 0 nodes, 0 relationships.');

        return self::SUCCESS;
    }
}
