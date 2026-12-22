<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A DEPARTMENT'S CENTER.
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_090100_add_location_id_to_hrms_departments.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_10_090100_add_location_id_to_hrms_departments.php
 *
 * `hrms_departments.location_id` = the center (org_locations.id) the department belongs to. NULL = an institute-wide department (every existing row keeps NULL, so
 * nothing existing changes). One department ROW per center: "Sales" in Adajan and "Sales" in Pal are two rows. See docs/organization-structure/PLAN.md.
 *
 * Additive, nullable, no foreign key (the table already carries many inbound FKs from LMS), guarded and repeatable. ADD COLUMN is a table copy on MariaDB 10.1; the
 * table holds about 1,250 rows, so it is instant.
 */
return new class extends Migration
{
    private const TABLE = 'hrms_departments';

    private const INDEX = 'hrms_departments_location_idx';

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

    /** information_schema on MariaDB (works on both hosts, DB-RULES.md); Schema::hasColumn elsewhere (sqlite has no information_schema). */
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
