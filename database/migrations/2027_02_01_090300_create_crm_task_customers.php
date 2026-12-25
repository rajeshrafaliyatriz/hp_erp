<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer Portal, 4 of 8 (docs/customer-portal/CONTRACT.md): the OPTIONAL customer a person sets on a task by hand.
 * Most tasks get their customer from their project, ticket or calendar event; this row is only for the rest.
 * Additive: one new table.
 */
return new class extends Migration
{
    private const TABLE = 'crm_task_customers';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(
                'CREATE TABLE `crm_task_customers` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `task_id` BIGINT UNSIGNED NOT NULL,
                    `organization_id` BIGINT UNSIGNED NOT NULL,
                    `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                    `created_at` TIMESTAMP NULL DEFAULT NULL,
                    `updated_at` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `crm_tc_task_unique` (`sub_institute_id`, `task_id`),
                    KEY `crm_tc_org_idx` (`sub_institute_id`, `organization_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('task_id');
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['sub_institute_id', 'task_id'], 'crm_tc_task_unique');
            $table->index(['sub_institute_id', 'organization_id'], 'crm_tc_org_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
