<?php

namespace Tests\Unit\Graph;

use App\Services\Graph\Neo4jCapabilityProbe;
use App\Services\Neo4jService;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\Support\FakeNeo4jRecord;
use Tests\TestCase;

/**
 * Epic 5 crash-bug discipline for `Neo4jCapabilityProbe` — `CALL gds.version()`
 * fails on an instance without the GDS plugin (or an unreachable one), and
 * `hasGds()` must answer `false` rather than letting that `Throwable` escape.
 * Also pins the two honest, never-fabricated shapes: `semanticSimilarity()`
 * and `communityDetection()`.
 */
class Neo4jCapabilityProbeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // CACHE_STORE=array per phpunit.xml, but still per-process state —
        // clear between tests so one test's cached answer can't leak into another.
        Cache::flush();
    }

    public function test_has_gds_is_false_when_the_client_throws(): void
    {
        $this->app->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = [])
            {
                throw new RuntimeException('gds.version is not a registered procedure.');
            }
        });

        /** @var Neo4jCapabilityProbe $probe */
        $probe = $this->app->make(Neo4jCapabilityProbe::class);

        $this->assertFalse($probe->hasGds());
    }

    public function test_has_gds_is_true_when_gds_version_returns_a_row(): void
    {
        $this->app->bind(Neo4jService::class, fn () => new class([new FakeNeo4jRecord(['gdsVersion' => '2.6.0'])]) extends Neo4jService {
            public function __construct(private readonly array $rows = [])
            {
            }

            public function run(string $cypher, array $params = [])
            {
                return $this->rows;
            }
        });

        /** @var Neo4jCapabilityProbe $probe */
        $probe = $this->app->make(Neo4jCapabilityProbe::class);

        $this->assertTrue($probe->hasGds());
    }

    public function test_semantic_similarity_is_refused_honestly_rather_than_fabricated(): void
    {
        $this->app->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = [])
            {
                throw new RuntimeException('Must not be reached — semantic similarity never calls Neo4j.');
            }
        });

        /** @var Neo4jCapabilityProbe $probe */
        $probe = $this->app->make(Neo4jCapabilityProbe::class);

        $this->assertSame(['available' => false, 'reason' => 'no_embedding_source'], $probe->semanticSimilarity());
    }

    public function test_community_detection_probe_follows_has_gds(): void
    {
        $this->app->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = [])
            {
                throw new RuntimeException('Simulated Neo4j outage.');
            }
        });

        /** @var Neo4jCapabilityProbe $probe */
        $probe = $this->app->make(Neo4jCapabilityProbe::class);

        $result = $probe->communityDetection();

        $this->assertFalse($result['available']);
        $this->assertSame('gds_plugin_not_detected', $result['reason']);
    }
}
