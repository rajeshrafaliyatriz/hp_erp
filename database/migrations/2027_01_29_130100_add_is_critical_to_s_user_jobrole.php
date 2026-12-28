<?php

use App\Support\ColumnExists;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Talent finish run, D5 (24 Dec 2026): a CRITICAL ROLE flag on the organisation's job roles.
 *
 *   s_user_jobrole.is_critical   TINYINT UNSIGNED NULL DEFAULT 0   1 = HR marked this role critical (succession planning); 0 or NULL = not critical
 *
 * What reads it: the "Add successor" role list of Internal Mobility (`MobilityOverviewController::filters`, key `critical_jobroles`) offers ONLY the flagged roles once at least one role of the
 * organisation is flagged, and every role as before while none is. HR sets or clears the flag with `PUT /api/mobility/jobroles/{id}/critical` (`MobilitySuccessionController::setCritical`).
 *
 * ADDITIVE: one nullable column with a default of 0, so every role that exists reads "not critical", exactly as before. No index (the list is read per organisation and a role table is small), no
 * foreign key, nothing MariaDB 10.1 lacks. A host that does not have the column yet answers as it always did: the back end reads and writes the flag only where the column exists.
 *
 * Guards use App\Support\ColumnExists (SHOW COLUMNS on MySQL / MariaDB), never Schema::hasColumn(), which throws error 1054 on the live MariaDB 10.1 host. The column is added only when it is not
 * there, so running the file twice (or on a host that already has it) changes nothing. down() drops only that column, and only when it is there (the flags HR set are lost with it).
 *
 * On MariaDB a missing `s_user_jobrole` is NOT skipped: the check fails loudly. Only the sqlite test database, which builds its own tables, skips a missing table.
 *
 *   php artisan migrate --path=database/migrations/2027_01_29_130100_add_is_critical_to_s_user_jobrole.php --pretend      (dry run, then on one host at a time)
 */
return new class extends Migration
{
    private const TABLE = 's_user_jobrole';

    private const COLUMN = 'is_critical';

    public function up(): void
    {
        if ($this->skipMissingTable() || ColumnExists::has(self::TABLE, self::COLUMN)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unsignedTinyInteger(self::COLUMN)->nullable()->default(0);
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

    /** The sqlite of PHPUnit builds the tables a test needs; a test without this one has nothing to add to. MariaDB never skips. */
    private function skipMissingTable(): bool
    {
        return ! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && ! Schema::hasTable(self::TABLE);
    }
};
