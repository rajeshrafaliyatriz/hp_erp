<?php

namespace Tests\Support;

/**
 * A minimal stand-in for one row of a `laudis/neo4j-php-client` result —
 * just enough to satisfy every `$row->get('key')` call `GraphModuleBrowser`
 * makes, without a real Bolt connection. Used by tests that stub
 * `Neo4jService::run()` to return a canned result shaped like a real query's
 * rows (see `GraphControllerTenantIsolationTest` for the same "stub the
 * service, never touch the live dev.triz.co.in instance" pattern this
 * extends to GraphModuleBrowser's read-heavy row-object style).
 */
class FakeNeo4jRecord
{
    public function __construct(private readonly array $values)
    {
    }

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }
}
