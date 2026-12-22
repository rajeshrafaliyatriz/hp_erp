<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S1 (LMS completion, owner decision D2, 9 Dec 2026). Live (DB3) only on the owner's "go":
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_095000_add_sessions_count_to_lms_course_settings.php
 *
 * "DO SESSIONS COUNT TOWARD THIS COURSE?" A per-course switch, in the Course Builder.
 *
 *   sessions_count   TINYINT(1) NOT NULL DEFAULT 1
 *                    1 = today's behaviour: a session the learner is registered on counts toward completion (App\Services\Lms\CourseCompletion).
 *                    0 = sessions never count for this course.
 *
 * Every existing row (and every course that has no settings row at all, which is 83 of 90 courses on live) keeps today's behaviour: the default is 1 and the code treats a missing row as 1.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): additive only; no JSON; the default is a constant, so MariaDB 10.1 adds the column without touching a row's other data; guarded by information_schema
 * on MySQL / MariaDB and repeatable; down() removes only the column up() added. The code checks that the column exists before it reads or writes it (CourseCompletion,
 * LmsCourseController), so a back end deployed before this runs behaves exactly as before.
 */
return new class extends Migration
{
    private const TABLE = 'lms_course_settings';

    private const COLUMN = 'sessions_count';

    public function up(): void
    {
        if (! $this->tableExists() || $this->columnExists()) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->boolean(self::COLUMN)->default(true);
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
