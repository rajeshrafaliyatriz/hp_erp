<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FIELD SETTINGS, STEP 2 - everything about a custom field that does not belong on the old definition table (docs/platform-services/field-settings/CONTRACT.md section 6).
 *
 * One row per field, keyed by the field's id (a 1:1 side table, so the shared legacy table `tblcustom_fields` stays narrow):
 *   view_roles / edit_roles   role keys, comma separated ("administrator,hr_manager"); empty = whoever may view / edit the record
 *   sensitive                 hide the answers in lists and downloads
 *   section_key               which section of the form the field sits in
 *   origin_sub_institute_id   the organisation a field was made in before it was offered to the platform
 *
 * A NEW table: no foreign key (DB-RULES.md), `ROW_FORMAT=DYNAMIC` (live's default is COMPACT), no JSON (live is MariaDB 10.1.48), strings at most 191. Guarded by information_schema, raw DDL
 * for MariaDB/MySQL and Blueprint for the sqlite database the PHPUnit suite runs on. Safe to run twice.
 *
 *   php artisan migrate --path=database/migrations/2027_01_16_091000_create_g2g_field_meta.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_16_091000_create_g2g_field_meta.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->tableExists('g2g_field_meta')) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            Schema::create('g2g_field_meta', function (Blueprint $table) {
                $table->unsignedBigInteger('field_id')->primary();
                $table->text('view_roles')->nullable();
                $table->text('edit_roles')->nullable();
                $table->tinyInteger('sensitive')->default(0);
                $table->string('section_key', 64)->nullable();
                $table->unsignedBigInteger('origin_sub_institute_id')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
            });

            return;
        }

        DB::statement(<<<'SQL'
CREATE TABLE `g2g_field_meta` (
  `field_id` BIGINT UNSIGNED NOT NULL,
  `view_roles` TEXT NULL,
  `edit_roles` TEXT NULL,
  `sensitive` TINYINT(1) NOT NULL DEFAULT 0,
  `section_key` VARCHAR(64) NULL DEFAULT NULL,
  `origin_sub_institute_id` BIGINT UNSIGNED NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`field_id`)
) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    /** Reverses ONLY what this file created. */
    public function down(): void
    {
        Schema::dropIfExists('g2g_field_meta');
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
