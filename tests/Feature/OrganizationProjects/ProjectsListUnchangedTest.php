<?php

namespace Tests\Feature\OrganizationProjects;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /api/crm/organizations/{id}/projects (the Projects tab) is the answer the screen already reads, and it must stay byte for byte what it is: the same envelope, the same five fields in the
 * same order, ids as text, the most recently touched first, archived projects included (the list never hid them), another tenant's rows and other organizations' rows never.
 *
 * Golden strings, compared with the raw body, not a shape check. The expected text is written by hand from the list's own code (CrmOrganizationController::projects), not produced by running it.
 */
class ProjectsListUnchangedTest extends TestCase
{
    use OrganizationProjectsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOrganizationProjectsWorld();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    public function test_the_answer_is_exactly_the_documented_one(): void
    {
        $acme = $this->org(null, 'Acme School');
        $beta = $this->org(null, 'Beta College');
        $older = $this->project(['name' => 'Older plan', 'code' => 'PRJ-OLD-1', 'crm_organization_id' => $acme, 'status' => 'COMPLETED', 'priority' => 'Low', 'updated_at' => '2026-11-01 09:00:00']);
        $newer = $this->project(['name' => 'Newer plan', 'code' => 'PRJ-NEW-1', 'crm_organization_id' => $acme, 'status' => 'AT RISK', 'priority' => 'High', 'updated_at' => '2026-12-10 09:00:00']);
        $archived = $this->project(['name' => 'Archived plan', 'code' => 'PRJ-ARC-1', 'crm_organization_id' => $acme, 'status' => 'ARCHIVED', 'archived_at' => '2026-12-05 09:00:00', 'updated_at' => '2026-12-05 09:00:00']);
        $this->project(['name' => 'Beta plan', 'code' => 'PRJ-BETA-1', 'crm_organization_id' => $beta]);
        $this->project(['name' => 'Free plan', 'code' => 'PRJ-FREE-1']);
        $this->project(['name' => 'Their plan', 'code' => 'PRJ-THEIRS-1', 'crm_organization_id' => $acme, 'sub_institute_id' => $this->OTHER_T, 'created_by' => $this->olive, 'updated_at' => '2026-12-12 09:00:00']);

        $expected = '{"status":1,"message":"Linked projects.","data":['
            . '{"id":"' . $newer . '","code":"PRJ-NEW-1","name":"Newer plan","status":"AT RISK","priority":"High"},'
            . '{"id":"' . $archived . '","code":"PRJ-ARC-1","name":"Archived plan","status":"ARCHIVED","priority":"Medium"},'
            . '{"id":"' . $older . '","code":"PRJ-OLD-1","name":"Older plan","status":"COMPLETED","priority":"Low"}]}';

        $response = $this->projectsOfOrganization($acme, $this->rita)->assertOk();

        $this->assertSame($expected, $response->getContent());
    }

    public function test_an_organization_with_no_project_answers_an_empty_list_and_a_missing_one_a_404(): void
    {
        $acme = $this->org(null, 'Acme School');

        $this->assertSame('{"status":1,"message":"Linked projects.","data":[]}', $this->projectsOfOrganization($acme, $this->rita)->assertOk()->getContent());
        $this->assertSame('{"status":0,"message":"Organization not found."}', $this->projectsOfOrganization(987654, $this->rita)->assertStatus(404)->getContent());
    }

    public function test_connecting_and_disconnecting_leave_the_list_answering_in_the_same_form(): void
    {
        $acme = $this->org(null, 'Acme School');
        $project = $this->project(['name' => 'Roll-out plan', 'code' => 'PRJ-ROLL-1']);

        $this->linkProject($acme, $project, $this->edie)->assertOk();
        $this->assertSame('{"status":1,"message":"Linked projects.","data":[{"id":"' . $project . '","code":"PRJ-ROLL-1","name":"Roll-out plan","status":"IN PROGRESS","priority":"Medium"}]}', $this->projectsOfOrganization($acme, $this->rita)->getContent());

        $this->unlinkProject($acme, $project, $this->edie)->assertOk();
        $this->assertSame('{"status":1,"message":"Linked projects.","data":[]}', $this->projectsOfOrganization($acme, $this->rita)->getContent());
        $this->assertSame(1, DB::table('task_management_projects')->where('id', $project)->count(), 'the project itself is still there');
    }
}
