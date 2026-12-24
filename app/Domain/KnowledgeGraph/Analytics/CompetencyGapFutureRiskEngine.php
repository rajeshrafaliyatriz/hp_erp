<?php

namespace App\Domain\KnowledgeGraph\Analytics;

use Throwable;

/**
 * Future Risk for G2G — composes CompetencyGapRootCauseEngine's own gaps
 * (never a second Neo4j query): a gap's size (how far short of the
 * requirement) combined with its bus-factor (how few other people could
 * cover it) is the structural-exposure half of risk, same shape as K-12's
 * FutureRiskIndicatorDetector (failure_risk x bottleneck_percentile).
 *
 * G2G has no time-series rating history exposed anywhere today (RATED
 * carries one `ratedAt`, not a series this engine can fit a trend to), so
 * this is explicitly NOT a trend-based forecast — it projects forward from
 * a measured STRUCTURAL gap, not from a historical slope. Stated as a
 * limitation on every finding this produces, same discipline as K-12's own
 * honest scope decision.
 */
class CompetencyGapFutureRiskEngine
{
    public function __construct(private readonly CompetencyGapRootCauseEngine $rootCause)
    {
    }

    /** @return array{available: bool, reason?: string, indicators?: array<int, array<string, mixed>>} */
    public function forPerson(string $personUid, ?int $tenantId): array
    {
        try {
            $result = $this->rootCause->forPerson($personUid, $tenantId);
        } catch (Throwable) {
            return ['available' => false, 'reason' => 'root_cause_engine_unavailable'];
        }

        if (! $result['available']) {
            return ['available' => false, 'reason' => $result['reason'] ?? 'unavailable'];
        }

        $indicators = [];

        foreach ($result['gaps'] as $gap) {
            // Mandatory-only: a non-mandatory shortfall is not an operational risk
            // worth projecting forward.
            if (! $gap['is_mandatory']) {
                continue;
            }

            $gapSizeComponent = $gap['type'] === 'unassessed'
                ? 1.0
                : min(1.0, max(0.0, ($gap['required_proficiency'] - (int) $gap['rating']) / max(1, $gap['required_proficiency'])));

            $busFactorComponent = 1 / (1 + $gap['bus_factor']);
            $score = round(min(1.0, ($gapSizeComponent * 0.5) + ($busFactorComponent * 0.5)), 4);

            if ($score < 0.4) {
                continue; // not worth flagging as a forward risk
            }

            $indicators[] = $gap + [
                'risk_score' => $score,
                'gap_size_component' => round($gapSizeComponent, 4),
                'bus_factor_component' => round($busFactorComponent, 4),
            ];
        }

        return ['available' => true, 'indicators' => $indicators];
    }
}
