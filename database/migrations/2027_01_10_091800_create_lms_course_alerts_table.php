<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DRAFT (Track EV-A, S1, 7 Dec 2026). NOT in database/migrations yet: the lead moves it there and runs it on dev first. Live (DB3) only on the owner's "go".
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_091800_create_lms_course_alerts_table.php
 *
 * THE COURSE ALERT - THE CAPABILITY GAP INBOX'S SECOND GRAIN (EVIDENCE-ARCHITECTURE.md, section 2.5 and 3.2). The Inbox raises one row per COMPETENCY that has no course
 * (`capability_course_requests`, unique on tenant + competency, competency NOT NULL). A course with lessons and no valid assessment is a different thing: one alert per COURSE, and a
 * course can map several competencies, so the old table cannot hold it. This table holds it; the rows still appear on the same screen.
 *
 *   one row per (organisation, course, kind): UNIQUE uq_lca. A second sweep only bumps last_seen_at / times_seen / affected_count (the pattern of raiseOrUpdateRequest); an alert is
 *   never deleted - it is resolved (resolved_at, resolved_by, paper_id) or dismissed (dismissed_reason, dismissed_at, reviewer_id) and reopens (raise_count + 1) if the cause returns.
 *   kind   'missing_assessment' today.
 *   reason no_paper | no_questions | hidden | no_pass_mark | other_organisation   (what CourseAssessmentGate::assess() answers)
 *   status open | resolved | dismissed
 *
 * Nothing in THIS track writes the table: Track EV-A's code reads and writes only the learner-side marker on lms_course_enroll. The alert rows, the notices and the Inbox tab are the
 * next track's. The table is created here so the lead runs one set of migrations.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): a new table only; no foreign keys (the module's tables have none for these ids); no JSON; utf8mb4 / utf8mb4_unicode_ci; guarded and repeatable
 * (a table that already exists is left alone); information_schema for existence on MySQL / MariaDB.
 */
return new class extends Migration
{
    private const TABLE = 'lms_course_alerts';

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
            $table->string('kind', 24)->default('missing_assessment');
            $table->string('reason', 24);
            $table->string('status', 12)->default('open');
            $table->unsignedInteger('affected_count')->default(0);
            $table->unsignedInteger('times_seen')->default(1);
            $table->unsignedInteger('raise_count')->default(1);
            $table->dateTime('first_raised_at');
            $table->dateTime('last_seen_at');
            $table->dateTime('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->unsignedBigInteger('paper_id')->nullable();
            $table->string('dismissed_reason', 191)->nullable();
            $table->dateTime('dismissed_at')->nullable();
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();

            $table->unique(['sub_institute_id', 'course_id', 'kind'], 'uq_lca');
            $table->index(['sub_institute_id', 'status'], 'idx_lca_status');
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
