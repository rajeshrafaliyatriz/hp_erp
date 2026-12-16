<?php

namespace Tests\Feature\SupportProjects;

use App\Http\Controllers\Api\TaskManagement\DependencyController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The rest of the scheduling contract's scenarios (CONTRACT section 4) that are about the BACKEND of a move: DT-17 (the existing refusals of a dependency), DT-20 (a task in two projects),
 * DT-21 (a move outside the project's dates), DT-22 (a weekend), DT-26 (who may move a milestone).
 *
 * (DT-19, "a failed save", is the screen's: a failure here leaves the stored row untouched, which the refusal tests of ScheduleVersionedRouteTest and ScheduleBatchTest prove.)
 */
class ScheduleScenariosTest extends TestCase
{
    use SupportProjectsWorld;

    private int $main;
    private int $support;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);
        $org = $this->org();
        $this->main = $this->project(['name' => 'Main project', 'start_date' => '2026-07-13', 'due_date' => '2026-09-05']);
        $this->support = $this->project(['name' => 'Rollout', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $org, 'parent_project_id' => $this->main,
            'created_by' => $this->pm, 'manager_id' => $this->pm, 'start_date' => '2026-12-14', 'due_date' => '2027-03-31']);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    private function filed(int $project, array $task = []): int
    {
        $id = $this->task($task);
        $this->fileTask($project, $id);

        return $id;
    }

    private function move(int $task, int $as, array $body)
    {
        return $this->api('PUT', "task-management/workspace/{$task}/schedule", $as, $body + ['via' => 'gantt']);
    }

    // ── DT-17: the dependency rules are the existing ones ────────────────────────────────────────────────────────────────────────────────

    public function test_dt17_a_cycle_and_a_cross_project_edge_are_refused_with_the_existing_sentences(): void
    {
        $a = $this->filed($this->support);
        $b = $this->filed($this->support);
        $c = $this->filed($this->support);
        $elsewhere = $this->filed($this->main);
        $make = fn (int $p, int $s) => $this->api('POST', 'task-management/dependencies', $this->admin, ['predecessor_task_id' => $p, 'successor_task_id' => $s, 'dependency_type' => 'FS', 'lag_days' => 0]);

        $make($a, $b)->assertStatus(201);
        $make($b, $c)->assertStatus(201);
        $make($c, $a)->assertStatus(422)->assertJsonPath('message', 'This dependency would create a cycle.');
        $make($a, $elsewhere)->assertStatus(422)->assertJsonPath('message', 'Dependencies require two tasks from the same project.');
        $make($a, $a)->assertStatus(422)->assertJsonPath('message', 'A task cannot depend on itself.');
        $make($a, $b)->assertStatus(422)->assertJsonPath('message', 'These two tasks are already linked in that direction.');

        $this->assertSame(2, DB::table('task_management_dependencies')->count(), 'nothing was written by a refusal');
    }

    // ── DT-20: a task in two projects ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_dt20_a_task_in_two_projects_changes_in_one_row_and_both_projects_show_the_same_dates(): void
    {
        $legacy = $this->task(['task_title' => 'In two projects', 'task_date' => '2026-12-18']);
        $this->fileTask($this->main, $legacy);
        $this->fileTask($this->support, $legacy);

        $this->move($legacy, $this->admin, ['due_date' => '2026-12-28'])->assertOk();

        $this->assertSame(1, DB::table('task')->where('task_title', 'In two projects')->count(), 'one row');
        $this->assertSame('2026-12-28', $this->taskRow($legacy)->task_date);
        $dueIn = function (int $project) use ($legacy) {
            $rows = array_column($this->api('GET', 'task-management/gantt', $this->admin, ['project_id' => $project])->json('data.rows'), null, 'key');

            return [$rows["task:{$legacy}"]['due'], $rows["task:{$legacy}"]['also_in'][0]['name']];
        };
        $this->assertSame(['2026-12-28', 'Rollout'], $dueIn($this->main));
        $this->assertSame(['2026-12-28', 'Main project'], $dueIn($this->support));
    }

    // ── DT-21 / DT-22: the project's dates and the weekend are not walls ─────────────────────────────────────────────────────────────────

    public function test_dt21_a_move_outside_the_projects_dates_is_allowed_and_the_projects_window_is_never_edited(): void
    {
        $task = $this->filed($this->support, ['task_date' => '2026-12-18']);
        $window = fn () => DB::table('task_management_projects')->where('id', $this->support)->first(['start_date', 'due_date', 'updated_at', 'updated_by']);
        $before = (array) $window();

        $this->move($task, $this->pm, ['due_date' => '2027-06-01'])->assertOk();
        $this->move($task, $this->pm, ['planned_start_date' => '2026-06-01', 'due_date' => '2027-06-01'])->assertOk();

        $this->assertSame('2026-06-01', $this->taskRow($task)->planned_start_date, 'before the project began');
        $this->assertSame('2027-06-01', $this->taskRow($task)->task_date, 'after it ends');
        $this->assertSame($before, (array) $window(), 'the project\'s own dates, and its updated_at, did not move');
        $feed = $this->api('GET', 'task-management/gantt', $this->pm, ['project_id' => $this->support])->json('data');
        $this->assertSame(['from' => '2026-06-01', 'to' => '2027-06-01'], $feed['meta']['range'], 'the range simply grows to hold it');
    }

    public function test_dt22_a_weekend_is_allowed_because_existing_data_has_them_and_nothing_is_skipped(): void
    {
        $task = $this->filed($this->support, ['task_date' => '2026-12-18']);

        $this->move($task, $this->pm, ['due_date' => '2026-12-19'])->assertOk();   // a Saturday
        $this->assertSame('2026-12-19', $this->taskRow($task)->task_date);
        $this->move($task, $this->pm, ['planned_start_date' => '2026-12-19', 'due_date' => '2026-12-20'])->assertOk();   // Saturday to Sunday
        $this->assertSame(['2026-12-19', '2026-12-20'], [$this->taskRow($task)->planned_start_date, $this->taskRow($task)->task_date]);
        $this->assertSame([6, 7], $this->api('GET', 'task-management/gantt', $this->pm, ['project_id' => $this->support])->json('data.meta.weekend_days'), 'weekends are said, so they can be shaded; no day is skipped');
    }

    // ── DT-26: who may move a milestone ──────────────────────────────────────────────────────────────────────────────────────────────────

    private function milestone(int $project, string $date = '2027-01-31'): int
    {
        return (int) DB::table('task_management_milestones')->insertGetId([
            'project_id' => $project, 'name' => 'Go live', 'target_date' => $date, 'status' => 'UPCOMING', 'sub_institute_id' => $this->T, 'syear' => $this->YEAR,
            'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function milestoneBody(int $project, string $date): array
    {
        return ['project_id' => $project, 'name' => 'Go live', 'target_date' => $date, 'status' => 'UPCOMING'];
    }

    public function test_dt26_a_privileged_person_moves_a_milestone_of_either_kind_of_project_as_before(): void
    {
        $supportMs = $this->milestone($this->support);
        $mainMs = $this->milestone($this->main);

        $this->api('PUT', "task-management/milestones/{$supportMs}", $this->admin, $this->milestoneBody($this->support, '2027-02-15'))->assertOk();
        $this->api('PUT', "task-management/milestones/{$mainMs}", $this->admin, $this->milestoneBody($this->main, '2027-02-15'))->assertOk();

        $this->assertSame(['2027-02-15', '2027-02-15'], [DB::table('task_management_milestones')->where('id', $supportMs)->value('target_date'), DB::table('task_management_milestones')->where('id', $mainMs)->value('target_date')]);
    }

    public function test_dt26_today_the_milestone_routes_still_ask_for_a_privileged_role_before_anything_else(): void
    {
        $ms = $this->milestone($this->support);

        // The manager of the Support Project, a plain role: stopped at the route's own door, exactly as before this effort.
        $this->api('PUT', "task-management/milestones/{$ms}", $this->pm, $this->milestoneBody($this->support, '2027-02-15'))->assertStatus(403)
            ->assertJsonPath('message', 'You do not have permission to perform this action.');
        $this->assertSame('2027-01-31', DB::table('task_management_milestones')->where('id', $ms)->value('target_date'));
    }

    public function test_dt26_when_the_route_is_opened_to_the_project_the_controller_asks_for_project_authority_on_every_project(): void
    {
        // The route as it will be if its role gate is widened to `task.update` (docs: A-splices.md): the controller must then be the only gate, and it must not open a main project.
        Route::middleware(['api', 'task.sanitize'])->prefix('api/task-management')->group(function () {
            Route::put('/milestones-open/{id}', [DependencyController::class, 'updateMilestone'])->whereNumber('id');
            Route::post('/milestones-open', [DependencyController::class, 'storeMilestone']);
            Route::delete('/milestones-open/{id}', [DependencyController::class, 'destroyMilestone'])->whereNumber('id');
        });
        app('router')->getRoutes()->refreshNameLookups();
        app('router')->getRoutes()->refreshActionLookups();
        $supportMs = $this->milestone($this->support);
        $mainMs = $this->milestone($this->main);
        $stored = fn (int $id) => DB::table('task_management_milestones')->where('id', $id)->value('target_date');

        // The project's manager, creator-less sponsor and so on: allowed on the Support Project ...
        $this->api('PUT', "task-management/milestones-open/{$supportMs}", $this->pm, $this->milestoneBody($this->support, '2027-02-15'))->assertOk();
        $this->assertSame('2027-02-15', $stored($supportMs));
        $this->api('POST', 'task-management/milestones-open', $this->pm, $this->milestoneBody($this->support, '2027-03-01'))->assertStatus(201);
        // ... a member of the team, and anybody else, is not ...
        $this->addMember($this->support, $this->member);
        foreach ([$this->member, $this->bob, $this->ann] as $stranger) {
            $this->api('PUT', "task-management/milestones-open/{$supportMs}", $stranger, $this->milestoneBody($this->support, '2027-03-15'))->assertStatus(403)
                ->assertJsonPath('message', 'You do not have permission to change the milestones of this project.');
            $this->api('DELETE', "task-management/milestones-open/{$supportMs}", $stranger)->assertStatus(403);
        }
        $this->assertSame('2027-02-15', $stored($supportMs), 'nothing moved');
        // ... a Support Project's manager may not use it to move a milestone of a MAIN project (nor to carry a milestone out of one) ...
        $this->api('PUT', "task-management/milestones-open/{$mainMs}", $this->pm, $this->milestoneBody($this->main, '2027-03-15'))->assertStatus(403);
        $this->api('PUT', "task-management/milestones-open/{$supportMs}", $this->pm, $this->milestoneBody($this->main, '2027-03-15'))->assertStatus(403);
        $this->api('POST', 'task-management/milestones-open', $this->pm, $this->milestoneBody($this->main, '2027-03-01'))->assertStatus(403);
        $this->assertSame('2027-01-31', $stored($mainMs));
        // ... and the person who runs it may delete it; a privileged person may do anything.
        $this->api('DELETE', "task-management/milestones-open/{$supportMs}", $this->pm)->assertOk();
        $this->assertNull(DB::table('task_management_milestones')->where('id', $supportMs)->first());
        $this->api('PUT', "task-management/milestones-open/{$mainMs}", $this->admin, $this->milestoneBody($this->main, '2027-03-15'))->assertOk();
    }
}
