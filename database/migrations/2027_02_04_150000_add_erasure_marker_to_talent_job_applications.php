<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recruitment: the ERASURE MARKER of a candidate's application (Talent interviewer programme, wave 4, 26 Dec 2026, slice S8b).
 *
 * ONE column on `talent_job_applications`, nothing else:
 *
 *   erased_at  DATETIME NULL   when `php artisan talent:candidate-erase` (or `talent:candidate-retention`) emptied this application's personal fields; NULL = never erased.
 *
 * WHY A MARKER. The erasure keeps the row: the posting, the dates and the status stay, so the funnel counts and the dashboards stay right ("12 applied, 3 interviewed"). What goes is the
 * person: the name, the contact details, the profile, the resume file, the typed answers of the tests and the free text of the scorecards. The marker is how the commands know an application
 * was already erased (a second run does nothing), how the retention command leaves it out, and how a screen can tell "Erased" from a candidate who really has no name. It is not in the model's
 * `$fillable`: only App\Services\Talent\CandidateEraser writes it.
 *
 * ADDITIVE AND RE-RUNNABLE. Live is MariaDB 10.1.48: a plain DATETIME (not a TIMESTAMP, whose implicit ON UPDATE MariaDB 10.1 would rewrite), no index, no foreign key, no JSON, one ALTER. The
 * column is probed first (information_schema through RecordSchema; sqlite for the PHPUnit database), so a second run changes nothing. No data is written. `down()` drops exactly the column
 * `up()` can add.
 *
 * The code that reads or writes it tolerates its absence (CandidateEraser::available()): until this file has run, `talent:candidate-erase` and `talent:candidate-retention` refuse with one
 * plain sentence and change nothing, and every screen works as before. So the application can be deployed before or after it.
 *
 *   php artisan migrate --path=database/migrations/2027_02_04_150000_add_erasure_marker_to_talent_job_applications.php --pretend
 *   (only the lead applies it, after the owner's go and a zz_probe_ rehearsal; a builder never runs it against a real database)
 *
 * WHAT THE LEAD READS FROM THE LIVE DATABASE BEFORE APPLYING:
 *   SHOW COLUMNS FROM talent_job_applications;   -- `erased_at` must not be there (it is skipped when present)
 */
return new class extends Migration
{
    private const TABLE = 'talent_job_applications';

    /** column => the MariaDB definition (the sqlite twin is in addPortable()). */
    private const COLUMNS = [
        'erased_at' => 'DATETIME NULL DEFAULT NULL',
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
                    'erased_at' => $table->dateTime('erased_at')->nullable(),
                };
            }
        });
    }

    private function onMariaDb(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
