<?php

namespace Tests\Feature\Intelligence;

use App\Models\auth\tbluserModel;
use App\Services\Neo4jService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeNeo4jRecord;
use Tests\TestCase;

/**
 * The Universal Graph Intelligence API — G2G's backend slice (v1), one test
 * per endpoint x {happy path, bounds-rejection, unauthorized}, per this
 * feature's own Tests requirement. Fixture shape and HTTP-over-sqlite
 * discipline modeled directly on `EnterpriseBrainGraphAuthorizationTest` and
 * `G2gContextAssemblerTest` (real routes/middleware, sqlite in-memory DB, a
 * stubbed `Neo4jService` so no real Bolt connection is ever attempted,
 * `Http::fake()` for the Enterprise Brain call since its own endpoint may not
 * be live yet — a parallel task builds it).
 */
class GraphIntelligenceEndpointsTest extends TestCase
{
    private const TENANT_A = 51;

    private const MENU_KNOWLEDGE_GRAPH = 414;

    private const PROFILE_WITH_KG = 1;

    private const PROFILE_WITHOUT_KG = 2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Http::preventStrayRequests();
        config(['cross_product.jwt_secret' => '', 'cross_product.eb_base_url' => '']);

        // One real node, returned for both graph.search (a UNION'd MATCH) and
        // graph.traverse's same-node path (fromLabel===toLabel && fromUid===toUid,
        // which runs a single simple MATCH) — see GraphModuleBrowser::findPathSameNode().
        $rows = [
            new FakeNeo4jRecord([
                'nId' => 10, 'nLabels' => ['G2gNode', 'JobRole'],
                'nProps' => ['uid' => 'g2g:JobRole:' . self::TENANT_A . ':10', 'title' => 'Teacher'],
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

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->integer('is_admin')->default(0);
            $t->integer('status')->default(1);
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('access_link')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
        });
        Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('menu_id')->nullable();
            $t->unsignedBigInteger('profile_id')->nullable();
            $t->tinyInteger('can_view')->default(0);
            $t->tinyInteger('can_add')->default(0);
            $t->tinyInteger('can_edit')->default(0);
            $t->tinyInteger('can_delete')->default(0);
            $t->string('right_view')->nullable();
            $t->string('right_add')->nullable();
            $t->string('right_edit')->nullable();
            $t->string('right_delete')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        DB::table('tblmenumaster_g2g')->insert([
            ['id' => self::MENU_KNOWLEDGE_GRAPH, 'access_link' => '/ai/knowledge-graph', 'parent_id' => 1],
        ]);
        DB::table('tbluserprofilemaster')->insert([
            ['id' => self::PROFILE_WITH_KG, 'name' => 'KG Viewer', 'role_key' => 'administrator'],
            ['id' => self::PROFILE_WITHOUT_KG, 'name' => 'No Access', 'role_key' => 'employee'],
        ]);
        DB::table('tblgroupwise_rights_g2g')->insert([
            ['menu_id' => self::MENU_KNOWLEDGE_GRAPH, 'profile_id' => self::PROFILE_WITH_KG, 'can_view' => 1],
            ['menu_id' => self::MENU_KNOWLEDGE_GRAPH, 'profile_id' => self::PROFILE_WITHOUT_KG, 'can_view' => 0],
        ]);

        // Real column set (migrations 2026_08_07_100000 + the EV-A draft
        // extension 2027_01_10_091500), so retrieveEvidence()'s verification
        // branch is genuinely exercised, not skipped for a missing column.
        Schema::create('competency_evidence', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->index();
            $t->unsignedBigInteger('user_id')->index();
            $t->string('kasba_type', 20)->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->string('source_type', 48);
            $t->unsignedBigInteger('source_id')->nullable();
            $t->string('outcome', 32)->nullable();
            $t->string('direction', 10)->nullable();
            $t->text('note')->nullable();
            $t->unsignedBigInteger('recorded_by')->nullable();
            $t->string('verification', 12)->default('system');
            $t->unsignedBigInteger('verified_by')->nullable();
            $t->dateTime('verified_at')->nullable();
            $t->timestamps();
        });

        // Same shape as G2gContextAssemblerTest's fixture (RecommendationRepository
        // reads this table directly) — hpbrain_recommendations is owned by a
        // separate product and has no migration in this repo.
        Schema::create('hpbrain_recommendations', function ($t) {
            $t->string('id');
            $t->string('tenant_id')->nullable();
            $t->string('title')->nullable();
            $t->text('description')->nullable();
            $t->string('category')->nullable();
            $t->string('priority')->nullable();
            $t->string('urgency')->nullable();
            $t->decimal('confidence', 6, 4)->nullable();
            $t->decimal('expected_roi', 10, 2)->nullable();
            $t->text('impact')->nullable();
            $t->text('cost')->nullable();
            $t->text('risk')->nullable();
            $t->string('status')->nullable();
            $t->string('reasoning_step_id')->nullable();
            $t->timestamp('created_date')->nullable();
            $t->timestamp('updated_date')->nullable();
        });
    }

    private function tokenFor(int $profileId, int $tenant): array
    {
        $id = DB::table('tbluser')->insertGetId([
            'user_name' => 'u' . uniqid(), 'sub_institute_id' => $tenant, 'user_profile_id' => $profileId,
        ]);

        return ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken];
    }

    // ── graph.search ─────────────────────────────────────────────────────

    public function test_search_happy_path_shape(): void
    {
        $response = $this->getJson('/api/ai/v1/graph/search?q=teacher', $this->tokenFor(self::PROFILE_WITH_KG, self::TENANT_A))
            ->assertOk();

        $data = $response->json('data');
        $this->assertSame('teacher', $data['term']);
        $this->assertNull($data['confidence'], 'graph.search is not a probabilistic claim');
        $this->assertNotEmpty($data['hits']);
        $hit = $data['hits'][0];
        $this->assertArrayHasKey('relevance', $hit);
        $this->assertNull($hit['relevance'], 'this repo does substring matching, not ranked scoring — no score may be invented');
        $this->assertArrayHasKey('provenance', $hit);
        $this->assertIsString($hit['explanation']);
        $this->assertNotSame('', $hit['explanation']);
    }

    public function test_search_rejects_a_limit_above_the_existing_cap_instead_of_silently_clamping_it(): void
    {
        $this->getJson('/api/ai/v1/graph/search?q=teacher&limit=101', $this->tokenFor(self::PROFILE_WITH_KG, self::TENANT_A))
            ->assertStatus(422);
    }

    public function test_search_is_denied_without_the_knowledge_graph_right(): void
    {
        $this->getJson('/api/ai/v1/graph/search?q=teacher', $this->tokenFor(self::PROFILE_WITHOUT_KG, self::TENANT_A))
            ->assertStatus(403);
    }

    public function test_search_requires_authentication(): void
    {
        $this->getJson('/api/ai/v1/graph/search?q=teacher')->assertStatus(401);
    }

    // ── graph.traverse ───────────────────────────────────────────────────

    private function traverseUrl(): string
    {
        $uid = 'g2g:JobRole:' . self::TENANT_A . ':10';

        return '/api/ai/v1/graph/traverse?from_label=JobRole&from_uid=' . $uid . '&to_label=JobRole&to_uid=' . $uid;
    }

    public function test_traverse_happy_path_shape(): void
    {
        $data = $this->getJson($this->traverseUrl(), $this->tokenFor(self::PROFILE_WITH_KG, self::TENANT_A))
            ->assertOk()
            ->json('data');

        $this->assertTrue($data['found']);
        $this->assertNull($data['confidence'], 'graph.traverse is not a probabilistic claim');
        $this->assertNotEmpty($data['nodes']);
        $node = $data['nodes'][0];
        $this->assertArrayHasKey('provenance', $node);
        $this->assertNull($node['confidence']);
        $this->assertIsString($node['explanation']);
        $this->assertNotSame('', $node['explanation']);
    }

    public function test_traverse_rejects_a_max_depth_above_the_existing_cap_instead_of_silently_clamping_it(): void
    {
        $this->getJson($this->traverseUrl() . '&max_depth=7', $this->tokenFor(self::PROFILE_WITH_KG, self::TENANT_A))
            ->assertStatus(422);
    }

    public function test_traverse_rejects_missing_required_parameters_as_a_validation_error(): void
    {
        $this->getJson('/api/ai/v1/graph/traverse?from_label=JobRole', $this->tokenFor(self::PROFILE_WITH_KG, self::TENANT_A))
            ->assertStatus(422);
    }

    public function test_traverse_is_denied_without_the_knowledge_graph_right(): void
    {
        $this->getJson($this->traverseUrl(), $this->tokenFor(self::PROFILE_WITHOUT_KG, self::TENANT_A))
            ->assertStatus(403);
    }

    public function test_traverse_requires_authentication(): void
    {
        $this->getJson($this->traverseUrl())->assertStatus(401);
    }

    // ── entity.resolve ───────────────────────────────────────────────────

    public function test_resolve_entity_happy_path_proxies_enterprise_brain_with_a_real_confidence_number(): void
    {
        config(['cross_product.jwt_secret' => 'a-shared-secret', 'cross_product.eb_base_url' => 'https://eb.example.test']);
        Http::fake([
            'eb.example.test/*' => Http::response([
                'resolved' => true,
                'confidence' => 0.87,
                'match' => ['id' => 'person_42', 'name' => 'Jane Doe'],
            ], 200),
        ]);

        $data = $this->postJson(
            '/api/ai/v1/entities/resolve',
            ['label' => 'Person', 'candidate' => ['name' => 'Jane Doe']],
            $this->tokenFor(self::PROFILE_WITHOUT_KG, self::TENANT_A) // deliberately the NON-kg profile: no extra gate applies here
        )->assertOk()->json('data');

        $this->assertTrue($data['resolved']);
        $this->assertSame(0.87, $data['confidence'], 'entity.resolve carries a REAL confidence number, unlike search/traverse');
        $this->assertSame('enterprise_brain', $data['source']);
        $this->assertIsString($data['explanation']);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/graph-intelligence/' . self::TENANT_A . '/entities/resolve')
            && $request['label'] === 'Person'
            && $request['candidate']['name'] === 'Jane Doe');
    }

    public function test_resolve_entity_rejects_a_missing_candidate_name_as_a_validation_error(): void
    {
        config(['cross_product.jwt_secret' => 'a-shared-secret', 'cross_product.eb_base_url' => 'https://eb.example.test']);

        $this->postJson(
            '/api/ai/v1/entities/resolve',
            ['label' => 'Person', 'candidate' => []],
            $this->tokenFor(self::PROFILE_WITHOUT_KG, self::TENANT_A)
        )->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_resolve_entity_requires_authentication(): void
    {
        $this->postJson('/api/ai/v1/entities/resolve', ['label' => 'Person', 'candidate' => ['name' => 'Jane Doe']])
            ->assertStatus(401);
    }

    // ── evidence.retrieve ────────────────────────────────────────────────

    public function test_retrieve_evidence_happy_path_surfaces_verification_in_explanation_with_a_null_confidence(): void
    {
        DB::table('competency_evidence')->insert([
            ['sub_institute_id' => self::TENANT_A, 'user_id' => 900, 'kasba_type' => 'skill', 'source_type' => 'task', 'source_id' => 1, 'note' => 'Completed the onboarding task.', 'verification' => 'verified', 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            ['sub_institute_id' => self::TENANT_A, 'user_id' => 900, 'kasba_type' => 'knowledge', 'source_type' => 'assessment', 'source_id' => 2, 'note' => 'Passed the quiz.', 'verification' => 'recorded', 'verified_at' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $data = $this->getJson('/api/ai/v1/evidence?user_id=900', $this->tokenFor(self::PROFILE_WITH_KG, self::TENANT_A))
            ->assertOk()
            ->json('data');

        $this->assertCount(2, $data['items']);
        $this->assertNull($data['confidence']);

        $byKind = collect($data['items'])->keyBy('kind');
        $this->assertNull($byKind['skill']['confidence'], 'competency_evidence has no native confidence column — never invented');
        $this->assertTrue($byKind['skill']['verified']);
        $this->assertSame('Status: verified.', $byKind['skill']['explanation']);

        $this->assertFalse($byKind['knowledge']['verified']);
        $this->assertSame('Status: recorded (not independently verified).', $byKind['knowledge']['explanation']);
    }

    public function test_retrieve_evidence_rejects_a_limit_above_the_cap(): void
    {
        $this->getJson('/api/ai/v1/evidence?limit=201', $this->tokenFor(self::PROFILE_WITH_KG, self::TENANT_A))
            ->assertStatus(422);
    }

    public function test_retrieve_evidence_is_denied_without_the_knowledge_graph_right(): void
    {
        $this->getJson('/api/ai/v1/evidence', $this->tokenFor(self::PROFILE_WITHOUT_KG, self::TENANT_A))
            ->assertStatus(403);
    }

    public function test_retrieve_evidence_requires_authentication(): void
    {
        $this->getJson('/api/ai/v1/evidence')->assertStatus(401);
    }

    // ── recommend ────────────────────────────────────────────────────────

    public function test_recommend_happy_path_adds_a_deterministic_explanation_without_breaking_the_existing_shape(): void
    {
        DB::table('hpbrain_recommendations')->insert([
            'id' => 'rec-1', 'tenant_id' => (string) self::TENANT_A, 'title' => 'Close the skills gap',
            'description' => 'Because the evidence says so.', 'category' => 'retention', 'priority' => 'high',
            'urgency' => 'now', 'confidence' => 0.8123, 'status' => 'open',
            'created_date' => now(), 'updated_date' => now(),
        ]);

        $data = $this->getJson('/api/ai/v1/recommendations', $this->tokenFor(self::PROFILE_WITH_KG, self::TENANT_A))
            ->assertOk()
            ->json('data');

        $this->assertTrue($data['available']);
        $this->assertCount(1, $data['items']);
        $item = $data['items'][0];
        // The existing shape is untouched (RecommendationRepository::present()).
        $this->assertSame('rec-1', $item['id']);
        $this->assertSame(0.8123, $item['confidence'], 'recommend carries the REAL confidence the existing resolver already computes');
        $this->assertIsString($item['explanation']);
        $this->assertNotSame('', $item['explanation']);
    }

    public function test_recommend_rejects_a_limit_above_the_cap(): void
    {
        $this->getJson('/api/ai/v1/recommendations?limit=201', $this->tokenFor(self::PROFILE_WITH_KG, self::TENANT_A))
            ->assertStatus(422);
    }

    public function test_recommend_is_denied_without_the_knowledge_graph_right(): void
    {
        $this->getJson('/api/ai/v1/recommendations', $this->tokenFor(self::PROFILE_WITHOUT_KG, self::TENANT_A))
            ->assertStatus(403);
    }

    public function test_recommend_requires_authentication(): void
    {
        $this->getJson('/api/ai/v1/recommendations')->assertStatus(401);
    }

    // ── graph.reason ─────────────────────────────────────────────────────

    public function test_reason_happy_path_shape(): void
    {
        $data = $this->getJson('/api/ai/v1/graph/reason', $this->tokenFor(self::PROFILE_WITH_KG, self::TENANT_A))
            ->assertOk()
            ->json('data');

        $this->assertArrayHasKey('findings', $data);
        $this->assertArrayHasKey('restricted', $data);
        $this->assertArrayHasKey('reason', $data);
        $this->assertFalse($data['restricted']);
        $this->assertIsArray($data['findings']);

        foreach ($data['findings'] as $finding) {
            $this->assertArrayHasKey('signal_key', $finding);
            $this->assertArrayHasKey('domain', $finding);
            $this->assertArrayHasKey('severity', $finding);
            $this->assertArrayHasKey('confidence', $finding);
            $this->assertSame('kind', $finding['confidence']['model']);
            $this->assertContains($finding['confidence']['value'], ['measured', 'rule_based', 'ai_estimate']);
            $this->assertNull($finding['graph_path'], 'G2G has no graph-path concept for this capability');
            $this->assertFalse($finding['governed']);
            $this->assertFalse($finding['persisted']);
            $this->assertNotEmpty($finding['evidence'], 'an insight without evidence is an opinion — Insight itself refuses to construct one');
        }
    }

    /**
     * graph.reason has NO `platformright:/ai/knowledge-graph,view` gate (unlike
     * the other four capabilities) — InsightService::run() authorises each
     * detector on its own, so a caller without that specific right still gets a
     * 200, just with every detector's own access rules applied internally.
     */
    public function test_reason_does_not_require_the_knowledge_graph_right(): void
    {
        $this->getJson('/api/ai/v1/graph/reason', $this->tokenFor(self::PROFILE_WITHOUT_KG, self::TENANT_A))
            ->assertOk();
    }

    public function test_reason_accepts_a_domain_filter(): void
    {
        $data = $this->getJson('/api/ai/v1/graph/reason?domain=hr', $this->tokenFor(self::PROFILE_WITH_KG, self::TENANT_A))
            ->assertOk()
            ->json('data');

        foreach ($data['findings'] as $finding) {
            $this->assertSame('hr', $finding['domain']);
        }
    }

    // A user with no sub_institute_id, or an inactive one, is refused earlier —
    // by AiContextHydrator (422) or AiAuth (401) respectively — before this
    // capability's own code ever runs via this HTTP route. GraphReasoningService's
    // own IntelligenceDenied-throwing checks (defense in depth, for any caller
    // that reaches it some other way) are exercised directly, not through HTTP,
    // in GraphReasoningServiceTest.

    public function test_reason_requires_authentication(): void
    {
        $this->getJson('/api/ai/v1/graph/reason')->assertStatus(401);
    }
}
