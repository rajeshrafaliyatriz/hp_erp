<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S2 (LMS course versions, owner decision D1, 9 Dec 2026). Live (DB3) only on the owner's "go":
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_100100_create_lms_course_versions_table.php
 *
 * THE VERSION LOG OF A COURSE. One row each time a material change to a course was published (App\Services\Lms\CourseVersions), plus a baseline row (version 1) for a course the first time it is
 * published or first looked at while it is live. Nothing updates or deletes a row.
 *
 *   version          INT UNSIGNED   1, 2, 3 ... per course
 *   change_note      VARCHAR(500) NULL   what changed, in the author's words (5 to 500 characters, enforced in code: live is not strict)
 *   after_completion VARCHAR(10) NOT NULL DEFAULT 'none'   what happens to people who already completed the course: none | refresher | require
 *   lesson_count     INT   live lessons at the time
 *   content_hash     CHAR(40)   sha1 over the ordered live lessons (id, title, type, position), the current paper id and its question ids
 *   quiz_paper_id    BIGINT UNSIGNED NULL   the assessment paper at the time (a paper that was replaced is what makes learners pass again)
 *   published_by     BIGINT UNSIGNED NULL   who published it (NULL for the baseline)
 *   published_at     DATETIME
 *   created_at       TIMESTAMP NULL   explicit value from the code (no CURRENT_TIMESTAMP default: DB-RULES, explicit_defaults_for_timestamp differs between the hosts)
 *
 * UNIQUE (sub_institute_id, course_id, version): the database refuses two rows for one version, so two administrators publishing at the same moment cannot both create version 3.
 * No foreign keys, no JSON, utf8mb4 / utf8mb4_unicode_ci, tenant column NOT NULL. The Team Learning API reads `sub_institute_id, course_id, version, change_note`, so those names are fixed.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): a new table only; guarded and repeatable (a table that exists is left alone); information_schema for existence on MySQL / MariaDB; down() drops only this
 * table. The code checks that the table exists before it reads or writes it, so a back end deployed before this runs behaves exactly as before.
 */
return new class extends Migration
{
    private const TABLE = 'lms_course_versions';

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
            $table->unsignedBigInteger('course_id');
            $table->unsignedInteger('version');
            $table->string('change_note', 500)->nullable();
            $table->string('after_completion', 10)->default('none');
            $table->integer('lesson_count')->default(0);
            $table->char('content_hash', 40);
            $table->unsignedBigInteger('quiz_paper_id')->nullable();
            $table->unsignedBigInteger('published_by')->nullable();
            $table->dateTime('published_at');
            $table->timestamp('created_at')->nullable();

            $table->unique(['sub_institute_id', 'course_id', 'version'], 'uq_lcv_course_version');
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
