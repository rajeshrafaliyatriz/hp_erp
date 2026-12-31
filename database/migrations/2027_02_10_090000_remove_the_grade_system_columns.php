<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The grade system is removed (S1, 30 Dec 2026, at the owner's word: "grade ne kadhi j nakh ... dead code ane dead table nai rakhvu"). This file takes out the columns that existed only for it:
 *
 *   talent_job_postings.designation_id, grade_id          the codes of a step of the organisation's ladder a requisition was for (2027_01_29_130000); 0 rows held one on live and on dev
 *   s_mobility_jobs.grade                                 the grade typed on an internal job (NOT NULL, no default); 1 row on live (organisation 3, "G5")
 *   s_mobility_promotions.current_grade, proposed_grade   the grade a promotion moved from and to; 0 rows
 *   s_performance_appraisals.current_grade, proposed_grade  the same on an appraisal; 5 rows on live (organisations 1 and 3)
 *   talent_internal_jobs.grade, talent_succession_plans.grade  nothing reads or writes them; 0 rows
 *   org_designation.level                                 the words of a person's grade (the legacy table's own `level`, NOT NULL, which the grade system reused); 43 rows on live, all of organisation 2:
 *                                                         38 say the word NULL and 5 hold org-chart texts ("Board of Director", "Apex Authority" ...)
 *
 * NO DATA IS LOST WITHOUT A COPY: `Docs/week-2026-12-28/_evidence/S1/tools/grade-removal-data.php backup` writes every value in these columns, with the id of its row, before this runs.
 * Not a table is dropped: every table here is alive; only the grade columns go. No index exists on any of them (checked on both hosts), so nothing else is dropped with them.
 *
 * ORDER ON A HOST THAT RUNS THE CODE OF THE LIVE SITE: the old code reads and writes these columns. Run this file only after the code that no longer touches them is deployed. A host that
 * runs the new code can run it at once.
 *
 * Guarded and repeatable: a column is dropped only when it is there (information_schema, bound: the form DB-RULES.md verified on MariaDB 10.1 and 10.11), a table that is missing is skipped,
 * and running it twice changes nothing. `down()` gives the columns back EMPTY (the shape, not the values); the values are in the backup.
 *
 * A dry run cannot read the schema (under `--pretend` every read answers nothing), so it shows every statement the file would send, whatever the host holds:
 *
 *   php artisan migrate --path=database/migrations/2027_02_10_090000_remove_the_grade_system_columns.php --pretend      (the statements, then one host at a time)
 */
return new class extends Migration
{
    /** @var array<string, array<string, array{0: int, 1: bool}>> table => column => [length, NOT NULL]: what `down()` gives back */
    private const COLUMNS = [
        'talent_job_postings'      => ['designation_id' => [30, false], 'grade_id' => [30, false]],
        's_mobility_jobs'          => ['grade' => [50, true]],
        's_mobility_promotions'    => ['current_grade' => [50, false], 'proposed_grade' => [50, false]],
        's_performance_appraisals' => ['current_grade' => [60, false], 'proposed_grade' => [60, false]],
        'talent_internal_jobs'     => ['grade' => [40, false]],
        'talent_succession_plans'  => ['grade' => [40, false]],
        'org_designation'          => ['level' => [191, true]],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            if (! $this->hasTable($table)) {
                continue;
            }

            $present = $this->pretending()
                ? array_keys($columns)
                : array_values(array_filter(array_keys($columns), fn (string $column) => $this->hasColumn($table, $column)));
            if ($present === []) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($present) {
                $blueprint->dropColumn($present);
            });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            if (! $this->hasTable($table)) {
                continue;
            }

            $missing = $this->pretending()
                ? $columns
                : array_filter($columns, fn (array $shape, string $column) => ! $this->hasColumn($table, $column), ARRAY_FILTER_USE_BOTH);
            if ($missing === []) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($missing) {
                foreach ($missing as $column => [$length, $notNull]) {
                    $notNull ? $blueprint->string($column, $length)->default('') : $blueprint->string($column, $length)->nullable();
                }
            });
        }
    }

    /** A dry run (`--pretend`) reads nothing: it takes every table to be there, every column to be there for `up()` and to be missing for `down()`, so it shows every statement. */
    private function pretending(): bool
    {
        return DB::connection()->pretending();
    }

    private function hasTable(string $table): bool
    {
        return $this->pretending() || Schema::hasTable($table);
    }

    /** information_schema, bound: the form Docs/agentic-crm/DB-RULES.md verified on MariaDB 10.1 (live) and 10.11 (dev); the schema builder on the sqlite test database. */
    private function hasColumn(string $table, string $column): bool
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return DB::selectOne('SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column])->c > 0;
        }

        return Schema::hasColumn($table, $column);
    }
};
