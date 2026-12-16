<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Process Builder (Docs/platform-services/process-builder/CONTRACT.md section 2): where a process BELONGS, beyond one department.
 *
 * A process is today a department's own (`department_id` NOT NULL). The Process Builder lets it belong to the whole organisation or to a module (and
 * sub-module) as well, so the central screen and every module's own tab show the same rows. Nothing existing is renamed, retyped or dropped:
 *
 *   scope_type       'department' (every existing row, by the default) | 'module' | 'organization'. `department_id` is 0, never NULL, outside a department
 *                    (the DB-RULES convention); the old Department routes ignore such rows (department_id > 0).
 *   module_key       the module's key: the path after `/module/` of its menu row's access_link (e.g. `organizational-management`, `crm/support`).
 *   submodule_key    the sub-module's key, same rule; labels are stored with the process so a renamed menu row never orphans it.
 *   start_policy     who may start a run: 'everyone' (what every existing row already allows) | 'builders'. New rows are written as 'builders' by the API.
 *   is_template      1 = offered in "Start from a template" for this organisation.
 *   legacy_ref       'g2g_process:<id>' on a row migrated from the old Add Process table; UNIQUE per tenant, so the migration command can be re-run.
 *
 * Additive, guarded and repeatable (DB-RULES): each ADD runs only if the column or key is missing, one statement per column. Live is MariaDB 10.1 non-strict,
 * Compact row format (no index column part over 767 bytes: the widest part here is VARCHAR(100) utf8mb4 = 400); dev is strict; sqlite is the PHPUnit database.
 *
 * RUN ON BOTH DATABASES, ONE AT A TIME, ONLY AFTER THE OWNER'S GO FOR LIVE:
 *   php artisan migrate --path=database/migrations/2027_01_16_100000_add_scope_columns_to_department_processes.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_16_100000_add_scope_columns_to_department_processes.php
 */
return new class extends Migration
{
    private const TABLE = 'department_processes';

    /** column => MariaDB definition */
    private const COLUMNS = [
        'scope_type' => "VARCHAR(20) NOT NULL DEFAULT 'department'",
        'module_key' => 'VARCHAR(100) NULL DEFAULT NULL',
        'submodule_key' => 'VARCHAR(150) NULL DEFAULT NULL',
        'module_label' => 'VARCHAR(100) NULL DEFAULT NULL',
        'submodule_label' => 'VARCHAR(100) NULL DEFAULT NULL',
        'start_policy' => "VARCHAR(20) NOT NULL DEFAULT 'everyone'",
        'is_template' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'legacy_ref' => 'VARCHAR(60) NULL DEFAULT NULL',
    ];

    public function up(): void
    {
        if (! $this->tableExists(self::TABLE)) {
            return;
        }

        if ($this->mysqlFamily()) {
            foreach (self::COLUMNS as $column => $definition) {
                if (! $this->columnExists(self::TABLE, $column)) {
                    DB::statement('ALTER TABLE `' . self::TABLE . "` ADD COLUMN `{$column}` {$definition}");
                }
            }
            if (! $this->indexExists(self::TABLE, 'dp_scope_idx')) {
                DB::statement('ALTER TABLE `' . self::TABLE . '` ADD KEY `dp_scope_idx` (`sub_institute_id`, `scope_type`, `module_key`, `deleted_at`)');
            }
            if (! $this->indexExists(self::TABLE, 'dp_legacy_unique')) {
                DB::statement('ALTER TABLE `' . self::TABLE . '` ADD UNIQUE KEY `dp_legacy_unique` (`sub_institute_id`, `legacy_ref`)');
            }

            return;
        }

        // sqlite (the PHPUnit database): the portable calls, with the same names.
        Schema::table(self::TABLE, function (Blueprint $table) {
            if (! Schema::hasColumn(self::TABLE, 'scope_type')) {
                $table->string('scope_type', 20)->default('department');
            }
            if (! Schema::hasColumn(self::TABLE, 'module_key')) {
                $table->string('module_key', 100)->nullable();
            }
            if (! Schema::hasColumn(self::TABLE, 'submodule_key')) {
                $table->string('submodule_key', 150)->nullable();
            }
            if (! Schema::hasColumn(self::TABLE, 'module_label')) {
                $table->string('module_label', 100)->nullable();
            }
            if (! Schema::hasColumn(self::TABLE, 'submodule_label')) {
                $table->string('submodule_label', 100)->nullable();
            }
            if (! Schema::hasColumn(self::TABLE, 'start_policy')) {
                $table->string('start_policy', 20)->default('everyone');
            }
            if (! Schema::hasColumn(self::TABLE, 'is_template')) {
                $table->boolean('is_template')->default(false);
            }
            if (! Schema::hasColumn(self::TABLE, 'legacy_ref')) {
                $table->string('legacy_ref', 60)->nullable();
            }
        });
        if (! $this->indexExists(self::TABLE, 'dp_scope_idx')) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->index(['sub_institute_id', 'scope_type', 'module_key', 'deleted_at'], 'dp_scope_idx'));
        }
        if (! $this->indexExists(self::TABLE, 'dp_legacy_unique')) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->unique(['sub_institute_id', 'legacy_ref'], 'dp_legacy_unique'));
        }
    }

    /** Removes only what up() made. */
    public function down(): void
    {
        if (! $this->tableExists(self::TABLE)) {
            return;
        }

        if ($this->mysqlFamily()) {
            foreach (['dp_scope_idx', 'dp_legacy_unique'] as $index) {
                if ($this->indexExists(self::TABLE, $index)) {
                    DB::statement('ALTER TABLE `' . self::TABLE . "` DROP INDEX `{$index}`");
                }
            }
            foreach (array_reverse(array_keys(self::COLUMNS)) as $column) {
                if ($this->columnExists(self::TABLE, $column)) {
                    DB::statement('ALTER TABLE `' . self::TABLE . "` DROP COLUMN `{$column}`");
                }
            }

            return;
        }

        foreach (['dp_scope_idx', 'dp_legacy_unique'] as $index) {
            if ($this->indexExists(self::TABLE, $index)) {
                Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropIndex($index));
            }
        }
        $present = array_values(array_filter(array_keys(self::COLUMNS), fn ($column) => Schema::hasColumn(self::TABLE, $column)));
        if ($present !== []) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn($present));
        }
    }

    private function mysqlFamily(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function tableExists(string $table): bool
    {
        if ($this->mysqlFamily()) {
            return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
        }

        return Schema::hasTable($table);
    }

    private function columnExists(string $table, string $column): bool
    {
        return DB::select('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [$table, $column]) !== [];
    }

    private function indexExists(string $table, string $index): bool
    {
        if ($this->mysqlFamily()) {
            return DB::select('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1', [$table, $index]) !== [];
        }

        foreach (DB::select("PRAGMA index_list('{$table}')") as $row) {
            if (($row->name ?? null) === $index) {
                return true;
            }
        }

        return false;
    }
};
