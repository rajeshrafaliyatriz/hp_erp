<?php

namespace Tests\Unit\Graph\Health;

use App\Domain\Graph\Health\GraphHealthDashboardService;
use App\Domain\Graph\Health\GraphHealthMonitor;
use App\Domain\Graph\Health\GraphQualityScorer;
use App\Domain\Graph\Health\GraphRecommendationEngine;
use App\Domain\Graph\Health\Neo4jGraphHealthReader;
use App\Services\Neo4jService;
use Tests\Support\FakeNeo4jRecord;
use Tests\TestCase;

/**
 * Epic 6 — an end-to-end smoke test of the ported chain
 * (`GraphHealthMonitor` -> `GraphQualityScorer` -> `GraphRecommendationEngine`
 * -> `GraphHealthDashboardService`) feeding off the REWRITTEN
 * `Neo4jGraphHealthReader`, proving the port still behaves once G2G's own
 * `:G2gNode` shape flows through it. No real Neo4j connection: the reader is
 * built with a stubbed `Neo4jService`.
 */
class GraphHealthDashboardServiceTest extends TestCase
{
    private function makeService(?Neo4jService $neo4j): GraphHealthDashboardService
    {
        return new GraphHealthDashboardService(
            new GraphHealthMonitor(),
            new GraphQualityScorer(),
            new GraphRecommendationEngine(),
            new Neo4jGraphHealthReader($neo4j)
        );
    }

    public function test_dashboard_is_honestly_unavailable_when_neo4j_has_no_client(): void
    {
        $service = $this->makeService(null);

        $dashboard = $service->buildDashboardForTenant(5);

        $this->assertFalse($dashboard['neo4j_available']);
        $this->assertSame('unavailable', $dashboard['scan_status']);
        $this->assertNull($dashboard['overall']['quality']['overall_score']);
        $this->assertSame('N/A', $dashboard['overall']['quality']['grade']);
    }

    public function test_dashboard_scores_an_orphan_node_and_recommends_connecting_it(): void
    {
        // One JobRole node with no edges at all — GraphHealthMonitor::findOrphanNodes()
        // should flag it, and GraphRecommendationEngine should turn that into a
        // "connect_or_archive_orphan" recommendation.
        $nodeRows = [
            new FakeNeo4jRecord(['nId' => 1, 'nLabels' => ['G2gNode', 'JobRole'], 'nProps' => ['uid' => 'g2g:JobRole:5:1', 'title' => 'Orphaned Role']]),
        ];

        $client = new class($nodeRows) extends Neo4jService {
            public function __construct(private readonly array $nodeRows = [])
            {
            }

            public function run(string $cypher, array $params = [])
            {
                return str_contains($cypher, 'CALL {') ? $this->nodeRows : [];
            }
        };

        $service = $this->makeService($client);

        $dashboard = $service->buildDashboardForTenant(5);

        $this->assertTrue($dashboard['neo4j_available']);
        $this->assertSame(1, $dashboard['issues']['summary']['orphan_count']);

        $orphanRecommendations = array_values(array_filter(
            $dashboard['recommendations'],
            fn (array $r) => $r['action'] === 'connect_or_archive_orphan'
        ));

        $this->assertCount(1, $orphanRecommendations);
        $this->assertSame(['g2g:JobRole:5:1'], $orphanRecommendations[0]['target_ids']);
        // Grouped by GraphSchema family (G2G's product-equivalent) — see
        // Neo4jGraphHealthReader::shapeNode()'s own docblock.
        $this->assertArrayHasKey('competency', $dashboard['products']);
    }
}
