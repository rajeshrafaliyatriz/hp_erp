<?php

namespace Tests\Feature\OpportunityProjects;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * DELETE /api/crm/opportunities/{id}/projects/{projectId}: takes a project off THIS deal (crm_opportunity_id back to NULL) and writes nothing else: the project's Organization stays.
 *
 * It works only for a project that is connected to this deal: a free one, one held by another deal and one that does not exist all answer the same 404 and are not written, and so does the
 * second call after a first one that worked. The one refusal is 422: a product's DELIVERY project (a project a live crm_customer_products.project_id points at) stays on its deal, and nothing
 * is written; once the product is removed the project is unlinked like any other.
 */
class UnlinkOpportunityProjectTest extends TestCase
{
    use OpportunityProjectsWorld;

    private int $acme;

    private int $deal;

    private int $upsell;

    private int $mine;

    private int $theirs;

    private int $free;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOpportunityProjectsWorld();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->acme = $this->org(null, 'Acme School');
        $this->deal = $this->opportunity($this->acme, 'Acme renewal');
        $this->upsell = $this->opportunity($this->acme, 'Acme upsell');
        $this->mine = $this->project(['name' => 'Deal plan', 'code' => 'PRJ-DEAL-1', 'crm_opportunity_id' => $this->deal, 'crm_organization_id' => $this->acme]);
        $this->theirs = $this->project(['name' => 'Upsell plan', 'code' => 'PRJ-UPS-1', 'crm_opportunity_id' => $this->upsell]);
        $this->free = $this->project(['name' => 'Free plan', 'code' => 'PRJ-FREE-1']);

        $task = $this->task(['task_title' => 'Keep me']);
        $this->fileTask($this->mine, $task);
        $this->addMember($this->mine, $this->member);
    }

    protected function tearDown(): void
    {
        $this->tearDownOrganizationProjectsWorld();
        parent::tearDown();
    }

    public function test_it_takes_the_project_off_and_writes_nothing_else(): void
    {
        $before = $this->projectRow($this->mine);
        $neighbours = $this->neighbours();
        Carbon::setTestNow('2026-12-16 11:00:00');

        $this->unlinkOpportunityProject($this->deal, $this->mine, $this->olly)
            ->assertOk()
            ->assertExactJson(['status' => 1, 'message' => 'Project unlinked.', 'data' => ['id' => (string) $this->mine]]);

        $after = $this->projectRow($this->mine);
        $changed = array_keys(array_diff_assoc($after, $before));
        sort($changed);
        $this->assertSame(['crm_opportunity_id', 'updated_at', 'updated_by'], $changed);
        $this->assertNull($after['crm_opportunity_id']);
        $this->assertSame($this->olly, (int) $after['updated_by']);
        $this->assertSame($this->acme, (int) $after['crm_organization_id'], 'the organization link is not touched');
        $this->assertSame($neighbours, $this->neighbours(), 'its tasks, its team, the organisations and the deals: untouched');
        $this->assertSame([], $this->listedIdsOfOpportunity($this->deal, $this->olly));
        $this->assertSame([(string) $this->mine], $this->listedIds($this->acme, $this->rita), 'and it is still on its organization\'s Projects list');
    }

    public function test_the_second_call_is_a_404_and_changes_nothing(): void
    {
        $this->unlinkOpportunityProject($this->deal, $this->mine, $this->olly)->assertOk();
        $stored = $this->projectRow($this->mine);

        Carbon::setTestNow('2026-12-17 08:00:00');
        $this->unlinkOpportunityProject($this->deal, $this->mine, $this->olly)
            ->assertStatus(404)
            ->assertExactJson(['status' => 0, 'message' => 'That project is not linked to this opportunity.']);

        $this->assertSame($stored, $this->projectRow($this->mine));
    }

    public function test_a_project_held_by_another_deal_is_not_unlinked_through_this_one(): void
    {
        $before = $this->projectRow($this->theirs);

        $this->unlinkOpportunityProject($this->deal, $this->theirs, $this->olly)
            ->assertStatus(404)
            ->assertExactJson(['status' => 0, 'message' => 'That project is not linked to this opportunity.']);

        $this->assertSame($before, $this->projectRow($this->theirs));
        $this->assertSame($this->upsell, $this->heldByOpportunity($this->theirs));
    }

    public function test_a_free_project_and_a_project_that_does_not_exist_are_the_same_404(): void
    {
        $before = $this->projectRow($this->free);

        $this->unlinkOpportunityProject($this->deal, $this->free, $this->olly)->assertStatus(404)->assertJsonPath('message', 'That project is not linked to this opportunity.');
        $this->unlinkOpportunityProject($this->deal, 987654, $this->olly)->assertStatus(404)->assertJsonPath('message', 'That project is not linked to this opportunity.');

        $this->assertSame($before, $this->projectRow($this->free));
    }

    public function test_a_deal_that_does_not_exist_is_404(): void
    {
        $this->unlinkOpportunityProject(987654, $this->mine, $this->olly)->assertStatus(404)->assertJsonPath('message', 'Opportunity not found.');

        $this->assertSame($this->deal, $this->heldByOpportunity($this->mine));
    }

    public function test_an_archived_project_can_be_unlinked_so_it_can_be_cleaned_up(): void
    {
        DB::table('task_management_projects')->where('id', $this->mine)->update(['archived_at' => '2026-12-01 10:00:00', 'status' => 'ARCHIVED']);

        $this->unlinkOpportunityProject($this->deal, $this->mine, $this->olly)->assertOk();

        $this->assertNull($this->heldByOpportunity($this->mine));
    }

    public function test_connecting_it_again_afterwards_works(): void
    {
        $this->unlinkOpportunityProject($this->deal, $this->mine, $this->olly)->assertOk();
        $this->linkOpportunityProject($this->upsell, $this->mine, $this->olly)->assertOk();

        $this->assertSame($this->upsell, $this->heldByOpportunity($this->mine));
        $this->assertSame([], $this->listedIdsOfOpportunity($this->deal, $this->olly));
        $this->assertEqualsCanonicalizing([(string) $this->theirs, (string) $this->mine], $this->listedIdsOfOpportunity($this->upsell, $this->olly));
    }

    // ── a product's delivery project ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_delivery_project_is_refused_with_a_sentence_and_nothing_is_written(): void
    {
        $this->customerProduct($this->acme, $this->mine, false, null, $this->deal);
        $before = $this->projectRow($this->mine);
        $neighbours = $this->neighbours();

        $this->unlinkOpportunityProject($this->deal, $this->mine, $this->olly)
            ->assertStatus(422)
            ->assertExactJson(['status' => 0, 'message' => 'This project delivers a product the customer bought, so it stays linked. Remove the product to unlink it.']);

        $this->assertSame($before, $this->projectRow($this->mine), 'the project row, its updated_at and updated_by included');
        $this->assertSame($neighbours, $this->neighbours());
        $this->assertSame([(string) $this->mine], $this->listedIdsOfOpportunity($this->deal, $this->olly), 'still on the deal');
    }

    public function test_the_guard_is_about_a_live_product_of_this_organisation_only(): void
    {
        // A removed product keeps its project id but is gone: it does not hold the project. Another organisation's product row with the same id is not ours to be held by.
        $this->customerProduct($this->acme, $this->mine, true);
        $this->customerProduct($this->org($this->OTHER_T, 'Their School'), $this->mine, false, $this->OTHER_T);

        $this->unlinkOpportunityProject($this->deal, $this->mine, $this->olly)->assertOk();

        $this->assertNull($this->heldByOpportunity($this->mine));
    }

    public function test_after_the_product_is_removed_the_delivery_project_can_be_unlinked(): void
    {
        $product = $this->customerProduct($this->acme, $this->mine, false, null, $this->deal);
        $this->unlinkOpportunityProject($this->deal, $this->mine, $this->olly)->assertStatus(422);

        DB::table('crm_customer_products')->where('id', $product)->update(['deleted_at' => now()]);
        $this->unlinkOpportunityProject($this->deal, $this->mine, $this->olly)->assertOk();

        $this->assertNull($this->heldByOpportunity($this->mine));
    }

    public function test_a_host_without_the_customer_products_table_has_no_delivery_projects_and_unlinks_as_before(): void
    {
        DB::statement('DROP TABLE crm_customer_products');

        $this->unlinkOpportunityProject($this->deal, $this->mine, $this->olly)->assertOk();

        $this->assertNull($this->heldByOpportunity($this->mine));
    }

    // ── tenants and rights ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_tenants_deal_and_project_are_404_and_are_not_written(): void
    {
        $theirDeal = $this->opportunity(null, 'Their deal', $this->OTHER_T);
        $theirProject = $this->project(['name' => 'Their secret plan', 'code' => 'PRJ-THEIRS-1', 'sub_institute_id' => $this->OTHER_T, 'created_by' => $this->olive, 'crm_opportunity_id' => $theirDeal]);
        $before = [$this->projectRow($this->mine), $this->projectRow($theirProject)];

        $this->unlinkOpportunityProject($theirDeal, $this->mine, $this->olly)->assertStatus(404)->assertJsonPath('message', 'Opportunity not found.');
        $this->unlinkOpportunityProject($this->deal, $theirProject, $this->olly)->assertStatus(404)->assertJsonPath('message', 'That project is not linked to this opportunity.');
        $this->unlinkOpportunityProject($this->deal, $this->mine, $this->otto)->assertStatus(404)->assertJsonPath('message', 'Opportunity not found.');
        $this->unlinkOpportunityProject($theirDeal, $this->mine, $this->otto)->assertStatus(404)->assertJsonPath('message', 'That project is not linked to this opportunity.');

        $this->assertSame($before, [$this->projectRow($this->mine), $this->projectRow($theirProject)]);
    }

    public function test_a_project_of_ours_that_points_at_their_deal_cannot_be_disconnected_through_ours(): void
    {
        // Corrupt data no screen can make: our project row pointing at the other tenant's deal id.
        $theirDeal = $this->opportunity(null, 'Their deal', $this->OTHER_T);
        DB::table('task_management_projects')->where('id', $this->free)->update(['crm_opportunity_id' => $theirDeal]);
        $before = $this->projectRow($this->free);

        $this->unlinkOpportunityProject($theirDeal, $this->free, $this->olly)->assertStatus(404);
        $this->unlinkOpportunityProject($this->deal, $this->free, $this->olly)->assertStatus(404)->assertJsonPath('message', 'That project is not linked to this opportunity.');

        $this->assertSame($before, $this->projectRow($this->free));
    }

    public function test_only_the_edit_right_of_the_opportunities_screen_may_disconnect(): void
    {
        // Edie may edit Organizations; give her the VIEW right of Opportunities too, so what is left to refuse her is exactly the missing EDIT right of the deal's own screen.
        $this->grantMenu($this->P_ORG_EDITOR, self::OPPORTUNITIES_LINK, ['view']);
        $before = $this->projectRow($this->mine);

        foreach ([$this->rita, $this->admin, $this->hana, $this->edie, $this->nell] as $person) {
            $this->unlinkOpportunityProject($this->deal, $this->mine, $person)->assertStatus(403);
        }
        $this->assertSame($before, $this->projectRow($this->mine));

        $this->unlinkOpportunityProject($this->deal, $this->mine, $this->olly)->assertOk();
    }

    public function test_without_a_token_it_is_401(): void
    {
        $this->deleteJson("/api/crm/opportunities/{$this->deal}/projects/{$this->mine}")->assertStatus(401);

        $this->assertSame($this->deal, $this->heldByOpportunity($this->mine));
    }
}
