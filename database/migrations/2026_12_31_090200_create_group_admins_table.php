<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WHO MAY ENTER THE BRANCHES OF A PARENT INSTITUTE.
 *
 *   php artisan migrate --path=database/migrations/2026_12_31_090200_create_group_admins_table.php
 *   php artisan migrate --database=live --path=database/migrations/2026_12_31_090200_create_group_admins_table.php
 *
 * One row = "this user may enter the branches of this parent". Modelled on `platform_owners` and for the same reasons: a permission that is one row a human
 * deliberately created, that nothing mass-assigns into, and whose revocation is a column (`revoked_at`) so "who could enter, and until when" stays answerable.
 *
 * It is NOT inferred from the Administrator profile of the parent. That role is handed out routinely (every tenant has several), and "may impersonate every
 * branch" must not be a side effect of it.
 *
 * Tenant column: `parent_sub_institute_id` (BIGINT UNSIGNED NOT NULL), and the unique index includes it (DB-RULES.md, rule 4). No foreign keys (rule 5).
 * MariaDB 10.1, Compact row format: widest index here is 16 bytes. No JSON, no ENUM. Guarded on table existence.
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
                'CREATE TABLE `group_admins` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` BIGINT UNSIGNED NOT NULL,
                    `parent_sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `note` VARCHAR(191) NULL,
                    `granted_by` BIGINT UNSIGNED NULL,
                    `granted_at` TIMESTAMP NULL,
                    `revoked_by` BIGINT UNSIGNED NULL,
                    `revoked_at` TIMESTAMP NULL,
                    `created_at` TIMESTAMP NULL,
                    `updated_at` TIMESTAMP NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `group_admins_user_parent_unique` (`user_id`, `parent_sub_institute_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return;
        }

        Schema::create('group_admins', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('parent_sub_institute_id');
            $table->string('note', 191)->nullable();
            $table->unsignedBigInteger('granted_by')->nullable();
            $table->timestamp('granted_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'parent_sub_institute_id'], 'group_admins_user_parent_unique');
        });
    }

    public function down(): void
    {
        if ($this->tableExists()) {
            Schema::dropIfExists('group_admins');
        }
    }

    private function isMariaDb(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function tableExists(): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasTable('group_admins');
        }

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            ['group_admins']
        ));
    }
};
