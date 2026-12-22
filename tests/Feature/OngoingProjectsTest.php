<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Projects, workstream roll-ups and the dependency map and an ONGOING responsibility (Docs/task-integration/CONTRACT.md C9, C10.1-C10.3; audit AU1 A28-A30, AU3 F17).
 *
 * A responsibility ("look after ABC Industries") belongs to the customer, not to a project: it can never be finished, so linking one would hold the project below 100% for ever, and as a
 * predecessor it would block its successors for ever. What must hold, through the real routes with real tokens:
 *  - every way of linking a task to a project (the owner's own link, the manager's link, the old replace-all) refuses an ongoing task BEFORE writing anything; an ordinary task still links;
 *  - both pickers never list one, and each row of the project picker says where the task came from;
 *  - if one is linked anyway (old data) every project figure and the project's task list ignore it, and the project's task count and its progress count the same tasks;
 *  - a dependency edge refuses one on create and on update; the map's picker does not list one and its nodes carry `source`.
 *
 * Profile ids 9661 (Employee) and 9662 (Admin) come from OngoingCountersWorld.
 */
class OngoingProjectsTest extends TestCase
{
    use OngoingCountersWorld;

    private const SENTENCE = 'This is an ongoing responsibility. It belongs to the customer, not to a project.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCountersWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownCountersWorld();
        parent::tearDown();
    }

    private function linkRows(int $project): int
    {
        return DB::table('task_management_project_tasks')->where('project_id', $project)->count();
    }

    // ── linking is refused before anything is written ────────────────────────────

    public function test_the_owners_own_project_link_refuses_a_responsibility_and_takes_an_ordinary_task(): void
    {
        $project = $this->project();
        DB::table('task_management_project_members')->insert(['project_id' => $project, 'user_id' => $this->ann]);
        $ongoing = $this->ongoingTask();
        $lead = $this->leadTask(['task_allocated_to' => $this->ann]);

        $refused = $this->api('PUT', "my-tasks/{$ongoing}/project", $this->ann, ['project_id' => $project]);
        $refused->assertStatus(422);
        $this->assertSame(self::SENTENCE, $refused->json('message'));
        $this->assertSame(0, $this->linkRows($project), 'nothing was written');

        $this->api('PUT', "my-tasks/{$lead}/project", $this->ann, ['project_id' => $project])->assertStatus(201);
        $this->assertSame(1, $this->linkRows($project), 'a follow-up of a lead is an action and is project work');
    }

    public function test_the_managers_link_and_the_old_replace_all_refuse_a_responsibility(): void
    {
        $project = $this->project();
        $ongoing = $this->ongoingTask();
        $plain = $this->task();

        $attach = $this->api('POST', "projects/{$project}/tasks", $this->admin, ['task_id' => $ongoing]);
        $attach->assertStatus(422);
        $this->assertSame(self::SENTENCE, $attach->json('message'));
        $this->assertSame(0, $this->linkRows($project));

        $this->inProject($project, $plain);
        $sync = $this->api('PUT', "projects/{$project}/tasks", $this->admin, ['task_ids' => [$plain, $ongoing]]);
        $sync->assertStatus(422);
        $this->assertSame(self::SENTENCE, $sync->json('message'));
        $this->assertSame([$plain], DB::table('task_management_project_tasks')->where('project_id', $project)->pluck('task_id')->map(fn ($i) => (int) $i)->all(), 'the replace-all deleted nothing: the refusal came first');

        $this->api('PUT', "projects/{$project}/tasks", $this->admin, ['task_ids' => [$plain]])->assertOk();
        $this->api('POST', "projects/{$project}/tasks", $this->admin, ['task_id' => $this->task(['task_title' => 'Second'])])->assertStatus(201);
    }

    // ── the pickers ──────────────────────────────────────────────────────────────

    public function test_the_project_pickers_never_list_a_responsibility_and_say_where_a_task_came_from(): void
    {
        $project = $this->project();
        $ongoing = $this->ongoingTask();
        $lead = $this->leadTask();
        $plain = $this->task();

        $rows = collect($this->api('GET', "projects/{$project}/linkable-tasks", $this->admin)->assertOk()->json('data.tasks'))->keyBy('id');

        $this->assertArrayNotHasKey((string) $ongoing, $rows->all());
        $this->assertSame('action', $rows[(string) $lead]['source']['kind']);
        $this->assertSame('lead', $rows[(string) $lead]['source']['type']);
        $this->assertNull($rows[(string) $plain]['source']);

        $options = collect($this->api('GET', 'projects/options', $this->admin)->assertOk()->json('data.tasks'))->pluck('id')->map(fn ($i) => (string) $i)->all();
        $this->assertNotContains((string) $ongoing, $options);
        $this->assertContains((string) $plain, $options);
    }

    // ── a responsibility linked by old data is ignored by every figure ───────────

    public function test_project_figures_and_task_list_ignore_a_responsibility_that_is_linked_anyway(): void
    {
        $project = $this->project();
        $done = $this->task(['status' => 'COMPLETED']);
        $open = $this->task();
        $ongoing = $this->ongoingTask();
        foreach ([$done, $open, $ongoing] as $id) {
            $this->inProject($project, $id);
        }

        $row = collect($this->api('GET', 'projects', $this->admin)->assertOk()->json('data.projects'))->firstWhere('id', (string) $project);

        $this->assertSame(2, $row['tasks_total']);
        $this->assertSame(1, $row['tasks_completed']);
        $this->assertSame(50, $row['progress'], 'one of the two real tasks is done; the responsibility cannot hold it below 100% for ever');
        $this->assertSame(2, $row['progress_basis']['tasks']['total']);

        $detail = $this->api('GET', "projects/{$project}", $this->admin)->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([(string) $done, (string) $open], array_column($detail['tasks'], 'id'), 'the project page lists what the card counts');
    }

    public function test_the_task_count_and_the_progress_of_a_project_count_the_same_tasks(): void
    {
        $project = $this->project();
        $thisYear = $this->task(['status' => 'COMPLETED']);
        $lastYear = $this->task(['SYEAR' => '2024']);
        $otherOrganisation = $this->task(['sub_institute_id' => $this->OTHER_T]);
        foreach ([$thisYear, $lastYear, $otherOrganisation] as $id) {
            $this->inProject($project, $id);
        }

        $row = collect($this->api('GET', 'projects', $this->admin)->assertOk()->json('data.projects'))->firstWhere('id', (string) $project);

        $this->assertSame(1, $row['tasks_total']);
        $this->assertSame(1, $row['progress_basis']['tasks']['total'], 'the progress used to count a task of another year and of another organisation');
        $this->assertSame(100, $row['progress']);
    }

    // ── dependencies ─────────────────────────────────────────────────────────────

    private function edge(array $over = []): array
    {
        return $over + ['dependency_type' => 'FS', 'lag_days' => 0];
    }

    public function test_a_dependency_edge_refuses_a_responsibility_on_create_and_on_update(): void
    {
        $project = $this->project();
        $a = $this->task();
        $b = $this->task(['task_title' => 'B']);
        $c = $this->task(['task_title' => 'C']);
        $ongoing = $this->ongoingTask();
        foreach ([$a, $b, $c, $ongoing] as $id) {
            $this->inProject($project, $id);
        }

        $asPredecessor = $this->api('POST', 'dependencies', $this->admin, $this->edge(['predecessor_task_id' => $ongoing, 'successor_task_id' => $a]));
        $asPredecessor->assertStatus(422);
        $this->assertSame('This is an ongoing responsibility. It cannot wait for other work or hold it up.', $asPredecessor->json('message'));
        $this->api('POST', 'dependencies', $this->admin, $this->edge(['predecessor_task_id' => $a, 'successor_task_id' => $ongoing]))->assertStatus(422);
        $this->assertSame(0, DB::table('task_management_dependencies')->count());

        $created = $this->api('POST', 'dependencies', $this->admin, $this->edge(['predecessor_task_id' => $a, 'successor_task_id' => $b]))->assertStatus(201);
        $id = (int) $created->json('data.id');
        $this->api('PUT', "dependencies/{$id}", $this->admin, $this->edge(['predecessor_task_id' => $a, 'successor_task_id' => $ongoing]))->assertStatus(422);
        $this->assertSame($b, (int) DB::table('task_management_dependencies')->where('id', $id)->value('successor_task_id'), 'the edge was left as it was');
        $this->api('PUT', "dependencies/{$id}", $this->admin, $this->edge(['predecessor_task_id' => $a, 'successor_task_id' => $c]))->assertOk();
    }

    public function test_the_dependency_map_does_not_offer_a_responsibility_and_its_nodes_say_where_a_task_came_from(): void
    {
        $project = $this->project();
        $lead = $this->leadTask();
        $plain = $this->task();
        $ongoing = $this->ongoingTask();
        foreach ([$lead, $plain] as $id) {
            $this->inProject($project, $id);
        }
        $this->api('POST', 'dependencies', $this->admin, $this->edge(['predecessor_task_id' => $lead, 'successor_task_id' => $plain]))->assertStatus(201);

        $data = $this->api('GET', 'dependencies', $this->admin)->assertOk()->json('data');

        $picker = collect($data['options']['tasks'])->pluck('id')->map(fn ($i) => (string) $i)->all();
        $this->assertNotContains((string) $ongoing, $picker);
        $this->assertContains((string) $lead, $picker);

        $nodes = collect($data['tasks'])->keyBy('id');
        $this->assertSame('lead', $nodes[(string) $lead]['source']['type']);
        $this->assertSame('action', $nodes[(string) $lead]['source']['kind']);
        $this->assertNull($nodes[(string) $plain]['source']);
    }
}
