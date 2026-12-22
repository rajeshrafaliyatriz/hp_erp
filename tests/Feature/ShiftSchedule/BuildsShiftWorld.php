<?php

namespace Tests\Feature\ShiftSchedule;

use App\Services\Attendance\ShiftSchema;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Fields\BuildsFieldsWorld;
use Tests\Unit\Attendance\WeekFixtures;

/**
 * The in-memory sqlite world of the Shift / Attendance / Schedule tests (Track C).
 *
 * It is built from CONTRACT SECTION 1 (the four `2027_01_23_10*` tables), not from Track A's migration files: those probe `information_schema`, which sqlite does not have, so
 * they cannot run here (and a test that silently skipped them would test nothing). People, tokens, organisations, the audit event store and the role gate come from the Field
 * settings world (`BuildsFieldsWorld`), the same one `FieldShiftTest` runs in. Organisations: A 11, A1 14 (a branch of A), B 12, C 13.
 *
 * Time is frozen at Tuesday 2026-12-22 10:00 so "today" and "yesterday" in the history rows are exact.
 */
trait BuildsShiftWorld
{
    use BuildsFieldsWorld;
    use WeekFixtures;

    protected const TODAY = '2026-12-22';

    protected const YESTERDAY = '2026-12-21';

    protected function buildShiftWorld(): void
    {
        Carbon::setTestNow(self::TODAY.' 10:00:00');
        $this->buildFieldsWorld();

        Schema::table('tbluser', function ($t) {
            $t->unsignedBigInteger('department_id')->nullable();
            $t->date('joined_date')->nullable();
            $t->unsignedBigInteger('shift_id')->nullable();
            $t->string('employee_no')->nullable();
            $t->string('employee_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            foreach (self::$weekdays as $d) {
                $t->tinyInteger($d)->nullable();
                $t->time($d.'_in_date')->nullable();
                $t->time($d.'_out_date')->nullable();
            }
        });

        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('department');
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('hrms_shifts', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('code')->nullable();
            $t->time('start_time');
            $t->time('end_time');
            $t->boolean('is_overnight')->default(false);
            $t->unsignedInteger('break_minutes')->default(0);
            $t->unsignedInteger('grace_minutes')->default(0);
            $t->string('color')->nullable();
            $t->text('description')->nullable();
            $t->unsignedTinyInteger('status')->default(1);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->string('category', 16)->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamps();
        });

        Schema::create('hrms_shift_days', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('shift_id');
            $t->string('weekday', 9);
            $t->boolean('is_working')->default(true);
            $t->time('start_time')->nullable();
            $t->time('end_time')->nullable();
            $t->timestamps();
            $t->unique(['shift_id', 'weekday']);
        });

        Schema::create('hrms_shift_assignments', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('shift_id')->nullable();
            $t->string('kind', 10);
            $t->text('week');
            $t->date('valid_from');
            $t->date('valid_to')->nullable();
            $t->string('source', 24);
            $t->unsignedBigInteger('set_by')->nullable();
            $t->string('note', 191)->nullable();
            $t->timestamps();
        });

        Schema::create('hrms_department_shift_defaults', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('department_id');
            $t->unsignedBigInteger('shift_id');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['sub_institute_id', 'department_id']);
        });

        (require base_path('database/migrations/2026_10_09_100200_create_hrms_employee_roster_provenance_table.php'))->up();

        ShiftSchema::flush();
    }

    protected function tearDownShiftWorld(): void
    {
        Carbon::setTestNow();
        $this->tearDownFieldsWorld();
    }

    // ── builders ────────────────────────────────────────────────────────────────────────────────────

    /**
     * The 21 tbluser roster columns from a plain map weekday => [in, out] ('HH:MM'); a day not in the map is off: flag 0 and NULL times, as EmployeeDirectoryController does.
     *
     * @param  array<string,array{0:string,1:string}>  $days
     * @return array<string,int|string|null>
     */
    protected function columns(array $days): array
    {
        $o = [];
        foreach (self::$weekdays as $d) {
            $t = $days[$d] ?? null;
            $o[$d] = $t ? 1 : 0;
            $o[$d.'_in_date'] = $t ? $t[0].':00' : null;
            $o[$d.'_out_date'] = $t ? $t[1].':00' : null;
        }

        return $o;
    }

    /** Monday to Friday at the same hours, as a plain map. @return array<string,array{0:string,1:string}> */
    protected function monToFri(string $in = '09:00', string $out = '18:00'): array
    {
        return array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], [$in, $out]);
    }

    /** Monday to Saturday, Saturday 09:00-14:00 (the tenant 3 / tenant 7 shape). @return array<string,array{0:string,1:string}> */
    protected function monToSatHalf(): array
    {
        return $this->monToFri() + ['saturday' => ['09:00', '14:00']];
    }

    /**
     * A shift with its seven weekday rows. `$days` is the plain map; the headline start/end are the first working weekday's times (contract D4).
     *
     * @param  array<string,array{0:string,1:string}>  $days
     * @param  array<string,mixed>  $over  hrms_shifts columns
     */
    protected function shift(int $org, string $name, array $days, array $over = []): int
    {
        $first = array_values($days)[0];
        $id = (int) DB::table('hrms_shifts')->insertGetId($over + [
            'sub_institute_id' => $org, 'name' => $name, 'start_time' => $first[0].':00', 'end_time' => $first[1].':00', 'break_minutes' => 60, 'grace_minutes' => 10,
            'status' => 1, 'category' => 'general', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (self::$weekdays as $d) {
            $t = $days[$d] ?? null;
            DB::table('hrms_shift_days')->insert([
                'sub_institute_id' => $org, 'shift_id' => $id, 'weekday' => $d, 'is_working' => $t ? 1 : 0,
                'start_time' => $t ? $t[0].':00' : null, 'end_time' => $t ? $t[1].':00' : null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }

    /**
     * An active employee with an optional roster (the plain map) and department.
     *
     * @param  array<string,array{0:string,1:string}>|null  $days
     * @param  array<string,mixed>  $over
     */
    protected function staff(int $org, ?array $days = null, ?int $department = null, array $over = []): int
    {
        return $this->employee($org, $over + ['department_id' => $department] + $this->columns($days ?? []));
    }

    /** The roster columns of a person, as stored. @return array<string,mixed> */
    protected function rosterOf(int $userId): array
    {
        $row = (array) DB::table('tbluser')->where('id', $userId)->first();
        $out = [];
        foreach (self::$weekdays as $d) {
            foreach ([$d, $d.'_in_date', $d.'_out_date'] as $c) $out[$c] = $row[$c] ?? null;
        }

        return $out;
    }

    /** Everything stored in tbluser for the given people, to prove a call changed nothing. @param  list<int>  $ids */
    protected function snapshotUsers(array $ids): array
    {
        return DB::table('tbluser')->whereIn('id', $ids)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** @return list<array<string,mixed>> */
    protected function assignmentsOf(int $userId): array
    {
        return DB::table('hrms_shift_assignments')->where('user_id', $userId)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** The auditing event rows of one type. */
    protected function events(string $type): array
    {
        return DB::table('g2g_event')->where('type', $type)->orderBy('id')->get()->all();
    }

    /** 'HH:MM:SS' or 'HH:MM' to 'HH:MM'. */
    protected function hm(?string $t): ?string
    {
        return $t === null || $t === '' ? null : substr($t, 0, 5);
    }

    /** A tbluser roster as the plain map the builders take, read back from the database (off days dropped). @return array<string,array{0:?string,1:?string}> */
    protected function planOf(int $userId): array
    {
        $r = $this->rosterOf($userId);
        $plan = [];
        foreach (self::$weekdays as $d) {
            if ((int) $r[$d] === 1) $plan[$d] = [$this->hm($r[$d.'_in_date']), $this->hm($r[$d.'_out_date'])];
        }

        return $plan;
    }
}
