<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * WIDEN `s_competency_activity_log.changes` FROM varchar(50) TO TEXT (found 5 Dec 2026 while reviewing QF2b, FO3 and PL1).
 *
 * Migration 2026_07_29_120000 meant this column to hold the field-by-field diff the Audit & Activity Center shows as its "Change Summary". On BOTH databases it is varchar(50): measured with SELECT on
 * dev and live, every one of the 612 rows that has a value is exactly 50 characters long, i.e. every stored diff was cut. The effects:
 *   - dev (strict SQL mode): a diff over 50 characters makes the INSERT fail with error 1406. Where the controller does not guard it - DevelopmentPlanController::update logs AFTER the plan is saved - the
 *     person gets a 500 for a save that already happened (found by the PL1 check: renaming a plan);
 *   - live (not strict): the value is silently cut into broken JSON.
 *
 * Widening a varchar to TEXT is lossless and never narrows anything back, so `down()` is deliberately empty (narrowing would cut stored values). Guarded and repeatable: it does nothing when the
 * column is already text-like or does not exist, and nothing on sqlite (the PHPUnit database declares the column as text already). MariaDB 10.1 (live) accepts `MODIFY ... TEXT NULL`.
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_090800_widen_competency_activity_log_changes_to_text.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_10_090800_widen_competency_activity_log_changes_to_text.php     (only on the owner's go)
 */
return new class extends Migration
{
    private const TABLE = 's_competency_activity_log';

    public function up(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $column = DB::selectOne(
            'SELECT DATA_TYPE AS data_type FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [self::TABLE, 'changes']
        );

        if (! $column || in_array(strtolower((string) $column->data_type), ['text', 'mediumtext', 'longtext', 'json'], true)) {
            return;
        }

        DB::statement('ALTER TABLE `' . self::TABLE . '` MODIFY `changes` TEXT NULL');
    }

    public function down(): void
    {
        // Never narrowed: a varchar(50) would cut every stored diff again.
    }
};
