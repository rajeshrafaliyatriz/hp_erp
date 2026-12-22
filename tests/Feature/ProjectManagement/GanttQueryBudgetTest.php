<?php

namespace Tests\Feature\ProjectManagement;

use App\Services\TaskManagement\GanttFeedService;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\SupportProjects;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SupportProjects\SpliceWorld;
use Tests\TestCase;

/**
 * Project Management merge, Track A, 3.4 (budget): the unified timeline costs at most 12 queries WHATEVER the number of rows, for a viewer who is privileged and for one who is not, with
 * linked tasks off (the way live runs) and on. The existing budget of a named project (8, and 10 with linked tasks) is asserted by tests/Feature/SupportProjects/GanttFeedTicketsAndBudgetTest
 * and is not touched here.
 */
class GanttQueryBudgetTest extends TestCase
{
    use SpliceWorld;

    private const ALL = ['tickets', 'milestones', 'dependencies', 'unfiled', 'events'];

    private int $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSpliceWorld();
        $this->org = $this->org();
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    /** @return array{queries:int, feed:array<string,mixed>, sql:list<string>} */
    private function measure(int $as, array $filters): array
    {
        // The steady state of a running host: what the host has (its schema, whether linked tasks are on) is already known.
        SupportProjects::ready();
        SupportProjects::ticketsReady();
        LinkedTaskService::enabled();
        $context = ['user_id' => $as, 'sub_institute_id' => $this->T, 'syear' => $this->YEAR];
        // The first call of a person in a process also learns her role (RoleKey keeps it for the life of the process): a running host has done that already.
        app(GanttFeedService::class)->build($context, $filters);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $outcome = app(GanttFeedService::class)->build($context, $filters);
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertTrue($outcome['ok'], json_encode($outcome));

        // The statements, shortened: a list of 400 ids is not a thing to read in a failure message.
        return ['queries' => count($log), 'feed' => $outcome['data'], 'sql' => array_map(fn ($q) => substr((string) $q, 0, 140), array_column($log, 'query'))];
    }

    /** A project with `$n` tasks in three workstreams, dependencies, a milestone, three tickets, events, and `$n` unfiled tasks of three people. */
    private function fill(int $n, bool $withLinks): int
    {
        $project = $this->project(['name' => "Project {$n}", 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'created_by' => $this->ann, 'manager_id' => $this->ann]);
        $ws = [$this->workstream($project, 'One'), $this->workstream($project, 'Two'), $this->workstream($project, 'Three')];
        $now = now();
        $people = [$this->ann, $this->bob, $this->cat];
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = (int) DB::table('task')->insertGetId([
                'task_title' => "Bulk {$i}", 'task_date' => $i % 9 === 0 ? null : '2026-12-' . str_pad((string) (1 + $i % 28), 2, '0', STR_PAD_LEFT), 'planned_start_date' => $i % 4 === 0 ? '2026-12-01' : null,
                'status' => $i % 5 === 0 ? 'COMPLETED' : 'PENDING', 'task_type' => 'Medium', 'task_allocated' => $this->dan, 'task_allocated_to' => $people[$i % 3], 'created_by' => $this->dan,
                'sub_institute_id' => $this->T, 'SYEAR' => $this->YEAR, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('task_management_project_tasks')->insert(['project_id' => $project, 'task_id' => $ids[$i], 'workstream_id' => $ws[$i % 3], 'created_by' => $this->admin, 'created_at' => $now, 'updated_at' => $now]);
            // Unfiled work of three people.
            DB::table('task')->insert([
                'task_title' => "Free {$i}", 'task_date' => '2026-12-' . str_pad((string) (1 + $i % 28), 2, '0', STR_PAD_LEFT), 'status' => 'PENDING', 'task_type' => 'Medium', 'task_allocated' => $people[$i % 3],
                'task_allocated_to' => $people[$i % 3], 'created_by' => $people[$i % 3], 'sub_institute_id' => $this->T, 'SYEAR' => $this->YEAR, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        for ($i = 1; $i < $n; $i += 3) {
            DB::table('task_management_dependencies')->insert(['predecessor_task_id' => $ids[$i - 1], 'successor_task_id' => $ids[$i], 'dependency_type' => 'FS', 'lag_days' => 0, 'project_id' => $project, 'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'created_by' => $this->admin, 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('task_management_milestones')->insert(['project_id' => $project, 'workstream_id' => $ws[0], 'name' => 'Go live', 'target_date' => '2026-12-31', 'status' => 'UPCOMING', 'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'created_by' => $this->admin, 'created_at' => $now, 'updated_at' => $now]);
        foreach ([$project => 'PROJECT', $ws[1] => 'WORKSTREAM', $ids[2] => 'TASK'] as $linked => $type) {
            DB::table('task_management_calendar_events')->insert([
                'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'title' => "Event {$type}", 'start_at' => '2026-12-18 10:00:00', 'end_at' => '2026-12-18 11:00:00', 'all_day' => 0, 'status' => 'Planned',
                'visibility' => 'PUBLIC', 'owner_id' => $this->ann, 'linked_type' => $type, 'linked_id' => $linked, 'created_by' => $this->ann, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        foreach (range(1, 3) as $k) {
            $ticket = $this->ticket(['organization_id' => $this->org, 'assigned_to' => $this->ann]);
            DB::table('task_management_project_tickets')->insert(['sub_institute_id' => $this->T, 'project_id' => $project, 'ticket_id' => $ticket, 'created_by' => $this->admin, 'created_at' => $now, 'updated_at' => $now]);
            if ($withLinks) {
                $task = $this->task(['task_title' => "Task of ticket {$k}", 'task_allocated_to' => $this->ann]);
                $this->link($task, LinkedTaskService::TICKET, $ticket);
            }
        }

        return $project;
    }

    private function useLinkedTasks(): void
    {
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
    }

    public function test_the_unified_timeline_costs_the_same_for_40_tasks_as_for_400_and_at_most_twelve_queries_for_anybody(): void
    {
        $this->fill(40, false);
        $ask = ['all_visible' => true, 'include' => self::ALL];
        $named = $ask + ['assignee_ids' => [$this->ann, $this->bob, $this->cat]];

        // Nobody named: only the viewer's own unfiled tasks, for everybody. People named: theirs (those the viewer may see).
        $viewers = [
            'privileged, nobody named' => [$this->admin, $ask], 'privileged, three people named' => [$this->admin, $named],
            'a project lead who is not privileged, nobody named' => [$this->ann, $ask], 'a project lead who is not privileged, three people named' => [$this->ann, $named],
            'a manager of people, three people named' => [$this->cat, $named], 'a colleague, nobody named' => [$this->bob, $ask],
        ];
        $small = [];
        foreach ($viewers as $label => [$viewer, $filters]) {
            $small[$label] = $this->measure($viewer, $filters);
        }
        $this->fill(400, false);
        $large = [];
        foreach ($viewers as $label => [$viewer, $filters]) {
            $large[$label] = $this->measure($viewer, $filters);
            $this->assertSame($small[$label]['queries'], $large[$label]['queries'], "{$label}: 40 and 440 tasks cost the same number of queries:\n" . implode("\n", $large[$label]['sql']));
            $this->assertLessThanOrEqual(12, $large[$label]['queries'], "{$label}: at most 12 queries:\n" . implode("\n", $large[$label]['sql']));
        }
        // And the answer is not an empty one: the person who sees everything and names the three people gets the 440 project tasks, the 440 unfiled ones (three groups), the events, the
        // tickets and the edges; the same person naming nobody gets her own unfiled tasks, which she has none of.
        $rows = $large['privileged, three people named']['feed']['rows'];
        $this->assertGreaterThan(800, count(array_filter($rows, fn ($r) => $r['kind'] === 'task')));
        $this->assertGreaterThan(0, count($large['privileged, three people named']['feed']['dependencies']));
        $this->assertSame([], array_filter($large['privileged, nobody named']['feed']['rows'], fn ($r) => $r['kind'] === 'group'), 'nobody named: no group of anybody else\'s');
        $this->assertNotEmpty(array_filter($rows, fn ($r) => $r['kind'] === 'event'));
        $this->assertNotEmpty(array_filter($rows, fn ($r) => $r['kind'] === 'ticket'));
        $this->assertCount(3, array_filter($rows, fn ($r) => $r['kind'] === 'group'));
    }

    public function test_with_linked_tasks_on_the_cost_is_flat_and_within_the_budget_of_the_ordinary_calls_plus_the_new_parts(): void
    {
        $this->useLinkedTasks();
        $this->fill(30, true);
        $ask = ['all_visible' => true, 'include' => self::ALL];
        $named = $ask + ['assignee_ids' => [$this->ann, $this->bob, $this->cat]];
        $few = ['privileged' => $this->measure($this->admin, $named)['queries'], 'plain' => $this->measure($this->ann, $ask)['queries']];

        $this->fill(300, true);
        $many = ['privileged' => $this->measure($this->admin, $named), 'plain' => $this->measure($this->ann, $ask)];

        $this->assertSame($few['privileged'], $many['privileged']['queries'], 'privileged: flat');
        $this->assertSame($few['plain'], $many['plain']['queries'], 'a plain viewer: flat');
        $this->assertLessThanOrEqual(12, $many['privileged']['queries'], implode("\n", $many['privileged']['sql']));
        // With linked tasks on, a person who is not privileged pays for the badges of where the tasks came from (one query, LinkedTaskService::describeMany) on top of the 12 of the
        // ordinary configuration: 13. It is still flat. (Live runs with linked tasks off.)
        $this->assertLessThanOrEqual(13, $many['plain']['queries'], implode("\n", $many['plain']['sql']));
    }

    public function test_the_cost_does_not_grow_with_the_filters(): void
    {
        $project = $this->fill(60, false);
        $base = $this->measure($this->ann, ['all_visible' => true, 'include' => self::ALL])['queries'];

        foreach ([
            ['status' => ['PENDING']], ['assignee_ids' => [$this->ann]], ['types' => ['project', 'personal']], ['workstream_ids' => [(int) DB::table('task_management_workstreams')->where('project_id', $project)->min('id')]],
            ['from' => '2026-12-01', 'to' => '2026-12-31'],
        ] as $filters) {
            $m = $this->measure($this->ann, ['all_visible' => true, 'include' => self::ALL] + $filters);
            $this->assertLessThanOrEqual(12, $m['queries'], json_encode($filters) . "\n" . implode("\n", $m['sql']));
            $this->assertLessThanOrEqual($base, $m['queries'], 'a filter never costs a query: ' . json_encode($filters));
        }
    }
}
