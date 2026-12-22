<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Process Builder (Docs/platform-services/process-builder/CONTRACT.md section 2): the process groups an ORGANISATION makes for itself.
 *
 * The 33 system groups (config/department_processes.php, `categories`) stay in config and are never stored here. A row here is one custom group of one
 * organisation: `group_key` is `u_<slug>` (the `u_` prefix keeps it from ever meeting a system key), `label` is what people read, `module_key` optionally
 * limits it to one module's picker. A process keeps pointing at its group through `department_processes.category`, which is already an open string:
 * no change there. A deleted group keeps its key reserved (soft delete, UNIQUE on the key), so a key is never reused for a different meaning.
 *
 * New table: tenant column `sub_institute_id BIGINT UNSIGNED NOT NULL` in the unique key, no foreign keys, `utf8mb4_unicode_ci` stated (dev's database
 * default is latin1), nullable timestamps with explicit values (live has explicit_defaults_for_timestamp OFF).
 *
 * RUN ON BOTH DATABASES, ONE AT A TIME, ONLY AFTER THE OWNER'S GO FOR LIVE:
 *   php artisan migrate --path=database/migrations/2027_01_16_100200_create_process_groups_table.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_16_100200_create_process_groups_table.php
 */
return new class extends Migration
{
    private const TABLE = 'process_groups';

    public function up(): void
    {
        if ($this->tableExists(self::TABLE)) {
            return;
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('CREATE TABLE `process_groups` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                `group_key` VARCHAR(100) NOT NULL,
                `label` VARCHAR(191) NOT NULL,
                `module_key` VARCHAR(100) NULL DEFAULT NULL,
                `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
                `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                `updated_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                `deleted_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                `created_at` TIMESTAMP NULL DEFAULT NULL,
                `updated_at` TIMESTAMP NULL DEFAULT NULL,
                `deleted_at` TIMESTAMP NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `process_groups_tenant_key` (`sub_institute_id`, `group_key`),
                KEY `process_groups_tenant_idx` (`sub_institute_id`, `deleted_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('group_key', 100);
            $table->string('label', 191);
            $table->string('module_key', 100)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->unique(['sub_institute_id', 'group_key'], 'process_groups_tenant_key');
            $table->index(['sub_institute_id', 'deleted_at'], 'process_groups_tenant_idx');
        });
    }

    /** Removes only what up() made: the table (custom groups are theirs alone; a process keeps its `category` text either way). */
    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }

    private function tableExists(string $table): bool
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
        }

        return Schema::hasTable($table);
    }
};
