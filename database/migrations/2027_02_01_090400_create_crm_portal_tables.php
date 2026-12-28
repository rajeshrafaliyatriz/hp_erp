<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer Portal, 5 of 8 (docs/customer-portal/CONTRACT.md): the portal's OWN accounts and tokens. A customer is never a row in
 * `tbluser` and never holds a Sanctum token. Only SHA-256 hashes of tokens are stored. `/table_data` refuses every crm_portal_* table.
 * Additive: two new tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        if (! Schema::hasTable('crm_portal_accounts')) {
            if ($mysql) {
                DB::statement(
                    'CREATE TABLE `crm_portal_accounts` (
                        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                        `contact_id` BIGINT UNSIGNED NOT NULL,
                        `organization_id` BIGINT UNSIGNED NOT NULL,
                        `login_email` VARCHAR(191) NULL DEFAULT NULL,
                        `login_mobile` VARCHAR(30) NULL DEFAULT NULL,
                        `password_hash` VARCHAR(255) NULL DEFAULT NULL,
                        `status` VARCHAR(20) NOT NULL DEFAULT \'invited\',
                        `status_reason` VARCHAR(191) NULL DEFAULT NULL,
                        `perm_billing` TINYINT(1) NOT NULL DEFAULT 1,
                        `perm_tickets` TINYINT(1) NOT NULL DEFAULT 1,
                        `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
                        `failed_attempts` INT UNSIGNED NOT NULL DEFAULT 0,
                        `locked_until` TIMESTAMP NULL DEFAULT NULL,
                        `invited_at` TIMESTAMP NULL DEFAULT NULL,
                        `invited_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                        `activated_at` TIMESTAMP NULL DEFAULT NULL,
                        `last_login_at` TIMESTAMP NULL DEFAULT NULL,
                        `password_changed_at` TIMESTAMP NULL DEFAULT NULL,
                        `created_at` TIMESTAMP NULL DEFAULT NULL,
                        `updated_at` TIMESTAMP NULL DEFAULT NULL,
                        PRIMARY KEY (`id`),
                        UNIQUE KEY `crm_pa_contact_unique` (`sub_institute_id`, `contact_id`),
                        UNIQUE KEY `crm_pa_email_unique` (`sub_institute_id`, `login_email`),
                        UNIQUE KEY `crm_pa_mobile_unique` (`sub_institute_id`, `login_mobile`),
                        KEY `crm_pa_email_idx` (`login_email`),
                        KEY `crm_pa_mobile_idx` (`login_mobile`),
                        KEY `crm_pa_org_idx` (`sub_institute_id`, `organization_id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
            } else {
                Schema::create('crm_portal_accounts', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('sub_institute_id');
                    $table->unsignedBigInteger('contact_id');
                    $table->unsignedBigInteger('organization_id');
                    $table->string('login_email', 191)->nullable();
                    $table->string('login_mobile', 30)->nullable();
                    $table->string('password_hash', 255)->nullable();
                    $table->string('status', 20)->default('invited');
                    $table->string('status_reason', 191)->nullable();
                    $table->boolean('perm_billing')->default(1);
                    $table->boolean('perm_tickets')->default(1);
                    $table->boolean('is_demo')->default(0);
                    $table->unsignedInteger('failed_attempts')->default(0);
                    $table->timestamp('locked_until')->nullable();
                    $table->timestamp('invited_at')->nullable();
                    $table->unsignedBigInteger('invited_by')->nullable();
                    $table->timestamp('activated_at')->nullable();
                    $table->timestamp('last_login_at')->nullable();
                    $table->timestamp('password_changed_at')->nullable();
                    $table->timestamps();

                    $table->unique(['sub_institute_id', 'contact_id'], 'crm_pa_contact_unique');
                    $table->unique(['sub_institute_id', 'login_email'], 'crm_pa_email_unique');
                    $table->unique(['sub_institute_id', 'login_mobile'], 'crm_pa_mobile_unique');
                    $table->index('login_email', 'crm_pa_email_idx');
                    $table->index('login_mobile', 'crm_pa_mobile_idx');
                    $table->index(['sub_institute_id', 'organization_id'], 'crm_pa_org_idx');
                });
            }
        }

        if (! Schema::hasTable('crm_portal_tokens')) {
            if ($mysql) {
                DB::statement(
                    'CREATE TABLE `crm_portal_tokens` (
                        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                        `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                        `account_id` BIGINT UNSIGNED NOT NULL,
                        `kind` VARCHAR(20) NOT NULL,
                        `token_hash` VARCHAR(64) NOT NULL,
                        `expires_at` TIMESTAMP NULL DEFAULT NULL,
                        `used_at` TIMESTAMP NULL DEFAULT NULL,
                        `last_used_at` TIMESTAMP NULL DEFAULT NULL,
                        `ip` VARCHAR(45) NULL DEFAULT NULL,
                        `user_agent` VARCHAR(191) NULL DEFAULT NULL,
                        `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
                        `created_at` TIMESTAMP NULL DEFAULT NULL,
                        `updated_at` TIMESTAMP NULL DEFAULT NULL,
                        PRIMARY KEY (`id`),
                        UNIQUE KEY `crm_pt_hash_unique` (`sub_institute_id`, `token_hash`),
                        KEY `crm_pt_hash_idx` (`token_hash`),
                        KEY `crm_pt_account_idx` (`sub_institute_id`, `account_id`, `kind`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
            } else {
                Schema::create('crm_portal_tokens', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('sub_institute_id');
                    $table->unsignedBigInteger('account_id');
                    $table->string('kind', 20);
                    $table->string('token_hash', 64);
                    $table->timestamp('expires_at')->nullable();
                    $table->timestamp('used_at')->nullable();
                    $table->timestamp('last_used_at')->nullable();
                    $table->string('ip', 45)->nullable();
                    $table->string('user_agent', 191)->nullable();
                    $table->unsignedBigInteger('created_by')->nullable();
                    $table->timestamps();

                    $table->unique(['sub_institute_id', 'token_hash'], 'crm_pt_hash_unique');
                    $table->index('token_hash', 'crm_pt_hash_idx');
                    $table->index(['sub_institute_id', 'account_id', 'kind'], 'crm_pt_account_idx');
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_portal_tokens');
        Schema::dropIfExists('crm_portal_accounts');
    }
};
