<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Crm\Support\TicketSlaCalculator;
use App\Domain\Crm\Support\TicketSlaEscalator;
use App\Domain\Crm\Support\TicketStatusLedger;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsTicketFinishWorld;
use Tests\TestCase;

/**
 * THE FINISH TIME OF A SUPPORT TICKET (Master Setup B9, owner's answer of 24 Dec 2026): "besides the time to give a first reply, a ticket gets a time to be FINISHED, different for each
 * priority, counted in the same working hours as the reply time. A ticket past its time shows 'Late to finish'. Only a badge and a 'Finish by' line: NOBODY is told."
 *
 * The calculator (`TicketSlaCalculator::forTicket`, `finishMomentsFor`), the one batched read of the moment a ticket was closed (`TicketStatusLedger::closedAtFor`) and the escalation sweep,
 * on in-memory sqlite with the real tables (`BuildsTicketFinishWorld`, which holds the story most cases read and the hand-worked moments). The JSON the Tickets screens answer and the
 * policy editor are in tests/Feature/MasterSetup/TicketFinishTimeAnswerTest.php and SlaPolicyFinishHoursApiTest.php.
 *
 * THE RULE: a ticket's finish moment is the LATEST row of its status history whose new status is Closed, and only while the ticket is Closed. Due = made + finish hours on the same clock as the
 * reply time. Closed: `met` when closed at or before the due moment, else `breached`. Not Closed: `breached` once now is past the due moment, else `within`. No finish hours: `no_target`.
 * NOW is Mon 11 Jan 2027 06:00 UTC unless a case moves it.
 */
class TicketFinishTimeTest extends TestCase
{
    use BuildsTicketFinishWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTicketFinishWorld();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A ticket as the calculator reads it, made at `$madeUtc` (what the database holds). */
    private function ticket(string $priority, string $status, string $madeUtc, int $id = 99): object
    {
        return (object) ['id' => $id, 'priority' => $priority, 'status' => $status, 'created_at' => $madeUtc, 'first_response_at' => null];
    }

    /**
     * The answer for one ticket of the database exactly as the Tickets screens ask it: the policies once, then the moments the Closed tickets were closed, then the ticket.
     *
     * @return array<string, mixed>
     */
    private function answer(int $id, int $tenant = self::FW_T): array
    {
        $ticket = DB::table('crm_tickets')->where('id', $id)->first();
        $policies = TicketSlaCalculator::policiesFor($tenant);

        return TicketSlaCalculator::forTicket($ticket, $policies, TicketSlaCalculator::finishMomentsFor([$ticket], $policies));
    }

    /** @return array{0: ?string, 1: string, 2: ?float} the three finish keys */
    private function finish(array $answer): array
    {
        return [$answer['resolutionDueAt'], $answer['resolutionStatus'], $answer['resolutionHours']];
    }

    /** @return list<string> the SQL of every query made while `$work` runs */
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

    // ── no target ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_priority_with_no_finish_hours_answers_no_target_and_the_three_keys_it_always_had_are_the_same(): void
    {
        $this->seedFinishStory();

        // ticket 5 is Normal (reply in 24 hours, no finish hours); ticket 6 has a priority nobody wrote a policy for
        $normal = $this->answer(5);
        $this->assertSame([null, 'no_target', null], $this->finish($normal));
        $this->assertSame(['dueAt' => '2027-01-09 13:00:00', 'status' => 'breached', 'responseHours' => 24.0], array_slice($normal, 0, 3));

        $none = $this->answer(6);
        $this->assertSame(['dueAt' => null, 'status' => 'no_policy', 'responseHours' => null], array_slice($none, 0, 3));
        $this->assertSame([null, 'no_target', null], $this->finish($none));
    }

    public function test_the_three_keys_of_the_reply_time_are_the_same_whatever_the_finish_hours_are(): void
    {
        $this->seedFinishStory();
        $withFinish = [];
        foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9, 10] as $id) {
            $withFinish[$id] = array_slice($this->answer($id), 0, 3);
        }

        DB::table('crm_sla_policies')->update(['resolution_hours' => null]);

        foreach ($withFinish as $id => $reply) {
            $this->assertSame($reply, array_slice($this->answer($id), 0, 3), "ticket {$id}: the reply time answer does not depend on the finish hours");
            $this->assertSame([null, 'no_target', null], $this->finish($this->answer($id)), "ticket {$id}: no finish hours, no target");
        }
    }

    /** @return array<string, array{0: mixed}> */
    public static function emptyFinishHours(): array
    {
        return ['null' => [null], 'zero as the database holds it' => ['0.00'], 'the number zero' => [0], 'a negative number' => ['-3.00']];
    }

    #[DataProvider('emptyFinishHours')]
    public function test_a_policy_row_with_no_usable_finish_hours_is_no_target(mixed $value): void
    {
        $policies = ['Urgent' => (object) ['response_hours' => '4.00', 'resolution_hours' => $value]];
        $ticket = $this->ticket('Urgent', 'Open', '2027-01-04 04:00:00');

        $answer = TicketSlaCalculator::forTicket($ticket, $policies);

        $this->assertSame(['dueAt' => '2027-01-04 08:00:00', 'status' => 'breached', 'responseHours' => 4.0, 'resolutionDueAt' => null, 'resolutionStatus' => 'no_target', 'resolutionHours' => null], $answer);
    }

    public function test_a_policy_row_without_the_property_at_all_is_no_target_a_host_the_migration_has_not_reached(): void
    {
        $policies = ['Urgent' => (object) ['response_hours' => '4.00']];

        $answer = TicketSlaCalculator::forTicket($this->ticket('Urgent', 'Closed', '2027-01-04 04:00:00'), $policies, [99 => '2027-01-09 00:00:00']);

        $this->assertSame(['dueAt' => '2027-01-04 08:00:00', 'status' => 'breached', 'responseHours' => 4.0, 'resolutionDueAt' => null, 'resolutionStatus' => 'no_target', 'resolutionHours' => null], $answer);
    }

    public function test_on_a_host_without_the_column_the_real_policy_rows_have_no_such_property_and_every_ticket_is_no_target(): void
    {
        // the same world but on the shape a host has before the migration
        Schema::table('crm_sla_policies', fn ($t) => $t->dropColumn('resolution_hours'));
        $this->fwPolicy('Urgent', 4, 8);   // (fwPolicy writes the finish hours only when the column is there)
        $this->fwTicket(1, 'Urgent', 'Closed', '2027-01-04 04:00:00');

        $policies = TicketSlaCalculator::policiesFor(self::FW_T);
        $this->assertFalse(property_exists($policies['Urgent'], 'resolution_hours'), 'the row simply has no such property');

        $ticket = DB::table('crm_tickets')->where('id', 1)->first();
        $this->assertSame([], TicketSlaCalculator::finishMomentsFor([$ticket], $policies), 'nothing to look up, so the history is not read');
        $this->assertSame([null, 'no_target', null], $this->finish(TicketSlaCalculator::forTicket($ticket, $policies)));
    }

    // ── an open ticket ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_open_ticket_is_within_its_finish_time_until_the_due_moment_and_breached_after_it(): void
    {
        $this->fwPolicy('Urgent', 4, 8);
        $policies = TicketSlaCalculator::policiesFor(self::FW_T);
        $ticket = $this->ticket('Urgent', 'Open', '2027-01-11 01:00:00');   // made Mon 11 Jan 01:00, 8 hours: due 09:00

        Carbon::setTestNow('2027-01-11 08:59:59');
        $this->assertSame(['2027-01-11 09:00:00', 'within', 8.0], $this->finish(TicketSlaCalculator::forTicket($ticket, $policies)));

        Carbon::setTestNow('2027-01-11 09:00:00');
        $this->assertSame('within', TicketSlaCalculator::forTicket($ticket, $policies)['resolutionStatus'], 'at the due moment itself it is still within its time');

        Carbon::setTestNow('2027-01-11 09:00:01');
        $this->assertSame(['2027-01-11 09:00:00', 'breached', 8.0], $this->finish(TicketSlaCalculator::forTicket($ticket, $policies)));
    }

    public function test_a_ticket_that_is_waiting_or_in_any_status_but_closed_has_no_finish_moment_yet(): void
    {
        $this->fwPolicy('Urgent', 4, 8);
        $policies = TicketSlaCalculator::policiesFor(self::FW_T);

        foreach (['Open', 'Wait For Response', 'In Progress', 'closed', ''] as $status) {
            $ticket = $this->ticket('Urgent', $status, '2027-01-11 01:00:00');
            $this->assertSame('within', TicketSlaCalculator::forTicket($ticket, $policies)['resolutionStatus'], "status '{$status}' is not Closed");
        }
    }

    public function test_an_open_ticket_is_never_given_the_close_moment_of_an_earlier_close_even_if_a_caller_hands_one_in(): void
    {
        $this->fwPolicy('Urgent', 4, 8);
        $policies = TicketSlaCalculator::policiesFor(self::FW_T);
        $ticket = $this->ticket('Urgent', 'Open', '2027-01-08 12:00:00');   // due Fri 20:00, long past

        $answer = TicketSlaCalculator::forTicket($ticket, $policies, [99 => '2027-01-08 13:00:00']);

        $this->assertSame('breached', $answer['resolutionStatus'], 'reopened tickets are judged by now, not by the close that was undone');
    }

    // ── a closed ticket ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_closed_ticket_is_met_when_closed_at_or_before_the_due_moment_and_breached_after_it(): void
    {
        $this->fwPolicy('Urgent', 4, 8);
        $policies = TicketSlaCalculator::policiesFor(self::FW_T);
        $ticket = $this->ticket('Urgent', 'Closed', '2027-01-04 04:00:00');   // made Mon 4 Jan 04:00, due 12:00

        $at = fn (string $closed) => TicketSlaCalculator::forTicket($ticket, $policies, [99 => $closed])['resolutionStatus'];

        $this->assertSame('met', $at('2027-01-04 04:00:00'), 'closed the moment it was made');
        $this->assertSame('met', $at('2027-01-04 11:59:59'), 'a second before');
        $this->assertSame('met', $at('2027-01-04 12:00:00'), 'exactly at the due moment is met, as for the reply time');
        $this->assertSame('breached', $at('2027-01-04 12:00:01'), 'a second after');
        $this->assertSame('breached', $at('2027-01-10 00:00:00'), 'days after');
    }

    public function test_a_ticket_that_is_closed_is_judged_by_its_close_and_not_by_now(): void
    {
        $this->fwPolicy('Urgent', 4, 8);
        $policies = TicketSlaCalculator::policiesFor(self::FW_T);
        $ticket = $this->ticket('Urgent', 'Closed', '2027-01-04 04:00:00');

        Carbon::setTestNow('2027-06-01 00:00:00');   // months later

        $this->assertSame('met', TicketSlaCalculator::forTicket($ticket, $policies, [99 => '2027-01-04 10:00:00'])['resolutionStatus'], 'it was closed in time, and still is, whatever day it is');
    }

    public function test_a_closed_ticket_with_no_close_on_record_counts_as_finished_when_it_was_made_and_is_never_called_late(): void
    {
        $this->seedFinishStory();

        // ticket 8 was entered already Closed (no history row); its updated_at (Sun 10 Jan) is long after the due moment (Mon 4 Jan 12:00) and is never used
        $answer = $this->answer(8);

        $this->assertSame(['2027-01-04 12:00:00', 'met', 8.0], $this->finish($answer));
        $this->assertSame('2027-01-10 09:00:00', DB::table('crm_tickets')->where('id', 8)->value('updated_at'));
    }

    public function test_a_ticket_closed_reopened_and_closed_again_counts_from_its_latest_close(): void
    {
        $this->seedFinishStory();

        // ticket 7 (High, 24 hours, made Mon 4 Jan 05:00, due Tue 5 Jan 05:00): closed Mon 06:00 (in time), reopened Tue 07:00, closed again Wed 6 Jan 12:00 (late)
        $this->assertSame(['2027-01-06 12:00:00'], array_values(TicketStatusLedger::closedAtFor([7])), 'the latest close, not the first');
        $this->assertSame(['2027-01-05 05:00:00', 'breached', 24.0], $this->finish($this->answer(7)));

        // had it been closed again BEFORE the due moment it would be met
        DB::table('crm_ticket_status_history')->where('ticket_id', 7)->where('created_at', '2027-01-06 12:00:00')->update(['created_at' => '2027-01-05 04:00:00']);
        $this->assertSame('met', $this->answer(7)['resolutionStatus']);
    }

    public function test_a_ticket_that_was_closed_and_is_open_again_is_judged_as_an_open_ticket(): void
    {
        $this->seedFinishStory();

        // ticket 10: Urgent made Mon 11 Jan 01:00 (due 09:00), closed 02:00, reopened 03:00; now is 06:00
        $this->assertSame(['2027-01-11 09:00:00', 'within', 8.0], $this->finish($this->answer(10)));
        $this->assertSame([], TicketSlaCalculator::finishMomentsFor([DB::table('crm_tickets')->where('id', 10)->first()], TicketSlaCalculator::policiesFor(self::FW_T)), 'an open ticket is never looked up in the history');

        Carbon::setTestNow('2027-01-11 09:00:01');
        $this->assertSame('breached', $this->answer(10)['resolutionStatus'], 'and it runs out like any open ticket');
    }

    // ── the same clock as the reply time ───────────────────────────────────────────────────────────────────────────────────────

    public function test_the_finish_time_is_counted_in_working_hours_when_the_organisation_counts_its_reply_time_in_them(): void
    {
        $this->fwPolicy('Urgent', 4, 8);
        $ticket = $this->ticket('Urgent', 'Open', '2027-01-08 12:00:00');   // Fri 8 Jan 17:30 in Kolkata

        // the plain clock: 8 hours later is Fri 20:00 UTC (01:30 Saturday in Kolkata)
        $this->fwClock(false);
        $this->assertSame(['2027-01-08 20:00:00', 'breached', 8.0], $this->finish(TicketSlaCalculator::forTicket($ticket, TicketSlaCalculator::policiesFor(self::FW_T))));

        // working hours 09:00 to 18:00, Saturday and Sunday off: 30 minutes of Friday are left, the other 7 hours 30 minutes are Mon 11 Jan 09:00 to 16:30 in Kolkata = 11:00 UTC
        $this->fwClock(true);
        $this->assertSame(['2027-01-11 11:00:00', 'within', 8.0], $this->finish(TicketSlaCalculator::forTicket($ticket, TicketSlaCalculator::policiesFor(self::FW_T))), 'now is Mon 11:30 in Kolkata');

        Carbon::setTestNow('2027-01-11 11:00:01');
        $this->assertSame('breached', TicketSlaCalculator::forTicket($ticket, TicketSlaCalculator::policiesFor(self::FW_T))['resolutionStatus']);
    }

    public function test_a_finish_time_of_several_working_days_skips_the_weekly_offs_and_the_holidays_like_the_reply_time(): void
    {
        $this->fwPolicy('High', 2, 24);
        $this->fwClock(true);
        $ticket = $this->ticket('High', 'Open', '2027-01-04 08:30:00');   // Mon 4 Jan 14:00 in Kolkata

        // 24 working hours: Mon 14:00 to 18:00 is 4, Tue 9 (13), Wed 9 (22), the last 2 are Thu 7 Jan 09:00 to 11:00 in Kolkata = 05:30 UTC
        $this->assertSame('2027-01-07 05:30:00', TicketSlaCalculator::forTicket($ticket, TicketSlaCalculator::policiesFor(self::FW_T))['resolutionDueAt']);

        // Tue 5 Jan is a holiday: Mon 4, Tue skipped, Wed 9 (13), Thu 9 (22), the last 2 are Fri 8 Jan 09:00 to 11:00 in Kolkata = 05:30 UTC
        DB::table('hrms_holidays')->insert(['sub_institute_id' => self::FW_T, 'holiday_name' => 'Sales day', 'department' => '5', 'from_date' => '2027-01-05', 'to_date' => '2027-01-05']);
        $this->assertSame('2027-01-08 05:30:00', TicketSlaCalculator::forTicket($ticket, TicketSlaCalculator::policiesFor(self::FW_T))['resolutionDueAt']);

        // and with the switch off it is the plain clock: Tue 5 Jan 08:30 UTC
        $this->fwClock(false);
        $this->assertSame('2027-01-05 08:30:00', TicketSlaCalculator::forTicket($ticket, TicketSlaCalculator::policiesFor(self::FW_T))['resolutionDueAt']);
    }

    public function test_the_finish_time_never_changes_the_moment_it_is_given_or_the_reply_time(): void
    {
        $this->fwPolicy('Urgent', 4, 8);
        $this->fwClock(true);
        $policies = TicketSlaCalculator::policiesFor(self::FW_T);
        $ticket = $this->ticket('Urgent', 'Open', '2027-01-08 12:00:00');

        $answer = TicketSlaCalculator::forTicket($ticket, $policies);

        $this->assertSame('2027-01-08 12:00:00', $ticket->created_at);
        $this->assertSame('2027-01-11 07:00:00', $answer['dueAt'], 'the reply time: 30 minutes of Friday and Mon 09:00 to 12:30 in Kolkata, as in the working-hours tests');
        $this->assertSame('2027-01-11 11:00:00', $answer['resolutionDueAt']);
    }

    public function test_the_answer_is_always_the_six_keys_in_the_same_order(): void
    {
        $this->seedFinishStory();

        foreach ([1, 4, 5, 6, 7, 8] as $id) {
            $this->assertSame(['dueAt', 'status', 'responseHours', 'resolutionDueAt', 'resolutionStatus', 'resolutionHours'], array_keys($this->answer($id)), "ticket {$id}");
        }
    }

    // ── the one read of the status history ─────────────────────────────────────────────────────────────────────────────────────

    public function test_closed_at_for_answers_the_latest_close_of_every_ticket_in_one_query(): void
    {
        $this->seedFinishStory();
        $answer = [];

        $queries = $this->queriesOf(function () use (&$answer): void {
            $answer = TicketStatusLedger::closedAtFor([1, 2, 3, 4, 5, 7, 8, 9, 10, 2, '7', 0, -4]);
        });

        $this->assertSame(1, self::touching($queries, 'crm_ticket_status_history'), 'one read for the whole page');
        $this->assertSame(1, count($queries));
        $this->assertSame([2 => '2027-01-08 18:00:00', 3 => '2027-01-09 08:00:00', 7 => '2027-01-06 12:00:00', 10 => '2027-01-11 02:00:00'], $answer, 'only tickets with a closing row, each with its LATEST one (ticket 10 is open now: the caller never asks for it)');
        $this->assertSame([], TicketStatusLedger::closedAtFor([]), 'nobody to ask about');
    }

    public function test_closed_at_for_makes_no_query_when_there_is_nobody_to_ask_about(): void
    {
        $queries = $this->queriesOf(function (): void {
            TicketStatusLedger::closedAtFor([]);
            TicketStatusLedger::closedAtFor([0, -1]);
        });

        $this->assertSame([], $queries);
    }

    public function test_closed_at_for_reads_only_the_closed_word_of_the_history(): void
    {
        $this->seedFinishStory();

        $this->assertSame([], TicketStatusLedger::closedAtFor([9]), 'ticket 9 went Open to Wait For Response and nothing else');
        $this->assertSame('Closed', TicketStatusLedger::CLOSED);
    }

    public function test_a_page_asks_the_history_only_about_closed_tickets_whose_priority_has_finish_hours(): void
    {
        $this->seedFinishStory();
        $tickets = DB::table('crm_tickets')->where('sub_institute_id', self::FW_T)->orderBy('id')->get();
        $policies = TicketSlaCalculator::policiesFor(self::FW_T);

        $queries = $this->queriesOf(function () use ($tickets, $policies, &$moments): void {
            $moments = TicketSlaCalculator::finishMomentsFor($tickets, $policies);
        });

        // Closed with finish hours: 2, 3, 7 and 8 (8 has no closing row, so it is simply absent); not asked: 1, 4, 9, 10 (open), 5 (Normal has no finish hours), 6 (no policy)
        $this->assertSame(1, count($queries));
        $this->assertSame([2 => '2027-01-08 18:00:00', 3 => '2027-01-09 08:00:00', 7 => '2027-01-06 12:00:00'], $moments);
        $this->assertStringContainsString('"ticket_id" in (?, ?, ?, ?)', $queries[0], 'exactly the four closed tickets with a finish time');
    }

    public function test_an_organisation_that_saves_no_finish_hours_and_a_page_of_open_tickets_cost_not_one_query(): void
    {
        $this->seedFinishStory();
        $policies = TicketSlaCalculator::policiesFor(self::FW_T);
        $open = DB::table('crm_tickets')->where('sub_institute_id', self::FW_T)->where('status', '!=', 'Closed')->get();
        $all = DB::table('crm_tickets')->where('sub_institute_id', self::FW_T)->get();

        $this->assertSame([], $this->queriesOf(fn () => TicketSlaCalculator::finishMomentsFor($open, $policies)), 'open tickets only');

        DB::table('crm_sla_policies')->update(['resolution_hours' => null]);
        $noFinish = TicketSlaCalculator::policiesFor(self::FW_T);
        $this->assertSame([], $this->queriesOf(fn () => TicketSlaCalculator::finishMomentsFor($all, $noFinish)), 'Closed tickets but no finish hours anywhere');
    }

    // ── the escalation sweep sends nothing about the finish time ────────────────────────────────────────────────────────────────

    /**
     * Organisation 10, now Mon 11 Jan 06:00 UTC. Urgent: reply 4 hours, finish 8, and a late ticket is escalated to person 99. Critical: reply 4 hours, finish ONE hour, escalated to 99 too.
     *   21  Urgent    open      made Fri 8 Jan 12:00   no reply yet: the REPLY ran out Fri 16:00 (and the finish Fri 20:00)         -> the one the sweep escalates
     *   22  Urgent    open      made Fri 8 Jan 12:00   answered Fri 13:00: the finish ran out Fri 20:00, the reply was met           -> not a candidate
     *   23  Critical  open      made Mon 11 Jan 04:00  no reply yet but the reply is due 08:00; the finish ran out at 05:00          -> the finish is late, the reply is not: NOT escalated
     *   24  Urgent    Closed    made Fri 8 Jan 12:00   closed Sat 9 Jan 08:00 (late to finish)                                     -> closed, never a candidate
     */
    private function sweepWorld(): void
    {
        $this->fwPolicy('Urgent', 4, 8);
        $this->fwPolicy('Critical', 4, 1);
        DB::table('crm_sla_policies')->where('sub_institute_id', self::FW_T)->update(['escalate_to_user_id' => 99]);
        $this->fwTicket(21, 'Urgent', 'Open', '2027-01-08 12:00:00', ['title' => 'Printer', 'assigned_to' => null]);
        $this->fwTicket(22, 'Urgent', 'Open', '2027-01-08 12:00:00', ['first_response_at' => '2027-01-08 13:00:00']);
        $this->fwTicket(23, 'Critical', 'Open', '2027-01-11 04:00:00');
        $this->fwTicket(24, 'Urgent', 'Closed', '2027-01-08 12:00:00');
        $this->fwHistory(24, 'Open', 'Closed', '2027-01-09 08:00:00');
    }

    public function test_the_sweep_escalates_on_the_reply_time_alone_whatever_the_finish_time_says(): void
    {
        $this->sweepWorld();

        // the finish time of 22 and 24 is late and so is 23's; none of them is escalated
        $this->assertSame('breached', $this->answer(22)['resolutionStatus']);
        $this->assertSame('breached', $this->answer(23)['resolutionStatus']);
        $this->assertSame('breached', $this->answer(24)['resolutionStatus']);
        $this->assertSame('within_sla', $this->answer(23)['status'], 'the reply of ticket 23 is not late');

        $rows = TicketSlaEscalator::escalateOverdue(self::FW_T, true);

        $this->assertSame([21], array_column($rows, 'ticket_id'));
        $this->assertSame(['ticket_id', 'ticket_no', 'tenant', 'priority', 'due_at', 'assigned_to', 'escalate_to', 'reassigned'], array_keys($rows[0]), 'the row of the sweep is the one it always was');
        $this->assertSame('2027-01-08 16:00:00', $rows[0]['due_at'], 'the REPLY due moment');
    }

    public function test_the_sweep_gives_the_same_answer_with_finish_hours_and_without_them(): void
    {
        $this->sweepWorld();
        $with = TicketSlaEscalator::escalateOverdue(self::FW_T, true);

        DB::table('crm_sla_policies')->update(['resolution_hours' => null]);
        $without = TicketSlaEscalator::escalateOverdue(self::FW_T, true);

        $this->assertSame($without, $with, 'the finish hours change nothing the sweep does');
        $this->assertSame([21], array_column($with, 'ticket_id'));
    }

    public function test_a_real_sweep_writes_one_event_for_the_late_reply_and_none_for_a_late_finish(): void
    {
        $this->sweepWorld();
        $recorder = $this->fwRecorder();

        $rows = TicketSlaEscalator::escalateOverdue(self::FW_T);

        $this->assertSame([21], array_column($rows, 'ticket_id'));
        $this->assertCount(1, $recorder->recorded, 'one event in all: nobody is told about a finish time');
        $this->assertSame('ticket.sla_breached', $recorder->recorded[0]['type']);
        $this->assertSame('crm_tickets:21', $recorder->recorded[0]['entity']);
        $this->assertSame(['ticket_id', 'ticket_no', 'title', 'priority', 'due_at', 'assigned_to', 'escalate_to_user_id', 'reassigned'], array_keys($recorder->recorded[0]['payload']), 'the payload is the one it always was: no finish key');
        $this->assertSame('2027-01-08 16:00:00', $recorder->recorded[0]['payload']['due_at']);
        $this->assertSame([21], DB::table('crm_tickets')->whereNotNull('sla_escalated_at')->pluck('id')->map(fn ($id) => (int) $id)->all(), 'only ticket 21 was claimed');
        $this->assertSame(0, DB::table('crm_tickets')->where('id', 23)->whereNotNull('assigned_to')->count(), 'and nobody was assigned a ticket because of a late finish');

        // a second sweep at the same moment finds nothing new
        $this->assertSame([], TicketSlaEscalator::escalateOverdue(self::FW_T));
        $this->assertCount(1, $recorder->recorded);

        // the next morning the REPLY of ticket 23 has run out too (due Mon 11 Jan 08:00): it is escalated then, for the reply, with the reply's due moment (its finish ran out at 05:00 and never mattered)
        Carbon::setTestNow('2027-01-12 06:00:00');
        $later = TicketSlaEscalator::escalateOverdue(self::FW_T);
        $this->assertSame([23], array_column($later, 'ticket_id'));
        $this->assertSame('2027-01-11 08:00:00', $later[0]['due_at']);
        $this->assertCount(2, $recorder->recorded);
        $this->assertSame('2027-01-11 08:00:00', $recorder->recorded[1]['payload']['due_at']);
    }

    public function test_a_sweep_that_would_reassign_on_a_late_reply_does_not_reassign_on_a_late_finish(): void
    {
        $this->sweepWorld();
        DB::table('crm_sla_policies')->where('sub_institute_id', self::FW_T)->update(['auto_reassign_on_breach' => true]);
        $this->fwRecorder();

        $rows = TicketSlaEscalator::escalateOverdue(self::FW_T);

        $this->assertSame([21], array_column($rows, 'ticket_id'));
        $this->assertTrue($rows[0]['reassigned'], 'the late reply is reassigned, as it always was');
        $this->assertSame([21 => 99], DB::table('crm_tickets')->whereNotNull('assigned_to')->pluck('assigned_to', 'id')->map(fn ($v) => (int) $v)->all(), 'and only that one');
    }
}
