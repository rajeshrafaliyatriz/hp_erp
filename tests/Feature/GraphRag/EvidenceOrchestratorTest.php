<?php

namespace Tests\Feature\GraphRag;

use App\Domain\AI\Support\AiAuditLogger;
use App\Domain\GraphRag\EvidenceOrchestrator;
use App\Domain\GraphRag\RagEvidenceItem;
use App\Services\Competency\GraphRagRetriever;
use App\Services\Documents\Search\DocumentSearchService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * G2G's Evidence Orchestrator — wraps the existing, unmodified
 * `DocumentSearchService`/`GraphRagRetriever` into the shared
 * `RagEvidenceItem` contract. Both services are rebound here as anonymous
 * subclasses overriding their one public entry point (the same pattern
 * `G2gContextAssemblerTest` already uses for `Neo4jService`): their own
 * FULLTEXT/Cypher internals are pre-existing, unmodified and out of scope —
 * this suite tests EvidenceOrchestrator's own mapping, dedup, access-gate
 * and budget wiring against a KNOWN retrieval result.
 */
class EvidenceOrchestratorTest extends TestCase
{
    private const TENANT = 301;

    private const CALLER = 9001;

    protected function setUp(): void
    {
        parent::setUp();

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

    /** @param array{required_competencies?: array, person_ratings?: array} $context */
    private function fakeCompetencyContext(int $jobroleId, array $context): void
    {
        $this->app->bind(GraphRagRetriever::class, fn () => new class($jobroleId, $context) extends GraphRagRetriever {
            public function __construct(private readonly int $jobroleId, private readonly array $context)
            {
            }

            public function contextFor(int $subInstituteId, int $userId, int $jobroleId): array
            {
                if ($jobroleId !== $this->jobroleId) {
                    return ['jobrole_id' => $jobroleId, 'user_id' => $userId, 'required_competencies' => [], 'person_ratings' => []];
                }

                return [
                    'jobrole_id' => $jobroleId,
                    'user_id' => $userId,
                    'required_competencies' => $this->context['required_competencies'] ?? [],
                    'person_ratings' => $this->context['person_ratings'] ?? [],
                ];
            }
        });
    }

    private function orchestrator(): EvidenceOrchestrator
    {
        return $this->app->make(EvidenceOrchestrator::class);
    }

    public function test_documents_and_competency_evidence_are_combined(): void
    {
        $this->fakeDocuments([
            ['id' => 501, 'title' => 'Fire Safety Policy', 'original_file_name' => 'fire-safety.pdf', 'snippet' => 'evacuate via <mark>exit</mark> route', 'category' => 'policy', 'owner_name' => 'Alice'],
        ]);
        $this->fakeCompetencyContext(77, [
            'required_competencies' => [
                ['competency_id' => 10, 'name' => 'Safety Awareness', 'required_proficiency' => 3, 'is_mandatory' => true, 'kasba_items' => []],
            ],
            'person_ratings' => [
                ['kasba_type' => 'knowledge', 'item_id' => 55, 'rating' => 4, 'source' => 'manager', 'rated_at' => '2026-12-01'],
            ],
        ]);

        $result = $this->orchestrator()->build(self::TENANT, self::CALLER, 'fire safety', ['jobroleId' => 77]);

        $byType = [];

        foreach ($result->items as $item) {
            $byType[$item->evidenceType][] = $item;
        }

        $this->assertCount(1, $byType['document_chunk'] ?? []);
        $this->assertCount(2, $byType['graph_fact'] ?? []);

        $doc = $byType['document_chunk'][0];
        $this->assertSame('doc:501', $doc->evidenceId);
        $this->assertSame('501', $doc->documentId);
        $this->assertSame('document_library', $doc->sourceType);
        $this->assertStringContainsString('Fire Safety Policy', $doc->evidenceContent);
        $this->assertStringNotContainsString('<mark>', $doc->evidenceContent, 'HTML highlighting must be stripped before it reaches the model');

        $competency = null;
        $rating = null;

        foreach ($byType['graph_fact'] as $item) {
            if ($item->provenanceMetadata['original_type'] === 'JobRoleCompetency') {
                $competency = $item;
            } elseif ($item->provenanceMetadata['original_type'] === 'PersonRating') {
                $rating = $item;
            }
        }

        $this->assertNotNull($competency);
        $this->assertSame('graph:JobRoleCompetency:77:10', $competency->evidenceId);
        $this->assertNotNull($competency->graphPath);
        $this->assertSame('JobRole', $competency->graphPath['origin']['label']);
        $this->assertSame('77', $competency->graphPath['origin']['id']);
        $this->assertCount(2, $competency->graphPath['steps']);
        $this->assertSame('REQUIRES_COMPETENCY', $competency->graphPath['steps'][1]['relationship']);

        $this->assertNotNull($rating);
        $this->assertSame('graph:PersonRating:' . self::CALLER . ':55', $rating->evidenceId);
        $this->assertSame('Person', $rating->graphPath['origin']['label']);
        $this->assertSame((string) self::CALLER, $rating->graphPath['origin']['id']);
    }

    public function test_without_a_jobrole_option_no_graph_rag_retriever_call_is_made(): void
    {
        $this->fakeDocuments([]);

        $calls = 0;
        $this->app->bind(GraphRagRetriever::class, function () use (&$calls) {
            return new class($calls) extends GraphRagRetriever {
                public function __construct(private int &$calls)
                {
                }

                public function contextFor(int $subInstituteId, int $userId, int $jobroleId): array
                {
                    $this->calls++;

                    return ['jobrole_id' => $jobroleId, 'user_id' => $userId, 'required_competencies' => [], 'person_ratings' => []];
                }
            };
        });

        $result = $this->orchestrator()->build(self::TENANT, self::CALLER, 'anything', []);

        $this->assertSame(0, $calls);
        $this->assertSame([], $result->items);
    }

    #[Group('critical-security')]
    public function test_tenant_id_flows_through_to_every_item(): void
    {
        $this->fakeDocuments([
            ['id' => 1, 'title' => 'A', 'original_file_name' => 'a.pdf', 'snippet' => null, 'category' => null, 'owner_name' => null],
        ]);

        $result = $this->orchestrator()->build(self::TENANT, self::CALLER, 'a', []);

        $this->assertNotEmpty($result->items);

        foreach ($result->items as $item) {
            $this->assertSame(self::TENANT, $item->tenantId);
        }
    }

    public function test_an_evidence_retrieved_audit_row_is_written(): void
    {
        $this->fakeDocuments([
            ['id' => 1, 'title' => 'A', 'original_file_name' => 'a.pdf', 'snippet' => null, 'category' => null, 'owner_name' => null],
        ]);

        $result = $this->orchestrator()->build(self::TENANT, self::CALLER, 'a', []);

        $row = DB::table('ai_audit_logs')
            ->where('event_type', AiAuditLogger::EVIDENCE_RETRIEVED)
            ->where('sub_institute_id', self::TENANT)
            ->first();

        $this->assertNotNull($row);
        $this->assertSame(self::CALLER, (int) $row->actor_id);

        $payload = json_decode((string) $row->payload, true);
        $this->assertSame($result->retrievalTraceId, $payload['trace_id']);
        $this->assertSame(1, $payload['evidence_count']);
    }

    #[Group('critical-security')]
    public function test_access_gate_mechanism_denies_and_allows_by_configured_role_category(): void
    {
        config(['graph_rag.access.min_role_category' => ['JobRoleCompetency' => 'admin']]);

        $this->fakeDocuments([]);
        $this->fakeCompetencyContext(77, [
            'required_competencies' => [
                ['competency_id' => 10, 'name' => 'Safety Awareness', 'required_proficiency' => 3, 'is_mandatory' => true, 'kasba_items' => []],
            ],
        ]);

        $denied = $this->orchestrator()->build(self::TENANT, self::CALLER, 'q', ['jobroleId' => 77, 'roleCategory' => 'staff']);
        $this->assertSame([], $denied->items, 'staff must not see a competency item floored at admin');

        $allowed = $this->orchestrator()->build(self::TENANT, self::CALLER, 'q', ['jobroleId' => 77, 'roleCategory' => 'admin']);
        $this->assertCount(1, $allowed->items);
    }

    public function test_a_tiny_item_budget_trims_the_result_and_flags_truncation(): void
    {
        $this->fakeDocuments([
            ['id' => 1, 'title' => 'A', 'original_file_name' => 'a.pdf', 'snippet' => null, 'category' => null, 'owner_name' => null],
        ]);
        $this->fakeCompetencyContext(77, [
            'required_competencies' => [
                ['competency_id' => 10, 'name' => 'Safety Awareness', 'required_proficiency' => 3, 'is_mandatory' => true, 'kasba_items' => []],
            ],
        ]);

        config(['graph_rag.budgets.max_evidence_items' => 1]);

        $result = $this->orchestrator()->build(self::TENANT, self::CALLER, 'a', ['jobroleId' => 77]);

        $this->assertTrue($result->truncated);
        $this->assertContains('max_items_exceeded', $result->truncationReasons);
        $this->assertCount(1, $result->items);

        $row = DB::table('ai_audit_logs')
            ->where('event_type', AiAuditLogger::EVIDENCE_TRUNCATED)
            ->where('related_type', 'RagEvidenceResult')
            ->first();

        $this->assertNotNull($row, 'a truncation must write its own evidence.truncated audit row');
    }

    public function test_under_the_default_budget_nothing_is_truncated(): void
    {
        $this->fakeDocuments([
            ['id' => 1, 'title' => 'A', 'original_file_name' => 'a.pdf', 'snippet' => null, 'category' => null, 'owner_name' => null],
        ]);

        $result = $this->orchestrator()->build(self::TENANT, self::CALLER, 'a', []);

        $this->assertFalse($result->truncated);
        $this->assertSame([], $result->truncationReasons);
    }
}
