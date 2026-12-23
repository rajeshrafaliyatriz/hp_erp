<?php

namespace Tests\Unit\Domain\KnowledgeGraph\Analytics;

use App\Domain\KnowledgeGraph\Analytics\CompetencyRelationshipCandidateWriter;
use App\Domain\KnowledgeGraph\Analytics\CompetencyRelationshipGovernanceService;
use App\Services\Graph\CypherRunner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

/**
 * Self-Evolving KG phase 2 (G2G) — proves the full propose -> approve ->
 * project -> reject -> retract lifecycle for competency-relationship
 * candidates, and that nothing reaches Neo4j before an explicit approval.
 *
 * MOCKED NEO4J ONLY. `FakeRecordingCypherRunner` below (a minimal,
 * purpose-built fake — not the shared `Tests\Support\FakeCypherRunner`,
 * whose canned-response keying is built for G2gGraphProjector's own
 * params shape, not this feature's) records every call and returns a
 * caller-configured count — no network call, no real graph touched.
 *
 * `graph.sync.writes_enabled` has no live config/graph.php in this repo
 * (confirmed 2026-12-22) and defaults false — every test here either
 * leaves that default alone (proving the dry_run path) or explicitly
 * flips it on for ONE test at a time, always with a fake runner bound,
 * never the real container-resolved CypherRunner.
 */
class CompetencyRelationshipGovernanceServiceTest extends TestCase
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

        config(['graph.sync.writes_enabled' => false]);
    }

    private function seedPendingRow(int $tenant = 41): int
    {
        return (int) DB::table('g2g_competency_relationship_candidates')->insertGetId([
            'sub_institute_id' => $tenant,
            'source_label' => 'JobRole',
            'source_uid' => 'g2g:JobRole:'.$tenant.':10',
            'target_label' => 'Competency',
            'target_uid' => 'g2g:Competency:'.$tenant.':20',
            'relationship_type' => 'REQUIRES_COMPETENCY',
            'status' => 'PENDING_APPROVAL',
            'confidence' => 0.7,
            'evidence' => json_encode(['exercising_task_count' => 2]),
            'discovery_method' => 'jobrole_task_bridge',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function governance(?CypherRunner $cypher = null): CompetencyRelationshipGovernanceService
    {
        return new CompetencyRelationshipGovernanceService(new CompetencyRelationshipCandidateWriter(), $cypher);
    }

    public function test_approving_a_pending_candidate_without_the_writes_gate_enabled_reports_dry_run(): void
    {
        $id = $this->seedPendingRow();
        $fake = new FakeRecordingCypherRunner();

        $result = $this->governance($fake)->approve(41, $id, 7);

        $this->assertSame('approved', $result['status']);
        $this->assertSame('dry_run', $result['projection']['mode']);
        $this->assertSame([], $fake->calls, 'the writes gate being off must mean Neo4j is never even called');
        $this->assertSame('APPROVED', DB::table('g2g_competency_relationship_candidates')->where('id', $id)->value('status'));
    }

    public function test_approving_with_the_writes_gate_enabled_merges_the_edge_into_neo4j(): void
    {
        config(['graph.sync.writes_enabled' => true]);
        $id = $this->seedPendingRow();
        $fake = new FakeRecordingCypherRunner(mergeCount: 1);

        $result = $this->governance($fake)->approve(41, $id, 7);

        $this->assertTrue($result['projection']['projected']);
        $this->assertSame('neo4j', $result['projection']['mode']);
        $this->assertCount(1, $fake->calls);
        $this->assertStringContainsString('MERGE (a)-[r:REQUIRES_COMPETENCY', $fake->calls[0]['cypher']);
        $this->assertSame('g2g_competency_relationship_candidates', $fake->calls[0]['params']['sourceTable']);
    }

    public function test_approving_an_unknown_schema_relationship_type_reports_noop_not_a_crash(): void
    {
        config(['graph.sync.writes_enabled' => true]);
        $id = DB::table('g2g_competency_relationship_candidates')->insertGetId([
            'sub_institute_id' => 41, 'source_label' => 'JobRole', 'source_uid' => 'g2g:JobRole:41:10',
            'target_label' => 'JobRole', 'target_uid' => 'g2g:JobRole:41:11',
            'relationship_type' => 'SUGGESTED_SUCCESSION_LINK', 'status' => 'PENDING_APPROVAL',
            'confidence' => 0.6, 'evidence' => json_encode(['shared_competency_count' => 4]),
            'discovery_method' => 'competency_overlap_no_pool', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $fake = new FakeRecordingCypherRunner();

        $result = $this->governance($fake)->approve(41, $id, 7);

        $this->assertFalse($result['projection']['projected']);
        $this->assertSame('noop', $result['projection']['mode']);
        $this->assertSame([], $fake->calls, 'an unknown type must never even reach Cypher interpolation');
        // The row is still marked APPROVED (an honest human review decision);
        // only the GRAPH side is a no-op.
        $this->assertSame('APPROVED', DB::table('g2g_competency_relationship_candidates')->where('id', $id)->value('status'));
    }

    public function test_approving_a_candidate_that_is_not_pending_approval_is_refused(): void
    {
        $id = $this->seedPendingRow();
        DB::table('g2g_competency_relationship_candidates')->where('id', $id)->update(['status' => 'REJECTED']);
        $fake = new FakeRecordingCypherRunner();

        $this->expectException(InvalidArgumentException::class);
        $this->governance($fake)->approve(41, $id, 7);
    }

    public function test_rejecting_a_pending_candidate_never_touches_neo4j(): void
    {
        config(['graph.sync.writes_enabled' => true]);
        $id = $this->seedPendingRow();
        $fake = new FakeRecordingCypherRunner();

        $result = $this->governance($fake)->reject(41, $id, 7, 'not a real requirement');

        $this->assertSame('rejected', $result['status']);
        $this->assertSame([], $fake->calls);
        $this->assertSame('REJECTED', DB::table('g2g_competency_relationship_candidates')->where('id', $id)->value('status'));
    }

    public function test_rolling_back_an_approved_candidate_retracts_its_live_edge(): void
    {
        config(['graph.sync.writes_enabled' => true]);
        $id = $this->seedPendingRow();
        $this->governance(new FakeRecordingCypherRunner(mergeCount: 1))->approve(41, $id, 7);

        $deleteFake = new FakeRecordingCypherRunner(mergeCount: 1);
        $result = $this->governance($deleteFake)->rollback(41, $id, 9, 'reconsidered');

        $this->assertSame('rolled_back', $result['status']);
        $this->assertTrue($result['retraction']['retracted']);
        $this->assertStringContainsString('DELETE r', $deleteFake->calls[0]['cypher']);
        $this->assertSame('REJECTED', DB::table('g2g_competency_relationship_candidates')->where('id', $id)->value('status'));
    }

    public function test_rolling_back_a_candidate_that_was_never_approved_is_refused(): void
    {
        $id = $this->seedPendingRow();
        $fake = new FakeRecordingCypherRunner();

        $this->expectException(InvalidArgumentException::class);
        $this->governance($fake)->rollback(41, $id, 7);
    }

    public function test_every_transition_is_recorded_in_the_audit_event_log(): void
    {
        $id = $this->seedPendingRow();
        $this->governance(new FakeRecordingCypherRunner())->approve(41, $id, 7, 'ok');

        $events = DB::table('g2g_competency_relationship_candidate_events')->where('candidate_id', $id)->orderBy('id')->get();
        $this->assertSame('status_changed', $events->last()->event_type);
        $this->assertSame('PENDING_APPROVAL', $events->last()->from_status);
        $this->assertSame('APPROVED', $events->last()->to_status);
        $this->assertSame(7, $events->last()->actor_id);
    }

    public function test_an_unknown_candidate_id_is_reported_as_not_found(): void
    {
        $this->expectException(RuntimeException::class);
        $this->governance(new FakeRecordingCypherRunner())->approve(41, 999999, 7);
    }

    public function test_approving_a_candidate_belonging_to_another_tenant_is_refused(): void
    {
        $id = $this->seedPendingRow(41);

        $this->expectException(RuntimeException::class);
        $this->governance(new FakeRecordingCypherRunner())->approve(99, $id, 7);
    }

    public function test_the_writer_upsert_refreshes_an_unreviewed_candidate_found_by_a_second_discovery_method(): void
    {
        $writer = new CompetencyRelationshipCandidateWriter();
        $candidate = [
            'source_label' => 'JobRole', 'source_uid' => 'g2g:JobRole:41:10',
            'target_label' => 'Competency', 'target_uid' => 'g2g:Competency:41:20',
            'relationship_type' => 'REQUIRES_COMPETENCY', 'confidence' => 0.6,
            'evidence' => ['bridge' => 'jobrole_task'], 'discovery_method' => 'jobrole_task_bridge',
        ];
        $first = $writer->upsert(41, $candidate);
        $this->assertTrue($first['created']);

        $second = $writer->upsert(41, array_merge($candidate, ['confidence' => 0.85, 'evidence' => ['bridge' => 'course_enrollment'], 'discovery_method' => 'course_development_bridge']));
        $this->assertFalse($second['created']);
        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(1, DB::table('g2g_competency_relationship_candidates')->count(), 'the same pair must not be duplicated');
        $this->assertSame(0.85, (float) DB::table('g2g_competency_relationship_candidates')->where('id', $first['id'])->value('confidence'));
    }

    public function test_the_writer_upsert_never_reopens_an_already_reviewed_candidate(): void
    {
        $writer = new CompetencyRelationshipCandidateWriter();
        $candidate = [
            'source_label' => 'JobRole', 'source_uid' => 'g2g:JobRole:41:10',
            'target_label' => 'Competency', 'target_uid' => 'g2g:Competency:41:20',
            'relationship_type' => 'REQUIRES_COMPETENCY', 'confidence' => 0.6,
            'evidence' => ['bridge' => 'jobrole_task'], 'discovery_method' => 'jobrole_task_bridge',
        ];
        $first = $writer->upsert(41, $candidate);
        $writer->transitionStatus(41, $first['id'], 'PENDING_APPROVAL', 'REJECTED', 1);

        $second = $writer->upsert(41, array_merge($candidate, ['confidence' => 0.95]));

        $this->assertSame('already_reviewed', $second['skipped_reason']);
        $this->assertSame('REJECTED', DB::table('g2g_competency_relationship_candidates')->where('id', $first['id'])->value('status'));
    }

    // -----------------------------------------------------------------
    // REAL NEO4J — written, NOT executed. See the class docblock above.
    // -----------------------------------------------------------------

    /**
     * The genuine end-to-end proof: approve() against the REAL configured
     * Neo4j Neo4jCypherRunner (not FakeRecordingCypherRunner) -> assert a
     * real (:JobRole)-[:REQUIRES_COMPETENCY]->(:Competency) edge exists ->
     * rollback() -> assert it's gone. Uses fictitious uids that cannot
     * collide with real G2G data, and cleans up in a finally block
     * regardless of pass/fail.
     *
     * NOT RUN BY DEFAULT. Unlike EB (confirmed 2026-12-22: already live),
     * this repo's graph.sync.writes_enabled defaults false with no
     * config/graph.php declaring it otherwise — this test explicitly flips
     * it on for itself, which performs a genuine write against the shared
     * dev Neo4j instance. Per this session's explicit instruction, it is
     * skipped unless RUN_REAL_NEO4J_LIFECYCLE_TEST=1 — ask for explicit
     * approval before ever setting that.
     */
    public function test_REAL_neo4j_full_lifecycle_merges_and_retracts_a_real_edge(): void
    {
        if (! env('RUN_REAL_NEO4J_LIFECYCLE_TEST')) {
            $this->markTestSkipped(
                'Writes a real edge to the shared dev Neo4j instance once graph.sync.writes_enabled '
                .'is flipped on. Not run without explicit approval and RUN_REAL_NEO4J_LIFECYCLE_TEST=1 '
                .'— see this test\'s own docblock.'
            );
        }

        config(['graph.sync.writes_enabled' => true]);
        $tenant = 999999001;
        $sourceUid = 'g2g:JobRole:'.$tenant.':test-996201';
        $targetUid = 'g2g:Competency:'.$tenant.':test-996202';

        $id = DB::table('g2g_competency_relationship_candidates')->insertGetId([
            'sub_institute_id' => $tenant, 'source_label' => 'JobRole', 'source_uid' => $sourceUid,
            'target_label' => 'Competency', 'target_uid' => $targetUid,
            'relationship_type' => 'REQUIRES_COMPETENCY', 'status' => 'PENDING_APPROVAL',
            'confidence' => 0.7, 'evidence' => json_encode(['exercising_task_count' => 2]),
            'discovery_method' => 'jobrole_task_bridge', 'created_at' => now(), 'updated_at' => now(),
        ]);

        /** @var CypherRunner $cypher */
        $cypher = $this->app->make(CypherRunner::class);

        try {
            $cypher->run(
                'MERGE (a:G2gNode:JobRole {uid: $a, sub_institute_id: $tenant}) '
                .'MERGE (b:G2gNode:Competency {uid: $b, sub_institute_id: $tenant})',
                ['a' => $sourceUid, 'b' => $targetUid, 'tenant' => $tenant]
            );

            $this->governance($cypher)->approve($tenant, $id, 7);

            $live = $cypher->query(
                'MATCH (:G2gNode:JobRole {uid: $a, sub_institute_id: $tenant})-[r:REQUIRES_COMPETENCY]->(:G2gNode:Competency {uid: $b, sub_institute_id: $tenant}) RETURN count(r) AS c',
                ['a' => $sourceUid, 'b' => $targetUid, 'tenant' => $tenant]
            );
            $this->assertSame(1, (int) $live[0]['c'], 'approved must now be live in Neo4j');

            $this->governance($cypher)->rollback($tenant, $id, 9);

            $liveAfterRollback = $cypher->query(
                'MATCH (:G2gNode:JobRole {uid: $a, sub_institute_id: $tenant})-[r:REQUIRES_COMPETENCY]->(:G2gNode:Competency {uid: $b, sub_institute_id: $tenant}) RETURN count(r) AS c',
                ['a' => $sourceUid, 'b' => $targetUid, 'tenant' => $tenant]
            );
            $this->assertSame(0, (int) $liveAfterRollback[0]['c'], 'rolled-back must be retracted');
        } finally {
            $cypher->run(
                'MATCH (a:G2gNode:JobRole {uid: $a}) OPTIONAL MATCH (b:G2gNode:Competency {uid: $b}) DETACH DELETE a, b',
                ['a' => $sourceUid, 'b' => $targetUid]
            );
        }
    }
}

/**
 * Minimal CypherRunner fake purpose-built for this test file: every call is
 * recorded, and query() returns a caller-configured row count regardless of
 * the Cypher text — this feature's governance service only ever cares about
 * "was it merged/deleted" (count > 0), never about matching canned responses
 * per query shape the way the shared G2gGraphProjector fake does.
 */
final class FakeRecordingCypherRunner implements CypherRunner
{
    /** @var list<array{cypher: string, params: array<string, mixed>}> */
    public array $calls = [];

    public function __construct(private readonly int $mergeCount = 0)
    {
    }

    public function run(string $cypher, array $params = []): void
    {
        $this->calls[] = ['cypher' => $cypher, 'params' => $params];
    }

    public function query(string $cypher, array $params = []): array
    {
        $this->calls[] = ['cypher' => $cypher, 'params' => $params];

        return [['c' => $this->mergeCount]];
    }
}
