<?php

namespace App\Services\GraphIntelligence;

use App\Domain\AI\Recommendations\RecommendationRepository;
use App\Domain\GraphReason\GraphReasoningService;
use App\Domain\Intelligence\Findings\FindingComposer;
use App\Domain\KnowledgeGraph\GraphModuleBrowser;
use App\Services\Ai\AiRequestScope;
use App\Services\Competency\EvidenceRecorder;
use App\Services\Competency\EvidenceSchema;
use App\Services\Integrations\EbGraphQueryClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * G2G's one implementation of the Universal Graph Intelligence API contract —
 * the shared, cross-product five-capability shape (`graph.search`,
 * `graph.traverse`, `entity.resolve`, `evidence.retrieve`, `recommend`) every
 * product wires its own existing engines to. Built independently of K-12's
 * sibling service (no shared code across repos), but to the same approved
 * contract, so a caller holding one product's response shape never needs a
 * second parser for another's.
 *
 * ── NOTHING HERE IS A NEW ENGINE ────────────────────────────────────────────
 *
 * Every method is a thin adapter over something that already exists and is
 * already load-bearing:
 *   - search()/traverse()      -> the now-fixed GraphModuleBrowser (see its
 *                                  class docblock + graphFailure()).
 *   - resolveEntity()          -> Enterprise Brain, via the new EbGraphQueryClient.
 *   - retrieveEvidence()       -> `competency_evidence` directly (EvidenceRecorder
 *                                  is write-only; there is no reader class yet).
 *   - recommend()              -> RecommendationRepository, the same resolver
 *                                  RecommendationController already serves reads from.
 *
 * Both the new `/api/ai/v1/*` controllers AND this repo's own half of the
 * cross-product flow call this one class — never GraphModuleBrowser,
 * EbGraphQueryClient, or RecommendationRepository directly from two places
 * with two different response shapes.
 *
 * ── THE DECIDED SEMANTICS (do not re-derive; apply exactly) ─────────────────
 *
 *   - `confidence` is always `null` for search()/traverse() — neither is a
 *     probabilistic claim. search() instead carries `relevance: null` per hit
 *     (this repo's search is substring matching, not ranked scoring — no
 *     score is invented).
 *   - `confidence` is a REAL number for resolveEntity() (via Enterprise Brain)
 *     and recommend() (whatever RecommendationRepository already computes).
 *   - evidence.retrieve has NO native confidence column in `competency_evidence`
 *     (unlike K-12's `ai_evidence` or EB's `hpbrain_evidence`) — `confidence`
 *     is `null` and the real `verification` enum value is surfaced in
 *     `explanation` instead. This is a known, real gap, not papered over.
 *   - Every item carries a deterministic `explanation` — built from counts,
 *     hop distance, resolver name, or the confidence/verification value
 *     itself. Never a model call.
 *
 * ── ENTERPRISE BRAIN'S SECOND GATE IS DELIBERATELY NOT PORTED HERE ─────────
 *
 * `GraphBrowserController::search()`/`path()` additionally gate the 4
 * Enterprise Brain cross-reference labels behind a second right
 * (`/ai/knowledge-graph/enterprise-brain,view`) — see that controller's own
 * class docblock. This service's search()/traverse() always call
 * `GraphModuleBrowser` with `$includeCrossReference = false`: the new
 * `/api/ai/v1/*` surface is a different, additive contract and nothing in
 * this feature's brief asked it to carry that second gate, so it never
 * widens access beyond "never see Enterprise Brain data" by default. A
 * caller that explicitly needs it should go through the existing
 * `/api/ai/knowledge-graph/*` routes, which already enforce it.
 */
class GraphIntelligenceService
{
    /** Same cap `GraphBrowserController::search()`'s own `/search` route already clamps to — reused, not reinvented. */
    private const MAX_EVIDENCE_LIMIT = 200;

    private const MAX_RECOMMEND_LIMIT = 200;

    public function __construct(
        private readonly GraphModuleBrowser $browser,
        private readonly EbGraphQueryClient $ebGraphQuery,
        private readonly RecommendationRepository $recommendations,
        private readonly GraphReasoningService $graphReasoning,
        private readonly FindingComposer $findingComposer,
    ) {
    }

    private function tenantId(AiRequestScope $scope): ?int
    {
        return $scope->isPlatformOwner ? null : $scope->selectedInstituteId;
    }

    /**
     * `graph.search`.
     *
     * @param  array<string, mixed>  $params  q|term, labels[], limit
     * @return array{term:string, confidence:null, hits:array, truncated:bool}
     */
    public function search(array $params, AiRequestScope $scope): array
    {
        $term = trim((string) ($params['q'] ?? $params['term'] ?? ''));
        $labels = array_values(array_filter(
            (array) ($params['labels'] ?? []),
            fn ($label) => is_string($label) && $label !== ''
        ));
        $limit = $this->boundedLimit($params['limit'] ?? 30, GraphModuleBrowser::MAX_SEARCH_LIMIT, 'limit');

        $raw = $this->browser->search($term, $this->tenantId($scope), $limit, $labels, false);

        if (! empty($raw['unavailable'])) {
            return [
                'term' => $term,
                'confidence' => null,
                'hits' => [],
                'truncated' => false,
                'unavailable' => true,
                'error' => $raw['error'] ?? 'graph_unavailable',
            ];
        }

        $nodes = array_values($raw['nodes'] ?? []);
        $total = count($nodes);

        $hits = array_map(
            fn (array $node) => [
                'node' => $node,
                'label' => $node['entityKey'] ?? ($node['label'] ?? 'Node'),
                'relevance' => null,
                'provenance' => ['source' => 'neo4j', 'family' => $node['family'] ?? null],
                'explanation' => $this->searchExplanation($node, $term, $total),
            ],
            $nodes
        );

        return [
            'term' => $term,
            'confidence' => null,
            'hits' => $hits,
            // Neo4j's own LIMIT was reached, so more may exist — never claimed
            // when the result came back short of the cap.
            'truncated' => $total >= $limit,
        ];
    }

    private function searchExplanation(array $node, string $term, int $total): string
    {
        $label = $node['entityKey'] ?? 'Node';

        return $term !== ''
            ? sprintf(
                'Matched "%s" by substring search against a %s node (%d result%s returned).',
                $term,
                $label,
                $total,
                $total === 1 ? '' : 's'
            )
            : sprintf('Sample %s node returned (no search term supplied).', $label);
    }

    /**
     * `graph.traverse`.
     *
     * @param  array<string, mixed>  $params  from_label, from_uid, to_label, to_uid, max_depth, relationship_types[], templated
     * @return array<string, mixed>
     */
    public function traverse(array $params, AiRequestScope $scope): array
    {
        $fromLabel = trim((string) ($params['from_label'] ?? ''));
        $fromUid = trim((string) ($params['from_uid'] ?? ''));
        $toLabel = trim((string) ($params['to_label'] ?? ''));
        $toUid = trim((string) ($params['to_uid'] ?? ''));
        $relationshipTypes = array_values(array_filter(
            (array) ($params['relationship_types'] ?? []),
            fn ($type) => is_string($type) && $type !== ''
        ));
        $templated = (bool) ($params['templated'] ?? false);

        if ($fromLabel === '' || $fromUid === '' || $toLabel === '' || $toUid === '') {
            throw ValidationException::withMessages([
                'from_label' => ['from_label, from_uid, to_label and to_uid are all required.'],
            ]);
        }

        $maxDepth = $this->boundedLimit($params['max_depth'] ?? GraphModuleBrowser::MAX_PATH_DEPTH, GraphModuleBrowser::MAX_PATH_DEPTH, 'max_depth');

        $tenantId = $this->tenantId($scope);

        $raw = $templated
            ? $this->browser->findTemplatedPath($fromLabel, $fromUid, $toLabel, $toUid, $tenantId, $maxDepth, $relationshipTypes)
            : $this->browser->findPath($fromLabel, $fromUid, $toLabel, $toUid, $tenantId, $maxDepth, $relationshipTypes);

        if (! empty($raw['unavailable'])) {
            return [
                'found' => false,
                'confidence' => null,
                'nodes' => [],
                'edges' => [],
                'unavailable' => true,
                'error' => $raw['error'] ?? 'graph_unavailable',
            ];
        }

        $nodes = array_values($raw['nodes'] ?? []);
        $edges = array_values($raw['edges'] ?? []);
        $lastHop = max(count($nodes) - 1, 0);

        $mappedNodes = [];
        foreach ($nodes as $i => $node) {
            $mappedNodes[] = [
                'id' => $node['id'] ?? null,
                'label' => $node['entityKey'] ?? ($node['label'] ?? 'Node'),
                'confidence' => null,
                'provenance' => ['source' => 'neo4j', 'family' => $node['family'] ?? null],
                'explanation' => sprintf(
                    'Hop %d of %d on the traversal from %s:%s to %s:%s.',
                    $i,
                    $lastHop,
                    $fromLabel,
                    $fromUid,
                    $toLabel,
                    $toUid
                ),
            ];
        }

        $mappedEdges = [];
        foreach ($edges as $edge) {
            $mappedEdges[] = [
                'id' => $edge['id'] ?? null,
                'source' => $edge['source'] ?? null,
                'target' => $edge['target'] ?? null,
                'relation' => $edge['relation'] ?? null,
                'confidence' => null,
                'provenance' => ['source' => 'neo4j'],
                'explanation' => sprintf('"%s" relationship traversed between two hops of the path.', $edge['relation'] ?? 'unknown'),
            ];
        }

        $result = [
            'found' => (bool) ($raw['found'] ?? false),
            'confidence' => null,
            'nodes' => $mappedNodes,
            'edges' => $mappedEdges,
        ];

        if ($templated) {
            $result['template_valid'] = $raw['template_valid'] ?? null;
            $result['template_reason'] = $raw['template_reason'] ?? null;
        }

        return $result;
    }

    /**
     * `entity.resolve` — proxied to Enterprise Brain, the real cross-product
     * identity resolver. `confidence` here is a REAL number (whatever EB
     * reports), unlike search()/traverse() above.
     *
     * @param  array<string, mixed>  $params  label, candidate: {name, external_id?, domain_context?, attributes?}
     * @return array<string, mixed>
     */
    public function resolveEntity(array $params, AiRequestScope $scope): array
    {
        $label = trim((string) ($params['label'] ?? ''));
        $candidate = (array) ($params['candidate'] ?? []);
        $name = trim((string) ($candidate['name'] ?? ''));

        if ($label === '' || $name === '') {
            throw ValidationException::withMessages([
                'label' => ['label and candidate.name are both required.'],
            ]);
        }

        $tenantId = (string) $scope->selectedInstituteId;

        $response = $this->ebGraphQuery->resolveEntity($tenantId, $label, $candidate);

        if (! $response['ok']) {
            return [
                'resolved' => false,
                'confidence' => null,
                'match' => null,
                'source' => $response['source'],
                'explanation' => sprintf(
                    'Entity resolution is unavailable (%s).',
                    $response['error'] ?? 'unknown_error'
                ),
            ];
        }

        $data = $response['data'] ?? [];
        $confidence = isset($data['confidence']) && is_numeric($data['confidence']) ? (float) $data['confidence'] : null;
        $match = $data['match'] ?? $data['candidate'] ?? $data;
        $resolved = (bool) ($data['resolved'] ?? ($match !== null && $match !== []));

        return [
            'resolved' => $resolved,
            'confidence' => $confidence,
            'match' => $match,
            'source' => $response['source'],
            'explanation' => $resolved
                ? sprintf(
                    'Resolved via Enterprise Brain%s.',
                    $confidence !== null ? sprintf(' with confidence %.2f', $confidence) : ''
                )
                : 'Enterprise Brain found no matching entity for this candidate.',
        ];
    }

    /**
     * `evidence.retrieve` — reads `competency_evidence` directly.
     *
     * `confidence` is always `null`: the table has no native confidence
     * column (confirmed against EvidenceSchema/EvidenceRecorder), unlike
     * K-12's `ai_evidence` or EB's `hpbrain_evidence`. The real signal —
     * `verification` — is surfaced in `explanation` instead of being papered
     * over with an invented number.
     *
     * @param  array<string, mixed>  $params  user_id?, competency_id?, kind?, limit?
     * @return array{items:array, truncated:bool, confidence:null}
     */
    public function retrieveEvidence(array $params, AiRequestScope $scope): array
    {
        if (! EvidenceSchema::hasTable(EvidenceRecorder::TABLE)) {
            // Expected per EvidenceSchema's own docblock: the draft migration
            // may not have run on this environment yet. An honest empty
            // result, never a thrown exception.
            return ['items' => [], 'truncated' => false, 'confidence' => null];
        }

        $columns = EvidenceSchema::columns(EvidenceRecorder::TABLE);
        $limit = $this->boundedLimit($params['limit'] ?? 50, self::MAX_EVIDENCE_LIMIT, 'limit');

        $query = DB::table(EvidenceRecorder::TABLE)->where('sub_institute_id', $scope->selectedInstituteId);

        if (! empty($params['user_id'])) {
            $query->where('user_id', (int) $params['user_id']);
        }
        if (! empty($params['competency_id'])) {
            $query->where('competency_id', (int) $params['competency_id']);
        }
        if (! empty($params['kind']) && in_array('kasba_type', $columns, true)) {
            $query->where('kasba_type', (string) $params['kind']);
        }

        $rows = $query->orderByDesc('id')->limit($limit + 1)->get();
        $truncated = $rows->count() > $limit;
        $rows = $rows->take($limit);

        $hasVerification = in_array('verification', $columns, true);
        $hasVerifiedAt = in_array('verified_at', $columns, true);

        $items = $rows->map(function ($row) use ($hasVerification, $hasVerifiedAt) {
            $verification = $hasVerification ? $row->verification : null;

            return [
                'id' => (int) $row->id,
                'kind' => $row->kasba_type ?? null,
                'summary' => $row->note ?? null,
                'confidence' => null,
                'verified' => $verification === 'verified',
                'is_generated' => false,
                'observed_at' => $hasVerifiedAt ? $row->verified_at : null,
                'provenance' => ['source_type' => $row->source_type ?? null],
                'explanation' => $this->evidenceExplanation($verification),
            ];
        })->all();

        return ['items' => $items, 'truncated' => $truncated, 'confidence' => null];
    }

    private function evidenceExplanation(?string $verification): string
    {
        if ($verification === null) {
            return 'Status: unknown (verification tracking is not installed on this deployment).';
        }

        return $verification === 'verified'
            ? 'Status: verified.'
            : sprintf('Status: %s (not independently verified).', $verification);
    }

    /**
     * `recommend` — delegates to the same `RecommendationRepository`
     * `RecommendationController` already reads from, adding a deterministic
     * `explanation` to each row without changing anything it already returns
     * (non-breaking: every existing key stays, including the REAL `confidence`
     * value this repository already computes).
     *
     * @param  array<string, mixed>  $params  status?, limit?
     * @return array{items:array, available:bool}
     */
    public function recommend(array $params, AiRequestScope $scope): array
    {
        if (! $this->recommendations->available()) {
            return ['items' => [], 'available' => false];
        }

        $limit = $this->boundedLimit($params['limit'] ?? 50, self::MAX_RECOMMEND_LIMIT, 'limit');
        $status = isset($params['status']) ? trim((string) $params['status']) : null;
        $institute = $scope->selectedInstituteId;

        $rows = ($status !== null && $status !== '')
            ? $this->recommendations->all($institute, $status, $limit)
            : $this->recommendations->pending($institute, $limit);

        $items = array_map(
            fn (array $row) => $row + ['explanation' => $this->recommendationExplanation($row)],
            $rows
        );

        return ['items' => $items, 'available' => true];
    }

    private function recommendationExplanation(array $row): string
    {
        $confidence = $row['confidence'] ?? null;
        $priority = ($row['priority'] ?? '') !== '' ? ucfirst((string) $row['priority']) : 'Unspecified';
        $category = ($row['category'] ?? '') !== '' ? (string) $row['category'] : 'uncategorized';

        return sprintf(
            '%s priority recommendation in "%s" (%s).',
            $priority,
            $category,
            $confidence !== null ? sprintf('confidence %.2f', $confidence) : 'confidence unknown'
        );
    }

    /** graph.patterns — findings.retrieve preset to the role-wide competency-gap-concentration source. */
    public function patterns(array $params, AiRequestScope $scope): array
    {
        return $this->shapeFindingsResult($this->findingComposer->compose(['g2g_competency_gap_pattern'], $this->findingFilters($params), $scope));
    }

    /** graph.root_cause — findings.retrieve preset to the competency-gap root-cause source. */
    public function rootCause(array $params, AiRequestScope $scope): array
    {
        return $this->shapeFindingsResult($this->findingComposer->compose(['g2g_competency_gap_root_cause'], $this->findingFilters($params), $scope));
    }

    /** graph.risk_indicators — findings.retrieve preset to the competency-gap future-risk source. */
    public function riskIndicators(array $params, AiRequestScope $scope): array
    {
        return $this->shapeFindingsResult($this->findingComposer->compose(['g2g_competency_gap_future_risk'], $this->findingFilters($params), $scope));
    }

    /** @return array<string, mixed> */
    private function findingFilters(array $params): array
    {
        return array_filter([
            'person_uid' => $params['person_uid'] ?? null,
            'status' => $params['status'] ?? null,
            'limit' => $this->boundedLimit($params['limit'] ?? 50, 200, 'limit'),
        ], static fn ($v) => $v !== null);
    }

    /** @return array<string, mixed> */
    private function shapeFindingsResult(array $result): array
    {
        $findings = array_map(static fn ($finding) => $finding->toArray(), $result['findings']);

        $onlyFailedSources = $result['sources'] !== [] && array_reduce(
            $result['sources'],
            static fn (bool $carry, array $source) => $carry && in_array($source['state'], ['error', 'data_unavailable', 'access_restricted', 'not_applicable'], true),
            true
        );

        return [
            'findings' => $findings,
            'undetermined' => $result['undetermined'],
            'sources' => $result['sources'],
            'truncated' => false,
            'confidence' => null,
            'unavailable' => $findings === [] && $onlyFailedSources,
            'explanation' => sprintf('%d finding(s), %d undetermined, across %d source(s).', count($findings), count($result['undetermined']), count($result['sources'])),
        ];
    }

    /**
     * `graph.reason` — the 6th Universal Graph Intelligence API capability. A
     * thin pass-through to GraphReasoningService, which wraps the pre-existing
     * App\Domain\Intelligence\InsightService rule framework. See that class for
     * what this does and does not invent.
     *
     * @param  array<string, mixed>  $params  domain?, severity?, category?, surface?, detector?
     * @return array{findings: array<int, array<string, mixed>>, restricted: bool, reason: null}
     */
    public function reason(array $params, AiRequestScope $scope): array
    {
        return $this->graphReasoning->reason($params, $scope);
    }

    /**
     * `findings.retrieve` — the Finding contract's general-purpose read
     * (same capability K-12 ships as its 7th method): every registered
     * FindingSource (g2g_competency_relationship_candidates,
     * graph_health_proposals), each finding classified
     * VALIDATED_FACT/HYPOTHESIS/PREDICTION with graph-path citations,
     * evidence and a documented confidence method. Deliberately separate
     * from `reason()` above, which returns live, ungoverned, unclassified
     * findings from the pre-existing InsightService — merging the two
     * response shapes would hide that distinction, not simplify it.
     *
     * A platform-owner caller is refused here (FindingComposer::compose()'s
     * own fail-closed rule) even though `reason()`/search()/etc. above all
     * resolve such a caller's tenant to `null` and scan every tenant —
     * findings are evidence about one organisation, and a cross-tenant
     * scan is not a decision this contract makes silently.
     *
     * @param  array<string, mixed>  $params  sources?, status?, limit?
     */
    public function retrieveFindings(array $params, AiRequestScope $scope): array
    {
        $sourceKeys = array_values(array_filter((array) ($params['sources'] ?? []), fn ($s) => is_string($s) && $s !== ''));

        return $this->shapeFindingsResult($this->findingComposer->compose($sourceKeys, $this->findingFilters($params), $scope));
    }

    /**
     * Validates a caller-supplied bound against the real cap instead of
     * silently clamping — per this feature's own Tests requirement, an
     * over-the-cap request must come back as a validation error, not a
     * quietly-reduced result the caller never asked for.
     */
    private function boundedLimit(mixed $value, int $max, string $field): int
    {
        $int = (int) $value;

        if ($int > $max) {
            throw ValidationException::withMessages([
                $field => ["{$field} must not exceed {$max}."],
            ]);
        }

        return max(1, $int);
    }
}
