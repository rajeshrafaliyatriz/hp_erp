<?php

namespace App\Services\Graph;

/**
 * The seam between G2gGraphProjector and an actual Bolt connection.
 *
 * Neo4jService has no way to inject a fake client (its constructor always
 * builds a real one), which is exactly why the tenant-isolation tests had to
 * stub it at the container level. Depending on this narrow interface instead
 * lets G2gGraphProjector's own tests record "what Cypher would have run"
 * without a live connection, while production code still goes through the
 * real driver via Neo4jCypherRunner.
 */
interface CypherRunner
{
    /**
     * @param  array<string, mixed>  $params
     */
    public function run(string $cypher, array $params = []): void;

    /**
     * Read-only: returns each result row as a plain associative array.
     * Separate from run() rather than reusing it with a return value, so a
     * write path (G2gGraphProjector) can keep a trivially fake-able "did
     * this get called" contract while a read path (reconciliation) gets
     * actual data back.
     *
     * @param  array<string, mixed>  $params
     * @return list<array<string, mixed>>
     */
    public function query(string $cypher, array $params = []): array;
}
