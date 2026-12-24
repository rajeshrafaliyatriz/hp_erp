<?php

namespace Tests\Feature\OrganizationProjects;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * POST /api/crm/organizations/{id}/projects {project_id}: a free project is connected to the Organization, and NOTHING ELSE changes.
 *
 * Proved on the stored rows, not on the answer alone: the project row differs from what it was in exactly crm_organization_id (and who/when it was touched, as the project's own update does),
 * and every neighbouring table (the tasks, the filing of tasks in projects, the team, the workstreams, the milestones, the organisations, the opportunities) is byte for byte what it was.
 */
class LinkProjectTest extends TestCase
{
    use OrganizationProjectsWorld;

    private int $acme;

    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOrganizationProjectsWorld();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->acme = $this->org(null, 'Acme School');
        $this->project = $this->project(['name' => 'Roll-out plan', 'code' => 'PRJ-ROLL-1', 'priority' => 'High', 'status' => 'AT RISK', 'client_name' => 'Acme (free text)', 'crm_opportunity_id' => 4242]);

        // A project with tasks, a team, a workstream and a milestone: a link must not drag any of it along.
        $task = $this->task(['task_title' => 'Order the hardware']);
        $this->fileTask($this->project, $task);
        $this->addMember($this->project, $this->member);
        $this->workstream($this->project, 'Delivery');
        $this->milestoneRow($this->project, 'Go live', $this->admin);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    public function test_a_free_project_is_connected_and_only_the_connection_is_written(): void
    {
        $before = $this->projectRow($this->project);
        $neighbours = $this->neighbours();
        Carbon::setTestNow('2026-12-16 10:30:00');

        $response = $this->linkProject($this->acme, $this->project, $this->edie);

        $response->assertOk()->assertExactJson([
            'status' => 1,
            'message' => 'Project linked.',
            'data' => ['id' => (string) $this->project, 'code' => 'PRJ-ROLL-1', 'name' => 'Roll-out plan', 'status' => 'AT RISK', 'priority' => 'High'],
        ]);

        $after = $this->projectRow($this->project);
        $changed = array_keys(array_diff_assoc($after, $before));
        sort($changed);
        $this->assertSame(['crm_organization_id', 'updated_at', 'updated_by'], $changed, 'the connection, and who and when: nothing else of the project row');
        $this->assertSame($this->acme, (int) $after['crm_organization_id']);
        $this->assertSame($this->edie, (int) $after['updated_by']);
        $this->assertSame('2026-12-16 10:30:00', $after['updated_at']);
        $this->assertSame(4242, (int) $after['crm_opportunity_id'], 'the opportunity link is not touched');
        $this->assertSame('Acme (free text)', $after['client_name'], 'the free-text client name is not touched');
        $this->assertSame($neighbours, $this->neighbours(), 'no task, filing, team member, workstream, milestone, organisation or opportunity changed');
    }

    public function test_the_projects_tab_then_lists_it_with_the_shape_it_always_had(): void
    {
        $this->assertSame([], $this->listedIds($this->acme, $this->edie), 'nothing yet');

        $this->linkProject($this->acme, $this->project, $this->edie)->assertOk();

        $this->projectsOfOrganization($this->acme, $this->edie)->assertOk()->assertExactJson([
            'status' => 1,
            'message' => 'Linked projects.',
            'data' => [['id' => (string) $this->project, 'code' => 'PRJ-ROLL-1', 'name' => 'Roll-out plan', 'status' => 'AT RISK', 'priority' => 'High']],
        ]);
    }

    public function test_the_project_id_may_arrive_as_text_as_a_form_sends_it(): void
    {
        $this->linkProject($this->acme, (string) $this->project, $this->edie)->assertOk();

        $this->assertSame($this->acme, $this->heldBy($this->project));
    }

    public function test_a_missing_or_nonsense_project_id_is_a_plain_422_and_writes_nothing(): void
    {
        $neighbours = $this->neighbours();
        $before = $this->projectRow($this->project);

        foreach ([null, '', 'abc', 0, -3, 1.5, [1]] as $bad) {
            $response = $this->linkProject($this->acme, $bad, $this->edie);

            $response->assertStatus(422)->assertExactJson(['status' => 0, 'message' => 'Choose a project to link.']);
        }
        $this->api('POST', "crm/organizations/{$this->acme}/projects", $this->edie, [])->assertStatus(422)->assertJsonPath('message', 'Choose a project to link.');

        $this->assertSame($before, $this->projectRow($this->project));
        $this->assertSame($neighbours, $this->neighbours());
    }

    public function test_a_project_that_does_not_exist_is_404_and_so_is_an_organization_that_does_not_exist(): void
    {
        $this->linkProject($this->acme, 987654, $this->edie)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'Project not found.']);
        $this->linkProject(987654, $this->project, $this->edie)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'Organization not found.']);

        $this->assertNull($this->heldBy($this->project));
    }

    public function test_an_organization_in_the_recycle_bin_cannot_be_connected_to(): void
    {
        DB::table('crm_organizations')->where('id', $this->acme)->update(['deleted_at' => now()]);

        $this->linkProject($this->acme, $this->project, $this->edie)->assertStatus(404)->assertJsonPath('message', 'Organization not found.');

        $this->assertNull($this->heldBy($this->project));
    }

    public function test_a_project_of_another_school_year_of_the_same_organisation_can_be_connected(): void
    {
        // Projects are filed by school year, the Projects tab already lists every year: the connection is the organisation's, not the year's.
        $older = $this->project(['name' => 'Last year', 'code' => 'PRJ-OLD-1', 'syear' => '2024']);

        $this->linkProject($this->acme, $older, $this->edie)->assertOk();

        $this->assertSame([(string) $older], $this->listedIds($this->acme, $this->edie));
    }
}
