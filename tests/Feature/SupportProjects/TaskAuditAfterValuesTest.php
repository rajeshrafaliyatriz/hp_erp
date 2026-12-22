<?php

namespace Tests\Feature\SupportProjects;

use App\Services\Events\TaskStatusProjector;
use App\Services\TaskManagement\TaskAuditService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * WP-A10 / CONTRACT D5, D11: the audit trail of a schedule move records WHAT IT BECAME, not only what it was (SP-27: the event was before-only), who it came from (`via`) and which batch.
 *
 * Every consumer of the event payload that exists today must keep working: the status projector reads `after.status` / `after.approve_status` of the status events, the old schedule event
 * is read by its `before.task_date`, and the Activity feed lists the event by name. So the additions are ONLY added when a caller passes them: an event that passes none is byte for byte what it
 * was, and a status event never gains a `planned_start_date` it never had.
 */
class TaskAuditAfterValuesTest extends TestCase
{
    use SupportProjectsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    private function audit(): TaskAuditService
    {
        return app(TaskAuditService::class);
    }

    public function test_a_schedule_event_with_after_values_records_both_dates_before_and_after_and_where_it_came_from(): void
    {
        $id = $this->task();

        $this->audit()->taskChanged($id, 'schedule_updated', [
            'sub_institute_id' => $this->T, 'task_date' => '2026-12-18', 'planned_start_date' => '2026-12-16', 'detail' => 'planned_start 2026-12-16, due 2026-12-18, estimated -h, via gantt, batch b-1',
        ], $this->ann, ['task_date' => '2026-12-25', 'planned_start_date' => '2026-12-23', 'via' => 'gantt', 'batch_id' => 'b-1']);

        $payload = $this->eventsOf($id)[0]['payload'];
        $this->assertSame('2026-12-18', $payload['before']['task_date']);
        $this->assertSame('2026-12-16', $payload['before']['planned_start_date']);
        $this->assertSame(['status' => null, 'approve_status' => null, 'task_date' => '2026-12-25', 'planned_start_date' => '2026-12-23'], $payload['after']);
        $this->assertSame('gantt', $payload['via']);
        $this->assertSame('b-1', $payload['batch_id']);
        $this->assertSame('schedule_updated', $payload['event']);
    }

    public function test_an_event_that_passes_none_of_the_additions_is_what_it_always_was(): void
    {
        $id = $this->task();

        $this->audit()->taskChanged($id, 'comment_added', ['sub_institute_id' => $this->T, 'detail' => 'hello'], $this->ann);
        $this->audit()->taskChanged($id, 'status_changed', ['sub_institute_id' => $this->T, 'status' => 'PENDING', 'task_date' => '2026-12-18'], $this->ann, ['status' => 'COMPLETED', 'approve_status' => 'pending', 'task_date' => '2026-12-18']);

        $plain = $this->eventsOf($id, 'task.comment_added')[0]['payload'];
        $this->assertSame(['event', 'before'], array_keys($plain), 'no after, no via, no batch');
        $this->assertSame(['status', 'task_allocated_to', 'task_date', 'approve_status', 'detail'], array_keys($plain['before']), 'no planned_start_date in the before either');

        $status = $this->eventsOf($id, 'task.status_changed')[0]['payload'];
        $this->assertSame(['event', 'before', 'after'], array_keys($status));
        $this->assertSame(['status', 'approve_status', 'task_date'], array_keys($status['after']), 'a status event never gains a planned_start_date it never had');
        $this->assertSame('COMPLETED', $status['after']['status']);
    }

    public function test_the_status_projector_still_reads_the_status_events_it_was_written_for(): void
    {
        DB::statement('CREATE TABLE IF NOT EXISTS task_status_history (id INTEGER PRIMARY KEY AUTOINCREMENT, event_id INTEGER, sub_institute_id INTEGER, task_id INTEGER, from_status TEXT, to_status TEXT, from_approve_status TEXT, to_approve_status TEXT, from_terminal INTEGER, to_active INTEGER, is_reopen INTEGER, actor_id INTEGER, occurred_at TEXT)');
        DB::statement('CREATE TABLE IF NOT EXISTS g2g_event_delivery (id INTEGER PRIMARY KEY AUTOINCREMENT, event_id INTEGER, consumer TEXT, status TEXT, attempts INTEGER DEFAULT 0, completed_at TEXT)');
        $id = $this->task();
        $this->audit()->taskChanged($id, 'status_changed', ['sub_institute_id' => $this->T, 'status' => 'COMPLETED', 'approve_status' => 'approved'], $this->ann, ['status' => 'IN-PROGRESS', 'approve_status' => null, 'task_date' => '2026-12-18']);
        $event = DB::table('g2g_event')->where('type', 'task.status_changed')->first();
        // The projector's own bookkeeping row (its insert path uses `attempts + 1`, which sqlite cannot evaluate on a row that is not there yet).
        DB::table('g2g_event_delivery')->insert(['event_id' => $event->id, 'consumer' => TaskStatusProjector::CONSUMER, 'status' => 'pending', 'attempts' => 0]);

        app(TaskStatusProjector::class)->project($event);

        $row = DB::table('task_status_history')->where('task_id', $id)->first();
        $this->assertSame(['COMPLETED', 'IN-PROGRESS', 1], [$row->from_status, $row->to_status, (int) $row->is_reopen], 'a reopen is still detected from before.status and after.status');
        DB::statement('DROP TABLE task_status_history');
        DB::statement('DROP TABLE g2g_event_delivery');
    }

    public function test_the_real_route_records_the_new_dates_the_start_and_the_via_and_the_activity_feed_lists_the_event(): void
    {
        $id = $this->task(['task_date' => '2026-12-18', 'planned_start_date' => '2026-12-16']);

        $this->api('PUT', "task-management/workspace/{$id}/schedule", $this->ann, ['planned_start_date' => '2026-12-21', 'due_date' => '2026-12-23', 'via' => 'gantt'])->assertOk();

        $payload = $this->eventsOf($id)[0]['payload'];
        $this->assertSame(['2026-12-16', '2026-12-18'], [$payload['before']['planned_start_date'], $payload['before']['task_date']]);
        $this->assertSame(['2026-12-21', '2026-12-23'], [$payload['after']['planned_start_date'], $payload['after']['task_date']]);
        $this->assertSame('gantt', $payload['via']);
        $this->assertSame('planned_start 2026-12-16, due 2026-12-18, estimated -h, via gantt', $payload['before']['detail'], 'the old reader of `detail` still finds its text, with the source after it');

        $feed = $this->api('GET', "task-management/workspace/{$id}/activity", $this->ann)->assertOk()->json('data.activity');
        $this->assertContains('schedule_updated', array_column($feed, 'type'));
    }

    public function test_the_old_reader_of_before_task_date_finds_the_old_due_date_in_old_and_new_events_alike(): void
    {
        $old = $this->task(['task_date' => '2026-12-18']);
        $new = $this->task(['task_date' => '2026-12-18']);

        $this->api('PUT', "task-management/workspace/{$old}/schedule", $this->ann, ['due_date' => '2026-12-20'])->assertOk();
        $this->api('PUT', "task-management/workspace/{$new}/schedule", $this->ann, ['due_date' => '2026-12-20', 'via' => 'gantt'])->assertOk();

        // BackfillExtensionDates (and anything like it) reads payload.before.task_date.
        foreach ([$old, $new] as $id) {
            $this->assertSame('2026-12-18', $this->eventsOf($id)[0]['payload']['before']['task_date'], "task {$id}");
        }
    }
}
