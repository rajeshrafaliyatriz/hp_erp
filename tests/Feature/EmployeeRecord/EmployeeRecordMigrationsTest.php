<?php

namespace Tests\Feature\EmployeeRecord;

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The three migrations of the Employee record (CONTRACT 2.1, 2.2, 2.3), run as files, the way an operator runs them:
 *
 *  - on sqlite (the PHPUnit database): the shape they leave, a second `up()` that changes nothing, a `down()` that takes away only what `up()` added, and `up()` again;
 *  - on a MySQL / MariaDB connection that is never connected to (`pretend`): the exact statements a MariaDB host is sent. The real run against a MariaDB 10.11 scratch database (pretend, real,
 *    SHOW COLUMNS / CREATE TABLE / INDEX, re-run, rollback, re-run) is in docs/organization-management/_evidence/trackA-migrations.txt.
 */
class EmployeeRecordMigrationsTest extends TestCase
{
    private const CONTACTS = '2027_01_27_100000_create_employee_emergency_contacts_table';

    private const RESPONSIBILITIES = '2027_01_27_100100_create_employee_responsibilities_table';

    private const COUNTRY = '2027_01_27_100200_add_country_code_to_tbluser';

    private const CONTACT_COLUMNS = [
        'id', 'sub_institute_id', 'user_id', 'full_name', 'relationship', 'relationship_other', 'phone_country_code', 'phone_number', 'alt_phone_country_code', 'alt_phone_number',
        'email', 'is_primary', 'sort_order', 'created_by', 'updated_by', 'deleted_by', 'created_at', 'updated_at', 'deleted_at',
    ];

    private const RESPONSIBILITY_COLUMNS = [
        'id', 'sub_institute_id', 'user_id', 'level', 'title', 'details', 'sort_order', 'created_by', 'updated_by', 'deleted_by', 'created_at', 'updated_at', 'deleted_at',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        RecordSchema::flush();
    }

    private function migration(string $file): Migration
    {
        return require base_path("database/migrations/{$file}.php");
    }

    private function upAll(): void
    {
        foreach ([self::CONTACTS, self::RESPONSIBILITIES, self::COUNTRY] as $file) {
            $this->migration($file)->up();
        }
    }

    private function downAll(): void
    {
        foreach ([self::COUNTRY, self::RESPONSIBILITIES, self::CONTACTS] as $file) {
            $this->migration($file)->down();
        }
    }

    /** A `tbluser` as old as the one the migration adds to: a few columns, two rows. */
    private function makeTbluser(bool $withPincode = true): void
    {
        Schema::create('tbluser', function ($t) use ($withPincode) {
            $t->id();
            $t->string('first_name')->nullable();
            if ($withPincode) {
                $t->string('pincode')->nullable();
            }
            $t->string('city')->nullable();
        });

        $rows = [['first_name' => 'Asha', 'city' => 'Pune'], ['first_name' => 'Bharat', 'city' => 'Surat']];
        foreach ($rows as $i => $row) {
            DB::table('tbluser')->insert($withPincode ? $row + ['pincode' => '41100' . $i] : $row);
        }
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        return array_column(DB::select("PRAGMA table_info('{$table}')"), 'name');
    }

    /** @return array<string, object> column name => PRAGMA row */
    private function columnInfo(string $table): array
    {
        $info = [];
        foreach (DB::select("PRAGMA table_info('{$table}')") as $row) {
            $info[$row->name] = $row;
        }

        return $info;
    }

    /** @return list<string> */
    private function indexColumns(string $index): array
    {
        $rows = DB::select("PRAGMA index_info('{$index}')");
        usort($rows, fn ($a, $b) => $a->seqno <=> $b->seqno);

        return array_column($rows, 'name');
    }

    /** Everything the database holds that is not sqlite's own: what a second `up()` must leave exactly as it was. */
    private function schemaSnapshot(): array
    {
        return array_map(fn ($r) => (array) $r, DB::select("SELECT type, name, tbl_name, sql FROM sqlite_master WHERE name NOT LIKE 'sqlite_%' ORDER BY type, name"));
    }

    public function test_the_two_tables_and_the_one_column_are_made_with_the_shape_of_the_contract(): void
    {
        $this->makeTbluser();
        $this->upAll();

        $this->assertSame(self::CONTACT_COLUMNS, $this->columns('employee_emergency_contacts'));
        $this->assertSame(self::RESPONSIBILITY_COLUMNS, $this->columns('employee_responsibilities'));
        $this->assertSame(['id', 'first_name', 'pincode', 'city', 'country_code'], $this->columns('tbluser'), 'one new column; nothing else of tbluser touched');

        foreach (['employee_emergency_contacts', 'employee_responsibilities'] as $table) {
            $info = $this->columnInfo($table);

            $this->assertSame(1, (int) $info['sub_institute_id']->notnull, "{$table}: the tenant column is NOT NULL");
            $this->assertSame(1, (int) $info['user_id']->notnull, "{$table}: the person column is NOT NULL");
            $this->assertSame(0, (int) $info['deleted_at']->notnull, "{$table}: soft-deleted rows are marked, not removed");
            $this->assertSame(0, (int) $info['created_at']->notnull);
            $this->assertSame('0', trim((string) $info['sort_order']->dflt_value, "'"), "{$table}: sort_order starts at 0");
        }

        $this->assertSame('0', trim((string) $this->columnInfo('employee_emergency_contacts')['is_primary']->dflt_value, "'"));
        $this->assertSame(1, (int) $this->columnInfo('employee_emergency_contacts')['full_name']->notnull);
        $this->assertSame(1, (int) $this->columnInfo('employee_emergency_contacts')['phone_number']->notnull);
        $this->assertSame(0, (int) $this->columnInfo('employee_emergency_contacts')['email']->notnull, 'the e-mail is optional');
        $this->assertSame(1, (int) $this->columnInfo('employee_responsibilities')['title']->notnull);
        $this->assertSame(0, (int) $this->columnInfo('employee_responsibilities')['details']->notnull, 'the details are optional');
    }

    public function test_each_table_has_one_index_that_starts_with_the_organisation(): void
    {
        $this->upAll();

        $this->assertSame(['sub_institute_id', 'user_id', 'deleted_at'], $this->indexColumns('ix_employee_emergency_contacts_person'));
        $this->assertSame(['sub_institute_id', 'user_id', 'deleted_at'], $this->indexColumns('ix_employee_responsibilities_person'));
        $this->assertTrue(RecordSchema::indexExists('employee_emergency_contacts', 'ix_employee_emergency_contacts_person'));
        $this->assertTrue(RecordSchema::indexExists('employee_responsibilities', 'ix_employee_responsibilities_person'));
        $this->assertFalse(RecordSchema::indexExists('employee_responsibilities', 'ix_employee_emergency_contacts_person'), 'an index is looked up in its own table');
    }

    public function test_the_country_code_is_empty_for_everyone_and_the_people_are_not_changed(): void
    {
        $this->makeTbluser();
        $before = DB::table('tbluser')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->migration(self::COUNTRY)->up();

        $info = $this->columnInfo('tbluser')['country_code'];
        $this->assertSame(0, (int) $info->notnull, 'nullable');
        $this->assertNull($info->dflt_value, 'no default: nothing is back-filled');
        $this->assertSame([null, null], DB::table('tbluser')->orderBy('id')->pluck('country_code')->all());

        $after = DB::table('tbluser')->orderBy('id')->get()->map(function ($r) {
            $row = (array) $r;
            unset($row['country_code']);

            return $row;
        })->all();
        $this->assertSame($before, $after, 'every existing value is as it was');
    }

    public function test_a_tbluser_without_pincode_still_gets_the_column(): void
    {
        $this->makeTbluser(withPincode: false);

        $this->migration(self::COUNTRY)->up();

        $this->assertSame(['id', 'first_name', 'city', 'country_code'], $this->columns('tbluser'));
    }

    public function test_running_up_a_second_time_changes_nothing_and_keeps_the_rows(): void
    {
        $this->makeTbluser();
        $this->upAll();

        DB::table('employee_emergency_contacts')->insert([
            'sub_institute_id' => 91001, 'user_id' => 91101, 'full_name' => 'Meera Patel', 'relationship' => 'mother', 'phone_country_code' => '+91', 'phone_number' => '9000000001', 'is_primary' => 1,
        ]);
        DB::table('employee_responsibilities')->insert(['sub_institute_id' => 91001, 'user_id' => 91101, 'level' => 3, 'title' => 'Leads the weekly review']);
        DB::table('tbluser')->where('id', 1)->update(['country_code' => 'IN']);

        $snapshot = $this->schemaSnapshot();

        $this->upAll();

        $this->assertSame($snapshot, $this->schemaSnapshot(), 'the second run did not touch the schema');
        $this->assertSame(1, DB::table('employee_emergency_contacts')->count());
        $this->assertSame(1, DB::table('employee_responsibilities')->count());
        $this->assertSame('IN', DB::table('tbluser')->where('id', 1)->value('country_code'));
    }

    public function test_down_takes_away_only_what_up_added(): void
    {
        $this->makeTbluser();
        $others = ['unrelated_table'];
        Schema::create('unrelated_table', fn ($t) => $t->id());
        $this->upAll();
        DB::table('tbluser')->where('id', 1)->update(['country_code' => 'IN']);

        $this->downAll();

        $this->assertFalse(Schema::hasTable('employee_emergency_contacts'));
        $this->assertFalse(Schema::hasTable('employee_responsibilities'));
        $this->assertTrue(Schema::hasTable('tbluser'), 'the people table is not dropped');
        $this->assertTrue(Schema::hasTable($others[0]), 'a table of something else is not touched');
        $this->assertSame(['id', 'first_name', 'pincode', 'city'], $this->columns('tbluser'), 'only country_code went');
        $this->assertSame(['Asha', 'Bharat'], DB::table('tbluser')->orderBy('id')->pluck('first_name')->all(), 'every person is still there');
        $this->assertSame(['411000', '411001'], DB::table('tbluser')->orderBy('id')->pluck('pincode')->all());
        $this->assertFalse(RecordSchema::indexExists('employee_emergency_contacts', 'ix_employee_emergency_contacts_person'), 'the index went with its table');
    }

    public function test_down_twice_is_harmless_and_up_after_down_makes_everything_again(): void
    {
        $this->makeTbluser();
        $this->upAll();

        $this->downAll();
        $this->downAll();

        $this->upAll();

        $this->assertSame(self::CONTACT_COLUMNS, $this->columns('employee_emergency_contacts'));
        $this->assertSame(self::RESPONSIBILITY_COLUMNS, $this->columns('employee_responsibilities'));
        $this->assertContains('country_code', $this->columns('tbluser'));
        $this->assertSame(2, DB::table('tbluser')->count());
    }

    public function test_the_country_code_migration_has_nothing_to_do_on_a_test_database_that_has_no_tbluser(): void
    {
        $this->assertFalse(Schema::hasTable('tbluser'));

        $this->migration(self::COUNTRY)->up();
        $this->migration(self::COUNTRY)->down();

        $this->assertFalse(Schema::hasTable('tbluser'), 'it did not invent a people table');
    }

    public function test_the_helper_the_migrations_and_the_code_ask_answers_for_a_table_a_column_and_an_index(): void
    {
        $this->makeTbluser();

        $this->assertFalse(RecordSchema::tableExists('employee_emergency_contacts'));
        $this->assertFalse(RecordSchema::columnExists('tbluser', 'country_code'));
        $this->assertFalse(RecordSchema::columnExists('no_such_table', 'country_code'), 'a missing table has no column');

        $this->upAll();

        $this->assertTrue(RecordSchema::tableExists('employee_emergency_contacts'));
        $this->assertTrue(RecordSchema::columnExists('tbluser', 'country_code'));
        $this->assertTrue(RecordSchema::hasEmergencyContacts());
        $this->assertTrue(RecordSchema::hasResponsibilities());
        $this->assertTrue(RecordSchema::hasCountryCode());
    }

    // ------------------------------------------------------------------ the statements a MariaDB host is sent

    /** @return array<string, array{string}> */
    public static function mariaDbDrivers(): array
    {
        return ['mysql driver' => ['mysql'], 'mariadb driver' => ['mariadb']];
    }

    /**
     * The statements a migration sends to a MySQL / MariaDB connection, collected without connecting (Laravel's `pretend`): nothing in this test reaches a database server.
     *
     * @return list<array{query: string, bindings: array}>
     */
    private function statementsSentTo(string $driver, string $file): array
    {
        $original = DB::getDefaultConnection();

        // A MySQL / MariaDB connection with no server behind it: its "PDO" is a throw-away in-memory sqlite handle. Laravel's pretend log substitutes the bound values into the statement text, which
        // needs a handle to quote them; nothing is ever executed on it (a statement in pretend mode is only recorded).
        config(['database.connections.om_pretend' => ['driver' => $driver, 'database' => 'om_never_connected', 'prefix' => '', 'name' => 'om_pretend']]);
        DB::extend('om_pretend', fn (array $config, string $name) => $driver === 'mariadb'
            ? new MariaDbConnection(new \PDO('sqlite::memory:'), $config['database'], $config['prefix'], $config)
            : new MySqlConnection(new \PDO('sqlite::memory:'), $config['database'], $config['prefix'], $config));

        try {
            DB::setDefaultConnection('om_pretend');
            Schema::clearResolvedInstance('db.schema');
            $this->assertSame($driver, DB::connection()->getDriverName());

            $migration = $this->migration($file);

            return DB::connection('om_pretend')->pretend(fn () => $migration->up());
        } finally {
            DB::setDefaultConnection($original);
            DB::purge('om_pretend');
            Schema::clearResolvedInstance('db.schema');
        }
    }

    /** @return list<string> the statements that change something (not the questions asked of information_schema) */
    private function changes(array $queries): array
    {
        return array_values(array_filter(array_column($queries, 'query'), fn (string $q) => ! str_contains($q, 'information_schema')));
    }

    #[DataProvider('mariaDbDrivers')]
    public function test_on_mariadb_the_emergency_contacts_table_is_one_create_table_in_utf8mb4_with_explicit_nullable_timestamps(string $driver): void
    {
        $queries = $this->statementsSentTo($driver, self::CONTACTS);

        $this->assertStringContainsString('information_schema.TABLES', $queries[0]['query'], 'asks information_schema, not Schema::hasTable (which throws on 10.1)');
        $this->assertSame(['employee_emergency_contacts'], $queries[0]['bindings'], 'the name is a bound value');

        $statements = $this->changes($queries);
        $this->assertCount(1, $statements);
        $sql = $statements[0];

        $this->assertStringStartsWith('CREATE TABLE `employee_emergency_contacts` (', $sql);
        $this->assertStringContainsString('`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT', $sql);
        $this->assertStringContainsString('`sub_institute_id` BIGINT UNSIGNED NOT NULL', $sql);
        $this->assertSame(3, substr_count($sql, 'TIMESTAMP NULL DEFAULT NULL'), 'created_at, updated_at, deleted_at: written out, never left to an implicit default');
        $this->assertSame(3, substr_count($sql, 'TIMESTAMP'), 'no other timestamp');
        $this->assertStringContainsString('PRIMARY KEY (`id`)', $sql);
        $this->assertStringContainsString('KEY `ix_employee_emergency_contacts_person` (`sub_institute_id`, `user_id`, `deleted_at`)', $sql);
        $this->assertStringEndsWith('ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', $sql);
        $this->assertDoesNotMatchRegularExpression('/FOREIGN KEY|REFERENCES|CHECK\s*\(|JSON|DEFAULT CURRENT_TIMESTAMP/i', $sql);

        foreach (self::CONTACT_COLUMNS as $column) {
            $this->assertStringContainsString("`{$column}` ", $sql, "the column {$column}");
        }
        $this->assertSame(19, preg_match_all('/^\s+`\w+` /m', $sql), 'exactly the nineteen columns of the contract');
    }

    #[DataProvider('mariaDbDrivers')]
    public function test_on_mariadb_the_responsibilities_table_is_one_create_table_in_utf8mb4_with_explicit_nullable_timestamps(string $driver): void
    {
        $queries = $this->statementsSentTo($driver, self::RESPONSIBILITIES);

        $this->assertStringContainsString('information_schema.TABLES', $queries[0]['query']);
        $this->assertSame(['employee_responsibilities'], $queries[0]['bindings']);

        $statements = $this->changes($queries);
        $this->assertCount(1, $statements);
        $sql = $statements[0];

        $this->assertStringStartsWith('CREATE TABLE `employee_responsibilities` (', $sql);
        $this->assertStringContainsString('`level` TINYINT UNSIGNED NOT NULL', $sql);
        $this->assertStringContainsString('`title` VARCHAR(150) NOT NULL', $sql);
        $this->assertStringContainsString('`details` VARCHAR(500) NULL DEFAULT NULL', $sql);
        $this->assertSame(3, substr_count($sql, 'TIMESTAMP NULL DEFAULT NULL'));
        $this->assertSame(3, substr_count($sql, 'TIMESTAMP'));
        $this->assertStringContainsString('KEY `ix_employee_responsibilities_person` (`sub_institute_id`, `user_id`, `deleted_at`)', $sql);
        $this->assertStringEndsWith('ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', $sql);
        $this->assertDoesNotMatchRegularExpression('/FOREIGN KEY|REFERENCES|CHECK\s*\(|JSON|DEFAULT CURRENT_TIMESTAMP/i', $sql);
        $this->assertSame(13, preg_match_all('/^\s+`\w+` /m', $sql), 'exactly the thirteen columns of the contract');
    }

    #[DataProvider('mariaDbDrivers')]
    public function test_on_mariadb_the_country_code_is_one_alter_that_adds_a_nullable_two_character_column_after_pincode(string $driver): void
    {
        $queries = $this->statementsSentTo($driver, self::COUNTRY);

        $this->assertStringContainsString('information_schema.COLUMNS', $queries[0]['query'], 'asks information_schema, not Schema::hasColumn (which throws on 10.1)');
        $this->assertSame(['tbluser', 'country_code'], $queries[0]['bindings']);

        $this->assertSame(
            ['ALTER TABLE `tbluser` ADD COLUMN `country_code` CHAR(2) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL AFTER `pincode`'],
            $this->changes($queries),
            'one statement; no index, no constraint, no default, no back-fill'
        );
    }
}
