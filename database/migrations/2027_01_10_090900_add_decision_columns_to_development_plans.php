<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DRAFT (PL2a, 7 Dec 2026). NOT in database/migrations yet: the lead moves it there and runs it on dev first. Live only on the owner's "go".
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_090900_add_decision_columns_to_development_plans.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_10_090900_add_decision_columns_to_development_plans.php     (after the owner's go)
 *
 * A DEVELOPMENT PLAN REMEMBERS WHO DECIDED IT, WHEN, AND WHY. `approval_status` was free text and nothing recorded who had approved a plan or when (review point #4; the owner
 * measured 25 plans stuck at "pending approval" on live). The decision step (POST /competency/development-plans/{id}/decision) now writes three small columns on the plans table:
 *
 *   decided_by       BIGINT UNSIGNED NULL   the user who approved or rejected the plan (tbluser.id). NULL = nobody has decided it, or it was decided before this column.
 *   decided_at       DATETIME NULL          when. Named "decided" and not "approved" because a REJECTION is stamped the same way.
 *   decision_reason  VARCHAR(500) NULL      why (required when rejecting, at most 500 characters; optional when approving).
 *
 * The back end works WITHOUT them: while any of the three is absent the decision still happens, and its word and reason go into the audit row's description (which the plan detail
 * reads back). So the deploy order is free: back end, this migration (live only on the owner's go), front end - any other order is safe.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): additive only (three nullable columns, nothing renamed, retyped or dropped); no foreign key, no index (nothing filters by them); no JSON
 * (live is MariaDB 10.1: BIGINT, DATETIME and VARCHAR only); no default on any column; guarded per column and repeatable (a second run, or a host that already has one of the
 * columns, adds only what is missing); raw DDL for MySQL / MariaDB, Blueprint for sqlite (the PHPUnit database) so the tests build the very columns this file builds. Existence is asked
 * through information_schema, never Schema::hasColumn() (it has thrown on live's 10.1). No data is changed: the 165 existing plans keep NULL in all three, and `approval_status` is
 * not rewritten (live holds only NULL, `pending_approval` and `approved`).
 *
 * The code writes exactly these columns and checks for ALL of them before it touches them (App\Support\Competency\PlanApproval::COLUMNS).
 */
return new class extends Migration
{
    private const TABLE = 's_competency_development_plans';

    /** column => the MariaDB definition (no default, nullable). */
    private const COLUMNS = [
        'decided_by'      => "BIGINT UNSIGNED NULL COMMENT 'tbluser.id of who approved or rejected the plan; NULL = not decided'",
        'decided_at'      => "DATETIME NULL COMMENT 'When the plan was approved or rejected; NULL = not decided'",
        'decision_reason' => "VARCHAR(500) NULL COMMENT 'Why: required when rejecting, optional when approving'",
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
            if (in_array('decided_by', $missing, true)) {
                $table->unsignedBigInteger('decided_by')->nullable();
            }
            if (in_array('decided_at', $missing, true)) {
                $table->dateTime('decided_at')->nullable();
            }
            if (in_array('decision_reason', $missing, true)) {
                $table->string('decision_reason', 500)->nullable();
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
