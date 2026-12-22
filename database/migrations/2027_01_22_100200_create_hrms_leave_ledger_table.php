<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Platform Services > Master Setup: the leave LEDGER (docs/platform-services/master-setup/PLAN-APPROVED-2026-12-21.md, Part 4.2 and 4.4).
 *
 * What a leave engine keeps is small on purpose. A grant is a pure function of the policy versions (append-only) and the dates, so it is never stored; the engine recomputes it every time a
 * balance is read. Only the facts that are NOT a function of the policy are written here, one row each, and a row is never changed or removed:
 *   - `opening`  the balance a person starts the engine with (today's balance on the old screens), written once at turn-on;
 *   - `adjust`   a manual correction of the balance, positive or negative (reserved: written by code, no screen yet);
 *   - `encash`   days given up for pay (reserved for encashment: written by code, no screen yet).
 * `hundredths` is a signed whole number of hundredths of a day (21 days = 2100): no floating point is ever stored. `ref_key` makes a write repeatable: the same (organisation, person, leave type,
 * kind, ref_key) is the same fact, so writing it twice stores it once (turn-on uses `turn-on:YYYY-MM-DD`).
 *
 * Shape decisions, all from docs/agentic-crm/DB-RULES.md:
 *   - `sub_institute_id` BIGINT UNSIGNED NOT NULL and the first column of every index (a read for another organisation finds nothing).
 *   - No foreign keys (loose pointers to `tbluser`, `hrms_leave_types`, `g2g_ms_policy_version`), no JSON column (live is MariaDB 10.1.48).
 *   - DATETIME written explicitly, never `TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP` (live has explicit_defaults_for_timestamp = OFF).
 *   - The unique index is 8 + 8 + 8 + 12x4 + 64x4 = 328 bytes, under the 767-byte limit of live's Compact row format with utf8mb4.
 *
 * Additive and re-runnable (guarded). A new table: `down()` drops only what `up()` created.
 *
 *   php artisan migrate --path=database/migrations/2027_01_22_100200_create_hrms_leave_ledger_table.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_22_100200_create_hrms_leave_ledger_table.php   (only after the owner's go and a zz_probe_ rehearsal)
 */
return new class extends Migration
{
    private const TABLE = 'hrms_leave_ledger';

    public function up(): void
    {
        if ($this->tableExists(self::TABLE)) {
            return;
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('CREATE TABLE `' . self::TABLE . '` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                `user_id` BIGINT UNSIGNED NOT NULL,
                `leave_type_id` BIGINT UNSIGNED NOT NULL,
                `kind` VARCHAR(12) NOT NULL,
                `effective_on` DATE NOT NULL,
                `hundredths` INT NOT NULL,
                `ref_key` VARCHAR(64) NOT NULL,
                `policy_version_id` BIGINT UNSIGNED NULL,
                `note` VARCHAR(255) NULL,
                `created_by` BIGINT UNSIGNED NULL,
                `created_at` DATETIME NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_hrms_leave_ledger` (`sub_institute_id`, `user_id`, `leave_type_id`, `kind`, `ref_key`),
                KEY `ix_hrms_leave_ledger_person` (`sub_institute_id`, `user_id`, `leave_type_id`, `effective_on`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

            return;
        }

        // sqlite: the PHPUnit database.
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('leave_type_id');
            $table->string('kind', 12);
            $table->date('effective_on');
            $table->integer('hundredths');
            $table->string('ref_key', 64);
            $table->unsignedBigInteger('policy_version_id')->nullable();
            $table->string('note', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->unique(['sub_institute_id', 'user_id', 'leave_type_id', 'kind', 'ref_key'], 'uq_hrms_leave_ledger');
            $table->index(['sub_institute_id', 'user_id', 'leave_type_id', 'effective_on'], 'ix_hrms_leave_ledger_person');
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
