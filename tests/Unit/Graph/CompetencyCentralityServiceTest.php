<?php

namespace Tests\Unit\Graph;

use App\Domain\KnowledgeGraph\Analytics\CompetencyCentralityService;
use App\Services\Neo4jService;
use RuntimeException;
use Tests\Support\FakeNeo4jRecord;
use Tests\TestCase;

/**
 * Epic 5 crash-bug discipline for `CompetencyCentralityService` — a throwing
 * Neo4j client must never escape; `competencyFanIn()` must return
 * `['available' => false, ...]` instead. Same stubbing pattern as
 * `GraphModuleBrowserLabelsTest` — no real Bolt connection.
 */
class CompetencyCentralityServiceTest extends TestCase
{
    public function test_fan_in_reports_unavailable_instead_of_throwing(): void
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

        /** @var CompetencyCentralityService $service */
        $service = $this->app->make(CompetencyCentralityService::class);

        $result = $service->competencyFanIn(5);

        $this->assertFalse($result['available']);
        $this->assertSame('neo4j_unavailable', $result['reason']);
        $this->assertSame([], $result['competencies']);
    }

    public function test_fan_in_ranks_competencies_by_degree(): void
    {
        $rows = [
            new FakeNeo4jRecord([
                'uid' => 'g2g:Competency:5:1', 'name' => 'Classroom Management',
                'degree' => 12, 'jobRoleDegree' => 9, 'jobRoleTaskDegree' => 3,
            ]),
            new FakeNeo4jRecord([
                'uid' => 'g2g:Competency:5:2', 'name' => 'Curriculum Planning',
                'degree' => 4, 'jobRoleDegree' => 2, 'jobRoleTaskDegree' => 2,
            ]),
        ];

        $this->app->bind(Neo4jService::class, fn () => new class($rows) extends Neo4jService {
            public function __construct(private readonly array $rows = [])
            {
            }

            public function run(string $cypher, array $params = [])
            {
                return $this->rows;
            }
        });

        /** @var CompetencyCentralityService $service */
        $service = $this->app->make(CompetencyCentralityService::class);

        $result = $service->competencyFanIn(5);

        $this->assertTrue($result['available']);
        $this->assertCount(2, $result['competencies']);
        $this->assertSame(1, $result['competencies'][0]['rank']);
        $this->assertSame('g2g:Competency:5:1', $result['competencies'][0]['uid']);
        $this->assertSame(12, $result['competencies'][0]['degree']);
        $this->assertSame(9, $result['competencies'][0]['requires_competency_degree']);
        $this->assertSame(3, $result['competencies'][0]['exercises_competency_degree']);
    }
}
