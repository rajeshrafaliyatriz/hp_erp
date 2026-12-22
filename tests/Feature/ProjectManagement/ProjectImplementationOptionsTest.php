<?php

namespace Tests\Feature\ProjectManagement;

use App\Services\TaskManagement\SupportProjects;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SupportProjects\SpliceWorld;
use Tests\TestCase;

/**
 * Project Management merge, Track A, 3.3: `GET /task-management/projects/implementation-options?search=` answers with the payload of `ProjectController::supportOptions` (the customers, the
 * main projects this viewer may see, the departments, the people), to a person who may create or change a project, with no right on the Support Projects row.
 */
class ProjectImplementationOptionsTest extends TestCase
{
    use SpliceWorld;

    private int $main;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSpliceWorld();
        $this->org(null, 'Acme Ltd');
        $this->org(null, 'Beta Corp');
        $this->org($this->OTHER_T, 'Their customer');
        $deleted = $this->org(null, 'Gone Inc');
        DB::table('crm_organizations')->where('id', $deleted)->update(['deleted_at' => now()]);
        DB::table('hrms_departments')->insert(['department' => 'Alpha', 'sub_institute_id' => $this->T]);
        DB::table('hrms_departments')->insert(['department' => 'Theirs', 'sub_institute_id' => $this->OTHER_T]);
        $this->main = $this->project(['name' => 'Main project']);
        $this->project(['name' => 'Archived main', 'status' => 'ARCHIVED', 'archived_at' => now()]);
        $this->project(['name' => 'A child', 'project_kind' => 'SUPPORT', 'crm_organization_id' => 1, 'parent_project_id' => $this->main, 'created_by' => $this->creator, 'manager_id' => $this->pm]);
        $this->project(['name' => 'Their project', 'sub_institute_id' => $this->OTHER_T, 'created_by' => $this->olive, 'manager_id' => $this->olive]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    public function test_it_is_the_payload_of_the_support_doors_options_for_a_person_with_no_right_on_the_support_projects_row(): void
    {
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->whereIn('menu_id', DB::table('tblmenumaster_g2g')->where('access_link', SupportProjects::MENU_LINK)->pluck('id'))->where('profile_id', $this->P_PRIVILEGED_ELSE)->count());

        $response = $this->api('GET', 'task-management/projects/implementation-options', $this->hana);

        $response->assertOk()->assertJsonPath('message', 'Support project options retrieved successfully.');
        $data = $response->json('data');
        $this->assertSame(['customers', 'customers_capped', 'main_projects', 'departments', 'users', 'statuses', 'priorities'], array_keys($data));
        $this->assertSame(['Acme Ltd', 'Beta Corp'], array_column($data['customers'], 'name'), 'this organisation\'s, not deleted, by name');
        $this->assertFalse($data['customers_capped']);
        $this->assertSame(['Main project'], array_column($data['main_projects'], 'name'), 'running main projects only: not archived, not a child, not another organisation\'s');
        $this->assertSame(['Alpha'], array_column($data['departments'], 'name'));
        $this->assertContains('Ada Admin', array_column($data['users'], 'name'));
        $this->assertNotContains('Olive Outsider', array_column($data['users'], 'name'));

        // The same payload as the Support door's, for a holder of its right.
        $this->grantMenu($this->P_PRIVILEGED, SupportProjects::MENU_LINK, ['view']);
        $this->assertSame($data, $this->api('GET', 'support-projects/options', $this->admin)->json('data'));
    }

    public function test_the_customers_can_be_searched_and_the_main_projects_are_the_ones_the_viewer_may_see(): void
    {
        $this->assertSame(['Beta Corp'], array_column($this->api('GET', 'task-management/projects/implementation-options', $this->hana, ['search' => 'beta'])->json('data.customers'), 'name'));
        $this->assertSame([], $this->api('GET', 'task-management/projects/implementation-options', $this->hana, ['search' => 'nothing like it'])->json('data.customers'));
    }

    public function test_it_is_for_the_people_who_may_create_or_change_a_project_and_for_nobody_else(): void
    {
        $this->api('GET', 'task-management/projects/implementation-options', $this->pm)->assertStatus(403)->assertJsonPath('message', 'You do not have permission to perform this action.');
        $this->api('GET', 'task-management/projects/implementation-options', $this->bob)->assertStatus(403);
        $this->api('GET', 'task-management/projects/implementation-options', $this->admin)->assertOk();
        $this->assertSame(401, $this->flushHeaders()->getJson('/api/task-management/projects/implementation-options?syear=2025')->status());
    }
}
