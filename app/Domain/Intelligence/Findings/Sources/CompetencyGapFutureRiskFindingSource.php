<?php

namespace App\Domain\Intelligence\Findings\Sources;

use App\Domain\Intelligence\Findings\FindingVocabulary;
use App\Domain\KnowledgeGraph\Analytics\CompetencyGapFutureRiskEngine;
use App\Services\Ai\AiRequestScope;
use Throwable;

/**
 * Draft findings from CompetencyGapFutureRiskEngine — always
 * `claim_kind = forecast`, so always PREDICTION, never asserts causation.
 * Not trend-based (G2G has no rating time series exposed) — a structural
 * projection from a measured gap and bus-factor exposure, stated as a
 * limitation on every finding.
 */
final class CompetencyGapFutureRiskFindingSource implements FindingSource
{
    public function __construct(private readonly CompetencyGapFutureRiskEngine $engine)
    {
    }

    public function key(): string
    {
        return 'g2g_competency_gap_future_risk';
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
            return ['available' => false, 'reason' => 'future_risk_engine_unavailable', 'drafts' => []];
        }

        if (! $result['available']) {
            return ['available' => false, 'reason' => $result['reason'], 'drafts' => []];
        }

        $drafts = [];
        foreach ($result['indicators'] as $indicator) {
            $drafts[] = $this->toDraft($indicator, $personUid, $tenantId);
        }

        return ['available' => true, 'reason' => null, 'drafts' => $drafts];
    }

    private function toDraft(array $indicator, string $personUid, int $tenantId): array
    {
        return [
            'source_key' => $this->key(),
            'source_ref' => ['table' => null, 'id' => null],
            'tenant_scope' => ['sub_institute_id' => $tenantId, 'module' => 'knowledge_graph'],
            'finding_type' => FindingVocabulary::TYPE_COMPETENCY_GAP,
            'claim_kind' => FindingVocabulary::FORECAST,
            'statement' => sprintf(
                'Person %s is at elevated risk of an operational gap on "%s" (score %.2f): a mandatory requirement for "%s" with bus factor %d.',
                $personUid, $indicator['competency_name'], $indicator['risk_score'], $indicator['job_role_title'], $indicator['bus_factor']
            ),
            'entities' => [
                ['entity' => 'Person', 'id' => $personUid, 'label' => null, 'role' => 'subject'],
                ['entity' => 'Competency', 'id' => $indicator['competency_uid'], 'label' => $indicator['competency_name'], 'role' => 'source_of_exposure'],
            ],
            'graph_paths' => [],
            'evidence' => [[
                'ref_type' => 'inline_computation',
                'id' => null,
                'kind' => 'competency_gap_future_risk',
                'role' => 'supporting',
                'summary' => sprintf('gap_size=%.4f, bus_factor_component=%.4f.', $indicator['gap_size_component'], $indicator['bus_factor_component']),
                'verified' => false,
                'is_generated' => false,
                'graph_backed' => true,
                'observed_at' => now()->toIso8601String(),
            ]],
            'evidence_status' => FindingVocabulary::EVIDENCE_SUPPORTED,
            'confidence' => $indicator['risk_score'],
            'confidence_basis' => [
                'kind' => FindingVocabulary::CONFIDENCE_RULE_BASED,
                'method' => 'g2g.future_risk.gap_size_x_bus_factor',
                'explanation' => '0.5 x competency gap size + 0.5 x bus-factor exposure (1 / (1 + other qualified holders)).',
            ],
            'detected_at' => now()->toIso8601String(),
            'review' => ['status' => FindingVocabulary::REVIEW_NOT_REVIEWABLE, 'reviewed_by' => null, 'reviewed_at' => null, 'human_attributable' => false],
            'limitations' => [
                'This is a structural projection from a measured gap and bus-factor exposure, not a time-series trend — G2G has no rating history exposed to fit a trend against.',
                'A high score means elevated exposure, not a guaranteed outcome.',
            ],
            'falsifiable_by' => 'If this person\'s rating improves to meet the requirement, or another qualified person is added, this risk is reduced.',
            'reasoning' => null,
            '_dedupe_key' => sprintf('%s:%s:%s', $personUid, $indicator['job_role_uid'], $indicator['competency_uid']),
        ];
    }
}
