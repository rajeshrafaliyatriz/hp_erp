<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shift / Attendance / Schedule merge, step 2 of 4: a shift is a WEEKLY PATTERN.
 *
 * `hrms_shifts` holds one start and one end. Real organisations need a different time per weekday
 * (Saturday 09:00-14:00 beside Monday 09:00-18:00: 103 of 108 people in tenant 3 and 100 of 196 in
 * tenant 7 differ), so every shift gets seven rows here: a working flag and the times of that
 * weekday. `hrms_shifts.start_time / end_time` stay as the headline hours, so every existing consumer
 * of /api/shifts keeps working.
 *
 * ── SEEDING (existing shifts only, idempotent) ──────────────────────────────────────────────────
 * For each shift that has no day rows yet, seven rows are written:
 *   times        = the shift's own headline start/end on a working day, NULL on a non-working day;
 *   working mask = the organisation's most common non-empty weekday pattern among its active people
 *                  (status = 1 AND deleted_at IS NULL, because 102 soft-deleted tenant-7 people keep
 *                  status 1), else Monday to Friday.
 * Nothing in tbluser changes, so no person's roster, lateness or pay moves (decision D2).
 *
 * No foreign keys (decision D11): tenant and shift are checked in code, as for every sibling table.
 *
 * RUN ONE FILE AT A TIME, on dev first:
 *   php artisan migrate --force --path=database/migrations/2027_01_23_100100_create_hrms_shift_days.php
 * Reversal SQL: Docs/platform-services/shift-schedule/_evidence/reversals/2027_01_23_100100_create_hrms_shift_days.reverse.sql
 */
return new class extends Migration
{
    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    public function up(): void
    {
        if (!$this->tableExists('hrms_shift_days')) {
            Schema::create('hrms_shift_days', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('sub_institute_id');
                $table->unsignedBigInteger('shift_id');
                // Lower-case English name: it is also the tbluser column prefix.
                $table->string('weekday', 9);
                $table->boolean('is_working')->default(true);
                $table->time('start_time')->nullable();
                $table->time('end_time')->nullable();
                $table->timestamps();

                $table->unique(['shift_id', 'weekday'], 'hshiftday_shift_weekday_uq');
                $table->index('sub_institute_id', 'hshiftday_tenant_idx');
            });
        }

        $this->seedExistingShifts();
    }

    public function down(): void
    {
        Schema::dropIfExists('hrms_shift_days');
    }

    private function seedExistingShifts(): void
    {
        if (!$this->tableExists('hrms_shifts')) {
            return;
        }

        $shifts = DB::table('hrms_shifts')->get(['id', 'sub_institute_id', 'start_time', 'end_time']);
        $maskByTenant = [];

        foreach ($shifts as $shift) {
            $already = DB::table('hrms_shift_days')->where('shift_id', $shift->id)->exists();
            if ($already) {
                continue;
            }

            $tenant = (int) $shift->sub_institute_id;
            $maskByTenant[$tenant] ??= $this->usualWorkingMask($tenant);
            $mask = $maskByTenant[$tenant];

            $rows = [];
            foreach (self::DAYS as $index => $day) {
                $working = $mask[$index] === 1;
                $rows[] = [
                    'sub_institute_id' => $tenant,
                    'shift_id'         => (int) $shift->id,
                    'weekday'          => $day,
                    'is_working'       => $working ? 1 : 0,
                    'start_time'       => $working ? $shift->start_time : null,
                    'end_time'         => $working ? $shift->end_time : null,
                    'created_at'       => now(),
                    'updated_at'       => now(),
                ];
            }

            DB::table('hrms_shift_days')->insert($rows);
        }
    }

    /**
     * The most common non-empty working pattern of the tenant's active people, as seven 0/1 values
     * in Monday..Sunday order; Monday to Friday when nobody has one.
     *
     * @return int[]
     */
    private function usualWorkingMask(int $tenantId): array
    {
        $rows = DB::select(
            'SELECT COALESCE(monday,0) AS d1, COALESCE(tuesday,0) AS d2, COALESCE(wednesday,0) AS d3,
                    COALESCE(thursday,0) AS d4, COALESCE(friday,0) AS d5, COALESCE(saturday,0) AS d6,
                    COALESCE(sunday,0) AS d7, COUNT(*) AS people
               FROM tbluser
              WHERE sub_institute_id = ? AND status = 1 AND deleted_at IS NULL
              GROUP BY 1, 2, 3, 4, 5, 6, 7
              ORDER BY people DESC',
            [$tenantId]
        );

        foreach ($rows as $row) {
            $mask = [(int) $row->d1, (int) $row->d2, (int) $row->d3, (int) $row->d4, (int) $row->d5, (int) $row->d6, (int) $row->d7];
            if (array_sum($mask) > 0) {
                return array_map(fn ($v) => $v === 1 ? 1 : 0, $mask);
            }
        }

        return [1, 1, 1, 1, 1, 0, 0];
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
