<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Platform Services > Master Setup: a REQUEST to cash in leave days (docs/platform-services/master-setup/briefs/track-5-encashment.md, owner's answers of 22 Dec 2026).
 *
 * One row per request: who, which leave type, how many days (in hundredths of a day, like every other leave amount), where it stands (pending, approved, rejected, cancelled), who decided
 * and when. When it is APPROVED the row also records what was paid: the payroll month, the BASIC it was worked out from, the days of that month and the amount (whole currency units: the pay
 * table keeps whole units only). The days leave the balance through the ledger (`hrms_leave_ledger`, kind `encash`, written once, in the same transaction as the approval); a PENDING row
 * reserves its days, exactly as a pending leave request does.
 *
 * Shape decisions, all from docs/agentic-crm/DB-RULES.md:
 *   - `sub_institute_id` BIGINT UNSIGNED NOT NULL, the first column of every index (a read for another organisation finds nothing).
 *   - No foreign keys (loose pointers), no JSON column (live is MariaDB 10.1.48), DATETIME written explicitly, never TIMESTAMP.
 *   - Short indexed columns only (the widest key here is 40 bytes of 3072).
 *
 * Additive and re-runnable (guarded). A new table: `down()` drops only what `up()` created.
 *
 *   php artisan migrate --path=database/migrations/2027_01_22_100400_create_hrms_leave_encashment_table.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_22_100400_create_hrms_leave_encashment_table.php   (only after the owner's go and a zz_probe_ rehearsal)
 */
return new class extends Migration
{
    private const TABLE = 'hrms_leave_encashment';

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
                `hundredths` INT NOT NULL,
                `status` VARCHAR(12) NOT NULL DEFAULT \'pending\',
                `reason` VARCHAR(255) NULL,
                `requested_by` BIGINT UNSIGNED NULL,
                `decided_by` BIGINT UNSIGNED NULL,
                `decided_at` DATETIME NULL,
                `decision_note` VARCHAR(255) NULL,
                `policy_version_id` BIGINT UNSIGNED NULL,
                `payroll_month` VARCHAR(3) NULL,
                `payroll_year` SMALLINT UNSIGNED NULL,
                `basic_monthly` BIGINT NULL,
                `month_days` SMALLINT UNSIGNED NULL,
                `amount` BIGINT NULL,
                `created_at` DATETIME NULL,
                `updated_at` DATETIME NULL,
                PRIMARY KEY (`id`),
                KEY `ix_hle_person` (`sub_institute_id`, `user_id`, `leave_type_id`, `status`),
                KEY `ix_hle_status` (`sub_institute_id`, `status`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

            return;
        }

        // sqlite: the PHPUnit database.
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('leave_type_id');
            $table->integer('hundredths');
            $table->string('status', 12)->default('pending');
            $table->string('reason', 255)->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->string('decision_note', 255)->nullable();
            $table->unsignedBigInteger('policy_version_id')->nullable();
            $table->string('payroll_month', 3)->nullable();
            $table->unsignedSmallInteger('payroll_year')->nullable();
            $table->bigInteger('basic_monthly')->nullable();
            $table->unsignedSmallInteger('month_days')->nullable();
            $table->bigInteger('amount')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
            $table->index(['sub_institute_id', 'user_id', 'leave_type_id', 'status'], 'ix_hle_person');
            $table->index(['sub_institute_id', 'status', 'created_at'], 'ix_hle_status');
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
