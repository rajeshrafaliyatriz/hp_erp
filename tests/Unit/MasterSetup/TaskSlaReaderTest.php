<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\TaskPrioritySlaArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\TaskManagement\TaskSla;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The reader of Task priorities and deadlines on a database (in-memory sqlite): which policy applies to whom, the hours of a priority, the clock over the organisation's REAL calendar
 * (`hrms_weekdays` and `hrms_holidays`, read as leave reads them) and the default due date of a new task.
 *
 * THE WORLD. Organisation 10 works Monday to Friday, with a half day on Saturday and Sunday off (`hrms_weekdays`). Department 5 has a holiday on Tue 5 Jan 2027, department 9 on Wed 6 Jan,
 * the whole organisation on Fri 8 Jan (a department list "5,7" has one on Mon 11 Jan). Person 1 and person 4 are in department 5, person 2 in department 9, person 3 in none, person 5 is
 * in organisation 11. Weekdays checked with a calendar function: Mon 4 Jan, Tue 5, Wed 6, Thu 7, Fri 8, Sat 9, Sun 10, Mon 11 January 2027; Thu 31 Dec 2026.
 * Working hours 09:00 to 18:00 unless a case saves others. "Made" times are Kolkata's clock (the organisation's zone, the default).
 */
class TaskSlaReaderTest extends TestCase
{
    private const T = 10;

    private const OTHER = 11;

    private const TODAY = '2027-01-01';

    private PolicyStore $store;

    private TaskSla $sla;

    private TaskPrioritySlaArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

        $pdo = DB::connection()->getPdo();
        // MySQL's FIND_IN_SET: 1-based position of the whole item in a comma list, 0 when absent, NULL for a NULL list.
        $pdo->sqliteCreateFunction('FIND_IN_SET', fn ($needle, $list) => $list === null ? null : (($i = array_search((string) $needle, explode(',', (string) $list), true)) === false ? 0 : $i + 1), 2);

        Schema::create('tbluser', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
        });
        DB::table('tbluser')->insert([
            ['id' => 1, 'sub_institute_id' => self::T, 'department_id' => 5], ['id' => 2, 'sub_institute_id' => self::T, 'department_id' => 9],
            ['id' => 3, 'sub_institute_id' => self::T, 'department_id' => null], ['id' => 4, 'sub_institute_id' => self::T, 'department_id' => 5],
            ['id' => 5, 'sub_institute_id' => self::OTHER, 'department_id' => 5],
        ]);

        Schema::create('hrms_weekdays', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('day', 50)->nullable();
            $t->string('day_type', 50)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_holidays', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('holiday_name', 191)->nullable();
            $t->string('department', 191)->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('task_management_priorities', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name', 100);
            $t->unsignedInteger('sort_order')->default(50);
            $t->unsignedInteger('sla_hours')->nullable();
            $t->string('color', 30)->nullable();
            $t->boolean('active')->default(true);
        });

        foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] as $day) {
            DB::table('hrms_weekdays')->insert(['sub_institute_id' => self::T, 'day' => $day, 'day_type' => 'full']);
        }
        DB::table('hrms_weekdays')->insert([
            ['sub_institute_id' => self::T, 'day' => 'Saturday', 'day_type' => 'half'],
            ['sub_institute_id' => self::T, 'day' => 'Sunday', 'day_type' => 'weekend'],
            // another organisation's pattern (Sunday is a working day there) must never be read for organisation 10
            ['sub_institute_id' => self::OTHER, 'day' => 'Sunday', 'day_type' => 'full'],
        ]);
        DB::table('hrms_holidays')->insert([
            ['sub_institute_id' => self::T, 'holiday_name' => 'Sales day', 'department' => '5', 'from_date' => '2027-01-05', 'to_date' => '2027-01-05'],
            ['sub_institute_id' => self::T, 'holiday_name' => 'Accounts day', 'department' => '9', 'from_date' => '2027-01-06', 'to_date' => '2027-01-06'],
            ['sub_institute_id' => self::T, 'holiday_name' => 'Everyone', 'department' => '', 'from_date' => '2027-01-08', 'to_date' => null],
            ['sub_institute_id' => self::T, 'holiday_name' => 'Two departments', 'department' => '5,7', 'from_date' => '2027-01-11', 'to_date' => '2027-01-11'],
            ['sub_institute_id' => self::OTHER, 'holiday_name' => 'Another organisation', 'department' => '', 'from_date' => '2027-01-07', 'to_date' => '2027-01-07'],
        ]);

        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                $out = [];
                foreach (DB::table('tbluser')->where('sub_institute_id', $tenant)->whereIn('id', $userIds)->get(['id', 'department_id']) as $row) {
                    $out[(int) $row->id] = ['department' => $row->department_id !== null ? (int) $row->department_id : null, 'category' => null];
                }

                return $out;
            }
        };
        $this->store = new PolicyStore();
        $this->sla = new TaskSla(new Resolver($this->store, $facts));
        $this->area = new TaskPrioritySlaArea();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, ?int>  $hours  level => working hours
     * @return array<string, mixed>
     */
    private function policy(array $hours, string $start = '09:00', string $end = '18:00'): array
    {
        $levels = [];
        foreach ($hours as $level => $n) {
            $levels[$level] = ['sla_hours' => $n];
        }

        return $this->area->normalise(self::T, ['work_start' => $start, 'work_end' => $end, 'levels' => $levels]);
    }

    /** @param  array<string, mixed>  $clean */
    private function save(string $scope, string $id, array $clean, string $from = self::TODAY, int $tenant = self::T): Version
    {
        return $this->store->append($tenant, TaskSla::AREA, $scope, $id, Version::SET, $clean, $from, $from, null, 1);
    }

    /** A moment on Kolkata's clock, the organisation's own. */
    private function at(string $moment): CarbonImmutable
    {
        return CarbonImmutable::parse($moment, 'Asia/Kolkata');
    }

    /** @return array<string, mixed> */
    private function columns(?string $date = null, ?string $start = null, ?string $end = null, ?string $planned = null): array
    {
        return ['task_date' => $date, 'time_start' => $start, 'time_end' => $end, 'planned_start_date' => $planned, 'task_title' => 'Untouched'];
    }

    // ── the policy ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_before_any_version_the_defaults_apply_working_hours_9_to_6_and_no_hours_for_any_level(): void
    {
        $answer = $this->sla->policyFor(self::T, 1, '2027-01-04');

        $this->assertSame(['work_start' => '09:00', 'work_end' => '18:00', 'levels' => ['urgent' => null, 'high' => null, 'medium' => null, 'low' => null], 'source' => 'default'], $answer);
        $this->assertSame($answer, TaskSla::defaults());
        $this->assertSame($answer, $this->sla->policyFor(self::T, null, '2027-01-04'), 'no person asks for the organisation: the same');
    }

    public function test_a_host_without_the_policy_table_has_the_defaults_and_never_fails(): void
    {
        Schema::drop(PolicyStore::TABLE);

        $this->assertSame(TaskSla::defaults(), $this->sla->policyFor(self::T, 1, '2027-01-04'));
        $this->assertNull($this->sla->hoursFor(self::T, 1, 'Urgent', '2027-01-04'));
        $this->assertSame($this->columns(), $this->sla->applyDefault(self::T, 1, 'Urgent', $this->columns(), $this->at('2027-01-04 16:00')));
    }

    public function test_the_organisations_version_applies_to_everyone_and_says_where_it_came_from(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 4, 'high' => 8, 'medium' => null, 'low' => null], '10:00', '19:00'));

        $for = $this->sla->policyFor(self::T, 1, '2027-01-04');
        $this->assertSame('organisation', $for['source']);
        $this->assertSame(['10:00', '19:00'], [$for['work_start'], $for['work_end']]);
        $this->assertSame(['urgent' => 4, 'high' => 8, 'medium' => null, 'low' => null], $for['levels']);
        $this->assertSame($for, $this->sla->policyFor(self::T, 3, '2027-01-04'), 'a person with no department gets the same');
        $this->assertSame($for, $this->sla->policyFor(self::T, null, '2027-01-04'));
    }

    public function test_the_narrowest_level_that_holds_a_version_wins_person_then_department_then_organisation(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 24]));
        $this->save(Scope::DEPARTMENT, '5', $this->policy(['urgent' => 12]));
        $this->save(Scope::EMPLOYEE, '4', $this->policy(['urgent' => 2]));

        $this->assertSame([2, 'employee'], [$this->sla->policyFor(self::T, 4, '2027-01-04')['levels']['urgent'], $this->sla->policyFor(self::T, 4, '2027-01-04')['source']]);
        $this->assertSame([12, 'department'], [$this->sla->policyFor(self::T, 1, '2027-01-04')['levels']['urgent'], $this->sla->policyFor(self::T, 1, '2027-01-04')['source']]);
        $this->assertSame([24, 'organisation'], [$this->sla->policyFor(self::T, 2, '2027-01-04')['levels']['urgent'], $this->sla->policyFor(self::T, 2, '2027-01-04')['source']]);
    }

    public function test_a_version_applies_from_its_day_and_a_later_one_replaces_it_without_touching_the_past(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 24]), '2027-01-01');
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 4]), '2027-01-10');

        $this->assertSame(24, $this->sla->policyFor(self::T, 1, '2027-01-09')['levels']['urgent'], 'the day before the change');
        $this->assertSame(4, $this->sla->policyFor(self::T, 1, '2027-01-10')['levels']['urgent'], 'from the day it starts');
        $this->assertSame(TaskSla::defaults(), $this->sla->policyFor(self::T, 1, '2026-12-31'), 'before anything was saved: the defaults');
    }

    public function test_another_organisations_policy_and_person_are_never_read(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 4]), self::TODAY, self::OTHER);
        $this->save(Scope::DEPARTMENT, '5', $this->policy(['urgent' => 6]), self::TODAY, self::OTHER);

        $this->assertSame(TaskSla::defaults(), $this->sla->policyFor(self::T, 1, '2027-01-04'), 'organisation 10 saved nothing');
        $this->assertSame(TaskSla::defaults(), $this->sla->policyFor(self::T, 5, '2027-01-04'), 'person 5 is not organisation 10\'s: the organisation\'s own answer, which is the default');
        $this->assertSame(6, $this->sla->policyFor(self::OTHER, 5, '2027-01-04')['levels']['urgent']);
    }

    public function test_a_stored_version_that_was_edited_by_hand_into_nonsense_falls_back_value_by_value(): void
    {
        DB::table(PolicyStore::TABLE)->insert([
            'sub_institute_id' => self::T, 'area_key' => TaskSla::AREA, 'scope_type' => 'organisation', 'scope_id' => '', 'version_no' => 1, 'effective_from' => '2027-01-01', 'state' => 'set',
            'payload' => json_encode(['work_start' => '25:99', 'work_end' => '18:00', 'levels' => ['urgent' => ['sla_hours' => 0], 'high' => ['sla_hours' => 9999], 'medium' => ['sla_hours' => 'x'], 'low' => ['sla_hours' => 6]]]),
            'schema_version' => 1, 'created_by' => 1, 'created_at' => '2027-01-01 00:00:00',
        ]);

        $answer = $this->sla->policyFor(self::T, 1, '2027-01-04');
        $this->assertSame(['09:00', '18:00'], [$answer['work_start'], $answer['work_end']], 'a time that is not a time: the default working day');
        $this->assertSame(['urgent' => null, 'high' => null, 'medium' => null, 'low' => 6], $answer['levels']);
    }

    public function test_a_working_day_longer_than_sixteen_hours_in_a_stored_version_is_the_default_day(): void
    {
        DB::table(PolicyStore::TABLE)->insert([
            'sub_institute_id' => self::T, 'area_key' => TaskSla::AREA, 'scope_type' => 'organisation', 'scope_id' => '', 'version_no' => 1, 'effective_from' => '2027-01-01', 'state' => 'set',
            'payload' => json_encode(['work_start' => '00:00', 'work_end' => '23:00', 'levels' => ['urgent' => ['sla_hours' => 4]]]), 'schema_version' => 1, 'created_by' => 1, 'created_at' => '2027-01-01 00:00:00',
        ]);

        $answer = $this->sla->policyFor(self::T, 1, '2027-01-04');
        $this->assertSame(['09:00', '18:00', 4], [$answer['work_start'], $answer['work_end'], $answer['levels']['urgent']]);
    }

    // ── the hours of a priority ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_system_level_takes_its_hours_from_the_policy_in_any_capitals(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 4, 'high' => 8, 'medium' => 24, 'low' => null]));

        $this->assertSame(4, $this->sla->hoursFor(self::T, 1, 'Urgent', '2027-01-04'));
        $this->assertSame(4, $this->sla->hoursFor(self::T, 1, ' urgent ', '2027-01-04'));
        $this->assertSame(8, $this->sla->hoursFor(self::T, 1, 'HIGH', '2027-01-04'));
        $this->assertSame(24, $this->sla->hoursFor(self::T, 1, 'Medium', '2027-01-04'));
        $this->assertNull($this->sla->hoursFor(self::T, 1, 'Low', '2027-01-04'), 'a level with no hours has no clock');
    }

    public function test_a_custom_priority_takes_its_own_hours_and_only_while_it_is_active_and_the_organisations_own(): void
    {
        DB::table('task_management_priorities')->insert([
            ['sub_institute_id' => self::T, 'name' => 'Critical', 'sla_hours' => 12, 'active' => 1],
            ['sub_institute_id' => self::T, 'name' => 'Retired', 'sla_hours' => 12, 'active' => 0],
            ['sub_institute_id' => self::T, 'name' => 'Whenever', 'sla_hours' => null, 'active' => 1],
            ['sub_institute_id' => self::OTHER, 'name' => 'Theirs', 'sla_hours' => 5, 'active' => 1],
        ]);
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 4, 'high' => 8, 'medium' => 24, 'low' => 48]));

        $this->assertSame(12, $this->sla->hoursFor(self::T, 1, 'Critical', '2027-01-04'));
        $this->assertSame(12, $this->sla->hoursFor(self::T, 1, 'critical', '2027-01-04'), 'the name is matched in any capitals, as resolvePriority does');
        $this->assertNull($this->sla->hoursFor(self::T, 1, 'Retired', '2027-01-04'), 'an inactive priority is not a legal one');
        $this->assertNull($this->sla->hoursFor(self::T, 1, 'Whenever', '2027-01-04'), 'a custom priority with no hours has no clock');
        $this->assertNull($this->sla->hoursFor(self::T, 1, 'Theirs', '2027-01-04'), 'another organisation\'s priority');
        $this->assertNull($this->sla->hoursFor(self::T, 1, 'Made up', '2027-01-04'));
        $this->assertNull($this->sla->hoursFor(self::T, 1, '', '2027-01-04'));
    }

    public function test_a_host_whose_priorities_table_has_no_hours_column_has_no_custom_clock(): void
    {
        Schema::drop('task_management_priorities');
        Schema::create('task_management_priorities', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->boolean('active')->default(true);
        });
        DB::table('task_management_priorities')->insert(['sub_institute_id' => self::T, 'name' => 'Critical', 'active' => 1]);

        $this->assertNull($this->sla->hoursFor(self::T, 1, 'Critical', '2027-01-04'));
    }

    // ── the clock on the organisation's own calendar ─────────────────────────────────────────────────────────────────────────────────

    public function test_the_weekly_offs_and_the_half_day_come_from_the_weekdays_table(): void
    {
        // Fri 1 Jan 2027 16:00 + 8 hours: 2 hours of Friday, Sat 2 Jan 4.5 hours (the half day), Sunday off, Mon 4 Jan 09:00 + 1.5 hours; no holiday falls in these four days
        $this->assertSame('2027-01-04 10:30', $this->sla->deadline(self::T, null, $this->at('2027-01-01 16:00'), 8, '09:00', '18:00')->format('Y-m-d H:i'));
    }

    public function test_a_holiday_of_the_persons_department_is_skipped_and_another_departments_is_not(): void
    {
        // Mon 4 Jan 16:00 + 4 hours: 2 hours of Monday, then the next window
        $dept5 = $this->sla->deadline(self::T, 5, $this->at('2027-01-04 16:00'), 4, '09:00', '18:00');
        $dept9 = $this->sla->deadline(self::T, 9, $this->at('2027-01-04 16:00'), 4, '09:00', '18:00');

        // department 5 is off on Tue 5 Jan: Wed 6 Jan 09:00 + 2 hours (department 9's holiday on Wed 6 Jan is NOT department 5's)
        $this->assertSame('2027-01-06 11:00', $dept5->format('Y-m-d H:i'));
        // department 9 works Tue 5 Jan: Tue 09:00 + 2 hours (department 5's holiday is not theirs)
        $this->assertSame('2027-01-05 11:00', $dept9->format('Y-m-d H:i'));
    }

    public function test_each_department_meets_its_own_holiday_when_the_walk_reaches_it(): void
    {
        // made Tue 5 Jan 16:00 + 4 hours
        // department 9: Tue 2 hours, Wed 6 Jan is their holiday, Thu 7 Jan 09:00 + 2 hours
        $this->assertSame('2027-01-07 11:00', $this->sla->deadline(self::T, 9, $this->at('2027-01-05 16:00'), 4, '09:00', '18:00')->format('Y-m-d H:i'));
        // department 5: made on their own holiday Tue 5 Jan: no window that day, Wed 6 Jan 09:00 + 4 hours
        $this->assertSame('2027-01-06 13:00', $this->sla->deadline(self::T, 5, $this->at('2027-01-05 16:00'), 4, '09:00', '18:00')->format('Y-m-d H:i'));
    }

    public function test_a_holiday_for_the_whole_organisation_and_one_for_a_list_of_departments_are_skipped(): void
    {
        // Thu 7 Jan 17:00 + 3 hours for department 5: 1 hour of Thursday, Fri 8 Jan is everyone's holiday, Sat 9 Jan (half day) 09:00 + 2 hours
        $this->assertSame('2027-01-09 11:00', $this->sla->deadline(self::T, 5, $this->at('2027-01-07 17:00'), 3, '09:00', '18:00')->format('Y-m-d H:i'));
        // Sat 9 Jan 09:00 + 5 hours for department 5: 4.5 hours of Saturday, Sunday off, Mon 11 Jan is the holiday of "5,7", Tue 12 Jan 09:00 + 30 minutes
        // (department 5 also has Tue 5 Jan, which is behind us)
        $this->assertSame('2027-01-12 09:30', $this->sla->deadline(self::T, 5, $this->at('2027-01-09 09:00'), 5, '09:00', '18:00')->format('Y-m-d H:i'));
        // the same Saturday for department 9, who works that Monday: Mon 11 Jan 09:00 + 30 minutes
        $this->assertSame('2027-01-11 09:30', $this->sla->deadline(self::T, 9, $this->at('2027-01-09 09:00'), 5, '09:00', '18:00')->format('Y-m-d H:i'));
    }

    public function test_another_organisations_calendar_is_never_read(): void
    {
        // organisation 11 keeps Sunday as a working day (a row that comes AFTER organisation 10's own Sunday row) and has a holiday on Thu 7 Jan; neither is organisation 10's.
        // Thu 7 Jan 09:00 + 1 hour for department 9 is 10:00 that Thursday: organisation 11's holiday does not move it
        $this->assertSame('2027-01-07 10:00', $this->sla->deadline(self::T, 9, $this->at('2027-01-07 09:00'), 1, '09:00', '18:00')->format('Y-m-d H:i'));
        // Sat 9 Jan 09:00 + 5 hours: 4.5 hours of Saturday, then Sunday is organisation 10's weekly off, so it is Mon 11 Jan 09:00 + 30 minutes (not Sunday 10 Jan)
        $this->assertSame('2027-01-11 09:30', $this->sla->deadline(self::T, 9, $this->at('2027-01-09 09:00'), 5, '09:00', '18:00')->format('Y-m-d H:i'));
    }

    public function test_an_organisation_with_no_weekdays_rows_works_every_day_as_leave_does(): void
    {
        // organisation 12 has no weekday rows and no holidays: Sat 9 Jan 2027 and Sun 10 Jan are working days. Sat 9 Jan 16:00 + 4 hours: 2 hours of Saturday, Sun 10 Jan 09:00 + 2 hours
        $this->assertSame('2027-01-10 11:00', $this->sla->deadline(12, null, $this->at('2027-01-09 16:00'), 4, '09:00', '18:00')->format('Y-m-d H:i'));
    }

    public function test_a_host_without_the_calendar_tables_counts_every_day_as_a_working_day(): void
    {
        Schema::drop('hrms_weekdays');
        Schema::drop('hrms_holidays');

        $this->assertSame('2027-01-10 11:00', $this->sla->deadline(self::T, 5, $this->at('2027-01-09 16:00'), 4, '09:00', '18:00')->format('Y-m-d H:i'));
    }

    public function test_a_walk_longer_than_one_stretch_of_the_calendar_reads_on_without_a_gap(): void
    {
        // organisation 12 works every day; a 1 hour working day 09:00 to 10:00 makes 100 working hours 100 days: Mon 4 Jan + 99 days is Tue 13 Apr 2027 (Jan has 27 more days after the 4th,
        // Feb 28, Mar 31 is +86, Apr 13 is +99), and the calendar is read in stretches of 90 days, so this crosses one
        $this->assertSame('2027-04-13 10:00', $this->sla->deadline(12, null, $this->at('2027-01-04 09:00'), 100, '09:00', '10:00')->format('Y-m-d H:i'));
    }

    // ── the default due date of a new task ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_task_with_no_typed_due_date_gets_the_deadline_of_its_priority(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 4, 'high' => 8, 'medium' => null, 'low' => null]));

        // person 2 is in department 9. Made Mon 4 Jan 16:00 (Kolkata) + 4 hours: Monday 2 hours, Tue 5 Jan 09:00 + 2 hours (Tuesday is department 5's holiday, not theirs)
        $withDepartment9 = $this->sla->applyDefault(self::T, 2, 'Urgent', $this->columns(), $this->at('2027-01-04 16:00'));
        $this->assertSame('2027-01-05', $withDepartment9['task_date']);
        $this->assertSame('11:00', $withDepartment9['time_end']);
        $this->assertNull($withDepartment9['time_start'], 'the opening of the task is not invented');
        $this->assertSame('Untouched', $withDepartment9['task_title'], 'every other column comes back as it was');
    }

    public function test_the_assignees_own_department_calendar_decides_the_day(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 4]));

        $dept5 = $this->sla->applyDefault(self::T, 1, 'Urgent', $this->columns(), $this->at('2027-01-04 16:00'));
        $this->assertSame(['2027-01-06', '11:00'], [$dept5['task_date'], $dept5['time_end']], 'department 5 is off on Tue 5 Jan');

        $dept9 = $this->sla->applyDefault(self::T, 2, 'Urgent', $this->columns(), $this->at('2027-01-04 16:00'));
        $this->assertSame(['2027-01-05', '11:00'], [$dept9['task_date'], $dept9['time_end']], 'department 9 works it: the other department\'s holiday is ignored');
    }

    public function test_a_typed_due_date_always_wins_even_when_the_priority_has_hours(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 4]));

        $typed = $this->columns('2027-03-15', null, '17:00');
        $this->assertSame($typed, $this->sla->applyDefault(self::T, 1, 'Urgent', $typed, $this->at('2027-01-04 16:00')));
    }

    public function test_a_typed_time_is_never_replaced_and_a_typed_start_stops_the_end_being_invented(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 4]));

        $typedEnd = $this->sla->applyDefault(self::T, 2, 'Urgent', $this->columns(null, null, '15:30'), $this->at('2027-01-04 16:00'));
        $this->assertSame(['2027-01-05', '15:30'], [$typedEnd['task_date'], $typedEnd['time_end']], 'the date is filled in, the typed end time stays');

        $typedStart = $this->sla->applyDefault(self::T, 2, 'Urgent', $this->columns(null, '10:00', null), $this->at('2027-01-04 16:00'));
        $this->assertSame(['2027-01-05', '10:00', null], [$typedStart['task_date'], $typedStart['time_start'], $typedStart['time_end']], 'a typed start: no end is made up that could come before it');
    }

    public function test_a_priority_with_no_hours_leaves_the_task_exactly_as_it_was(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 4, 'high' => null, 'medium' => null, 'low' => null]));

        foreach (['Low', 'High', 'Medium', 'Made up', ''] as $priority) {
            $this->assertSame($this->columns(), $this->sla->applyDefault(self::T, 1, $priority, $this->columns(), $this->at('2027-01-04 16:00')), 'priority "' . $priority . '"');
        }
    }

    public function test_an_organisation_that_never_wrote_a_policy_changes_nothing_for_any_priority(): void
    {
        foreach (['Urgent', 'High', 'Medium', 'Low'] as $priority) {
            $this->assertSame($this->columns(), $this->sla->applyDefault(self::T, 1, $priority, $this->columns(), $this->at('2027-01-04 16:00')), $priority);
        }
    }

    public function test_a_custom_priority_uses_its_own_hours_not_the_policys(): void
    {
        DB::table('task_management_priorities')->insert(['sub_institute_id' => self::T, 'name' => 'Critical', 'sla_hours' => 12, 'active' => 1]);
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 4]));

        // department 9, made Mon 4 Jan 16:00 + 12 hours: Monday 2 hours, Tue 5 Jan 9 hours (1 left), Wed 6 Jan is department 9's holiday, Thu 7 Jan 09:00 + 1 hour
        $due = $this->sla->applyDefault(self::T, 2, 'Critical', $this->columns(), $this->at('2027-01-04 16:00'));
        $this->assertSame(['2027-01-07', '10:00'], [$due['task_date'], $due['time_end']]);
    }

    public function test_the_assignees_own_version_decides_the_hours_and_the_working_day(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 24]));
        $this->save(Scope::EMPLOYEE, '2', $this->policy(['urgent' => 4], '10:00', '16:00'));

        // person 2 (department 9): 10:00 to 16:00, 4 hours. Made Mon 4 Jan 14:00: 2 hours of Monday (to 16:00), Tue 5 Jan 10:00 + 2 hours = 12:00
        $own = $this->sla->applyDefault(self::T, 2, 'Urgent', $this->columns(), $this->at('2027-01-04 14:00'));
        $this->assertSame(['2027-01-05', '12:00'], [$own['task_date'], $own['time_end']]);

        // person 4 (department 5) has no version of their own: the organisation's 24 hours, 09:00 to 18:00. Made Mon 4 Jan 14:00: 4 hours of Monday (14:00 to 18:00), Tue 5 Jan is department 5's
        // holiday, Wed 6 Jan 9 hours and Thu 7 Jan 9 hours (22 so far), Fri 8 Jan is everyone's holiday, and the last 2 hours are Sat 9 Jan 09:00 to 11:00
        $organisation = $this->sla->applyDefault(self::T, 4, 'Urgent', $this->columns(), $this->at('2027-01-04 14:00'));
        $this->assertSame(['2027-01-09', '11:00'], [$organisation['task_date'], $organisation['time_end']]);
    }

    public function test_a_planned_start_after_the_deadline_leaves_the_task_alone(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 4]));

        $planned = $this->columns(null, null, null, '2027-02-01');
        $this->assertSame($planned, $this->sla->applyDefault(self::T, 2, 'Urgent', $planned, $this->at('2027-01-04 16:00')), 'a due date before the planned start would be wrong');

        $early = $this->sla->applyDefault(self::T, 2, 'Urgent', $this->columns(null, null, null, '2027-01-05'), $this->at('2027-01-04 16:00'));
        $this->assertSame('2027-01-05', $early['task_date'], 'a planned start on the due day is fine');
    }

    public function test_a_calendar_with_no_working_day_leaves_the_task_alone_instead_of_failing(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 4]));
        DB::table('hrms_weekdays')->where('sub_institute_id', self::T)->update(['day_type' => 'weekend']);

        $this->assertSame($this->columns(), $this->sla->applyDefault(self::T, 2, 'Urgent', $this->columns(), $this->at('2027-01-04 16:00')));
    }

    public function test_with_no_made_time_it_counts_from_now_on_the_organisations_clock(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 4]));
        // 10:30 UTC on Mon 4 Jan 2027 is 16:00 in Kolkata (UTC+5:30)
        Carbon::setTestNow('2027-01-04 10:30:00');

        $due = $this->sla->applyDefault(self::T, 2, 'Urgent', $this->columns());
        $this->assertSame(['2027-01-05', '11:00'], [$due['task_date'], $due['time_end']]);
    }

    public function test_a_task_made_after_midnight_in_the_organisations_zone_is_counted_on_that_zones_day(): void
    {
        $this->save(Scope::ORGANISATION, '', $this->policy(['urgent' => 1]));
        // 22:00 UTC on Mon 4 Jan is 03:30 on Tue 5 Jan in Kolkata: before opening, so the clock starts at 09:00 that Tuesday and 1 hour ends at 10:00 (department 9 works Tuesday)
        Carbon::setTestNow('2027-01-04 22:00:00');

        $due = $this->sla->applyDefault(self::T, 2, 'Urgent', $this->columns());
        $this->assertSame(['2027-01-05', '10:00'], [$due['task_date'], $due['time_end']]);
    }

    public function test_an_organisation_that_does_not_exist_changes_nothing(): void
    {
        $this->assertSame($this->columns(), $this->sla->applyDefault(0, 1, 'Urgent', $this->columns(), $this->at('2027-01-04 16:00')));
    }

    // ── the words of the four levels (Track 20: the owner's answers D17 and D34) ─────────────────────────────────────────────────

    /** @return array<string, string> */
    private function standard(): array
    {
        return ['Urgent' => 'Urgent', 'High' => 'High', 'Medium' => 'Medium', 'Low' => 'Low'];
    }

    /** The organisation's words, saved the way the screen saves them (the area cleans them first). @param array<string, string> $words level => word */
    private function saveWords(array $words, string $from = self::TODAY, int $tenant = self::T): void
    {
        Carbon::setTestNow('2027-01-04 10:30:00');   // "today" is after the day the version starts; the words are read for today (undone in tearDown)
        $levels = [];
        foreach ($words as $level => $word) {
            $levels[$level] = ['label' => $word];
        }
        $this->save(Scope::ORGANISATION, '', $this->area->normalise($tenant, ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => $levels]), $from, $tenant);
    }

    public function test_before_any_version_every_level_has_its_standard_word_and_the_policy_shape_is_unchanged(): void
    {
        $this->assertSame($this->standard(), $this->sla->labelsFor(self::T));
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low'], array_keys($this->sla->labelsFor(self::T)), 'always all four, Urgent first');
        $this->assertSame(['work_start', 'work_end', 'levels', 'source'], array_keys($this->sla->policyFor(self::T, 1, '2027-01-04')), 'policyFor keeps its shape: the words are a sibling reader');
        $this->assertSame($this->standard(), $this->sla->labelsFor(0), 'no organisation: the standard words');
    }

    public function test_labelfor_answers_the_organisations_word_for_a_stored_word_in_any_capitals_and_every_other_word_as_it_is(): void
    {
        DB::table('task_management_priorities')->insert([['sub_institute_id' => self::T, 'name' => 'Critical', 'sla_hours' => 12, 'active' => 1], ['sub_institute_id' => self::T, 'name' => 'Retired', 'sla_hours' => 12, 'active' => 0]]);
        $this->saveWords(['urgent' => 'P1', 'low' => 'Whenever']);

        $this->assertSame(['P1', 'High', 'Medium', 'Whenever'], array_values($this->sla->labelsFor(self::T)));
        $this->assertSame(['P1', 'P1', 'P1', 'Whenever', 'High'], [$this->sla->labelFor(self::T, 'Urgent'), $this->sla->labelFor(self::T, 'URGENT'), $this->sla->labelFor(self::T, ' urgent '), $this->sla->labelFor(self::T, 'low'), $this->sla->labelFor(self::T, 'High')]);
        $this->assertSame(['Critical', 'Retired', 'Whenever?', '', '  '], [$this->sla->labelFor(self::T, 'Critical'), $this->sla->labelFor(self::T, 'Retired'), $this->sla->labelFor(self::T, 'Whenever?'), $this->sla->labelFor(self::T, ''), $this->sla->labelFor(self::T, '  ')], 'a custom priority or any other word is its own word');
        $this->assertNull($this->sla->labelFor(self::T, null), 'nothing stays nothing');
    }

    public function test_only_the_organisations_own_version_is_read_for_the_words_never_a_departments_or_a_persons_or_another_organisations(): void
    {
        $this->saveWords(['urgent' => 'P1']);
        // a department's and a person's version that somehow holds words (the screen refuses them): they are not read
        $this->save(Scope::DEPARTMENT, '5', ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => ['urgent' => ['sla_hours' => null, 'label' => 'D1']]]);
        $this->save(Scope::EMPLOYEE, '4', ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => ['urgent' => ['sla_hours' => null, 'label' => 'E1']]]);
        $this->saveWords(['urgent' => 'Z9', 'high' => 'Z8'], self::TODAY, self::OTHER);

        $this->assertSame('P1', $this->sla->labelFor(self::T, 'Urgent'));
        $this->assertSame('Z9', $this->sla->labelFor(self::OTHER, 'Urgent'));
        $this->assertSame('High', $this->sla->labelFor(self::T, 'High'), 'another organisation\'s word is never read');
        $this->assertSame($this->standard(), $this->sla->labelsFor(12), 'an organisation that saved nothing');
    }

    public function test_the_words_apply_from_their_day_and_a_later_version_replaces_them_without_touching_the_past(): void
    {
        $this->saveWords(['urgent' => 'P1'], '2027-01-01');
        $this->saveWords(['urgent' => 'P2'], '2027-01-10');

        $this->assertSame('P1', $this->sla->labelsFor(self::T, '2027-01-09')['Urgent']);
        $this->assertSame('P2', $this->sla->labelsFor(self::T, '2027-01-10')['Urgent']);
        $this->assertSame($this->standard(), $this->sla->labelsFor(self::T, '2026-12-31'), 'before anything was saved');

        $this->expectException(\InvalidArgumentException::class);
        $this->sla->labelsFor(self::T, 'tomorrow');
    }

    public function test_the_answer_is_worked_out_once_per_organisation_and_a_forget_or_a_day_asks_the_policy_again(): void
    {
        $this->saveWords(['urgent' => 'P1']);
        Carbon::setTestNow('2027-01-04 10:30:00');
        $this->assertSame('P1', $this->sla->labelsFor(self::T)['Urgent']);

        DB::table(PolicyStore::TABLE)->delete();   // the test's own reset; the application never deletes a version
        $this->assertSame('P1', $this->sla->labelsFor(self::T)['Urgent'], 'remembered: one lookup per organisation for the life of the object');
        $this->assertSame($this->standard(), $this->sla->labelsFor(self::T, '2027-01-04'), 'a call with a day is never remembered, and never remembers');
        $this->assertSame('P1', $this->sla->labelsFor(self::T)['Urgent']);

        $this->sla->forget();
        $this->assertSame($this->standard(), $this->sla->labelsFor(self::T), 'forgotten: the policy is asked again');
    }

    public function test_a_host_without_the_policy_table_has_the_standard_words_and_never_fails(): void
    {
        Schema::drop(PolicyStore::TABLE);

        $this->assertSame($this->standard(), $this->sla->labelsFor(self::T));
        $this->assertSame('Urgent', $this->sla->labelFor(self::T, 'urgent'));
        $this->assertSame('Urgent', $this->sla->keyForWord(self::T, 'URGENT'));
        $this->assertNull($this->sla->keyForWord(self::T, 'P1'));
    }

    public function test_a_stored_version_edited_by_hand_into_nonsense_gives_the_standard_words_for_every_level(): void
    {
        foreach ([
            'too long' => ['urgent' => str_repeat('x', 31), 'low' => 'P4'],
            'a less-than sign' => ['urgent' => 'P<1', 'low' => 'P4'],
            'the standard word of another level' => ['urgent' => 'High', 'low' => 'P4'],
            'one word twice' => ['urgent' => 'P1', 'low' => 'p1'],
        ] as $why => $words) {
            DB::table(PolicyStore::TABLE)->delete();
            $levels = [];
            foreach ($words as $level => $word) {
                $levels[$level] = ['sla_hours' => null, 'label' => $word];
            }
            DB::table(PolicyStore::TABLE)->insert([
                'sub_institute_id' => self::T, 'area_key' => TaskSla::AREA, 'scope_type' => 'organisation', 'scope_id' => '', 'version_no' => 1, 'effective_from' => '2027-01-01', 'state' => 'set',
                'payload' => json_encode(['work_start' => '09:00', 'work_end' => '18:00', 'levels' => $levels]), 'schema_version' => 1, 'created_by' => 1, 'created_at' => '2027-01-01 00:00:00',
            ]);
            $this->sla->forget();

            $this->assertSame($this->standard(), $this->sla->labelsFor(self::T), $why . ': not a naming anybody chose, so none of it is used (not even the good word)');
        }
    }

    public function test_a_typed_key_or_word_is_read_back_as_the_stored_key_in_any_capitals_and_a_word_that_means_nothing_is_null(): void
    {
        $this->app->instance(TaskSla::class, $this->sla);   // the vocabulary asks the container's reader, which here is this one
        DB::table('task_management_priorities')->insert([
            ['sub_institute_id' => self::T, 'name' => 'Critical', 'sla_hours' => 12, 'active' => 1], ['sub_institute_id' => self::T, 'name' => 'Retired', 'sla_hours' => 12, 'active' => 0],
            ['sub_institute_id' => self::OTHER, 'name' => 'Theirs', 'sla_hours' => 5, 'active' => 1],
        ]);
        $this->saveWords(['urgent' => 'P1', 'low' => 'Whenever']);
        $this->saveWords(['urgent' => 'Z9'], self::TODAY, self::OTHER);

        foreach (['Urgent' => ['Urgent', 'urgent', 'URGENT', ' Urgent ', 'P1', 'p1', ' P1 '], 'High' => ['High', 'high'], 'Medium' => ['medium'], 'Low' => ['Low', 'whenever', 'WHENEVER'], 'Critical' => ['Critical', 'critical']] as $key => $typed) {
            foreach ($typed as $word) {
                $this->assertSame($key, $this->sla->keyForWord(self::T, $word), '"' . $word . '" is ' . $key);
            }
        }
        foreach (['Retired', 'Theirs', 'Z9', 'Made up', '', '   ', null] as $word) {
            $this->assertNull($this->sla->keyForWord(self::T, $word), var_export($word, true) . ' means nothing here');
        }
        $this->assertSame('Urgent', $this->sla->keyForWord(self::OTHER, 'z9'), 'each organisation reads its own words');
        $this->assertNull($this->sla->keyForWord(self::OTHER, 'P1'));
    }

    public function test_the_word_of_a_level_as_sql_changes_only_the_levels_that_were_renamed_and_is_the_column_itself_when_nothing_was(): void
    {
        $this->assertSame('t.task_type', $this->sla->labelSql(self::T, 't.task_type'), 'nothing renamed: the very expression it was');
        $this->assertSame("COALESCE(t.task_type, 'Not set')", $this->sla->labelSql(self::T, 't.task_type', "COALESCE(t.task_type, 'Not set')"));

        $this->saveWords(['urgent' => 'P1', 'high' => "Can't wait"]);
        $this->sla->forget();
        Schema::create('words', function (Blueprint $t) {
            $t->id();
            $t->string('task_type')->nullable();
        });
        foreach (['Urgent', 'URGENT', ' high ', 'Medium', 'Critical', null] as $stored) {
            DB::table('words')->insert(['task_type' => $stored]);
        }

        $sql = $this->sla->labelSql(self::T, 'task_type', "COALESCE(task_type, 'Not set')");
        $this->assertSame(['P1', 'P1', "Can't wait", 'Medium', 'Critical', 'Not set'], DB::table('words')->orderBy('id')->selectRaw($sql . ' as w')->pluck('w')->all(), 'a renamed level reads as its word whatever its capitals, every other word as it is');
        $this->assertStringContainsString("'Can''t wait'", $sql, 'a word with a quote in it is quoted by the driver');
    }

    public function test_the_area_the_reader_serves_is_the_one_the_area_class_names(): void
    {
        $this->assertSame('task.priority_sla', TaskSla::AREA);
        $this->assertSame(TaskSla::AREA, $this->area->key());
    }
}
