<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * THE MARKER THAT SAYS "THIS ROW IS A GROUP DELEGATE".
 *
 *   php artisan migrate --path=database/migrations/2026_12_31_090100_add_group_home_user_id_to_tbluser.php
 *   php artisan migrate --database=live --path=database/migrations/2026_12_31_090100_add_group_home_user_id_to_tbluser.php
 *
 * A group admin enters a branch as a DELEGATE: an ordinary `tbluser` row inside that branch, on the branch's own administrator profile, so every one of the
 * 224 controllers that read the tenant from the token owner keeps working untouched. This column is what makes such a row recognisable. NULL for every real
 * person (every row that exists today); for a delegate it is the id of the group admin's own (home) user.
 *
 * WHY A MARKER AND NOT JUST `status = 0`
 * A delegate is stored with status = 0 so the canonical headcount, leave and 2FA-coverage readers already skip it. But status = 0 alone is not a contract:
 * PersonalAccessTokenResolver accepts such a token only because its status check sits after a `return` and is never reached, IntelligenceIdentity refuses it,
 * and the employee directory lists it. Each of those has to be able to say "this is a delegate, treat it deliberately", and that is this column.
 *
 * Additive and guarded; no foreign key (tbluser already carries 260 inbound FKs); re-running is a no-op. tbluser is small enough (about 400 rows on live)
 * that MariaDB 10.1 rebuilding it for the new column is instant.
 */
return new class extends Migration
{
    private const INDEX = 'tbluser_group_home_user_idx';

    public function up(): void
    {
        if ($this->columnExists()) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement('ALTER TABLE `tbluser` ADD COLUMN `group_home_user_id` BIGINT UNSIGNED NULL, ADD KEY `' . self::INDEX . '` (`group_home_user_id`)');

            return;
        }

        Schema::table('tbluser', function (Blueprint $table) {
            $table->unsignedBigInteger('group_home_user_id')->nullable()->index(self::INDEX);
        });
    }

    public function down(): void
    {
        if (! $this->columnExists()) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement('ALTER TABLE `tbluser` DROP INDEX `' . self::INDEX . '`, DROP COLUMN `group_home_user_id`');

            return;
        }

        Schema::table('tbluser', function (Blueprint $table) {
            $table->dropColumn('group_home_user_id');
        });
    }

    private function isMariaDb(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function columnExists(): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasColumn('tbluser', 'group_home_user_id');
        }

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            ['tbluser', 'group_home_user_id']
        ));
    }
};
