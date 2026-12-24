<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BASELINE of `talent_job_applications` (talent finish run, D12, 24 Dec 2026): the table as the legacy code made it, for an installation that does not have it yet.
 *
 * One of five (see 2025_12_27_120000_create_baseline_talent_job_postings_table for the whole story). ON EVERY HOST THAT HAS THE TABLE THIS FILE DOES NOTHING: it asks first and returns.
 * Dated 27 Dec 2025, 12:00:01, so that on a fresh installation the table exists before the first migration that alters or checks the talent tables (`2025_12_27_120317`).
 *
 * WHAT IT CREATES IS THE TABLE BEFORE THE LATER MIGRATIONS. These add their own columns and indexes, each only when it is not there already, so the baseline leaves them out and the chain ends in
 * the table as it is on dev and live:
 *   - `candidate_id` + `tapp_candidate_idx`   2026_09_03_130000_create_talent_candidates                       (after job_id)
 *   - `work_mode`                             2026_09_07_180000_add_work_mode_to_job_applications              (after employment_type)
 *   - `recruiter_id` + its index              2026_12_22_120000_add_bulk_recruiting_tables
 *   - `tapp_tenant_status_idx`                2026_09_03_150000_add_tenant_status_index_to_talent_job_applications
 *   - `status` as VARCHAR(30)                 2026_09_03_110000_widen_talent_application_status_to_varchar     (it runs only when `status` is still the ENUM below, and widens it)
 * The `status` ENUM and its default are the ones that migration's own down() restores. Columns and types are those of `SHOW COLUMNS` on dev and live
 * (docs/platform-services/onboarding/_evidence/c/schema-snapshot.json); where the evidence shows only a type the column is nullable, so nothing the apply forms write is refused.
 *
 * MariaDB 10.1 safe: no JSON, no foreign key, an 8-byte index key, the index name given here. down() does nothing on purpose (it never knows whether it made the table or found it).
 *
 *   php artisan migrate --path=database/migrations/2025_12_27_120001_create_baseline_talent_job_applications_table.php --pretend
 */
return new class extends Migration
{
    private const TABLE = 'talent_job_applications';

    public function up(): void
    {
        if ($this->tableExists(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('job_id')->nullable();
            $table->string('first_name', 100)->nullable();
            $table->string('middle_name', 100)->nullable();
            $table->string('last_name', 100)->nullable();
            $table->string('email', 255)->nullable();
            $table->string('mobile', 15)->nullable();
            $table->string('current_location', 255)->nullable();
            $table->string('employment_type', 100)->nullable();
            $table->string('experience', 100)->nullable();
            $table->string('education', 255)->nullable();
            $table->decimal('expected_salary', 10, 2)->nullable();
            $table->text('skills')->nullable();
            $table->text('certifications')->nullable();
            $table->string('resume_path', 255)->nullable();
            $table->dateTime('applied_date')->nullable();
            $table->enum('status', ['Pending Review', 'Under Review', 'Shortlisted', 'Interview Scheduled', 'Rejected', 'Hired', 'Completed'])->nullable()->default('Pending Review');
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('job_id', 'tapp_job_idx');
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
