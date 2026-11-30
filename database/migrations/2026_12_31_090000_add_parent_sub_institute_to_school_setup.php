<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * THE PARENT LINK OF A BRANCH.
 *
 *   php artisan migrate --path=database/migrations/2026_12_31_090000_add_parent_sub_institute_to_school_setup.php
 *   php artisan migrate --database=live --path=database/migrations/2026_12_31_090000_add_parent_sub_institute_to_school_setup.php
 *
 * `school_setup.id` is the tenant (`sub_institute_id`). A group of institutes is a PARENT tenant plus branches that point at it, so the only thing the
 * schema needs is one nullable pointer on the branch: NULL = a top-level institute (every row that exists today), a value = "I am a branch of that parent".
 *
 * `tblclient` is deliberately not reused. It is created 1:1 per tenant by TenantProvisioner as a billing link (17 clients / 15 schools on dev, 16 / 14 on
 * live, no client owns two schools on either), and `tbluser.client_id` is set for only about half of the active users, so it cannot answer "who is in this group".
 *
 * DEPTH IS TWO AND IS ENFORCED IN CODE (App\Services\Group\GroupAccess). Live is MariaDB 10.1, which parses and ignores CHECK constraints, so a database rule
 * would give a false sense of safety. No foreign key: school_setup has 96 inbound FKs already and a pointer to a row that no longer exists resolves to "not a
 * branch", which is the safe answer.
 *
 * Additive and guarded: every existing row keeps NULL, nothing reads this column until the group feature does, re-running is a no-op.
 */
return new class extends Migration
{
    private const INDEX = 'school_setup_parent_sub_institute_idx';

    public function up(): void
    {
        if ($this->columnExists()) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement('ALTER TABLE `school_setup` ADD COLUMN `parent_sub_institute_id` BIGINT UNSIGNED NULL, ADD KEY `' . self::INDEX . '` (`parent_sub_institute_id`)');

            return;
        }

        Schema::table('school_setup', function (Blueprint $table) {
            $table->unsignedBigInteger('parent_sub_institute_id')->nullable()->index(self::INDEX);
        });
    }

    public function down(): void
    {
        if (! $this->columnExists()) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement('ALTER TABLE `school_setup` DROP INDEX `' . self::INDEX . '`, DROP COLUMN `parent_sub_institute_id`');

            return;
        }

        Schema::table('school_setup', function (Blueprint $table) {
            $table->dropColumn('parent_sub_institute_id');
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
            return Schema::hasColumn('school_setup', 'parent_sub_institute_id');
        }

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            ['school_setup', 'parent_sub_institute_id']
        ));
    }
};
