<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Exit case: WHEN AND BY WHOM the two doors were closed (S2 / E, 30 Dec 2026, "exit closes the doors").
 *
 * SIX plain nullable columns on `talent_offboarding_cases`, nothing else:
 *
 *   access_closed_at    DATETIME NULL         Door 1: when the person's WORK access was closed (their last working day has passed); NULL = still open
 *   access_closed_by    BIGINT UNSIGNED NULL  who pressed the button; NULL when the daily job did it
 *   login_closed_at     DATETIME NULL         Door 2: when the LOGIN was switched off (grace window over, or the button); NULL = still possible
 *   login_closed_by     BIGINT UNSIGNED NULL  who pressed the button; NULL when the daily job did it
 *   access_restored_at  DATETIME NULL         when the doors were opened again because the exit was withdrawn; NULL = never
 *   access_before       LONGTEXT NULL         what the person's row held BEFORE Door 1 wrote to it (terminated_date, relieving_date, termination_reason, status) as JSON text, so
 *                                             "Restore access" puts back exactly that and nothing else. The audit log cannot hold it: its `changes` column is varchar(50).
 *
 * WHY COLUMNS ON THE CASE. The state that matters at request time lives on the person (`tbluser.terminated_date` and `status`, which every screen already reads). These columns are the
 * RECORD: they are what the exit case screen shows ("closed on 1 Jan by the daily job"), what the daily job selects to find cases still waiting for a door, and what the read-only
 * `access:audit-leavers` check compares with the tokens table.
 *
 * ADDITIVE AND RE-RUNNABLE. Live is MariaDB 10.1.48: plain DATETIME and BIGINT, one ALTER, no index, no foreign key, no JSON. Each column is probed first (information_schema through
 * RecordSchema; sqlite for the PHPUnit database) so a second run changes nothing. No data is written. `down()` drops exactly the columns `up()` can add.
 *
 * The code tolerates their absence (ExitAccessService::available()): until this file has run, the exit-case buttons and the daily command refuse with one plain sentence and change
 * nothing, and the access gate keeps working from the person's own row. So the application can be deployed before or after it.
 *
 *   php artisan migrate --path=database/migrations/2027_02_09_090000_add_access_doors_to_talent_offboarding_cases.php --pretend
 *   (dev through docs/talent-management/_evidence/2026-12-26-interviewer/w4-review/live-tools/w4_apply.php; live only after the owner's go and a zz_probe_ rehearsal)
 *
 * WHAT THE LEAD READS FROM THE LIVE DATABASE BEFORE APPLYING:
 *   SHOW COLUMNS FROM talent_offboarding_cases;   -- none of the six names may be there (a name already there is skipped)
 */
return new class extends Migration
{
    private const TABLE = 'talent_offboarding_cases';

    /** column => the MariaDB definition (the sqlite twin is in addPortable()). */
    private const COLUMNS = [
        'access_closed_at'   => 'DATETIME NULL DEFAULT NULL',
        'access_closed_by'   => 'BIGINT UNSIGNED NULL DEFAULT NULL',
        'login_closed_at'    => 'DATETIME NULL DEFAULT NULL',
        'login_closed_by'    => 'BIGINT UNSIGNED NULL DEFAULT NULL',
        'access_restored_at' => 'DATETIME NULL DEFAULT NULL',
        'access_before'      => 'LONGTEXT NULL',
    ];

    public function up(): void
    {
        $raw = $this->onMariaDb();

        // sqlite (PHPUnit): a test that has no exit-case table has nothing to add to. MariaDB: the table exists on every host that has the Talent module.
        if (! $raw && ! Schema::hasTable(self::TABLE)) {
            return;
        }

        $missing = array_values(array_filter(
            array_keys(self::COLUMNS),
            fn (string $column): bool => ! RecordSchema::columnExists(self::TABLE, $column)
        ));

        if ($missing === []) {
            return;
        }

        if ($raw) {
            DB::statement($this->addStatement($missing));

            return;
        }

        $this->addPortable($missing);
    }

    public function down(): void
    {
        if (! $this->onMariaDb() && ! Schema::hasTable(self::TABLE)) {
            return;
        }

        $present = array_values(array_filter(
            array_keys(self::COLUMNS),
            fn (string $column): bool => RecordSchema::columnExists(self::TABLE, $column)
        ));

        if ($present === []) {
            return;
        }

        if ($this->onMariaDb()) {
            DB::statement($this->dropStatement($present));

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) use ($present) {
            $table->dropColumn($present);
        });
    }

    // ─── MariaDB / MySQL ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The one ALTER that adds the columns that are missing (a test reads it to prove it holds no JSON, no generated column and no TIMESTAMP).
     *
     * @param  list<string>  $columns
     */
    private function addStatement(array $columns): string
    {
        $clauses = array_map(fn (string $column): string => 'ADD COLUMN `' . $column . '` ' . self::COLUMNS[$column], $columns);

        return 'ALTER TABLE `' . self::TABLE . '` ' . implode(', ', $clauses);
    }

    /** @param list<string> $columns */
    private function dropStatement(array $columns): string
    {
        return 'ALTER TABLE `' . self::TABLE . '` ' . implode(', ', array_map(fn (string $column): string => 'DROP COLUMN `' . $column . '`', $columns));
    }

    // ─── sqlite: the PHPUnit database ────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param list<string> $columns */
    private function addPortable(array $columns): void
    {
        Schema::table(self::TABLE, function (Blueprint $table) use ($columns) {
            foreach ($columns as $column) {
                match ($column) {
                    'access_closed_at'   => $table->dateTime('access_closed_at')->nullable(),
                    'access_closed_by'   => $table->unsignedBigInteger('access_closed_by')->nullable(),
                    'login_closed_at'    => $table->dateTime('login_closed_at')->nullable(),
                    'login_closed_by'    => $table->unsignedBigInteger('login_closed_by')->nullable(),
                    'access_restored_at' => $table->dateTime('access_restored_at')->nullable(),
                    'access_before'      => $table->longText('access_before')->nullable(),
                };
            }
        });
    }

    private function onMariaDb(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
