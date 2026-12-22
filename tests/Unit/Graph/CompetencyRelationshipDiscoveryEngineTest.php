<?php

namespace Tests\Unit\Graph;

use App\Domain\KnowledgeGraph\Analytics\CompetencyRelationshipDiscoveryEngine;
use App\Services\Neo4jService;
use RuntimeException;
use Tests\Support\FakeNeo4jRecord;
use Tests\TestCase;

/**
 * Epic 5 crash-bug discipline: a throwing Neo4j client must never escape
 * `CompetencyRelationshipDiscoveryEngine` — every public method returns the
 * honest `['available' => false, ...]` shape instead. Stubs `Neo4jService`
 * the same way `GraphModuleBrowserLabelsTest` does: no real Bolt connection,
 * never touching the live, shared dev.triz.co.in instance.
 */
class CompetencyRelationshipDiscoveryEngineTest extends TestCase
{
    private function bindThrowingNeo4j(): void
    {
        $this->app->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = [])
            {
                throw new RuntimeException('Simulated Neo4j outage.');
            }
        });
    }

    public function test_indirect_discovery_reports_unavailable_instead_of_throwing(): void
    {
        $this->bindThrowingNeo4j();

        /** @var CompetencyRelationshipDiscoveryEngine $engine */
        $engine = $this->app->make(CompetencyRelationshipDiscoveryEngine::class);

        $result = $engine->discoverIndirectCompetencyRequirements(5);

        $this->assertFalse($result['available']);
        $this->assertSame('neo4j_unavailable', $result['reason']);
        $this->assertSame([], $result['candidates']);
    }

    public function test_missing_succession_link_discovery_reports_unavailable_instead_of_throwing(): void
    {
        $this->bindThrowingNeo4j();

        /** @var CompetencyRelationshipDiscoveryEngine $engine */
        $engine = $this->app->make(CompetencyRelationshipDiscoveryEngine::class);

        $result = $engine->discoverMissingSuccessionLinks(5);

        $this->assertFalse($result['available']);
        $this->assertSame('neo4j_unavailable', $result['reason']);
        $this->assertSame([], $result['candidates']);
    }

    public function test_jobrole_task_bridge_produces_a_candidate_shaped_for_the_review_table(): void
    {
        $rows = [
            new FakeNeo4jRecord([
                'jobRoleUid' => 'g2g:JobRole:5:10',
                'jobRoleName' => 'Classroom Teacher',
                'competencyUid' => 'g2g:Competency:5:20',
                'competencyName' => 'Classroom Management',
                'taskUids' => ['g2g:JobRoleTask:5:1'],
                'taskCount' => 1,
            ]),
        ];

        $this->app->bind(Neo4jService::class, fn () => new class($rows) extends Neo4jService {
            public function __construct(private readonly array $rows = [])
            {
            }

            public function run(string $cypher, array $params = [])
            {
                // Only the job-role-task bridge query mentions HAS_TASK; the course
                // bridge query mentions ENROLLED_IN. Returning rows only for the
                // former keeps this test focused on one bridge at a time.
                return str_contains($cypher, 'HAS_TASK') ? $this->rows : [];
            }
        });

        /** @var CompetencyRelationshipDiscoveryEngine $engine */
        $engine = $this->app->make(CompetencyRelationshipDiscoveryEngine::class);

        $result = $engine->discoverIndirectCompetencyRequirements(5);

        $this->assertTrue($result['available']);
        $this->assertCount(1, $result['candidates']);

        $candidate = $result['candidates'][0];
        $this->assertSame('JobRole', $candidate['source_label']);
        $this->assertSame('g2g:JobRole:5:10', $candidate['source_uid']);
        $this->assertSame('Competency', $candidate['target_label']);
        $this->assertSame('g2g:Competency:5:20', $candidate['target_uid']);
        $this->assertSame('REQUIRES_COMPETENCY', $candidate['relationship_type']);
        $this->assertSame('jobrole_task_bridge', $candidate['discovery_method']);
        $this->assertGreaterThan(0.0, $candidate['confidence']);
    }
}
