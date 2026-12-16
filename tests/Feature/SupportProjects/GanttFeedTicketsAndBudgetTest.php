<?php

namespace Tests\Feature\SupportProjects;

use App\Services\TaskManagement\GanttFeedService;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\SupportProjects;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * WP-A8: tickets on the Gantt (CONTRACT D3) and the QUERY BUDGET (D7).
 *
 * A ticket is a ROW. When it has a task that is alive and that the viewer may see, the task's bar is drawn on the ticket's row; that task is never a row of its own, is not filed in the
 * project and is not counted in its progress. The text of a ticket is shown only to a person who may read tickets. The feed answers with the same number of queries for 40 tasks as for 400.
 */
class GanttFeedTicketsAndBudgetTest extends TestCase
{
    use SupportProjectsWorld;

    private int $org;
    private int $support;
    private int $viewer;       // runs the project; reads tickets
    private int $profileSeq = 97500;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);
        $this->org = $this->org();
        $this->viewer = $this->userWith(['view'], ['view'], 'Reader');
        $this->support = $this->project(['name' => 'Rollout', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'created_by' => $this->viewer, 'manager_id' => $this->viewer]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    private function userWith(array $projectVerbs, array $ticketVerbs, string $name): int
    {
        $profile = ++$this->profileSeq;
        DB::table('tbluserprofilemaster')->insert(['id' => $profile, 'name' => 'Plain ' . $profile, 'role_key' => $this->plainRoleKey(), 'sub_institute_id' => $this->T]);
        if ($projectVerbs !== []) {
            $this->grantMenu($profile, SupportProjects::MENU_LINK, $projectVerbs);
        }
        if ($ticketVerbs !== []) {
            $this->grantMenu($profile, SupportProjects::TICKETS_LINK, $ticketVerbs);
        }

        return $this->person($name, 'T' . $profile, $profile, $this->T);
    }

    private function feed(int $as, array $query = []): array
    {
        $response = $this->api('GET', 'task-management/gantt', $as, $query + ['project_id' => $this->support]);
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->json('data');
    }

    private function linkTicket(array $ticket = []): int
    {
        $id = $this->ticket($ticket + ['organization_id' => $this->org]);
        DB::table('task_management_project_tickets')->insert(['sub_institute_id' => $this->T, 'project_id' => $this->support, 'ticket_id' => $id, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    // ── tickets ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_ticket_is_a_row_under_its_project_with_its_state_and_no_bar_until_it_has_a_task(): void
    {
        $ticket = $this->linkTicket(['title' => 'Branch switch says the delegate record is inconsistent', 'status' => 'Open', 'priority' => 'High', 'assigned_to' => $this->ann]);

        $feed = $this->feed($this->viewer);

        $this->assertSame(["project:{$this->support}", "ticket:{$ticket}"], array_column($feed['rows'], 'key'));
        $row = $feed['rows'][1];
        $this->assertSame(['ticket', 'ticket', 'project:' . $this->support], [$row['order'], $row['kind'], $row['parent']]);
        $this->assertSame('Branch switch says the delegate record is inconsistent', $row['title']);
        $this->assertSame('TKT-0001', $row['ticket_no']);
        $this->assertSame(['Open', 'High'], [$row['status'], $row['priority']]);
        $this->assertSame(['id' => (string) $this->ann, 'name' => 'Ann Assignee'], $row['assignee']);
        $this->assertFalse($row['has_task']);
        $this->assertNull($row['task']);
        $this->assertNull($row['start']);
        $this->assertNull($row['due']);
        $this->assertFalse($row['redacted']);
        $this->assertSame([], $feed['unscheduled'], 'a ticket row is not an unscheduled TASK');
    }

    public function test_with_linked_tasks_on_a_ticket_with_a_task_gets_its_bar_and_the_task_is_not_a_row_nor_counted(): void
    {
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
        $with = $this->linkTicket(['title' => 'Has a task', 'assigned_to' => $this->ann]);
        $without = $this->linkTicket(['title' => 'Has none']);
        $taskId = app(LinkedTaskService::class)->ensure($this->T, $this->YEAR, LinkedTaskService::TICKET, $with, $this->ann, $this->ann, ['title' => '[TKT-0001] Has a task', 'due_date' => '2026-12-22'])['task_id'];
        DB::table('task')->where('id', $taskId)->update(['planned_start_date' => '2026-12-19', 'time_start' => '10:00']);

        $asAssignee = $this->feed($this->assigneeWhoCanRead());
        $rows = array_column($asAssignee['rows'], null, 'key');

        $this->assertTrue($rows["ticket:{$with}"]['has_task']);
        $this->assertSame((string) $taskId, $rows["ticket:{$with}"]['task']['id']);
        $this->assertSame(['2026-12-19', '2026-12-22'], [$rows["ticket:{$with}"]['task']['start'], $rows["ticket:{$with}"]['task']['due']]);
        $this->assertSame(['2026-12-19', '2026-12-22'], [$rows["ticket:{$with}"]['start'], $rows["ticket:{$with}"]['due']], 'the ticket\'s row takes the dates of its task');
        $this->assertTrue($rows["ticket:{$with}"]['task']['has_time']);
        $this->assertSame(['planned_start_date' => '2026-12-19', 'due_date' => '2026-12-22'], $rows["ticket:{$with}"]['task']['version'], 'the task bar carries its own version, so it can be moved like any other');
        $this->assertFalse($rows["ticket:{$without}"]['has_task']);
        $this->assertNotContains("task:{$taskId}", array_keys($rows), 'the ticket\'s task is NOT a task row: it hangs on the ticket');
        $this->assertSame(0, DB::table('task_management_project_tasks')->count(), 'and it is not filed in the project');
        $this->assertSame(0, $rows["project:{$this->support}"]['counts']['tasks'], 'nor counted in the project\'s tasks');
        $this->assertTrue($asAssignee['meta']['task_links_enabled']);
    }

    private function assigneeWhoCanRead(): int
    {
        // Ann herself holds the right to read the project and the tickets in this test, and is the assignee of the ticket's task.
        $profile = ++$this->profileSeq;
        DB::table('tbluserprofilemaster')->insert(['id' => $profile, 'name' => 'Plain ' . $profile, 'role_key' => $this->plainRoleKey(), 'sub_institute_id' => $this->T]);
        $this->grantMenu($profile, SupportProjects::MENU_LINK, ['view']);
        $this->grantMenu($profile, SupportProjects::TICKETS_LINK, ['view']);
        DB::table('tbluser')->where('id', $this->ann)->update(['user_profile_id' => $profile]);

        return $this->ann;
    }

    public function test_the_ticket_task_is_drawn_only_to_a_person_who_may_see_that_task(): void
    {
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
        $ticket = $this->linkTicket(['title' => 'Has a task', 'assigned_to' => $this->ann]);
        $taskId = app(LinkedTaskService::class)->ensure($this->T, $this->YEAR, LinkedTaskService::TICKET, $ticket, $this->ann, $this->ann, ['title' => '[TKT-0001] Has a task', 'due_date' => '2026-12-22'])['task_id'];

        $byViewer = array_column($this->feed($this->viewer)['rows'], null, 'key');   // runs the project, is not the task's person: the rule of every task reader hides it
        $this->assertTrue($byViewer["ticket:{$ticket}"]['redacted'] === false);
        $this->assertFalse($byViewer["ticket:{$ticket}"]['has_task'], 'a linked task is private to its people: the project\'s manager does not get it by reading the project');
        $this->assertNull($byViewer["ticket:{$ticket}"]['task']);
        $this->assertNull($byViewer["ticket:{$ticket}"]['due']);

        $byAdmin = array_column($this->feed($this->admin)['rows'], null, 'key');
        $this->assertTrue($byAdmin["ticket:{$ticket}"]['has_task'], 'a privileged person');
        $this->assertSame((string) $taskId, $byAdmin["ticket:{$ticket}"]['task']['id']);

        DB::table('task')->where('id', $taskId)->update(['deleted_at' => now()]);
        $this->assertFalse(array_column($this->feed($this->admin)['rows'], null, 'key')["ticket:{$ticket}"]['has_task'], 'a deleted task is no task');
    }

    public function test_a_person_who_may_not_read_tickets_sees_that_a_ticket_is_there_and_not_what_it_says(): void
    {
        $this->linkTicket(['title' => 'Branch switch says the delegate record is inconsistent', 'status' => 'Open', 'organization_id' => $this->org]);
        $blind = $this->userWith(['view'], [], 'Blind');
        $this->addMember($this->support, $blind);

        $feed = $this->feed($blind);

        $row = $feed['rows'][1];
        $this->assertSame('ticket', $row['kind']);
        $this->assertTrue($row['redacted']);
        $this->assertNull($row['title']);
        $this->assertNull($row['ticket_no']);
        $this->assertNull($row['organization']);
        $this->assertSame('Open', $row['status']);
        $this->assertStringNotContainsString('delegate', json_encode($feed));
        $this->assertStringNotContainsString('TKT-0001', json_encode($feed));
    }

    public function test_a_closed_ticket_is_done_a_deleted_one_is_gone_and_the_tickets_can_be_left_out(): void
    {
        $closed = $this->linkTicket(['status' => 'Closed']);
        $gone = $this->linkTicket(['title' => 'Deleted']);
        DB::table('crm_tickets')->where('id', $gone)->update(['deleted_at' => now()]);

        $rows = array_column($this->feed($this->viewer)['rows'], null, 'key');

        $this->assertSame(100, $rows["ticket:{$closed}"]['progress']);
        $this->assertArrayNotHasKey("ticket:{$gone}", $rows);
        $this->assertSame(["project:{$this->support}"], array_column($this->feed($this->viewer, ['include' => 'milestones'])['rows'], 'key'), 'include= without tickets: no ticket rows');
    }

    // ── the budget ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{queries:int, feed:array<string,mixed>} the number of queries one build costs (the HTTP wrapper's token check excluded) */
    private function measure(int $as, array $filters): array
    {
        // The steady state of a running host: what the host has (its schema, whether linked tasks are on) is already known; it is asked once a minute, not on every request.
        SupportProjects::ready();
        SupportProjects::ticketsReady();
        LinkedTaskService::enabled();
        $context = ['user_id' => $as, 'sub_institute_id' => $this->T, 'syear' => $this->YEAR];
        DB::flushQueryLog();
        DB::enableQueryLog();
        $outcome = app(GanttFeedService::class)->build($context, $filters);
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertTrue($outcome['ok'], json_encode($outcome));

        return ['queries' => count($log), 'feed' => $outcome['data'], 'sql' => array_column($log, 'query')];
    }

    private function bulk(int $tasks, int $project): void
    {
        $ws = [$this->workstream($project, 'One'), $this->workstream($project, 'Two'), $this->workstream($project, 'Three')];
        $now = now();
        $ids = [];
        for ($i = 0; $i < $tasks; $i++) {
            $ids[] = (int) DB::table('task')->insertGetId([
                'task_title' => "Bulk {$i}", 'task_date' => $i % 9 === 0 ? null : '2026-12-' . str_pad((string) (1 + $i % 28), 2, '0', STR_PAD_LEFT), 'planned_start_date' => $i % 4 === 0 ? '2026-12-01' : null,
                'status' => $i % 5 === 0 ? 'COMPLETED' : 'PENDING', 'task_type' => 'Medium', 'task_allocated' => $this->dan, 'task_allocated_to' => $this->ann, 'created_by' => $this->dan,
                'sub_institute_id' => $this->T, 'SYEAR' => $this->YEAR, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('task_management_project_tasks')->insert(['project_id' => $project, 'task_id' => $ids[$i], 'workstream_id' => $ws[$i % 3], 'created_by' => $this->admin, 'created_at' => $now, 'updated_at' => $now]);
        }
        for ($i = 1; $i < $tasks; $i += 3) {
            DB::table('task_management_dependencies')->insert(['predecessor_task_id' => $ids[$i - 1], 'successor_task_id' => $ids[$i], 'dependency_type' => 'FS', 'lag_days' => 0, 'project_id' => $project, 'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'created_by' => $this->admin, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function test_the_feed_costs_the_same_number_of_queries_for_40_tasks_as_for_400_and_at_most_eight(): void
    {
        // The ordinary configuration: linked tasks off (as on live), every part asked for, tickets and milestones present, a viewer who runs the project and reads tickets.
        $small = $this->project(['name' => 'Small', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'created_by' => $this->viewer, 'manager_id' => $this->viewer]);
        $large = $this->project(['name' => 'Large', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'created_by' => $this->viewer, 'manager_id' => $this->viewer]);
        $this->bulk(40, $small);
        $this->bulk(400, $large);
        foreach ([$small, $large] as $project) {
            DB::table('task_management_milestones')->insert(['project_id' => $project, 'name' => 'Go live', 'target_date' => '2027-01-31', 'status' => 'UPCOMING', 'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);
            foreach (range(1, 3) as $n) {
                $id = $this->ticket(['organization_id' => $this->org]);
                DB::table('task_management_project_tickets')->insert(['sub_institute_id' => $this->T, 'project_id' => $project, 'ticket_id' => $id, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        $a = $this->measure($this->viewer, ['project_ids' => [$small]]);
        $b = $this->measure($this->viewer, ['project_ids' => [$large]]);

        $this->assertCount(40 + 1 + 3 + 3 + 1, $a['feed']['rows'], '1 project, 3 workstreams, 40 tasks, 3 tickets, 1 milestone');
        $this->assertCount(400 + 1 + 3 + 3 + 1, $b['feed']['rows']);
        $this->assertGreaterThan(0, count($b['feed']['dependencies']));
        $this->assertSame($a['queries'], $b['queries'], "40 and 400 tasks cost the same number of queries:\n" . implode("\n", $b['sql']));
        $this->assertLessThanOrEqual(8, $b['queries'], "at most 8 queries:\n" . implode("\n", $b['sql']));
    }

    public function test_the_cost_does_not_depend_on_who_asks_or_on_how_much_there_is_to_say(): void
    {
        $project = $this->project(['name' => 'Many', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'created_by' => $this->viewer, 'manager_id' => $this->viewer]);
        $this->bulk(30, $project);

        $viewer30 = $this->measure($this->viewer, ['project_ids' => [$project]])['queries'];
        $admin30 = $this->measure($this->admin, ['project_ids' => [$project]])['queries'];
        $this->bulk(300, $project);
        $viewer330 = $this->measure($this->viewer, ['project_ids' => [$project]])['queries'];
        $admin330 = $this->measure($this->admin, ['project_ids' => [$project]])['queries'];

        $this->assertSame($viewer30, $viewer330, 'a person who runs the project: flat');
        $this->assertSame($admin30, $admin330, 'a privileged person: flat');
        $this->assertLessThanOrEqual(8, max($viewer330, $admin330), "viewer {$viewer330}, admin {$admin330} queries");
    }

    public function test_with_linked_tasks_on_and_a_group_of_projects_the_cost_is_still_flat(): void
    {
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
        $main = $this->project(['name' => 'Main']);
        $child = $this->project(['name' => 'Child', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'parent_project_id' => $main, 'created_by' => $this->viewer, 'manager_id' => $this->viewer]);
        $this->bulk(20, $main);
        $this->bulk(20, $child);
        $legacy = $this->task(['task_title' => 'In two projects']);
        $this->fileTask($main, $legacy);
        $this->fileTask($child, $legacy);
        $few = $this->measure($this->admin, ['project_ids' => [$main], 'include_children' => true])['queries'];

        $this->bulk(200, $main);
        $this->bulk(200, $child);
        $many = $this->measure($this->admin, ['project_ids' => [$main], 'include_children' => true])['queries'];

        $this->assertSame($few, $many, 'a group of projects, linked tasks on, a task in two projects: still flat');
        $this->assertLessThanOrEqual(10, $many);
    }
}
