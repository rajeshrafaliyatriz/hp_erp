<?php

namespace Tests\Feature\Payroll;

use App\Http\Controllers\Payroll\PayrollController;
use App\Services\Attendance\ShiftSchema;
use App\Services\Attendance\ShiftWeek;
use App\Services\Attendance\WorkingDays;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `PayrollController::getTotalDays` and the WEEKLY OFF (S2 / F, 30 Dec 2026): the weekly off now comes from the person's own week through the one working-days service,
 * where it used to be "every Sunday" for everybody.
 *
 * THE FACT BEHIND EVERY NUMBER HERE: `getTotalDays` returns PAID days, and a weekly off is a paid day (see `$totalDays = att + holidays + weekoff + leave - ...`). A person who
 * works Monday to Friday and was never given Saturday as a weekly off was paid for 26 of August's 31 days although they attended every working day; now they get 31.
 *
 * August 2026 (the world of BuildsPayrollDaysWorld): Saturday 1st; Saturdays 1, 8, 15, 22, 29; Sundays 2, 9, 16, 23, 30; 21 weekdays; Wednesday 19 is a holiday for department 5.
 * The three people below punch on the 20 weekdays that are not the holiday and never on a Saturday, so the only thing that differs between them is their week:
 *   Monday to Friday   20 punches + 1 holiday + 10 weekly offs (5 Saturdays + 5 Sundays) = 31
 *   Monday to Saturday 20 punches + 1 holiday +  5 weekly offs (the Sundays)              = 26   (what everybody got before)
 *   no roster at all   20 punches + 1 holiday +  5 weekly offs (Sunday fallback)          = 26   (nobody's pay moves)
 */
final class GetTotalDaysWeeklyOffTest extends TestCase
{
    use BuildsPayrollDaysWorld;

    private const FIVE_DAY = 11;

    private const SIX_DAY = 12;

    private const NO_ROSTER = 14;

    private const SWITCHES = 13;

    /** The 20 weekdays of August 2026 that are not the holiday (the 19th). */
    private const WEEKDAY_PUNCHES = [3, 4, 5, 6, 7, 10, 11, 12, 13, 14, 17, 18, 20, 21, 24, 25, 26, 27, 28, 31];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPayrollDaysWorld();

        // The roster columns and the two shift tables the working-days service needs (the payroll world has none, which is what an un-migrated host looks like).
        Schema::table('tbluser', function (Blueprint $t) {
            $t->unsignedBigInteger('shift_id')->nullable();
            foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
                $t->tinyInteger($day)->nullable();
                $t->time($day . '_in_date')->nullable();
                $t->time($day . '_out_date')->nullable();
            }
        });
        Schema::create('hrms_shifts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedInteger('grace_minutes')->default(0);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_shift_days', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('shift_id');
        });
        Schema::create('hrms_shift_assignments', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('shift_id')->nullable();
            $t->string('kind', 10);
            $t->text('week');
            $t->date('valid_from');
            $t->date('valid_to')->nullable();
            $t->string('source', 24);
            $t->timestamps();
        });
        ShiftSchema::flush();

        $this->seedAugust();                       // employee 10: no roster, punches on every day except the Sundays, the holiday and five leave days
        $this->person(self::FIVE_DAY, ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']);
        $this->person(self::SIX_DAY, ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday']);
        $this->person(self::NO_ROSTER, []);
        $this->person(self::SWITCHES, ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']);
        foreach ([self::FIVE_DAY, self::SIX_DAY, self::NO_ROSTER, self::SWITCHES] as $id) {
            $this->punchOnWeekdays($id);
        }

        // 13 worked Monday to Saturday until 14 August (a closed assignment) and Monday to Friday from the 15th (the live columns)
        DB::table('hrms_shift_assignments')->insert([
            ['sub_institute_id' => self::T, 'user_id' => self::SWITCHES, 'kind' => 'custom', 'week' => json_encode($this->week(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'])),
             'valid_from' => '2026-07-01', 'valid_to' => '2026-08-14', 'source' => 'shift_assign'],
            ['sub_institute_id' => self::T, 'user_id' => self::SWITCHES, 'kind' => 'custom', 'week' => json_encode($this->week(['monday', 'tuesday', 'wednesday', 'thursday', 'friday'])),
             'valid_from' => '2026-08-15', 'valid_to' => null, 'source' => 'shift_assign'],
        ]);
    }

    /** @param  list<string>  $working */
    private function week(array $working): array
    {
        $week = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $on = in_array($day, $working, true);
            $week[] = ['weekday' => $day, 'is_working' => $on, 'in_time' => $on ? '09:00' : null, 'out_time' => $on ? '18:00' : null];
        }

        return ShiftWeek::normalise($week);
    }

    /** @param  list<string>  $working */
    private function person(int $id, array $working, int $tenant = self::T): void
    {
        $row = ['id' => $id, 'sub_institute_id' => $tenant, 'department_id' => self::DEPT, 'first_name' => 'P' . $id, 'last_name' => 'Test'];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $on = in_array($day, $working, true);
            $row[$day] = $working === [] ? null : ($on ? 1 : 0);
            $row[$day . '_in_date'] = $on ? '09:00:00' : null;
            $row[$day . '_out_date'] = $on ? '18:00:00' : null;
        }
        DB::table('tbluser')->insert($row);
    }

    private function punchOnWeekdays(int $user): void
    {
        foreach (self::WEEKDAY_PUNCHES as $day) {
            DB::table('hrms_attendances')->insert(['sub_institute_id' => self::T, 'user_id' => $user, 'day' => sprintf('2026-08-%02d', $day)]);
        }
    }

    // ── the weekly off follows the person's week ────────────────────────────────────────────────────

    public function test_a_five_day_person_who_attended_every_working_day_is_paid_the_whole_month(): void
    {
        $r = $this->days('2026-08-01', '2026-08-31', self::T, self::FIVE_DAY);

        $this->assertEquals(31, $r['total']);
        $this->assertEquals(20, $r['parts']['att_+']);
        $this->assertEquals(10, $r['parts']['weekoff_+'], 'five Saturdays and five Sundays');
        $this->assertEquals(1, $r['parts']['holidays_+']);
        $this->assertEquals(0, $r['parts']['sandwich_-'], 'Saturday and Sunday are a block of two weekly offs: nothing is sandwiched');
    }

    public function test_a_six_day_person_and_a_person_with_no_roster_get_exactly_what_everybody_always_got(): void
    {
        $six  = $this->days('2026-08-01', '2026-08-31', self::T, self::SIX_DAY);
        $none = $this->days('2026-08-01', '2026-08-31', self::T, self::NO_ROSTER);

        $this->assertEquals(26, $six['total']);
        $this->assertEquals(26, $none['total']);
        $this->assertSame($six['parts'], $none['parts'], 'Sunday-only and no roster give the same breakdown, line for line');
        $this->assertEquals(5, $six['parts']['weekoff_+'], 'the five Sundays');
    }

    public function test_a_change_of_week_in_the_middle_of_the_month_splits_at_the_boundary(): void
    {
        $r = $this->days('2026-08-01', '2026-08-31', self::T, self::SWITCHES);

        // Sundays 2 and 9 while Monday to Saturday; from the 15th Saturdays 15, 22, 29 and Sundays 16, 23, 30 as well
        $this->assertEquals(8, $r['parts']['weekoff_+']);
        $this->assertEquals(29, $r['total'], '20 punches + 1 holiday + 8 weekly offs; Saturdays 1 and 8 were working days nobody attended');
    }

    public function test_a_punch_on_the_persons_own_weekly_off_is_never_a_day_of_attendance(): void
    {
        // employee 10 (no roster) punched on all five Saturdays; give them a Monday to Friday week and those punches stop counting as attendance (they are the weekly off now)
        DB::table('tbluser')->where('id', 10)->update(['monday' => 1, 'tuesday' => 1, 'wednesday' => 1, 'thursday' => 1, 'friday' => 1, 'saturday' => 0, 'sunday' => 0]);

        $r = $this->august();

        $this->assertEquals(15, $r['parts']['att_+'], '20 punch days minus the 5 Saturdays');
        $this->assertEquals(10, $r['parts']['weekoff_+']);
        $this->assertEquals(26, $r['total'], 'a Saturday punched is a Saturday paid either way: 26 as before');
    }

    // ── the sandwich rule judges a Saturday-Sunday block as one ──────────────────────────────────────

    public function test_a_weekend_between_two_absent_days_is_cut_whole_just_as_a_lone_sunday_always_was(): void
    {
        // Each of these people punched on ONE day of August only: Monday the 3rd.
        $this->person(15, ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']);
        $this->person(16, ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday']);
        foreach ([15, 16] as $id) {
            DB::table('hrms_attendances')->insert(['sub_institute_id' => self::T, 'user_id' => $id, 'day' => '2026-08-03']);
        }

        $five = $this->days('2026-08-01', '2026-08-31', self::T, 15);
        $six  = $this->days('2026-08-01', '2026-08-31', self::T, 16);

        // five-day: weekends 8-9, 15-16, 22-23, 29-30 sit between two absent days (2 each = 8); the 1-2 August weekend touches the punched Monday and stays; the lone holiday (the 19th) is cut too
        $this->assertEquals(9, $five['parts']['sandwich_-']);
        $this->assertEquals(3, $five['total'], '1 punch + 1 holiday + 10 weekly offs - 9 cut');

        // six-day: Sundays 9, 16, 23, 30 are cut (one each = 4); Sunday the 2nd touches the punched Monday and stays; the holiday is cut too
        $this->assertEquals(5, $six['parts']['sandwich_-']);
        $this->assertEquals(2, $six['total'], '1 punch + 1 holiday + 5 weekly offs - 5 cut');
    }

    public function test_a_punch_on_the_friday_protects_the_weekend_after_it_as_a_punch_on_the_monday_protects_the_one_before(): void
    {
        $this->person(15, ['monday', 'tuesday', 'wednesday', 'thursday', 'friday']);
        DB::table('hrms_attendances')->insert(['sub_institute_id' => self::T, 'user_id' => 15, 'day' => '2026-08-07']);   // Friday the 7th

        $five = $this->days('2026-08-01', '2026-08-31', self::T, 15);

        // the weekend 8-9 August follows the punched Friday and stays; every other weekend (1-2, 15-16, 22-23, 29-30) is between two absent days and is cut, and so is the holiday
        $this->assertEquals(9, $five['parts']['sandwich_-']);
        $this->assertEquals(3, $five['total']);
    }

    // ── holidays are read the way attendance and leave read them ────────────────────────────────────

    public function test_an_organisation_wide_holiday_with_no_department_now_counts(): void
    {
        DB::table('hrms_holidays')->insert(['sub_institute_id' => self::T, 'holiday_name' => 'Company day', 'from_date' => '2026-08-12', 'to_date' => '2026-08-12', 'department' => '']);

        $six = $this->days('2026-08-01', '2026-08-31', self::T, self::SIX_DAY);

        $this->assertEquals(2, $six['parts']['holidays_+']);
        $this->assertEquals(19, $six['parts']['att_+'], 'a punch on a holiday is not a day of attendance');
        $this->assertEquals(26, $six['total'], 'the punched 12th is paid as a holiday instead: no change for somebody who attended');
    }

    public function test_a_deleted_holiday_does_not_count_and_a_holiday_from_before_the_month_counts_its_days_inside_it(): void
    {
        DB::table('hrms_holidays')->insert([
            ['sub_institute_id' => self::T, 'holiday_name' => 'Deleted', 'from_date' => '2026-08-14', 'to_date' => '2026-08-14', 'department' => '', 'deleted_at' => '2026-08-01 10:00:00'],
            ['sub_institute_id' => self::T, 'holiday_name' => 'Long', 'from_date' => '2026-07-30', 'to_date' => '2026-08-03', 'department' => '', 'deleted_at' => null],
        ]);

        $six = $this->days('2026-08-01', '2026-08-31', self::T, self::SIX_DAY);

        $this->assertEquals(1 + 3, $six['parts']['holidays_+'], 'the 19th plus 1, 2 and 3 August; the deleted 14th is ignored');
    }

    public function test_a_holiday_for_another_department_does_not_count_for_this_person(): void
    {
        DB::table('hrms_holidays')->insert(['sub_institute_id' => self::T, 'holiday_name' => 'Other dept', 'from_date' => '2026-08-12', 'to_date' => '2026-08-12', 'department' => '9']);

        $this->assertEquals(1, $this->days('2026-08-01', '2026-08-31', self::T, self::SIX_DAY)['parts']['holidays_+']);
    }

    // ── the Saturday-late rule and the query budget ─────────────────────────────────────────────────

    public function test_a_saturday_that_is_a_weekly_off_is_left_out_of_the_saturday_late_count(): void
    {
        $seen = [];
        $spy = new class($seen) extends PayrollController {
            public function __construct(public array &$seen)
            {
            }

            public function getSaturdayLateCount($from_date, $to_date, $user_id, array $weeklyOffDates = [])
            {
                $this->seen[(int) $user_id] = $weeklyOffDates;

                return 0;
            }
        };

        foreach ([self::FIVE_DAY, self::SIX_DAY] as $id) {
            $spy->getTotalDays(new Request(['type' => 'API', 'sub_institute_id' => self::T, 'syear' => 2026, 'from_date' => '2026-08-01', 'to_date' => '2026-08-31', 'emp_id' => $id]), self::T);
        }

        $this->assertContains('2026-08-08', $seen[self::FIVE_DAY], 'Saturday 8 August is a weekly off for the five-day person: it cannot be late');
        $this->assertContains('2026-08-09', $seen[self::FIVE_DAY]);
        $this->assertNotContains('2026-08-08', $seen[self::SIX_DAY], 'for the six-day person Saturday is a working day and stays in the count');
        $this->assertSame(['2026-08-02', '2026-08-09', '2026-08-16', '2026-08-23', '2026-08-30'], $seen[self::SIX_DAY]);
    }

    public function test_a_calendar_handed_in_gives_the_same_answer_with_fewer_queries(): void
    {
        $request = new Request(['type' => 'API', 'sub_institute_id' => self::T, 'syear' => 2026, 'from_date' => '2026-08-01', 'to_date' => '2026-08-31', 'emp_id' => self::FIVE_DAY]);
        $calendar = WorkingDays::forUsers(self::T, [self::FIVE_DAY], '2026-08-01', '2026-08-31')[self::FIVE_DAY];

        $count = function (?object $with) use ($request): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $answer = $this->payroll()->getTotalDays($request, self::T, $with);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$answer, $queries];
        };

        // each variant is run twice and the SECOND run is measured: the first call of a process warms caches (the leave-counting policy, for one), which would otherwise make
        // whichever variant runs second look cheaper for a reason that has nothing to do with the calendar
        $count(null);
        $count($calendar);
        [$alone, $queriesAlone] = $count(null);
        [$shared, $queriesShared] = $count($calendar);

        $this->assertSame($alone, $shared);
        $this->assertGreaterThanOrEqual(5, $queriesAlone - $queriesShared, 'loading the calendar costs a set of statements; handing one in must save them (the organisation-wide load in monthlyPayrollCreate is what keeps a month of 100+ people fast, F-121)');
    }

    public function test_a_range_that_ends_before_it_starts_counts_nothing_instead_of_failing(): void
    {
        $r = $this->days('2026-08-31', '2026-08-01', self::T, self::SIX_DAY);

        $this->assertEquals(0, $r['total']);
    }

    public function test_a_person_who_is_not_in_the_organisation_still_gets_the_old_answer_not_a_failure(): void
    {
        $r = $this->days('2026-08-01', '2026-08-31', self::OTHER, self::EMP);   // employee 10 belongs to organisation 3, not 4

        $this->assertEquals(0, $r['total'], 'no attendance and no leave in organisation 4 for this id');
        $this->assertEquals(5, $r['parts']['weekoff_+'], 'the Sunday fallback, as before');
    }
}
