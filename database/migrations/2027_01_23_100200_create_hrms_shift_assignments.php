<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shift / Attendance / Schedule merge, step 3 of 4: who was on which week, and from when.
 *
 * `tbluser` carries the CURRENT roster (7 flags + 14 times) and nothing else, so changing it rewrites
 * how LAST month is scored. This table keeps the history: one row per period, `valid_to IS NULL` is
 * the current one, and `week` is a 7-day snapshot (a JSON STRING in a TEXT column: MariaDB 10.1 on
 * db3 has no JSON type) so a past date can be read back without the shift still existing.
 *
 *   kind     shift | custom | baseline
 *   baseline = the week a person had BEFORE their first change through the one writer
 *              (App\Services\Attendance\RosterWriter). Existing people get NO row from this migration:
 *              the table is created empty, and nobody's roster, lateness or pay moves (decision D2/D5).
 *   source   shift_assign | department_apply | employee_request | hr_directory | hire | import | baseline
 *
 * No foreign keys (decision D11); tenant and user are checked in code.
 *
 * RUN ONE FILE AT A TIME, on dev first:
 *   php artisan migrate --force --path=database/migrations/2027_01_23_100200_create_hrms_shift_assignments.php
 * Reversal SQL: Docs/platform-services/shift-schedule/_evidence/reversals/2027_01_23_100200_create_hrms_shift_assignments.reverse.sql
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->tableExists('hrms_shift_assignments')) {
            return;
        }

        Schema::create('hrms_shift_assignments', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('shift_id')->nullable();
            $table->string('kind', 10);
            // JSON string: 7 objects {weekday,is_working,in_time,out_time}, times 'HH:MM' or null.
            $table->text('week');
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->string('source', 24);
            $table->unsignedBigInteger('set_by')->nullable();
            $table->string('note', 191)->nullable();
            $table->timestamps();

            $table->index(['sub_institute_id', 'user_id', 'valid_to'], 'hshiftasg_tenant_user_to_idx');
            $table->index(['sub_institute_id', 'shift_id'], 'hshiftasg_tenant_shift_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hrms_shift_assignments');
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
