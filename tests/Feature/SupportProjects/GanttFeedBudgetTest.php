<?php

namespace Tests\Feature\SupportProjects;

use App\Services\TaskManagement\GanttFeedService;
use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The QUERY BUDGET of the Gantt feed: it answers with the same number of queries for 40 tasks as for 400, whoever asks, and the number is small.
 *
 * (This file was GanttFeedTicketsAndBudgetTest. The ticket ROWS it also tested went with the Support Projects sub-module; a task that stands for a ticket is a task row like any other and is
 * covered by ProjectManagement/GanttTypesLensTest. The folder keeps the name of the effort that built the test world.)
 */
class GanttFeedBudgetTest extends TestCase
{
    use SupportProjectsWorld;

    private int $viewer;       // runs the projects

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);
        $this->viewer = $this->pm;
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    /** @return array{queries:int, feed:array<string,mixed>, sql:list<string>} the number of queries one build costs (the HTTP wrapper's token check excluded) */
    private function measure(int $as, array $filters): array
    {
        // The steady state of a running host: whether linked tasks are on is already known; it is asked once a minute, not on every request.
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

    private function runBy(string $name): int
    {
        return $this->project(['name' => $name, 'created_by' => $this->viewer, 'manager_id' => $this->viewer]);
    }

    public function test_the_feed_costs_the_same_number_of_queries_for_40_tasks_as_for_400_and_at_most_eight(): void
    {
        // The ordinary configuration: linked tasks off (as on live), every part asked for, milestones present, a viewer who runs the project.
        $small = $this->runBy('Small');
        $large = $this->runBy('Large');
        $this->bulk(40, $small);
        $this->bulk(400, $large);
        foreach ([$small, $large] as $project) {
            DB::table('task_management_milestones')->insert(['project_id' => $project, 'name' => 'Go live', 'target_date' => '2027-01-31', 'status' => 'UPCOMING', 'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);
        }

        $a = $this->measure($this->viewer, ['project_ids' => [$small]]);
        $b = $this->measure($this->viewer, ['project_ids' => [$large]]);

        $this->assertCount(40 + 1 + 3 + 1, $a['feed']['rows'], '1 project, 3 workstreams, 40 tasks, 1 milestone');
        $this->assertCount(400 + 1 + 3 + 1, $b['feed']['rows']);
        $this->assertGreaterThan(0, count($b['feed']['dependencies']));
        $this->assertSame($a['queries'], $b['queries'], "40 and 400 tasks cost the same number of queries:\n" . implode("\n", $b['sql']));
        $this->assertLessThanOrEqual(8, $b['queries'], "at most 8 queries:\n" . implode("\n", $b['sql']));
    }

    public function test_the_cost_does_not_depend_on_who_asks_or_on_how_much_there_is_to_say(): void
    {
        $project = $this->runBy('Many');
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

    public function test_with_linked_tasks_on_and_several_projects_the_cost_is_still_flat(): void
    {
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
        $first = $this->project(['name' => 'First']);
        $second = $this->runBy('Second');
        $this->bulk(20, $first);
        $this->bulk(20, $second);
        $legacy = $this->task(['task_title' => 'In two projects']);
        $this->fileTask($first, $legacy);
        $this->fileTask($second, $legacy);
        $few = $this->measure($this->admin, ['project_ids' => [$first, $second]])['queries'];

        $this->bulk(200, $first);
        $this->bulk(200, $second);
        $many = $this->measure($this->admin, ['project_ids' => [$first, $second]])['queries'];

        $this->assertSame($few, $many, 'several projects, linked tasks on, a task in two projects: still flat');
        $this->assertLessThanOrEqual(10, $many);
    }
}
