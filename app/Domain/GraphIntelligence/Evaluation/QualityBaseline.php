<?php

declare(strict_types=1);

namespace App\Domain\GraphIntelligence\Evaluation;

/**
 * Engine 8 ("Graph Intelligence Evaluation and Controlled Self-Improvement")
 * for G2G — the metric registry plus baseline load/save/compare.
 *
 * Structurally identical to `next_lms_erp`'s own `App\Domain\Intelligence\Evaluation\QualityBaseline`
 * (same discipline, same `compare()` semantics) but NOT a copy of its metric
 * set: every key below names something G2G's OWN engines 1-7 actually do,
 * confirmed by reading the real G2G code and, where a live number is
 * claimed, by querying this repo's real dev database. See each metric's own
 * comment for the engine and the source it is read from.
 *
 * THE RULE THIS CLASS EXISTS TO ENFORCE: a metric that cannot genuinely be
 * measured today is left OUT of the live-collected array entirely — never a
 * fabricated 0% or 100% standing in for "we don't actually know yet" — and
 * is listed here with `measurable_today => false` plus a concrete,
 * actionable `unblock_action`.
 *
 * A metric with `measurable_today => true` is NOT a promise that every run
 * returns a value. `graph_health.overall_quality_score` is the clearest
 * example: the code path is real and unmodified (`GraphHealthDashboardService`
 * against a live Neo4j scan), but Neo4j at `dev.triz.co.in:7687` was
 * confirmed unreachable (`RuntimeException: Cannot connect to any server on
 * alias: neo4j`) while this class was written — a separate, already-tracked
 * infrastructure gap, not a defect in this metric. When that happens,
 * `IntelligenceEvaluationService::collectLive()` simply omits the key for
 * that run and `compare()` reports it `not_measurable`, exactly as it would
 * for any other absent value. `measurable_today` therefore means "a real,
 * non-fabricated mechanism exists to compute this", not "this run has a
 * value".
 */
final class QualityBaseline
{
    public const DATASET_VERSION = '1.0.0';

    /**
     * key => {area, direction (up|down better; null = informational only),
     * gate (must equal gate_value or the run fails --fail-on-gate),
     * tolerance (delta within this is "unchanged", not a regression),
     * measurable_today, unblock_action (set only when measurable_today is false)}.
     *
     * @var array<string, array{area: string, direction: ?string, gate: bool, gate_value?: float, tolerance: float, measurable_today: bool, unblock_action?: string}>
     */
    public const METRICS = [
        // ── isolation / contract (cross-engine, the Universal Graph Intelligence API's own permission layer — Engine 1) ──

        'isolation.case_pass_rate' => [
            'area' => 'isolation', 'direction' => 'up', 'gate' => true, 'gate_value' => 1.0, 'tolerance' => 0.0, 'measurable_today' => true,
        ],
        'contract.case_pass_rate' => [
            'area' => 'contract', 'direction' => 'up', 'gate' => true, 'gate_value' => 1.0, 'tolerance' => 0.0, 'measurable_today' => true,
        ],

        // ── Engine 1 (Context Graph — decision/recommendation evidence provenance, ContextGraphController) ──

        'context_graph.explainable_recommendation_rate' => [
            'area' => 'context_graph', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => true,
        ],

        // ── Engine 2 (Graph RAG / Evidence — already has its own narrower evaluator, `graphrag:evaluate`; reused, not duplicated) ──

        'evidence_rag.retrieval_pipeline_pass_rate' => [
            'area' => 'evidence_rag', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => true,
        ],
        'evidence_rag.live_answer_quality' => [
            'area' => 'evidence_rag', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => false,
            'unblock_action' => "Configure a real LLM credential for the 'evidence_rag' ai_module in ai_api_keys (sub_institute_id=null for platform-wide, or per tenant) — confirmed live: the only row in ai_api_keys today is institute 6's 'gtm' module DEEPSEEK_API_KEY, and GOOGLE_API_KEY in .env is a YouTube Data API key (contentController), not an LLM credential. Until then, a real /api/ai/evidence/ask round trip cannot be scored against real model output — only the deterministic retrieval/citation pipeline (evidence_rag.retrieval_pipeline_pass_rate, which uses Http::fake() by design) is measurable.",
        ],

        // ── Engine 4 (Enrichment review — confirmed NOT wired on G2G's side at all, let alone measurable) ──

        'enrichment.review_throughput' => [
            'area' => 'enrichment', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => false,
            'unblock_action' => "App\\Domain\\Graph\\Enrichment\\QuarantineReviewService is marked @deprecated in its own docblock: its target table hpbrain_kg_enrichment_quarantine was never migrated (confirmed live: Schema::hasTable() is false) and no route in routes/*.php references quarantine or enrichment review at all. The centralized enrichment engine lives in hpbrain_backend. Either (a) migrate a real G2G-side review queue and wire a controller/route to it, or (b) measure enrichment review throughput from hpbrain_backend's own evaluation instead of here.",
        ],

        // ── Engine 5 (Relationship Discovery & Analytics — g2g_competency_relationship_candidates, CompetencyRelationshipGovernanceService) ──

        'relationship.candidate_review_backlog' => [
            'area' => 'relationship', 'direction' => 'down', 'gate' => false, 'tolerance' => 2.0, 'measurable_today' => true,
        ],
        'relationship.candidate_approval_rate' => [
            'area' => 'relationship', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => false,
            'unblock_action' => 'Approve or reject real g2g_competency_relationship_candidates rows via CompetencyRelationshipGovernanceController (confirmed live: all 24 existing rows for tenant 1 are still PENDING_APPROVAL — 0 have ever been reviewed).',
        ],

        // ── Engine 6 (Graph Health Monitoring — already has its own narrower evaluator, `graph-health:evaluate`; reused, not duplicated) ──

        'graph_health.governance_case_pass_rate' => [
            'area' => 'graph_health', 'direction' => 'up', 'gate' => true, 'gate_value' => 1.0, 'tolerance' => 0.0, 'measurable_today' => true,
        ],
        'graph_health.correction_acceptance_rate' => [
            'area' => 'graph_health', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => false,
            'unblock_action' => 'Approve or reject real graph_health_proposals rows through GraphHealthController (confirmed live: 0 rows exist in graph_health_proposals today).',
        ],
        // 0-100 scale (GraphQualityScorer's own scale), not 0-1 like every other metric here — tolerance is in the same units.
        'graph_health.overall_quality_score' => [
            'area' => 'graph_health', 'direction' => 'up', 'gate' => false, 'tolerance' => 5.0, 'measurable_today' => true,
        ],

        // ── Engine 7 (Graph Reasoning / Findings — FindingComposer/FindingClassifier, the Finding contract behind findings/retrieve) ──

        // Fraction of drafted claims, across all 5 registered FindingSources, that
        // FindingSufficiency could NOT decide (stayed `undetermined` rather than
        // becoming a classified Finding) — G2G's FindingComposer::fetchSafely() has
        // no per-source "rejected" count the way K-12's does, so this is computed
        // from FindingComposer::compose()'s own `undetermined` bucket instead; see
        // IntelligenceEvaluationService::findingsMetrics() for the exact arithmetic.
        'findings.undetermined_rate' => [
            'area' => 'findings', 'direction' => 'down', 'gate' => false, 'tolerance' => 0.05, 'measurable_today' => true,
        ],
        'findings.source_error_rate' => [
            'area' => 'findings', 'direction' => 'down', 'gate' => false, 'tolerance' => 0.05, 'measurable_today' => true,
        ],
        // Fraction of findings classified VALIDATED_FACT (vs HYPOTHESIS/PREDICTION)
        // by FindingClassifier — NOT a "confidence basis is measured/rule_based"
        // ratio: audited all 5 registered FindingSources and none of them ever
        // produces `confidence_basis.kind = ai_estimate` today, which would make
        // that ratio trivially 1.0 regardless of real data — a degenerate, non-
        // discriminating number this registry's own discipline refuses to report
        // as if it meant something. validated_fact_rate genuinely moves with real
        // review/verification state (FindingClassifier::classifyStructuralInference()/
        // classifyObservation()).
        'findings.validated_fact_rate' => [
            'area' => 'findings', 'direction' => 'up', 'gate' => false, 'tolerance' => 0.1, 'measurable_today' => true,
        ],
    ];

    /** @return array<string, mixed>|null */
    public function load(string $path): ?array
    {
        if (! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    /** @param  array<string, float|null>  $metrics */
    public function save(string $path, array $metrics, int $tenant): void
    {
        $payload = [
            'dataset_version' => self::DATASET_VERSION,
            'generated_at' => now()->toAtomString(),
            'tenant' => $tenant,
            'metrics' => $metrics,
        ];

        file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /**
     * Direction-aware comparison against the baseline. A metric absent from
     * `$current` is `not_measurable` regardless of what the baseline says —
     * never silently compared as if it were 0.
     *
     * @param  array<string, float|null>  $current
     * @param  array<string, mixed>|null  $baseline
     * @return array<string, array{status: string, current: float|null, baseline: float|null, delta: float|null, unblock_action?: string}>
     */
    public function compare(array $current, ?array $baseline): array
    {
        $baselineMetrics = is_array($baseline['metrics'] ?? null) ? $baseline['metrics'] : [];
        $versionMismatch = $baseline !== null && ($baseline['dataset_version'] ?? null) !== self::DATASET_VERSION;

        $report = [];

        foreach (self::METRICS as $key => $spec) {
            $value = $current[$key] ?? null;
            $before = is_numeric($baselineMetrics[$key] ?? null) ? (float) $baselineMetrics[$key] : null;

            if ($value === null) {
                // Always the same keys, 'unblock_action' included as null
                // when absent — a consumer must never need to guess which
                // keys exist for which status.
                $report[$key] = [
                    'status' => 'not_measurable',
                    'current' => null,
                    'baseline' => $before,
                    'delta' => null,
                    'unblock_action' => $spec['unblock_action'] ?? null,
                ];

                continue;
            }

            if ($spec['gate'] && abs($value - $spec['gate_value']) > 1e-9) {
                $report[$key] = ['status' => 'gate_breach', 'current' => $value, 'baseline' => $before, 'delta' => $before !== null ? round($value - $before, 4) : null, 'unblock_action' => null];

                continue;
            }

            if ($before === null) {
                $report[$key] = ['status' => 'no_baseline', 'current' => $value, 'baseline' => null, 'delta' => null, 'unblock_action' => null];

                continue;
            }

            if ($versionMismatch) {
                $report[$key] = ['status' => 'incomparable', 'current' => $value, 'baseline' => $before, 'delta' => null, 'unblock_action' => null];

                continue;
            }

            $delta = round($value - $before, 4);
            $direction = $spec['direction'];
            $regressed = $direction === 'up' ? $delta < -$spec['tolerance'] : ($direction === 'down' ? $delta > $spec['tolerance'] : false);
            $improved = $direction === 'up' ? $delta > $spec['tolerance'] : ($direction === 'down' ? $delta < -$spec['tolerance'] : false);

            $report[$key] = [
                'status' => $regressed ? 'regressed' : ($improved ? 'improved' : 'unchanged'),
                'current' => $value,
                'baseline' => $before,
                'delta' => $delta,
                'unblock_action' => null,
            ];
        }

        return $report;
    }
}
