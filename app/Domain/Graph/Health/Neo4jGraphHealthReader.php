<?php

declare(strict_types=1);

namespace App\Domain\Graph\Health;

use App\Services\Graph\GraphSchema;
use App\Services\Neo4jService;
use InvalidArgumentException;
use Throwable;

/**
 * Epic 6 — a full rewrite, not a port, of `hpbrain_backend`'s
 * `App\Domain\Graph\Health\Neo4jGraphHealthReader`.
 *
 * G2G's existing Neo4j commands (`g2g:graph-reconcile`, `g2g:graph-backfill`,
 * `g2g:graph-drain`, `g2g:graph-catch-up`, `g2g:graph-backfill-org-structure`
 * — the full set in `app/Console/Commands/`) solve SYNC DRIFT: do the SQL
 * row counts and the Neo4j node counts agree. None of them detect graph
 * QUALITY problems (an orphaned node with zero edges, two nodes that are
 * really the same entity, a node missing a relationship its own table
 * implies it should have) — there is no existing orphan/duplicate-detection
 * logic in this repo to extend from, unlike K-12. This class is that
 * detection reader, built fresh.
 *
 * Grounded in `GraphSchema`'s real model, not EB's:
 *   - every match is `(n:G2gNode:<Label>)`, never a bare label — same reason
 *     `GraphModuleBrowser` does this (an older, untagged pipeline writes the
 *     same label names with no `:G2gNode` tag).
 *   - the tenant property is `sub_institute_id`, not EB's `tenantId`.
 *   - nodes are identified by `uid` (`GraphSchema::key()`), not Neo4j's
 *     internal id.
 *   - `expectedRelationshipsFromSchema()` seeds `GraphHealthMonitor`'s
 *     "missing relationship" check from `GraphSchema::edges()` — the real,
 *     join-table-driven N:M edges — rather than guessing. Deliberately NOT
 *     seeded from `GraphSchema::nodes()`'s per-node `relationships` entries
 *     too: most of those are NULLABLE foreign keys (a CEO has no
 *     `REPORTS_TO`, a person with no job title has no `HOLDS_JOBROLE`), and
 *     treating a nullable FK as "expected" would flood every health scan
 *     with false positives for data that is correctly absent. Within
 *     `edges()` itself, only entries declaring BOTH ends as a plain label
 *     (no `resolver` on either side) are used — several entries declare a
 *     `from` label but leave `to` null because the target needs resolver
 *     logic with its own documented null/ambiguous case (e.g.
 *     `competency_kasba_item`: "skipped entirely when item_id IS NULL
 *     (label-only state)"), and that is exactly the same false-positive risk
 *     a nullable FK carries. The surviving subset is closer to "if this
 *     join-table row exists, the edge must exist" — still a heuristic, not
 *     a certainty, exactly as honest as EB's own simplistic version.
 *
 * NOTE, surfaced rather than hidden: no label `GraphSchema::nodes()` declares
 * carries a projected `confidence`, `updated_at`/`verified_at`, or
 * `evidence`/`provenance`/`source_document_id` property today (confirmed by
 * reading every `properties` map in that class). This reader does not
 * fabricate those fields — it simply omits them — which means
 * `GraphQualityScorer`'s `freshness` and `evidence_availability` dimensions
 * will score low for every G2G node until a future card actually projects
 * them. That is a real, documented finding this epic surfaces, not a bug in
 * this reader.
 *
 * Enterprise Brain's 4 cross-reference labels (`EbSignal`/`EbEvidence`/
 * `EbReasoningStep`/`EbEntityMapping`) are deliberately NOT scanned here —
 * they are not part of the trigger/outbox-fed 48-table universe
 * `GraphSchema::nodes()`/`edges()` describe (see `GraphSchema::crossReferenceLabels()`'s
 * own docblock), and this reader's `expected_relationships` seed and
 * duplicate-detection shape are grounded in that universe specifically.
 */
final class Neo4jGraphHealthReader
{
    public const MAX_SCAN_LIMIT = 2000;

    public function __construct(
        private readonly ?Neo4jService $neo4j = null,
    ) {}

    /**
     * Fetch a bounded, tenant-scoped graph snapshot from Neo4j, shaped into
     * the plain `{id, label, name, product, ...}` arrays `GraphHealthMonitor`
     * and `GraphQualityScorer` already expect.
     *
     * @param  array<string, mixed>  $options
     * @return array{
     *     source: string,
     *     neo4j_available: bool,
     *     scan_status: string,
     *     nodes: array<int, array<string, mixed>>,
     *     edges: array<int, array<string, mixed>>,
     *     pagination: array{offset: int, limit: int, has_more: bool},
     *     error?: string
     * }
     */
    public function fetchSnapshot(?int $tenantId, array $options = []): array
    {
        $offset = max(0, (int) ($options['offset'] ?? 0));
        $limit = max(1, min(self::MAX_SCAN_LIMIT, (int) ($options['limit'] ?? 500)));
        $family = isset($options['family']) && is_string($options['family']) && $options['family'] !== ''
            ? $options['family']
            : null;

        if ($family !== null && ! in_array($family, GraphSchema::families(), true)) {
            throw new InvalidArgumentException(sprintf('Unknown GraphSchema family "%s".', $family));
        }

        if ($family === GraphSchema::FAMILY_ENTERPRISE_BRAIN) {
            throw new InvalidArgumentException(
                'The enterprise_brain family is not scanned by graph health — it is not trigger/outbox-fed, '
                . 'see GraphSchema::crossReferenceLabels() and this class\'s own docblock.'
            );
        }

        $crossReferenceLabels = array_keys(GraphSchema::crossReferenceLabels());
        $labels = $family !== null ? GraphSchema::labelsForFamily($family) : GraphSchema::labels();
        $labels = array_values(array_diff($labels, $crossReferenceLabels));

        if ($this->neo4j === null || $labels === []) {
            return [
                'source' => 'neo4j',
                'neo4j_available' => false,
                'scan_status' => 'unavailable',
                'nodes' => [],
                'edges' => [],
                'pagination' => ['offset' => $offset, 'limit' => $limit, 'has_more' => false],
            ];
        }

        try {
            [$nodes, $hasMore] = $this->fetchNodes($labels, $tenantId, $offset, $limit);
            $edges = $nodes === [] ? [] : $this->fetchEdges($nodes, $tenantId);

            $scanStatus = $nodes === [] ? 'empty' : ($hasMore ? 'partial' : 'complete');

            return [
                'source' => 'neo4j',
                'neo4j_available' => true,
                'scan_status' => $scanStatus,
                'nodes' => $nodes,
                'edges' => $edges,
                'pagination' => ['offset' => $offset, 'limit' => $limit, 'has_more' => $hasMore],
            ];
        } catch (Throwable) {
            // Never leak which Bolt endpoint or query failed — same rule
            // `Neo4jTargetGuard`'s own docblock states, and the same thing
            // GraphModuleBrowser::search()'s pre-existing `$exception->getMessage()`
            // leak gets wrong (deliberately not copied here).
            return [
                'source' => 'neo4j',
                'neo4j_available' => false,
                'scan_status' => 'unavailable',
                'nodes' => [],
                'edges' => [],
                'pagination' => ['offset' => $offset, 'limit' => $limit, 'has_more' => false],
                'error' => 'neo4j_query_failed',
            ];
        }
    }

    /**
     * `GraphHealthMonitor::findMissingRelationships()`'s `expected_relationships`
     * seed, built from `GraphSchema::edges()` — see class docblock for why
     * `nodes()`'s own nullable per-row relationships are excluded.
     *
     * @return array<string, array<int, string>> label => expected outgoing relationship types
     */
    public static function expectedRelationshipsFromSchema(): array
    {
        $map = [];

        foreach (GraphSchema::edges() as $definition) {
            $fromLabel = $definition['from']['label'] ?? null;
            $toLabel = $definition['to']['label'] ?? null;

            // Only a FULLY declared edge (both ends a plain label, no resolver
            // involved on either side) is a safe "expected" seed. Several edges()
            // entries declare `from` but leave `to` null precisely because the
            // target needs resolver logic with a documented null/ambiguous case —
            // e.g. `competency_kasba_item`'s own comment: "skipped entirely when
            // item_id IS NULL (label-only state)". Treating that as "every
            // Competency must have a HAS_KASBA_ITEM edge" would flag a perfectly
            // valid label-only Competency as unhealthy. Requiring both ends keeps
            // this seed to the unambiguous N:M edges only.
            if ($fromLabel === null || $toLabel === null) {
                continue;
            }

            $map[$fromLabel][$definition['type']] = true;
        }

        return array_map(static fn (array $types): array => array_keys($types), $map);
    }

    /**
     * @param  list<string>  $labels
     * @return array{0: array<int, array<string, mixed>>, 1: bool}
     */
    private function fetchNodes(array $labels, ?int $tenantId, int $offset, int $limit): array
    {
        $parts = [];

        foreach ($labels as $label) {
            GraphSchema::assertLabel($label);
            $parts[] = sprintf(
                'MATCH (n:G2gNode:%s) WHERE ($tenantId IS NULL OR n.sub_institute_id = $tenantId) RETURN n',
                $label
            );
        }

        $cypher = 'CALL { ' . implode(' UNION ALL ', $parts) . ' } '
            . 'WITH n ORDER BY n.uid '
            . 'SKIP $offset LIMIT $fetchLimit '
            . 'RETURN id(n) AS nId, labels(n) AS nLabels, n AS nProps';

        $result = $this->neo4j->run($cypher, [
            'tenantId' => $tenantId,
            'offset' => $offset,
            'fetchLimit' => $limit + 1,
        ]);

        $nodes = [];
        $hasMore = false;

        foreach ($result ?? [] as $row) {
            if (count($nodes) >= $limit) {
                $hasMore = true;
                break;
            }

            $nodes[] = $this->shapeNode($row->get('nLabels'), $row->get('nProps'));
        }

        return [$nodes, $hasMore];
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @return array<int, array<string, mixed>>
     */
    private function fetchEdges(array $nodes, ?int $tenantId): array
    {
        $nodeUids = array_values(array_unique(array_map(static fn (array $n): string => (string) $n['id'], $nodes)));

        if ($nodeUids === []) {
            return [];
        }

        $cypher = 'MATCH (a:G2gNode)-[r]->(b:G2gNode) '
            . 'WHERE a.uid IN $nodeUids AND b.uid IN $nodeUids '
            . 'AND ($tenantId IS NULL OR a.sub_institute_id = $tenantId) '
            . 'AND ($tenantId IS NULL OR b.sub_institute_id = $tenantId) '
            . 'RETURN a.uid AS source_id, b.uid AS target_id, type(r) AS type, labels(a) AS sourceLabels '
            . 'LIMIT $edgeLimit';

        $result = $this->neo4j->run($cypher, [
            'nodeUids' => $nodeUids,
            'tenantId' => $tenantId,
            'edgeLimit' => self::MAX_SCAN_LIMIT,
        ]);

        $edges = [];

        foreach ($result ?? [] as $row) {
            $sourceLabel = $this->primaryLabel($row->get('sourceLabels'));

            $edges[] = [
                'source_id' => (string) $row->get('source_id'),
                'target_id' => (string) $row->get('target_id'),
                'type' => (string) $row->get('type'),
                'product' => GraphSchema::knowsLabel($sourceLabel) ? GraphSchema::family($sourceLabel) : 'default',
            ];
        }

        return $edges;
    }

    /** @return array<string, mixed> */
    private function shapeNode(mixed $labels, mixed $properties): array
    {
        $props = $this->propsToArray($properties);
        $label = $this->primaryLabel($labels);
        $uid = (string) ($props['uid'] ?? '');

        return [
            'id' => $uid,
            'label' => $label,
            'name' => $this->displayName($props, $label, $uid),
            // G2G has no cross-product "product" concept the way EB does — GraphSchema's
            // own family taxonomy is the natural equivalent grouping axis, so
            // GraphHealthDashboardService's existing per-"product" grouping (unmodified,
            // see that class) groups by family for free.
            'product' => GraphSchema::knowsLabel($label) ? GraphSchema::family($label) : 'default',
        ];
    }

    private function displayName(array $properties, string $label, string $fallback): string
    {
        foreach (['name', 'title', 'subject', 'displayLabel'] as $property) {
            $value = $properties[$property] ?? null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return $label . ' #' . $fallback;
    }

    private function primaryLabel(mixed $labels): string
    {
        $list = [];

        foreach ((array) $labels as $label) {
            $list[] = (string) $label;
        }

        $domain = array_values(array_filter($list, static fn (string $l): bool => $l !== 'G2gNode'));

        return $domain[0] ?? ($list[0] ?? 'Node');
    }

    private function propsToArray(mixed $properties): array
    {
        if (is_object($properties) && method_exists($properties, 'getProperties')) {
            $inner = $properties->getProperties();

            return method_exists($inner, 'toArray') ? $inner->toArray() : (array) $inner;
        }

        if (is_object($properties) && method_exists($properties, 'toArray')) {
            return $properties->toArray();
        }

        return is_array($properties) ? $properties : [];
    }
}
