<?php

namespace App\Domain\GraphHealth\Evaluation;

use App\Domain\Graph\Health\GraphChangeGovernanceService;
use App\Domain\Graph\Health\GraphHealthDashboardService;
use App\Domain\Graph\Health\GraphHealthMonitor;
use App\Domain\Graph\Health\GraphQualityScorer;
use App\Domain\Graph\Health\GraphRecommendationEngine;
use App\Domain\Graph\Health\Neo4jGraphHealthReader;
use InvalidArgumentException;
use Throwable;

/**
 * Evaluation & Integration layer, Graph Health module. Replays
 * `GraphHealthEvaluationDataset::cases()` through the REAL
 * `GraphChangeGovernanceService` — never a reimplementation of its
 * propose/approve/reject/apply/rollback lifecycle or its tenant-isolation
 * checks. Shaped like `GraphRagEvaluationService::evaluate()` — a single
 * plain-array report, this repo's own established convention, rather than
 * a set of value-object result classes.
 *
 * Each case gets its OWN fresh `GraphChangeGovernanceService` instance in
 * its in-memory mode (no repository/writer injected), so cases never share
 * state and never touch the real `graph_health_proposals` tables or a live
 * Neo4j connection.
 *
 * WHAT THIS DOES NOT EXERCISE. Because the service is called directly
 * rather than through `GraphHealthController`, the `AiAuth`/
 * `platformright:...` route middleware never runs here, and neither does
 * the controller's own `tenantKey()`/actor-id resolution. Those are
 * already covered by `GraphHealthGovernanceRoutesAccessControlTest`
 * (middleware configuration) and `GraphHealthGovernanceTenantIsolationTest`
 * (controller behaviour). This class only proves the governance SERVICE's
 * own tenant check and status-transition rules.
 */
final class GraphHealthEvaluationService
{
    /** @return array<string, mixed> */
    public function evaluate(): array
    {
        $cases = array_map(
            fn (array $case): array => $this->runCase($case),
            GraphHealthEvaluationDataset::cases(),
        );

        return [
            'dataset_version' => GraphHealthEvaluationDataset::DATASET_VERSION,
            'generated_at' => now()->toAtomString(),
            'cases' => $cases,
            'aggregate' => $this->aggregate($cases),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $cases
     * @return array<string, mixed>
     */
    private function aggregate(array $cases): array
    {
        $total = count($cases);
        $passed = count(array_filter($cases, static fn (array $c): bool => $c['passed']));

        $byCaseType = [];
        foreach ($cases as $c) {
            $byCaseType[$c['case_type']]['total'] = ($byCaseType[$c['case_type']]['total'] ?? 0) + 1;
            $byCaseType[$c['case_type']]['passed'] = ($byCaseType[$c['case_type']]['passed'] ?? 0) + ($c['passed'] ? 1 : 0);
        }

        return [
            'total_cases' => $total,
            'passed_cases' => $passed,
            'pass_rate' => $total > 0 ? round($passed / $total, 4) : 0.0,
            'by_case_type' => $byCaseType,
        ];
    }

    /**
     * @param  array<string, mixed>  $case
     * @return array<string, mixed>
     */
    private function runCase(array $case): array
    {
        if ($case['caseType'] === GraphHealthEvaluationDataset::CASE_TYPE_QUALITY_SCAN_SMOKE) {
            return $this->runQualityScanCase($case);
        }

        return $this->runLifecycleCase($case);
    }

    /**
     * @param  array<string, mixed>  $case
     * @return array<string, mixed>
     */
    private function runLifecycleCase(array $case): array
    {
        $governance = new GraphChangeGovernanceService();
        $proposalId = (string) $case['recommendation']['id'];
        $steps = [];
        $error = null;

        try {
            foreach ($case['steps'] as $step) {
                $steps[] = $this->runStep($governance, $case['recommendation'], $proposalId, $step);
            }
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }

        $passed = $error === null && ! in_array(false, array_column($steps, 'passed'), true);

        return [
            'id' => $case['id'],
            'case_type' => $case['caseType'],
            'steps' => $steps,
            'error' => $error,
            'passed' => $passed,
        ];
    }

    /**
     * @param  array<string, mixed>  $recommendation
     * @param  array{action: string, actorTenantId: string, expected: string}  $step
     * @return array{action: string, expected: string, actual: string, passed: bool}
     */
    private function runStep(GraphChangeGovernanceService $governance, array $recommendation, string $proposalId, array $step): array
    {
        $action = $step['action'];
        $tenantId = $step['actorTenantId'];
        $actual = 'ok';

        try {
            match ($action) {
                'propose' => $governance->propose($recommendation + ['tenant_id' => $tenantId], 'graph-health-eval'),
                'approve' => $governance->approve($proposalId, $tenantId, 'graph-health-eval'),
                'reject' => $governance->reject($proposalId, $tenantId, 'graph-health-eval'),
                'apply' => $governance->applyApproved($proposalId, $tenantId, 'graph-health-eval'),
                'rollback' => $governance->rollback($proposalId, $tenantId, 'graph-health-eval'),
                default => throw new InvalidArgumentException('Unknown evaluation step action: ' . $action),
            };
        } catch (InvalidArgumentException $e) {
            // The one exception type this lifecycle ever throws, for both
            // reasons a step can legitimately fail: a cross-tenant refusal
            // ("not found") and an invalid status transition ("not pending
            // approval"/"must be approved before..."). Distinguished by
            // message content, the same signal `GraphHealthController`'s
            // own catch blocks already rely on to pick a response code.
            $actual = str_contains($e->getMessage(), 'not found') ? 'refused_not_found' : 'refused_invalid_state';
        }

        return [
            'action' => $action,
            'expected' => $step['expected'],
            'actual' => $actual,
            'passed' => $actual === $step['expected'],
        ];
    }

    /**
     * @param  array<string, mixed>  $case
     * @return array<string, mixed>
     */
    private function runQualityScanCase(array $case): array
    {
        $dashboard = new GraphHealthDashboardService(
            new GraphHealthMonitor(),
            new GraphQualityScorer(),
            new GraphRecommendationEngine(),
            new Neo4jGraphHealthReader(null),
        );

        $result = $dashboard->buildDashboardForTenant(null);

        $checks = [
            ['name' => 'neo4j_available_is_false', 'passed' => $result['neo4j_available'] === false],
            ['name' => 'scan_status_is_unavailable', 'passed' => $result['scan_status'] === 'unavailable'],
            ['name' => 'overall_score_is_null_not_fabricated', 'passed' => $result['overall']['quality']['overall_score'] === null],
            ['name' => 'grade_is_na', 'passed' => $result['overall']['quality']['grade'] === 'N/A'],
        ];

        $steps = array_map(static fn (array $check): array => [
            'action' => $check['name'],
            'expected' => 'true',
            'actual' => $check['passed'] ? 'true' : 'false',
            'passed' => $check['passed'],
        ], $checks);

        return [
            'id' => $case['id'],
            'case_type' => $case['caseType'],
            'steps' => $steps,
            'error' => null,
            'passed' => ! in_array(false, array_column($steps, 'passed'), true),
        ];
    }
}
