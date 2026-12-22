<?php

namespace Tests\Feature;

use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Task Calendar feed (GET /task-management/calendar) and the organization owner's ONGOING responsibility (Docs/task-integration/CONTRACT.md C9, C10.1, C10.2; audit AU1 A13, A14, A33,
 * AU2 R12).
 *
 * What must hold, through the real routes with real tokens:
 *  - the response keeps its day entries and gains a top-level `ongoing` list of { id, title, status, assignee_id, assignee_name, source }, with the visibility of a task entry (the owner,
 *    their manager, a person who was shared the calendar, a privileged viewer; a PRIVATE one only the owner and a privileged viewer);
 *  - a responsibility is never in a day cell, even with a stray date, and the .ics export leaves it out;
 *  - a task entry says where it came from (`source`, with its `kind`);
 *  - an event is left out of the feed only when its task would really be drawn for this viewer: the Dashboard hides a linked task from a person who is neither its assignee, its giver,
 *    the assignee's manager, on its project nor privileged, so the feed must not drop the event for the sake of a task that person cannot see;
 *  - with linked tasks off the feed is what it always was.
 */
class CalendarFeedOngoingTest extends TestCase
{
    use TaskReadersWorld;

    private const RANGE = 'from=2026-12-01&to=2026-12-31';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReadersWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownReadersWorld();
        parent::tearDown();
    }

    private function feed(int $as, string $extra = '')
    {
        return $this->api('GET', 'calendar?' . self::RANGE . $extra, $as)->assertOk();
    }

    /** @return list<string> "KIND:id" of the day entries */
    private function kinds($response): array
    {
        return array_map(fn ($e) => $e['kind'] . ':' . $e['id'], $response->json('data.entries'));
    }

    private function share(int $owner, int $viewer): void
    {
        DB::table('task_management_calendar_shares')->insert(['sub_institute_id' => $this->T, 'owner_user_id' => $owner, 'viewer_user_id' => $viewer, 'created_by' => $owner, 'created_at' => now(), 'updated_at' => now()]);
    }

    // ── the ongoing list ─────────────────────────────────────────────────────────

    public function test_the_response_keeps_its_entries_and_gains_an_ongoing_list_of_the_agreed_shape(): void
    {
        $ongoing = $this->ongoingTask();
        $plain = $this->task(['task_date' => '2026-12-10']);

        $body = $this->feed($this->ann)->json('data');

        $this->assertSame(["TASK:{$plain}"], array_map(fn ($e) => $e['kind'] . ':' . $e['id'], $body['entries']));
        $this->assertCount(1, $body['ongoing']);
        $row = $body['ongoing'][0];
        $this->assertSame(['id', 'title', 'status', 'assignee_id', 'assignee_name', 'source'], array_keys($row));
        $this->assertSame((string) $ongoing, $row['id']);
        $this->assertSame('Manage account: ABC Industries', $row['title']);
        $this->assertSame('PENDING', $row['status']);
        $this->assertSame((string) $this->ann, $row['assignee_id']);
        $this->assertSame('Ann Assignee', $row['assignee_name']);
        $this->assertSame('ongoing', $row['source']['kind']);
        $this->assertSame('organization', $row['source']['type']);
    }

    public function test_the_assignee_is_a_person_of_this_organisation_or_nobody(): void
    {
        // The number of the assignee belongs to somebody in ANOTHER organisation: their name must not appear on this organisation's calendar.
        $this->ongoingTask(['task_allocated_to' => $this->olive]);

        $row = $this->feed($this->admin)->json('data.ongoing.0');

        $this->assertSame((string) $this->olive, $row['assignee_id']);
        $this->assertNull($row['assignee_name']);
    }

    public function test_a_responsibility_is_never_placed_in_a_day_even_with_a_stray_date(): void
    {
        $stray = $this->ongoingTask(['task_date' => '2026-12-10', 'planned_start_date' => '2026-12-09']);

        $response = $this->feed($this->admin);

        $this->assertSame([], $this->kinds($response), 'no day cell, so it is never counted as scheduled');
        $this->assertSame([(string) $stray], array_column($response->json('data.ongoing'), 'id'), 'it is in the list beside the grid');
    }

    public function test_an_ended_responsibility_and_another_organisations_are_not_listed(): void
    {
        $this->ongoingTask(['status' => 'COMPLETED']);
        $other = $this->task(['sub_institute_id' => $this->OTHER_T, 'task_allocated_to' => $this->olive, 'task_title' => 'Manage account: Elsewhere', 'task_date' => null]);
        $this->link($other, 'organization', null, $this->OTHER_T);

        $this->assertSame([], $this->feed($this->admin)->json('data.ongoing'));
    }

    public function test_the_ongoing_list_follows_the_visibility_of_a_task_entry(): void
    {
        $ongoing = $this->ongoingTask();
        $this->share($this->ann, $this->bob);
        $ids = fn (int $viewer) => array_column($this->feed($viewer)->json('data.ongoing'), 'id');

        $this->assertSame([(string) $ongoing], $ids($this->ann), 'the owner');
        $this->assertSame([(string) $ongoing], $ids($this->cat), "the owner's manager");
        $this->assertSame([(string) $ongoing], $ids($this->bob), 'a person who was shared the calendar');
        $this->assertSame([(string) $ongoing], $ids($this->admin), 'a privileged viewer');
        $this->assertSame([], $ids($this->dan), 'the person who gave it is not in the calendar rules, as for every task entry');
        $this->assertSame([], $this->feed($this->olive)->json('data.ongoing'), 'another organisation');
    }

    public function test_a_stranger_does_not_see_a_responsibility(): void
    {
        $this->ongoingTask();

        $this->assertSame([], $this->feed($this->bob)->json('data.ongoing'));
    }

    public function test_a_private_responsibility_is_hidden_from_everybody_but_its_owner_and_a_privileged_viewer(): void
    {
        $private = $this->ongoingTask(['visibility' => 'PRIVATE']);
        $this->share($this->ann, $this->bob);
        $ids = fn (int $viewer) => array_column($this->feed($viewer)->json('data.ongoing'), 'id');

        $this->assertSame([(string) $private], $ids($this->ann));
        $this->assertSame([(string) $private], $ids($this->admin));
        $this->assertSame([], $ids($this->cat), 'not even the manager');
        $this->assertSame([], $ids($this->bob), 'not even a person it was shared with');
    }

    public function test_the_ics_export_leaves_a_responsibility_out(): void
    {
        $this->ongoingTask(['task_date' => '2026-12-10', 'task_title' => 'Manage account: ABC Industries']);
        $this->task(['task_date' => '2026-12-11', 'task_title' => 'Order cables']);

        $ics = $this->api('GET', 'calendar/export.ics?' . self::RANGE, $this->admin)->assertOk()->getContent();

        $this->assertStringContainsString('SUMMARY:Order cables', $ics);
        $this->assertStringNotContainsString('Manage account', $ics, 'it has no date, so there is nothing to put in a calendar file');
    }

    // ── what a task entry says about where it came from ──────────────────────────

    public function test_a_task_entry_carries_source_with_its_kind(): void
    {
        $lead = $this->crmTask('lead', ['task_date' => '2026-12-10']);
        $plain = $this->task(['task_date' => '2026-12-11']);

        $entries = collect($this->feed($this->admin)->json('data.entries'))->keyBy('id');

        $this->assertSame('action', $entries[(string) $lead]['source']['kind']);
        $this->assertSame('lead', $entries[(string) $lead]['source']['type']);
        $this->assertNull($entries[(string) $plain]['source'], 'a task made by hand has none');
    }

    // ── an event is left out only when its task is really drawn ──────────────────

    /** A CRM follow-up of Ann's and the task the mirror made for it, on the 10th. @return array{0:int,1:int} event id, task id */
    private function followUpWithTask(): array
    {
        $event = (int) DB::table('task_management_calendar_events')->insertGetId([
            'sub_institute_id' => $this->T, 'syear' => '2025', 'title' => 'Demo call', 'start_at' => '2026-12-10 10:00:00', 'end_at' => '2026-12-10 11:00:00', 'all_day' => 0,
            'status' => 'Planned', 'visibility' => 'PUBLIC', 'owner_id' => $this->ann, 'linked_type' => 'LEAD', 'linked_id' => 1,
        ]);
        $task = $this->task(['task_title' => 'Demo call', 'task_date' => '2026-12-10', 'task_allocated' => $this->dan, 'created_by' => $this->dan]);
        $this->link($task, 'calendar_event', $event);

        return [$event, $task];
    }

    public function test_an_event_whose_task_the_dashboard_would_hide_from_the_viewer_stays_on_the_calendar(): void
    {
        [$event, $task] = $this->followUpWithTask();
        $this->share($this->ann, $this->bob);

        $asBob = $this->kinds($this->feed($this->bob));
        $this->assertContains("EVENT:{$event}", $asBob, 'Bob may see Ann\'s calendar but not her linked task on the Dashboard: dropping the event would make the call vanish for him');

        // The people who can see the task keep the single drawing: the task, not the event on top of it.
        foreach ([$this->ann => 'the assignee', $this->cat => 'the manager', $this->admin => 'a privileged viewer'] as $viewer => $who) {
            $kinds = $this->kinds($this->feed($viewer));
            $this->assertContains("TASK:{$task}", $kinds, "{$who} sees the task");
            $this->assertNotContains("EVENT:{$event}", $kinds, "{$who} does not see the event on top of it");
        }
    }

    public function test_r12_known_gap_the_feed_drops_an_event_for_a_task_the_grids_scope_does_not_draw(): void
    {
        // AU2 R12. The grid draws TASKS from GET /workspace with the scope chosen on screen and takes only events from this feed. The feed drops an event when its task would be drawn
        // BY THE FEED (the viewer sees the owner through a report or a share). A manager on "My Department" whose report sits in another department: the feed drops the event,
        // the grid's scope does not draw the task. This test pins the facts; the fix needs the front end (draw the feed's TASK entries, or send the scope to this endpoint).
        [$event, $task] = $this->followUpWithTask();
        DB::table('tbluser')->where('id', $this->cat)->update(['department_id' => 10]);
        DB::table('tbluser')->where('id', $this->ann)->update(['department_id' => 20]);
        $window = 'from=2026-12-01&to=2026-12-31';

        $grid = $this->api('GET', "workspace?scope=department&{$window}", $this->cat)->assertOk();
        $this->assertNotContains((string) $task, $this->ids($grid), 'the grid, on the department scope, does not draw the report\'s task');
        $this->assertContains((string) $task, $this->ids($this->api('GET', "workspace?scope=team&{$window}", $this->cat)), 'on the team scope it does');

        $feed = $this->kinds($this->feed($this->cat));
        $this->assertNotContains("EVENT:{$event}", $feed, 'the feed drops the event');
        $this->assertContains("TASK:{$task}", $feed, 'because it does carry the task (which the screen throws away)');
    }

    // ── the switch ───────────────────────────────────────────────────────────────

    public function test_with_linked_tasks_off_the_feed_is_what_it_always_was(): void
    {
        $stray = $this->ongoingTask(['task_date' => '2026-12-10']);
        [$event, $task] = $this->followUpWithTask();
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();

        $response = $this->feed($this->admin);

        $this->assertSame([], $response->json('data.ongoing'));
        $this->assertEqualsCanonicalizing(["TASK:{$stray}", "TASK:{$task}", "EVENT:{$event}"], $this->kinds($response), 'a task is a task, and an event is not dropped');
        $this->assertNull(collect($response->json('data.entries'))->firstWhere('id', (string) $stray)['source']);
    }
}
