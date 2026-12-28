<?php

use App\Support\ColumnExists;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Talent finish run, D6 (24 Dec 2026): the EMPLOYMENT TYPE a person was hired on (Full-Time, Part-Time, Internship, Contract ...).
 *
 *   tbluser.employment_type   VARCHAR(40) NULL   the employment type of the requisition the person was hired through; NULL for everybody who was not hired through an offer
 *
 * Why a new column: the Employee Directory has NO field for it (tbluser holds a job role id, a department, a manager, a shift and a centre, but no employment type; `occupation` is a legacy
 * free-text column nobody writes). The requisition says what the job is (`talent_job_postings.employment_type`), the offer is accepted, the person is created, and that fact stopped there. It is now
 * carried onto the person by `App\Services\Talent\HireTerms`, only for a NEW hire (an employee who already existed and was adopted is never changed).
 *
 * ADDITIVE AND NULLABLE: every person that exists keeps NULL and behaves exactly as before. No default, no index (nothing filters on it yet), no foreign key. Plain VARCHAR: no ENUM (the
 * requisition's own ENUM differs between hosts and a new word must never need an ALTER), no JSON, nothing MariaDB 10.1 lacks.
 *
 * Guards use App\Support\ColumnExists (SHOW COLUMNS on MySQL / MariaDB), never Schema::hasColumn(), which throws error 1054 on the live MariaDB 10.1 host. The column is added only when it is not
 * there, so a host that already has it is safe and running the file twice changes nothing. down() drops only that column, and only when it is there.
 *
 * `tbluser` is a wide table: the ALTER copies it once on MariaDB 10.1 (a few hundred to a few thousand rows per organisation). Read `SHOW COLUMNS FROM tbluser` on the host first; if a column of
 * this name already exists (a different type, say) the file leaves it alone and the lead must look.
 *
 *   php artisan migrate --path=database/migrations/2027_01_29_140000_add_employment_type_to_tbluser.php --pretend      (dry run, then on one host at a time)
 */
return new class extends Migration
{
    private const TABLE = 'tbluser';

    private const COLUMN = 'employment_type';

    public function up(): void
    {
        if ($this->skipMissingTable() || ColumnExists::has(self::TABLE, self::COLUMN)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->string(self::COLUMN, 40)->nullable();
        });
    }

    public function down(): void
    {
        if ($this->skipMissingTable() || ! ColumnExists::has(self::TABLE, self::COLUMN)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropColumn(self::COLUMN);
        });
    }

    /** The sqlite of PHPUnit builds the tables a test needs; a test without this one has nothing to add to. MariaDB never skips (a missing tbluser must fail loudly). */
    private function skipMissingTable(): bool
    {
        return ! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && ! Schema::hasTable(self::TABLE);
    }
};
