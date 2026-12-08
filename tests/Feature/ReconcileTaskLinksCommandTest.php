<?php

namespace Tests\Feature;

use App\Services\TaskManagement\LinkedTaskService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `tasks:reconcile-links` (CONTRACT C8): the read-only report of where a linked task and its record disagree.
 *
 * What must hold: it finds each kind of disagreement and ONLY those (an agreeing pair is never listed), it never writes, it is quiet and successful while linked tasks are off,
 * and `--fail-on-drift` turns a disagreement into a failing exit status so a deploy script can stop on it.
 */
class ReconcileTaskLinksCommandTest extends TestCase
{
    private const T = 6;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 09:00:00');
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();

        foreach (['task_links', 'task', 'crm_leads', 'crm_tickets', 'task_management_calendar_events', 'academic_year'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('task', function (Blueprint $t) {
            $t->id();
            $t->string('task_title')->nullable();
            $t->date('task_date')->nullable();
            $t->date('planned_start_date')->nullable();
            $t->string('status', 50)->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('SYEAR', 10)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('crm_leads', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->string('lead_status')->nullable();
            $t->unsignedTinyInteger('converted')->default(0);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('crm_tickets', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->string('status', 30)->default('Open');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('task_management_calendar_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('status', 20)->default('Planned');
            $t->string('linked_type', 40)->nullable();
            $t->unsignedBigInteger('linked_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('academic_year', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 10);
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        (include base_path('database/migrations/2027_01_10_094000_create_task_links_table.php'))->up();
        (include base_path('database/migrations/2027_01_10_094100_add_source_completed_at_to_task_links.php'))->up();

        DB::table('academic_year')->insert(['sub_institute_id' => self::T, 'syear' => '2026', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31']);

        // A small registry of its own: this test is about the report, not about what the real registry contains.
        config(['task_link_sources' => [
            'lead' => ['label' => 'Lead', 'table' => 'crm_leads', 'assignee' => 'assigned_to', 'deleted' => 'deleted_at', 'open' => "converted = 0 AND (lead_status IS NULL OR lead_status <> 'Lost Lead')"],
            'ticket' => ['label' => 'Support ticket', 'table' => 'crm_tickets', 'assignee' => 'assigned_to', 'deleted' => 'deleted_at', 'kind' => 'ticket', 'mode' => 'follow', 'open' => "status <> 'Closed'"],
            'calendar_event' => ['label' => 'Calendar event', 'table' => 'task_management_calendar_events', 'assignee' => 'owner_id', 'deleted' => 'deleted_at', 'kind' => 'event', 'mode' => 'follow', 'open' => "status = 'Planned'"],
            'organization' => ['label' => 'Organization', 'nature' => 'ongoing', 'table' => 'crm_leads', 'assignee' => 'assigned_to', 'deleted' => 'deleted_at'],
        ]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        LinkedTaskService::forgetTableCache();
        parent::tearDown();
    }

    private function pair(string $type, int $source, array $task = [], array $link = []): int
    {
        $id = (int) DB::table('task')->insertGetId($task + ['task_title' => "{$type} {$source}", 'status' => 'PENDING', 'task_allocated_to' => 35, 'sub_institute_id' => self::T, 'SYEAR' => '2026']);
        DB::table('task_links')->insert($link + ['sub_institute_id' => self::T, 'task_id' => $id, 'source_type' => $type, 'source_id' => $source, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** @return array<string,int> check => rows */
    private function report(array $options = []): array
    {
        Artisan::call('tasks:reconcile-links', $options + ['--json' => true]);
        $json = json_decode(Artisan::output(), true);

        return array_column($json['checks'], 'count', 'check');
    }

    public function test_pairs_that_agree_are_never_listed(): void
    {
        $lead = DB::table('crm_leads')->insertGetId(['sub_institute_id' => self::T, 'assigned_to' => 35]);
        $this->pair('lead', $lead);
        $ticket = DB::table('crm_tickets')->insertGetId(['sub_institute_id' => self::T, 'assigned_to' => 35, 'status' => 'Wait For Response']);
        $this->pair('ticket', $ticket, ['status' => 'ON HOLD']);
        $event = DB::table('task_management_calendar_events')->insertGetId(['sub_institute_id' => self::T, 'owner_id' => 35, 'status' => 'Held', 'linked_type' => 'LEAD', 'linked_id' => 9]);
        $this->pair('calendar_event', $event, ['status' => 'COMPLETED']);
        $org = DB::table('crm_leads')->insertGetId(['sub_institute_id' => self::T, 'assigned_to' => 35]);
        $this->pair('organization', $org, ['task_date' => null]);

        $report = $this->report();

        $this->assertSame(0, array_sum(array_diff_key($report, ['link_task_deleted' => 1])), json_encode($report));
        Artisan::call('tasks:reconcile-links', ['--fail-on-drift' => true]);
        $this->assertStringContainsString('No drift', Artisan::output());
    }

    public function test_each_kind_of_disagreement_is_found_and_nothing_is_written(): void
    {
        // record_gone: the lead was deleted, the task is open
        $gone = DB::table('crm_leads')->insertGetId(['sub_institute_id' => self::T, 'assigned_to' => 35, 'deleted_at' => now()]);
        $this->pair('lead', $gone);
        // closed_open_task: the lead is lost, the task is open
        $lost = DB::table('crm_leads')->insertGetId(['sub_institute_id' => self::T, 'assigned_to' => 35, 'lead_status' => 'Lost Lead']);
        $this->pair('lead', $lost);
        // reopened_done_task: the lead is open again, the mirror completed the task and never reopened it
        $back = DB::table('crm_leads')->insertGetId(['sub_institute_id' => self::T, 'assigned_to' => 35]);
        $this->pair('lead', $back, ['status' => 'COMPLETED'], ['source_completed_at' => now()]);
        // ...but a PERSON who finished their own task while the lead is still open is never reported
        $mine = DB::table('crm_leads')->insertGetId(['sub_institute_id' => self::T, 'assigned_to' => 35]);
        $this->pair('lead', $mine, ['status' => 'COMPLETED']);
        // assignee: the lead moved to 36, the task is still 35
        $moved = DB::table('crm_leads')->insertGetId(['sub_institute_id' => self::T, 'assigned_to' => 36]);
        $this->pair('lead', $moved);
        // ticket_status: closed ticket, open task
        $closed = DB::table('crm_tickets')->insertGetId(['sub_institute_id' => self::T, 'assigned_to' => 35, 'status' => 'Closed']);
        $this->pair('ticket', $closed);
        // event_status: held event, open task; planned event, done task
        $held = DB::table('task_management_calendar_events')->insertGetId(['sub_institute_id' => self::T, 'owner_id' => 35, 'status' => 'Held', 'linked_type' => 'LEAD', 'linked_id' => 9]);
        $this->pair('calendar_event', $held);
        $planned = DB::table('task_management_calendar_events')->insertGetId(['sub_institute_id' => self::T, 'owner_id' => 35, 'status' => 'Planned', 'linked_type' => 'LEAD', 'linked_id' => 9]);
        $this->pair('calendar_event', $planned, ['status' => 'COMPLETED']);
        // ongoing_dated and ongoing_year
        $org = DB::table('crm_leads')->insertGetId(['sub_institute_id' => self::T, 'assigned_to' => 35]);
        $this->pair('organization', $org, ['task_date' => '2026-12-20', 'SYEAR' => '2025']);
        // link_task_deleted: informational
        $dismissed = DB::table('crm_leads')->insertGetId(['sub_institute_id' => self::T, 'assigned_to' => 35]);
        $this->pair('lead', $dismissed, ['deleted_at' => now()]);

        $snapshot = fn () => json_encode([DB::table('task')->orderBy('id')->get(), DB::table('task_links')->orderBy('id')->get(), DB::table('crm_tickets')->get()]);
        $before = $snapshot();
        $report = $this->report();

        $this->assertSame(1, $report['record_gone']);
        $this->assertSame(1, $report['closed_open_task']);
        $this->assertSame(1, $report['reopened_done_task']);
        $this->assertSame(1, $report['assignee'], 'only the moved lead');
        $this->assertSame(1, $report['ticket_status']);
        $this->assertSame(2, $report['event_status']);
        $this->assertSame(1, $report['ongoing_dated']);
        $this->assertSame(1, $report['ongoing_year']);
        $this->assertSame(1, $report['link_task_deleted']);
        $this->assertSame($before, $snapshot(), 'a report writes nothing');
    }

    public function test_it_can_be_limited_to_an_organisation_and_fails_a_deploy_only_when_asked(): void
    {
        $lost = DB::table('crm_leads')->insertGetId(['sub_institute_id' => self::T, 'assigned_to' => 35, 'lead_status' => 'Lost Lead']);
        $this->pair('lead', $lost);

        $this->assertSame(1, $this->report(['--tenant' => self::T])['closed_open_task']);
        $this->assertSame(0, $this->report(['--tenant' => 99])['closed_open_task'] ?? 0, 'another organisation has none');

        $this->assertSame(0, Artisan::call('tasks:reconcile-links'));
        $this->assertSame(1, Artisan::call('tasks:reconcile-links', ['--fail-on-drift' => true]));
        $this->assertSame(0, Artisan::call('tasks:reconcile-links', ['--fail-on-drift' => true, '--tenant' => 99]));
    }

    public function test_with_linked_tasks_off_it_says_so_and_does_nothing(): void
    {
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();

        $this->assertSame(0, Artisan::call('tasks:reconcile-links', ['--fail-on-drift' => true]));
        $this->assertStringContainsString('not switched on', Artisan::output());
    }
}
