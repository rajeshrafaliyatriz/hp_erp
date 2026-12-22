<?php

namespace Tests\Feature\ProjectManagement;

use Illuminate\Support\Facades\DB;
use Tests\Feature\SupportProjects\SpliceWorld;
use Tests\TestCase;

/**
 * Project Management merge, Track A, 3.1: the generic project resource (`GET /task-management/projects`, `/{id}`, and the answers of create and update) gains the keys the Support door
 * returned (`customer`, `parent`, `departments`, `counts`, `can`; `project_kind` and `parent_project_id` were already there), with the same names and shapes, AFTER the keys it always had,
 * and without changing one of them. The list costs the same number of queries for 2 projects as for 29.
 */
class ProjectResourceKeysTest extends TestCase
{
    use SpliceWorld;

    /** The keys of a project in the list, in the order the resource has always given them. */
    private const LEGACY = [
        'id', 'code', 'name', 'category', 'description', 'department_id', 'department', 'sponsor_id', 'sponsor', 'manager_id', 'manager', 'team_size', 'priority', 'status', 'start_date', 'due_date',
        'budget_estimate', 'client_name', 'crm_organization_id', 'crm_organization_name', 'crm_opportunity_id', 'crm_opportunity_name', 'regulatory_flags', 'members_count', 'tasks_total',
        'tasks_completed', 'progress', 'progress_basis', 'archived_at', 'project_kind', 'parent_project_id', 'parent_project_name',
    ];

    private const ADDED = ['customer', 'parent', 'departments', 'counts', 'can'];

    private int $org;
    private int $main;
    private int $support;
    private int $deptA;
    private int $deptB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSpliceWorld();
        $this->org = $this->org(null, 'Acme Ltd');
        $this->deptA = (int) DB::table('hrms_departments')->insertGetId(['department' => 'Alpha', 'sub_institute_id' => $this->T]);
        $this->deptB = (int) DB::table('hrms_departments')->insertGetId(['department' => 'Beta', 'sub_institute_id' => $this->T]);
        $this->main = $this->project(['name' => 'Main project', 'start_date' => '2026-12-01', 'due_date' => '2027-02-28', 'created_by' => $this->admin, 'manager_id' => $this->pm]);
        $this->support = $this->project(['name' => 'Acme rollout', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'parent_project_id' => $this->main, 'created_by' => $this->admin, 'manager_id' => $this->pm,
            'department_id' => $this->deptB, 'start_date' => '2026-12-10', 'due_date' => '2027-03-31']);
        DB::table('task_management_project_departments')->insert([
            ['project_id' => $this->support, 'department_id' => $this->deptA, 'is_primary' => 0, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()],
            ['project_id' => $this->support, 'department_id' => $this->deptB, 'is_primary' => 1, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()],
        ]);
        foreach ([['2026-12-05', 'PENDING'], ['2026-12-30', 'PENDING'], ['2026-12-01', 'COMPLETED']] as [$due, $status]) {
            $this->fileTask($this->support, $this->task(['task_date' => $due, 'status' => $status]));
        }
        foreach (['Open', 'Closed', 'Open'] as $status) {
            $ticket = $this->ticket(['organization_id' => $this->org, 'status' => $status]);
            DB::table('task_management_project_tickets')->insert(['sub_institute_id' => $this->T, 'project_id' => $this->support, 'ticket_id' => $ticket, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    /** @return array<string,array<string,mixed>> the list, by project id */
    private function listed(int $as, array $query = []): array
    {
        $response = $this->api('GET', 'task-management/projects', $as, $query + ['per_page' => 100]);
        $this->assertSame(200, $response->status(), $response->getContent());

        return array_column($response->json('data.projects'), null, 'id');
    }

    public function test_the_list_keeps_every_key_it_had_in_its_order_and_appends_the_new_ones(): void
    {
        foreach ($this->listed($this->admin) as $id => $project) {
            $this->assertSame(array_merge(self::LEGACY, self::ADDED), array_keys($project), "project {$id}: the old keys first, in their order, then the new ones");
        }
    }

    public function test_the_new_keys_say_what_the_support_door_says(): void
    {
        $by = $this->listed($this->admin);
        $support = $by[(string) $this->support];

        $this->assertSame('SUPPORT', $support['project_kind']);
        $this->assertSame((string) $this->main, $support['parent_project_id']);
        $this->assertSame(['id' => (string) $this->org, 'name' => 'Acme Ltd'], $support['customer']);
        $this->assertSame(['id' => (string) $this->main, 'name' => 'Main project', 'code' => 'PRJ-00001', 'start' => '2026-12-01', 'due' => '2027-02-28'], $support['parent']);
        $this->assertSame([['id' => (string) $this->deptB, 'name' => 'Beta', 'primary' => true], ['id' => (string) $this->deptA, 'name' => 'Alpha', 'primary' => false]], $support['departments'], 'the primary first');
        $this->assertSame(['tasks' => 3, 'overdue' => 1, 'tickets_open' => 2], $support['counts'], 'one task is past its date and not done; one ticket is closed');
        $this->assertSame(['edit' => true], $support['can'], 'Ada created it and is of the privileged tier');

        // The main project: no customer, no parent, nothing counted, and the old keys say what they always said.
        $main = $by[(string) $this->main];
        $this->assertNull($main['customer']);
        $this->assertNull($main['parent']);
        $this->assertSame([], $main['departments']);
        $this->assertSame(['tasks' => 0, 'overdue' => 0, 'tickets_open' => 0], $main['counts']);
        $this->assertSame('STANDARD', $main['project_kind']);
        $this->assertNull($main['parent_project_id']);
        $this->assertSame('Acme rollout', $support['name']);
        $this->assertSame('Main project', $support['parent_project_name']);
        $this->assertSame('Acme Ltd', $support['crm_organization_name']);
    }

    public function test_can_edit_is_the_authority_the_update_route_asks_for_the_privileged_tier_and_the_projects_own_people(): void
    {
        $this->assertSame(['edit' => true], $this->listed($this->admin)[(string) $this->support]['can'], 'privileged and its creator');
        $this->assertSame(['edit' => false], $this->listed($this->hana)[(string) $this->support]['can'], 'privileged, but not one of its people');
        $this->assertSame(['edit' => false], $this->listed($this->pm)[(string) $this->support]['can'], 'its manager, but a plain role: the route refuses her (project.manage)');
        $this->assertSame(['edit' => false], $this->listed($this->pm)[(string) $this->main]['can']);
        // And the route agrees with what `can` said.
        $this->api('PUT', "task-management/projects/{$this->support}", $this->pm, ['name' => 'X', 'manager_id' => $this->pm])->assertStatus(403);
    }

    public function test_the_detail_adds_the_new_keys_after_its_own_and_keeps_the_departments_where_they_were_with_both_spellings_of_primary(): void
    {
        $response = $this->api('GET', "task-management/projects/{$this->support}", $this->admin);
        $response->assertOk();
        $keys = array_keys($response->json('data'));

        $this->assertSame(array_merge(self::LEGACY, ['members', 'workstreams', 'task_ids', 'tasks', 'departments'], ['customer', 'parent', 'counts', 'can']), $keys, 'the detail\'s own keys, then the new ones; `departments` stays where it was');
        $this->assertSame([
            ['id' => (string) $this->deptB, 'name' => 'Beta', 'is_primary' => true, 'primary' => true],
            ['id' => (string) $this->deptA, 'name' => 'Alpha', 'is_primary' => false, 'primary' => false],
        ], $response->json('data.departments'));
        $this->assertSame(['tasks' => 3, 'overdue' => 1, 'tickets_open' => 2], $response->json('data.counts'));
    }

    public function test_the_answers_of_create_and_update_carry_the_new_keys_too(): void
    {
        $created = $this->api('POST', 'task-management/projects', $this->admin, [
            'name' => 'Another rollout', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'parent_project_id' => $this->main, 'manager_id' => $this->admin,
            'department_ids' => [$this->deptA, $this->deptB], 'primary_department_id' => $this->deptA, 'priority' => 'High', 'description' => 'd', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31',
        ]);
        $created->assertStatus(201);
        $this->assertSame(['id' => (string) $this->org, 'name' => 'Acme Ltd'], $created->json('data.customer'));
        $this->assertSame('Main project', $created->json('data.parent.name'));
        $this->assertSame([['id' => (string) $this->deptA, 'name' => 'Alpha', 'primary' => true], ['id' => (string) $this->deptB, 'name' => 'Beta', 'primary' => false]], $created->json('data.departments'), 'the answer of a create has the shape of the list, as it always had');
        $this->assertSame(['tasks' => 0, 'overdue' => 0, 'tickets_open' => 0], $created->json('data.counts'));
        $this->assertSame(['edit' => true], $created->json('data.can'));

        $updated = $this->api('PUT', "task-management/projects/{$created->json('data.id')}", $this->admin, [
            'name' => 'Renamed rollout', 'manager_id' => $this->admin, 'description' => 'd', 'priority' => 'High', 'start_date' => '2026-12-01', 'due_date' => '2026-12-31',
        ]);
        $updated->assertOk();
        $this->assertSame('Renamed rollout', $updated->json('data.name'));
        $this->assertSame('Acme Ltd', $updated->json('data.customer.name'), 'an update that does not name the customer leaves it');
        $this->assertSame(array_merge(self::LEGACY, ['members', 'workstreams', 'task_ids', 'tasks', 'departments'], ['customer', 'parent', 'counts', 'can']), array_keys($updated->json('data')));
    }

    public function test_the_list_costs_the_same_number_of_queries_for_2_projects_as_for_29(): void
    {
        $count = function () {
            // The first call of a person learns her role for the life of the process.
            $this->api('GET', 'task-management/projects', $this->admin, ['per_page' => 100])->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->api('GET', 'task-management/projects', $this->admin, ['per_page' => 100])->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $few = $count();
        for ($i = 0; $i < 27; $i++) {
            $id = $this->project(['name' => "Filler {$i}"]);
            DB::table('task_management_project_departments')->insert(['project_id' => $id, 'department_id' => $this->deptA, 'is_primary' => 1, 'created_by' => $this->admin, 'created_at' => now(), 'updated_at' => now()]);
            $this->fileTask($id, $this->task());
        }
        $many = $count();

        $this->assertCount(29, $this->listed($this->admin), '2 projects, then 27 more');
        $this->assertSame($few, $many, 'the three extra reads (departments, overdue tasks, open tickets) are for the whole page');
    }

    public function test_a_project_the_viewer_may_not_see_is_still_not_there(): void
    {
        // The visibility rule is the one of before: the Support Project of this fixture is hidden from a colleague, and so are its keys.
        $this->assertArrayNotHasKey((string) $this->support, $this->listed($this->bob));
        $this->api('GET', "task-management/projects/{$this->support}", $this->bob)->assertStatus(404);
        $this->assertArrayHasKey((string) $this->main, $this->listed($this->bob));
    }
}
