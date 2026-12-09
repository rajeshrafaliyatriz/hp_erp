<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S2 (LMS course versions, owner decision D1, 9 Dec 2026). Live (DB3) only on the owner's "go":
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_100200_add_completed_version_to_lms_course_enroll.php
 *
 * "THE LEARNER LEVELS UP." The content version of the course a learner last completed.
 *
 *   completed_version   INT UNSIGNED NULL   set by the code when the enrolment completes (App\Services\Lms\CourseVersions::stampCompletion); KEPT when a newer version re-opens the
 *                       enrolment ("require"), so "Updated course" can say which version the person had; replaced by the new number when they complete again.
 *
 * No default and no data change: a row completed before this ran keeps NULL, and the code reads a NULL as "the version that was current on the day it was completed". The Team Learning API
 * reads this exact name, so it is not to be renamed. The table is latin1 on both hosts (as created); an integer is not affected by that.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): additive only; guarded by information_schema on MySQL / MariaDB and repeatable; down() removes only the column up() added. The code checks that the
 * column exists before it reads or writes it, so a back end deployed before this runs behaves exactly as before.
 */
return new class extends Migration
{
    private const TABLE = 'lms_course_enroll';

    private const COLUMN = 'completed_version';

    public function up(): void
    {
        if (! $this->tableExists() || $this->columnExists()) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unsignedInteger(self::COLUMN)->nullable();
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
