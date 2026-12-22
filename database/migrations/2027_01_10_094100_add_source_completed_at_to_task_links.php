<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * task_links.source_completed_at: "this task is finished because the CRM record it stands for closed" (CrmAssignmentMirror, Docs/task-integration/CONTRACT.md C3).
 *
 * The mirror needs to tell a task IT completed (the record closed) from a task a PERSON completed (the record is still open): only the first may be reopened when the record
 * reopens. The mark first lived in task.updated_by = 0, which the real `task` table refuses (updated_by is a foreign key to tbluser: SQLSTATE 23000 / 1452), so it lives here, on
 * the link row, where no foreign key can reach it.
 *
 * Additive and guarded (DB-RULES): one nullable column, nothing existing is touched or retyped. Explicit `TIMESTAMP NULL DEFAULT NULL` so that no host adds ON UPDATE
 * CURRENT_TIMESTAMP to it (live runs with explicit_defaults_for_timestamp = OFF). The existence check is the literal `SHOW COLUMNS ... LIKE 'name'` form, which works on both hosts
 * (the bound `LIKE ?` form fails on the live MariaDB 10.1). Safe to run on a host that already has the column. down() removes only this column.
 *
 * Does NOT edit 2027_01_10_094000_create_task_links_table.php: that file has already run on dev.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('task_links') || $this->hasColumn()) {
            return;
        }

        if ($this->isMySql()) {
            DB::statement('ALTER TABLE `task_links` ADD COLUMN `source_completed_at` TIMESTAMP NULL DEFAULT NULL');

            return;
        }

        Schema::table('task_links', function (Blueprint $table) {
            $table->timestamp('source_completed_at')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('task_links') || ! $this->hasColumn()) {
            return;
        }

        if ($this->isMySql()) {
            DB::statement('ALTER TABLE `task_links` DROP COLUMN `source_completed_at`');

            return;
        }

        Schema::table('task_links', function (Blueprint $table) {
            $table->dropColumn('source_completed_at');
        });
    }

    private function isMySql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function hasColumn(): bool
    {
        if ($this->isMySql()) {
            return count(DB::select("SHOW COLUMNS FROM `task_links` LIKE 'source_completed_at'")) > 0;
        }

        return Schema::hasColumn('task_links', 'source_completed_at');
    }
};
