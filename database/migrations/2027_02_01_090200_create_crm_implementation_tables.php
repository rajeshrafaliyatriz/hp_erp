<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer Portal, 3 of 8 (docs/customer-portal/CONTRACT.md):
 *   crm_implementation_steps  the plan a product normally follows (empty = the built-in six steps)
 *   crm_implementation_items  one customer's steps; a customer sees an item only when customer_visible = 1. With task_id the state comes from the task.
 *   crm_customer_updates      what the team tells the customer; published_at NULL = draft
 * Additive: three new tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        if (! Schema::hasTable('crm_implementation_steps')) {
            if ($mysql) {
                DB::statement(
                    'CREATE TABLE `crm_implementation_steps` (
                        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                        `product_master_id` BIGINT UNSIGNED NOT NULL,
                        `title` VARCHAR(191) NOT NULL,
                        `customer_label` VARCHAR(191) NULL DEFAULT NULL,
                        `offset_days` INT UNSIGNED NULL DEFAULT NULL,
                        `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
                        `customer_visible` TINYINT(1) NOT NULL DEFAULT 1,
                        `needs_customer` TINYINT(1) NOT NULL DEFAULT 0,
                        `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                        `updated_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                        `created_at` TIMESTAMP NULL DEFAULT NULL,
                        `updated_at` TIMESTAMP NULL DEFAULT NULL,
                        `deleted_at` TIMESTAMP NULL DEFAULT NULL,
                        PRIMARY KEY (`id`),
                        KEY `crm_is_product_idx` (`sub_institute_id`, `product_master_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
            } else {
                Schema::create('crm_implementation_steps', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('sub_institute_id');
                    $table->unsignedBigInteger('product_master_id');
                    $table->string('title', 191);
                    $table->string('customer_label', 191)->nullable();
                    $table->unsignedInteger('offset_days')->nullable();
                    $table->unsignedInteger('sort_order')->default(0);
                    $table->boolean('customer_visible')->default(1);
                    $table->boolean('needs_customer')->default(0);
                    $table->unsignedBigInteger('created_by')->nullable();
                    $table->unsignedBigInteger('updated_by')->nullable();
                    $table->timestamps();
                    $table->timestamp('deleted_at')->nullable();
                    $table->index(['sub_institute_id', 'product_master_id'], 'crm_is_product_idx');
                });
            }
        }

        if (! Schema::hasTable('crm_implementation_items')) {
            if ($mysql) {
                DB::statement(
                    'CREATE TABLE `crm_implementation_items` (
                        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                        `customer_product_id` BIGINT UNSIGNED NOT NULL,
                        `kind` VARCHAR(20) NOT NULL DEFAULT \'step\',
                        `title` VARCHAR(191) NOT NULL,
                        `customer_label` VARCHAR(191) NULL DEFAULT NULL,
                        `customer_note` VARCHAR(1000) NULL DEFAULT NULL,
                        `customer_visible` TINYINT(1) NOT NULL DEFAULT 0,
                        `needs_customer` TINYINT(1) NOT NULL DEFAULT 0,
                        `state` VARCHAR(20) NOT NULL DEFAULT \'upcoming\',
                        `task_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                        `milestone_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                        `due_date` DATE NULL DEFAULT NULL,
                        `done_at` TIMESTAMP NULL DEFAULT NULL,
                        `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
                        `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                        `updated_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                        `created_at` TIMESTAMP NULL DEFAULT NULL,
                        `updated_at` TIMESTAMP NULL DEFAULT NULL,
                        `deleted_at` TIMESTAMP NULL DEFAULT NULL,
                        PRIMARY KEY (`id`),
                        KEY `crm_ii_product_idx` (`sub_institute_id`, `customer_product_id`),
                        KEY `crm_ii_task_idx` (`sub_institute_id`, `task_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
            } else {
                Schema::create('crm_implementation_items', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('sub_institute_id');
                    $table->unsignedBigInteger('customer_product_id');
                    $table->string('kind', 20)->default('step');
                    $table->string('title', 191);
                    $table->string('customer_label', 191)->nullable();
                    $table->string('customer_note', 1000)->nullable();
                    $table->boolean('customer_visible')->default(0);
                    $table->boolean('needs_customer')->default(0);
                    $table->string('state', 20)->default('upcoming');
                    $table->unsignedBigInteger('task_id')->nullable();
                    $table->unsignedBigInteger('milestone_id')->nullable();
                    $table->date('due_date')->nullable();
                    $table->timestamp('done_at')->nullable();
                    $table->unsignedInteger('sort_order')->default(0);
                    $table->unsignedBigInteger('created_by')->nullable();
                    $table->unsignedBigInteger('updated_by')->nullable();
                    $table->timestamps();
                    $table->timestamp('deleted_at')->nullable();
                    $table->index(['sub_institute_id', 'customer_product_id'], 'crm_ii_product_idx');
                    $table->index(['sub_institute_id', 'task_id'], 'crm_ii_task_idx');
                });
            }
        }

        if (! Schema::hasTable('crm_customer_updates')) {
            if ($mysql) {
                DB::statement(
                    'CREATE TABLE `crm_customer_updates` (
                        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                        `organization_id` BIGINT UNSIGNED NOT NULL,
                        `customer_product_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                        `kind` VARCHAR(20) NOT NULL DEFAULT \'update\',
                        `title` VARCHAR(191) NOT NULL,
                        `body` TEXT NOT NULL,
                        `published_at` TIMESTAMP NULL DEFAULT NULL,
                        `author_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                        `created_at` TIMESTAMP NULL DEFAULT NULL,
                        `updated_at` TIMESTAMP NULL DEFAULT NULL,
                        `deleted_at` TIMESTAMP NULL DEFAULT NULL,
                        PRIMARY KEY (`id`),
                        KEY `crm_cu_org_idx` (`sub_institute_id`, `organization_id`, `published_at`),
                        KEY `crm_cu_product_idx` (`sub_institute_id`, `customer_product_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
            } else {
                Schema::create('crm_customer_updates', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('sub_institute_id');
                    $table->unsignedBigInteger('organization_id');
                    $table->unsignedBigInteger('customer_product_id')->nullable();
                    $table->string('kind', 20)->default('update');
                    $table->string('title', 191);
                    $table->text('body');
                    $table->timestamp('published_at')->nullable();
                    $table->unsignedBigInteger('author_id')->nullable();
                    $table->timestamps();
                    $table->timestamp('deleted_at')->nullable();
                    $table->index(['sub_institute_id', 'organization_id', 'published_at'], 'crm_cu_org_idx');
                    $table->index(['sub_institute_id', 'customer_product_id'], 'crm_cu_product_idx');
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_customer_updates');
        Schema::dropIfExists('crm_implementation_items');
        Schema::dropIfExists('crm_implementation_steps');
    }
};
