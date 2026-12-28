<?php

namespace Tests\Unit\Graph\Health;

use App\Domain\Graph\Health\Neo4jGraphCorrectionWriter;
use App\Services\Neo4jService;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use Tests\TestCase;

/**
 * Epic 6 — `Neo4jGraphCorrectionWriter` is the one class in this epic that
 * CAN write to Neo4j, so these tests are deliberately the most conservative
 * in the whole epic: every one either stays on the `writesEnabled() === false`
 * dry-run path (the default — `config('graph.sync.writes_enabled')` is not
 * set anywhere in this repo, so it is `false` unless a test explicitly
 * overrides it) or hands the writer a FAKE `Neo4jService` that only records
 * what it was asked to run, never a real client and never a real Bolt
 * connection. Nothing here sends a real CREATE/MERGE/SET/DELETE to any
 * Neo4j instance.
 */
class Neo4jGraphCorrectionWriterTest extends TestCase
{
    public function test_apply_stays_dry_run_by_default_and_never_touches_a_client(): void
    {
        $writer = new Neo4jGraphCorrectionWriter(null);

        $result = $writer->apply(['action' => 'merge_duplicate_entities', 'proposed_patch' => ['primary_id' => 'a', 'merge_ids' => ['b']]]);

        $this->assertFalse($result['applied']);
        $this->assertSame('dry_run', $result['mode']);
    }

    public function test_rollback_stays_dry_run_by_default(): void
    {
        $writer = new Neo4jGraphCorrectionWriter(null);

        $result = $writer->rollback(['action' => 'merge_duplicate_entities', 'proposed_patch' => ['merge_ids' => ['b']]]);

        $this->assertFalse($result['rolled_back']);
        $this->assertSame('dry_run', $result['mode']);
    }

    public function test_apply_reports_unavailable_when_writes_are_enabled_but_no_client_exists(): void
    {
        Config::set('graph.sync.writes_enabled', true);

        $writer = new Neo4jGraphCorrectionWriter(null);

        $result = $writer->apply(['action' => 'merge_duplicate_entities', 'proposed_patch' => ['primary_id' => 'a', 'merge_ids' => ['b']]]);

        $this->assertFalse($result['applied']);
        $this->assertSame('unavailable', $result['mode']);
    }

    public function test_apply_recognises_merge_duplicate_entities_against_a_fake_client(): void
    {
        Config::set('graph.sync.writes_enabled', true);

        // One matched row (nodeUid=g2g:JobRole:5:2, no prior merge/archive
        // state) — an EMPTY result here would mean "nothing matched", which
        // the fixed writer now correctly reports as noop_no_match rather
        // than a false "applied: true" (the exact bug this pass fixed).
        $matchedRow = new class {
            public function get(string $key): mixed
            {
                return match ($key) {
                    'nodeUid' => 'g2g:JobRole:5:2',
                    'priorMergedInto', 'priorArchived' => null,
                    default => null,
                };
            }
        };

        $fake = new class($matchedRow) extends Neo4jService {
            public array $calls = [];

            public function __construct(private readonly object $matchedRow)
            {
            }

            public function run(string $cypher, array $params = [])
            {
                $this->calls[] = ['cypher' => $cypher, 'params' => $params];

                return [$this->matchedRow];
            }
        };

        $writer = new Neo4jGraphCorrectionWriter($fake);

        $result = $writer->apply([
            'action' => 'merge_duplicate_entities',
            'tenant_id' => '5',
            'proposed_patch' => ['primary_id' => 'g2g:JobRole:5:1', 'merge_ids' => ['g2g:JobRole:5:2']],
        ]);

        $this->assertTrue($result['applied']);
        $this->assertSame('neo4j', $result['mode']);
        $this->assertCount(1, $fake->calls);
        $this->assertStringContainsString('SET d.merged_into', $fake->calls[0]['cypher']);
        $this->assertSame('5', $fake->calls[0]['params']['tenantId']);
    }

    public function test_apply_reports_noop_no_match_when_nothing_matches(): void
    {
        Config::set('graph.sync.writes_enabled', true);

        $fake = new class extends Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = [])
            {
                return [];
            }
        };

        $writer = new Neo4jGraphCorrectionWriter($fake);

        $result = $writer->apply([
            'action' => 'merge_duplicate_entities',
            'tenant_id' => '5',
            'proposed_patch' => ['primary_id' => 'g2g:JobRole:5:1', 'merge_ids' => ['does-not-exist']],
        ]);

        $this->assertFalse($result['applied']);
        $this->assertSame('noop_no_match', $result['mode']);
    }

    public function test_apply_turns_a_thrown_exception_into_an_honest_error_shape(): void
    {
        Config::set('graph.sync.writes_enabled', true);

        $fake = new class extends Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = [])
            {
                throw new RuntimeException('Simulated Neo4j outage.');
            }
        };

        $writer = new Neo4jGraphCorrectionWriter($fake);

        $result = $writer->apply([
            'action' => 'merge_duplicate_entities',
            'proposed_patch' => ['primary_id' => 'a', 'merge_ids' => ['b']],
        ]);

        $this->assertFalse($result['applied']);
        $this->assertSame('error', $result['mode']);
        $this->assertSame('neo4j_write_failed', $result['reason']);
    }

    public function test_apply_is_a_noop_for_an_action_with_no_write_handler(): void
    {
        Config::set('graph.sync.writes_enabled', true);

        $fake = new class extends Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = [])
            {
                throw new RuntimeException('Must not be reached for an unhandled action.');
            }
        };

        $writer = new Neo4jGraphCorrectionWriter($fake);

        $result = $writer->apply(['action' => 'add_missing_relationship', 'proposed_patch' => []]);

        $this->assertFalse($result['applied']);
        $this->assertSame('noop', $result['mode']);
    }
}
