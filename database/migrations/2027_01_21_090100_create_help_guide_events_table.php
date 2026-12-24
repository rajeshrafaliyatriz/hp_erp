<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HELP GUIDE / SUPPORT, migration 2 of 3 (Docs/platform-services/help-guide/02-CONTRACT.md section 2.2): `help_guide_events`, what readers did, so an author can see what to fix.
 *
 * Checked against: PHPUnit (in-memory sqlite) only. NOT yet run on dev (`mysql`, MariaDB 10.11) or on db3 (`live`, MariaDB 10.1.48): the lead applies it, one file at a time, with the
 * owner's "go" for db3.
 *
 * One row per thing a reader did: `open` (opened a guide), `helpful_yes` / `helpful_no` (answered "Was this useful?") and `search_zero` (searched and found nothing, so the search text is
 * what the authors should write a guide about). The search text is stored as typed, trimmed to 191 characters. Nothing else about the person is stored: the organisation and the user id
 * are there so that an organisation's authors read only their own organisation's events and one person cannot be counted twice by the same click.
 *
 *   KEY (kind, created_at)   "the last 90 days of one kind"
 *   KEY (entry_id)           "what happened to this guide"
 *
 * No foreign keys (DB-RULES 5: the entry may be soft-deleted, and a deleted guide's history is still history). Guarded and repeatable. Raw CREATE TABLE for mysql / mariadb (charset
 * stated, timestamps NULL DEFAULT NULL), Blueprint for sqlite. `down()` drops only this table.
 *
 *   php artisan migrate --path=database/migrations/2027_01_21_090100_create_help_guide_events_table.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_21_090100_create_help_guide_events_table.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('help_guide_events')) {
            return;
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(<<<'SQL'
CREATE TABLE `help_guide_events` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `entry_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `kind` VARCHAR(20) NOT NULL,
  `query` VARCHAR(191) NULL DEFAULT NULL,
  `module_link` VARCHAR(191) NULL DEFAULT NULL,
  `sub_institute_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `hg_events_kind_created_idx` (`kind`, `created_at`),
  KEY `hg_events_entry_idx` (`entry_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

            return;
        }

        Schema::create('help_guide_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('entry_id')->nullable();
            $table->string('kind', 20);
            $table->string('query', 191)->nullable();
            $table->string('module_link', 191)->nullable();
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamp('created_at')->nullable();

            $table->index(['kind', 'created_at'], 'hg_events_kind_created_idx');
            $table->index('entry_id', 'hg_events_entry_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('help_guide_events');
    }
};
