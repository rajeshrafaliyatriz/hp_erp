<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recruitment: the SHORTLIST DECISION of a candidate (Talent interviewer programme, wave 1, 26 Dec 2026, slice S1).
 *
 * Five columns on `talent_job_applications`, nothing else. The decision a person takes AFTER the tests: move the candidate to interview, hold them, or do not move them forward. It is NOT the
 * board's place (that stays `status`), it is NOT one test's pass or fail (`talent_candidate_assessments.qualified`), and it never rejects anybody (Reject stays on the board).
 *
 *   shortlist_verdict  VARCHAR(16) NULL   'advance' | 'hold' | 'decline'; NULL = no decision yet (pending). A word, not an ENUM: a fourth word later is a code change, not an ALTER.
 *   shortlist_source   VARCHAR(8) NULL    'person' | 'rule' (a later slice lets the tests' own rule write 'advance'); NULL while there is no decision.
 *   shortlist_by       BIGINT UNSIGNED NULL  `tbluser.id` of the person who decided (a loose pointer, no foreign key); NULL for the rule.
 *   shortlist_at       DATETIME NULL      when it was decided (DATETIME, not TIMESTAMP: a TIMESTAMP column would be rewritten by MariaDB 10.1's implicit ON UPDATE).
 *   shortlist_reason   VARCHAR(500) NULL  the reason the person wrote, if any.
 *
 * The history of a decision (every change, who, when, from what to what) is the audit ledger's, written by App\Services\Talent\ShortlistVerdict: no table is made here. The columns are not in
 * the model's `$fillable`, so no mass assignment can write them; only ShortlistVerdict does.
 *
 * ADDITIVE AND RE-RUNNABLE. Live is MariaDB 10.1.48: plain types only (no JSON column, no generated column, no CTE), no index (nothing queries by the decision yet), no foreign key, the string
 * columns say their character set and collation (utf8mb4 / utf8mb4_unicode_ci) so they are the same on every host, one ALTER TABLE adds every missing column so a host is never left with a
 * few of the five. Each column is probed first (information_schema through RecordSchema; sqlite for the PHPUnit database), so a second run changes nothing. No data is written. `down()`
 * drops exactly the columns `up()` can add.
 *
 * The code that reads or writes them tolerates their absence (ShortlistVerdict::available()): until this file has run the report answers `verdict: null` and the decision endpoint answers 409
 * "This needs a database update that has not been applied yet.". So the application can be deployed before or after it.
 *
 *   php artisan migrate --path=database/migrations/2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications.php --pretend
 *   (only the lead applies it, after the owner's go and a zz_probe_ rehearsal; a builder never runs it against a real database)
 *
 * WHAT THE LEAD READS FROM THE LIVE DATABASE BEFORE APPLYING:
 *   SHOW COLUMNS FROM talent_job_applications;   -- none of the five may be there (they are skipped when present)
 */
return new class extends Migration
{
    private const TABLE = 'talent_job_applications';

    /** column => the MariaDB definition (the sqlite twin is in addPortable()). */
    private const COLUMNS = [
        'shortlist_verdict' => 'VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
        'shortlist_source' => 'VARCHAR(8) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
        'shortlist_by' => 'BIGINT UNSIGNED NULL DEFAULT NULL',
        'shortlist_at' => 'DATETIME NULL DEFAULT NULL',
        'shortlist_reason' => 'VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
    ];

    public function up(): void
    {
        $raw = $this->onMariaDb();

        // sqlite (PHPUnit): a test that has no applications table has nothing to add to. MariaDB: the table is a legacy table that exists on every host.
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
                    'shortlist_verdict' => $table->string('shortlist_verdict', 16)->nullable(),
                    'shortlist_source' => $table->string('shortlist_source', 8)->nullable(),
                    'shortlist_by' => $table->unsignedBigInteger('shortlist_by')->nullable(),
                    'shortlist_at' => $table->dateTime('shortlist_at')->nullable(),
                    'shortlist_reason' => $table->string('shortlist_reason', 500)->nullable(),
                };
            }
        });
    }

    private function onMariaDb(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
