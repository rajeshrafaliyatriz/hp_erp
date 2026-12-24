<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Crm\Support\TicketSlaCalculator;
use App\Domain\Crm\Support\TicketSlaClock;
use App\Domain\Crm\Support\TicketSlaEscalator;
use App\Domain\MasterSetup\Areas\TaskPrioritySlaArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\TaskManagement\TaskSla;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * THE RESPONSE TIME OF A SUPPORT TICKET COUNTED IN WORKING HOURS (owner's answer D17, 22 Dec 2026; Master Setup > Task priorities and deadlines > `tickets_working_hours`), on a database
 * (in-memory sqlite) with the real tables the clock reads: the Master Setup versions, `hrms_weekdays`, `hrms_holidays`, `tenant_setting` (the organisation's timezone), `crm_sla_policies`
 * and `crm_tickets`. Everything is asked the way the Tickets screens and the escalation sweep ask it: `TicketSlaCalculator::policiesFor`, then `forTicket`.
 *
 * THE WORLD. Organisation 10 (Kolkata, UTC+5:30, the default) works Monday to Friday, Saturday and Sunday are off, working hours 09:00 to 18:00 unless a case says otherwise. Tue 5 Jan 2027 is a
 * holiday written for department 5 ONLY. Its ticket response times: Urgent 4 hours, High 0.5 hours, Normal 2.5 hours, Slow 8 hours. Organisation 11 is in New York (UTC-5 in January) with the
 * same week. Weekdays checked with a calendar function: Fri 1 Jan 2027, Mon 4, Tue 5, Wed 6, Thu 7, Fri 8, Sat 9, Sun 10, Mon 11, Tue 12 January 2027.
 *
 * Every case below is written in Kolkata's clock (that is what the organisation reads) and checked against the UTC the database holds (Kolkata minus 5:30). "Made" is `created_at`.
 */
class TicketSlaWorkingHoursTest extends TestCase
{
    private const T = 10;

    private const NEW_YORK = 11;

    private PolicyStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-04 10:00:00');   // Mon 4 Jan 2027, UTC: any version saved "from 1 Jan" is in force

        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        $this->store = new PolicyStore();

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
        Schema::create('tenant_setting', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key', 191);
            $t->text('setting_value')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('crm_sla_policies', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('priority', 50);
            $t->decimal('response_hours', 8, 2);
            $t->unsignedBigInteger('escalate_to_user_id')->nullable();
            $t->boolean('auto_reassign_on_breach')->default(false);
            $t->unsignedBigInteger('sub_institute_id');
        });
        Schema::create('crm_tickets', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('ticket_no', 50)->nullable();
            $t->string('title', 255)->nullable();
            $t->string('priority', 50)->nullable();
            $t->string('status', 50)->default('Open');
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->timestamp('first_response_at')->nullable();
            $t->timestamp('sla_escalated_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        foreach ([self::T, self::NEW_YORK] as $tenant) {
            foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] as $day) {
                DB::table('hrms_weekdays')->insert(['sub_institute_id' => $tenant, 'day' => $day, 'day_type' => 'full']);
            }
            DB::table('hrms_weekdays')->insert([['sub_institute_id' => $tenant, 'day' => 'Saturday', 'day_type' => 'weekend'], ['sub_institute_id' => $tenant, 'day' => 'Sunday', 'day_type' => 'weekend']]);
            foreach (['Urgent' => 4, 'High' => 0.5, 'Normal' => 2.5, 'Slow' => 8] as $priority => $hours) {
                DB::table('crm_sla_policies')->insert(['sub_institute_id' => $tenant, 'priority' => $priority, 'response_hours' => $hours]);
            }
        }
        DB::table('hrms_holidays')->insert(['sub_institute_id' => self::T, 'holiday_name' => 'Sales day', 'department' => '5', 'from_date' => '2027-01-05', 'to_date' => '2027-01-05']);
        DB::table('tenant_setting')->insert(['sub_institute_id' => self::NEW_YORK, 'setting_key' => 'org.timezone', 'setting_value' => 'America/New_York']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Save the organisation's own rule for everyone with the switch at `$on` (and the working day), as a person saves it on the screen: through the area's own cleaning. */
    private function rule(bool $on, string $start = '09:00', string $end = '18:00', int $tenant = self::T): void
    {
        $clean = (new TaskPrioritySlaArea())->normalise($tenant, ['work_start' => $start, 'work_end' => $end, 'tickets_working_hours' => $on]);
        $this->store->append($tenant, TaskSla::AREA, Scope::ORGANISATION, '', Version::SET, $clean, '2027-01-01', '2027-01-01', null, 1);
    }

    /** Kolkata's clock (`Y-m-d H:i`) as the database holds it: UTC. */
    private static function utc(string $kolkata): string
    {
        return CarbonImmutable::parse($kolkata, 'Asia/Kolkata')->utc()->format('Y-m-d H:i:s');
    }

    /** What the database holds (UTC), as Kolkata reads it. */
    private static function kolkata(string $utc): string
    {
        return CarbonImmutable::parse($utc, 'UTC')->setTimezone('Asia/Kolkata')->format('Y-m-d H:i');
    }

    private function ticket(string $madeKolkata, string $priority = 'Urgent', ?string $firstResponseKolkata = null): object
    {
        return (object) ['priority' => $priority, 'created_at' => self::utc($madeKolkata), 'first_response_at' => $firstResponseKolkata === null ? null : self::utc($firstResponseKolkata)];
    }

    /** @return array{dueAt: ?string, status: string, responseHours: ?float} */
    private function sla(object $ticket, int $tenant = self::T): array
    {
        return TicketSlaCalculator::forTicket($ticket, TicketSlaCalculator::policiesFor($tenant));
    }

    /** When a ticket made at `$madeKolkata` is due, as Kolkata reads it. */
    private function dueKolkata(string $madeKolkata, string $priority = 'Urgent'): string
    {
        return self::kolkata((string) $this->sla($this->ticket($madeKolkata, $priority))['dueAt']);
    }

    // ── the hand-worked cases ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_example_of_the_brief_a_friday_half_past_five_ticket_with_4_hours_is_due_monday_12_30(): void
    {
        $this->rule(true);
        $ticket = $this->ticket('2027-01-08 17:30');   // Fri 8 Jan 17:30 in Kolkata, 12:00 UTC

        // 30 minutes of Friday are left, the other 3 hours 30 minutes are Monday's from 09:00
        $this->assertSame('2027-01-11 07:00:00', $this->sla($ticket)['dueAt'], 'Mon 11 Jan 12:30 in Kolkata is 07:00 UTC');
        $this->assertSame('2027-01-11 12:30', $this->dueKolkata('2027-01-08 17:30'));
        $this->assertSame(4.0, $this->sla($ticket)['responseHours']);
    }

    public function test_the_same_ticket_with_the_switch_at_no_is_due_that_friday_evening_on_the_plain_clock(): void
    {
        $this->rule(false);

        $this->assertSame('2027-01-08 16:00:00', $this->sla($this->ticket('2027-01-08 17:30'))['dueAt'], '12:00 UTC + 4 hours: Fri 21:30 in Kolkata');
    }

    public function test_the_example_of_the_owner_a_friday_5_pm_ticket_with_4_hours_is_due_monday_1_pm(): void
    {
        // D17: "Friday 5 PM, SLA 4 hours, Sat-Sun off: the clock starts Monday at 9 and the SLA ends Monday at 1 PM (24x7 it would be Friday 9 PM)." The day is 09:00 to 17:00.
        $this->rule(true, '09:00', '17:00');

        $this->assertSame('2027-01-11 13:00', $this->dueKolkata('2027-01-08 17:00'));
    }

    public function test_a_ticket_made_on_a_weekly_off_counts_from_the_next_opening(): void
    {
        $this->rule(true);

        $this->assertSame('2027-01-11 13:00', $this->dueKolkata('2027-01-09 11:00'), 'Sat 9 Jan 11:00: Mon 09:00 + 4 hours');
        $this->assertSame('2027-01-11 13:00', $this->dueKolkata('2027-01-10 23:30'), 'Sun 10 Jan 23:30: the same');
    }

    public function test_a_holiday_is_skipped_even_when_it_is_written_for_one_department_because_a_ticket_has_none(): void
    {
        $this->rule(true);

        // Tue 5 Jan is the holiday of department 5 only. Mon 4 Jan 16:00 + 4 hours: 2 hours of Monday, Tuesday is skipped, Wed 6 Jan 09:00 + 2 hours
        $this->assertSame('2027-01-06 11:00', $this->dueKolkata('2027-01-04 16:00'));
    }

    public function test_a_ticket_made_before_opening_counts_from_opening_and_one_made_after_closing_from_the_next_working_morning(): void
    {
        $this->rule(true);

        $this->assertSame('2027-01-06 13:00', $this->dueKolkata('2027-01-06 07:00'), 'Wed 07:00: the clock starts at 09:00');
        $this->assertSame('2027-01-07 13:00', $this->dueKolkata('2027-01-06 19:30'), 'Wed 19:30: the clock starts Thu 09:00');
        $this->assertSame('2027-01-06 18:00', $this->dueKolkata('2027-01-06 14:00'), 'a response that is used up exactly at closing is due AT closing');
    }

    public function test_a_half_day_works_its_first_half_and_the_rest_goes_on_the_next_working_day(): void
    {
        DB::table('hrms_weekdays')->where('sub_institute_id', self::T)->where('day', 'Saturday')->update(['day_type' => 'half']);
        $this->rule(true);

        // Fri 8 Jan 17:30 + 4 hours: 30 minutes of Friday, Sat 9 Jan 09:00 + 3 hours 30 minutes (the half day is 09:00 to 13:30)
        $this->assertSame('2027-01-09 12:30', $this->dueKolkata('2027-01-08 17:30'));
        // 8 hours: 30 minutes of Friday, the 4 hours 30 minutes of the half Saturday, Sunday is off, the 3 hours left are Mon 11 Jan 09:00 to 12:00
        $this->assertSame('2027-01-11 12:00', $this->dueKolkata('2027-01-08 17:30', 'Slow'));
    }

    public function test_half_an_hour_and_two_and_a_half_hours_are_counted_as_30_and_150_working_minutes(): void
    {
        $this->rule(true);

        // 0.5 hours: Wed 6 Jan 17:45 has 15 minutes of Wednesday left, the other 15 are Thu 7 Jan 09:15; inside the day Wed 10:00 + 30 minutes is 10:30
        $this->assertSame('2027-01-07 09:15', $this->dueKolkata('2027-01-06 17:45', 'High'));
        $this->assertSame('2027-01-06 10:30', $this->dueKolkata('2027-01-06 10:00', 'High'));
        // 2.5 hours: Wed 16:00 has 2 hours, the other 30 minutes are Thu 09:30; inside the day Wed 10:00 + 2.5 hours is 12:30
        $this->assertSame('2027-01-07 09:30', $this->dueKolkata('2027-01-06 16:00', 'Normal'));
        $this->assertSame('2027-01-06 12:30', $this->dueKolkata('2027-01-06 10:00', 'Normal'));
    }

    public function test_a_response_that_fits_inside_the_day_is_exactly_what_the_plain_clock_says_to_the_second(): void
    {
        $made = (object) ['priority' => 'Urgent', 'created_at' => '2027-01-06 04:30:45', 'first_response_at' => null];   // Wed 6 Jan 10:00:45 in Kolkata

        $this->rule(true);
        $on = $this->sla($made)['dueAt'];
        $this->rule(false);   // a later rule, a no
        $off = $this->sla($made)['dueAt'];

        $this->assertSame('2027-01-06 08:30:45', $off);
        $this->assertSame($off, $on, 'inside working hours the two clocks agree to the second: 10:00:45 + 4 hours is 14:00:45');
    }

    // ── what the status says ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_met_and_breached_are_decided_against_the_working_hours_due_moment(): void
    {
        $this->rule(true);
        // made Fri 8 Jan 17:30, Urgent 4 hours: due Mon 11 Jan 12:30 (07:00 UTC) in working hours; on the plain clock it was due Fri 21:30
        $metAtNoon = $this->sla($this->ticket('2027-01-08 17:30', 'Urgent', '2027-01-11 12:00'));
        $this->assertSame(['2027-01-11 07:00:00', 'met'], [$metAtNoon['dueAt'], $metAtNoon['status']], 'answered Mon 12:00, before the due moment');

        $exactly = $this->sla($this->ticket('2027-01-08 17:30', 'Urgent', '2027-01-11 12:30'));
        $this->assertSame('met', $exactly['status'], 'answered exactly at the due moment is met');

        $late = $this->sla($this->ticket('2027-01-08 17:30', 'Urgent', '2027-01-11 13:00'));
        $this->assertSame('breached', $late['status'], 'answered Mon 13:00, after the due moment');

        $this->rule(false);
        $plain = $this->sla($this->ticket('2027-01-08 17:30', 'Urgent', '2027-01-11 12:00'));
        $this->assertSame(['2027-01-08 16:00:00', 'breached'], [$plain['dueAt'], $plain['status']], 'the same answer on the plain clock was late: that is what the switch changes');
    }

    public function test_a_ticket_nobody_has_answered_is_within_its_time_until_the_working_hours_due_moment_has_passed(): void
    {
        $this->rule(true);
        $ticket = $this->ticket('2027-01-08 17:30');

        Carbon::setTestNow(self::utc('2027-01-11 12:00'));
        $this->assertSame('within_sla', $this->sla($ticket)['status'], 'Mon 12:00: half an hour left');
        Carbon::setTestNow(self::utc('2027-01-11 13:00'));
        $this->assertSame('breached', $this->sla($ticket)['status'], 'Mon 13:00: past it');
        Carbon::setTestNow(self::utc('2027-01-08 22:00'));
        $this->assertSame('within_sla', $this->sla($ticket)['status'], 'Fri 22:00 is past the plain clock\'s due moment but the clock has not run since Friday 18:00');
    }

    // ── the escalation sweep ───────────────────────────────────────────────────────────────────────────────────────────────────

    private function sweepWorld(): void
    {
        DB::table('crm_sla_policies')->where('sub_institute_id', self::T)->update(['escalate_to_user_id' => 99]);
        DB::table('crm_tickets')->insert([
            ['id' => 1, 'sub_institute_id' => self::T, 'ticket_no' => 'T-1', 'title' => 'Friday evening', 'priority' => 'Urgent', 'created_at' => self::utc('2027-01-08 17:30')],
            ['id' => 2, 'sub_institute_id' => self::T, 'ticket_no' => 'T-2', 'title' => 'Monday before opening', 'priority' => 'Normal', 'created_at' => self::utc('2027-01-11 07:30')],
        ]);
    }

    public function test_the_sweep_counts_the_same_due_moment_as_the_tickets_screens_so_it_waits_for_working_time(): void
    {
        $this->sweepWorld();
        $this->rule(true);

        // Mon 11 Jan 10:15: T-1 (due 12:30) and T-2 (made 07:30, counted from 09:00, 2.5 hours, due 11:30) are both still inside their time
        Carbon::setTestNow(self::utc('2027-01-11 10:15'));
        $this->assertSame([], TicketSlaEscalator::escalateOverdue(self::T, true), 'working hours: nothing has run out');

        // Mon 11 Jan 12:45: both have run out
        Carbon::setTestNow(self::utc('2027-01-11 12:45'));
        $rows = TicketSlaEscalator::escalateOverdue(self::T, true);
        $this->assertSame([1, 2], array_column($rows, 'ticket_id'));
        $this->assertSame([self::utc('2027-01-11 12:30'), self::utc('2027-01-11 11:30')], array_column($rows, 'due_at'), 'the moments the Tickets list shows: Mon 12:30 and Mon 11:30');
        foreach ([1, 2] as $id) {
            $ticket = DB::table('crm_tickets')->where('id', $id)->first();
            $this->assertSame($this->sla($ticket)['dueAt'], array_column($rows, 'due_at', 'ticket_id')[$id], "ticket {$id}: the sweep reads the due moment the calculator gives the screens");
        }
        $this->assertSame(0, DB::table('crm_tickets')->whereNotNull('sla_escalated_at')->count(), 'a dry run claims nothing');
    }

    public function test_the_same_sweep_with_the_switch_at_no_finds_them_breached_on_the_plain_clock(): void
    {
        $this->sweepWorld();
        $this->rule(false);

        // Mon 11 Jan 10:15: T-1 ran out Friday 21:30, T-2 (made 07:30 + 2.5 hours) ran out at 10:00
        Carbon::setTestNow(self::utc('2027-01-11 10:15'));
        $rows = TicketSlaEscalator::escalateOverdue(self::T, true);

        $this->assertSame([1, 2], array_column($rows, 'ticket_id'));
        $this->assertSame([self::utc('2027-01-08 21:30'), self::utc('2027-01-11 10:00')], array_column($rows, 'due_at'));
    }

    // ── with the switch off nothing is different ──────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: string}> */
    public static function tickets(): array
    {
        return [
            'Urgent made on a Friday evening' => ['Urgent', '2027-01-08 12:00:00'],
            'High (half an hour) made at night' => ['High', '2027-01-09 03:15:45'],
            'Normal (two and a half hours) on a Sunday' => ['Normal', '2027-01-10 22:00:00'],
            'Slow (eight hours) in the morning' => ['Slow', '2027-01-06 03:00:01'],
        ];
    }

    /**
     * THE ANSWER AS IT WAS. The expected values are the formula of the calculator before this change (`created_at` plus the response hours on the plain clock), written out here, and
     * four ways of not having the switch on all give them: no rule at all, a rule saved before the switch existed, a rule with the switch at no, and policies handed in by a caller that never
     * used `policiesFor` (so carry no clock).
     */
    #[DataProvider('tickets')]
    public function test_with_the_switch_off_the_answer_is_byte_for_byte_the_plain_clocks(string $priority, string $created): void
    {
        Carbon::setTestNow('2027-03-01 00:00:00');   // after every ticket of the provider has run out of time on any clock
        $hours = (float) DB::table('crm_sla_policies')->where('sub_institute_id', self::T)->where('priority', $priority)->value('response_hours');
        $expected = Carbon::parse($created)->addHours($hours)->toDateTimeString();
        $ticket = (object) ['priority' => $priority, 'created_at' => $created, 'first_response_at' => null];
        $handBuilt = [$priority => (object) ['response_hours' => (string) $hours]];

        $this->assertSame($expected, $this->sla($ticket)['dueAt'], 'no rule at all');
        $this->assertSame($expected, TicketSlaCalculator::forTicket($ticket, $handBuilt)['dueAt'], 'policies with no clock');

        $this->store->append(self::T, TaskSla::AREA, Scope::ORGANISATION, '', Version::SET, (new TaskPrioritySlaArea())->normalise(self::T, ['work_start' => '09:00', 'work_end' => '18:00']), '2027-01-01', '2027-01-01', null, 1);
        $this->assertSame($expected, $this->sla($ticket)['dueAt'], 'a rule saved before the switch existed');

        $this->rule(false);
        $this->assertSame($expected, $this->sla($ticket)['dueAt'], 'a rule with the switch at no');
        // B9 (24 Dec 2026): the answer carries three more keys, and for a priority with no finish hours they say so and nothing else: the three keys it always had are the plain clock's, to the second
        $this->assertSame(['dueAt' => $expected, 'status' => 'breached', 'responseHours' => $hours, 'resolutionDueAt' => null, 'resolutionStatus' => 'no_target', 'resolutionHours' => null], $this->sla($ticket), 'the whole answer: now is after it on any clock');
    }

    public function test_a_ticket_with_no_policy_for_its_priority_is_answered_as_it_always_was_whatever_the_rule_says(): void
    {
        $this->rule(true);

        // B9 (24 Dec 2026): the three keys it always had, plus the three of the finish time, which for a ticket with no policy say there is no target
        $noPolicy = ['dueAt' => null, 'status' => 'no_policy', 'responseHours' => null, 'resolutionDueAt' => null, 'resolutionStatus' => 'no_target', 'resolutionHours' => null];
        $this->assertSame($noPolicy, $this->sla((object) ['priority' => 'Whenever', 'created_at' => '2027-01-08 12:00:00', 'first_response_at' => null]));
        $this->assertSame($noPolicy, $this->sla((object) ['priority' => null, 'created_at' => '2027-01-08 12:00:00', 'first_response_at' => null]));
    }

    // ── read once per request ─────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<int, string> the SQL of every query made while `$work` runs */
    private function queriesOf(callable $work): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    }

    private static function touching(array $queries, string $table): int
    {
        return count(array_filter($queries, static fn (string $sql): bool => str_contains($sql, '"' . $table . '"') || str_contains($sql, '`' . $table . '`')));
    }

    public function test_a_page_of_tickets_reads_the_rule_and_the_calendar_once_not_once_per_ticket(): void
    {
        $this->rule(true);
        $tickets = [];
        for ($i = 0; $i < 40; $i++) {
            $tickets[] = $this->ticket(CarbonImmutable::parse('2027-01-04 08:00', 'Asia/Kolkata')->addHours($i * 7)->format('Y-m-d H:i'), ['Urgent', 'High', 'Normal', 'Slow'][$i % 4]);
        }

        $queries = $this->queriesOf(function () use ($tickets): void {
            $policies = TicketSlaCalculator::policiesFor(self::T);
            foreach ($tickets as $ticket) {
                TicketSlaCalculator::forTicket($ticket, $policies);
            }
        });

        $this->assertSame(1, self::touching($queries, 'crm_sla_policies'));
        $this->assertSame(1, self::touching($queries, PolicyStore::TABLE), 'the rule is read once for 40 tickets');
        $this->assertSame(1, self::touching($queries, 'hrms_weekdays'), 'the weekly offs are read once');
        $this->assertLessThanOrEqual(2, self::touching($queries, 'hrms_holidays'), 'the holidays are read in stretches of 90 days, and these tickets span ten days');
        $this->assertLessThanOrEqual(2, self::touching($queries, 'tenant_setting'), 'the organisation\'s day and zone are read once each');
    }

    public function test_a_page_read_newest_first_reads_the_weekly_offs_once_and_a_stretch_of_holidays_for_each_older_day_not_each_ticket(): void
    {
        $this->rule(true);
        $tickets = [];
        for ($i = 0; $i < 40; $i++) {   // 40 tickets over 10 days, three or four a day, newest first (the Tickets list's own order)
            $tickets[] = $this->ticket(CarbonImmutable::parse('2027-01-14 08:00', 'Asia/Kolkata')->subHours($i * 6)->format('Y-m-d H:i'), ['Urgent', 'High', 'Normal', 'Slow'][$i % 4]);
        }
        $days = count(array_unique(array_map(static fn (object $ticket): string => substr($ticket->created_at, 0, 10), $tickets)));

        $queries = $this->queriesOf(function () use ($tickets): void {
            $policies = TicketSlaCalculator::policiesFor(self::T);
            foreach ($tickets as $ticket) {
                TicketSlaCalculator::forTicket($ticket, $policies);
            }
        });

        $this->assertSame(1, self::touching($queries, PolicyStore::TABLE));
        $this->assertSame(1, self::touching($queries, 'hrms_weekdays'), 'the weekly offs are read once');
        $this->assertLessThanOrEqual($days, self::touching($queries, 'hrms_holidays'), 'at most one stretch of holidays for each day tickets were made on (' . $days . '), and far fewer than the 40 tickets');
        $this->assertGreaterThanOrEqual(1, self::touching($queries, 'hrms_holidays'));
    }

    public function test_with_the_switch_off_the_calendar_is_never_read_and_a_tenant_with_no_policies_reads_nothing(): void
    {
        $this->rule(false);

        $queries = $this->queriesOf(function (): void {
            $policies = TicketSlaCalculator::policiesFor(self::T);
            foreach (['Urgent', 'High', 'Normal'] as $priority) {
                TicketSlaCalculator::forTicket($this->ticket('2027-01-08 17:30', $priority), $policies);
            }
        });
        $this->assertSame(1, self::touching($queries, PolicyStore::TABLE), 'the switch is read once');
        $this->assertSame(0, self::touching($queries, 'hrms_weekdays') + self::touching($queries, 'hrms_holidays'), 'no calendar is read for a plain clock');

        $none = $this->queriesOf(function (): void {
            $policies = TicketSlaCalculator::policiesFor(404);
            TicketSlaCalculator::forTicket($this->ticket('2027-01-08 17:30'), $policies);
        });
        $this->assertSame(0, self::touching($none, PolicyStore::TABLE), 'a ticket with no policy asks nothing of Master Setup');
    }

    public function test_every_policy_row_carries_the_one_clock_of_the_organisation(): void
    {
        $policies = TicketSlaCalculator::policiesFor(self::T);

        $this->assertSame(['Urgent', 'High', 'Normal', 'Slow'], array_keys($policies));
        $clocks = array_unique(array_map('spl_object_id', array_map(static fn (object $policy): object => $policy->ticket_clock, $policies)));
        $this->assertCount(1, $clocks, 'one clock for the organisation, shared by its policies');
        $this->assertInstanceOf(TicketSlaClock::class, reset($policies)->ticket_clock);
    }

    // ── another organisation's clock ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_working_hours_are_counted_in_the_organisations_own_timezone_not_utc_and_not_kolkata(): void
    {
        $this->rule(true, '09:00', '18:00', self::NEW_YORK);
        $this->rule(true, '09:00', '18:00', self::T);
        $made = '2027-01-07 22:30:00';   // UTC: Thu 5:30 PM in New York (UTC-5), Fri 4:00 AM in Kolkata
        $ticket = (object) ['priority' => 'Urgent', 'created_at' => $made, 'first_response_at' => null];

        // New York: 30 minutes of Thursday are left, the other 3 hours 30 minutes are Fri 8 Jan 09:00 to 12:30 New York = 17:30 UTC
        $this->assertSame('2027-01-08 17:30:00', $this->sla($ticket, self::NEW_YORK)['dueAt']);
        // Kolkata: Fri 04:00 is before opening, so the clock starts at 09:00 and 4 hours end at 13:00 Kolkata = 07:30 UTC
        $this->assertSame('2027-01-08 07:30:00', $this->sla($ticket, self::T)['dueAt']);
    }

    public function test_one_organisations_switch_never_turns_on_anothers(): void
    {
        $this->rule(true, '09:00', '18:00', self::NEW_YORK);   // only New York has said yes

        $ticket = $this->ticket('2027-01-08 17:30');
        $this->assertSame('2027-01-08 16:00:00', $this->sla($ticket, self::T)['dueAt'], 'organisation 10 said nothing: the plain clock');
    }

    // ── a calendar or a host that cannot be counted ──────────────────────────────────────────────────────────────────────────────

    public function test_an_organisation_with_no_working_day_at_all_is_timed_round_the_clock_instead_of_failing(): void
    {
        $this->rule(true);
        DB::table('hrms_weekdays')->where('sub_institute_id', self::T)->update(['day_type' => 'weekend']);

        $this->assertSame('2027-01-08 16:00:00', $this->sla($this->ticket('2027-01-08 17:30'))['dueAt'], 'there is no working time to count: the plain clock, as before');
    }

    public function test_a_host_that_has_not_made_the_master_setup_table_yet_times_tickets_round_the_clock(): void
    {
        Schema::drop(PolicyStore::TABLE);

        $this->assertSame('2027-01-08 16:00:00', $this->sla($this->ticket('2027-01-08 17:30'))['dueAt']);
    }

    public function test_a_stored_switch_that_is_not_a_real_yes_is_a_no(): void
    {
        DB::table(PolicyStore::TABLE)->insert([
            'sub_institute_id' => self::T, 'area_key' => TaskSla::AREA, 'scope_type' => 'organisation', 'scope_id' => '', 'version_no' => 1, 'effective_from' => '2027-01-01', 'state' => 'set',
            'payload' => json_encode(['work_start' => '09:00', 'work_end' => '18:00', 'levels' => [], 'tickets_working_hours' => 'yes']), 'schema_version' => 1, 'created_by' => 1, 'created_at' => '2027-01-01 00:00:00',
        ]);

        $this->assertSame('2027-01-08 16:00:00', $this->sla($this->ticket('2027-01-08 17:30'))['dueAt']);
    }

    public function test_a_rule_that_starts_in_the_future_changes_nothing_until_its_day(): void
    {
        $this->store->append(self::T, TaskSla::AREA, Scope::ORGANISATION, '', Version::SET, (new TaskPrioritySlaArea())->normalise(self::T, ['work_start' => '09:00', 'work_end' => '18:00', 'tickets_working_hours' => true]), '2027-02-01', '2027-01-04', null, 1);
        $ticket = $this->ticket('2027-01-08 17:30');

        $this->assertSame('2027-01-08 16:00:00', $this->sla($ticket)['dueAt'], 'Mon 4 Jan: it starts on 1 Feb');
        Carbon::setTestNow('2027-02-01 05:00:00');
        $this->assertSame('2027-01-11 07:00:00', $this->sla($ticket)['dueAt'], 'from 1 Feb the same ticket is counted in working hours, as every ticket is on every read');
    }

    // ── the invariants ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_calculator_does_not_change_the_moment_it_is_given(): void
    {
        $clock = TicketSlaClock::given(self::T, true, '09:00', '18:00', app(TaskSla::class)->calendar(self::T, null));
        $created = \Illuminate\Support\Carbon::parse('2027-01-08 12:00:00');

        $due = TicketSlaCalculator::dueAtFor($created, 4.0, $clock);
        $plain = TicketSlaCalculator::dueAtFor($created, 4.0, null);

        $this->assertSame('2027-01-08 12:00:00', $created->toDateTimeString());
        $this->assertSame('2027-01-11 07:00:00', $due->toDateTimeString());
        $this->assertSame('2027-01-08 16:00:00', $plain->toDateTimeString());
        $this->assertSame('UTC', $due->getTimezone()->getName(), 'the answer is in the clock the ticket was read in');
        $this->assertNull($clock->dueAt($created, 0.0), 'no time to count: the caller adds nothing on the plain clock');
    }

    /**
     * For many tickets made at any moment of 90 days and every response time there is, the working-hours answer is never earlier than the plain clock's and is always a working moment of
     * the organisation (a weekday, between opening and closing, closing included, and not the holiday).
     */
    public function test_a_working_hours_due_moment_is_never_earlier_than_the_plain_clock_and_is_always_a_working_moment(): void
    {
        $this->rule(true);
        $policies = TicketSlaCalculator::policiesFor(self::T);   // one page of tickets: one memo for all of them
        mt_srand(20270104);
        $base = strtotime('2027-01-01 00:00:00 UTC');

        for ($case = 0; $case < 200; $case++) {
            $created = gmdate('Y-m-d H:i:s', $base + mt_rand(0, 90 * 86400));
            $priority = ['Urgent', 'High', 'Normal', 'Slow'][mt_rand(0, 3)];
            $ticket = (object) ['priority' => $priority, 'created_at' => $created, 'first_response_at' => null];
            $answer = TicketSlaCalculator::forTicket($ticket, $policies)['dueAt'];
            $plain = Carbon::parse($created)->addHours((float) $policies[$priority]->response_hours)->toDateTimeString();
            $local = CarbonImmutable::parse($answer, 'UTC')->setTimezone('Asia/Kolkata');
            $label = "{$priority} made {$created} UTC, due {$answer} UTC";

            $this->assertGreaterThanOrEqual($plain, $answer, $label . ': never earlier than the plain clock');
            $this->assertNotContains($local->dayOfWeek, [0, 6], $label . ': never on a weekly off');
            $this->assertNotSame('2027-01-05', $local->format('Y-m-d'), $label . ': never on the holiday');
            $second = $local->hour * 3600 + $local->minute * 60 + $local->second;
            $this->assertTrue($second > 9 * 3600 && $second <= 18 * 3600, $label . ': after opening and no later than closing (' . $local->format('H:i:s') . ')');
        }
    }
}
