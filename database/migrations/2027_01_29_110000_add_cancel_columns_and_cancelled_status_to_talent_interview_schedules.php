<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Talent Management > Recruitment: an interview can be CANCELLED (finish run of 24 Dec 2026, decision D2, track BE-6).
 *
 * Two additive changes on `talent_interview_schedules`, both guarded and repeatable:
 *
 *   1. Three nullable columns that keep what a cancel needs: `cancel_reason` (VARCHAR(500): the reason HR gave, 3 to 500 characters, checked in code because live is not strict),
 *      `cancelled_by` (BIGINT UNSIGNED: the person, a loose pointer to tbluser.id, no foreign key) and `cancelled_at` (DATETIME). NULL on every interview that exists. The controller writes
 *      them only on a host that has them, so the code can be deployed before this file runs.
 *
 *   2. The word `Cancelled` in the list of the `status` column. On dev and on db3 (live) that column is an ENUM('Scheduled','Completed','Under Review','Pending Review','Rejected',
 *      'Selected') (SHOW COLUMNS, docs/cross-repo-audit/_evidence/schema-talent_competency-db3.txt): without this step a cancel would be refused by dev (strict) and stored as an empty
 *      status by live (not strict). A migration is not a schema, so the step READS the column as the host has it and APPENDS the word to that list, keeping the host's own values, its
 *      nullability, its default and its character set: a host whose column is a VARCHAR, or whose ENUM already lists the word, is left alone. sqlite (the PHPUnit database) has no ENUM and
 *      builds its own tables: it only gets the three columns.
 *
 * MariaDB 10.1 safe: plain ALTER TABLE ... ADD COLUMN / MODIFY COLUMN, no JSON column type, no generated column, no CTE, no window function, nothing indexed. The three columns are added with ONE
 * statement (one table copy; the table holds a few hundred rows). `down()` drops only the three columns this file added; it does NOT shrink the ENUM again, because a row may by then hold
 * `Cancelled` and a narrower list would blank it (the same reason `2026_12_02_090000` leaves its `down()` empty: a widening is never undone).
 *
 * WHAT THE LEAD READS FROM THE LIVE DATABASE BEFORE APPLYING:
 *   SHOW COLUMNS FROM talent_interview_schedules;   -- is `status` still the ENUM above (or a varchar)? are cancel_reason / cancelled_by / cancelled_at already there? (then those are skipped)
 *   SELECT status, COUNT(*) FROM talent_interview_schedules GROUP BY status;   -- before-image: the values in use (the ENUM is only widened, nothing is rewritten)
 * Apply with --path to this one file (DB-RULES.md: scratch table first on live, dry run, read back with SHOW COLUMNS afterwards):
 *
 *   php artisan migrate --path=database/migrations/2027_01_29_110000_add_cancel_columns_and_cancelled_status_to_talent_interview_schedules.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_29_110000_add_cancel_columns_and_cancelled_status_to_talent_interview_schedules.php   (only after the owner's go)
 */
return new class extends Migration
{
    private const TABLE = 'talent_interview_schedules';

    /** The word the status column gains. */
    private const WORD = 'Cancelled';

    /** column => the MariaDB definition (the sqlite twin is in addToSqlite()). */
    private const COLUMNS = [
        'cancel_reason' => 'VARCHAR(500) NULL DEFAULT NULL',
        'cancelled_by' => 'BIGINT UNSIGNED NULL DEFAULT NULL',
        'cancelled_at' => 'DATETIME NULL DEFAULT NULL',
    ];

    public function up(): void
    {
        $mysql = $this->onMariaDb();

        if (! $mysql && ! Schema::hasTable(self::TABLE)) {
            return;   // sqlite: the PHPUnit database. A test that has no interview table has nothing to add to.
        }

        $missing = array_filter(array_keys(self::COLUMNS), fn (string $column): bool => ! RecordSchema::columnExists(self::TABLE, $column));

        if ($missing !== []) {
            if ($mysql) {
                $clauses = array_map(fn (string $column): string => 'ADD COLUMN `' . $column . '` ' . self::COLUMNS[$column], $missing);
                DB::statement('ALTER TABLE `' . self::TABLE . '` ' . implode(', ', $clauses));
            } else {
                $this->addToSqlite($missing);
            }
        }

        if ($mysql) {
            $this->allowTheWordInStatus();
        }
    }

    public function down(): void
    {
        if (! $this->onMariaDb() && ! Schema::hasTable(self::TABLE)) {
            return;
        }

        $present = array_filter(array_keys(self::COLUMNS), fn (string $column): bool => RecordSchema::columnExists(self::TABLE, $column));

        if ($present === []) {
            return;
        }

        if ($this->onMariaDb()) {
            DB::statement('ALTER TABLE `' . self::TABLE . '` ' . implode(', ', array_map(fn (string $column): string => 'DROP COLUMN `' . $column . '`', $present)));

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) use ($present) {
            $table->dropColumn(array_values($present));
        });
    }

    private function onMariaDb(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    /** @param array<int|string, string> $columns */
    private function addToSqlite(array $columns): void
    {
        Schema::table(self::TABLE, function (Blueprint $table) use ($columns) {
            foreach ($columns as $column) {
                match ($column) {
                    'cancel_reason' => $table->string('cancel_reason', 500)->nullable(),
                    'cancelled_by' => $table->unsignedBigInteger('cancelled_by')->nullable(),
                    'cancelled_at' => $table->dateTime('cancelled_at')->nullable(),
                };
            }
        });
    }

    /**
     * Append `Cancelled` to the ENUM list of `status` as the host has it. Nothing is done for a column that is not an ENUM or whose list already holds the word (compared without regard to
     * case: MariaDB refuses two values that differ only in case). Whatever the host's column says about nullability, default and character set is written back unchanged.
     */
    private function allowTheWordInStatus(): void
    {
        $column = DB::selectOne(
            'SELECT COLUMN_TYPE AS column_type, IS_NULLABLE AS is_nullable, COLUMN_DEFAULT AS column_default, CHARACTER_SET_NAME AS charset_name, COLLATION_NAME AS collation_name
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [self::TABLE, 'status']
        );

        if ($column === null) {
            throw new RuntimeException('`' . self::TABLE . '` has no `status` column, so it cannot be widened. Read SHOW COLUMNS before applying.');
        }

        $type = trim((string) $column->column_type);

        if (stripos($type, 'enum(') !== 0 || stripos($type, "'" . self::WORD . "'") !== false) {
            return;   // a VARCHAR holds the word as it is; an ENUM that lists it is done
        }

        // the default: MariaDB 10.1 answers the bare word, 10.2.7 and later answer it quoted, or the word NULL for "no default"
        $default = $column->column_default === null ? null : trim((string) $column->column_default);
        if ($default !== null) {
            $default = strtoupper($default) === 'NULL' ? null : trim($default, "'");
        }

        $nullable = strtoupper((string) $column->is_nullable) === 'YES';

        if ($default !== null && preg_match('/^[A-Za-z0-9 _.\-]*$/', $default) !== 1) {
            throw new RuntimeException('The default of `' . self::TABLE . '`.`status` is not a plain word, so it is not rewritten by this file. Read SHOW COLUMNS before applying.');
        }

        $charset = '';
        if ($column->charset_name !== null && $column->collation_name !== null
            && preg_match('/^[A-Za-z0-9_]+$/', (string) $column->charset_name) === 1 && preg_match('/^[A-Za-z0-9_]+$/', (string) $column->collation_name) === 1) {
            $charset = ' CHARACTER SET ' . $column->charset_name . ' COLLATE ' . $column->collation_name;
        }

        $widened = substr($type, 0, -1) . ",'" . self::WORD . "')";   // the host's own list, then the word

        DB::statement(
            'ALTER TABLE `' . self::TABLE . '` MODIFY COLUMN `status` ' . $widened . $charset
            . ($nullable ? ' NULL' : ' NOT NULL')
            . ($default !== null ? " DEFAULT '" . $default . "'" : ($nullable ? ' DEFAULT NULL' : ''))
        );
    }
};
