<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Platform Services > Master Setup: the STAMP of a leave decision (docs/platform-services/master-setup/PLAN-APPROVED-2026-12-21.md, Part 4.2).
 *
 * When a leave request is decided under an engine organisation's policy, the decision is stamped with the policy version it was made under and how it was paid: so many hundredths of a day
 * paid, so many unpaid (loss of pay). Reading the stamp back never needs the policy to be replayed, so a later change of policy can never change what an old decision was. One stamp per
 * request: `hrms_emp_leaves` itself is not altered (no ALTER on a table other modules own).
 *
 * Shape decisions, all from docs/agentic-crm/DB-RULES.md:
 *   - `sub_institute_id` BIGINT UNSIGNED NOT NULL, the first column of the unique index.
 *   - No foreign keys (loose pointers to `hrms_emp_leaves` and `g2g_ms_policy_version`), no JSON column (live is MariaDB 10.1.48).
 *   - DATETIME written explicitly, never `TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP`.
 *
 * Additive and re-runnable (guarded). A new table: `down()` drops only what `up()` created.
 *
 *   php artisan migrate --path=database/migrations/2027_01_22_100300_create_g2g_ms_leave_stamp_table.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_22_100300_create_g2g_ms_leave_stamp_table.php   (only after the owner's go and a zz_probe_ rehearsal)
 */
return new class extends Migration
{
    private const TABLE = 'g2g_ms_leave_stamp';

    public function up(): void
    {
        if ($this->tableExists(self::TABLE)) {
            return;
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('CREATE TABLE `' . self::TABLE . '` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                `leave_id` BIGINT UNSIGNED NOT NULL,
                `policy_version_id` BIGINT UNSIGNED NULL,
                `paid_hundredths` INT NOT NULL,
                `lop_hundredths` INT NOT NULL,
                `created_at` DATETIME NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_ms_leave_stamp` (`sub_institute_id`, `leave_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

            return;
        }

        // sqlite: the PHPUnit database.
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('leave_id');
            $table->unsignedBigInteger('policy_version_id')->nullable();
            $table->integer('paid_hundredths');
            $table->integer('lop_hundredths');
            $table->dateTime('created_at')->nullable();
            $table->unique(['sub_institute_id', 'leave_id'], 'uq_ms_leave_stamp');
        });
    }

    public function down(): void
    {
        if ($this->tableExists(self::TABLE)) {
            Schema::drop(self::TABLE);
        }
    }

    /** information_schema directly: Schema::hasTable() throws on live's MariaDB 10.1. sqlite (the PHPUnit database) has no information_schema. */
    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
};
