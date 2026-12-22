<?php

namespace Tests\Feature\ProjectManagement;

use Illuminate\Support\Facades\DB;
use Tests\Feature\SupportProjects\SpliceWorld;
use Tests\TestCase;

/**
 * Project Management merge, Track A, 3.4: `all_visible=1` is a third way to say what the Gantt draws (CONTRACT: "every non-archived project the viewer may see"), with the default window of
 * 30 days back to 120 days ahead (today is 16 Dec 2026, so 16 Nov 2026 to 15 Apr 2027) that undated tasks pass, `meta.scope`, `meta.capped`, and the projects that have nothing to show left out.
 */
class GanttAllVisibleTest extends TestCase
{
    use SpliceWorld;

    private int $org;
    private int $main;
    private int $support;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSpliceWorld();
        $this->org = $this->org();
        $this->main = $this->project(['name' => 'Main project']);
        $this->support = $this->project(['name' => 'Customer rollout', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'parent_project_id' => $this->main, 'created_by' => $this->creator, 'manager_id' => $this->pm]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    private function feed(int $as, array $query = []): array
    {
        $response = $this->api('GET', 'task-management/gantt', $as, $query + ['all_visible' => 1]);
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->json('data');
    }

    /** @return list<string> */
    private function keys(array $feed): array
    {
        return array_column($feed['rows'], 'key');
    }

    private function filed(int $project, array $task = []): int
    {
        $id = $this->task($task);
        $this->fileTask($project, $id);

        return $id;
    }

    public function test_all_visible_is_enough_to_ask_and_draws_every_project_that_is_running_and_has_something_in_the_window(): void
    {
        $inMain = $this->filed($this->main, ['task_title' => 'In main']);
        $inSupport = $this->filed($this->support, ['task_title' => 'In rollout']);
        $this->project(['name' => 'Empty project']);
        $archived = $this->project(['name' => 'Old project', 'status' => 'ARCHIVED', 'archived_at' => now()]);
        $this->filed($archived, ['task_title' => 'In archived']);
        $theirs = $this->project(['name' => 'Their project', 'sub_institute_id' => $this->OTHER_T, 'created_by' => $this->olive, 'manager_id' => $this->olive]);

        $feed = $this->feed($this->admin);

        $this->assertSame(["project:{$this->main}", "task:{$inMain}", "project:{$this->support}", "task:{$inSupport}"], $this->keys($feed), 'the main project with the rollout under it; no empty project, no archived one, nothing of another organisation');
        $this->assertNotContains("project:{$theirs}", $this->keys($feed));
        $this->assertSame("project:{$this->main}", array_column($feed['rows'], null, 'key')["project:{$this->support}"]['parent']);
    }

    public function test_the_call_is_refused_when_it_names_nothing_to_draw(): void
    {
        $this->api('GET', 'task-management/gantt', $this->admin, [])->assertStatus(422)->assertJsonPath('message', 'Choose a project, a person or a department to draw.');
        $this->api('GET', 'task-management/gantt', $this->admin, ['all_visible' => 0])->assertStatus(422);
        $this->assertSame(200, $this->api('GET', 'task-management/gantt', $this->admin, ['all_visible' => 1])->status());
    }

    public function test_the_window_defaults_to_thirty_days_back_and_one_hundred_and_twenty_ahead_and_undated_work_passes(): void
    {
        $inside = $this->filed($this->main, ['task_title' => 'Inside', 'task_date' => '2027-04-15']);
        $this->filed($this->main, ['task_title' => 'Too late', 'task_date' => '2027-04-16']);
        $this->filed($this->main, ['task_title' => 'Too early', 'task_date' => '2026-11-15']);
        $edge = $this->filed($this->main, ['task_title' => 'Edge', 'task_date' => '2026-11-16']);
        $undated = $this->filed($this->main, ['task_title' => 'Undated', 'task_date' => null]);

        $feed = $this->feed($this->admin);

        $this->assertEqualsCanonicalizing(["project:{$this->main}", "task:{$inside}", "task:{$edge}", "task:{$undated}"], $this->keys($feed));
        $this->assertSame(['from' => '2026-11-16', 'to' => '2027-04-15'], $feed['meta']['range'], 'meta.range says what was applied');
        $this->assertSame(["task:{$undated}"], array_column($feed['unscheduled'], 'key'));

        // A window that was asked for is the window.
        $asked = $this->feed($this->admin, ['from' => '2026-12-01', 'to' => '2026-12-31']);
        $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-31'], $asked['meta']['range']);
        $this->assertNotContains("task:{$inside}", $this->keys($asked));
    }

    public function test_a_viewer_sees_only_the_projects_the_visibility_rule_lets_her_see(): void
    {
        $inMain = $this->filed($this->main, ['task_title' => 'In main']);
        $inSupport = $this->filed($this->support, ['task_title' => 'In rollout']);

        $this->assertSame(["project:{$this->main}", "task:{$inMain}"], $this->keys($this->feed($this->bob)), 'a Support Project is hidden from a person with no part in it');
        $this->assertContains("project:{$this->support}", $this->keys($this->feed($this->pm)), 'its manager sees it');
        $this->assertContains("project:{$this->support}", $this->keys($this->feed($this->rita)), 'so does a holder of the Support Projects view right');
        $this->assertContains("task:{$inSupport}", $this->keys($this->feed($this->hana)), 'and a person of the privileged tier');
    }

    public function test_the_meta_says_which_scope_was_asked_for_and_that_nothing_was_cut(): void
    {
        $this->filed($this->main, ['task_title' => 'In main']);

        $all = $this->feed($this->admin)['meta'];
        $this->assertSame('all_visible', $all['scope']);
        $this->assertFalse($all['capped']);

        $one = $this->api('GET', 'task-management/gantt', $this->admin, ['project_id' => $this->main, 'include' => 'tickets,events'])->json('data.meta');
        $this->assertSame('projects', $one['scope'], 'a named project is the "projects" scope even when the unified parts are asked for');
        $this->assertFalse($one['capped']);
    }

    public function test_the_cap_of_three_thousand_tasks_still_answers_with_the_narrow_it_sentence(): void
    {
        $now = now();
        $rows = [];
        for ($i = 0; $i < 3001; $i++) {
            $rows[] = ['task_title' => "Bulk {$i}", 'task_date' => '2026-12-20', 'status' => 'PENDING', 'task_type' => 'Medium', 'task_allocated' => $this->dan, 'task_allocated_to' => $this->ann, 'created_by' => $this->dan,
                'sub_institute_id' => $this->T, 'SYEAR' => $this->YEAR, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('task')->insert($chunk);
        }
        $first = (int) DB::table('task')->min('id');
        $links = [];
        foreach (DB::table('task')->pluck('id') as $id) {
            $links[] = ['project_id' => $this->main, 'task_id' => $id, 'created_by' => $this->admin, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($links, 200) as $chunk) {
            DB::table('task_management_project_tasks')->insert($chunk);
        }
        $this->assertGreaterThan(0, $first);

        $this->api('GET', 'task-management/gantt', $this->admin, ['all_visible' => 1])->assertStatus(422)
            ->assertJsonPath('message', 'There are more than 3000 tasks in this view. Narrow it by project, person or dates.');
    }
}
