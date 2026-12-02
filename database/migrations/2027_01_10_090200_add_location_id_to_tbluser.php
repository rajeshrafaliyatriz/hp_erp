<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AN EMPLOYEE'S CENTER.
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_090200_add_location_id_to_tbluser.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_10_090200_add_location_id_to_tbluser.php
 *
 * `tbluser.location_id` = the center (org_locations.id) the person works at. NULL for everyone today (existing employees stay unassigned until an admin assigns
 * them; nothing existing changes). The rule "if the department has a center, the employee's center is the same" is enforced in code, never here: MariaDB 10.1
 * ignores CHECK and tbluser already carries about 260 inbound foreign keys, so no FK either. See docs/organization-structure/PLAN.md.
 *
 * IMPORTANT for the legacy writers: `tbluserController` and the user import copy ANY request key that is a tbluser column, so this column must be added to their
 * NEVER_WRITABLE lists in the same release (plan step 4).
 *
 * Additive, nullable, guarded and repeatable. tbluser holds about 420 rows, so the table copy is instant.
 */
return new class extends Migration
{
    private const TABLE = 'tbluser';

    private const INDEX = 'tbluser_location_idx';

    public function up(): void
    {
        if ($this->columnExists()) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement('ALTER TABLE `' . self::TABLE . '` ADD COLUMN `location_id` BIGINT UNSIGNED NULL, ADD KEY `' . self::INDEX . '` (`sub_institute_id`, `location_id`)');

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unsignedBigInteger('location_id')->nullable();
            Schema::hasColumn(self::TABLE, 'sub_institute_id')
                ? $table->index(['sub_institute_id', 'location_id'], self::INDEX)
                : $table->index('location_id', self::INDEX);
        });
    }

    public function down(): void
    {
        if (! $this->columnExists()) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement('ALTER TABLE `' . self::TABLE . '` DROP INDEX `' . self::INDEX . '`, DROP COLUMN `location_id`');

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
            $table->dropColumn('location_id');
        });
    }

    private function isMariaDb(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function columnExists(): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasColumn(self::TABLE, 'location_id');
        }

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [self::TABLE, 'location_id']
        ));
    }
};
