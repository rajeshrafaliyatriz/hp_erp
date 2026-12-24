<?php

namespace App\Domain\Intelligence\Findings\Sources;

use App\Domain\Intelligence\Findings\FindingVocabulary;
use App\Domain\KnowledgeGraph\Analytics\CompetencyGapRootCauseEngine;
use App\Services\Ai\AiRequestScope;
use Throwable;

/**
 * Draft findings from CompetencyGapRootCauseEngine — "Person X falls short
 * of JobRole Y's requirement for Competency Z" is always
 * `claim_kind = explanatory_inference` (a causal attribution), so it is
 * always HYPOTHESIS, never VALIDATED_FACT, however large the gap.
 */
final class CompetencyGapRootCauseFindingSource implements FindingSource
{
    public function __construct(private readonly CompetencyGapRootCauseEngine $engine)
    {
    }

    public function key(): string
    {
        return 'g2g_competency_gap_root_cause';
    }

    public function fetch(array $filters, AiRequestScope $scope): array
    {
        $personUid = isset($filters['person_uid']) ? (string) $filters['person_uid'] : null;

        if ($personUid === null || $personUid === '') {
            return ['available' => false, 'reason' => 'person_uid_required', 'drafts' => []];
        }

        $tenantId = $scope->isPlatformOwner ? null : $scope->selectedInstituteId;

        if ($tenantId === null) {
            return ['available' => false, 'reason' => 'platform_owner_not_scoped', 'drafts' => []];
        }

        try {
            $result = $this->engine->forPerson($personUid, $tenantId);
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'root_cause_engine_unavailable', 'drafts' => []];
        }

        if (! $result['available']) {
            return ['available' => false, 'reason' => $result['reason'], 'drafts' => []];
        }

        $drafts = [];
        foreach ($result['gaps'] as $gap) {
            $drafts[] = $this->toDraft($gap, $personUid, $tenantId);
        }

        return ['available' => true, 'reason' => null, 'drafts' => $drafts];
    }

    private function toDraft(array $gap, string $personUid, int $tenantId): array
    {
        $isUnassessed = $gap['type'] === 'unassessed';

        $statement = $isUnassessed
            ? sprintf('Person %s has never been rated on "%s", required by role "%s" (needs proficiency %d).', $personUid, $gap['competency_name'], $gap['job_role_title'], $gap['required_proficiency'])
            : sprintf('Person %s rates %d on "%s" but role "%s" requires %d — a shortfall of %d.', $personUid, $gap['rating'], $gap['competency_name'], $gap['job_role_title'], $gap['required_proficiency'], $gap['required_proficiency'] - $gap['rating']);

        return [
            'source_key' => $this->key(),
            'source_ref' => ['table' => null, 'id' => null],
            'tenant_scope' => ['sub_institute_id' => $tenantId, 'module' => 'knowledge_graph'],
            'finding_type' => FindingVocabulary::TYPE_COMPETENCY_GAP,
            'claim_kind' => FindingVocabulary::EXPLANATORY_INFERENCE,
            'statement' => $statement,
            'entities' => [
                ['entity' => 'Person', 'id' => $personUid, 'label' => null, 'role' => 'subject'],
                ['entity' => 'JobRole', 'id' => $gap['job_role_uid'], 'label' => $gap['job_role_title'], 'role' => 'context'],
                ['entity' => 'Competency', 'id' => $gap['competency_uid'], 'label' => $gap['competency_name'], 'role' => 'affected'],
            ],
            'graph_paths' => [[
                'length' => 2,
                'hops' => [
                    ['from' => ['entity' => 'Person', 'id' => $personUid], 'relation' => 'HOLDS_JOBROLE', 'to' => ['entity' => 'JobRole', 'id' => $gap['job_role_uid']], 'curation' => 'sql'],
                    ['from' => ['entity' => 'JobRole', 'id' => $gap['job_role_uid']], 'relation' => 'REQUIRES_COMPETENCY', 'to' => ['entity' => 'Competency', 'id' => $gap['competency_uid']], 'curation' => 'sql'],
                ],
            ]],
            'evidence' => [[
                'ref_type' => 'inline_computation',
                'id' => null,
                'kind' => 'competency_gap_walk',
                'role' => 'supporting',
                'summary' => $isUnassessed ? 'No RATED edge exists for this person/competency pair.' : sprintf('rating=%d, required=%d.', $gap['rating'], $gap['required_proficiency']),
                'verified' => true,
                'is_generated' => false,
                'graph_backed' => true,
                'observed_at' => now()->toIso8601String(),
            ]],
            'evidence_status' => $isUnassessed ? FindingVocabulary::EVIDENCE_NONE : FindingVocabulary::EVIDENCE_SUPPORTED,
            'confidence' => null,
            'confidence_basis' => ['kind' => FindingVocabulary::CONFIDENCE_NONE, 'method' => null, 'explanation' => 'Root-cause attribution is a ranked hypothesis, not a scored probability.'],
            'detected_at' => now()->toIso8601String(),
            'review' => ['status' => FindingVocabulary::REVIEW_NOT_REVIEWABLE, 'reviewed_by' => null, 'reviewed_at' => null, 'human_attributable' => false],
            'limitations' => array_values(array_filter([
                'G2G has no competency-to-competency dependency edge — this is a single requirement check, not a recursive causal chain.',
                $gap['sole_holder_risk'] ? 'No other person in this tenant currently meets this requirement (bus factor 0).' : null,
                $isUnassessed ? 'This is an absence of data, not a confirmed gap — treat it as a question to answer, not a deficiency to correct.' : null,
            ])),
            'falsifiable_by' => $isUnassessed
                ? 'If this person is rated on this competency and meets the requirement, this finding is falsified.'
                : 'If this person\'s rating is updated to meet or exceed the requirement, this finding is falsified.',
            'reasoning' => null,
            '_dedupe_key' => sprintf('%s:%s:%s', $personUid, $gap['job_role_uid'], $gap['competency_uid']),
        ];
    }
}
