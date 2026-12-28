<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recruitment > Candidate assessments: THE TWO INTEGRITY HINTS OF A SITTING (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b). While a candidate sits a test the page tells the server when it
 * lost focus ("left the page") and when something was pasted into an answer; the server adds to two counters on the sitting, and HR reads them beside the result. A hint is NEVER a verdict: nothing
 * is failed, held back or lowered because of a count (AssessmentIntegrity).
 *
 * ONE TABLE, ONE ALTER, nothing else:
 *
 *   talent_candidate_assessments   (a row = one SITTING)
 *     focus_losses   SMALLINT UNSIGNED NOT NULL DEFAULT 0   how many times the candidate's page lost focus while the test was running; the code never lets it pass 999
 *     pastes         SMALLINT UNSIGNED NOT NULL DEFAULT 0   how many times something was pasted into an answer; the same limit
 *
 * Every sitting that exists today reads 0 and 0 ("nothing recorded"): the columns are added with their default, no row is rewritten by a statement of mine and no data is written. The deadline of a
 * timed test (`deadline_at`) and the limit frozen on the sitting (`time_limit_minutes`) are NOT here: the rounds migration `2027_02_04_100000_add_rounds_to_talent_assessments` made them.
 *
 * ADDITIVE AND RE-RUNNABLE. Live is MariaDB 10.1.48: plain types only (no JSON column, no generated column, no CTE, no window function), no foreign key, no index (nothing reads a sitting by its counters),
 * names far under 64 characters. Every column is probed first (information_schema through RecordSchema; sqlite for the PHPUnit database), so a second run changes nothing, and a host that already has
 * one of the two gets the other. `down()` drops exactly what `up()` can add.
 *
 * Code that reads or writes the counters tolerates their absence (App\Services\Talent\RoundSchema::integrity): until this file has run nothing is counted, the candidate's page and the signal route
 * answer as ever, and HR's screens show zeros. The application can be deployed before or after this file.
 *
 *   php artisan migrate --path=database/migrations/2027_02_04_130000_add_assessment_integrity.php --pretend
 *   (only the lead applies it, after the owner's go and a zz_probe_ rehearsal of the ALTER; a builder never runs it against a real database)
 *
 * WHAT THE LEAD READS FROM THE LIVE DATABASE BEFORE APPLYING:
 *   SHOW CREATE TABLE talent_candidate_assessments;     -- neither `focus_losses` nor `pastes` is there
 *   SELECT COUNT(*) FROM talent_candidate_assessments;  -- expected 0 rows on live (26 Dec): MariaDB 10.1 rebuilds the table for an ADD COLUMN, which costs nothing on an empty one
 */
return new class extends Migration
{
    private const SITTINGS = 'talent_candidate_assessments';

    /** column => the MariaDB definition (the sqlite twin is in addPortable()). */
    private const COLUMNS = [
        'focus_losses' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0',
        'pastes' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0',
    ];

    public function up(): void
    {
        if (! $this->tableThere()) {
            return;
        }

        $missing = array_values(array_filter(array_keys(self::COLUMNS), fn (string $column): bool => ! RecordSchema::columnExists(self::SITTINGS, $column)));

        if ($missing === []) {
            return;
        }

        if ($this->onMariaDb()) {
            DB::statement($this->addStatement($missing));

            return;
        }

        $this->addPortable($missing);
    }

    public function down(): void
    {
        if (! $this->tableThere()) {
            return;
        }

        $present = array_values(array_filter(array_keys(self::COLUMNS), fn (string $column): bool => RecordSchema::columnExists(self::SITTINGS, $column)));

        if ($present === []) {
            return;
        }

        if ($this->onMariaDb()) {
            DB::statement($this->dropStatement($present));

            return;
        }

        Schema::table(self::SITTINGS, fn (Blueprint $table) => $table->dropColumn($present));
    }

    /**
     * The ONE ALTER: the missing columns (a test reads it to prove it holds no JSON, no generated column and no TIMESTAMP).
     *
     * @param  list<string>  $columns
     */
    private function addStatement(array $columns): string
    {
        $clauses = array_map(fn (string $column): string => 'ADD COLUMN `' . $column . '` ' . self::COLUMNS[$column], $columns);

        return 'ALTER TABLE `' . self::SITTINGS . '` ' . implode(', ', $clauses);
    }

    /** @param list<string> $columns */
    private function dropStatement(array $columns): string
    {
        $clauses = array_map(fn (string $column): string => 'DROP COLUMN `' . $column . '`', $columns);

        return 'ALTER TABLE `' . self::SITTINGS . '` ' . implode(', ', $clauses);
    }

    /** @param list<string> $columns */
    private function addPortable(array $columns): void
    {
        Schema::table(self::SITTINGS, function (Blueprint $table) use ($columns) {
            foreach ($columns as $column) {
                match ($column) {
                    'focus_losses' => $table->unsignedSmallInteger('focus_losses')->default(0),
                    'pastes' => $table->unsignedSmallInteger('pastes')->default(0),
                };
            }
        });
    }

    /** MariaDB: the table is a legacy table that exists on every host. sqlite (PHPUnit): a test that has not built it has nothing to change. */
    private function tableThere(): bool
    {
        return $this->onMariaDb() || Schema::hasTable(self::SITTINGS);
    }

    private function onMariaDb(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
