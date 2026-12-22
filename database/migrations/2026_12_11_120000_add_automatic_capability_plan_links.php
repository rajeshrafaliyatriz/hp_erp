<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive links used by the automatic capability loop.
 *
 * MariaDB 10.1 is still supported: existence checks use information_schema,
 * and the migration adds ordinary scalar columns only. Existing plans and
 * actions are untouched.
 */
return new class extends Migration
{
    private const PLAN_TABLE = 's_competency_development_plans';

    private const ACTION_TABLE = 's_competency_plan_actions';

    public function up(): void
    {
        $this->addColumns(self::PLAN_TABLE, [
            'auto_managed' => "TINYINT UNSIGNED NULL COMMENT '1 when created and progressed by the capability loop'",
        ], function (Blueprint $table, array $missing): void {
            if (in_array('auto_managed', $missing, true)) {
                $table->unsignedTinyInteger('auto_managed')->nullable();
            }
        });

        $this->addColumns(self::ACTION_TABLE, [
            'course_id'    => "BIGINT UNSIGNED NULL COMMENT 'Linked LMS course for an automatic training action'",
            'task_id'      => "BIGINT UNSIGNED NULL COMMENT 'Linked practical task for an automatic evidence action'",
            'target_level' => "TINYINT UNSIGNED NULL COMMENT 'Verified level required by an automatic milestone'",
            'auto_managed' => "TINYINT UNSIGNED NULL COMMENT '1 when created and progressed by the capability loop'",
        ], function (Blueprint $table, array $missing): void {
            if (in_array('course_id', $missing, true)) {
                $table->unsignedBigInteger('course_id')->nullable();
            }
            if (in_array('task_id', $missing, true)) {
                $table->unsignedBigInteger('task_id')->nullable();
            }
            if (in_array('target_level', $missing, true)) {
                $table->unsignedTinyInteger('target_level')->nullable();
            }
            if (in_array('auto_managed', $missing, true)) {
                $table->unsignedTinyInteger('auto_managed')->nullable();
            }
        });
    }

    public function down(): void
    {
        $this->dropColumns(self::ACTION_TABLE, ['course_id', 'task_id', 'target_level', 'auto_managed']);
        $this->dropColumns(self::PLAN_TABLE, ['auto_managed']);
    }

    private function addColumns(string $table, array $definitions, callable $sqliteAdder): void
    {
        if (!$this->tableExists($table)) {
            return;
        }

        $missing = array_values(array_filter(array_keys($definitions), fn (string $column): bool => !$this->columnExists($table, $column)));
        if ($missing === []) {
            return;
        }

        if ($this->isMariaDb()) {
            $adds = array_map(fn (string $column): string => 'ADD COLUMN `' . $column . '` ' . $definitions[$column], $missing);
            DB::statement('ALTER TABLE `' . $table . '` ' . implode(', ', $adds));

            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $sqliteAdder($blueprint, $missing));
    }

    private function dropColumns(string $table, array $columns): void
    {
        if (!$this->tableExists($table)) {
            return;
        }

        $present = array_values(array_filter($columns, fn (string $column): bool => $this->columnExists($table, $column)));
        if ($present === []) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement('ALTER TABLE `' . $table . '` ' . implode(', ', array_map(fn (string $column): string => 'DROP COLUMN `' . $column . '`', $present)));

            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($present));
    }

    private function isMariaDb(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function tableExists(string $table): bool
    {
        if (!$this->isMariaDb()) {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }

    private function columnExists(string $table, string $column): bool
    {
        if (!$this->isMariaDb()) {
            return Schema::hasColumn($table, $column);
        }

        return DB::select('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [$table, $column]) !== [];
    }
};
