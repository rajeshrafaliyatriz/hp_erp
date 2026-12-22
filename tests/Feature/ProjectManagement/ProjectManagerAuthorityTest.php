<?php

namespace Tests\Feature\ProjectManagement;

use Illuminate\Support\Facades\DB;
use Tests\Feature\SupportProjects\SpliceWorld;
use Tests\TestCase;

/**
 * Who may re-date a task from the Dashboard's own save (PUT /api/task-management/workspace/{id}), and that it is the SAME answer as the schedule route's (the Gantt's and the Calendar's):
 * one rule, in one place (TaskEditAccess), which WorkspaceController::canEditTask asks. A task's own people (its assignee, the person who gave it, the person who made it), a person of the
 * privileged tier, and the person who creates, manages or sponsors a LIVE project that holds the task. Nobody else.
 *
 * These cases were part of the splice tests of the Support Projects episode; the rule outlived that sub-module (a project manager plans the project's work), so they stay, on ordinary projects.
 */
class ProjectManagerAuthorityTest extends TestCase
{
    use SpliceWorld;

    private const REFUSAL = 'You can only edit tasks you own, created, or are assigned to.';

    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSpliceWorld();

        // An ordinary project: created by Cora, managed by Pam, sponsored by Sam, with Mia on the team.
        $this->project = $this->project([
            'name' => 'Rollout plan', 'code' => 'PRJ-RP-01', 'created_by' => $this->creator, 'manager_id' => $this->pm, 'sponsor_id' => $this->sponsor,
        ]);
        $this->addMember($this->project, $this->member);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    /** @return array<string,int> */
    private function subjects(): array
    {
        return [
            'creator' => $this->creator, 'manager' => $this->pm, 'sponsor' => $this->sponsor, 'member' => $this->member, 'privileged' => $this->admin,
            'assignee of a task in it' => $this->ann, 'giver of a task in it' => $this->dan, 'assignee\'s manager' => $this->cat, 'colleague' => $this->bob, 'no rights at all' => $this->plain,
            'privileged, another role of the tier' => $this->hana,
        ];
    }

    /** A task of the project: Ann's, given and created by Dan, due 18 Dec. */
    private function projectTask(string $title, ?int $project = null): int
    {
        $id = $this->task(['task_title' => $title]);
        $this->fileTask($project ?? $this->project, $id);

        return $id;
    }

    /** The Dashboard's save, as the edit form sends it: the whole row as it is stored (the assignee and the giver stay), with a new due date. */
    private function saveOnTheDashboard(int $as, int $taskId, string $dueDate = '2026-12-31')
    {
        $row = $this->taskRow($taskId);

        return $this->api('PUT', "task-management/workspace/{$taskId}", $as, [
            'title' => $row->task_title, 'description' => $row->task_description, 'assignee_id' => (int) $row->task_allocated_to, 'owner_id' => (int) $row->task_allocated, 'status' => 'PENDING', 'priority' => 'Medium',
            'due_date' => $dueDate,
        ]);
    }

    public function test_the_dashboards_save_lets_the_people_who_run_the_project_and_the_tasks_own_people_re_date_the_task_and_nobody_else(): void
    {
        $mayEdit = ['creator', 'manager', 'sponsor', 'privileged', 'privileged, another role of the tier', 'assignee of a task in it', 'giver of a task in it'];
        $edited = [];
        foreach ($this->subjects() as $subject => $user) {
            $task = $this->projectTask("Task of {$subject}");
            $response = $this->saveOnTheDashboard($user, $task);
            $row = $this->taskRow($task);

            if ($response->status() === 200) {
                $edited[] = $subject;
                $this->assertSame(['2026-12-31', $user], [(string) $row->task_date, (int) $row->updated_by], "{$subject}: the stored task");
                $events = $this->eventsOf($task, 'task.workspace_updated');
                $this->assertCount(1, $events, "{$subject}: one audit event");
                $this->assertSame($user, $events[0]['actor_id'], "{$subject}: by the person");
                $this->assertSame('2026-12-18', $events[0]['payload']['before']['task_date'], "{$subject}: the old date is in the event");
            } else {
                $response->assertStatus(403);
                $this->assertSame(self::REFUSAL, $response->json('message'), $subject);
                $this->assertSame('2026-12-18', (string) $row->task_date, "{$subject}: the stored date is untouched");
                $this->assertNull($row->updated_by, "{$subject}: nobody is recorded as the editor");
                $this->assertSame([], $this->eventsOf($task, 'task.workspace_updated'), "{$subject}: no audit event");
            }
        }
        $this->assertEqualsCanonicalizing($mayEdit, $edited, 'who may re-date a task of the project on the Dashboard');
    }

    public function test_the_three_personal_arms_of_the_old_rule_are_kept_each_on_its_own(): void
    {
        // Tasks that are in NO project, so that nothing but the task's own people can open the Dashboard's save: the assignee, the person who gave it, the person who made it. Each person
        // holds ONE of the three arms (the base task is given and made by the same person, which would hide a lost arm).
        $assigned = $this->task(['task_title' => 'Arm one: the assignee', 'task_allocated' => $this->dan, 'created_by' => $this->dan, 'task_allocated_to' => $this->bob]);
        $given = $this->task(['task_title' => 'Arm two: the giver', 'task_allocated' => $this->cat, 'created_by' => $this->dan, 'task_allocated_to' => $this->ann]);
        $made = $this->task(['task_title' => 'Arm three: the maker', 'task_allocated' => $this->dan, 'created_by' => $this->bob, 'task_allocated_to' => $this->ann]);

        foreach (['the assignee' => [$assigned, $this->bob], 'the giver' => [$given, $this->cat], 'the maker' => [$made, $this->bob]] as $arm => [$task, $user]) {
            $this->assertSame(200, $this->saveOnTheDashboard($user, $task, '2026-12-29')->status(), $arm);
            $this->assertSame(['2026-12-29', $user], [(string) $this->taskRow($task)->task_date, (int) $this->taskRow($task)->updated_by], "{$arm}: the stored task");
        }
        // A stranger holds none of them, and the project's manager holds none either, because none of these tasks is in a project.
        foreach (['arm one' => $assigned, 'arm two' => $given, 'arm three' => $made] as $which => $task) {
            foreach (['no rights at all' => $this->plain, 'the project\'s manager' => $this->pm, 'a member' => $this->member] as $who => $user) {
                $before = (string) $this->taskRow($task)->task_date;
                $this->assertSame(403, $this->saveOnTheDashboard($user, $task, '2026-12-30')->status(), "{$who} on {$which}");
                $this->assertSame($before, (string) $this->taskRow($task)->task_date, "{$who} on {$which}: untouched");
            }
        }
    }

    public function test_the_rule_is_the_rule_of_every_live_project_and_only_of_the_tasks_it_holds(): void
    {
        // The manager of a project that holds the task re-dates it; the manager of a project that does not hold it does not.
        $ordinary = $this->project(['name' => 'Ordinary plan', 'code' => 'PRJ-ORD-01', 'created_by' => $this->admin, 'manager_id' => $this->pm, 'sponsor_id' => $this->sponsor]);
        $held = $this->projectTask('Held by an ordinary project', $ordinary);
        $this->assertSame(200, $this->saveOnTheDashboard($this->pm, $held)->status());
        $this->assertSame('2026-12-31', (string) $this->taskRow($held)->task_date);

        $free = $this->task(['task_title' => 'Held by no project']);
        $response = $this->saveOnTheDashboard($this->pm, $free);
        $this->assertSame(403, $response->status(), 'the project manager and a task that is in no project');
        $this->assertSame('2026-12-18', (string) $this->taskRow($free)->task_date);

        // ...and a project this person manages that holds ANOTHER task does not give them this one.
        $elsewhere = $this->project(['name' => 'Elsewhere', 'code' => 'PRJ-ELS-01', 'created_by' => $this->admin, 'manager_id' => $this->bob]);
        $theirs = $this->projectTask('Another task of the colleague\'s project', $elsewhere);
        $this->assertSame(200, $this->saveOnTheDashboard($this->bob, $theirs)->status());
        $notTheirs = $this->projectTask('A task of the rollout plan');
        $this->assertSame(403, $this->saveOnTheDashboard($this->bob, $notTheirs)->status());
        $this->assertSame('2026-12-18', (string) $this->taskRow($notTheirs)->task_date);
    }

    public function test_an_archived_project_a_project_of_another_year_and_a_plain_team_member_give_no_right_to_re_date_while_the_assignee_still_may(): void
    {
        $task = $this->projectTask('Held by a project that is closed');

        // A plain team member has no authority (the member of the project is not its manager).
        $this->assertSame(403, $this->saveOnTheDashboard($this->member, $task)->status());

        foreach (['archived (archived_at)' => ['archived_at' => now()], 'archived (status)' => ['status' => 'ARCHIVED'], 'of another school year' => ['syear' => '2024']] as $why => $change) {
            DB::table('task_management_projects')->where('id', $this->project)->update($change);
            foreach (['creator' => $this->creator, 'manager' => $this->pm, 'sponsor' => $this->sponsor] as $who => $user) {
                $response = $this->saveOnTheDashboard($user, $task);
                $this->assertSame(403, $response->status(), "{$who}: a project that is {$why}");
                $this->assertSame('2026-12-18', (string) $this->taskRow($task)->task_date, "{$who}: a project that is {$why}: the stored date");
            }
            DB::table('task_management_projects')->where('id', $this->project)->update(['archived_at' => null, 'status' => 'IN PROGRESS', 'syear' => $this->YEAR]);
        }

        // The assignee is still allowed whatever the project is (the old rule, unchanged), and the project is back to live: the manager is allowed again.
        DB::table('task_management_projects')->where('id', $this->project)->update(['archived_at' => now()]);
        $this->assertSame(200, $this->saveOnTheDashboard($this->ann, $task, '2026-12-29')->status());
        $this->assertSame('2026-12-29', (string) $this->taskRow($task)->task_date);
        DB::table('task_management_projects')->where('id', $this->project)->update(['archived_at' => null]);
        $this->assertSame(200, $this->saveOnTheDashboard($this->pm, $task, '2026-12-30')->status());
        $this->assertSame('2026-12-30', (string) $this->taskRow($task)->task_date);
    }

    public function test_the_dashboard_and_the_schedule_route_give_the_project_manager_the_same_answer(): void
    {
        // One rule, in one place: the person who manages the project may re-date the task from the schedule route (the Gantt's and the Calendar's), and so from the Dashboard; a stranger from neither.
        $task = $this->projectTask('Re-dated from three doors');

        $this->assertSame(200, $this->api('PUT', "task-management/workspace/{$task}/schedule", $this->pm, ['due_date' => '2026-12-22'])->status());
        $this->assertSame(200, $this->saveOnTheDashboard($this->pm, $task, '2026-12-23')->status());
        $this->assertSame('2026-12-23', (string) $this->taskRow($task)->task_date);

        $this->assertSame(403, $this->api('PUT', "task-management/workspace/{$task}/schedule", $this->bob, ['due_date' => '2026-12-24'])->status());
        $this->assertSame(403, $this->saveOnTheDashboard($this->bob, $task, '2026-12-24')->status());
        $this->assertSame('2026-12-23', (string) $this->taskRow($task)->task_date, 'the stranger moved nothing through either door');
    }
}
