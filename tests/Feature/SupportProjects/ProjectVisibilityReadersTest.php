<?php

namespace Tests\Feature\SupportProjects;

use App\Services\TaskManagement\SupportProjects;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * WP-A4 / CONTRACT D12: one rule, applied at EVERY reader that takes or returns a project (the "list stricter than detail" trap).
 *
 * A Support Project is seen by its creator, manager, sponsor and members, by a holder of the VIEW right on the Support Projects menu row, and by a privileged person; by nobody else, and
 * "nobody else" gets the answer for a project that is not there (404, an empty list, no option), never "forbidden". A main project is seen by the whole organisation, as always.
 *
 * Each reader below is asked by every subject of CONTRACT section 6, and the test compares ONE expected set of subjects with what each reader answers, so a reader that is looser or stricter
 * than its siblings shows up as a named failure. Another organisation's administrator sees nothing in any reader. The readers are the ones the census found (the work log lists them):
 * project list, project detail, linkable tasks, project workstreams, workstream detail, dependencies (with and without the project filter), the dependency and milestone pickers, milestones,
 * a main project's implementations, the Gantt feed (one project, a main project with its group, a person), and the Support list and detail.
 */
class ProjectVisibilityReadersTest extends TestCase
{
    use SupportProjectsWorld;

    private int $creator;
    private int $support;      // the Support Project
    private int $main;         // the main project it hangs under
    private int $workstream;
    private int $edge;
    private int $milestone;
    private int $mainEdge;
    private int $mainMilestone;
    private int $t1;
    private int $t2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);

        $this->creator = $this->person('Cora', 'Creator', $this->P_PLAIN, $this->T);
        $this->grantMenu($this->P_SUPPORT_VIEW, SupportProjects::MENU_LINK, ['view']);   // rita

        $org = $this->org();
        $this->main = $this->project(['name' => 'Main project', 'created_by' => $this->admin, 'manager_id' => $this->admin]);
        $this->support = $this->project([
            'name' => 'Customer rollout', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $org, 'parent_project_id' => $this->main,
            'created_by' => $this->creator, 'manager_id' => $this->pm, 'sponsor_id' => $this->sponsor,
        ]);
        $this->addMember($this->support, $this->member);

        $this->workstream = $this->workstream($this->support, 'Import people');
        $this->t1 = $this->task(['task_title' => 'Clean the workbook']);
        $this->t2 = $this->task(['task_title' => 'Create the institutes']);
        $this->fileTask($this->support, $this->t1, $this->workstream);
        $this->fileTask($this->support, $this->t2, $this->workstream);
        $this->edge = $this->dependency($this->t1, $this->t2, 'FS', 0, $this->support);
        $this->milestone = $this->milestoneRow($this->support, 'Go live');

        // The main project has the same furniture: it must stay visible to everybody of the organisation.
        $m1 = $this->task(['task_title' => 'Main one']);
        $m2 = $this->task(['task_title' => 'Main two']);
        $this->fileTask($this->main, $m1);
        $this->fileTask($this->main, $m2);
        $this->mainEdge = $this->dependency($m1, $m2, 'FS', 0, $this->main);
        $this->mainMilestone = $this->milestoneRow($this->main, 'Main milestone');
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    private function milestoneRow(int $projectId, string $name): int
    {
        return (int) DB::table('task_management_milestones')->insertGetId([
            'project_id' => $projectId, 'name' => $name, 'target_date' => '2027-01-31', 'status' => 'UPCOMING', 'sub_institute_id' => $this->T, 'syear' => $this->YEAR,
            'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string,int> the subjects of CONTRACT section 6 that live in the organisation under test */
    private function subjects(): array
    {
        return [
            'creator' => $this->creator, 'manager' => $this->pm, 'sponsor' => $this->sponsor, 'member' => $this->member, 'view-right holder' => $this->rita, 'privileged' => $this->admin,
            'assignee of a task in it' => $this->ann, 'giver of a task in it' => $this->dan, 'assignee\'s manager' => $this->cat, 'colleague' => $this->bob, 'no rights at all' => $this->plain,
        ];
    }

    /** Who sees a Support Project in the generic readers. */
    private function mayBeSeenBy(): array
    {
        return ['creator', 'manager', 'sponsor', 'member', 'view-right holder', 'privileged'];
    }

    /** @return array<string,callable(int):bool> */
    private function readers(): array
    {
        $ids = fn ($response, string $path) => array_map('strval', array_column($response->json($path) ?? [], 'id'));

        return [
            'the project list' => fn (int $as) => in_array((string) $this->support, $ids($this->api('GET', 'task-management/projects', $as, ['per_page' => 100]), 'data.projects'), true),
            'the project detail' => fn (int $as) => $this->api('GET', "task-management/projects/{$this->support}", $as)->status() === 200,
            'the linkable tasks of the project' => fn (int $as) => $this->api('GET', "task-management/projects/{$this->support}/linkable-tasks", $as)->status() === 200,
            'the workstreams of the project' => fn (int $as) => $this->api('GET', "task-management/projects/{$this->support}/workstreams", $as)->status() === 200,
            'the workstream detail' => fn (int $as) => $this->api('GET', "task-management/workstreams/{$this->workstream}", $as)->status() === 200,
            'the dependencies' => fn (int $as) => in_array((string) $this->edge, $ids($this->api('GET', 'task-management/dependencies', $as), 'data.dependencies'), true),
            'the dependencies filtered by the project' => fn (int $as) => in_array((string) $this->edge, $ids($this->api('GET', 'task-management/dependencies', $as, ['project_id' => $this->support]), 'data.dependencies'), true),
            'the project picker of the dependencies screen' => fn (int $as) => in_array((string) $this->support, $ids($this->api('GET', 'task-management/dependencies', $as), 'data.options.projects'), true),
            // Found by the permission matrix (VIS-03, 16 Dec 2026): the task picker named the tasks of a hidden Support Project (title and project id) to everybody of the organisation.
            'the task picker of the dependencies screen' => fn (int $as) => in_array((string) $this->t1, $ids($this->api('GET', 'task-management/dependencies', $as), 'data.options.tasks'), true),
            'the milestones' => fn (int $as) => in_array((string) $this->milestone, $ids($this->api('GET', 'task-management/milestones', $as), 'data.milestones'), true),
            'the milestones filtered by the project' => fn (int $as) => in_array((string) $this->milestone, $ids($this->api('GET', 'task-management/milestones', $as, ['project_id' => $this->support]), 'data.milestones'), true),
            'the project picker of the milestones screen' => fn (int $as) => in_array((string) $this->support, $ids($this->api('GET', 'task-management/milestones', $as), 'data.options.projects'), true),
            'the workstream picker of the milestones screen' => fn (int $as) => in_array((string) $this->workstream, $ids($this->api('GET', 'task-management/milestones', $as), 'data.options.workstreams'), true),
            'the implementations of the main project' => fn (int $as) => in_array((string) $this->support, $ids($this->api('GET', "task-management/projects/{$this->main}/implementations", $as), 'data.implementations'), true),
            'the Gantt feed of the project' => fn (int $as) => $this->api('GET', 'task-management/gantt', $as, ['project_id' => $this->support])->status() === 200,
            'the Gantt feed of the main project with its implementations' => fn (int $as) => in_array('project:' . $this->support, array_column($this->api('GET', 'task-management/gantt', $as, ['project_id' => $this->main, 'include_children' => 1])->json('data.rows') ?? [], 'key'), true),
            'the Gantt feed of a person' => fn (int $as) => in_array('project:' . $this->support, array_column($this->api('GET', 'task-management/gantt', $as, ['assignee_id' => $this->ann])->json('data.rows') ?? [], 'key'), true),
        ];
    }

    public function test_every_reader_gives_a_support_project_to_the_same_people_and_to_nobody_else(): void
    {
        $expected = $this->mayBeSeenBy();

        foreach ($this->readers() as $reader => $sees) {
            $seen = [];
            foreach ($this->subjects() as $subject => $user) {
                if ($sees($user)) {
                    $seen[] = $subject;
                }
            }
            $this->assertEqualsCanonicalizing($expected, $seen, "{$reader}: who sees the Support Project");
        }
    }

    public function test_another_organisations_administrator_sees_nothing_of_it_in_any_reader(): void
    {
        foreach ($this->readers() as $reader => $sees) {
            $this->assertFalse($sees($this->olive), "{$reader}: another organisation's administrator");
        }
    }

    public function test_a_hidden_project_is_not_found_and_never_forbidden(): void
    {
        foreach (["task-management/projects/{$this->support}", "task-management/projects/{$this->support}/workstreams", "task-management/workstreams/{$this->workstream}",
            "task-management/projects/{$this->support}/linkable-tasks"] as $uri) {
            $hidden = $this->api('GET', $uri, $this->bob);
            $missing = $this->api('GET', str_replace((string) $this->support, '987654', str_replace((string) $this->workstream, '987654', $uri)), $this->bob);

            $hidden->assertStatus(404);
            $missing->assertStatus(404);
            $this->assertSame($missing->json('message'), $hidden->json('message'), "{$uri}: a hidden project answers in the words of a missing one");
        }
    }

    public function test_a_filter_on_a_hidden_project_is_an_empty_list_like_a_filter_on_a_project_that_is_not_there(): void
    {
        $hidden = $this->api('GET', 'task-management/dependencies', $this->bob, ['project_id' => $this->support])->assertOk()->json('data');
        $missing = $this->api('GET', 'task-management/dependencies', $this->bob, ['project_id' => 987654])->assertOk()->json('data');

        $this->assertSame([], $hidden['dependencies']);
        $this->assertSame($missing['summary'], $hidden['summary'], 'the two answers cannot be told apart');

        $milestones = $this->api('GET', 'task-management/milestones', $this->bob, ['project_id' => $this->support])->assertOk()->json('data.milestones');
        $this->assertSame([], $milestones);
    }

    public function test_a_main_project_and_everything_in_it_stays_visible_to_the_whole_organisation(): void
    {
        foreach ($this->subjects() as $subject => $user) {
            $ids = fn ($response, string $path) => array_map('strval', array_column($response->json($path) ?? [], 'id'));

            $this->assertContains((string) $this->main, $ids($this->api('GET', 'task-management/projects', $user, ['per_page' => 100]), 'data.projects'), "{$subject}: the project list");
            $this->api('GET', "task-management/projects/{$this->main}", $user)->assertOk();
            $this->assertContains((string) $this->mainEdge, $ids($this->api('GET', 'task-management/dependencies', $user), 'data.dependencies'), "{$subject}: the dependencies");
            $this->assertContains((string) $this->mainMilestone, $ids($this->api('GET', 'task-management/milestones', $user), 'data.milestones'), "{$subject}: the milestones");
            $this->assertContains((string) $this->main, $ids($this->api('GET', 'task-management/dependencies', $user), 'data.options.projects'), "{$subject}: the project picker");
            $this->api('GET', "task-management/projects/{$this->main}/implementations", $user)->assertOk();
        }
    }

    public function test_the_support_screens_read_the_same_visibility_behind_their_own_view_right(): void
    {
        $seesList = fn (int $as) => in_array((string) $this->support, array_column($this->api('GET', 'support-projects', $as)->json('data.projects') ?? [], 'id'), true);

        // The door is the view right: a holder of it and the administrator the migration granted are let in and see it; a creator or a manager WITHOUT the right is turned back at the door.
        $this->assertTrue($seesList($this->rita));
        $this->assertTrue($seesList($this->admin));
        foreach (['creator' => $this->creator, 'manager' => $this->pm, 'colleague' => $this->bob] as $who => $user) {
            $this->api('GET', 'support-projects', $user)->assertStatus(403);
            $this->api('GET', "support-projects/{$this->support}", $user)->assertStatus(403);
        }
        $this->api('GET', "support-projects/{$this->support}", $this->rita)->assertOk()->assertJsonPath('data.id', (string) $this->support);

        // A creator who is also given the view right is let in, and sees it as the creator.
        $this->grantMenu($this->P_PLAIN, SupportProjects::MENU_LINK, ['view']);
        $this->assertTrue($seesList($this->creator));
        $this->assertTrue($seesList($this->bob), 'a holder of the right sees every Support Project of the organisation');
    }

    public function test_an_individual_deny_on_the_view_right_wins_over_the_group_tick(): void
    {
        $this->assertTrue($this->readers()['the project detail']($this->rita));

        DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->P_SUPPORT_VIEW)->update(['right_view' => 'deny']);
        \Illuminate\Support\Facades\Cache::flush();

        foreach ($this->readers() as $reader => $sees) {
            $this->assertFalse($sees($this->rita), "{$reader}: the precedence of rights is MenuRight's, not a raw can_view");
        }
    }

    public function test_membership_is_read_live_a_person_added_sees_it_and_a_person_removed_does_not(): void
    {
        $this->assertFalse($this->readers()['the project detail']($this->bob));

        $this->addMember($this->support, $this->bob);
        $this->assertTrue($this->readers()['the project detail']($this->bob));
        $this->assertTrue($this->readers()['the project list']($this->bob));

        DB::table('task_management_project_members')->where('project_id', $this->support)->where('user_id', $this->bob)->delete();
        $this->assertFalse($this->readers()['the project detail']($this->bob));
        $this->assertFalse($this->readers()['the project list']($this->bob));
    }

    public function test_the_list_pagination_counts_only_what_the_viewer_may_see(): void
    {
        $org = $this->org();
        foreach (range(1, 3) as $n) {
            $this->project(['name' => "Other rollout {$n}", 'project_kind' => 'SUPPORT', 'crm_organization_id' => $org, 'created_by' => $this->creator, 'manager_id' => $this->creator]);
        }

        // 2 main projects... one main + the hidden four: bob counts only the main project.
        $bob = $this->api('GET', 'task-management/projects', $this->bob, ['per_page' => 2]);
        $this->assertSame(1, $bob->json('data.pagination.total'));
        $this->assertSame(1, $bob->json('data.pagination.last_page'));

        $admin = $this->api('GET', 'task-management/projects', $this->admin, ['per_page' => 2]);
        $this->assertSame(5, $admin->json('data.pagination.total'), 'the privileged person counts all of them');
        $this->assertSame(3, $admin->json('data.pagination.last_page'));
    }

    public function test_a_host_before_the_migration_filters_nothing_and_stays_quiet(): void
    {
        // Nothing is a Support Project there, so nothing is hidden, and no query names a column that is not there.
        \Illuminate\Support\Facades\Schema::table('task_management_projects', function ($table) {
            $table->dropIndex('tm_projects_tenant_kind_idx');
            $table->dropIndex('tm_projects_parent_idx');
        });
        \Illuminate\Support\Facades\Schema::table('task_management_projects', fn ($table) => $table->dropColumn(['project_kind', 'parent_project_id']));
        SupportProjects::forget();

        $this->assertTrue($this->readers()['the project list']($this->bob));
        $this->assertTrue($this->readers()['the project detail']($this->bob));
        $this->assertTrue($this->readers()['the dependencies']($this->bob));
        $this->assertTrue($this->readers()['the milestones']($this->bob));
    }
}
