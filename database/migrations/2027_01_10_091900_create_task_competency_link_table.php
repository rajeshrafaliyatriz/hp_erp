<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DRAFT (Track EV-A, S1, 7 Dec 2026). NOT in database/migrations yet: the lead moves it there and runs it on dev first. Live (DB3) only on the owner's "go".
 *
 *   php artisan migrate --path=database/migrations/2027_01_10_091900_create_task_competency_link_table.php
 *
 * A TASK LINKED TO ONE OR MORE COMPETENCIES (EVIDENCE-ARCHITECTURE.md, section 2.5 and 3.3). Today 0 of 4,148 live tasks reach a competency (SELECT, 7 Dec: 1,186 have a duty, none of whose
 * duty -> competency rows lines up with the task). Without a link a completed task cannot be evidence of anything, so the corrected evidence projector (Track EV-A, S0) writes nothing for
 * an unlinked task and its 131 live approvals project to zero rows until links exist.
 *
 *   one row per (organisation, task, competency): UNIQUE uq_tcl.
 *   level   1 to 4 or NULL: the level this task is evidence FOR. NULL = the task shows strength but is never a reason to move a level. 5 is not accepted by the rule (an assessment or a task never
 *           raises anyone to Expert); the column does not enforce it, EvidenceRules does.
 *   origin  manual | duty   ('duty' = copied from the duty's competencies when the task was saved, so a later duty edit never rewrites history)
 *
 * Nothing in THIS track writes the table; the task screens and endpoints are the tasks track's (S8). It is created here so the projector can read it and the lead runs one set.
 *
 * Rules (docs/agentic-crm/DB-RULES.md): a new table only; no foreign keys; no JSON; utf8mb4 / utf8mb4_unicode_ci; guarded and repeatable; information_schema for existence.
 */
return new class extends Migration
{
    private const TABLE = 'task_competency_link';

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
            $table->unsignedBigInteger('task_id');
            $table->unsignedBigInteger('competency_id');
            $table->unsignedTinyInteger('level')->nullable();
            $table->string('origin', 12)->default('manual');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();

            $table->unique(['sub_institute_id', 'task_id', 'competency_id'], 'uq_tcl');
            $table->index(['sub_institute_id', 'competency_id'], 'idx_tcl_comp');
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
