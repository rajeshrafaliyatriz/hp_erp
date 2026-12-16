<?php

namespace Tests\Feature\SupportProjects;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * WP-A1 / DT-27: the contract the Gantt must match. `PUT /api/task-management/workspace/{id}/schedule` as the Task Calendar's drag uses it TODAY, written against the route BEFORE it
 * was refactored into TaskScheduleService and kept green after: a request with neither `expected` nor `via` is the old route, byte for byte.
 *
 * The payloads are the four the real browser sent on 15 Dec 2026 (Docs/support-projects/00-PROGRESS.md SP-28, Asia/Kolkata, front end -> back end -> dev database):
 *   1. a due-only task dragged 18 -> 22 Dec:                      {"due_date":"2026-12-22"}                                         (ONLY the due date is sent)
 *   2. a task with start 16 and due 18 dragged +7 days:           {"planned_start_date":"2026-12-23","due_date":"2026-12-25"}
 *   3. a timed task dragged in the month grid:                    {"due_date":"2026-12-21","time_start":"10:00","time_end":"11:00"}  (the time is echoed back unchanged)
 *   4. the right-edge resize of the multi-day task, two cells:    {"planned_start_date":"2026-12-23","due_date":"2026-12-27"}        (both dates, start unchanged)
 *
 * Each test reads the STORED row (task_date, planned_start_date, the times, updated_by, updated_at) and the stored event, not only the HTTP answer. The event is the one part that is
 * deliberately before-only today (SP-27: `before` carries the old due date and a text of the old window; there is no `after`): that is pinned too, because the Gantt's own
 * requests add an `after` and a `via`, and a request without them must still leave exactly this behind.
 */
class ScheduleRouteCharacterisationTest extends TestCase
{
    use SupportProjectsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    private function schedule(int $taskId, int $as, array $body)
    {
        return $this->api('PUT', "task-management/workspace/{$taskId}/schedule", $as, $body);
    }

    public function test_a_due_only_task_dragged_to_another_day_sends_only_the_due_date_and_changes_only_that(): void
    {
        $id = $this->task(['task_date' => '2026-12-18', 'planned_start_date' => null, 'status' => 'IN-PROGRESS', 'task_title' => 'Import people']);

        $response = $this->schedule($id, $this->ann, ['due_date' => '2026-12-22']);

        $response->assertOk()->assertExactJson([
            'status' => 1,
            'message' => 'Schedule updated.',
            'data' => ['schedule' => [
                'task_id' => (string) $id, 'planned_start_date' => null, 'due_date' => '2026-12-22', 'time_start' => null, 'time_end' => null,
                'estimated_hours' => null, 'actual_hours' => null, 'remaining_hours' => null,
            ]],
        ]);

        $row = $this->taskRow($id);
        $this->assertSame('2026-12-22', $row->task_date);
        $this->assertNull($row->planned_start_date, 'a due-only task stays due-only: no start is invented');
        $this->assertNull($row->time_start);
        $this->assertNull($row->time_end);
        $this->assertSame($this->ann, (int) $row->updated_by, 'the person who moved it');
        $this->assertSame('2026-12-16 09:00:00', (string) $row->updated_at, 'updated_at is now');
        // Nothing else of the task moved.
        $this->assertSame('Import people', $row->task_title);
        $this->assertSame('IN-PROGRESS', $row->status);
        $this->assertSame($this->ann, (int) $row->task_allocated_to);
        $this->assertSame($this->dan, (int) $row->task_allocated);
    }

    public function test_one_event_is_recorded_with_the_old_date_and_nothing_about_the_new_one(): void
    {
        $id = $this->task(['task_date' => '2026-12-18', 'planned_start_date' => null]);

        $this->schedule($id, $this->ann, ['due_date' => '2026-12-22'])->assertOk();

        $events = $this->eventsOf($id);
        $this->assertCount(1, $events, 'exactly one task.schedule_updated event');
        $this->assertSame($this->ann, $events[0]['actor_id']);
        $this->assertSame($this->T, $events[0]['sub_institute_id']);
        $this->assertSame([
            'event' => 'schedule_updated',
            'before' => [
                'status' => null, 'task_allocated_to' => null, 'task_date' => '2026-12-18', 'approve_status' => null,
                'detail' => 'planned_start -, due 2026-12-18, estimated -h',
            ],
        ], $events[0]['payload'], 'before-only: SP-27. The new value is not in the event of the old route');
    }

    public function test_a_task_with_a_start_and_a_due_date_dragged_by_seven_days_sends_both_and_stores_both(): void
    {
        $id = $this->task(['planned_start_date' => '2026-12-16', 'task_date' => '2026-12-18']);

        $this->schedule($id, $this->ann, ['planned_start_date' => '2026-12-23', 'due_date' => '2026-12-25'])->assertOk()->assertJsonPath('data.schedule.planned_start_date', '2026-12-23')
            ->assertJsonPath('data.schedule.due_date', '2026-12-25');

        $row = $this->taskRow($id);
        $this->assertSame('2026-12-23', $row->planned_start_date);
        $this->assertSame('2026-12-25', $row->task_date);

        $events = $this->eventsOf($id);
        $this->assertCount(1, $events);
        $this->assertSame('planned_start 2026-12-16, due 2026-12-18, estimated -h', $events[0]['payload']['before']['detail'], 'the old window, as text');
        $this->assertSame('2026-12-18', $events[0]['payload']['before']['task_date']);
        $this->assertArrayNotHasKey('after', $events[0]['payload']);
    }

    public function test_a_timed_task_dragged_to_another_day_keeps_its_time_of_day_when_the_time_is_echoed(): void
    {
        $id = $this->task(['task_date' => '2026-12-18', 'time_start' => '10:00', 'time_end' => '11:00']);

        $this->schedule($id, $this->ann, ['due_date' => '2026-12-21', 'time_start' => '10:00', 'time_end' => '11:00'])->assertOk()
            ->assertJsonPath('data.schedule.due_date', '2026-12-21')
            ->assertJsonPath('data.schedule.time_start', '10:00')
            ->assertJsonPath('data.schedule.time_end', '11:00');

        $row = $this->taskRow($id);
        $this->assertSame('2026-12-21', $row->task_date);
        $this->assertSame('10:00', $row->time_start);
        $this->assertSame('11:00', $row->time_end);
        $this->assertNull($row->planned_start_date);
    }

    public function test_a_date_only_move_never_touches_a_time_of_day_it_did_not_send(): void
    {
        $id = $this->task(['task_date' => '2026-12-18', 'time_start' => '10:00', 'time_end' => '11:00']);

        $this->schedule($id, $this->ann, ['due_date' => '2026-12-19'])->assertOk();

        $row = $this->taskRow($id);
        $this->assertSame('2026-12-19', $row->task_date);
        $this->assertSame('10:00', $row->time_start, 'a key that is absent keeps its value');
        $this->assertSame('11:00', $row->time_end);
    }

    public function test_resizing_the_end_of_a_multi_day_task_sends_both_dates_with_the_start_unchanged(): void
    {
        $id = $this->task(['planned_start_date' => '2026-12-23', 'task_date' => '2026-12-25']);

        $this->schedule($id, $this->ann, ['planned_start_date' => '2026-12-23', 'due_date' => '2026-12-27'])->assertOk();

        $row = $this->taskRow($id);
        $this->assertSame('2026-12-23', $row->planned_start_date, 'the start did not move');
        $this->assertSame('2026-12-27', $row->task_date);
        $events = $this->eventsOf($id);
        $this->assertCount(1, $events);
        $this->assertSame('planned_start 2026-12-23, due 2026-12-25, estimated -h', $events[0]['payload']['before']['detail']);
    }

    public function test_a_due_date_before_the_start_sent_in_the_same_request_is_refused_with_the_validators_sentence_and_nothing_is_written(): void
    {
        $id = $this->task(['planned_start_date' => '2026-12-16', 'task_date' => '2026-12-18']);

        $response = $this->schedule($id, $this->ann, ['planned_start_date' => '2026-12-25', 'due_date' => '2026-12-20']);

        $response->assertStatus(422)->assertJsonPath('status', 0);
        $this->assertSame('The due date field must be a date after or equal to planned start date.', $response->json('message'));
        $this->assertNotNull($response->json('errors.due_date'));

        $row = $this->taskRow($id);
        $this->assertSame('2026-12-16', $row->planned_start_date);
        $this->assertSame('2026-12-18', $row->task_date);
        $this->assertSame([], $this->eventsOf($id), 'a refusal leaves no event');
    }

    public function test_estimated_and_remaining_hours_are_written_and_the_date_is_left_alone(): void
    {
        $id = $this->task(['task_date' => '2026-12-18']);

        $this->schedule($id, $this->ann, ['estimated_hours' => 6.5, 'remaining_hours' => 2])->assertOk()
            ->assertJsonPath('data.schedule.estimated_hours', 6.5)
            ->assertJsonPath('data.schedule.remaining_hours', 2);

        $row = $this->taskRow($id);
        $this->assertSame('2026-12-18', $row->task_date);
        $this->assertEquals(6.5, (float) $row->estimated_hours);
        $this->assertEquals(2.0, (float) $row->remaining_hours);
    }

    public function test_a_move_carries_the_reminder_of_that_task_to_the_new_day(): void
    {
        $id = $this->task(['task_date' => '2026-12-18']);
        $reminder = DB::table('task_management_calendar_reminders')->insertGetId([
            'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'entry_type' => 'TASK', 'entry_id' => $id, 'user_id' => $this->ann, 'minutes_before' => 60,
            'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('task_management_calendar_reminder_deliveries')->insert(['reminder_id' => $reminder, 'fire_at' => '2026-12-17 22:59:59', 'status' => 'pending', 'created_at' => now()]);

        $this->schedule($id, $this->ann, ['due_date' => '2026-12-22'])->assertOk();

        $delivery = DB::table('task_management_calendar_reminder_deliveries')->where('reminder_id', $reminder)->first();
        $this->assertSame('2026-12-22 22:59:59', $delivery->fire_at, 'one hour before the end of the NEW due day (22 Dec), not the old one (18 Dec)');
        $this->assertSame(1, DB::table('task_management_calendar_reminder_deliveries')->where('reminder_id', $reminder)->count(), 'the pending delivery is replaced, not added to');
    }

    public function test_a_person_who_is_not_the_assignee_the_giver_or_the_creator_is_refused_with_todays_sentence(): void
    {
        $id = $this->task(['task_date' => '2026-12-18']);

        $response = $this->schedule($id, $this->bob, ['due_date' => '2026-12-30']);

        $response->assertStatus(403)->assertExactJson(['status' => 0, 'message' => 'You can change a task only if it is yours, you gave it, or you created it.']);
        $this->assertSame('2026-12-18', $this->taskRow($id)->task_date);
        $this->assertSame([], $this->eventsOf($id));
    }

    public function test_the_person_who_gave_the_task_and_a_privileged_person_may_move_it(): void
    {
        $id = $this->task(['task_date' => '2026-12-18']);

        $this->schedule($id, $this->dan, ['due_date' => '2026-12-19'])->assertOk();
        $this->assertSame('2026-12-19', $this->taskRow($id)->task_date);
        $this->assertSame($this->dan, (int) $this->taskRow($id)->updated_by);

        $this->schedule($id, $this->admin, ['due_date' => '2026-12-20'])->assertOk();
        $this->assertSame('2026-12-20', $this->taskRow($id)->task_date);
        $this->assertSame($this->admin, (int) $this->taskRow($id)->updated_by);
    }

    public function test_another_organisations_task_is_not_found_and_a_deleted_task_is_not_found(): void
    {
        $theirs = $this->task(['sub_institute_id' => $this->OTHER_T, 'task_date' => '2026-12-18']);
        $deleted = $this->task(['task_date' => '2026-12-18', 'deleted_at' => now()]);

        $this->schedule($theirs, $this->admin, ['due_date' => '2026-12-30'])->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'Task not found.']);
        $this->schedule($deleted, $this->admin, ['due_date' => '2026-12-30'])->assertStatus(404);
        $this->assertSame('2026-12-18', $this->taskRow($theirs)->task_date, 'the other organisation\'s row did not move');
        $this->assertSame('2026-12-18', $this->taskRow($deleted)->task_date);
    }

    public function test_the_route_needs_a_token_and_a_school_year(): void
    {
        $id = $this->task();

        $this->json('PUT', "/api/task-management/workspace/{$id}/schedule?syear=2025", ['due_date' => '2026-12-30'])->assertStatus(401);
        $this->withHeaders($this->as($this->ann))->json('PUT', "/api/task-management/workspace/{$id}/schedule", ['due_date' => '2026-12-30'])
            ->assertStatus(422)->assertExactJson(['status' => 0, 'message' => 'syear is required.']);
        $this->assertSame('2026-12-18', $this->taskRow($id)->task_date);
    }

    public function test_a_request_may_carry_no_dates_at_all_and_the_task_is_stamped_as_touched(): void
    {
        $id = $this->task(['task_date' => '2026-12-18', 'planned_start_date' => '2026-12-16']);

        $this->schedule($id, $this->ann, [])->assertOk()->assertJsonPath('data.schedule.due_date', '2026-12-18');

        $row = $this->taskRow($id);
        $this->assertSame('2026-12-18', $row->task_date);
        $this->assertSame('2026-12-16', $row->planned_start_date);
        $this->assertSame($this->ann, (int) $row->updated_by);
    }

    public function test_an_ongoing_responsibility_has_no_date_and_the_route_says_so_before_writing_anything(): void
    {
        config(['task_links.enabled' => true, 'task_link_sources.organization.nature' => 'ongoing']);
        \App\Services\TaskManagement\LinkedTaskService::forgetTableCache();
        $id = $this->task(['task_date' => null, 'planned_start_date' => null]);
        $this->link($id, 'organization');

        $this->schedule($id, $this->ann, ['due_date' => '2026-12-30'])->assertStatus(422)
            ->assertExactJson(['status' => 0, 'message' => 'This is an ongoing responsibility, so it has no due date.']);
        $this->schedule($id, $this->ann, ['planned_start_date' => '2026-12-30'])->assertStatus(422);
        $this->assertNull($this->taskRow($id)->task_date);
        $this->assertNull($this->taskRow($id)->planned_start_date);
        $this->assertSame([], $this->eventsOf($id));
    }

    public function test_a_date_that_belongs_to_a_calendar_event_cannot_be_moved_here_and_says_where_to_move_it(): void
    {
        config(['task_links.enabled' => true]);
        \App\Services\TaskManagement\LinkedTaskService::forgetTableCache();
        $id = $this->task(['task_date' => '2026-12-18']);
        $this->link($id, 'calendar_event', 4001);

        $response = $this->schedule($id, $this->ann, ['due_date' => '2026-12-30']);

        $response->assertStatus(422);
        $this->assertStringStartsWith('The date of this task comes from', (string) $response->json('message'));
        $this->assertStringContainsString('Change it there, and the task follows.', (string) $response->json('message'));
        $this->assertSame('2026-12-18', $this->taskRow($id)->task_date);
        $this->assertSame([], $this->eventsOf($id));
    }

    public function test_the_same_due_date_sent_again_for_a_calendar_event_task_is_not_a_change_and_passes(): void
    {
        config(['task_links.enabled' => true]);
        \App\Services\TaskManagement\LinkedTaskService::forgetTableCache();
        $id = $this->task(['task_date' => '2026-12-18']);
        $this->link($id, 'calendar_event', 4002);

        $this->schedule($id, $this->ann, ['due_date' => '2026-12-18'])->assertOk();
        $this->assertSame('2026-12-18', $this->taskRow($id)->task_date);
    }

    public function test_a_ticket_task_may_be_moved_because_the_task_owns_its_date(): void
    {
        config(['task_links.enabled' => true]);
        \App\Services\TaskManagement\LinkedTaskService::forgetTableCache();
        $id = $this->task(['task_date' => '2026-12-18', 'task_title' => '[TKT-0001] Cannot log in']);
        $this->link($id, 'ticket', 9001);

        $this->schedule($id, $this->ann, ['due_date' => '2026-12-24'])->assertOk();

        $this->assertSame('2026-12-24', $this->taskRow($id)->task_date);
    }
}
