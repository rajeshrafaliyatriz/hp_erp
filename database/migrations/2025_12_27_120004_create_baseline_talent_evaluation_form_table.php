<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BASELINE of `talent_evaluation_form` (talent finish run, D12, 24 Dec 2026): the table as the legacy code made it, for an installation that does not have it yet.
 *
 * One of five (see 2025_12_27_120000_create_baseline_talent_job_postings_table for the whole story). ON EVERY HOST THAT HAS THE TABLE THIS FILE DOES NOTHING: it asks first and returns.
 * Dated 27 Dec 2025, 12:00:04, before the first migration that alters it (`2025_12_29_102324`).
 *
 * WHAT IT CREATES IS THE TABLE BEFORE FOUR LATER MIGRATIONS, none of which asks whether it is needed. The columns are the ones those files expect to find, in the legacy shape, and the
 * ones they add are left out:
 *   - `evaluation_criteria` VARCHAR(50): `2025_12_29_102324_change_evaluation_criteria_to_json_in_talent_evaluation_form_table` DROPS it and adds it again as JSON, so it must exist (its down() restores exactly this).
 *   - `recommendation`, `key_strengths`, `areas_of_concern`, `additional_comments` VARCHAR(255): `2026_01_01_071045_change_columns_to_text_in_talent_evaluation_form_table` turns them into nullable TEXT.
 *   - `sub_institute_id` is NOT here: `2026_01_01_070946_add_sub_institute_id_to_talent_evaluation_form_table` adds it (after additional_comments), unguarded.
 *   - `notes` and `status` are NOT here: `2026_01_13_073907_add_notes_and_status_to_talent_evaluation_form_table` adds them, unguarded.
 * `job_id`, `candidate_id` (the application the feedback is about) and `panel_id` are the references the model and the feedback controller write; `deleted_at` is the soft delete the model
 * (TalentEvaluationForm) has always used. There was no SHOW COLUMNS snapshot of this table to copy, so these come from those four migrations, the model's `$fillable` and the controller; the
 * columns are nullable, so nothing the feedback form writes is refused. No user column: the live table has none ("uid": 0 in docs/platform-services/onboarding/_evidence/c/all-tables-overview.txt).
 *
 * MariaDB 10.1 safe: no JSON, no foreign key, 8-byte index keys, the index names given here. down() does nothing on purpose (it never knows whether it made the table or found it).
 *
 *   php artisan migrate --path=database/migrations/2025_12_27_120004_create_baseline_talent_evaluation_form_table.php --pretend
 */
return new class extends Migration
{
    private const TABLE = 'talent_evaluation_form';

    public function up(): void
    {
        if ($this->tableExists(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('job_id')->nullable();
            $table->unsignedBigInteger('candidate_id')->nullable();
            $table->unsignedBigInteger('panel_id')->nullable();
            $table->string('evaluation_criteria', 50)->nullable();
            $table->string('recommendation', 255)->nullable();
            $table->string('key_strengths', 255)->nullable();
            $table->string('areas_of_concern', 255)->nullable();
            $table->string('additional_comments', 255)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('job_id', 'tef_job_idx');
            $table->index('candidate_id', 'tef_candidate_idx');
        });
    }

    /** Nothing: see the class comment. */
    public function down(): void
    {
    }

    /** Schema::hasTable() is doubted on the live MariaDB 10.1 in this codebase; the catalogue is read directly there. */
    private function tableExists(string $table): bool
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return (int) (DB::selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            )->c ?? 0) > 0;
        }

        return Schema::hasTable($table);
    }
};
