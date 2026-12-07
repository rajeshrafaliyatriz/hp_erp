<?php

namespace Tests\Support;

use App\Services\Graph\CypherRunner;

/**
 * Records every Cypher statement G2gGraphProjector would have sent, instead
 * of opening a real Bolt connection. Lets the projector's tests assert on
 * exact uid/property/relationship shapes without touching Neo4j at all —
 * "safe local verification" per the Phase 1 brief, not a live write.
 */
class FakeCypherRunner implements CypherRunner
{
    /** @var list<array{cypher: string, params: array<string, mixed>}> */
    public array $calls = [];

    /** When true, every run() records the call (so a test can still see what was attempted) then throws — simulates Neo4j being unreachable. */
    public bool $shouldThrow = false;

    /**
     * uids that throw when encountered as a call's 'uid' param — lets a test
     * fail ONE specific row (a node's own MERGE call always carries 'uid')
     * while the rest of a chunk succeeds normally, instead of the
     * all-or-nothing $shouldThrow. Mutable between calls, so a test can
     * clear it mid-run to simulate "the transient failure is now resolved".
     */
    public array $failUids = [];

    /**
     * Canned answers for query(), keyed however the test finds convenient —
     * GraphReconcileCommandTest keys by the `table` or `type` param it
     * expects a given call to carry, since the command issues one query per
     * source_table/relationship-type and the fake has no real Cypher engine
     * to match against.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    public array $queryResponses = [];

    public function run(string $cypher, array $params = []): void
    {
        $this->calls[] = ['cypher' => $cypher, 'params' => $params];

        if ($this->shouldThrow) {
            throw new \RuntimeException('FakeCypherRunner: simulated Neo4j failure.');
        }

        if (isset($params['uid']) && in_array($params['uid'], $this->failUids, true)) {
            throw new \RuntimeException("FakeCypherRunner: simulated failure for uid={$params['uid']}.");
        }
    }

    public function query(string $cypher, array $params = []): array
    {
        $this->calls[] = ['cypher' => $cypher, 'params' => $params];

        if ($this->shouldThrow) {
            throw new \RuntimeException('FakeCypherRunner: simulated Neo4j failure.');
        }

        $key = $params['table'] ?? $params['type'] ?? $params['label'] ?? (isset($params['known']) ? 'UNMAPPED_RECORDS' : null);

        return $this->queryResponses[$key] ?? [['c' => 0]];
    }

    /** All calls whose Cypher contains this substring (e.g. 'MERGE (n:G2gNode'). */
    public function callsContaining(string $needle): array
    {
        return array_values(array_filter($this->calls, fn ($c) => str_contains($c['cypher'], $needle)));
    }

    public function count(): int
    {
        return count($this->calls);
    }
}
