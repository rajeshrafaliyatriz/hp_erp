<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Communication (Platform Services, Docs/platform-services/communication/CONTRACT.md section 3): CONFIGURATION.
 *
 *   g2g_comm_template        an organisation's OVERRIDE of the words of one message type on one channel. The platform default stays where it is today
 *                            (g2g_notification_template, and a PHP registry for the new types): this table is empty until somebody customises a message,
 *                            so nothing changes for anyone on the day it is created. "Reset to the default" is a plain DELETE of the row.
 *   g2g_comm_account         accounts of NEW drivers only (Google send-only). The mailboxes, SMS gateways and WhatsApp numbers that exist today stay in
 *                            smtp_details, the Integrations vault, sms_api_details and whatapp_user_details; nothing is copied. `credentials` is
 *                            Crypt::encryptString(json) and is never returned by an API or written to a log.
 *   g2g_comm_account_health  what really happened with an account of ANY kind (key like smtp:12, sms:6, whatsapp:6, google:3): the last success, the last
 *                            failure and the last test, written by the seam, the dispatcher and the Test button. (Sends in the last 7 days are counted from
 *                            the ledger when asked: a stored counter would need decay logic and would drift.)
 *
 * Additive and guarded (DB-RULES): no foreign keys, tenant column BIGINT UNSIGNED NOT NULL, explicit utf8mb4_unicode_ci, indexed varchar at most 191,
 * timestamps NULL DEFAULT NULL. down() drops only these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        if (! Schema::hasTable('g2g_comm_template')) {
            if ($sql) {
                DB::statement(<<<'SQL'
CREATE TABLE `g2g_comm_template` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `type_key` VARCHAR(96) NOT NULL,
  `channel` VARCHAR(12) NOT NULL,
  `locale` VARCHAR(10) NOT NULL DEFAULT 'en',
  `subject` VARCHAR(255) NULL DEFAULT NULL,
  `body` LONGTEXT NULL,
  `action_path` VARCHAR(255) NULL DEFAULT NULL,
  `status` VARCHAR(10) NOT NULL DEFAULT 'active',
  `dlt_entity_id` VARCHAR(40) NULL DEFAULT NULL,
  `dlt_header` VARCHAR(20) NULL DEFAULT NULL,
  `dlt_template_id` VARCHAR(40) NULL DEFAULT NULL,
  `wa_template_name` VARCHAR(80) NULL DEFAULT NULL,
  `wa_category` VARCHAR(16) NULL DEFAULT NULL,
  `wa_language` VARCHAR(10) NULL DEFAULT NULL,
  `wa_approval` VARCHAR(12) NULL DEFAULT NULL,
  `wa_params` VARCHAR(500) NULL DEFAULT NULL,
  `version` INT UNSIGNED NOT NULL DEFAULT 1,
  `updated_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_comm_tpl_once` (`sub_institute_id`, `type_key`, `channel`, `locale`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
            } else {
                Schema::create('g2g_comm_template', function (Blueprint $t) {
                    $t->id();
                    $t->unsignedBigInteger('sub_institute_id');
                    $t->string('type_key', 96);
                    $t->string('channel', 12);
                    $t->string('locale', 10)->default('en');
                    $t->string('subject', 255)->nullable();
                    $t->longText('body')->nullable();
                    $t->string('action_path', 255)->nullable();
                    $t->string('status', 10)->default('active');
                    $t->string('dlt_entity_id', 40)->nullable();
                    $t->string('dlt_header', 20)->nullable();
                    $t->string('dlt_template_id', 40)->nullable();
                    $t->string('wa_template_name', 80)->nullable();
                    $t->string('wa_category', 16)->nullable();
                    $t->string('wa_language', 10)->nullable();
                    $t->string('wa_approval', 12)->nullable();
                    $t->string('wa_params', 500)->nullable();
                    $t->unsignedInteger('version')->default(1);
                    $t->unsignedBigInteger('updated_by')->nullable();
                    $t->timestamp('created_at')->nullable();
                    $t->timestamp('updated_at')->nullable();
                    $t->unique(['sub_institute_id', 'type_key', 'channel', 'locale'], 'g2g_comm_tpl_once');
                });
            }
        }

        if (! Schema::hasTable('g2g_comm_account')) {
            if ($sql) {
                DB::statement(<<<'SQL'
CREATE TABLE `g2g_comm_account` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `channel` VARCHAR(12) NOT NULL,
  `driver` VARCHAR(24) NOT NULL,
  `owner_kind` VARCHAR(12) NOT NULL,
  `owner_ref` VARCHAR(40) NOT NULL DEFAULT '',
  `label` VARCHAR(120) NOT NULL,
  `identity` VARCHAR(191) NOT NULL DEFAULT '',
  `credentials` LONGTEXT NULL,
  `state` VARCHAR(16) NOT NULL DEFAULT 'connected',
  `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `updated_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  `deleted_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `g2g_comm_acc_owner` (`sub_institute_id`, `channel`, `owner_kind`, `owner_ref`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
            } else {
                Schema::create('g2g_comm_account', function (Blueprint $t) {
                    $t->id();
                    $t->unsignedBigInteger('sub_institute_id');
                    $t->string('channel', 12);
                    $t->string('driver', 24);
                    $t->string('owner_kind', 12);
                    $t->string('owner_ref', 40)->default('');
                    $t->string('label', 120);
                    $t->string('identity', 191)->default('');
                    $t->longText('credentials')->nullable();
                    $t->string('state', 16)->default('connected');
                    $t->unsignedBigInteger('created_by')->nullable();
                    $t->unsignedBigInteger('updated_by')->nullable();
                    $t->timestamp('created_at')->nullable();
                    $t->timestamp('updated_at')->nullable();
                    $t->timestamp('deleted_at')->nullable();
                    $t->index(['sub_institute_id', 'channel', 'owner_kind', 'owner_ref'], 'g2g_comm_acc_owner');
                });
            }
        }

        if (! Schema::hasTable('g2g_comm_account_health')) {
            if ($sql) {
                DB::statement(<<<'SQL'
CREATE TABLE `g2g_comm_account_health` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `account_key` VARCHAR(64) NOT NULL,
  `last_ok_at` DATETIME NULL DEFAULT NULL,
  `last_error_at` DATETIME NULL DEFAULT NULL,
  `last_tested_at` DATETIME NULL DEFAULT NULL,
  `last_error` VARCHAR(255) NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_comm_health_once` (`sub_institute_id`, `account_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
            } else {
                Schema::create('g2g_comm_account_health', function (Blueprint $t) {
                    $t->id();
                    $t->unsignedBigInteger('sub_institute_id');
                    $t->string('account_key', 64);
                    $t->dateTime('last_ok_at')->nullable();
                    $t->dateTime('last_error_at')->nullable();
                    $t->dateTime('last_tested_at')->nullable();
                    $t->string('last_error', 255)->nullable();
                    $t->timestamp('updated_at')->nullable();
                    $t->unique(['sub_institute_id', 'account_key'], 'g2g_comm_health_once');
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_comm_account_health');
        Schema::dropIfExists('g2g_comm_account');
        Schema::dropIfExists('g2g_comm_template');
    }
};
