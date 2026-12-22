<?php

namespace Tests\Feature\OrganizationProjects;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /api/crm/organizations/{id}/projects/options?search=: the picker of the Projects tab.
 *
 * Up to 50 projects of the caller's own organisation that are not archived; each says who holds it (`linked_to`: null, or {id, name}; the Organization being viewed is named when it holds the
 * project); the ones nobody holds come first, then by name; `search` narrows by a piece of the name or of the code; the number of database queries does not grow with the number of projects.
 */
class ProjectOptionsTest extends TestCase
{
    use OrganizationProjectsWorld;

    private int $acme;

    private int $beta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOrganizationProjectsWorld();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->acme = $this->org(null, 'Acme School');
        $this->beta = $this->org(null, 'Beta College');
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    /** @return list<array<string,mixed>> */
    private function pickerRows(array $query = [], ?int $organization = null, ?int $as = null): array
    {
        return $this->projectOptions($organization ?? $this->acme, $as ?? $this->edie, $query)->assertOk()->json('data');
    }

    public function test_each_option_says_who_holds_it_and_the_free_ones_come_first_then_by_name(): void
    {
        $alpha = $this->project(['name' => 'Alpha', 'code' => 'PRJ-A', 'crm_organization_id' => $this->beta, 'status' => 'PLANNING', 'priority' => 'Low']);
        $bravo = $this->project(['name' => 'Bravo', 'code' => 'PRJ-B']);
        $charlie = $this->project(['name' => 'Charlie', 'code' => 'PRJ-C', 'crm_organization_id' => $this->acme, 'status' => 'AT RISK', 'priority' => 'High']);
        $delta = $this->project(['name' => 'Delta', 'code' => 'PRJ-D']);

        $response = $this->projectOptions($this->acme, $this->edie)->assertOk();

        $response->assertJsonPath('status', 1);
        $this->assertSame([
            ['id' => (string) $bravo, 'code' => 'PRJ-B', 'name' => 'Bravo', 'status' => 'IN PROGRESS', 'priority' => 'Medium', 'linked_to' => null],
            ['id' => (string) $delta, 'code' => 'PRJ-D', 'name' => 'Delta', 'status' => 'IN PROGRESS', 'priority' => 'Medium', 'linked_to' => null],
            ['id' => (string) $alpha, 'code' => 'PRJ-A', 'name' => 'Alpha', 'status' => 'PLANNING', 'priority' => 'Low', 'linked_to' => ['id' => (string) $this->beta, 'name' => 'Beta College']],
            ['id' => (string) $charlie, 'code' => 'PRJ-C', 'name' => 'Charlie', 'status' => 'AT RISK', 'priority' => 'High', 'linked_to' => ['id' => (string) $this->acme, 'name' => 'Acme School']],
        ], $response->json('data'), 'the free ones (Bravo, Delta) first, then the held ones (Alpha, Charlie), each group by name; the viewed organization is named as a holder');
    }

    public function test_the_same_picker_viewed_from_the_other_organization_names_the_holders_from_its_point_of_view(): void
    {
        $this->project(['name' => 'Alpha', 'code' => 'PRJ-A', 'crm_organization_id' => $this->beta]);
        $this->project(['name' => 'Charlie', 'code' => 'PRJ-C', 'crm_organization_id' => $this->acme]);

        $linkedTo = collect($this->pickerRows([], $this->beta))->mapWithKeys(fn ($row) => [$row['name'] => $row['linked_to']['name'] ?? null])->all();

        $this->assertSame(['Alpha' => 'Beta College', 'Charlie' => 'Acme School'], $linkedTo);
    }

    public function test_archived_projects_are_not_offered(): void
    {
        $this->project(['name' => 'Alive', 'code' => 'PRJ-1']);
        $this->project(['name' => 'Archived by the action', 'code' => 'PRJ-2', 'status' => 'ARCHIVED', 'archived_at' => '2026-12-01 10:00:00']);
        $this->project(['name' => 'Archived date only', 'code' => 'PRJ-3', 'archived_at' => '2026-12-01 10:00:00']);
        $this->project(['name' => 'Archived status only', 'code' => 'PRJ-4', 'status' => 'ARCHIVED']);

        $this->assertSame(['Alive'], array_column($this->pickerRows(), 'name'));
    }

    public function test_a_completed_project_is_still_offered(): void
    {
        $this->project(['name' => 'Done and dusted', 'code' => 'PRJ-1', 'status' => 'COMPLETED']);

        $this->assertSame(['Done and dusted'], array_column($this->pickerRows(), 'name'), 'completed is not archived: its Organization may still want it on the tab');
    }

    public function test_search_matches_a_piece_of_the_name_or_of_the_code(): void
    {
        $this->project(['name' => 'Roll-out plan', 'code' => 'PRJ-A1']);
        $this->project(['name' => 'Hardware order', 'code' => 'PRJ-ROLL-2']);
        $this->project(['name' => 'Training', 'code' => 'PRJ-T3']);

        $this->assertSame(['Hardware order', 'Roll-out plan'], array_column($this->pickerRows(['search' => 'roll']), 'name'), 'in the name of one and the code of the other');
        $this->assertSame(['Training'], array_column($this->pickerRows(['search' => 'prj-t3']), 'name'));
        $this->assertSame(['Training'], array_column($this->pickerRows(['search' => '  Train ']), 'name'), 'surrounding spaces do not count');
        $this->assertSame([], $this->pickerRows(['search' => 'no such project']));
        $this->assertCount(3, $this->pickerRows(['search' => '']), 'an empty search is no search');
    }

    public function test_search_does_not_bring_back_archived_or_other_tenants_projects(): void
    {
        $this->project(['name' => 'Roll-out plan', 'code' => 'PRJ-A1']);
        $this->project(['name' => 'Roll-out archived', 'code' => 'PRJ-A2', 'archived_at' => '2026-12-01 10:00:00']);
        $this->project(['name' => 'Roll-out of theirs', 'code' => 'PRJ-A3', 'sub_institute_id' => $this->OTHER_T, 'created_by' => $this->olive]);

        $this->assertSame(['Roll-out plan'], array_column($this->pickerRows(['search' => 'roll']), 'name'));
    }

    public function test_it_answers_at_most_50_and_the_free_ones_are_not_pushed_out_by_the_held_ones(): void
    {
        foreach (range(1, 60) as $n) {
            $this->project(['name' => sprintf('Held %02d', $n), 'code' => sprintf('PRJ-H%02d', $n), 'crm_organization_id' => $this->beta]);
        }
        foreach (range(1, 5) as $n) {
            $this->project(['name' => sprintf('Zulu free %d', $n), 'code' => sprintf('PRJ-Z%d', $n)]);
        }

        $rows = $this->pickerRows();

        $this->assertCount(50, $rows);
        $this->assertSame(array_fill(0, 5, null), array_column(array_slice($rows, 0, 5), 'linked_to'), 'the five free ones are in, although their names sort last');
        $this->assertSame('Held 01', $rows[5]['name']);
    }

    public function test_the_number_of_queries_does_not_depend_on_the_number_of_projects(): void
    {
        foreach (range(1, 3) as $n) {
            $this->project(['name' => "Few {$n}", 'code' => "PRJ-F{$n}", 'crm_organization_id' => $n % 2 ? $this->beta : null]);
        }
        $this->projectOptions($this->acme, $this->edie)->assertOk();   // warm: whatever the rights check and the token lookup cache is cached for both counts
        $few = $this->countQueries(fn () => $this->projectOptions($this->acme, $this->edie)->assertOk());

        foreach (range(1, 40) as $n) {
            $this->project(['name' => "Many {$n}", 'code' => "PRJ-M{$n}", 'crm_organization_id' => $n % 2 ? $this->beta : $this->acme]);
        }
        $many = $this->countQueries(fn () => $this->projectOptions($this->acme, $this->edie)->assertOk());

        $this->assertSame($few, $many, 'the holders\' names come with the projects in the same query: no query per row');
    }

    public function test_an_organization_that_does_not_exist_is_404_and_the_view_right_is_enough(): void
    {
        $this->projectOptions(987654, $this->edie)->assertStatus(404)->assertExactJson(['status' => 0, 'message' => 'Organization not found.']);
        $this->projectOptions($this->acme, $this->rita)->assertOk();
    }

    public function test_a_holder_in_the_recycle_bin_is_not_named_and_its_project_is_offered_as_free(): void
    {
        $held = $this->project(['name' => 'Orphaned', 'code' => 'PRJ-O1', 'crm_organization_id' => $this->beta]);
        DB::table('crm_organizations')->where('id', $this->beta)->update(['deleted_at' => now()]);

        $this->assertSame([['id' => (string) $held, 'code' => 'PRJ-O1', 'name' => 'Orphaned', 'status' => 'IN PROGRESS', 'priority' => 'Medium', 'linked_to' => null]], $this->pickerRows());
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
