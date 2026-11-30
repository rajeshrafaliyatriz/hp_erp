<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * THE TRAIL OF EVERY ENTRY INTO A BRANCH.
 *
 *   php artisan migrate --path=database/migrations/2026_12_31_090400_create_group_switch_audit_table.php
 *   php artisan migrate --database=live --path=database/migrations/2026_12_31_090400_create_group_switch_audit_table.php
 *
 * Entering a branch is impersonation, so each entry, return and revocation is one row here. It is indexed by branch and time because the question the branch's
 * OWN administrator will ask is "who from the group was in my institute, and when". Append-only by convention: nothing updates a row except `ended_at` when
 * the same entry is closed by a return.
 *
 * Tenant columns: `parent_sub_institute_id`, `child_sub_institute_id`, BIGINT UNSIGNED NOT NULL. No foreign keys, no JSON (the user agent is a truncated
 * VARCHAR). `ip` is VARCHAR(45), enough for IPv6. Nullable explicit timestamps only: live runs with explicit_defaults_for_timestamp OFF, where a NOT NULL
 * timestamp silently gains ON UPDATE CURRENT_TIMESTAMP (DB-RULES.md). Guarded on table existence.
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->tableExists()) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement(
                'CREATE TABLE `group_switch_audit` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `home_user_id` BIGINT UNSIGNED NOT NULL,
                    `parent_sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `child_sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `delegate_user_id` BIGINT UNSIGNED NULL,
                    `token_id` BIGINT UNSIGNED NULL,
                    `action` VARCHAR(16) NOT NULL,
                    `ip` VARCHAR(45) NULL,
                    `user_agent` VARCHAR(191) NULL,
                    `entered_at` TIMESTAMP NULL,
                    `ended_at` TIMESTAMP NULL,
                    `created_at` TIMESTAMP NULL,
                    PRIMARY KEY (`id`),
                    KEY `group_switch_audit_child_time_idx` (`child_sub_institute_id`, `entered_at`),
                    KEY `group_switch_audit_home_time_idx` (`home_user_id`, `entered_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return;
        }

        Schema::create('group_switch_audit', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('home_user_id');
            $table->unsignedBigInteger('parent_sub_institute_id');
            $table->unsignedBigInteger('child_sub_institute_id');
            $table->unsignedBigInteger('delegate_user_id')->nullable();
            $table->unsignedBigInteger('token_id')->nullable();
            $table->string('action', 16);
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 191)->nullable();
            $table->timestamp('entered_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['child_sub_institute_id', 'entered_at'], 'group_switch_audit_child_time_idx');
            $table->index(['home_user_id', 'entered_at'], 'group_switch_audit_home_time_idx');
        });
    }

    public function down(): void
    {
        if ($this->tableExists()) {
            Schema::dropIfExists('group_switch_audit');
        }
    }

    private function isMariaDb(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function tableExists(): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasTable('group_switch_audit');
        }

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            ['group_switch_audit']
        ));
    }
};
