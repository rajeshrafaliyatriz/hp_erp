<?php

namespace Tests\Feature\SupportProjects;

use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * WP-A8: the SCOPE of a Gantt (one project, several projects, a person, a department), its FILTERS, and what each row says the viewer
 * may DO (`can`, `lock`, `version`). The `version` of a row is also used for real: a move that echoes it succeeds, and the next one that echoes the OLD one is told it is stale.
 */
class GanttFeedScopeAndFlagsTest extends TestCase
{
    use SupportProjectsWorld;

    private int $main;
    private int $s1;
    private int $s2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);
        $this->main = $this->project(['name' => 'Main project']);
        $this->s1 = $this->project(['name' => 'A rollout', 'created_by' => $this->pm, 'manager_id' => $this->pm]);
        $this->s2 = $this->project(['name' => 'B rollout', 'created_by' => $this->sponsor, 'manager_id' => $this->sponsor]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    private function feed(int $as, array $query): array
    {
        $response = $this->api('GET', 'task-management/gantt', $as, $query);
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->json('data');
    }

    private function filed(int $project, array $task = [], ?int $workstream = null): int
    {
        $id = $this->task($task);
        $this->fileTask($project, $id, $workstream);

        return $id;
    }

    /** @return list<string> */
    private function keys(array $feed): array
    {
        return array_column($feed['rows'], 'key');
    }

    public function test_several_projects_are_drawn_together_by_name(): void
    {
        $x = $this->filed($this->s2, ['task_title' => 'X']);
        $y = $this->filed($this->s1, ['task_title' => 'Y']);

        $feed = $this->feed($this->admin, ['project_ids' => [$this->s2, $this->s1]]);

        $this->assertSame(["project:{$this->s1}", "task:{$y}", "project:{$this->s2}", "task:{$x}"], $this->keys($feed), 'A rollout before B rollout');
        $this->assertSame([null, "project:{$this->s1}", null, "project:{$this->s2}"], array_column($feed['rows'], 'parent'), 'each project is its own root');
    }

    // ── a person, a department, a status, a window ───────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_is_every_project_that_holds_her_tasks_and_the_projects_with_none_of_hers_are_left_out(): void
    {
        $hers = $this->filed($this->s1, ['task_title' => 'Ann on A', 'task_allocated_to' => $this->ann]);
        $theirs = $this->filed($this->s1, ['task_title' => 'Bob on A', 'task_allocated_to' => $this->bob]);
        $this->filed($this->s2, ['task_title' => 'Bob on B', 'task_allocated_to' => $this->bob]);
        $alsoHers = $this->filed($this->main, ['task_title' => 'Ann on main', 'task_allocated_to' => $this->ann]);

        $feed = $this->feed($this->admin, ['assignee_id' => $this->ann]);

        $this->assertSame(["project:{$this->s1}", "task:{$hers}", "project:{$this->main}", "task:{$alsoHers}"], $this->keys($feed), 'A rollout before Main project; B rollout holds nothing of hers: it is not drawn');
        $this->assertNotContains("task:{$theirs}", $this->keys($feed));
    }

    public function test_a_colleague_asking_for_a_person_gets_the_projects_of_the_organisation_that_hold_her_tasks(): void
    {
        $inA = $this->filed($this->s1, ['task_title' => 'Ann on A', 'task_allocated_to' => $this->ann]);
        $mainTask = $this->filed($this->main, ['task_title' => 'Ann on main', 'task_allocated_to' => $this->ann]);
        $foreign = $this->project(['sub_institute_id' => $this->OTHER_T, 'name' => 'Another organisation']);
        DB::table('task_management_project_tasks')->insert(['project_id' => $foreign, 'task_id' => $mainTask, 'workstream_id' => null, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);

        $feed = $this->feed($this->bob, ['assignee_id' => $this->ann]);

        $this->assertSame(["project:{$this->s1}", "task:{$inA}", "project:{$this->main}", "task:{$mainTask}"], $this->keys($feed), 'every project of the viewer\'s own organisation and year; never another organisation\'s');
    }

    public function test_a_department_is_the_tasks_of_the_people_of_that_department(): void
    {
        $dept = DB::table('hrms_departments')->insertGetId(['department' => 'Dept One', 'sub_institute_id' => $this->T]);
        DB::table('tbluser')->where('id', $this->ann)->update(['department_id' => $dept]);
        $hers = $this->filed($this->s1, ['task_title' => 'Ann', 'task_allocated_to' => $this->ann]);
        $this->filed($this->s1, ['task_title' => 'Bob', 'task_allocated_to' => $this->bob]);

        $feed = $this->feed($this->admin, ['department_id' => $dept]);

        $this->assertSame(["project:{$this->s1}", "task:{$hers}"], $this->keys($feed));
        $this->assertSame('Dept One', $feed['rows'][1]['assignee']['department']);
        $this->assertSame([], $this->feed($this->admin, ['department_id' => 987654])['rows']);
    }

    public function test_the_status_filter_keeps_the_projects_and_drops_the_workstreams_with_nothing_left(): void
    {
        $w1 = $this->workstream($this->s1, 'Has done work');
        $w2 = $this->workstream($this->s1, 'Has only open work');
        $done = $this->filed($this->s1, ['task_title' => 'Done', 'status' => 'COMPLETED'], $w1);
        $open = $this->filed($this->s1, ['task_title' => 'Open', 'status' => 'PENDING'], $w2);

        $this->assertSame(["project:{$this->s1}", "workstream:{$w1}", "task:{$done}"], $this->keys($this->feed($this->admin, ['project_id' => $this->s1, 'status' => ['COMPLETED']])));
        $this->assertSame(["project:{$this->s1}", "workstream:{$w2}", "task:{$open}"], $this->keys($this->feed($this->admin, ['project_id' => $this->s1, 'status' => 'pending'])), 'case does not matter; one value works as well as a list');
        $this->assertCount(5, $this->feed($this->admin, ['project_id' => $this->s1])['rows'], 'no filter: everything');
    }

    public function test_a_window_keeps_the_tasks_that_touch_it_and_the_undated_ones(): void
    {
        $before = $this->filed($this->s1, ['task_title' => 'Before', 'task_date' => '2026-11-10']);
        $inside = $this->filed($this->s1, ['task_title' => 'Inside', 'task_date' => '2026-12-18']);
        $spans = $this->filed($this->s1, ['task_title' => 'Spans it', 'planned_start_date' => '2026-11-25', 'task_date' => '2027-01-10']);
        $after = $this->filed($this->s1, ['task_title' => 'After', 'task_date' => '2027-03-01']);
        $undated = $this->filed($this->s1, ['task_title' => 'Undated', 'task_date' => null]);
        $milestoneIn = DB::table('task_management_milestones')->insertGetId(['project_id' => $this->s1, 'name' => 'In', 'target_date' => '2026-12-20', 'status' => 'UPCOMING', 'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);
        $milestoneOut = DB::table('task_management_milestones')->insertGetId(['project_id' => $this->s1, 'name' => 'Out', 'target_date' => '2027-06-01', 'status' => 'UPCOMING', 'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);

        $keys = $this->keys($this->feed($this->admin, ['project_id' => $this->s1, 'from' => '2026-12-01', 'to' => '2026-12-31']));

        $this->assertEqualsCanonicalizing(["project:{$this->s1}", "task:{$inside}", "task:{$spans}", "task:{$undated}", "milestone:{$milestoneIn}"], $keys);
        $this->assertNotContains("task:{$before}", $keys);
        $this->assertNotContains("task:{$after}", $keys);
        $this->assertNotContains("milestone:{$milestoneOut}", $keys);
    }

    // ── what the viewer may do ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_can_move_and_can_edit_follow_the_authority_over_each_task(): void
    {
        $this->addMember($this->s1, $this->member);
        $this->addMember($this->s1, $this->ann);
        $task = $this->filed($this->s1, ['task_title' => 'Ann\'s task']);   // Ann's, given by Dan, created by Dan

        $can = fn (int $as) => array_column($this->feed($as, ['project_id' => $this->s1])['rows'], null, 'key')["task:{$task}"]['can'];

        $this->assertSame(['move' => true, 'edit' => true, 'link' => false], $can($this->ann), 'the assignee');
        $this->assertSame(['move' => true, 'edit' => true, 'link' => false], $can($this->pm), 'the project\'s manager (CONTRACT D5, owner decision 2)');
        $this->assertSame(['move' => true, 'edit' => true, 'link' => true], $can($this->admin), 'a privileged person; and only she may link (dependency.manage)');
        $this->assertSame(['move' => false, 'edit' => false, 'link' => false], $can($this->member), 'a plain member of the team');
    }

    public function test_a_completed_task_and_a_calendar_event_task_say_why_they_are_locked(): void
    {
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
        $done = $this->filed($this->s1, ['task_title' => 'Done', 'status' => 'COMPLETED']);
        $event = $this->filed($this->s1, ['task_title' => 'A meeting']);
        $this->link($event, 'calendar_event', 4001);
        $free = $this->filed($this->s1, ['task_title' => 'Free']);

        $by = array_column($this->feed($this->pm, ['project_id' => $this->s1])['rows'], null, 'key');

        $this->assertSame('This task is completed. Reopen it first.', $by["task:{$done}"]['lock']['reason']);
        $this->assertFalse($by["task:{$done}"]['can']['move']);
        $this->assertTrue($by["task:{$done}"]['can']['edit'], 'it can still be opened');
        $this->assertSame('The date of this task comes from a calendar event. Change it there, and the task follows.', $by["task:{$event}"]['lock']['reason']);
        $this->assertFalse($by["task:{$event}"]['can']['move']);
        $this->assertSame('Calendar event', $by["task:{$event}"]['source']['label']);
        $this->assertSame('calendar_event', $by["task:{$event}"]['source']['type']);
        $this->assertNull($by["task:{$free}"]['lock']);
        $this->assertNull($by["task:{$free}"]['source']);
        $this->assertTrue($by["task:{$free}"]['can']['move']);

        // The server agrees with what the row said.
        $this->api('PUT', "task-management/workspace/{$done}/schedule", $this->pm, ['due_date' => '2026-12-30', 'via' => 'gantt'])->assertStatus(422);
        $this->api('PUT', "task-management/workspace/{$event}/schedule", $this->pm, ['due_date' => '2026-12-30', 'via' => 'gantt'])->assertStatus(422);
        $this->api('PUT', "task-management/workspace/{$free}/schedule", $this->pm, ['due_date' => '2026-12-30', 'via' => 'gantt'])->assertOk();
    }

    public function test_the_version_of_a_row_is_what_the_next_move_must_echo_and_a_stale_one_is_refused(): void
    {
        $task = $this->filed($this->s1, ['task_date' => '2026-12-18', 'planned_start_date' => null]);
        $row = fn () => array_column($this->feed($this->pm, ['project_id' => $this->s1])['rows'], null, 'key')["task:{$task}"];
        $first = $row();

        $this->api('PUT', "task-management/workspace/{$task}/schedule", $this->pm, ['due_date' => '2026-12-22', 'via' => 'gantt', 'expected' => $first['version']])->assertOk();

        $second = $row();
        $this->assertSame(['planned_start_date' => null, 'due_date' => '2026-12-22'], $second['version'], 'the feed now shows the new dates');
        $this->assertSame('2026-12-22', $second['due']);
        $this->api('PUT', "task-management/workspace/{$task}/schedule", $this->ann, ['due_date' => '2026-12-26', 'via' => 'gantt', 'expected' => $first['version']])
            ->assertStatus(409)->assertJsonPath('code', 'schedule_changed')->assertJsonPath('current.due_date', '2026-12-22');
        $this->assertSame('2026-12-22', $row()['due'], 'the stale move changed nothing');
    }

    public function test_an_unscheduled_task_dropped_on_a_day_gets_a_due_date_only_and_leaves_the_tray(): void
    {
        $task = $this->filed($this->s1, ['task_title' => 'Nobody dated this', 'task_date' => null, 'planned_start_date' => null]);
        $this->assertSame(["task:{$task}"], array_column($this->feed($this->pm, ['project_id' => $this->s1])['unscheduled'], 'key'));

        $this->api('PUT', "task-management/workspace/{$task}/schedule", $this->pm, ['due_date' => '2026-12-24', 'via' => 'gantt'])->assertOk();

        $feed = $this->feed($this->pm, ['project_id' => $this->s1]);
        $this->assertSame([], $feed['unscheduled']);
        $this->assertSame(['planned_start_date' => null, 'due_date' => '2026-12-24'], array_column($feed['rows'], null, 'key')["task:{$task}"]['version'], 'DT-24: due set, start stays NULL');
    }
}
