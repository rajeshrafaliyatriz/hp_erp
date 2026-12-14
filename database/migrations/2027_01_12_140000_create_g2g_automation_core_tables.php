<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Workflows and Schedules, the spine (Docs/platform-services/workflows-schedules/CONTRACT.md, section 3).
 *
 * One model for "what happens" (a workflow) and "how it starts" (manual, an event, or a schedule): an automation, its immutable versions, its schedule, and a ledger of runs and
 * steps, plus a heartbeat row per host so the screen can say whether the clock is alive.
 *
 *   g2g_automation            the definition: owner, scope, module, status, trigger kind
 *   g2g_automation_version    an immutable published copy; a run pins the version it started with
 *   g2g_automation_schedule   the rule, its zone and next_fire_at in UTC
 *   g2g_automation_run        one execution. UNIQUE(sub_institute_id, automation_id, dedupe_key) is what makes "runs exactly once" a fact of the database
 *   g2g_automation_run_step   one step of a run. UNIQUE(run_id, step_key)
 *   g2g_automation_heartbeat  one row per host: when the tick last ran
 *
 * ADDITIVE and guarded: each table is created only if it is absent, nothing existing is touched. No JSON column (live is MariaDB 10.1.48: LONGTEXT holds the JSON), no foreign
 * keys, no SKIP LOCKED, no generated columns (DB-RULES.md; tests/Unit/MariaDb101SafetyTest.php scans this file). Every unique key carries the tenant. Raw DDL states utf8mb4
 * (dev's database default is latin1). Timestamps are NULL DEFAULT NULL so MariaDB adds no ON UPDATE clause. EVERY INSTANT THE ENGINE COMPARES IS A PLAIN DATETIME HOLDING UTC:
 * the database server's own clock and zone are IST while PHP and the app are UTC (measured 14 Dec 2026), so the engine always binds a UTC literal and never uses SQL NOW().
 *
 * down() removes only what up() created, and only when the table is empty: it is for rehearsal on dev, and never drops a table that holds runs.
 *
 * RUN ON BOTH DATABASES, ONE AT A TIME, with the safeguards the owner set on 14 Dec 2026 (scratch probe, then the file, then SHOW CREATE TABLE compared with dev):
 *   php artisan migrate --path=database/migrations/2027_01_12_140000_create_g2g_automation_core_tables.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_12_140000_create_g2g_automation_core_tables.php
 */
return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = [
        'g2g_automation',
        'g2g_automation_version',
        'g2g_automation_schedule',
        'g2g_automation_run',
        'g2g_automation_run_step',
        'g2g_automation_heartbeat',
    ];

    public function up(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->upMariaDb();

            return;
        }

        $this->upPortable();
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            if (Schema::hasTable($table) && DB::table($table)->count() === 0) {
                Schema::drop($table);
            }
        }
    }

    private function upMariaDb(): void
    {
        $tail = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $ddl = [
            'g2g_automation' => "CREATE TABLE `g2g_automation` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                `name` VARCHAR(160) NOT NULL,
                `description` VARCHAR(500) NULL,
                `module` VARCHAR(24) NOT NULL DEFAULT 'platform',
                `scope_type` VARCHAR(12) NOT NULL DEFAULT 'tenant',
                `scope_ref` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `owner_user_id` BIGINT UNSIGNED NOT NULL,
                `status` VARCHAR(10) NOT NULL DEFAULT 'draft',
                `trigger_kind` VARCHAR(10) NOT NULL,
                `trigger_event` VARCHAR(96) NULL,
                `current_version_id` BIGINT UNSIGNED NULL,
                `draft_definition` LONGTEXT NULL,
                `activated_at` DATETIME(3) NULL,
                `paused_reason` VARCHAR(255) NULL,
                `template_key` VARCHAR(64) NULL,
                `created_by` BIGINT UNSIGNED NULL,
                `updated_by` BIGINT UNSIGNED NULL,
                `created_at` TIMESTAMP NULL DEFAULT NULL,
                `updated_at` TIMESTAMP NULL DEFAULT NULL,
                `deleted_at` TIMESTAMP NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `ga_tenant_status` (`sub_institute_id`, `status`),
                KEY `ga_tenant_module` (`sub_institute_id`, `module`),
                KEY `ga_tenant_owner` (`sub_institute_id`, `owner_user_id`),
                KEY `ga_trigger` (`trigger_kind`, `status`, `trigger_event`)
            ) $tail",

            'g2g_automation_version' => "CREATE TABLE `g2g_automation_version` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                `automation_id` BIGINT UNSIGNED NOT NULL,
                `version_no` INT UNSIGNED NOT NULL,
                `definition` LONGTEXT NOT NULL,
                `summary` VARCHAR(500) NULL,
                `published_by` BIGINT UNSIGNED NULL,
                `published_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `gav_tenant_automation_version` (`sub_institute_id`, `automation_id`, `version_no`)
            ) $tail",

            'g2g_automation_schedule' => "CREATE TABLE `g2g_automation_schedule` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                `automation_id` BIGINT UNSIGNED NOT NULL,
                `rule` VARCHAR(1000) NOT NULL,
                `timezone` VARCHAR(64) NOT NULL,
                `next_fire_at` DATETIME NULL,
                `last_fire_at` DATETIME NULL,
                `end_at` DATETIME NULL,
                `fired_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `overlap_policy` VARCHAR(10) NOT NULL DEFAULT 'skip',
                `misfire_policy` VARCHAR(10) NOT NULL DEFAULT 'fire_once',
                `misfire_grace_min` INT UNSIGNED NOT NULL DEFAULT 60,
                `active` TINYINT(1) NOT NULL DEFAULT 0,
                `created_at` TIMESTAMP NULL DEFAULT NULL,
                `updated_at` TIMESTAMP NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `gas_tenant_automation` (`sub_institute_id`, `automation_id`),
                KEY `gas_due` (`active`, `next_fire_at`)
            ) $tail",

            'g2g_automation_run' => "CREATE TABLE `g2g_automation_run` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                `automation_id` BIGINT UNSIGNED NOT NULL,
                `version_id` BIGINT UNSIGNED NOT NULL,
                `trigger_kind` VARCHAR(10) NOT NULL,
                `dedupe_key` VARCHAR(120) NOT NULL,
                `scheduled_for` DATETIME NULL,
                `event_id` BIGINT UNSIGNED NULL,
                `subject_user_id` BIGINT UNSIGNED NULL,
                `requested_by` BIGINT UNSIGNED NULL,
                `run_as_user_id` BIGINT UNSIGNED NOT NULL,
                `status` VARCHAR(12) NOT NULL DEFAULT 'queued',
                `reason` VARCHAR(255) NULL,
                `attempt` INT UNSIGNED NOT NULL DEFAULT 0,
                `reaped` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `manual_retries` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `not_before` DATETIME NULL,
                `wake_at` DATETIME NULL,
                `claimed_by` VARCHAR(120) NULL,
                `claimed_at` DATETIME(3) NULL,
                `lease_expires_at` DATETIME NULL,
                `context` LONGTEXT NULL,
                `summary` VARCHAR(500) NULL,
                `records_affected` INT UNSIGNED NOT NULL DEFAULT 0,
                `started_at` DATETIME(3) NULL,
                `finished_at` DATETIME(3) NULL,
                `created_at` TIMESTAMP NULL DEFAULT NULL,
                `updated_at` TIMESTAMP NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `gar_dedupe` (`sub_institute_id`, `automation_id`, `dedupe_key`),
                KEY `gar_queue` (`status`, `not_before`),
                KEY `gar_wake` (`status`, `wake_at`),
                KEY `gar_lease` (`status`, `lease_expires_at`),
                KEY `gar_automation` (`sub_institute_id`, `automation_id`, `created_at`),
                KEY `gar_tenant_time` (`sub_institute_id`, `created_at`)
            ) $tail",

            'g2g_automation_run_step' => "CREATE TABLE `g2g_automation_run_step` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `sub_institute_id` BIGINT UNSIGNED NOT NULL,
                `run_id` BIGINT UNSIGNED NOT NULL,
                `step_key` VARCHAR(40) NOT NULL,
                `step_type` VARCHAR(48) NOT NULL,
                `position` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `status` VARCHAR(12) NOT NULL DEFAULT 'pending',
                `attempt` INT UNSIGNED NOT NULL DEFAULT 0,
                `next_attempt_at` DATETIME NULL,
                `idempotency_key` VARCHAR(64) NOT NULL,
                `records_affected` INT UNSIGNED NOT NULL DEFAULT 0,
                `result` VARCHAR(1000) NULL,
                `error` VARCHAR(500) NULL,
                `started_at` DATETIME(3) NULL,
                `finished_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `gars_run_step` (`run_id`, `step_key`),
                KEY `gars_retry` (`status`, `next_attempt_at`),
                KEY `gars_tenant_run` (`sub_institute_id`, `run_id`)
            ) $tail",

            'g2g_automation_heartbeat' => "CREATE TABLE `g2g_automation_heartbeat` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `host` VARCHAR(120) NOT NULL,
                `last_tick_at` DATETIME(3) NOT NULL,
                `last_ok_at` DATETIME(3) NULL,
                `ticks` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `last_duration_ms` INT UNSIGNED NOT NULL DEFAULT 0,
                `last_summary` VARCHAR(500) NULL,
                `last_error` VARCHAR(500) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `gah_host` (`host`)
            ) $tail",
        ];

        foreach ($ddl as $table => $statement) {
            // Literal SHOW TABLES, as the other migrations of this effort do: the same answer on 10.1 and on 10.11, and no information_schema grammar to differ.
            if (empty(DB::select("SHOW TABLES LIKE '$table'"))) {
                DB::statement($statement);
            }
        }
    }

    private function upPortable(): void
    {
        if (! Schema::hasTable('g2g_automation')) {
            Schema::create('g2g_automation', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->string('name', 160);
                $table->string('description', 500)->nullable();
                $table->string('module', 24)->default('platform');
                $table->string('scope_type', 12)->default('tenant');
                $table->unsignedBigInteger('scope_ref')->default(0);
                $table->unsignedBigInteger('owner_user_id');
                $table->string('status', 10)->default('draft');
                $table->string('trigger_kind', 10);
                $table->string('trigger_event', 96)->nullable();
                $table->unsignedBigInteger('current_version_id')->nullable();
                $table->longText('draft_definition')->nullable();
                $table->dateTime('activated_at', 3)->nullable();
                $table->string('paused_reason', 255)->nullable();
                $table->string('template_key', 64)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->timestamp('deleted_at')->nullable();
                $table->index(['sub_institute_id', 'status'], 'ga_tenant_status');
                $table->index(['sub_institute_id', 'module'], 'ga_tenant_module');
                $table->index(['sub_institute_id', 'owner_user_id'], 'ga_tenant_owner');
                $table->index(['trigger_kind', 'status', 'trigger_event'], 'ga_trigger');
            });
        }

        if (! Schema::hasTable('g2g_automation_version')) {
            Schema::create('g2g_automation_version', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->unsignedBigInteger('automation_id');
                $table->unsignedInteger('version_no');
                $table->longText('definition');
                $table->string('summary', 500)->nullable();
                $table->unsignedBigInteger('published_by')->nullable();
                $table->dateTime('published_at', 3)->nullable();
                $table->unique(['sub_institute_id', 'automation_id', 'version_no'], 'gav_tenant_automation_version');
            });
        }

        if (! Schema::hasTable('g2g_automation_schedule')) {
            Schema::create('g2g_automation_schedule', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->unsignedBigInteger('automation_id');
                $table->string('rule', 1000);
                $table->string('timezone', 64);
                $table->dateTime('next_fire_at')->nullable();
                $table->dateTime('last_fire_at')->nullable();
                $table->dateTime('end_at')->nullable();
                $table->unsignedInteger('fired_count')->default(0);
                $table->string('overlap_policy', 10)->default('skip');
                $table->string('misfire_policy', 10)->default('fire_once');
                $table->unsignedInteger('misfire_grace_min')->default(60);
                $table->unsignedTinyInteger('active')->default(0);
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->unique(['sub_institute_id', 'automation_id'], 'gas_tenant_automation');
                $table->index(['active', 'next_fire_at'], 'gas_due');
            });
        }

        if (! Schema::hasTable('g2g_automation_run')) {
            Schema::create('g2g_automation_run', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->unsignedBigInteger('automation_id');
                $table->unsignedBigInteger('version_id');
                $table->string('trigger_kind', 10);
                $table->string('dedupe_key', 120);
                $table->dateTime('scheduled_for')->nullable();
                $table->unsignedBigInteger('event_id')->nullable();
                $table->unsignedBigInteger('subject_user_id')->nullable();
                $table->unsignedBigInteger('requested_by')->nullable();
                $table->unsignedBigInteger('run_as_user_id');
                $table->string('status', 12)->default('queued');
                $table->string('reason', 255)->nullable();
                $table->unsignedInteger('attempt')->default(0);
                $table->unsignedTinyInteger('reaped')->default(0);
                $table->unsignedTinyInteger('manual_retries')->default(0);
                $table->dateTime('not_before')->nullable();
                $table->dateTime('wake_at')->nullable();
                $table->string('claimed_by', 120)->nullable();
                $table->dateTime('claimed_at', 3)->nullable();
                $table->dateTime('lease_expires_at')->nullable();
                $table->longText('context')->nullable();
                $table->string('summary', 500)->nullable();
                $table->unsignedInteger('records_affected')->default(0);
                $table->dateTime('started_at', 3)->nullable();
                $table->dateTime('finished_at', 3)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->unique(['sub_institute_id', 'automation_id', 'dedupe_key'], 'gar_dedupe');
                $table->index(['status', 'not_before'], 'gar_queue');
                $table->index(['status', 'wake_at'], 'gar_wake');
                $table->index(['status', 'lease_expires_at'], 'gar_lease');
                $table->index(['sub_institute_id', 'automation_id', 'created_at'], 'gar_automation');
                $table->index(['sub_institute_id', 'created_at'], 'gar_tenant_time');
            });
        }

        if (! Schema::hasTable('g2g_automation_run_step')) {
            Schema::create('g2g_automation_run_step', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->unsignedBigInteger('run_id');
                $table->string('step_key', 40);
                $table->string('step_type', 48);
                $table->unsignedSmallInteger('position')->default(0);
                $table->string('status', 12)->default('pending');
                $table->unsignedInteger('attempt')->default(0);
                $table->dateTime('next_attempt_at')->nullable();
                $table->string('idempotency_key', 64);
                $table->unsignedInteger('records_affected')->default(0);
                $table->string('result', 1000)->nullable();
                $table->string('error', 500)->nullable();
                $table->dateTime('started_at', 3)->nullable();
                $table->dateTime('finished_at', 3)->nullable();
                $table->unique(['run_id', 'step_key'], 'gars_run_step');
                $table->index(['status', 'next_attempt_at'], 'gars_retry');
                $table->index(['sub_institute_id', 'run_id'], 'gars_tenant_run');
            });
        }

        if (! Schema::hasTable('g2g_automation_heartbeat')) {
            Schema::create('g2g_automation_heartbeat', function (Blueprint $table) {
                $table->id();
                $table->string('host', 120);
                $table->dateTime('last_tick_at', 3);
                $table->dateTime('last_ok_at', 3)->nullable();
                $table->unsignedBigInteger('ticks')->default(0);
                $table->unsignedInteger('last_duration_ms')->default(0);
                $table->string('last_summary', 500)->nullable();
                $table->string('last_error', 500)->nullable();
                $table->unique('host', 'gah_host');
            });
        }
    }
};
