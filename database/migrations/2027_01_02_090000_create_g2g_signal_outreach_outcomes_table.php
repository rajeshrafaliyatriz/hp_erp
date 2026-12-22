<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * PROPOSED, NOT EXECUTED. The outcome ledger of Signals outreach: what actually happened to a message written to a person found for a signal's company.
 *
 * One row per (message, outcome), append-only, never edited. Each row records the chain the outcome was traced through (outreach message -> GTM contact -> signal contact ->
 * company / signal -> product) using only pointers that already exist; a pointer that does not resolve is NULL and the row says link_status = 'unlinked'.
 * `outcome` is one of: reply_positive | reply_negative | reply_optout | reply_auto | reply_unclear | bounce_hard | bounce_soft | complaint.
 * UNIQUE (sub_institute_id, message_id, outcome) is the idempotency key: the same message and outcome is recorded once.
 * It is a ledger of evidence, NOT a score: nothing here changes a signal's priority, confidence or qualification.
 *
 * ADDITIVE and idempotent. No foreign keys and no JSON column (MariaDB 10.1 on live). Code that reads/writes it degrades safely (does nothing) while the table is absent.
 *
 *   php artisan migrate --path=database/migrations/2027_01_02_090000_create_g2g_signal_outreach_outcomes_table.php      (only after the owner's go)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            if (empty(DB::select("SHOW TABLES LIKE 'g2g_signal_outreach_outcomes'"))) {
                DB::statement("CREATE TABLE `g2g_signal_outreach_outcomes` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `message_id` BIGINT UNSIGNED NOT NULL,
                    `gtm_contact_id` BIGINT UNSIGNED NULL,
                    `signal_contact_id` BIGINT UNSIGNED NULL,
                    `company_id` BIGINT UNSIGNED NULL,
                    `opportunity_id` BIGINT UNSIGNED NULL,
                    `product_master_id` BIGINT UNSIGNED NULL,
                    `outcome` VARCHAR(20) NOT NULL,
                    `link_status` VARCHAR(10) NOT NULL DEFAULT 'unlinked',
                    `basis` VARCHAR(80) NULL,
                    `inbound_event_id` BIGINT UNSIGNED NULL,
                    `detail` VARCHAR(255) NULL,
                    `occurred_at` DATETIME NULL,
                    `created_at` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `g2g_soo_unique` (`sub_institute_id`, `message_id`, `outcome`),
                    KEY `g2g_soo_tenant_opp` (`sub_institute_id`, `opportunity_id`),
                    KEY `g2g_soo_tenant_person` (`sub_institute_id`, `signal_contact_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            }

            return;
        }

        if (! Schema::hasTable('g2g_signal_outreach_outcomes')) {
            Schema::create('g2g_signal_outreach_outcomes', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('sub_institute_id');
                $t->unsignedBigInteger('message_id');
                $t->unsignedBigInteger('gtm_contact_id')->nullable();
                $t->unsignedBigInteger('signal_contact_id')->nullable();
                $t->unsignedBigInteger('company_id')->nullable();
                $t->unsignedBigInteger('opportunity_id')->nullable();
                $t->unsignedBigInteger('product_master_id')->nullable();
                $t->string('outcome', 20);
                $t->string('link_status', 10)->default('unlinked');
                $t->string('basis', 80)->nullable();
                $t->unsignedBigInteger('inbound_event_id')->nullable();
                $t->string('detail', 255)->nullable();
                $t->dateTime('occurred_at')->nullable();
                $t->timestamp('created_at')->nullable();
                $t->unique(['sub_institute_id', 'message_id', 'outcome'], 'g2g_soo_unique');
                $t->index(['sub_institute_id', 'opportunity_id'], 'g2g_soo_tenant_opp');
                $t->index(['sub_institute_id', 'signal_contact_id'], 'g2g_soo_tenant_person');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_signal_outreach_outcomes');
    }
};
