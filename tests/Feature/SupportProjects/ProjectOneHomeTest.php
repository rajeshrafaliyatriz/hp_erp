<?php

namespace Tests\Feature\SupportProjects;

use App\Services\TaskManagement\ProjectTaskLinker;
use App\Services\TaskManagement\SupportProjects;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * WP-A7 / CONTRACT D2: a task has ONE HOME. Implementation work is filed in the Support Project and nowhere else; the link between the two projects is project-to-project.
 *
 * `task_management_project_tasks` allows a task in several projects, but its readers label such a task with the LOWER project id and the report builder's join repeats its row, so a task
 * in a Support Project and in its main project would be counted twice and named after the wrong one. The rule is asked by EVERY writer of a project link this effort owns: the person's own
 * task (`PUT /my-tasks/{id}/project`, ProjectTaskLinker), the manager's attach (`POST /projects/{id}/tasks`) and the deprecated whole-list replace (`PUT /projects/{id}/tasks`).
 * Between two ordinary projects nothing changes: the one real two-project task keeps working.
 */
class ProjectOneHomeTest extends TestCase
{
    use SupportProjectsWorld;

    private int $main;
    private int $support;
    private int $otherSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);
        $org = $this->org();
        // The administrator creates them all (so the privileged routes may act on them) and Ann, the assignee of every task, is on the team of each.
        $this->main = $this->project(['name' => 'Main project']);
        $this->support = $this->project(['name' => 'Customer rollout', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $org, 'parent_project_id' => $this->main]);
        $this->otherSupport = $this->project(['name' => 'Another rollout', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $org]);
        foreach ([$this->main, $this->support, $this->otherSupport] as $project) {
            $this->addMember($project, $this->ann);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    /** The three doors through which a project link is written; each returns the response and is called as the person who may use it. */
    private function door(string $door, int $project, int $task, ?int $workstream = null)
    {
        return match ($door) {
            'my task' => $this->api('PUT', "task-management/my-tasks/{$task}/project", $this->ann, ['project_id' => $project, 'workstream_id' => $workstream]),
            'attach' => $this->api('POST', "task-management/projects/{$project}/tasks", $this->admin, ['task_id' => $task, 'workstream_id' => $workstream]),
            'sync' => $this->api('PUT', "task-management/projects/{$project}/tasks", $this->admin, ['task_ids' => [$task]]),
        };
    }

    /** @return array<int,list<int>> project id => the task ids filed in it */
    private function filing(): array
    {
        $out = [];
        foreach (DB::table('task_management_project_tasks')->orderBy('id')->get() as $row) {
            $out[(int) $row->project_id][] = (int) $row->task_id;
        }

        return $out;
    }

    /** @return list<array{string}> */
    public static function doors(): array
    {
        return [['my task'], ['attach'], ['sync']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('doors')]
    public function test_a_task_that_is_filed_nowhere_goes_into_a_support_project(string $door): void
    {
        $task = $this->task();

        $this->door($door, $this->support, $task)->assertSuccessful();

        $this->assertSame([$this->support => [$task]], $this->filing());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('doors')]
    public function test_a_task_that_is_in_another_project_is_not_filed_into_a_support_project_and_says_where_it_is(string $door): void
    {
        $task = $this->task();
        $this->fileTask($this->main, $task);

        $response = $this->door($door, $this->support, $task);

        $response->assertStatus(422)->assertJsonPath('message', 'This task already belongs to Main project.');
        $this->assertSame([$this->main => [$task]], $this->filing(), 'nothing was written');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('doors')]
    public function test_a_task_that_lives_in_a_support_project_is_not_filed_into_a_second_project(string $door): void
    {
        $task = $this->task();
        $this->fileTask($this->support, $task);

        $this->door($door, $this->main, $task)->assertStatus(422)->assertJsonPath('message', 'This task belongs to the Support Project Customer rollout.');
        $this->door($door, $this->otherSupport, $task)->assertStatus(422)->assertJsonPath('message', 'This task already belongs to Customer rollout.');

        $this->assertSame([$this->support => [$task]], $this->filing());
    }

    public function test_filing_a_task_into_the_project_it_is_already_in_moves_it_between_workstreams_and_is_not_a_second_home(): void
    {
        $task = $this->task();
        $first = $this->workstream($this->support, 'First');
        $second = $this->workstream($this->support, 'Second');
        $this->fileTask($this->support, $task, $first);

        $this->door('my task', $this->support, $task, $second)->assertSuccessful();
        $this->door('attach', $this->support, $task, $first)->assertSuccessful();

        $this->assertSame([$this->support => [$task]], $this->filing());
        $this->assertSame($first, (int) DB::table('task_management_project_tasks')->where('task_id', $task)->value('workstream_id'));
    }

    public function test_between_two_ordinary_projects_a_task_may_still_be_in_both_as_it_always_could(): void
    {
        $second = $this->project(['name' => 'Second ordinary project']);
        $this->addMember($second, $this->ann);
        $task = $this->task();
        $this->fileTask($this->main, $task);

        $this->door('my task', $second, $task)->assertSuccessful();

        $this->assertSame([$this->main => [$task], $second => [$task]], $this->filing());
    }

    public function test_a_task_leaves_one_support_project_for_another_by_being_taken_out_first(): void
    {
        $task = $this->task();
        $this->fileTask($this->support, $task);

        $this->api('PUT', "task-management/my-tasks/{$task}/project", $this->ann, ['project_id' => null])->assertOk()->assertJsonPath('data.removed', 1);
        $this->door('my task', $this->otherSupport, $task)->assertSuccessful();

        $this->assertSame([$this->otherSupport => [$task]], $this->filing());
    }

    public function test_a_refused_list_replace_deletes_nothing(): void
    {
        $kept = $this->task();
        $homed = $this->task();
        $this->fileTask($this->support, $kept);
        $this->fileTask($this->main, $homed);

        $this->api('PUT', "task-management/projects/{$this->support}/tasks", $this->admin, ['task_ids' => [$kept, $homed]])->assertStatus(422)
            ->assertJsonPath('message', 'This task already belongs to Main project.');

        $this->assertSame([$this->support => [$kept], $this->main => [$homed]], $this->filing(), 'the refusal came BEFORE the replace\'s first act, the delete');
    }

    public function test_a_new_task_made_straight_into_a_support_project_is_its_only_home(): void
    {
        $response = $this->api('POST', 'task-management/my-tasks/quick', $this->ann, ['title' => 'Create the institutes', 'project_id' => $this->support, 'due_date' => '2026-12-20']);

        $response->assertSuccessful();
        $this->assertSame([$this->support => [(int) DB::table('task')->where('task_title', 'Create the institutes')->value('id')]], $this->filing());
    }

    public function test_the_rule_is_silent_on_a_host_before_the_migration(): void
    {
        \Illuminate\Support\Facades\Schema::table('task_management_projects', function ($table) {
            $table->dropIndex('tm_projects_tenant_kind_idx');
            $table->dropIndex('tm_projects_parent_idx');
        });
        \Illuminate\Support\Facades\Schema::table('task_management_projects', fn ($table) => $table->dropColumn(['project_kind', 'parent_project_id']));
        SupportProjects::forget();
        $task = $this->task();
        $this->fileTask($this->main, $task);

        $this->assertNull(app(ProjectTaskLinker::class)->homeRefusal($this->T, $this->support, $task));
        $this->door('my task', $this->support, $task)->assertSuccessful();
    }

    public function test_the_refusal_names_a_project_of_this_organisation_only(): void
    {
        $theirs = $this->project(['sub_institute_id' => $this->OTHER_T, 'name' => 'Theirs']);
        $task = $this->task();
        $this->fileTask($theirs, $task);   // a link that points across the boundary: not a home in THIS organisation

        $this->assertNull(app(ProjectTaskLinker::class)->homeRefusal($this->T, $this->support, $task), 'another organisation\'s project is not named, and does not stop the filing');
    }
}
