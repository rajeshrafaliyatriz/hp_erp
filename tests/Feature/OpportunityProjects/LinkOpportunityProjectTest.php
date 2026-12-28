<?php

namespace Tests\Feature\OpportunityProjects;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * POST /api/crm/opportunities/{id}/projects {project_id}: connects a Task Management project to a deal (the Products & Projects tab). It writes ONE column, task_management_projects.crm_opportunity_id
 * (and who/when it was touched), and nothing else: not the project's Organization, not its tasks, not its team.
 *
 * The rules, each pinned here with the sentence the person reads:
 *   - the project is of the caller's own organisation (another's is "not found"), and not archived;
 *   - a project is ONE deal's: another deal holding it refuses the link by name (a holder that is gone holds nothing);
 *   - a project that belongs to an Organization that is not the deal's own is refused by name (no Organization on the project, or the deal's own, is fine; a deal with no Organization takes only
 *     projects with none);
 *   - a product's delivery project that is not already on this deal is refused: it could not be taken off again from the deal;
 *   - connecting what is already connected answers the same success and changes nothing (`replayed`);
 *   - the write is guarded in the UPDATE itself, so two people at once cannot both win.
 * The EDIT right of the Opportunities screen is what is needed: the Organizations edit right is not.
 */
class LinkOpportunityProjectTest extends TestCase
{
    use OpportunityProjectsWorld;

    private int $acme;

    private int $beta;

    private int $deal;

    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOpportunityProjectsWorld();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->acme = $this->org(null, 'Acme School');
        $this->beta = $this->org(null, 'Beta College');
        $this->deal = $this->opportunity($this->acme, 'Acme renewal');
        $this->project = $this->project(['name' => 'Roll-out plan', 'code' => 'PRJ-ROLL-1']);
    }

    protected function tearDown(): void
    {
        $this->tearDownOrganizationProjectsWorld();
        parent::tearDown();
    }

    private function moveTo(array $columns, ?int $project = null): void
    {
        DB::table('task_management_projects')->where('id', $project ?? $this->project)->update($columns);
    }

    // ── what a connection writes ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_connects_a_free_project_and_writes_only_the_deal_the_person_and_the_time(): void
    {
        $before = $this->projectRow($this->project);
        $neighbours = $this->neighbours();
        Carbon::setTestNow('2026-12-16 11:00:00');

        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)
            ->assertOk()
            ->assertExactJson(['status' => 1, 'message' => 'Project linked.', 'data' => ['id' => (string) $this->project, 'code' => 'PRJ-ROLL-1', 'name' => 'Roll-out plan', 'status' => 'IN PROGRESS', 'priority' => 'Medium']]);

        $after = $this->projectRow($this->project);
        $changed = array_keys(array_diff_assoc($after, $before));
        sort($changed);
        $this->assertSame(['crm_opportunity_id', 'updated_at', 'updated_by'], $changed);
        $this->assertSame($this->deal, (int) $after['crm_opportunity_id']);
        $this->assertSame($this->olly, (int) $after['updated_by']);
        $this->assertNull($after['crm_organization_id'], 'the project\'s organization is not touched');
        $this->assertSame($neighbours, $this->neighbours(), 'its tasks, its team, the organisations and the deals: untouched');
        $this->assertSame([(string) $this->project], $this->listedIdsOfOpportunity($this->deal, $this->olly));
    }

    public function test_a_project_of_the_deals_own_organization_connects_and_keeps_its_organization(): void
    {
        $this->moveTo(['crm_organization_id' => $this->acme]);

        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)->assertOk();

        $this->assertSame($this->deal, $this->heldByOpportunity($this->project));
        $this->assertSame($this->acme, $this->heldBy($this->project), 'its organization is the one it had');
    }

    // ── the organization rule ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_project_of_another_organization_is_refused_by_name_and_nothing_is_written(): void
    {
        $this->moveTo(['crm_organization_id' => $this->beta]);
        $before = $this->projectRow($this->project);
        $neighbours = $this->neighbours();

        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)
            ->assertStatus(422)
            ->assertExactJson(['status' => 0, 'message' => 'This project belongs to Beta College, not to the organization of this opportunity.']);

        $this->assertSame($before, $this->projectRow($this->project), 'the project row, its updated_at and updated_by included');
        $this->assertSame($neighbours, $this->neighbours());
        $this->assertSame([], $this->listedIdsOfOpportunity($this->deal, $this->olly));
    }

    public function test_a_deal_with_no_organization_takes_only_a_project_that_has_none(): void
    {
        $loose = $this->opportunity(null, 'Deal with no organization');
        $acmes = $this->project(['name' => 'Acme plan', 'code' => 'PRJ-ACME-1', 'crm_organization_id' => $this->acme]);

        $this->linkOpportunityProject($loose, $acmes, $this->olly)
            ->assertStatus(422)
            ->assertJsonPath('message', 'This project belongs to Acme School, not to the organization of this opportunity.');
        $this->assertNull($this->heldByOpportunity($acmes));

        $this->linkOpportunityProject($loose, $this->project, $this->olly)->assertOk();
        $this->assertSame($loose, $this->heldByOpportunity($this->project));
    }

    public function test_an_organization_of_the_project_that_is_in_the_recycle_bin_or_gone_holds_nothing(): void
    {
        $gone = $this->org(null, 'Deleted College');
        $this->moveTo(['crm_organization_id' => $gone]);
        DB::table('crm_organizations')->where('id', $gone)->update(['deleted_at' => now()]);

        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)->assertOk();
        $this->assertSame($this->deal, $this->heldByOpportunity($this->project));
        $this->assertSame($gone, $this->heldBy($this->project), 'its organization column is left as it was');

        $this->unlinkOpportunityProject($this->deal, $this->project, $this->olly)->assertOk();
        DB::table('crm_organizations')->where('id', $gone)->delete();
        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)->assertOk();
    }

    public function test_an_organization_of_another_organisation_is_not_named_to_this_one(): void
    {
        // Corrupt data no screen can make: the project points at an organisation of the OTHER tenant. Its name must never be told, and it does not stand in the way.
        $foreign = $this->org($this->OTHER_T, 'Foreign Secret Ltd');
        $this->moveTo(['crm_organization_id' => $foreign]);

        $response = $this->linkOpportunityProject($this->deal, $this->project, $this->olly);

        $response->assertOk();
        $this->assertStringNotContainsString('Foreign Secret', $response->getContent());
        $this->assertSame($this->deal, $this->heldByOpportunity($this->project));
    }

    // ── a project is one deal's ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_project_held_by_another_opportunity_is_refused_by_name_and_nothing_is_written(): void
    {
        $upsell = $this->opportunity($this->acme, 'Acme upsell');
        $this->moveTo(['crm_opportunity_id' => $upsell]);
        $before = $this->projectRow($this->project);
        $neighbours = $this->neighbours();

        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)
            ->assertStatus(422)
            ->assertExactJson(['status' => 0, 'message' => 'This project is already linked to Acme upsell. Unlink it there first.']);

        $this->assertSame($before, $this->projectRow($this->project), 'the project row, its updated_at and updated_by included');
        $this->assertSame($neighbours, $this->neighbours());
        $this->assertSame([], $this->listedIdsOfOpportunity($this->deal, $this->olly));
        $this->assertSame([(string) $this->project], $this->listedIdsOfOpportunity($upsell, $this->olly), 'still on the first deal\'s tab');
    }

    public function test_moving_it_is_disconnect_there_then_connect_here(): void
    {
        $upsell = $this->opportunity($this->acme, 'Acme upsell');
        $this->moveTo(['crm_opportunity_id' => $upsell]);

        $this->unlinkOpportunityProject($upsell, $this->project, $this->olly)->assertOk();
        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)->assertOk();

        $this->assertSame($this->deal, $this->heldByOpportunity($this->project));
        $this->assertSame([], $this->listedIdsOfOpportunity($upsell, $this->olly));
    }

    public function test_a_holder_in_the_recycle_bin_or_gone_altogether_holds_nothing_so_the_project_can_be_taken(): void
    {
        $upsell = $this->opportunity($this->acme, 'Acme upsell');
        $this->moveTo(['crm_opportunity_id' => $upsell]);
        DB::table('crm_opportunities')->where('id', $upsell)->update(['deleted_at' => now()]);

        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)->assertOk();
        $this->assertSame($this->deal, $this->heldByOpportunity($this->project));

        $this->moveTo(['crm_opportunity_id' => $upsell]);
        DB::table('crm_opportunities')->where('id', $upsell)->delete();
        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)->assertOk();
        $this->assertSame($this->deal, $this->heldByOpportunity($this->project));
    }

    public function test_a_holder_of_another_organisation_is_not_named_to_this_one(): void
    {
        $foreign = $this->opportunity(null, 'Foreign Secret Deal', $this->OTHER_T);
        $this->moveTo(['crm_opportunity_id' => $foreign]);

        $response = $this->linkOpportunityProject($this->deal, $this->project, $this->olly);

        $response->assertOk();
        $this->assertStringNotContainsString('Foreign Secret', $response->getContent());
        $this->assertSame($this->deal, $this->heldByOpportunity($this->project));
    }

    public function test_a_second_connection_of_the_same_project_to_the_same_deal_changes_nothing(): void
    {
        $first = $this->linkOpportunityProject($this->deal, $this->project, $this->olly)->assertOk();
        $this->assertArrayNotHasKey('replayed', $first->json(), 'the first call did something: it is not a replay');
        $stored = $this->projectRow($this->project);
        $neighbours = $this->neighbours();

        Carbon::setTestNow('2026-12-17 08:00:00');
        $second = $this->linkOpportunityProject($this->deal, $this->project, $this->olly)->assertOk();

        $this->assertSame($first->json('data'), $second->json('data'), 'the same row shape and values');
        $this->assertTrue($second->json('replayed'), 'the answer says that nothing was done');
        $this->assertSame($stored, $this->projectRow($this->project), 'the row, its updated_at and updated_by included, is exactly as the first call left it');
        $this->assertSame($neighbours, $this->neighbours());
        $this->assertSame([(string) $this->project], $this->listedIdsOfOpportunity($this->deal, $this->olly), 'still listed once');
    }

    // ── what cannot be connected, and what is not there ──────────────────────────────────────────────────────────────────────────────

    public function test_an_archived_project_cannot_be_connected(): void
    {
        $byDate = $this->project(['name' => 'Old plan', 'code' => 'PRJ-OLD-1', 'archived_at' => '2026-12-01 10:00:00']);
        $byStatus = $this->project(['name' => 'Older plan', 'code' => 'PRJ-OLD-2', 'status' => 'ARCHIVED']);

        foreach ([$byDate, $byStatus] as $archived) {
            $before = $this->projectRow($archived);
            $this->linkOpportunityProject($this->deal, $archived, $this->olly)->assertStatus(422)->assertExactJson(['status' => 0, 'message' => 'An archived project cannot be linked.']);
            $this->assertSame($before, $this->projectRow($archived));
        }
    }

    public function test_a_bad_body_a_missing_project_and_a_missing_deal_each_get_their_own_sentence(): void
    {
        $before = $this->projectRow($this->project);

        foreach ([null, '', 'abc', 0, -3, 1.5, [1]] as $bad) {
            $this->linkOpportunityProject($this->deal, $bad, $this->olly)->assertStatus(422)->assertExactJson(['status' => 0, 'message' => 'Choose a project to link.']);
        }
        $this->api('POST', "crm/opportunities/{$this->deal}/projects", $this->olly, [])->assertStatus(422)->assertJsonPath('message', 'Choose a project to link.');
        $this->linkOpportunityProject($this->deal, 987654, $this->olly)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'Project not found.']);
        $this->linkOpportunityProject(987654, $this->project, $this->olly)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'Opportunity not found.']);

        DB::table('crm_opportunities')->where('id', $this->deal)->update(['deleted_at' => now()]);
        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)->assertStatus(404)->assertJsonPath('message', 'Opportunity not found.');

        $this->assertSame($before, $this->projectRow($this->project));
    }

    public function test_another_tenants_project_and_deal_answer_404_and_are_not_written(): void
    {
        $theirDeal = $this->opportunity(null, 'Their deal', $this->OTHER_T);
        $theirs = $this->project(['name' => 'Their secret plan', 'code' => 'PRJ-THEIRS-1', 'sub_institute_id' => $this->OTHER_T, 'created_by' => $this->olive]);
        $before = [$this->projectRow($this->project), $this->projectRow($theirs)];

        $this->linkOpportunityProject($this->deal, $theirs, $this->olly)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'Project not found.']);
        $this->linkOpportunityProject($theirDeal, $this->project, $this->olly)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'Opportunity not found.']);
        $this->linkOpportunityProject($this->deal, $this->project, $this->otto)->assertStatus(404)->assertJsonPath('message', 'Opportunity not found.');
        $this->linkOpportunityProject($theirDeal, $this->project, $this->otto)->assertStatus(404)->assertJsonPath('message', 'Project not found.');
        $this->assertSame($before, [$this->projectRow($this->project), $this->projectRow($theirs)]);

        // The same route, for their own deal and their own project, works: the 404s above are about the tenant, not about the person.
        $this->linkOpportunityProject($theirDeal, $theirs, $this->otto)->assertOk();
        $this->assertSame($theirDeal, $this->heldByOpportunity($theirs));
    }

    // ── a product's delivery project ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_delivery_project_that_is_not_on_this_deal_is_refused_and_nothing_is_written(): void
    {
        $this->moveTo(['crm_organization_id' => $this->acme]);
        $this->customerProduct($this->acme, $this->project);
        $before = $this->projectRow($this->project);

        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)
            ->assertStatus(422)
            ->assertExactJson(['status' => 0, 'message' => 'This project delivers a product the customer bought. It stays with that product and cannot be linked to a deal.']);

        $this->assertSame($before, $this->projectRow($this->project));
    }

    public function test_the_delivery_project_of_this_very_deal_is_answered_as_already_connected(): void
    {
        // As starting the implementation leaves it: on the organization and on the deal that sold the product.
        $mine = $this->project(['name' => 'Delivery plan', 'code' => 'PRJ-DEL-1', 'crm_organization_id' => $this->acme, 'crm_opportunity_id' => $this->deal]);
        $this->customerProduct($this->acme, $mine, false, null, $this->deal);
        $before = $this->projectRow($mine);

        $this->linkOpportunityProject($this->deal, $mine, $this->olly)->assertOk()->assertJsonPath('replayed', true);

        $this->assertSame($before, $this->projectRow($mine));
    }

    public function test_a_removed_product_and_another_tenants_product_do_not_hold_a_project_back(): void
    {
        $this->customerProduct($this->acme, $this->project, true);
        $this->customerProduct($this->org($this->OTHER_T, 'Their School'), $this->project, false, $this->OTHER_T);

        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)->assertOk();

        $this->assertSame($this->deal, $this->heldByOpportunity($this->project));
    }

    // ── the write itself is guarded ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_two_people_connecting_at_once_cannot_both_win_the_first_keeps_it(): void
    {
        $upsell = $this->opportunity($this->acme, 'Acme upsell');
        $this->landsJustBeforeTheUpdate("update task_management_projects set crm_opportunity_id = {$upsell} where id = {$this->project}");

        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)
            ->assertStatus(422)
            ->assertExactJson(['status' => 0, 'message' => 'This project is already linked to Acme upsell. Unlink it there first.']);

        $this->assertSame($upsell, $this->heldByOpportunity($this->project), 'the link that landed first is still there');
    }

    public function test_a_project_that_moved_to_another_organization_while_it_was_being_connected_is_not_taken(): void
    {
        $this->landsJustBeforeTheUpdate("update task_management_projects set crm_organization_id = {$this->beta} where id = {$this->project}");

        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)
            ->assertStatus(409)
            ->assertExactJson(['status' => 0, 'message' => 'The project changed while you were linking it. Try again.']);

        $this->assertNull($this->heldByOpportunity($this->project), 'nothing was written');
        $this->assertSame($this->beta, $this->heldBy($this->project));
    }

    /** Runs one statement of somebody else's on the connection, once, right before the link's own UPDATE of the project (straight on the PDO, so the hook does not see it). */
    private function landsJustBeforeTheUpdate(string $statement): void
    {
        $armed = true;
        DB::beforeExecuting(function (string $query) use (&$armed, $statement) {
            if ($armed && preg_match('/^update\s+["`]?task_management_projects/i', $query) === 1) {
                $armed = false;
                DB::connection()->getPdo()->exec($statement);
            }
        });
    }

    // ── who may ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_with_only_the_view_right_gets_403_and_nothing_is_written(): void
    {
        $before = $this->projectRow($this->project);

        foreach ([$this->rita, $this->admin, $this->hana] as $viewer) {
            $this->linkOpportunityProject($this->deal, $this->project, $viewer)->assertStatus(403);
        }

        $this->assertSame($before, $this->projectRow($this->project));
    }

    public function test_a_person_with_no_right_on_the_screen_gets_403(): void
    {
        $this->linkOpportunityProject($this->deal, $this->project, $this->nell)->assertStatus(403);

        $this->assertNull($this->heldByOpportunity($this->project));
    }

    public function test_the_edit_right_is_the_opportunities_not_the_organizations(): void
    {
        // Edie may edit Organizations and, here, view Opportunities: connecting a project to a DEAL is an edit of the deal, which she may not do.
        $this->grantMenu($this->P_ORG_EDITOR, self::OPPORTUNITIES_LINK, ['view']);
        $this->opportunityProjectOptions($this->deal, $this->edie)->assertOk();
        $this->linkOpportunityProject($this->deal, $this->project, $this->edie)->assertStatus(403);
        $this->assertNull($this->heldByOpportunity($this->project));

        $this->linkOpportunityProject($this->deal, $this->project, $this->olly)->assertOk();
        $this->assertSame($this->deal, $this->heldByOpportunity($this->project));
    }

    public function test_without_a_token_it_is_401(): void
    {
        $this->postJson("/api/crm/opportunities/{$this->deal}/projects", ['project_id' => $this->project])->assertStatus(401);

        $this->assertNull($this->heldByOpportunity($this->project));
    }
}
