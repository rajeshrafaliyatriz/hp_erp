<?php

namespace Tests\Feature\ProjectManagement;

use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SupportProjects\SpliceWorld;
use Tests\TestCase;

/**
 * Project Management merge, Track A, 3.4: `include=unfiled`. The tasks that are filed in NO project, that the viewer may see, appear under ONE `group` row per person
 * (`group:person:<id>`, `order`/`kind` group, `parent` null, the person's name, the span of the children, counts). WITHOUT `assignee_id[]` the viewer gets only her OWN (assigned to,
 * given by or made by her), whoever she is, a privileged person included; WITH `assignee_id[]` the tasks of those people, limited to the people whose calendar she may see. Never a
 * PRIVATE one that is not hers, never an ongoing responsibility, never a deleted one or another organisation's. A ticket's own task is drawn once.
 *
 * (`task()` makes Ann's task, given and made by Dan: Ada the administrator owns none of them, so she names Ann to see them.)
 */
class GanttUnfiledGroupsTest extends TestCase
{
    use SpliceWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSpliceWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    private function feed(int $as, array $query = []): array
    {
        $response = $this->api('GET', 'task-management/gantt', $as, $query + ['all_visible' => 1, 'include' => 'unfiled']);
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->json('data');
    }

    /** @return list<string> */
    private function keys(array $feed): array
    {
        return array_column($feed['rows'], 'key');
    }

    public function test_a_privileged_viewer_who_names_people_gets_one_group_per_person_in_the_order_of_their_names_with_the_tasks_under_it(): void
    {
        $a2 = $this->task(['task_title' => 'Ann second', 'task_date' => '2026-12-22', 'planned_start_date' => '2026-12-20']);
        $a1 = $this->task(['task_title' => 'Ann first', 'task_date' => '2026-12-18', 'status' => 'COMPLETED']);
        $b1 = $this->task(['task_title' => 'Bob only', 'task_date' => '2026-12-19', 'task_allocated_to' => $this->bob]);
        $undated = $this->task(['task_title' => 'Ann someday', 'task_date' => null]);

        $feed = $this->feed($this->admin, ['assignee_id' => [$this->bob, $this->ann]]);

        // Ann before Bob; inside a group by start-or-due date, undated work first (nothing to compare), then id.
        $this->assertSame(["group:person:{$this->ann}", "task:{$undated}", "task:{$a1}", "task:{$a2}", "group:person:{$this->bob}", "task:{$b1}"], $this->keys($feed));
        $by = array_column($feed['rows'], null, 'key');

        $group = $by["group:person:{$this->ann}"];
        $this->assertSame('group', $group['order']);
        $this->assertSame('group', $group['kind']);
        $this->assertNull($group['parent']);
        $this->assertSame((string) $this->ann, $group['id']);
        $this->assertSame('Ann Assignee', $group['title']);
        $this->assertSame('2026-12-18', $group['start'], 'the span of the children: the earliest start or due');
        $this->assertSame('2026-12-22', $group['due']);
        $this->assertSame(['tasks' => 3, 'overdue' => 0], $group['counts']);
        $this->assertSame(33, $group['progress']);
        $this->assertSame(['move' => false, 'edit' => false, 'link' => false], $group['can']);
        $this->assertSame("group:person:{$this->ann}", $by["task:{$a1}"]['parent']);
        $this->assertNull($by["task:{$a1}"]['project_id'], 'a task of no project has no home');
        $this->assertNull($by["task:{$a1}"]['workstream_id']);

        // The undated one is in the tray as well, and the positions run over every row.
        $this->assertSame(["task:{$undated}"], array_column($feed['unscheduled'], 'key'));
        $this->assertSame(range(0, 5), array_column($feed['rows'], 'position'));
    }

    public function test_the_default_window_applies_and_a_person_with_nothing_left_in_it_has_no_group(): void
    {
        $this->task(['task_title' => 'Far away', 'task_date' => '2027-09-01', 'task_allocated_to' => $this->bob]);
        $mine = $this->task(['task_title' => 'Soon', 'task_date' => '2026-12-18']);

        $feed = $this->feed($this->admin, ['assignee_id' => [$this->ann, $this->bob]]);

        $this->assertSame(["group:person:{$this->ann}", "task:{$mine}"], $this->keys($feed), 'Bob has only a task outside the window: no empty group');
        $this->assertSame(['from' => '2026-11-16', 'to' => '2027-04-15'], $feed['meta']['range']);
    }

    public function test_without_a_person_named_the_viewer_gets_only_her_own_tasks_assigned_to_her_given_by_her_or_made_by_her(): void
    {
        $annsTask = $this->task(['task_title' => 'Ann work']);
        $catsTask = $this->task(['task_title' => 'Cat work', 'task_allocated_to' => $this->cat]);
        $bobsTask = $this->task(['task_title' => 'Bob work', 'task_allocated_to' => $this->bob]);
        $annPrivate = $this->task(['task_title' => 'Ann private', 'visibility' => 'PRIVATE']);
        // Cat gave this one to Ann; Bob made another for Ann on behalf of Cat.
        $givenByCat = $this->task(['task_title' => 'Given by Cat', 'task_allocated' => $this->cat, 'created_by' => $this->cat]);
        $madeByBob = $this->task(['task_title' => 'Made by Bob', 'task_allocated' => $this->cat, 'created_by' => $this->bob]);

        // Ann: what is assigned to her (and her own PRIVATE one).
        $this->assertSame(["group:person:{$this->ann}", "task:{$annsTask}", "task:{$annPrivate}", "task:{$givenByCat}", "task:{$madeByBob}"], $this->keys($this->feed($this->ann)));
        // Bob: his own, and the one he made for Ann (under Ann).
        $this->assertSame(["group:person:{$this->ann}", "task:{$madeByBob}", "group:person:{$this->bob}", "task:{$bobsTask}"], $this->keys($this->feed($this->bob)));
        // Cat is Ann's direct manager: that does NOT bring Ann's tasks in without naming her. Hers, and the two she gave (under Ann; not the private one).
        $this->assertSame(["group:person:{$this->ann}", "task:{$givenByCat}", "task:{$madeByBob}", "group:person:{$this->cat}", "task:{$catsTask}"], $this->keys($this->feed($this->cat)));
        // Dan gave or made the first three: they are his, under their people; a PRIVATE task is still its assignee's alone.
        $this->assertSame(["group:person:{$this->ann}", "task:{$annsTask}", "group:person:{$this->bob}", "task:{$bobsTask}", "group:person:{$this->cat}", "task:{$catsTask}"], $this->keys($this->feed($this->dan)));
        // Somebody with no part in any of it gets nothing.
        $this->assertSame([], $this->keys($this->feed($this->plain)));
    }

    public function test_with_people_named_the_viewer_gets_theirs_limited_to_the_people_whose_calendar_she_may_see(): void
    {
        $annsTask = $this->task(['task_title' => 'Ann work']);
        $catsTask = $this->task(['task_title' => 'Cat work', 'task_allocated_to' => $this->cat]);
        $bobsTask = $this->task(['task_title' => 'Bob work', 'task_allocated_to' => $this->bob]);
        $annPrivate = $this->task(['task_title' => 'Ann private', 'visibility' => 'PRIVATE']);

        // Cat is Ann's direct manager (the chain every reader calls "my reports"): naming Ann brings Ann's in, but not Ann's PRIVATE one; naming herself too, hers as well.
        $this->assertSame(["group:person:{$this->ann}", "task:{$annsTask}"], $this->keys($this->feed($this->cat, ['assignee_id' => $this->ann])));
        $this->assertSame(["group:person:{$this->ann}", "task:{$annsTask}", "group:person:{$this->cat}", "task:{$catsTask}"], $this->keys($this->feed($this->cat, ['assignee_id' => [$this->cat, $this->ann]])));
        // Bob has no part in Ann's calendar: naming her brings nothing in.
        $this->assertSame([], $this->keys($this->feed($this->bob, ['assignee_id' => $this->ann])));
        // A person may always name herself.
        $this->assertSame(["group:person:{$this->ann}", "task:{$annsTask}", "task:{$annPrivate}"], $this->keys($this->feed($this->ann, ['assignee_id' => $this->ann])));

        // A calendar shared with everybody is a calendar anybody may see, once she names that person.
        $this->shareCalendarWithEveryone($this->bob);
        $this->assertSame(["group:person:{$this->bob}", "task:{$bobsTask}"], $this->keys($this->feed($this->ann, ['assignee_id' => $this->bob])), 'Bob shared his calendar: Ann sees his task');
        $this->assertSame([], $this->keys($this->feed($this->ann, ['assignee_id' => $this->cat])), 'Cat shared nothing');
        $this->assertSame(["group:person:{$this->ann}", "task:{$annsTask}", "task:{$annPrivate}", "group:person:{$this->bob}", "task:{$bobsTask}"], $this->keys($this->feed($this->ann, ['assignee_id' => [$this->bob, $this->ann, $this->cat]])), 'the ones she may see, in the order of the names');
    }

    public function test_a_privileged_viewer_without_a_person_named_gets_only_her_own_and_with_one_named_gets_that_persons(): void
    {
        $ada = $this->task(['task_title' => 'Ada work', 'task_allocated_to' => $this->admin, 'task_allocated' => $this->admin, 'created_by' => $this->admin]);
        $givenByAda = $this->task(['task_title' => 'Given by Ada', 'task_allocated_to' => $this->bob, 'task_allocated' => $this->admin, 'created_by' => $this->admin]);
        $madeByAda = $this->task(['task_title' => 'Made by Ada', 'task_allocated_to' => $this->cat, 'task_allocated' => $this->dan, 'created_by' => $this->admin]);
        $annsTask = $this->task(['task_title' => 'Ann work']);
        $bobsOwn = $this->task(['task_title' => 'Bob own', 'task_allocated_to' => $this->bob, 'task_allocated' => $this->bob, 'created_by' => $this->bob]);

        // No person named: hers, the ones she gave and the ones she made (the groups are the people they are for). Nobody else's, though she is privileged.
        $mine = $this->feed($this->admin);
        $this->assertSame(["group:person:{$this->admin}", "task:{$ada}", "group:person:{$this->bob}", "task:{$givenByAda}", "group:person:{$this->cat}", "task:{$madeByAda}"], $this->keys($mine));
        $this->assertNotContains("task:{$annsTask}", $this->keys($mine));
        $this->assertNotContains("task:{$bobsOwn}", $this->keys($mine));

        // A person named: that person's, all of them (the privileged tier may see anybody); not hers.
        $this->assertSame(["group:person:{$this->ann}", "task:{$annsTask}"], $this->keys($this->feed($this->admin, ['assignee_id' => $this->ann])));
        $this->assertSame(["group:person:{$this->bob}", "task:{$givenByAda}", "task:{$bobsOwn}"], $this->keys($this->feed($this->admin, ['assignee_id' => $this->bob])));
        $this->assertSame(["group:person:{$this->admin}", "task:{$ada}", "group:person:{$this->ann}", "task:{$annsTask}"], $this->keys($this->feed($this->admin, ['assignee_id' => [$this->ann, $this->admin]])));
        // The second privileged person of the world (another role of the tier) has no task of her own: nothing, not everybody's.
        $this->assertSame([], $this->keys($this->feed($this->hana)));
    }

    public function test_a_private_task_a_deleted_one_an_unassigned_one_another_organisations_and_a_filed_one_are_never_drawn(): void
    {
        $this->task(['task_title' => 'Private of Bob', 'visibility' => 'PRIVATE', 'task_allocated_to' => $this->bob]);
        $gone = $this->task(['task_title' => 'Gone', 'deleted_at' => now()]);
        $this->task(['task_title' => 'Nobody', 'task_allocated_to' => null]);
        $this->task(['task_title' => 'Theirs', 'task_allocated_to' => $this->olive, 'sub_institute_id' => $this->OTHER_T]);
        $filed = $this->task(['task_title' => 'Filed']);
        $project = $this->project(['name' => 'A project']);
        $this->fileTask($project, $filed);
        $shown = $this->task(['task_title' => 'Shown']);

        $feed = $this->feed($this->admin, ['assignee_id' => [$this->ann, $this->bob, $this->olive]]);

        $this->assertSame(["project:{$project}", "task:{$filed}", "group:person:{$this->ann}", "task:{$shown}"], $this->keys($feed), 'not even the privileged tier sees another person\'s PRIVATE task on the Gantt; a filed task is the project\'s, under the project');
        $this->assertNotContains("task:{$gone}", $this->keys($feed));
        $this->assertSame("project:{$project}", array_column($feed['rows'], null, 'key')["task:{$filed}"]['parent']);
    }

    public function test_the_filters_apply_to_the_unfiled_tasks_and_an_empty_group_goes(): void
    {
        $open = $this->task(['task_title' => 'Open', 'status' => 'PENDING']);
        $done = $this->task(['task_title' => 'Done', 'status' => 'COMPLETED']);
        $bobs = $this->task(['task_title' => 'Bob', 'task_allocated_to' => $this->bob]);

        $both = [$this->ann, $this->bob];

        $this->assertSame(["group:person:{$this->ann}", "task:{$done}"], $this->keys($this->feed($this->admin, ['assignee_id' => $both, 'status' => 'COMPLETED'])));
        $this->assertSame(["group:person:{$this->bob}", "task:{$bobs}"], $this->keys($this->feed($this->admin, ['assignee_id' => $this->bob])));
        $this->assertSame([], $this->keys($this->feed($this->admin, ['assignee_id' => $this->bob, 'status' => 'COMPLETED'])), 'no task passes, so no group');
        $this->assertContains("task:{$open}", $this->keys($this->feed($this->admin, ['assignee_id' => $both])));
        // Dan gave all three: they are his own, so a status alone narrows them the same way.
        $this->assertSame(["group:person:{$this->ann}", "task:{$done}"], $this->keys($this->feed($this->dan, ['status' => 'COMPLETED'])));
    }

    public function test_unfiled_tasks_sit_beside_the_projects_and_do_not_disturb_them(): void
    {
        $project = $this->project(['name' => 'A project']);
        $filed = $this->task(['task_title' => 'Filed']);
        $this->fileTask($project, $filed);
        $free = $this->task(['task_title' => 'Free']);

        $feed = $this->feed($this->admin, ['assignee_id' => $this->ann]);

        $this->assertSame(["project:{$project}", "task:{$filed}", "group:person:{$this->ann}", "task:{$free}"], $this->keys($feed), 'the projects first, then the people');
        $this->assertSame("project:{$project}", array_column($feed['rows'], null, 'key')["task:{$filed}"]['parent']);
    }

    public function test_a_ticket_task_that_is_not_filed_is_a_task_under_its_person_with_its_source_and_is_never_drawn_twice(): void
    {
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
        $org = $this->org();
        $project = $this->project(['name' => 'Rollout', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $org, 'created_by' => $this->admin, 'manager_id' => $this->admin]);

        // Ticket 1 is linked to the project: its task is drawn on the ticket's row. Ticket 2 is linked to nothing: its task is an ordinary unfiled task with a source.
        $linked = $this->ticket(['organization_id' => $org, 'assigned_to' => $this->ann]);
        DB::table('task_management_project_tickets')->insert(['sub_institute_id' => $this->T, 'project_id' => $project, 'ticket_id' => $linked, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);
        $embedded = $this->task(['task_title' => 'Task of the linked ticket']);
        $this->link($embedded, LinkedTaskService::TICKET, $linked);
        $loose = $this->ticket(['organization_id' => $org, 'assigned_to' => $this->ann]);
        $looseTask = $this->task(['task_title' => 'Task of the loose ticket']);
        $this->link($looseTask, LinkedTaskService::TICKET, $loose);

        $feed = $this->feed($this->admin, ['include' => 'tickets,unfiled', 'assignee_id' => $this->ann]);
        $by = array_column($feed['rows'], null, 'key');

        $this->assertContains("ticket:{$linked}", $this->keys($feed));
        $this->assertSame((string) $embedded, $by["ticket:{$linked}"]['task']['id'], 'drawn on the ticket\'s row');
        $this->assertNotContains("task:{$embedded}", $this->keys($feed), 'and not once more under Ann');
        $this->assertContains("task:{$looseTask}", $this->keys($feed));
        $this->assertSame("group:person:{$this->ann}", $by["task:{$looseTask}"]['parent']);
        $this->assertSame('ticket', $by["task:{$looseTask}"]['source']['type'], 'with the badge of where it came from');
        $this->assertContains('ticket', $by["task:{$looseTask}"]['types']);

        // Without the tickets in the answer, nothing embeds the first task, so it is drawn under Ann like any other.
        $this->assertContains("task:{$embedded}", $this->keys($this->feed($this->admin, ['include' => 'unfiled', 'assignee_id' => $this->ann])));
    }

    public function test_an_ongoing_responsibility_is_never_drawn(): void
    {
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
        $ongoingTypes = LinkedTaskService::ongoingTypes();
        if ($ongoingTypes === []) {
            $this->markTestSkipped('no ongoing source type is configured');
        }
        $responsibility = $this->task(['task_title' => 'Own the account', 'task_date' => null]);
        $this->link($responsibility, $ongoingTypes[0]);
        $action = $this->task(['task_title' => 'A real task']);

        $this->assertSame(["group:person:{$this->ann}", "task:{$action}"], $this->keys($this->feed($this->admin, ['assignee_id' => $this->ann])));
    }
}
