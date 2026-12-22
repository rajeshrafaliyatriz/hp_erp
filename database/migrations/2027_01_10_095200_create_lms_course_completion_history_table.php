<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S1 (LMS completion, 9 Dec 2026). Live (DB3) only on the owner's "go":
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_095200_create_lms_course_completion_history_table.php
 *
 * THE LEDGER OF COMPLETIONS - APPEND ONLY. One row each time a learner finishes a course, so a completion is a fact that stays even when the enrolment row is later edited, reopened for a
 * new version of the course (session S2) or removed. Written by the one completion door (App\Services\Lms\CourseLifecycle), by the assessment path (CourseOutcomeService) and by an
 * administrator's audited override; nothing updates or deletes a row.
 *
 *   source          'lessons_only' (D3: finished every lesson of a course with no valid assessment; no certificate) | 'assessment' (passed the quiz; certificate_id when one was issued)
 *                   | 'override' (an administrator or HR set it, with a reason, audited)
 *   course_version  INT NULL   the course version at the time (session S2 fills it; NULL until versions exist)
 *   certificate_id  BIGINT UNSIGNED NULL   a loose pointer to lms_certificates.id (no foreign key)
 *   created_at      explicit value from the code (no CURRENT_TIMESTAMP default: DB-RULES, explicit_defaults_for_timestamp differs between the hosts)
 *
 * INDEX idx_lcch_user_course (sub_institute_id, user_id, course_id). No foreign keys, no JSON, utf8mb4 / utf8mb4_unicode_ci, tenant column NOT NULL.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): a new table only; guarded and repeatable (a table that exists is left alone); information_schema for existence on MySQL / MariaDB; down() drops
 * only this table. The code checks that the table exists before it writes, so a back end deployed before this runs simply does not record the row.
 */
return new class extends Migration
{
    private const TABLE = 'lms_course_completion_history';

    public function up(): void
    {
        if ($this->tableExists()) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('course_id');
            $table->integer('course_version')->nullable();
            $table->dateTime('completed_at');
            $table->string('source', 20);
            $table->unsignedBigInteger('certificate_id')->nullable();
            $table->dateTime('created_at')->nullable();

            $table->index(['sub_institute_id', 'user_id', 'course_id'], 'idx_lcch_user_course');
        });
    }

    public function down(): void
    {
        if ($this->tableExists()) {
            Schema::drop(self::TABLE);
        }
    }

    private function tableExists(): bool
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return Schema::hasTable(self::TABLE);
        }

        return ! empty(DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [self::TABLE]));
    }
};
