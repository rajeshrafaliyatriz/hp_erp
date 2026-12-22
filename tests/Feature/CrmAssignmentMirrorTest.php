<?php

namespace Tests\Feature;

use App\Services\TaskManagement\CrmMirror\CrmAssignmentMirror;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskStatusWriter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every CRM record given to a person gives that person a task (Docs/task-integration/CONTRACT.md C3), through the REAL mirror, the REAL LinkedTaskService and the REAL
 * TaskStatusWriter against the in-memory database (tables: CrmAssignmentMirrorFixtures).
 *
 * What must hold, one family of record at a time: a record that is assigned and open gets exactly one task, in the organisation's own school year, for the right person; a second run
 * writes nothing; the assignee, the title, the description, the priority and (where the record has a real one) the due date follow the record; a closed record gets no task and a
 * record that closes completes its task; a person who finishes their task is never overruled; another organisation's rows are never touched; a person who is not a user of the
 * organisation is never given work; nothing is written while the switch is off or on a dry run; and the CRM record itself is never written.
 */
class CrmAssignmentMirrorTest extends TestCase
{
    use CrmAssignmentMirrorFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMirrorWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownMirrorWorld();
        parent::tearDown();
    }

    /** A person finishes / parks / reopens a task on their own screen: the real status writer, as My Tasks calls it. */
    private function personMoves(int $taskId, string $status, int $person = 28): void
    {
        $result = app(TaskStatusWriter::class)->moveTo($taskId, $status, $this->T, $person);
        $this->assertTrue($result['ok'], (string) $result['reason']);
    }

    private function lead(array $over = []): int
    {
        return $this->record('crm_leads', $over + [
            'lead_no' => 'LD1', 'first_name' => 'Asha', 'last_name' => 'Rao', 'company' => 'Acme', 'email' => 'asha@acme.test', 'lead_status' => 'Contacted',
            'rating' => 'Hot', 'converted' => 0, 'created_by' => 29,
        ]);
    }

    // ── a lead: the family of "somebody has to contact and manage it" ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_lead_given_to_a_person_becomes_their_task_in_the_organisations_school_year(): void
    {
        $lead = $this->lead(['next_action' => 'Send the brochure']);

        $result = $this->sweep(['lead']);

        $this->assertSame(1, $result['types']['lead']['created']);
        $task = $this->taskFor('lead', $lead);
        $this->assertNotNull($task);
        $this->assertSame('Follow up lead: Asha Rao', $task->task_title);
        $this->assertSame(28, (int) $task->task_allocated_to);
        $this->assertSame(29, (int) $task->task_allocated, 'the lead\'s creator, a user of this organisation, is the giver');
        $this->assertSame('2025', $task->SYEAR, 'the organisation\'s academic year, never the calendar year 2026');
        $this->assertSame('PENDING', $task->status);
        $this->assertSame('High', $task->task_type, 'a Hot lead is a High priority task');
        $this->assertSame('2026-12-11', $task->task_date, 'no real due date on the lead: the assignment day + 3 days of grace (D12, 9 Dec)');
        $this->assertStringContainsString('Company: Acme', $task->task_description);
        $this->assertStringContainsString('Next action: Send the brochure', $task->task_description);
        $this->assertStringNotContainsString('Source:', $task->task_description, 'an empty value leaves no empty line');
        $this->assertSame(1, DB::table('task_links')->where('source_type', 'lead')->where('source_id', $lead)->count());
    }

    public function test_a_second_run_writes_nothing(): void
    {
        $this->lead();
        $this->sweep(['lead']);
        $before = [DB::table('task')->get()->all(), DB::table('task_links')->get()->all()];

        $second = $this->sweep(['lead']);

        $this->assertSame(0, $second['types']['lead']['created']);
        $this->assertSame(0, $second['types']['lead']['updated']);
        $this->assertSame(1, $second['types']['lead']['unchanged']);
        $this->assertEquals($before, [DB::table('task')->get()->all(), DB::table('task_links')->get()->all()], 'not one column of the task or its link changed');
    }

    public function test_the_assignee_title_description_and_priority_follow_the_record(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['assigned_to' => 29, 'first_name' => 'Asha B.', 'rating' => 'Cold', 'company' => 'Acme Ltd', 'updated_at' => now()]);

        $result = $this->sweep(['lead']);

        $this->assertSame(1, $result['types']['lead']['updated']);
        $task = $this->taskFor('lead', $lead);
        $this->assertSame(29, (int) $task->task_allocated_to, 'the task moved to the new owner');
        $this->assertSame('Follow up lead: Asha B. Rao', $task->task_title);
        $this->assertSame('Low', $task->task_type);
        $this->assertStringContainsString('Company: Acme Ltd', $task->task_description);
        $this->assertSame(1, DB::table('task')->count(), 'one task per record, whoever holds it');
    }

    public function test_a_lead_that_is_lost_junk_or_converted_gets_no_task(): void
    {
        $this->lead(['lead_no' => 'L-lost', 'lead_status' => 'Lost Lead']);
        $this->lead(['lead_no' => 'L-junk', 'lead_status' => 'Junk Lead']);
        $this->lead(['lead_no' => 'L-conv', 'converted' => 1]);
        $this->lead(['lead_no' => 'L-deleted', 'deleted_at' => now()]);
        $this->lead(['lead_no' => 'L-nobody', 'assigned_to' => null]);

        $result = $this->sweep(['lead']);

        $this->assertSame(0, $result['types']['lead']['created']);
        $this->assertSame(3, $result['types']['lead']['skipped'][CrmAssignmentMirror::SKIP_CLOSED]);
        $this->assertSame(3, $result['types']['lead']['examined'], 'deleted and unassigned records are not even looked at');
        $this->assertSame(0, DB::table('task')->count());
    }

    public function test_a_record_that_closes_completes_its_task_and_one_that_reopens_reopens_it(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        $taskId = $this->taskFor('lead', $lead)->id;

        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['lead_status' => 'Lost Lead', 'updated_at' => now()]);
        $closed = $this->sweep(['lead']);
        $this->assertSame(1, $closed['types']['lead']['updated']);
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $taskId)->value('status'), 'a record that closes completes its task');

        Carbon::setTestNow('2026-12-08 11:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['lead_status' => 'Qualified', 'updated_at' => now()]);
        $reopened = $this->sweep(['lead']);
        $this->assertSame(1, $reopened['types']['lead']['updated']);
        $this->assertSame('PENDING', DB::table('task')->where('id', $taskId)->value('status'), 'the mirror completed it, so the mirror reopens it');

        $this->assertSame(0, $this->sweep(['lead'])['types']['lead']['updated'], 'and then it settles');
    }

    public function test_a_task_a_person_finished_while_the_record_is_still_open_is_never_reopened(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        $taskId = $this->taskFor('lead', $lead)->id;

        Carbon::setTestNow('2026-12-08 10:00:00');
        $this->personMoves($taskId, 'COMPLETED', 28);
        // The lead is edited afterwards (a note, a phone number): that is not a reason to hand the work back.
        Carbon::setTestNow('2026-12-08 11:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['phone' => '999', 'updated_at' => now()]);

        foreach ([1, 2, 3] as $run) {
            $this->sweep(['lead']);
            $this->assertSame('COMPLETED', DB::table('task')->where('id', $taskId)->value('status'), "run {$run}: the person finished it");
        }
    }

    public function test_a_task_the_person_finished_before_the_record_closed_still_reopens_when_the_record_does(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        $taskId = $this->taskFor('lead', $lead)->id;
        Carbon::setTestNow('2026-12-08 10:00:00');
        $this->personMoves($taskId, 'COMPLETED', 28);

        Carbon::setTestNow('2026-12-08 11:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['lead_status' => 'Lost Lead', 'updated_at' => now()]);
        $this->sweep(['lead']);
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $taskId)->value('status'));

        Carbon::setTestNow('2026-12-08 12:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['lead_status' => 'Contacted', 'updated_at' => now()]);
        $this->sweep(['lead']);
        $this->assertSame('PENDING', DB::table('task')->where('id', $taskId)->value('status'), 'the lead is open again and somebody must manage it');
    }

    public function test_the_mirror_does_not_complete_again_a_task_a_person_reopened_on_a_closed_record(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        $taskId = $this->taskFor('lead', $lead)->id;
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['lead_status' => 'Lost Lead', 'updated_at' => now()]);
        $this->sweep(['lead']);

        Carbon::setTestNow('2026-12-08 11:00:00');
        $this->personMoves($taskId, 'IN-PROGRESS', 28);
        $this->sweep(['lead']);

        $this->assertSame('IN-PROGRESS', DB::table('task')->where('id', $taskId)->value('status'), 'the person changed it after the record did: they win');
    }

    public function test_a_completed_task_is_never_taken_from_the_person_who_finished_it(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        $taskId = $this->taskFor('lead', $lead)->id;
        Carbon::setTestNow('2026-12-08 10:00:00');
        $this->personMoves($taskId, 'COMPLETED', 28);

        Carbon::setTestNow('2026-12-08 11:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['assigned_to' => 29, 'updated_at' => now()]);
        $this->sweep(['lead']);

        $this->assertSame(28, (int) DB::table('task')->where('id', $taskId)->value('task_allocated_to'));
    }

    public function test_a_task_whose_date_the_task_owns_keeps_the_date_the_person_chose(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        $taskId = $this->taskFor('lead', $lead)->id;
        DB::table('task')->where('id', $taskId)->update(['task_date' => '2026-12-20']);

        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['company' => 'Acme 2', 'updated_at' => now()]);
        $this->sweep(['lead']);

        $this->assertSame('2026-12-20', DB::table('task')->where('id', $taskId)->value('task_date'), 'a lead has no due date of its own');
    }

    // ── a record with a real due date: invoice, order, contract, quote, opportunity ───────────────────────────────────────────────────────────────────────────

    public function test_an_invoice_with_a_due_date_gives_its_task_that_date_and_keeps_it_in_step(): void
    {
        $org = $this->record('crm_organizations', ['name' => 'Acme Schools', 'assigned_to' => 29]);
        $invoice = $this->record('crm_invoices', ['invoice_no' => 'INV-7', 'subject' => 'Annual licence', 'invoice_stage' => 'Sent', 'due_date' => '2026-12-31', 'total' => 1200, 'currency' => 'INR', 'organization_id' => $org, 'created_by' => 29]);

        $this->sweep(['invoice']);
        $task = $this->taskFor('invoice', $invoice);
        $this->assertSame('Collect invoice INV-7: Annual licence', $task->task_title);
        $this->assertSame('2026-12-31', $task->task_date, 'the invoice\'s own due date');
        $this->assertStringContainsString('Organization: Acme Schools', $task->task_description);
        $this->assertStringContainsString('Due: 2026-12-31', $task->task_description);
        $this->assertStringNotContainsString('1200', $task->task_description, 'an amount stays on the invoice (CONTRACT C10.5)');
        $this->assertStringNotContainsString('INR', $task->task_description);

        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_invoices')->where('id', $invoice)->update(['due_date' => '2027-01-15', 'updated_at' => now()]);
        $this->sweep(['invoice']);
        $this->assertSame('2027-01-15', $this->taskFor('invoice', $invoice)->task_date, 'the source owns the date: it moved');

        Carbon::setTestNow('2026-12-08 11:00:00');
        DB::table('crm_invoices')->where('id', $invoice)->update(['invoice_stage' => 'Paid', 'updated_at' => now()]);
        $this->sweep(['invoice']);
        $this->assertSame('COMPLETED', $this->taskFor('invoice', $invoice)->status, 'a paid invoice finishes its task');
    }

    public function test_each_due_date_family_reads_its_own_column(): void
    {
        $quote = $this->record('crm_quotes', ['quote_no' => 'Q1', 'subject' => 'Q', 'quote_stage' => 'Sent', 'valid_till' => '2026-12-20']);
        $order = $this->record('crm_sales_orders', ['so_no' => 'SO1', 'subject' => 'S', 'so_stage' => 'Confirmed', 'due_date' => '2026-12-21']);
        $opportunity = $this->record('crm_opportunities', ['name' => 'Big deal', 'sales_stage' => 'Prospecting', 'closing_date' => '2026-12-22']);
        $contract = $this->record('crm_service_contracts', ['contract_no' => 'C1', 'subject' => 'AMC', 'contract_status' => 'In Progress', 'due_date' => null, 'end_date' => '2026-12-23', 'priority' => 'High']);
        $dealStep = $this->record('gtm_deals', ['name' => 'D1', 'stage' => 'proposal', 'next_step_due' => '2026-12-24', 'expected_close_date' => '2027-02-01'], 'sub_institute_id', 'owner_user_id');
        $dealClose = $this->record('gtm_deals', ['name' => 'D2', 'stage' => 'discovery', 'next_step_due' => null, 'expected_close_date' => '2027-02-02'], 'sub_institute_id', 'owner_user_id');
        $renewal = $this->record('gtm_renewals', ['name' => 'R1', 'status' => 'upcoming', 'renewal_date' => '2027-03-01'], 'sub_institute_id', 'owner_user_id');

        $this->sweep();

        $this->assertSame('2026-12-20', $this->taskFor('quote', $quote)->task_date);
        $this->assertSame('2026-12-21', $this->taskFor('sales_order', $order)->task_date);
        $this->assertSame('2026-12-22', $this->taskFor('opportunity', $opportunity)->task_date);
        $this->assertSame('2026-12-23', $this->taskFor('service_contract', $contract)->task_date, 'the contract\'s end date when it has no due date');
        $this->assertSame('High', $this->taskFor('service_contract', $contract)->task_type);
        $this->assertSame('2026-12-24', $this->taskFor('gtm_deal', $dealStep)->task_date, 'the next step beats the expected close date');
        $this->assertSame('2027-02-02', $this->taskFor('gtm_deal', $dealClose)->task_date);
        $this->assertSame('2027-03-01', $this->taskFor('gtm_renewal', $renewal)->task_date);
    }

    // ── a support ticket ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_ticket_assigned_by_any_route_gets_the_same_task_the_claim_makes(): void
    {
        $org = $this->record('crm_organizations', ['name' => 'Acme Schools']);
        $contact = $this->record('crm_contacts', ['first_name' => 'Bob', 'last_name' => 'Roy']);
        $product = DB::table('crm_products')->insertGetId(['name' => 'Widget', 'sub_institute_id' => $this->T]);
        $ticket = $this->record('crm_tickets', [
            'ticket_no' => 'TT-1', 'title' => 'Printer down', 'status' => 'Wait For Response', 'priority' => 'Urgent', 'description' => 'It jams.',
            'severity' => 'Major', 'organization_id' => $org, 'contact_id' => $contact, 'product_id' => $product, 'created_by' => 29,
        ]);

        $this->sweep(['ticket']);

        $task = $this->taskFor('ticket', $ticket);
        // The claim writes ticketFields() as it is, and the sweep writes exactly the same text (A4: the description travels; who may read it is CONTRACT C10.4).
        $expected = LinkedTaskService::ticketFields((object) [
            'ticket_no' => 'TT-1', 'title' => 'Printer down', 'status' => 'Wait For Response', 'priority' => 'Urgent', 'description' => 'It jams.', 'severity' => 'Major', 'category' => null,
            'organization_name' => 'Acme Schools', 'contact_name' => 'Bob Roy', 'product_name' => 'Widget',
        ]);
        $this->assertSame($expected['title'], $task->task_title);
        $this->assertSame($expected['description'], $task->task_description, 'organisation, contact name, product, severity travel with it');
        $this->assertStringContainsString('It jams.', $task->task_description, 'the ticket description travels with the task');
        $this->assertSame('High', $task->task_type);
        $this->assertSame('ON HOLD', $task->status, 'Wait For Response is an ON HOLD task');
    }

    public function test_a_ticket_and_its_task_follow_each_other_through_close_and_reopen(): void
    {
        $ticket = $this->record('crm_tickets', ['ticket_no' => 'TT-2', 'title' => 'Login fails', 'status' => 'Open', 'priority' => 'Normal']);
        $this->sweep(['ticket']);
        $taskId = $this->taskFor('ticket', $ticket)->id;
        $this->assertSame('PENDING', DB::table('task')->where('id', $taskId)->value('status'));

        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_tickets')->where('id', $ticket)->update(['status' => 'Closed', 'updated_at' => now()]);
        $this->sweep(['ticket']);
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $taskId)->value('status'));

        Carbon::setTestNow('2026-12-08 11:00:00');
        DB::table('crm_tickets')->where('id', $ticket)->update(['status' => 'Open', 'updated_at' => now()]);
        $this->sweep(['ticket']);
        $this->assertSame('PENDING', DB::table('task')->where('id', $taskId)->value('status'), 'a ticket and its task share one status');
    }

    public function test_a_closed_ticket_gets_no_task_and_the_mirror_never_writes_the_ticket(): void
    {
        $ticket = $this->record('crm_tickets', ['ticket_no' => 'TT-3', 'title' => 'Old', 'status' => 'Closed']);
        $before = DB::table('crm_tickets')->get()->all();

        $result = $this->sweep(['ticket']);

        $this->assertSame(1, $result['types']['ticket']['skipped'][CrmAssignmentMirror::SKIP_CLOSED]);
        $this->assertNull($this->taskFor('ticket', $ticket));
        $this->assertEquals($before, DB::table('crm_tickets')->get()->all());
    }

    // ── a calendar event ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function event(array $over = []): int
    {
        return $this->record('task_management_calendar_events', $over + [
            'syear' => '2025', 'title' => 'Demo call', 'description' => 'Walk through the product', 'location' => 'Zoom', 'start_at' => '2026-12-10 10:00:00', 'end_at' => '2026-12-10 11:00:00',
            'all_day' => 0, 'status' => 'Planned', 'visibility' => 'PUBLIC', 'linked_type' => 'LEAD', 'linked_id' => 1, 'created_by' => 29,
        ], 'sub_institute_id', 'owner_id');
    }

    public function test_a_crm_follow_up_becomes_its_owners_task_with_the_events_date_and_times(): void
    {
        $event = $this->event();

        $result = $this->sweep(['calendar_event']);

        $this->assertSame(1, $result['types']['calendar_event']['created']);
        $task = $this->taskFor('calendar_event', $event);
        $this->assertSame('Demo call', $task->task_title);
        $this->assertSame('2026-12-10', $task->task_date);
        $this->assertSame('10:00:00', $task->time_start);
        $this->assertSame('11:00:00', $task->time_end);
        $this->assertSame('PENDING', $task->status);
        $this->assertSame('2025', $task->SYEAR);
        $this->assertStringContainsString('Location: Zoom', $task->task_description);
    }

    public function test_an_all_day_event_has_no_times_and_only_crm_linked_events_count(): void
    {
        $allDay = $this->event(['title' => 'Site visit', 'all_day' => 1]);
        $project = $this->event(['title' => 'Sprint review', 'linked_type' => 'PROJECT']);
        $unlinked = $this->event(['title' => 'Lunch', 'linked_type' => null, 'linked_id' => null]);
        $held = $this->event(['title' => 'Done already', 'status' => 'Held']);
        $cancelled = $this->event(['title' => 'Off', 'status' => 'Cancelled']);

        $result = $this->sweep(['calendar_event']);

        $this->assertNull($this->taskFor('calendar_event', $allDay)->time_start);
        $this->assertNull($this->taskFor('calendar_event', $allDay)->time_end);
        $this->assertNull($this->taskFor('calendar_event', $project), 'a project event is not a CRM follow-up');
        $this->assertNull($this->taskFor('calendar_event', $unlinked));
        $this->assertNull($this->taskFor('calendar_event', $held), 'a finished event is never given a task');
        $this->assertNull($this->taskFor('calendar_event', $cancelled));
        $this->assertSame(1, $result['types']['calendar_event']['created']);
        $this->assertSame(2, $result['types']['calendar_event']['skipped'][CrmAssignmentMirror::SKIP_CLOSED]);
        $this->assertSame(3, $result['types']['calendar_event']['examined'], 'the project event and the unlinked one are outside the registry\'s scope');
    }

    public function test_an_event_owns_its_title_and_date_and_its_status_both_ways(): void
    {
        $event = $this->event();
        $this->sweep(['calendar_event']);
        $taskId = $this->taskFor('calendar_event', $event)->id;

        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('task_management_calendar_events')->where('id', $event)->update(['title' => 'Demo call (moved)', 'start_at' => '2026-12-12 15:00:00', 'end_at' => '2026-12-12 16:00:00', 'updated_at' => now()]);
        $this->sweep(['calendar_event']);
        $task = DB::table('task')->where('id', $taskId)->first();
        $this->assertSame('Demo call (moved)', $task->task_title);
        $this->assertSame('2026-12-12', $task->task_date);

        // The person finishes the task: the real status writer writes the event as Held, and the next sweep has nothing left to do.
        Carbon::setTestNow('2026-12-08 11:00:00');
        $this->personMoves($taskId, 'COMPLETED', 28);
        $this->assertSame('Held', DB::table('task_management_calendar_events')->where('id', $event)->value('status'));
        $this->assertSame(0, $this->sweep(['calendar_event'])['types']['calendar_event']['updated']);
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $taskId)->value('status'));
    }

    public function test_a_cancelled_event_has_nothing_left_to_do_and_a_person_who_resumes_it_is_not_overruled(): void
    {
        $event = $this->event();
        $this->sweep(['calendar_event']);
        $taskId = $this->taskFor('calendar_event', $event)->id;

        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('task_management_calendar_events')->where('id', $event)->update(['status' => 'Cancelled', 'updated_at' => now()]);
        $result = $this->sweep(['calendar_event']);
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $taskId)->value('status'), 'Track C2: a cancelled meeting is not "on hold", nobody will pick it up again');
        $this->assertNotNull($this->linkFor('calendar_event', $event)->source_completed_at, 'marked as ended by the record');
        $this->assertSame(1, $result['types']['calendar_event']['ended_record_gone']);
        $this->assertSame('Cancelled', DB::table('task_management_calendar_events')->where('id', $event)->value('status'), 'the event is never written back');

        Carbon::setTestNow('2026-12-08 11:00:00');
        $this->personMoves($taskId, 'IN-PROGRESS', 28);
        $this->sweep(['calendar_event']);
        $this->assertSame('IN-PROGRESS', DB::table('task')->where('id', $taskId)->value('status'), 'the person acted after the record did');
        $this->assertNull($this->linkFor('calendar_event', $event)->source_completed_at, 'and the stale mark goes');
    }

    public function test_a_cancelled_event_that_is_planned_again_reopens_its_task_and_clears_the_mark(): void
    {
        $event = $this->event();
        $this->sweep(['calendar_event']);
        $taskId = $this->taskFor('calendar_event', $event)->id;
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('task_management_calendar_events')->where('id', $event)->update(['status' => 'Cancelled', 'updated_at' => now()]);
        $this->sweep(['calendar_event']);

        Carbon::setTestNow('2026-12-08 11:00:00');
        DB::table('task_management_calendar_events')->where('id', $event)->update(['status' => 'Planned', 'updated_at' => now()]);
        $this->sweep(['calendar_event']);

        $this->assertSame('PENDING', DB::table('task')->where('id', $taskId)->value('status'));
        $this->assertNull($this->linkFor('calendar_event', $event)->source_completed_at);
    }

    // ── outreach, and the other record families ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_outreach_person_and_company_given_to_someone_become_tasks_until_they_become_a_lead_or_opt_out(): void
    {
        $company = $this->record('g2g_companies', ['name' => 'Northwind School', 'type' => 'school', 'created_by' => 29]);
        $person = $this->record('g2g_signal_contacts', ['full_name' => 'Priya N', 'company_id' => $company, 'email' => 'p@nw.test', 'created_by' => 29]);
        $converted = $this->record('g2g_signal_contacts', ['full_name' => 'Already a lead', 'lead_id' => 5]);
        $optedOut = $this->record('g2g_signal_contacts', ['full_name' => 'No thanks', 'email_opt_out' => 1, 'do_not_call' => 1]);
        $emailOnly = $this->record('g2g_signal_contacts', ['full_name' => 'Phone ok', 'email_opt_out' => 1, 'do_not_call' => 0]);

        $this->sweep(['signal_contact', 'signal_company']);

        $this->assertSame('Reach out to Priya N (Northwind School)', $this->taskFor('signal_contact', $person)->task_title);
        $this->assertSame('Work outreach company: Northwind School', $this->taskFor('signal_company', $company)->task_title);
        $this->assertNull($this->taskFor('signal_contact', $converted));
        $this->assertNull($this->taskFor('signal_contact', $optedOut), 'someone who asked for no email and no calls cannot be contacted');
        $this->assertNotNull($this->taskFor('signal_contact', $emailOnly), 'still reachable by phone');

        DB::table('g2g_companies')->where('id', $company)->update(['lead_id' => 9, 'updated_at' => now()->addMinute()]);
        Carbon::setTestNow('2026-12-08 09:05:00');
        $this->sweep(['signal_company']);
        $this->assertSame('COMPLETED', $this->taskFor('signal_company', $company)->status, 'a company that became a lead is handed on');
    }

    public function test_an_email_task_is_to_review_a_draft_or_answer_a_reply_and_never_to_send(): void
    {
        $draft = $this->record('crm_emails', ['subject' => 'Re: pricing', 'direction' => 'outbound', 'status' => 'Draft', 'to_address' => 'a@x.test', 'body' => 'Dear Asha, here is the price list.']);
        $queued = $this->record('crm_emails', ['subject' => 'In the send queue', 'direction' => 'outbound', 'status' => 'Queued']);
        $sent = $this->record('crm_emails', ['subject' => 'Gone', 'direction' => 'outbound', 'status' => 'Sent']);
        $unanswered = $this->record('crm_emails', ['subject' => 'Can you quote?', 'direction' => 'inbound', 'status' => 'Received', 'from_address' => 'asha@acme.test', 'body' => 'Please quote 50 seats.']);
        $answered = $this->record('crm_emails', ['subject' => 'Thanks', 'direction' => 'inbound', 'status' => 'Received']);
        $this->record('crm_emails', ['subject' => 'Re: Thanks', 'direction' => 'outbound', 'status' => 'Sent', 'in_reply_to_inbound_id' => $answered]);

        $this->sweep(['email']);

        $this->assertSame('Review and send draft: Re: pricing', $this->taskFor('email', $draft)->task_title);
        $this->assertSame('Reply to email: Can you quote?', $this->taskFor('email', $unanswered)->task_title);
        $this->assertSame('Status: Received', $this->taskFor('email', $unanswered)->task_description, 'no address and no body excerpt: the mail is one click away (CONTRACT C10.5)');
        foreach ([$queued, $sent, $answered] as $notWork) {
            $this->assertNull($this->taskFor('email', $notWork), 'the send engine\'s mail, and a reply somebody already wrote, is not a person\'s work');
        }
        $this->assertSame('Draft', DB::table('crm_emails')->where('id', $draft)->value('status'), 'nothing was sent or changed');
    }

    public function test_the_remaining_families_each_give_a_task_and_close_with_their_own_words(): void
    {
        $contact = $this->record('crm_contacts', ['first_name' => 'Bob', 'last_name' => 'Roy', 'email' => 'b@x.test']);
        $org = $this->record('crm_organizations', ['name' => 'Acme Schools']);
        $campaign = $this->record('crm_campaigns', ['name' => 'Winter push', 'campaign_status' => 'Active']);
        $faq = $this->record('crm_faqs', ['question' => 'How do I reset?', 'status' => 'Draft']);
        $asset = $this->record('crm_assets', ['asset_name' => 'Router 9', 'serial_number' => 'SN1', 'status' => 'Under Repair']);
        $inService = $this->record('crm_assets', ['asset_name' => 'Router 8', 'status' => 'In Service']);
        $signal = $this->record('crm_signal_inbox', ['title' => 'School board approves AI budget', 'status' => 'accepted']);
        $gtmCampaign = $this->record('gtm_campaigns', ['name' => 'ABM Q1', 'status' => 'active', 'ends_on' => '2027-03-31'], 'sub_institute_id', 'owner_user_id');

        $this->sweep();

        $this->assertSame('Follow up with Bob Roy', $this->taskFor('contact', $contact)->task_title);
        $this->assertSame('Look after organization: Acme Schools', $this->taskFor('organization', $org)->task_title);
        $this->assertSame('Run campaign: Winter push', $this->taskFor('campaign', $campaign)->task_title);
        $this->assertSame('Write FAQ: How do I reset?', $this->taskFor('faq', $faq)->task_title);
        $this->assertSame('Repair asset: Router 9 (SN1)', $this->taskFor('asset', $asset)->task_title);
        $this->assertNull($this->taskFor('asset', $inService), 'an asset in service is a thing, not work');
        $this->assertSame('Review market signal: School board approves AI budget', $this->taskFor('signal_inbox', $signal)->task_title);
        $this->assertSame('2027-03-31', $this->taskFor('gtm_campaign', $gtmCampaign)->task_date);

        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_faqs')->where('id', $faq)->update(['status' => 'Published', 'updated_at' => now()]);
        DB::table('crm_campaigns')->where('id', $campaign)->update(['campaign_status' => 'Completed', 'updated_at' => now()]);
        DB::table('crm_signal_inbox')->where('id', $signal)->update(['status' => 'promoted', 'updated_at' => now()]);
        $this->sweep();
        $this->assertSame('COMPLETED', $this->taskFor('faq', $faq)->status);
        $this->assertSame('COMPLETED', $this->taskFor('campaign', $campaign)->status);
        $this->assertSame('COMPLETED', $this->taskFor('signal_inbox', $signal)->status);
        $this->assertSame('PENDING', $this->taskFor('organization', $org)->status, 'an organisation is never finished');
    }

    // ── the mark that lets a record reopen the task it closed, and the actors every write names ──────────────────────────────────────────────────────────────────

    public function test_the_fixture_refuses_what_the_real_task_table_refuses(): void
    {
        // The real table has foreign keys on created_by / updated_by / deleted_by (-> tbluser) and sub_institute_id (-> school_setup). This is the guard that makes every other test here
        // able to catch a writer that names nobody.
        foreach ([['updated_by' => 0], ['updated_by' => 999], ['created_by' => 0], ['deleted_by' => 999], ['sub_institute_id' => 99]] as $bad) {
            try {
                DB::table('task')->insert($bad + ['task_title' => 'x', 'sub_institute_id' => $this->T]);
                $this->fail('the fixture accepted ' . json_encode($bad));
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertStringContainsString('FOREIGN KEY', strtoupper($e->getMessage()), json_encode($bad));
            }
        }

        DB::table('task')->insert(['task_title' => 'ok', 'sub_institute_id' => $this->T, 'created_by' => 28, 'updated_by' => 29]);
        $this->assertSame(1, DB::table('task')->count());
    }

    public function test_every_user_the_mirror_names_on_a_task_is_a_real_user_of_the_organisation(): void
    {
        $this->mixedWorld();
        $this->event();
        $this->record('crm_tickets', ['ticket_no' => 'T', 'title' => 'x', 'status' => 'Open', 'created_by' => null]);
        $this->sweep();
        Carbon::setTestNow('2026-12-08 13:00:00');
        DB::table('crm_leads')->update(['lead_status' => 'Lost Lead', 'updated_at' => now()]);
        $this->sweep();

        $this->assertGreaterThan(0, DB::table('task')->count());
        $users = DB::table('tbluser')->where('sub_institute_id', $this->T)->pluck('id')->all();
        foreach (DB::table('task')->get() as $task) {
            foreach (['created_by', 'updated_by', 'task_allocated', 'task_allocated_to'] as $column) {
                if ($task->{$column} !== null) {
                    $this->assertContains((int) $task->{$column}, $users, "task {$task->id}.{$column} = {$task->{$column}} is not a user of the organisation (0 is not a user either)");
                }
            }
        }
    }

    public function test_a_closing_record_marks_its_link_and_never_the_tasks_updated_by(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        $this->assertNull($this->linkFor('lead', $lead)->source_completed_at, 'a new task has no mark');
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['lead_status' => 'Lost Lead', 'updated_at' => now()]);

        $this->sweep(['lead']);

        $task = $this->taskFor('lead', $lead);
        $this->assertSame('COMPLETED', $task->status);
        $this->assertSame(29, (int) $task->updated_by, 'attributed to the lead\'s creator, a real user of the organisation');
        $this->assertSame('2026-12-08 10:00:00', substr((string) $this->linkFor('lead', $lead)->source_completed_at, 0, 19), 'the mark is on the link row');

        Carbon::setTestNow('2026-12-08 11:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['lead_status' => 'Contacted', 'updated_at' => now()]);
        $this->sweep(['lead']);
        $this->assertSame('PENDING', $this->taskFor('lead', $lead)->status);
        $this->assertNull($this->linkFor('lead', $lead)->source_completed_at, 'a reopen clears the mark');
    }

    public function test_the_actor_of_a_status_move_is_the_assignee_when_the_creator_is_not_one_of_the_organisation(): void
    {
        $lead = $this->lead(['created_by' => 90]);   // 90 belongs to another organisation
        $this->sweep(['lead']);
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['lead_status' => 'Junk Lead', 'updated_at' => now()]);

        $this->sweep(['lead']);

        $this->assertSame(28, (int) $this->taskFor('lead', $lead)->updated_by);
    }

    public function test_a_task_a_person_reopened_after_the_mirror_completed_it_keeps_its_new_state_and_loses_the_mark(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        $taskId = $this->taskFor('lead', $lead)->id;
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['lead_status' => 'Lost Lead', 'updated_at' => now()]);
        $this->sweep(['lead']);
        $this->assertNotNull($this->linkFor('lead', $lead)->source_completed_at);

        Carbon::setTestNow('2026-12-08 11:00:00');
        $this->personMoves($taskId, 'IN-PROGRESS', 28);
        $this->sweep(['lead']);

        $this->assertSame('IN-PROGRESS', DB::table('task')->where('id', $taskId)->value('status'));
        $this->assertNull($this->linkFor('lead', $lead)->source_completed_at, 'the person reopened it: nothing is "finished because the record closed" any more');

        // The person finishes it again and the record reopens later: the person finished it, there is no mark, so nothing is undone.
        Carbon::setTestNow('2026-12-08 12:00:00');
        $this->personMoves($taskId, 'COMPLETED', 28);
        DB::table('crm_leads')->where('id', $lead)->update(['lead_status' => 'Contacted', 'updated_at' => now()]);
        $this->sweep(['lead']);
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $taskId)->value('status'), 'the person finished it; no mark, so no reopen');
    }

    public function test_without_the_mark_column_a_record_still_completes_its_task_but_never_reopens_it_and_says_so(): void
    {
        \Illuminate\Support\Facades\Schema::table('task_links', fn ($t) => $t->dropColumn('source_completed_at'));
        $lead = $this->lead();
        $this->sweep(['lead']);
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['lead_status' => 'Lost Lead', 'updated_at' => now()]);
        $closed = $this->sweep(['lead']);
        $this->assertSame([CrmAssignmentMirror::NOTE_NO_MARK], $closed['notes']);
        $this->assertSame('COMPLETED', $this->taskFor('lead', $lead)->status);

        Carbon::setTestNow('2026-12-08 11:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['lead_status' => 'Contacted', 'updated_at' => now()]);
        $this->sweep(['lead']);

        $this->assertSame('COMPLETED', $this->taskFor('lead', $lead)->status, 'no mark column, no way to know the mirror completed it: it is left alone');
    }

    public function test_a_task_status_the_organisation_does_not_have_is_skipped_with_the_reason_in_both_modes(): void
    {
        $ticket = $this->record('crm_tickets', ['ticket_no' => 'TT-9', 'title' => 'Printer', 'status' => 'Open', 'priority' => 'Normal']);
        $this->sweep(['ticket']);
        $taskId = $this->taskFor('ticket', $ticket)->id;
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_tickets')->where('id', $ticket)->update(['status' => 'Wait For Response', 'updated_at' => now()]);
        $optionSets = \Mockery::mock(\App\Services\TaskManagement\TaskOptionSetService::class)->makePartial();
        $optionSets->shouldReceive('resolveStatus')->andReturnUsing(fn (int $sid, string $value) => $value === 'ON HOLD' ? null : ['status' => $value, 'label' => null]);
        $this->app->instance(\App\Services\TaskManagement\TaskOptionSetService::class, $optionSets);
        $this->app->forgetInstance(CrmAssignmentMirror::class);
        $reason = CrmAssignmentMirror::skipNoStatus('ON HOLD');

        $dry = $this->sweep(['ticket'], apply: false);
        $applied = $this->sweep(['ticket']);

        $this->assertSame(1, $dry['types']['ticket']['skipped'][$reason]);
        $this->assertSame($dry['types'], $applied['types'], 'a dry run and an apply say the same');
        $this->assertSame(0, $applied['types']['ticket']['updated']);
        $this->assertSame('PENDING', DB::table('task')->where('id', $taskId)->value('status'), 'nothing was attempted');
    }

    public function test_a_task_whose_record_was_deleted_is_ended_and_the_one_a_person_finished_is_left_alone(): void
    {
        // Track C2 (was: "left as is and counted"): see CrmAssignmentMirrorRecordGoneTest for the full set of cases.
        $open = $this->lead(['lead_no' => 'DEL-OPEN']);
        $done = $this->lead(['lead_no' => 'DEL-DONE']);
        $kept = $this->lead(['lead_no' => 'KEPT']);
        $this->sweep(['lead']);
        $this->personMoves($this->taskFor('lead', $done)->id, 'COMPLETED', 28);
        $doneBefore = $this->taskFor('lead', $done);

        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->whereIn('id', [$open, $done])->update(['deleted_at' => now(), 'updated_at' => now()]);

        $dry = $this->sweep(['lead'], apply: false);
        $applied = $this->sweep(['lead']);

        $this->assertSame(1, $dry['types']['lead']['ended_record_gone'], 'only the unfinished task of a deleted record');
        $this->assertSame($dry['types'], $applied['types']);
        $this->assertSame('COMPLETED', $this->taskFor('lead', $open)->status);
        $this->assertNotNull($this->linkFor('lead', $open)->source_completed_at);
        $this->assertEquals($doneBefore, $this->taskFor('lead', $done), 'the task a person finished is not touched');
        $this->assertSame(1, $applied['types']['lead']['examined'], 'and only the record still there was examined');
        $this->assertSame('PENDING', $this->taskFor('lead', $kept)->status);
    }

    // ── fences ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_organisations_rows_are_never_touched(): void
    {
        $mine = $this->lead(['lead_no' => 'MINE']);
        $theirs = $this->lead(['lead_no' => 'THEIRS', 'sub_institute_id' => $this->OTHER, 'assigned_to' => 90, 'created_by' => 90]);
        // The leak that matters: another organisation's record that names one of OUR people. A run for tenant 6 must still never read it.
        $leak = $this->lead(['lead_no' => 'LEAK', 'sub_institute_id' => $this->OTHER, 'assigned_to' => 28, 'created_by' => 28]);

        $this->sweep(['lead']);

        $this->assertNotNull($this->taskFor('lead', $mine));
        $this->assertNull($this->taskFor('lead', $theirs, $this->OTHER), 'tenant 7 was not swept by a run for tenant 6');
        $this->assertNull($this->taskFor('lead', $leak, $this->T), 'a tenant-7 record that names a tenant-6 person is not a tenant-6 task');
        $this->assertNull($this->taskFor('lead', $leak, $this->OTHER));
        $this->assertSame(1, DB::table('task')->count());
        $this->assertSame(1, DB::table('task')->where('sub_institute_id', $this->T)->count());

        $this->sweep(['lead'], tenant: $this->OTHER);
        $theirTask = $this->taskFor('lead', $theirs, $this->OTHER);
        $this->assertSame($this->OTHER, (int) $theirTask->sub_institute_id);
        $this->assertSame('2026', $theirTask->SYEAR, 'their own school year');
        $this->assertSame(90, (int) $theirTask->task_allocated_to);
    }

    public function test_an_assignee_who_is_not_a_user_of_the_organisation_is_never_given_work(): void
    {
        $foreign = $this->lead(['lead_no' => 'FOREIGN', 'assigned_to' => 90]);
        $ghost = $this->lead(['lead_no' => 'GHOST', 'assigned_to' => 555]);
        $this->user(60, $this->T, 0);
        $disabled = $this->lead(['lead_no' => 'DISABLED', 'assigned_to' => 60]);
        $this->user(61, $this->T, 1, '2026-01-01 00:00:00');
        $removed = $this->lead(['lead_no' => 'REMOVED', 'assigned_to' => 61]);

        $result = $this->sweep(['lead']);

        $this->assertSame(0, $result['types']['lead']['created']);
        $this->assertSame(2, $result['types']['lead']['skipped'][CrmAssignmentMirror::SKIP_NOT_A_USER]);
        $this->assertSame(2, $result['types']['lead']['skipped'][CrmAssignmentMirror::SKIP_DISABLED]);
        $this->assertSame(0, DB::table('task')->count());
        unset($foreign, $ghost, $disabled, $removed);
    }

    public function test_a_task_is_not_handed_to_a_person_who_cannot_receive_work(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        $this->user(60, $this->T, 0);
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['assigned_to' => 60, 'updated_at' => now()]);

        $result = $this->sweep(['lead']);

        $this->assertSame(1, $result['types']['lead']['skipped'][CrmAssignmentMirror::SKIP_DISABLED]);
        $this->assertSame(28, (int) $this->taskFor('lead', $lead)->task_allocated_to, 'the task stays with the person who has it');
    }

    public function test_a_closed_records_finished_task_is_left_alone_even_when_the_record_is_edited(): void
    {
        $lead = $this->lead(['company' => 'Acme']);
        $this->sweep(['lead']);
        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['lead_status' => 'Lost Lead', 'updated_at' => now()]);
        $this->sweep(['lead']);
        $before = $this->taskFor('lead', $lead);

        Carbon::setTestNow('2026-12-08 11:00:00');
        DB::table('crm_leads')->where('id', $lead)->update(['company' => 'Renamed After Closing', 'first_name' => 'Zed', 'updated_at' => now()]);
        $result = $this->sweep(['lead']);

        $this->assertSame(0, $result['types']['lead']['updated']);
        $this->assertEquals($before, $this->taskFor('lead', $lead), 'nothing about a finished task changes');
    }

    public function test_a_creator_who_is_not_a_user_of_the_organisation_is_not_the_giver(): void
    {
        $outsider = $this->lead(['lead_no' => 'A', 'created_by' => 90]);
        $nobody = $this->lead(['lead_no' => 'B', 'created_by' => null]);

        $this->sweep(['lead']);

        $this->assertSame(28, (int) $this->taskFor('lead', $outsider)->task_allocated, 'the assignee gives themselves the task');
        $this->assertSame(28, (int) $this->taskFor('lead', $nobody)->task_allocated);
    }

    public function test_nothing_is_done_while_the_switch_is_off(): void
    {
        $this->lead();
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();

        $result = $this->sweep(['lead']);

        $this->assertFalse($result['enabled']);
        $this->assertSame([], $result['types']);
        $this->assertSame(0, DB::table('task')->count());
        $this->assertSame(0, DB::table('task_links')->count());
    }

    public function test_only_records_changed_since_the_window_are_looked_at(): void
    {
        $old = $this->lead(['lead_no' => 'OLD', 'updated_at' => '2026-12-07 09:00:00']);
        $edge = $this->lead(['lead_no' => 'EDGE', 'updated_at' => '2026-12-08 08:00:00']);
        $new = $this->lead(['lead_no' => 'NEW', 'updated_at' => '2026-12-08 08:30:00']);

        $result = $this->sweep(['lead'], since: Carbon::parse('2026-12-08 08:00:00'));

        $this->assertSame(2, $result['types']['lead']['created']);
        $this->assertNull($this->taskFor('lead', $old));
        $this->assertNotNull($this->taskFor('lead', $edge), 'the boundary second is inside the window');
        $this->assertNotNull($this->taskFor('lead', $new));

        $all = $this->sweep(['lead']);
        $this->assertSame(1, $all['types']['lead']['created'], 'without a window the backfill takes the old one too');
        $this->assertNotNull($this->taskFor('lead', $old));
    }

    public function test_the_types_filter_limits_the_run_and_an_unknown_type_is_refused(): void
    {
        $this->lead();
        $this->record('crm_organizations', ['name' => 'Acme']);

        $result = $this->sweep(['organization']);

        $this->assertSame(['organization'], array_keys($result['types']));
        $this->assertSame(1, DB::table('task')->count());

        $this->expectException(\InvalidArgumentException::class);
        $this->sweep(['lead', 'leed']);
    }

    public function test_the_limit_caps_each_type_and_says_so(): void
    {
        foreach (range(1, 5) as $n) {
            $this->lead(['lead_no' => "L{$n}"]);
        }

        $result = $this->sweep(['lead'], limit: 3);

        $this->assertSame(3, $result['types']['lead']['created']);
        $this->assertTrue($result['types']['lead']['truncated']);
        $this->assertSame(3, $result['types']['lead']['examined']);
        $this->assertFalse($this->sweep(['lead'], limit: 50)['types']['lead']['truncated']);
        $this->assertSame(5, DB::table('task')->count());
    }

    public function test_an_organisation_with_no_academic_year_is_told_so_and_nothing_is_written(): void
    {
        DB::table('academic_year')->where('sub_institute_id', $this->T)->delete();
        $this->lead();

        $result = $this->sweep(['lead']);

        $this->assertSame([CrmAssignmentMirror::NOTE_NO_YEAR], $result['notes']);
        $this->assertSame(0, DB::table('task')->count(), 'a calendar year is never guessed: it would make the task invisible');
    }

    public function test_a_year_named_by_the_caller_is_used_as_given(): void
    {
        $lead = $this->lead();

        $this->mirror()->run($this->T, '2024', null, ['lead'], true, 100);

        $this->assertSame('2024', $this->taskFor('lead', $lead)->SYEAR);
    }

    public function test_a_task_somebody_deleted_is_reported_and_left_alone(): void
    {
        $lead = $this->lead();
        $this->sweep(['lead']);
        DB::table('task')->where('id', $this->taskFor('lead', $lead)->id)->update(['deleted_at' => now()]);

        $result = $this->sweep(['lead']);

        $this->assertSame(1, $result['types']['lead']['skipped'][CrmAssignmentMirror::SKIP_TASK_GONE]);
        $this->assertSame(1, DB::table('task')->count(), 'no second task for the same record');
    }

    public function test_the_per_person_load_counts_what_each_person_was_given(): void
    {
        foreach (range(1, 3) as $n) {
            $this->lead(['lead_no' => "A{$n}"]);
        }
        $this->lead(['lead_no' => 'B1', 'assigned_to' => 29]);
        $this->record('crm_organizations', ['name' => 'Acme']);

        $result = $this->sweep(['lead', 'organization'], apply: false);

        $this->assertSame([28 => 4, 29 => 1], $result['load']);
        $this->assertSame(28, array_key_first($result['load']), 'largest first');
    }

    // ── dry run, and the CRM record is never written ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A world with something of every kind: a new record, a changed one, an unchanged one, one that closed, one that reopened, one skipped. */
    private function mixedWorld(): void
    {
        $changed = $this->lead(['lead_no' => 'CHANGED']);
        $same = $this->lead(['lead_no' => 'SAME']);
        $closing = $this->lead(['lead_no' => 'CLOSING']);
        $reopening = $this->lead(['lead_no' => 'REOPENING']);
        $closedBefore = $this->lead(['lead_no' => 'CLOSEDBEFORE']);
        $this->sweep(['lead']);
        $this->sweep(['lead']);

        Carbon::setTestNow('2026-12-08 10:00:00');
        DB::table('crm_leads')->where('id', $reopening)->update(['lead_status' => 'Lost Lead', 'updated_at' => now()]);
        DB::table('crm_leads')->where('id', $closedBefore)->update(['lead_status' => 'Lost Lead', 'updated_at' => now()]);
        $this->sweep(['lead']);
        Carbon::setTestNow('2026-12-08 11:00:00');
        DB::table('crm_leads')->where('id', $changed)->update(['assigned_to' => 29, 'company' => 'Changed Inc', 'updated_at' => now()]);
        DB::table('crm_leads')->where('id', $closing)->update(['lead_status' => 'Junk Lead', 'updated_at' => now()]);
        DB::table('crm_leads')->where('id', $reopening)->update(['lead_status' => 'Contacted', 'updated_at' => now()]);
        $this->lead(['lead_no' => 'BRANDNEW']);
        $this->lead(['lead_no' => 'CLOSEDNEW', 'lead_status' => 'Lost Lead']);
        $this->lead(['lead_no' => 'FOREIGN', 'assigned_to' => 90]);
        unset($same);
    }

    public function test_a_dry_run_writes_nothing_and_reports_what_an_apply_then_does(): void
    {
        $this->mixedWorld();
        $tables = ['task', 'task_links', 'crm_leads', 'g2g_event'];
        $snapshot = fn () => array_map(fn ($t) => DB::table($t)->get()->all(), $tables);

        $before = $snapshot();
        $dry = $this->sweep(['lead'], apply: false);
        $this->assertEquals($before, $snapshot(), 'a dry run changed nothing at all');

        $applied = $this->sweep(['lead']);

        $this->assertSame($dry['types'], $applied['types'], 'the dry run said exactly what the apply then did');
        $this->assertSame(1, $applied['types']['lead']['created'], 'the brand new lead');
        $this->assertSame(3, $applied['types']['lead']['updated'], 'the changed one, the one that closed, the one that reopened');
        $this->assertSame(2, $applied['types']['lead']['unchanged'], 'the untouched one, and the one already closed and completed');
        $this->assertSame($dry['load'], $applied['load']);

        $rerun = $this->sweep(['lead']);
        $this->assertSame(0, $rerun['types']['lead']['created'] + $rerun['types']['lead']['updated'], 'and a re-run changes nothing');
    }

    public function test_the_mirror_never_writes_a_crm_record(): void
    {
        $this->mixedWorld();
        $this->record('crm_tickets', ['ticket_no' => 'T', 'title' => 'x', 'status' => 'Open']);
        $this->record('crm_invoices', ['invoice_no' => 'I', 'subject' => 's', 'invoice_stage' => 'Sent', 'due_date' => '2026-12-30']);
        $this->event();
        $watched = ['crm_leads', 'crm_tickets', 'crm_invoices', 'task_management_calendar_events', 'crm_contacts', 'crm_organizations'];
        $snapshot = fn () => array_map(fn ($t) => DB::table($t)->get()->all(), $watched);
        $before = $snapshot();

        Carbon::setTestNow('2026-12-08 12:00:00');
        $this->sweep();
        $this->sweep();

        $this->assertEquals($before, $snapshot(), 'not one column of any CRM record changed, updated_at included');
    }
}
