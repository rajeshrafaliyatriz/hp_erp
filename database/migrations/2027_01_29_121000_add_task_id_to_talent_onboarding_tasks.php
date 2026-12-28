<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Talent Management > Onboarding: the Task Management task an onboarding task is mirrored as (finish run of 24 Dec 2026, decision D1, track BE-7).
 *
 * `talent_onboarding_tasks.task_id` = the id of the `task` row (Task Management) that stands for this onboarding task for its owner. NULL for every task today and for every task that has
 * no owner: nothing back-fills it (the lead runs `OnboardingTaskLinker::backfill()` on purpose, one organisation at a time). Every reader treats NULL as "not mirrored".
 *
 * The id lives HERE and not only in `task_links` because linked tasks are switched off on dev and live (`TASK_LINKS_ENABLED`): the reverse direction (finishing the task in My Tasks finishes
 * the onboarding task) finds the onboarding task by this column, the way the process engine finds a step by `department_process_run_steps.task_id`, so it works with the switch off.
 *
 * Additive, nullable, guarded and repeatable. A BIGINT UNSIGNED with no default and no foreign key (the onboarding tables use loose pointers), plus a short named index because the
 * status hook of Task Management looks an onboarding task up by it. It is appended at the end of the table (no AFTER clause: `owner_label` is not on every host's copy of the table).
 * `down()` drops only the index and the column this file added.
 *
 * On MariaDB a missing `talent_onboarding_tasks` is NOT skipped: the ALTER fails loudly (a silent skip would be recorded as "run" and never retried). Only the sqlite test database
 * (which builds its own tables) skips a missing table.
 *
 * WHAT THE LEAD READS FROM THE LIVE DATABASE BEFORE APPLYING: `SHOW COLUMNS FROM talent_onboarding_tasks` (is `task_id` already there? then nothing happens) and `SHOW INDEX FROM
 * talent_onboarding_tasks` (is `onb_task_task_idx` free?). Apply with --path to this one file.
 *
 *   php artisan migrate --path=database/migrations/2027_01_29_121000_add_task_id_to_talent_onboarding_tasks.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_29_121000_add_task_id_to_talent_onboarding_tasks.php   (only after the owner's go and a dry run)
 */
return new class extends Migration
{
    private const TABLE = 'talent_onboarding_tasks';

    private const COLUMN = 'task_id';

    private const INDEX = 'onb_task_task_idx';

    public function up(): void
    {
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);

        if (! $mysql && ! Schema::hasTable(self::TABLE)) {
            return;   // sqlite: the PHPUnit database. A test that has no onboarding tasks has nothing to add to.
        }

        if (! RecordSchema::columnExists(self::TABLE, self::COLUMN)) {
            if ($mysql) {
                DB::statement('ALTER TABLE `' . self::TABLE . '` ADD COLUMN `' . self::COLUMN . '` BIGINT UNSIGNED NULL DEFAULT NULL');
            } else {
                Schema::table(self::TABLE, function (Blueprint $table) {
                    $table->unsignedBigInteger(self::COLUMN)->nullable();
                });
            }
        }

        if (! RecordSchema::indexExists(self::TABLE, self::INDEX)) {
            if ($mysql) {
                DB::statement('ALTER TABLE `' . self::TABLE . '` ADD INDEX `' . self::INDEX . '` (`' . self::COLUMN . '`)');
            } else {
                Schema::table(self::TABLE, function (Blueprint $table) {
                    $table->index(self::COLUMN, self::INDEX);
                });
            }
        }
    }

    public function down(): void
    {
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);

        if (! $mysql && ! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (RecordSchema::indexExists(self::TABLE, self::INDEX)) {
            if ($mysql) {
                DB::statement('ALTER TABLE `' . self::TABLE . '` DROP INDEX `' . self::INDEX . '`');
            } else {
                Schema::table(self::TABLE, function (Blueprint $table) {
                    $table->dropIndex(self::INDEX);
                });
            }
        }

        if (RecordSchema::columnExists(self::TABLE, self::COLUMN)) {
            if ($mysql) {
                DB::statement('ALTER TABLE `' . self::TABLE . '` DROP COLUMN `' . self::COLUMN . '`');
            } else {
                Schema::table(self::TABLE, function (Blueprint $table) {
                    $table->dropColumn(self::COLUMN);
                });
            }
        }
    }
};
