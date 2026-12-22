<?php

namespace Tests\Feature\ProjectManagement;

use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SupportProjects\SpliceWorld;
use Tests\TestCase;

/**
 * Project Management merge, Track A, 3.4: `include=events`. The calendar events linked to a project in scope (the project itself, a workstream of it, a task filed in it or a ticket linked to
 * it) are rows `event:<id>`: dates only, `lock {reason: event}`, never movable, parent = the project (or the workstream) row. They are read by the Calendar's rules, and an event whose own task
 * (`task_links` source calendar_event) is drawn in the same answer is not drawn twice.
 */
class GanttEventsTest extends TestCase
{
    use SpliceWorld;

    private int $project;
    private int $workstream = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSpliceWorld();
        $this->project = $this->project(['name' => 'Rollout']);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    private function feed(int $as, array $query = []): array
    {
        $response = $this->api('GET', 'task-management/gantt', $as, $query + ['project_id' => $this->project, 'include' => 'events']);
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->json('data');
    }

    /** @return list<string> */
    private function keys(array $feed): array
    {
        return array_column($feed['rows'], 'key');
    }

    /** @param array<string,mixed> $over */
    private function event(string $title, ?string $type, ?int $linkedId, array $over = []): int
    {
        return (int) DB::table('task_management_calendar_events')->insertGetId($over + [
            'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'title' => $title, 'start_at' => '2026-12-18 10:00:00', 'end_at' => '2026-12-18 11:00:00', 'all_day' => 0,
            'status' => 'Planned', 'visibility' => 'PUBLIC', 'owner_id' => $this->ann, 'linked_type' => $type, 'linked_id' => $linkedId, 'created_by' => $this->ann, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function filed(array $task = [], ?int $workstream = null): int
    {
        $id = $this->task($task);
        $this->fileTask($this->project, $id, $workstream);

        return $id;
    }

    private function useLinkedTasks(): void
    {
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
    }

    public function test_an_event_is_a_locked_dates_only_row_under_the_project_or_the_workstream_it_is_linked_to(): void
    {
        $this->workstream = $this->workstream($this->project, 'Build');
        $kickoff = $this->event('Kick-off', 'PROJECT', $this->project);
        $demo = $this->event('Demo', 'WORKSTREAM', $this->workstream, ['start_at' => '2026-12-20 00:00:00', 'end_at' => '2026-12-22 23:59:00', 'all_day' => 1]);

        $feed = $this->feed($this->admin);
        $by = array_column($feed['rows'], null, 'key');

        $this->assertSame(["project:{$this->project}", "workstream:{$this->workstream}", "event:{$demo}", "event:{$kickoff}"], $this->keys($feed), 'the workstream\'s own events under it, the project\'s after the rest');
        $e = $by["event:{$kickoff}"];
        $this->assertSame('event', $e['order']);
        $this->assertSame('event', $e['kind']);
        $this->assertSame("project:{$this->project}", $e['parent']);
        $this->assertSame((string) $kickoff, $e['id']);
        $this->assertSame('Kick-off', $e['title']);
        $this->assertSame(['2026-12-18', '2026-12-18'], [$e['start'], $e['due']], 'dates, not date-times');
        $this->assertTrue($e['has_time']);
        $this->assertSame(['reason' => 'event'], $e['lock']);
        $this->assertSame(['move' => false, 'edit' => false, 'link' => false], $e['can']);
        $this->assertSame(['event'], $e['types']);
        $this->assertSame(['id' => (string) $this->ann, 'name' => 'Ann Assignee'], $e['assignee']);
        $this->assertSame("workstream:{$this->workstream}", $by["event:{$demo}"]['parent']);
        $this->assertSame(['2026-12-20', '2026-12-22'], [$by["event:{$demo}"]['start'], $by["event:{$demo}"]['due']]);
        $this->assertFalse($by["event:{$demo}"]['has_time'], 'an all-day event has no hour');
        $this->assertSame(range(0, 3), array_column($feed['rows'], 'position'));
    }

    public function test_an_event_linked_to_a_task_or_a_ticket_of_the_project_is_drawn_under_the_project_and_one_that_is_linked_to_nothing_of_it_is_not(): void
    {
        $task = $this->filed(['task_title' => 'A task']);
        $ticket = $this->ticket();
        DB::table('task_management_project_tickets')->insert(['sub_institute_id' => $this->T, 'project_id' => $this->project, 'ticket_id' => $ticket, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);
        $otherProject = $this->project(['name' => 'Other']);
        $otherTask = $this->task(['task_title' => 'Task of the other project']);
        $this->fileTask($otherProject, $otherTask);
        $otherTicket = $this->ticket();

        $onTask = $this->event('Review of the task', 'TASK', $task);
        $onTicket = $this->event('Call about the ticket', 'TICKET', $ticket);
        $this->event('Review of the other task', 'TASK', $otherTask);
        $this->event('Call about the other ticket', 'TICKET', $otherTicket);
        $this->event('Event of the other project', 'PROJECT', $otherProject);
        $this->event('Event of no record', null, null);
        $this->event('Event of a lead', 'LEAD', 1);
        $this->event('Event of another organisation', 'PROJECT', $this->project, ['sub_institute_id' => $this->OTHER_T]);
        $this->event('Event of another year', 'PROJECT', $this->project, ['syear' => '2024']);
        $this->event('Deleted event', 'PROJECT', $this->project, ['deleted_at' => now()]);

        $feed = $this->feed($this->admin);

        $this->assertEqualsCanonicalizing(["project:{$this->project}", "task:{$task}", "event:{$onTask}", "event:{$onTicket}"], $this->keys($feed));
        $this->assertSame("project:{$this->project}", array_column($feed['rows'], null, 'key')["event:{$onTicket}"]['parent']);
    }

    public function test_the_window_keeps_an_event_that_overlaps_it_and_drops_the_ones_outside(): void
    {
        $before = $this->event('Before', 'PROJECT', $this->project, ['start_at' => '2026-11-01 09:00:00', 'end_at' => '2026-11-02 09:00:00']);
        $enters = $this->event('Enters', 'PROJECT', $this->project, ['start_at' => '2026-11-30 09:00:00', 'end_at' => '2026-12-02 09:00:00']);
        $inside = $this->event('Inside', 'PROJECT', $this->project);
        $leaves = $this->event('Leaves', 'PROJECT', $this->project, ['start_at' => '2026-12-30 09:00:00', 'end_at' => '2027-01-05 09:00:00']);
        $after = $this->event('After', 'PROJECT', $this->project, ['start_at' => '2027-01-06 09:00:00', 'end_at' => '2027-01-07 09:00:00']);

        $window = $this->feed($this->admin, ['from' => '2026-12-01', 'to' => '2026-12-31']);
        $this->assertEqualsCanonicalizing(["project:{$this->project}", "event:{$enters}", "event:{$inside}", "event:{$leaves}"], $this->keys($window));

        // Without a window (a named project, nothing else asked) every event of the project is drawn; with all_visible the default window of 30 days back and 120 ahead applies.
        $all = $this->feed($this->admin);
        $this->assertEqualsCanonicalizing(["project:{$this->project}", "event:{$before}", "event:{$enters}", "event:{$inside}", "event:{$leaves}", "event:{$after}"], $this->keys($all));
        $this->event('Far away', 'PROJECT', $this->project, ['start_at' => '2027-09-01 09:00:00', 'end_at' => '2027-09-01 10:00:00']);
        $visible = $this->api('GET', 'task-management/gantt', $this->admin, ['all_visible' => 1, 'include' => 'events'])->json('data');
        $this->assertCount(4, array_filter($visible['rows'], fn ($r) => $r['kind'] === 'event'), 'the one of 1 Nov and the one of September are outside the default window of 16 Nov to 15 Apr');
        $this->assertSame(['from' => '2026-11-16', 'to' => '2027-04-15'], $visible['meta']['range']);
    }

    public function test_events_are_read_by_the_calendars_rules(): void
    {
        $annsPublic = $this->event('Ann public', 'PROJECT', $this->project);
        $annsPrivate = $this->event('Ann private', 'PROJECT', $this->project, ['visibility' => 'PRIVATE']);
        $bobsPublic = $this->event('Bob public', 'PROJECT', $this->project, ['owner_id' => $this->bob]);

        // A person sees the events of her own calendar, the calendars of the people who report to her and the calendars shared with her, never another's PRIVATE one.
        $this->assertEqualsCanonicalizing(["event:{$annsPublic}", "event:{$annsPrivate}"], array_values(array_filter($this->keys($this->feed($this->ann)), fn ($k) => str_starts_with($k, 'event:'))));
        $this->assertSame(["event:{$bobsPublic}"], array_values(array_filter($this->keys($this->feed($this->bob)), fn ($k) => str_starts_with($k, 'event:'))), 'Bob sees his own and nothing of Ann\'s');
        $this->assertSame(["event:{$annsPublic}"], array_values(array_filter($this->keys($this->feed($this->cat)), fn ($k) => str_starts_with($k, 'event:'))), 'Cat manages Ann: her public events, not her private one');
        $this->shareCalendarWithEveryone($this->ann);
        $this->assertEqualsCanonicalizing(["event:{$annsPublic}", "event:{$bobsPublic}"], array_values(array_filter($this->keys($this->feed($this->bob)), fn ($k) => str_starts_with($k, 'event:'))), 'a shared calendar: the public events, never the private one');
        // The privileged tier reads every calendar (the Calendar's own rule).
        $this->assertCount(3, array_filter($this->keys($this->feed($this->admin)), fn ($k) => str_starts_with($k, 'event:')));
    }

    public function test_an_event_whose_task_is_drawn_is_drawn_once_as_the_task_and_stays_when_its_task_is_not_on_the_timeline(): void
    {
        $this->useLinkedTasks();
        $event = $this->event('Follow-up call', 'PROJECT', $this->project);
        $task = $this->filed(['task_title' => 'Follow-up call (task)']);
        $this->link($task, LinkedTaskService::EVENT, $event);
        $alone = $this->event('Plain meeting', 'PROJECT', $this->project);

        $feed = $this->feed($this->admin);
        $by = array_column($feed['rows'], null, 'key');

        $this->assertEqualsCanonicalizing(["project:{$this->project}", "task:{$task}", "event:{$alone}"], $this->keys($feed), 'the event of the task is not a second row');
        $this->assertNotNull($by["task:{$task}"]['source'], 'the task keeps its badge: where it came from');
        $this->assertContains('event', $by["task:{$task}"]['types'] ?? [], 'a task that stands for an event has the event lens (only when the unified timeline was asked for: it was)');

        // The task is filtered out of THIS answer (it is completed, the filter asks for pending work): the event stays, so it never vanishes without its task taking its place.
        DB::table('task')->where('id', $task)->update(['status' => 'COMPLETED']);
        $filtered = $this->feed($this->admin, ['status' => 'PENDING']);
        $this->assertContains("event:{$event}", $this->keys($filtered));
        $this->assertNotContains("task:{$task}", $this->keys($filtered));
    }

    public function test_an_unfiled_task_of_an_event_also_hides_the_event(): void
    {
        $this->useLinkedTasks();
        $event = $this->event('Follow-up', 'PROJECT', $this->project);
        $task = $this->task(['task_title' => 'Follow-up (task)']);
        $this->link($task, LinkedTaskService::EVENT, $event);

        // Ann's task: Ada names her to see it (without a person named, an unfiled task is shown only to the people it is assigned to, given by or made by).
        $feed = $this->feed($this->admin, ['include' => 'events,unfiled', 'all_visible' => 1, 'project_id' => $this->project, 'assignee_id' => $this->ann]);

        $this->assertNotContains("event:{$event}", $this->keys($feed));
        $this->assertContains("task:{$task}", $this->keys($feed), 'drawn once, under its person');
        $this->assertSame(['event'], array_values(array_diff(array_column($feed['rows'], null, 'key')["task:{$task}"]['types'], ['personal', 'assigned'])), 'and it carries the event lens');
    }

    public function test_events_are_only_drawn_when_they_are_asked_for(): void
    {
        $this->event('Kick-off', 'PROJECT', $this->project);

        $this->assertSame(["project:{$this->project}"], $this->keys($this->feed($this->admin, ['include' => 'tickets,milestones,dependencies'])));
        $this->assertSame(["project:{$this->project}"], $this->keys($this->feed($this->admin, ['include' => 'none'])));
        $legacy = $this->api('GET', 'task-management/gantt', $this->admin, ['project_id' => $this->project])->json('data');
        $this->assertSame(["project:{$this->project}"], array_column($legacy['rows'], 'key'));
        $this->assertArrayNotHasKey('scope', $legacy['meta'], 'a call that asks for none of the unified parts is answered as it always was');
    }

    public function test_the_filters_apply_to_events_where_they_have_a_meaning(): void
    {
        $annsEvent = $this->event('Ann event', 'PROJECT', $this->project);
        $bobsEvent = $this->event('Bob event', 'PROJECT', $this->project, ['owner_id' => $this->bob]);
        $done = $this->event('Done event', 'PROJECT', $this->project, ['status' => 'Completed']);
        $this->workstream = $this->workstream($this->project, 'Build');
        $inWs = $this->event('Workstream event', 'WORKSTREAM', $this->workstream);
        $keys = fn (array $q) => array_values(array_filter($this->keys($this->feed($this->admin, $q)), fn ($k) => str_starts_with($k, 'event:')));

        $this->assertEqualsCanonicalizing(["event:{$bobsEvent}"], $keys(['assignee_id' => $this->bob]), 'a person: the owner');
        $this->assertEqualsCanonicalizing(["event:{$done}"], $keys(['status' => 'COMPLETED']), 'a status: Completed is completed, everything else is waiting');
        $this->assertEqualsCanonicalizing(["event:{$annsEvent}", "event:{$bobsEvent}", "event:{$inWs}"], $keys(['status' => 'PENDING']));
        $this->assertSame(["event:{$inWs}"], $keys(['workstream_id' => $this->workstream]), 'a workstream: only what hangs on it');
        $this->assertSame([], $keys(['types' => ['project']]), 'a lens that is not the event lens leaves the events out');
        $this->assertCount(4, $keys(['types' => ['event']]));
        $dept = DB::table('hrms_departments')->insertGetId(['department' => 'Dept One', 'sub_institute_id' => $this->T]);
        DB::table('tbluser')->where('id', $this->bob)->update(['department_id' => $dept]);
        $this->assertSame(["event:{$bobsEvent}"], $keys(['department_id' => $dept]), 'a department: the owner\'s');
    }
}
