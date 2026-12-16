<?php

namespace Tests\Feature\ProcessBuilder;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsProcessWorld;
use Tests\TestCase;

/**
 * The four Process Builder migrations (Docs/platform-services/process-builder/CONTRACT.md section 2), on the in-memory database: they add only what the contract
 * names, can be run twice without a second change, keep every existing row (the defaults backfill 'department' / 'everyone'), and `down()` removes exactly what
 * `up()` made. The starting tables are hand-built from the structure measured on dev and live (BuildsProcessWorld); the three migrations under test are the real files.
 *
 * Not covered here, on purpose: the MariaDB branch (raw DDL). That is proved on the real dev database and then on a `zz_probe_` copy on live (DB-RULES).
 */
class ProcessBuilderMigrationsTest extends TestCase
{
    use BuildsProcessWorld;

    private const SCOPE = '2027_01_16_100000_add_scope_columns_to_department_processes';

    private const RUNS = '2027_01_16_100100_add_scope_columns_to_department_process_runs';

    private const GROUPS = '2027_01_16_100200_create_process_groups_table';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->dropAll();
        $this->createLegacyProcessTables();   // by hand, from the structure measured on dev and live: the old migration needs information_schema
    }

    protected function tearDown(): void
    {
        $this->dropAll();
        parent::tearDown();
    }

    public function test_the_scope_columns_are_added_with_defaults_that_keep_every_existing_row_a_department_process(): void
    {
        DB::table('department_processes')->insert([
            'department_id' => 117, 'sub_institute_id' => 6, 'name' => 'Existing', 'status' => 'active', 'current_version' => 1, 'trigger_type' => 'manual',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->migration(self::SCOPE)->up();

        foreach (['scope_type', 'module_key', 'submodule_key', 'module_label', 'submodule_label', 'start_policy', 'is_template', 'legacy_ref'] as $column) {
            $this->assertTrue(Schema::hasColumn('department_processes', $column), "department_processes.{$column} exists");
        }

        $row = DB::table('department_processes')->first();
        $this->assertSame('department', $row->scope_type);
        $this->assertSame('everyone', $row->start_policy, 'an existing process keeps the behaviour it has today: anybody may start it');
        $this->assertSame(0, (int) $row->is_template);
        $this->assertNull($row->module_key);
        $this->assertSame(117, (int) $row->department_id, 'nothing existing is touched');
    }

    public function test_two_processes_of_one_organisation_cannot_carry_the_same_legacy_ref_but_unmigrated_rows_can_all_be_null(): void
    {
        $this->migration(self::SCOPE)->up();

        $row = fn (array $over = []) => $over + [
            'department_id' => 0, 'sub_institute_id' => 6, 'name' => 'P', 'status' => 'draft', 'current_version' => 0, 'trigger_type' => 'manual',
            'created_at' => now(), 'updated_at' => now(),
        ];

        DB::table('department_processes')->insert($row());
        DB::table('department_processes')->insert($row());           // two NULL legacy refs are fine
        DB::table('department_processes')->insert($row(['legacy_ref' => 'g2g_process:1']));
        DB::table('department_processes')->insert($row(['legacy_ref' => 'g2g_process:1', 'sub_institute_id' => 7]));   // another organisation may

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('department_processes')->insert($row(['legacy_ref' => 'g2g_process:1']));
    }

    public function test_the_run_columns_the_start_key_and_the_task_index_are_added(): void
    {
        $this->migration(self::RUNS)->up();

        foreach (['scope_type', 'module_key', 'submodule_key', 'subject_label', 'syear', 'start_key', 'legacy_ref'] as $column) {
            $this->assertTrue(Schema::hasColumn('department_process_runs', $column), "department_process_runs.{$column} exists");
        }
        $this->assertContains('dprs_task_idx', $this->indexNames('department_process_run_steps'));
        $this->assertContains('dpr_start_key_unique', $this->indexNames('department_process_runs'));

        $run = fn (string $key) => [
            'process_id' => 1, 'process_version' => 1, 'department_id' => 0, 'sub_institute_id' => 6, 'status' => 'running', 'start_key' => $key,
            'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('department_process_runs')->insert($run('click-1'));
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('department_process_runs')->insert($run('click-1'));   // the double click: the key makes it impossible to start a second run
    }

    public function test_the_groups_table_keeps_a_key_reserved_for_ever_per_organisation(): void
    {
        $this->migration(self::GROUPS)->up();

        $group = fn (int $tenant, string $key) => ['sub_institute_id' => $tenant, 'group_key' => $key, 'label' => 'Vendor audits', 'created_at' => now(), 'updated_at' => now()];
        DB::table('process_groups')->insert($group(6, 'u_vendor_audits'));
        DB::table('process_groups')->insert($group(7, 'u_vendor_audits'));      // another organisation may use the same key

        DB::table('process_groups')->where('sub_institute_id', 6)->update(['deleted_at' => now()]);   // soft delete keeps the key taken
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('process_groups')->insert($group(6, 'u_vendor_audits'));
    }

    public function test_running_the_migrations_twice_changes_nothing_and_down_removes_exactly_what_up_made(): void
    {
        $columnsBefore = $this->columns('department_processes');
        $runColumnsBefore = $this->columns('department_process_runs');
        $stepIndexesBefore = $this->indexNames('department_process_run_steps');

        foreach ([self::SCOPE, self::RUNS, self::GROUPS] as $file) {
            $this->migration($file)->up();
        }
        $columnsAfter = $this->columns('department_processes');
        $runColumnsAfter = $this->columns('department_process_runs');
        $indexesAfter = $this->indexNames('department_processes');

        foreach ([self::SCOPE, self::RUNS, self::GROUPS] as $file) {
            $this->migration($file)->up();      // a second run: no error, no change
        }
        $this->assertSame($columnsAfter, $this->columns('department_processes'));
        $this->assertSame($runColumnsAfter, $this->columns('department_process_runs'));
        $this->assertSame($indexesAfter, $this->indexNames('department_processes'));

        foreach ([self::GROUPS, self::RUNS, self::SCOPE] as $file) {
            $this->migration($file)->down();
        }
        $this->assertSame($columnsBefore, $this->columns('department_processes'), 'down() leaves the table as it was');
        $this->assertSame($runColumnsBefore, $this->columns('department_process_runs'));
        $this->assertSame($stepIndexesBefore, $this->indexNames('department_process_run_steps'));
        $this->assertFalse(Schema::hasTable('process_groups'));
    }

    private function migration(string $file): object
    {
        return require base_path("database/migrations/{$file}.php");
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        $names = Schema::getColumnListing($table);
        sort($names);

        return $names;
    }

    /** @return list<string> */
    private function indexNames(string $table): array
    {
        $names = array_map(fn ($row) => $row->name, DB::select("PRAGMA index_list('{$table}')"));
        sort($names);

        return $names;
    }

    private function dropAll(): void
    {
        foreach (['process_groups', 'department_process_task_drafts', 'department_process_run_events', 'department_process_run_steps', 'department_process_runs',
            'department_process_versions', 'department_process_edges', 'department_process_steps', 'department_processes'] as $table) {
            Schema::dropIfExists($table);
        }
    }
}
