<?php

namespace App\Services;

use App\Services\Graph\Neo4jTargetGuard;
use Illuminate\Support\Facades\Log;
use Laudis\Neo4j\Authentication\Authenticate;
use Laudis\Neo4j\ClientBuilder;

class Neo4jService
{
    protected $client;

    public function __construct()
      {
        $uri = config('neo4j.uri');

        // Must run before the client is built, not after — the whole point is
        // to refuse connecting to the wrong Neo4j instance (K12/LMS+PAL's,
        // not G2G's), not to connect and then notice.
        Neo4jTargetGuard::assertAllowed(
            $uri,
            config('neo4j.expected_port'),
            config('neo4j.forbidden_ports', [])
        );

        $this->client = ClientBuilder::create()
        ->withDriver(
            'neo4j',
            $uri,
            Authenticate::basic(
                config('neo4j.username'),
                config('neo4j.password')
            )
        )
        ->build();
      }

    public function getClient()
    {
        return $this->client;
    }

    /** Thin passthrough so callers (e.g. GraphModuleBrowser) can run Cypher directly, without reaching for getClient() themselves. */
    public function run(string $cypher, array $params = [])
    {
        return $this->client->run($cypher, $params);
    }

    // ✅ ADD THIS METHOD
    public function testConnection()
    {
        try {
            $result = $this->client->run('RETURN 1 AS status');
            return 'Neo4j Connected Successfully';
        } catch (\Exception $e) {
            Log::error('Neo4j Connection Error: ' . $e->getMessage());
            return $e->getMessage();
        }
    }

    public function createOrGetNode($label, $property, $value)
{
    // Update the query to correctly use the $param syntax
    $query = "MERGE (n:$label { $property: \$value }) RETURN n";
    
    $params = ['value' => $value];
    
    // Execute the query
    $result = $this->client->run($query, $params);

    // Get the first record from the result
    $record = $result->first();

    // Check if a record exists
    if ($record) {
        // Get the node 'n' from the record
        $node = $record->get('n');

        // If the node exists, get its properties
        if ($node) {
            $nodeProperties = $node->getProperties();
            
            // Return the node properties (or you can return the node itself)
            return $nodeProperties;
        }
    }

    return null; // Return null if no node is found
}
}

