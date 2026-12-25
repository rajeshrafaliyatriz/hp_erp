<?php

declare(strict_types=1);

namespace Tests\Feature\Intelligence;

use App\Domain\GraphIntelligence\Evaluation\IntelligenceEvaluationDataset;
use App\Domain\GraphIntelligence\Evaluation\IntelligenceEvaluationService;
use App\Models\auth\tbluserModel;
use App\Services\Neo4jService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Exercises the REAL `IntelligenceEvaluationService` against real routes and
 * real middleware (`AiAuth`/`AiContextHydrator`/`RequirePlatformRight`) over
 * an HTTP-level round trip — the same discipline
 * `Tests\Feature\Intelligence\GraphIntelligenceEndpointsTest` already uses
 * for this exact route group, whose fixture shape this test's `setUp()`
 * deliberately mirrors (same tables, same stubbed `Neo4jService`, same
 * `Http::preventStrayRequests()`) so both tests agree on what a real
 * dispatch through this stack requires.
 *
 * Runs against this suite's own sqlite `:memory:` connection
 * (`phpunit.xml`'s own `DB_CONNECTION=sqlite`) — never the real dev MySQL
 * database `intelligence:evaluate` runs against live. No `->foreign()`
 * constraint is declared on any table created here, so there is no
 * MySQL-only FK surprise to work around in this environment (see
 * `IntelligenceEvaluateCommand`'s own docblock for why the real run needs a
 * real tenant id for exactly that reason).
 */
class IntelligenceEvaluationServiceTest extends TestCase
{
    private const PRIMARY_TENANT = 51;

    private const SECONDARY_TENANT = 900002;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Http::preventStrayRequests();
        config(['cross_product.jwt_secret' => 'a-shared-secret', 'cross_product.eb_base_url' => 'https://eb.example.test']);

        $this->app->bind(Neo4jService::class, fn () => new class extends Neo4jService {
            public function __construct()
            {
            }

            public function run(string $cypher, array $params = [])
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
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->integer('is_admin')->default(0);
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('department_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamp('terminated_date')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('status')->default(1);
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
        Schema::create('g2g_competency_relationship_candidates', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('source_label', 64);
            $t->string('source_uid', 191);
            $t->string('target_label', 64);
            $t->string('target_uid', 191);
            $t->string('relationship_type', 64);
            $t->string('status', 32)->default('DISCOVERED');
            $t->decimal('confidence', 5, 4)->default(0);
            $t->longText('evidence')->nullable();
            $t->string('discovery_method', 32);
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('hpbrain_reasoning_steps', function ($t) {
            $t->string('id', 36);
            $t->string('tenant_id', 36);
            $t->string('case_id', 36)->nullable();
            $t->string('signal_id', 36)->nullable();
            $t->integer('step_order')->default(1);
            $t->text('description')->default('');
            $t->decimal('confidence_score', 6, 4)->default(0);
            $t->timestamp('created_date')->nullable();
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

        DB::table('tblmenumaster_g2g')->insert([
            ['id' => IntelligenceEvaluationDataset::MENU_KNOWLEDGE_GRAPH, 'access_link' => '/ai/knowledge-graph', 'parent_id' => 1],
            ['id' => IntelligenceEvaluationDataset::MENU_KNOWLEDGE_GRAPH_HEALTH, 'access_link' => '/ai/knowledge-graph-health', 'parent_id' => 1],
            ['id' => IntelligenceEvaluationDataset::MENU_KNOWLEDGE_GRAPH_COMPETENCY_RELATIONSHIPS, 'access_link' => '/ai/knowledge-graph-competency-relationships', 'parent_id' => 1],
        ]);
    }

    public function test_the_full_dataset_passes_against_real_routes_and_real_middleware(): void
    {
        $report = app(IntelligenceEvaluationService::class)->runContract(
            IntelligenceEvaluationDataset::cases(),
            self::PRIMARY_TENANT,
            self::SECONDARY_TENANT
        );

        $failed = array_values(array_filter($report['cases'], static fn (array $c): bool => ! $c['passed']));

        $this->assertSame([], $failed, 'every failing case: ' . json_encode($failed, JSON_PRETTY_PRINT));
        $this->assertSame(1.0, $report['aggregate']['pass_rate']);
        $this->assertSame(count(IntelligenceEvaluationDataset::cases()), $report['aggregate']['total_cases']);
    }

    public function test_a_no_right_case_is_genuinely_refused_403_not_a_false_positive(): void
    {
        // Isolate ONE representative case end to end, independent of the
        // full-dataset run above, so a change to RequirePlatformRight's own
        // behaviour would be caught here even if some unrelated case masked
        // it in the aggregate.
        $report = app(IntelligenceEvaluationService::class)->runContract(
            array_values(array_filter(
                IntelligenceEvaluationDataset::cases(),
                static fn (array $c): bool => $c['id'] === 'V01-search-no-right'
            )),
            self::PRIMARY_TENANT,
            self::SECONDARY_TENANT
        );

        $this->assertSame('refused_403', $report['cases'][0]['actual']);
        $this->assertTrue($report['cases'][0]['passed']);
    }

    public function test_the_cross_tenant_case_really_would_have_caught_a_leak(): void
    {
        // CONTROL, same spirit as TenantIsolationMatrixTest's own
        // "the hostile data really is hostile" check: prove the secondary
        // tenant's row genuinely exists before trusting that it did not leak.
        app(IntelligenceEvaluationService::class)->runContract(
            array_values(array_filter(
                IntelligenceEvaluationDataset::cases(),
                static fn (array $c): bool => $c['caseType'] === 'cross_tenant_isolation'
            )),
            self::PRIMARY_TENANT,
            self::SECONDARY_TENANT
        );

        $this->assertSame(
            1,
            DB::table('g2g_competency_relationship_candidates')->where('sub_institute_id', self::SECONDARY_TENANT)->count(),
            'the control row this case plants must exist — otherwise "isolated" proves nothing'
        );
    }

    public function test_collect_live_reads_the_real_candidate_backlog(): void
    {
        DB::table('g2g_competency_relationship_candidates')->insert([
            ['sub_institute_id' => self::PRIMARY_TENANT, 'source_label' => 'JobRole', 'source_uid' => 'a', 'target_label' => 'Competency', 'target_uid' => 'b', 'relationship_type' => 'REQUIRES_COMPETENCY', 'status' => 'PENDING_APPROVAL', 'discovery_method' => 'test', 'created_at' => now(), 'updated_at' => now()],
            ['sub_institute_id' => self::PRIMARY_TENANT, 'source_label' => 'JobRole', 'source_uid' => 'c', 'target_label' => 'Competency', 'target_uid' => 'd', 'relationship_type' => 'REQUIRES_COMPETENCY', 'status' => 'PENDING_APPROVAL', 'discovery_method' => 'test', 'created_at' => now(), 'updated_at' => now()],
            ['sub_institute_id' => self::PRIMARY_TENANT, 'source_label' => 'JobRole', 'source_uid' => 'e', 'target_label' => 'Competency', 'target_uid' => 'f', 'relationship_type' => 'REQUIRES_COMPETENCY', 'status' => 'APPROVED', 'discovery_method' => 'test', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $metrics = app(IntelligenceEvaluationService::class)->collectLive(self::PRIMARY_TENANT);

        // 2 PENDING_APPROVAL, not 3 — the one APPROVED row must not count
        // toward a "pending review" backlog.
        $this->assertSame(2.0, $metrics['relationship.candidate_review_backlog']);
    }

    public function test_collect_live_honestly_reports_a_zero_backlog_rather_than_omitting_it(): void
    {
        // Zero pending candidates for a tenant is a real, measurable fact
        // (not an absence of a mechanism) — unlike candidate_approval_rate,
        // which IS omitted when 0 reviewed/0 total makes the ratio
        // undefined. See collectLive()'s own docblock.
        $metrics = app(IntelligenceEvaluationService::class)->collectLive(self::PRIMARY_TENANT);

        $this->assertSame(0.0, $metrics['relationship.candidate_review_backlog']);
    }

    public function test_collect_live_reads_the_real_explainable_recommendation_rate(): void
    {
        DB::table('hpbrain_reasoning_steps')->insert([
            'id' => 'step-1', 'tenant_id' => (string) self::PRIMARY_TENANT, 'created_date' => now(),
        ]);
        DB::table('hpbrain_recommendations')->insert([
            ['id' => 'rec-explainable', 'tenant_id' => (string) self::PRIMARY_TENANT, 'status' => 'open', 'reasoning_step_id' => 'step-1', 'created_date' => now(), 'updated_date' => now()],
            ['id' => 'rec-unexplainable', 'tenant_id' => (string) self::PRIMARY_TENANT, 'status' => 'open', 'reasoning_step_id' => null, 'created_date' => now(), 'updated_date' => now()],
        ]);

        $metrics = app(IntelligenceEvaluationService::class)->collectLive(self::PRIMARY_TENANT);

        // 1 of 2 has a reasoning_step_id that resolves to anything at all —
        // RecommendationRepository::reasoningStep(null, ...) can never find
        // a row, so this must be 0.5, never a fabricated 1.0.
        $this->assertSame(0.5, $metrics['context_graph.explainable_recommendation_rate']);
    }
}
