<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CENTERS: a place inside ONE institute (e.g. Adajan, Pal inside the Surat branch).
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_090000_create_org_locations_table.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_10_090000_create_org_locations_table.php
 *
 * A center is NOT an institute (not a tenant): it has no login, rights or academic year of its own. It is a row that belongs to one `sub_institute_id`, and
 * departments (`hrms_departments.location_id`) and employees (`tbluser.location_id`) point at it. See docs/organization-structure/PLAN.md.
 *
 * Name `org_locations` is deliberate: `g2g_locations` and `hpbrain_locations` already exist for other modules.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): additive; tenant column BIGINT UNSIGNED NOT NULL; no foreign keys; no JSON; utf8mb4_unicode_ci stated; nullable timestamps
 * only (live runs explicit_defaults_for_timestamp OFF); guarded and repeatable. The name index is NOT unique: centers are soft-deleted and the "one name per
 * institute" rule is enforced in code (it must ignore deleted rows).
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
                'CREATE TABLE `org_locations` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `name` VARCHAR(191) NOT NULL,
                    `code` VARCHAR(50) NULL,
                    `address` VARCHAR(500) NULL,
                    `city` VARCHAR(100) NULL,
                    `state` VARCHAR(100) NULL,
                    `pincode` VARCHAR(20) NULL,
                    `phone` VARCHAR(30) NULL,
                    `email` VARCHAR(191) NULL,
                    `head_user_id` BIGINT UNSIGNED NULL,
                    `status` TINYINT(1) NOT NULL DEFAULT 1,
                    `sort_order` INT NOT NULL DEFAULT 0,
                    `created_by` BIGINT UNSIGNED NULL,
                    `updated_by` BIGINT UNSIGNED NULL,
                    `deleted_by` BIGINT UNSIGNED NULL,
                    `created_at` TIMESTAMP NULL,
                    `updated_at` TIMESTAMP NULL,
                    `deleted_at` TIMESTAMP NULL,
                    PRIMARY KEY (`id`),
                    KEY `org_locations_tenant_status_idx` (`sub_institute_id`, `status`),
                    KEY `org_locations_tenant_name_idx` (`sub_institute_id`, `name`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return;
        }

        Schema::create('org_locations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('name', 191);
            $table->string('code', 50)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->string('pincode', 20)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 191)->nullable();
            $table->unsignedBigInteger('head_user_id')->nullable();
            $table->tinyInteger('status')->default(1);
            $table->integer('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->index(['sub_institute_id', 'status'], 'org_locations_tenant_status_idx');
            $table->index(['sub_institute_id', 'name'], 'org_locations_tenant_name_idx');
        });
    }

    public function down(): void
    {
        if ($this->tableExists()) {
            Schema::dropIfExists('org_locations');
        }
    }

    private function isMariaDb(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function tableExists(): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasTable('org_locations');
        }

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            ['org_locations']
        ));
    }
};
