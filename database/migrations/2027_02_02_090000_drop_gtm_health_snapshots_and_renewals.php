<?php

use App\Support\GtmMigrationSupport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Customer Success is gone (25 Dec 2026; Docs/agentic-crm/briefs/CHAIN-B-removals.md): an organization is the customer. The two tables only it used are dropped:
 *
 *   gtm_renewals           the renewals people entered against a customer account
 *   gtm_health_snapshots   one computed health score per customer account per day
 *
 * NOT dropped: gtm_accounts (its `customer` stage is shared by segments, GTM reports and Account 360), gtm_deals, gtm_activities and every other gtm_ table.
 *
 * RUN IT ONLY AFTER THE NEW BACKEND IS DEPLOYED AND `gtm:tick --daily` HAS RUN ON IT: the old scheduler's daily pass reads gtm_renewals and writes gtm_health_snapshots, and the old task-link sweep
 * (every ten minutes) reads gtm_renewals, so a missing table would fail both. Live held 0 rows in each on 25 Dec 2026; dump a table first if it holds any (`gtm:retire-gtm-screens` prints the
 * counts). One file at a time, never an unscoped migrate, a `zz_probe_*` table first on live (DB-RULES):
 *
 *   php artisan migrate --path=database/migrations/2027_02_02_090000_drop_gtm_health_snapshots_and_renewals.php
 *
 * GUARDED AND REPEATABLE: each table is dropped only when it exists (information_schema check, the form that works on both hosts: DB-RULES), so a second run does nothing and a host that never had
 * the tables skips them. RAW DDL on MySQL and MariaDB (10.1 safe: no JSON, no generated columns), the portable Schema call on sqlite (the PHPUnit database).
 *
 * down() recreates BOTH tables EMPTY, with the exact columns and indexes 2026_10_11_120000_gtm_customers created. The rows are not brought back.
 */
return new class extends Migration
{
    use GtmMigrationSupport;

    private function isMariaDb(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    public function up(): void
    {
        foreach (['gtm_health_snapshots', 'gtm_renewals'] as $table) {
            if (! $this->has($table)) {
                continue;
            }
            if ($this->isMariaDb()) {
                DB::statement('DROP TABLE `'.$table.'`');
            } else {
                Schema::drop($table);
            }
        }
    }

    public function down(): void
    {
        if (! $this->has('gtm_renewals')) {
            if ($this->isMariaDb()) {
                DB::statement('CREATE TABLE `gtm_renewals` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `account_id` BIGINT UNSIGNED NOT NULL,
                    `deal_id` BIGINT UNSIGNED NULL,
                    `name` VARCHAR(191) NOT NULL,
                    `amount` DECIMAL(14,2) NULL,
                    `currency` CHAR(3) NULL,
                    `renewal_date` DATE NOT NULL,
                    `status` VARCHAR(12) NOT NULL DEFAULT \'upcoming\',
                    `owner_user_id` BIGINT UNSIGNED NULL,
                    `closed_at` TIMESTAMP NULL,
                    `outcome_note` TEXT NULL,
                    `created_by` BIGINT UNSIGNED NULL,
                    `created_at` TIMESTAMP NULL,
                    `updated_at` TIMESTAMP NULL,
                    `deleted_at` TIMESTAMP NULL,
                    PRIMARY KEY (`id`),
                    KEY `gtm_renewals_tenant_status_date_idx` (`sub_institute_id`, `status`, `renewal_date`),
                    KEY `gtm_renewals_tenant_account_idx` (`sub_institute_id`, `account_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            } else {
                Schema::create('gtm_renewals', function (Blueprint $t) {
                    $t->id();
                    $t->unsignedBigInteger('sub_institute_id');
                    $t->unsignedBigInteger('account_id');
                    $t->unsignedBigInteger('deal_id')->nullable();
                    $t->string('name', 191);
                    $t->decimal('amount', 14, 2)->nullable();
                    $t->char('currency', 3)->nullable();
                    $t->date('renewal_date');
                    $t->string('status', 12)->default('upcoming');
                    $t->unsignedBigInteger('owner_user_id')->nullable();
                    $t->timestamp('closed_at')->nullable();
                    $t->text('outcome_note')->nullable();
                    $t->unsignedBigInteger('created_by')->nullable();
                    $t->timestamps();
                    $t->softDeletes();

                    $t->index(['sub_institute_id', 'status', 'renewal_date'], 'gtm_renewals_tenant_status_date_idx');
                    $t->index(['sub_institute_id', 'account_id'], 'gtm_renewals_tenant_account_idx');
                });
            }
        }

        if (! $this->has('gtm_health_snapshots')) {
            if ($this->isMariaDb()) {
                DB::statement('CREATE TABLE `gtm_health_snapshots` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `account_id` BIGINT UNSIGNED NOT NULL,
                    `snapshot_date` DATE NOT NULL,
                    `score` TINYINT UNSIGNED NULL,
                    `band` VARCHAR(12) NOT NULL,
                    `components` LONGTEXT NOT NULL,
                    `created_at` TIMESTAMP NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `gtm_health_snapshots_unique` (`sub_institute_id`, `account_id`, `snapshot_date`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            } else {
                Schema::create('gtm_health_snapshots', function (Blueprint $t) {
                    $t->id();
                    $t->unsignedBigInteger('sub_institute_id');
                    $t->unsignedBigInteger('account_id');
                    $t->date('snapshot_date');
                    $t->unsignedTinyInteger('score')->nullable();
                    $t->string('band', 12);
                    $t->longText('components');
                    $t->timestamp('created_at')->nullable();

                    $t->unique(['sub_institute_id', 'account_id', 'snapshot_date'], 'gtm_health_snapshots_unique');
                });
            }
        }
    }
};
