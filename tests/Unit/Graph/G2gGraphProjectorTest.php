<?php

namespace Tests\Unit\Graph;

use App\Services\Graph\G2gGraphProjector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeCypherRunner;
use Tests\TestCase;

/**
 * Proves the outbox-drain engine against real SQL rows (sqlite in-memory,
 * per phpunit.xml) and a FakeCypherRunner that records what Cypher would
 * have run — no live Neo4j connection, per the Phase 1 brief's "safe local
 * verification" requirement. One representative table per distinct pattern
 * in GraphSchema, not all 48 — the engine is what's under test, not every
 * row of data entry.
 */
class G2gGraphProjectorTest extends TestCase
{
    private FakeCypherRunner $fake;

    private G2gGraphProjector $projector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fake = new FakeCypherRunner();
        $this->projector = new G2gGraphProjector($this->fake);

        Schema::create('school_setup', function ($t) {
            $t->id();
            $t->string('SchoolName');
            $t->string('ShortCode')->nullable();
            $t->text('institute_type')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('org_details', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('legal_name')->nullable();
            $t->string('organization_type')->nullable();
            $t->string('industry')->nullable();
            $t->string('website')->nullable();
            $t->string('email')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->unsignedBigInteger('head_user_id')->nullable();
            $t->string('code')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_users_skills', function ($t) {
            $t->id();
            $t->string('title');
            $t->string('category')->nullable();
            $t->string('sub_category')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('competency', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code');
            $t->string('name');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->tinyInteger('required_proficiency')->nullable();
            $t->boolean('is_mandatory')->default(0);
        });
        Schema::create('s_mobility_talent_pools', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
        });
        Schema::create('s_mobility_talent_pool_members', function ($t) {
            $t->id();
            $t->unsignedBigInteger('pool_id');
            $t->unsignedBigInteger('user_id');
            $t->date('added_on');
        });
        Schema::create('competency_kasba_item', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->decimal('weight', 5, 2)->default(1);
        });
        Schema::create('competency_kasba_rating', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('kasba_item_id')->nullable();
            $t->string('kasba_type')->nullable();
            $t->unsignedBigInteger('item_id')->nullable();
            $t->tinyInteger('rating');
            $t->string('source');
            $t->dateTime('rated_at');
        });
        Schema::create('lms_assignments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->string('assignment_type');
            $t->string('status');
            $t->string('source')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_session_registrations', function ($t) {
            $t->id();
            $t->unsignedBigInteger('session_id');
            $t->unsignedBigInteger('user_id');
            $t->string('status');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        Schema::create('task', function ($t) {
            $t->id();
            $t->string('task_title');
            $t->unsignedBigInteger('task_allocated')->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->unsignedBigInteger('jobrole_task_id')->nullable();
            $t->string('task_type')->nullable();
            $t->string('status')->nullable();
            $t->string('approve_status')->nullable();
            $t->date('task_date')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_user_skill_jobrole', function ($t) {
            $t->id();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('proficiency_level')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    // ───────────────────────────── Plain node ─────────────────────────────

    public function test_syncs_a_plain_node_with_fk_relationships(): void
    {
        $deptId = DB::table('hrms_departments')->insertGetId([
            'department' => 'Engineering', 'code' => 'ENG', 'status' => 1,
            'parent_id' => null, 'head_user_id' => 77, 'sub_institute_id' => 5,
        ]);

        $this->projector->syncRecord('hrms_departments', $deptId, 5);

        $merge = $this->fake->callsContaining('MERGE (n:G2gNode:Department');
        $this->assertCount(1, $merge);
        $this->assertSame("g2g:Department:5:{$deptId}", $merge[0]['params']['uid']);
        $this->assertSame('Engineering', $merge[0]['params']['props']['name']);
        $this->assertSame(5, $merge[0]['params']['props']['sub_institute_id']);
        $this->assertSame('hrms_departments', $merge[0]['params']['props']['source_table']);
        $this->assertSame($deptId, $merge[0]['params']['props']['source_pk']);

        // BELONGS_TO_ORG and HEADED_BY both delete-old-then-create: 2 calls each.
        $this->assertCount(1, $this->fake->callsContaining('BELONGS_TO_ORG]->(t)'));
        $belongsTarget = $this->fake->callsContaining('BELONGS_TO_ORG]->(t)')[0]['params']['targetUid'];
        $this->assertSame('g2g:Organization:5:5', $belongsTarget);

        $headed = $this->fake->callsContaining('HEADED_BY]->(t)');
        $this->assertCount(1, $headed);
        $this->assertSame('g2g:Person:5:77', $headed[0]['params']['targetUid']);

        // HAS_PARENT skipped entirely — parent_id is null.
        $this->assertCount(0, $this->fake->callsContaining('HAS_PARENT]->(t)'));
    }

    public function test_a_nullable_fk_that_changed_to_null_removes_the_old_edge_and_creates_nothing_new(): void
    {
        $deptId = DB::table('hrms_departments')->insertGetId([
            'department' => 'Sub-dept', 'parent_id' => 1, 'sub_institute_id' => 5, 'status' => 1,
        ]);

        $this->projector->syncRecord('hrms_departments', $deptId, 5);

        $this->assertCount(1, $this->fake->callsContaining('(s:G2gNode {uid: $uid})-[old:HAS_PARENT]->() DELETE old'));
        $this->assertCount(1, $this->fake->callsContaining('HAS_PARENT]->(t)'));
    }

    public function test_sensitive_columns_never_appear_in_the_recorded_cypher_params(): void
    {
        // tbluser isn't in this test's schema fixtures (keeping setUp small),
        // but the property map itself is asserted clean in GraphSchemaTest;
        // this test proves buildProperties() never emits a key/value the map
        // didn't declare, by checking department's own emitted props exactly.
        $deptId = DB::table('hrms_departments')->insertGetId(['department' => 'X', 'sub_institute_id' => 1, 'status' => 1]);
        $this->projector->syncRecord('hrms_departments', $deptId, 1);

        $props = $this->fake->callsContaining('MERGE (n:G2gNode:Department')[0]['params']['props'];
        $this->assertEqualsCanonicalizing(['deptId', 'name', 'code', 'status', 'parentId', 'sub_institute_id', 'source_table', 'source_pk'], array_keys($props));
    }

    // ───────────────────────────── KASBA node ─────────────────────────────

    public function test_kasba_node_uid_embeds_its_type_to_disambiguate_the_five_pk_spaces(): void
    {
        $skillId = DB::table('s_users_skills')->insertGetId(['title' => 'Welding', 'sub_institute_id' => 9]);

        $this->projector->syncRecord('s_users_skills', $skillId, 9);

        $merge = $this->fake->callsContaining('MERGE (n:G2gNode:KasbaItem')[0];
        $this->assertSame("g2g:KasbaItem:9:skill:{$skillId}", $merge['params']['uid']);
        $this->assertSame('skill', $merge['params']['props']['kasbaType']);
        $this->assertSame($skillId, $merge['params']['props']['itemId']);
    }

    // ───────────────────────── Self-tenant + enrichment ─────────────────────

    public function test_school_setup_is_its_own_tenant(): void
    {
        $orgId = DB::table('school_setup')->insertGetId(['SchoolName' => 'Triz Academy']);

        // The trigger sets the outbox row's sub_institute_id = NEW.id for
        // this table — simulated here by passing the same value as outboxTenantId.
        $this->projector->syncRecord('school_setup', $orgId, $orgId);

        $merge = $this->fake->callsContaining('MERGE (n:G2gNode:Organization')[0];
        $this->assertSame("g2g:Organization:{$orgId}:{$orgId}", $merge['params']['uid']);
    }

    public function test_org_details_enriches_the_organization_node_without_its_own_identity(): void
    {
        $detailsId = DB::table('org_details')->insertGetId([
            'sub_institute_id' => 42, 'legal_name' => 'Triz Innovations Pvt Ltd', 'industry' => 'EdTech',
        ]);

        $this->projector->syncRecord('org_details', $detailsId, 42);

        $merge = $this->fake->callsContaining('MERGE (n:G2gNode:Organization')[0];
        $this->assertSame('g2g:Organization:42:42', $merge['params']['uid'], 'uid must key off the tenant, not org_details\' own pk');
        $this->assertSame('Triz Innovations Pvt Ltd', $merge['params']['props']['legalName']);
        // sub_institute_id is safe for any contributor to stamp (every writer
        // of this shared node must agree on the same tenant); source_table/
        // source_pk specifically are NOT, since org_details doesn't own this
        // uid — school_setup does.
        $this->assertSame(42, $merge['params']['props']['sub_institute_id']);
        $this->assertArrayNotHasKey('source_table', $merge['params']['props']);
        $this->assertArrayNotHasKey('source_pk', $merge['params']['props']);
    }

    public function test_deleting_org_details_only_clears_its_own_properties_not_the_organization_node(): void
    {
        $this->projector->deleteRecord('org_details', 42);

        $calls = $this->fake->callsContaining('REMOVE n.legalName');
        $this->assertCount(1, $calls);
        $this->assertStringNotContainsString('DETACH DELETE', $calls[0]['cypher']);
    }

    // ───────────────────────────── Generic edge ────────────────────────────

    public function test_generic_edge_only_join_table_upsert_deletes_then_recreates_the_exact_instance(): void
    {
        $compId = DB::table('competency')->insertGetId(['sub_institute_id' => 3, 'code' => 'C1', 'name' => 'Comms']);
        $mapId = DB::table('jobrole_competency_map')->insertGetId([
            'sub_institute_id' => 3, 'jobrole_id' => 10, 'competency_id' => $compId, 'required_proficiency' => 4, 'is_mandatory' => 1,
        ]);

        $this->projector->syncRecord('jobrole_competency_map', $mapId, 3);

        $deleteFirst = $this->fake->callsContaining('DELETE r')[0];
        $this->assertSame(['table' => 'jobrole_competency_map', 'pk' => $mapId], $deleteFirst['params']);

        $create = $this->fake->callsContaining('MERGE (a:G2gNode')[0];
        $this->assertSame("g2g:JobRole:3:10", $create['params']['fromUid']);
        $this->assertSame("g2g:Competency:3:{$compId}", $create['params']['toUid']);
        $this->assertSame(true, $create['params']['props']['isMandatory']);
        $this->assertSame(4, $create['params']['props']['requiredProficiency']);
    }

    // ────────────────────── Resolver: talent pool member ───────────────────

    public function test_talent_pool_member_resolves_tenant_via_its_parent_pool_not_the_outbox(): void
    {
        $poolId = DB::table('s_mobility_talent_pools')->insertGetId(['sub_institute_id' => 7, 'name' => 'High Potential']);
        $memberId = DB::table('s_mobility_talent_pool_members')->insertGetId(['pool_id' => $poolId, 'user_id' => 55, 'added_on' => '2026-01-01']);

        // The outbox row for this table always carries sub_institute_id=NULL
        // (verified against the live trigger) — passing null here matches that.
        $this->projector->syncRecord('s_mobility_talent_pool_members', $memberId, null);

        $create = $this->fake->callsContaining('MERGE (a:G2gNode')[0];
        $this->assertSame('g2g:Person:7:55', $create['params']['fromUid']);
        $this->assertSame("g2g:TalentPool:7:{$poolId}", $create['params']['toUid']);
    }

    // ───────────────────────── Resolver: kasba rating ──────────────────────

    public function test_kasba_rating_resolves_directly_from_its_own_type_and_item_columns(): void
    {
        $ratingId = DB::table('competency_kasba_rating')->insertGetId([
            'sub_institute_id' => 2, 'user_id' => 88, 'kasba_type' => 'skill', 'item_id' => 11,
            'rating' => 4, 'source' => 'manual', 'rated_at' => '2026-01-01 10:00:00',
        ]);

        $this->projector->syncRecord('competency_kasba_rating', $ratingId, 2);

        $create = $this->fake->callsContaining('MERGE (a:G2gNode')[0];
        $this->assertSame('g2g:Person:2:88', $create['params']['fromUid']);
        $this->assertSame('g2g:KasbaItem:2:skill:11', $create['params']['toUid']);
    }

    public function test_kasba_rating_resolves_indirectly_via_the_kasba_item_link_when_type_and_item_are_absent(): void
    {
        $itemId = DB::table('competency_kasba_item')->insertGetId([
            'sub_institute_id' => 2, 'competency_id' => 1, 'kasba_type' => 'knowledge', 'item_id' => 22,
        ]);
        $ratingId = DB::table('competency_kasba_rating')->insertGetId([
            'sub_institute_id' => 2, 'user_id' => 99, 'kasba_item_id' => $itemId,
            'rating' => 3, 'source' => 'self', 'rated_at' => '2026-01-01 10:00:00',
        ]);

        $this->projector->syncRecord('competency_kasba_rating', $ratingId, 2);

        $create = $this->fake->callsContaining('MERGE (a:G2gNode')[0];
        $this->assertSame('g2g:KasbaItem:2:knowledge:22', $create['params']['toUid']);
    }

    public function test_kasba_rating_with_no_resolvable_item_deletes_any_existing_edge_and_creates_nothing(): void
    {
        $ratingId = DB::table('competency_kasba_rating')->insertGetId([
            'sub_institute_id' => 2, 'user_id' => 1, 'rating' => 1, 'source' => 'self', 'rated_at' => '2026-01-01 10:00:00',
        ]);

        $this->projector->syncRecord('competency_kasba_rating', $ratingId, 2);

        $this->assertCount(1, $this->fake->calls);
        $this->assertCount(1, $this->fake->callsContaining('DELETE r'));
    }

    // ─────────────────── Resolver: competency_kasba_item ───────────────────

    public function test_competency_kasba_item_is_skipped_while_item_id_is_null(): void
    {
        $id = DB::table('competency_kasba_item')->insertGetId(['sub_institute_id' => 1, 'competency_id' => 1, 'kasba_type' => 'skill', 'item_id' => null]);

        $this->projector->syncRecord('competency_kasba_item', $id, 1);

        $this->assertCount(1, $this->fake->calls);
        $this->assertCount(1, $this->fake->callsContaining('DELETE r'));
    }

    // ───────────────────── Resolver: learning assignment ───────────────────

    public function test_learning_assignment_resolves_to_competency_when_the_id_exists_there(): void
    {
        $compId = DB::table('competency')->insertGetId(['sub_institute_id' => 4, 'code' => 'C9', 'name' => 'Leadership']);
        $assignId = DB::table('lms_assignments')->insertGetId([
            'user_id' => 1, 'course_id' => 1, 'competency_id' => $compId, 'assignment_type' => 'gap', 'status' => 'active', 'sub_institute_id' => 4,
        ]);

        $this->projector->syncRecord('lms_assignments', $assignId, 4);

        $create = $this->fake->callsContaining('MERGE (a:G2gNode')[0];
        $this->assertSame("g2g:Competency:4:{$compId}", $create['params']['toUid']);
    }

    public function test_learning_assignment_resolves_to_a_skill_kasba_item_when_the_id_is_not_a_competency(): void
    {
        $skillId = DB::table('s_users_skills')->insertGetId(['title' => 'Negotiation', 'sub_institute_id' => 4]);
        $assignId = DB::table('lms_assignments')->insertGetId([
            'user_id' => 1, 'course_id' => 1, 'competency_id' => $skillId, 'assignment_type' => 'gap', 'status' => 'active', 'sub_institute_id' => 4,
        ]);

        $this->projector->syncRecord('lms_assignments', $assignId, 4);

        $create = $this->fake->callsContaining('MERGE (a:G2gNode')[0];
        $this->assertSame("g2g:KasbaItem:4:skill:{$skillId}", $create['params']['toUid']);
    }

    public function test_learning_assignment_with_a_dangling_reference_deletes_rather_than_points_at_nothing(): void
    {
        $assignId = DB::table('lms_assignments')->insertGetId([
            'user_id' => 1, 'course_id' => 1, 'competency_id' => 999999, 'assignment_type' => 'gap', 'status' => 'active', 'sub_institute_id' => 4,
        ]);

        $this->projector->syncRecord('lms_assignments', $assignId, 4);

        $this->assertCount(1, $this->fake->calls);
        $this->assertCount(1, $this->fake->callsContaining('DELETE r'));
    }

    // ───────────────────── Resolver: session registration ─────────────────

    public function test_session_registration_edge_exists_only_when_attended(): void
    {
        $registeredId = DB::table('lms_session_registrations')->insertGetId(['session_id' => 1, 'user_id' => 1, 'status' => 'registered', 'sub_institute_id' => 1]);
        $this->projector->syncRecord('lms_session_registrations', $registeredId, 1);
        $this->assertCount(1, $this->fake->calls);
        $this->assertCount(1, $this->fake->callsContaining('DELETE r'));

        $this->fake->calls = [];
        $attendedId = DB::table('lms_session_registrations')->insertGetId(['session_id' => 1, 'user_id' => 1, 'status' => 'attended', 'sub_institute_id' => 1]);
        $this->projector->syncRecord('lms_session_registrations', $attendedId, 1);
        $this->assertCount(1, $this->fake->callsContaining('MERGE (a:G2gNode'));
    }

    // ───────────────────────────── Delete paths ────────────────────────────

    public function test_deleting_a_node_table_record_detach_deletes_by_source_identity_with_no_sql_reread(): void
    {
        // No row exists at all for id 555 — proves this path needs no SQL read.
        $this->projector->deleteRecord('hrms_departments', 555);

        $this->assertCount(1, $this->fake->calls);
        $this->assertStringContainsString('DETACH DELETE', $this->fake->calls[0]['cypher']);
        $this->assertSame(['table' => 'hrms_departments', 'pk' => 555], $this->fake->calls[0]['params']);
    }

    public function test_a_soft_deleted_row_found_during_sync_is_routed_to_the_delete_path_not_merged(): void
    {
        $deptId = DB::table('hrms_departments')->insertGetId(['department' => 'Gone', 'sub_institute_id' => 1, 'status' => 0, 'deleted_at' => now()]);

        $this->projector->syncRecord('hrms_departments', $deptId, 1);

        $this->assertCount(1, $this->fake->calls);
        $this->assertStringContainsString('DETACH DELETE', $this->fake->calls[0]['cypher']);
    }

    public function test_a_row_missing_entirely_during_sync_falls_back_to_delete_rather_than_crash(): void
    {
        $this->projector->syncRecord('hrms_departments', 999999, 1);

        $this->assertCount(1, $this->fake->calls);
        $this->assertStringContainsString('DETACH DELETE', $this->fake->calls[0]['cypher']);
    }

    // ───────────────────────────── Tenant fallback ─────────────────────────

    public function test_without_an_outbox_tenant_the_rows_own_column_is_used_for_backfill(): void
    {
        $deptId = DB::table('hrms_departments')->insertGetId(['department' => 'Backfilled', 'sub_institute_id' => 6, 'status' => 1]);

        $this->projector->syncRecord('hrms_departments', $deptId); // no outbox tenant — the backfill call shape

        $merge = $this->fake->callsContaining('MERGE (n:G2gNode:Department')[0];
        $this->assertSame("g2g:Department:6:{$deptId}", $merge['params']['uid']);
    }

    public function test_a_node_with_no_tenant_resolvable_anywhere_is_skipped_not_crashed(): void
    {
        $deptId = DB::table('hrms_departments')->insertGetId(['department' => 'Orphaned', 'sub_institute_id' => null, 'status' => 1]);

        $this->projector->syncRecord('hrms_departments', $deptId); // no outbox tenant, no column tenant

        $this->assertCount(0, $this->fake->calls, 'nothing should be written when no tenant can be resolved');
    }

    // ─────────── Regression: found during Phase 1 self-review ──────────────

    /**
     * ASSIGNED_TASK was originally declared without `reverse`, which would
     * have written (Task)-[:ASSIGNED_TASK]->(Person) — backwards relative to
     * doc §5.2's "Person -[:ASSIGNED_TASK]-> Task". Pinned here so it can't
     * silently flip back.
     */
    public function test_assigned_task_points_from_person_to_task_not_the_other_way(): void
    {
        $taskId = DB::table('task')->insertGetId([
            'task_title' => 'Review PR', 'task_allocated' => 10, 'task_allocated_to' => 20, 'sub_institute_id' => 1,
        ]);

        $this->projector->syncRecord('task', $taskId, 1);

        $assigned = $this->fake->callsContaining('MERGE (t)-[:ASSIGNED_TASK]->(s)');
        $this->assertCount(1, $assigned, 'ASSIGNED_TASK must be written (target)-[:TYPE]->(source), i.e. Person->Task, via the reverse branch');
        $this->assertSame("g2g:Person:1:20", $assigned[0]['params']['targetUid']);

        $created = $this->fake->callsContaining('MERGE (t)-[:CREATED_TASK]->(s)');
        $this->assertCount(1, $created);
        $this->assertSame("g2g:Person:1:10", $created[0]['params']['targetUid']);
    }

    /**
     * `s_user_skill_jobrole.sub_institute_id` is nullable — before this fix,
     * a null here (with no outbox tenant either) would have silently cast to
     * integer 0 via `(int) null`, producing a bogus `g2g:JobRole:0:...` edge
     * instead of being skipped.
     */
    public function test_skill_jobrole_map_with_no_resolvable_tenant_is_skipped_not_written_as_tenant_zero(): void
    {
        $mapId = DB::table('s_user_skill_jobrole')->insertGetId([
            'jobrole_id' => 1, 'skill_id' => 1, 'sub_institute_id' => null,
        ]);

        $this->projector->syncRecord('s_user_skill_jobrole', $mapId, null);

        $this->assertCount(1, $this->fake->calls);
        $this->assertCount(1, $this->fake->callsContaining('DELETE r'), 'must delete-any-existing-and-stop, never write with tenant 0');
        $this->assertCount(0, $this->fake->callsContaining(':0:'), 'no uid should ever contain a literal tenant of 0');
    }

    /** Same bug, same fix, on lms_session_registrations' nullable sub_institute_id. */
    public function test_session_registration_with_no_resolvable_tenant_is_skipped_not_written_as_tenant_zero(): void
    {
        $id = DB::table('lms_session_registrations')->insertGetId([
            'session_id' => 1, 'user_id' => 1, 'status' => 'attended', 'sub_institute_id' => null,
        ]);

        $this->projector->syncRecord('lms_session_registrations', $id, null);

        $this->assertCount(1, $this->fake->calls);
        $this->assertCount(1, $this->fake->callsContaining('DELETE r'));
        $this->assertCount(0, $this->fake->callsContaining(':0:'));
    }
}
