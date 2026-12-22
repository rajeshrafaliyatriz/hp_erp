<?php

namespace Tests\Feature\GraphRag;

use App\Domain\GraphRag\Evaluation\GraphRagEvaluationDataset;
use App\Services\Documents\DocumentAccess;
use App\Services\Documents\Search\DocumentSearchService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * `POST /api/ai/evidence/ask` exercised through the REAL `AiModelClient`
 * (not faked, unlike `EvidenceRagControllerTest`'s `ai_not_configured`
 * coverage) — a real `ai_api_keys` row is seeded so `AiConfigurationResolver`
 * resolves a usable configuration, and `Http::fake()` (Laravel's own,
 * existing, supported HTTP-testing mechanism — no provider code, no
 * production behaviour, changed) intercepts the one outbound call
 * `AiModelClient::callGemini()` would otherwise make, so the full
 * retrieval → generation → citation-validation pipeline runs for real,
 * deterministically, with no network access and no live credential.
 *
 * `DocumentSearchService` IS faked here — its own FULLTEXT path is already
 * proven real and unmodified against MySQL-only SQL that sqlite cannot run
 * (see `EvidencePermissionEnforcementTest`'s empty-query workaround); this
 * file's purpose is the AI round trip specifically, so a deterministic
 * evidence set keeps that the only variable.
 */
class EvidenceHttpIntegrationTest extends TestCase
{
    private const TENANT = 301;

    private const PROFILE_ADMINISTRATOR = 1;

    private const MENU_KNOWLEDGE_RAG = 414;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(\App\Services\Neo4jService::class, fn () => new class extends \App\Services\Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = []): array
            {
                return [];
            }
        });

        \Illuminate\Support\Facades\Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        \Illuminate\Support\Facades\Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->integer('is_admin')->default(0);
            $t->integer('status')->default(1);
        });
        \Illuminate\Support\Facades\Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        \Illuminate\Support\Facades\Schema::create('tblmenumaster_g2g', function ($t) {
            $t->id();
            $t->string('access_link')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
        });
        \Illuminate\Support\Facades\Schema::create('tblgroupwise_rights_g2g', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('menu_id')->nullable();
            $t->unsignedBigInteger('profile_id')->nullable();
            $t->tinyInteger('can_view')->default(0);
            $t->string('right_view')->nullable();
            $t->string('right_add')->nullable();
            $t->string('right_edit')->nullable();
            $t->string('right_delete')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        \Illuminate\Support\Facades\Schema::create('platform_owners', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->timestamp('revoked_at')->nullable();
        });
        \Illuminate\Support\Facades\Schema::create('g2g_event', function ($t) {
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
        \Illuminate\Support\Facades\Schema::create('hpbrain_recommendations', function ($t) {
            $t->string('id');
            $t->string('tenant_id')->nullable();
        });
        \Illuminate\Support\Facades\Schema::create('ai_audit_logs', function ($t) {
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
        \Illuminate\Support\Facades\Schema::create('ai_api_keys', function ($t) {
            $t->bigIncrements('id');
            $t->string('account_email', 191)->nullable();
            $t->string('api_type', 191)->nullable();
            $t->string('ai_module', 64)->nullable();
            $t->string('model', 120)->nullable();
            $t->mediumText('api_key');
            $t->string('api_limit', 191)->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
        });

        DB::table('tblmenumaster_g2g')->insert([
            ['id' => self::MENU_KNOWLEDGE_RAG, 'access_link' => '/ai/knowledge-rag', 'parent_id' => 1],
        ]);
        DB::table('tbluserprofilemaster')->insert([
            ['id' => self::PROFILE_ADMINISTRATOR, 'name' => 'Administrator', 'role_key' => 'administrator'],
        ]);
        DB::table('tblgroupwise_rights_g2g')->insert([
            ['menu_id' => self::MENU_KNOWLEDGE_RAG, 'profile_id' => self::PROFILE_ADMINISTRATOR, 'can_view' => 1],
        ]);

        // A platform-wide (sub_institute_id = null) credential for the
        // 'evidence_rag' module — AiConfigurationResolver::findModuleRow()'s
        // `module_platform` precedence step, resolved deterministically
        // regardless of which tenant calls.
        DB::table('ai_api_keys')->insert([
            'ai_module' => 'evidence_rag',
            'sub_institute_id' => null,
            'status' => 1,
            'api_type' => 'gemini',
            'api_key' => 'test-key-not-real',
            'model' => 'gemini-test-model',
            'created_at' => now(),
            'updated_at' => now(),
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

    private function admin(): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => 'admin-' . uniqid(),
            'sub_institute_id' => self::TENANT,
            'user_profile_id' => self::PROFILE_ADMINISTRATOR,
        ]);
    }

    private function auth(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . \App\Models\auth\tbluserModel::find($userId)->createToken('t')->plainTextToken];
    }

    /** A Gemini-shaped response whose text part is the given JSON-encodable payload, exactly what callGemini() parses (candidates.0.content.parts[].text). */
    private function fakeGeminiJsonResponse(array $payload, string $finishReason = 'STOP'): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response([
            'candidates' => [[
                'content' => ['parts' => [['text' => json_encode($payload)]]],
                'finishReason' => $finishReason,
            ]],
            'usageMetadata' => ['promptTokenCount' => 42, 'candidatesTokenCount' => 13],
        ], 200);
    }

    public function test_a_real_http_round_trip_answers_with_valid_citations(): void
    {
        $this->fakeDocuments([
            ['id' => 501, 'title' => 'Fire Safety Policy', 'original_file_name' => 'fire-safety.pdf', 'snippet' => null, 'category' => 'policy', 'owner_name' => null],
        ]);

        Http::fake([
            '*' => $this->fakeGeminiJsonResponse(['answer' => 'Evacuate via the marked exits.', 'evidence_refs' => ['doc:501']]),
        ]);

        $admin = $this->admin();

        $body = $this->postJson('/api/ai/evidence/ask', ['query' => 'fire safety'], $this->auth($admin))
            ->assertOk()
            ->json();

        $this->assertTrue($body['success']);
        $this->assertSame('ok', $body['data']['answer_status']);
        $this->assertSame('Evacuate via the marked exits.', $body['data']['answer']);
        $this->assertCount(1, $body['data']['sources']);
        $this->assertSame('doc:501', $body['data']['sources'][0]['id']);
        $this->assertArrayHasKey('retrieval_trace_id', $body['data']);

        // Proves the call was genuinely made over HTTP, through the real
        // AiModelClient — not substituted by a class-level fake.
        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'generativelanguage.googleapis.com')
                && str_contains($request->body(), 'doc:501')
                && str_contains($request->body(), 'Fire Safety Policy');
        });
    }

    public function test_a_fabricated_citation_is_dropped_not_substituted_over_real_http(): void
    {
        $this->fakeDocuments([
            ['id' => 501, 'title' => 'Fire Safety Policy', 'original_file_name' => 'fire-safety.pdf', 'snippet' => null, 'category' => 'policy', 'owner_name' => null],
        ]);

        Http::fake([
            '*' => $this->fakeGeminiJsonResponse(['answer' => 'grounded answer', 'evidence_refs' => ['doc:999-never-shown']]),
        ]);

        $admin = $this->admin();

        $body = $this->postJson('/api/ai/evidence/ask', ['query' => 'fire safety'], $this->auth($admin))
            ->assertOk()
            ->json();

        $this->assertSame('ok', $body['data']['answer_status']);
        $this->assertSame([], $body['data']['sources'], 'a citation naming an id never shown must be dropped, never substituted with "cite everything"');
    }

    public function test_insufficient_evidence_never_calls_the_model_at_all(): void
    {
        $this->fakeDocuments([]);

        Http::fake(); // no responses registered — asserts below prove none were needed

        $admin = $this->admin();

        $body = $this->postJson('/api/ai/evidence/ask', ['query' => 'no-such-term-anywhere'], $this->auth($admin))
            ->assertOk()
            ->json();

        $this->assertSame('ok_no_evidence', $body['data']['answer_status']);
        $this->assertNull($body['data']['answer']);
        Http::assertNothingSent();
    }

    public function test_budget_truncation_survives_the_real_http_round_trip(): void
    {
        $this->fakeDocuments([
            ['id' => 1, 'title' => 'Doc One', 'original_file_name' => 'a.pdf', 'snippet' => null, 'category' => null, 'owner_name' => null],
            ['id' => 2, 'title' => 'Doc Two', 'original_file_name' => 'b.pdf', 'snippet' => null, 'category' => null, 'owner_name' => null],
        ]);

        config(['graph_rag.budgets.max_evidence_items' => 1]);

        Http::fake([
            '*' => $this->fakeGeminiJsonResponse(['answer' => 'grounded answer', 'evidence_refs' => ['doc:1', 'doc:2']]),
        ]);

        $admin = $this->admin();

        $body = $this->postJson('/api/ai/evidence/ask', ['query' => 'doc'], $this->auth($admin))
            ->assertOk()
            ->json();

        $this->assertSame(1, $body['data']['documents_found'], 'the budget must have trimmed to exactly one surviving item BEFORE the prompt was built');
        $this->assertTrue($body['data']['truncated']);
        $this->assertContains('max_items_exceeded', $body['data']['truncation_reasons']);
        // Only one of the two ids could have been shown to the model, so the
        // model's citation of the OTHER one must be dropped as ungrounded —
        // proving the budget trim happened before generation, not after.
        $this->assertCount(1, $body['data']['sources']);

        $row = DB::table('ai_audit_logs')->where('event_type', 'evidence.truncated')->first();
        $this->assertNotNull($row, 'the trim must be audited');
    }

    /**
     * An 'employee' (non-elevated, never granted the knowledge-rag right by
     * default in this file's own fixture) with the menu right granted ad hoc
     * — this file's own `admin()` always creates an administrator, which
     * is HR_ELEVATED and would make a department-scoping proof meaningless
     * (an elevated caller already sees everything in the tenant regardless
     * of department).
     */
    private function employee(): int
    {
        $profileId = DB::table('tbluserprofilemaster')->where('role_key', 'employee')->value('id');

        if ($profileId === null) {
            $profileId = DB::table('tbluserprofilemaster')->insertGetId(['name' => 'Employee', 'role_key' => 'employee']);
            DB::table('tblgroupwise_rights_g2g')->insert(['menu_id' => self::MENU_KNOWLEDGE_RAG, 'profile_id' => $profileId, 'can_view' => 1]);
        }

        return DB::table('tbluser')->insertGetId(['user_name' => 'employee-' . uniqid(), 'sub_institute_id' => self::TENANT, 'user_profile_id' => $profileId]);
    }

    /**
     * END-TO-END PROOF of `GraphRagEvaluationDataset`'s
     * `n7_department_scoped_retrieval...` case and this product's own
     * `DEPENDENCY_GAPS.md`/`SECURITY_AND_PERMISSION_VALIDATION.md` — both of
     * which currently (still) describe `department_id` as "PARAMETER EXISTS,
     * NO CALLER SUPPLIES IT" for `EvidenceRagController::ask()`. Reading that
     * controller shows this is stale: `ask()` already reads
     * `$request->input('department_id')` into `$options['departmentId']`
     * whenever it is filled, and `EvidenceOrchestrator::documentItems()`
     * already forwards it to `DocumentSearchService::search()`'s
     * `$departmentId` parameter — there is no gap left to wire, only a
     * doc comment that never caught up with the code it describes (see
     * `git log -p` on this controller: both existed from this file's very
     * first commit). This test is the live proof, not merely a reading of
     * the source: the SAME document, for the SAME non-elevated caller,
     * becomes visible ONLY once `department_id` is supplied and matches.
     */
    #[Group('critical-security')]
    public function test_department_id_from_the_request_reaches_real_document_access_filtering(): void
    {
        // Not part of this file's own setUp(): every OTHER test here fakes
        // `DocumentSearchService` entirely and never touches a real
        // `document_library` row. This test specifically needs the real
        // table because it exercises the REAL, unmodified
        // `DocumentAccess::visibleTo()`.
        \Illuminate\Support\Facades\Schema::create('document_library', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('title', 191);
            $t->string('visibility', 20)->default('private');
            $t->unsignedBigInteger('department_id')->nullable();
            $t->longText('extracted_text')->nullable();
            $t->string('processing_status', 20)->default('done');
            $t->timestamps();
            $t->softDeletes();
        });

        $departmentId = 77;
        $owner = $this->employee();
        $caller = $this->employee();

        DB::table('document_library')->insert([
            'sub_institute_id' => self::TENANT,
            'owner_id' => $owner,
            'title' => 'Engineering Onboarding Checklist',
            'visibility' => 'department',
            'department_id' => $departmentId,
            'extracted_text' => 'New engineering hires complete the onboarding checklist within their first two weeks.',
            'processing_status' => 'done',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->app->bind(DocumentSearchService::class, fn () => new class extends DocumentSearchService {
            public function __construct()
            {
            }

            public function search(array $filters, int $tenantId, int $callerId, ?int $departmentId, int $page = 1, int $perPage = 24): array
            {
                $query = DB::table('document_library')->whereNull('deleted_at')->where('processing_status', 'done');
                DocumentAccess::visibleTo($query, $callerId, $tenantId, $departmentId);
                $rows = $query->get(['id', 'title', 'extracted_text']);

                return ['data' => $rows->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'original_file_name' => null, 'snippet' => $r->extracted_text, 'category' => null, 'owner_name' => null])->all(), 'total' => $rows->count()];
            }
        });

        Http::fake([
            '*' => $this->fakeGeminiJsonResponse(['answer' => 'Onboarding takes two weeks.', 'evidence_refs' => ['doc:1']]),
        ]);

        $withoutDepartment = $this->postJson('/api/ai/evidence/ask', ['query' => 'engineering onboarding checklist'], $this->auth($caller))
            ->assertOk()
            ->json();

        $this->assertSame('ok_no_evidence', $withoutDepartment['data']['answer_status'], 'department-visibility document stays invisible with no department_id supplied');

        $withDepartment = $this->postJson('/api/ai/evidence/ask', [
            'query' => 'engineering onboarding checklist',
            'department_id' => $departmentId,
        ], $this->auth($caller))
            ->assertOk()
            ->json();

        $this->assertSame('ok', $withDepartment['data']['answer_status'], 'the SAME document becomes visible once the matching department_id is supplied — proving the request-to-orchestrator wiring is live, not merely a documented gap');
        $this->assertCount(1, $withDepartment['data']['sources']);
    }

    /**
     * `GraphRagEvaluationDataset`'s `missing_data` case, run end to end over
     * real HTTP — no `job_role_id`, nothing in the (faked) document source
     * matches, and the documented `ok_no_evidence` outcome with zero model
     * calls is what must come back.
     */
    public function test_dataset_missing_data_case_yields_ok_no_evidence_over_real_http(): void
    {
        $case = GraphRagEvaluationDataset::casesOfType('missing_data')[0];
        $this->assertSame('ok_no_evidence', $case['expectedAnswerStatus']);

        $this->fakeDocuments([]);
        Http::fake(); // no responses registered — asserts below prove none were needed

        $admin = $this->admin();

        $body = $this->postJson('/api/ai/evidence/ask', ['query' => $case['query']], $this->auth($admin))
            ->assertOk()
            ->json();

        $this->assertSame($case['expectedAnswerStatus'], $body['data']['answer_status']);
        $this->assertSame(0, $body['data']['documents_found']);
        $this->assertSame([], $body['data']['sources']);
        Http::assertNothingSent();
    }

    /**
     * `GraphRagEvaluationDataset`'s `ambiguous_scope` case, run end to end
     * over real HTTP — `entity_type` named with no `entity_id` is an explicit
     * HTTP 422 rejection, the exact same assertion
     * `EvidenceRagControllerTest::
     * test_entity_type_without_entity_id_is_an_explicit_ambiguous_scope_rejection`
     * already makes, here sourced from the dataset so the two stay provably
     * in sync.
     */
    #[Group('critical-security')]
    public function test_dataset_ambiguous_scope_case_is_rejected_over_real_http(): void
    {
        $case = GraphRagEvaluationDataset::casesOfType('ambiguous_scope')[0];
        $this->assertNull($case['subjectId']);

        $this->fakeDocuments([]);
        $admin = $this->admin();

        $body = $this->postJson('/api/ai/evidence/ask', [
            'query' => $case['query'],
            'entity_type' => $case['subjectType'],
        ], $this->auth($admin))
            ->assertStatus(422)
            ->json();

        $this->assertFalse($body['success']);
    }
}
