<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\RoundSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\Support\BuildsTalentAssessmentWorld;
use Tests\TestCase;

/**
 * THE MIGRATION OF THE INTEGRITY HINTS: `2027_02_04_130000_add_assessment_integrity` (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b).
 *
 * Proved here on the in-memory database only (a builder never applies the file anywhere):
 *   - it adds the two counters (`focus_losses`, `pastes`) of the sittings, both at 0, and no row of data moves; a second run changes nothing;
 *   - it adds only what is missing (a host with one of them keeps its data), and a database without the table is left alone;
 *   - `down()` removes exactly what `up()` made, twice over, and the file can be run again;
 *   - `RoundSchema::integrity()` answers "no" before it, "yes" after it, and "no" for a host that has only one of the two;
 *   - the DDL for MariaDB 10.1.48 is ONE ALTER of two plain columns (no JSON, no generated column, no TIMESTAMP, no foreign key, no index, no AFTER that would fail on a host without the rounds), every
 *     name short. The statement is read from the file: it is for the lead's rehearsal on a `zz_probe_` copy (`PREPARE`) against a real MariaDB.
 *   - a host that has the migration but not the counters (this one, before the file runs) is served by the routes, the pack and the list: AssessmentSignalTest and AssessmentHrViewTest.
 */
class AssessmentIntegrityMigrationTest extends TestCase
{
    use BuildsTalentAssessmentWorld;

    private const FILE = 'database/migrations/2027_02_04_130000_add_assessment_integrity.php';

    private const COLUMNS = ['focus_losses', 'pastes'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAssessmentWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    private function migration(): object
    {
        return require base_path(self::FILE);
    }

    private function hasColumns(array $columns): bool
    {
        foreach ($columns as $column) {
            if (! Schema::hasColumn('talent_candidate_assessments', $column)) {
                return false;
            }
        }

        return true;
    }

    private function oldSitting(): int
    {
        return (int) DB::table('talent_candidate_assessments')->insertGetId([
            'sub_institute_id' => self::HS_T, 'application_id' => $this->hsApplication('Assessment'), 'candidate_id' => 57, 'status' => 'graded', 'score' => 15, 'max_score' => 20, 'percent' => 75,
            'qualified' => 1, 'token_hash' => hash('sha256', 'old'), 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
    }

    // ── what it adds ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_adds_the_two_counters_at_zero_a_second_run_changes_nothing_and_no_row_of_data_moves(): void
    {
        $sitting = $this->oldSitting();
        $before = (array) DB::table('talent_candidate_assessments')->where('id', $sitting)->first();

        $this->assertFalse(RoundSchema::integrity());
        $this->assertFalse($this->hasColumns(['focus_losses']));

        $this->migration()->up();

        $this->assertTrue($this->hasColumns(self::COLUMNS));
        $this->assertTrue(RoundSchema::integrity());

        $after = (array) DB::table('talent_candidate_assessments')->where('id', $sitting)->first();
        foreach ($before as $column => $value) {
            $this->assertEquals($value, $after[$column], $column . ' is as it was');
        }
        $this->assertEquals(0, $after['focus_losses'], 'every sitting that exists reads "nothing recorded"');
        $this->assertEquals(0, $after['pastes']);

        $columns = Schema::getColumnListing('talent_candidate_assessments');
        $this->migration()->up();   // a second run
        $this->assertSame($columns, Schema::getColumnListing('talent_candidate_assessments'));
        $this->assertSame(1, DB::table('talent_candidate_assessments')->count());

        // a sitting made afterwards starts at zero too
        DB::table('talent_candidate_assessments')->insert(['sub_institute_id' => self::HS_T, 'application_id' => 1, 'status' => 'invited', 'token_hash' => hash('sha256', 'new')]);
        $this->assertEquals([0, 0], [DB::table('talent_candidate_assessments')->where('token_hash', hash('sha256', 'new'))->value('focus_losses'), DB::table('talent_candidate_assessments')->where('token_hash', hash('sha256', 'new'))->value('pastes')]);
    }

    public function test_it_adds_only_what_is_missing_and_a_column_that_was_there_keeps_its_data(): void
    {
        Schema::table('talent_candidate_assessments', fn ($t) => $t->unsignedSmallInteger('focus_losses')->default(0));
        $sitting = $this->oldSitting();
        DB::table('talent_candidate_assessments')->where('id', $sitting)->update(['focus_losses' => 7]);

        $this->assertFalse(RoundSchema::integrity(), 'one of the two is not enough');

        $this->migration()->up();

        $this->assertTrue($this->hasColumns(self::COLUMNS));
        $this->assertTrue(RoundSchema::integrity());
        $this->assertEquals(7, DB::table('talent_candidate_assessments')->where('id', $sitting)->value('focus_losses'), 'the column that was there keeps its data');
        $this->assertEquals(0, DB::table('talent_candidate_assessments')->where('id', $sitting)->value('pastes'));
    }

    public function test_a_database_without_the_table_is_left_alone(): void
    {
        Schema::drop('talent_candidate_assessments');

        $this->migration()->up();
        $this->migration()->down();

        $this->assertFalse(Schema::hasTable('talent_candidate_assessments'));
        $this->assertFalse(RoundSchema::integrity());
    }

    public function test_it_does_not_need_the_rounds_columns_and_does_not_add_them(): void
    {
        $this->assertFalse(RoundSchema::sittings(), 'the premise: this host has not run the rounds migration');

        $this->migration()->up();

        $this->assertTrue(RoundSchema::integrity());
        $this->assertFalse(RoundSchema::sittings(), 'it adds its two columns and nothing else');
        $this->assertFalse(Schema::hasColumn('talent_candidate_assessments', 'deadline_at'), 'the deadline is the rounds migration\'s column, not this file\'s');
    }

    // ── down ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_down_removes_exactly_what_up_made_twice_over_and_the_file_can_be_run_again(): void
    {
        $columns = Schema::getColumnListing('talent_candidate_assessments');
        $sitting = $this->oldSitting();

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame($columns, Schema::getColumnListing('talent_candidate_assessments'), 'exactly what up() made is gone, nothing else');
        $this->assertSame(1, DB::table('talent_candidate_assessments')->where('id', $sitting)->count(), 'no row was touched');
        $this->assertFalse(RoundSchema::integrity());

        $this->migration()->down();   // down() twice is no error either
        $this->migration()->up();
        $this->assertTrue(RoundSchema::integrity());
    }

    // ── the DDL for MariaDB 10.1 ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{add: string, drop: string} */
    private function statements(array $columns = self::COLUMNS): array
    {
        $migration = $this->migration();
        $call = fn (string $method) => (new ReflectionMethod($migration, $method))->invoke($migration, $columns);

        return ['add' => $call('addStatement'), 'drop' => $call('dropStatement')];
    }

    public function test_the_ddl_for_mariadb_is_one_alter_of_two_plain_columns(): void
    {
        $sql = $this->statements();

        $this->assertSame('ALTER TABLE `talent_candidate_assessments` ADD COLUMN `focus_losses` SMALLINT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN `pastes` SMALLINT UNSIGNED NOT NULL DEFAULT 0', $sql['add']);
        $this->assertSame('ALTER TABLE `talent_candidate_assessments` DROP COLUMN `focus_losses`, DROP COLUMN `pastes`', $sql['drop']);

        foreach ($sql as $name => $statement) {
            $this->assertSame(1, substr_count($statement, 'ALTER TABLE'), $name . ' is ONE statement, so a host is never left with one of the two');
            $this->assertSame(0, preg_match('/\b(JSON|GENERATED|TIMESTAMP|FOREIGN KEY|REFERENCES|WITH RECURSIVE|OVER\s*\(|CREATE TABLE|INSERT|UPDATE|DELETE|INDEX|KEY|AFTER|FIRST)\b/i', $statement), $name . ' holds nothing MariaDB 10.1 refuses, no key, no position that could fail, and nothing that moves data');
            $this->assertSame(substr_count($statement, '('), substr_count($statement, ')'), $name . ' has balanced brackets');
            $this->assertSame(0, substr_count($statement, '`') % 2, $name . ' quotes every name');
            $this->assertStringNotContainsString(';', $statement);

            preg_match_all('/`([^`]+)`/', $statement, $names);
            foreach ($names[1] as $identifier) {
                $this->assertLessThanOrEqual(64, strlen($identifier), $identifier . ' fits a MariaDB identifier');
            }
        }
    }

    public function test_the_ddl_adds_only_the_missing_column(): void
    {
        $this->assertSame('ALTER TABLE `talent_candidate_assessments` ADD COLUMN `pastes` SMALLINT UNSIGNED NOT NULL DEFAULT 0', $this->statements(['pastes'])['add']);
        $this->assertSame('ALTER TABLE `talent_candidate_assessments` DROP COLUMN `focus_losses`', $this->statements(['focus_losses'])['drop']);
    }

    public function test_the_file_has_the_reserved_name_sorts_after_the_wave_before_it_and_the_class_that_reads_it_agrees_on_the_columns(): void
    {
        $this->assertFileExists(base_path(self::FILE));
        $this->assertSame(self::COLUMNS, RoundSchema::INTEGRITY_COLUMNS);

        $names = array_map('basename', glob(base_path('database/migrations/2027_02_04_*.php')));
        sort($names);
        $this->assertContains('2027_02_04_130000_add_assessment_integrity.php', $names);
        $this->assertGreaterThan(array_search('2027_02_04_120000', array_map(fn (string $n) => substr($n, 0, 17), $names), true), array_search('2027_02_04_130000_add_assessment_integrity.php', $names, true), 'it runs after the files before it');
        $this->assertCount(1, glob(base_path('database/migrations/*_add_assessment_integrity.php')), 'one file of this name');
    }
}
