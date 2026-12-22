<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 2027_01_10_094100_add_source_completed_at_to_task_links: the mirror's "finished because its record closed" mark, as an additive guarded column on the link row
 * (the first attempt, task.updated_by = 0, is refused by the real database: a foreign key to tbluser).
 *
 * What must hold: it adds ONE nullable timestamp column and nothing else; running it twice, or on a table that already has the column, is harmless; down() removes only that
 * column and leaves every row and every other column; it does not edit the migration that created the table (which has already run on dev); and the statements it sends to
 * MySQL / MariaDB have the shape DB-RULES asks for (they cannot be run here: this suite never writes to a real database).
 */
class CrmAssignmentMirrorMarkMigrationTest extends TestCase
{
    private const FILE = 'database/migrations/2027_01_10_094100_add_source_completed_at_to_task_links.php';

    private const CREATE = 'database/migrations/2027_01_10_094000_create_task_links_table.php';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('task_links');
        (include base_path(self::CREATE))->up();
    }

    private function migration(): object
    {
        return include base_path(self::FILE);
    }

    /** @return list<string> */
    private function columns(): array
    {
        return Schema::getColumnListing('task_links');
    }

    public function test_it_adds_one_nullable_timestamp_column_and_nothing_else(): void
    {
        $before = $this->columns();
        DB::table('task_links')->insert(['sub_institute_id' => 6, 'task_id' => 1, 'source_type' => 'lead', 'source_id' => 9, 'created_at' => now(), 'updated_at' => now()]);

        $this->migration()->up();

        $this->assertSame(['source_completed_at'], array_values(array_diff($this->columns(), $before)));
        $this->assertSame([], array_values(array_diff($before, $this->columns())), 'no existing column was touched');
        $this->assertNull(DB::table('task_links')->first()->source_completed_at, 'existing rows read as "not marked"');
        $column = collect(DB::select("PRAGMA table_info('task_links')"))->firstWhere('name', 'source_completed_at');
        $this->assertSame(0, (int) $column->notnull, 'nullable');
        $this->assertStringContainsString('datetime', strtolower((string) $column->type), 'sqlite stores a Laravel timestamp as datetime');
    }

    public function test_running_it_again_or_on_a_host_that_already_has_the_column_is_harmless(): void
    {
        $migration = $this->migration();
        $migration->up();
        DB::table('task_links')->insert(['sub_institute_id' => 6, 'task_id' => 1, 'source_type' => 'lead', 'source_id' => 9, 'source_completed_at' => '2026-12-08 10:00:00']);

        $migration->up();
        $this->migration()->up();

        $this->assertSame('2026-12-08 10:00:00', DB::table('task_links')->value('source_completed_at'), 'a filled mark is never overwritten');
        $this->assertSame(1, count(array_keys($this->columns(), 'source_completed_at', true)));
    }

    public function test_down_removes_only_that_column_and_keeps_every_row(): void
    {
        $before = $this->columns();
        $migration = $this->migration();
        $migration->up();
        DB::table('task_links')->insert(['sub_institute_id' => 6, 'task_id' => 1, 'source_type' => 'lead', 'source_id' => 9, 'source_completed_at' => now()]);

        $migration->down();
        $migration->down();

        $this->assertSame($before, $this->columns());
        $this->assertSame(1, DB::table('task_links')->count());
        $this->assertSame(9, (int) DB::table('task_links')->value('source_id'));
    }

    public function test_it_does_nothing_where_the_table_does_not_exist_yet(): void
    {
        Schema::drop('task_links');

        $this->migration()->up();
        $this->migration()->down();

        $this->assertFalse(Schema::hasTable('task_links'));
    }

    public function test_the_statements_for_mysql_and_mariadb_are_additive_guarded_and_explicit(): void
    {
        $source = file_get_contents(base_path(self::FILE));

        $this->assertStringContainsString("SHOW COLUMNS FROM `task_links` LIKE 'source_completed_at'", $source, 'the literal form: the bound LIKE ? fails on the live MariaDB 10.1');
        $this->assertStringContainsString('ALTER TABLE `task_links` ADD COLUMN `source_completed_at` TIMESTAMP NULL DEFAULT NULL', $source, 'explicit NULL DEFAULT NULL: no ON UPDATE CURRENT_TIMESTAMP on a host with explicit_defaults_for_timestamp OFF');
        $this->assertStringContainsString('ALTER TABLE `task_links` DROP COLUMN `source_completed_at`', $source);
        $code = preg_replace('#/\*.*?\*/#s', '', $source);
        $this->assertSame(2, preg_match_all('/DB::statement\(/', $code), 'one ADD and one DROP, nothing else');
        $this->assertDoesNotMatchRegularExpression('/\b(MODIFY|CHANGE COLUMN|RENAME|DROP TABLE|TRUNCATE|DELETE FROM)\b/i', $code);
        $this->assertDoesNotMatchRegularExpression('/FOREIGN KEY|REFERENCES|->foreign\(/i', $code, 'DB-RULES: no foreign keys on new things');
    }

    public function test_the_migration_that_created_the_table_was_not_edited(): void
    {
        $source = file_get_contents(base_path(self::CREATE));

        $this->assertStringNotContainsString('source_completed_at', $source, 'that file has already run on dev: the new column has its own file');
        $this->assertLessThan(0, strcmp('2027_01_10_094000_create_task_links_table', '2027_01_10_094100_add_source_completed_at_to_task_links'), 'the new file sorts after the one that creates the table');
    }
}
