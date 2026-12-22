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
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Machine-testable conformance against `docs/context-graph/SHARED_CONTEXT_CONTRACT_V1.md` —
 * the contract is a spec document, this is what makes it enforceable rather
 * than aspirational.
 */
final class ContractConformanceTest extends TestCase
{
    private const TENANT = 601;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct() {}

            public function run(string $cypher, array $params = []): array
            {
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
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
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
            $t->string('status')->nullable();
            $t->decimal('confidence', 6, 4)->nullable();
            $t->string('reasoning_step_id')->nullable();
            $t->timestamp('created_date')->nullable();
            $t->timestamp('updated_date')->nullable();
        });
        Schema::create('ai_audit_logs', function ($t) {
            $t->id();
            $t->string('event_type')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->text('payload')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('hpbrain_reasoning_steps', function ($t) {
            $t->string('id');
            $t->string('tenant_id')->nullable();
            $t->string('signal_id')->nullable();
        });
        Schema::create('hpbrain_signals', function ($t) {
            $t->string('id');
            $t->unsignedBigInteger('tenant_id')->nullable();
            $t->string('related_entity_type')->nullable();
            $t->unsignedBigInteger('related_entity_id')->nullable();
        });

        Cache::flush();
    }

    private function userId(): int
    {
        return DB::table('tbluser')->insertGetId(['user_name' => 'u'.uniqid(), 'sub_institute_id' => self::TENANT]);
    }

    private function tokenForUserId(int $userId): array
    {
        return ['Authorization' => 'Bearer '.tbluserModel::find($userId)->createToken('t')->plainTextToken];
    }

    private function assembler(): ContextAssembler
    {
        return $this->app->make(ContextAssembler::class);
    }

    private function scope(int $userId): AiRequestScope
    {
        return new AiRequestScope(
            userId: $userId, role: 'administrator', selectedInstituteId: self::TENANT,
            allowedInstituteIds: [self::TENANT], userProfileId: null, clientId: null,
            isAdmin: true, isPlatformOwner: false,
        );
    }

    public function test_the_happy_path_context_object_satisfies_every_required_and_typed_field(): void
    {
        $userId = $this->userId();
        $result = $this->assembler()->assemble([ContextAssembler::SCOPE_KEY => $this->scope($userId)]);

        self::assertNotInstanceOf(Rejected::class, $result);
        self::assertSame(1, $result->contextSchemaVersion);
        self::assertIsInt($result->tenantId);
        self::assertIsInt($result->userId);
        self::assertIsArray($result->authorizationScope);
        self::assertIsArray($result->knowledgeRefs);
        self::assertIsArray($result->evidenceRefs);
        self::assertIsString($result->assemblyTimestamp);
        self::assertIsString($result->accessControlResult);
        self::assertIsString($result->traceId);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $result->traceId,
        );

        $array = $result->toArray();
        foreach ([
            'context_schema_version', 'tenant_id', 'user_id', 'session_id', 'task_id', 'intent_hint',
            'role', 'role_category', 'module', 'authorization_scope', 'entity_type', 'entity_id',
            'knowledge_refs', 'knowledge_graph_source', 'situation', 'decision_id', 'decision_type',
            'evidence_refs', 'confidence', 'explanation', 'trace_id', 'assembly_timestamp',
            'access_control_result',
        ] as $field) {
            self::assertArrayHasKey($field, $array, "contract field '{$field}' missing from toArray()");
        }
    }

    public function test_empty_array_fields_are_arrays_never_null_even_when_nothing_to_report(): void
    {
        $result = $this->assembler()->assemble([ContextAssembler::SCOPE_KEY => $this->scope($this->userId())]);

        self::assertNotInstanceOf(Rejected::class, $result);
        self::assertSame([], $result->knowledgeRefs);
        self::assertSame([], $result->evidenceRefs);
        self::assertNull($result->knowledgeGraphSource, 'aggregate must be null, not a placeholder, when knowledge_refs is empty');
    }

    public function test_rejected_reason_is_constructor_validated_against_the_frozen_three(): void
    {
        foreach ([Rejected::UNAUTHORIZED, Rejected::AMBIGUOUS_SCOPE, Rejected::NOT_FOUND] as $reason) {
            self::assertSame($reason, (new Rejected($reason))->reason);
        }

        $this->expectException(InvalidArgumentException::class);
        new Rejected('some_other_reason');
    }

    public function test_knowledge_ref_source_is_one_of_the_four_frozen_values_and_verified_is_derived(): void
    {
        $userId = $this->userId();
        $person = DB::table('tbluser')->insertGetId(['user_name' => 'person'.uniqid(), 'sub_institute_id' => self::TENANT]);

        $result = $this->assembler()->assemble([
            ContextAssembler::SCOPE_KEY => $this->scope($userId),
            'entity_type' => 'Person',
            'entity_id' => $person,
        ]);

        self::assertNotInstanceOf(Rejected::class, $result);
        self::assertNotEmpty($result->knowledgeRefs);

        foreach ($result->knowledgeRefs as $ref) {
            self::assertContains($ref['source'], ['neo4j_live', 'not_synced', 'graph_unavailable']);
            self::assertSame($ref['source'] === 'neo4j_live', $ref['verified']);
        }
    }

    public function test_mixed_aggregation_rule_via_reflection(): void
    {
        $assembler = $this->assembler();
        $method = new \ReflectionMethod($assembler, 'aggregateKnowledgeGraphSource');
        $method->setAccessible(true);

        self::assertSame('mixed', $method->invoke($assembler, [['source' => 'neo4j_live'], ['source' => 'not_synced']]));
        self::assertSame('not_synced', $method->invoke($assembler, [['source' => 'not_synced'], ['source' => 'not_synced']]));
        self::assertNull($method->invoke($assembler, []));
    }
}
