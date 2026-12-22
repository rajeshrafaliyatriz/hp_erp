<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S1 (LMS completion, LMS-054, 9 Dec 2026). Live (DB3) only on the owner's "go":
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_095100_add_completed_at_to_lms_course_enroll.php
 *
 * THE DAY A LEARNER FINISHED, SEPARATE FROM THE DEADLINE. `end_date` is the deadline an administrator set, yet completeCourse and the certificate path wrote today's date over it, so the
 * transcript's "Completed" column and the history's "Due" column printed the same value and the original deadline was lost.
 *
 *   completed_at   DATETIME NULL   set once, by the one completion door (App\Services\Lms\CourseLifecycle) or by the assessment path (CourseOutcomeService); never moved by a repeat.
 *
 * No default and no data change: a row that was completed before this ran keeps NULL (the transcript falls back to what it read before). The table is latin1 on both hosts (as created);
 * a DATETIME is not affected by that.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): additive only; guarded by information_schema on MySQL / MariaDB and repeatable; down() removes only the column up() added. The code checks that
 * the column exists before it writes it, so a back end deployed before this runs simply does not record the day.
 */
return new class extends Migration
{
    private const TABLE = 'lms_course_enroll';

    private const COLUMN = 'completed_at';

    public function up(): void
    {
        if (! $this->tableExists() || $this->columnExists()) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dateTime(self::COLUMN)->nullable();
        });
    }

    public function down(): void
    {
        if ($this->tableExists() && $this->columnExists()) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropColumn(self::COLUMN);
            });
        }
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

        return ! empty(DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [self::TABLE]));
    }

    private function columnExists(): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasColumn(self::TABLE, self::COLUMN);
        }

        return ! empty(DB::select('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [self::TABLE, self::COLUMN]));
    }
};
