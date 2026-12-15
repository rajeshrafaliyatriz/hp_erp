<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AUDIT LOG, STEP 2 - the seals (see App\Domain\Audit\AuditIntegrity).
 *
 * One row seals a run of events: the first and last event id, how many, a SHA-256 digest of their stored form, and an HMAC over that digest chained to the previous seal.
 * `sub_institute_id` is 0 (a seal covers every organisation's events in its range) and is in the unique key as DB-RULES require.
 *
 * Additive, guarded by information_schema (live is MariaDB 10.1), raw DDL for MariaDB and Blueprint for sqlite, safe to run twice. No foreign key, no JSON.
 *   php artisan migrate --path=database/migrations/2027_01_15_091000_create_g2g_audit_seal.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->tableExists('g2g_audit_seal')) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            Schema::create('g2g_audit_seal', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('sub_institute_id')->default(0);
                $table->unsignedBigInteger('from_event_id');
                $table->unsignedBigInteger('to_event_id');
                $table->unsignedInteger('event_count');
                $table->string('digest', 64);
                $table->string('seal', 64);
                $table->string('prev_seal', 64)->nullable();
                $table->dateTime('created_at', 3)->nullable();
                $table->unique(['sub_institute_id', 'from_event_id'], 'uq_audit_seal');
                $table->index('to_event_id', 'idx_audit_seal_to');
            });

            return;
        }

        DB::statement(<<<'SQL'
CREATE TABLE `g2g_audit_seal` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `from_event_id` BIGINT UNSIGNED NOT NULL,
  `to_event_id` BIGINT UNSIGNED NOT NULL,
  `event_count` INT UNSIGNED NOT NULL,
  `digest` CHAR(64) NOT NULL,
  `seal` CHAR(64) NOT NULL,
  `prev_seal` CHAR(64) NULL DEFAULT NULL,
  `created_at` DATETIME(3) NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_audit_seal` (`sub_institute_id`, `from_event_id`),
  KEY `idx_audit_seal_to` (`to_event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_audit_seal');
    }

    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
};
