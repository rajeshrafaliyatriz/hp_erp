<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\ShortlistVerdict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * THE MIGRATION OF THE SHORTLIST DECISION: `2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications` (Talent interviewer programme, wave 1, 26 Dec 2026).
 *
 * Proved here, on the in-memory database only (nothing touches a real one, and a builder never applies the file anywhere):
 *   - it adds the five columns, a second run changes nothing, `down()` removes exactly those five and nothing else, and it can be run again after;
 *   - it adds only what is missing (a host that has some of the five gets the rest), changes no row of data and adds no index;
 *   - a database that has no applications table is left alone (a test of another suite that builds none);
 *   - the DDL it would send to MariaDB 10.1.48 is ONE ALTER of plain types: no JSON column, no generated column, no CTE, no TIMESTAMP, no foreign key, the character set stated, every identifier short.
 *     The statement itself is read from the file: it is for the lead's rehearsal on a `zz_probe_` copy (`PREPARE`) to run it against a real MariaDB.
 */
class ShortlistVerdictMigrationTest extends TestCase
{
    private const FILE = 'database/migrations/2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications.php';

    private const COLUMNS = ['shortlist_verdict', 'shortlist_source', 'shortlist_by', 'shortlist_at', 'shortlist_reason'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Schema::create('talent_job_applications', function ($t) {
            $t->id();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('status', 30)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
            $t->index('job_id', 'tapp_job_idx');
        });
        DB::table('talent_job_applications')->insert(['job_id' => 3, 'first_name' => 'Meera', 'status' => 'Assessment', 'sub_institute_id' => 6]);
    }

    private function migration(): object
    {
        return require base_path(self::FILE);
    }

    private function has(string $column): bool
    {
        return Schema::hasColumn('talent_job_applications', $column);
    }

    /** @return list<string> */
    private function indexNames(): array
    {
        return array_map(fn ($row) => (string) $row->name, DB::select("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'talent_job_applications' ORDER BY name"));
    }

    public function test_the_file_has_the_reserved_name_and_the_class_that_reads_it_agrees_on_the_five_columns(): void
    {
        $this->assertFileExists(base_path(self::FILE));
        $this->assertSame(self::COLUMNS, ShortlistVerdict::COLUMNS);
    }

    public function test_it_adds_the_five_columns_a_second_run_changes_nothing_and_the_row_is_untouched(): void
    {
        $before = DB::table('talent_job_applications')->first();
        $indexes = $this->indexNames();
        $this->assertFalse(ShortlistVerdict::available());

        $this->migration()->up();

        foreach (self::COLUMNS as $column) {
            $this->assertTrue($this->has($column), $column);
        }
        $this->assertTrue(ShortlistVerdict::available());
        $row = DB::table('talent_job_applications')->first();
        foreach (self::COLUMNS as $column) {
            $this->assertNull($row->{$column}, $column . ' starts as "no decision": NULL');
        }
        foreach (['id', 'job_id', 'first_name', 'status', 'sub_institute_id', 'created_at', 'updated_at', 'deleted_at'] as $column) {
            $this->assertSame($before->{$column}, $row->{$column}, $column . ' is as it was: the migration writes no data');
        }
        $this->assertSame($indexes, $this->indexNames(), 'no index was added');

        $this->migration()->up();   // a second run
        $this->assertSame(1, DB::table('talent_job_applications')->count());
        $this->assertCount(count(Schema::getColumnListing('talent_job_applications')), array_unique(Schema::getColumnListing('talent_job_applications')));
        $this->assertSame($indexes, $this->indexNames());
    }

    public function test_down_removes_exactly_the_five_columns_and_the_file_can_be_run_again(): void
    {
        $columnsBefore = Schema::getColumnListing('talent_job_applications');

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame($columnsBefore, Schema::getColumnListing('talent_job_applications'), 'exactly what up() made is gone, nothing else');
        $this->assertSame('Assessment', DB::table('talent_job_applications')->value('status'));
        $this->assertFalse(ShortlistVerdict::available());

        $this->migration()->down();   // down() twice is no error either
        $this->migration()->up();
        $this->assertTrue(ShortlistVerdict::available());
    }

    public function test_it_adds_only_what_is_missing(): void
    {
        Schema::table('talent_job_applications', fn ($t) => $t->string('shortlist_verdict', 16)->nullable());
        DB::table('talent_job_applications')->update(['shortlist_verdict' => 'hold']);

        $this->migration()->up();

        foreach (self::COLUMNS as $column) {
            $this->assertTrue($this->has($column), $column);
        }
        $this->assertSame('hold', DB::table('talent_job_applications')->value('shortlist_verdict'), 'a column that was there is left alone, with its data');
    }

    public function test_a_database_without_the_applications_table_is_left_alone(): void
    {
        Schema::drop('talent_job_applications');

        $this->migration()->up();
        $this->migration()->down();

        $this->assertFalse(Schema::hasTable('talent_job_applications'), 'it made nothing');
    }

    public function test_the_ddl_for_mariadb_is_one_alter_of_plain_types(): void
    {
        $migration = $this->migration();
        $add = (new ReflectionMethod($migration, 'addStatement'))->invoke($migration, self::COLUMNS);
        $drop = (new ReflectionMethod($migration, 'dropStatement'))->invoke($migration, self::COLUMNS);

        $this->assertStringStartsWith('ALTER TABLE `talent_job_applications` ADD COLUMN `shortlist_verdict` ', $add);
        $this->assertSame(5, substr_count($add, 'ADD COLUMN'), 'ONE statement adds all five, so a host is never left with some of them');
        $this->assertSame(1, substr_count($add, 'ALTER TABLE'));
        $this->assertStringContainsString('`shortlist_verdict` VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL', $add);
        $this->assertStringContainsString('`shortlist_source` VARCHAR(8) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL', $add);
        $this->assertStringContainsString('`shortlist_by` BIGINT UNSIGNED NULL DEFAULT NULL', $add);
        $this->assertStringContainsString('`shortlist_at` DATETIME NULL DEFAULT NULL', $add);
        $this->assertStringContainsString('`shortlist_reason` VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL', $add);

        // what MariaDB 10.1.48 does not have, and what the house rules for a live ALTER forbid
        foreach (['JSON', 'GENERATED', ' AS (', 'VIRTUAL', 'PERSISTENT', 'TIMESTAMP', 'WITH RECURSIVE', 'WITH ', 'FOREIGN KEY', 'REFERENCES', 'CHECK', ' INDEX', ' KEY', 'UNIQUE', 'ENUM', 'IF NOT EXISTS', 'ALGORITHM', 'LOCK='] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $add, $forbidden . ' has no place in this DDL');
        }

        // balanced, no stray quote, every identifier short
        $this->assertSame(substr_count($add, '('), substr_count($add, ')'));
        $this->assertSame(0, substr_count($add, '`') % 2);
        preg_match_all('/`([^`]+)`/', $add . ' ' . $drop, $names);
        foreach ($names[1] as $name) {
            $this->assertLessThanOrEqual(64, strlen($name), $name);
        }
        $this->assertSame('ALTER TABLE `talent_job_applications` DROP COLUMN `shortlist_verdict`, DROP COLUMN `shortlist_source`, DROP COLUMN `shortlist_by`, DROP COLUMN `shortlist_at`, DROP COLUMN `shortlist_reason`', $drop);

        // and only the missing ones are asked for
        $some = (new ReflectionMethod($migration, 'addStatement'))->invoke($migration, ['shortlist_by', 'shortlist_at']);
        $this->assertSame('ALTER TABLE `talent_job_applications` ADD COLUMN `shortlist_by` BIGINT UNSIGNED NULL DEFAULT NULL, ADD COLUMN `shortlist_at` DATETIME NULL DEFAULT NULL', $some);
    }

    public function test_the_file_never_names_a_json_column_a_cte_or_a_window_function_anywhere(): void
    {
        $source = (string) file_get_contents(base_path(self::FILE));
        $code = (string) preg_replace('~/\*.*?\*/~s', '', $source);   // the explanation above the class may name what it avoids

        foreach (['->json(', '->jsonb(', 'OVER (', 'ROW_NUMBER', 'WITH RECURSIVE', '->timestamp(', '->timestamps(', '->foreign(', '->enum('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $code, $forbidden);
        }
        $this->assertStringContainsString('RecordSchema::columnExists', $code, 'every column is probed first');
        $this->assertStringNotContainsString('Schema::hasColumn', $code, 'Schema::hasColumn throws on the live MariaDB 10.1');
    }
}
