<?php

namespace Tests\Feature\MasterSetup;

use App\Http\Controllers\Api\Crm\CrmTicketController;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsTicketFinishWorld;
use Tests\TestCase;

/**
 * THE ANSWER OF THE TICKETS SCREENS carries the finish time of a ticket (Master Setup B9, owner's answer of 24 Dec 2026): `slaResolutionDueAt` (the "Finish by" line), `slaResolutionStatus`
 * (`no_target`, `within`, `met` or `breached`: the "Late to finish" badge) and `slaResolutionHours`. Nobody is told; this is only a badge and a line.
 *
 * The REAL `CrmTicketController` answers (`index` for the list; `show`, `store`, `update` and `changeStatus` for one ticket), against the in-memory database with the real tables the clock reads
 * (`BuildsTicketFinishWorld`, which holds the story and the hand-worked moments). Only the token step is replaced: the identity is organisation 10's (or 11's where a test says so).
 *
 * WHAT NEVER MOVES: the answer before this change was recorded from the UNCHANGED back end into tests/Fixtures/crm_support/before_finish_time/*.json (the list and tickets 1, 2 and 7, under the plain
 * and the working-hours clock). Taking the three new keys out of today's answer must give exactly those bytes back, and putting them into the old bytes must give today's answer.
 */
class TicketFinishTimeAnswerTest extends TestCase
{
    use BuildsTicketFinishWorld;

    /** Every new key of one ticket, as the JSON prints them: the three are always together and always right after `slaEscalatedAt`. */
    private const NEW_KEYS = '/"slaResolutionDueAt":(?:null|"[^"]*"),"slaResolutionStatus":"[a-z_]+","slaResolutionHours":(?:null|[0-9.]+),/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTicketFinishWorld();
        $this->seedFinishStory();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function tickets(int $tenant = self::FW_T): CrmTicketController
    {
        $controller = new class extends CrmTicketController {
            public int $tenant = 10;

            protected function resolveApiIdentity(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => 1, 'user' => null];
            }
        };
        $controller->tenant = $tenant;

        return $controller;
    }

    private function listRaw(int $tenant = self::FW_T, array $query = ['per_page' => 50]): string
    {
        return $this->tickets($tenant)->index(Request::create('/api/crm/tickets', 'GET', $query))->getContent();
    }

    private function showRaw(int $id, int $tenant = self::FW_T): string
    {
        return $this->tickets($tenant)->show(Request::create('/api/crm/tickets/' . $id, 'GET'), $id)->getContent();
    }

    /** @return array<int, array<string, mixed>> the list, by ticket id */
    private function listById(int $tenant = self::FW_T): array
    {
        $items = json_decode($this->listRaw($tenant), true)['data']['items'];

        return array_combine(array_map('intval', array_column($items, 'id')), $items);
    }

    /** @return array{0: ?string, 1: string, 2: ?float} the three new keys of a decoded ticket */
    private function finish(array $ticket): array
    {
        return [$ticket['slaResolutionDueAt'], $ticket['slaResolutionStatus'], $ticket['slaResolutionHours'] === null ? null : (float) $ticket['slaResolutionHours']];
    }

    private function golden(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/crm_support/before_finish_time/' . $name . '.json'));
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

    /**
     * What each ticket of the story answers under the plain clock. [due, status, hours].
     *
     * @return array<int, array{0: ?string, 1: string, 2: ?float}>
     */
    private static function plainAnswers(): array
    {
        return [
            1 => ['2027-01-08 20:00:00', 'breached', 8.0],
            2 => ['2027-01-08 20:30:00', 'met', 8.0],
            3 => ['2027-01-08 21:00:00', 'breached', 8.0],
            4 => ['2027-01-12 04:00:00', 'within', 24.0],
            5 => [null, 'no_target', null],
            6 => [null, 'no_target', null],
            7 => ['2027-01-05 05:00:00', 'breached', 24.0],
            8 => ['2027-01-04 12:00:00', 'met', 8.0],
            9 => ['2027-01-11 11:00:00', 'within', 8.0],
            10 => ['2027-01-11 09:00:00', 'within', 8.0],
        ];
    }

    /**
     * What each ticket of the story answers when the organisation counts in working hours (09:00 to 18:00 in Kolkata, Monday to Friday), worked by hand from the story table of the trait.
     *
     * @return array<int, array{0: ?string, 1: string, 2: ?float}>
     */
    private static function workingAnswers(): array
    {
        return [
            1 => ['2027-01-11 11:00:00', 'within', 8.0],
            2 => ['2027-01-11 11:30:00', 'met', 8.0],
            3 => ['2027-01-11 11:30:00', 'met', 8.0],
            4 => ['2027-01-13 10:00:00', 'within', 24.0],
            5 => [null, 'no_target', null],
            6 => [null, 'no_target', null],
            7 => ['2027-01-06 11:00:00', 'breached', 24.0],
            8 => ['2027-01-04 12:00:00', 'met', 8.0],
            9 => ['2027-01-11 11:30:00', 'within', 8.0],
            10 => ['2027-01-11 11:30:00', 'within', 8.0],
        ];
    }

    // ── what never moves ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_list_keeps_every_old_key_byte_for_byte_under_both_clocks(): void
    {
        foreach (['plain' => false, 'working' => true] as $name => $working) {
            $this->fwClock($working);

            $raw = $this->listRaw();
            $withoutNew = preg_replace(self::NEW_KEYS, '', $raw, -1, $removed);

            $this->assertSame(10, $removed, "{$name}: the three new keys are on each of the ten tickets, once");
            $this->assertSame($this->golden("tickets-index-{$name}"), $withoutNew, "{$name}: take the new keys out and the old answer is back, byte for byte");
        }
    }

    public function test_one_ticket_keeps_every_old_key_byte_for_byte_and_the_new_keys_sit_right_after_the_escalation_key(): void
    {
        $expected = [
            'plain' => [1 => '"slaResolutionDueAt":"2027-01-08 20:00:00","slaResolutionStatus":"breached","slaResolutionHours":8,',
                2 => '"slaResolutionDueAt":"2027-01-08 20:30:00","slaResolutionStatus":"met","slaResolutionHours":8,',
                7 => '"slaResolutionDueAt":"2027-01-05 05:00:00","slaResolutionStatus":"breached","slaResolutionHours":24,'],
            'working' => [1 => '"slaResolutionDueAt":"2027-01-11 11:00:00","slaResolutionStatus":"within","slaResolutionHours":8,',
                2 => '"slaResolutionDueAt":"2027-01-11 11:30:00","slaResolutionStatus":"met","slaResolutionHours":8,',
                7 => '"slaResolutionDueAt":"2027-01-06 11:00:00","slaResolutionStatus":"breached","slaResolutionHours":24,'],
        ];

        foreach (['plain' => false, 'working' => true] as $name => $working) {
            $this->fwClock($working);

            foreach ([1, 2, 7] as $id) {
                $old = $this->golden("tickets-show-{$id}-{$name}");
                $this->assertSame(1, substr_count($old, '"slaEscalatedAt":null,'), 'the place the new keys go');
                $newAnswer = str_replace('"slaEscalatedAt":null,', '"slaEscalatedAt":null,' . $expected[$name][$id], $old);

                $this->assertSame($newAnswer, $this->showRaw($id), "{$name}, ticket {$id}: the old bytes plus the three new keys, nothing else");
            }
        }
    }

    public function test_an_organisation_that_saves_no_finish_hours_gets_the_old_answer_and_three_neutral_keys(): void
    {
        DB::table('crm_sla_policies')->update(['resolution_hours' => null]);

        foreach (['plain' => false, 'working' => true] as $name => $working) {
            $this->fwClock($working);

            $raw = $this->listRaw();
            $this->assertSame($this->golden("tickets-index-{$name}"), preg_replace(self::NEW_KEYS, '', $raw), "{$name}: the old answer");
            $this->assertSame(10, substr_count($raw, '"slaResolutionDueAt":null,"slaResolutionStatus":"no_target","slaResolutionHours":null,'), "{$name}: and every ticket says there is no target");

            $this->assertSame(
                str_replace('"slaEscalatedAt":null,', '"slaEscalatedAt":null,"slaResolutionDueAt":null,"slaResolutionStatus":"no_target","slaResolutionHours":null,', $this->golden("tickets-show-2-{$name}")),
                $this->showRaw(2),
                "{$name}: one ticket"
            );
        }
    }

    public function test_a_host_the_migration_has_not_reached_answers_the_old_answer_and_three_neutral_keys(): void
    {
        Schema::table('crm_sla_policies', fn ($t) => $t->dropColumn('resolution_hours'));

        foreach (['plain' => false, 'working' => true] as $name => $working) {
            $this->fwClock($working);

            $raw = $this->listRaw();
            $this->assertSame($this->golden("tickets-index-{$name}"), preg_replace(self::NEW_KEYS, '', $raw), "{$name}: the old answer");
            $this->assertSame(10, substr_count($raw, '"slaResolutionDueAt":null,"slaResolutionStatus":"no_target","slaResolutionHours":null,'), "{$name}: every ticket says there is no target");
        }
    }

    // ── what the new keys say ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_ticket_of_the_story_answers_its_finish_time_on_the_plain_clock(): void
    {
        $this->fwClock(false);
        $list = $this->listById();

        $ids = array_keys($list);
        sort($ids);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], $ids);
        foreach (self::plainAnswers() as $id => $expected) {
            $this->assertSame($expected, $this->finish($list[$id]), "ticket {$id}");
        }
    }

    public function test_every_ticket_of_the_story_answers_its_finish_time_in_working_hours_when_the_organisation_counts_them(): void
    {
        $this->fwClock(true);
        $list = $this->listById();

        foreach (self::workingAnswers() as $id => $expected) {
            $this->assertSame($expected, $this->finish($list[$id]), "ticket {$id}");
        }
    }

    public function test_the_list_and_the_detail_of_one_ticket_say_the_same_thing(): void
    {
        foreach ([false, true] as $working) {
            $this->fwClock($working);
            $list = $this->listById();

            foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9, 10] as $id) {
                $one = json_decode($this->showRaw($id), true)['data'];
                $this->assertSame($this->finish($list[$id]), $this->finish($one), "ticket {$id}, working hours " . ($working ? 'on' : 'off'));
            }
        }
    }

    public function test_the_finish_time_follows_the_policy_at_once_with_nothing_remembered(): void
    {
        $this->fwClock(false);
        $this->assertSame(['2027-01-08 20:00:00', 'breached', 8.0], $this->finish($this->listById()[1]));

        DB::table('crm_sla_policies')->where('sub_institute_id', self::FW_T)->where('priority', 'Urgent')->update(['resolution_hours' => 100]);
        $this->assertSame(['2027-01-12 16:00:00', 'within', 100.0], $this->finish($this->listById()[1]), 'Fri 8 Jan 12:00 plus 100 hours');

        DB::table('crm_sla_policies')->where('sub_institute_id', self::FW_T)->where('priority', 'Urgent')->update(['resolution_hours' => 0.5]);
        $this->assertSame(['2027-01-08 12:30:00', 'breached', 0.5], $this->finish($this->listById()[1]), 'half an hour keeps its fraction');

        DB::table('crm_sla_policies')->where('sub_institute_id', self::FW_T)->where('priority', 'Urgent')->update(['resolution_hours' => null]);
        $this->assertSame([null, 'no_target', null], $this->finish($this->listById()[1]));
    }

    // ── another organisation ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_organisations_ticket_and_tighter_finish_time_never_cross_into_this_one(): void
    {
        $this->fwClock(false);
        $mine = $this->listById(self::FW_T);

        $this->assertArrayNotHasKey(11, $mine, "organisation 11's ticket is not in organisation 10's list");
        $this->assertSame(['2027-01-08 20:30:00', 'met', 8.0], $this->finish($mine[2]), "ticket 2 uses organisation 10's own 8 hours, not organisation 11's 2");

        $notMine = $this->tickets(self::FW_T)->show(Request::create('/api/crm/tickets/11', 'GET'), 11);
        $this->assertSame(404, $notMine->getStatusCode());
        $this->assertSame('{"status":0,"message":"Ticket not found."}', $notMine->getContent());

        // organisation 11 sees only its own: Urgent 2 finish hours, made Fri 8 Jan 12:00, closed Fri 18:00, so due 14:00 and closed late
        $theirs = $this->listById(self::FW_OTHER);
        $this->assertSame([11], array_keys($theirs));
        $this->assertSame(['2027-01-08 14:00:00', 'breached', 2.0], $this->finish($theirs[11]));
    }

    // ── the answer of a status change, a new ticket and an edit ────────────────────────────────────────────────────────────────

    public function test_closing_a_ticket_answers_met_or_breached_at_once_and_reopening_takes_it_back_to_the_clock(): void
    {
        $this->fwClock(false);

        // ticket 1 (Urgent, finish due Fri 8 Jan 20:00) is closed now, Mon 11 Jan 06:00: closed late
        $closed = $this->tickets()->changeStatus(Request::create('/api/crm/tickets/1/status', 'PUT', ['status' => 'Closed']), 1);
        $this->assertSame(200, $closed->getStatusCode());
        $this->assertSame(['2027-01-08 20:00:00', 'breached', 8.0], $this->finish(json_decode($closed->getContent(), true)['data']));
        $this->assertSame(['2027-01-11 06:00:00'], DB::table('crm_ticket_status_history')->where('ticket_id', 1)->where('to_status', 'Closed')->pluck('created_at')->all(), 'the close is the history row the status change wrote');

        // ticket 4 (High, finish due Tue 12 Jan 04:00) is closed now: in time
        $inTime = $this->tickets()->changeStatus(Request::create('/api/crm/tickets/4/status', 'PUT', ['status' => 'Closed']), 4);
        $this->assertSame(['2027-01-12 04:00:00', 'met', 24.0], $this->finish(json_decode($inTime->getContent(), true)['data']));

        // ticket 4 is reopened and closed again AFTER its due moment: the latest close is what counts
        $reopened = $this->tickets()->changeStatus(Request::create('/api/crm/tickets/4/status', 'PUT', ['status' => 'Open']), 4);
        $this->assertSame(['2027-01-12 04:00:00', 'within', 24.0], $this->finish(json_decode($reopened->getContent(), true)['data']), 'open again: judged by the clock, not by the close that was undone');

        Carbon::setTestNow('2027-01-13 09:00:00');
        $this->assertSame('breached', $this->finish(json_decode($this->showRaw(4), true)['data'])[1], 'the open ticket ran out');
        $again = $this->tickets()->changeStatus(Request::create('/api/crm/tickets/4/status', 'PUT', ['status' => 'Closed']), 4);
        $this->assertSame(['2027-01-12 04:00:00', 'breached', 24.0], $this->finish(json_decode($again->getContent(), true)['data']), 'closed again too late');

        // and ticket 1 reopened is an open ticket past its time
        $back = $this->tickets()->changeStatus(Request::create('/api/crm/tickets/1/status', 'PUT', ['status' => 'Open']), 1);
        $this->assertSame(['2027-01-08 20:00:00', 'breached', 8.0], $this->finish(json_decode($back->getContent(), true)['data']));
    }

    public function test_a_ticket_made_already_closed_has_no_history_and_is_counted_as_finished_when_it_was_made(): void
    {
        $this->fwClock(false);

        $made = $this->tickets()->store(Request::create('/api/crm/tickets', 'POST', ['title' => 'Phone call', 'priority' => 'Urgent', 'status' => 'Closed']));

        $this->assertSame(201, $made->getStatusCode());
        $data = json_decode($made->getContent(), true)['data'];
        $this->assertSame(['2027-01-11 14:00:00', 'met', 8.0], $this->finish($data), 'made now (06:00) plus 8 hours, and never called late');
        $this->assertSame('Closed', $data['status']);
        $this->assertSame(0, DB::table('crm_ticket_status_history')->where('ticket_id', (int) $data['id'])->count(), 'a ticket entered Closed has no history row and this change adds none');
    }

    public function test_a_new_open_ticket_shows_its_finish_by_line_at_once_and_a_priority_with_no_finish_hours_shows_no_target(): void
    {
        $this->fwClock(false);

        $urgent = json_decode($this->tickets()->store(Request::create('/api/crm/tickets', 'POST', ['title' => 'Server down', 'priority' => 'Urgent']))->getContent(), true)['data'];
        $normal = json_decode($this->tickets()->store(Request::create('/api/crm/tickets', 'POST', ['title' => 'Question', 'priority' => 'Normal']))->getContent(), true)['data'];

        $this->assertSame(['2027-01-11 14:00:00', 'within', 8.0], $this->finish($urgent), 'made now (Mon 11 Jan 06:00) plus 8 hours');
        $this->assertSame([null, 'no_target', null], $this->finish($normal));

        // the reply time next to it is the one it always was
        $this->assertSame(['2027-01-11 10:00:00', 'within_sla', 4.0], [$urgent['slaDueAt'], $urgent['slaStatus'], (float) $urgent['slaResponseHours']]);
        $this->assertSame(['2027-01-12 06:00:00', 'within_sla', 24.0], [$normal['slaDueAt'], $normal['slaStatus'], (float) $normal['slaResponseHours']]);
    }

    public function test_editing_the_priority_of_a_ticket_moves_its_finish_time_with_it(): void
    {
        $this->fwClock(false);
        $this->fwRecorder();   // the edit writes an audit event; nothing is stored or sent

        // ticket 5 is Normal (no finish hours), made Fri 8 Jan 13:00
        $this->assertSame([null, 'no_target', null], $this->finish($this->listById()[5]));

        $updated = $this->tickets()->update(Request::create('/api/crm/tickets/5', 'PUT', ['priority' => 'Urgent']), 5);

        $this->assertSame(200, $updated->getStatusCode());
        $this->assertSame(['2027-01-08 21:00:00', 'breached', 8.0], $this->finish(json_decode($updated->getContent(), true)['data']));
        $this->assertSame(['2027-01-08 21:00:00', 'breached', 8.0], $this->finish($this->listById()[5]));
    }

    // ── the cost of a page ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Fifty Urgent tickets of organisation 10 made a minute apart from Tue 5 Jan 00:00 (ids 201 to 250, oldest first): the odd ones Closed, with their close on record: an hour after being made, except
     * every third one (3, 9, 15 ...) which is closed 9 hours after (late for its 8 hours). The even ones are open and long past their time.
     */
    private function fiftyTickets(): void
    {
        DB::table('crm_ticket_status_history')->delete();
        DB::table('crm_tickets')->delete();

        for ($i = 1; $i <= 50; $i++) {
            $made = Carbon::parse('2027-01-05 00:00:00')->addMinutes($i);
            $closed = $i % 2 === 1;
            $this->fwTicket(200 + $i, 'Urgent', $closed ? 'Closed' : 'Open', $made->toDateTimeString());
            if ($closed) {
                $this->fwHistory(200 + $i, 'Open', 'Closed', $made->copy()->addHours($i % 3 === 0 ? 9 : 1)->toDateTimeString());
            }
        }
    }

    public function test_a_page_of_fifty_tickets_costs_one_extra_read_and_no_more_than_a_page_of_five(): void
    {
        $this->fiftyTickets();
        $this->fwClock(false);

        $big = [];
        $bigQueries = $this->queriesOf(function () use (&$big): void {
            $big = json_decode($this->listRaw(self::FW_T, ['per_page' => 50]), true)['data']['items'];
        });
        $small = [];
        $smallQueries = $this->queriesOf(function () use (&$small): void {
            $small = json_decode($this->listRaw(self::FW_T, ['per_page' => 5]), true)['data']['items'];
        });

        $this->assertCount(50, $big);
        $this->assertCount(5, $small);

        // the answers are right for all fifty
        foreach ($big as $item) {
            $i = (int) $item['id'] - 200;
            $expected = $i % 2 === 1 ? ($i % 3 === 0 ? 'breached' : 'met') : 'breached';
            $this->assertSame($expected, $item['slaResolutionStatus'], "ticket {$item['id']}");
            $this->assertSame(Carbon::parse('2027-01-05 00:00:00')->addMinutes($i)->addHours(8)->toDateTimeString(), $item['slaResolutionDueAt']);
        }

        // ONE read of the status history for the whole page, however many tickets it holds; and the same number of queries in all
        $this->assertSame(1, self::touching($bigQueries, 'crm_ticket_status_history'), 'fifty tickets: one read of the history');
        $this->assertSame(1, self::touching($smallQueries, 'crm_ticket_status_history'), 'five tickets: one read of the history');
        $this->assertSame(count($smallQueries), count($bigQueries), 'the number of queries does not grow with the page');
        $history = array_values(array_filter($bigQueries, static fn (string $sql): bool => str_contains($sql, 'crm_ticket_status_history')));
        $this->assertStringContainsString('"ticket_id" in (', $history[0]);
        $this->assertStringContainsString('"to_status" = ?', $history[0]);

        // an organisation with no finish hours pays nothing for it: the same page, exactly one query fewer
        DB::table('crm_sla_policies')->update(['resolution_hours' => null]);
        $noFinishQueries = $this->queriesOf(fn () => $this->listRaw(self::FW_T, ['per_page' => 50]));
        $this->assertSame(0, self::touching($noFinishQueries, 'crm_ticket_status_history'));
        $this->assertSame(count($bigQueries) - 1, count($noFinishQueries));
    }

    public function test_a_page_of_open_tickets_does_not_read_the_history_at_all(): void
    {
        $this->fwClock(false);
        DB::table('crm_tickets')->where('status', 'Closed')->delete();

        $queries = $this->queriesOf(fn () => $this->listRaw());

        $this->assertSame(0, self::touching($queries, 'crm_ticket_status_history'));
    }

    public function test_one_ticket_costs_one_read_of_the_history_only_when_it_is_closed_and_has_finish_hours(): void
    {
        $this->fwClock(false);

        $closed = $this->queriesOf(fn () => $this->showRaw(2));
        $open = $this->queriesOf(fn () => $this->showRaw(1));
        $noTarget = $this->queriesOf(fn () => $this->showRaw(5));

        $this->assertSame(1, self::touching($closed, 'crm_ticket_status_history'));
        $this->assertSame(0, self::touching($open, 'crm_ticket_status_history'));
        $this->assertSame(0, self::touching($noTarget, 'crm_ticket_status_history'));
    }
}
