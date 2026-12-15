<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FIELD SETTINGS, STEP 6 - the ready-made format of a short-text field (docs/platform-services/field-settings/CONTRACT.md section 6).
 *
 * `g2g_field_meta.preset` holds the name of a ready-made format a Short text field must match: `pincode` or `pan` (a phone number and an e-mail address are TYPES of their own and
 * need no preset). It lives here, and not in `tblcustom_fields.validation_pattern`, because that old column is a free-form regular expression the older code runs as one: a
 * preset name put there would be taken for a pattern and refuse every answer. One nullable column on a table that did not exist yesterday and is empty today.
 *
 * STRICTLY ADDITIVE (docs/agentic-crm/DB-RULES.md). Guarded by information_schema (Schema::hasColumn() throws on live's MariaDB 10.1.48). Raw DDL for MariaDB/MySQL, Blueprint for
 * sqlite. Safe to run twice.
 *
 *   php artisan migrate --path=database/migrations/2027_01_16_095000_add_preset_to_g2g_field_meta.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_16_095000_add_preset_to_g2g_field_meta.php
 */
return new class extends Migration
{
    private const TABLE = 'g2g_field_meta';

    public function up(): void
    {
        if (! $this->tableExists(self::TABLE) || $this->columnExists(self::TABLE, 'preset')) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->string('preset', 32)->nullable();
            });

            return;
        }

        DB::statement('ALTER TABLE `' . self::TABLE . '` ADD COLUMN `preset` VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL');
    }

    /** Reverses ONLY what this file created. */
    public function down(): void
    {
        if (! $this->tableExists(self::TABLE) || ! $this->columnExists(self::TABLE, 'preset')) {
            return;
        }

        DB::getDriverName() === 'sqlite'
            ? DB::statement('ALTER TABLE "' . self::TABLE . '" DROP COLUMN "preset"')
            : DB::statement('ALTER TABLE `' . self::TABLE . '` DROP COLUMN `preset`');
    }

    /** information_schema directly: Schema::hasTable() throws on live's MariaDB 10.1. sqlite has no information_schema. */
    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }

    private function columnExists(string $table, string $column): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasColumn($table, $column);
        }

        return DB::select('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [$table, $column]) !== [];
    }
};
