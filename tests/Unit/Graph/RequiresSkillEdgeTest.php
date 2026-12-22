<?php

namespace Tests\Unit\Graph;

use App\Services\Graph\G2gGraphProjector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeCypherRunner;
use Tests\TestCase;

/**
 * L1-C item 1 (C13): the REQUIRES_SKILL edge of the knowledge graph is built from the migrated role-skill reference.
 *
 * Before: the edge was read from `s_user_skill_jobrole.skill_id`, which is NULL on every one of the 87,804 old rows, so the graph held 0 such edges.
 * Now: the outbox / backfill still names the OLD row (its triggers are live and the 48-table list is pinned), and the projector reaches that row's migrated reference THROUGH THE MAP
 * (`legacy_skill_map`: organisation + entity role_skill + legacy table + legacy id) and builds the edge from the reference's own keys (`jobrole_id`, `skill_item_id`, `required_level`).
 * A row held back, a duplicate collapsed into another row, or a reference of another organisation never produces an edge.
 */
class RequiresSkillEdgeTest extends TestCase
{
    private FakeCypherRunner $fake;

    private G2gGraphProjector $projector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fake = new FakeCypherRunner();
        $this->projector = new G2gGraphProjector($this->fake);

        Schema::create('s_user_skill_jobrole', function ($t) {
            $t->id();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('proficiency_level')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    private function newTables(): void
    {
        Schema::create('legacy_skill_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity', 24);
            $t->string('legacy_table', 48);
            $t->unsignedBigInteger('legacy_id');
            $t->string('new_table', 48)->nullable();
            $t->unsignedBigInteger('new_id')->nullable();
            $t->string('skip_reason', 40)->nullable();
        });
        Schema::create('role_skill_reference', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('skill_item_id');
            $t->unsignedTinyInteger('required_level');
            $t->unsignedBigInteger('competency_id')->nullable();
            $t->unsignedBigInteger('legacy_row_id')->nullable();
        });
    }

    /** One old row, optionally with a migrated reference; returns [old row id, reference id]. */
    private function oldRow(int $tenant, int $role, ?int $referenceId, array $extra = []): int
    {
        return (int) DB::table('s_user_skill_jobrole')->insertGetId($extra + ['jobrole_id' => $role, 'skill_id' => null, 'proficiency_level' => '3', 'sub_institute_id' => $tenant]);
    }

    private function mapTo(int $tenant, int $oldId, ?int $referenceId, ?string $held = null): void
    {
        DB::table('legacy_skill_map')->insert([
            'sub_institute_id' => $tenant, 'entity' => 'role_skill', 'legacy_table' => 's_user_skill_jobrole', 'legacy_id' => $oldId,
            'new_table' => $referenceId === null ? null : 'role_skill_reference', 'new_id' => $referenceId, 'skip_reason' => $held,
        ]);
    }

    private function reference(int $tenant, int $role, int $skillItem, int $level, ?int $legacyRow): int
    {
        return (int) DB::table('role_skill_reference')->insertGetId([
            'sub_institute_id' => $tenant, 'jobrole_id' => $role, 'skill_item_id' => $skillItem, 'required_level' => $level, 'legacy_row_id' => $legacyRow,
        ]);
    }

    private function edgeWrites(): array
    {
        return $this->fake->callsContaining('MERGE (a:G2gNode');
    }

    public function test_a_migrated_old_row_projects_the_edge_from_its_reference_keys(): void
    {
        $this->newTables();
        $old = $this->oldRow(6, 301, null);
        $ref = $this->reference(6, 301, 777, 4, $old);
        $this->mapTo(6, $old, $ref);

        $this->projector->syncRecord('s_user_skill_jobrole', $old, 6);

        $writes = $this->edgeWrites();
        $this->assertCount(1, $writes, 'one REQUIRES_SKILL edge');
        $this->assertStringContainsString('[r:REQUIRES_SKILL', $writes[0]['cypher']);
        $this->assertSame('g2g:JobRole:6:301', $writes[0]['params']['fromUid']);
        $this->assertSame('g2g:KasbaItem:6:skill:777', $writes[0]['params']['toUid'], 'the target is the reference\'s skill item, not the old row\'s NULL skill_id');
        $this->assertSame('4', $writes[0]['params']['props']['requiredProficiency'], 'the level comes from the reference (1-5), as text like before');
        $this->assertSame(['table' => 's_user_skill_jobrole', 'pk' => $old], array_intersect_key($writes[0]['params'], ['table' => 1, 'pk' => 1]), 'the edge is stamped with the OLD row, so a delete of that row still removes it');
    }

    public function test_a_row_held_back_by_the_migration_writes_no_edge_and_clears_any_old_one(): void
    {
        $this->newTables();
        $old = $this->oldRow(6, 301, null);
        $this->mapTo(6, $old, null, 'skill_not_in_library');

        $this->projector->syncRecord('s_user_skill_jobrole', $old, 6);

        $this->assertCount(0, $this->edgeWrites());
        $this->assertCount(1, $this->fake->callsContaining('DELETE r'));
    }

    public function test_a_row_that_was_collapsed_into_another_old_row_writes_no_second_edge(): void
    {
        $this->newTables();
        $winner = $this->oldRow(6, 301, null);
        $loser = $this->oldRow(6, 301, null, ['proficiency_level' => '2']);
        $ref = $this->reference(6, 301, 777, 5, $winner);
        $this->mapTo(6, $winner, $ref);
        $this->mapTo(6, $loser, $ref);

        $this->projector->syncRecord('s_user_skill_jobrole', $loser, 6);
        $this->assertCount(0, $this->edgeWrites(), 'the loser must not draw a parallel edge');

        $this->fake->calls = [];
        $this->projector->syncRecord('s_user_skill_jobrole', $winner, 6);
        $this->assertCount(1, $this->edgeWrites());
    }

    public function test_a_reference_of_another_organisation_is_never_used(): void
    {
        $this->newTables();
        $old = $this->oldRow(6, 301, null);
        $foreign = $this->reference(7, 999, 888, 3, $old);
        $this->mapTo(6, $old, $foreign);

        $this->projector->syncRecord('s_user_skill_jobrole', $old, 6);

        $this->assertCount(0, $this->edgeWrites(), 'organisation 6\'s old row must not reach organisation 7\'s reference');
        $this->assertCount(0, $this->fake->callsContaining(':7:'));
    }

    public function test_the_same_row_synced_again_after_the_level_changed_writes_the_new_level_once(): void
    {
        $this->newTables();
        $old = $this->oldRow(6, 301, null);
        $ref = $this->reference(6, 301, 777, 3, $old);
        $this->mapTo(6, $old, $ref);

        $this->projector->syncRecord('s_user_skill_jobrole', $old, 6);
        DB::table('role_skill_reference')->where('id', $ref)->update(['required_level' => 5]);
        $this->fake->calls = [];
        $this->projector->syncRecord('s_user_skill_jobrole', $old, 6);

        $writes = $this->edgeWrites();
        $this->assertCount(1, $writes);
        $this->assertSame('5', $writes[0]['params']['props']['requiredProficiency']);
        $this->assertCount(1, $this->fake->callsContaining('DELETE r'), 'the old instance is removed first, never a parallel one');
    }

    public function test_before_the_migration_tables_exist_the_old_path_still_works_and_a_null_skill_id_writes_nothing(): void
    {
        // no legacy_skill_map, no role_skill_reference: an older database
        $withKey = $this->oldRow(6, 301, null, ['skill_id' => 12]);
        $this->projector->syncRecord('s_user_skill_jobrole', $withKey, 6);
        $writes = $this->edgeWrites();
        $this->assertCount(1, $writes);
        $this->assertSame('g2g:KasbaItem:6:skill:12', $writes[0]['params']['toUid']);

        $this->fake->calls = [];
        $withoutKey = $this->oldRow(6, 302, null);
        $this->projector->syncRecord('s_user_skill_jobrole', $withoutKey, 6);
        $this->assertCount(0, $this->edgeWrites());
        $this->assertCount(1, $this->fake->callsContaining('DELETE r'));
    }

    public function test_a_reference_with_no_old_row_key_is_still_found_by_the_old_row_that_maps_to_it(): void
    {
        // a reference whose legacy_row_id is NULL (made some other way) is projected by the one old row that maps to it
        $this->newTables();
        $old = $this->oldRow(6, 301, null);
        $ref = $this->reference(6, 301, 777, 2, null);
        $this->mapTo(6, $old, $ref);

        $this->projector->syncRecord('s_user_skill_jobrole', $old, 6);

        $this->assertCount(1, $this->edgeWrites());
    }
}
