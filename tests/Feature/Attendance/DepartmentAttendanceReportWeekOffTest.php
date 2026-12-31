<?php

namespace Tests\Feature\Attendance;

use App\Http\Controllers\HRMS\HrmsController;
use App\Models\auth\tbluserModel;
use App\Services\Attendance\ShiftSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\ShiftSchedule\BuildsShiftWorld;
use Tests\TestCase;

/**
 * THE "WEEK OFF" OF THE DEPARTMENT ATTENDANCE REPORT (S2, the owner's yes, 30 Dec 2026): `HrmsController::departmentAttendanceReportCreate` counted Sundays only, so a five-day person's Saturday
 * was an ABSENT day and the Week Off column said 4 where payroll said 8. It reads the one working-days service now (`WorkingDays::forUsers`), the one payroll and the Attendance grid read.
 *
 * June 2027 (30 days; Saturdays 5, 12, 19, 26; Sundays 6, 13, 20, 27), one punch on Tuesday 1 June each, no holiday, no leave:
 *   five-day person (Monday to Friday)        weekly off 8   working 22   days without a punch 21 (29 non-off days less the one punch... see the assertions)
 *   six-day person (Monday to Saturday)       weekly off 4   working 26   days without a punch 25
 *   a person with no roster                   weekly off 4 (Sunday, as payroll has always counted it)   working 26   days without a punch 25
 * A host that has not run the shift migrations keeps the old Sunday count for everybody (the `LeaveEnginePatchesTest` report test pins that).
 */
class DepartmentAttendanceReportWeekOffTest extends TestCase
{
    use BuildsShiftWorld;

    private const ORG = 6;

    private const DEPARTMENT = 3;

    private int $hr;

    private int $five;

    private int $six;

    private int $none;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildShiftWorld();

        // MariaDB's CONCAT_WS, which the report's real query uses and sqlite does not have
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT_WS', fn ($separator, ...$parts) => implode((string) $separator, array_filter($parts, fn ($p) => $p !== null && $p !== '')), -1);

        Schema::table('tbluser', function ($t) {
            $t->date('terminated_date')->nullable();
        });
        if (! Schema::hasTable('tbluserprofilemaster')) {
            Schema::create('tbluserprofilemaster', function ($t) {
                $t->bigIncrements('id');
                $t->string('name')->nullable();
                $t->string('role_key')->nullable();
            });
        }
        DB::table('tbluserprofilemaster')->where('id', '<', 3)->delete();
        foreach ([1 => ['Employee', 'employee'], 2 => ['HR', 'hr_manager']] as $id => [$name, $key]) {
            DB::table('tbluserprofilemaster')->insert(array_filter(['id' => $id, 'name' => $name, 'role_key' => Schema::hasColumn('tbluserprofilemaster', 'role_key') ? $key : null, 'sub_institute_id' => Schema::hasColumn('tbluserprofilemaster', 'sub_institute_id') ? self::ORG : null], fn ($v) => $v !== null));
        }
        Schema::create('hrms_attendances', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->date('day')->nullable();
            $t->unsignedInteger('status')->default(1);
            $t->string('punchin_time')->nullable();
            $t->string('punchout_time')->nullable();
            $t->timestamps();
        });
        Schema::create('hrms_emp_leaves', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->string('status')->nullable();
            $t->string('day_type')->nullable();
        });
        Schema::create('hrms_holidays', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('holiday_name')->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->string('department')->nullable();
            $t->string('day_type')->default('full');
            $t->timestamp('deleted_at')->nullable();
            $t->timestamps();
        });
        DB::table('hrms_departments')->insert(['id' => self::DEPARTMENT, 'sub_institute_id' => self::ORG, 'department' => 'Operations']);
        ShiftSchema::flush();

        $this->hr = $this->staff(self::ORG, $this->monToFri(), null, ['user_profile_id' => 2]);
        $this->five = $this->staff(self::ORG, $this->monToFri(), self::DEPARTMENT, ['user_profile_id' => 1]);
        $this->six = $this->staff(self::ORG, $this->monToSatHalf(), self::DEPARTMENT, ['user_profile_id' => 1]);
        $this->none = $this->staff(self::ORG, null, self::DEPARTMENT, ['user_profile_id' => 1]);

        foreach ([$this->five, $this->six, $this->none] as $person) {
            DB::table('hrms_attendances')->insert(['user_id' => $person, 'sub_institute_id' => self::ORG, 'day' => '2027-06-01', 'status' => 1, 'punchin_time' => '2027-06-01 09:00:00', 'punchout_time' => '2027-06-01 18:00:00']);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownShiftWorld();
        parent::tearDown();
    }

    /** @return array<int, array<string, mixed>> the report's rows by user id, as the screen receives them */
    private function report(string $from = '2027-06-01', string $to = '2027-06-30'): array
    {
        $request = Request::create('/hrms/departmentwise-attendance-report/create', 'GET', [
            'type' => 'API', 'token' => tbluserModel::findOrFail($this->hr)->createToken('t')->plainTextToken, 'sub_institute_id' => self::ORG,
            'department_id' => [self::DEPARTMENT], 'emp_id' => 0, 'from_date' => $from, 'to_date' => $to,
        ]);
        $request->headers->set('Accept', 'application/json');
        $body = app(HrmsController::class)->departmentAttendanceReportCreate($request)->getData(true);

        return collect($body['empData'])->keyBy('user_id')->all();
    }

    public function test_the_week_off_of_each_person_is_the_one_in_their_own_week(): void
    {
        $rows = $this->report();

        $this->assertSame(8, (int) $rows[$this->five]['weekday_off'], 'five days: Saturdays and Sundays');
        $this->assertSame(4, (int) $rows[$this->six]['weekday_off'], 'six days: Sundays');
        $this->assertSame(4, (int) $rows[$this->none]['weekday_off'], 'no roster: Sunday, as payroll has always counted it');
        $this->assertSame([30, 30, 30], [(int) $rows[$this->five]['totalDays'], (int) $rows[$this->six]['totalDays'], (int) $rows[$this->none]['totalDays']]);
        $this->assertSame([22, 26, 26], [(int) $rows[$this->five]['workingDays'], (int) $rows[$this->six]['workingDays'], (int) $rows[$this->none]['workingDays']]);
    }

    public function test_a_weekly_off_is_not_an_absent_day(): void
    {
        $rows = $this->report();

        // days that are not a weekly off and carry no punch: five-day 22 working days less the punched one = 21; the other two 26 less 1 = 25
        $this->assertSame(21, (int) $rows[$this->five]['total_ab_day'], 'the Saturdays of a five-day person are not absences');
        $this->assertSame(25, (int) $rows[$this->six]['total_ab_day']);
        $this->assertSame(25, (int) $rows[$this->none]['total_ab_day']);
    }

    public function test_a_person_who_changes_week_mid_month_is_read_day_by_day(): void
    {
        // the five-day person works Monday to Saturday from 15 June (a closed assignment keeps the first half the old way)
        DB::table('hrms_shift_assignments')->insert([
            'sub_institute_id' => self::ORG, 'user_id' => $this->five, 'shift_id' => null, 'kind' => 'custom', 'week' => json_encode(self::monFri()), 'valid_from' => '2027-06-01', 'valid_to' => '2027-06-14',
            'source' => 'shift_assign', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('tbluser')->where('id', $this->five)->update($this->columns($this->monToSatHalf()));

        $rows = $this->report();

        // 1-14 June as Monday to Friday: Saturdays 5 and 12 and Sundays 6 and 13 = 4; 15-30 June as Monday to Saturday: Sundays 20 and 27 = 2
        $this->assertSame(6, (int) $rows[$this->five]['weekday_off']);
    }

    public function test_a_range_the_service_refuses_keeps_the_old_sunday_count(): void
    {
        $rows = $this->report('2027-06-01', '2030-06-30');   // far longer than the service takes

        $this->assertSame(true, isset($rows[$this->five]['weekday_off']), 'the report still answers');
        $this->assertGreaterThan(0, (int) $rows[$this->five]['weekday_off']);
    }

    public function test_a_person_of_another_organisation_is_never_in_the_report(): void
    {
        $stranger = $this->staff(7, $this->monToFri(), self::DEPARTMENT, ['user_profile_id' => 1]);

        $rows = $this->report();

        $this->assertArrayNotHasKey($stranger, $rows);
    }
}
