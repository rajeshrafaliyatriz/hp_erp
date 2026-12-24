<?php

namespace Tests\Feature\Console;

use App\Services\Neo4jService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeNeo4jRecord;
use Tests\TestCase;

/**
 * Self-Evolving KG phase 2 (G2G) — g2g:discover-competency-relationships,
 * the write path CompetencyRelationshipDiscoveryEngine never had.
 * `Neo4jService` is stubbed (same technique
 * CompetencyRelationshipDiscoveryEngineTest already uses) — no real Bolt
 * connection.
 */
class DiscoverCompetencyRelationshipsCommandTest extends TestCase
{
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

        Schema::create('g2g_competency_relationship_candidate_events', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('candidate_id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('event_type', 32);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32)->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    private function bindNeo4jRows(array $jobRoleTaskRows, array $courseDevRows = []): void
    {
        $this->app->bind(Neo4jService::class, fn () => new class($jobRoleTaskRows, $courseDevRows) extends Neo4jService {
            public function __construct(private array $jobRoleTaskRows, private array $courseDevRows)
            {
            }

            public function run(string $cypher, array $params = [])
            {
                if (str_contains($cypher, 'EXERCISES_COMPETENCY')) {
                    return array_map(fn ($r) => new FakeNeo4jRecord($r), $this->jobRoleTaskRows);
                }
                if (str_contains($cypher, 'DEVELOPS')) {
                    return array_map(fn ($r) => new FakeNeo4jRecord($r), $this->courseDevRows);
                }

                return [];
            }
        });
    }

    public function test_dry_run_prints_candidates_and_writes_nothing(): void
    {
        $this->bindNeo4jRows([[
            'jobRoleUid' => 'g2g:JobRole:41:10', 'jobRoleName' => 'Teacher',
            'competencyUid' => 'g2g:Competency:41:20', 'competencyName' => 'Classroom Management',
            'taskUids' => ['t1'], 'taskCount' => 2,
        ]]);

        Artisan::call('g2g:discover-competency-relationships', [
            '--tenant' => 41, '--mode' => 'indirect', '--dry-run' => true,
        ]);
        $output = Artisan::output();

        $this->assertStringContainsString('dry-run', $output);
        $this->assertStringContainsString('JobRole g2g:JobRole:41:10', $output);
        $this->assertSame(0, DB::table('g2g_competency_relationship_candidates')->count());
    }

    public function test_a_real_run_persists_a_reviewable_pending_candidate(): void
    {
        $this->bindNeo4jRows([[
            'jobRoleUid' => 'g2g:JobRole:41:10', 'jobRoleName' => 'Teacher',
            'competencyUid' => 'g2g:Competency:41:20', 'competencyName' => 'Classroom Management',
            'taskUids' => ['t1', 't2'], 'taskCount' => 2,
        ]]);

        $exitCode = Artisan::call('g2g:discover-competency-relationships', [
            '--tenant' => 41, '--mode' => 'indirect',
        ]);

        $this->assertSame(0, $exitCode);
        $row = DB::table('g2g_competency_relationship_candidates')->first();
        $this->assertNotNull($row);
        $this->assertSame('PENDING_APPROVAL', $row->status);
        $this->assertSame('jobrole_task_bridge', $row->discovery_method);
        $this->assertSame('g2g:JobRole:41:10', $row->source_uid);
    }

    public function test_low_confidence_candidates_are_counted_and_not_persisted(): void
    {
        config(['graph.discovery.min_confidence' => 0.95]);
        $this->bindNeo4jRows([[
            'jobRoleUid' => 'g2g:JobRole:41:10', 'jobRoleName' => 'Teacher',
            'competencyUid' => 'g2g:Competency:41:20', 'competencyName' => 'Classroom Management',
            'taskUids' => ['t1'], 'taskCount' => 1,
        ]]);

        Artisan::call('g2g:discover-competency-relationships', [
            '--tenant' => 41, '--mode' => 'indirect',
        ]);
        $output = preg_replace('/\s+/', ' ', Artisan::output());

        $this->assertSame(0, DB::table('g2g_competency_relationship_candidates')->count());
        $this->assertMatchesRegularExpression('/low_confidence/', $output);
    }

    public function test_an_unknown_mode_fails_fast_without_touching_the_database(): void
    {
        $exitCode = Artisan::call('g2g:discover-competency-relationships', [
            '--tenant' => 41, '--mode' => 'bogus',
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertSame(0, DB::table('g2g_competency_relationship_candidates')->count());
    }
}
