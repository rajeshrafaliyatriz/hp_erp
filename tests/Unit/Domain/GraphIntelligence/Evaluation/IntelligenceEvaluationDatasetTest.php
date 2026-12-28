<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\GraphIntelligence\Evaluation;

use App\Domain\GraphIntelligence\Evaluation\IntelligenceEvaluationDataset;
use Tests\TestCase;

/**
 * Pure structural sanity for the dataset — no database, no HTTP. Catches the
 * class of bug "a copy-pasted case keeps the previous case's id" before it
 * ever reaches a real run.
 */
class IntelligenceEvaluationDatasetTest extends TestCase
{
    public function test_every_case_id_is_unique(): void
    {
        $ids = array_column(IntelligenceEvaluationDataset::cases(), 'id');

        $this->assertSame($ids, array_unique($ids), 'duplicate case id found');
        $this->assertNotEmpty($ids);
    }

    public function test_every_case_declares_a_known_case_type_and_expected_outcome(): void
    {
        $known = ['unauthenticated', 'no_right', 'exempt_allowed', 'exempt_allowed_faked_eb', 'cross_tenant_isolation'];

        foreach (IntelligenceEvaluationDataset::cases() as $case) {
            $this->assertArrayHasKey('id', $case);
            $this->assertArrayHasKey('caseType', $case);
            $this->assertContains($case['caseType'], $known, "{$case['id']}: unknown caseType");
            $this->assertArrayHasKey('expected', $case, "{$case['id']}: missing expected outcome");
        }
    }

    public function test_every_generic_case_declares_method_and_route(): void
    {
        foreach (IntelligenceEvaluationDataset::cases() as $case) {
            if ($case['caseType'] === 'cross_tenant_isolation') {
                continue; // handled specially — see IntelligenceEvaluationService::crossTenantIsolationCase()
            }

            $this->assertArrayHasKey('method', $case, "{$case['id']}: missing method");
            $this->assertContains($case['method'], ['GET', 'POST'], "{$case['id']}: method must be GET or POST");
            $this->assertArrayHasKey('route', $case, "{$case['id']}: missing route");
            $this->assertNotSame('', $case['route'], "{$case['id']}: route must not be empty");
        }
    }

    public function test_no_right_cases_declare_the_menu_and_action_they_are_gated_by(): void
    {
        $knownMenus = [
            IntelligenceEvaluationDataset::MENU_KNOWLEDGE_GRAPH,
            IntelligenceEvaluationDataset::MENU_KNOWLEDGE_GRAPH_HEALTH,
            IntelligenceEvaluationDataset::MENU_KNOWLEDGE_GRAPH_COMPETENCY_RELATIONSHIPS,
        ];

        foreach (IntelligenceEvaluationDataset::cases() as $case) {
            if ($case['caseType'] !== 'no_right') {
                continue;
            }

            $this->assertContains($case['gate'], $knownMenus, "{$case['id']}: gate must be one of the dataset's own confirmed menu ids");
            $this->assertContains($case['action'], ['view', 'add', 'edit', 'delete'], "{$case['id']}: action must be a real MenuRight action");
            $this->assertSame('refused_403', $case['expected'], "{$case['id']}: a no_right case must expect refused_403");
        }
    }

    public function test_unauthenticated_cases_expect_401(): void
    {
        foreach (IntelligenceEvaluationDataset::cases() as $case) {
            if ($case['caseType'] === 'unauthenticated') {
                $this->assertSame('refused_401', $case['expected'], "{$case['id']}");
            }
        }
    }

    public function test_the_dataset_covers_every_knowledge_graph_view_gated_v1_endpoint_from_routes_ai_graph_intelligence_v1(): void
    {
        $endpoints = ['v1/graph/search', 'v1/graph/traverse', 'v1/evidence', 'v1/recommendations', 'v1/findings/retrieve', 'v1/graph/patterns', 'v1/graph/root-cause', 'v1/graph/risk-indicators'];
        $routes = array_column(IntelligenceEvaluationDataset::cases(), 'route');

        foreach ($endpoints as $endpoint) {
            $this->assertContains($endpoint, $routes, "{$endpoint} is not exercised by this dataset");
        }
    }

    public function test_exactly_one_cross_tenant_isolation_case_exists(): void
    {
        $cases = array_values(array_filter(
            IntelligenceEvaluationDataset::cases(),
            static fn (array $c): bool => $c['caseType'] === 'cross_tenant_isolation'
        ));

        $this->assertCount(1, $cases);
        $this->assertSame('isolated', $cases[0]['expected']);
    }
}
