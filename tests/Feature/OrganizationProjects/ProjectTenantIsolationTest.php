<?php

namespace Tests\Feature\OrganizationProjects;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two organisations (tenants) share these tables. Whatever id a caller names, they only ever reach their own:
 *   - another tenant's PROJECT answers "Project not found." (the same as a project that does not exist) and is not written;
 *   - another tenant's ORGANIZATION answers "Organization not found." and nothing is written (on connect, disconnect and the picker);
 *   - the picker never lists another tenant's projects, and never names another tenant's organization;
 *   - a person of the other tenant cannot touch ours with ours' ids either.
 */
class ProjectTenantIsolationTest extends TestCase
{
    use OrganizationProjectsWorld;

    private int $acme;

    private int $theirOrg;

    private int $ours;

    private int $theirs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOrganizationProjectsWorld();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->acme = $this->org($this->T, 'Acme School');
        $this->theirOrg = $this->org($this->OTHER_T, 'Their School');
        $this->ours = $this->project(['name' => 'Our plan', 'code' => 'PRJ-OURS-1']);
        $this->theirs = $this->project(['name' => 'Their secret plan', 'code' => 'PRJ-THEIRS-1', 'sub_institute_id' => $this->OTHER_T, 'created_by' => $this->olive]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    public function test_another_tenants_project_is_404_and_is_not_written(): void
    {
        $before = $this->projectRow($this->theirs);
        $neighbours = $this->neighbours();

        $this->linkProject($this->acme, $this->theirs, $this->edie)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'Project not found.']);

        $this->assertSame($before, $this->projectRow($this->theirs));
        $this->assertSame($neighbours, $this->neighbours());
        $this->assertSame([], $this->listedIds($this->acme, $this->edie));
    }

    public function test_another_tenants_organization_is_404_and_nothing_is_written(): void
    {
        $before = $this->projectRow($this->ours);

        $this->linkProject($this->theirOrg, $this->ours, $this->edie)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'Organization not found.']);
        $this->unlinkProject($this->theirOrg, $this->ours, $this->edie)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'Organization not found.']);
        $this->projectOptions($this->theirOrg, $this->edie)->assertStatus(404);
        $this->projectsOfOrganization($this->theirOrg, $this->edie)->assertStatus(404);

        $this->assertSame($before, $this->projectRow($this->ours));
    }

    public function test_a_person_of_the_other_tenant_cannot_reach_ours_with_our_ids(): void
    {
        $before = $this->projectRow($this->ours);

        $this->linkProject($this->acme, $this->ours, $this->erin)->assertStatus(404)->assertJsonPath('message', 'Organization not found.');
        $this->linkProject($this->theirOrg, $this->ours, $this->erin)->assertStatus(404)->assertJsonPath('message', 'Project not found.');

        $this->assertSame($before, $this->projectRow($this->ours));
        $this->assertNull($this->heldBy($this->ours));
    }

    public function test_a_project_of_ours_that_points_at_their_organization_cannot_be_disconnected_through_ours(): void
    {
        // Corrupt data no screen can make: our project row pointing at the other tenant's organization id. Nobody of ours can reach it through the other tenant's organization (404), and
        // through ours it is simply not linked to it (404).
        DB::table('task_management_projects')->where('id', $this->ours)->update(['crm_organization_id' => $this->theirOrg]);
        $before = $this->projectRow($this->ours);

        $this->unlinkProject($this->theirOrg, $this->ours, $this->edie)->assertStatus(404);
        $this->unlinkProject($this->acme, $this->ours, $this->edie)->assertStatus(404)->assertJsonPath('message', 'That project is not linked to this organization.');

        $this->assertSame($before, $this->projectRow($this->ours));
    }

    public function test_another_tenants_project_cannot_be_disconnected_either(): void
    {
        DB::table('task_management_projects')->where('id', $this->theirs)->update(['crm_organization_id' => $this->theirOrg]);
        $before = $this->projectRow($this->theirs);

        // Even naming OUR organization id (which the project is not linked to) or theirs (which is not ours): nothing changes.
        $this->unlinkProject($this->acme, $this->theirs, $this->edie)->assertStatus(404)->assertJsonPath('message', 'That project is not linked to this organization.');
        $this->unlinkProject($this->theirOrg, $this->theirs, $this->edie)->assertStatus(404)->assertJsonPath('message', 'Organization not found.');

        $this->assertSame($before, $this->projectRow($this->theirs));
    }

    public function test_the_picker_lists_only_our_projects_and_names_only_our_organizations(): void
    {
        $secretHolder = $this->org($this->OTHER_T, 'Foreign Secret Ltd');
        DB::table('task_management_projects')->where('id', $this->theirs)->update(['crm_organization_id' => $secretHolder]);
        DB::table('task_management_projects')->where('id', $this->ours)->update(['crm_organization_id' => $secretHolder]);

        $response = $this->projectOptions($this->acme, $this->edie)->assertOk();

        $this->assertSame([(string) $this->ours], collect($response->json('data'))->pluck('id')->all(), 'only our project');
        $this->assertNull($response->json('data.0.linked_to'), 'an organisation of another tenant is not a holder of ours');
        $this->assertStringNotContainsString('Their secret plan', $response->getContent());
        $this->assertStringNotContainsString('Foreign Secret', $response->getContent());
    }
}
