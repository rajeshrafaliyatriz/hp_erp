<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recruitment > Interviews: THE SCORECARD HAS AN AUTHOR AND AN INTERVIEW, and an interview says how it is held (Talent interviewer programme, wave 2, 26 Dec 2026, slice S4; plan, ledger row 4).
 *
 *   talent_evaluation_form (the existing feedback table, one row per interviewer per interview from now on)
 *     interview_id     BIGINT UNSIGNED NULL  the interview (a loose pointer to talent_interview_schedules; KEY tef_interview_idx). NULL on every row that exists today.
 *     participant_id   BIGINT UNSIGNED NULL  the person who wrote it: a row of talent_interview_interviewers (UNIQUE tef_participant_uq: one scorecard per person per interview, and a second
 *                                            INSERT of the same person is refused by the database, which is what makes a double submit safe). The 124 rows of live keep NULL, and a unique
 *                                            index lets NULLs repeat. A row with no participant reads "author not recorded" and never counts as a submitted scorecard.
 *     entered_by       BIGINT UNSIGNED NULL  the tbluser id of a person who typed it for the author (HR on behalf); NULL when the author wrote it.
 *     submitted_at     DATETIME NULL         THE truth about submission (the legacy `status` ENUM is not).
 *     edited_at        DATETIME NULL         set when the author amends it inside the amend window (the screen says "Edited").
 *   talent_interview_schedules
 *     mode             VARCHAR(16) NULL      'in_person' | 'video' | 'phone'.
 *     meeting_link     VARCHAR(500) NULL     an http(s) address. `location` is VARCHAR(50) on live, so a video link was cut in half; this is where it goes now.
 *     instructions     TEXT NULL             what HR tells the panel (shown to interviewers). `additional_notes` stays HR's own and is never shown to an interviewer.
 *
 * LIVE FACTS THIS FILE RESPECTS (read-only on 26 Dec 2026): `talent_evaluation_form` has a stray column literally called `Column 11` and only a PRIMARY KEY, its `id` is int(11), and its text columns are
 * mediumtext (so the four recommendation words `strong_no | no | yes | strong_yes` need no ALTER). Nothing here selects, moves or renames any existing column and nothing is added AFTER one.
 *
 * ONE ALTER PER TABLE. Every missing object (column and index) of a table is added by ONE statement, so a host is never left with half of them, and each object is probed first (information_schema
 * through RecordSchema; sqlite for the PHPUnit database), so a second run changes nothing. Plain types only (live is MariaDB 10.1.48: no JSON column, no generated column, no CTE), no foreign key, DATETIME
 * (never TIMESTAMP), the string columns say their character set, every key name is under 64 characters. No data is written. `down()` drops exactly the objects `up()` can add.
 *
 * Code that reads or writes any of them tolerates their absence (RecordSchema::hasColumn), so the application can be deployed before this file runs: the HR Interviews tab and the old
 * POST /evaluation path then work exactly as they did.
 *
 *   php artisan migrate --path=database/migrations/2027_02_04_120000_add_scorecard_and_meeting_columns.php --pretend
 *   (only the lead applies it, after the owner's go and a zz_probe_ rehearsal; a builder never runs it against a real database)
 *
 * WHAT THE LEAD READS FROM THE LIVE DATABASE BEFORE APPLYING:
 *   SHOW COLUMNS FROM talent_evaluation_form;        -- id int(11); `Column 11` present; none of the five new columns; recommendation is mediumtext
 *   SHOW INDEX FROM talent_evaluation_form;          -- only PRIMARY
 *   SHOW COLUMNS FROM talent_interview_schedules;    -- mode / meeting_link / instructions absent (they are skipped when present)
 */
return new class extends Migration
{
    private const SCORECARDS = 'talent_evaluation_form';

    private const SCHEDULES = 'talent_interview_schedules';

    /** column => the MariaDB definition (the sqlite twin is in addPortable()). */
    private const SCORECARD_COLUMNS = [
        'interview_id' => 'BIGINT UNSIGNED NULL DEFAULT NULL',
        'participant_id' => 'BIGINT UNSIGNED NULL DEFAULT NULL',
        'entered_by' => 'BIGINT UNSIGNED NULL DEFAULT NULL',
        'submitted_at' => 'DATETIME NULL DEFAULT NULL',
        'edited_at' => 'DATETIME NULL DEFAULT NULL',
    ];

    /** index name => [the MariaDB clause, the column it is on]. */
    private const SCORECARD_INDEXES = [
        'tef_interview_idx' => ['KEY `tef_interview_idx` (`interview_id`)', 'interview_id'],
        'tef_participant_uq' => ['UNIQUE KEY `tef_participant_uq` (`participant_id`)', 'participant_id'],
    ];

    private const SCHEDULE_COLUMNS = [
        'mode' => 'VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
        'meeting_link' => 'VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
        'instructions' => 'TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL',
    ];

    public function up(): void
    {
        $raw = $this->onMariaDb();

        foreach ([self::SCORECARDS, self::SCHEDULES] as $table) {
            // sqlite (PHPUnit): a test that has no such table has nothing to add to. MariaDB: both are legacy tables that exist on every host.
            if (! $raw && ! Schema::hasTable($table)) {
                continue;
            }

            $missingColumns = $this->missingColumns($table);
            $missingIndexes = $this->missingIndexes($table, $missingColumns);

            if ($missingColumns === [] && $missingIndexes === []) {
                continue;
            }

            if ($raw) {
                DB::statement($this->addStatement($table, $missingColumns, $missingIndexes));
            } else {
                $this->addPortable($table, $missingColumns, $missingIndexes);
            }
        }
    }

    public function down(): void
    {
        $raw = $this->onMariaDb();

        foreach ([self::SCORECARDS, self::SCHEDULES] as $table) {
            if (! $raw && ! Schema::hasTable($table)) {
                continue;
            }

            $presentIndexes = $table === self::SCORECARDS
                ? array_values(array_filter(array_keys(self::SCORECARD_INDEXES), fn (string $name): bool => RecordSchema::indexExists($table, $name)))
                : [];
            $presentColumns = array_values(array_filter(
                array_keys($table === self::SCORECARDS ? self::SCORECARD_COLUMNS : self::SCHEDULE_COLUMNS),
                fn (string $column): bool => RecordSchema::columnExists($table, $column)
            ));

            if ($presentColumns === [] && $presentIndexes === []) {
                continue;
            }

            if ($raw) {
                $clauses = array_merge(
                    array_map(fn (string $name): string => 'DROP INDEX `' . $name . '`', $presentIndexes),
                    array_map(fn (string $column): string => 'DROP COLUMN `' . $column . '`', $presentColumns)
                );
                DB::statement('ALTER TABLE `' . $table . '` ' . implode(', ', $clauses));

                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($presentIndexes, $presentColumns) {
                foreach ($presentIndexes as $name) {
                    str_ends_with($name, '_uq') ? $blueprint->dropUnique($name) : $blueprint->dropIndex($name);
                }
            });
            if ($presentColumns !== []) {
                Schema::table($table, function (Blueprint $blueprint) use ($presentColumns) {
                    $blueprint->dropColumn($presentColumns);
                });
            }
        }
    }

    /** @return list<string> */
    private function missingColumns(string $table): array
    {
        $wanted = array_keys($table === self::SCORECARDS ? self::SCORECARD_COLUMNS : self::SCHEDULE_COLUMNS);

        return array_values(array_filter($wanted, fn (string $column): bool => ! RecordSchema::columnExists($table, $column)));
    }

    /**
     * The indexes of the table that are not there yet. An index whose column is being added now is missing for certain (the table cannot have an index on a column it does not have).
     *
     * @param  list<string>  $missingColumns
     * @return list<string>
     */
    private function missingIndexes(string $table, array $missingColumns): array
    {
        if ($table !== self::SCORECARDS) {
            return [];
        }

        return array_values(array_filter(
            array_keys(self::SCORECARD_INDEXES),
            fn (string $name): bool => in_array(self::SCORECARD_INDEXES[$name][1], $missingColumns, true) || ! RecordSchema::indexExists($table, $name)
        ));
    }

    // ─── MariaDB / MySQL ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The one ALTER that adds what is missing of a table (a test reads it to prove it holds no JSON, no generated column, no TIMESTAMP, no FOREIGN KEY and no AFTER).
     *
     * @param  list<string>  $columns
     * @param  list<string>  $indexes
     */
    private function addStatement(string $table, array $columns, array $indexes): string
    {
        $definitions = $table === self::SCORECARDS ? self::SCORECARD_COLUMNS : self::SCHEDULE_COLUMNS;
        $clauses = array_map(fn (string $column): string => 'ADD COLUMN `' . $column . '` ' . $definitions[$column], $columns);

        foreach ($indexes as $name) {
            $clauses[] = 'ADD ' . self::SCORECARD_INDEXES[$name][0];
        }

        return 'ALTER TABLE `' . $table . '` ' . implode(', ', $clauses);
    }

    // ─── sqlite: the PHPUnit database ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $indexes
     */
    private function addPortable(string $table, array $columns, array $indexes): void
    {
        Schema::table($table, function (Blueprint $blueprint) use ($table, $columns, $indexes) {
            foreach ($columns as $column) {
                match ($column) {
                    'interview_id', 'participant_id', 'entered_by' => $blueprint->unsignedBigInteger($column)->nullable(),
                    'submitted_at', 'edited_at' => $blueprint->dateTime($column)->nullable(),
                    'mode' => $blueprint->string('mode', 16)->nullable(),
                    'meeting_link' => $blueprint->string('meeting_link', 500)->nullable(),
                    'instructions' => $blueprint->text('instructions')->nullable(),
                };
            }

            if ($table === self::SCORECARDS) {
                foreach ($indexes as $name) {
                    $column = self::SCORECARD_INDEXES[$name][1];
                    str_ends_with($name, '_uq') ? $blueprint->unique($column, $name) : $blueprint->index($column, $name);
                }
            }
        });
    }

    private function onMariaDb(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
