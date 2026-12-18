<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FIELD SETTINGS, STEP 4 - a removed choice is hidden, never deleted (docs/platform-services/field-settings/CONTRACT.md section 6).
 *
 * `tblfields_data` holds the choices of a pick-one / pick-several field (field_id, display_text, display_value). Today the editor DELETES every row of a field and inserts the list again on
 * every edit, so an answer whose choice was removed has no label to show. One column, `is_active TINYINT(1) NOT NULL DEFAULT 1`, lets the new editor hide a choice instead: old
 * answers stay readable, and a hidden choice is simply not offered to new answers. Every existing row becomes active, so nothing changes today. (The table has no tenant column and no
 * order column: choices are shown in id order.)
 *
 * STRICTLY ADDITIVE (docs/agentic-crm/DB-RULES.md). Guarded by information_schema (Schema::hasColumn() throws on live's MariaDB 10.1.48). Raw DDL for MariaDB/MySQL, Blueprint for sqlite.
 * Safe to run twice.
 *
 *   php artisan migrate --path=database/migrations/2027_01_16_093000_add_active_flag_to_tblfields_data.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_16_093000_add_active_flag_to_tblfields_data.php
 */
return new class extends Migration
{
    private const TABLE = 'tblfields_data';

    public function up(): void
    {
        if (! $this->tableExists(self::TABLE) || $this->columnExists(self::TABLE, 'is_active')) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->tinyInteger('is_active')->default(1);
            });

            return;
        }

        DB::statement('ALTER TABLE `' . self::TABLE . '` ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1');
    }

    /** Reverses ONLY what this file created. */
    public function down(): void
    {
        if (! $this->tableExists(self::TABLE) || ! $this->columnExists(self::TABLE, 'is_active')) {
            return;
        }

        DB::getDriverName() === 'sqlite'
            ? DB::statement('ALTER TABLE "' . self::TABLE . '" DROP COLUMN "is_active"')
            : DB::statement('ALTER TABLE `' . self::TABLE . '` DROP COLUMN `is_active`');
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
