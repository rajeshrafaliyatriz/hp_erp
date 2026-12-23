<?php

namespace Tests\Unit\Graph;

use App\Domain\KnowledgeGraph\GraphModuleBrowser;
use App\Http\Controllers\AI\GraphBrowserController;
use App\Services\Ai\AiRequestScope;
use App\Services\GraphIntelligence\GraphIntelligenceService;
use App\Services\Neo4jService;
use Illuminate\Http\Request;
use RuntimeException;
use Tests\Support\FakeNeo4jRecord;
use Tests\TestCase;

/**
 * Regression test for the confirmed leak: `GraphModuleBrowser`'s catch sites
 * (search()/findPath()/findPathSameNode()/nodeDetail()/runGraphQuery()) used
 * to return `$exception->getMessage()` — the Bolt driver's raw message, which
 * can name the connection URI and the credential that failed — straight into
 * the array `GraphBrowserController` wrapped as a 200 success, with no
 * `confidence`/`relevance`/`provenance` anywhere in the contract either.
 *
 * Three things are proven here, matching the brief's own list:
 *
 *   1. The fixed `GraphModuleBrowser::search()` never returns the raw message
 *      (it returns the fixed code `graph_unavailable` plus `unavailable: true`
 *      instead — see `GraphModuleBrowser::graphFailure()`).
 *   2. `GraphBrowserController::search()` does not propagate that into a 200 —
 *      it now 502s (see the `success()` override added to that controller).
 *   3. The NEW `GraphIntelligenceService::search()` contract — built on the
 *      now-fixed browser — carries `confidence`/`relevance`/`provenance`
 *      explicitly on its happy path. This assertion is the "did not exist
 *      before this change" half of the regression: before
 *      `GraphIntelligenceService` existed, this test could not even
 *      instantiate the class.
 */
class GraphModuleBrowserSearchSafetyTest extends TestCase
{
    private const SENSITIVE_MESSAGE = 'Connection refused to bolt://neo4j:S3cr3tP4ssw0rd@10.0.0.9:7687';

    private function stubFailingNeo4j(): void
    {
        $this->app->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = [])
            {
                throw new RuntimeException(GraphModuleBrowserSearchSafetyTest::SENSITIVE_MESSAGE);
            }
        });
    }

    public function test_a_neo4j_failure_never_leaks_its_raw_message_through_search(): void
    {
        $this->stubFailingNeo4j();

        /** @var GraphModuleBrowser $browser */
        $browser = $this->app->make(GraphModuleBrowser::class);

        $result = $browser->search('anything', 1, 30);

        $this->assertTrue($result['unavailable'] ?? false, 'a Neo4j failure must be flagged unavailable');
        $this->assertSame('graph_unavailable', $result['error'] ?? null);
        $this->assertStringNotContainsString(
            'S3cr3tP4ssw0rd',
            json_encode($result),
            'the raw Bolt driver message (and the credential inside it) must never reach the caller'
        );
    }

    public function test_the_controller_does_not_wrap_an_unavailable_search_result_as_a_200(): void
    {
        $this->stubFailingNeo4j();

        /** @var GraphBrowserController $controller */
        $controller = $this->app->make(GraphBrowserController::class);

        $request = Request::create('/api/ai/knowledge-graph/search', 'GET', ['q' => 'anything']);
        $request->attributes->set('ai_scope', new AiRequestScope(
            userId: 1,
            role: 'staff',
            selectedInstituteId: 1,
            allowedInstituteIds: [1],
            userProfileId: null,
            clientId: null,
            isAdmin: false,
            isPlatformOwner: false,
        ));

        $response = $controller->search($request);
        $body = $response->getContent();

        $this->assertSame(502, $response->getStatusCode(), 'an unavailable graph must not be answered as a 200 success');
        $this->assertStringNotContainsString('S3cr3tP4ssw0rd', $body);
        $decoded = json_decode($body, true);
        $this->assertFalse($decoded['success']);
    }

    public function test_the_new_intelligence_service_happy_path_carries_confidence_relevance_and_provenance(): void
    {
        // A real (non-throwing) result this time — the happy path.
        $rows = [
            new FakeNeo4jRecord([
                'nId' => 10, 'nLabels' => ['G2gNode', 'JobRole'],
                'nProps' => ['uid' => 'g2g:JobRole:1:10', 'title' => 'Teacher'],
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

        /** @var GraphIntelligenceService $service */
        $service = $this->app->make(GraphIntelligenceService::class);

        $scope = new AiRequestScope(
            userId: 1,
            role: 'staff',
            selectedInstituteId: 1,
            allowedInstituteIds: [1],
            userProfileId: null,
            clientId: null,
            isAdmin: false,
            isPlatformOwner: false,
        );

        $result = $service->search(['q' => 'teacher', 'limit' => 10], $scope);

        $this->assertArrayHasKey('confidence', $result, 'graph.search is not a probabilistic claim — the key must be present and null');
        $this->assertNull($result['confidence']);
        $this->assertArrayHasKey('hits', $result);
        $this->assertNotEmpty($result['hits']);

        foreach ($result['hits'] as $hit) {
            $this->assertArrayHasKey('relevance', $hit, 'search does ranked scoring nowhere yet — relevance must be present and null, never invented');
            $this->assertNull($hit['relevance']);
            $this->assertArrayHasKey('provenance', $hit);
            $this->assertArrayHasKey('explanation', $hit);
            $this->assertIsString($hit['explanation']);
            $this->assertNotSame('', $hit['explanation']);
        }
    }
}
