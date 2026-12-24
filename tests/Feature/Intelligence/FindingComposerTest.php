<?php

namespace Tests\Feature\Intelligence;

use App\Domain\Intelligence\Findings\FindingComposer;
use App\Domain\Intelligence\Findings\FindingVocabulary;
use App\Services\Ai\AiRequestScope;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * End-to-end over sqlite (this repo's own test-suite convention — see
 * GraphIntelligenceEndpointsTest), both registered FindingSources. Proves
 * composition, classification and the platform-owner refusal rule for
 * real; does not touch Neo4j — neither source needs it.
 */
class FindingComposerTest extends TestCase
{
    private const TENANT_A = 51;

    private const TENANT_B = 52;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('g2g_competency_relationship_candidates', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id')->index();
            $table->string('source_label', 64);
            $table->string('source_uid', 255);
            $table->string('target_label', 64);
            $table->string('target_uid', 255);
            $table->string('relationship_type', 64);
            $table->string('status', 32)->default('DISCOVERED')->index();
            $table->decimal('confidence', 5, 4)->default(0);
            $table->json('evidence')->nullable();
            $table->string('discovery_method', 32)->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('graph_health_proposals', function (Blueprint $table): void {
            $table->string('proposal_id', 64)->primary();
            $table->string('sub_institute_id', 64)->index();
            $table->string('product', 32)->default('default');
            $table->string('status', 32)->default('pending_approval');
            $table->string('category', 64);
            $table->string('action', 64);
            $table->json('target_ids');
            $table->json('proposed_patch');
            $table->text('rationale')->nullable();
            $table->string('proposed_by', 128);
            $table->timestamp('proposed_at');
            $table->string('reviewed_by', 128)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
    }

    private function scope(int $tenant = self::TENANT_A, bool $platformOwner = false): AiRequestScope
    {
        return new AiRequestScope(1, 'admin', $tenant, [$tenant], 1, null, true, $platformOwner);
    }

    private function composer(): FindingComposer
    {
        return app(FindingComposer::class);
    }

    private function seedCandidate(int $tenant, string $status = 'DISCOVERED', ?int $reviewedBy = null): int
    {
        return (int) DB::table('g2g_competency_relationship_candidates')->insertGetId([
            'sub_institute_id' => $tenant,
            'source_label' => 'JobRole',
            'source_uid' => 'g2g:JobRole:'.$tenant.':10',
            'target_label' => 'Competency',
            'target_uid' => 'g2g:Competency:'.$tenant.':20',
            'relationship_type' => 'REQUIRES_COMPETENCY',
            'status' => $status,
            'confidence' => 0.8,
            'evidence' => json_encode(['exercising_task_count' => 3]),
            'discovery_method' => 'jobrole_task_bridge',
            'reviewed_by' => $reviewedBy,
            'reviewed_at' => $reviewedBy !== null ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_a_platform_owner_is_refused_not_scanned_across_every_tenant(): void
    {
        $this->seedCandidate(self::TENANT_A);

        $result = $this->composer()->compose([], [], $this->scope(self::TENANT_A, platformOwner: true));

        $this->assertSame([], $result['findings']);
        $this->assertSame('access_restricted', $result['sources'][0]['state']);
    }

    public function test_tenant_isolation_a_candidate_seeded_under_one_tenant_never_appears_under_another(): void
    {
        $this->seedCandidate(self::TENANT_A);

        $resultA = $this->composer()->compose(['g2g_competency_relationship_candidates'], [], $this->scope(self::TENANT_A));
        $resultB = $this->composer()->compose(['g2g_competency_relationship_candidates'], [], $this->scope(self::TENANT_B));

        $this->assertNotEmpty($resultA['findings']);
        $this->assertSame([], $resultB['findings']);
    }

    public function test_an_unapproved_candidate_is_hypothesis(): void
    {
        $this->seedCandidate(self::TENANT_A);

        $result = $this->composer()->compose(['g2g_competency_relationship_candidates'], [], $this->scope());

        $this->assertNotEmpty($result['findings']);
        $this->assertSame(FindingVocabulary::HYPOTHESIS, $result['findings'][0]->classification);
    }

    public function test_an_approved_candidate_with_an_attributable_reviewer_is_validated_fact(): void
    {
        $this->seedCandidate(self::TENANT_A, 'APPROVED', reviewedBy: 7);

        $result = $this->composer()->compose(['g2g_competency_relationship_candidates'], [], $this->scope());

        $this->assertNotEmpty($result['findings']);
        $this->assertSame(FindingVocabulary::VALIDATED_FACT, $result['findings'][0]->classification);
    }

    public function test_graph_health_proposal_without_persisted_confidence_reports_none(): void
    {
        DB::table('graph_health_proposals')->insert([
            'proposal_id' => 'ghp-test-1',
            'sub_institute_id' => (string) self::TENANT_A,
            'product' => 'knowledge_graph',
            'status' => 'pending_approval',
            'category' => 'duplicate_entity',
            'action' => 'merge_duplicate_entities',
            'target_ids' => json_encode(['g2g:JobRole:1', 'g2g:JobRole:2']),
            'proposed_patch' => json_encode(['merge' => true]),
            'rationale' => 'Two nodes appear to be the same job role.',
            'proposed_by' => 'system:graph-health',
            'proposed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $result = $this->composer()->compose(['graph_health_proposals'], [], $this->scope());

        $this->assertNotEmpty($result['findings']);
        $this->assertNull($result['findings'][0]->confidence);
        $this->assertSame(FindingVocabulary::CONFIDENCE_NONE, $result['findings'][0]->confidenceBasis['kind']);
    }

    public function test_an_unknown_source_key_is_safely_omitted(): void
    {
        $result = $this->composer()->compose(['not_a_real_source'], [], $this->scope());

        $this->assertSame([], $result['findings']);
        $this->assertSame('not_applicable', $result['sources'][0]['state']);
    }
}
