<?php

namespace Tests\Feature\ProjectManagement;

use Illuminate\Support\Facades\DB;
use Tests\Feature\SupportProjects\SpliceWorld;
use Tests\TestCase;

/**
 * Project Management merge, Track A, 3.4 (fixes): the status filter of the Gantt folds the three spellings of "in progress" exactly as WorkspaceController::index() does (lines 129-131: the
 * list behind the Analytics chart), for every call; and, for the unified timeline, it applies to events and milestones in the task vocabulary where it has a meaning.
 */
class GanttStatusFoldingTest extends TestCase
{
    use SpliceWorld;

    private int $project;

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

    private function filed(string $title, ?string $status): int
    {
        $id = $this->task(['task_title' => $title, 'status' => $status]);
        $this->fileTask($this->project, $id);

        return $id;
    }

    /** @return list<string> */
    private function taskKeys(array $query): array
    {
        $response = $this->api('GET', 'task-management/gantt', $this->admin, $query + ['project_id' => $this->project]);
        $this->assertSame(200, $response->status(), $response->getContent());

        return array_values(array_filter(array_column($response->json('data.rows'), 'key'), fn ($k) => str_starts_with($k, 'task:')));
    }

    public function test_in_progress_means_the_three_spellings_the_workspace_list_folds(): void
    {
        $hyphen = $this->filed('Hyphen', 'IN-PROGRESS');
        $space = $this->filed('Space', 'IN PROGRESS');
        $typo = $this->filed('Typo', 'IN-PROGRES');
        $lower = $this->filed('Lower case', 'in-progress');
        $pending = $this->filed('Pending', 'PENDING');
        $done = $this->filed('Done', 'COMPLETED');
        $hold = $this->filed('Hold', 'ON HOLD');
        $none = $this->filed('No status', null);
        $in = ["task:{$hyphen}", "task:{$space}", "task:{$typo}", "task:{$lower}"];

        $this->assertEqualsCanonicalizing($in, $this->taskKeys(['status' => 'IN-PROGRESS']));
        $this->assertEqualsCanonicalizing($in, $this->taskKeys(['status' => 'in-progress']), 'case does not matter');
        $this->assertEqualsCanonicalizing($in, $this->taskKeys(['status' => ['IN-PROGRESS']]));
        $this->assertEqualsCanonicalizing(array_merge($in, ["task:{$done}"]), $this->taskKeys(['status' => ['IN-PROGRESS', 'COMPLETED']]));
        $this->assertEqualsCanonicalizing(["task:{$pending}", "task:{$none}"], $this->taskKeys(['status' => 'PENDING']), 'a task with no status is pending');
        $this->assertSame(["task:{$hold}"], $this->taskKeys(['status' => 'ON HOLD']));
        // The other spellings, asked for by themselves, are asked for exactly (as before).
        $this->assertSame(["task:{$space}"], $this->taskKeys(['status' => 'IN PROGRESS']));
    }

    public function test_the_fold_is_the_same_for_a_person_a_department_and_the_unified_timeline(): void
    {
        $hyphen = $this->filed('Hyphen', 'IN-PROGRESS');
        $space = $this->filed('Space', 'IN PROGRESS');
        $this->filed('Pending', 'PENDING');

        $byPerson = $this->api('GET', 'task-management/gantt', $this->admin, ['assignee_id' => $this->ann, 'status' => 'IN-PROGRESS'])->json('data.rows');
        $this->assertEqualsCanonicalizing(["task:{$hyphen}", "task:{$space}"], array_values(array_filter(array_column($byPerson, 'key'), fn ($k) => str_starts_with($k, 'task:'))));
        $unified = $this->api('GET', 'task-management/gantt', $this->admin, ['all_visible' => 1, 'status' => 'IN-PROGRESS'])->json('data.rows');
        $this->assertEqualsCanonicalizing(["task:{$hyphen}", "task:{$space}"], array_values(array_filter(array_column($unified, 'key'), fn ($k) => str_starts_with($k, 'task:'))));
    }

    public function test_the_unified_timeline_reads_the_status_of_a_milestone_in_the_vocabulary_of_tasks(): void
    {
        $upcoming = $this->milestoneRow($this->project, 'Upcoming', $this->admin);
        $reached = $this->milestoneRow($this->project, 'Reached', $this->admin);
        DB::table('task_management_milestones')->where('id', $reached)->update(['status' => 'COMPLETED']);
        $task = $this->filed('Task', 'PENDING');

        $keys = fn (array $q) => array_column($this->api('GET', 'task-management/gantt', $this->admin, $q + ['project_id' => $this->project, 'include' => 'milestones,unfiled'])->json('data.rows'), 'key');

        $this->assertEqualsCanonicalizing(["project:{$this->project}", "task:{$task}", "milestone:{$upcoming}"], $keys(['status' => 'PENDING']));
        $this->assertEqualsCanonicalizing(["project:{$this->project}", "milestone:{$reached}"], $keys(['status' => 'COMPLETED']));
        $this->assertSame(["project:{$this->project}"], $keys(['status' => 'IN-PROGRESS']), 'nothing there is in progress; the named project is still drawn');
    }

    public function test_a_call_that_asks_for_nothing_new_leaves_milestones_unfiltered_as_it_always_did(): void
    {
        $milestone = $this->milestoneRow($this->project, 'Upcoming', $this->admin);
        $task = $this->filed('Done', 'COMPLETED');
        $this->filed('Pending', 'PENDING');

        $keys = array_column($this->api('GET', 'task-management/gantt', $this->admin, ['project_id' => $this->project, 'status' => 'COMPLETED'])->json('data.rows'), 'key');

        $this->assertEqualsCanonicalizing(["project:{$this->project}", "task:{$task}", "milestone:{$milestone}"], $keys, 'only the tasks are filtered by the status, as before');
    }
}
