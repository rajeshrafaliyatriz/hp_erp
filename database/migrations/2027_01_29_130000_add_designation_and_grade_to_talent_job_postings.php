<?php

use App\Support\ColumnExists;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Talent finish run, D4 (24 Dec 2026): the DESIGNATION and the GRADE a requisition is for.
 *
 *   talent_job_postings.designation_id   VARCHAR(30) NULL   the CODE of a step of the organisation's own ladder (Master Setup > Designations and grades), the step whose designation the hire will hold
 *   talent_job_postings.grade_id         VARCHAR(30) NULL   the CODE of a step of that ladder, the step whose grade the hire will hold
 *
 * WHY A CODE AND NOT AN INTEGER. The contract says `designation_id` and `grade_id`, but Master Setup keeps no table of designations or grades: the ladder is one policy version
 * (`g2g_ms_policy_version`, area `org.grades`, payload `{grades: [{code, grade, designation}]}`) and a step is named by its server-made CODE, at most 30 characters, which never changes once saved
 * (`App\Services\People\DesignationGrades::MAX_CODE`). There is no integer to point at, so the columns keep the contract's names and hold the code. The back end re-checks every value against the
 * caller's own ladder when it is written (a plain 422) and turns it back into words when it is read.
 *
 * ADDITIVE AND NULLABLE: every posting that exists keeps NULL in both and behaves exactly as before. No default, no index (nothing filters on them), no foreign key (there is nothing to point at).
 * Plain VARCHAR: no JSON, no generated column, nothing MariaDB 10.1 lacks.
 *
 * Guards use App\Support\ColumnExists (SHOW COLUMNS on MySQL / MariaDB), never Schema::hasColumn(), which throws error 1054 on the live MariaDB 10.1 host. Each column is added only when it is not
 * there, so a host that already has one (or both) is safe, and running the file twice changes nothing. down() drops only the columns that are there.
 *
 * On MariaDB a missing `talent_job_postings` is NOT skipped: the check fails loudly (a silent skip would be recorded as run and never retried). Only the sqlite test database, which builds its own
 * tables, skips a missing table.
 *
 *   php artisan migrate --path=database/migrations/2027_01_29_130000_add_designation_and_grade_to_talent_job_postings.php --pretend      (dry run, then on one host at a time)
 */
return new class extends Migration
{
    private const TABLE = 'talent_job_postings';

    private const COLUMNS = ['designation_id', 'grade_id'];

    public function up(): void
    {
        if ($this->skipMissingTable()) {
            return;
        }

        $missing = array_values(array_filter(self::COLUMNS, fn (string $column) => ! ColumnExists::has(self::TABLE, $column)));
        if ($missing === []) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) use ($missing) {
            foreach ($missing as $column) {
                $table->string($column, 30)->nullable();
            }
        });
    }

    public function down(): void
    {
        if ($this->skipMissingTable()) {
            return;
        }

        $present = array_values(array_filter(self::COLUMNS, fn (string $column) => ColumnExists::has(self::TABLE, $column)));
        if ($present === []) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) use ($present) {
            $table->dropColumn($present);
        });
    }

    /** The sqlite of PHPUnit builds the tables a test needs; a test without this one has nothing to add to. MariaDB never skips. */
    private function skipMissingTable(): bool
    {
        return ! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && ! Schema::hasTable(self::TABLE);
    }
};
