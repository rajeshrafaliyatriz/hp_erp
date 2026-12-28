<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer Portal, 1 of 8 (docs/customer-portal/CONTRACT.md): which Task Management projects build or serve a product.
 * A customer's implementation project is NOT recorded here (it hangs off crm_customer_products). Additive: one new table.
 *
 *   php artisan migrate --database=live --path=database/migrations/2027_02_01_090000_create_crm_product_projects.php --pretend
 */
return new class extends Migration
{
    private const TABLE = 'crm_product_projects';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(
                'CREATE TABLE `crm_product_projects` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `product_master_id` BIGINT UNSIGNED NOT NULL,
                    `project_id` BIGINT UNSIGNED NOT NULL,
                    `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                    `created_at` TIMESTAMP NULL DEFAULT NULL,
                    `updated_at` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `crm_pp_product_idx` (`sub_institute_id`, `product_master_id`, `project_id`),
                    KEY `crm_pp_project_idx` (`sub_institute_id`, `project_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('product_master_id');
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['sub_institute_id', 'product_master_id', 'project_id'], 'crm_pp_product_idx');
            $table->index(['sub_institute_id', 'project_id'], 'crm_pp_project_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
