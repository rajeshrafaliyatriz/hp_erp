<?php

namespace App\Domain\Intelligence\Findings\Sources;

use App\Domain\Intelligence\Findings\FindingVocabulary;
use App\Domain\KnowledgeGraph\Analytics\CompetencyGapPatternEngine;
use App\Services\Ai\AiRequestScope;
use Throwable;

/**
 * Draft findings from CompetencyGapPatternEngine::roleWideGapConcentration()
 * — "N% of role X's holders fall short of requirement Y" is a deterministic
 * count over real HR data (RATED/REQUIRES_COMPETENCY — human-entered, not
 * AI-discovered, unlike g2g_competency_relationship_candidates), so this
 * is `claim_kind = observation` and classifies VALIDATED_FACT.
 */
final class CompetencyGapPatternFindingSource implements FindingSource
{
    public function __construct(private readonly CompetencyGapPatternEngine $engine)
    {
    }

    public function key(): string
    {
        return 'g2g_competency_gap_pattern';
    }

    public function fetch(array $filters, AiRequestScope $scope): array
    {
        $tenantId = $scope->isPlatformOwner ? null : $scope->selectedInstituteId;

        if ($tenantId === null) {
            return ['available' => false, 'reason' => 'platform_owner_not_scoped', 'drafts' => []];
        }

        try {
            $result = $this->engine->roleWideGapConcentration($tenantId);
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'pattern_engine_unavailable', 'drafts' => []];
        }

        if (! $result['available']) {
            return ['available' => false, 'reason' => $result['reason'], 'drafts' => []];
        }

        $drafts = [];
        foreach ($result['concentrations'] as $row) {
            $drafts[] = $this->toDraft($row, $tenantId);
        }

        return ['available' => true, 'reason' => null, 'drafts' => $drafts];
    }

    private function toDraft(array $row, int $tenantId): array
    {
        return [
            'source_key' => $this->key(),
            'source_ref' => ['table' => null, 'id' => null],
            'tenant_scope' => ['sub_institute_id' => $tenantId, 'module' => 'knowledge_graph'],
            'finding_type' => FindingVocabulary::TYPE_STRUCTURAL_BOTTLENECK,
            'claim_kind' => FindingVocabulary::OBSERVATION,
            'statement' => sprintf(
                '%.0f%% of "%s" role-holders (%d of %d) fall short of the "%s" requirement (needs proficiency %d).',
                $row['share'] * 100, $row['job_role_title'], $row['short_holders'], $row['holders'], $row['competency_name'], $row['required_proficiency']
            ),
            'entities' => [
                ['entity' => 'JobRole', 'id' => $row['job_role_uid'], 'label' => $row['job_role_title'], 'role' => 'subject'],
                ['entity' => 'Competency', 'id' => $row['competency_uid'], 'label' => $row['competency_name'], 'role' => 'affected'],
            ],
            'graph_paths' => [[
                'length' => 1,
                'hops' => [['from' => ['entity' => 'JobRole', 'id' => $row['job_role_uid']], 'relation' => 'REQUIRES_COMPETENCY', 'to' => ['entity' => 'Competency', 'id' => $row['competency_uid']], 'curation' => 'sql']],
            ]],
            'evidence' => [[
                'ref_type' => 'inline_computation',
                'id' => null,
                'kind' => 'role_wide_gap_concentration',
                'role' => 'supporting',
                'summary' => sprintf('Counted across %d role-holders.', $row['holders']),
                'verified' => true,
                'is_generated' => false,
                'graph_backed' => true,
                'observed_at' => now()->toIso8601String(),
            ]],
            'evidence_status' => FindingVocabulary::EVIDENCE_SUPPORTED,
            'confidence' => null,
            'confidence_basis' => ['kind' => FindingVocabulary::CONFIDENCE_NONE, 'method' => null, 'explanation' => 'This is a measured share, not a probabilistic claim.'],
            'detected_at' => now()->toIso8601String(),
            'review' => ['status' => FindingVocabulary::REVIEW_NOT_REVIEWABLE, 'reviewed_by' => null, 'reviewed_at' => null, 'human_attributable' => false],
            'limitations' => ['A high concentration means many role-holders share a gap — it is not, by itself, evidence of why.'],
            'falsifiable_by' => null,
            'reasoning' => null,
            '_dedupe_key' => sprintf('%s:%s:%s', $tenantId, $row['job_role_uid'], $row['competency_uid']),
        ];
    }
}
