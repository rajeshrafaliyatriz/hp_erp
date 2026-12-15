<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FIELD SETTINGS, STEP 3 - one organisation's on / off choice for a field that is OFFERED to every organisation (docs/platform-services/field-settings/CONTRACT.md section 6).
 *
 * A platform field (scope 'platform') is visible to an organisation only when this table holds an "on" row for it (the owner's decision of 15 Dec 2026: Offer + ON/OFF, never forced).
 * The organisation a field was made in gets an "on" row at promotion, so nothing changes for it. The answers never move: every answer already carries its record's own organisation.
 *
 * A NEW table: `sub_institute_id` NOT NULL and part of the unique key (DB-RULES.md), no foreign key, `ROW_FORMAT=DYNAMIC`, strings at most 191, no JSON (live is MariaDB 10.1.48).
 * Guarded by information_schema, raw DDL for MariaDB/MySQL and Blueprint for sqlite. Safe to run twice.
 *
 *   php artisan migrate --path=database/migrations/2027_01_16_092000_create_g2g_field_org_state.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_16_092000_create_g2g_field_org_state.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->tableExists('g2g_field_org_state')) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            Schema::create('g2g_field_org_state', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('field_id');
                $table->unsignedBigInteger('sub_institute_id');
                $table->tinyInteger('enabled')->default(1);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
                $table->unique(['sub_institute_id', 'field_id'], 'uq_field_org_state');
                $table->index('field_id', 'idx_field_org_state_field');
            });

            return;
        }

        DB::statement(<<<'SQL'
CREATE TABLE `g2g_field_org_state` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `field_id` BIGINT UNSIGNED NOT NULL,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_field_org_state` (`sub_institute_id`, `field_id`),
  KEY `idx_field_org_state_field` (`field_id`)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    /** Reverses ONLY what this file created. */
    public function down(): void
    {
        Schema::dropIfExists('g2g_field_org_state');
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
