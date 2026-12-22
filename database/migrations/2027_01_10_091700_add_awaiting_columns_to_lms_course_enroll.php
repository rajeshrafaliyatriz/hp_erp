<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DRAFT (Track EV-A, S1, 7 Dec 2026). NOT in database/migrations yet: the lead moves it there and runs it on dev first. Live (DB3) only on the owner's "go".
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_091700_add_awaiting_columns_to_lms_course_enroll.php
 *
 * "AWAITING ASSESSMENT" (EVIDENCE-ARCHITECTURE.md, sections 2.5 and 4). A learner who has finished every lesson of a course that has no valid assessment is neither "in progress" nor
 * "completed". It is stored in two nullable columns, NOT as a new `status` value: the `status` enum is in-progress / completed / enrolled / pending and the code lists statuses by name
 * (LmsQuizController.php:162, LmsLearningController.php:1764), so a new value would lock a learner out of the quiz the day the assessment is published.
 *
 *   awaiting_assessment_since       DATETIME NULL   the day the learner finished the content of a course with no valid assessment; cleared on a pass. A cache and a marker, never the truth:
 *                                                   the truth is recomputed from the lessons, the sessions, the paper and the attempts.
 *   assessment_ready_notified_at    DATETIME NULL   the ledger of the one "your assessment is ready" notice (used by the notice step, not by this track).
 *   KEY idx_lce_awaiting (course_id, awaiting_assessment_since)   so "who is waiting on this course" is not a scan.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): additive only; no JSON; no default; guarded per column and per key and repeatable; information_schema for existence on MySQL / MariaDB.
 * The table is latin1 on both hosts (as it was created); two DATETIME columns and an index of integers and a date are not affected by that. No data is changed. The code checks for the
 * column before it writes it (App\Services\Lms\CourseAssessmentGate), so a back end deployed before this runs simply does not record the marker.
 */
return new class extends Migration
{
    private const TABLE = 'lms_course_enroll';

    public function up(): void
    {
        if (! $this->tableExists()) {
            return;
        }

        foreach (['awaiting_assessment_since', 'assessment_ready_notified_at'] as $column) {
            if (! $this->columnExists($column)) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($column) {
                    $table->dateTime($column)->nullable();
                });
            }
        }

        if (! $this->indexExists('idx_lce_awaiting')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index(['course_id', 'awaiting_assessment_since'], 'idx_lce_awaiting');
            });
        }
    }

    public function down(): void
    {
        if (! $this->tableExists()) {
            return;
        }

        if ($this->indexExists('idx_lce_awaiting')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropIndex('idx_lce_awaiting');
            });
        }
        foreach (['awaiting_assessment_since', 'assessment_ready_notified_at'] as $column) {
            if ($this->columnExists($column)) {
                Schema::table(self::TABLE, function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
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

    private function columnExists(string $column): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasColumn(self::TABLE, $column);
        }

        return ! empty(DB::select('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1', [self::TABLE, $column]));
    }

    private function indexExists(string $index): bool
    {
        if (! $this->isMariaDb()) {
            return collect(DB::select('PRAGMA index_list(' . self::TABLE . ')'))->contains(fn ($row) => ($row->name ?? null) === $index);
        }

        return ! empty(DB::select('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1', [self::TABLE, $index]));
    }
};
