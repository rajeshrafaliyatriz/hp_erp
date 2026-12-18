<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Process Builder (Docs/platform-services/process-builder/CONTRACT.md section 2): a run remembers where its process belonged, who it was about, which
 * school year its tasks carry, and the key that makes "Start" safe to click twice.
 *
 *   scope_type, module_key, submodule_key   copied from the process when the run starts (a later edit of the process never moves a running run)
 *   subject_label    plain words for who/what the run is about ("Priya Shah - onboarding"); `subject_type` and `subject_id` already exist
 *   syear            the school year the step tasks are written with: the one the starting request carried, else the organisation's own current year,
 *                    never the calendar year (a task with the wrong year is invisible in My Tasks; measured 8 and 15 Dec 2026)
 *   start_key        the caller's idempotency key; UNIQUE per tenant, so a double click returns the first run
 *   legacy_ref       'g2g_process:<id>' / 'department_process_run:<id>' on a run built by the migration command; UNIQUE per tenant
 *
 * and, on `department_process_run_steps`, an index on `task_id`: the task hook looks a step up by its task and the column has never been indexed.
 *
 * Additive, guarded and repeatable; same rules and same traps as 2027_01_16_100000 (MariaDB 10.1 non-strict on live, strict on dev, sqlite for PHPUnit).
 *
 * RUN ON BOTH DATABASES, ONE AT A TIME, ONLY AFTER THE OWNER'S GO FOR LIVE:
 *   php artisan migrate --path=database/migrations/2027_01_16_100100_add_scope_columns_to_department_process_runs.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_16_100100_add_scope_columns_to_department_process_runs.php
 */
return new class extends Migration
{
    private const RUNS = 'department_process_runs';

    private const RUN_STEPS = 'department_process_run_steps';

    /** column => MariaDB definition */
    private const COLUMNS = [
        'scope_type' => "VARCHAR(20) NOT NULL DEFAULT 'department'",
        'module_key' => 'VARCHAR(100) NULL DEFAULT NULL',
        'submodule_key' => 'VARCHAR(150) NULL DEFAULT NULL',
        'subject_label' => 'VARCHAR(191) NULL DEFAULT NULL',
        'syear' => 'VARCHAR(10) NULL DEFAULT NULL',
        'start_key' => 'VARCHAR(100) NULL DEFAULT NULL',
        'legacy_ref' => 'VARCHAR(60) NULL DEFAULT NULL',
    ];

    public function up(): void
    {
        if ($this->tableExists(self::RUNS)) {
            if ($this->mysqlFamily()) {
                foreach (self::COLUMNS as $column => $definition) {
                    if (! $this->columnExists(self::RUNS, $column)) {
                        DB::statement('ALTER TABLE `' . self::RUNS . "` ADD COLUMN `{$column}` {$definition}");
                    }
                }
                if (! $this->indexExists(self::RUNS, 'dpr_scope_idx')) {
                    DB::statement('ALTER TABLE `' . self::RUNS . '` ADD KEY `dpr_scope_idx` (`sub_institute_id`, `scope_type`, `status`)');
                }
                if (! $this->indexExists(self::RUNS, 'dpr_legacy_unique')) {
                    DB::statement('ALTER TABLE `' . self::RUNS . '` ADD UNIQUE KEY `dpr_legacy_unique` (`sub_institute_id`, `legacy_ref`)');
                }
                if (! $this->indexExists(self::RUNS, 'dpr_start_key_unique')) {
                    DB::statement('ALTER TABLE `' . self::RUNS . '` ADD UNIQUE KEY `dpr_start_key_unique` (`sub_institute_id`, `start_key`)');
                }
            } else {
                Schema::table(self::RUNS, function (Blueprint $table) {
                    if (! Schema::hasColumn(self::RUNS, 'scope_type')) {
                        $table->string('scope_type', 20)->default('department');
                    }
                    foreach (['module_key' => 100, 'submodule_key' => 150, 'subject_label' => 191, 'syear' => 10, 'start_key' => 100, 'legacy_ref' => 60] as $column => $length) {
                        if (! Schema::hasColumn(self::RUNS, $column)) {
                            $table->string($column, $length)->nullable();
                        }
                    }
                });
                foreach ([
                    'dpr_scope_idx' => [fn (Blueprint $t) => $t->index(['sub_institute_id', 'scope_type', 'status'], 'dpr_scope_idx')],
                    'dpr_legacy_unique' => [fn (Blueprint $t) => $t->unique(['sub_institute_id', 'legacy_ref'], 'dpr_legacy_unique')],
                    'dpr_start_key_unique' => [fn (Blueprint $t) => $t->unique(['sub_institute_id', 'start_key'], 'dpr_start_key_unique')],
                ] as $name => [$add]) {
                    if (! $this->indexExists(self::RUNS, $name)) {
                        Schema::table(self::RUNS, $add);
                    }
                }
            }
        }

        if ($this->tableExists(self::RUN_STEPS) && ! $this->indexExists(self::RUN_STEPS, 'dprs_task_idx')) {
            if ($this->mysqlFamily()) {
                DB::statement('ALTER TABLE `' . self::RUN_STEPS . '` ADD KEY `dprs_task_idx` (`task_id`)');
            } else {
                Schema::table(self::RUN_STEPS, fn (Blueprint $table) => $table->index('task_id', 'dprs_task_idx'));
            }
        }
    }

    /** Removes only what up() made. */
    public function down(): void
    {
        if ($this->tableExists(self::RUN_STEPS) && $this->indexExists(self::RUN_STEPS, 'dprs_task_idx')) {
            if ($this->mysqlFamily()) {
                DB::statement('ALTER TABLE `' . self::RUN_STEPS . '` DROP INDEX `dprs_task_idx`');
            } else {
                Schema::table(self::RUN_STEPS, fn (Blueprint $table) => $table->dropIndex('dprs_task_idx'));
            }
        }

        if (! $this->tableExists(self::RUNS)) {
            return;
        }

        foreach (['dpr_scope_idx', 'dpr_legacy_unique', 'dpr_start_key_unique'] as $index) {
            if ($this->indexExists(self::RUNS, $index)) {
                if ($this->mysqlFamily()) {
                    DB::statement('ALTER TABLE `' . self::RUNS . "` DROP INDEX `{$index}`");
                } else {
                    Schema::table(self::RUNS, fn (Blueprint $table) => $table->dropIndex($index));
                }
            }
        }

        if ($this->mysqlFamily()) {
            foreach (array_reverse(array_keys(self::COLUMNS)) as $column) {
                if ($this->columnExists(self::RUNS, $column)) {
                    DB::statement('ALTER TABLE `' . self::RUNS . "` DROP COLUMN `{$column}`");
                }
            }

            return;
        }

        $present = array_values(array_filter(array_keys(self::COLUMNS), fn ($column) => Schema::hasColumn(self::RUNS, $column)));
        if ($present !== []) {
            Schema::table(self::RUNS, fn (Blueprint $table) => $table->dropColumn($present));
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
