<?php

namespace Tests\Feature;

use App\Domain\Crm\Support\TicketStatusLedger;
use App\Services\Competency\TaskEvidenceRecorder;
use App\Services\Events\TaskStatusProjector;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskExecutionApprovalWorkflow;
use App\Services\TaskManagement\TaskStatusWriter;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Linked tasks (Docs/task-integration/CONTRACT.md C1, C2): one `task` row per source record, joined by `task_links`.
 *
 * What must hold: the same source never gets two tasks (a retry and a race both return the first task and leave no orphan row);
 * the task is written without notifying anyone; a task finishing closes its ticket THROUGH the ticket's own ledger (history row and
 * service-contract hours); a ticket closing finishes its task; the two sides never echo a change back and forth; a completed task is
 * never taken from the person who finished it; the whole thing is inert while the switch is off.
 *
 * Which KIND of check: feature tests on the in-memory database, with the REAL TaskStatusWriter, TicketStatusLedger and migration file.
 */
class LinkedTaskServiceTest extends TestCase
{
    private const T = 6;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 09:00:00');
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();

        foreach (['task_links', 'task', 'crm_tickets', 'crm_ticket_status_history', 'crm_service_contracts', 'task_management_calendar_events', 'g2g_event', 'task_management_backlog_items', 'task_management_statuses', 'crm_email_links', 'g2g_org_accounts'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('task', function (Blueprint $t) {
            $t->id();
            $t->string('task_title', 255)->nullable();
            $t->text('task_description')->nullable();
            $t->date('task_date')->nullable();
            $t->string('time_start', 10)->nullable();
            $t->string('time_end', 10)->nullable();
            $t->string('task_type', 50)->nullable();
            $t->string('status', 50)->nullable();
            $t->string('status_label', 100)->nullable();
            $t->string('delay_category', 100)->nullable();
            $t->string('delay_reason', 255)->nullable();
            $t->unsignedBigInteger('task_allocated')->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('SYEAR', 10)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->string('visibility', 20)->nullable();
            $t->string('approve_status', 30)->nullable();
            $t->timestamp('approved_on')->nullable();
            $t->string('approve_remarks', 255)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('crm_tickets', function (Blueprint $t) {
            $t->id();
            $t->string('ticket_no', 100)->nullable();
            $t->string('title', 191)->nullable();
            $t->string('status', 30)->default('Open');
            $t->string('priority', 20)->nullable();
            $t->text('description')->nullable();
            $t->unsignedBigInteger('service_contract_id')->nullable();
            $t->decimal('hours', 10, 2)->nullable();
            $t->decimal('days', 10, 2)->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('crm_ticket_status_history', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('ticket_id');
            $t->string('from_status')->nullable();
            $t->string('to_status')->nullable();
            $t->unsignedBigInteger('changed_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('crm_service_contracts', function (Blueprint $t) {
            $t->id();
            $t->string('tracking_unit', 20)->nullable();
            $t->decimal('used_units', 12, 2)->default(0);
            $t->decimal('total_units', 12, 2)->nullable();
            $t->decimal('progress', 6, 2)->default(0);
            $t->string('contract_status', 30)->nullable();
            $t->date('end_date')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('task_management_calendar_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('status', 20)->default('Planned');
            $t->string('linked_type', 40)->nullable();
            $t->unsignedBigInteger('linked_id')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('g2g_event', function (Blueprint $t) {
            $t->id();
            $t->string('event_uuid', 36);
            $t->string('type', 96);
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity_type', 64);
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->longText('payload');
            $t->longText('metadata')->nullable();
            $t->string('correlation_id', 36)->nullable();
            $t->string('causation_id', 36)->nullable();
            $t->string('idempotency_key', 191)->nullable();
            $t->string('occurred_at', 30);
            $t->string('recorded_at', 30);
        });
        Schema::create('task_management_backlog_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('task_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('status', 20)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('crm_email_links', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('email_id');
            $t->string('linked_type', 40);
            $t->unsignedBigInteger('linked_id');
            $t->unsignedBigInteger('sub_institute_id');
        });
        Schema::create('g2g_org_accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('crm_organization_id')->nullable();
            $t->unsignedBigInteger('owner_user_id')->nullable();
        });
        Schema::create('task_management_statuses', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('category');
            $t->boolean('active')->default(true);
        });

        // The real migration file builds task_links, so the unique keys under test are the ones that will ship.
        (include base_path('database/migrations/2027_01_10_094000_create_task_links_table.php'))->up();

        // The tenant has no approval chain and the evidence recorder has its own tests: both are out of scope here.
        $this->mock(TaskExecutionApprovalWorkflow::class, fn ($m) => $m->shouldReceive('openFor')->andReturn([]));
        $this->mock(TaskEvidenceRecorder::class, function ($m) {
            $m->shouldReceive('afterCompleted')->andReturnNull();
            $m->shouldReceive('afterWithdrawn')->andReturnNull();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        LinkedTaskService::forgetTableCache();
        parent::tearDown();
    }

    private function service(): LinkedTaskService
    {
        return app(LinkedTaskService::class);
    }

    private function ticket(array $over = []): int
    {
        return (int) DB::table('crm_tickets')->insertGetId($over + [
            'ticket_no' => 'TT-1', 'title' => 'Printer down', 'status' => 'Open', 'priority' => 'High', 'description' => 'It jams.',
            'assigned_to' => null, 'sub_institute_id' => self::T, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_ensure_creates_one_task_with_the_assignee_syear_and_a_link(): void
    {
        $ticket = $this->ticket();

        $result = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => '[TT-1] Printer down', 'description' => 'It jams.', 'priority' => 'High', 'due_date' => '2026-12-08']);

        $this->assertTrue($result['created']);
        $task = DB::table('task')->where('id', $result['task_id'])->first();
        $this->assertSame('[TT-1] Printer down', $task->task_title);
        $this->assertSame(35, (int) $task->task_allocated_to);
        $this->assertSame('2025', $task->SYEAR, 'the school year of the request, not the calendar year');
        $this->assertSame('PENDING', $task->status);
        $this->assertNotNull($task->updated_at, 'both timestamps are written');
        $link = DB::table('task_links')->first();
        $this->assertSame([self::T, $result['task_id'], 'ticket', $ticket], [(int) $link->sub_institute_id, (int) $link->task_id, $link->source_type, (int) $link->source_id]);
    }

    public function test_the_same_source_never_gets_a_second_task(): void
    {
        $ticket = $this->ticket();
        $first = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'A']);
        $second = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 36, 36, ['title' => 'B']);

        $this->assertFalse($second['created']);
        $this->assertSame($first['task_id'], $second['task_id']);
        $this->assertSame(1, DB::table('task')->count());
        $this->assertSame(1, DB::table('task_links')->count());
    }

    public function test_losing_a_race_returns_the_winners_task_and_leaves_no_orphan_row(): void
    {
        $ticket = $this->ticket();
        // The winner got there between the loser's read and the loser's insert.
        $winner = DB::table('task')->insertGetId(['task_title' => 'winner', 'sub_institute_id' => self::T, 'status' => 'PENDING', 'task_allocated_to' => 40]);
        DB::table('task_links')->insert(['sub_institute_id' => self::T, 'task_id' => $winner, 'source_type' => 'ticket', 'source_id' => $ticket, 'created_at' => now(), 'updated_at' => now()]);

        $loser = new class(app(TaskStatusWriter::class)) extends LinkedTaskService {
            private int $reads = 0;

            public function __construct($unused)
            {
            }

            public function find(int $tenantId, string $type, int $sourceId): ?object
            {
                return $this->reads++ === 0 ? null : parent::find($tenantId, $type, $sourceId);
            }
        };

        $result = $loser->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'loser']);

        $this->assertFalse($result['created']);
        $this->assertSame($winner, $result['task_id']);
        $this->assertSame(1, DB::table('task')->count(), 'the loser rolled its task row back');
    }

    public function test_the_same_task_cannot_stand_for_two_records(): void
    {
        $a = $this->ticket(['ticket_no' => 'TT-1']);
        $b = $this->ticket(['ticket_no' => 'TT-2']);
        $first = $this->service()->ensure(self::T, '2025', 'ticket', $a, 35, 35, ['title' => 'A']);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('task_links')->insert(['sub_institute_id' => self::T, 'task_id' => $first['task_id'], 'source_type' => 'ticket', 'source_id' => $b, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_switch_off_makes_everything_inert(): void
    {
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();
        $ticket = $this->ticket();

        $this->assertFalse(LinkedTaskService::enabled());
        $this->assertNull($this->service()->find(self::T, 'ticket', $ticket));
    }

    public function test_finishing_the_task_closes_the_ticket_through_its_ledger_and_settles_the_contract(): void
    {
        $contract = DB::table('crm_service_contracts')->insertGetId(['tracking_unit' => 'Incidents', 'used_units' => 0, 'total_units' => 10, 'contract_status' => 'Active']);
        $ticket = $this->ticket(['service_contract_id' => $contract, 'assigned_to' => 35]);
        $task = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];

        app(TaskStatusWriter::class)->moveTo($task, 'COMPLETED', self::T, 35);

        $row = DB::table('crm_tickets')->where('id', $ticket)->first();
        $this->assertSame('Closed', $row->status);
        $this->assertSame(1, DB::table('crm_ticket_status_history')->where('ticket_id', $ticket)->where('to_status', 'Closed')->count(), 'the status history row was written');
        $this->assertEquals(1.0, (float) DB::table('crm_service_contracts')->where('id', $contract)->value('used_units'), 'one incident was settled against the contract');
    }

    public function test_reopening_the_task_reopens_the_ticket_and_releases_the_contract(): void
    {
        $contract = DB::table('crm_service_contracts')->insertGetId(['tracking_unit' => 'Incidents', 'used_units' => 0, 'total_units' => 10, 'contract_status' => 'Active']);
        $ticket = $this->ticket(['service_contract_id' => $contract, 'assigned_to' => 35]);
        $task = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];
        $writer = app(TaskStatusWriter::class);
        $writer->moveTo($task, 'COMPLETED', self::T, 35);

        $writer->moveTo($task, 'IN-PROGRESS', self::T, 35);

        $this->assertSame('Open', DB::table('crm_tickets')->where('id', $ticket)->value('status'));
        $this->assertEquals(0.0, (float) DB::table('crm_service_contracts')->where('id', $contract)->value('used_units'));
    }

    public function test_putting_the_task_on_hold_makes_the_ticket_wait_for_a_response(): void
    {
        $ticket = $this->ticket(['assigned_to' => 35]);
        $task = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];

        app(TaskStatusWriter::class)->moveTo($task, 'ON HOLD', self::T, 35);

        $this->assertSame('Wait For Response', DB::table('crm_tickets')->where('id', $ticket)->value('status'));
    }

    public function test_closing_the_ticket_finishes_the_task_without_echoing_back(): void
    {
        $ticket = $this->ticket(['assigned_to' => 35]);
        $task = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];

        TicketStatusLedger::change(self::T, $ticket, 'Closed', 35);
        $changed = $this->service()->syncFromSource(self::T, $task, 35, 35, ['status' => LinkedTaskService::ticketToTaskStatus('Closed')]);

        $this->assertSame(['status'], $changed);
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $task)->value('status'));
        $this->assertSame(1, DB::table('crm_ticket_status_history')->where('ticket_id', $ticket)->count(), 'no second history row: the change did not bounce back');
    }

    public function test_a_status_that_means_the_same_to_both_sides_writes_nothing(): void
    {
        $ticket = $this->ticket(['assigned_to' => 35]);
        $task = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];

        // PENDING -> IN-PROGRESS is the same thing as "Open" to a ticket.
        app(TaskStatusWriter::class)->moveTo($task, 'IN-PROGRESS', self::T, 35);

        $this->assertSame('Open', DB::table('crm_tickets')->where('id', $ticket)->value('status'));
        $this->assertSame(0, DB::table('crm_ticket_status_history')->count());
    }

    public function test_a_free_typed_ticket_status_is_not_overwritten_by_a_task_move_that_means_the_same(): void
    {
        // Ticket statuses are free text. "In Review" is open work to a task, so a task going PENDING -> IN-PROGRESS must not rename it "Open".
        $ticket = $this->ticket(['assigned_to' => 35, 'status' => 'In Review']);
        $task = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];

        app(TaskStatusWriter::class)->moveTo($task, 'IN-PROGRESS', self::T, 35);

        $this->assertSame('In Review', DB::table('crm_tickets')->where('id', $ticket)->value('status'));
        $this->assertSame(0, DB::table('crm_ticket_status_history')->count());
    }

    public function test_the_source_moves_the_assignee_and_rewrites_what_it_owns_but_never_takes_a_finished_task_away(): void
    {
        $ticket = $this->ticket(['assigned_to' => 35]);
        $task = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'Old', 'description' => 'd', 'priority' => 'Medium', 'due_date' => '2026-12-08'])['task_id'];

        $changed = $this->service()->syncFromSource(self::T, $task, 36, 36, ['title' => 'New', 'description' => 'd', 'priority' => 'High', 'due_date' => '2026-12-20']);

        $this->assertEqualsCanonicalizing(['assignee', 'title', 'priority'], $changed, 'a ticket does not own the due date');
        $row = DB::table('task')->where('id', $task)->first();
        $this->assertSame([36, 'New', 'High', '2026-12-08'], [(int) $row->task_allocated_to, $row->task_title, $row->task_type, $row->task_date]);

        DB::table('task')->where('id', $task)->update(['status' => 'COMPLETED']);
        $this->service()->syncFromSource(self::T, $task, 37, 37, ['title' => 'New']);
        $this->assertSame(36, (int) DB::table('task')->where('id', $task)->value('task_allocated_to'), 'a finished task stays with the person who finished it');
    }

    public function test_a_rescheduled_event_time_reaches_its_task_and_the_same_clock_is_not_a_change(): void
    {
        $event = DB::table('task_management_calendar_events')->insertGetId(['sub_institute_id' => self::T, 'status' => 'Planned', 'linked_type' => 'LEAD', 'linked_id' => 9]);
        $task = $this->service()->ensure(self::T, '2025', 'calendar_event', $event, 35, 35, ['title' => 'Call', 'due_date' => '2026-12-10', 'time_start' => '10:00', 'time_end' => '10:30'])['task_id'];

        // The column hands back 10:00:00 and the source says 10:00: the same time of day, no write.
        $same = $this->service()->syncFromSource(self::T, $task, 35, 35, ['owns_due_date' => true, 'due_date' => '2026-12-10', 'time_start' => '10:00:00', 'time_end' => '10:30:00']);
        $this->assertSame([], $same);

        $moved = $this->service()->syncFromSource(self::T, $task, 35, 35, ['owns_due_date' => true, 'due_date' => '2026-12-10', 'time_start' => '14:00', 'time_end' => '14:45']);
        $this->assertSame(['time'], $moved);
        $row = DB::table('task')->where('id', $task)->first();
        $this->assertSame(['14:00', '14:45'], [substr($row->time_start, 0, 5), substr($row->time_end, 0, 5)]);

        $allDay = $this->service()->syncFromSource(self::T, $task, 35, 35, ['owns_due_date' => true, 'due_date' => '2026-12-10', 'time_start' => null, 'time_end' => null]);
        $this->assertSame(['time'], $allDay, 'an event made all-day clears the time of day');
        $this->assertNull(DB::table('task')->where('id', $task)->value('time_start'));
    }

    public function test_a_source_that_does_not_own_the_date_never_rewrites_the_time_of_day(): void
    {
        $ticket = $this->ticket(['assigned_to' => 35]);
        $task = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T', 'time_start' => '09:00'])['task_id'];

        $this->service()->syncFromSource(self::T, $task, 35, 35, ['time_start' => '17:00', 'time_end' => '18:00']);

        $this->assertSame('09:00', substr((string) DB::table('task')->where('id', $task)->value('time_start'), 0, 5), 'the task owns its own time when the record has none');
    }

    public function test_an_email_task_opens_the_record_the_email_is_attached_to(): void
    {
        DB::table('crm_email_links')->insert(['email_id' => 55, 'linked_type' => 'LEAD', 'linked_id' => 9, 'sub_institute_id' => self::T]);
        config(['task_link_sources.lead' => ['label' => 'CRM lead', 'url' => '/module/crm/marketing/leads/{id}']]);

        $linked = $this->service()->describeLink(self::T, 'email', 55);
        $unlinked = $this->service()->describeLink(self::T, 'email', 56);
        $foreign = $this->service()->describeLink(7, 'email', 55);

        $this->assertSame(['type' => 'email', 'id' => 55, 'label' => 'Email on crm lead', 'url' => '/module/crm/marketing/leads/9', 'kind' => 'action'], $linked);
        $this->assertSame(['type' => 'email', 'id' => 56, 'label' => 'Email', 'url' => null, 'kind' => 'action'], $unlinked);
        $this->assertNull($foreign['url'], "another organisation's link is not followed");
    }

    public function test_a_task_that_comes_from_a_record_refuses_a_change_of_assignee_with_the_reason(): void
    {
        $ticket = $this->ticket(['assigned_to' => 35]);
        $linked = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];
        $plain = DB::table('task')->insertGetId(['task_title' => 'Plain', 'sub_institute_id' => self::T, 'status' => 'PENDING', 'task_allocated_to' => 35]);

        $this->assertNull($this->service()->assigneeChangeRefusal(self::T, $linked, 35), 'the same assignee is not a change');
        $this->assertNull($this->service()->assigneeChangeRefusal(self::T, $plain, 36), 'an ordinary task can be reassigned');
        $this->assertNull($this->service()->assigneeChangeRefusal(7, $linked, 36), 'another organisation has no link to refuse');
        $message = $this->service()->assigneeChangeRefusal(self::T, $linked, 36);
        $this->assertStringContainsString('support ticket', (string) $message);
        $this->assertStringContainsString('Change who it is assigned to there', (string) $message);

        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();
        $this->assertNull($this->service()->assigneeChangeRefusal(self::T, $linked, 36), 'with the switch off nothing is refused');
    }

    public function test_the_refusal_sentence_uses_the_right_article(): void
    {
        config(['task_link_sources.org_account' => ['label' => 'Organization account']]);
        $task = $this->service()->ensure(self::T, '2025', 'org_account', 5, 35, 35, ['title' => 'Look after organisation: X'])['task_id'];

        $this->assertSame(
            'This task comes from an organization account. Change who it is assigned to there, and the task follows.',
            $this->service()->assigneeChangeRefusal(self::T, $task, 36)
        );
    }

    public function test_an_entry_can_open_another_records_page_through_a_url_column_and_has_no_link_without_a_value(): void
    {
        config(['task_link_sources.org_account' => ['label' => 'Organisation', 'table' => 'g2g_org_accounts', 'url' => '/module/crm/marketing/organizations/{id}', 'url_column' => 'crm_organization_id']]);
        $withCrm = DB::table('g2g_org_accounts')->insertGetId(['sub_institute_id' => self::T, 'crm_organization_id' => 135]);
        $without = DB::table('g2g_org_accounts')->insertGetId(['sub_institute_id' => self::T, 'crm_organization_id' => null]);

        $this->assertSame('/module/crm/marketing/organizations/135', $this->service()->describeLink(self::T, 'org_account', $withCrm)['url'], 'the CRM organisation id, not the account id');
        $this->assertNull($this->service()->describeLink(self::T, 'org_account', $without)['url'], 'an account with no CRM organisation has no link');
        $this->assertNull($this->service()->describeLink(7, 'org_account', $withCrm)['url'], "another organisation's account is not followed");
    }

    public function test_a_calendar_event_follows_the_task_but_a_cancelled_one_and_on_hold_are_left_alone(): void
    {
        $event = DB::table('task_management_calendar_events')->insertGetId(['sub_institute_id' => self::T, 'status' => 'Planned', 'linked_type' => 'LEAD', 'linked_id' => 9]);
        $task = $this->service()->ensure(self::T, '2025', 'calendar_event', $event, 35, 35, ['title' => 'Call the lead'])['task_id'];
        $writer = app(TaskStatusWriter::class);

        $writer->moveTo($task, 'ON HOLD', self::T, 35);
        $this->assertSame('Planned', DB::table('task_management_calendar_events')->where('id', $event)->value('status'), 'ON HOLD means nothing to an event');

        $writer->moveTo($task, 'COMPLETED', self::T, 35);
        $this->assertSame('Held', DB::table('task_management_calendar_events')->where('id', $event)->value('status'));

        DB::table('task_management_calendar_events')->where('id', $event)->update(['status' => 'Cancelled']);
        $writer->moveTo($task, 'IN-PROGRESS', self::T, 35);
        $this->assertSame('Cancelled', DB::table('task_management_calendar_events')->where('id', $event)->value('status'), 'a cancelled event is not revived by a task');
    }

    public function test_a_failure_in_the_source_never_turns_a_task_status_change_into_an_error(): void
    {
        $ticket = $this->ticket(['assigned_to' => 35]);
        $task = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];
        Schema::drop('crm_ticket_status_history'); // the ticket side breaks

        $result = app(TaskStatusWriter::class)->moveTo($task, 'COMPLETED', self::T, 35);

        $this->assertTrue($result['ok']);
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $task)->value('status'));
    }

    public function test_describe_names_the_record_and_where_it_opens(): void
    {
        $ticket = $this->ticket();
        $task = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];

        $this->assertSame(['type' => 'ticket', 'id' => $ticket, 'label' => 'Support ticket', 'url' => "/module/crm/support/tickets/{$ticket}", 'kind' => 'action'], $this->service()->describe(self::T, $task));
        $this->assertNull($this->service()->describe(self::T, 99999), 'an unlinked task has no source');
        $this->assertNull($this->service()->describe(7, $task), 'another organisation sees no link');
    }

    // ── Ongoing responsibilities (CONTRACT C9) ────────────────────────────────────

    /** An organization owner's task: the registry says `nature => ongoing`; the task has no date. */
    private function ongoingTask(int $organizationId = 135, int $assignee = 35): int
    {
        config(['task_link_sources.organization' => ['label' => 'Organization', 'nature' => 'ongoing', 'url' => '/module/crm/marketing/organizations/{id}']]);

        return $this->service()->ensure(self::T, '2025', 'organization', $organizationId, $assignee, $assignee, ['title' => 'Look after customer: ABC Industries', 'due_date' => null])['task_id'];
    }

    public function test_the_kind_comes_from_the_links_own_type_never_from_the_record_an_event_displays(): void
    {
        $task = $this->ongoingTask();
        config(['task_link_sources.lead' => ['label' => 'Lead', 'url' => '/module/crm/sales/leads/{id}']]);
        $org = $this->service()->describe(self::T, $task);
        $this->assertSame(['organization', 'ongoing'], [$org['type'], $org['kind']]);

        // A follow-up event ON the organization shows the organization's label and address, and is still an action.
        $event = DB::table('task_management_calendar_events')->insertGetId(['sub_institute_id' => self::T, 'status' => 'Planned', 'linked_type' => 'ORGANIZATION', 'linked_id' => 135]);
        $followUp = $this->service()->ensure(self::T, '2025', 'calendar_event', $event, 35, 35, ['title' => 'Call ABC Industries'])['task_id'];
        $described = $this->service()->describe(self::T, $followUp);
        $this->assertSame('organization', $described['type']);
        $this->assertSame('/module/crm/marketing/organizations/135', $described['url']);
        $this->assertSame('action', $described['kind'], 'a call to a customer is an action even though it opens the customer');
        $this->assertSame('action', $this->service()->describeMany(self::T, [$followUp])[$followUp]['kind']);
        $this->assertSame('ongoing', $this->service()->describeMany(self::T, [$task])[$task]['kind']);
    }

    public function test_a_person_cannot_complete_an_ongoing_responsibility_and_nothing_is_written(): void
    {
        $task = $this->ongoingTask();

        $result = app(TaskStatusWriter::class)->moveTo($task, 'COMPLETED', self::T, 35);

        $this->assertFalse($result['ok']);
        $this->assertSame('This is an ongoing responsibility. It ends when the organization has a different owner, or none.', $result['reason']);
        $this->assertSame('PENDING', DB::table('task')->where('id', $task)->value('status'), 'refused before the first write');
        $this->assertSame(0, DB::table('g2g_event')->count(), 'no event for a change that did not happen');
        $this->assertNotNull($this->service()->ongoingRefusal(self::T, $task, 'date'));
        $this->assertNotNull($this->service()->ongoingRefusal(self::T, $task, 'extension'));
        $this->assertNotNull($this->service()->ongoingRefusal(self::T, $task, 'project'));
        $this->assertNotNull($this->service()->ongoingRefusal(self::T, $task, 'delete'));
        $this->assertNull($this->service()->ongoingRefusal(7, $task, 'complete'), 'another organisation has no link to refuse');

        // Putting it on hold or back in progress is still a person's call.
        $this->assertTrue(app(TaskStatusWriter::class)->moveTo($task, 'ON HOLD', self::T, 35)['ok']);
    }

    public function test_an_ordinary_and_a_linked_action_task_are_completed_as_before(): void
    {
        $plain = DB::table('task')->insertGetId(['task_title' => 'Plain', 'sub_institute_id' => self::T, 'status' => 'PENDING', 'task_allocated_to' => 35]);
        $ticket = $this->ticket(['assigned_to' => 35]);
        $linked = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];
        $this->ongoingTask(); // the registry now knows an ongoing type; it must not touch other tasks

        $this->assertTrue(app(TaskStatusWriter::class)->moveTo($plain, 'COMPLETED', self::T, 35)['ok']);
        $this->assertTrue(app(TaskStatusWriter::class)->moveTo($linked, 'COMPLETED', self::T, 35)['ok']);
        $this->assertSame('Closed', DB::table('crm_tickets')->where('id', $ticket)->value('status'));
    }

    public function test_the_mirror_ends_an_ongoing_responsibility_and_reopens_the_same_task_without_the_human_side_effects(): void
    {
        $task = $this->ongoingTask();
        // The side effects that belong to a person finishing work must not run for a record's decision.
        $this->mock(TaskExecutionApprovalWorkflow::class, fn ($m) => $m->shouldNotReceive('openFor'));
        $this->mock(TaskEvidenceRecorder::class, function ($m) {
            $m->shouldNotReceive('afterCompleted');
            $m->shouldNotReceive('afterWithdrawn');
        });

        $this->service()->moveTaskStatus($task, 'COMPLETED', self::T, 35);
        $done = DB::table('task')->where('id', $task)->first();
        $this->assertSame('COMPLETED', $done->status);
        $this->assertSame('approved', $done->approve_status, 'nothing for a manager to review: it must not sit in "needs review" for ever');
        $this->assertNotNull($done->approved_on);

        $this->service()->moveTaskStatus($task, 'PENDING', self::T, 35);
        $open = DB::table('task')->where('id', $task)->first();
        $this->assertSame('PENDING', $open->status);
        $this->assertNull($open->approve_status, 'a reopened task keeps no approval');
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'task.reopened')->count(), 'a record that was reopened is not rework by the person');
        $this->assertSame(1, DB::table('task')->count());
    }

    public function test_a_person_completing_a_task_still_opens_the_approval_chain_and_the_evidence(): void
    {
        $plain = DB::table('task')->insertGetId(['task_title' => 'Plain', 'sub_institute_id' => self::T, 'status' => 'PENDING', 'task_allocated_to' => 35]);
        $this->mock(TaskExecutionApprovalWorkflow::class, fn ($m) => $m->shouldReceive('openFor')->once()->andReturn([]));
        $this->mock(TaskEvidenceRecorder::class, fn ($m) => $m->shouldReceive('afterCompleted')->once()->andReturnNull());

        app(TaskStatusWriter::class)->moveTo($plain, 'COMPLETED', self::T, 35);

        $this->assertNull(DB::table('task')->where('id', $plain)->value('approve_status'), 'a person finishing work still waits for review');
    }

    public function test_a_reopen_the_record_made_is_not_counted_as_work_sent_back_but_a_persons_is(): void
    {
        Schema::dropIfExists('task_status_history');
        Schema::dropIfExists('g2g_event_delivery');
        (include base_path('database/migrations/2026_08_10_160000_create_task_status_history.php'))->up();
        Schema::create('g2g_event_delivery', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('event_id');
            $t->string('consumer', 64);
            $t->string('status', 20)->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamp('completed_at')->nullable();
        });

        $ticket = $this->ticket(['assigned_to' => 35]);
        $linked = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];
        $plain = DB::table('task')->insertGetId(['task_title' => 'Plain', 'sub_institute_id' => self::T, 'status' => 'PENDING', 'task_allocated_to' => 35]);
        $writer = app(TaskStatusWriter::class);

        // The record closes and reopens (from_source) ...
        $this->service()->moveTaskStatus($linked, 'COMPLETED', self::T, 35);
        $this->service()->moveTaskStatus($linked, 'PENDING', self::T, 35);
        // ... and a person finishes a task and then it is sent back.
        $writer->moveTo($plain, 'COMPLETED', self::T, 35);
        $writer->moveTo($plain, 'IN-PROGRESS', self::T, 35);

        $projector = app(TaskStatusProjector::class);
        foreach (DB::table('g2g_event')->where('type', 'task.status_changed')->orderBy('id')->get() as $event) {
            // The delivery ledger row is pre-seeded: the projector's own first-insert (attempts + 1 inside an INSERT) is not what this test is about.
            DB::table('g2g_event_delivery')->insert(['event_id' => $event->id, 'consumer' => TaskStatusProjector::CONSUMER, 'status' => 'pending', 'attempts' => 0]);
            $projector->project($event);
        }

        $reopenOf = fn (int $task) => (int) DB::table('task_status_history')->where('task_id', $task)->sum('is_reopen');
        $this->assertSame(0, $reopenOf($linked), 'a ticket the customer reopened is not rework by the person');
        $this->assertSame(1, $reopenOf($plain), 'a finished task that a person sends back still is rework');
    }

    public function test_the_not_ongoing_filter_leaves_every_other_task_and_is_inert_when_the_switch_is_off(): void
    {
        $ongoing = $this->ongoingTask();
        $ticket = $this->ticket(['assigned_to' => 35]);
        $linked = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];
        $plain = DB::table('task')->insertGetId(['task_title' => 'Plain', 'sub_institute_id' => self::T, 'status' => 'PENDING', 'task_allocated_to' => 35]);

        $ids = fn () => DB::table('task as t')->whereRaw(LinkedTaskService::notOngoingSql('t'))->orderBy('t.id')->pluck('t.id')->map(fn ($i) => (int) $i)->all();
        $this->assertSame([$linked, $plain], $ids(), 'the responsibility is the only task left out');

        $query = DB::table('task as t');
        LinkedTaskService::whereNotOngoing($query, 't');
        $this->assertSame(2, $query->count());

        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();
        $this->assertSame('1 = 1', LinkedTaskService::notOngoingSql('t'), 'a host without task_links is untouched');
        $this->assertSame([$ongoing, $linked, $plain], $ids());
    }

    public function test_a_linked_task_is_shown_only_to_the_people_who_may_see_its_record_and_an_unlinked_one_to_everybody(): void
    {
        Schema::dropIfExists('tbluser');
        Schema::dropIfExists('task_management_project_tasks');
        Schema::create('tbluser', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedTinyInteger('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('task_management_project_tasks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('task_id');
        });
        // 35 works for manager 50; 36 works for 51; 37 is somebody else.
        foreach ([[35, 50], [36, 51], [37, null], [50, null], [51, null]] as [$id, $manager]) {
            DB::table('tbluser')->insert(['id' => $id, 'employee_id' => $manager, 'sub_institute_id' => self::T, 'status' => 1]);
        }

        $ticket = $this->ticket(['assigned_to' => 35]);
        $linked = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 40, ['title' => '[TT-1] Printer, +91 98765 43210'])['task_id']; // observer 40
        $plain = DB::table('task')->insertGetId(['task_title' => 'Plain', 'sub_institute_id' => self::T, 'status' => 'PENDING', 'task_allocated_to' => 35]);
        $private = $this->service()->ensure(self::T, '2025', 'ticket', $this->ticket(['ticket_no' => 'TT-2', 'assigned_to' => 35]), 35, 40, ['title' => 'Private one'])['task_id'];
        DB::table('task')->where('id', $private)->update(['visibility' => 'PRIVATE']);

        $seenBy = fn (int $viewer, bool $privileged = false) => DB::table('task as t')->whereRaw(LinkedTaskService::visibleToSql('t', $viewer, $privileged))->orderBy('t.id')->pluck('t.id')->map(fn ($i) => (int) $i)->all();

        $this->assertSame([$linked, $plain, $private], $seenBy(35), 'the assignee sees their own, private one included');
        $this->assertSame([$linked, $plain], $seenBy(40), 'the person who gave it sees it, not the private one');
        $this->assertSame([$linked, $plain], $seenBy(50), "the assignee's manager sees it, not the private one");
        $this->assertSame([$plain], $seenBy(37), 'a colleague sees the ordinary task and learns nothing of the linked ones');
        $this->assertSame([$plain], $seenBy(51), 'another manager');
        $this->assertSame([$linked, $plain, $private], $seenBy(37, true), 'a TASK_PRIVILEGED viewer sees everything');

        DB::table('task_management_project_tasks')->insert(['task_id' => $linked]);
        $this->assertSame([$linked, $plain], $seenBy(37), 'a task on a project is as visible as the project');

        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();
        $this->assertSame('1 = 1', LinkedTaskService::visibleToSql('t', 37, false));
    }

    public function test_an_ongoing_task_is_created_with_no_date_and_an_action_keeps_its_date_or_today(): void
    {
        $ongoing = $this->ongoingTask();
        config(['task_link_sources.lead' => ['label' => 'Lead']]);
        $lead = $this->service()->ensure(self::T, '2025', 'lead', 9, 35, 35, ['title' => 'Follow up lead', 'due_date' => null])['task_id'];
        $dated = $this->service()->ensure(self::T, '2025', 'lead', 10, 35, 35, ['title' => 'Other', 'due_date' => '2026-12-20'])['task_id'];

        $this->assertNull(DB::table('task')->where('id', $ongoing)->value('task_date'), 'a responsibility has no date, however it is created');
        $this->assertSame('2026-12-11', DB::table('task')->where('id', $lead)->value('task_date'), 'an action with no real date is due the assignment day + 3 days of grace (D12, owner 9 Dec)');

        // A support ticket is urgent: no grace. A different grace is one config value.
        $ticket = $this->service()->ensure(self::T, '2025', 'ticket', $this->ticket(), 35, 35, ['title' => 'T'])['task_id'];
        $this->assertSame('2026-12-08', DB::table('task')->where('id', $ticket)->value('task_date'), 'a ticket is due the day it is picked up');
        $this->assertSame([3, 0, 3], [LinkedTaskService::graceDays('lead'), LinkedTaskService::graceDays('ticket'), LinkedTaskService::graceDays(null)]);
        config(['task_links.grace_days' => 5]);
        $this->assertSame(5, LinkedTaskService::graceDays('lead'), 'one value changes it');
        $this->assertSame('2026-12-20', DB::table('task')->where('id', $dated)->value('task_date'));
    }

    public function test_a_private_event_makes_a_private_task_and_the_record_can_change_it_back(): void
    {
        $event = DB::table('task_management_calendar_events')->insertGetId(['sub_institute_id' => self::T, 'status' => 'Planned', 'linked_type' => 'LEAD', 'linked_id' => 9]);
        $task = $this->service()->ensure(self::T, '2025', 'calendar_event', $event, 35, 35, ['title' => 'Call', 'visibility' => 'PRIVATE'])['task_id'];
        $this->assertSame('PRIVATE', DB::table('task')->where('id', $task)->value('visibility'));

        $changed = $this->service()->syncFromSource(self::T, $task, 35, 35, ['visibility' => null]);

        $this->assertSame(['visibility'], $changed);
        $this->assertNull(DB::table('task')->where('id', $task)->value('visibility'));
        $this->assertSame([], $this->service()->syncFromSource(self::T, $task, 35, 35, ['visibility' => null]), 'nothing to change the second time');
    }

    public function test_the_school_year_of_a_responsibility_follows_the_year_when_asked_and_a_finished_task_keeps_its_finish_time(): void
    {
        $task = $this->ongoingTask();
        $this->assertSame(['syear'], $this->service()->syncFromSource(self::T, $task, 35, 35, ['restamp_syear' => '2026']));
        $this->assertSame('2026', DB::table('task')->where('id', $task)->value('SYEAR'));
        $this->assertSame([], $this->service()->syncFromSource(self::T, $task, 35, 35, ['restamp_syear' => '2026']));

        $ticket = $this->ticket(['assigned_to' => 35]);
        $done = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];
        $this->service()->moveTaskStatus($done, 'COMPLETED', self::T, 35);
        DB::table('task')->where('id', $done)->update(['updated_at' => '2026-11-01 10:00:00']);

        $this->assertSame(['title'], $this->service()->syncFromSource(self::T, $done, 35, 35, ['title' => '[TT-1] Printer, renamed']));
        $this->assertSame('2026-11-01 10:00:00', (string) DB::table('task')->where('id', $done)->value('updated_at'), 'a text change from the record is not a new completion');
    }

    public function test_a_claim_gets_a_live_task_when_the_old_one_was_deleted_but_the_mirror_never_brings_a_deleted_task_back(): void
    {
        $ticket = $this->ticket(['assigned_to' => 35]);
        $first = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];
        DB::table('task')->where('id', $first)->update(['deleted_at' => now()]);

        $mirror = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T']);
        $this->assertSame([$first, false], [$mirror['task_id'], $mirror['created']], 'the mirror respects a deleted task');

        $claim = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 36, 36, ['title' => 'T', 'revive' => true]);
        $this->assertTrue($claim['created']);
        $this->assertNotSame($first, $claim['task_id']);
        $this->assertSame(36, (int) DB::table('task')->where('id', $claim['task_id'])->value('task_allocated_to'));
        $this->assertSame(1, DB::table('task_links')->count(), 'one link, pointing at the live task');
    }

    public function test_the_old_activity_stream_changes_only_a_task_of_the_callers_organisation_that_is_theirs_and_cannot_complete_a_responsibility(): void
    {
        $controller = new \App\Http\Controllers\lms\lmsActivityStreamController();
        $write = new \ReflectionMethod($controller, 'writeStatus');
        $write->setAccessible(true);
        $call = fn (int $task, string $status, int $tenant, int $user) => $write->invoke($controller, $task, $status, ['status' => $status, 'updated_by' => $user, 'updated_at' => now()], $tenant, $user);

        $mine = DB::table('task')->insertGetId(['task_title' => 'Mine', 'sub_institute_id' => self::T, 'status' => 'PENDING', 'task_allocated_to' => 35, 'task_allocated' => 40]);
        $foreign = DB::table('task')->insertGetId(['task_title' => 'Other organisation', 'sub_institute_id' => 7, 'status' => 'PENDING', 'task_allocated_to' => 35]);
        $someoneElses = DB::table('task')->insertGetId(['task_title' => 'Theirs', 'sub_institute_id' => self::T, 'status' => 'PENDING', 'task_allocated_to' => 36, 'task_allocated' => 41]);
        $gone = DB::table('task')->insertGetId(['task_title' => 'Deleted', 'sub_institute_id' => self::T, 'status' => 'PENDING', 'task_allocated_to' => 35, 'deleted_at' => now()]);

        $this->assertFalse($call($foreign, 'COMPLETED', self::T, 35), 'another organisation\'s task id is not writable');
        $this->assertFalse($call($someoneElses, 'COMPLETED', self::T, 35), 'a task that is neither mine nor given by me is not writable');
        $this->assertFalse($call($gone, 'COMPLETED', self::T, 35));
        $this->assertFalse($call(999999, 'COMPLETED', self::T, 35));
        $this->assertSame(['PENDING', 'PENDING', 'PENDING'], DB::table('task')->whereIn('id', [$foreign, $someoneElses, $gone])->orderBy('id')->pluck('status')->all());

        $this->assertTrue($call($mine, 'IN-PROGRESS', self::T, 35));
        $this->assertSame('IN-PROGRESS', DB::table('task')->where('id', $mine)->value('status'));
        $this->assertTrue($call($mine, 'PENDING', self::T, 40), 'the person who gave it may too');

        // A ticket task moved here still tells its ticket, as every other status writer does.
        $ticket = $this->ticket(['assigned_to' => 35]);
        $linked = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 35, ['title' => 'T'])['task_id'];
        $this->assertTrue($call($linked, 'COMPLETED', self::T, 35));
        $this->assertSame('Closed', DB::table('crm_tickets')->where('id', $ticket)->value('status'));

        // An ongoing responsibility is never completed here.
        $ongoing = $this->ongoingTask(135, 35);
        $this->assertFalse($call($ongoing, 'COMPLETED', self::T, 35));
        $this->assertSame('PENDING', DB::table('task')->where('id', $ongoing)->value('status'));
    }

    public function test_task_for_source_reports_the_live_task_of_one_record_and_nothing_else(): void
    {
        // The route test (TicketTaskRouteTest) proves who may open it; this is the service on its own, as a privileged viewer (so no reporting-line tables are needed).
        Schema::dropIfExists('tbluser');
        Schema::create('tbluser', function (Blueprint $t) {
            $t->id();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        DB::table('tbluser')->insert(['id' => 35, 'first_name' => 'Asha', 'last_name' => 'Rao', 'sub_institute_id' => self::T]);
        DB::table('tbluser')->insert(['id' => 36, 'first_name' => 'Elsewhere', 'last_name' => 'Person', 'sub_institute_id' => 99]);
        $ticket = $this->ticket(['assigned_to' => 35]);
        $made = $this->service()->ensure(self::T, '2025', 'ticket', $ticket, 35, 40, ['title' => '[TT-1] Printer down', 'description' => 'It jams.', 'priority' => 'High', 'due_date' => '2026-12-29'])['task_id'];

        $task = $this->service()->taskForSource(self::T, 'ticket', $ticket, 9, true);
        $this->assertSame(['id' => $made, 'title' => '[TT-1] Printer down', 'status' => 'PENDING', 'priority' => 'High', 'due' => '2026-12-29', 'assignee' => 'Asha Rao', 'canOpen' => true], $task);
        $this->assertArrayNotHasKey('description', $task);

        $this->assertNull($this->service()->taskForSource(self::T, 'calendar_event', $ticket, 9, true), 'a ticket number is not an event number');
        $this->assertNull($this->service()->taskForSource(self::T, 'ticket', $ticket + 1, 9, true), 'no link');
        $this->assertNull($this->service()->taskForSource(7, 'ticket', $ticket, 9, true), 'another organisation');

        // A link row of this organisation that points at a task of ANOTHER one (a corrupt row) reports nothing: the task is not this organisation's to show.
        $misfiled = $this->ticket();
        $foreign = DB::table('task')->insertGetId(['task_title' => 'Another organisation\'s secret', 'sub_institute_id' => 7, 'status' => 'PENDING', 'task_allocated_to' => 36]);
        DB::table('task_links')->insert(['sub_institute_id' => self::T, 'task_id' => $foreign, 'source_type' => 'ticket', 'source_id' => $misfiled, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull($this->service()->taskForSource(self::T, 'ticket', $misfiled, 9, true));

        // The assignee of ANOTHER organisation (a corrupt row) is not named; a task with no assignee has none to name.
        DB::table('task')->where('id', $made)->update(['task_allocated_to' => 36]);
        $this->assertNull($this->service()->taskForSource(self::T, 'ticket', $ticket, 9, true)['assignee']);
        DB::table('task')->where('id', $made)->update(['task_allocated_to' => null, 'task_date' => null, 'task_type' => null, 'status' => null]);
        $bare = $this->service()->taskForSource(self::T, 'ticket', $ticket, 9, true);
        $this->assertSame([null, null, null, 'PENDING'], [$bare['assignee'], $bare['due'], $bare['priority'], $bare['status']]);

        DB::table('task')->where('id', $made)->update(['deleted_at' => now()]);
        $this->assertNull($this->service()->taskForSource(self::T, 'ticket', $ticket, 9, true), 'a deleted task is not reported');

        DB::table('task')->where('id', $made)->update(['deleted_at' => null]);
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();
        $this->assertNull($this->service()->taskForSource(self::T, 'ticket', $ticket, 9, true), 'the switch is off');
    }

    public function test_the_status_vocabulary_maps_both_ways(): void
    {
        $this->assertSame('COMPLETED', LinkedTaskService::ticketToTaskStatus('Closed'));
        $this->assertSame('ON HOLD', LinkedTaskService::ticketToTaskStatus('Wait For Response'));
        $this->assertSame('PENDING', LinkedTaskService::ticketToTaskStatus('Open'));
        $this->assertSame('PENDING', LinkedTaskService::ticketToTaskStatus('Something free typed'));
        $this->assertSame('Closed', LinkedTaskService::taskToTicketStatus('COMPLETED'));
        $this->assertSame('Open', LinkedTaskService::taskToTicketStatus('IN-PROGRESS'));
        $this->assertSame('Wait For Response', LinkedTaskService::taskToTicketStatus('ON HOLD'));
    }
}
