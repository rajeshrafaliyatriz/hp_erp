<?php

namespace Tests\Feature\SupportProjects;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * WP-A8: the dependency lines of the Gantt feed (CONTRACT D6). Each edge carries its `state` (ok | violated | incomplete) computed from the dates the two tasks have NOW, and the date its
 * type and lag imply; nothing is stored and no date is ever moved.
 *
 * THE LEAD'S THREE REAL-DATA CASES (15 Dec 2026, measured on both hosts) are tests here, by name:
 *   1. dependencies that point at a SOFT-DELETED task exist (tenant 6, ids 21 and 22): skipped, not counted, no error;
 *   2. dependencies whose two tasks share NO project exist (tenant 3, ids 1 and 2: one with project_id NULL, one naming a project the tasks are no longer both in): skipped, never an
 *      invented project, never an exception;
 *   3. 19 of the 22 real FS edges join tasks with the SAME due date and no start dates: `incomplete`, never `violated`; the fixture has exactly that shape.
 */
class GanttFeedDependenciesTest extends TestCase
{
    use SupportProjectsWorld;

    private int $support;
    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);
        $org = $this->org();
        $this->support = $this->project(['name' => 'Rollout', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $org, 'created_by' => $this->pm, 'manager_id' => $this->pm]);
        $this->other = $this->project(['name' => 'Another project']);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    private function feed(array $query = []): array
    {
        $response = $this->api('GET', 'task-management/gantt', $this->admin, $query + ['project_id' => $this->support]);
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->json('data');
    }

    private function filed(array $task, ?int $project = null): int
    {
        $id = $this->task($task);
        $this->fileTask($project ?? $this->support, $id);

        return $id;
    }

    /** @return array<string,array<string,mixed>> the feed's edges by id */
    private function edges(array $feed): array
    {
        return array_column($feed['dependencies'], null, 'id');
    }

    // ── DT-14 / DT-15 as the feed shows them ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_edge_between_two_dated_tasks_says_ok_or_violated_and_the_date_it_implies(): void
    {
        $p = $this->filed(['planned_start_date' => '2026-12-14', 'task_date' => '2026-12-16']);
        $fine = $this->filed(['planned_start_date' => '2026-12-17', 'task_date' => '2026-12-20']);
        $tooEarly = $this->filed(['planned_start_date' => '2026-12-16', 'task_date' => '2026-12-20']);
        $a = $this->dependency($p, $fine, 'FS', 0, $this->support);
        $b = $this->dependency($p, $tooEarly, 'FS', 0, $this->support);

        $edges = $this->edges($this->feed());

        $this->assertSame(['ok', '2026-12-17'], [$edges[(string) $a]['state'], $edges[(string) $a]['implied_date']]);
        $this->assertSame(['violated', '2026-12-17'], [$edges[(string) $b]['state'], $edges[(string) $b]['implied_date']]);
        $this->assertSame(['FS', 0, (string) $p, (string) $fine, "task:{$p}", "task:{$fine}", (string) $this->support], [
            $edges[(string) $a]['type'], $edges[(string) $a]['lag_days'], $edges[(string) $a]['predecessor'], $edges[(string) $a]['successor'],
            $edges[(string) $a]['predecessor_key'], $edges[(string) $a]['successor_key'], $edges[(string) $a]['project_id'],
        ]);
        $this->assertTrue($edges[(string) $a]['blocking'], 'both tasks open: the successor waits');
    }

    public function test_the_feed_never_moves_a_date_to_fix_an_edge(): void
    {
        $p = $this->filed(['planned_start_date' => '2026-12-20', 'task_date' => '2026-12-22']);
        $s = $this->filed(['planned_start_date' => '2026-12-17', 'task_date' => '2026-12-19']);
        $this->dependency($p, $s, 'FS', 0, $this->support);
        $before = DB::table('task')->whereIn('id', [$p, $s])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->assertSame('violated', $this->feed()['dependencies'][0]['state']);

        $this->assertSame($before, DB::table('task')->whereIn('id', [$p, $s])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
    }

    // ── the lead's case 3: the real census of finish-to-start edges ───────────────────────────────────────────────────────────────────────

    public function test_the_real_census_19_same_day_edges_with_no_starts_are_incomplete_and_only_the_one_contradiction_is_violated(): void
    {
        $edgeIds = ['same' => [], 'after' => [], 'before' => null, 'ss' => null];
        // 19 edges: the SAME due date, no start date on either end (SP-17).
        foreach (range(1, 19) as $n) {
            $day = '2026-12-' . str_pad((string) (1 + $n % 28), 2, '0', STR_PAD_LEFT);
            $edgeIds['same'][] = $this->dependency($this->filed(['task_title' => "Pred {$n}", 'task_date' => $day, 'planned_start_date' => null]), $this->filed(['task_title' => "Succ {$n}", 'task_date' => $day, 'planned_start_date' => null]), 'FS', 0, $this->support);
        }
        // 2 edges: the successor is due AFTER the predecessor.
        foreach ([1, 2] as $n) {
            $edgeIds['after'][] = $this->dependency($this->filed(['task_date' => '2026-12-10', 'planned_start_date' => null]), $this->filed(['task_date' => '2026-12-1' . (3 + $n), 'planned_start_date' => null]), 'FS', 0, $this->support);
        }
        // 1 edge: the successor is due BEFORE the predecessor.
        $edgeIds['before'] = $this->dependency($this->filed(['task_date' => '2026-12-20', 'planned_start_date' => null]), $this->filed(['task_date' => '2026-12-18', 'planned_start_date' => null]), 'FS', 0, $this->support);
        // The one SS edge with a lag of 6 and no start date on either end.
        $edgeIds['ss'] = $this->dependency($this->filed(['task_date' => '2026-12-12', 'planned_start_date' => null]), $this->filed(['task_date' => '2026-12-22', 'planned_start_date' => null]), 'SS', 6, $this->support);

        $feed = $this->feed();
        $edges = $this->edges($feed);

        $this->assertCount(23, $feed['dependencies'], 'the 23 real edges');
        $states = array_count_values(array_column($feed['dependencies'], 'state'));
        $this->assertSame(['incomplete' => 22, 'violated' => 1], $states, 'a naive check would have called 20 of the 22 FS edges violated; here exactly one is');
        foreach ($edgeIds['same'] as $id) {
            $this->assertSame('incomplete', $edges[(string) $id]['state'], "edge {$id}: same due date, no start dates");
        }
        foreach ($edgeIds['after'] as $id) {
            $this->assertSame('incomplete', $edges[(string) $id]['state']);
        }
        $this->assertSame('violated', $edges[(string) $edgeIds['before']]['state']);
        $this->assertSame('incomplete', $edges[(string) $edgeIds['ss']]['state']);
        $this->assertSame('SS', $edges[(string) $edgeIds['ss']]['type']);
        $this->assertNull($edges[(string) $edgeIds['ss']]['implied_date'], 'no start date on the predecessor: no date can be implied');
    }

    // ── the lead's case 1: a dependency that points at a soft-deleted task ───────────────────────────────────────────────────────────────

    public function test_dependencies_that_point_at_a_deleted_task_are_skipped_without_an_error_and_are_not_counted(): void
    {
        $alive = $this->filed(['task_title' => 'Alive']);
        $alive2 = $this->filed(['task_title' => 'Alive too']);
        $deletedSuccessor = $this->filed(['task_title' => 'Deleted successor', 'deleted_at' => now()]);
        $deletedPredecessor = $this->filed(['task_title' => 'Deleted predecessor', 'deleted_at' => now()]);
        $good = $this->dependency($alive, $alive2, 'FS', 0, $this->support);
        $this->dependency($alive, $deletedSuccessor, 'FS', 0, $this->support);          // tenant 6, id 21
        $this->dependency($deletedPredecessor, $alive2, 'FS', 0, $this->support);        // tenant 6, id 22
        $this->dependency($deletedPredecessor, $deletedSuccessor, 'FS', 0, $this->support);

        $feed = $this->feed();

        $this->assertSame([(string) $good], array_column($feed['dependencies'], 'id'), 'only the edge between two live tasks is drawn');
        $this->assertNotContains("task:{$deletedSuccessor}", array_column($feed['rows'], 'key'));
        $this->assertSame(1, count($feed['dependencies']), 'and not counted');
        $this->assertSame(4, DB::table('task_management_dependencies')->count(), 'the stored edges are untouched: the feed only reads');
    }

    public function test_an_edge_to_a_task_that_does_not_exist_at_all_or_to_itself_or_of_another_organisation_is_skipped_too(): void
    {
        $a = $this->filed([]);
        $b = $this->filed([]);
        $foreign = $this->task(['sub_institute_id' => $this->OTHER_T]);
        $good = $this->dependency($a, $b, 'FS', 0, $this->support);
        $this->dependency($a, 987654, 'FS', 0, $this->support);                     // a task that was never there
        DB::table('task_management_dependencies')->insert(['predecessor_task_id' => $a, 'successor_task_id' => $a, 'dependency_type' => 'FS', 'lag_days' => 0, 'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'created_by' => $this->admin]);
        $this->dependency($a, $foreign, 'FS', 0, null, $this->T);                   // one end belongs to another organisation

        $this->assertSame([(string) $good], array_column($this->feed()['dependencies'], 'id'));
    }

    // ── the lead's case 2: edges between tasks that share no project ─────────────────────────────────────────────────────────────────────

    public function test_edges_between_tasks_that_share_no_project_are_skipped_and_no_project_is_invented(): void
    {
        $x = $this->filed(['task_title' => 'X in the Support Project'], $this->support);
        $y = $this->filed(['task_title' => 'Y in the other project'], $this->other);
        $shared1 = $this->filed(['task_title' => 'Shares a project 1'], $this->support);
        $shared2 = $this->filed(['task_title' => 'Shares a project 2'], $this->support);
        // tenant 3, id 1: project_id NULL, and the two tasks share no project
        $nullProject = $this->dependency($x, $y, 'FS', 0, null);
        // tenant 3, id 2: it names a project the two are no longer both in (X is in it; Y is not)
        $stale = $this->dependency($y, $x, 'FS', 0, $this->support);
        // The control group: NULL project_id but the two DO share a project: drawn, with the project they share (derived, not invented).
        $derived = $this->dependency($shared1, $shared2, 'FS', 0, null);
        // And one whose stored project is stale although they share ANOTHER one: drawn with the shared one.
        $staleButShared = $this->dependency($shared2, $shared1, 'SS', 0, $this->other);

        $feed = $this->feed(['project_ids' => [$this->support, $this->other]]);

        $edges = $this->edges($feed);
        $this->assertArrayNotHasKey((string) $nullProject, $edges, 'no shared project, project_id NULL: skipped');
        $this->assertArrayNotHasKey((string) $stale, $edges, 'it names a project the tasks are not both in: skipped');
        $this->assertSame((string) $this->support, $edges[(string) $derived]['project_id'], 'derived from what the two tasks share');
        $this->assertSame((string) $this->support, $edges[(string) $staleButShared]['project_id'], 'the stored project is stale: the one they really share is reported');
        $this->assertCount(2, $feed['dependencies']);
        // Nothing was written to repair or "complete" them.
        $this->assertNull(DB::table('task_management_dependencies')->where('id', $nullProject)->value('project_id'));
        $this->assertSame($this->support, (int) DB::table('task_management_dependencies')->where('id', $stale)->value('project_id'));
    }

    public function test_an_edge_with_one_end_the_viewer_may_not_see_is_not_drawn(): void
    {
        $this->addMember($this->support, $this->bob);
        $visible = $this->filed(['task_title' => 'Visible']);
        $private = $this->filed(['task_title' => 'Private of the manager', 'task_allocated_to' => $this->pm, 'visibility' => 'PRIVATE']);
        $edge = $this->dependency($visible, $private, 'FS', 0, $this->support);

        $asBob = $this->api('GET', 'task-management/gantt', $this->bob, ['project_id' => $this->support])->assertOk()->json('data');
        $asManager = $this->api('GET', 'task-management/gantt', $this->pm, ['project_id' => $this->support])->assertOk()->json('data');

        $this->assertSame([], $asBob['dependencies'], 'the line would show the private task\'s dates');
        $this->assertSame([(string) $edge], array_column($asManager['dependencies'], 'id'));
    }

    public function test_the_dependencies_can_be_left_out(): void
    {
        $a = $this->filed([]);
        $b = $this->filed([]);
        $this->dependency($a, $b, 'FS', 0, $this->support);

        $this->assertSame([], $this->feed(['include' => 'milestones'])['dependencies']);
        $this->assertSame([], $this->feed(['include' => 'none'])['dependencies']);
        $this->assertCount(1, $this->feed(['include' => 'dependencies'])['dependencies']);
        $this->assertCount(1, $this->feed()['dependencies'], 'all three by default');
    }
}
