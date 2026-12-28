<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer Portal, 2 of 8 (docs/customer-portal/CONTRACT.md): "this organisation has this product", the fact nothing recorded before.
 * One row per product an organisation bought; its implementation is an ordinary Task Management project (project_id).
 * `promised_date` is what was first promised, `target_date` what is expected now. The unique key makes a deal create it once.
 * Additive: one new table.
 */
return new class extends Migration
{
    private const TABLE = 'crm_customer_products';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(
                'CREATE TABLE `crm_customer_products` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `organization_id` BIGINT UNSIGNED NOT NULL,
                    `product_master_id` BIGINT UNSIGNED NOT NULL,
                    `opportunity_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                    `status` VARCHAR(20) NOT NULL DEFAULT \'not_started\',
                    `project_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                    `owner_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                    `purchased_on` DATE NULL DEFAULT NULL,
                    `start_date` DATE NULL DEFAULT NULL,
                    `promised_date` DATE NULL DEFAULT NULL,
                    `target_date` DATE NULL DEFAULT NULL,
                    `delay_reason` VARCHAR(500) NULL DEFAULT NULL,
                    `went_live_on` DATE NULL DEFAULT NULL,
                    `notes` TEXT NULL,
                    `portal_visible` TINYINT(1) NOT NULL DEFAULT 1,
                    `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                    `updated_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                    `created_at` TIMESTAMP NULL DEFAULT NULL,
                    `updated_at` TIMESTAMP NULL DEFAULT NULL,
                    `deleted_at` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `crm_cp_deal_unique` (`sub_institute_id`, `opportunity_id`),
                    KEY `crm_cp_org_idx` (`sub_institute_id`, `organization_id`),
                    KEY `crm_cp_product_idx` (`sub_institute_id`, `product_master_id`),
                    KEY `crm_cp_project_idx` (`sub_institute_id`, `project_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('product_master_id');
            $table->unsignedBigInteger('opportunity_id')->nullable();
            $table->string('status', 20)->default('not_started');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->date('purchased_on')->nullable();
            $table->date('start_date')->nullable();
            $table->date('promised_date')->nullable();
            $table->date('target_date')->nullable();
            $table->string('delay_reason', 500)->nullable();
            $table->date('went_live_on')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('portal_visible')->default(1);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();

            $table->unique(['sub_institute_id', 'opportunity_id'], 'crm_cp_deal_unique');
            $table->index(['sub_institute_id', 'organization_id'], 'crm_cp_org_idx');
            $table->index(['sub_institute_id', 'product_master_id'], 'crm_cp_product_idx');
            $table->index(['sub_institute_id', 'project_id'], 'crm_cp_project_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
