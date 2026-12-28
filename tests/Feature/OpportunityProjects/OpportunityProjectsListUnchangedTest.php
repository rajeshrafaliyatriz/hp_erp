<?php

namespace Tests\Feature\OpportunityProjects;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /api/crm/opportunities/{id}/projects (the Projects section of the deal) is the answer the screen already reads, and it must stay byte for byte what it is: the same envelope, the same
 * five fields in the same order, ids as text, the most recently touched first, archived projects included (the list never hid them), another tenant's rows and other deals' rows never. The new
 * connect and disconnect routes add to it nothing it did not say before (a delivery project is not marked here: the page asks the customer products for that).
 *
 * Golden strings, compared with the raw body, not a shape check. The expected text is written by hand from the list's own code (CrmOpportunityController::projects), not produced by running it.
 */
class OpportunityProjectsListUnchangedTest extends TestCase
{
    use OpportunityProjectsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOpportunityProjectsWorld();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    protected function tearDown(): void
    {
        $this->tearDownOrganizationProjectsWorld();
        parent::tearDown();
    }

    public function test_the_answer_is_exactly_the_documented_one(): void
    {
        $acme = $this->org(null, 'Acme School');
        $deal = $this->opportunity($acme, 'Acme renewal');
        $upsell = $this->opportunity($acme, 'Acme upsell');
        $older = $this->project(['name' => 'Older plan', 'code' => 'PRJ-OLD-1', 'crm_opportunity_id' => $deal, 'status' => 'COMPLETED', 'priority' => 'Low', 'updated_at' => '2026-11-01 09:00:00']);
        $newer = $this->project(['name' => 'Newer plan', 'code' => 'PRJ-NEW-1', 'crm_opportunity_id' => $deal, 'status' => 'AT RISK', 'priority' => 'High', 'updated_at' => '2026-12-10 09:00:00']);
        $archived = $this->project(['name' => 'Archived plan', 'code' => 'PRJ-ARC-1', 'crm_opportunity_id' => $deal, 'status' => 'ARCHIVED', 'archived_at' => '2026-12-05 09:00:00', 'updated_at' => '2026-12-05 09:00:00']);
        $this->project(['name' => 'Upsell plan', 'code' => 'PRJ-UPS-1', 'crm_opportunity_id' => $upsell]);
        $this->project(['name' => 'Free plan', 'code' => 'PRJ-FREE-1']);
        $this->project(['name' => 'Their plan', 'code' => 'PRJ-THEIRS-1', 'crm_opportunity_id' => $deal, 'sub_institute_id' => $this->OTHER_T, 'created_by' => $this->olive, 'updated_at' => '2026-12-12 09:00:00']);

        $expected = '{"status":1,"message":"Linked projects.","data":['
            . '{"id":"' . $newer . '","code":"PRJ-NEW-1","name":"Newer plan","status":"AT RISK","priority":"High"},'
            . '{"id":"' . $archived . '","code":"PRJ-ARC-1","name":"Archived plan","status":"ARCHIVED","priority":"Medium"},'
            . '{"id":"' . $older . '","code":"PRJ-OLD-1","name":"Older plan","status":"COMPLETED","priority":"Low"}]}';

        $response = $this->projectsOfOpportunity($deal, $this->rita)->assertOk();

        $this->assertSame($expected, $response->getContent());
    }

    public function test_a_deal_with_no_project_answers_an_empty_list_and_a_missing_one_a_404(): void
    {
        $deal = $this->opportunity($this->org(null, 'Acme School'), 'Acme renewal');

        $this->assertSame('{"status":1,"message":"Linked projects.","data":[]}', $this->projectsOfOpportunity($deal, $this->rita)->assertOk()->getContent());
        $this->assertSame('{"status":0,"message":"Opportunity not found."}', $this->projectsOfOpportunity(987654, $this->rita)->assertStatus(404)->getContent());
    }

    public function test_connecting_and_disconnecting_leave_the_list_answering_in_the_same_form(): void
    {
        $deal = $this->opportunity($this->org(null, 'Acme School'), 'Acme renewal');
        $project = $this->project(['name' => 'Roll-out plan', 'code' => 'PRJ-ROLL-1']);

        $this->linkOpportunityProject($deal, $project, $this->olly)->assertOk();
        $this->assertSame('{"status":1,"message":"Linked projects.","data":[{"id":"' . $project . '","code":"PRJ-ROLL-1","name":"Roll-out plan","status":"IN PROGRESS","priority":"Medium"}]}', $this->projectsOfOpportunity($deal, $this->rita)->getContent());

        $this->unlinkOpportunityProject($deal, $project, $this->olly)->assertOk();
        $this->assertSame('{"status":1,"message":"Linked projects.","data":[]}', $this->projectsOfOpportunity($deal, $this->rita)->getContent());
        $this->assertSame(1, DB::table('task_management_projects')->where('id', $project)->count(), 'the project itself is still there');
    }
}
