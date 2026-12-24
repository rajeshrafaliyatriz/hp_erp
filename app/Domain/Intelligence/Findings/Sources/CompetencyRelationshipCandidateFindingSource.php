<?php

namespace App\Domain\Intelligence\Findings\Sources;

use App\Domain\AI\Support\SchemaCache;
use App\Domain\Intelligence\Findings\FindingVocabulary;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;

/**
 * Draft findings from `g2g_competency_relationship_candidates` —
 * CompetencyRelationshipDiscoveryEngine's AI-discovered candidate edges
 * (job-role-task bridges, course-development bridges, succession-link
 * overlaps), the G2G analogue of K-12's `pal_concept_relations`
 * (tagged_by=ai) source. Always `claim_kind = structural_inference`:
 * FindingClassifier's rule means VALIDATED_FACT only once a human reviewer
 * has approved the candidate (`status = APPROVED`, `reviewed_by` present),
 * HYPOTHESIS otherwise.
 */
final class CompetencyRelationshipCandidateFindingSource implements FindingSource
{
    public function __construct(private readonly SchemaCache $schema)
    {
    }

    public function key(): string
    {
        return 'g2g_competency_relationship_candidates';
    }

    public function fetch(array $filters, AiRequestScope $scope): array
    {
        // Schema::hasTable() throws on this estate's live MariaDB 10.1 — SchemaCache
        // is the established, request-memoised replacement (see its own docblock).
        if (! $this->schema->hasTable('g2g_competency_relationship_candidates')) {
            return ['available' => false, 'reason' => 'candidates_table_unavailable', 'drafts' => []];
        }

        $query = DB::table('g2g_competency_relationship_candidates')
            ->where('sub_institute_id', $scope->selectedInstituteId);

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $rows = $query->orderByDesc('id')->limit((int) ($filters['limit'] ?? 100))->get();

        $drafts = [];
        foreach ($rows as $row) {
            $drafts[] = $this->toDraft($row, $scope);
        }

        return ['available' => true, 'reason' => null, 'drafts' => $drafts];
    }

    private function toDraft(object $row, AiRequestScope $scope): array
    {
        $evidence = $row->evidence ? json_decode((string) $row->evidence, true) : [];
        $isApproved = $row->status === 'APPROVED';

        return [
            'source_key' => $this->key(),
            'source_ref' => ['table' => 'g2g_competency_relationship_candidates', 'id' => (int) $row->id],
            'tenant_scope' => ['sub_institute_id' => (int) $row->sub_institute_id, 'module' => 'knowledge_graph'],
            'finding_type' => FindingVocabulary::TYPE_RELATIONSHIP_CANDIDATE,
            'claim_kind' => FindingVocabulary::STRUCTURAL_INFERENCE,
            'statement' => sprintf(
                '%s %s may %s %s (AI-discovered, %s).',
                $row->source_label, $row->source_uid, strtolower(str_replace('_', ' ', $row->relationship_type)), $row->target_uid,
                $isApproved ? 'approved' : 'not yet reviewed'
            ),
            'entities' => [
                ['entity' => $row->source_label, 'id' => $row->source_uid, 'label' => null, 'role' => 'source'],
                ['entity' => $row->target_label, 'id' => $row->target_uid, 'label' => null, 'role' => 'target'],
            ],
            'graph_paths' => [[
                'length' => 1,
                'hops' => [[
                    'from' => ['entity' => $row->source_label, 'id' => $row->source_uid],
                    'relation' => $row->relationship_type,
                    'to' => ['entity' => $row->target_label, 'id' => $row->target_uid],
                    'curation' => $isApproved ? 'approved' : 'draft',
                ]],
            ]],
            'evidence' => [[
                'ref_type' => 'candidate_evidence',
                'id' => (string) $row->id,
                'kind' => 'competency_relationship_candidate',
                'role' => 'supporting',
                'summary' => sprintf('Discovered via %s.', $row->discovery_method),
                'verified' => $isApproved,
                'is_generated' => true,
                'graph_backed' => true,
                'observed_at' => $row->created_at,
            ]],
            'evidence_status' => $isApproved ? FindingVocabulary::EVIDENCE_SUPPORTED : FindingVocabulary::EVIDENCE_NONE,
            'confidence' => $row->confidence !== null ? (float) $row->confidence : null,
            'confidence_basis' => $row->confidence !== null ? [
                'kind' => FindingVocabulary::CONFIDENCE_RULE_BASED,
                'method' => 'g2g.relationship_discovery.'.$row->discovery_method,
                'explanation' => sprintf('Computed from the %s discovery heuristic (CompetencyRelationshipDiscoveryEngine::confidenceFromCount()).', $row->discovery_method),
            ] : ['kind' => FindingVocabulary::CONFIDENCE_NONE, 'method' => null, 'explanation' => 'No confidence value was recorded.'],
            'detected_at' => $row->created_at,
            'review' => [
                'status' => match ($row->status) {
                    'APPROVED' => FindingVocabulary::REVIEW_CONFIRMED,
                    'REJECTED' => FindingVocabulary::REVIEW_REJECTED,
                    'PENDING_APPROVAL', 'QUARANTINED' => FindingVocabulary::REVIEW_PENDING,
                    default => FindingVocabulary::REVIEW_UNREVIEWED,
                },
                'reviewed_by' => $row->reviewed_by !== null ? (string) $row->reviewed_by : null,
                'reviewed_at' => $row->reviewed_at,
                // reviewed_by on this table is always a real tbluser id (G2G has no
                // service-caller concept on this local candidate table).
                'human_attributable' => $row->reviewed_by !== null,
            ],
            'limitations' => array_values(array_filter([
                'This relationship was discovered by an algorithm, not authored by a human.',
                ! $isApproved ? 'This candidate has not been approved for use.' : null,
            ])),
            'falsifiable_by' => 'If a reviewer rejects this candidate, it is no longer treated as a real relationship.',
            'reasoning' => $evidence !== [] ? json_encode($evidence) : null,
        ];
    }
}
