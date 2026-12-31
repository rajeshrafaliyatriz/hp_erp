<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The migration that takes the grade system's columns out (S1, 30 Dec 2026, `2027_02_10_090000_remove_the_grade_system_columns`): it drops exactly those columns, from exactly those tables,
 * leaves every neighbour column and every other table alone (the school ERP's `standard.grade_id` and the like are NOT part of it), skips a table a host does not have, changes nothing the second
 * time, and `down()` gives the columns back empty.
 */
class GradeColumnsRemovalMigrationTest extends TestCase
{
    private const FILE = '2027_02_10_090000_remove_the_grade_system_columns';

    /** @var array<string, list<string>> the columns the migration owns, by table */
    private const GONE = [
        'talent_job_postings'      => ['designation_id', 'grade_id'],
        's_mobility_jobs'          => ['grade'],
        's_mobility_promotions'    => ['current_grade', 'proposed_grade'],
        's_performance_appraisals' => ['current_grade', 'proposed_grade'],
        'talent_internal_jobs'     => ['grade'],
        'talent_succession_plans'  => ['grade'],
        'org_designation'          => ['level'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('talent_job_postings', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->string('designation_id', 30)->nullable();
            $t->string('grade_id', 30)->nullable();
        });
        Schema::create('s_mobility_jobs', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->string('location');
            $t->string('grade', 50);   // NOT NULL, no default, as on live
            $t->string('job_type')->nullable();
        });
        Schema::create('s_mobility_promotions', function (Blueprint $t) {
            $t->id();
            $t->string('current_designation')->nullable();
            $t->string('proposed_designation')->nullable();
            $t->string('current_grade', 50)->nullable();
            $t->string('proposed_grade', 50)->nullable();
        });
        Schema::create('s_performance_appraisals', function (Blueprint $t) {
            $t->id();
            $t->string('current_designation')->nullable();
            $t->string('current_grade', 60)->nullable();
            $t->string('proposed_grade', 60)->nullable();
            $t->string('remarks')->nullable();
        });
        Schema::create('talent_internal_jobs', function (Blueprint $t) {
            $t->id();
            $t->string('title')->nullable();
            $t->string('grade', 40)->nullable();
        });
        Schema::create('talent_succession_plans', function (Blueprint $t) {
            $t->id();
            $t->string('role')->nullable();
            $t->string('grade', 40)->nullable();
        });
        Schema::create('org_designation', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('branch');
            $t->string('level');
            $t->string('designation');
        });
        // the school ERP's own "grade": not part of the grade system, and the migration must not touch it
        Schema::create('standard', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('grade_id')->nullable();
            $t->unsignedBigInteger('next_grade_id')->nullable();
        });
    }

    private function migration(): object
    {
        return require base_path('database/migrations/' . self::FILE . '.php');
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        return Schema::getColumnListing($table);
    }

    public function test_it_drops_exactly_the_grade_columns_and_nothing_else(): void
    {
        $before = [];
        foreach ([...array_keys(self::GONE), 'standard'] as $table) {
            $before[$table] = $this->columnsOf($table);
        }

        $this->migration()->up();

        foreach (self::GONE as $table => $columns) {
            $now = $this->columnsOf($table);
            foreach ($columns as $column) {
                $this->assertNotContains($column, $now, "{$table}.{$column} is gone");
            }
            $this->assertSame(array_values(array_diff($before[$table], $columns)), $now, "{$table}: every other column is still there, in the same order");
        }

        $this->assertSame($before['standard'], $this->columnsOf('standard'), 'the school ERP\'s grade_id and next_grade_id are not part of it');
    }

    public function test_the_rows_keep_all_their_other_values_and_new_rows_can_be_written_without_the_columns(): void
    {
        DB::table('s_mobility_jobs')->insert(['title' => 'Senior Developer', 'location' => 'Surat', 'grade' => 'G5', 'job_type' => 'Permanent']);
        DB::table('org_designation')->insert(['user_id' => 7, 'branch' => 'Main', 'level' => 'NULL', 'designation' => 'Analyst']);
        DB::table('s_performance_appraisals')->insert(['current_designation' => 'Analyst', 'current_grade' => 'G3', 'proposed_grade' => 'G4', 'remarks' => 'kept']);

        $this->migration()->up();

        $job = DB::table('s_mobility_jobs')->first();
        $this->assertSame(['Senior Developer', 'Surat', 'Permanent'], [$job->title, $job->location, $job->job_type]);
        $this->assertSame(['Analyst', 'Main'], [DB::table('org_designation')->value('designation'), DB::table('org_designation')->value('branch')]);
        $this->assertSame(['Analyst', 'kept'], [DB::table('s_performance_appraisals')->value('current_designation'), DB::table('s_performance_appraisals')->value('remarks')]);

        // what the code writes now: no grade, and the NOT NULL grade column of the job is no longer there to refuse it
        DB::table('s_mobility_jobs')->insert(['title' => 'Lead', 'location' => '']);
        DB::table('org_designation')->insert(['user_id' => 8, 'branch' => 'Main', 'designation' => 'Lead']);
        $this->assertSame(2, DB::table('s_mobility_jobs')->count());
        $this->assertSame(2, DB::table('org_designation')->count());
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->migration()->up();
        $once = [];
        foreach (self::GONE as $table => $_) {
            $once[$table] = $this->columnsOf($table);
        }

        $this->migration()->up();

        foreach (self::GONE as $table => $_) {
            $this->assertSame($once[$table], $this->columnsOf($table), $table);
        }
    }

    public function test_a_host_that_lacks_some_of_the_tables_or_columns_is_fine(): void
    {
        Schema::drop('talent_internal_jobs');
        Schema::drop('talent_succession_plans');
        Schema::table('s_mobility_promotions', fn (Blueprint $t) => $t->dropColumn('current_grade'));

        $this->migration()->up();

        $this->assertNotContains('proposed_grade', $this->columnsOf('s_mobility_promotions'));
        $this->assertContains('proposed_designation', $this->columnsOf('s_mobility_promotions'));
    }

    public function test_down_gives_the_columns_back_empty_and_never_twice(): void
    {
        DB::table('s_mobility_jobs')->insert(['title' => 'Senior Developer', 'location' => 'Surat', 'grade' => 'G5']);
        $migration = $this->migration();
        $migration->up();

        $migration->down();

        foreach (self::GONE as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertContains($column, $this->columnsOf($table), "{$table}.{$column} is back");
            }
        }
        $this->assertSame('', DB::table('s_mobility_jobs')->value('grade'), 'the value is not restored (that is the backup\'s job), the shape is: an empty string in the NOT NULL column');

        $migration->down();   // already back: nothing is added twice
        $this->assertCount(count(array_unique($this->columnsOf('s_mobility_jobs'))), $this->columnsOf('s_mobility_jobs'));
    }

    public function test_a_dry_run_shows_a_statement_for_every_column_and_changes_nothing(): void
    {
        $before = [];
        foreach (array_keys(self::GONE) as $table) {
            $before[$table] = $this->columnsOf($table);
        }

        $statements = array_column(DB::pretend(fn () => $this->migration()->up()), 'query');

        $text = implode("\n", $statements);
        foreach (self::GONE as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertStringContainsString($column, $text, "the dry run names {$table}.{$column}");
            }
            $this->assertSame($before[$table], $this->columnsOf($table), "{$table} is untouched by a dry run");
        }

        // and the way back, after the real thing: a dry run of down() lists the columns it would add, and adds none
        $migration = $this->migration();
        $migration->up();
        $statements = array_column(DB::pretend(fn () => $migration->down()), 'query');
        $this->assertNotEmpty($statements);
        $this->assertNotContains('grade', $this->columnsOf('s_mobility_jobs'));
    }
}
