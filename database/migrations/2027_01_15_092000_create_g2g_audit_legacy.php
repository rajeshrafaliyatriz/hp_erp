<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AUDIT LOG, STEP 3 - the old audit trails get a home in the central log.
 *
 * Three modules kept their own trail long before the Audit Log existed: `s_competency_activity_log`, `s_performance_activity_log` and `talent_onboarding_activity_log`. Their rows
 * are copied (by `php artisan audit:backfill`) into THIS table, which the audit API lists next to `g2g_event`.
 *
 * Why not into `g2g_event`: the Automation engine and other consumers REACT to new events, so an imported old row there would trigger reactions to something that happened months ago.
 * Why a separate table that is not append-only: it is a staging copy. The source tables are never touched, every import carries a `batch_id`, and `--rollback=<batch>` deletes exactly
 * that batch. The same old row can only be copied once: UNIQUE (sub_institute_id, source_table, source_id).
 *
 * The read columns are the SAME as the event store's (occurred_at, type, module, ..., summary, data_quality) so the read side applies one visibility scope and one set of filters to both.
 * `detail` holds the old row exactly as it was (every column, JSON text in a LONGTEXT), so nothing the old trail said is lost and nothing is invented.
 *
 * STRICTLY ADDITIVE (docs/agentic-crm/DB-RULES.md): one new table, nothing else is touched. No JSON column, no generated column, no foreign key (live is MariaDB 10.1.48). Every
 * statement is guarded by information_schema, because Schema::hasTable() throws on the 10.1 connection. Raw DDL for MariaDB/MySQL, Blueprint for the sqlite database the PHPUnit
 * suite runs on. Safe to run twice.
 *
 * RUN ONE FILE AT A TIME:
 *   php artisan migrate --path=database/migrations/2027_01_15_092000_create_g2g_audit_legacy.php
 *   (db3/live only with the owner's word: --database=live --path=...)
 */
return new class extends Migration
{
    private const TABLE = 'g2g_audit_legacy';

    public function up(): void
    {
        if ($this->tableExists(self::TABLE)) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            Schema::create(self::TABLE, function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('sub_institute_id');
                $table->string('source_table', 64);
                $table->unsignedBigInteger('source_id');
                $table->string('batch_id', 40);
                $table->dateTime('imported_at', 3);
                $table->dateTime('occurred_at', 3);
                $table->string('type', 96);
                $table->string('module', 40)->nullable();
                $table->string('sub_module', 60)->nullable();
                $table->string('tier', 12)->nullable();
                $table->string('outcome', 10)->nullable();
                $table->string('actor_kind', 12)->nullable();
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('actor_label', 160)->nullable();
                $table->unsignedBigInteger('acting_for_id')->nullable();
                $table->string('acting_for_label', 160)->nullable();
                $table->string('subject_label', 255)->nullable();
                $table->unsignedBigInteger('subject_user_id')->nullable();
                $table->string('entity_type', 100)->nullable();
                $table->unsignedBigInteger('entity_id')->nullable();
                $table->string('summary', 500)->nullable();
                $table->string('data_quality', 12)->default('legacy');
                $table->longText('detail')->nullable();
                $table->unique(['sub_institute_id', 'source_table', 'source_id'], 'uq_audit_legacy_source');
                $table->index(['sub_institute_id', 'occurred_at', 'id'], 'idx_legacy_t_time');
                $table->index(['sub_institute_id', 'module', 'occurred_at'], 'idx_legacy_t_module_time');
                $table->index(['sub_institute_id', 'actor_id', 'occurred_at'], 'idx_legacy_t_actor_time');
                $table->index(['sub_institute_id', 'subject_user_id', 'occurred_at'], 'idx_legacy_t_subuser_time');
                $table->index(['sub_institute_id', 'entity_type', 'entity_id', 'occurred_at'], 'idx_legacy_t_entity_time');
                $table->index(['batch_id'], 'idx_legacy_batch');
            });

            return;
        }

        DB::statement(<<<'SQL'
CREATE TABLE `g2g_audit_legacy` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `source_table` VARCHAR(64) NOT NULL,
  `source_id` BIGINT UNSIGNED NOT NULL,
  `batch_id` VARCHAR(40) NOT NULL,
  `imported_at` DATETIME(3) NOT NULL,
  `occurred_at` DATETIME(3) NOT NULL,
  `type` VARCHAR(96) NOT NULL,
  `module` VARCHAR(40) NULL DEFAULT NULL,
  `sub_module` VARCHAR(60) NULL DEFAULT NULL,
  `tier` VARCHAR(12) NULL DEFAULT NULL,
  `outcome` VARCHAR(10) NULL DEFAULT NULL,
  `actor_kind` VARCHAR(12) NULL DEFAULT NULL,
  `actor_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `actor_label` VARCHAR(160) NULL DEFAULT NULL,
  `acting_for_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `acting_for_label` VARCHAR(160) NULL DEFAULT NULL,
  `subject_label` VARCHAR(255) NULL DEFAULT NULL,
  `subject_user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `entity_type` VARCHAR(100) NULL DEFAULT NULL,
  `entity_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `summary` VARCHAR(500) NULL DEFAULT NULL,
  `data_quality` VARCHAR(12) NOT NULL DEFAULT 'legacy',
  `detail` LONGTEXT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_audit_legacy_source` (`sub_institute_id`, `source_table`, `source_id`),
  KEY `idx_legacy_t_time` (`sub_institute_id`, `occurred_at`, `id`),
  KEY `idx_legacy_t_module_time` (`sub_institute_id`, `module`, `occurred_at`),
  KEY `idx_legacy_t_actor_time` (`sub_institute_id`, `actor_id`, `occurred_at`),
  KEY `idx_legacy_t_subuser_time` (`sub_institute_id`, `subject_user_id`, `occurred_at`),
  KEY `idx_legacy_t_entity_time` (`sub_institute_id`, `entity_type`, `entity_id`, `occurred_at`),
  KEY `idx_legacy_batch` (`batch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    /** Reverses ONLY what this file created. It drops the copy, never a source table. */
    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }

    /** information_schema directly: Schema::hasTable() throws on live's MariaDB 10.1. sqlite has no information_schema. */
    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
};
