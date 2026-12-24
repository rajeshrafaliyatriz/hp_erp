<?php

namespace Tests\Feature\ShiftSchedule;

use App\Services\Attendance\RosterWriter;
use App\Services\HRMS\EmployeeFactory;
use App\Services\Talent\OfferAcceptanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Hire integration (contract section 3.7): when a candidate accepts an offer, the new employee's first working week comes from the offer hours, else the department's default
 * shift, else nothing (the person stays "Schedule not set" and no hours are invented); and whatever the writer does, THE HIRE IS NEVER BLOCKED.
 *
 * Runs the real OfferAcceptanceService and the real RosterWriter on in-memory sqlite; only the employee creator is replaced (by one that writes a bare tbluser row, so the
 * writer has a real person to give a week to).
 */
final class HireIntegrationTest extends TestCase
{
    use BuildsShiftWorld;

    private object $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildShiftWorld();

        Schema::create('talent_offer_acceptances', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear')->nullable();
            $t->unsignedBigInteger('offer_id');
            $t->unsignedBigInteger('application_id')->nullable();
            $t->string('decision')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decided_via')->nullable();
            $t->unsignedBigInteger('accepted_employee_id')->nullable();
            $t->string('candidate_email')->nullable();
            $t->text('note')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('talent_job_applications', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('talent_job_postings', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('title')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('hiring_manager_id')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole')->nullable();
            $t->softDeletes();
        });
        $this->person('employee', [], self::A);   // the organisation's "employee" profile, which the hire is given
        DB::table('talent_job_postings')->insert(['id' => 1, 'sub_institute_id' => self::A, 'department_id' => 5, 'title' => 'Sales Executive']);
        DB::table('talent_job_applications')->insert(['id' => 1, 'sub_institute_id' => self::A, 'first_name' => 'Asha', 'last_name' => 'Patel', 'email' => 'asha@example.test', 'mobile' => '9999999999', 'status' => 'Offer']);

        $this->factory = new class extends EmployeeFactory {
            public bool $created = false;

            public function __construct() {}

            public function findByEmail(int $tenantId, ?string $email): ?int
            {
                return null;
            }

            public function create(int $tenantId, int $actorId, array $attributes, array $options = []): int
            {
                $this->created = true;

                return (int) DB::table('tbluser')->insertGetId([
                    'user_name' => 'hire'.uniqid(), 'first_name' => $attributes['first_name'] ?? 'Asha', 'sub_institute_id' => $tenantId, 'status' => 1,
                    'department_id' => $attributes['department_id'] ?? null, 'joined_date' => $attributes['joined_date'] ?? null,
                ]);
            }

            public function issueInvite(?string $email, ?int $tenantId = null, string $purpose = 'invite'): array
            {
                return ['delivered' => 'none', 'link' => null, 'error' => null, 'expires_hours' => 0, 'sent' => false];
            }
        };
    }

    protected function tearDown(): void
    {
        $this->tearDownShiftWorld();
        parent::tearDown();
    }

    /** @return array{ok:bool,status:int,message:string,employee_id:?int,created:bool,invite:array} */
    private function accept(?string $in, ?string $out, string $start = '2026-12-28'): array
    {
        $offer = (object) ['id' => 1, 'application_id' => 1, 'job_id' => 1, 'status' => 'sent', 'start_date' => $start, 'reportmanager' => null, 'punchintime' => $in, 'punchouttime' => $out];

        return (new OfferAcceptanceService($this->factory))->accept($offer, self::A, '2026', 28, 'hr');
    }

    /** A usual week (Monday to Friday) so "the organisation's usual working days" is unambiguous. */
    private function usualWeek(): void
    {
        foreach (range(1, 3) as $i) $this->staff(self::A, $this->monToFri());
    }

    public function test_offer_hours_that_match_a_shift_put_the_new_hire_on_that_shift(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $this->shift(self::A, 'Early', $this->monToFri('07:00', '15:00'));

        $result = $this->accept('09:00', '18:00');

        $this->assertTrue($result['ok'], json_encode($result));
        $id = (int) $result['employee_id'];
        $this->assertSame($general, (int) DB::table('tbluser')->where('id', $id)->value('shift_id'));
        $this->assertSame($this->monToFri(), $this->planOf($id));
        $this->assertSame('shift', app(RosterWriter::class)->current(self::A, $id)['kind']);
    }

    public function test_a_back_dated_hire_has_a_schedule_from_the_day_they_joined_and_no_all_off_baseline(): void
    {
        // Found by the T2 probe: accepting an offer AFTER its start date opened the history with an all-off "baseline" from the joining date to yesterday, so a person who punched
        // in on their real first days read "present, never late" on every screen. A hire has no schedule before this one, so the first row begins on the joining date.
        $this->shift(self::A, 'General', $this->monToFri());
        $this->usualWeek();
        $start = \Carbon\CarbonImmutable::today()->subDays(10);

        $result = $this->accept('08:30', '17:30', $start->format('Y-m-d'));

        $this->assertTrue($result['ok']);
        $id   = (int) $result['employee_id'];
        $rows = DB::table('hrms_shift_assignments')->where('sub_institute_id', self::A)->where('user_id', $id)->orderBy('id')->get();
        $this->assertCount(1, $rows, 'one row, no baseline: ' . json_encode($rows));
        $this->assertSame($start->format('Y-m-d'), substr((string) $rows[0]->valid_from, 0, 10));
        $this->assertNull($rows[0]->valid_to);
        $this->assertSame('hire', $rows[0]->source);

        // and the effective-dated reader agrees for a day inside the back-dated stretch
        $week = app(RosterWriter::class)->weekFor(self::A, $id, $start->addDay());
        $this->assertTrue(\App\Services\Attendance\ShiftWeek::hasWorkingDay($week));
    }

    public function test_a_hire_that_starts_in_the_future_is_scheduled_from_today_with_no_baseline(): void
    {
        $this->shift(self::A, 'General', $this->monToFri());
        $this->usualWeek();

        $result = $this->accept('08:30', '17:30', \Carbon\CarbonImmutable::today()->addDays(5)->format('Y-m-d'));

        $rows = DB::table('hrms_shift_assignments')->where('sub_institute_id', self::A)->where('user_id', $result['employee_id'])->get();
        $this->assertCount(1, $rows);
        $this->assertSame(\Carbon\CarbonImmutable::today()->format('Y-m-d'), substr((string) $rows[0]->valid_from, 0, 10));
    }

    public function test_offer_hours_as_stored_with_seconds_match_the_same_shift(): void
    {
        // A `time` column reads back as HH:MM:SS; the offer form posts HH:MM. Both must mean the same hours.
        $general = $this->shift(self::A, 'General', $this->monToFri());

        $result = $this->accept('09:00:00', '18:00:00');

        $this->assertTrue($result['ok']);
        $this->assertSame($general, (int) DB::table('tbluser')->where('id', $result['employee_id'])->value('shift_id'));
    }

    public function test_offer_hours_that_match_no_shift_become_a_custom_week_on_the_usual_days(): void
    {
        $this->shift(self::A, 'General', $this->monToFri());
        $this->usualWeek();

        $result = $this->accept('08:30', '17:30');

        $this->assertTrue($result['ok']);
        $id = (int) $result['employee_id'];
        $this->assertNull(DB::table('tbluser')->where('id', $id)->value('shift_id'));
        $this->assertSame($this->monToFri('08:30', '17:30'), $this->planOf($id));
        $this->assertSame('custom', app(RosterWriter::class)->current(self::A, $id)['kind']);
    }

    public function test_without_offer_hours_the_department_default_shift_is_used(): void
    {
        $this->shift(self::A, 'General', $this->monToFri());
        $early = $this->shift(self::A, 'Early', $this->monToFri('07:00', '15:00'));
        DB::table('hrms_department_shift_defaults')->insert(['sub_institute_id' => self::A, 'department_id' => 5, 'shift_id' => $early, 'created_at' => now(), 'updated_at' => now()]);

        $result = $this->accept(null, null);

        $this->assertTrue($result['ok']);
        $this->assertSame($early, (int) DB::table('tbluser')->where('id', $result['employee_id'])->value('shift_id'));
        $this->assertSame($this->monToFri('07:00', '15:00'), $this->planOf((int) $result['employee_id']));
    }

    public function test_with_nothing_to_go_on_the_new_hire_stays_unset_and_is_still_hired(): void
    {
        $this->shift(self::A, 'General', $this->monToFri());
        $this->usualWeek();

        $result = $this->accept(null, null);

        $this->assertTrue($result['ok']);
        $this->assertNotNull($result['employee_id'], 'the person exists');
        $id = (int) $result['employee_id'];
        $this->assertSame([], $this->planOf($id), 'no hours were invented');
        $this->assertNull(DB::table('tbluser')->where('id', $id)->value('shift_id'));
        $this->assertSame([], $this->assignmentsOf($id));
        $this->assertSame('unset', app(RosterWriter::class)->current(self::A, $id)['kind']);
    }

    public function test_another_organisations_department_default_is_not_used(): void
    {
        $theirs = $this->shift(self::B, 'Theirs', $this->monToFri('06:00', '14:00'));
        DB::table('hrms_department_shift_defaults')->insert(['sub_institute_id' => self::B, 'department_id' => 5, 'shift_id' => $theirs, 'created_at' => now(), 'updated_at' => now()]);

        $result = $this->accept(null, null);

        $this->assertTrue($result['ok']);
        $this->assertNull(DB::table('tbluser')->where('id', $result['employee_id'])->value('shift_id'));
        $this->assertSame([], $this->planOf((int) $result['employee_id']));
    }

    public function test_hiring_changes_nobody_elses_roster(): void
    {
        $general = $this->shift(self::A, 'General', $this->monToFri());
        $colleague = $this->staff(self::A, $this->monToFri('10:00', '19:00'), 5, ['shift_id' => $general]);
        $outsider = $this->staff(self::B, $this->monToFri('11:00', '20:00'));
        $before = $this->snapshotUsers([$colleague, $outsider]);

        $this->accept('09:00', '18:00');

        $this->assertSame($before, $this->snapshotUsers([$colleague, $outsider]));
    }

    public function test_a_failure_in_the_writer_never_blocks_the_hire(): void
    {
        Log::spy();
        $this->app->bind(RosterWriter::class, fn () => new class extends RosterWriter {
            public function forHire(int $tenantId, int $userId, ?string $offerIn, ?string $offerOut, ?int $departmentId, ?int $actorId): ?array
            {
                throw new \RuntimeException('the writer exploded');
            }
        });
        $this->shift(self::A, 'General', $this->monToFri());

        $result = $this->accept('09:00', '18:00');

        $this->assertTrue($result['ok'], 'the offer is accepted whatever the writer does');
        $this->assertTrue($this->factory->created, 'and the person was created');
        $id = (int) $result['employee_id'];
        $this->assertSame(1, DB::table('tbluser')->where('id', $id)->count());
        $this->assertSame('accepted', DB::table('talent_offer_acceptances')->where('offer_id', 1)->value('decision'));
        $this->assertSame([], $this->planOf($id), 'no half-written week');
        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_a_database_error_inside_the_writer_never_blocks_the_hire_either(): void
    {
        $this->shift(self::A, 'General', $this->monToFri());
        // The history table is gone (as on a host that has not run the migrations): the hire must still complete.
        Schema::drop('hrms_shift_assignments');
        Schema::drop('hrms_shift_days');
        \App\Services\Attendance\ShiftSchema::flush();

        $result = $this->accept('09:00', '18:00');

        $this->assertTrue($result['ok']);
        $this->assertNotNull($result['employee_id']);
        $this->assertTrue($this->factory->created);
    }
}
