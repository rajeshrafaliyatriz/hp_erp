<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shift / Attendance / Schedule merge, step 4 of 4: a department's default shift.
 *
 * Used by a NEW HIRE when the offer carries no hours (RosterWriter::forHire, second in the order)
 * and by the Add Employee form's preselection. Saving a default never rewrites anybody: the table is
 * created empty and nothing reads it for existing people (decision D2). One row per department.
 *
 * No foreign keys (decision D11).
 *
 * RUN ONE FILE AT A TIME, on dev first:
 *   php artisan migrate --force --path=database/migrations/2027_01_23_100300_create_hrms_department_shift_defaults.php
 * Reversal SQL: Docs/platform-services/shift-schedule/_evidence/reversals/2027_01_23_100300_create_hrms_department_shift_defaults.reverse.sql
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->tableExists('hrms_department_shift_defaults')) {
            return;
        }

        Schema::create('hrms_department_shift_defaults', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('department_id');
            $table->unsignedBigInteger('shift_id');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['sub_institute_id', 'department_id'], 'hdeptshift_tenant_dept_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hrms_department_shift_defaults');
    }

    /** information_schema directly: live is MariaDB 10.1, where Schema::hasTable() throws. */
    private function tableExists(string $table): bool
    {
        return DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            [$table]
        ) !== [];
    }
};
