<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The removal of the three dead Talent workflow tables (the owner's word, 15 Dec 2026), on the real migration files.
 *
 * What is pinned: the drop takes all three away and can be run twice; undoing it brings back the SAME structure the original migration made (so the saved rows can be put
 * back into it); and the drop touches nothing else: a neighbouring table with rows is exactly as it was. The rows themselves are restored from the saved image by
 * `_evidence/db/talent_workflow_tables.php restore`, which was tested against the real dev database, not here.
 */
class DropDeadTalentWorkflowTablesMigrationTest extends TestCase
{
    private const TABLES = ['talent_workflows', 'talent_workflow_stages', 'talent_workflow_approvers'];

    private function migration(string $name): object
    {
        return require base_path("database/migrations/{$name}.php");
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migration('2026_07_30_111143_create_talent_workflows_tables')->up();
        DB::table('talent_workflows')->insert(['sub_institute_id' => 1, 'name' => 'Job Requisition Approval', 'module' => 'Recruitment', 'status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('talent_workflow_stages')->insert(['workflow_id' => 1, 'step' => 1, 'label' => 'Manager']);
        DB::table('talent_workflow_approvers')->insert(['workflow_id' => 1, 'role' => 'Manager']);
        Schema::create('sb_neighbour', function ($t) {
            $t->id();
            $t->string('keep');
        });
        DB::table('sb_neighbour')->insert(['keep' => 'untouched']);
    }

    public function test_the_drop_takes_all_three_tables_away_and_nothing_else(): void
    {
        $this->migration('2027_01_16_120000_drop_dead_talent_workflow_tables')->up();

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "$table must be gone");
        }
        $this->assertSame(['untouched'], DB::table('sb_neighbour')->pluck('keep')->all(), 'a table that is not one of the three is exactly as it was');
    }

    public function test_the_drop_can_be_run_again_on_a_host_where_it_already_ran(): void
    {
        $drop = $this->migration('2027_01_16_120000_drop_dead_talent_workflow_tables');
        $drop->up();

        $drop->up();   // must not throw

        $this->assertFalse(Schema::hasTable('talent_workflows'));
    }

    public function test_undoing_it_brings_back_the_structure_the_original_migration_made(): void
    {
        $columns = fn (string $table) => Schema::getColumnListing($table);
        $before = array_map($columns, self::TABLES);
        $drop = $this->migration('2027_01_16_120000_drop_dead_talent_workflow_tables');
        $drop->up();

        $drop->down();

        foreach (self::TABLES as $i => $table) {
            $this->assertTrue(Schema::hasTable($table), "$table is back");
            $this->assertSame($before[$i], Schema::getColumnListing($table), "$table has the same columns in the same order, so the saved rows fit");
            $this->assertSame(0, DB::table($table)->count(), 'the structure comes back empty: the rows come back from the saved image');
        }
    }

    public function test_the_seeder_that_filled_them_is_gone_so_nothing_can_refill_a_table_that_is_not_there(): void
    {
        $this->assertFileDoesNotExist(base_path('database/seeders/TalentWorkflowsSeeder.php'));
    }
}
