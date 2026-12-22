<?php

namespace Tests\Feature\ProjectManagement;

use Illuminate\Support\Facades\DB;
use Tests\Feature\SupportProjects\SpliceWorld;
use Tests\TestCase;

/**
 * Project Management merge, Track A, 3.4: `workstream_id[]`. A workstream filter keeps the workstreams named and every one under them, with their tasks; the workstreams ABOVE a kept one stay
 * (they hold the tree together); every other workstream goes, and so does what has no workstream at all (a ticket, a task of no workstream, an event of the project itself).
 */
class GanttWorkstreamFilterTest extends TestCase
{
    use SpliceWorld;

    private int $project;
    private int $a;
    private int $a1;
    private int $b;
    private int $c;
    private int $inA;
    private int $inA1;
    private int $inB;
    private int $loose;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSpliceWorld();
        $this->project = $this->project(['name' => 'Rollout']);
        $this->a = $this->workstream($this->project, 'A design', ['sort_order' => 1]);
        $this->a1 = $this->workstream($this->project, 'A1 screens', ['parent_id' => $this->a, 'sort_order' => 2]);
        $this->b = $this->workstream($this->project, 'B build', ['sort_order' => 3]);
        $this->c = $this->workstream($this->project, 'C empty', ['sort_order' => 4]);
        $this->inA = $this->filed('In A', $this->a);
        $this->inA1 = $this->filed('In A1', $this->a1);
        $this->inB = $this->filed('In B', $this->b);
        $this->loose = $this->filed('Loose', null);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    private function filed(string $title, ?int $workstream): int
    {
        $id = $this->task(['task_title' => $title]);
        $this->fileTask($this->project, $id, $workstream);

        return $id;
    }

    private function feed(array $query = []): array
    {
        $response = $this->api('GET', 'task-management/gantt', $this->admin, $query + ['project_id' => $this->project]);
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->json('data');
    }

    /** @return list<string> */
    private function keys(array $feed): array
    {
        return array_column($feed['rows'], 'key');
    }

    public function test_a_workstream_keeps_its_tasks_and_the_ones_under_it_and_loses_the_rest(): void
    {
        $feed = $this->feed(['workstream_id' => [$this->a]]);

        $this->assertSame(["project:{$this->project}", "workstream:{$this->a}", "task:{$this->inA}", "workstream:{$this->a1}", "task:{$this->inA1}"], $this->keys($feed));
        $this->assertSame("workstream:{$this->a}", array_column($feed['rows'], null, 'key')["workstream:{$this->a1}"]['parent']);
        $this->assertSame('projects', $feed['meta']['scope']);
    }

    public function test_the_workstreams_above_a_kept_one_stay_so_the_tree_holds_together(): void
    {
        $feed = $this->feed(['workstream_id' => [$this->a1]]);
        $by = array_column($feed['rows'], null, 'key');

        $this->assertSame(["project:{$this->project}", "workstream:{$this->a}", "workstream:{$this->a1}", "task:{$this->inA1}"], $this->keys($feed), 'A stays as the ancestor of A1; its own task does not');
        $this->assertSame("project:{$this->project}", $by["workstream:{$this->a}"]['parent']);
        $this->assertSame("workstream:{$this->a}", $by["workstream:{$this->a1}"]['parent']);
        $this->assertSame(1, $by["workstream:{$this->a}"]['counts']['tasks'], 'and A counts what is drawn under it');
    }

    public function test_several_workstreams_are_a_union_and_one_that_does_not_exist_leaves_the_project_alone(): void
    {
        $this->assertSame(["project:{$this->project}", "workstream:{$this->a}", "workstream:{$this->a1}", "task:{$this->inA1}", "workstream:{$this->b}", "task:{$this->inB}"],
            $this->keys($this->feed(['workstream_id' => [$this->a1, $this->b]])));
        $this->assertSame(["project:{$this->project}"], $this->keys($this->feed(['workstream_id' => [987654]])), 'a project that was named is drawn, with nothing under it');
        $this->assertSame(["project:{$this->project}"], $this->keys($this->feed(['workstream_id' => [$this->c]])), 'an empty workstream has nothing to draw');
        $this->assertSame($this->keys($this->feed(['workstream_id' => [$this->a, $this->b]])), $this->keys($this->feed(['workstream_id' => implode(',', [$this->b, $this->a])])), 'a comma list is the same as a list');
    }

    public function test_without_the_filter_every_workstream_and_every_task_is_drawn_as_before(): void
    {
        $feed = $this->feed();

        $this->assertSame(["project:{$this->project}", "workstream:{$this->a}", "task:{$this->inA}", "workstream:{$this->a1}", "task:{$this->inA1}", "workstream:{$this->b}", "task:{$this->inB}", "workstream:{$this->c}", "task:{$this->loose}"], $this->keys($feed));
        $this->assertArrayNotHasKey('scope', $feed['meta']);
    }

    public function test_the_filter_applies_to_milestones_and_to_what_has_no_workstream(): void
    {
        $milestoneA1 = $this->milestoneRow($this->project, 'M of A1', $this->admin, '2026-12-30');
        DB::table('task_management_milestones')->where('id', $milestoneA1)->update(['workstream_id' => $this->a1]);
        $milestoneB = $this->milestoneRow($this->project, 'M of B', $this->admin, '2026-12-31');
        DB::table('task_management_milestones')->where('id', $milestoneB)->update(['workstream_id' => $this->b]);
        $milestoneProject = $this->milestoneRow($this->project, 'M of the project', $this->admin, '2027-01-05');
        $org = $this->org();
        $ticket = $this->ticket(['organization_id' => $org]);
        DB::table('task_management_project_tickets')->insert(['sub_institute_id' => $this->T, 'project_id' => $this->project, 'ticket_id' => $ticket, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);

        $all = $this->keys($this->feed());
        $this->assertContains("milestone:{$milestoneProject}", $all);
        $this->assertContains("ticket:{$ticket}", $all);

        $filtered = $this->feed(['workstream_id' => [$this->a1]]);
        $this->assertSame(["project:{$this->project}", "workstream:{$this->a}", "workstream:{$this->a1}", "task:{$this->inA1}", "milestone:{$milestoneA1}"], $this->keys($filtered), 'the milestone of A1 stays; the others and the ticket have no place in A1');
        $this->assertSame("workstream:{$this->a1}", array_column($filtered['rows'], null, 'key')["milestone:{$milestoneA1}"]['parent']);
    }

    public function test_a_workstream_that_holds_only_a_milestone_is_not_taken_for_an_empty_one(): void
    {
        $milestone = $this->milestoneRow($this->project, 'M of C', $this->admin, '2026-12-30');
        DB::table('task_management_milestones')->where('id', $milestone)->update(['workstream_id' => $this->c]);

        $this->assertSame(["project:{$this->project}", "workstream:{$this->c}", "milestone:{$milestone}"], $this->keys($this->feed(['workstream_id' => [$this->c]])));
    }

    public function test_the_filter_is_checked(): void
    {
        $this->api('GET', 'task-management/gantt', $this->admin, ['project_id' => $this->project, 'workstream_id' => ['abc']])->assertStatus(422);
        $this->api('GET', 'task-management/gantt', $this->admin, ['project_id' => $this->project, 'workstream_id' => [0]])->assertStatus(422);
    }
}
