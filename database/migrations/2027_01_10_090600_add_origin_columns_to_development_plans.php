<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DRAFT (PL1, 5 Dec 2026). NOT in database/migrations yet: the lead moves it there and runs it on dev first. Live only on the owner's "go".
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_090600_add_origin_columns_to_development_plans.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_10_090600_add_origin_columns_to_development_plans.php     (after the owner's go)
 *
 * A DEVELOPMENT PLAN REMEMBERS WHERE IT STARTED, WHERE IT MUST GET TO AND WHERE IT CAME FROM. Gaps are recalculated live and nothing was stored, so when a plan was finished
 * nobody could say what had changed (review point #4: "Nothing is stored: no starting level, target or source gap"). Three small columns on the plans table fix that:
 *
 *   starting_level  DECIMAL(4,2) NULL        the person's level on the plan's competency when the plan was made (1.00 - 5.00, the roll-up rounds to 2 places).
 *                                            NULL = nobody was rated on it, or the plan is older than this column. Never 0.
 *   target_level    TINYINT UNSIGNED NULL    the level the plan must reach (1 - 5, the same scale as jobrole_competency_map.required_proficiency). NULL = none was set.
 *   source          VARCHAR(30) NULL         where the plan came from: manual, gap, career_path or assessment (the code validates the list, the column does not).
 *
 * The competency itself needs NO new column: `competency_id` has always been on this table and `store` / `update` have always saved it; the plan form simply never sent it.
 * That is why 161 of 165 plans carry one (160 from the seeder, 1 from a script) and the four plans made on screen carry none - measured by SELECT on dev and live, which hold the
 * same 165 plans.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): additive only (three nullable columns, nothing renamed, retyped or dropped); no foreign key, no index (nothing filters by them yet);
 * no JSON (live is MariaDB 10.1: DECIMAL, TINYINT and VARCHAR only); no default on any column; guarded per column and repeatable (a second run, or a host that already has one of
 * the columns, adds only what is missing); raw DDL for MySQL / MariaDB, Blueprint for sqlite (the PHPUnit database) so the tests build the very columns this file builds.
 * Existence is asked through information_schema, never Schema::hasColumn() (it has thrown on live's 10.1). No data is changed: the 165 existing plans keep NULL in all three
 * (their starting level was never recorded, and inventing one today would not be "the level when the plan was made").
 *
 * The code writes exactly these columns and checks for ALL of them before it touches them (App\Support\Competency\PlanOrigin::COLUMNS), so a back end deployed BEFORE this runs
 * behaves exactly as it did, and a host that has only some of the columns also reads as "not there yet".
 */
return new class extends Migration
{
    private const TABLE = 's_competency_development_plans';

    /** column => the MariaDB definition (no default, nullable). */
    private const COLUMNS = [
        'starting_level' => "DECIMAL(4,2) NULL COMMENT 'Level of the person on competency_id when the plan was made, 1.00 to 5.00; NULL = not rated or not recorded'",
        'target_level'   => "TINYINT UNSIGNED NULL COMMENT 'Level the plan must reach, 1 to 5; NULL = none set'",
        'source'         => "VARCHAR(30) NULL COMMENT 'Where the plan came from: manual, gap, career_path or assessment; NULL = not recorded'",
    ];

    public function up(): void
    {
        // This file only ADDS to the plans table. It never creates it.
        if (! $this->tableExists()) {
            return;
        }

        $missing = array_values(array_filter(array_keys(self::COLUMNS), fn (string $column) => ! $this->columnExists($column)));
        if ($missing === []) {
            return;
        }

        if ($this->isMariaDb()) {
            $adds = array_map(fn (string $column) => 'ADD COLUMN `' . $column . '` ' . self::COLUMNS[$column], $missing);
            DB::statement('ALTER TABLE `' . self::TABLE . '` ' . implode(', ', $adds));

            return;
        }

        // sqlite (the PHPUnit database): the same columns through the portable builder.
        Schema::table(self::TABLE, function (Blueprint $table) use ($missing) {
            if (in_array('starting_level', $missing, true)) {
                $table->decimal('starting_level', 4, 2)->nullable();
            }
            if (in_array('target_level', $missing, true)) {
                $table->unsignedTinyInteger('target_level')->nullable();
            }
            if (in_array('source', $missing, true)) {
                $table->string('source', 30)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! $this->tableExists()) {
            return;
        }

        $present = array_values(array_filter(array_keys(self::COLUMNS), fn (string $column) => $this->columnExists($column)));
        if ($present === []) {
            return;
        }

        if ($this->isMariaDb()) {
            $drops = array_map(fn (string $column) => 'DROP COLUMN `' . $column . '`', $present);
            DB::statement('ALTER TABLE `' . self::TABLE . '` ' . implode(', ', $drops));

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) use ($present) {
            $table->dropColumn($present);
        });
    }

    private function isMariaDb(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function tableExists(): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasTable(self::TABLE);
        }

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [self::TABLE]
        ));
    }

    private function columnExists(string $column): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasColumn(self::TABLE, $column);
        }

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [self::TABLE, $column]
        ));
    }
};
