<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BASELINE of `talent_job_postings` (talent finish run, D12, 24 Dec 2026): the table as the legacy code made it, for an installation that does not have it yet.
 *
 * THE FIVE LEGACY TALENT TABLES (talent_job_postings, talent_job_applications, talent_interview_panel, talent_interview_schedules, talent_evaluation_form) were made by code that is not in this
 * repository. Every host that exists (dev, live) already has them, and `2025_12_27_120317_require_legacy_talent_interview_tables` says so by refusing to go on without two of them. A fresh
 * installation therefore stopped at that file. These five baselines close the gap; this one is the requisitions.
 *
 * ON EVERY HOST THAT HAS THE TABLE THIS FILE DOES NOTHING: it asks first and returns. Not one column, index or row of an existing table is read or changed.
 *
 * WHY THE DATE IS 27 DEC 2025 AND NOT TODAY: on a fresh installation the table must exist BEFORE the first migration that alters or checks it. That is `2025_12_27_120317` (the other four
 * baselines sit in the same minute); this file is dated 12:00:00, after the last migration that does not touch the talent tables and before that one. A baseline dated 2027 would run last.
 *
 * WHAT IT CREATES IS THE TABLE BEFORE THE LATER MIGRATIONS, not the table as it is today. The later migrations add these columns (and their indexes) themselves, some of them without asking
 * whether the column is already there, so a baseline that already held them would make a fresh installation fail on "duplicate column":
 *   - `jobrole_id` + `tjp_jobrole_idx`            2026_09_04_110000_create_candidate_assessment_tables   (after department_id)
 *   - `work_mode`                                 2026_09_07_160000_add_work_mode_to_job_postings        (after employment_type)
 *   - `start_date`                                2026_09_07_140000_add_start_date_to_job_postings       (after positions)
 *   - `requested_by` and the `Requested` status   2026_09_29_160000_add_requested_by_to_talent_job_postings (UNGUARDED: adds the column, then MODIFYs `status`)
 *   - `hiring_manager_id` + `tjp_hiring_manager_idx`  2026_12_21_100000_add_hiring_manager_to_talent_job_postings
 *   - `designation_id`, `grade_id`                2027_01_29_130000_add_designation_and_grade_to_talent_job_postings
 * The columns and types below are what `SHOW COLUMNS` showed on dev and live (docs/platform-services/onboarding/_evidence/c/schema-snapshot.json and
 * docs/cross-repo-audit/_evidence/module-talent-db3.txt) minus those; where the evidence shows only a type, the column is nullable so that nothing the code writes is refused.
 * `title` is the one NOT NULL column with no default (the posting form says so). The two `enum` columns and `status` are the real ones: the contract types the screens offer must fit them.
 *
 * MariaDB 10.1 safe: no JSON, no generated column, no foreign key, index keys of 8 bytes, index names given here (short, the same on every host). down() does nothing on purpose: this file never
 * knows whether it made the table or found it, and dropping a table that holds requisitions is not something a rollback may do.
 *
 *   php artisan migrate --path=database/migrations/2025_12_27_120000_create_baseline_talent_job_postings_table.php --pretend
 */
return new class extends Migration
{
    private const TABLE = 'talent_job_postings';

    public function up(): void
    {
        if ($this->tableExists(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->string('title', 255);
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('location', 255)->nullable();
            $table->enum('employment_type', ['Full-Time', 'Part-Time', 'Internship', 'Contract'])->nullable();
            $table->string('experience', 100)->nullable();
            $table->string('education', 255)->nullable();
            $table->enum('priority_level', ['High', 'Medium', 'Low'])->nullable();
            $table->integer('positions')->nullable();
            $table->decimal('min_salary', 10, 2)->nullable();
            $table->decimal('max_salary', 10, 2)->nullable();
            $table->date('deadline')->nullable();
            $table->text('skills')->nullable();
            $table->text('certifications')->nullable();
            $table->text('benefits')->nullable();
            $table->longText('description')->nullable();
            $table->enum('status', ['Active', 'Draft', 'Closed', 'Inactive'])->nullable()->default('Draft');
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->unsignedBigInteger('deleted_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('department_id', 'tjp_department_idx');
            $table->index('sub_institute_id', 'tjp_tenant_idx');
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
