<?php

namespace Tests\Feature\GraphRag;

use App\Models\auth\tbluserModel;
use App\Services\Competency\GraphRagRetriever;
use App\Services\Documents\Search\DocumentSearchService;
use App\Services\Neo4jService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `POST /api/ai/evidence/ask` — the Shared Evidence Contract's HTTP face in
 * G2G. Schema/auth fixture modeled directly on `G2gContextAssemblerTest`
 * (same tbluser/tbluserprofilemaster/tblmenumaster_g2g/
 * tblgroupwise_rights_g2g fixture, same Sanctum token pattern), gated on the
 * same capability the AI & Intelligence console's "Knowledge & RAG" row
 * uses (`/ai/knowledge-rag`).
 */
class EvidenceRagControllerTest extends TestCase
{
    private const TENANT_A = 301;

    private const TENANT_B = 404;

    private const MENU_KNOWLEDGE_RAG = 414;

    private const PROFILE_ADMINISTRATOR = 1;

    private const PROFILE_STAFF = 3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct()
            {
            }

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
        });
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

        DB::table('tblmenumaster_g2g')->insert([
            ['id' => self::MENU_KNOWLEDGE_RAG, 'access_link' => '/ai/knowledge-rag', 'parent_id' => 1],
        ]);

        DB::table('tbluserprofilemaster')->insert([
            ['id' => self::PROFILE_ADMINISTRATOR, 'name' => 'Administrator', 'role_key' => 'administrator'],
            ['id' => self::PROFILE_STAFF, 'name' => 'HR Manager', 'role_key' => 'hr_manager'],
        ]);

        DB::table('tblgroupwise_rights_g2g')->insert([
            ['menu_id' => self::MENU_KNOWLEDGE_RAG, 'profile_id' => self::PROFILE_ADMINISTRATOR, 'can_view' => 1],
            ['menu_id' => self::MENU_KNOWLEDGE_RAG, 'profile_id' => self::PROFILE_STAFF, 'can_view' => 1],
        ]);
    }

    /** @param array<int, array<string, mixed>> $documents */
    private function fakeDocuments(array $documents): void
    {
        $this->app->bind(DocumentSearchService::class, fn () => new class($documents) extends DocumentSearchService {
            public function __construct(private readonly array $documents)
            {
            }

            public function search(array $filters, int $tenantId, int $callerId, ?int $departmentId, int $page = 1, int $perPage = 24): array
            {
                return ['data' => $this->documents, 'total' => count($this->documents)];
            }
        });
    }

    private function userId(int $profileId, int $tenant): int
    {
        return DB::table('tbluser')->insertGetId([
            'user_name' => 'u' . uniqid(), 'sub_institute_id' => $tenant, 'user_profile_id' => $profileId,
        ]);
    }

    private function personIn(int $tenant): int
    {
        return DB::table('tbluser')->insertGetId([
            'user_name' => 'person' . uniqid(), 'sub_institute_id' => $tenant,
        ]);
    }

    private function tokenForUserId(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('t')->plainTextToken];
    }

    public function test_an_unauthenticated_request_is_refused(): void
    {
        $this->postJson('/api/ai/evidence/ask', ['query' => 'anything'])->assertStatus(401);
    }

    public function test_ai_not_configured_full_pipeline_smoke_test(): void
    {
        $this->fakeDocuments([
            ['id' => 1, 'title' => 'Fire Safety Policy', 'original_file_name' => 'fire-safety.pdf', 'snippet' => null, 'category' => 'policy', 'owner_name' => null],
        ]);

        $admin = $this->userId(self::PROFILE_ADMINISTRATOR, self::TENANT_A);

        $body = $this->postJson('/api/ai/evidence/ask', ['query' => 'fire safety'], $this->tokenForUserId($admin))
            ->assertOk()
            ->json();

        $this->assertTrue($body['success']);
        $this->assertSame('ai_not_configured', $body['data']['answer_status']);
        $this->assertSame(1, $body['data']['documents_found']);
        $this->assertArrayHasKey('truncated', $body['data']);
        $this->assertArrayHasKey('truncation_reasons', $body['data']);
        $this->assertFalse($body['data']['truncated']);
    }

    public function test_ok_no_evidence_when_nothing_is_retrieved(): void
    {
        $this->fakeDocuments([]);

        $staff = $this->userId(self::PROFILE_STAFF, self::TENANT_A);

        $body = $this->postJson('/api/ai/evidence/ask', ['query' => 'no-such-term-anywhere-zzz'], $this->tokenForUserId($staff))
            ->assertOk()
            ->json();

        $this->assertSame('ok_no_evidence', $body['data']['answer_status']);
        $this->assertSame(0, $body['data']['documents_found']);
        $this->assertSame([], $body['data']['sources']);
    }

    public function test_entity_type_without_entity_id_is_an_explicit_ambiguous_scope_rejection(): void
    {
        $this->fakeDocuments([]);

        $admin = $this->userId(self::PROFILE_ADMINISTRATOR, self::TENANT_A);

        $body = $this->postJson('/api/ai/evidence/ask', [
            'query' => 'anything',
            'entity_type' => 'Person',
        ], $this->tokenForUserId($admin))
            ->assertStatus(422)
            ->json();

        $this->assertFalse($body['success']);
    }

    public function test_a_person_in_another_tenant_is_rejected_outright_never_falling_back_to_general_retrieval(): void
    {
        $this->fakeDocuments([
            ['id' => 1, 'title' => 'Should never be reached', 'original_file_name' => 'x.pdf', 'snippet' => null, 'category' => null, 'owner_name' => null],
        ]);

        $admin = $this->userId(self::PROFILE_ADMINISTRATOR, self::TENANT_A);
        $foreignPerson = $this->personIn(self::TENANT_B);

        $this->postJson('/api/ai/evidence/ask', [
            'query' => 'anything',
            'entity_type' => 'Person',
            'entity_id' => $foreignPerson,
        ], $this->tokenForUserId($admin))
            ->assertStatus(403)
            ->assertJson(['success' => false]);
    }

    public function test_a_nonexistent_person_falls_through_to_general_retrieval_same_as_no_subject_at_all(): void
    {
        $this->fakeDocuments([
            ['id' => 1, 'title' => 'Doc', 'original_file_name' => 'x.pdf', 'snippet' => null, 'category' => null, 'owner_name' => null],
        ]);

        $admin = $this->userId(self::PROFILE_ADMINISTRATOR, self::TENANT_A);

        $withBadSubject = $this->postJson('/api/ai/evidence/ask', [
            'query' => 'anything',
            'entity_type' => 'Person',
            'entity_id' => 999999,
        ], $this->tokenForUserId($admin))
            ->assertOk()
            ->json();

        $withNoSubject = $this->postJson('/api/ai/evidence/ask', [
            'query' => 'anything',
        ], $this->tokenForUserId($admin))
            ->assertOk()
            ->json();

        $this->assertSame($withNoSubject['data']['documents_found'], $withBadSubject['data']['documents_found']);
        $this->assertSame('ai_not_configured', $withBadSubject['data']['answer_status']);
    }
}
