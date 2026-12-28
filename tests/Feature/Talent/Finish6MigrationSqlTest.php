<?php

namespace Tests\Feature\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * THE SQL OF THE TWO MIGRATIONS OF TRACK BE-6 (finish run of 24 Dec 2026), as it would be sent to MariaDB.
 *
 * The migrations run on sqlite in the other BE-6 tests (where they only add three nullable columns); the statements that only MariaDB answers cannot run there. So here the database facade is
 * replaced by a recorder that plays the part of information_schema, and the statements the migration WOULD send are read back:
 *
 *   - the three columns of each table come in ONE `ALTER TABLE ... ADD COLUMN ..., ADD COLUMN ...` (only the ones the host does not have yet);
 *   - the ENUM of `talent_interview_schedules.status` is widened by APPENDING the word to the list the host has (db3's own list is the example), keeping nullability, default and character
 *     set, with the default read both the way MariaDB 10.1 gives it (bare) and the way 10.2.7 and later give it (quoted); a VARCHAR, an ENUM that already lists the word (in any case) and
 *     a column that is not there are never rewritten silently.
 */
class Finish6MigrationSqlTest extends TestCase
{
    private const INTERVIEWS = 'database/migrations/2027_01_29_110000_add_cancel_columns_and_cancelled_status_to_talent_interview_schedules.php';

    private const EXITS = 'database/migrations/2027_01_29_110100_add_withdrawal_columns_to_talent_offboarding_cases.php';

    private const DB3_ENUM = "enum('Scheduled','Completed','Under Review','Pending Review','Rejected','Selected')";

    private ?object $fake = null;

    protected function tearDown(): void
    {
        DB::clearResolvedInstances();
        RecordSchema::flush();
        parent::tearDown();
    }

    /** @return list<string> every statement the migration sent since the last call of mariaDb() */
    private function sent(): array
    {
        return $this->fake->sent;
    }

    /**
     * MariaDB's side of the conversation, put in the place of the database manager: `$have` are the columns the host already has (information_schema.COLUMNS answers a row for them),
     * `$status` is what it says about `status` (null = no such column). Every statement the migration sends is kept. (Not a Mockery mock: it cannot rebuild the database manager twice in one
     * process.)
     *
     * @param  list<string>  $have
     */
    private function mariaDb(array $have, ?object $status = null): void
    {
        $this->fake = new class($have, $status) {
            /** @var list<string> */
            public array $sent = [];

            /** @param list<string> $have */
            public function __construct(private array $have, private ?object $status)
            {
            }

            public function getDriverName(): string
            {
                return 'mysql';
            }

            public function connection(): object
            {
                return $this;
            }

            /** @return list<object> */
            public function select(string $sql, array $bindings = []): array
            {
                return in_array($bindings[1] ?? null, $this->have, true) ? [(object) ['1' => 1]] : [];
            }

            public function selectOne(string $sql, array $bindings = []): ?object
            {
                return $this->status;
            }

            public function statement(string $sql, array $bindings = []): bool
            {
                $this->sent[] = $sql;

                return true;
            }
        };

        DB::clearResolvedInstances();
        $this->app->instance('db', $this->fake);
    }

    private function statusColumn(string $type, string $nullable = 'YES', ?string $default = 'Scheduled', ?string $charset = 'utf8mb4', ?string $collation = 'utf8mb4_unicode_ci'): object
    {
        return (object) ['column_type' => $type, 'is_nullable' => $nullable, 'column_default' => $default, 'charset_name' => $charset, 'collation_name' => $collation];
    }

    public function test_the_interview_columns_come_in_one_statement_and_the_enum_gets_the_word_appended_to_the_hosts_own_list(): void
    {
        $this->mariaDb([], $this->statusColumn(self::DB3_ENUM));

        (require base_path(self::INTERVIEWS))->up();

        $this->assertSame([
            'ALTER TABLE `talent_interview_schedules` ADD COLUMN `cancel_reason` VARCHAR(500) NULL DEFAULT NULL, ADD COLUMN `cancelled_by` BIGINT UNSIGNED NULL DEFAULT NULL, ADD COLUMN `cancelled_at` DATETIME NULL DEFAULT NULL',
            "ALTER TABLE `talent_interview_schedules` MODIFY COLUMN `status` enum('Scheduled','Completed','Under Review','Pending Review','Rejected','Selected','Cancelled') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT 'Scheduled'",
        ], $this->sent());
    }

    public function test_a_host_that_has_some_of_the_columns_gets_only_the_missing_ones_and_a_host_that_has_all_gets_none(): void
    {
        $this->mariaDb(['cancel_reason', 'cancelled_at'], $this->statusColumn("enum('Scheduled','Completed','Cancelled')"));

        (require base_path(self::INTERVIEWS))->up();

        $this->assertSame(['ALTER TABLE `talent_interview_schedules` ADD COLUMN `cancelled_by` BIGINT UNSIGNED NULL DEFAULT NULL'], $this->sent(), 'the enum already lists the word: nothing to widen');
    }

    public function test_a_host_that_already_has_everything_is_left_alone(): void
    {
        $this->mariaDb(['cancel_reason', 'cancelled_by', 'cancelled_at'], $this->statusColumn("enum('Scheduled','cancelled')"));

        (require base_path(self::INTERVIEWS))->up();

        $this->assertSame([], $this->sent(), 'repeatable: a second run sends nothing (and the word is found in any case)');
    }

    /** @return array<string, array{0: object, 1: ?string}> what the host says about the column, and the clause that must follow the list (null: no statement at all) */
    public static function statusColumns(): array
    {
        return [
            'MariaDB 10.1: the default is the bare word' => [self::column(self::DB3_ENUM, 'YES', 'Scheduled'), " NULL DEFAULT 'Scheduled'"],
            'MariaDB 10.2.7 and later: the default is quoted' => [self::column(self::DB3_ENUM, 'YES', "'Scheduled'"), " NULL DEFAULT 'Scheduled'"],
            'a nullable column with no default' => [self::column(self::DB3_ENUM, 'YES', null), ' NULL DEFAULT NULL'],
            'MariaDB 10.2.7 and later: no default is the word NULL' => [self::column(self::DB3_ENUM, 'YES', 'NULL'), ' NULL DEFAULT NULL'],
            'NOT NULL with a default' => [self::column(self::DB3_ENUM, 'NO', 'Scheduled'), " NOT NULL DEFAULT 'Scheduled'"],
            'NOT NULL with no default' => [self::column(self::DB3_ENUM, 'NO', null), ' NOT NULL'],
            'a default with a space in it' => [self::column("enum('Under Review','Scheduled')", 'YES', 'Under Review'), " NULL DEFAULT 'Under Review'"],
        ];
    }

    private static function column(string $type, string $nullable, ?string $default): object
    {
        return (object) ['column_type' => $type, 'is_nullable' => $nullable, 'column_default' => $default, 'charset_name' => 'utf8mb4', 'collation_name' => 'utf8mb4_unicode_ci'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statusColumns')]
    public function test_the_enum_is_rewritten_with_the_nullability_and_default_the_host_reported(object $column, string $clause): void
    {
        $this->mariaDb(['cancel_reason', 'cancelled_by', 'cancelled_at'], $column);

        (require base_path(self::INTERVIEWS))->up();

        $this->assertCount(1, $this->sent());
        $list = substr($column->column_type, 0, -1) . ",'Cancelled')";
        $this->assertSame("ALTER TABLE `talent_interview_schedules` MODIFY COLUMN `status` {$list} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci{$clause}", $this->sent()[0]);
    }

    public function test_a_host_without_a_character_set_on_the_column_is_written_without_one(): void
    {
        $this->mariaDb(['cancel_reason', 'cancelled_by', 'cancelled_at'], $this->statusColumn(self::DB3_ENUM, 'YES', 'Scheduled', null, null));

        (require base_path(self::INTERVIEWS))->up();

        $this->assertSame(["ALTER TABLE `talent_interview_schedules` MODIFY COLUMN `status` enum('Scheduled','Completed','Under Review','Pending Review','Rejected','Selected','Cancelled') NULL DEFAULT 'Scheduled'"], $this->sent());
    }

    public function test_a_varchar_status_is_never_rewritten(): void
    {
        foreach (['varchar(30)', 'varchar(255)', 'text'] as $type) {
            $this->mariaDb(['cancel_reason', 'cancelled_by', 'cancelled_at'], $this->statusColumn($type));

            (require base_path(self::INTERVIEWS))->up();

            $this->assertSame([], $this->sent(), $type);
        }
    }

    public function test_a_status_the_file_cannot_read_safely_stops_it_loudly_instead_of_guessing(): void
    {
        $this->mariaDb(['cancel_reason', 'cancelled_by', 'cancelled_at'], null);
        try {
            (require base_path(self::INTERVIEWS))->up();
            $this->fail('no status column: the file stops');
        } catch (\RuntimeException $failure) {
            $this->assertStringContainsString('has no `status` column', $failure->getMessage());
        }
        $this->assertSame([], $this->sent());


        $this->mariaDb(['cancel_reason', 'cancelled_by', 'cancelled_at'], $this->statusColumn(self::DB3_ENUM, 'YES', "Sched'; DROP TABLE x; --"));
        try {
            (require base_path(self::INTERVIEWS))->up();
            $this->fail('a default that is not a plain word: the file stops');
        } catch (\RuntimeException $failure) {
            $this->assertStringContainsString('not a plain word', $failure->getMessage());
        }
        $this->assertSame([], $this->sent(), 'nothing was sent');
    }

    public function test_the_exit_columns_come_in_one_statement_and_only_the_missing_ones(): void
    {
        $this->mariaDb([]);
        (require base_path(self::EXITS))->up();

        $this->assertSame(['ALTER TABLE `talent_offboarding_cases` ADD COLUMN `withdrawn_by` BIGINT UNSIGNED NULL DEFAULT NULL, ADD COLUMN `withdrawn_at` DATETIME NULL DEFAULT NULL, ADD COLUMN `withdraw_note` VARCHAR(500) NULL DEFAULT NULL'], $this->sent());


        $this->mariaDb(['withdrawn_by', 'withdrawn_at']);
        (require base_path(self::EXITS))->up();
        $this->assertSame(['ALTER TABLE `talent_offboarding_cases` ADD COLUMN `withdraw_note` VARCHAR(500) NULL DEFAULT NULL'], $this->sent());


        $this->mariaDb(['withdrawn_by', 'withdrawn_at', 'withdraw_note']);
        (require base_path(self::EXITS))->up();
        $this->assertSame([], $this->sent(), 'repeatable');
    }

    public function test_down_drops_only_what_up_added_on_mariadb(): void
    {
        $this->mariaDb(['cancel_reason', 'cancelled_by', 'cancelled_at', 'withdrawn_by', 'withdrawn_at', 'withdraw_note']);

        (require base_path(self::INTERVIEWS))->down();
        (require base_path(self::EXITS))->down();

        $this->assertSame([
            'ALTER TABLE `talent_interview_schedules` DROP COLUMN `cancel_reason`, DROP COLUMN `cancelled_by`, DROP COLUMN `cancelled_at`',
            'ALTER TABLE `talent_offboarding_cases` DROP COLUMN `withdrawn_by`, DROP COLUMN `withdrawn_at`, DROP COLUMN `withdraw_note`',
        ], $this->sent(), 'the status column is never shrunk: a row may hold the word by then');
    }
}
