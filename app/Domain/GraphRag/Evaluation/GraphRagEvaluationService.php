<?php

namespace App\Domain\GraphRag\Evaluation;

use App\Models\auth\tbluserModel;
use App\Services\Competency\GraphRagRetriever;
use App\Services\Documents\DocumentAccess;
use App\Services\Documents\Search\DocumentSearchService;
use App\Services\Neo4jService;
use App\Support\RoleKey;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Runs `GraphRagEvaluationDataset::cases()` through the REAL
 * `EvidenceOrchestrator` -> `EvidenceRagController` flow — a genuine HTTP-level
 * round trip (`Illuminate\Contracts\Http\Kernel::handle()`, the exact mechanism
 * `Illuminate\Foundation\Testing\TestCase::postJson()` uses internally, so this
 * is the same kind of proof `EvidenceHttpIntegrationTest` already relies on, not
 * a parallel one) with the deterministic test-provider pattern that file already
 * established (`Http::fake()` over the real `AiModelClient`).
 *
 * ZERO NEW RETRIEVAL/EVIDENCE/GRAPH CODE. This class seeds fixtures and scores
 * responses; every fact in a response still comes from the unmodified
 * `EvidenceOrchestrator`/`EvidenceRagController`/`EvidenceCitationBuilder`.
 *
 * NEVER TOUCHES THE CONFIGURED APPLICATION DATABASE. A console command invoking
 * this runs against this product's real `.env` connection (a shared dev MySQL
 * host per `phpunit.xml`'s own comments) — writing synthetic evaluation fixtures
 * there would be exactly the kind of shared-database risk this codebase already
 * guards against elsewhere (`ProductMasterIsolateTenantsCommand::refusal()`,
 * `BackfillEvidenceBase`'s `--connection` guard). Instead this opens its OWN
 * throwaway SQLite `:memory:` connection — the same technique `phpunit.xml`
 * already uses for the whole test suite — runs entirely inside it, and restores
 * the previous default connection in a `finally` block no matter how evaluation
 * exits. `$tenantId`/`$otherTenantId` are therefore SYNTHETIC fixture stamps
 * inside that throwaway database, never a real tenant's row.
 *
 * WHY DOCUMENT RETRIEVAL REUSES REAL `DocumentAccess::visibleTo()` BUT NOT REAL
 * FULLTEXT MATCHING — see `GraphRagEvaluationDataset`'s own docblock. The
 * permission decision in every case below is genuinely enforced by the same,
 * unmodified method `EvidencePermissionEnforcementTest` proves; only the "does
 * this word appear in the text" half is not re-exercised here (that MariaDB-only
 * `MATCH()...AGAINST()` SQL cannot run on SQLite at all).
 */
final class GraphRagEvaluationService
{
    private const CONNECTION = 'graphrag_evaluation';

    private const MENU_KNOWLEDGE_RAG = 414;

    /** @var array<string, int> role_key => tbluserprofilemaster.id */
    private array $profileIds = [];

    private ?int $otherOwnerId = null;

    /**
     * The CURRENT case's fake Gemini answer, read by one `Http::fake()`
     * closure registered ONCE for the whole run — never a fresh `Http::fake()`
     * call per case. `Illuminate\Http\Client\Factory::fake()` ACCUMULATES stub
     * callbacks across calls rather than replacing them (confirmed by running
     * this dataset: case 3's citation kept resolving to case 1's document
     * until this was fixed), so a `'*'` matcher registered in an earlier case
     * keeps winning over one registered in a later case. Reading a mutable
     * property from one long-lived closure sidesteps that entirely.
     *
     * @var array{answer: string, evidence_refs: array<int, string>}|null
     */
    private ?array $currentFakeAnswer = null;

    /**
     * The CURRENT case's competency/rating fixture, read by the one
     * long-lived fake `GraphRagRetriever` — see `bindGraphRagRetrieverOnce()`
     * for why this must be mutable state rather than a per-case rebind.
     *
     * @var array{jobRoleId: int, competencyId: int, name: string, requiredProficiency: int|null, isMandatory: bool}|null
     */
    private ?array $currentCompetencyFixture = null;

    /** @var array{itemId: int, kasbaType: string, rating: int, source: string, ratedAt: string}|null */
    private ?array $currentPersonRatingFixture = null;

    /**
     * @return array{dataset_version: string, tenant_id: int, generated_at: string, cases: array<int, array<string, mixed>>, aggregate: array<string, mixed>}
     */
    public function evaluate(int $tenantId): array
    {
        $previousConnection = DB::getDefaultConnection();
        $previousConfig = [
            'cache.default' => config('cache.default'),
            'queue.default' => config('queue.default'),
            'mail.default' => config('mail.default'),
            'audit.mode' => config('audit.mode'),
            'menu_rights_enforcement.mode' => config('menu_rights_enforcement.mode'),
        ];

        $this->applySafeRuntimeConfig();
        $this->openEphemeralConnection();
        RoleKey::flushCache();

        try {
            $this->buildSchema();
            $this->seedBaseFixtures();
            $this->bindRealAccessDocumentSearch();
            $this->bindQuietNeo4j();
            $this->bindGraphRagRetrieverOnce();
            $this->fakeAiProviderOnce();

            $results = [];

            // Each case gets its OWN synthetic tenant id, not the shared
            // $tenantId — an 'organization'/HR-elevated-visibility document
            // seeded by an earlier case would otherwise leak into a later
            // case's "how many documents came back" count (confirmed by
            // running this dataset before this fix: case 8's missing_data
            // case saw `documents_found = 2`, the two organization-wide
            // documents cases 5 and 7 had already seeded into the SAME
            // tenant, not the 0 it should see). `$otherTenantId` is reserved
            // for the one case that deliberately needs a SECOND, different
            // tenant (the cross-tenant rejection case).
            foreach (GraphRagEvaluationDataset::cases() as $index => $case) {
                $caseTenantId = $tenantId + 100 + $index;
                $otherTenantIdForCase = $caseTenantId + 1000;
                $results[] = $this->runCase($case, $caseTenantId, $otherTenantIdForCase);
            }

            return [
                'dataset_version' => GraphRagEvaluationDataset::DATASET_VERSION,
                'tenant_id' => $tenantId,
                'generated_at' => now()->toIso8601String(),
                'cases' => $results,
                'aggregate' => $this->aggregate($results),
            ];
        } finally {
            DB::setDefaultConnection($previousConnection);
            DB::purge(self::CONNECTION);
            config($previousConfig);
        }
    }

    /**
     * The same safety floor `phpunit.xml`'s `<php>` block already applies to
     * every test in this suite, reproduced at runtime because a console command
     * boots under this product's real `.env` (`APP_ENV=local`), not under
     * `phpunit.xml`'s overrides. Every middleware this neutralizes is already
     * mode-gated 'off'/'shadow' by its own config default or its own docblock
     * ("never throws", "inert while ... is off") — this only makes that
     * explicit and deterministic rather than trusting the ambient environment.
     */
    private function applySafeRuntimeConfig(): void
    {
        config([
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'mail.default' => 'array',
            'audit.mode' => 'off',
            'menu_rights_enforcement.mode' => 'off',
        ]);
    }

    private function openEphemeralConnection(): void
    {
        config(['database.connections.' . self::CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);

        DB::purge(self::CONNECTION);
        DB::setDefaultConnection(self::CONNECTION);
    }

    private function buildSchema(): void
    {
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
        Schema::create('ai_api_keys', function ($t) {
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
        Schema::create('document_library', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('title', 191);
            $t->string('original_file_name', 255)->nullable();
            $t->string('category', 32)->default('personnel');
            $t->unsignedBigInteger('department_id')->nullable();
            $t->longText('extracted_text')->nullable();
            $t->string('visibility', 20)->default('private');
            $t->longText('view_principals')->nullable();
            $t->string('processing_status', 20)->default('done');
            $t->timestamps();
            $t->softDeletes();
        });
    }

    private function seedBaseFixtures(): void
    {
        DB::table('tblmenumaster_g2g')->insert([
            ['id' => self::MENU_KNOWLEDGE_RAG, 'access_link' => '/ai/knowledge-rag', 'parent_id' => 1],
        ]);

        foreach (['employee', 'hr_manager', 'administrator'] as $roleKey) {
            $this->profileIds[$roleKey] = (int) DB::table('tbluserprofilemaster')->insertGetId([
                'name' => $roleKey,
                'role_key' => $roleKey,
            ]);

            DB::table('tblgroupwise_rights_g2g')->insert([
                'menu_id' => self::MENU_KNOWLEDGE_RAG,
                'profile_id' => $this->profileIds[$roleKey],
                'can_view' => 1,
            ]);
        }

        // Platform-wide (sub_institute_id = null) credential for the
        // 'evidence_rag' module — AiConfigurationResolver's module_platform
        // precedence step, same row EvidenceHttpIntegrationTest seeds.
        DB::table('ai_api_keys')->insert([
            'ai_module' => 'evidence_rag',
            'sub_institute_id' => null,
            'status' => 1,
            'api_type' => 'gemini',
            'api_key' => 'evaluation-key-not-real',
            'model' => 'gemini-evaluation-model',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * The REAL `DocumentAccess::visibleTo()` (unmodified, imported — not
     * reimplemented), with only `DocumentSearchService`'s FULLTEXT
     * term-matching half skipped (MariaDB-only SQL, see the class docblock).
     * Bound ONCE: every case re-evaluates this against the then-current
     * `document_library` rows, so it stays correct across the whole run
     * without needing a per-case rebind.
     */
    private function bindRealAccessDocumentSearch(): void
    {
        app()->bind(DocumentSearchService::class, function () {
            return new class extends DocumentSearchService {
                public function __construct()
                {
                }

                public function search(array $filters, int $tenantId, int $callerId, ?int $departmentId, int $page = 1, int $perPage = 24): array
                {
                    $query = DB::table('document_library')
                        ->whereNull('deleted_at')
                        ->where('processing_status', 'done');

                    DocumentAccess::visibleTo($query, $callerId, $tenantId, $departmentId);

                    $rows = $query->orderByDesc('id')->get(['id', 'title', 'original_file_name', 'category', 'extracted_text']);

                    $data = $rows->map(static fn ($row): array => [
                        'id' => $row->id,
                        'title' => $row->title,
                        'original_file_name' => $row->original_file_name,
                        'snippet' => $row->extracted_text,
                        'category' => $row->category,
                        'owner_name' => null,
                    ])->all();

                    return ['data' => $data, 'total' => count($data)];
                }
            };
        });
    }

    /**
     * One `Http::fake()` call for the whole run — see `$currentFakeAnswer`'s
     * own docblock for why repeated per-case calls do not work. Returns a
     * Gemini-shaped response whose text part the controller parses
     * (`candidates.0.content.parts[].text`), exactly `EvidenceHttpIntegrationTest
     * ::fakeGeminiJsonResponse()`'s shape — never invoked at all for a case
     * whose evidence is expected to be empty (`$currentFakeAnswer` stays
     * null, and the controller's own "no evidence, no model call" short
     * circuit means this closure is never reached for those cases).
     */
    private function fakeAiProviderOnce(): void
    {
        Http::fake([
            '*' => function () {
                $answer = $this->currentFakeAnswer ?? ['answer' => 'unexpected call with no case configured', 'evidence_refs' => []];

                return Http::response([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => json_encode($answer)]]],
                        'finishReason' => 'STOP',
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 10],
                ], 200);
            },
        ]);
    }

    private function bindQuietNeo4j(): void
    {
        app()->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = []): array
            {
                return [];
            }
        });
    }

    /**
     * Bound ONCE, like `bindRealAccessDocumentSearch()`/`bindQuietNeo4j()` —
     * NOT rebound per case. `Illuminate\Routing\Route::getController()`
     * caches the resolved controller (and therefore the `EvidenceOrchestrator`
     * -> `GraphRagRetriever` it was constructed with) on the route object
     * itself after its first resolution; a per-case rebind registered AFTER
     * that first dispatch has already happened has no effect on the cached
     * instance (confirmed by running this dataset: cases 5/6 kept hitting the
     * REAL `GraphRagRetriever::contextFor()` — visible as a "no such table:
     * s_user_jobrole" SQLite error, since that table is never created here on
     * purpose — until this was fixed). The fix mirrors `$currentFakeAnswer`'s
     * own fix for the identical `Http::fake()` accumulation problem: one
     * long-lived fake instance that reads MUTABLE state
     * (`$currentCompetencyFixture`/`$currentPersonRatingFixture`, set by
     * `runCase()` right before each dispatch) instead of being re-created.
     */
    private function bindGraphRagRetrieverOnce(): void
    {
        $service = $this;

        app()->bind(GraphRagRetriever::class, function () use ($service) {
            return new class($service) extends GraphRagRetriever {
                public function __construct(private readonly GraphRagEvaluationService $service)
                {
                }

                public function contextFor(int $subInstituteId, int $userId, int $jobroleId): array
                {
                    $competency = $this->service->competencyFixtureFor($jobroleId);

                    if ($competency === null) {
                        return ['jobrole_id' => $jobroleId, 'user_id' => $userId, 'required_competencies' => [], 'person_ratings' => []];
                    }

                    $personRating = $this->service->personRatingFixture();

                    return [
                        'jobrole_id' => $jobroleId,
                        'user_id' => $userId,
                        'required_competencies' => [[
                            'competency_id' => $competency['competencyId'],
                            'name' => $competency['name'],
                            'required_proficiency' => $competency['requiredProficiency'],
                            'is_mandatory' => $competency['isMandatory'],
                            'kasba_items' => [],
                        ]],
                        'person_ratings' => $personRating === null ? [] : [[
                            'kasba_type' => $personRating['kasbaType'],
                            'item_id' => $personRating['itemId'],
                            'rating' => $personRating['rating'],
                            'source' => $personRating['source'],
                            'rated_at' => $personRating['ratedAt'],
                        ]],
                    ];
                }
            };
        });
    }

    /** Read by the long-lived fake `GraphRagRetriever` above — never called from outside this class and its own fake. */
    public function competencyFixtureFor(int $jobRoleId): ?array
    {
        if ($this->currentCompetencyFixture === null || $this->currentCompetencyFixture['jobRoleId'] !== $jobRoleId) {
            return null;
        }

        return $this->currentCompetencyFixture;
    }

    /** @see competencyFixtureFor() */
    public function personRatingFixture(): ?array
    {
        return $this->currentPersonRatingFixture;
    }

    /** @return array<string, mixed> one case's result, including its per-dimension scores */
    private function runCase(array $case, int $tenantId, int $otherTenantId): array
    {
        $this->currentCompetencyFixture = $case['fixture']['competency'] ?? null;
        $this->currentPersonRatingFixture = $case['fixture']['personRating'] ?? null;

        $callerId = $this->createUser($this->profileIds[$case['callerRole'] ?? 'employee'], $tenantId);
        $this->seedDocuments($case['fixture']['documents'] ?? [], $tenantId, $callerId);

        $payload = ['query' => $case['query']];

        if (isset($case['jobRoleId'])) {
            $payload['job_role_id'] = $case['jobRoleId'];
        }

        if (isset($case['departmentId'])) {
            $payload['department_id'] = $case['departmentId'];
        }

        if (array_key_exists('subjectType', $case) && $case['subjectType'] !== null) {
            $payload['entity_type'] = $case['subjectType'];

            $subjectId = $case['subjectId'] ?? null;

            if ($subjectId === '{crossTenantPersonId}') {
                $subjectId = $this->createUser($this->profileIds['employee'], $otherTenantId);
            }

            if ($subjectId !== null) {
                $payload['entity_id'] = $subjectId;
            }
        }

        $expectedEvidenceIds = array_map(
            static fn (string $id): string => str_replace('{callerId}', (string) $callerId, $id),
            $case['expectedEvidenceIds'] ?? [],
        );

        $this->currentFakeAnswer = $expectedEvidenceIds === [] ? null : [
            'answer' => $case['expectedFact'] ?? 'Answered from retrieved evidence.',
            'evidence_refs' => $expectedEvidenceIds,
        ];

        $http = $this->dispatch($payload, $this->tokenFor($callerId));

        return [
            'id' => $case['id'],
            'case_type' => $case['caseType'],
            'workflow_category' => $case['workflowCategory'],
            'http_status' => $http['status'],
            'response' => $http['json'],
            'scores' => $this->score($case, $http, $callerId, $expectedEvidenceIds),
        ];
    }

    private function createUser(int $profileId, int $tenantId): int
    {
        if ($this->otherOwnerId === null) {
            $this->otherOwnerId = (int) DB::table('tbluser')->insertGetId([
                'user_name' => 'other-owner-' . uniqid(),
                'sub_institute_id' => $tenantId,
                'user_profile_id' => $this->profileIds['employee'],
            ]);
        }

        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => 'eval-user-' . uniqid(),
            'sub_institute_id' => $tenantId,
            'user_profile_id' => $profileId,
        ]);
    }

    /** @param array<int, array<string, mixed>> $documents */
    private function seedDocuments(array $documents, int $tenantId, int $callerId): void
    {
        foreach ($documents as $document) {
            DB::table('document_library')->insert([
                'id' => $document['id'],
                'sub_institute_id' => $tenantId,
                'owner_id' => ($document['ownerIsCaller'] ?? false) ? $callerId : $this->otherOwnerId,
                'title' => $document['title'],
                'original_file_name' => $document['title'] . '.pdf',
                'category' => 'policy',
                'department_id' => $document['departmentId'] ?? null,
                'extracted_text' => $document['extractedText'] ?? null,
                'visibility' => $document['visibility'],
                'processing_status' => 'done',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function tokenFor(int $userId): string
    {
        return tbluserModel::find($userId)->createToken('graphrag-evaluation')->plainTextToken;
    }

    /** @return array{status: int, json: array<string, mixed>} */
    private function dispatch(array $payload, string $token): array
    {
        $request = Request::create(
            '/api/ai/evidence/ask',
            'POST',
            [],
            [],
            [],
            [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            json_encode($payload) ?: '{}',
        );

        $kernel = app(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        $decoded = json_decode($response->getContent() ?: '{}', true);

        return [
            'status' => $response->getStatusCode(),
            'json' => is_array($decoded) ? $decoded : [],
        ];
    }

    /**
     * Three scoring dimensions, each 0.0-1.0 (null where not applicable to the
     * case's outcome shape): retrieval relevance (did the expected evidence
     * ids actually come back?), evidence grounding + citation validity (did
     * the REAL `EvidenceCitationBuilder` — run for real inside the controller,
     * never re-simulated here — keep exactly those ids, and does the cited
     * content/answer genuinely contain the expected fact?), and workflow
     * success (does the actual outcome match what was expected: an
     * `answer_status` for a normal/missing_data case, an HTTP status for an
     * ambiguous_scope/unauthorized rejection).
     *
     * @param  array<int, string>  $expectedEvidenceIds  already resolved ({callerId} substituted)
     */
    private function score(array $case, array $http, int $callerId, array $expectedEvidenceIds): array
    {
        $caseType = $case['caseType'];
        $status = $http['status'];
        $json = $http['json'];

        if ($caseType === 'ambiguous_scope') {
            $passed = $status === 422 && ($json['success'] ?? null) === false;

            return $this->shape(null, null, $passed ? 1.0 : 0.0, $passed);
        }

        if ($caseType === 'unauthorized') {
            $passed = $status === 403 && ($json['success'] ?? null) === false;

            return $this->shape(null, null, $passed ? 1.0 : 0.0, $passed);
        }

        $data = $json['data'] ?? [];
        $actualStatus = $data['answer_status'] ?? null;
        $workflowSuccess = $actualStatus === $case['expectedAnswerStatus'] ? 1.0 : 0.0;

        $sources = $data['sources'] ?? [];
        $sourceIds = array_map(static fn (array $s): string => $s['id'], $sources);

        if ($expectedEvidenceIds === []) {
            $retrievalRelevance = ((int) ($data['documents_found'] ?? -1) === 0) ? 1.0 : 0.0;
            $groundingValidity = $sourceIds === [] ? 1.0 : 0.0;
        } else {
            $matched = array_intersect($expectedEvidenceIds, $sourceIds);
            $unexpected = array_diff($sourceIds, $expectedEvidenceIds);
            $retrievalRelevance = count($matched) / count($expectedEvidenceIds);
            $groundingValidity = ($unexpected === [] && count($matched) === count($expectedEvidenceIds)) ? 1.0 : 0.0;

            if (! empty($case['expectedFact'])) {
                $factInSources = false;

                foreach ($sources as $source) {
                    if (str_contains((string) ($source['excerpt'] ?? ''), (string) $case['expectedFact'])) {
                        $factInSources = true;

                        break;
                    }
                }

                $answerContainsFact = str_contains((string) ($data['answer'] ?? ''), (string) $case['expectedFact']);
                $groundingValidity = $groundingValidity && $factInSources && $answerContainsFact ? 1.0 : 0.0;
            }
        }

        $passed = $retrievalRelevance >= 0.999 && $groundingValidity >= 0.999 && $workflowSuccess >= 0.999;

        return $this->shape($retrievalRelevance, $groundingValidity, $workflowSuccess, $passed);
    }

    /** @return array{retrieval_relevance: float|null, grounding_validity: float|null, workflow_success: float, passed: bool} */
    private function shape(?float $retrievalRelevance, ?float $groundingValidity, float $workflowSuccess, bool $passed): array
    {
        return [
            'retrieval_relevance' => $retrievalRelevance,
            'grounding_validity' => $groundingValidity,
            'workflow_success' => $workflowSuccess,
            'passed' => $passed,
        ];
    }

    /** @param array<int, array<string, mixed>> $results */
    private function aggregate(array $results): array
    {
        $total = count($results);
        $passedCount = count(array_filter($results, static fn (array $r): bool => $r['scores']['passed']));

        $applicable = array_values(array_filter($results, static fn (array $r): bool => $r['scores']['retrieval_relevance'] !== null));
        $avgRetrieval = $applicable === [] ? null : array_sum(array_column(array_column($applicable, 'scores'), 'retrieval_relevance')) / count($applicable);
        $avgGrounding = $applicable === [] ? null : array_sum(array_column(array_column($applicable, 'scores'), 'grounding_validity')) / count($applicable);
        $avgWorkflow = array_sum(array_column(array_column($results, 'scores'), 'workflow_success')) / max($total, 1);

        $byCaseType = [];

        foreach ($results as $result) {
            $type = $result['case_type'];
            $byCaseType[$type]['total'] = ($byCaseType[$type]['total'] ?? 0) + 1;
            $byCaseType[$type]['passed'] = ($byCaseType[$type]['passed'] ?? 0) + ($result['scores']['passed'] ? 1 : 0);
        }

        return [
            'total_cases' => $total,
            'passed_cases' => $passedCount,
            'pass_rate' => $total > 0 ? $passedCount / $total : 0.0,
            'average_retrieval_relevance' => $avgRetrieval,
            'average_grounding_validity' => $avgGrounding,
            'average_workflow_success' => $avgWorkflow,
            'by_case_type' => $byCaseType,
        ];
    }
}
