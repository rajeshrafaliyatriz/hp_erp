<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shift / Attendance / Schedule merge, step 1 of 4: a shift gets a category.
 *
 * `hrms_shifts.category` is one of general | morning | evening | night | flexible | custom. It is a
 * label for the screens (chips, filters, the compliance hints); nothing in payroll or lateness reads
 * it. NULL stays legal for a row nobody has classified.
 *
 * ── EXISTING ROWS ARE CLASSIFIED FROM THEIR OWN HOURS, ONCE ─────────────────────────────────────
 *   overnight (end not after start)            -> night
 *   starts before 12:00 and ends by 17:00      -> morning
 *   starts at or after 12:00                   -> evening
 *   anything else                              -> general
 * Only rows whose category is still NULL are touched, so a second run (or a category an operator set
 * by hand) is never rewritten. This changes ONE new column; no existing column of any table moves
 * (pay-neutral, decision D2 of Docs/platform-services/shift-schedule/01-CONTRACT.md).
 *
 * ── MARIADB 10.1 (db3) ─────────────────────────────────────────────────────────────────────────
 * No Schema::hasTable / hasColumn (they throw there): information_schema is asked directly.
 *
 * RUN ONE FILE AT A TIME, on dev first:
 *   php artisan migrate --force --path=database/migrations/2027_01_23_100000_add_category_to_hrms_shifts.php
 * Reversal SQL (a statement, not a rollback command):
 *   Docs/platform-services/shift-schedule/_evidence/reversals/2027_01_23_100000_add_category_to_hrms_shifts.reverse.sql
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!$this->tableExists('hrms_shifts')) {
            return;
        }

        if (!$this->columnExists('hrms_shifts', 'category')) {
            Schema::table('hrms_shifts', function (Blueprint $table) {
                $table->string('category', 16)->nullable()->after('color');
            });
        }

        DB::update(
            "UPDATE hrms_shifts SET category = CASE
                WHEN is_overnight = 1 THEN 'night'
                WHEN start_time < '12:00:00' AND end_time <= '17:00:00' THEN 'morning'
                WHEN start_time >= '12:00:00' THEN 'evening'
                ELSE 'general' END
             WHERE category IS NULL"
        );
    }

    public function down(): void
    {
        if ($this->tableExists('hrms_shifts') && $this->columnExists('hrms_shifts', 'category')) {
            Schema::table('hrms_shifts', function (Blueprint $table) {
                $table->dropColumn('category');
            });
        }
    }

    /** information_schema directly: live is MariaDB 10.1, where Schema::hasTable() throws. */
    private function tableExists(string $table): bool
    {
        return DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [$table]
        ) !== [];
    }

    private function columnExists(string $table, string $column): bool
    {
        return DB::select(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
            [$table, $column]
        ) !== [];
    }
};
