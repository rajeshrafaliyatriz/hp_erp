<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Talent Management > Offboarding: HR's "Withdraw resignation" keeps the case (finish run of 24 Dec 2026, decision D3, track BE-6).
 *
 * HR's withdraw no longer deletes the exit case: it becomes status `Withdrawn` (the column is VARCHAR(20), which the word fits: no change to the status column itself) and this file adds the
 * three facts that go with it, all nullable and NULL on every case that exists: `withdrawn_by` (BIGINT UNSIGNED: the person, a loose pointer to tbluser.id, no foreign key),
 * `withdrawn_at` (DATETIME) and `withdraw_note` (VARCHAR(500): the optional note HR typed; the length is checked in code because live is not strict). The employee's own withdraw ('cancelled',
 * My Talent) is untouched and leaves these columns NULL: that is how the two are told apart.
 *
 * The controller writes the three columns only on a host that has them, so the code can be deployed before this file runs (the case is still marked Withdrawn, without who and when).
 *
 * Additive, guarded and repeatable; MariaDB 10.1 safe (plain ALTER TABLE ... ADD COLUMN in ONE statement, nothing indexed, no JSON, no generated column). `down()` drops only the columns this
 * file added.
 *
 * WHAT THE LEAD READS FROM THE LIVE DATABASE BEFORE APPLYING:
 *   SHOW COLUMNS FROM talent_offboarding_cases;   -- is `status` a VARCHAR of at least 9 characters (the create migration says varchar(20))? are the three columns already there? (then they are skipped)
 *   SELECT status, COUNT(*) FROM talent_offboarding_cases WHERE deleted_at IS NULL GROUP BY status;   -- before-image of the statuses in use
 * Apply with --path to this one file (DB-RULES.md: scratch table first on live, dry run, read back with SHOW COLUMNS afterwards):
 *
 *   php artisan migrate --path=database/migrations/2027_01_29_110100_add_withdrawal_columns_to_talent_offboarding_cases.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_29_110100_add_withdrawal_columns_to_talent_offboarding_cases.php   (only after the owner's go)
 */
return new class extends Migration
{
    private const TABLE = 'talent_offboarding_cases';

    /** column => the MariaDB definition (the sqlite twin is in addToSqlite()). */
    private const COLUMNS = [
        'withdrawn_by' => 'BIGINT UNSIGNED NULL DEFAULT NULL',
        'withdrawn_at' => 'DATETIME NULL DEFAULT NULL',
        'withdraw_note' => 'VARCHAR(500) NULL DEFAULT NULL',
    ];

    public function up(): void
    {
        $mysql = $this->onMariaDb();

        if (! $mysql && ! Schema::hasTable(self::TABLE)) {
            return;   // sqlite: the PHPUnit database. A test that has no exit cases has nothing to add to.
        }

        $missing = array_filter(array_keys(self::COLUMNS), fn (string $column): bool => ! RecordSchema::columnExists(self::TABLE, $column));

        if ($missing === []) {
            return;
        }

        if ($mysql) {
            $clauses = array_map(fn (string $column): string => 'ADD COLUMN `' . $column . '` ' . self::COLUMNS[$column], $missing);
            DB::statement('ALTER TABLE `' . self::TABLE . '` ' . implode(', ', $clauses));

            return;
        }

        $this->addToSqlite($missing);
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
                    'withdrawn_by' => $table->unsignedBigInteger('withdrawn_by')->nullable(),
                    'withdrawn_at' => $table->dateTime('withdrawn_at')->nullable(),
                    'withdraw_note' => $table->string('withdraw_note', 500)->nullable(),
                };
            }
        });
    }
};
