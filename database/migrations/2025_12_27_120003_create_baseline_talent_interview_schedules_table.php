<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BASELINE of `talent_interview_schedules` (talent finish run, D12, 24 Dec 2026): the table as the legacy code made it, for an installation that does not have it yet.
 *
 * One of five (see 2025_12_27_120000_create_baseline_talent_job_postings_table for the whole story). ON EVERY HOST THAT HAS THE TABLE THIS FILE DOES NOTHING: it asks first and returns.
 * Dated 27 Dec 2025, 12:00:03: `2025_12_27_120317_require_legacy_talent_interview_tables` refuses to go on without this table.
 *
 * WHAT IT CREATES IS THE TABLE BEFORE THE LATER MIGRATIONS. These change it themselves, so the baseline is shaped for them to work on a fresh installation:
 *   - `panel_id` is NOT here: `2025_12_27_120318_add_panel_id_to_talent_interview_schedules_table` adds it (after `id`) and its foreign key to `talent_interview_panel`, and does not ask
 *     whether it is there already, so a baseline that held it would end that file in "duplicate column".
 *   - `interviewer_id` is the legacy text (VARCHAR 255): `2025_12_31_064328_change_interviewer_id_to_json_in_talent_interview_schedules_table` turns it into the JSON list of people (a
 *     LONGTEXT on MariaDB, which has no JSON type before 10.2) and needs the column to exist.
 * The other columns, their types and the six `status` words are those of `SHOW COLUMNS` on dev and live (docs/platform-services/onboarding/_evidence/c/schema-snapshot.json); where the evidence
 * shows only a type the column is nullable, so nothing the schedule form writes is refused. (`Cancelled` is a later decision with its own migration; it is not in this ENUM.)
 *
 * MariaDB 10.1 safe: no JSON, no foreign key, 8-byte index keys, the index names given here. down() does nothing on purpose (it never knows whether it made the table or found it).
 *
 *   php artisan migrate --path=database/migrations/2025_12_27_120003_create_baseline_talent_interview_schedules_table.php --pretend
 */
return new class extends Migration
{
    private const TABLE = 'talent_interview_schedules';

    public function up(): void
    {
        if ($this->tableExists(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('job_id')->nullable();
            $table->unsignedBigInteger('applicant_id')->nullable();
            $table->tinyInteger('round_no')->nullable();
            $table->dateTime('interview_date')->nullable();
            $table->string('interviewer_id', 255)->nullable();
            $table->enum('status', ['Scheduled', 'Completed', 'Under Review', 'Pending Review', 'Rejected', 'Selected'])->nullable()->default('Scheduled');
            $table->decimal('rating', 3, 2)->nullable();
            $table->text('feedback')->nullable();
            $table->time('time')->nullable();
            $table->string('location', 50)->nullable();
            $table->integer('duration')->nullable();
            $table->longText('additional_notes')->nullable();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('job_id', 'tis_job_idx');
            $table->index('applicant_id', 'tis_applicant_idx');
            $table->index('sub_institute_id', 'tis_tenant_idx');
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
