<?php

namespace Tests\Feature\SupportProjects;

use App\Services\TaskManagement\GanttFeedService;
use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * WP-A8 / CONTRACT D7: `GET /api/task-management/gantt`, the one read behind the reusable Gantt.
 *
 * The fixtures are the shapes of the REAL data (SP-13..SP-23): tasks with only a due date, a one-day span, a task filed in two projects, a project with no dates at all,
 * dependencies that point at a deleted task, dependencies between two tasks that share no project, and the real edge census of tenant 6 (19 of 22 finish-to-start edges
 * join tasks with the SAME due date and no start dates). Every test reads the answer's rows and, where it matters, the stored data behind them.
 */
class GanttFeedTest extends TestCase
{
    use SupportProjectsWorld;

    private int $main;
    private int $support;
    private int $org;
    private int $staff;
    private int $profileSeq = 97400;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);
        $this->org = $this->org(null, 'Org A');
        // The people of the project: the manager runs it, the member is on the team; Ann and Bob work on tasks in it.
        $this->staff = $this->pm;
        $this->main = $this->project(['name' => 'Main project', 'start_date' => '2026-07-13', 'due_date' => '2026-09-05']);
        $this->support = $this->project([
            'name' => 'HRMS implementation', 'crm_organization_id' => $this->org,
            'created_by' => $this->staff, 'manager_id' => $this->staff, 'start_date' => '2026-12-14', 'due_date' => '2027-03-31',
        ]);
        $this->addMember($this->support, $this->member);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    /** @return array<string,mixed> */
    private function feed(int $as, array $query = []): array
    {
        $response = $this->api('GET', 'task-management/gantt', $as, $query + ['project_id' => $this->support]);
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->json('data');
    }

    /** @return array<string,array<string,mixed>> rows by key */
    private function rowsByKey(array $feed): array
    {
        return array_column($feed['rows'], null, 'key');
    }

    private function filed(array $task, ?int $project = null, ?int $workstream = null): int
    {
        $id = $this->task($task);
        $this->fileTask($project ?? $this->support, $id, $workstream);

        return $id;
    }

    // ── the row model ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_rows_are_flat_in_display_order_with_a_key_a_kind_a_position_and_a_parent(): void
    {
        $w1 = $this->workstream($this->support, 'Import people', ['sort_order' => 1]);
        $w2 = $this->workstream($this->support, 'Check the directory', ['sort_order' => 2]);
        $child = $this->workstream($this->support, 'Per institute', ['parent_id' => $w1, 'sort_order' => 1]);
        $a = $this->filed(['task_title' => 'A in W1', 'task_date' => '2026-12-18'], null, $w1);
        $b = $this->filed(['task_title' => 'B in child', 'task_date' => '2026-12-19'], null, $child);
        $c = $this->filed(['task_title' => 'C in W2', 'task_date' => '2026-12-20'], null, $w2);
        $loose = $this->filed(['task_title' => 'Loose', 'task_date' => '2026-12-21']);
        $milestone = DB::table('task_management_milestones')->insertGetId([
            'project_id' => $this->support, 'name' => 'Go live', 'target_date' => '2027-01-31', 'status' => 'UPCOMING', 'sub_institute_id' => $this->T, 'syear' => $this->YEAR,
            'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $feed = $this->feed($this->admin);

        $this->assertSame([
            'project:' . $this->support, "workstream:{$w1}", "task:{$a}", "workstream:{$child}", "task:{$b}", "workstream:{$w2}", "task:{$c}", "task:{$loose}", "milestone:{$milestone}",
        ], array_column($feed['rows'], 'key'), 'depth first: a workstream, its tasks, then its child workstreams; the tasks of no workstream; then the milestones');
        $this->assertSame(range(0, 8), array_column($feed['rows'], 'position'));
        $this->assertSame(['project', 'workstream', 'task', 'workstream', 'task', 'workstream', 'task', 'task', 'milestone'], array_column($feed['rows'], 'order'), 'the contract names the kind `order`');
        $this->assertSame(array_column($feed['rows'], 'order'), array_column($feed['rows'], 'kind'), '... and `kind` says the same thing plainly');

        $by = $this->rowsByKey($feed);
        $this->assertNull($by['project:' . $this->support]['parent']);
        $this->assertSame('project:' . $this->support, $by["workstream:{$w1}"]['parent']);
        $this->assertSame("workstream:{$w1}", $by["task:{$a}"]['parent']);
        $this->assertSame("workstream:{$w1}", $by["workstream:{$child}"]['parent'], 'a workstream under a workstream');
        $this->assertSame("workstream:{$child}", $by["task:{$b}"]['parent']);
        $this->assertSame('project:' . $this->support, $by["task:{$loose}"]['parent'], 'a task of no workstream hangs under the project');
        $this->assertSame('project:' . $this->support, $by["milestone:{$milestone}"]['parent']);
        $this->assertSame((string) $a, $by["task:{$a}"]['id']);
        $this->assertSame((string) $w1, $by["task:{$a}"]['workstream_id']);
    }

    public function test_the_meta_says_today_the_week_the_weekend_the_viewer_and_whether_linked_tasks_are_on(): void
    {
        $this->filed(['task_date' => '2026-12-18']);

        $meta = $this->feed($this->admin)['meta'];

        $this->assertSame('2026-12-16', $meta['today']);
        $this->assertSame(1, $meta['week_start']);
        $this->assertSame([6, 7], $meta['weekend_days'], 'ISO numbering, Monday is 1: Saturday and Sunday');
        $this->assertSame((string) $this->admin, $meta['viewer']['id']);
        $this->assertTrue($meta['viewer']['privileged']);
        $this->assertFalse($meta['task_links_enabled']);
        $this->assertSame(['from' => '2026-12-14', 'to' => '2027-03-31'], $meta['range'], 'the extent of everything drawn: the project\'s window holds the task');
        $this->assertFalse($this->feed($this->pm)['meta']['viewer']['privileged']);

        $window = $this->feed($this->admin, ['from' => '2026-12-01', 'to' => '2026-12-31'])['meta']['range'];
        $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-31'], $window, 'a window that was asked for is the range');
    }

    // ── the real shapes of a task ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_due_only_task_has_no_start_and_no_invented_duration_and_a_task_with_no_due_date_goes_to_the_tray(): void
    {
        $dueOnly = $this->filed(['task_title' => 'Due only', 'task_date' => '2026-12-22', 'planned_start_date' => null]);
        $undated = $this->filed(['task_title' => 'Nobody dated this', 'task_date' => null, 'planned_start_date' => null]);
        $startOnly = $this->filed(['task_title' => 'Started, no due date', 'task_date' => null, 'planned_start_date' => '2026-12-17']);

        $feed = $this->feed($this->admin);
        $by = $this->rowsByKey($feed);

        $this->assertNull($by["task:{$dueOnly}"]['start'], 'a due-only task is not turned into a bar (CONTRACT D8): the front end draws its deadline');
        $this->assertSame('2026-12-22', $by["task:{$dueOnly}"]['due']);
        $this->assertSame(['planned_start_date' => null, 'due_date' => '2026-12-22'], $by["task:{$dueOnly}"]['version']);
        $this->assertEqualsCanonicalizing(["task:{$undated}", "task:{$startOnly}"], array_column($feed['unscheduled'], 'key'), 'no due date = the Unscheduled tray, with or without a start');
        $this->assertNotNull($by["task:{$undated}"], 'and the tree still lists it');
        $this->assertNull($by["task:{$undated}"]['due']);
    }

    public function test_a_one_day_span_a_longer_span_a_timed_task_and_an_inverted_range_are_each_drawn_as_stored(): void
    {
        $oneDay = $this->filed(['task_date' => '2026-12-18', 'planned_start_date' => '2026-12-18']);
        $span = $this->filed(['task_date' => '2026-12-24', 'planned_start_date' => '2026-12-17']);
        $timed = $this->filed(['task_date' => '2026-12-18', 'time_start' => '10:00', 'time_end' => '11:00']);
        $inverted = $this->filed(['task_date' => '2026-12-10', 'planned_start_date' => '2026-12-20']);   // 5 live tasks are like this (SP-13)

        $by = $this->rowsByKey($this->feed($this->admin));

        $this->assertSame(['2026-12-18', '2026-12-18'], [$by["task:{$oneDay}"]['start'], $by["task:{$oneDay}"]['due']]);
        $this->assertSame(['2026-12-17', '2026-12-24'], [$by["task:{$span}"]['start'], $by["task:{$span}"]['due']]);
        $this->assertTrue($by["task:{$timed}"]['has_time']);
        $this->assertFalse($by["task:{$span}"]['has_time']);
        $this->assertTrue($by["task:{$inverted}"]['inverted'], 'a start after the due date is said, not silently swapped');
        $this->assertFalse($by["task:{$span}"]['inverted']);
    }

    public function test_the_assignee_progress_overdue_and_status_of_a_task(): void
    {
        $this->addMember($this->support, $this->ann);
        DB::table('tbluser')->where('id', $this->ann)->update(['department_id' => ($dept = DB::table('hrms_departments')->insertGetId(['department' => 'Dept One', 'sub_institute_id' => $this->T]))]);
        $late = $this->filed(['task_title' => 'Late', 'task_date' => '2026-12-10', 'status' => 'IN-PROGRESS']);
        $done = $this->filed(['task_title' => 'Done', 'task_date' => '2026-12-10', 'status' => 'COMPLETED']);
        $future = $this->filed(['task_title' => 'Future', 'task_date' => '2026-12-30', 'status' => null]);
        $checklist = $this->filed(['task_title' => 'With a checklist', 'task_date' => '2026-12-30']);
        foreach ([true, true, false, false] as $n => $isDone) {
            DB::table('task_management_subtasks')->insert(['sub_institute_id' => $this->T, 'task_id' => $checklist, 'title' => "Step {$n}", 'is_done' => $isDone, 'sort_order' => $n, 'created_at' => now(), 'updated_at' => now()]);
        }

        $by = $this->rowsByKey($this->feed($this->admin));

        $this->assertTrue($by["task:{$late}"]['overdue']);
        $this->assertFalse($by["task:{$done}"]['overdue'], 'a completed task is not late');
        $this->assertFalse($by["task:{$future}"]['overdue']);
        $this->assertSame('IN-PROGRESS', $by["task:{$late}"]['status']);
        $this->assertSame('PENDING', $by["task:{$future}"]['status'], 'a task with no status is pending');
        $this->assertSame(0, $by["task:{$late}"]['progress']);
        $this->assertSame(100, $by["task:{$done}"]['progress']);
        $this->assertSame(50, $by["task:{$checklist}"]['progress'], 'two of four steps');
        $this->assertSame(['id' => (string) $this->ann, 'name' => 'Ann Assignee', 'department' => 'Dept One', 'department_id' => (string) $dept], $by["task:{$late}"]['assignee']);
    }

    public function test_a_task_filed_in_two_projects_is_one_row_under_the_lowest_project_with_both_listed(): void
    {
        $legacy = $this->task(['task_title' => 'In two projects']);
        $this->fileTask($this->main, $legacy);
        $this->fileTask($this->support, $legacy);

        $feed = $this->feed($this->admin, ['project_id' => $this->main]);

        $rows = array_values(array_filter($feed['rows'], fn ($r) => $r['key'] === "task:{$legacy}"));
        $this->assertCount(1, $rows, 'one task, one row');
        $row = $rows[0];
        $this->assertSame('project:' . $this->main, $row['parent'], 'under the lower project id');
        $this->assertSame([(string) $this->main, (string) $this->support], $row['project_ids']);
        $this->assertSame([['id' => (string) $this->support, 'name' => 'HRMS implementation']], $row['also_in'], 'the chip names the OTHER project');

        $single = $this->rowsByKey($this->feed($this->admin));
        $this->assertSame([(string) $this->main, (string) $this->support], $single["task:{$legacy}"]['project_ids'], 'seen from the Support Project alone it is still said to be in both');
        $this->assertSame([['id' => (string) $this->main, 'name' => 'Main project']], $single["task:{$legacy}"]['also_in']);
    }

    public function test_the_old_parameters_of_the_retired_child_projects_and_ticket_rows_are_accepted_and_ignored(): void
    {
        // An already open page may still send them: the answer is the one it would be without them, row for row.
        $this->filed(['task_title' => 'Plain task']);
        $plain = $this->feed($this->admin);

        $old = $this->feed($this->admin, ['include_children' => 1, 'include_archived' => 1, 'include' => 'tickets,milestones,dependencies']);

        $this->assertSame($plain['rows'], $old['rows']);
        $this->assertSame($plain['dependencies'], $old['dependencies']);
        $this->assertSame(array_column($plain['rows'], 'key'), array_column($old['rows'], 'key'));
        $this->assertSame(['project', 'task'], array_column($old['rows'], 'order'), 'no ticket rows and no child projects exist any more');
    }

    public function test_a_project_with_no_dates_is_drawn_and_an_empty_scope_has_no_range(): void
    {
        $noWindow = $this->project(['name' => 'Seeded project', 'start_date' => null, 'due_date' => null]);
        $this->filed(['task_title' => 'Only task', 'task_date' => null], $noWindow);

        $feed = $this->feed($this->admin, ['project_id' => $noWindow]);

        $this->assertSame(['project:' . $noWindow, 'task:' . $feed['rows'][1]['id']], array_column($feed['rows'], 'key'));
        $this->assertNull($feed['rows'][0]['start']);
        $this->assertNull($feed['rows'][0]['due']);
        $this->assertSame(['from' => null, 'to' => null], $feed['meta']['range'], 'nothing is dated: no range is made up');
        $this->assertSame(1, count($feed['unscheduled']));
    }

    // ── what the viewer may see ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_deleted_task_an_ongoing_responsibility_and_somebody_elses_private_task_are_not_drawn(): void
    {
        config(['task_links.enabled' => true, 'task_link_sources.organization.nature' => 'ongoing']);
        LinkedTaskService::forgetTableCache();
        $this->addMember($this->support, $this->bob);
        $shown = $this->filed(['task_title' => 'Shown']);
        $deleted = $this->filed(['task_title' => 'Deleted', 'deleted_at' => now()]);
        $ongoing = $this->filed(['task_title' => 'Manage account', 'task_date' => null]);
        $this->link($ongoing, 'organization');
        $bobs = $this->filed(['task_title' => 'Private of Bob', 'task_allocated_to' => $this->bob, 'visibility' => 'PRIVATE']);
        $managers = $this->filed(['task_title' => 'Private of the manager', 'task_allocated_to' => $this->pm, 'visibility' => 'PRIVATE']);

        $keys = fn (int $as) => array_values(array_filter(array_column($this->feed($as)['rows'], 'key'), fn ($k) => str_starts_with($k, 'task:')));

        $this->assertSame(["task:{$shown}", "task:{$managers}"], $keys($this->pm), 'the manager sees the shown task and her own private one, never Bob\'s');
        $this->assertSame(["task:{$shown}", "task:{$bobs}"], $keys($this->bob), 'Bob sees his own private task and not the manager\'s');
        $this->assertSame(["task:{$shown}"], $keys($this->admin), 'a privileged person does not see what the Calendar does not show them: a private task is its assignee\'s alone');
        foreach ([$this->pm, $this->bob, $this->admin] as $viewer) {
            $this->assertNotContains("task:{$deleted}", $keys($viewer), 'a deleted task is not drawn');
            $this->assertNotContains("task:{$ongoing}", $keys($viewer), 'an ongoing responsibility has no date and never ends: it is not on a timeline');
        }
    }

    public function test_the_feed_of_a_project_that_is_not_there_or_belongs_to_another_organisation_or_year_is_not_found(): void
    {
        $theirs = $this->project(['sub_institute_id' => $this->OTHER_T]);
        $lastYears = $this->project(['syear' => '2024']);

        foreach ([987654, $theirs, $lastYears] as $id) {
            $this->api('GET', 'task-management/gantt', $this->admin, ['project_id' => $id])->assertStatus(404)->assertJsonPath('message', 'Project not found.');
        }
        // A project is visible as in the generic project list: to everybody of its organisation and school year, whatever their part in it.
        $this->api('GET', 'task-management/gantt', $this->bob, ['project_id' => $this->support])->assertOk();
        // One missing id among several is a refusal, not a quietly shorter answer.
        $this->api('GET', 'task-management/gantt', $this->admin, ['project_ids' => [$this->support, 987654]])->assertStatus(404);
        $this->api('GET', 'task-management/gantt', $this->olive, ['project_id' => $this->support])->assertStatus(404);
    }

    public function test_something_must_be_chosen_and_the_filters_are_checked(): void
    {
        $this->api('GET', 'task-management/gantt', $this->admin)->assertStatus(422)->assertJsonPath('message', 'Choose a project, a person or a department to draw.');
        $this->api('GET', 'task-management/gantt', $this->admin, ['project_id' => $this->support, 'from' => '18/12/2026'])->assertStatus(422);
        $this->api('GET', 'task-management/gantt', $this->admin, ['project_id' => $this->support, 'from' => '2026-12-20', 'to' => '2026-12-10'])->assertStatus(422);
        $this->api('GET', 'task-management/gantt', $this->admin, ['project_id' => 'abc'])->assertStatus(422);
    }
}
