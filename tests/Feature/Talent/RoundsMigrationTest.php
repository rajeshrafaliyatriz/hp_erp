<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\RoundSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\Support\BuildsTalentAssessmentWorld;
use Tests\TestCase;

/**
 * THE MIGRATION OF ROUND-WISE TESTS: `2027_02_04_100000_add_rounds_to_talent_assessments` (Talent interviewer programme, wave 2, 26 Dec 2026, slice S3).
 *
 * Proved here on the in-memory database only (a builder never applies the file anywhere):
 *   - it adds the eight columns of each table, swaps the blueprint key for the one that holds the test number, adds the sitting key; a second run changes nothing and no row of data moves
 *     (every old template is test 1, every old sitting is attempt 1 with no test number);
 *   - it adds only what is missing, and a database without the tables is left alone;
 *   - `down()` removes exactly what `up()` made and brings the old key back, REFUSES while a role has a test above test 1, and the file can be run again;
 *   - the keys work: a role has two tests with different numbers and not two with one number; an application has attempts 1 and 2 of a test and not two attempt 1s; sittings with no test number
 *     never clash;
 *   - the DDL for MariaDB 10.1.48 is two ALTERs of plain types (no JSON column, no generated column, no TIMESTAMP, no foreign key, no CTE, no window function), every name short, the character set
 *     stated, every key far under 767 bytes. The statements are read from the file: they are for the lead's rehearsal on a `zz_probe_` copy (`PREPARE`) against a real MariaDB.
 */
class RoundsMigrationTest extends TestCase
{
    use BuildsTalentAssessmentWorld;

    private const FILE = 'database/migrations/2027_02_04_100000_add_rounds_to_talent_assessments.php';

    private const BLUEPRINT_COLUMNS = ['round_no', 'kind', 'pass_percent', 'weight', 'auto_advance', 'valid_days', 'paper_test_id', 'paper_strategy'];

    private const SITTING_COLUMNS = ['round_no', 'attempt_no', 'superseded_at', 'pass_percent', 'weight', 'time_limit_minutes', 'deadline_at', 'question_order'];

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

    /** @return list<string> */
    private function indexNames(string $table): array
    {
        return array_map(fn ($row) => (string) $row->name, DB::select("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = ? ORDER BY name", [$table]));
    }

    private function hasAll(string $table, array $columns): bool
    {
        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                return false;
            }
        }

        return true;
    }

    private function oldRows(): array
    {
        $template = $this->assessmentTemplate(self::R_ACCOUNTANT);
        $application = $this->hsApplication('Assessment');
        $sitting = (int) DB::table('talent_candidate_assessments')->insertGetId([
            'sub_institute_id' => self::HS_T, 'application_id' => $application, 'candidate_id' => 57, 'blueprint_id' => $template, 'status' => 'graded', 'score' => 15, 'max_score' => 20,
            'percent' => 75, 'qualified' => 1, 'token_hash' => hash('sha256', 'old'), 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);

        return [$template, $sitting, $application];
    }

    // ── what it adds ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_adds_the_columns_swaps_the_key_a_second_run_changes_nothing_and_no_row_of_data_moves(): void
    {
        [$template, $sitting] = $this->oldRows();
        $blueprintBefore = (array) DB::table('talent_assessment_blueprints')->where('id', $template)->first();
        $sittingBefore = (array) DB::table('talent_candidate_assessments')->where('id', $sitting)->first();

        $this->assertFalse(RoundSchema::available());
        $this->assertContains('tab_tenant_jobrole_unique', $this->indexNames('talent_assessment_blueprints'));

        $this->migration()->up();

        $this->assertTrue($this->hasAll('talent_assessment_blueprints', self::BLUEPRINT_COLUMNS));
        $this->assertTrue($this->hasAll('talent_candidate_assessments', self::SITTING_COLUMNS));
        $this->assertTrue(RoundSchema::available());

        $blueprintIndexes = $this->indexNames('talent_assessment_blueprints');
        $this->assertNotContains('tab_tenant_jobrole_unique', $blueprintIndexes, 'the old key is gone');
        $this->assertContains('tab_tenant_jobrole_round_unique', $blueprintIndexes);
        $this->assertContains('tca_round_attempt_uq', $this->indexNames('talent_candidate_assessments'));

        // every old template is test 1 with the defaults; every old sitting is attempt 1 and has NO test number (it keeps the old rules)
        $blueprint = (array) DB::table('talent_assessment_blueprints')->where('id', $template)->first();
        foreach ($blueprintBefore as $column => $value) {
            $this->assertEquals($value, $blueprint[$column], $column . ' is as it was');
        }
        $this->assertEquals(1, $blueprint['round_no']);
        $this->assertNull($blueprint['kind']);
        $this->assertNull($blueprint['pass_percent']);
        $this->assertEquals(1, $blueprint['weight']);
        $this->assertEquals(1, $blueprint['auto_advance']);
        $this->assertEquals(7, $blueprint['valid_days']);
        $this->assertNull($blueprint['paper_test_id']);

        $row = (array) DB::table('talent_candidate_assessments')->where('id', $sitting)->first();
        foreach ($sittingBefore as $column => $value) {
            $this->assertEquals($value, $row[$column], $column . ' is as it was');
        }
        $this->assertNull($row['round_no']);
        $this->assertEquals(1, $row['attempt_no']);
        $this->assertNull($row['superseded_at']);
        $this->assertNull($row['pass_percent']);
        $this->assertNull($row['question_order']);

        $this->migration()->up();   // a second run
        $this->assertSame(1, DB::table('talent_assessment_blueprints')->count());
        $this->assertSame($blueprintIndexes, $this->indexNames('talent_assessment_blueprints'));
        $this->assertCount(count(Schema::getColumnListing('talent_candidate_assessments')), array_unique(Schema::getColumnListing('talent_candidate_assessments')));
    }

    public function test_it_adds_only_what_is_missing(): void
    {
        Schema::table('talent_assessment_blueprints', fn ($t) => $t->unsignedSmallInteger('round_no')->default(1));
        Schema::table('talent_candidate_assessments', fn ($t) => $t->dateTime('superseded_at')->nullable());
        DB::table('talent_candidate_assessments')->insert(['sub_institute_id' => self::HS_T, 'application_id' => 1, 'status' => 'invited', 'token_hash' => hash('sha256', 'x'), 'superseded_at' => '2026-12-01 10:00:00']);

        $this->migration()->up();

        $this->assertTrue($this->hasAll('talent_assessment_blueprints', self::BLUEPRINT_COLUMNS));
        $this->assertTrue($this->hasAll('talent_candidate_assessments', self::SITTING_COLUMNS));
        $this->assertSame('2026-12-01 10:00:00', DB::table('talent_candidate_assessments')->value('superseded_at'), 'a column that was there keeps its data');
    }

    public function test_a_database_without_the_tables_is_left_alone(): void
    {
        Schema::drop('talent_assessment_blueprints');
        Schema::drop('talent_candidate_assessments');

        $this->migration()->up();
        $this->migration()->down();

        $this->assertFalse(Schema::hasTable('talent_assessment_blueprints'));
        $this->assertFalse(Schema::hasTable('talent_candidate_assessments'));
    }

    // ── down ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_down_removes_exactly_what_up_made_brings_the_old_key_back_and_the_file_can_be_run_again(): void
    {
        $blueprintColumns = Schema::getColumnListing('talent_assessment_blueprints');
        $sittingColumns = Schema::getColumnListing('talent_candidate_assessments');
        $blueprintIndexes = $this->indexNames('talent_assessment_blueprints');
        $sittingIndexes = $this->indexNames('talent_candidate_assessments');
        [$template] = $this->oldRows();

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame($blueprintColumns, Schema::getColumnListing('talent_assessment_blueprints'), 'exactly what up() made is gone, nothing else');
        $this->assertSame($sittingColumns, Schema::getColumnListing('talent_candidate_assessments'));
        $this->assertSame($blueprintIndexes, $this->indexNames('talent_assessment_blueprints'), 'the old key is back and the new one is gone');
        $this->assertSame($sittingIndexes, $this->indexNames('talent_candidate_assessments'));
        $this->assertSame(1, DB::table('talent_assessment_blueprints')->where('id', $template)->count());
        $this->assertFalse(RoundSchema::available());

        $this->migration()->down();   // down() twice is no error either
        $this->migration()->up();
        $this->assertTrue(RoundSchema::available());
    }

    public function test_down_refuses_while_a_role_has_a_test_above_test_one_and_changes_nothing(): void
    {
        $this->migration()->up();
        $this->assessmentTemplate(self::R_ACCOUNTANT, ['round_no' => 1]);
        $this->assessmentTemplate(self::R_ACCOUNTANT, ['round_no' => 2]);

        try {
            $this->migration()->down();
            $this->fail('the old key would have to hold two tests of one role');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('more than one test', $e->getMessage());
        }

        $this->assertTrue(RoundSchema::available(), 'nothing was changed');
        $this->assertSame(2, DB::table('talent_assessment_blueprints')->count());

        // a REMOVED test above test 1 counts too: the old key ignores deleted_at
        DB::table('talent_assessment_blueprints')->where('round_no', 2)->update(['deleted_at' => self::HS_NOW]);
        $this->expectException(\RuntimeException::class);
        $this->migration()->down();
    }

    // ── the keys ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_role_has_several_tests_but_not_two_with_one_number_and_an_application_has_attempts_but_not_two_of_one(): void
    {
        $this->migration()->up();

        $one = $this->assessmentTemplate(self::R_ACCOUNTANT, ['round_no' => 1]);
        $two = $this->assessmentTemplate(self::R_ACCOUNTANT, ['round_no' => 2]);
        $this->assertGreaterThan($one, $two, 'one role, two tests');
        $this->assessmentTemplate(self::R_CLERK, ['round_no' => 1]);   // another role may have test 1 too
        $this->assessmentTemplate(self::R_OTHER, ['round_no' => 1], self::HS_T2);   // so may another organisation

        try {
            $this->assessmentTemplate(self::R_ACCOUNTANT, ['round_no' => 2]);
            $this->fail('one role cannot have two Test 2');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $application = $this->hsApplication('Assessment');
        $row = fn (?int $round, int $attempt, string $hash) => ['sub_institute_id' => self::HS_T, 'application_id' => $application, 'status' => 'invited', 'token_hash' => hash('sha256', $hash), 'round_no' => $round, 'attempt_no' => $attempt];

        DB::table('talent_candidate_assessments')->insert($row(1, 1, 'a'));
        DB::table('talent_candidate_assessments')->insert($row(1, 2, 'b'));   // a retake
        DB::table('talent_candidate_assessments')->insert($row(2, 1, 'c'));   // another test
        DB::table('talent_candidate_assessments')->insert($row(null, 1, 'd'));   // sittings made before test numbers never clash
        DB::table('talent_candidate_assessments')->insert($row(null, 1, 'e'));

        try {
            DB::table('talent_candidate_assessments')->insert($row(1, 2, 'f'));
            $this->fail('a retake can never overwrite an attempt');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(5, DB::table('talent_candidate_assessments')->count());
    }

    // ── the DDL for MariaDB 10.1 ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{add_blueprints: string, drop_blueprints: string, add_sittings: string, drop_sittings: string} */
    private function statements(): array
    {
        $migration = $this->migration();
        $call = fn (string $method, array $args) => (new ReflectionMethod($migration, $method))->invoke($migration, ...$args);

        return [
            'add_blueprints' => $call('addBlueprintsStatement', [self::BLUEPRINT_COLUMNS, true, true]),
            'drop_blueprints' => $call('dropBlueprintsStatement', [self::BLUEPRINT_COLUMNS, true, true]),
            'add_sittings' => $call('addSittingsStatement', [self::SITTING_COLUMNS, true]),
            'drop_sittings' => $call('dropSittingsStatement', [self::SITTING_COLUMNS, true]),
        ];
    }

    public function test_the_ddl_for_mariadb_is_one_alter_of_plain_types_per_table(): void
    {
        $sql = $this->statements();

        $this->assertStringStartsWith('ALTER TABLE `talent_assessment_blueprints` ADD COLUMN `round_no` SMALLINT UNSIGNED NOT NULL DEFAULT 1, ', $sql['add_blueprints']);
        $this->assertStringContainsString('DROP INDEX `tab_tenant_jobrole_unique`, ADD UNIQUE KEY `tab_tenant_jobrole_round_unique` (`sub_institute_id`, `jobrole_id`, `round_no`)', $sql['add_blueprints'], 'the key swap is in the same ALTER');
        $this->assertStringStartsWith('ALTER TABLE `talent_candidate_assessments` ADD COLUMN `round_no` SMALLINT UNSIGNED NULL DEFAULT NULL, ', $sql['add_sittings']);
        $this->assertStringContainsString('ADD UNIQUE KEY `tca_round_attempt_uq` (`sub_institute_id`, `application_id`, `round_no`, `attempt_no`)', $sql['add_sittings']);
        $this->assertStringContainsString('DROP INDEX `tab_tenant_jobrole_round_unique`, ADD UNIQUE KEY `tab_tenant_jobrole_unique` (`sub_institute_id`, `jobrole_id`)', $sql['drop_blueprints']);

        foreach ($sql as $name => $statement) {
            $this->assertSame(1, substr_count($statement, 'ALTER TABLE'), $name . ' is ONE statement, so a host is never left with some of the columns');
            $this->assertSame(0, preg_match('/\b(JSON|GENERATED|TIMESTAMP|FOREIGN KEY|REFERENCES|WITH RECURSIVE|OVER\s*\(|CREATE TABLE|INSERT|UPDATE|DELETE)\b/i', $statement), $name . ' holds nothing MariaDB 10.1 refuses or that moves data');
            $this->assertSame(substr_count($statement, '('), substr_count($statement, ')'), $name . ' has balanced brackets');
            $this->assertSame(0, substr_count($statement, '`') % 2, $name . ' quotes every name');
            $this->assertStringNotContainsString(';', $statement);

            preg_match_all('/`([^`]+)`/', $statement, $names);
            foreach ($names[1] as $identifier) {
                $this->assertLessThanOrEqual(64, strlen($identifier), $identifier . ' fits a MariaDB identifier');
            }
        }

        // every string column says its character set; every date is a DATETIME; ids are BIGINT UNSIGNED
        $this->assertStringContainsString('`kind` VARCHAR(12) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL', $sql['add_blueprints']);
        $this->assertStringContainsString('`paper_test_id` BIGINT UNSIGNED NULL DEFAULT NULL', $sql['add_blueprints']);
        $this->assertStringContainsString('`superseded_at` DATETIME NULL DEFAULT NULL', $sql['add_sittings']);
        $this->assertStringContainsString('`question_order` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL', $sql['add_sittings']);
        $this->assertStringNotContainsString('`question_order` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT', $sql['add_sittings'], 'a TEXT column carries no default on MariaDB 10.1');
        $this->assertStringContainsString('`weight` DECIMAL(5,2) NOT NULL DEFAULT 1.00', $sql['add_blueprints']);
    }

    public function test_the_ddl_adds_only_the_missing_columns_and_skips_a_key_that_is_already_right(): void
    {
        $migration = $this->migration();
        $add = new ReflectionMethod($migration, 'addBlueprintsStatement');

        $partial = $add->invoke($migration, ['paper_test_id'], false, false);
        $this->assertSame('ALTER TABLE `talent_assessment_blueprints` ADD COLUMN `paper_test_id` BIGINT UNSIGNED NULL DEFAULT NULL', $partial);

        $keyOnly = $add->invoke($migration, [], true, true);
        $this->assertSame('ALTER TABLE `talent_assessment_blueprints` DROP INDEX `tab_tenant_jobrole_unique`, ADD UNIQUE KEY `tab_tenant_jobrole_round_unique` (`sub_institute_id`, `jobrole_id`, `round_no`)', $keyOnly);
    }

    public function test_the_file_has_the_reserved_name_and_the_class_that_reads_it_agrees_on_the_columns(): void
    {
        $this->assertFileExists(base_path(self::FILE));
        $this->assertSame(self::BLUEPRINT_COLUMNS, RoundSchema::BLUEPRINT_COLUMNS);
        $this->assertSame(self::SITTING_COLUMNS, RoundSchema::SITTING_COLUMNS);
        $this->assertSame('tab_tenant_jobrole_round_unique', RoundSchema::NEW_KEY);
        $this->assertSame('tca_round_attempt_uq', RoundSchema::SITTING_KEY);
    }
}
