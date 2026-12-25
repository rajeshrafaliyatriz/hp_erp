<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer Portal, 6 of 8 (docs/customer-portal/CONTRACT.md): Support stays the one place for tickets. It gains what the portal needs.
 *   crm_tickets          customer_product_id, source ('portal'), portal_visible, last_customer_reply_at
 *   crm_ticket_comments  visibility ('internal' by default: nothing already written becomes visible), contact_id (written by the customer)
 *   crm_ticket_files     files that travel with the conversation
 * Additive: nullable or defaulted columns, one new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        if (Schema::hasTable('crm_tickets') && ! Schema::hasColumn('crm_tickets', 'portal_visible')) {
            if ($mysql) {
                DB::statement(
                    'ALTER TABLE `crm_tickets`
                        ADD COLUMN `customer_product_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                        ADD COLUMN `source` VARCHAR(20) NULL DEFAULT NULL,
                        ADD COLUMN `portal_visible` TINYINT(1) NOT NULL DEFAULT 0,
                        ADD COLUMN `last_customer_reply_at` TIMESTAMP NULL DEFAULT NULL,
                        ADD KEY `crm_tickets_portal_idx` (`sub_institute_id`, `organization_id`)'
                );
            } else {
                Schema::table('crm_tickets', function (Blueprint $table) {
                    $table->unsignedBigInteger('customer_product_id')->nullable();
                    $table->string('source', 20)->nullable();
                    $table->boolean('portal_visible')->default(0);
                    $table->timestamp('last_customer_reply_at')->nullable();
                    $table->index(['sub_institute_id', 'organization_id'], 'crm_tickets_portal_idx');
                });
            }
        }

        if (Schema::hasTable('crm_ticket_comments') && ! Schema::hasColumn('crm_ticket_comments', 'visibility')) {
            if ($mysql) {
                DB::statement(
                    'ALTER TABLE `crm_ticket_comments`
                        ADD COLUMN `visibility` VARCHAR(10) NOT NULL DEFAULT \'internal\',
                        ADD COLUMN `contact_id` BIGINT UNSIGNED NULL DEFAULT NULL'
                );
            } else {
                Schema::table('crm_ticket_comments', function (Blueprint $table) {
                    $table->string('visibility', 10)->default('internal');
                    $table->unsignedBigInteger('contact_id')->nullable();
                });
            }
        }

        if (! Schema::hasTable('crm_ticket_files')) {
            if ($mysql) {
                DB::statement(
                    'CREATE TABLE `crm_ticket_files` (
                        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                        `ticket_id` BIGINT UNSIGNED NOT NULL,
                        `comment_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                        `contact_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                        `uploaded_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                        `file_name` VARCHAR(191) NOT NULL,
                        `mime_type` VARCHAR(191) NULL DEFAULT NULL,
                        `size` BIGINT UNSIGNED NULL DEFAULT NULL,
                        `storage_path` VARCHAR(500) NOT NULL,
                        `checksum_sha256` VARCHAR(64) NULL DEFAULT NULL,
                        `visibility` VARCHAR(10) NOT NULL DEFAULT \'internal\',
                        `created_at` TIMESTAMP NULL DEFAULT NULL,
                        `updated_at` TIMESTAMP NULL DEFAULT NULL,
                        `deleted_at` TIMESTAMP NULL DEFAULT NULL,
                        PRIMARY KEY (`id`),
                        KEY `crm_tf_ticket_idx` (`sub_institute_id`, `ticket_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
            } else {
                Schema::create('crm_ticket_files', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('sub_institute_id');
                    $table->unsignedBigInteger('ticket_id');
                    $table->unsignedBigInteger('comment_id')->nullable();
                    $table->unsignedBigInteger('contact_id')->nullable();
                    $table->unsignedBigInteger('uploaded_by')->nullable();
                    $table->string('file_name', 191);
                    $table->string('mime_type', 191)->nullable();
                    $table->unsignedBigInteger('size')->nullable();
                    $table->string('storage_path', 500);
                    $table->string('checksum_sha256', 64)->nullable();
                    $table->string('visibility', 10)->default('internal');
                    $table->timestamps();
                    $table->timestamp('deleted_at')->nullable();
                    $table->index(['sub_institute_id', 'ticket_id'], 'crm_tf_ticket_idx');
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_ticket_files');

        if (Schema::hasTable('crm_ticket_comments') && Schema::hasColumn('crm_ticket_comments', 'visibility')) {
            Schema::table('crm_ticket_comments', function (Blueprint $table) {
                $table->dropColumn(['visibility', 'contact_id']);
            });
        }

        if (Schema::hasTable('crm_tickets') && Schema::hasColumn('crm_tickets', 'portal_visible')) {
            Schema::table('crm_tickets', function (Blueprint $table) {
                $table->dropIndex('crm_tickets_portal_idx');
                $table->dropColumn(['customer_product_id', 'source', 'portal_visible', 'last_customer_reply_at']);
            });
        }
    }
};
