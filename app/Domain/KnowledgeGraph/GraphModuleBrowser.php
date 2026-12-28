<?php

namespace App\Domain\KnowledgeGraph;

use App\Domain\AI\Support\SchemaCache;
use App\Services\Graph\GraphSchema;
use App\Services\Neo4jService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Browses the live, canonical Neo4j graph for G2G's Knowledge Graph screens.
 * The Centralized Explorer (AI & Intelligence) and the Decentralized Module
 * Graphs (Platform Services) both call this same engine — one backend for
 * both screens.
 *
 * Every Cypher match here targets `:G2gNode:<Label>` specifically, never a
 * bare label. This is deliberate: a separate, older pipeline
 * (`App\Services\Events\Neo4jProjector`, driven by `g2g_event`) writes
 * untagged nodes with the same label names but no `:G2gNode` tag, no `uid`,
 * and no `sub_institute_id` — confirmed live (e.g. 510 untagged `:JobRole`
 * nodes alongside the canonical, fully-synced ones). Matching `:G2gNode`
 * explicitly keeps this entire surface immune to that duplication by
 * construction, rather than by filtering it out after the fact.
 *
 * Ported from the K-12 LMS+PAL reference implementation
 * (`next_lms_erp\app\Domain\KnowledgeGraph\GraphModuleBrowser`), deliberately
 * leaner: no menu-tree walking, no per-submodule rights resolver. G2G's
 * module/family split is `GraphSchema`'s own static 6-family taxonomy (an
 * authoritative model, not a live menu tree), and rights-gating happens once
 * at the route level via the existing `platformright:` middleware rather
 * than per-query here.
 *
 * Nodes are matched by `uid` — a real, stable business key every `:G2gNode`
 * carries (doc §3.1) — rather than Neo4j's internal `id()`, which isn't
 * stable across a graph rebuild. This is an improvement over the reference,
 * which matches by internal id.
 */
class GraphModuleBrowser
{
    // Public so App\Services\GraphIntelligence\GraphIntelligenceService's
    // new /api/ai/v1 endpoints can validate against the SAME cap this class
    // already enforces internally, rather than duplicating the number.
    public const MAX_SEARCH_LIMIT = 100;

    public const MAX_PATH_DEPTH = 6;

    private const MAX_PATH_NODES = 60;

    private const MAX_RELATIONSHIP_LIMIT = 100;

    // Caps the "how many relationships does this node have" count at a fixed
    // traversal cost instead of leaving it unbounded. A hub/supernode (this
    // graph has nodes with tens of thousands of edges) made that count scan
    // every single one of them before answering; this stops the scan the
    // moment it has counted this many and reports the count as "capped" (the
    // UI then shows e.g. "1000+") rather than pretending it's exact. Nothing
    // about what's stored or traversable changes — only how far the COUNT
    // itself is willing to walk before giving up on an exact number.
    private const MAX_RELATIONSHIP_COUNT_CAP = 1000;

    // Short-lived response cache for the two read paths the Knowledge Graph
    // UI hits hardest: the initial graph sample (graph()/graphForLabels(),
    // every family/label switch) and a node's own detail (every click,
    // including "Expand all"'s burst of calls). Real-time writes land via
    // the outbox/Neo4jProjector pipeline, never through this read path, so a
    // short TTL here only controls how fresh the BROWSER's view is — it
    // never delays or drops a single stored relationship. Backed by
    // whatever `CACHE_DRIVER` the app is configured with (file today; swaps
    // to Redis automatically if that's enabled later, no code change here).
    private const GRAPH_CACHE_TTL = 30;

    private const NODE_DETAIL_CACHE_TTL = 20;

    public function __construct(private readonly Neo4jService $neo4j, private readonly SchemaCache $schema)
    {
    }

    /**
     * Runs $compute and caches a SUCCESSFUL result under $key for $ttl
     * seconds. A result marked `unavailable` (a Neo4j outage) is deliberately
     * never cached — freezing a transient failure into "no data" for the
     * whole TTL window would be worse than the extra round trip.
     */
    private function cached(string $key, int $ttl, callable $compute): array
    {
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $result = $compute();

        if (empty($result['unavailable'])) {
            Cache::put($key, $result, $ttl);
        }

        return $result;
    }

    /** The 6 GraphSchema families, each with how many labels it covers. */
    public function modules(): array
    {
        $modules = [];

        foreach (GraphSchema::families() as $family) {
            $modules[] = [
                'key' => $family,
                'label' => $this->humanize($family),
                'label_count' => count(GraphSchema::labelsForFamily($family)),
            ];
        }

        return $modules;
    }

    /**
     * The labels in one family, each with a live, tenant-scoped node count.
     *
     * `unavailable => true` when Neo4j itself couldn't be reached — distinct
     * from a family with zero labels or labels that all genuinely have no
     * nodes yet, which return `unavailable => false` with real zeros. Before
     * this, a Neo4j outage and "nothing here" were indistinguishable: every
     * label silently showed `node_count: 0` either way.
     */
    public function submodules(string $family, ?int $tenantId): array
    {
        $labels = GraphSchema::labelsForFamily($family);

        if ($labels === []) {
            return ['submodules' => [], 'unavailable' => false];
        }

        $countsResult = $this->liveCounts($labels, $tenantId);

        if ($countsResult['unavailable']) {
            return ['submodules' => [], 'unavailable' => true, 'error' => $countsResult['error']];
        }

        $counts = $countsResult['counts'];

        $submodules = [];

        foreach ($labels as $label) {
            $submodules[] = [
                'key' => $label,
                'label' => $this->humanize($label),
                'node_count' => $counts[$label] ?? 0,
            ];
        }

        usort(
            $submodules,
            fn (array $a, array $b) => $b['node_count'] <=> $a['node_count'] ?: strcmp($a['label'], $b['label'])
        );

        return ['submodules' => $submodules, 'unavailable' => false];
    }

    /** The real connected subgraph for an entire family (all its labels combined). */
    public function graphForFamily(string $family, ?int $tenantId, int $sampleSizePerLabel = 12, int $limit = 300, int $perNodeLimit = 10): array
    {
        $labels = GraphSchema::labelsForFamily($family);

        if ($labels === []) {
            return ['family' => $family, 'label' => $this->humanize($family), 'labels' => [], 'nodes' => [], 'edges' => []];
        }

        $result = $this->graphForLabels($labels, $tenantId, $sampleSizePerLabel, $limit, $perNodeLimit);

        return array_merge(['family' => $family, 'label' => $this->humanize($family)], $result);
    }

    /**
     * A connected sample across several labels at once: a batch of real
     * nodes from EACH label, then every relationship those nodes actually
     * carry to each other or to anything else — same honesty rule as
     * graph(): nothing invented, nothing filtered by relationship type.
     *
     * Expansion is restricted to stay WITHIN this label set when more than
     * one label is requested (not a filter on relationship type — on where
     * the other end lands). This keeps a family's view about that family's
     * own real structure rather than wandering into an unrelated family
     * through a hub node. A single-label request (graph()'s own case)
     * deliberately does not apply this restriction — there, a connection to
     * a DIFFERENT label is the point.
     */
    public function graphForLabels(array $labels, ?int $tenantId, int $sampleSizePerLabel = 12, int $limit = 300, int $perNodeLimit = 10): array
    {
        $cacheKey = sprintf(
            'kg:graph-labels:%s:t%s:s%d:l%d:p%d',
            implode(',', $labels),
            $tenantId ?? 'all',
            $sampleSizePerLabel,
            $limit,
            $perNodeLimit
        );

        return $this->cached($cacheKey, self::GRAPH_CACHE_TTL, function () use ($labels, $tenantId, $sampleSizePerLabel, $limit, $perNodeLimit) {
            $parts = [];

            foreach ($labels as $label) {
                GraphSchema::assertLabel($label);
                $parts[] = sprintf(
                    'MATCH (n:G2gNode:%s) '
                    . 'WHERE ($tenantId IS NULL OR n.sub_institute_id = $tenantId) '
                    . 'WITH n LIMIT $sampleSizePerLabel RETURN n',
                    $label
                );
            }

            if ($parts === []) {
                return ['labels' => $labels, 'nodes' => [], 'edges' => []];
            }

            $targetFilterConditions = ['($tenantId IS NULL OR m.sub_institute_id = $tenantId)'];

            if (count($labels) > 1) {
                $targetFilterConditions[] = 'any(l IN labels(m) WHERE l IN $labels)';
            }

            $targetFilter = 'WHERE ' . implode(' AND ', $targetFilterConditions) . ' ';

            $cypher = 'CALL { ' . implode(' UNION ', $parts) . ' } '
                . 'WITH n '
                . 'CALL { '
                . '  WITH n '
                . '  OPTIONAL MATCH (n)-[r]-(m:G2gNode) ' . $targetFilter
                . '  RETURN r, m '
                . '  LIMIT $perNodeLimit '
                . '} '
                . 'RETURN id(n) AS nId, labels(n) AS nLabels, n AS nProps, '
                . '       id(r) AS rId, type(r) AS rType, startNode(r) = n AS rOutgoing, '
                . '       id(m) AS mId, labels(m) AS mLabels, m AS mProps '
                . 'LIMIT $limit';

            $params = [
                'tenantId' => $tenantId,
                'sampleSizePerLabel' => $sampleSizePerLabel,
                'perNodeLimit' => $perNodeLimit,
                'limit' => $limit,
                'labels' => $labels,
            ];

            $graph = $this->runGraphQuery($cypher, $params);

            return ['labels' => $labels] + $graph;
        });
    }

    /**
     * The real connected subgraph for one label: a sample of its live
     * `:G2gNode` nodes, plus every relationship those nodes carry to ANY
     * other `:G2gNode` — a different label's connection is the point here,
     * unlike graphForLabels()'s same-family-only expansion.
     */
    public function graph(string $label, ?int $tenantId, int $sampleSize = 20, int $limit = 250, int $perNodeLimit = 10): array
    {
        GraphSchema::assertLabel($label);

        $cacheKey = sprintf('kg:graph:%s:t%s:s%d:l%d:p%d', $label, $tenantId ?? 'all', $sampleSize, $limit, $perNodeLimit);

        return $this->cached($cacheKey, self::GRAPH_CACHE_TTL, function () use ($label, $tenantId, $sampleSize, $limit, $perNodeLimit) {
            $cypher = sprintf(
                'MATCH (n:G2gNode:%s) '
                . 'WHERE ($tenantId IS NULL OR n.sub_institute_id = $tenantId) '
                . 'WITH n LIMIT $sampleSize '
                . 'CALL { '
                . '  WITH n '
                . '  OPTIONAL MATCH (n)-[r]-(m:G2gNode) WHERE ($tenantId IS NULL OR m.sub_institute_id = $tenantId) '
                . '  RETURN r, m '
                . '  LIMIT $perNodeLimit '
                . '} '
                . 'RETURN id(n) AS nId, labels(n) AS nLabels, n AS nProps, '
                . '       id(r) AS rId, type(r) AS rType, startNode(r) = n AS rOutgoing, '
                . '       id(m) AS mId, labels(m) AS mLabels, m AS mProps '
                . 'LIMIT $limit',
                $label
            );

            $params = ['tenantId' => $tenantId, 'sampleSize' => $sampleSize, 'perNodeLimit' => $perNodeLimit, 'limit' => $limit];

            return ['label' => $label] + $this->runGraphQuery($cypher, $params);
        });
    }

    /**
     * Cross-label text search — matched nodes only, nothing to connect them
     * with yet (the caller drills in via nodeDetail()). An empty `$term`
     * turns this into "show me a few real starting points for these
     * labels" instead of a text filter.
     *
     * @param  string[]  $labels  Restrict to these GraphSchema labels; empty means every label (subject to $includeCrossReference).
     * @param  bool  $includeCrossReference  Whether the "every label" default includes Enterprise Brain's cross-reference labels. Ignored when $labels is non-empty: an EXPLICIT request for a cross-reference label is the caller's own authorization problem to have checked before calling this (see GraphBrowserController's guard), not this method's — it would otherwise silently return nothing instead of surfacing the denial.
     */
    public function search(string $term, ?int $tenantId, int $limit = 30, array $labels = [], bool $includeCrossReference = false): array
    {
        $limit = max(1, min($limit, self::MAX_SEARCH_LIMIT));
        $needle = mb_strtolower(trim($term));
        $hasTerm = $needle !== '';

        $searchLabels = $labels !== []
            ? $labels
            : ($includeCrossReference
                ? GraphSchema::labels()
                : array_values(array_diff(GraphSchema::labels(), array_keys(GraphSchema::crossReferenceLabels()))));
        $perLabelLimit = $labels !== [] ? max(1, intdiv($limit, count($searchLabels))) : $limit;

        $parts = [];

        foreach ($searchLabels as $label) {
            GraphSchema::assertLabel($label);

            $filter = $hasTerm
                ? 'AND (toLower(toString(coalesce(n.name, ""))) CONTAINS $term '
                . 'OR toLower(toString(coalesce(n.title, ""))) CONTAINS $term) '
                : '';
            $parts[] = sprintf(
                'MATCH (n:G2gNode:%s) WHERE ($tenantId IS NULL OR n.sub_institute_id = $tenantId) %s'
                . 'WITH n LIMIT %d RETURN n',
                $label,
                $filter,
                $perLabelLimit
            );
        }

        if ($parts === []) {
            return ['term' => $term, 'nodes' => []];
        }

        $cypher = 'CALL { ' . implode(' UNION ', $parts) . ' } '
            . 'RETURN id(n) AS nId, labels(n) AS nLabels, n AS nProps '
            . 'LIMIT $limit';

        $params = ['tenantId' => $tenantId, 'term' => $needle, 'limit' => $limit];

        try {
            $result = $this->neo4j->run($cypher, $params);
        } catch (Throwable $exception) {
            return ['term' => $term, 'nodes' => [], 'error' => $this->graphFailure($exception), 'unavailable' => true];
        }

        $nodes = [];
        foreach ($result ?? [] as $row) {
            $this->collectNode($nodes, $row->get('nId'), $row->get('nLabels'), $row->get('nProps'));
        }

        return ['term' => $term, 'nodes' => array_values($nodes)];
    }

    /**
     * Bounded shortest path between two real nodes, identified by `uid`.
     * Tenant authorization covers every node on the path, not just the two
     * endpoints — a path that would have to cross into another tenant's
     * data simply fails and reports not-found, even if a longer same-tenant
     * path exists elsewhere. That is the deliberate trade-off: never
     * silently expose a cross-tenant route by finding a "better" one.
     */
    public function findPath(
        string $fromLabel,
        string $fromUid,
        string $toLabel,
        string $toUid,
        ?int $tenantId,
        int $maxDepth = 6,
        array $relationshipTypes = []
    ): array {
        GraphSchema::assertLabel($fromLabel);
        GraphSchema::assertLabel($toLabel);

        foreach ($relationshipTypes as $type) {
            GraphSchema::assertRelationship($type);
        }

        if ($fromLabel === $toLabel && $fromUid === $toUid) {
            return $this->findPathSameNode($fromLabel, $fromUid, $tenantId);
        }

        $depth = max(1, min($maxDepth, self::MAX_PATH_DEPTH));
        $typeFilter = $relationshipTypes !== [] ? ':' . implode('|', $relationshipTypes) : '';

        $cypher = sprintf(
            'MATCH (a:G2gNode:%s {uid: $fromUid}) WHERE ($tenantId IS NULL OR a.sub_institute_id = $tenantId) '
            . 'MATCH (b:G2gNode:%s {uid: $toUid}) WHERE ($tenantId IS NULL OR b.sub_institute_id = $tenantId) '
            . 'MATCH p = shortestPath((a)-[%s*..%d]-(b)) '
            . 'WHERE ALL(x IN nodes(p) WHERE x:G2gNode AND ($tenantId IS NULL OR x.sub_institute_id = $tenantId)) '
            . 'WITH p LIMIT 1 '
            . 'UNWIND range(0, size(relationships(p)) - 1) AS i '
            . 'WITH relationships(p)[i] AS r, nodes(p)[i] AS fromNode, nodes(p)[i + 1] AS toNode '
            . 'RETURN id(fromNode) AS nId, labels(fromNode) AS nLabels, fromNode AS nProps, '
            . '       id(r) AS rId, type(r) AS rType, properties(r) AS rProps, startNode(r) = fromNode AS rOutgoing, '
            . '       id(toNode) AS mId, labels(toNode) AS mLabels, toNode AS mProps '
            . 'LIMIT %d',
            $fromLabel,
            $toLabel,
            $typeFilter,
            $depth,
            self::MAX_PATH_NODES
        );

        $params = ['fromUid' => $fromUid, 'toUid' => $toUid, 'tenantId' => $tenantId];

        try {
            $result = $this->neo4j->run($cypher, $params);
        } catch (Throwable $exception) {
            return ['found' => false, 'nodes' => [], 'edges' => [], 'error' => $this->graphFailure($exception), 'unavailable' => true];
        }

        $nodes = [];
        $edges = [];

        foreach ($result ?? [] as $row) {
            $this->collectNode($nodes, $row->get('nId'), $row->get('nLabels'), $row->get('nProps'));
            $this->collectNode($nodes, $row->get('mId'), $row->get('mLabels'), $row->get('mProps'));

            $outgoing = (bool) $row->get('rOutgoing');
            $rId = (string) $row->get('rId');
            // See runGraphQuery()'s comment: edges must use the node's exposed
            // (uid-based) id, not Neo4j's raw internal id.
            $nExposedId = $nodes[(string) $row->get('nId')]['id'];
            $mExposedId = $nodes[(string) $row->get('mId')]['id'];

            $edges[$rId] = [
                'id' => $rId,
                'source' => $outgoing ? $nExposedId : $mExposedId,
                'target' => $outgoing ? $mExposedId : $nExposedId,
                'relation' => (string) $row->get('rType'),
                'properties' => $this->propsToArray($row->get('rProps')),
            ];
        }

        return ['found' => $nodes !== [], 'nodes' => array_values($nodes), 'edges' => array_values($edges)];
    }

    /**
     * Runs `findPath()` and additionally rejects a result whose resolved
     * label sequence isn't a legal organization-to-role-to-capability chain
     * per `GraphPathTemplates` — `findPath()` alone only checks that
     * labels/relationship types are KNOWN to the schema and tenant-scoped,
     * never that their sequence is domain-legal. Leaves `findPath()` and the
     * existing generic `/path` endpoint untouched, since EB cross-reference
     * traversals (e.g. `EbSignal` -&gt; `Person`) still need the unconstrained
     * version.
     */
    public function findTemplatedPath(
        string $fromLabel,
        string $fromUid,
        string $toLabel,
        string $toUid,
        ?int $tenantId,
        int $maxDepth = 6,
        array $relationshipTypes = []
    ): array {
        $result = $this->findPath($fromLabel, $fromUid, $toLabel, $toUid, $tenantId, $maxDepth, $relationshipTypes);

        if (! $result['found']) {
            return $result + ['template_valid' => false, 'template_reason' => 'No path was found at all.'];
        }

        $labels = array_column($result['nodes'], 'entityKey');

        if (! GraphPathTemplates::matchesOrganizationToCapability($labels)) {
            return [
                'found' => false,
                'nodes' => [],
                'edges' => [],
                'template_valid' => false,
                'template_reason' => 'A path was found, but its label sequence (' . implode(' -> ', $labels) . ') is not a legal organization-to-role-to-capability chain.',
            ];
        }

        return $result + ['template_valid' => true, 'template_reason' => null];
    }

    private function findPathSameNode(string $label, string $uid, ?int $tenantId): array
    {
        try {
            $result = $this->neo4j->run(
                sprintf(
                    'MATCH (n:G2gNode:%s {uid: $uid}) WHERE ($tenantId IS NULL OR n.sub_institute_id = $tenantId) '
                    . 'RETURN id(n) AS nId, labels(n) AS nLabels, n AS nProps',
                    $label
                ),
                ['uid' => $uid, 'tenantId' => $tenantId]
            );
        } catch (Throwable $exception) {
            return ['found' => false, 'nodes' => [], 'edges' => [], 'error' => $this->graphFailure($exception), 'unavailable' => true];
        }

        $nodes = [];
        foreach ($result ?? [] as $row) {
            $this->collectNode($nodes, $row->get('nId'), $row->get('nLabels'), $row->get('nProps'));
        }

        return ['found' => $nodes !== [], 'nodes' => array_values($nodes), 'edges' => []];
    }

    /**
     * One node's full properties plus a paginated page of its own
     * incoming/outgoing relationships — never the unlimited dump graph()/
     * graphForLabels() give a whole label, always bounded by
     * `$relationshipLimit`/`$skip` with a hard server ceiling regardless of
     * what's requested. Every relationship's *other* endpoint is tenant-
     * checked too — a relationship to a node outside this tenant is never
     * returned, not merely hidden client-side.
     */
    public function nodeDetail(
        string $label,
        string $uid,
        ?int $tenantId,
        int $relationshipLimit = 50,
        int $skip = 0,
        ?string $relation = null,
        ?string $direction = null
    ): array {
        GraphSchema::assertLabel($label);

        if ($relation !== null) {
            GraphSchema::assertRelationship($relation);
        }

        $direction = in_array($direction, ['incoming', 'outgoing'], true) ? $direction : null;
        $relationshipLimit = max(1, min($relationshipLimit, self::MAX_RELATIONSHIP_LIMIT));
        $skip = max(0, $skip);

        $cacheKey = sprintf(
            'kg:node:%s:%s:t%s:r%d:s%d:rel%s:dir%s',
            $label,
            $uid,
            $tenantId ?? 'all',
            $relationshipLimit,
            $skip,
            $relation ?? '-',
            $direction ?? '-'
        );

        return $this->cached($cacheKey, self::NODE_DETAIL_CACHE_TTL, fn () => $this->fetchNodeDetail(
            $label,
            $uid,
            $tenantId,
            $relationshipLimit,
            $skip,
            $relation,
            $direction
        ));
    }

    private function fetchNodeDetail(
        string $label,
        string $uid,
        ?int $tenantId,
        int $relationshipLimit,
        int $skip,
        ?string $relation,
        ?string $direction
    ): array {
        $empty = [
            'node' => null,
            'nodes' => [],
            'edges' => [],
            'total_incoming' => 0,
            'total_outgoing' => 0,
            'total_incoming_capped' => false,
            'total_outgoing_capped' => false,
            'has_more' => false,
        ];

        $nodeParams = ['uid' => $uid, 'tenantId' => $tenantId];

        try {
            $nodeResult = $this->neo4j->run(
                sprintf(
                    'MATCH (n:G2gNode:%s {uid: $uid}) WHERE ($tenantId IS NULL OR n.sub_institute_id = $tenantId) '
                    . 'RETURN id(n) AS nId, labels(n) AS nLabels, n AS nProps LIMIT 1',
                    $label
                ),
                $nodeParams
            );
        } catch (Throwable $exception) {
            return $empty + ['error' => $this->graphFailure($exception), 'unavailable' => true];
        }

        $nodeRow = null;
        foreach ($nodeResult ?? [] as $row) {
            $nodeRow = $row;
            break;
        }

        if ($nodeRow === null) {
            return $empty;
        }

        $realInternalId = (int) $nodeRow->get('nId');

        $nodes = [];
        $this->collectNode($nodes, $nodeRow->get('nId'), $nodeRow->get('nLabels'), $nodeRow->get('nProps'));
        $centerId = (string) $nodeRow->get('nId');
        $centerNode = $nodes[$centerId];
        // The exposed (uid-based) id — see runGraphQuery()'s comment for why
        // this must be what edges reference, not $centerId (Neo4j's internal
        // id, only valid as this method's own node map key).
        $centerExposedId = $centerNode['id'];

        $typeFilter = $relation !== null ? 'AND type(r) = $relation ' : '';
        $directionFilter = $direction === 'outgoing'
            ? 'AND startNode(r) = n '
            : ($direction === 'incoming' ? 'AND endNode(r) = n ' : '');

        $countParams = [
            'recordId' => $realInternalId,
            'tenantId' => $tenantId,
            'relation' => $relation,
            'countCap' => self::MAX_RELATIONSHIP_COUNT_CAP,
        ];
        $inCount = 0;
        $outCount = 0;

        try {
            // Each direction's traversal is capped by its own CALL subquery
            // (stops after MAX_RELATIONSHIP_COUNT_CAP matches) instead of
            // walking every relationship this node has before counting —
            // the fix for a hub node whose real degree runs into the
            // thousands. When a direction hits the cap, $outCountCapped/
            // $inCountCapped below mark the count as a floor ("1000+"), not
            // an exact total; nothing stored is ever skipped or dropped.
            foreach ($this->neo4j->run(
                'MATCH (n) WHERE id(n) = $recordId '
                . 'CALL { WITH n OPTIONAL MATCH (n)-[ro]->(mo:G2gNode) WHERE mo.sub_institute_id = $tenantId OR $tenantId IS NULL ' . ($relation !== null ? 'AND type(ro) = $relation ' : '') . 'RETURN ro LIMIT $countCap } '
                . 'WITH n, count(ro) AS outCount '
                . 'CALL { WITH n OPTIONAL MATCH (n)<-[ri]-(mi:G2gNode) WHERE mi.sub_institute_id = $tenantId OR $tenantId IS NULL ' . ($relation !== null ? 'AND type(ri) = $relation ' : '') . 'RETURN ri LIMIT $countCap } '
                . 'RETURN outCount, count(ri) AS inCount',
                $countParams
            ) ?? [] as $row) {
                $outCount = (int) $row->get('outCount');
                $inCount = (int) $row->get('inCount');
            }
        } catch (Throwable) {
            // Relationship counts are a convenience for "load more" — the node itself is still useful without them.
        }

        $outCountCapped = $outCount >= self::MAX_RELATIONSHIP_COUNT_CAP;
        $inCountCapped = $inCount >= self::MAX_RELATIONSHIP_COUNT_CAP;

        if ($direction === 'outgoing') {
            $inCount = 0;
            $inCountCapped = false;
        } elseif ($direction === 'incoming') {
            $outCount = 0;
            $outCountCapped = false;
        }

        $relParams = ['recordId' => $realInternalId, 'tenantId' => $tenantId, 'skip' => $skip, 'limit' => $relationshipLimit, 'relation' => $relation];

        try {
            $relResult = $this->neo4j->run(
                'MATCH (n) WHERE id(n) = $recordId '
                . 'MATCH (n)-[r]-(m:G2gNode) WHERE (m.sub_institute_id = $tenantId OR $tenantId IS NULL) ' . $typeFilter . $directionFilter
                . 'WITH r, m, startNode(r) = n AS outgoing '
                . 'ORDER BY id(r) '
                . 'SKIP $skip LIMIT $limit '
                . 'RETURN id(r) AS rId, type(r) AS rType, properties(r) AS rProps, outgoing, '
                . '       id(m) AS mId, labels(m) AS mLabels, m AS mProps',
                $relParams
            );
        } catch (Throwable $exception) {
            return [
                'node' => $centerNode,
                'nodes' => array_values($nodes),
                'edges' => [],
                'total_incoming' => $inCount,
                'total_outgoing' => $outCount,
                'total_incoming_capped' => $inCountCapped,
                'total_outgoing_capped' => $outCountCapped,
                'has_more' => false,
                'error' => $this->graphFailure($exception),
                'unavailable' => true,
            ];
        }

        $edges = [];
        foreach ($relResult ?? [] as $row) {
            $this->collectNode($nodes, $row->get('mId'), $row->get('mLabels'), $row->get('mProps'));

            $outgoing = (bool) $row->get('outgoing');
            $rId = (string) $row->get('rId');
            $mExposedId = $nodes[(string) $row->get('mId')]['id'];

            $edges[$rId] = [
                'id' => $rId,
                'source' => $outgoing ? $centerExposedId : $mExposedId,
                'target' => $outgoing ? $mExposedId : $centerExposedId,
                'relation' => (string) $row->get('rType'),
                'properties' => $this->propsToArray($row->get('rProps')),
            ];
        }

        $total = $inCount + $outCount;
        // Once a direction is capped, $total is a floor, not a real count —
        // comparing against it would wrongly report "no more" the moment
        // paging reaches the cap even though thousands of real relationships
        // remain. A full page is the signal to keep paging instead.
        $hasMore = ($outCountCapped || $inCountCapped)
            ? count($edges) >= $relationshipLimit
            : ($skip + count($edges)) < $total;

        return [
            'node' => $centerNode,
            'nodes' => array_values($nodes),
            'edges' => array_values($edges),
            'total_incoming' => $inCount,
            'total_outgoing' => $outCount,
            'total_incoming_capped' => $inCountCapped,
            'total_outgoing_capped' => $outCountCapped,
            'has_more' => $hasMore,
        ];
    }

    /**
     * Every distinct `:G2gNode` label Neo4j actually holds right now, each
     * with its live, tenant-scoped count. A label `GraphSchema` doesn't
     * recognise is still returned and flagged `known: false` — an orphaned
     * or unexpected label is exactly what this exists to surface, not hide.
     */
    public function liveLabelInventory(?int $tenantId = null): array
    {
        try {
            $result = $this->neo4j->run(
                'MATCH (n:G2gNode) UNWIND labels(n) AS label WITH label WHERE label <> "G2gNode" RETURN DISTINCT label ORDER BY label'
            );
        } catch (Throwable $exception) {
            return ['inventory' => [], 'unavailable' => true, 'error' => $this->graphFailure($exception)];
        }

        $labels = [];
        foreach ($result ?? [] as $row) {
            $label = (string) $row->get('label');
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $label) === 1) {
                $labels[] = $label;
            }
        }

        if ($labels === []) {
            return ['inventory' => [], 'unavailable' => false];
        }

        $countsResult = $this->liveCounts($labels, $tenantId);

        if ($countsResult['unavailable']) {
            return ['inventory' => [], 'unavailable' => true, 'error' => $countsResult['error']];
        }

        $counts = $countsResult['counts'];

        $inventory = [];
        foreach ($labels as $label) {
            $inventory[] = [
                'label' => $label,
                'count' => $counts[$label] ?? 0,
                'known' => GraphSchema::knowsLabel($label),
            ];
        }

        usort($inventory, fn (array $a, array $b) => $b['count'] <=> $a['count'] ?: strcmp($a['label'], $b['label']));

        return ['inventory' => $inventory, 'unavailable' => false];
    }

    /**
     * Sync health for one family: every outbox row grouped by its source
     * table and status, for every table that feeds one of this family's
     * labels. This is what backs the Decentralized screen's sync-health
     * strip with real `g2g_graph_outbox` data instead of prose.
     */
    public function syncHealthForFamily(string $family): array
    {
        // The Enterprise Brain family isn't trigger/outbox-fed — see
        // GraphSchema::FAMILY_ENTERPRISE_BRAIN's docblock — so its labels
        // have no entry in GraphSchema::tablesForLabel() for the loop below
        // to find, and its real health lives in eb_crossref_sync_state
        // (the g2g:eb-crossref-sync command's checkpoint table), not
        // g2g_graph_outbox.
        if ($family === GraphSchema::FAMILY_ENTERPRISE_BRAIN) {
            return $this->syncHealthForEnterpriseBrain();
        }

        $labels = GraphSchema::labelsForFamily($family);
        $tables = [];

        foreach ($labels as $label) {
            foreach (GraphSchema::tablesForLabel($label) as $table) {
                $tables[$table] = $label;
            }
        }

        if ($tables === []) {
            return ['family' => $family, 'tables' => []];
        }

        $rows = DB::table('g2g_graph_outbox')
            ->whereIn('source_table', array_keys($tables))
            ->selectRaw('source_table, status, count(*) as c, max(processed_at) as last_processed_at')
            ->groupBy('source_table', 'status')
            ->get();

        $bySource = [];
        foreach (array_keys($tables) as $table) {
            $bySource[$table] = ['pending' => 0, 'processing' => 0, 'dead_letter' => 0, 'failed' => 0, 'done' => 0, 'last_drained_at' => null];
        }

        foreach ($rows as $row) {
            $table = $row->source_table;
            $status = $row->status;
            $bySource[$table][$status] = (int) $row->c;

            if ($status === 'done' && $row->last_processed_at !== null) {
                $bySource[$table]['last_drained_at'] = $row->last_processed_at;
            }
        }

        $result = [];
        foreach ($bySource as $table => $counts) {
            $result[] = [
                'source_table' => $table,
                'label' => $tables[$table],
                'pending' => $counts['pending'],
                'processing' => $counts['processing'],
                'dead_letter' => $counts['dead_letter'],
                'failed' => $counts['failed'],
                'last_drained_at' => $counts['last_drained_at'],
            ];
        }

        return ['family' => $family, 'tables' => $result];
    }

    /**
     * Sync health for the Enterprise Brain family, read from
     * `eb_crossref_sync_state` — one row per touchpoint, populated by
     * `g2g:eb-crossref-sync`, not by any outbox drain. `pending`/`processing`
     * don't apply to a poll (there's no queued-row concept); `failed` is
     * this touchpoint's current retry-map size, mirroring the other
     * families' `failed` field closely enough for a shared frontend to
     * render both without a special case of its own.
     */
    private function syncHealthForEnterpriseBrain(): array
    {
        $tables = array_flip(GraphSchema::crossReferenceLabels()); // touchpoint => label

        // Schema::hasTable() is safe on this estate's MariaDB 10.1 (only
        // Schema::hasColumn()/getColumnListing() crash there, per
        // LegacyMariaDbSchemaGrammar's docblock) — SchemaCache is used
        // anyway for the same request-scoped memoisation every other AI
        // reader gets, not because hasTable() itself is unsafe.
        if (! $this->schema->hasTable('eb_crossref_sync_state')) {
            return ['family' => GraphSchema::FAMILY_ENTERPRISE_BRAIN, 'tables' => []];
        }

        $rows = DB::table('eb_crossref_sync_state')
            ->whereIn('touchpoint', array_keys($tables))
            ->get()
            ->keyBy('touchpoint');

        $result = [];

        foreach ($tables as $touchpoint => $label) {
            $row = $rows->get($touchpoint);

            $result[] = [
                'source_table' => $touchpoint,
                'label' => $label,
                'status' => $row->status ?? 'not started',
                'last_cursor' => $row->last_cursor ?? null,
                'processed_rows' => (int) ($row->processed_rows ?? 0),
                'failed' => (int) ($row->failed_rows ?? 0),
                // No dead-letter concept for a resumable poll (there's no
                // attempts cap here, unlike the outbox) — always 0, kept only
                // so health()'s cross-family loop (GraphBrowserController),
                // which reads $table['dead_letter'] for every family
                // uniformly, doesn't hit a missing key for this one.
                'dead_letter' => 0,
                'last_drained_at' => $row->completed_at ?? $row->updated_at ?? null,
            ];
        }

        return ['family' => GraphSchema::FAMILY_ENTERPRISE_BRAIN, 'tables' => $result];
    }

    /**
     * @return array{counts: array<string,int>, unavailable: bool, error?: string}
     *         label => live, tenant-scoped node count, via one batched Cypher
     *         call. `unavailable => true` (empty counts) on a Neo4j failure —
     *         callers must not treat that the same as "every label has zero
     *         nodes", which is what the old bare-array return made impossible
     *         to tell apart.
     */
    private function liveCounts(array $labels, ?int $tenantId = null): array
    {
        $parts = [];

        foreach ($labels as $label) {
            GraphSchema::assertLabel($label);
            $parts[] = sprintf(
                "MATCH (n:G2gNode:%s) WHERE \$tenantId IS NULL OR n.sub_institute_id = \$tenantId RETURN '%s' AS label, count(n) AS c",
                $label,
                addslashes($label)
            );
        }

        $cypher = 'CALL { ' . implode(' UNION ALL ', $parts) . ' } RETURN label, c';

        try {
            $result = $this->neo4j->run($cypher, ['tenantId' => $tenantId]);
        } catch (Throwable $exception) {
            return ['counts' => [], 'unavailable' => true, 'error' => $this->graphFailure($exception)];
        }

        $counts = [];
        foreach ($result ?? [] as $row) {
            $counts[(string) $row->get('label')] = (int) $row->get('c');
        }

        return ['counts' => $counts, 'unavailable' => false];
    }

    /** Shared result-shaping for graph()/graphForLabels(): rows -> {nodes, edges}. */
    private function runGraphQuery(string $cypher, array $params): array
    {
        try {
            $result = $this->neo4j->run($cypher, $params);
        } catch (Throwable $exception) {
            return ['nodes' => [], 'edges' => [], 'error' => $this->graphFailure($exception), 'unavailable' => true];
        }

        $nodes = [];
        $edges = [];

        foreach ($result ?? [] as $row) {
            $this->collectNode($nodes, $row->get('nId'), $row->get('nLabels'), $row->get('nProps'));

            $rId = $row->get('rId');
            if ($rId === null) {
                continue;
            }

            $this->collectNode($nodes, $row->get('mId'), $row->get('mLabels'), $row->get('mProps'));

            $outgoing = (bool) $row->get('rOutgoing');
            // Edges must reference nodes by the SAME id collectNode() exposes
            // (the uid, when present) — not by Neo4j's raw internal id, which
            // is only this method's internal map key. Every properly-synced
            // :G2gNode has a uid, so using the internal id directly here
            // silently orphaned every edge: the frontend never found a node
            // whose `id` matched it, so no relationship ever rendered.
            $nExposedId = $nodes[(string) $row->get('nId')]['id'];
            $mExposedId = $nodes[(string) $row->get('mId')]['id'];

            $edges[(string) $rId] = [
                'id' => (string) $rId,
                'source' => $outgoing ? $nExposedId : $mExposedId,
                'target' => $outgoing ? $mExposedId : $nExposedId,
                'relation' => (string) $row->get('rType'),
            ];
        }

        return ['nodes' => array_values($nodes), 'edges' => array_values($edges)];
    }

    private function collectNode(array &$nodes, mixed $id, mixed $labels, mixed $properties): void
    {
        if ($id === null) {
            return;
        }

        $key = (string) $id;

        if (isset($nodes[$key])) {
            return;
        }

        $props = $this->propsToArray($properties);
        $labelList = $this->labelsToArray($labels);
        // The first non-"G2gNode" label is the entity's real domain label
        // (e.g. "JobRole") — "G2gNode" itself is a tagging label, never the
        // one a user should see as this node's type.
        $domainLabels = array_values(array_filter($labelList, fn (string $l) => $l !== 'G2gNode'));
        $primaryLabel = $domainLabels[0] ?? ($labelList[0] ?? 'Node');

        $nodes[$key] = [
            'id' => $props['uid'] ?? $key,
            'entityKey' => $primaryLabel,
            'recordId' => $props['uid'] ?? $key,
            'label' => $this->displayLabel($props, $primaryLabel, $props['uid'] ?? $id),
            'attributes' => $props,
            // The GraphSchema family this node's label belongs to, so a caller (e.g. the
            // Centralized Explorer's cross-label search box) can jump straight to the
            // right family/sidebar scope without keeping its own copy of
            // GraphSchema::FAMILY_FOR_LABEL. Every :G2gNode label reaching this point was
            // already validated against GraphSchema by the caller that matched it
            // (graph()/graphForLabels()/search()/findPath()/nodeDetail() all call
            // GraphSchema::assertLabel() on every label they match), so this is safe —
            // still guarded defensively since knowsLabel()/family() are cheap and a
            // future caller might one day collect an unvalidated label.
            'family' => GraphSchema::knowsLabel($primaryLabel) ? GraphSchema::family($primaryLabel) : null,
        ];
    }

    private function displayLabel(array $properties, string $primaryLabel, mixed $id): string
    {
        foreach (['name', 'title', 'subject', 'displayLabel'] as $property) {
            $value = $properties[$property] ?? null;

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return $primaryLabel . ' #' . $id;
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

    private function labelsToArray(mixed $labels): array
    {
        if ($labels === null) {
            return [];
        }

        $out = [];
        foreach ($labels as $label) {
            $out[] = (string) $label;
        }

        return $out;
    }

    private function humanize(string $value): string
    {
        return ucfirst(str_replace(['_', '-'], ' ', $value));
    }

    /**
     * The driver's message can name the Bolt URI and the credential that
     * failed (confirmed: this leaked raw into every catch site above), so it
     * is logged here and never returned. Callers get a fixed code plus an
     * `'unavailable' => true` marker, and `GraphBrowserController::success()`
     * turns that marker into a 502 rather than wrapping it as a 200.
     *
     * Ported from K-12's identically-named fix in its own copy of this class
     * (`next_lms_erp\app\Domain\KnowledgeGraph\GraphModuleBrowser::graphFailure()`).
     */
    private function graphFailure(Throwable $exception): string
    {
        Log::warning('Knowledge graph unavailable: ' . $exception->getMessage());

        return 'graph_unavailable';
    }
}
