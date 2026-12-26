<?php

namespace Tests\Feature\OpportunityProjects;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /api/crm/opportunities/{id}/projects/options?search=: the picker of the Products & Projects tab of a deal.
 *
 * Up to 50 projects of the caller's own organisation that are not archived. Each says which deal holds it (`linked_to`: null, or {id, name}; the deal being viewed is named when it holds the
 * project) and which Organization it belongs to when that is not the deal's own (`other_organization`: null, or {id, name}). The ones that can be linked come first, then by name; `search`
 * narrows by a piece of the name or of the code; the number of database queries does not grow with the number of projects. Only the VIEW right of the Opportunities screen is needed.
 */
class OpportunityProjectOptionsTest extends TestCase
{
    use OpportunityProjectsWorld;

    private int $acme;

    private int $beta;

    private int $deal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOpportunityProjectsWorld();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->acme = $this->org(null, 'Acme School');
        $this->beta = $this->org(null, 'Beta College');
        $this->deal = $this->opportunity($this->acme, 'Acme renewal');
    }

    protected function tearDown(): void
    {
        $this->tearDownOrganizationProjectsWorld();
        parent::tearDown();
    }

    /** @return list<array<string,mixed>> */
    private function pickerRows(array $query = [], ?int $deal = null, ?int $as = null): array
    {
        return $this->opportunityProjectOptions($deal ?? $this->deal, $as ?? $this->olly, $query)->assertOk()->json('data');
    }

    public function test_each_option_says_who_holds_it_and_where_it_belongs_and_the_linkable_ones_come_first_then_by_name(): void
    {
        $upsell = $this->opportunity($this->acme, 'Acme upsell');
        $alpha = $this->project(['name' => 'Alpha', 'code' => 'PRJ-A', 'crm_organization_id' => $this->beta, 'status' => 'PLANNING', 'priority' => 'Low']);
        $bravo = $this->project(['name' => 'Bravo', 'code' => 'PRJ-B']);
        $charlie = $this->project(['name' => 'Charlie', 'code' => 'PRJ-C', 'crm_organization_id' => $this->acme, 'crm_opportunity_id' => $this->deal, 'status' => 'AT RISK', 'priority' => 'High']);
        $delta = $this->project(['name' => 'Delta', 'code' => 'PRJ-D', 'crm_organization_id' => $this->acme]);
        $echo = $this->project(['name' => 'Echo', 'code' => 'PRJ-E', 'crm_opportunity_id' => $upsell]);

        $response = $this->opportunityProjectOptions($this->deal, $this->olly)->assertOk();

        $response->assertJsonPath('status', 1);
        $this->assertSame([
            ['id' => (string) $bravo, 'code' => 'PRJ-B', 'name' => 'Bravo', 'status' => 'IN PROGRESS', 'priority' => 'Medium', 'linked_to' => null, 'other_organization' => null],
            ['id' => (string) $delta, 'code' => 'PRJ-D', 'name' => 'Delta', 'status' => 'IN PROGRESS', 'priority' => 'Medium', 'linked_to' => null, 'other_organization' => null],
            ['id' => (string) $alpha, 'code' => 'PRJ-A', 'name' => 'Alpha', 'status' => 'PLANNING', 'priority' => 'Low', 'linked_to' => null, 'other_organization' => ['id' => (string) $this->beta, 'name' => 'Beta College']],
            ['id' => (string) $charlie, 'code' => 'PRJ-C', 'name' => 'Charlie', 'status' => 'AT RISK', 'priority' => 'High', 'linked_to' => ['id' => (string) $this->deal, 'name' => 'Acme renewal'], 'other_organization' => null],
            ['id' => (string) $echo, 'code' => 'PRJ-E', 'name' => 'Echo', 'status' => 'IN PROGRESS', 'priority' => 'Medium', 'linked_to' => ['id' => (string) $upsell, 'name' => 'Acme upsell'], 'other_organization' => null],
        ], $response->json('data'), 'Bravo (nobody\'s) and Delta (the deal\'s own organization) can be linked and come first; Alpha belongs to another organization; Charlie is on this deal, Echo on another');
    }

    public function test_the_organization_rule_follows_the_deal(): void
    {
        $this->project(['name' => 'Acme plan', 'code' => 'PRJ-A', 'crm_organization_id' => $this->acme]);
        $this->project(['name' => 'Beta plan', 'code' => 'PRJ-B', 'crm_organization_id' => $this->beta]);
        $this->project(['name' => 'Nobody plan', 'code' => 'PRJ-N']);
        $loose = $this->opportunity(null, 'Deal with no organization');
        $betaDeal = $this->opportunity($this->beta, 'Beta renewal');

        $elsewhere = fn (array $rows) => collect($rows)->mapWithKeys(fn ($row) => [$row['name'] => $row['other_organization']['name'] ?? null])->all();

        $this->assertSame(['Acme plan' => null, 'Nobody plan' => null, 'Beta plan' => 'Beta College'], $elsewhere($this->pickerRows()), 'on a deal of Acme only Beta\'s project is somewhere else');
        $this->assertSame(['Nobody plan' => null, 'Acme plan' => 'Acme School', 'Beta plan' => 'Beta College'], $elsewhere($this->pickerRows([], $loose)), 'a deal with no organization shares none');
        $this->assertSame(['Beta plan' => null, 'Nobody plan' => null, 'Acme plan' => 'Acme School'], $elsewhere($this->pickerRows([], $betaDeal)), 'and a deal of Beta sees Acme\'s as somewhere else');
    }

    public function test_a_holder_or_an_organization_that_is_gone_holds_nothing_and_the_project_is_offered_as_free(): void
    {
        $gone = $this->opportunity($this->acme, 'Deleted deal');
        $goneOrg = $this->org(null, 'Deleted College');
        $heldByGone = $this->project(['name' => 'Orphaned by deal', 'code' => 'PRJ-O1', 'crm_opportunity_id' => $gone]);
        $ofGoneOrg = $this->project(['name' => 'Orphaned by organization', 'code' => 'PRJ-O2', 'crm_organization_id' => $goneOrg]);
        DB::table('crm_opportunities')->where('id', $gone)->update(['deleted_at' => now()]);
        DB::table('crm_organizations')->where('id', $goneOrg)->update(['deleted_at' => now()]);

        $this->assertSame([
            ['id' => (string) $heldByGone, 'code' => 'PRJ-O1', 'name' => 'Orphaned by deal', 'status' => 'IN PROGRESS', 'priority' => 'Medium', 'linked_to' => null, 'other_organization' => null],
            ['id' => (string) $ofGoneOrg, 'code' => 'PRJ-O2', 'name' => 'Orphaned by organization', 'status' => 'IN PROGRESS', 'priority' => 'Medium', 'linked_to' => null, 'other_organization' => null],
        ], $this->pickerRows());
    }

    public function test_archived_projects_are_not_offered_and_a_completed_one_still_is(): void
    {
        $this->project(['name' => 'Alive', 'code' => 'PRJ-1']);
        $this->project(['name' => 'Done and dusted', 'code' => 'PRJ-5', 'status' => 'COMPLETED']);
        $this->project(['name' => 'Archived by the action', 'code' => 'PRJ-2', 'status' => 'ARCHIVED', 'archived_at' => '2026-12-01 10:00:00']);
        $this->project(['name' => 'Archived date only', 'code' => 'PRJ-3', 'archived_at' => '2026-12-01 10:00:00']);
        $this->project(['name' => 'Archived status only', 'code' => 'PRJ-4', 'status' => 'ARCHIVED']);

        $this->assertSame(['Alive', 'Done and dusted'], array_column($this->pickerRows(), 'name'));
    }

    public function test_search_matches_a_piece_of_the_name_or_of_the_code_and_never_brings_back_archived_or_other_tenants_projects(): void
    {
        $this->project(['name' => 'Roll-out plan', 'code' => 'PRJ-A1']);
        $this->project(['name' => 'Hardware order', 'code' => 'PRJ-ROLL-2']);
        $this->project(['name' => 'Training', 'code' => 'PRJ-T3']);
        $this->project(['name' => 'Roll-out archived', 'code' => 'PRJ-A2', 'archived_at' => '2026-12-01 10:00:00']);
        $this->project(['name' => 'Roll-out of theirs', 'code' => 'PRJ-A3', 'sub_institute_id' => $this->OTHER_T, 'created_by' => $this->olive]);

        $this->assertSame(['Hardware order', 'Roll-out plan'], array_column($this->pickerRows(['search' => 'roll']), 'name'), 'in the name of one and the code of the other');
        $this->assertSame(['Training'], array_column($this->pickerRows(['search' => 'prj-t3']), 'name'));
        $this->assertSame(['Training'], array_column($this->pickerRows(['search' => '  Train ']), 'name'), 'surrounding spaces do not count');
        $this->assertSame([], $this->pickerRows(['search' => 'no such project']));
        $this->assertCount(3, $this->pickerRows(['search' => '']), 'an empty search is no search');
    }

    public function test_it_answers_at_most_50_and_the_linkable_ones_are_not_pushed_out_by_the_others(): void
    {
        foreach (range(1, 60) as $n) {
            $this->project(['name' => sprintf('Beta %02d', $n), 'code' => sprintf('PRJ-H%02d', $n), 'crm_organization_id' => $this->beta]);
        }
        foreach (range(1, 5) as $n) {
            $this->project(['name' => sprintf('Zulu free %d', $n), 'code' => sprintf('PRJ-Z%d', $n)]);
        }

        $rows = $this->pickerRows();

        $this->assertCount(50, $rows);
        $this->assertSame(array_fill(0, 5, null), array_column(array_slice($rows, 0, 5), 'other_organization'), 'the five linkable ones are in, although their names sort last');
        $this->assertSame('Beta 01', $rows[5]['name']);
    }

    public function test_the_number_of_queries_does_not_depend_on_the_number_of_projects(): void
    {
        $upsell = $this->opportunity($this->acme, 'Acme upsell');
        foreach (range(1, 3) as $n) {
            $this->project(['name' => "Few {$n}", 'code' => "PRJ-F{$n}", 'crm_organization_id' => $n % 2 ? $this->beta : null, 'crm_opportunity_id' => $n === 2 ? $upsell : null]);
        }
        $this->opportunityProjectOptions($this->deal, $this->olly)->assertOk();   // warm: whatever the rights check and the token lookup cache is cached for both counts
        $few = $this->countQueries(fn () => $this->opportunityProjectOptions($this->deal, $this->olly)->assertOk());

        foreach (range(1, 40) as $n) {
            $this->project(['name' => "Many {$n}", 'code' => "PRJ-M{$n}", 'crm_organization_id' => $n % 2 ? $this->beta : $this->acme, 'crm_opportunity_id' => $n % 3 ? $upsell : $this->deal]);
        }
        $many = $this->countQueries(fn () => $this->opportunityProjectOptions($this->deal, $this->olly)->assertOk());

        $this->assertSame($few, $many, 'the holders\' and the organizations\' names come with the projects in the same query: no query per row');
    }

    public function test_a_deal_that_does_not_exist_is_404_and_the_view_right_is_enough(): void
    {
        $this->opportunityProjectOptions(987654, $this->olly)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'Opportunity not found.']);
        $this->opportunityProjectOptions($this->deal, $this->rita)->assertOk();
    }

    public function test_a_deal_in_the_recycle_bin_is_404(): void
    {
        DB::table('crm_opportunities')->where('id', $this->deal)->update(['deleted_at' => now()]);

        $this->opportunityProjectOptions($this->deal, $this->olly)->assertStatus(404);
    }

    public function test_no_right_on_the_screen_is_403(): void
    {
        $this->opportunityProjectOptions($this->deal, $this->nell)->assertStatus(403);
        $this->projectsOfOpportunity($this->deal, $this->nell)->assertStatus(403);
    }

    public function test_without_a_token_it_is_401(): void
    {
        $this->getJson("/api/crm/opportunities/{$this->deal}/projects/options")->assertStatus(401);
    }

    public function test_it_never_lists_another_tenants_projects_nor_names_another_tenants_organization_or_deal(): void
    {
        $theirOrg = $this->org($this->OTHER_T, 'Foreign Secret Ltd');
        $theirDeal = $this->opportunity($theirOrg, 'Foreign secret deal', $this->OTHER_T);
        $theirs = $this->project(['name' => 'Their secret plan', 'code' => 'PRJ-THEIRS-1', 'sub_institute_id' => $this->OTHER_T, 'created_by' => $this->olive]);
        // Corrupt data no screen can make: our project row pointing at the other tenant's organization and deal.
        $ours = $this->project(['name' => 'Our plan', 'code' => 'PRJ-OURS-1', 'crm_organization_id' => $theirOrg, 'crm_opportunity_id' => $theirDeal]);

        $response = $this->opportunityProjectOptions($this->deal, $this->olly)->assertOk();

        $this->assertSame([(string) $ours], collect($response->json('data'))->pluck('id')->all(), 'only our project');
        $this->assertNull($response->json('data.0.linked_to'), 'a deal of another tenant is not a holder of ours');
        $this->assertNull($response->json('data.0.other_organization'), 'an organization of another tenant is not named to us');
        $this->assertStringNotContainsString('Their secret plan', $response->getContent());
        $this->assertStringNotContainsString('Foreign Secret', $response->getContent());
        $this->assertNotContains((string) $theirs, collect($response->json('data'))->pluck('id')->all());

        $this->opportunityProjectOptions($this->deal, $this->otto)->assertStatus(404)->assertJsonPath('message', 'Opportunity not found.');
    }

    public function test_it_is_a_read_it_writes_nothing(): void
    {
        $this->project(['name' => 'Alpha', 'code' => 'PRJ-A', 'crm_organization_id' => $this->beta]);
        $this->project(['name' => 'Bravo', 'code' => 'PRJ-B']);
        $neighbours = $this->neighbours();
        $rows = DB::table('task_management_projects')->orderBy('id')->get()->all();

        $this->pickerRows(['search' => 'a']);

        $this->assertSame($neighbours, $this->neighbours());
        $this->assertEquals($rows, DB::table('task_management_projects')->orderBy('id')->get()->all());
    }

    private function countQueries(callable $call): int
    {
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        $call();

        return $count;
    }
}
