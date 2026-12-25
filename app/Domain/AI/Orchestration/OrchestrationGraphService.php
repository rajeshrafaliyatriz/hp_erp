<?php

namespace App\Domain\AI\Orchestration;

use App\Services\Ai\AiRequestScope;
use App\Services\Graph\Neo4jTargetGuard;
use Illuminate\Support\Facades\Log;
use Laudis\Neo4j\Authentication\Authenticate;
use Laudis\Neo4j\ClientBuilder;
use Throwable;

/**
 * Optional Neo4j Knowledge Graph integration for hp_erp (G2G / People & Competency).
 * Connects via laudis/neo4j-php-client when NEO4J_URI is configured, with graceful
 * fallback to SQL/Registry when Neo4j is not configured on this environment.
 *
 * Reads connection settings from config('neo4j.*') — never env() directly, which breaks
 * under `php artisan config:cache` — and runs every URI through the same `Neo4jTargetGuard`
 * `Neo4jService` uses, so this path can't silently connect to the wrong Neo4j instance
 * (e.g. K12/LMS+PAL's) if `.env` were ever misconfigured. A guard failure is treated like
 * any other connection failure here: logged, and the service falls back to null (SQL/Registry),
 * since callers of this class expect Neo4j to be optional rather than fatal.
 */
final class OrchestrationGraphService
{
    private mixed $client = null;
    private bool $booted = false;

    private function client(): mixed
    {
        if ($this->booted) {
            return $this->client;
        }
        $this->booted = true;

        $uri = trim((string) config('neo4j.uri', ''));
        if ($uri === '') {
            return null;
        }

        try {
            Neo4jTargetGuard::assertAllowed(
                $uri,
                config('neo4j.expected_port'),
                config('neo4j.forbidden_ports', [])
            );

            $user = (string) config('neo4j.username', 'neo4j');
            $pass = (string) config('neo4j.password', 'neo4j');
            $this->client = ClientBuilder::create()
                ->withDriver('neo4j', $uri, Authenticate::basic($user, $pass))
                ->build();
        } catch (Throwable $e) {
            Log::warning('hp_erp OrchestrationGraphService Neo4j build failed: ' . $e->getMessage());
            $this->client = null;
        }

        return $this->client;
    }

    public function isAvailable(): bool
    {
        $client = $this->client();
        if ($client === null) {
            return false;
        }

        try {
            $client->run('RETURN 1 AS ok');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<int, AgentDescriptor>  $descriptors
     * @return array{synced:bool, agents:int, edges:int, error:string|null}
     */
    public function syncRegistry(array $descriptors): array
    {
        $client = $this->client();
        if ($client === null) {
            return ['synced' => false, 'agents' => 0, 'edges' => 0, 'error' => 'NEO4J_URI is not configured for hp_erp.'];
        }

        $agents = 0;
        $edges = 0;
        try {
            foreach ($descriptors as $d) {
                $client->run(
                    'MERGE (a:AiAgent {agent_key: $key})
                     SET a.name = $name, a.product = $product, a.domain = $domain,
                         a.module = $module, a.source = $source, a.available = $available,
                         a.updated_at = datetime()
                     MERGE (pd:ProductDomain {key: $product})
                     MERGE (a)-[:BELONGS_TO_DOMAIN]->(pd)',
                    [
                        'key' => $d->key,
                        'name' => $d->name,
                        'product' => $d->product,
                        'domain' => $d->domain,
                        'module' => $d->module,
                        'source' => $d->source,
                        'available' => $d->available,
                    ]
                );
                $agents++;

                foreach ($d->entities as $entity) {
                    $client->run(
                        'MATCH (a:AiAgent {agent_key: $key})
                         MERGE (e:OntologyEntity {key: $entity})
                         MERGE (a)-[:OPERATES_ON]->(e)',
                        ['key' => $d->key, 'entity' => $entity]
                    );
                    $edges++;
                }

                foreach ($d->capabilities as $cap) {
                    $client->run(
                        'MATCH (a:AiAgent {agent_key: $key})
                         MERGE (c:AiCapability {key: $cap})
                         MERGE (a)-[:HAS_CAPABILITY]->(c)',
                        ['key' => $d->key, 'cap' => $cap]
                    );
                    $edges++;
                }
            }

            return ['synced' => true, 'agents' => $agents, 'edges' => $edges, 'error' => null];
        } catch (Throwable $e) {
            return ['synced' => false, 'agents' => $agents, 'edges' => $edges, 'error' => $e->getMessage()];
        }
    }

    /**
     * @param  array<int, string>  $entities
     * @param  array<int, string>  $capabilities
     * @return array{knowledge_graph_used:bool, candidates:array<int, array<string, mixed>>, error:string|null}
     */
    public function discoverCandidates(?string $product, array $entities, array $capabilities, int $limit = 15): array
    {
        $client = $this->client();
        if ($client === null) {
            return ['knowledge_graph_used' => false, 'candidates' => [], 'error' => null];
        }

        // With product isolation on, the graph is asked only for this product's agents (and `shared`); off, $product is untouched.
        $product = \App\Domain\AI\Core\ProductContext::current()->listingProduct($product);

        try {
            $rows = $client->run(
                'MATCH (a:AiAgent)
                 WHERE a.available = true AND a.agent_key <> $master
                   AND ($product IS NULL OR a.product = $product OR a.product = "shared")
                 OPTIONAL MATCH (a)-[:OPERATES_ON]->(e:OntologyEntity) WHERE e.key IN $entities
                 OPTIONAL MATCH (a)-[:HAS_CAPABILITY]->(c:AiCapability) WHERE c.key IN $capabilities
                 OPTIONAL MATCH (a)-[:DEPENDS_ON]->(dep:AiAgent)
                 WITH a, collect(DISTINCT e.key) AS matched_entities,
                      collect(DISTINCT c.key) AS matched_capabilities,
                      collect(DISTINCT dep.agent_key) AS dependencies,
                      (size(collect(DISTINCT e.key)) * 3 + size(collect(DISTINCT c.key)) * 4) AS graph_score
                 WHERE graph_score > 0
                 RETURN a.agent_key AS agent_key, matched_entities, matched_capabilities, dependencies, graph_score
                 ORDER BY graph_score DESC LIMIT $limit',
                [
                    'master' => CentralAgentRegistry::MASTER_AGENT_KEY,
                    'product' => ($product !== null && $product !== '' && $product !== 'all') ? $product : null,
                    'entities' => array_values($entities),
                    'capabilities' => array_values($capabilities),
                    'limit' => $limit,
                ]
            );

            $candidates = [];
            foreach ($rows as $row) {
                $candidates[] = [
                    'agent_key' => (string) $row->get('agent_key'),
                    'matched_entities' => $this->toList($row->get('matched_entities')),
                    'matched_capabilities' => $this->toList($row->get('matched_capabilities')),
                    'dependencies' => $this->toList($row->get('dependencies')),
                    'graph_score' => (int) $row->get('graph_score'),
                ];
            }

            return ['knowledge_graph_used' => true, 'candidates' => $candidates, 'error' => null];
        } catch (Throwable $e) {
            return ['knowledge_graph_used' => false, 'candidates' => [], 'error' => $e->getMessage()];
        }
    }

    public function recordRunGraph(array $runState, AiRequestScope $scope): bool
    {
        $client = $this->client();
        if ($client === null) {
            return false;
        }

        try {
            $runRef = (string) ($runState['run_reference'] ?? '');
            $client->run(
                'MERGE (r:OrchestrationRun {run_reference: $ref, sub_institute_id: $inst})
                 SET r.status = $status, r.product = $product, r.duration_ms = $ms, r.updated_at = datetime()',
                [
                    'ref' => $runRef,
                    'inst' => $scope->selectedInstituteId,
                    'status' => (string) ($runState['status'] ?? 'completed'),
                    'product' => (string) ($runState['product'] ?? 'people_competency'),
                    'ms' => (int) ($runState['duration_ms'] ?? 0),
                ]
            );

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function readRunGraph(string $runReference, int $subInstituteId): array
    {
        return ['knowledge_graph_used' => false, 'nodes' => [], 'edges' => []];
    }

    private function toList(mixed $v): array
    {
        if (is_array($v)) {
            return array_values(array_map('strval', $v));
        }
        if ($v instanceof \Traversable) {
            $out = [];
            foreach ($v as $item) {
                $out[] = (string) $item;
            }

            return $out;
        }

        return [];
    }
}
