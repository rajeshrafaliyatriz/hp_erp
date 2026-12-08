<?php

namespace Tests\Unit\Graph;

use App\Domain\KnowledgeGraph\GraphModuleBrowser;
use App\Services\Neo4jService;
use Tests\Support\FakeNeo4jRecord;
use Tests\TestCase;

/**
 * `GraphModuleBrowser::graphForLabels()` already existed as `graphForFamily()`'s
 * own internal engine, but had no direct test and no route of its own before
 * this change exposed it as `GraphBrowserController::labelsGraph()` /
 * `GET /knowledge-graph/labels-graph` — the endpoint the Decentralized Module
 * Graphs' per-module label restriction (e.g. `lms` = [Course, Training] vs.
 * `competency` = the rest of that same GraphSchema family) depends on, since
 * `graphForFamily()` alone can't express "part of a family."
 *
 * Stubs `Neo4jService` the same way `GraphControllerTenantIsolationTest` does
 * — no real Bolt connection, a canned result shaped like the real driver's
 * iterable-of-records return — so this proves the UNION-query row mapping
 * (including the `family` field newly added to every returned node) without
 * touching the live, shared dev.triz.co.in instance.
 */
class GraphModuleBrowserLabelsTest extends TestCase
{
    public function test_graph_for_labels_merges_a_node_from_each_label_and_their_shared_edge(): void
    {
        // Two rows, because the real Cypher's OPTIONAL MATCH (n)-[r]-(m) is
        // undirected and runs once per requested label's own `n` — JobRole
        // finds its edge to Competency, and Competency independently finds
        // the same edge back to JobRole. Both must collapse to one node pair
        // and one edge, which is exactly what this test's assertions check.
        $rows = [
            new FakeNeo4jRecord([
                'nId' => 10, 'nLabels' => ['G2gNode', 'JobRole'],
                'nProps' => ['uid' => 'g2g:JobRole:5:10', 'title' => 'Teacher'],
                'rId' => 100, 'rType' => 'REQUIRES_COMPETENCY', 'rOutgoing' => true,
                'mId' => 20, 'mLabels' => ['G2gNode', 'Competency'],
                'mProps' => ['uid' => 'g2g:Competency:5:20', 'name' => 'Classroom Management'],
            ]),
            new FakeNeo4jRecord([
                'nId' => 20, 'nLabels' => ['G2gNode', 'Competency'],
                'nProps' => ['uid' => 'g2g:Competency:5:20', 'name' => 'Classroom Management'],
                'rId' => 100, 'rType' => 'REQUIRES_COMPETENCY', 'rOutgoing' => false,
                'mId' => 10, 'mLabels' => ['G2gNode', 'JobRole'],
                'mProps' => ['uid' => 'g2g:JobRole:5:10', 'title' => 'Teacher'],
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

        /** @var GraphModuleBrowser $browser */
        $browser = $this->app->make(GraphModuleBrowser::class);

        $result = $browser->graphForLabels(['JobRole', 'Competency'], 5, 12, 300, 15);

        $this->assertSame(['JobRole', 'Competency'], $result['labels']);
        $this->assertCount(2, $result['nodes'], 'the same real edge traversed from both ends must not duplicate either node');
        $this->assertCount(1, $result['edges'], 'the same real edge traversed from both ends must not duplicate the edge');

        $byEntityKey = [];
        foreach ($result['nodes'] as $node) {
            $byEntityKey[$node['entityKey']] = $node;
        }

        $this->assertSame('g2g:JobRole:5:10', $byEntityKey['JobRole']['id']);
        $this->assertSame('competency', $byEntityKey['JobRole']['family'], 'JobRole must report the real GraphSchema family it belongs to');
        $this->assertSame('g2g:Competency:5:20', $byEntityKey['Competency']['id']);
        $this->assertSame('competency', $byEntityKey['Competency']['family']);

        $edge = $result['edges'][0];
        $this->assertSame('REQUIRES_COMPETENCY', $edge['relation']);
        $this->assertSame('g2g:JobRole:5:10', $edge['source'], 'direction must be JobRole -> Competency regardless of which end supplied the row');
        $this->assertSame('g2g:Competency:5:20', $edge['target']);
    }

    public function test_graph_for_labels_short_circuits_on_an_empty_label_list_without_calling_neo4j(): void
    {
        $this->app->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = [])
            {
                throw new \RuntimeException('Neo4j must not be reached for an empty label list.');
            }
        });

        /** @var GraphModuleBrowser $browser */
        $browser = $this->app->make(GraphModuleBrowser::class);

        $this->assertSame(['labels' => [], 'nodes' => [], 'edges' => []], $browser->graphForLabels([], 5));
    }

    public function test_graph_for_labels_rejects_a_label_graphschema_does_not_know(): void
    {
        $this->app->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = [])
            {
                throw new \RuntimeException('Neo4j must not be reached for an unknown label.');
            }
        });

        /** @var GraphModuleBrowser $browser */
        $browser = $this->app->make(GraphModuleBrowser::class);

        $this->expectException(\InvalidArgumentException::class);

        $browser->graphForLabels(['NotARealLabel'], 5);
    }
}
