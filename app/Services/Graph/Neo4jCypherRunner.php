<?php

namespace App\Services\Graph;

use App\Services\Neo4jService;

/**
 * The real implementation of CypherRunner, wrapping Neo4jService's client.
 * Goes through Neo4jService (not a bare Laudis client) so every write made
 * by the graph sync pipeline still passes Neo4jTargetGuard.
 */
class Neo4jCypherRunner implements CypherRunner
{
    public function __construct(private Neo4jService $neo4j)
    {
    }

    public function run(string $cypher, array $params = []): void
    {
        $this->neo4j->getClient()->run($cypher, $params);
    }

    public function query(string $cypher, array $params = []): array
    {
        $result = $this->neo4j->getClient()->run($cypher, $params);

        $rows = [];

        foreach ($result as $record) {
            $rows[] = $record->toArray();
        }

        return $rows;
    }
}
