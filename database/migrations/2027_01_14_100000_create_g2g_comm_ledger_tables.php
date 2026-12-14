<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Communication (Platform Services, Docs/platform-services/communication/CONTRACT.md section 3): the LEDGER.
 *
 *   g2g_comm_message    one row per message, per recipient, per channel. UNIQUE(sub_institute_id, idempotency_key) is the whole exactly-once rule for
 *                       sends made through Communicator: a retry, a double click or a re-queued workflow step computes the same key and meets the index.
 *                       The key is CHAR(40) NOT NULL on purpose: a NULL key never conflicts, and a longer one would be truncated silently on live
 *                       (MariaDB 10.1, non-strict) so two different messages could collide.
 *   g2g_comm_event      append-only status events. UNIQUE(message_id, event_key) makes a duplicated or replayed provider webhook harmless.
 *   g2g_comm_heartbeat  the delivery clock's own pulse, one row per host, so a screen can say "the clock is not running".
 *
 * Additive and guarded (DB-RULES): no foreign keys, no JSON type (TEXT validated in PHP: live is MariaDB 10.1), tenant column BIGINT UNSIGNED NOT NULL,
 * explicit utf8mb4_unicode_ci, indexed varchar at most 191, timestamps NULL DEFAULT NULL (no implicit ON UPDATE on live). down() drops only these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        if (! Schema::hasTable('g2g_comm_message')) {
            if ($sql) {
                DB::statement(<<<'SQL'
CREATE TABLE `g2g_comm_message` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `idempotency_key` CHAR(40) NOT NULL,
  `source` VARCHAR(12) NOT NULL DEFAULT 'communicator',
  `type_key` VARCHAR(96) NOT NULL DEFAULT '',
  `module` VARCHAR(24) NOT NULL DEFAULT '',
  `channel` VARCHAR(12) NOT NULL,
  `account_key` VARCHAR(64) NULL DEFAULT NULL,
  `recipient_user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `to_address` VARCHAR(191) NULL DEFAULT NULL,
  `to_name` VARCHAR(120) NULL DEFAULT NULL,
  `subject` VARCHAR(255) NULL DEFAULT NULL,
  `body` LONGTEXT NULL,
  `template_ref` VARCHAR(40) NULL DEFAULT NULL,
  `variables` TEXT NULL,
  `state` VARCHAR(12) NOT NULL,
  `reason_code` VARCHAR(40) NULL DEFAULT NULL,
  `reason` VARCHAR(255) NULL DEFAULT NULL,
  `why` TEXT NULL,
  `provider_message_id` VARCHAR(191) NULL DEFAULT NULL,
  `attempt` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `not_before` DATETIME NULL DEFAULT NULL,
  `expires_at` DATETIME NULL DEFAULT NULL,
  `claimed_by` VARCHAR(80) NULL DEFAULT NULL,
  `lease_expires_at` DATETIME NULL DEFAULT NULL,
  `requested_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `run_ref` VARCHAR(60) NULL DEFAULT NULL,
  `sent_at` DATETIME NULL DEFAULT NULL,
  `delivered_at` DATETIME NULL DEFAULT NULL,
  `read_at` DATETIME NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_comm_msg_idem` (`sub_institute_id`, `idempotency_key`),
  KEY `g2g_comm_msg_due` (`sub_institute_id`, `state`, `not_before`),
  KEY `g2g_comm_msg_created` (`sub_institute_id`, `created_at`),
  KEY `g2g_comm_msg_module` (`sub_institute_id`, `module`, `created_at`),
  KEY `g2g_comm_msg_person` (`sub_institute_id`, `recipient_user_id`, `created_at`),
  KEY `g2g_comm_msg_lease` (`state`, `lease_expires_at`),
  KEY `g2g_comm_msg_provider` (`provider_message_id`(64))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
            } else {
                Schema::create('g2g_comm_message', function (Blueprint $t) {
                    $t->id();
                    $t->unsignedBigInteger('sub_institute_id');
                    $t->char('idempotency_key', 40);
                    $t->string('source', 12)->default('communicator');
                    $t->string('type_key', 96)->default('');
                    $t->string('module', 24)->default('');
                    $t->string('channel', 12);
                    $t->string('account_key', 64)->nullable();
                    $t->unsignedBigInteger('recipient_user_id')->nullable();
                    $t->string('to_address', 191)->nullable();
                    $t->string('to_name', 120)->nullable();
                    $t->string('subject', 255)->nullable();
                    $t->longText('body')->nullable();
                    $t->string('template_ref', 40)->nullable();
                    $t->text('variables')->nullable();
                    $t->string('state', 12);
                    $t->string('reason_code', 40)->nullable();
                    $t->string('reason', 255)->nullable();
                    $t->text('why')->nullable();
                    $t->string('provider_message_id', 191)->nullable();
                    $t->unsignedSmallInteger('attempt')->default(0);
                    $t->dateTime('not_before')->nullable();
                    $t->dateTime('expires_at')->nullable();
                    $t->string('claimed_by', 80)->nullable();
                    $t->dateTime('lease_expires_at')->nullable();
                    $t->unsignedBigInteger('requested_by')->nullable();
                    $t->string('run_ref', 60)->nullable();
                    $t->dateTime('sent_at')->nullable();
                    $t->dateTime('delivered_at')->nullable();
                    $t->dateTime('read_at')->nullable();
                    $t->timestamp('created_at')->nullable();
                    $t->timestamp('updated_at')->nullable();
                    $t->unique(['sub_institute_id', 'idempotency_key'], 'g2g_comm_msg_idem');
                    $t->index(['sub_institute_id', 'state', 'not_before'], 'g2g_comm_msg_due');
                    $t->index(['sub_institute_id', 'created_at'], 'g2g_comm_msg_created');
                    $t->index(['sub_institute_id', 'module', 'created_at'], 'g2g_comm_msg_module');
                    $t->index(['sub_institute_id', 'recipient_user_id', 'created_at'], 'g2g_comm_msg_person');
                    $t->index(['state', 'lease_expires_at'], 'g2g_comm_msg_lease');
                    $t->index('provider_message_id', 'g2g_comm_msg_provider');
                });
            }
        }

        if (! Schema::hasTable('g2g_comm_event')) {
            if ($sql) {
                DB::statement(<<<'SQL'
CREATE TABLE `g2g_comm_event` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `message_id` BIGINT UNSIGNED NOT NULL,
  `event_key` VARCHAR(191) NOT NULL,
  `state` VARCHAR(12) NOT NULL,
  `source` VARCHAR(12) NOT NULL,
  `detail` VARCHAR(500) NULL DEFAULT NULL,
  `at` DATETIME(3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_comm_evt_once` (`message_id`, `event_key`),
  KEY `g2g_comm_evt_msg_at` (`message_id`, `at`),
  KEY `g2g_comm_evt_tenant` (`sub_institute_id`, `at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
            } else {
                Schema::create('g2g_comm_event', function (Blueprint $t) {
                    $t->id();
                    $t->unsignedBigInteger('sub_institute_id');
                    $t->unsignedBigInteger('message_id');
                    $t->string('event_key', 191);
                    $t->string('state', 12);
                    $t->string('source', 12);
                    $t->string('detail', 500)->nullable();
                    $t->dateTime('at', 3);
                    $t->unique(['message_id', 'event_key'], 'g2g_comm_evt_once');
                    $t->index(['message_id', 'at'], 'g2g_comm_evt_msg_at');
                    $t->index(['sub_institute_id', 'at'], 'g2g_comm_evt_tenant');
                });
            }
        }

        if (! Schema::hasTable('g2g_comm_heartbeat')) {
            if ($sql) {
                DB::statement(<<<'SQL'
CREATE TABLE `g2g_comm_heartbeat` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `host` VARCHAR(120) NOT NULL,
  `last_tick_at` DATETIME(3) NULL DEFAULT NULL,
  `last_ok_at` DATETIME(3) NULL DEFAULT NULL,
  `ticks` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `last_duration_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_summary` VARCHAR(500) NULL DEFAULT NULL,
  `last_error` VARCHAR(500) NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `g2g_comm_hb_host` (`host`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
            } else {
                Schema::create('g2g_comm_heartbeat', function (Blueprint $t) {
                    $t->id();
                    $t->string('host', 120);
                    $t->dateTime('last_tick_at', 3)->nullable();
                    $t->dateTime('last_ok_at', 3)->nullable();
                    $t->unsignedBigInteger('ticks')->default(0);
                    $t->unsignedInteger('last_duration_ms')->default(0);
                    $t->string('last_summary', 500)->nullable();
                    $t->string('last_error', 500)->nullable();
                    $t->unique('host', 'g2g_comm_hb_host');
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_comm_heartbeat');
        Schema::dropIfExists('g2g_comm_event');
        Schema::dropIfExists('g2g_comm_message');
    }
};
