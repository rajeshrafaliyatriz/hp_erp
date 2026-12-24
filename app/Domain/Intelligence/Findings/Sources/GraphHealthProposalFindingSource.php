<?php

namespace App\Domain\Intelligence\Findings\Sources;

use App\Domain\AI\Support\SchemaCache;
use App\Domain\Intelligence\Findings\FindingVocabulary;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;

/**
 * Draft findings from `graph_health_proposals` — the Epic 6 graph-structure
 * correction queue, ported into this product near-verbatim from Enterprise
 * Brain. Action-name split (structural vs observation) confirmed against
 * `GraphRecommendationEngine::recommend()`'s own literal action strings —
 * same ported code, so the same two action names imply a relationship.
 *
 * GraphRecommendationEngine computes a real rule-prior confidence, but
 * GraphChangeGovernanceService::propose() does not persist it (the same
 * confirmed gap as K-12's copy of this table) — this source honestly
 * reports confidence: null rather than re-deriving a number that was
 * dropped on write.
 */
final class GraphHealthProposalFindingSource implements FindingSource
{
    private const STRUCTURAL_ACTIONS = ['merge_duplicate_entities', 'add_missing_relationship'];

    public function __construct(private readonly SchemaCache $schema)
    {
    }

    public function key(): string
    {
        return 'graph_health_proposals';
    }

    public function fetch(array $filters, AiRequestScope $scope): array
    {
        // Schema::hasTable()/hasColumn() throw on this estate's live MariaDB 10.1 —
        // SchemaCache is the established, request-memoised replacement.
        if (! $this->schema->hasTable('graph_health_proposals')) {
            return ['available' => false, 'reason' => 'graph_health_proposals_table_unavailable', 'drafts' => []];
        }

        $hasRulePrior = $this->schema->hasColumn('graph_health_proposals', 'rule_prior_confidence');

        $query = DB::table('graph_health_proposals')
            ->where('sub_institute_id', (string) $scope->selectedInstituteId);

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $rows = $query->orderByDesc('proposed_at')->limit((int) ($filters['limit'] ?? 100))->get();

        $drafts = [];
        foreach ($rows as $row) {
            $drafts[] = $this->toDraft($row, $hasRulePrior);
        }

        return ['available' => true, 'reason' => null, 'drafts' => $drafts];
    }

    private function toDraft(object $row, bool $hasRulePrior): array
    {
        $isStructural = in_array($row->action, self::STRUCTURAL_ACTIONS, true);
        $targetIds = json_decode((string) $row->target_ids, true) ?: [];
        $curation = in_array($row->status, ['approved', 'applied'], true) ? 'approved' : 'draft';

        return [
            'source_key' => $this->key(),
            'source_ref' => ['table' => 'graph_health_proposals', 'id' => $row->proposal_id],
            'tenant_scope' => ['sub_institute_id' => $row->sub_institute_id, 'module' => $row->product],
            'finding_type' => FindingVocabulary::TYPE_GRAPH_STRUCTURE_ISSUE,
            'claim_kind' => $isStructural ? FindingVocabulary::STRUCTURAL_INFERENCE : FindingVocabulary::OBSERVATION,
            'statement' => sprintf('%s: %s (category: %s).', str_replace('_', ' ', ucfirst($row->action)), $row->rationale ?: 'no rationale recorded', $row->category),
            'entities' => array_map(
                static fn ($id, $index) => ['entity' => 'GraphEntity', 'id' => (string) $id, 'label' => null, 'role' => $index === 0 ? 'subject' : 'affected'],
                $targetIds,
                array_keys($targetIds)
            ),
            'graph_paths' => $isStructural && count($targetIds) >= 2 ? [[
                'length' => 1,
                'hops' => [[
                    'from' => ['entity' => 'GraphEntity', 'id' => (string) $targetIds[0]],
                    'relation' => $row->action,
                    'to' => ['entity' => 'GraphEntity', 'id' => (string) $targetIds[1]],
                    'curation' => $curation,
                ]],
            ]] : [],
            'evidence' => [[
                'ref_type' => 'inline_computation',
                'id' => (string) $row->proposal_id,
                'kind' => $row->category,
                'role' => 'supporting',
                'summary' => (string) $row->rationale,
                'verified' => in_array($row->status, ['approved', 'applied'], true),
                'is_generated' => false,
                'graph_backed' => true,
                'observed_at' => $row->proposed_at,
            ]],
            'evidence_status' => in_array($row->status, ['approved', 'applied'], true) ? FindingVocabulary::EVIDENCE_SUPPORTED : FindingVocabulary::EVIDENCE_NONE,
            'confidence' => $hasRulePrior && ($row->rule_prior_confidence ?? null) !== null ? (float) $row->rule_prior_confidence : null,
            'confidence_basis' => $hasRulePrior && ($row->rule_prior_confidence ?? null) !== null
                ? ['kind' => FindingVocabulary::CONFIDENCE_RULE_BASED, 'method' => 'g2g.graph_health.rule_prior', 'explanation' => 'A fixed prior GraphRecommendationEngine assigns per correction rule, not a measurement of this specific case.']
                : ['kind' => FindingVocabulary::CONFIDENCE_NONE, 'method' => null, 'explanation' => 'GraphRecommendationEngine computes a rule-prior confidence, but it is not persisted on this row.'],
            'detected_at' => $row->proposed_at,
            'review' => [
                'status' => match ($row->status) {
                    'pending_approval' => FindingVocabulary::REVIEW_PENDING,
                    'approved', 'applied' => FindingVocabulary::REVIEW_CONFIRMED,
                    'rejected' => FindingVocabulary::REVIEW_REJECTED,
                    'rolled_back' => FindingVocabulary::REVIEW_SUPERSEDED,
                    default => FindingVocabulary::REVIEW_UNREVIEWED,
                },
                'reviewed_by' => $row->reviewed_by,
                'reviewed_at' => $row->reviewed_at,
                'human_attributable' => $row->reviewed_by !== null,
            ],
            'limitations' => array_values(array_filter([
                ! $hasRulePrior ? 'Confidence is not yet persisted for graph health proposals on this installation.' : null,
                $row->status === 'pending_approval' ? 'This correction has not yet been reviewed.' : null,
            ])) ?: ['This is an automatically detected graph-structure issue, not an independently verified fact.'],
            'falsifiable_by' => $isStructural ? 'If a reviewer rejects this proposal, the implied relationship is not treated as real.' : null,
            'reasoning' => $row->rationale,
        ];
    }
}
