<?php

namespace Tests\Feature\SharedContext;

use App\Domain\SharedContext\ContextAssembler;
use App\Domain\SharedContext\ContextObject;
use App\Domain\SharedContext\Rejected;
use App\Models\auth\tbluserModel;
use App\Services\Ai\AiRequestScope;
use App\Services\Neo4jService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `App\Domain\SharedContext\ContextAssembler` (the G2G `ContextAssemblyContract`
 * implementation) and its one new HTTP face, `GET /api/ai/shared-context/{entityType}/{entityId}`.
 *
 * Modeled directly on `EnterpriseBrainGraphAuthorizationTest` — real HTTP
 * requests over the sqlite in-memory test database, a stubbed `Neo4jService`
 * so no real Bolt connection is ever attempted, and the same tenant/role
 * fixture shape (`tbluser` + `tbluserprofilemaster` + the platform-right
 * menu rows). A second group of tests at the bottom re-proves
 * `ContextGraphController::show()` still behaves exactly as it did before
 * `KgAnchorResolver` was extracted out of it — no dedicated test covered
 * that controller before this change, so this is also that regression
 * test's first appearance, not merely a re-run of an existing one.
 */
class G2gContextAssemblerTest extends TestCase
{
    private const TENANT_A = 301;

    private const TENANT_B = 404;

    private const MENU_KNOWLEDGE_GRAPH = 414;

    private const MENU_RECOMMENDATIONS = 415;

    private const PROFILE_ADMINISTRATOR = 1;

    private const PROFILE_EXECUTIVE = 2;

    private const PROFILE_STAFF = 3;

    private const PROFILE_PLATFORM_OWNER = 4;

    /** Counts every call `GraphModuleBrowser` makes through the stubbed `Neo4jService::run()`, across the whole test. */
    /**
     * PUBLIC, DELIBERATELY. The stubbed `Neo4jService::run()` below is an
     * anonymous class with no inheritance relationship to this one — a
     * `private` static property is not reachable from it via
     * `G2gContextAssemblerTest::$neo4jCalls++`, which throws a visibility
     * `Error`. That `Error` is a `Throwable`, so `GraphModuleBrowser::
     * nodeDetail()`'s own try/catch silently swallowed it into an `error`
     * key on every real lookup this stub ever served — invisible to every
     * assertion before this one, since the pre-fix code conflated
     * "not yet synced" and "lookup failed" into the same message (exactly
     * the gap Shared Context Graph Phase 1 closes). Found via that fix.
     */
    public static int $neo4jCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        self::$neo4jCalls = 0;

        // No real Bolt connection is ever attempted. run() always succeeds
        // with an empty result — the same "graph not synced yet" shape
        // GraphModuleBrowser::nodeDetail() already treats as a normal,
        // honest degrade (node === null), never an error. A denied request
        // must never even reach this, which the call counter proves.
        $this->app->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct() {}

            public function run(string $cypher, array $params = []): array
            {
                G2gContextAssemblerTest::$neo4jCalls++;

                return [];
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
        Schema::create('platform_owners', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->timestamp('revoked_at')->nullable();
        });
        Schema::create('g2g_event', function ($t) {
            $t->id();
            $t->string('event_uuid');
            $t->string('type');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity_type')->nullable();
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->text('payload')->nullable();
            $t->text('metadata')->nullable();
            $t->string('correlation_id')->nullable();
            $t->string('causation_id')->nullable();
            $t->string('idempotency_key')->nullable();
            $t->string('occurred_at')->nullable();
            $t->string('recorded_at')->nullable();
        });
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
        // Full column set `App\Domain\AI\Support\AiAuditLogger::record()`
        // actually inserts — a narrower fixture here silently drops every
        // write via that method's own try/catch (the exact "ai_audit_logs
        // missing columns" class of bug this initiative already hit once,
        // for K-12's own audit table).
        Schema::create('ai_audit_logs', function ($t) {
            $t->id();
            $t->string('request_id')->nullable();
            $t->string('event_type')->nullable();
            $t->string('actor_type')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('actor_label')->nullable();
            $t->string('subject_entity_key')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('related_type')->nullable();
            $t->unsignedBigInteger('related_id')->nullable();
            $t->string('outcome')->nullable();
            $t->string('message')->nullable();
            $t->text('payload')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('hpbrain_reasoning_steps', function ($t) {
            $t->string('id');
            $t->string('tenant_id')->nullable();
            $t->text('description')->nullable();
            $t->integer('step_order')->nullable();
            $t->decimal('confidence_score', 6, 4)->nullable();
            $t->string('case_id')->nullable();
            $t->string('signal_id')->nullable();
            $t->timestamp('created_date')->nullable();
        });
        Schema::create('hpbrain_signals', function ($t) {
            $t->string('id');
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->string('related_entity_type')->nullable();
            $t->unsignedBigInteger('related_entity_id')->nullable();
        });
        Schema::create('tenant_setting', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key');
            $t->string('setting_value')->nullable();
        });

        // ContextGraphController::decisionHistory() (pre-existing, untouched
        // by this change) uses MySQL's JSON_EXTRACT()/JSON_UNQUOTE() — not
        // natively available under the sqlite test connection. Registered
        // here, test-only, so the regression tests below can exercise that
        // unmodified method's real SQL rather than skip it; no production
        // file changes.
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('JSON_EXTRACT', function (?string $json, string $path) {
            $decoded = json_decode((string) $json, true);
            $key = ltrim($path, '$.');

            return is_array($decoded) && array_key_exists($key, $decoded) ? json_encode($decoded[$key]) : null;
        }, 2);
        $pdo->sqliteCreateFunction('JSON_UNQUOTE', function (?string $value) {
            return $value === null ? null : trim($value, '"');
        }, 1);

        DB::table('tblmenumaster_g2g')->insert([
            ['id' => self::MENU_KNOWLEDGE_GRAPH, 'access_link' => '/ai/knowledge-graph', 'parent_id' => 1],
            ['id' => self::MENU_RECOMMENDATIONS, 'access_link' => '/ai/recommendations', 'parent_id' => 1],
        ]);

        DB::table('tbluserprofilemaster')->insert([
            ['id' => self::PROFILE_ADMINISTRATOR, 'name' => 'Administrator', 'role_key' => 'administrator'],
            ['id' => self::PROFILE_EXECUTIVE, 'name' => 'Executive', 'role_key' => 'executive'],
            ['id' => self::PROFILE_STAFF, 'name' => 'HR Manager', 'role_key' => 'hr_manager'],
            // Deliberately 'employee' — proves the platform_owners flag wins
            // over the role->category mapping rather than this profile's own.
            ['id' => self::PROFILE_PLATFORM_OWNER, 'name' => 'Platform Owner', 'role_key' => 'employee'],
        ]);

        // Every profile holds the knowledge-graph screen right — this gate
        // is profile-based, not tenant-based (same discipline
        // EnterpriseBrainGraphAuthorizationTest's category 4 documents),
        // which is why the cross-tenant test below reaches the controller
        // at all rather than being stopped earlier by this middleware.
        DB::table('tblgroupwise_rights_g2g')->insert([
            ['menu_id' => self::MENU_KNOWLEDGE_GRAPH, 'profile_id' => self::PROFILE_ADMINISTRATOR, 'can_view' => 1],
            ['menu_id' => self::MENU_KNOWLEDGE_GRAPH, 'profile_id' => self::PROFILE_EXECUTIVE, 'can_view' => 1],
            ['menu_id' => self::MENU_KNOWLEDGE_GRAPH, 'profile_id' => self::PROFILE_STAFF, 'can_view' => 1],
            ['menu_id' => self::MENU_KNOWLEDGE_GRAPH, 'profile_id' => self::PROFILE_PLATFORM_OWNER, 'can_view' => 1],
            ['menu_id' => self::MENU_RECOMMENDATIONS, 'profile_id' => self::PROFILE_ADMINISTRATOR, 'can_view' => 1],
        ]);

        Cache::flush();
    }

    // ── fixture helpers ──────────────────────────────────────────────────

    private function userId(int $profileId, int $tenant): int
    {
        return DB::table('tbluser')->insertGetId([
            'user_name' => 'u' . uniqid(), 'sub_institute_id' => $tenant, 'user_profile_id' => $profileId,
        ]);
    }

    private function tokenForUserId(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('t')->plainTextToken];
    }

    private function personIn(int $tenant): int
    {
        return DB::table('tbluser')->insertGetId([
            'user_name' => 'person' . uniqid(), 'sub_institute_id' => $tenant,
        ]);
    }

    private function markPlatformOwner(int $userId): void
    {
        DB::table('platform_owners')->insert(['user_id' => $userId, 'revoked_at' => null]);
    }

    // ── category 1: happy path, administrator / executive, own tenant ──

    public function test_administrator_can_assemble_shared_context_for_a_person_in_their_own_tenant(): void
    {
        $admin = $this->userId(self::PROFILE_ADMINISTRATOR, self::TENANT_A);
        $person = $this->personIn(self::TENANT_A);

        $response = $this->getJson(
            "/api/ai/shared-context/Person/{$person}",
            $this->tokenForUserId($admin)
        )->assertOk();

        $data = $response->json('data');

        $this->assertSame(1, $data['context_schema_version']);
        $this->assertSame(self::TENANT_A, $data['tenant_id']);
        $this->assertSame($admin, $data['user_id']);
        $this->assertSame('administrator', $data['role']);
        $this->assertSame('admin', $data['role_category']);
        $this->assertSame('Person', $data['entity_type']);
        $this->assertSame($person, $data['entity_id']);
        $this->assertSame('authorized', $data['access_control_result']);
        $this->assertNotEmpty($data['trace_id']);
        $this->assertSame($data['authorization_scope']['selected_institute_id'], self::TENANT_A);

        // The optional g2g_event row this call writes — type, tenant and
        // correlation_id (reused for the trace id) all line up.
        $event = DB::table('g2g_event')->where('type', 'context.assembled')->first();
        $this->assertNotNull($event);
        $this->assertSame(self::TENANT_A, (int) $event->sub_institute_id);
        $this->assertSame($data['trace_id'], $event->correlation_id);
    }

    public function test_executive_can_also_assemble_shared_context_and_is_also_categorised_admin(): void
    {
        $exec = $this->userId(self::PROFILE_EXECUTIVE, self::TENANT_A);
        $person = $this->personIn(self::TENANT_A);

        $data = $this->getJson("/api/ai/shared-context/Person/{$person}", $this->tokenForUserId($exec))
            ->assertOk()
            ->json('data');

        $this->assertSame('executive', $data['role']);
        $this->assertSame('admin', $data['role_category']);
    }

    // ── category 2: a platform_owners account spanning tenants ─────────

    public function test_a_platform_owner_can_assemble_context_for_a_different_tenant_than_their_own(): void
    {
        $owner = $this->userId(self::PROFILE_PLATFORM_OWNER, self::TENANT_A);
        $this->markPlatformOwner($owner);
        $personInOtherTenant = $this->personIn(self::TENANT_B);

        $headers = $this->tokenForUserId($owner) + ['X-AI-Institute-Id' => (string) self::TENANT_B];

        $data = $this->getJson("/api/ai/shared-context/Person/{$personInOtherTenant}", $headers)
            ->assertOk()
            ->json('data');

        $this->assertSame(self::TENANT_B, $data['tenant_id'], 'a platform owner may act on a tenant other than their own');
        $this->assertSame($personInOtherTenant, $data['entity_id']);
        // Role stays the real role_key ('employee'); category is overridden
        // to platform_admin by the platform_owners flag, not by the role.
        $this->assertSame('employee', $data['role']);
        $this->assertSame('platform_admin', $data['role_category']);
    }

    // ── category 3: a staff-level role scoped to its own tenant ─────────

    public function test_a_staff_role_is_scoped_to_its_own_tenant_and_categorised_staff(): void
    {
        $staff = $this->userId(self::PROFILE_STAFF, self::TENANT_A);
        $person = $this->personIn(self::TENANT_A);

        $data = $this->getJson("/api/ai/shared-context/Person/{$person}", $this->tokenForUserId($staff))
            ->assertOk()
            ->json('data');

        $this->assertSame(self::TENANT_A, $data['tenant_id']);
        $this->assertSame('hr_manager', $data['role']);
        $this->assertSame('staff', $data['role_category']);
    }

    // ── category 4: cross-tenant attempt → unauthorized ─────────────────

    public function test_a_cross_tenant_attempt_is_denied_before_any_neo4j_call(): void
    {
        $admin = $this->userId(self::PROFILE_ADMINISTRATOR, self::TENANT_A);
        $personInOtherTenant = $this->personIn(self::TENANT_B);

        $this->getJson("/api/ai/shared-context/Person/{$personInOtherTenant}", $this->tokenForUserId($admin))
            ->assertStatus(403);

        $this->assertSame(0, self::$neo4jCalls, 'a denied request must never reach the knowledge graph at all');
    }

    public function test_an_unauthenticated_caller_gets_401_before_any_scope_or_entity_check(): void
    {
        $this->getJson('/api/ai/shared-context/Person/1')->assertStatus(401);
        $this->assertSame(0, self::$neo4jCalls);
    }

    // ── category 5: unknown entity → not_found ──────────────────────────

    public function test_an_unknown_entity_id_returns_not_found(): void
    {
        $admin = $this->userId(self::PROFILE_ADMINISTRATOR, self::TENANT_A);

        $this->getJson('/api/ai/shared-context/Person/999999999', $this->tokenForUserId($admin))
            ->assertStatus(404);
    }

    // ── category 6 & 7: contract-level cases the fixed route shape cannot
    //    express on its own (a route with {entityType}/{entityId} segments
    //    always carries both) — exercised directly against the assembler,
    //    the same object the controller calls, with a hand-built
    //    AiRequestScope standing in for what AiContextHydrator would have
    //    resolved. ──────────────────────────────────────────────────────

    private function assembler(): ContextAssembler
    {
        return $this->app->make(ContextAssembler::class);
    }

    private function scopeFor(int $tenant, string $role = 'administrator', bool $isPlatformOwner = false): AiRequestScope
    {
        return new AiRequestScope(
            userId: 9001,
            role: $role,
            selectedInstituteId: $tenant,
            allowedInstituteIds: [$tenant],
            userProfileId: null,
            clientId: null,
            isAdmin: $role === 'administrator',
            isPlatformOwner: $isPlatformOwner,
        );
    }

    public function test_entity_type_without_entity_id_is_rejected_as_ambiguous_scope(): void
    {
        $result = $this->assembler()->assemble([
            ContextAssembler::SCOPE_KEY => $this->scopeFor(self::TENANT_A),
            'entity_type' => 'Person',
        ]);

        $this->assertInstanceOf(Rejected::class, $result);
        $this->assertSame(Rejected::AMBIGUOUS_SCOPE, $result->reason);
    }

    public function test_entity_id_without_entity_type_is_also_rejected_as_ambiguous_scope(): void
    {
        $result = $this->assembler()->assemble([
            ContextAssembler::SCOPE_KEY => $this->scopeFor(self::TENANT_A),
            'entity_id' => 5,
        ]);

        $this->assertInstanceOf(Rejected::class, $result);
        $this->assertSame(Rejected::AMBIGUOUS_SCOPE, $result->reason);
    }

    public function test_a_scope_naming_no_entity_and_no_task_is_not_an_error_and_returns_a_valid_sparse_context(): void
    {
        $result = $this->assembler()->assemble([
            ContextAssembler::SCOPE_KEY => $this->scopeFor(self::TENANT_A),
        ]);

        $this->assertInstanceOf(ContextObject::class, $result);
        $this->assertSame(1, $result->contextSchemaVersion);
        $this->assertSame(self::TENANT_A, $result->tenantId);
        $this->assertNull($result->entityType);
        $this->assertNull($result->entityId);
        $this->assertSame([], $result->knowledgeRefs);
        $this->assertNull($result->situation);
        $this->assertNull($result->taskId);
        $this->assertNull($result->decisionId);
        $this->assertSame([], $result->evidenceRefs);
        $this->assertSame('authorized', $result->accessControlResult);
    }

    public function test_assemble_without_a_resolved_ai_request_scope_is_a_programming_error_not_a_rejection(): void
    {
        // Identity must come EXCLUSIVELY from a resolved AiRequestScope —
        // never from a raw scope value a caller could set. Omitting it
        // entirely (as if a call site tried to build scope from request
        // input directly) must fail loudly, the same way
        // AiController::scope() raises when AiContextHydrator didn't run.
        $this->expectException(\InvalidArgumentException::class);

        $this->assembler()->assemble(['tenant_id' => self::TENANT_A, 'entity_type' => 'Person', 'entity_id' => 1]);
    }

    // ── task_id naming a recommendation populates decision context ─────

    public function test_a_task_id_naming_a_recommendation_populates_decision_fields_via_explain(): void
    {
        DB::table('hpbrain_reasoning_steps')->insert([
            'id' => 'step-1', 'tenant_id' => (string) self::TENANT_A, 'description' => 'reasoning',
            'step_order' => 1, 'confidence_score' => 0.9, 'case_id' => null, 'signal_id' => null,
            'created_date' => now(),
        ]);
        DB::table('hpbrain_recommendations')->insert([
            'id' => 'rec-1', 'tenant_id' => (string) self::TENANT_A, 'title' => 'Do the thing',
            'description' => 'Because the evidence says so.', 'category' => 'retention', 'priority' => 'high',
            'urgency' => 'now', 'confidence' => 0.8123, 'status' => 'open', 'reasoning_step_id' => 'step-1',
            'created_date' => now(), 'updated_date' => now(),
        ]);

        $result = $this->assembler()->assemble([
            ContextAssembler::SCOPE_KEY => $this->scopeFor(self::TENANT_A),
            'task_id' => 'rec-1',
        ]);

        $this->assertInstanceOf(ContextObject::class, $result);
        $this->assertSame('rec-1', $result->decisionId);
        $this->assertSame('retention', $result->decisionType);
        $this->assertSame(0.8123, $result->confidence);
        $this->assertSame('Because the evidence says so.', $result->explanation);
        // Still a sparse context entity-wise — a task_id alone names no entity.
        $this->assertNull($result->entityType);
    }

    public function test_a_task_id_that_does_not_resolve_leaves_decision_fields_null_rather_than_rejecting(): void
    {
        $result = $this->assembler()->assemble([
            ContextAssembler::SCOPE_KEY => $this->scopeFor(self::TENANT_A),
            'task_id' => 'no-such-recommendation',
        ]);

        $this->assertInstanceOf(ContextObject::class, $result, 'an unresolvable task_id degrades the decision fields, it does not reject the whole context');
        $this->assertNull($result->decisionId);
        $this->assertSame([], $result->evidenceRefs);
    }

    // ── regression: ContextGraphController behaves identically after the
    //    KgAnchorResolver extraction (no prior test covered this route at
    //    all, so this is that coverage's first appearance) ───────────────

    public function test_context_graph_controller_still_returns_a_degraded_kg_context_exactly_as_before_the_extraction(): void
    {
        $admin = $this->userId(self::PROFILE_ADMINISTRATOR, self::TENANT_A);

        DB::table('hpbrain_signals')->insert([
            'id' => 'sig-1', 'tenant_id' => self::TENANT_A, 'related_entity_type' => 'Person', 'related_entity_id' => 777,
        ]);
        DB::table('hpbrain_reasoning_steps')->insert([
            'id' => 'step-2', 'tenant_id' => (string) self::TENANT_A, 'description' => 'reasoning',
            'step_order' => 1, 'confidence_score' => 0.5, 'case_id' => null, 'signal_id' => 'sig-1',
            'created_date' => now(),
        ]);
        $recommendationId = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
        DB::table('hpbrain_recommendations')->insert([
            'id' => $recommendationId, 'tenant_id' => (string) self::TENANT_A, 'title' => 'x', 'description' => 'y',
            'category' => 'z', 'priority' => 'low', 'urgency' => 'later', 'confidence' => 0.1, 'status' => 'open',
            'reasoning_step_id' => 'step-2', 'created_date' => now(), 'updated_date' => now(),
        ]);
        DB::table('ai_audit_logs')->insert([
            'event_type' => 'ai.recommendation.approved', 'actor_id' => $admin,
            'message' => 'Approved.',
            'payload' => json_encode(['recommendation_id' => $recommendationId, 'from' => 'open', 'to' => 'accepted']),
            'created_at' => now(),
        ]);

        $data = $this->getJson('/api/ai/context-graph/' . $recommendationId, $this->tokenForUserId($admin))
            ->assertOk()
            ->json('data');

        $this->assertNull($data['kg_context'], 'the stubbed graph has nothing synced, so this must degrade honestly to null, exactly as before the extraction');
        $this->assertStringContainsString('has not yet synced to the knowledge graph', $data['kg_context_reason']);
        $this->assertSame($recommendationId, $data['recommendation']['id']);
        // decisionHistory() itself untouched by this refactor — still reads
        // the same ai_audit_logs row the same way.
        $this->assertCount(1, $data['decisions']);
        $this->assertSame('approved', $data['decisions'][0]['decision']);
    }

    public function test_context_graph_controller_still_returns_404_for_an_unknown_recommendation(): void
    {
        $admin = $this->userId(self::PROFILE_ADMINISTRATOR, self::TENANT_A);

        $this->getJson('/api/ai/context-graph/' . str_repeat('0', 36), $this->tokenForUserId($admin))
            ->assertStatus(404);
    }

    // ── Phase 1 fixes: per-reference provenance, exception-vs-empty ────

    public function test_knowledge_refs_carry_per_reference_provenance_and_the_aggregate_reflects_it(): void
    {
        $admin = $this->userId(self::PROFILE_ADMINISTRATOR, self::TENANT_A);
        $person = $this->personIn(self::TENANT_A);

        $data = $this->getJson("/api/ai/shared-context/Person/{$person}", $this->tokenForUserId($admin))
            ->assertOk()
            ->json('data');

        // The stubbed Neo4jService::run() always succeeds with an empty
        // result (setUp()) — a clean, successful lookup that found nothing,
        // never an exception. That is honestly 'not_synced', not 'neo4j_live'.
        $this->assertCount(1, $data['knowledge_refs']);
        $this->assertSame('not_synced', $data['knowledge_refs'][0]['source']);
        $this->assertFalse($data['knowledge_refs'][0]['verified']);
        $this->assertSame('not_synced', $data['knowledge_graph_source']);
    }

    public function test_a_neo4j_exception_is_tagged_graph_unavailable_never_confused_with_not_synced(): void
    {
        $this->app->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct() {}

            public function run(string $cypher, array $params = []): array
            {
                throw new \RuntimeException('connection refused');
            }
        });

        $admin = $this->userId(self::PROFILE_ADMINISTRATOR, self::TENANT_A);
        $person = $this->personIn(self::TENANT_A);

        $data = $this->getJson("/api/ai/shared-context/Person/{$person}", $this->tokenForUserId($admin))
            ->assertOk()
            ->json('data');

        $this->assertSame('graph_unavailable', $data['knowledge_refs'][0]['source']);
        $this->assertFalse($data['knowledge_refs'][0]['verified']);
        $this->assertSame('graph_unavailable', $data['knowledge_graph_source']);
    }

    // ── Phase 1 fixes: historyFor() tenant gate, auditor/recruiter mapping ──

    public function test_history_for_returns_rows_only_for_the_tenant_that_owns_the_recommendation(): void
    {
        $recommendationId = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
        DB::table('hpbrain_recommendations')->insert([
            'id' => $recommendationId, 'tenant_id' => (string) self::TENANT_A, 'title' => 'x', 'description' => 'y',
            'category' => 'z', 'priority' => 'low', 'urgency' => 'later', 'confidence' => 0.1, 'status' => 'accepted',
            'created_date' => now(), 'updated_date' => now(),
        ]);
        DB::table('ai_audit_logs')->insert([
            'event_type' => 'ai.recommendation.approved', 'actor_id' => 1,
            'message' => 'Approved.',
            'payload' => json_encode(['recommendation_id' => $recommendationId, 'from' => 'open', 'to' => 'accepted']),
            'created_at' => now(),
        ]);

        /** @var \App\Domain\SharedContext\ContextAssembler $assembler */
        $assembler = $this->app->make(ContextAssembler::class);

        $this->assertCount(1, $assembler->historyFor($recommendationId, self::TENANT_A));
        $this->assertSame([], $assembler->historyFor($recommendationId, self::TENANT_B), 'a different tenant must never read this recommendation\'s history');
    }

    public function test_auditor_and_recruiter_roles_are_now_categorised_staff(): void
    {
        /** @var \App\Domain\SharedContext\ContextAssembler $assembler */
        $assembler = $this->app->make(ContextAssembler::class);
        $method = new \ReflectionMethod($assembler, 'roleCategoryFor');
        $method->setAccessible(true);

        $this->assertSame('staff', $method->invoke($assembler, 'auditor', false));
        $this->assertSame('staff', $method->invoke($assembler, 'recruiter', false));
    }

    public function test_mixed_provenance_aggregates_to_mixed_never_to_a_single_verified_value(): void
    {
        /** @var \App\Domain\SharedContext\ContextAssembler $assembler */
        $assembler = $this->app->make(ContextAssembler::class);
        $method = new \ReflectionMethod($assembler, 'aggregateKnowledgeGraphSource');
        $method->setAccessible(true);

        $this->assertSame('mixed', $method->invoke($assembler, [['source' => 'neo4j_live'], ['source' => 'not_synced']]));
        $this->assertSame('neo4j_live', $method->invoke($assembler, [['source' => 'neo4j_live'], ['source' => 'neo4j_live']]));
        $this->assertNull($method->invoke($assembler, []));
    }

    // ── Phase 2: RecommendationController::decide() — logging only ─────

    public function test_approving_a_recommendation_stamps_role_and_trace_without_changing_the_decision(): void
    {
        $admin = $this->userId(self::PROFILE_ADMINISTRATOR, self::TENANT_A);
        $person = $this->personIn(self::TENANT_A);

        DB::table('hpbrain_signals')->insert([
            'id' => 'sig-rc-1', 'tenant_id' => self::TENANT_A, 'related_entity_type' => 'Person', 'related_entity_id' => $person,
        ]);
        DB::table('hpbrain_reasoning_steps')->insert([
            'id' => 'step-rc-1', 'tenant_id' => (string) self::TENANT_A, 'description' => 'reasoning',
            'step_order' => 1, 'confidence_score' => 0.5, 'case_id' => null, 'signal_id' => 'sig-rc-1',
            'created_date' => now(),
        ]);
        $recommendationId = 'cccccccc-cccc-cccc-cccc-cccccccccccc';
        DB::table('hpbrain_recommendations')->insert([
            'id' => $recommendationId, 'tenant_id' => (string) self::TENANT_A, 'title' => 'Do the thing', 'description' => 'y',
            'category' => 'z', 'priority' => 'low', 'urgency' => 'later', 'confidence' => 0.1, 'status' => 'open',
            'reasoning_step_id' => 'step-rc-1', 'created_date' => now(), 'updated_date' => now(),
        ]);

        $response = $this->postJson(
            "/api/ai/recommendations/{$recommendationId}/approve",
            [],
            $this->tokenForUserId($admin),
        )->assertOk();

        // Decision itself is byte-for-byte the same as before this phase.
        $this->assertSame('accepted', $response->json('data.recommendation.status'));

        $audit = DB::table('ai_audit_logs')->where('event_type', 'ai.recommendation.approved')->first();
        $this->assertNotNull($audit);
        $payload = json_decode((string) $audit->payload, true);

        $this->assertSame('open', $payload['from']);
        $this->assertSame('accepted', $payload['to']);
        $this->assertSame('administrator', $payload['shared_context_role'] ?? null);
        $this->assertSame('admin', $payload['shared_context_role_category'] ?? null);
        $this->assertNotEmpty($payload['shared_context_trace_id'] ?? null);
    }
}
