<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FIELD SETTINGS, STEP 1 - three columns on the definition table `tblcustom_fields` (docs/platform-services/field-settings/CONTRACT.md section 6).
 *
 *   scope      'org' (this organisation's own field), 'group' (an organisation and its branches) or 'platform' (offered to every organisation; each switches it on or off).
 *              NOT NULL DEFAULT 'org', so every existing row keeps meaning exactly what it meant. Legacy `common_to_all = 1` rows stay `org` here and keep their legacy meaning ("on for
 *              everyone": other readers rely on it), which is why an offered field never uses that flag.
 *   help_text  one line of help under the field, up to 255 characters (the old `field_message` is cut at 50 by the code).
 *   live_key   "<organisation>|<record>|<name>" while the field is active, NULL once it is hidden or removed. A UNIQUE index on it makes a duplicate name impossible even when two
 *              requests race (today the clash check is read-then-insert and the table has no unique key). Several NULLs are allowed, so the existing rows are valid before the
 *              backfill command (`fields:backfill-live-key`) fills the active ones.
 *
 * STRICTLY ADDITIVE (docs/agentic-crm/DB-RULES.md): nothing dropped, renamed or retyped; no JSON, no generated column, no foreign key (live is MariaDB 10.1.48, ROW_FORMAT COMPACT for
 * this table, so the longest indexed string is varchar(191) utf8mb4 = 764 bytes under the 767-byte prefix limit). Every statement is guarded by information_schema, because
 * Schema::hasTable() and Schema::hasColumn() throw on the 10.1 connection. Raw DDL for MariaDB/MySQL, Blueprint for the sqlite database the PHPUnit suite runs on. Safe to run twice.
 *
 * RUN ONE FILE AT A TIME (dev first, then db3 when its tests pass):
 *   php artisan migrate --path=database/migrations/2027_01_16_090000_add_scope_and_help_to_tblcustom_fields.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_16_090000_add_scope_and_help_to_tblcustom_fields.php
 */
return new class extends Migration
{
    private const TABLE = 'tblcustom_fields';

    private const UNIQUE = 'uq_custom_fields_live_key';

    public function up(): void
    {
        if (! $this->tableExists(self::TABLE)) {
            return;
        }

        $sqlite = DB::getDriverName() === 'sqlite';

        if ($sqlite) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                if (! $this->columnExists(self::TABLE, 'scope')) {
                    $table->string('scope', 12)->default('org');
                }
                if (! $this->columnExists(self::TABLE, 'help_text')) {
                    $table->string('help_text', 255)->nullable();
                }
                if (! $this->columnExists(self::TABLE, 'live_key')) {
                    $table->string('live_key', 191)->nullable();
                }
            });
            if (! $this->indexExists(self::TABLE, self::UNIQUE)) {
                DB::statement('CREATE UNIQUE INDEX "' . self::UNIQUE . '" ON "' . self::TABLE . '" ("live_key")');
            }

            return;
        }

        $parts = [];
        if (! $this->columnExists(self::TABLE, 'scope')) {
            $parts[] = "ADD COLUMN `scope` VARCHAR(12) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'org'";
        }
        if (! $this->columnExists(self::TABLE, 'help_text')) {
            $parts[] = 'ADD COLUMN `help_text` VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL';
        }
        if (! $this->columnExists(self::TABLE, 'live_key')) {
            $parts[] = 'ADD COLUMN `live_key` VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL';
        }
        if ($parts !== []) {
            DB::statement('ALTER TABLE `' . self::TABLE . '` ' . implode(', ', $parts));
        }
        if (! $this->indexExists(self::TABLE, self::UNIQUE)) {
            DB::statement('ALTER TABLE `' . self::TABLE . '` ADD UNIQUE INDEX `' . self::UNIQUE . '` (`live_key`)');
        }
    }

    /** Reverses ONLY what this file created: the index first, then the three columns. */
    public function down(): void
    {
        if (! $this->tableExists(self::TABLE)) {
            return;
        }

        $sqlite = DB::getDriverName() === 'sqlite';

        if ($this->indexExists(self::TABLE, self::UNIQUE)) {
            $sqlite
                ? DB::statement('DROP INDEX "' . self::UNIQUE . '"')
                : DB::statement('ALTER TABLE `' . self::TABLE . '` DROP INDEX `' . self::UNIQUE . '`');
        }

        foreach (['live_key', 'help_text', 'scope'] as $column) {
            if ($this->columnExists(self::TABLE, $column)) {
                $sqlite
                    ? DB::statement('ALTER TABLE "' . self::TABLE . '" DROP COLUMN "' . $column . '"')
                    : DB::statement('ALTER TABLE `' . self::TABLE . '` DROP COLUMN `' . $column . '`');
            }
        }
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

    private function indexExists(string $table, string $index): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return DB::select("SELECT 1 FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND name = ? LIMIT 1", [$table, $index]) !== [];
        }

        return DB::select('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1', [$table, $index]) !== [];
    }
};
