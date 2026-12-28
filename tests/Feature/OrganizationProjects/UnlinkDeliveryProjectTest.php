<?php

namespace Tests\Feature\OrganizationProjects;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * DELETE /api/crm/organizations/{id}/projects/{projectId} refuses a product's DELIVERY project: a project that a live crm_customer_products.project_id points at (the project started for the
 * implementation of what the customer bought). The product, the customer's portal and the Products tab all find that project through its Organization, so it stays linked: the answer is 422
 * with a sentence, and nothing is written. Once the product is removed the project is unlinked like any other.
 *
 * The guard is about a LIVE product of THIS organisation only, and it stays out of the way on a host that has no customer products table (the other tests of this folder run without one).
 */
class UnlinkDeliveryProjectTest extends TestCase
{
    use OrganizationProjectsWorld;

    private int $acme;

    private int $delivery;

    private int $otherPlan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOrganizationProjectsWorld();
        $this->createCustomerProductsTable();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->acme = $this->org(null, 'Acme School');
        $this->delivery = $this->project(['name' => 'Delivery plan', 'code' => 'PRJ-DEL-1', 'crm_organization_id' => $this->acme, 'crm_opportunity_id' => 77]);
        $this->otherPlan = $this->project(['name' => 'Other plan', 'code' => 'PRJ-OTH-1', 'crm_organization_id' => $this->acme]);
    }

    protected function tearDown(): void
    {
        $this->tearDownOrganizationProjectsWorld();
        parent::tearDown();
    }

    public function test_a_delivery_project_is_refused_with_a_sentence_and_nothing_is_written(): void
    {
        $this->customerProduct($this->acme, $this->delivery);
        $before = $this->projectRow($this->delivery);
        $neighbours = $this->neighbours();

        $this->unlinkProject($this->acme, $this->delivery, $this->edie)
            ->assertStatus(422)
            ->assertExactJson(['status' => 0, 'message' => 'This project delivers a product the customer bought, so it stays linked. Remove the product to unlink it.']);

        $this->assertSame($before, $this->projectRow($this->delivery), 'the project row, its updated_at and updated_by included');
        $this->assertSame($neighbours, $this->neighbours());
        $this->assertEqualsCanonicalizing([(string) $this->delivery, (string) $this->otherPlan], $this->listedIds($this->acme, $this->edie), 'still on the organization');
    }

    public function test_a_project_with_no_product_behind_it_unlinks_as_before(): void
    {
        $this->customerProduct($this->acme, $this->delivery);

        $this->unlinkProject($this->acme, $this->otherPlan, $this->edie)->assertOk();

        $this->assertNull($this->heldBy($this->otherPlan));
        $this->assertSame($this->acme, $this->heldBy($this->delivery), 'and the delivery project did not go with it');
    }

    public function test_the_refusal_comes_after_the_not_found_answers_so_it_tells_nothing_about_a_project_that_is_not_linked_here(): void
    {
        $beta = $this->org(null, 'Beta College');
        $betas = $this->project(['name' => 'Beta delivery', 'code' => 'PRJ-DEL-2', 'crm_organization_id' => $beta]);
        $this->customerProduct($beta, $betas);

        $this->unlinkProject($this->acme, $betas, $this->edie)->assertStatus(404)->assertJsonPath('message', 'That project is not linked to this organization.');
        $this->assertSame($beta, $this->heldBy($betas));
    }

    public function test_a_removed_product_and_another_tenants_product_do_not_hold_the_project(): void
    {
        $this->customerProduct($this->acme, $this->delivery, true);
        $this->customerProduct($this->org($this->OTHER_T, 'Their School'), $this->delivery, false, $this->OTHER_T);

        $this->unlinkProject($this->acme, $this->delivery, $this->edie)->assertOk();

        $this->assertNull($this->heldBy($this->delivery));
    }

    public function test_after_the_product_is_removed_the_delivery_project_can_be_unlinked(): void
    {
        $product = $this->customerProduct($this->acme, $this->delivery);
        $this->unlinkProject($this->acme, $this->delivery, $this->edie)->assertStatus(422);

        DB::table('crm_customer_products')->where('id', $product)->update(['deleted_at' => now()]);
        $this->unlinkProject($this->acme, $this->delivery, $this->edie)->assertOk();

        $this->assertNull($this->heldBy($this->delivery));
    }

    public function test_a_host_without_the_customer_products_table_has_no_delivery_projects_and_unlinks_as_before(): void
    {
        DB::statement('DROP TABLE crm_customer_products');

        $this->unlinkProject($this->acme, $this->delivery, $this->edie)->assertOk();

        $this->assertNull($this->heldBy($this->delivery));
    }

    public function test_the_projects_list_is_not_changed_by_the_guard(): void
    {
        $this->customerProduct($this->acme, $this->delivery);

        $rows = $this->projectsOfOrganization($this->acme, $this->rita)->assertOk()->json('data');

        $this->assertEqualsCanonicalizing([(string) $this->delivery, (string) $this->otherPlan], array_column($rows, 'id'), 'the list still answers every linked project: the page, not the list, leaves the delivery ones out');
        $this->assertSame(['id', 'code', 'name', 'status', 'priority'], array_keys($rows[0]));
    }
}
