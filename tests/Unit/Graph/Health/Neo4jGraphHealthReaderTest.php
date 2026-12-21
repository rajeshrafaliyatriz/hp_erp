<?php

namespace Tests\Unit\Graph\Health;

use App\Domain\Graph\Health\Neo4jGraphHealthReader;
use App\Services\Graph\GraphSchema;
use App\Services\Neo4jService;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\FakeNeo4jRecord;
use Tests\TestCase;

/**
 * Epic 6 crash-bug discipline for `Neo4jGraphHealthReader` (the full
 * rewrite, not a port) — a throwing or missing Neo4j client must never
 * escape `fetchSnapshot()`; it returns the same honest
 * `{neo4j_available: false, scan_status: 'unavailable', ...}` shape the EB
 * reference used. Also pins `expectedRelationshipsFromSchema()`'s grounding
 * in the real `GraphSchema::edges()` map, per this class's own docblock.
 */
class Neo4jGraphHealthReaderTest extends TestCase
{
    public function test_fetch_snapshot_is_unavailable_when_no_neo4j_client_is_configured(): void
    {
        $reader = new Neo4jGraphHealthReader(null);

        $snapshot = $reader->fetchSnapshot(5);

        $this->assertFalse($snapshot['neo4j_available']);
        $this->assertSame('unavailable', $snapshot['scan_status']);
        $this->assertSame([], $snapshot['nodes']);
        $this->assertSame([], $snapshot['edges']);
    }

    public function test_fetch_snapshot_reports_unavailable_instead_of_throwing(): void
    {
        $throwing = new class extends Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = [])
            {
                throw new RuntimeException('Simulated Neo4j outage.');
            }
        };

        $reader = new Neo4jGraphHealthReader($throwing);

        $snapshot = $reader->fetchSnapshot(5);

        $this->assertFalse($snapshot['neo4j_available']);
        $this->assertSame('unavailable', $snapshot['scan_status']);
        $this->assertArrayHasKey('error', $snapshot);
        // Never leak the raw exception message — see this class's own docblock
        // on why GraphModuleBrowser::search()'s equivalent leak is not copied.
        $this->assertSame('neo4j_query_failed', $snapshot['error']);
    }

    public function test_fetch_snapshot_shapes_nodes_and_edges_from_a_real_looking_result(): void
    {
        $nodeRows = [
            new FakeNeo4jRecord(['nId' => 1, 'nLabels' => ['G2gNode', 'JobRole'], 'nProps' => ['uid' => 'g2g:JobRole:5:1', 'title' => 'Teacher']]),
            new FakeNeo4jRecord(['nId' => 2, 'nLabels' => ['G2gNode', 'Competency'], 'nProps' => ['uid' => 'g2g:Competency:5:2', 'name' => 'Classroom Management']]),
        ];

        $edgeRows = [
            new FakeNeo4jRecord(['source_id' => 'g2g:JobRole:5:1', 'target_id' => 'g2g:Competency:5:2', 'type' => 'REQUIRES_COMPETENCY', 'sourceLabels' => ['G2gNode', 'JobRole']]),
        ];

        $client = new class($nodeRows, $edgeRows) extends Neo4jService {
            public function __construct(private readonly array $nodeRows = [], private readonly array $edgeRows = [])
            {
            }

            public function run(string $cypher, array $params = [])
            {
                return str_contains($cypher, 'CALL {') ? $this->nodeRows : $this->edgeRows;
            }
        };

        $reader = new Neo4jGraphHealthReader($client);

        $snapshot = $reader->fetchSnapshot(5, ['limit' => 10]);

        $this->assertTrue($snapshot['neo4j_available']);
        $this->assertSame('complete', $snapshot['scan_status']);
        $this->assertCount(2, $snapshot['nodes']);
        $this->assertCount(1, $snapshot['edges']);

        $jobRoleNode = $snapshot['nodes'][0];
        $this->assertSame('g2g:JobRole:5:1', $jobRoleNode['id']);
        $this->assertSame('JobRole', $jobRoleNode['label']);
        $this->assertSame('Teacher', $jobRoleNode['name']);
        $this->assertSame('competency', $jobRoleNode['product'], 'product falls back to the real GraphSchema family, not a fabricated value');

        $edge = $snapshot['edges'][0];
        $this->assertSame('g2g:JobRole:5:1', $edge['source_id']);
        $this->assertSame('g2g:Competency:5:2', $edge['target_id']);
        $this->assertSame('REQUIRES_COMPETENCY', $edge['type']);
    }

    public function test_unknown_family_is_rejected(): void
    {
        $reader = new Neo4jGraphHealthReader(null);

        $this->expectException(InvalidArgumentException::class);

        $reader->fetchSnapshot(5, ['family' => 'not_a_real_family']);
    }

    public function test_enterprise_brain_family_is_refused_because_it_is_not_outbox_fed(): void
    {
        $reader = new Neo4jGraphHealthReader(null);

        $this->expectException(InvalidArgumentException::class);

        $reader->fetchSnapshot(5, ['family' => GraphSchema::FAMILY_ENTERPRISE_BRAIN]);
    }

    public function test_expected_relationships_are_seeded_from_real_graph_schema_edges(): void
    {
        $map = Neo4jGraphHealthReader::expectedRelationshipsFromSchema();

        // jobrole_competency_map declares from=JobRole, type=REQUIRES_COMPETENCY.
        $this->assertArrayHasKey('JobRole', $map);
        $this->assertContains('REQUIRES_COMPETENCY', $map['JobRole']);

        // course_competency_map declares from=Course, type=DEVELOPS.
        $this->assertArrayHasKey('Course', $map);
        $this->assertContains('DEVELOPS', $map['Course']);

        // competency_kasba_item (resolver-based, from=null) must never seed a
        // label — there is no simple declared source to seed it from safely.
        foreach ($map as $label => $types) {
            $this->assertNotContains('HAS_KASBA_ITEM', $types, "label {$label} must not expect a resolver-based edge type");
        }
    }
}
