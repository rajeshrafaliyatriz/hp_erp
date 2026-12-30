<?php

namespace Tests\Feature\ShiftSchedule;

use App\Services\Attendance\ShiftSchema;
use App\Services\Attendance\WorkingDays;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * WorkingDays::forUsers, the loader half of the one working-days service (S2, 30 Dec 2026), on in-memory sqlite. Frozen clock: Tuesday 2026-12-22 (BuildsShiftWorld).
 *
 * What it protects: a person's week comes through RosterTimeline (a closed assignment answers before its change date, the live columns after), holidays are read the way
 * attendance and leave read them, a department default only fills a gap, another organisation's id gives nothing, and the number of queries does not grow with the headcount.
 * December 2026 starts on a Tuesday: Saturdays are 5, 12, 19, 26 and Sundays 6, 13, 20, 27.
 */
final class WorkingDaysLoaderTest extends TestCase
{
    use BuildsShiftWorld;

    private const FROM = '2026-12-01';

    private const TO = '2026-12-31';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildShiftWorld();

        Schema::table('tbluser', function ($t) {
            $t->date('terminated_date')->nullable();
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
        ShiftSchema::flush();
    }

    protected function tearDown(): void
    {
        $this->tearDownShiftWorld();
        parent::tearDown();
    }

    private function holiday(int $org, string $from, ?string $to = null, ?string $department = '', string $type = 'full', ?string $deletedAt = null): void
    {
        DB::table('hrms_holidays')->insert([
            'sub_institute_id' => $org, 'holiday_name' => 'H ' . $from, 'from_date' => $from, 'to_date' => $to, 'department' => $department, 'day_type' => $type,
            'deleted_at' => $deletedAt, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A closed (or open, valid_to null) assignment row holding a week. */
    private function assignment(int $org, int $user, array $week, string $from, ?string $to, string $kind = 'custom'): void
    {
        DB::table('hrms_shift_assignments')->insert([
            'sub_institute_id' => $org, 'user_id' => $user, 'shift_id' => null, 'kind' => $kind, 'week' => json_encode($week), 'valid_from' => $from, 'valid_to' => $to,
            'source' => 'shift_assign', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_each_person_gets_their_own_week_and_another_organisations_id_gives_nothing(): void
    {
        $five  = $this->staff(self::A, $this->monToFri());
        $six   = $this->staff(self::A, $this->monToFri() + ['saturday' => ['09:00', '18:00']]);
        $other = $this->staff(self::B, $this->monToFri());

        $calendars = WorkingDays::forUsers(self::A, [$five, $six, $other, 987654], self::FROM, self::TO);

        $this->assertSame([$five, $six], array_keys($calendars), 'the other organisation\'s person and the unknown id are absent');
        $this->assertSame(8, $calendars[$five]->count(WorkingDays::WEEKLY_OFF));
        $this->assertSame(['2026-12-06', '2026-12-13', '2026-12-20', '2026-12-27'], $calendars[$six]->weeklyOffDates());
        $this->assertSame(['live_columns' => 31], $calendars[$five]->sources());
    }

    public function test_a_closed_assignment_answers_before_its_end_and_the_live_columns_after(): void
    {
        $person = $this->staff(self::A, $this->monToFri());
        $this->assignment(self::A, $person, self::monSat(), '2026-11-01', '2026-12-14');
        $this->assignment(self::A, $person, self::monFri(), '2026-12-15', null);

        $calendar = WorkingDays::forUsers(self::A, [$person], self::FROM, self::TO)[$person];

        $this->assertSame(['2026-12-06', '2026-12-13', '2026-12-19', '2026-12-20', '2026-12-26', '2026-12-27'], $calendar->weeklyOffDates());
        $this->assertSame(WorkingDays::SOURCE_ASSIGNMENT, $calendar->on('2026-12-14')['source']);
        $this->assertSame(WorkingDays::SOURCE_LIVE_COLUMNS, $calendar->on('2026-12-15')['source']);
    }

    public function test_a_person_with_no_roster_keeps_sunday_as_the_weekly_off_unless_the_caller_says_otherwise(): void
    {
        $person = $this->staff(self::A);

        $payroll = WorkingDays::forUsers(self::A, [$person], self::FROM, self::TO)[$person];
        $strict  = WorkingDays::forUsers(self::A, [$person], self::FROM, self::TO, ['fallback' => false])[$person];

        $this->assertSame(['2026-12-06', '2026-12-13', '2026-12-20', '2026-12-27'], $payroll->weeklyOffDates());
        $this->assertSame(['org_default' => 31], $payroll->sources());
        $this->assertSame(31, $strict->count(WorkingDays::NOT_SET));
    }

    public function test_holidays_follow_attendance_and_leave_overlap_department_deleted_and_whole_organisation(): void
    {
        $this->holiday(self::A, '2026-11-30', '2026-12-02', '');           // starts before the month
        $this->holiday(self::A, '2026-12-07', null, '');                    // whole organisation, no end date
        $this->holiday(self::A, '2026-12-08', '2026-12-08', '5');           // department 5 only
        $this->holiday(self::A, '2026-12-09', '2026-12-09', '', 'full', '2026-12-01 00:00:00'); // deleted
        $this->holiday(self::A, '2026-12-10', '2026-12-10', '0', 'half');   // "0" is the whole organisation
        $this->holiday(self::B, '2026-12-11', '2026-12-11', '');            // another organisation

        $five = $this->staff(self::A, $this->monToFri(), 5);
        $six  = $this->staff(self::A, $this->monToFri(), 6);
        $none = $this->staff(self::A, $this->monToFri(), null);

        $calendars = WorkingDays::forUsers(self::A, [$five, $six, $none], self::FROM, self::TO);

        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-07', '2026-12-08', '2026-12-10'], $calendars[$five]->holidayDates());
        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-07', '2026-12-10'], $calendars[$six]->holidayDates());
        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-07', '2026-12-10'], $calendars[$none]->holidayDates());
        $this->assertSame('half', $calendars[$five]->on('2026-12-10')['holiday']['day_type']);
    }

    public function test_a_department_default_fills_a_gap_but_never_overrides_a_roster(): void
    {
        $monThu = $this->shift(self::A, 'Four days', ['monday' => ['09:00', '18:00'], 'tuesday' => ['09:00', '18:00'], 'wednesday' => ['09:00', '18:00'], 'thursday' => ['09:00', '18:00']]);
        DB::table('hrms_department_shift_defaults')->insert(['sub_institute_id' => self::A, 'department_id' => 6, 'shift_id' => $monThu, 'created_at' => now(), 'updated_at' => now()]);

        $gap = $this->staff(self::A, null, 6);
        $own = $this->staff(self::A, $this->monToFri(), 6);

        $calendars = WorkingDays::forUsers(self::A, [$gap, $own], self::FROM, self::TO);

        $this->assertSame(['department_default' => 31], $calendars[$gap]->sources());
        $this->assertSame('weekly_off', $calendars[$gap]->kindOn('2026-12-04'), 'Friday is off on the four-day default');
        $this->assertSame(['live_columns' => 31], $calendars[$own]->sources());
        $this->assertSame('working', $calendars[$own]->kindOn('2026-12-04'));
    }

    public function test_employment_dates_are_only_applied_when_asked(): void
    {
        $person = $this->staff(self::A, $this->monToFri(), null, ['joined_date' => '2026-12-10', 'terminated_date' => '2026-12-20']);

        $plain = WorkingDays::forUsers(self::A, [$person], self::FROM, self::TO)[$person];
        $asked = WorkingDays::forUsers(self::A, [$person], self::FROM, self::TO, ['employment' => true])[$person];

        $this->assertSame(0, $plain->count(WorkingDays::NOT_EMPLOYED));
        $this->assertSame(9 + 11, $asked->count(WorkingDays::NOT_EMPLOYED));
        $this->assertSame('working', $asked->kindOn('2026-12-10'));
        $this->assertSame('not_employed', $asked->kindOn('2026-12-21'));
    }

    public function test_the_number_of_queries_does_not_grow_with_the_headcount(): void
    {
        $this->holiday(self::A, '2026-12-25');
        $few = [];
        for ($i = 0; $i < 3; $i++) {
            $few[] = $this->staff(self::A, $this->monToFri(), 5);
        }
        $many = $few;
        for ($i = 0; $i < 27; $i++) {
            $many[] = $this->staff(self::A, $i % 2 ? $this->monToFri() : null, 5 + ($i % 3));
        }

        $count = function (array $ids): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            WorkingDays::forUsers(self::A, $ids, self::FROM, self::TO);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $forThree  = $count($few);
        $forThirty = $count($many);

        $this->assertSame($forThree, $forThirty, 'one set of queries for the organisation, not one per person');
        $this->assertLessThanOrEqual(20, $forThirty, 'a handful of queries (sqlite asks the schema again on every call, MariaDB once per request)');
    }

    public function test_a_host_without_the_shift_tables_behaves_as_before_them_so_payroll_keeps_its_sunday(): void
    {
        $person = $this->staff(self::A, $this->monToFri());
        Schema::drop('hrms_shift_assignments');
        ShiftSchema::flush();

        $calendar = WorkingDays::forUsers(self::A, [$person], self::FROM, self::TO)[$person];

        $this->assertSame(['2026-12-06', '2026-12-13', '2026-12-20', '2026-12-27'], $calendar->weeklyOffDates(), 'no shift schema: nobody has a roster, the fallback decides');
        $this->assertSame(['org_default' => 31], $calendar->sources());
    }

    public function test_an_empty_list_or_a_missing_organisation_costs_no_query_and_gives_nothing(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->assertSame([], WorkingDays::forUsers(self::A, [], self::FROM, self::TO));
        $this->assertSame([], WorkingDays::forUsers(0, [1], self::FROM, self::TO));
        $this->assertSame([], DB::getQueryLog());
    }
}
